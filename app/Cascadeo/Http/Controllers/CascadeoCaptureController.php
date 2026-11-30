<?php

namespace App\Cascadeo\Http\Controllers;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiPeriodClosure;
use App\Cascadeo\Models\KpiProfileKpi;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiResultSubmission;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\CaptureRights;
use App\Cascadeo\Services\CaptureWorkbookImporter;
use App\Cascadeo\Services\CaptureWorkbookTemplate;
use App\Cascadeo\Services\KpiCsvImporter;
use App\Cascadeo\Services\KpiCsvTemplate;
use App\Cascadeo\Services\KpiValueWriter;
use App\Cascadeo\Services\Period;
use App\Cascadeo\Services\Scorecard;
use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Captura del Cascadeo y cierre de mes. Solo el admin de la empresa (User::canManageCascadeo).
 * Guarda todo o nada, igual que la plantilla CSV. Dos vistas (?vista=):
 *
 *   resultados  valor real del mes de los KPIs de captura manual
 *   metas       meta del mes de TODOS los KPIs, automáticos incluidos. La meta capturada aquí
 *               manda: las cargas automáticas (plan del cubo, base de metas) no la sobrescriben.
 *               Borrarla deja que la próxima carga automática ponga la suya.
 */
class CascadeoCaptureController extends Controller
{
    public const VIEW_RESULTS = 'resultados';
    public const VIEW_TARGETS = 'metas';

    /** Orden de las secciones de la pantalla (de arriba hacia abajo en la organización). */
    private const PROFILE_ORDER = [
        OrgNode::PROFILE_DIRECCION,
        OrgNode::PROFILE_REGION,
        OrgNode::PROFILE_REGION_ESTE,
        OrgNode::PROFILE_REGION_SUR,
        OrgNode::PROFILE_ZONA,
        OrgNode::PROFILE_SUPERVISOR_ATQ,
        OrgNode::PROFILE_SUPERVISOR_EC,
    ];

    public function index(Request $request)
    {
        $company = $this->company($request);
        $period  = Period::fromRequest($request);
        $view    = $this->view($request);

        $sections = $this->sections($company, $view);
        $nodeIds  = $sections->flatMap(fn ($s) => $s['nodes']->pluck('id'));

        $targets = KpiTarget::with(['capturedBy:id,name', 'importRun:id,file_name'])
            ->whereIn('org_node_id', $nodeIds)
            ->where('year', $period->year)->where('month', $period->month)
            ->get()
            ->keyBy(fn ($t) => "{$t->org_node_id}-{$t->kpi_definition_id}");

        $results = KpiResult::whereIn('org_node_id', $nodeIds)
            ->where('year', $period->year)->where('month', $period->month)
            ->where('week', KpiResult::WEEK_MONTHLY)
            ->get()
            ->mapWithKeys(fn ($r) => ["{$r->org_node_id}-{$r->kpi_definition_id}" => (float) $r->value]);

        $closure = KpiPeriodClosure::with(['closedBy:id,name', 'reopenedBy:id,name'])
            ->where('company_id', $company->id)
            ->where('year', $period->year)->where('month', $period->month)
            ->first();

        // Reales capturados por gerentes que esperan validación en este mes: se marcan en su celda
        $pending = $view === self::VIEW_RESULTS
            ? KpiResultSubmission::with('submittedBy:id,name')
                ->whereIn('org_node_id', $nodeIds)
                ->where('year', $period->year)->where('month', $period->month)
                ->where('status', KpiResultSubmission::PENDING)
                ->get()
                ->keyBy(fn ($s) => "{$s->org_node_id}-{$s->kpi_definition_id}")
            : collect();

        return view('cascadeo.capture', [
            'pending'     => $pending,
            'company'     => $company,
            'view'        => $view,
            'companies'   => $request->user()->cascadeoCompanies(),
            'sections'    => $sections,
            'targets'     => $targets,
            'results'     => $results,
            'closure'     => $closure,
            'isClosed'    => $closure?->isClosed() ?? false,
            'periods'     => $period->options(),
            'period'      => $period->key(),
            'periodLabel' => $period->label(),
            'year'        => $period->year,
            // Alcances del Excel de captura: regiones y zonas medidas
            'scopes'      => OrgNode::measured()->where('company_id', $company->id)
                ->whereIn('kind', [OrgNode::KIND_REGION, OrgNode::KIND_ZONA])
                ->orderBy('external_key')->get(['id', 'kind', 'name', 'external_key'])
                // Región Administración y sus zonas al final (cascadeo.al_final)
                ->sortBy(fn (OrgNode $n) => [OrgNode::atEnd($n), $n->external_key])->values()
                ->groupBy('kind'),
        ]);
    }

    public function save(Request $request, KpiValueWriter $writer, CaptureRights $rights)
    {
        $company = $this->company($request);
        $period  = Period::fromRequest($request);
        $view    = $this->view($request);
        $back    = $this->indexUrl($company, $period, $view);

        if (KpiPeriodClosure::isMonthClosed($company->id, $period->year, $period->month)) {
            return redirect($back)->with('error', "{$period->label()} está cerrado. Reábrelo para capturar.");
        }

        $input   = $request->input('values', []);
        $entries = [];
        $errors  = [];
        $type    = $view === self::VIEW_TARGETS ? 'meta' : 'resultado';

        foreach ($this->sections($company, $view) as $section) {
            foreach ($section['nodes'] as $node) {
                foreach ($section['kpis'] as $kpi) {
                    // Solo los campos que venían en el formulario: uno ausente no borra nada.
                    $key = "{$node->id}.{$kpi->kpi_definition_id}.{$type}";
                    if (! Arr::has($input, $key)) {
                        continue;
                    }

                    $raw   = trim((string) Arr::get($input, $key));
                    $value = $raw === '' ? null : KpiValueWriter::parseNumber($raw);

                    if ($raw !== '' && $value === null) {
                        $errors[] = sprintf('%s · %s (%s): "%s" no es un número.',
                            Scorecard::responsibleName($node), $kpi->display_name, $type, $raw);
                        continue;
                    }

                    $entries[] = [
                        'type'          => $type,
                        'year'          => $period->year,
                        'month'         => $period->month,
                        'week'          => KpiResult::WEEK_MONTHLY,
                        'node_id'       => $node->id,
                        'definition_id' => $kpi->kpi_definition_id,
                        'value'         => $value, // null = borrar lo que hubiera
                    ];
                }
            }
        }

        if ($errors) {
            return redirect($back)->withInput()->with('capture_errors', $errors);
        }

        $run = KpiImportRun::create([
            'file_name' => 'Captura en pantalla',
            'origin'    => KpiTarget::ORIGIN_MANUAL,
            'user_id'   => $request->user()->id,
            'status'    => 'ok',
            'rows_read' => count($entries),
        ]);

        $counts = $writer->save($this->onlyChanges($entries), KpiTarget::ORIGIN_MANUAL, $request->user(), $run);
        // Capturas por validar de las celdas que el admin acaba de escribir: quedan reemplazadas
        $closed = $rights->supersede($run, $request->user());

        $redirect = $this->safeRedirect($request->input('redirect_to')) ?? $back;

        return redirect($redirect)->with('success', sprintf(
            'Captura de %s guardada: %d metas, %d resultados, %d borrados.%s',
            $period->label(), $counts['targets'], $counts['results'], $counts['deleted'],
            $closed ? " {$closed} " . ($closed === 1 ? 'captura por validar quedó reemplazada' : 'capturas por validar quedaron reemplazadas') . ' (quien capturó ve el motivo).' : ''
        ));
    }

    public function template(Request $request, KpiCsvTemplate $template)
    {
        $company = $this->company($request);
        $period  = Period::fromRequest($request);
        $rows    = $template->rows([$company->id], $period->year, $period->month, $request->boolean('todos'));

        return response()->streamDownload(function () use ($template, $rows) {
            $handle = fopen('php://output', 'w');
            $template->write($handle, $rows);
            fclose($handle);
        }, "plantilla_cascadeo_{$period->key()}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function import(Request $request, KpiCsvImporter $importer)
    {
        $company = $this->company($request);
        $period  = Period::fromRequest($request);
        $back    = $this->indexUrl($company, $period, $this->view($request));

        $request->validate([
            'archivo' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ], [
            'archivo.required' => 'Selecciona el archivo CSV de la plantilla.',
            'archivo.mimes'    => 'El archivo debe ser CSV (en Excel: Guardar como → CSV UTF-8).',
        ]);

        $file = $request->file('archivo');

        try {
            $run = $importer->onlyCompanies([$company->id])->import(
                $file->getRealPath(), KpiTarget::ORIGIN_MANUAL, $request->user(), false, $file->getClientOriginalName()
            );
        } catch (RuntimeException $e) {
            return redirect($back)->with('capture_errors', [$e->getMessage()]);
        }

        if ($run->errors) {
            return redirect($back)->with('capture_errors', array_merge(
                ['No se guardó nada. Corrige estos errores y vuelve a subir el archivo:'],
                $run->errors
            ));
        }

        return redirect($back)->with('success', sprintf(
            'Archivo "%s" cargado: %d metas y %d resultados (%d filas sin valor omitidas).',
            $run->file_name, $run->targets_saved, $run->results_saved, $run->rows_skipped
        ));
    }

    /** Excel de captura del año: todo, una región (con sus zonas) o una zona (gerente y supervisores). */
    public function workbook(Request $request, CaptureWorkbookTemplate $template)
    {
        $company = $this->company($request);
        $period  = Period::fromRequest($request);
        [$scope, $node] = $this->scope($company, (string) $request->input('alcance', CaptureWorkbookTemplate::SCOPE_ALL));

        $out = $template->build([$company->id], $period->year, $scope, $node);

        return response()->streamDownload(
            fn () => (new Xlsx($out['spreadsheet']))->save('php://output'),
            $out['filename'],
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    /** Sube el Excel de captura (completo, de una región o de una zona): todo o nada. */
    public function importWorkbook(Request $request, CaptureWorkbookImporter $importer)
    {
        $company = $this->company($request);
        $period  = Period::fromRequest($request);
        $back    = $this->indexUrl($company, $period, $this->view($request));

        $request->validate([
            'excel' => ['required', 'file', 'mimes:xlsx', 'max:10240'],
        ], [
            'excel.required' => 'Selecciona el Excel de captura.',
            'excel.mimes'    => 'El archivo debe ser el Excel de captura (.xlsx) que se descarga aquí.',
        ]);

        $file = $request->file('excel');

        try {
            $result = $importer->import($file->getRealPath(), $period->year, $request->user(), false, $file->getClientOriginalName());
        } catch (RuntimeException $e) {
            return redirect($back)->with('capture_errors', [$e->getMessage()]);
        }

        $run = $result['run'];
        if ($run->errors) {
            return redirect($back)->with('capture_errors', array_merge(
                ['No se guardó nada. Corrige estos errores y vuelve a subir el Excel:'],
                $run->errors
            ));
        }

        return redirect($back)
            ->with('success', sprintf('Excel "%s" cargado: %d metas y %d resultados.', $run->file_name, $run->targets_saved, $run->results_saved))
            ->with('capture_warnings', array_slice($result['warnings'], 0, 30));
    }

    /**
     * Alcance del Excel: "todo", "region:{id}" o "zona:{id}" (nodos medidos de la empresa).
     *
     * @return array{0: string, 1: ?OrgNode}
     */
    private function scope(Company $company, string $value): array
    {
        if (! preg_match('/^(region|zona):(\d+)$/', $value, $m)) {
            return [CaptureWorkbookTemplate::SCOPE_ALL, null];
        }

        $node = OrgNode::measured()->where('company_id', $company->id)
            ->where('kind', $m[1] === 'region' ? OrgNode::KIND_REGION : OrgNode::KIND_ZONA)
            ->findOrFail((int) $m[2]);

        return [$m[1] === 'region' ? CaptureWorkbookTemplate::SCOPE_REGION : CaptureWorkbookTemplate::SCOPE_ZONE, $node];
    }

    public function close(Request $request)
    {
        $company = $this->company($request);
        $period  = Period::fromRequest($request);

        KpiPeriodClosure::updateOrCreate(
            ['company_id' => $company->id, 'year' => $period->year, 'month' => $period->month],
            ['closed_by' => $request->user()->id, 'closed_at' => now(), 'reopened_by' => null, 'reopened_at' => null]
        );

        return redirect($this->indexUrl($company, $period, $this->view($request)))
            ->with('success', "{$period->label()} cerrado. Ya no se puede capturar hasta reabrirlo.");
    }

    public function reopen(Request $request)
    {
        $company = $this->company($request);
        $period  = Period::fromRequest($request);

        KpiPeriodClosure::where('company_id', $company->id)
            ->where('year', $period->year)->where('month', $period->month)
            ->whereNull('reopened_at')
            ->update(['reopened_by' => $request->user()->id, 'reopened_at' => now()]);

        return redirect($this->indexUrl($company, $period, $this->view($request)))
            ->with('success', "{$period->label()} reabierto para captura.");
    }

    /** Empresa en la que captura el admin (?empresa=id si tiene varias habilitadas). */
    private function company(Request $request): Company
    {
        abort_unless($request->user()->canManageCascadeo(), 403);

        $companies = $request->user()->cascadeoCompanies();

        return $companies->firstWhere('id', (int) $request->input('empresa')) ?? $companies->first();
    }

    private function view(Request $request): string
    {
        return $request->input('vista') === self::VIEW_TARGETS ? self::VIEW_TARGETS : self::VIEW_RESULTS;
    }

    /**
     * Nodos activos de la empresa agrupados por perfil, con los KPIs de cada perfil que se capturan
     * en la vista: resultados → solo los manuales; metas → todos los visibles.
     *
     * @return Collection<int, array{profile:string, label:string, nodes:Collection, kpis:Collection}>
     */
    private function sections(Company $company, string $view): Collection
    {
        $nodes = OrgNode::where('company_id', $company->id)
            ->measured()
            ->with('users:id,name')
            ->inTreeOrder()
            ->get()
            ->groupBy(fn (OrgNode $node) => $node->cascadeoProfile());

        return collect(self::PROFILE_ORDER)
            ->filter(fn ($profile) => $nodes->has($profile))
            ->map(function ($profile) use ($nodes, $view) {
                $kpis = KpiProfileKpi::forProfile($profile)
                    ->when($view === self::VIEW_RESULTS, fn ($q) => $q->where('source', KpiProfileKpi::SOURCE_MANUAL))
                    ->with('definition')
                    ->get();

                return [
                    'profile' => $profile,
                    // Las regiones tienen ficha propia: "Gerente regional · Este"
                    'label'   => Scorecard::levelLabel($nodes[$profile]->first())
                        . (in_array($profile, OrgNode::REGION_PROFILES, true) ? ' · ' . $nodes[$profile]->map(fn ($n) => Scorecard::placeLabel($n))->join(', ') : ''),
                    'nodes'   => $nodes[$profile],
                    'kpis'    => $kpis,
                ];
            })
            ->filter(fn ($section) => $section['kpis']->isNotEmpty())
            ->values();
    }

    /** Solo lo que cambió respecto a lo guardado, para no reescribir (ni re-auditar) lo demás. */
    private function onlyChanges(array $entries): array
    {
        if (empty($entries)) {
            return [];
        }

        $first   = $entries[0];
        $nodeIds = array_unique(array_column($entries, 'node_id'));

        $current = [
            'meta' => KpiTarget::whereIn('org_node_id', $nodeIds)
                ->where('year', $first['year'])->where('month', $first['month'])
                ->get()->mapWithKeys(fn ($t) => ["{$t->org_node_id}-{$t->kpi_definition_id}" => (float) $t->target]),
            'resultado' => KpiResult::whereIn('org_node_id', $nodeIds)
                ->where('year', $first['year'])->where('month', $first['month'])
                ->where('week', KpiResult::WEEK_MONTHLY)
                ->get()->mapWithKeys(fn ($r) => ["{$r->org_node_id}-{$r->kpi_definition_id}" => (float) $r->value]),
        ];

        return array_values(array_filter($entries, function ($e) use ($current) {
            $existing = $current[$e['type']]->get("{$e['node_id']}-{$e['definition_id']}");

            if ($e['value'] === null) {
                return $existing !== null;          // borrar solo si había algo
            }

            return $existing === null || abs($existing - $e['value']) > 0.00001;
        }));
    }

    private function indexUrl(Company $company, Period $period, string $view = self::VIEW_RESULTS): string
    {
        return route('cascadeo.capture.index', array_filter([
            'periodo' => $period->key(),
            'empresa' => $company->id,
            'vista'   => $view === self::VIEW_TARGETS ? self::VIEW_TARGETS : null,
        ]));
    }

    /** Solo rutas internas (evita redirecciones a otros sitios con redirect_to). */
    private function safeRedirect(?string $url): ?string
    {
        if (! $url || ! str_starts_with($url, url('/'))) {
            return null;
        }

        return $url;
    }
}
