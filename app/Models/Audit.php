<?php

namespace App\Models;

use App\Notifications\AuditScheduledNotification;
use App\Notifications\AuditUpcomingNotification;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Auditoría de un proceso dentro del plan anual del auditor. Desde el lado del auditado solo es
 * informativa: el auditor fija la fecha y al auditado le llega el aviso unos días antes
 * (config auditorias.aviso_dias_antes); hasta entonces no la ve. La auditoría se hace en vivo por
 * Teams; el checklist sale del proceso.
 */
class Audit extends Model
{
    public const STATUS_PLANNED   = 'programada';
    public const STATUS_COMPLETED = 'realizada';
    public const STATUS_CANCELLED = 'cancelada';

    protected $fillable = [
        'group_id', 'company_id', 'regulation_id', 'auditor_id',
        'planned_for', 'scheduled_at', 'started_at', 'status', 'result', 'completed_at', 'notice_sent_at', 'short_notice_at',
        'score', 'conclusions', 'attendance', 'reschedule_reason',
    ];

    /** Largo máximo del motivo de una reprogramación. */
    public const RESCHEDULE_REASON_MAX = 500;

    protected function casts(): array
    {
        return [
            'planned_for'    => 'date',
            'scheduled_at'   => 'datetime',
            'started_at'     => 'datetime',
            'completed_at'   => 'datetime',
            'notice_sent_at' => 'datetime',
            'short_notice_at' => 'datetime',
            'attendance'     => 'array',
            'score'          => 'integer',
        ];
    }

    // Estado como lo ve el auditor.
    public const STAGE_UNSCHEDULED = 'Sin fecha';
    public const STAGE_SCHEDULED   = 'Programada';
    public const STAGE_READY       = 'Por iniciar'; // ya llegó el día; el auditor la inicia con el botón
    public const STAGE_CAPTURE     = 'En curso';    // iniciada: se captura el checklist
    public const STAGE_DONE        = 'Finalizada';

    public function checklistItems(): HasMany
    {
        return $this->hasMany(AuditChecklistItem::class)->orderBy('position')->orderBy('id');
    }

    /** Auditorías que ve un usuario en Auditorías: el auditor las suyas; un admin, las de su grupo. */
    public function scopeVisibleToAuditor(Builder $query, User $user): Builder
    {
        return $user->isAdmin()
            ? $query->where('group_id', $user->group_id)
            : $query->where('auditor_id', $user->id);
    }

    public function isVisibleToAuditor(User $user): bool
    {
        return $user->isAdmin() ? $this->group_id === $user->group_id : $this->auditor_id === $user->id;
    }

    /** Solo el auditor asignado captura y decide; un admin puede consultar. */
    public function isRunBy(User $user): bool
    {
        return $this->auditor_id === $user->id;
    }

    /**
     * Sin fecha / Programada / Por iniciar (ya llegó el día) / En curso (el auditor la inició) /
     * Finalizada.
     */
    public function auditorStage(): string
    {
        return match (true) {
            $this->status === self::STATUS_COMPLETED => self::STAGE_DONE,
            $this->started_at !== null               => self::STAGE_CAPTURE,
            $this->scheduled_at === null             => self::STAGE_UNSCHEDULED,
            $this->scheduled_at->copy()->startOfDay()->lte(self::localNow()) => self::STAGE_READY,
            default                                  => self::STAGE_SCHEDULED,
        };
    }

    /** El checklist se captura solo ya iniciada y antes de finalizarla. */
    public function isCapturable(): bool
    {
        return $this->status === self::STATUS_PLANNED && $this->started_at !== null;
    }

    /** El auditor ya puede iniciarla: llegó el día y no se ha iniciado. */
    public function canStart(): bool
    {
        return $this->status === self::STATUS_PLANNED && $this->auditorStage() === self::STAGE_READY;
    }

    /** Inicia la auditoría (queda la hora, en el reloj del cliente como scheduled_at). */
    public function start(): void
    {
        $this->update(['started_at' => self::localNow()]);
    }

    /** "25 de noviembre de 2026, 10:05" */
    public function startedLabel(): ?string
    {
        return $this->started_at?->locale('es')->isoFormat('D [de] MMMM [de] YYYY, HH:mm');
    }

    /** "18 nov 2026" */
    public function shortDateLabel(): string
    {
        return ($this->completed_at ?? $this->scheduled_at)?->locale('es')->isoFormat('DD MMM YYYY') ?? 'Sin fecha';
    }

    /** @return int[] */
    public function attendeeIds(): array
    {
        return array_map('intval', $this->attendance ?? []);
    }

    public function regulation(): BelongsTo
    {
        return $this->belongsTo(Regulation::class)->withoutGlobalScopes();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditor_id');
    }

    public function auditees(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function findings(): HasMany
    {
        return $this->hasMany(AuditFinding::class);
    }

    /** Auditorías donde el usuario es auditado. */
    public function scopeForAuditee(Builder $query, User $user): Builder
    {
        return $query->whereHas('auditees', fn ($q) => $q->where('users.id', $user->id));
    }

    /**
     * "Ahora" con el reloj del cliente (config auditorias.zona_horaria). scheduled_at se guarda tal
     * como lo escribe el auditor (hora de México) en una columna sin zona; el sistema corre en UTC,
     * así que se compara contra la hora local con la misma etiqueta de zona que la columna.
     */
    public static function localNow(): Carbon
    {
        return Carbon::now(config('auditorias.zona_horaria', 'America/Mexico_City'))
            ->shiftTimezone(config('app.timezone'));
    }

    /** Ya pasó la fecha y hora (en el reloj del cliente). */
    public static function isPastLocal(CarbonInterface $at): bool
    {
        return $at->lt(self::localNow());
    }

    /** Días antes de la fecha en que se avisa al auditado (config auditorias.aviso_dias_antes). */
    public static function noticeDays(): int
    {
        return max(0, (int) config('auditorias.aviso_dias_antes', 3));
    }

    /** Anticipación mínima en horas (config auditorias.horas_minimas_aviso). */
    public static function minNoticeHours(): int
    {
        return max(0, (int) config('auditorias.horas_minimas_aviso', 48));
    }

    /** La fecha cae dentro de las horas mínimas: se puede, pero el auditor tiene que confirmarlo. */
    public static function isShortNotice(CarbonInterface $at): bool
    {
        return $at->lt(self::localNow()->addHours(self::minNoticeHours()));
    }

    /**
     * Programadas con poca anticipación que todavía no se hacen: lo que ve en la campana quien
     * recibe los avisos de auditorías.
     */
    public function scopeShortNoticeUpcoming(Builder $query, int $groupId): Builder
    {
        return $query->where('group_id', $groupId)
            ->where('status', self::STATUS_PLANNED)
            ->whereNull('started_at')
            ->whereNotNull('short_notice_at')
            ->where('scheduled_at', '>=', self::localNow());
    }

    /** Último día que cae dentro del aviso: una auditoría con fecha hasta ese día ya se avisa. */
    private static function noticeLimit(?CarbonInterface $now = null): CarbonInterface
    {
        return ($now ?? self::localNow())->copy()->startOfDay()->addDays(self::noticeDays());
    }

    /**
     * El auditado ya puede saber de ella: ya se le avisó, o el auditor fijó una fecha que cae dentro
     * de los días de aviso. Sin fecha, o con la fecha más lejos, para él todavía no existe.
     */
    public function scopeNoticeStarted(Builder $query, ?CarbonInterface $now = null): Builder
    {
        return $query->where(fn ($q) => $q->whereNotNull('notice_sent_at')
            ->orWhere(fn ($q) => $q->whereNotNull('scheduled_at')->whereDate('scheduled_at', '<=', self::noticeLimit($now))));
    }

    /** Activas para el auditado: programadas y ya avisadas (o dentro de los días de aviso). */
    public function scopeActiveForAuditee(Builder $query, User $user): Builder
    {
        return $query->forAuditee($user)->noticeStarted()->where('status', self::STATUS_PLANNED);
    }

    /** Programadas con fecha dentro de los días de aviso (sin las ya pasadas) y sin aviso enviado. */
    public function scopeNoticeDue(Builder $query, ?CarbonInterface $now = null): Builder
    {
        return $query->where('status', self::STATUS_PLANNED)
            ->whereNull('notice_sent_at')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '>=', ($now ?? self::localNow())->copy())
            ->whereDate('scheduled_at', '<=', self::noticeLimit($now));
    }

    public function isNoticeDue(?CarbonInterface $now = null): bool
    {
        return $this->status === self::STATUS_PLANNED
            && $this->notice_sent_at === null
            && $this->scheduled_at !== null
            && $this->scheduled_at->gte($now ?? self::localNow())
            && $this->scheduled_at->copy()->startOfDay()->lte(self::noticeLimit($now));
    }

    /** Manda el aviso "tienes una auditoría" a los auditados activos y lo marca como enviado. */
    public function sendNotice(): int
    {
        $auditees = $this->auditees()->where('status', 'active')->get();
        foreach ($auditees as $auditee) {
            $auditee->notify(new AuditUpcomingNotification($this));
        }

        $this->update(['notice_sent_at' => now()]);

        return $auditees->count();
    }

    /** "noviembre 2026" */
    public function plannedMonthLabel(): string
    {
        return $this->planned_for->locale('es')->isoFormat('MMMM YYYY');
    }

    /** "18 de noviembre de 2026, 10:00" */
    public function scheduledLabel(): ?string
    {
        // isoFormat y no translatedFormat: con las letras escapadas de "de" translatedFormat se
        // quedaba en un ciclo infinito.
        return $this->scheduled_at?->locale('es')->isoFormat('D [de] MMMM [de] YYYY, HH:mm');
    }

    /**
     * El auditor fija (o cambia) el día y la hora. El auditado se entera unos días antes
     * (aviso_dias_antes): si la fecha ya cae dentro de ese plazo, el aviso sale ahora; si no, lo
     * manda audits:notify-upcoming cuando llegue. Si ya se le había avisado, se le avisa del cambio.
     * $reason es el motivo de la reprogramación: se guarda solo el último (al ponerla por primera vez, null).
     * Con menos de las horas mínimas (ya confirmado por el auditor) queda marcada en short_notice_at;
     * como cae dentro de los días de aviso, a los auditados les llega el correo en este momento.
     */
    public function schedule(CarbonInterface $at, ?string $reason = null): void
    {
        $this->update([
            'scheduled_at'      => Carbon::instance($at),
            'reschedule_reason' => $reason,
            'short_notice_at'   => self::isShortNotice($at) ? now() : null,
        ]);

        if ($this->status !== self::STATUS_PLANNED) {
            return;
        }

        if ($this->notice_sent_at !== null) {
            foreach ($this->auditees()->where('status', 'active')->get() as $auditee) {
                $auditee->notify(new AuditScheduledNotification($this, rescheduled: true));
            }

            return;
        }

        if ($this->isNoticeDue() || $this->short_notice_at !== null) {
            $this->sendNotice();
        }
    }
}
