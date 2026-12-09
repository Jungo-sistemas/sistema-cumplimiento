<?php

namespace App\Services;

use App\Models\Audit;
use App\Models\Regulation;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Calendario de auditorías: cuándo le toca a cada proceso.
 *
 *  - Proceso nuevo (nunca auditado): la primera auditoría toca a los
 *    config('auditorias.primera_auditoria_meses') meses de que se creó o cargó, sin importar el impacto.
 *  - Ya auditado: a partir de la última auditoría finalizada, cada
 *    config('auditorias.frecuencia_meses')[evaluation_impact] meses (alto 3, medio 6, bajo 12).
 *  - Sin impacto para evaluación y ya auditado: no se puede calcular (hay que asignarlo en Procesos).
 */
class AuditCalendarService
{
    public const STATUS_OVERDUE   = 'Vencida';
    public const STATUS_THIS_MONTH = 'Toca este mes';
    public const STATUS_SCHEDULED = 'Programada';
    public const STATUS_ON_TIME   = 'En tiempo';
    public const STATUS_NO_IMPACT = 'Sin impacto';

    /** Meses entre auditorías para un impacto, o null si no tiene. */
    public static function frequencyMonths(?string $impact): ?int
    {
        $months = config('auditorias.frecuencia_meses', [])[$impact ?? ''] ?? null;

        return $months ? (int) $months : null;
    }

    public static function firstAuditMonths(): int
    {
        return max(1, (int) config('auditorias.primera_auditoria_meses', 3));
    }

    /** "Cada 3 meses", "Cada 6 meses", "Cada año". */
    public static function frequencyLabel(?int $months): string
    {
        return match (true) {
            $months === null => 'Sin definir',
            $months === 12   => 'Cada año',
            $months % 12 === 0 => 'Cada ' . ($months / 12) . ' años',
            default          => "Cada {$months} meses",
        };
    }

    /**
     * Fecha en que le toca la siguiente auditoría a un proceso. $lastCompleted es la fecha de su
     * última auditoría finalizada (null = nunca se ha auditado → regla de proceso nuevo).
     */
    public static function nextDue(Regulation $regulation, ?CarbonInterface $lastCompleted): ?Carbon
    {
        if ($lastCompleted === null) {
            return $regulation->created_at
                ? Carbon::instance($regulation->created_at)->startOfDay()->addMonthsNoOverflow(self::firstAuditMonths())
                : null;
        }

        $months = self::frequencyMonths($regulation->evaluation_impact);

        return $months ? Carbon::instance($lastCompleted)->startOfDay()->addMonthsNoOverflow($months) : null;
    }

    /**
     * Resumen por auditor para el líder de auditores (admin): cuántos procesos tiene a cargo, cuántas
     * repeticiones le tocan en la franja de 12 meses, cuántas lleva realizadas en el último año y
     * cuántas tiene vencidas, este mes o ya programadas. Al final, "Sin auditor": procesos que nadie
     * ha auditado ni programado todavía.
     *
     * @param  Collection<int, object>  $rows  salida de rows()
     * @param  Collection<int, \App\Models\User>  $auditors  auditores del grupo
     */
    public function byAuditor(Collection $rows, Collection $auditors): Collection
    {
        $people = $auditors->keyBy('id');
        foreach ($rows as $row) {
            if ($row->auditor && ! $people->has($row->auditor->id)) {
                $people->put($row->auditor->id, $row->auditor);
            }
        }

        $done = $rows->flatMap(fn ($r) => $r->doneLastYear)->groupBy('auditor_id')->map->count();

        $summary = $people->sortBy('name')->map(function ($auditor) use ($rows, $done) {
            $mine = $rows->filter(fn ($r) => $r->auditor?->id === $auditor->id);

            return $this->summaryRow($auditor->id, $auditor->name, $mine, $done[$auditor->id] ?? 0);
        })->values();

        $unassigned = $rows->filter(fn ($r) => $r->auditor === null);
        if ($unassigned->isNotEmpty()) {
            $summary->push($this->summaryRow('sin', 'Sin auditor', $unassigned, 0));
        }

        return $summary;
    }

    private function summaryRow(int|string $id, string $name, Collection $rows, int $done): object
    {
        return (object) [
            'id'         => $id,
            'name'       => $name,
            'processes'  => $rows->count(),
            'expected'   => $rows->sum(fn ($r) => count($r->dueMonths)),
            'done'       => $done,
            'overdue'    => $rows->where('status', self::STATUS_OVERDUE)->count(),
            'thisMonth'  => $rows->where('status', self::STATUS_THIS_MONTH)->count(),
            'scheduled'  => $rows->where('status', self::STATUS_SCHEDULED)->count(),
        ];
    }

    /**
     * Una fila por proceso con todo lo que muestra el calendario. $months: los meses de la franja
     * (primer día de cada uno), para marcar en cuáles le toca.
     *
     * @param  Collection<int, Regulation>  $regulations
     * @param  Collection<int, Carbon>  $months
     */
    public function rows(Collection $regulations, Collection $months, ?CarbonInterface $today = null): Collection
    {
        $today = Carbon::instance($today ?? Audit::localNow())->startOfDay();
        $ids = $regulations->pluck('id');

        // Última finalizada de cada proceso (su fecha y quién la hizo).
        $lastCompleted = Audit::whereIn('regulation_id', $ids)
            ->where('status', Audit::STATUS_COMPLETED)
            ->whereNotNull('completed_at')
            ->with('auditor:id,name')
            ->orderByDesc('completed_at')
            ->get(['id', 'regulation_id', 'auditor_id', 'completed_at'])
            ->groupBy('regulation_id')
            ->map->first();

        // Realizadas en los últimos 12 meses, para ver cuántas repeticiones lleva cada auditor.
        $completedLastYear = Audit::whereIn('regulation_id', $ids)
            ->where('status', Audit::STATUS_COMPLETED)
            ->where('completed_at', '>=', $today->copy()->subYear())
            ->get(['id', 'regulation_id', 'auditor_id'])
            ->groupBy('regulation_id');

        $planned = Audit::whereIn('regulation_id', $ids)
            ->where('status', Audit::STATUS_PLANNED)
            ->with('auditor:id,name')
            ->orderByRaw('scheduled_at IS NULL, scheduled_at')
            ->get(['id', 'regulation_id', 'auditor_id', 'scheduled_at'])
            ->groupBy('regulation_id')
            ->map->first();

        $windowEnd = $months->last()?->copy()->endOfMonth();

        return $regulations->map(function (Regulation $regulation) use ($lastCompleted, $completedLastYear, $planned, $today, $windowEnd) {
            $lastAudit = $lastCompleted[$regulation->id] ?? null;
            $last = $lastAudit?->completed_at ? Carbon::instance($lastAudit->completed_at) : null;
            $isNew = $last === null;
            $frequency = self::frequencyMonths($regulation->evaluation_impact);
            $next = self::nextDue($regulation, $last);
            $plannedAudit = $planned[$regulation->id] ?? null;

            // Meses de la franja en que le toca: la próxima y, con impacto, las siguientes según su
            // frecuencia. Si ya está vencida, cuenta como pendiente este mes y se proyecta desde hoy.
            $dueMonths = [];
            if ($next && $windowEnd) {
                $cursor = $next->lt($today) ? $today->copy() : $next->copy();
                while ($cursor->lte($windowEnd)) {
                    $dueMonths[] = $cursor->format('Y-m');
                    if (! $frequency) {
                        break;
                    }
                    $cursor = $cursor->copy()->addMonthsNoOverflow($frequency);
                }
            }

            $status = match (true) {
                $plannedAudit !== null                  => self::STATUS_SCHEDULED,
                $next === null                          => self::STATUS_NO_IMPACT,
                $next->lt($today)                       => self::STATUS_OVERDUE,
                $next->isSameMonth($today)              => self::STATUS_THIS_MONTH,
                default                                 => self::STATUS_ON_TIME,
            };

            return (object) [
                'regulation'   => $regulation,
                'company'      => $regulation->company?->procesos_name ?? $regulation->company?->name,
                'impact'       => $regulation->evaluation_impact,
                'impactLabel'  => Regulation::EVALUATION_IMPACTS[$regulation->evaluation_impact ?? ''] ?? 'Sin impacto',
                'frequency'    => $frequency,
                'isNew'        => $isNew,
                'ruleLabel'    => $isNew
                    ? 'Primera auditoría: a los ' . self::firstAuditMonths() . ' meses de creado'
                    : self::frequencyLabel($frequency),
                'lastAudit'    => $last,
                'nextDue'      => $next,
                'planned'      => $plannedAudit,
                'status'       => $status,
                'dueMonths'    => $dueMonths,
                // Quién lo audita: el de la programada; si no hay, quien hizo la última.
                'auditor'      => $plannedAudit?->auditor ?? $lastAudit?->auditor,
                'doneLastYear' => $completedLastYear[$regulation->id] ?? collect(),
            ];
        });
    }
}
