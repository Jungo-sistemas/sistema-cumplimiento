<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\JobPosition;
use App\Models\ProcessType;
use App\Models\Regulation;
use App\Models\RegulationShare;
use App\Models\RegulationVersion;
use App\Models\User;
use App\Services\AiProcedureGenerationService;
use App\Services\ApprovalFlowService;
use App\Services\RegulationDocxBodyBuilder;
use App\Services\RegulationDocxHeaderBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

class RegulationController extends Controller
{
    public function __construct(private readonly ApprovalFlowService $flowService) {}
    public function index(Request $request)
    {
        $user = auth()->user();

        $selectedCompanyId = $user->picksProcessCompany()
            ? ($request->filled('company_id') ? (int) $request->company_id : null)
            : (int) $user->company_id;

        // Con una lista de empresas, solo puede abrir las suyas (más DIRECCIÓN si es Consejo).
        abort_if($selectedCompanyId && $user->hasProcessCompanyList()
            && ! in_array($selectedCompanyId, $user->accessibleCompanyIds(), true), 403);

        $companies = $user->hasGroupScope()
            ? Company::where('group_id', $user->group_id)->where('show_in_processes', true)->where('otras', false)->orderByRaw(Company::PROCESOS_NAME_SQL)->get()
            : ($user->hasProcessCompanyList()
                ? Company::whereIn('id', $user->accessibleCompanyIds())->where('show_in_processes', true)->where('otras', false)->orderByRaw(Company::PROCESOS_NAME_SQL)->get()
                : collect());

        // Group/multi-company user with no company selected AND no search AND not in report mode
        // → company card grid
        $statusFilter = array_key_exists((string) $request->query('estado'), array_merge(...array_values(Regulation::STATUS_FILTERS)))
            ? (string) $request->query('estado')
            : null;

        if ($user->picksProcessCompany() && ! $selectedCompanyId && ! $request->filled('q') && ! $request->boolean('report') && ! $statusFilter) {
            $companiesQuery = Company::query()
                ->when($user->hasGroupScope(), fn ($q) => $q->where('group_id', $user->group_id))
                ->when($user->hasProcessCompanyList(), fn ($q) => $q->whereIn('id', $user->accessibleCompanyIds()))
                ->where('show_in_processes', true)
                ->where('otras', false)
                ->withCount(['regulations' => fn ($q) => $q->where('is_active', true)->where('is_annex', false)->whereNull('obsoleted_at')]);

            // La carpeta confidencial DIRECCIÓN va primero, antes de las empresas.
            $companiesQuery->orderByDesc('is_restricted');

            $dueSoonCount = Regulation::where('group_id', $user->group_id)
                ->where('is_active', true)->where('is_annex', false)->whereNull('obsoleted_at')
                ->whereHas('company', fn ($q) => $q->where('show_in_processes', true)->where('otras', false))
                ->when($user->hasProcessCompanyList(), fn ($q) => $q->whereIn('company_id', $user->accessibleCompanyIds()))
                ->withStatus('por_vencer')
                ->count();

            return view('processes.index', [
                'cardView'            => true,
                'statusFilter'        => null,
                'dueSoonCount'        => $dueSoonCount,
                'showAnnexes'         => false,
                'companiesWithCounts' => $companiesQuery->orderByRaw(Company::PROCESOS_NAME_SQL)->get(),
                'companies'           => $companies,
                'selectedCompanyId'   => null,
                'processTypes'        => collect(),
                'documentTypes'       => Regulation::DOCUMENT_TYPES,
                'regulations'         => collect(),
                'pendingApprovalIds'  => collect(),
                'globalSearch'        => false,
                'usersByPosition'     => collect(),
                'positionLabels'      => collect(),
                'positionSortOrders'  => collect(),
                'flowDefinitions'     => ApprovalFlowService::getAllFlows(),
            ]);
        }

        // Table view
        $processTypes = ProcessType::where('group_id', $user->group_id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        // Por defecto solo se listan procesos normales — los anexos (formatos, tabuladores, etc.
        // que existen sobre todo para ser referenciados por otros documentos, no como procedimientos
        // en sí) se ven aparte con ?anexos=1, para no mezclarlos en el listado principal.
        $showAnnexes = $request->boolean('anexos');

        $query = Regulation::with([
                'processType', 'company', 'currentVersion', 'annexes', 'changeEvidences',
                // El primero que se asignó es el responsable principal de la columna "Responsable".
                'responsables' => fn ($q) => $q->select('users.id', 'users.name')
                    ->orderBy('regulation_responsables.created_at')->orderBy('regulation_responsables.id'),
            ])
            ->where('group_id', $user->group_id)
            ->where('is_active', true)
            // Los enviados a obsoleto solo se ven en la pantalla de Obsoleto.
            ->whereNull('obsoleted_at');

        if ($selectedCompanyId) {
            $query->where('company_id', $selectedCompanyId);
        } elseif ($user->hasProcessCompanyList()) {
            $query->whereIn('company_id', $user->accessibleCompanyIds());
        } elseif (! $user->hasGroupScope()) {
            $query->where('company_id', $user->company_id);
        }

        $query->where('is_annex', $showAnnexes);

        // Búsqueda global: sin empresa seleccionada + búsqueda, o modo reporte (todas las empresas
        // del grupo, o todas las del usuario si tiene varias empresas específicas)
        $globalSearch = $user->picksProcessCompany() && ! $selectedCompanyId
            && ($request->filled('q') || $request->boolean('report') || $statusFilter);

        // Dentro de una empresa los procesos se ven en lista; el tipo de proceso es un filtro más
        // (las carpetas por tipo se quitaron el 26-nov-2026, a pedido del cliente).
        if ($request->filled('process_type_id')) {
            $query->where('process_type_id', (int) $request->process_type_id);
        }

        if ($request->filled('document_type')) {
            $query->where('document_type', $request->document_type);
        }

        if ($request->filled('q')) {
            $search = '%' . Str::upper($request->q) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', $search)
                  ->orWhere('code', 'like', $search);
            });
        }

        // Aviso preventivo: cuántos de los que se están viendo vencen en los próximos 60 días
        // (sin contar el filtro de estado, para que el aviso se vea aunque se filtre otra cosa).
        $dueSoonCount = (clone $query)->withStatus('por_vencer')->count();

        if ($statusFilter) {
            $query->withStatus($statusFilter);
        }

        // Por vencer y vencidos: el más cercano a vencer (o el que venció antes) primero.
        if (in_array($statusFilter, ['por_vencer', 'vencido', 'vigente'], true)) {
            $query->orderByExpiry();
        }

        $query->orderBy('code')->orderBy('name');

        // El modo reporte/búsqueda global necesita la lista completa (selecciona ids de todas las
        // empresas para exportar a Excel, ver reportTable() en la vista) — el listado normal de una
        // empresa sí se pagina para no volcar cientos de procedimientos en una sola pantalla.
        $regulations = $globalSearch ? $query->get() : $query->paginate(10)->withQueryString();

        // IDs de reglamentos donde el usuario autenticado tiene aprobación pendiente
        $pendingApprovalIds = \App\Models\RegulationApproval::where('user_id', $user->id)
            ->where('status', 'pending')
            ->whereIn('regulation_id', $regulations->pluck('id'))
            ->pluck('regulation_id')
            ->flip(); // flip para lookup O(1)

        // Users grouped by position slug for flow assignment modal (admin only)
        $positions = JobPosition::where('group_id', $user->group_id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $positionLabels     = $positions->pluck('name', 'slug');
        $positionSortOrders = $positions->pluck('sort_order', 'slug');

        $usersByPosition = $user->isAdmin()
            ? JobPosition::where('group_id', $user->group_id)
                ->where('is_active', true)
                ->with(['users' => fn ($q) => $q->select('users.id', 'users.name', 'users.email')->orderBy('users.name')])
                ->get()
                ->mapWithKeys(fn ($pos) => [
                    $pos->slug => $pos->users->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])->values(),
                ])
            : collect();

        return view('processes.index', [
            'cardView'            => false,
            'showAnnexes'         => $showAnnexes,
            'companiesWithCounts' => collect(),
            'regulations'         => $regulations,
            'processTypes'        => $processTypes,
            'companies'           => $companies,
            'selectedCompanyId'   => $selectedCompanyId,
            'documentTypes'       => Regulation::DOCUMENT_TYPES,
            'pendingApprovalIds'  => $pendingApprovalIds,
            'globalSearch'        => $globalSearch,
            'statusFilter'        => $statusFilter,
            'dueSoonCount'        => $dueSoonCount,
            'usersByPosition'     => $usersByPosition,
            'positionLabels'      => $positionLabels,
            'positionSortOrders'  => $positionSortOrders,
            'flowDefinitions'     => ApprovalFlowService::getAllFlows(),
        ]);
    }

    public function create(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin() || $user->isOperative(), 403);

        session()->forget(self::AI_DRAFT_SESSION_KEY); // empezar limpio; evita confusión con una vista previa abandonada

        $selectedCompanyId = $user->picksProcessCompany()
            ? ($request->filled('company_id') ? (int) $request->company_id : null)
            : (int) $user->company_id;

        // Con una lista de empresas, solo puede abrir las suyas (más DIRECCIÓN si es Consejo).
        abort_if($selectedCompanyId && $user->hasProcessCompanyList()
            && ! in_array($selectedCompanyId, $user->accessibleCompanyIds(), true), 403);

        $companies = $user->hasGroupScope()
            ? Company::where('group_id', $user->group_id)->where('show_in_processes', true)->where('otras', false)->orderByRaw(Company::PROCESOS_NAME_SQL)->get()
            : ($user->hasProcessCompanyList()
                ? Company::whereIn('id', $user->accessibleCompanyIds())->where('show_in_processes', true)->where('otras', false)->orderByRaw(Company::PROCESOS_NAME_SQL)->get()
                : collect());

        $processTypes = ProcessType::where('group_id', $user->group_id)
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->get();

        return view('processes.create', [
            'companies'         => $companies,
            'selectedCompanyId' => $selectedCompanyId,
            'processTypes'      => $processTypes,
            'documentTypes'     => Regulation::DOCUMENT_TYPES,
            'impactLevels'      => Regulation::IMPACT_LEVELS,
        ]);
    }

    public function show(Regulation $regulation)
    {
        $user = auth()->user();

        // Acceso: empresa propia, aprobación pendiente asignada, o documento compartido directamente
        $pendingApprovalForUser = $this->flowService->getPendingApprovalForUser($regulation, $user->id);
        $hasShare = RegulationShare::where('regulation_id', $regulation->id)
            ->where('user_id', $user->id)
            ->exists();
        // También quien está mencionado (@persona) en la versión vigente: le sale en Mis documentos.
        abort_unless(
            $user->canAccessCompany($regulation->company) || $pendingApprovalForUser !== null || $hasShare
                || (bool) $regulation->currentVersion?->mentionsUser($user),
            403
        );

        $regulation->load(['processType', 'company', 'currentVersion', 'creator']);

        $versionHistory = $regulation->versions()->with('uploader')->get();

        $currentVersion = $versionHistory->firstWhere('is_current', true);

        // Proceso confidencial: solo se puede asignar o compartir a quien lo puede ver.
        $restricted = $regulation->isRestricted();
        $canSee = fn (User $u) => ! $restricted || $u->canSeeRestrictedProcesses();

        $users = User::where('group_id', $regulation->group_id)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', ['admin', 'operative']))
            ->orderBy('name')
            ->get(['id', 'name', 'role_id', 'module_access'])
            ->filter($canSee)
            ->values();

        $positions = JobPosition::where('group_id', $regulation->group_id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $positionLabels     = $positions->pluck('name', 'slug');
        $positionSortOrders = $positions->pluck('sort_order', 'slug');

        $usersByPosition = $user->isProcessAdmin()
            ? JobPosition::where('group_id', $regulation->group_id)
                ->where('is_active', true)
                ->with(['users' => fn ($q) => $q->select('users.id', 'users.name', 'users.email')->orderBy('users.name')])
                ->get()
                ->mapWithKeys(fn ($pos) => [
                    $pos->slug => $pos->users->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])->values(),
                ])
            : collect();

        $shareRecipients = \App\Models\RegulationShare::with(['recipient', 'sender'])
            ->where('regulation_id', $regulation->id)
            ->orderByDesc('sent_at')
            ->get();

        $shareableUsers = $regulation->approval_status === 'approved'
            ? User::where('group_id', $regulation->group_id)
                ->where('id', '!=', $user->id)
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role_id', 'module_access'])
                ->filter($canSee)
                ->map(fn (User $u) => $u->only(['id', 'name', 'email']))
                ->values()
            : collect();

        // Lock info for the edit button
        $editLock = $this->buildEditLock($currentVersion, $user);

        return view('processes.show', [
            'regulation'             => $regulation,
            'versionHistory'         => $versionHistory,
            'currentVersion'         => $currentVersion,
            'users'                  => $users,
            'documentTypes'          => Regulation::DOCUMENT_TYPES,
            'pendingApprovalForUser' => $pendingApprovalForUser,
            'usersByPosition'        => $usersByPosition,
            'positionLabels'         => $positionLabels,
            'positionSortOrders'     => $positionSortOrders,
            'flowDefinitions'        => ApprovalFlowService::getAllFlows($regulation->isRestricted()),
            'shareRecipients'        => $shareRecipients,
            'shareableUsers'         => $shareableUsers,
            'editLock'               => $editLock,
        ]);
    }

    public function flowView(Regulation $regulation)
    {
        $user = auth()->user();

        $pendingApprovalForUser = $this->flowService->getPendingApprovalForUser($regulation, $user->id);
        abort_unless(
            $user->canAccessCompany($regulation->company) || $pendingApprovalForUser !== null,
            403
        );
        abort_unless($regulation->impact_level, 404);

        $regulation->load(['processType', 'company', 'changeEvidences.uploader']);

        $approvals = $regulation->approvals()
            ->with(['user', 'jobPosition'])
            ->orderBy('step_number')
            ->orderBy('id')
            ->get()
            ->groupBy('step_number');

        $currentVersion = $regulation->versions()->where('is_current', true)->first();
        $editLock       = $this->buildEditLock($currentVersion, $user);

        return view('processes.flow', compact('regulation', 'approvals', 'pendingApprovalForUser', 'currentVersion', 'editLock'));
    }

    /**
     * Mismo criterio usado por show() y flowView() para decidir si el botón "Editar" de la
     * versión actual debe estar habilitado, bloqueado por otro usuario, o retomando un borrador.
     */
    private function buildEditLock(?RegulationVersion $currentVersion, User $user): ?array
    {
        if (! $currentVersion || ! $currentVersion->editing_by || ! $currentVersion->editing_expires_at?->isFuture()) {
            return null;
        }

        $lockUser = User::find($currentVersion->editing_by);

        return [
            'by_me'     => $currentVersion->editing_by === $user->id,
            'user_name' => $lockUser?->name ?? 'otro usuario',
            'expires'   => $currentVersion->editing_expires_at->format('H:i'),
            'has_draft' => $currentVersion->editing_by === $user->id && $currentVersion->draft_html !== null,
            'draft_at'  => $currentVersion->draft_saved_at?->format('H:i'),
        ];
    }

    private const AI_DRAFT_SESSION_KEY = 'ai_procedure_draft';

    private function wizardValidationRules(): array
    {
        return [
            'company_id'                  => ['required', 'exists:companies,id'],
            'process_type_id'             => ['required', 'exists:process_types,id'],
            'document_type'               => ['required', 'string', 'in:' . implode(',', Regulation::DOCUMENT_TYPES)],
            'is_annex'                    => ['sometimes', 'boolean'],
            'impact_level'                => ['nullable', 'string', 'in:' . implode(',', array_keys(Regulation::IMPACT_LEVELS))],
            'evaluation_impact'           => ['nullable', 'string', 'in:' . implode(',', array_keys(Regulation::EVALUATION_IMPACTS))],
            'nombre'                      => ['required', 'string', 'max:255'],
            'codigo'                      => ['nullable', 'string', 'max:50'],
            'quien_elabora'               => ['required', 'string', 'max:255'],
            'quien_aprueba'               => ['required', 'string', 'max:255'],
            'fecha_vigencia'              => ['required', 'date'],
            'motivo_creacion'             => ['required', 'string'],
            'problema_resuelve'           => ['required', 'string'],
            'resultado_esperado'          => ['required', 'string'],
            'areas_aplica'                => ['required', 'string'],
            'fuera_alcance'               => ['required', 'string'],
            'indicador_proceso'           => ['required', 'string'],
            'indicador_resultado'         => ['required', 'string'],
            'meta_valor'                  => ['required', 'string', 'max:2000'],
            'frecuencia_medicion'         => ['required', 'string', 'max:2000'],
            'que_detona'                  => ['required', 'string'],
            'lista_actividades'           => ['required', 'string'],
            'areas_ejecutan'              => ['required', 'string'],
            'decisiones_control'          => ['required', 'string'],
            'documentos_usados'           => ['required', 'string'],
            'resultado_entregable'        => ['required', 'string'],
            'areas_roles_mapa'            => ['required', 'string', 'max:2000'],
            'procedimientos_relacionados' => ['required', 'string'],
            'proveedores_clientes'        => ['required', 'string'],
            'terminos_abreviaturas'       => ['required', 'string'],
            'riesgos_errores'             => ['required', 'string'],
            'requerimientos_normativos'   => ['required', 'string'],
        ];
    }

    /**
     * Paso 1: valida el wizard, genera el procedimiento con IA y lo deja en sesión
     * (todavía no se crea nada en BD) para mostrarlo en la vista previa.
     */
    public function previewGenerate(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin() || $user->isOperative(), 403);

        $request->merge(['codigo' => Regulation::normalizeCode($request->input('codigo'))]);
        $data = $request->validateWithBag('createRegulation', $this->wizardValidationRules());

        // El wizard solo muestra el aviso general ("ai") de arriba — ahí va también el del código.
        if (Regulation::codeTaken($user->group_id, $data['codigo'])) {
            return back()->withInput()->withErrors(['ai' => Regulation::CODE_TAKEN_MESSAGE . " ({$data['codigo']})"]);
        }

        $company = Company::findOrFail($data['company_id']);
        abort_unless($user->canAccessCompany($company), 403);

        $wizardDetails = collect($data)
            ->except(['company_id', 'process_type_id', 'document_type', 'is_annex', 'nombre', 'codigo', 'impact_level', 'evaluation_impact'])
            ->toArray();

        try {
            set_time_limit(240); // la generación con IA puede tardar 1-3 minutos según el modelo
            $ai = app(AiProcedureGenerationService::class)->generate(
                $wizardDetails,
                companyName: $company->procesos_name,
                documentName: Str::upper($data['nombre']),
                documentCode: $data['codigo'] ? Str::upper($data['codigo']) : ''
            );
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->withErrors([
                'ai' => 'No se pudo generar el documento con IA: ' . $e->getMessage(),
            ]);
        }

        session([self::AI_DRAFT_SESSION_KEY => [
            'mode'          => 'create',
            'regulation_id' => null,
            'meta'          => $data,
            'wizard'        => $wizardDetails,
            'ai'            => $ai,
            'revisions'     => 0,
            'company_name'  => $company->procesos_name,
        ]]);

        return redirect()->route('processes.preview.show');
    }

    /**
     * Paso 2: muestra el documento generado (o su última revisión) para que el
     * usuario decida si lo acepta o pide cambios, antes de tocar nada en BD.
     */
    public function previewShow()
    {
        $user = auth()->user();
        $draft = session(self::AI_DRAFT_SESSION_KEY);

        if (! $draft) {
            return redirect()->route('processes.create')
                ->with('error', 'No hay una vista previa activa. Genera un procedimiento desde el wizard primero.');
        }

        $isEdit = ($draft['mode'] ?? 'create') === 'edit';
        $regulation = $isEdit ? Regulation::findOrFail($draft['regulation_id']) : null;
        $company = $isEdit ? $regulation->company : Company::findOrFail($draft['meta']['company_id']);

        abort_unless($user->canAccessCompany($company), 403);

        // Mismo número que verá renderHtmlToDocx() al confirmar — así el encabezado de la
        // vista previa (ver abajo) muestra la versión real, no un valor a adivinar.
        $headerVersion = $isEdit
            ? sprintf('%02d', ($regulation->versions()->max('version_number') ?? 0) + 1)
            : '01';

        return view('processes.preview', [
            'draft'         => $draft,
            'company'       => $company,
            'headerVersion' => $headerVersion,
        ]);
    }

    /**
     * Pide a la IA que ajuste el resultado actual según el feedback del usuario,
     * y actualiza la vista previa (sigue sin crear nada en BD).
     */
    public function previewRevise(Request $request)
    {
        $draft = session(self::AI_DRAFT_SESSION_KEY);
        abort_unless($draft, 404);

        $data = $request->validate([
            'feedback' => ['required', 'string', 'max:2000'],
        ]);

        try {
            set_time_limit(240);
            $ai = app(AiProcedureGenerationService::class)->generate(
                $draft['wizard'],
                $draft['ai'],
                $data['feedback'],
                companyName: $draft['company_name'] ?? '',
                documentName: Str::upper($draft['meta']['nombre'] ?? ''),
                documentCode: ($draft['meta']['codigo'] ?? null) ? Str::upper($draft['meta']['codigo']) : ''
            );
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors([
                'ai' => 'No se pudieron aplicar los cambios: ' . $e->getMessage(),
            ]);
        }

        $draft['ai'] = $ai;
        $draft['revisions'] = ($draft['revisions'] ?? 0) + 1;
        session([self::AI_DRAFT_SESSION_KEY => $draft]);

        return redirect()->route('processes.preview.show');
    }

    /**
     * Descarta la vista previa sin crear/modificar nada, y regresa al wizard
     * correspondiente (crear en blanco, o editar con los datos originales).
     */
    public function previewCancel()
    {
        $draft = session(self::AI_DRAFT_SESSION_KEY);
        session()->forget(self::AI_DRAFT_SESSION_KEY);

        if (($draft['mode'] ?? null) === 'edit' && ($draft['regulation_id'] ?? null)) {
            return redirect()->route('processes.edit', $draft['regulation_id']);
        }

        return redirect()->route('processes.create');
    }

    /**
     * Paso 3: el usuario aceptó el documento. Crea el Regulation (modo "create") o
     * actualiza uno existente y le agrega una nueva versión (modo "edit").
     */
    public function previewConfirm()
    {
        $user = auth()->user();
        abort_unless($user->isAdmin() || $user->isOperative(), 403);

        $draft = session(self::AI_DRAFT_SESSION_KEY);
        abort_unless($draft, 404);

        // Mientras se revisaba la vista previa otro proceso pudo tomar el mismo código — se avisa
        // sin perder el borrador.
        $isEdit = ($draft['mode'] ?? 'create') === 'edit';
        $code = $draft['meta']['codigo'] ?? null;
        if (Regulation::codeTaken($user->group_id, $code, $isEdit ? $draft['regulation_id'] : null)) {
            return redirect()->route('processes.preview.show')->withErrors([
                'ai' => 'Ya existe otro proceso con el código ' . Regulation::normalizeCode($code) . '. Cancela y corrige el código en el formulario.',
            ]);
        }

        $response = ($draft['mode'] ?? 'create') === 'edit'
            ? $this->confirmEditDraft($draft, $user)
            : $this->confirmCreateDraft($draft, $user);

        session()->forget(self::AI_DRAFT_SESSION_KEY);

        return $response;
    }

    private function confirmCreateDraft(array $draft, $user)
    {
        $data = $draft['meta'];
        $ai = $draft['ai'];

        $company = Company::findOrFail($data['company_id']);
        abort_unless($user->canAccessCompany($company), 403);

        $regulation = DB::transaction(function () use ($data, $company, $user, $ai) {
            $regulation = Regulation::create([
                'group_id'        => $user->group_id,
                'company_id'      => $company->id,
                'process_type_id' => $data['process_type_id'],
                'document_type'   => $data['document_type'],
                'is_annex'        => $data['is_annex'] ?? false,
                'code'            => $data['codigo'] ? Str::upper($data['codigo']) : null,
                'name'            => Str::upper($data['nombre']),
                'details'         => $this->mergeWizardMetaIntoDetails($ai['details'], $data),
                'is_active'       => true,
                'created_by'      => $user->id,
                'impact_level'    => null,
                // Igual que en el listado: solo un admin define el impacto para evaluación.
                'evaluation_impact' => $user->isAdmin() ? ($data['evaluation_impact'] ?? null) : null,
                'approval_status' => null,
            ]);

            // Quien crea el reglamento queda como responsable automáticamente — puede editarlo
            // aunque sea operativo. Un admin puede reasignar responsables desde "Info básica".
            $regulation->responsables()->attach($user->id);

            // Se vuelve a sanear aunque generate() ya lo haga: protege borradores que quedaron
            // en sesión desde antes de un ajuste al saneador (como este documento pendiente de confirmar).
            $sanitizedHtml = app(AiProcedureGenerationService::class)->sanitizeHtmlForWord($ai['documento_html']);
            $tmpDocx = $this->renderHtmlToDocx($sanitizedHtml, [
                'nombre'         => Str::upper($data['nombre']),
                'codigo'         => $data['codigo'] ? Str::upper($data['codigo']) : null,
                'version'        => '01',
                'quien_elabora'  => $data['quien_elabora'],
                'quien_aprueba'  => $data['quien_aprueba'],
                'fecha_vigencia' => $data['fecha_vigencia'],
            ], $data['is_annex'] ?? false);
            $storagePath = "regulations/{$company->id}/{$regulation->id}/versions/procedimiento_v1.docx";
            Storage::disk('private')->put($storagePath, file_get_contents($tmpDocx));
            @unlink($tmpDocx);

            RegulationVersion::create([
                'regulation_id'      => $regulation->id,
                'version_number'     => 1,
                'change_description' => 'Versión inicial redactada con IA a partir del wizard',
                'body_html'          => $sanitizedHtml,
                'responsible_name'   => $data['quien_elabora'],
                'file_path'          => $storagePath,
                'original_name'      => $this->aiDocxName($data['nombre'], 1),
                'disk'               => 'private',
                'mime_type'          => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'issued_at'          => now()->toDateString(),
                // La vigencia real (1 año) se asigna sola al aprobarse — ver
                // ApprovalFlowService::processApproval(). fecha_vigencia del wizard es solo la
                // fecha de elaboración, ya no alimenta valid_until.
                'valid_until'        => null,
                'is_current'         => true,
                'uploaded_by'        => $user->id,
            ]);

            return $regulation;
        });

        return redirect()
            ->route('processes.show', $regulation)
            ->with('success', 'Documento creado y redactado con IA. Asigna el flujo de aprobación desde la tabla de documentos.');
    }

    private function confirmEditDraft(array $draft, $user)
    {
        $regulation = Regulation::findOrFail($draft['regulation_id']);
        abort_unless($regulation->isEditableBy($user), 403);

        $data = $draft['meta'];
        $ai = $draft['ai'];
        $oldDetails = $draft['old_details'] ?? [];
        $newDetails = $this->mergeWizardMetaIntoDetails($ai['details'], $data);

        // Se vuelve a sanear aunque generate() ya lo haga: protege borradores que quedaron en
        // sesión desde antes de un ajuste al saneador (como este documento pendiente de confirmar).
        // El documento se guarda tal cual lo entregó la IA — el "qué cambió" para quien aprueba se
        // calcula aparte, sección por sección, al mostrar el flujo de aprobación (ver
        // RegulationChangeDiffService), comparando esta versión contra la anterior en el momento de
        // mostrarla, sin alterar el contenido guardado.
        $finalHtml = app(AiProcedureGenerationService::class)->sanitizeHtmlForWord($ai['documento_html']);

        DB::transaction(function () use ($regulation, $data, $user, $ai, $oldDetails, $newDetails, $finalHtml) {
            // Se conserva la vigencia de la versión que se reemplaza — si esta edición no dispara
            // un nuevo ciclo de aprobación (ver setFlow()), no tiene caso dejar la nueva versión
            // sin vigencia; y si sí dispara uno nuevo, ApprovalFlowService la vuelve a asignar
            // (1 año) en cuanto se apruebe, sobrescribiendo este valor de todos modos.
            $previousValidUntil = $regulation->currentVersion?->valid_until;

            $regulation->update([
                'process_type_id'  => $data['process_type_id'],
                'document_type'    => $data['document_type'] ?? null,
                'is_annex'         => $data['is_annex'] ?? false,
                // El wizard es una de las dos formas sancionadas de "actualizar" un documento
                // antiguo (la otra es subir una versión nueva, ver RegulationVersionController::store) —
                // a partir de aquí deja de estar bloqueado.
                'is_legacy'        => false,
                'code'             => $data['codigo'] ? Str::upper($data['codigo']) : null,
                'name'             => Str::upper($data['nombre']),
                'previous_details' => $oldDetails ?: null,
                'details'          => $newDetails,
            ]);

            $regulation->versions()->where('is_current', true)->update(['is_current' => false]);
            $next = ($regulation->versions()->max('version_number') ?? 0) + 1;

            $tmpDocx = $this->renderHtmlToDocx($finalHtml, [
                'nombre'         => Str::upper($data['nombre']),
                'codigo'         => $data['codigo'] ? Str::upper($data['codigo']) : null,
                'version'        => sprintf('%02d', $next),
                'quien_elabora'  => $data['quien_elabora'],
                'quien_aprueba'  => $data['quien_aprueba'],
                'fecha_vigencia' => $data['fecha_vigencia'],
            ], $data['is_annex'] ?? false);
            $storagePath = "regulations/{$regulation->company_id}/{$regulation->id}/versions/procedimiento_v{$next}.docx";
            Storage::disk('private')->put($storagePath, file_get_contents($tmpDocx));
            @unlink($tmpDocx);

            RegulationVersion::create([
                'regulation_id'      => $regulation->id,
                'version_number'     => $next,
                'change_description' => 'Actualizado con IA a partir del wizard de edición',
                'body_html'          => $finalHtml,
                'responsible_name'   => $data['quien_elabora'],
                'file_path'          => $storagePath,
                'original_name'      => $this->aiDocxName($data['nombre'], $next),
                'disk'               => 'private',
                'mime_type'          => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'issued_at'          => now()->toDateString(),
                'valid_until'        => $previousValidUntil,
                'is_current'         => true,
                'uploaded_by'        => $user->id,
            ]);
        });

        // Todo cambio reinicia el flujo: queda sin flujo y se avisa a los admins para reasignarlo
        // (mismo criterio en todos los caminos de edición).
        $this->flowService->restartAfterChange($regulation, $user);

        return $this->afterChangeRedirect($regulation, $user, 'Documento actualizado y redactado con IA.');
    }

    /** Ver RegulationVersionController::afterChangeRedirect(). */
    private function afterChangeRedirect(Regulation $regulation, User $user, string $message)
    {
        if ($user->isProcessAdmin()) {
            return redirect()
                ->route('processes.show', ['regulation' => $regulation->id, 'review_flow' => 1])
                ->with('success', $message . ' El flujo se reinició: asígnalo de nuevo.');
        }

        return redirect()
            ->route('processes.show', $regulation)
            ->with('success', $message . ' El flujo se reinició y se avisó a los administradores para que lo asignen.');
    }

    /**
     * El schema de salida de la IA solo cubre los 20 campos de AiProcedureGenerationService::DETAIL_FIELDS.
     * quien_elabora/quien_aprueba/fecha_vigencia/motivo_creacion viven también dentro de "details" (igual
     * que antes de la integración con IA) pero no pasan por la IA — hay que devolverlos al guardar, o se pierden.
     */
    private function mergeWizardMetaIntoDetails(array $aiDetails, array $wizardMeta): array
    {
        return array_merge($aiDetails, [
            'quien_elabora'   => $wizardMeta['quien_elabora'],
            'quien_aprueba'   => $wizardMeta['quien_aprueba'],
            'fecha_vigencia'  => $wizardMeta['fecha_vigencia'],
            'motivo_creacion' => $wizardMeta['motivo_creacion'],
        ]);
    }

    /**
     * Nombre con el que se ve y se descarga el .docx redactado con IA: el nombre del proceso, no
     * uno genérico. Sin los caracteres que Windows no acepta en un nombre de archivo. Mismo sufijo
     * _vN que usa el editor en línea (RegulationVersionController::saveEdit()) para las siguientes.
     */
    private function aiDocxName(string $nombre, int $version): string
    {
        $base = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]/u', '', Str::upper($nombre))));
        $base = rtrim(Str::limit($base, 150, ''), ' .') ?: 'PROCEDIMIENTO';

        return "{$base}_v{$version}.docx";
    }

    /**
     * @param  array{nombre: string, codigo: ?string, version: int|string, quien_elabora: ?string, quien_aprueba: ?string, fecha_vigencia: ?string}  $headerMeta
     */
    private function renderHtmlToDocx(string $html, array $headerMeta, bool $isAnnex = false): string
    {
        // Fijo en código, igual que el encabezado: la tipografía base del documento no debe
        // depender de que la IA la respete siempre — el estilo inline que sí ponga la IA
        // (ej. <p style="color:#1A428A;">) sigue aplicando encima de este default.
        \PhpOffice\PhpWord\Settings::setDefaultFontName('Arial');
        \PhpOffice\PhpWord\Settings::setDefaultFontSize(11);

        $phpWord = new PhpWord();
        $section = $phpWord->addSection([
            'paperSize'    => 'Letter',
            'marginTop'    => 2000,
            'marginBottom' => 1440,
            'marginLeft'   => 1440,
            'marginRight'  => 1440,
            'headerHeight' => 1300,
        ]);
        // Un anexo no es un procedimiento en sí — no lleva la tabla de encabezado formal
        // "PROCEDIMIENTO / CÓDIGO / VERSIÓN", que es para reglamentos/procesos reales.
        if (! $isAnnex) {
            app(RegulationDocxHeaderBuilder::class)->apply($section, $headerMeta);
        }
        app(RegulationDocxBodyBuilder::class)->apply($section, $html);

        $tmp = tempnam(sys_get_temp_dir(), 'ai_procedure_docx_');
        IOFactory::createWriter($phpWord, 'Word2007')->save($tmp);

        return $tmp;
    }

    public function cargar(Request $request)
    {
        $user = auth()->user();
        // Cargar un documento por archivo — solo admins; crear vía wizard de IA sigue abierto a operativos.
        abort_unless($user->isAdmin(), 403);

        $selectedCompanyId = $user->picksProcessCompany()
            ? ($request->filled('company_id') ? (int) $request->company_id : null)
            : (int) $user->company_id;

        // Con una lista de empresas, solo puede abrir las suyas (más DIRECCIÓN si es Consejo).
        abort_if($selectedCompanyId && $user->hasProcessCompanyList()
            && ! in_array($selectedCompanyId, $user->accessibleCompanyIds(), true), 403);

        $companies = $user->hasGroupScope()
            ? Company::where('group_id', $user->group_id)->where('show_in_processes', true)->where('otras', false)->orderByRaw(Company::PROCESOS_NAME_SQL)->get()
            : ($user->hasProcessCompanyList()
                ? Company::whereIn('id', $user->accessibleCompanyIds())->where('show_in_processes', true)->where('otras', false)->orderByRaw(Company::PROCESOS_NAME_SQL)->get()
                : collect());

        $processTypes = ProcessType::where('group_id', $user->group_id)
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->get();

        return view('processes.cargar', [
            // Desde la pestaña Anexos se carga un anexo; desde Procesos, un proceso. Ya no se
            // pregunta en el formulario.
            'isAnnex'           => $request->boolean('anexo'),
            'companies'         => $companies,
            'selectedCompanyId' => $selectedCompanyId,
            'processTypes'      => $processTypes,
            'documentTypes'     => Regulation::DOCUMENT_TYPES,
            // Si la carga regresó con errores, se conserva el desactualizado que se iba a reemplazar.
            'replacing'         => $request->old('replaces_id')
                ? $this->manageableRegulations($user, [(int) $request->old('replaces_id')])
                    ->with('company:id,name,process_name')
                    ->where('approval_status', 'outdated')->whereNull('obsoleted_at')
                    ->first(['id', 'code', 'name', 'company_id'])
                : null,
        ]);
    }

    /**
     * Buscador de "Reemplaza a un desactualizado" en Cargar: desactualizados (no enviados a
     * Obsoleto) de las empresas del admin cuyo código contiene lo escrito.
     */
    public function searchOutdated(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin(), 403);

        $term = Regulation::normalizeCode($request->query('q'));
        if ($term === null || mb_strlen($term) < 2) {
            return response()->json([]);
        }

        $query = Regulation::with(['company:id,name,process_name', 'processType:id,name'])
            ->where('group_id', $user->group_id)
            ->where('is_active', true)
            ->where('approval_status', 'outdated')
            ->whereNull('obsoleted_at')
            ->where('is_annex', $request->boolean('anexo'))
            ->where('code', 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%');

        if ($user->hasProcessCompanyList() || $user->hasCompanyScope()) {
            $query->whereIn('company_id', $user->accessibleCompanyIds());
        }

        return response()->json($query->orderBy('code')->limit(15)->get()->map(fn (Regulation $r) => [
            'id'              => $r->id,
            'code'            => $r->code,
            'name'            => $r->name,
            'company_id'      => $r->company_id,
            'company'         => $r->company?->procesos_name,
            'process_type_id' => $r->process_type_id,
            'process_type'    => $r->processType?->name,
            'document_type'   => $r->document_type,
            'evaluation_impact' => $r->evaluation_impact,
            'quien_elabora'   => $r->details['quien_elabora'] ?? '',
            'quien_aprueba'   => $r->details['quien_aprueba'] ?? '',
        ]));
    }

    public function storeCargar(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin(), 403);

        // "Reemplaza a un desactualizado": la versión nueva entra en la misma empresa (aprobada o a
        // flujo, igual que cualquier carga) y el desactualizado se va a Obsoleto. Solo
        // desactualizados — cualquier otro documento se actualiza desde su propia pantalla.
        $replaced = null;
        if ($request->filled('replaces_id')) {
            $replaced = $this->manageableRegulations($user, [(int) $request->replaces_id])
                ->whereNull('obsoleted_at')
                ->where('approval_status', 'outdated')
                ->first();

            if (! $replaced) {
                return back()->withInput()->withErrors([
                    'replaces_id' => 'El documento a reemplazar ya no está disponible o ya no está desactualizado.',
                ]);
            }

            $request->merge([
                'company_id'    => $replaced->company_id,
                'is_annex'      => $replaced->is_annex ? 1 : 0,
            ]);
        }

        $request->merge(['codigo' => Regulation::normalizeCode($request->input('codigo'))]);

        $data = $request->validate([
            'company_id'       => ['required', 'exists:companies,id'],
            'process_type_id'  => ['required', 'exists:process_types,id'],
            'document_type'    => ['required', 'string', 'in:' . implode(',', Regulation::DOCUMENT_TYPES)],
            'is_annex'         => ['sometimes', 'boolean'],
            // Define cada cuánto se audita el proceso: obligatorio al cargar uno (un anexo no se audita solo).
            'evaluation_impact' => [$request->boolean('is_annex') ? 'nullable' : 'required', 'string', 'in:' . implode(',', array_keys(Regulation::EVALUATION_IMPACTS))],
            'nombre'           => ['required', 'string', 'max:255'],
            // El desactualizado que se reemplaza se va a Obsoleto: su código queda libre para la versión nueva.
            'codigo'           => ['required', 'string', 'max:50', Regulation::uniqueCodeRule($user->group_id, $replaced?->id)],
            'quien_elabora'    => ['required', 'string', 'max:255'],
            'quien_aprueba'    => ['required', 'string', 'max:255'],
            // "mimes" valida por el tipo de archivo detectado por el servidor (fileinfo/magic), no
            // por la extensión — y en este entorno (Windows/XAMPP) los formatos de Office modernos
            // (.docx/.xlsx/.pptx, que internamente son un ZIP) se detectan genéricamente como
            // "application/zip" en vez de su tipo específico, así que "mimes" los rechazaba aunque
            // el archivo fuera válido (confirmado reproduciendo el mismo rechazo con un .pptx real).
            // "extensions" valida solo la extensión del archivo, que es justo lo que el usuario ve.
            'file'             => ['required', 'file', 'max:10240', 'extensions:pdf,doc,docx,xls,xlsx,ppt,pptx'],
            'issued_at'        => ['nullable', 'date'],
            // Un documento que entra a flujo de aprobación todavía no tiene vigencia real — se le
            // asigna hasta que se apruebe (ver ApprovalFlowService::processApproval()), igual que
            // cualquier otro reglamento nuevo. Solo es obligatoria si ya viene aprobado.
            'approval_mode'    => ['required', 'in:approved,flow'],
            'valid_until'      => ['required_if:approval_mode,approved', 'nullable', 'date', 'after_or_equal:issued_at'],
        ], [
            'codigo.unique'              => Regulation::CODE_TAKEN_MESSAGE,
            'evaluation_impact.required' => 'Elige el nivel de impacto: define cada cuánto se audita el proceso.',
        ]);

        $company = Company::findOrFail($data['company_id']);
        abort_unless($user->canAccessCompany($company), 403);

        $sendToFlow = $data['approval_mode'] === 'flow';

        $regulation = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $request, $company, $user, $replaced) {
            // Primero a Obsoleto: así su código deja de contar para el índice único antes de crear la nueva.
            $replaced?->update(['obsoleted_at' => now(), 'obsoleted_by' => $user->id]);

            $details = [
                'quien_elabora' => $data['quien_elabora'],
                'quien_aprueba' => $data['quien_aprueba'],
                // "fecha_vigencia" es la fecha de ELABORACIÓN (así se muestra en Info básica y en el
                // encabezado), no el vencimiento: antes se guardaba aquí valid_until por error.
                'fecha_vigencia' => $data['issued_at'] ?? now()->toDateString(),
            ];

            // Mismo estado "sin flujo" con el que confirmCreateDraft() crea cualquier reglamento
            // nuevo del wizard: sin elegir nivel de impacto aquí (para no agregarle un paso extra
            // a la carga), queda pendiente de asignar flujo desde la tabla de procedimientos —
            // mismo botón "Asignar flujo" que ya usan los reglamentos creados con IA.
            $regulation = Regulation::create([
                'group_id'        => $user->group_id,
                'company_id'      => $company->id,
                'process_type_id' => $data['process_type_id'],
                'document_type'   => $data['document_type'],
                'is_annex'        => $data['is_annex'] ?? false,
                'code'            => $data['codigo'],
                'name'            => Str::upper($data['nombre']),
                'details'         => $details,
                'is_active'       => true,
                'created_by'      => $user->id,
                'impact_level'    => null,
                'evaluation_impact' => $data['evaluation_impact'] ?? null,
                'approval_status' => $data['approval_mode'] === 'approved' ? 'approved' : null,
            ]);

            $regulation->responsables()->attach($user->id);

            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $path = $file->store(
                    "regulations/{$regulation->company_id}/{$regulation->id}/versions",
                    'private'
                );

                \App\Models\RegulationVersion::create([
                    'regulation_id'      => $regulation->id,
                    'version_number'     => 1,
                    'change_description' => 'Versión inicial cargada',
                    'responsible_name'   => $data['quien_aprueba'],
                    'file_path'          => $path,
                    'original_name'      => $file->getClientOriginalName(),
                    'disk'               => 'private',
                    'mime_type'          => $file->getMimeType(),
                    'issued_at'          => $data['issued_at'] ?? now()->toDateString(),
                    'valid_until'        => $data['valid_until'] ?? null,
                    'is_current'         => true,
                    'uploaded_by'        => $user->id,
                ]);
            }

            $replaced?->update(['replaced_by_id' => $regulation->id]);

            return $regulation;
        });

        if ($replaced) {
            return redirect()
                ->route('processes.show', $regulation)
                ->with('success', ($sendToFlow
                    ? 'Versión nueva cargada. Asigna el flujo de aprobación desde la tabla de documentos.'
                    : 'Versión nueva cargada y aprobada.') . " «{$replaced->name}» se envió a Obsoleto.");
        }

        return redirect()
            ->route('processes.show', $regulation)
            ->with('success', $sendToFlow
                ? ($regulation->is_annex ? 'Anexo' : 'Reglamento') . ' cargado correctamente. Asigna el flujo de aprobación desde la tabla de documentos.'
                : ($regulation->is_annex ? 'Anexo' : 'Reglamento') . ' cargado correctamente y marcado como aprobado.');
    }

    public function edit(Regulation $regulation)
    {
        $user = auth()->user();
        abort_unless($regulation->isEditableBy($user), 403);

        $regulation->load(['processType', 'company']);

        $processTypes = ProcessType::where('group_id', $user->group_id)
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->get();

        return view('processes.edit', [
            'regulation'    => $regulation,
            'processTypes'  => $processTypes,
            'documentTypes' => Regulation::DOCUMENT_TYPES,
        ]);
    }

    private function editWizardValidationRules(): array
    {
        return [
            'process_type_id'             => ['required', 'exists:process_types,id'],
            'document_type'               => ['nullable', 'string', 'in:' . implode(',', Regulation::DOCUMENT_TYPES)],
            'is_annex'                    => ['sometimes', 'boolean'],
            'codigo'                      => ['nullable', 'string', 'max:50'],
            'nombre'                      => ['required', 'string', 'max:255'],
            'quien_elabora'               => ['required', 'string', 'max:255'],
            'quien_aprueba'               => ['required', 'string', 'max:255'],
            'fecha_vigencia'              => ['required', 'date'],
            'motivo_creacion'             => ['required', 'string'],
            'problema_resuelve'           => ['required', 'string'],
            'resultado_esperado'          => ['required', 'string'],
            'areas_aplica'                => ['required', 'string'],
            'fuera_alcance'               => ['required', 'string'],
            'indicador_proceso'           => ['required', 'string'],
            'indicador_resultado'         => ['required', 'string'],
            'meta_valor'                  => ['required', 'string', 'max:2000'],
            'frecuencia_medicion'         => ['required', 'string', 'max:2000'],
            'que_detona'                  => ['required', 'string'],
            'lista_actividades'           => ['required', 'string'],
            'areas_ejecutan'              => ['required', 'string'],
            'decisiones_control'          => ['required', 'string'],
            'documentos_usados'           => ['required', 'string'],
            'resultado_entregable'        => ['required', 'string'],
            'areas_roles_mapa'            => ['required', 'string', 'max:2000'],
            'procedimientos_relacionados' => ['required', 'string'],
            'proveedores_clientes'        => ['required', 'string'],
            'terminos_abreviaturas'       => ['required', 'string'],
            'riesgos_errores'             => ['required', 'string'],
            'requerimientos_normativos'   => ['required', 'string'],
        ];
    }

    /**
     * Paso 1 (edición): valida el wizard de edición, genera el procedimiento con IA a partir
     * de los campos editados y lo deja en sesión (el Regulation existente no se toca todavía)
     * para mostrarlo en la vista previa.
     */
    public function previewGenerateEdit(Request $request, Regulation $regulation)
    {
        $user = auth()->user();
        abort_unless($regulation->isEditableBy($user), 403);

        $request->merge(['codigo' => Regulation::normalizeCode($request->input('codigo'))]);
        $data = $request->validate($this->editWizardValidationRules());

        // El wizard solo muestra el aviso general ("ai") de arriba — ahí va también el del código.
        if (Regulation::codeTaken($regulation->group_id, $data['codigo'], $regulation->id)) {
            return back()->withInput()->withErrors(['ai' => Regulation::CODE_TAKEN_MESSAGE . " ({$data['codigo']})"]);
        }

        $wizardDetails = collect($data)
            ->except(['process_type_id', 'document_type', 'is_annex', 'codigo', 'nombre'])
            ->toArray();

        try {
            set_time_limit(240); // la generación con IA puede tardar 1-3 minutos según el modelo
            $ai = app(AiProcedureGenerationService::class)->generate(
                $wizardDetails,
                companyName: $regulation->company->procesos_name,
                documentName: Str::upper($data['nombre']),
                documentCode: $data['codigo'] ? Str::upper($data['codigo']) : ''
            );
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->withErrors([
                'ai' => 'No se pudo generar el documento con IA: ' . $e->getMessage(),
            ]);
        }

        session([self::AI_DRAFT_SESSION_KEY => [
            'mode'                => 'edit',
            'regulation_id'       => $regulation->id,
            'meta'                => $data,
            'wizard'              => $wizardDetails,
            'ai'                  => $ai,
            'revisions'           => 0,
            'company_name'        => $regulation->company->procesos_name,
            'old_details'         => $regulation->details ?? [],
            'old_flow_locked'     => $regulation->flow_locked,
            'old_process_type_id' => (int) $regulation->process_type_id,
            'old_document_type'   => $regulation->document_type ?? '',
            'old_name'            => $regulation->name ?? '',
            'old_code'            => $regulation->code ?? '',
        ]]);

        return redirect()->route('processes.preview.show');
    }

    public function setFlow(Request $request, Regulation $regulation)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin(), 403);
        abort_unless($user->canAccessCompany($regulation->company), 403);

        // Un desactualizado no entra a flujo: se reemplaza con una versión nueva o se envía a obsoleto.
        if ($regulation->approval_status === 'outdated') {
            return back()->with('error', 'Los documentos desactualizados no se envían a flujo de aprobación.');
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'impact_level'    =>['nullable', 'string', 'in:' . implode(',', array_keys(Regulation::IMPACT_LEVELS))],
            // Las personas por puesto son opcionales: un puesto sin nadie asignado toma a todos
            // los usuarios de ese puesto (ver ApprovalFlowService::resolveStepUsers()).
            'users'           => ['nullable', 'array'],
            'users.*'         => ['nullable', 'array'],
            'users.*.*'       => ['nullable', 'integer', 'exists:users,id'],
            'change_summary'  => ['nullable', 'file', 'mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png', 'max:20480'],
        ] + Regulation::changeEvidenceRules(), [
            'change_summary.mimes' => 'La síntesis de cambios debe ser PDF, Word, Excel o imagen (JPG/PNG).',
            'change_summary.max'   => 'La síntesis de cambios no puede pesar más de 20 MB.',
        ] + Regulation::changeEvidenceMessages());

        // Los modales del flujo no muestran errores por campo — se avisa con el mensaje general
        // de la página, sin tocar el flujo.
        if ($validator->fails()) {
            return back()->with('error', $validator->errors()->first());
        }

        $data = $validator->validated();

        // "Aprobado (sin flujo)": solo admins (ya verificado arriba), sin correos a aprobadores.
        if ($request->boolean('direct_approval')) {
            $this->flowService->approveDirectly($regulation, $user);

            $message = 'Documento marcado como aprobado sin pasar por el flujo.';
            if (str_contains($request->headers->get('referer', ''), 'review_flow')) {
                return redirect()->route('processes.show', $regulation)->with('success', $message);
            }

            return back()->with('success', $message);
        }

        $newLevel = $data['impact_level'] ?: null;

        // Evidencias de apoyo de la síntesis: se validan contra el máximo antes de tocar el flujo.
        if ($newLevel) {
            $evidenceError = $regulation->syncChangeEvidences(
                $request->file('change_evidences', []), $data['remove_evidences'] ?? [], $user
            );
            if ($evidenceError) {
                return back()->with('error', $evidenceError);
            }
        }

        // Build userMap: slug → [id, id, ...], skip empty slots
        $userMap = [];
        foreach ($data['users'] ?? [] as $slug => $ids) {
            $clean = array_values(array_filter((array) $ids, fn ($id) => $id !== null && $id !== ''));
            if (count($clean)) {
                $userMap[$slug] = $clean;
            }
        }

        $regulation->approvals()->delete();
        $regulation->update([
            'impact_level'    => $newLevel,
            'approval_status' => $newLevel ? 'pending_review' : null,
            'flow_locked'     => (bool) $newLevel,
            'flow_user_map'   => $newLevel && count($userMap) ? $userMap : null,
            'direct_approved_by' => null,
            'direct_approved_at' => null,
        ]);

        // La síntesis se guarda antes de iniciar el flujo para que ya esté disponible cuando le
        // llegue la notificación al primer aprobador.
        if ($newLevel && $request->hasFile('change_summary')) {
            $regulation->replaceChangeSummary($request->file('change_summary'), $user);
        }

        if ($newLevel) {
            $this->flowService->initFlow($regulation, $userMap);
        }

        $message = $newLevel ? 'Flujo de aprobación confirmado e iniciado.' : 'Flujo eliminado.';

        // Si viene de la pantalla de revisión (show?review_flow=1), redirigir al show limpio
        $referer = $request->headers->get('referer', '');
        if (str_contains($referer, 'review_flow')) {
            return redirect()->route('processes.show', $regulation)->with('success', $message);
        }

        return back()->with('success', $message);
    }

    public function archive(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin(), 403);

        $ids = array_filter(array_map('intval', $request->input('regulation_ids', [])));
        abort_if(empty($ids), 422, 'Selecciona al menos un procedimiento.');

        $query = Regulation::whereIn('id', $ids)
            ->where('group_id', $user->group_id)
            ->where('is_active', true);

        if ($user->hasProcessCompanyList() || $user->hasCompanyScope()) {
            $query->whereIn('company_id', $user->accessibleCompanyIds());
        }

        $regulations = $query->get();

        foreach ($regulations as $regulation) {
            $this->flowService->cancelOpenApprovals($regulation);
            $regulation->update([
                'deleted_by'            => $user->id,
                'permanently_delete_at' => now()->addMonths(2),
            ]);
            $regulation->delete();
        }

        $count = $regulations->count();

        return back()->with('success', $count . ' ' . \Illuminate\Support\Str::plural('procedimiento', $count) . ' enviado' . ($count === 1 ? '' : 's') . ' a la papelera.');
    }

    /**
     * Guarda el impacto para evaluación (bajo/medio/alto) desde el listado. Por ahora solo se
     * registra; más adelante definirá la periodicidad con la que se evalúa el proceso.
     */
    public function setEvaluationImpact(Request $request, Regulation $regulation)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin(), 403);
        abort_unless($user->canAccessCompany($regulation->company), 403);

        $data = $request->validate([
            'evaluation_impact' => ['nullable', 'string', 'in:' . implode(',', array_keys(Regulation::EVALUATION_IMPACTS))],
        ]);

        $regulation->update(['evaluation_impact' => $data['evaluation_impact'] ?: null]);

        return response()->json(['evaluation_impact' => $regulation->evaluation_impact]);
    }

    /**
     * Envía a Obsoleto los desactualizados seleccionados en el listado. Solo aplica a los
     * desactualizados; los demás de la selección se dejan como están.
     */
    public function markObsolete(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin(), 403);

        $ids = array_filter(array_map('intval', $request->input('regulation_ids', [])));
        abort_if(empty($ids), 422, 'Selecciona al menos un procedimiento.');

        $regulations = $this->manageableRegulations($user, $ids)->whereNull('obsoleted_at')->get();
        $outdated    = $regulations->where('approval_status', 'outdated');

        foreach ($outdated as $regulation) {
            $regulation->update(['obsoleted_at' => now(), 'obsoleted_by' => $user->id]);
        }

        $count   = $outdated->count();
        $skipped = $regulations->count() - $count;

        $message = $count === 1
            ? '1 procedimiento desactualizado enviado a Obsoleto.'
            : "{$count} procedimientos desactualizados enviados a Obsoleto.";

        if ($skipped > 0) {
            $message .= " {$skipped} no " . ($skipped === 1 ? 'se envió porque no está desactualizado' : 'se enviaron porque no están desactualizados') . '.';
        }

        return back()->with($count > 0 ? 'success' : 'error', $count > 0 ? $message : 'Solo se pueden enviar a Obsoleto los procedimientos desactualizados.');
    }

    /** Regresa a Procedimientos un desactualizado que se había enviado a Obsoleto. */
    public function restoreObsolete(Regulation $regulation)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin(), 403);
        abort_unless($this->manageableRegulations($user, [$regulation->id])->exists(), 403);

        // Uno reemplazado por su versión nueva se queda en Obsoleto: regresarlo duplicaría el documento.
        if ($regulation->replaced_by_id) {
            return back()->with('error', 'Este documento ya fue reemplazado por su versión nueva y no se puede regresar a Procedimientos.');
        }

        if (Regulation::codeTaken($regulation->group_id, $regulation->code, $regulation->id)) {
            return back()->with('error', "No se puede regresar: ya hay otro proceso con el código {$regulation->code}.");
        }

        $regulation->update(['obsoleted_at' => null, 'obsoleted_by' => null]);

        return back()->with('success', "«{$regulation->name}» regresó a Procedimientos.");
    }

    /** Mismo alcance que archive(): procesos activos del grupo y de las empresas del admin. */
    private function manageableRegulations(User $user, array $ids)
    {
        $query = Regulation::whereIn('id', $ids)
            ->where('group_id', $user->group_id)
            ->where('is_active', true);

        if ($user->hasProcessCompanyList() || $user->hasCompanyScope()) {
            $query->whereIn('company_id', $user->accessibleCompanyIds());
        }

        return $query;
    }

    public function obsoleto(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->isAdmin(), 403);

        $selectedCompanyId = $user->picksProcessCompany()
            ? ($request->filled('company_id') ? (int) $request->company_id : null)
            : (int) $user->company_id;

        // Con una lista de empresas, solo puede abrir las suyas (más DIRECCIÓN si es Consejo).
        abort_if($selectedCompanyId && $user->hasProcessCompanyList()
            && ! in_array($selectedCompanyId, $user->accessibleCompanyIds(), true), 403);

        $companies = $user->hasGroupScope()
            ? Company::where('group_id', $user->group_id)
                ->where('show_in_processes', true)
                ->where('otras', false)
                ->orderByRaw(Company::PROCESOS_NAME_SQL)
                ->get()
            : ($user->hasProcessCompanyList()
                ? Company::whereIn('id', $user->accessibleCompanyIds())
                    ->where('show_in_processes', true)
                    ->where('otras', false)
                    ->orderByRaw(Company::PROCESOS_NAME_SQL)
                    ->get()
                : collect());

        $processTypes = ProcessType::where('group_id', $user->group_id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $search = trim((string) $request->q);
        $selectedProcessTypeId = $request->filled('process_type_id') ? (int) $request->process_type_id : null;

        // Mismos filtros para las dos secciones: vencidas y desactualizados enviados a obsoleto.
        $filtered = function () use ($user, $selectedCompanyId, $selectedProcessTypeId, $search) {
            $query = Regulation::with(['currentVersion', 'company:id,name,process_name', 'processType:id,name'])
                ->where('group_id', $user->group_id)
                ->where('is_active', true);

            if ($selectedCompanyId) {
                $query->where('company_id', $selectedCompanyId);
            } elseif ($user->hasProcessCompanyList()) {
                $query->whereIn('company_id', $user->accessibleCompanyIds());
            } elseif (! $user->hasGroupScope() && $user->company_id) {
                $query->where('company_id', $user->company_id);
            }

            if ($selectedProcessTypeId) {
                $query->where('process_type_id', $selectedProcessTypeId);
            }

            if ($search !== '') {
                $like = '%' . Str::upper($search) . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('name', 'like', $like)
                      ->orWhere('code', 'like', $like);
                });
            }

            return $query;
        };

        // Regulaciones vencidas: versión actual con valid_until en el pasado
        $expiredRegulations = $filtered()
            ->whereNull('obsoleted_at')
            ->whereHas('currentVersion', fn ($q) => $q->where('valid_until', '<', now()))
            ->orderBy('name')
            ->get();

        $obsoletedRegulations = $filtered()
            ->with(['obsoletedBy:id,name', 'replacedBy:id,code,name,deleted_at'])
            ->whereNotNull('obsoleted_at')
            ->orderByDesc('obsoleted_at')
            ->get();

        return view('processes.obsoleto', [
            'companies'             => $companies,
            'processTypes'          => $processTypes,
            'selectedCompanyId'     => $selectedCompanyId,
            'selectedProcessTypeId' => $selectedProcessTypeId,
            'search'                => $search,
            'expiredRegulations'    => $expiredRegulations,
            'obsoletedRegulations'  => $obsoletedRegulations,
        ]);
    }

    public function requestAccess(Regulation $regulation)
    {
        $user = auth()->user();
        abort_unless($regulation->canRequestAccessFrom($user), 403);

        $notified = $this->flowService->notifyAdminsOfAccessRequest($regulation, $user);

        return redirect()
            ->route('processes.show', $regulation)
            ->with('success', $notified > 0
                ? 'Se envió tu solicitud de acceso a los administradores de Procesos.'
                : 'No se encontró un administrador de Procesos a quien avisar — contacta directamente a tu administrador.');
    }

    public function editBasic(Regulation $regulation)
    {
        $user = auth()->user();
        abort_unless($regulation->isEditableBy($user), 403);
        // Igual que el editor en línea: bloqueado aparte de isEditableBy() para no tocar el
        // wizard, que sigue siendo una forma válida de actualizar un documento antiguo.
        abort_if($regulation->is_legacy, 403, 'Este es un documento antiguo — actualízalo con el wizard o subiendo una nueva versión.');
        abort_if($regulation->onlyWizardEditFor($user), 403, 'Este documento está desactualizado — actualízalo con "Editar" contestando las preguntas.');

        $regulation->load(['processType', 'company', 'currentVersion', 'responsables']);

        $processTypes = ProcessType::where('group_id', $user->group_id)
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->get();

        // Solo un admin puede reasignar responsables — se le ofrece el universo de usuarios del
        // grupo que tengan acceso a la empresa del reglamento (mismo candado que canAccessCompany).
        $candidateResponsables = $user->isAdmin()
            ? User::where('group_id', $regulation->group_id)
                ->get()
                ->filter(fn (User $candidate) => $candidate->canAccessCompany($regulation->company))
                ->sortBy('name')
                ->values()
            : collect();

        return view('processes.edit-basic', [
            'regulation'            => $regulation,
            'processTypes'          => $processTypes,
            'documentTypes'         => Regulation::DOCUMENT_TYPES,
            'candidateResponsables' => $candidateResponsables,
        ]);
    }

    public function updateBasic(Request $request, Regulation $regulation)
    {
        $user = auth()->user();
        abort_unless($regulation->isEditableBy($user), 403);
        abort_if($regulation->is_legacy, 403, 'Este es un documento antiguo — actualízalo con el wizard o subiendo una nueva versión.');
        abort_if($regulation->onlyWizardEditFor($user), 403);

        $request->merge(['codigo' => Regulation::normalizeCode($request->input('codigo'))]);

        $data = $request->validate([
            'process_type_id' => ['required', 'exists:process_types,id'],
            'document_type'   => ['required', 'string', 'in:' . implode(',', Regulation::DOCUMENT_TYPES)],
            'is_annex'        => ['sometimes', 'boolean'],
            'nombre'          => ['required', 'string', 'max:255'],
            'codigo'          => ['nullable', 'string', 'max:50', Regulation::uniqueCodeRule($regulation->group_id, $regulation->id)],
            'quien_elabora'   => ['required', 'string', 'max:255'],
            'quien_aprueba'   => ['required', 'string', 'max:255'],
            'fecha_vigencia'  => ['required', 'date'],
            'motivo_creacion' => ['required', 'string'],
        ], [
            'codigo.unique' => Regulation::CODE_TAKEN_MESSAGE,
        ]);

        $newDetails = array_merge($regulation->details ?? [], [
            'quien_elabora'   => $data['quien_elabora'],
            'quien_aprueba'   => $data['quien_aprueba'],
            'fecha_vigencia'  => $data['fecha_vigencia'],
            'motivo_creacion' => $data['motivo_creacion'],
        ]);

        $oldDetails = $regulation->details ?? [];

        $regulation->update([
            'process_type_id' => $data['process_type_id'],
            'document_type'   => $data['document_type'],
            'is_annex'        => $data['is_annex'] ?? false,
            'code'            => $data['codigo'],
            'name'            => Str::upper($data['nombre']),
            'details'         => $newDetails,
        ]);

        // El encabezado del Word (nombre, código, elaboró, aprobó, fecha) se escribió al crear la
        // versión: si cambió alguno de esos datos, se reescribe para que Descargar/Ver lo traigan.
        $headerChanged = $regulation->wasChanged(['name', 'code'])
            || collect(['quien_elabora', 'quien_aprueba', 'fecha_vigencia'])
                ->contains(fn ($k) => ($oldDetails[$k] ?? null) !== ($newDetails[$k] ?? null));

        if ($headerChanged) {
            app(\App\Services\RegulationDocxHeaderRefresher::class)->refresh($regulation);
        }

        // Cambiar datos del proceso también es un cambio: se reinicia el flujo y los admins lo
        // reasignan. Los responsables (abajo) no cuentan: no son parte de lo que se aprueba. Un
        // Desactualizado se queda como está: solo es referencia y no entra a flujo.
        $contentChanged = $regulation->wasChanged(['process_type_id', 'document_type', 'is_annex', 'code', 'name'])
            || collect(['quien_elabora', 'quien_aprueba', 'fecha_vigencia', 'motivo_creacion'])
                ->contains(fn ($k) => ($oldDetails[$k] ?? null) !== ($newDetails[$k] ?? null));
        $restartFlow = $contentChanged && ! $regulation->isOutdated();

        if ($restartFlow) {
            $this->flowService->restartAfterChange($regulation, $user);
        }

        // Reasignar responsables es exclusivo de admins — un operativo (aunque sea responsable y
        // pueda entrar aquí) no puede tocar esta lista, así que ni se lee el input si no es admin.
        if ($user->isAdmin()) {
            $responsableIds = $request->validate([
                'responsables'   => ['sometimes', 'array'],
                'responsables.*' => ['integer', 'exists:users,id'],
            ])['responsables'] ?? [];

            $sync = $regulation->responsables()->sync($responsableIds);

            if (! empty($sync['attached'])) {
                $newResponsables = User::whereIn('id', $sync['attached'])->get();
                $this->flowService->notifyAccessGranted($regulation, $newResponsables);
            }
        }

        if ($restartFlow) {
            return $this->afterChangeRedirect($regulation, $user, 'Información básica actualizada.');
        }

        return redirect()
            ->route('processes.show', $regulation)
            ->with('success', 'Información básica actualizada.');
    }

    /**
     * Solo un admin con Gestión de Procesos y acceso a la empresa cambia los responsables desde la
     * lista. A diferencia de editar el contenido, no se bloquea durante un flujo de aprobación:
     * los responsables no son parte de lo que se está aprobando.
     */
    private function authorizeResponsablesEdit(Regulation $regulation): User
    {
        $user = auth()->user();
        abort_unless($regulation->canEditResponsablesBy($user), 403);

        return $user;
    }

    /**
     * Buscador de personas de la columna "Responsable": usuarios activos del grupo con acceso a la
     * empresa del proceso (el mismo universo que "Info básica"), por nombre o correo.
     */
    public function searchResponsables(Request $request, Regulation $regulation): JsonResponse
    {
        $this->authorizeResponsablesEdit($regulation);

        $term = mb_strtolower(trim((string) $request->query('q')));
        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }

        $like = '%' . $term . '%';
        $results = User::where('group_id', $regulation->group_id)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like]))
            ->with('role')
            ->orderBy('name')
            ->limit(40)
            ->get()
            ->filter(fn (User $candidate) => $candidate->canAccessCompany($regulation->company))
            ->take(10)
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role?->name])
            ->values();

        return response()->json($results);
    }

    /**
     * Guarda los responsables desde la lista: la lista completa en el orden en que quedaron (el
     * primero es el principal). A los nuevos se les avisa que ya tienen acceso, como en "Info básica".
     */
    public function setResponsables(Request $request, Regulation $regulation): JsonResponse
    {
        $this->authorizeResponsablesEdit($regulation);

        $ids = collect($request->validate([
            'responsables'   => ['present', 'array'],
            'responsables.*' => ['integer'],
        ])['responsables'])->map(fn ($id) => (int) $id)->unique()->values();

        $allowed = User::where('group_id', $regulation->group_id)->whereIn('id', $ids)->get()
            ->filter(fn (User $candidate) => $candidate->canAccessCompany($regulation->company))
            ->keyBy('id');
        $ids = $ids->filter(fn ($id) => $allowed->has($id))->values();

        $current = $regulation->responsables()->pluck('users.id')->map(fn ($id) => (int) $id);
        $added = $ids->diff($current);
        $regulation->responsables()->detach($current->diff($ids)->all());
        // Uno por uno, para que el orden de asignación (created_at) siga el de la lista.
        foreach ($added as $i => $id) {
            $regulation->responsables()->attach($id, ['created_at' => now()->addSeconds($i), 'updated_at' => now()]);
        }

        if ($added->isNotEmpty()) {
            $this->flowService->notifyAccessGranted($regulation, $allowed->only($added->all())->values());
        }

        return response()->json([
            'responsables' => $regulation->responsables()
                ->orderBy('regulation_responsables.created_at')->orderBy('regulation_responsables.id')
                ->get(['users.id', 'users.name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
                ->values(),
        ]);
    }

    public function searchAnnexes(Request $request): JsonResponse
    {
        $user      = auth()->user();
        $companyId = (int) $request->company_id;
        $excludeId = (int) $request->exclude;

        abort_if(! $companyId, 400);

        $company = Company::findOrFail($companyId);
        abort_unless($user->canAccessCompany($company), 403);

        $search = '%' . Str::upper(trim($request->q ?? '')) . '%';

        $results = Regulation::where('company_id', $companyId)
            ->where('group_id', $user->group_id)
            ->where('is_active', true)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->where(function ($q) use ($search) {
                $q->where('code', 'like', $search)
                  ->orWhere('name', 'like', $search);
            })
            ->orderBy('code')
            ->limit(12)
            ->get(['id', 'code', 'name']);

        return response()->json($results);
    }

    public function setAnnexes(Request $request, Regulation $regulation): JsonResponse
    {
        $user = auth()->user();
        abort_unless($user->isAdmin() || $user->isOperative(), 403);
        abort_unless($user->canAccessCompany($regulation->company), 403);

        $data = $request->validate([
            'annex_ids'   => ['nullable', 'array'],
            'annex_ids.*' => ['integer', 'exists:regulations,id'],
        ]);

        $annexIds = collect($data['annex_ids'] ?? [])
            ->filter(fn ($id) => (int) $id !== $regulation->id);

        if ($annexIds->isNotEmpty()) {
            $valid = Regulation::whereIn('id', $annexIds)
                ->where('company_id', $regulation->company_id)
                ->where('is_active', true)
                ->pluck('id');

            $regulation->annexes()->sync($valid);
        } else {
            $regulation->annexes()->detach();
        }

        return response()->json([
            'annexes' => $regulation->annexes()->get(['regulations.id', 'regulations.code', 'regulations.name']),
        ]);
    }

    public function printView(Regulation $regulation)
    {
        $user = auth()->user();

        abort_unless($user->canAccessCompany($regulation->company), 403);
        // Esta vista es para imprimir / guardar PDF — un desactualizado solo se puede ver.
        abort_unless($regulation->allowsDownload(), 403, 'Este documento está desactualizado — solo se puede ver hasta que se actualice.');

        $regulation->load(['processType', 'company', 'currentVersion']);

        $versionHistory = $regulation->versions()->with('uploader')->get();
        $currentVersion = $versionHistory->firstWhere('is_current', true);

        return view('processes.print', compact('regulation', 'versionHistory', 'currentVersion'));
    }
}
