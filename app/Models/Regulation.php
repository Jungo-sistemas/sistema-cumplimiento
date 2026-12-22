<?php

namespace App\Models;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Regulation extends Model
{
    use HasFactory, SoftDeletes;

    public const DOCUMENT_TYPES = [
        'Procedimiento',
        'Política',
        'Instructivo',
        'Formato',
        'Registro',
    ];

    public const IMPACT_LEVELS = [
        'alto'       => 'Alto',
        'medio_alto' => 'Medio - Alto',
        'medio'      => 'Medio',
        'bajo'       => 'Bajo',
    ];

    // Impacto para definir después la periodicidad de evaluación del proceso. No tiene que ver
    // con IMPACT_LEVELS (esos eligen el flujo de aprobación).
    public const EVALUATION_IMPACTS = [
        'bajo'  => 'Bajo',
        'medio' => 'Medio',
        'alto'  => 'Alto',
    ];

    public const APPROVAL_STATUSES = [
        'pending_review'        => 'En revisión',
        'pending_authorization' => 'En autorización',
        'approved'              => 'Aprobado',
        'rejected'              => 'Rechazado',
        // Documento antiguo cargado solo de referencia, que se reemplazará más adelante por una
        // versión nueva — a propósito NO pasa por ningún flujo de aprobación (ver
        // ImportLegacyRegulations) ni genera recordatorios, pero tampoco se muestra como "Aprobado"
        // porque no lo está.
        'outdated'              => 'Desactualizado',
    ];

    public const CODE_TAKEN_MESSAGE = 'Ya existe otro proceso con ese código.';

    protected $fillable = [
        'group_id',
        'company_id',
        'process_type_id',
        'document_type',
        'is_annex',
        'is_legacy',
        'code',
        'name',
        'details',
        'previous_details',
        'is_active',
        'created_by',
        'impact_level',
        'evaluation_impact',
        'approval_status',
        'direct_approved_by',
        'direct_approved_at',
        'flow_locked',
        'flow_user_map',
        'public_share_token',
        'deleted_by',
        'permanently_delete_at',
        'change_summary_path',
        'change_summary_original_name',
        'change_summary_mime_type',
        'change_summary_uploaded_by',
        'change_summary_uploaded_at',
        'obsoleted_at',
        'obsoleted_by',
        'replaced_by_id',
    ];

    protected $casts = [
        'details'                     => 'array',
        'previous_details'            => 'array',
        'flow_user_map'               => 'array',
        // Pasos con los que arrancó su flujo de aprobación (ApprovalFlowService::flowFor()).
        'flow_steps'                  => 'array',
        'is_annex'                    => 'boolean',
        'is_legacy'                   => 'boolean',
        'permanently_delete_at'       => 'datetime',
        'change_summary_uploaded_at'  => 'datetime',
        'obsoleted_at'                => 'datetime',
        'direct_approved_at'          => 'datetime',
    ];

    protected static function booted(): void
    {
        // Procesos confidenciales (los de la empresa DIRECCIÓN, Company::is_restricted): para quien no puede verlos no existen —
        // ni en listados, tableros, reportes o menciones, ni abriéndolos por URL (404). Sin usuario
        // (comandos, colas, enlace público sin sesión) no se filtra nada.
        // Auth::hasUser(): mismo motivo que en Company (no disparar la carga del usuario desde aquí).
        static::addGlobalScope('restricted', function (Builder $query) {
            if (Auth::hasUser() && Auth::user()->canSeeRestrictedProcesses() === false) {
                $query->whereNotIn($query->qualifyColumn('company_id'), DB::table('companies')->select('id')->where('is_restricted', true));
            }
        });

        // Tampoco puede crear uno ni mover un proceso a la carpeta confidencial.
        static::saving(function (Regulation $regulation) {
            if (Auth::user()?->canSeeRestrictedProcesses() === false && $regulation->isDirty('company_id') && $regulation->isRestricted()) {
                throw new AuthorizationException('No tienes acceso a esta carpeta.');
            }
        });

        // Al quedar aprobado (por flujo, directo o cargado ya aprobado) o como documento viejo de
        // referencia, la versión vigente es la publicada: es la que se muestra en Mi espacio aunque
        // después se edite y la nueva siga en revisión.
        static::saved(function (Regulation $regulation) {
            if (in_array($regulation->approval_status, ['approved', 'outdated'], true)
                && ($regulation->wasRecentlyCreated || $regulation->wasChanged('approval_status'))) {
                $regulation->markCurrentVersionApproved();
            }
        });
    }

    /** Marca la versión vigente como la aprobada (si aún no lo está). */
    public function markCurrentVersionApproved(): void
    {
        $this->versions()->reorder()->where('is_current', true)->whereNull('approved_at')->update(['approved_at' => now()]);
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function processType()
    {
        return $this->belongsTo(ProcessType::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function changeSummaryUploader()
    {
        return $this->belongsTo(User::class, 'change_summary_uploaded_by');
    }

    public function obsoletedBy()
    {
        return $this->belongsTo(User::class, 'obsoleted_by');
    }

    /** Documento que sustituyó a este desactualizado al cargar su versión nueva. */
    public function replacedBy()
    {
        return $this->belongsTo(Regulation::class, 'replaced_by_id')->withTrashed();
    }

    /** Código normalizado como se guarda: mayúsculas, sin espacios sobrantes; vacío = sin código. */
    public static function normalizeCode(?string $code): ?string
    {
        $code = Str::upper(trim((string) $code));

        return $code === '' ? null : $code;
    }

    /**
     * El código es único dentro del grupo entre los documentos vivos — los de la papelera y los de
     * Obsoleto no cuentan (ver índice regulations_group_code_unique). Compara contra el código ya
     * normalizado.
     */
    public static function uniqueCodeRule(int $groupId, ?int $ignoreId = null): \Illuminate\Validation\Rules\Unique
    {
        return \Illuminate\Validation\Rule::unique('regulations', 'code')
            ->where('group_id', $groupId)
            ->whereNull('deleted_at')
            ->whereNull('obsoleted_at')
            ->ignore($ignoreId);
    }

    /** Mismo criterio que uniqueCodeRule(), para revisarlo fuera de un validador. */
    public static function codeTaken(int $groupId, ?string $code, ?int $ignoreId = null): bool
    {
        $code = self::normalizeCode($code);

        return $code !== null && DB::table('regulations')
            ->where('group_id', $groupId)
            ->where('code', $code)
            ->whereNull('deleted_at')
            ->whereNull('obsoleted_at')
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }

    public function directApprovedBy()
    {
        return $this->belongsTo(User::class, 'direct_approved_by');
    }

    /**
     * Guarda (o reemplaza) el documento con la síntesis de cambios que ven los aprobadores. Es uno
     * por proceso, no por versión: se adjunta al establecer el flujo y sirve para las aprobaciones
     * que vengan después hasta que se adjunte otro.
     */
    public function replaceChangeSummary(\Illuminate\Http\UploadedFile $file, User $uploader): void
    {
        $path = $file->store("regulations/{$this->company_id}/{$this->id}/change-summary", 'private');

        if ($old = $this->change_summary_path) {
            \Illuminate\Support\Facades\Storage::disk('private')->delete([$old, $old . '.preview.pdf']);
        }

        $this->update([
            'change_summary_path'          => $path,
            'change_summary_original_name' => $file->getClientOriginalName(),
            'change_summary_mime_type'     => $file->getMimeType(),
            'change_summary_uploaded_by'   => $uploader->id,
            'change_summary_uploaded_at'   => now(),
        ]);
    }

    public const MAX_CHANGE_EVIDENCES = 3;

    public function changeEvidences()
    {
        return $this->hasMany(RegulationChangeEvidence::class)->orderBy('id');
    }

    /** Reglas para las evidencias de apoyo que se suben junto con la síntesis. */
    public static function changeEvidenceRules(): array
    {
        return [
            'change_evidences'   => ['nullable', 'array', 'max:' . self::MAX_CHANGE_EVIDENCES],
            'change_evidences.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:20480'],
            'remove_evidences'   => ['nullable', 'array'],
            'remove_evidences.*' => ['integer'],
        ];
    }

    public static function changeEvidenceMessages(): array
    {
        return [
            'change_evidences.max'     => 'Solo se permiten ' . self::MAX_CHANGE_EVIDENCES . ' evidencias de apoyo.',
            'change_evidences.*.mimes' => 'Las evidencias deben ser imagen (JPG/PNG) o PDF.',
            'change_evidences.*.max'   => 'Cada evidencia puede pesar máximo 20 MB.',
        ];
    }

    /**
     * Quita las evidencias indicadas y agrega las nuevas. Devuelve un mensaje de error (sin tocar
     * nada) si el total quedaría arriba del máximo.
     */
    public function syncChangeEvidences(array $newFiles, array $removeIds, User $uploader): ?string
    {
        $toRemove = $this->changeEvidences()->whereIn('id', $removeIds)->get();
        $total    = $this->changeEvidences()->count() - $toRemove->count() + count($newFiles);

        if ($total > self::MAX_CHANGE_EVIDENCES) {
            return 'Solo se permiten ' . self::MAX_CHANGE_EVIDENCES . ' evidencias de apoyo; quita alguna antes de agregar otra.';
        }

        foreach ($toRemove as $evidence) {
            \Illuminate\Support\Facades\Storage::disk('private')->delete($evidence->path);
            $evidence->delete();
        }

        foreach ($newFiles as $file) {
            $this->changeEvidences()->create([
                'path'          => $file->store("regulations/{$this->company_id}/{$this->id}/change-evidence", 'private'),
                'original_name' => $file->getClientOriginalName(),
                'mime_type'     => $file->getMimeType(),
                'uploaded_by'   => $uploader->id,
            ]);
        }

        return null;
    }

    public function responsables()
    {
        return $this->belongsToMany(User::class, 'regulation_responsables')->withTimestamps();
    }

    public function versions()
    {
        return $this->hasMany(RegulationVersion::class)
            ->orderByDesc('version_number');
    }

    public function currentVersion()
    {
        return $this->hasOne(RegulationVersion::class)
            ->where('is_current', true)
            ->latestOfMany();
    }

    /**
     * Última versión aprobada: la que se publica en Mi espacio. Si el proceso se está editando, la
     * vigente (currentVersion) es la que está en revisión y esta sigue siendo la anterior.
     */
    public function publishedVersion()
    {
        return $this->hasOne(RegulationVersion::class)->ofMany(
            ['version_number' => 'max'],
            fn ($q) => $q->whereNotNull('approved_at')
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** Días antes del vencimiento en que un proceso pasa a "Por vencer" (amarillo). */
    public const DUE_SOON_DAYS = 60;

    /**
     * Filtro "Estado" de la lista de procedimientos: por vigencia (semáforo) o por aprobación.
     * Mismo criterio que statusColor(): vencido desde el día de su fecha, por vencer a 60 días o menos.
     */
    public const STATUS_FILTERS = [
        'Vigencia' => [
            'por_vencer' => 'Por vencer (60 días o menos)',
            'vencido'    => 'Vencido',
            'vigente'    => 'Vigente',
        ],
        'Aprobación' => [
            'aprobado'       => 'Aprobado',
            'liberado'       => 'Liberado (aprobado y vigente)',
            'en_revision'    => 'En revisión / autorización',
            'rechazado'      => 'Rechazado',
            'sin_flujo'      => 'Sin flujo',
            'desactualizado' => 'Desactualizado',
        ],
    ];

    public function scopeWithStatus(\Illuminate\Database\Eloquent\Builder $query, string $status): \Illuminate\Database\Eloquent\Builder
    {
        $validUntil = fn (callable $where) => $query
            ->where(fn ($q) => $q->whereNull('approval_status')->orWhere('approval_status', '!=', 'outdated'))
            ->whereHas('currentVersion', fn ($v) => $where($v->whereNotNull('valid_until')));

        return match ($status) {
            'por_vencer' => $validUntil(fn ($v) => $v->where('valid_until', '>', now())->where('valid_until', '<=', now()->addDays(self::DUE_SOON_DAYS))),
            'vencido'    => $validUntil(fn ($v) => $v->where('valid_until', '<=', now())),
            'vigente'    => $validUntil(fn ($v) => $v->where('valid_until', '>', now()->addDays(self::DUE_SOON_DAYS))),
            'aprobado'       => $query->where('approval_status', 'approved'),
            // Lo que cuenta la tarjeta «Liberados» del inicio de Gestión: aprobado y sin vencer (o sin
            // fecha de vigencia). Vence el día de su fecha, igual que 'vencido'.
            'liberado'       => $query->where('approval_status', 'approved')
                ->whereHas('currentVersion', fn ($v) => $v->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))),
            // "En revisión" sin nivel de flujo no tiene aprobadores: en la lista sale como sin flujo
            // ("Asignar flujo"), así que el filtro lo cuenta igual. Son restos de la regla vieja que
            // dejaba en revisión un aprobado sin flujo al editarlo (antes de dic 2026).
            'en_revision'    => $query->whereIn('approval_status', ['pending_review', 'pending_authorization'])->whereNotNull('impact_level'),
            'rechazado'      => $query->where('approval_status', 'rejected'),
            'sin_flujo'      => $query->where(fn ($q) => $q->whereNull('approval_status')
                ->orWhere(fn ($q) => $q->whereIn('approval_status', ['pending_review', 'pending_authorization'])->whereNull('impact_level'))),
            'desactualizado' => $query->where('approval_status', 'outdated'),
            default          => $query,
        };
    }

    /** Ordena por fecha de vencimiento de la versión vigente: el más cercano a vencer primero. */
    public function scopeOrderByExpiry(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->orderBy(
            RegulationVersion::select('valid_until')
                ->whereColumn('regulation_versions.regulation_id', 'regulations.id')
                ->where('is_current', true)
                ->orderByDesc('id')
                ->limit(1)
        );
    }

    /**
     * Green = active and valid
     * Yellow = near expiry (≤ 60 days) or no version yet
     * Red    = expired
     */
    public function statusColor(): string
    {
        $version = $this->currentVersion;

        // Sin versión, o con versión pero sin vigencia asignada todavía (se asigna solo al
        // aprobarse — ver ApprovalFlowService::processApproval()): no se puede saber si está
        // vigente o no, así que nunca cae en "Vigente" (verde) por default.
        if ($this->approval_status === 'outdated') {
            return 'gray';
        }

        if (! $version || ! $version->valid_until) {
            return $this->approval_status === 'approved' ? 'blue' : 'yellow';
        }

        if ($version->valid_until->isPast()) {
            return 'red';
        }

        if ($version->valid_until->lte(now()->addDays(self::DUE_SOON_DAYS))) {
            return 'yellow';
        }

        return 'green';
    }

    public function statusLabel(): string
    {
        if ($this->approval_status === 'outdated') {
            return 'Desactualizado';
        }

        $version = $this->currentVersion;

        if (! $version || ! $version->valid_until) {
            return $this->approval_status === 'approved' ? 'Aprobado' : 'Pendiente de aprobación';
        }

        return match ($this->statusColor()) {
            'red'    => 'Vencido',
            'yellow' => 'Por vencer',
            default  => 'Vigente',
        };
    }

    public function daysUntilExpiry(): ?int
    {
        $version = $this->currentVersion;

        if (! $version?->valid_until) {
            return null;
        }

        return (int) now()->diffInDays($version->valid_until, false);
    }

    /*
    |--------------------------------------------------------------------------
    | Approval relationships
    |--------------------------------------------------------------------------
    */

    public function annexes(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(
            Regulation::class,
            'regulation_annexes',
            'regulation_id',
            'annexed_regulation_id'
        )->withoutTrashed()->select(['regulations.id', 'regulations.code', 'regulations.name']);
    }

    public function approvals()
    {
        return $this->hasMany(RegulationApproval::class)->orderBy('step_number')->orderBy('id');
    }

    public function approvalStep(int $step)
    {
        return $this->hasMany(RegulationApproval::class)->where('step_number', $step);
    }

    public function pendingApprovals()
    {
        return $this->hasMany(RegulationApproval::class)->where('status', 'pending');
    }

    /*
    |--------------------------------------------------------------------------
    | Approval helpers
    |--------------------------------------------------------------------------
    */

    public function isFullyApproved(): bool
    {
        return $this->approval_status === 'approved';
    }

    public function isRejected(): bool
    {
        return $this->approval_status === 'rejected';
    }

    /**
     * A medio flujo: ya se envió a aprobar pero todavía no hay una decisión final (ni aprobado
     * ni rechazado). Mientras esto sea true, isEditableBy() bloquea cualquier edición — nadie
     * debe alterar el contenido que los aprobadores están revisando en este momento.
     */
    public function hasActiveApprovalFlow(): bool
    {
        return in_array($this->approval_status, ['pending_review', 'pending_authorization'], true);
    }

    public function latestRejectionComment(): ?string
    {
        return $this->approvals()
            ->where('status', 'rejected')
            ->latest('decided_at')
            ->first()
            ?->comments;
    }

    /**
     * Etiqueta "Desactualizado": documento antiguo de referencia que todavía se tiene que
     * actualizar. Solo se puede ver — nadie lo descarga (ni la versión actual ni el historial), y
     * los operativos solo pueden actualizarlo contestando las preguntas del wizard.
     */
    public function isOutdated(): bool
    {
        return $this->approval_status === 'outdated';
    }

    public function allowsDownload(): bool
    {
        return ! $this->isOutdated();
    }

    /**
     * En un documento desactualizado un operativo (responsable) solo edita con el wizard de
     * preguntas: sin editor de texto en línea ni "Info básica". Los admins siguen igual.
     */
    public function onlyWizardEditFor(User $user): bool
    {
        return $this->isOutdated() && ! $user->isProcessAdmin();
    }

    public function approvalStatusLabel(): string
    {
        return self::APPROVAL_STATUSES[$this->approval_status] ?? $this->approval_status;
    }

    public function approvalStatusColor(): string
    {
        return match ($this->approval_status) {
            'approved'              => 'green',
            'rejected'              => 'red',
            'pending_authorization' => 'blue',
            'outdated'              => 'gray',
            default                 => 'yellow',
        };
    }

    public function impactLevelLabel(): string
    {
        return self::IMPACT_LEVELS[$this->impact_level] ?? $this->impact_level ?? '—';
    }

    public function isResponsable(User $user): bool
    {
        return $this->responsables->contains('id', $user->id);
    }

    /**
     * Regla de edición del módulo de Procesos: los admins pueden editar cualquier reglamento al
     * que tengan acceso por empresa/grupo; los operativos SOLO los reglamentos de los que son
     * responsables (nunca por defecto). Ajustar el flujo de aprobación (setFlow) es aparte y sigue
     * siendo exclusivo de admins sin excepción — este método no aplica ahí.
     */
    /** Cambiar responsables desde la lista: admin con Gestión de Procesos y acceso a la empresa. */
    public function canEditResponsablesBy(User $user): bool
    {
        return $user->isAdmin()
            && $this->group_id === $user->group_id
            && $user->hasProcesosGestion()
            && $user->canAccessCompany($this->company);
    }

    public function isEditableBy(User $user): bool
    {
        // A medio flujo, nadie edita — ni siquiera un admin — hasta que se apruebe o rechace:
        // el contenido que se editaría es justo el que los aprobadores están revisando ahora.
        if ($this->hasActiveApprovalFlow()) {
            return false;
        }

        // Sin Gestión de Procesos (solo lectura, o admin/operativo "Solo Cumplimiento") solo se consulta.
        if (! $user->hasProcesosGestion() || ! $user->canAccessCompany($this->company)) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isOperative()) {
            return $this->isResponsable($user);
        }

        return false;
    }

    /**
     * Un operativo sin acceso de edición (no es responsable) puede solicitar que lo agreguen como
     * responsable — así es como pide acceso en vez de editar directamente. No aplica a admins (ya
     * pueden editar) ni a operativos fuera de la empresa/grupo del reglamento.
     */
    public function canRequestAccessFrom(User $user): bool
    {
        return $user->isOperative()
            && $user->hasProcesosGestion()
            && $user->canAccessCompany($this->company)
            && ! $this->isResponsable($user);
    }

    /**
     * Token permanente (sin expiración, no atado a un usuario) para el enlace público — "cualquiera
     * con el enlace puede ver" — usado por el QR para pared. Se genera solo una vez y persiste
     * mientras exista el reglamento, así el mismo QR impreso sigue funcionando siempre.
     */
    /** Está en la carpeta confidencial DIRECCIÓN (solo Consejo y admins de solo Procesos). */
    public function isRestricted(): bool
    {
        return $this->company_id !== null && (bool) DB::table('companies')
            ->where('id', $this->company_id)
            ->value('is_restricted');
    }

    public function ensurePublicShareToken(): string
    {
        if (! $this->public_share_token) {
            $this->update(['public_share_token' => Str::random(48)]);
        }

        return $this->public_share_token;
    }
}
