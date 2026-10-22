<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiDriverMonth;
use Illuminate\Support\Facades\DB;

/**
 * Venta cero por chofer: la regla de calcular_kpi_ventas_cero() del procesador KPI, pero con el
 * chofer (Num_Emp_FTP del cubo VentasSup) en lugar del ATQ, para atribuirla a su supervisor.
 *
 *   universo   choferes que vendieron en ATQ en la zona el mes anterior o el actual, con al
 *              menos MIN_ACTIVE_DAYS días con venta en alguno de los dos (deja fuera ocasionales)
 *   incidencia cada día hábil (lunes a sábado) hasta el último día con datos sin ninguna venta
 *   excluidos  los del universo sin ninguna venta en el mes (baja, vacaciones, cambio de zona):
 *              no cuentan, se listan aparte para que el supervisor los revise
 *   supervisor el de su última venta del mes
 *   litros     días sin venta × venta diaria del chofer el mes anterior (o del actual si es nuevo)
 */
class DriverZeroSales
{
    public const MIN_ACTIVE_DAYS = 5;

    /**
     * Guarda el resumen por chofer del mes, que será el "mes anterior" del siguiente.
     *
     * @param array<string, array<string, array{name: ?string, sup: ?string, days: array<int, bool>, liters: float}>> $drivers zona => chofer => datos
     */
    public function storeMonth(int $year, int $month, array $drivers): void
    {
        DB::transaction(function () use ($year, $month, $drivers) {
            KpiDriverMonth::where('year', $year)->where('month', $month)->delete();

            foreach ($drivers as $zoneKey => $zoneDrivers) {
                foreach (array_chunk($zoneDrivers, 200, true) as $chunk) {
                    KpiDriverMonth::insert(array_map(fn ($driverKey, $d) => [
                        'zone_key'        => $zoneKey,
                        'year'            => $year,
                        'month'           => $month,
                        'driver_key'      => (string) $driverKey,
                        'driver_name'     => $d['name'],
                        'supervisor_key'  => $d['sup'],
                        'days_with_sales' => count($d['days']),
                        'liters'          => round($d['liters'], 2),
                        'created_at'      => now(),
                        'updated_at'      => now(),
                    ], array_keys($chunk), $chunk));
                }
            }
        });
    }

    /**
     * Resumen por chofer de un mes ya guardado, en la forma que espera compute(); null si ese mes
     * nunca se cargó.
     *
     * @return array<string, array<string, array{name: ?string, sup: ?string, days: int, liters: float}>>|null zona => chofer => datos
     */
    public static function storedMonth(int $year, int $month): ?array
    {
        $rows = KpiDriverMonth::where('year', $year)->where('month', $month)->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $months = [];
        foreach ($rows as $row) {
            $months[$row->zone_key][$row->driver_key] = [
                'name' => $row->driver_name, 'sup' => $row->supervisor_key, 'days' => $row->days_with_sales, 'liters' => $row->liters,
            ];
        }

        return $months;
    }

    /** Lo leído del cubo (SalesCubeLoader::aggregate) en la forma de storedMonth(). */
    public static function summarizeMonth(array $drivers): array
    {
        return array_map(fn ($zone) => array_map(fn ($d) => [
            'name' => $d['name'], 'sup' => $d['sup'], 'days' => count($d['days']), 'liters' => $d['liters'],
        ], $zone), $drivers);
    }

    /**
     * Venta cero de una zona, por supervisor.
     *
     * @param array<string, array{name: ?string, sup: ?string, days: array<int, bool>, liters: float}> $current  chofer => venta del mes, por día
     * @param array<string, array{name: ?string, sup: ?string, days: int, liters: float}>             $previous chofer => resumen del mes anterior
     * @return array<string, array{rows: array, inactive: array}> supervisor => choferes con días sin venta / sin actividad
     */
    public function compute(array $current, array $previous, int $year, int $month, int $lastDay): array
    {
        if ($lastDay < 1) {
            return [];
        }

        $workdays = array_filter(
            range(1, $lastDay),
            fn ($day) => (int) date('N', mktime(0, 0, 0, $month, $day, $year)) !== 7
        );

        $bySupervisor = [];

        foreach (array_unique(array_merge(array_keys($current), array_keys($previous))) as $driverKey) {
            $driverKey = (string) $driverKey;
            $now       = $current[$driverKey] ?? null;
            $before    = $previous[$driverKey] ?? null;

            $activeDays = max(count($now['days'] ?? []), $before['days'] ?? 0);
            if ($activeDays < self::MIN_ACTIVE_DAYS) {
                continue;
            }

            $name = $now['name'] ?? $before['name'] ?? $driverKey;
            $sup  = $now['sup'] ?? $before['sup'] ?? '';

            if ($now === null) {
                $bySupervisor[$sup]['inactive'][] = ['chofer' => $driverKey, 'nombre' => $name];
                continue;
            }

            $zeroDays = count(array_filter($workdays, fn ($day) => ! isset($now['days'][$day])));
            if ($zeroDays === 0) {
                $bySupervisor[$sup]['rows'] ??= [];
                continue;
            }

            $rate = ($before['days'] ?? 0) > 0
                ? $before['liters'] / $before['days']
                : $now['liters'] / max(count($now['days']), 1);

            $bySupervisor[$sup]['rows'][] = [
                'chofer' => $driverKey,
                'nombre' => $name,
                'dias'   => $zeroDays,
                'tasa'   => round($rate, 1),
                'litros' => round($zeroDays * $rate, 0),
            ];
        }

        foreach ($bySupervisor as &$group) {
            $group['rows']     ??= [];
            $group['inactive'] ??= [];
            usort($group['rows'], fn ($a, $b) => [$b['dias'], $b['litros']] <=> [$a['dias'], $a['litros']]);
        }
        unset($group);

        return $bySupervisor;
    }
}
