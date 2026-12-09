<?php

namespace App\Cascadeo\Services;

/**
 * Días de corte semanal del mes. Es la misma rejilla que usan el dashboard KPI
 * (WorkingDaysService::weekRanges) y kpi_procesador.py (cortes_del_mes), para que el
 * "Corte N" de un supervisor sea el mismo "Corte N" que ve su zona en el dashboard:
 *
 *   - desde 2026-08: cada domingo del mes, más el último día si el mes no termina en domingo;
 *   - antes: día 5 y luego bloques de 7 días hasta fin de mes.
 */
final class CutCalendar
{
    public const CUTOVER_YM = 202608;

    /** @return array<int, int> número de corte (1…) => último día que cubre */
    public static function cuts(int $year, int $month): array
    {
        $daysInMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year);
        $cuts        = [];

        if ($year * 100 + $month < self::CUTOVER_YM) {
            $cuts[] = min(5, $daysInMonth);
            for ($start = 6; $start <= $daysInMonth; $start += 7) {
                $cuts[] = min($start + 6, $daysInMonth);
            }
        } else {
            for ($day = 1; $day <= $daysInMonth; $day++) {
                if ((int) date('N', mktime(0, 0, 0, $month, $day, $year)) === 7) {
                    $cuts[] = $day;
                }
            }
            if (empty($cuts) || end($cuts) !== $daysInMonth) {
                $cuts[] = $daysInMonth;
            }
        }

        return array_combine(range(1, count($cuts)), $cuts);
    }

    /**
     * Fracción de la meta mensual que corresponde al corte: días hábiles (lunes a sábado) del 1 al
     * último día del corte ÷ días hábiles del mes, como WorkingDaysService::prorationFactor del
     * dashboard KPI. En el mes en curso el corte abierto se cuenta solo hasta ayer.
     */
    public static function prorationFactor(int $year, int $month, int $week): float
    {
        $cuts = self::cuts($year, $month);
        $day  = $cuts[$week] ?? end($cuts);

        if ($year === (int) now()->year && $month === (int) now()->month) {
            $day = max(1, min($day, (int) now()->day - 1));
        }

        $workdays = fn (int $until) => count(array_filter(
            range(1, $until),
            fn ($d) => (int) date('N', mktime(0, 0, 0, $month, $d, $year)) <= 6
        ));

        $total = $workdays(cal_days_in_month(CAL_GREGORIAN, $month, $year));

        return $total > 0 ? $workdays($day) / $total : 1.0;
    }

    /**
     * Cortes con datos, con el último día que cubre cada uno. Un corte cuenta si los datos ya
     * llegan a su primer día (el último puede ir a medias: se acumula hasta el último día con
     * datos), igual que obtener_cortes_validos() del procesador.
     *
     * @return array<int, int> número de corte => último día acumulado
     */
    public static function cutsWithData(int $year, int $month, int $lastDayWithData): array
    {
        $valid    = [];
        $previous = 0;

        foreach (self::cuts($year, $month) as $week => $day) {
            if ($lastDayWithData < $previous + 1) {
                break;
            }
            $valid[$week] = min($day, $lastDayWithData);
            $previous     = $day;
        }

        return $valid;
    }
}
