<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiLeverValue;
use App\Cascadeo\Models\OrgNode;
use Illuminate\Support\Collection;

/**
 * Catálogo de "palancas medidas": indicadores de apoyo que se muestran debajo de un KPI de la
 * boleta, sin calificar. Cada palanca guarda un resumen y un listado (choferes o ATQs).
 *
 *   kpi      KPI de la boleta junto al que se muestra
 *   summary  campos del resumen: [campo, etiqueta, unidad]
 *   columns  columnas del listado: [campo, encabezado, unidad]
 *
 * Fuentes provisionales del piloto (ver KPIs/PLAN_DE_TRABAJO.md):
 *   venta_cero_choferes  calculada aquí desde el cubo VentasSup (DriverZeroSales)
 *   kpi_*                listados por ATQ del dashboard KPI (kpi_detail_items, KpiDashboardDetailLoader)
 */
final class Levers
{
    public const VENTA_CERO_CHOFERES = 'venta_cero_choferes';
    public const VENTA_DIARIA        = 'venta_diaria_atq';
    public const CLIENTES_NUEVOS     = 'clientes_nuevos';
    public const MIX_CREDITO         = 'mix_credito';
    public const META_CONTADO_CHOFERES = 'meta_contado_choferes';
    public const DESCUENTOS          = 'descuentos';
    public const EFICIENCIA          = 'eficiencia';

    /** Palancas de solo resumen (sin listado): en la vista anual se promedian los meses. */
    private const AVERAGED = [self::DESCUENTOS, self::EFICIENCIA];

    public const DEFINITIONS = [
        self::DESCUENTOS => [
            'kpi'     => 'margen_contribucion',
            'label'   => 'Descuentos (centavos por litro)',
            'note'    => 'Descuento promedio por litro (PPTOS INDICADORES de Finanzas): real, plan y año anterior.',
            'summary' => [['real', '¢/L real', 'decimal2'], ['plan', '¢/L plan', 'decimal2'], ['anio_anterior', '¢/L año anterior', 'decimal2']],
            'columns' => [],
        ],
        self::EFICIENCIA => [
            'kpi'     => 'margen_contribucion',
            'label'   => '% de eficiencia',
            'note'    => 'Inventario ÷ (venta − inventario), en litros (ER de Finanzas; misma fórmula que el dashboard KPI). Más es mejor.',
            'summary' => [['real', 'real', 'porcentaje'], ['plan', 'plan', 'porcentaje']],
            'columns' => [],
        ],
        self::META_CONTADO_CHOFERES => [
            'kpi'     => 'litros_vendidos',
            'label'   => 'Cumplimiento de meta de contado por chofer',
            'note'    => 'Venta de contado de cada chofer o despachador contra su meta de contado (base de metas), prorrateada al último corte. Incluye a los que no vendieron. Ordenado de menor a mayor cumplimiento.',
            'summary' => [['choferes', 'con meta', 'unidades'], ['en_meta', 'en meta', 'unidades'], ['pct', 'cumplimiento del grupo', 'porcentaje']],
            'columns' => [['nombre', 'Chofer / despachador', 'texto'], ['meta', 'Meta del mes', 'litros'], ['meta_corte', 'Meta al corte', 'litros'], ['contado', 'Contado', 'litros'], ['pct', 'Cumplimiento', 'porcentaje']],
        ],
        self::VENTA_DIARIA => [
            'kpi'     => 'litros_vendidos',
            'label'   => 'Venta diaria por chofer ATQ',
            'note'    => 'Litros ÷ días con venta de cada chofer ATQ del supervisor en el mes. Ordenado de menor a mayor venta diaria.',
            'summary' => [['choferes', 'choferes', 'unidades'], ['diaria', 'por chofer por día (promedio)', 'litros']],
            'columns' => [['nombre', 'Chofer', 'texto'], ['dias', 'Días con venta', 'unidades'], ['litros', 'Litros', 'litros'], ['diaria', 'Venta diaria', 'litros']],
        ],
        self::MIX_CREDITO => [
            'kpi'     => 'margen_contribucion',
            'label'   => 'Mix crédito vs contado',
            'note'    => 'Litros del mes por condición de pago.',
            'summary' => [['pct_credito', 'a crédito', 'porcentaje'], ['credito', 'crédito', 'litros'], ['contado', 'contado', 'litros']],
            'columns' => [],
        ],
        self::CLIENTES_NUEVOS => [
            'kpi'     => 'litros_nuevos_clientes',
            'label'   => 'Clientes nuevos del mes',
            'note'    => 'Clientes sin compras en los 6 meses anteriores (definición provisional) que compraron a crédito; solo cuentan sus litros a crédito. Se listan los de más litros.',
            'summary' => [['clientes', 'clientes', 'unidades'], ['litros', 'a crédito', 'litros']],
            'columns' => [['cliente', 'Clave', 'texto'], ['nombre', 'Cliente', 'texto'], ['litros', 'Litros a crédito del mes', 'litros']],
        ],
        self::VENTA_CERO_CHOFERES => [
            'kpi'     => 'litros_vendidos',
            'label'   => 'Venta cero por chofer',
            'note'    => 'Días hábiles (lunes a sábado) sin venta de los choferes ATQ activos. Litros perdidos = días sin venta × venta diaria del chofer en el mes anterior.',
            'summary' => [['choferes', 'choferes', 'unidades'], ['dias', 'días sin venta', 'unidades'], ['litros', 'perdidos (est.)', 'litros']],
            'columns' => [['nombre', 'Chofer', 'texto'], ['dias', 'Días sin venta', 'unidades'], ['tasa', 'Venta diaria', 'litros'], ['litros', 'Litros perdidos', 'litros']],
        ],
        'kpi_venta_cero' => [
            'kpi'     => 'litros_vendidos',
            'label'   => 'Venta cero por ATQ',
            'note'    => 'Del dashboard KPI: días hábiles sin venta por ATQ y litros perdidos estimados.',
            'summary' => [['atqs', 'ATQs', 'unidades'], ['dias_sin_venta', 'días sin venta', 'unidades'], ['litros_perdidos_estimados', 'perdidos (est.)', 'litros']],
            'columns' => [['num_eco', 'Económico', 'texto'], ['nombre', 'ATQ', 'texto'], ['dias_sin_venta', 'Días sin venta', 'unidades'], ['litros_perdidos_estimados', 'Litros perdidos', 'litros']],
        ],
        'kpi_venta_cero_15' => [
            'kpi'     => 'litros_vendidos',
            'label'   => 'ATQs con más de 15 días en venta cero',
            'note'    => 'Del dashboard KPI: racha máxima de días seguidos sin venta.',
            'summary' => [['atqs', 'ATQs', 'unidades']],
            'columns' => [['num_eco', 'Económico', 'texto'], ['nombre', 'ATQ', 'texto'], ['racha_dias', 'Racha (días)', 'unidades'], ['venta', 'Venta del mes', 'litros']],
        ],
        'kpi_atq_bajo_objetivo' => [
            'kpi'     => 'litros_vendidos',
            'label'   => 'ATQs proyectando bajo 15,000 L',
            'note'    => 'Del dashboard KPI: ATQs cuya venta proyectada del mes queda bajo el objetivo.',
            'summary' => [['atqs', 'ATQs', 'unidades'], ['faltante', 'faltante', 'litros']],
            'columns' => [['num_eco', 'Económico', 'texto'], ['nombre', 'ATQ', 'texto'], ['venta', 'Venta', 'litros'], ['faltante', 'Faltante', 'litros']],
        ],
        'kpi_atq_bajo_servicios' => [
            'kpi'     => 'litros_vendidos',
            'label'   => 'ATQs bajo 15 servicios diarios',
            'note'    => 'Del dashboard KPI: días con menos de 15 servicios y pérdida estimada.',
            'summary' => [['atqs', 'ATQs', 'unidades'], ['perdida_estimada', 'perdidos (est.)', 'litros']],
            'columns' => [['num_eco', 'Económico', 'texto'], ['nombre', 'ATQ', 'texto'], ['dias_bajo_objetivo', 'Días bajo objetivo', 'unidades'], ['servicios_promedio_general', 'Servicios promedio', 'decimal'], ['perdida_estimada', 'Litros perdidos', 'litros']],
        ],
    ];

    /** Resumen de un listado: número de renglones (choferes / atqs) y suma de los campos del resumen. */
    public static function summarize(string $key, array $rows, array $extra = []): array
    {
        $summary = [];

        foreach (self::DEFINITIONS[$key]['summary'] as [$field]) {
            $summary[$field] = in_array($field, ['choferes', 'atqs', 'clientes'], true)
                ? count($rows)
                : round(array_sum(array_map(fn ($row) => (float) ($row[$field] ?? 0), $rows)), 2);
        }

        return array_merge($summary, $extra); // $extra puede reemplazar un total que no es suma (p. ej. un promedio)
    }

    /**
     * Palancas con datos de un nodo, agrupadas por la clave del KPI junto al que van. En la vista
     * anual se acumulan los meses de enero al mes elegido (merge()).
     *
     * @return Collection<string, Collection<int, array{key: string, def: array, value: KpiLeverValue}>>
     */
    public static function forNode(OrgNode $node, int $year, int $month, bool $annual = false): Collection
    {
        $hidden  = config('cascadeo.palancas_ocultas', []);
        $profile = $node->cascadeoProfile();
        $visible = array_filter(
            array_keys(self::DEFINITIONS),
            fn ($key) => ! in_array($key, $hidden, true) && ! in_array("{$key}:{$profile}", $hidden, true)
        );

        $values = KpiLeverValue::where('org_node_id', $node->id)
            ->where('year', $year)
            ->whereIn('month', $annual ? range(1, $month) : [$month])
            ->whereIn('lever_key', $visible)
            ->orderBy('month')
            ->get();

        if ($annual) {
            $values = $values->groupBy('lever_key')->map(fn ($months, $key) => self::merge($key, $months))->values();
        }

        return $values
            ->sortBy(fn ($value) => array_search($value->lever_key, array_keys(self::DEFINITIONS), true))
            ->map(fn ($value) => ['key' => $value->lever_key, 'def' => self::DEFINITIONS[$value->lever_key], 'value' => $value])
            ->groupBy(fn ($lever) => $lever['def']['kpi']);
    }

    /**
     * Acumula una palanca de varios meses en un solo valor (sin guardar): los listados se suman por
     * chofer, cliente o ATQ y los valores derivados (venta diaria, tasa, %) se recalculan con los
     * totales, nunca se suman.
     *
     * @param Collection<int, KpiLeverValue> $months en orden de mes
     */
    public static function merge(string $key, Collection $months): KpiLeverValue
    {
        $last = $months->last();

        // Palancas de solo resumen con valores por litro o porcentaje: promedio de los meses.
        if (in_array($key, self::AVERAGED, true)) {
            $fields  = array_unique(array_merge(...$months->map(fn ($v) => array_keys($v->summary ?? []))->all()));
            $summary = [];
            foreach ($fields as $f) {
                $vals = $months->map(fn ($v) => $v->summary[$f] ?? null)->filter(fn ($v) => is_numeric($v));
                $summary[$f] = $vals->isNotEmpty() ? round($vals->avg(), 2) : null;
            }

            return self::merged($key, $last, $months, [], $summary);
        }

        // Mix: solo resumen.
        if ($key === self::MIX_CREDITO) {
            $credito = $months->sum(fn ($v) => (float) ($v->summary['credito'] ?? 0));
            $contado = $months->sum(fn ($v) => (float) ($v->summary['contado'] ?? 0));

            return self::merged($key, $last, $months, [], [
                'pct_credito' => $credito + $contado > 0 ? round($credito / ($credito + $contado) * 100, 1) : 0,
                'credito'     => $credito,
                'contado'     => $contado,
            ]);
        }

        // Listados: renglones del mismo chofer / cliente / ATQ se suman.
        $idField = collect(['chofer', 'cliente', 'id'])->first(fn ($f) => $months->contains(fn ($v) => isset(($v->detail ?? [])[0][$f])));
        $derived = ['tasa', 'diaria', 'pct', 'servicios_promedio_general', 'tasa_diaria_L', 'racha_dias', 'racha_minima', 'num_eco'];
        $rows    = [];

        foreach ($months as $value) {
            foreach ($value->detail ?? [] as $row) {
                $id  = $idField ? (string) ($row[$idField] ?? '') : (string) count($rows);
                $acc = $rows[$id] ?? $row;

                if (isset($rows[$id])) {
                    foreach ($row as $field => $v) {
                        if (is_numeric($v) && ! in_array($field, $derived, true) && $field !== $idField) {
                            $acc[$field] = (float) ($acc[$field] ?? 0) + (float) $v;
                        }
                    }
                }
                $rows[$id] = $acc;
            }
        }

        $rows = array_values(array_map(fn ($r) => self::derive($key, $r), $rows));

        [$rows, $extra] = match ($key) {
            self::VENTA_CERO_CHOFERES   => [self::sortBy($rows, 'dias', true), ['sin_actividad' => $last->summary['sin_actividad'] ?? []]],
            self::VENTA_DIARIA          => [self::sortBy($rows, 'diaria', false), [
                'diaria' => ($d = array_sum(array_column($rows, 'dias'))) > 0 ? round(array_sum(array_column($rows, 'litros')) / $d, 0) : 0,
            ]],
            self::META_CONTADO_CHOFERES => [self::sortBy($rows, 'pct', false), [
                'en_meta' => count(array_filter($rows, fn ($r) => ($r['pct'] ?? 0) >= 100)),
                'pct'     => ($t = array_sum(array_column($rows, 'meta_corte'))) > 0 ? round(array_sum(array_column($rows, 'contado')) / $t * 100, 1) : null,
            ]],
            // El listado guarda solo los de más litros de cada mes: los totales salen de los resúmenes.
            self::CLIENTES_NUEVOS       => [array_slice(self::sortBy($rows, 'litros', true), 0, 100), [
                'clientes' => $months->sum(fn ($v) => (int) ($v->summary['clientes'] ?? 0)),
                'litros'   => $months->sum(fn ($v) => (float) ($v->summary['litros'] ?? 0)),
            ]],
            default => [$rows, []],
        };

        return self::merged($key, $last, $months, $rows, self::summarize($key, $rows, $extra));
    }

    /** Recalcula los campos derivados de un renglón acumulado. */
    private static function derive(string $key, array $row): array
    {
        return match ($key) {
            self::VENTA_CERO_CHOFERES   => ['tasa' => ($row['dias'] ?? 0) > 0 ? round(($row['litros'] ?? 0) / $row['dias'], 1) : 0] + $row,
            self::VENTA_DIARIA          => array_merge($row, ['diaria' => ($row['dias'] ?? 0) > 0 ? round(($row['litros'] ?? 0) / $row['dias'], 0) : 0]),
            self::META_CONTADO_CHOFERES => array_merge($row, ['pct' => ($row['meta_corte'] ?? 0) > 0 ? round(($row['contado'] ?? 0) / $row['meta_corte'] * 100, 1) : null]),
            default                     => $row,
        };
    }

    private static function sortBy(array $rows, string $field, bool $desc): array
    {
        usort($rows, fn ($a, $b) => $desc ? (($b[$field] ?? 0) <=> ($a[$field] ?? 0)) : (($a[$field] ?? INF) <=> ($b[$field] ?? INF)));

        return $rows;
    }

    private static function merged(string $key, KpiLeverValue $last, Collection $months, array $rows, array $summary): KpiLeverValue
    {
        return (new KpiLeverValue)->forceFill([
            'org_node_id' => $last->org_node_id,
            'lever_key'   => $key,
            'year'        => $last->year,
            'month'       => $last->month,
            'as_of_day'   => null,
            'summary'     => $summary + ['meses' => $months->pluck('month')->all()],
            'detail'      => $rows,
            'origin'      => $last->origin,
        ]);
    }

    public static function format(mixed $value, string $unit): string
    {
        return match ($unit) {
            'texto'   => (string) ($value ?? '—'),
            'decimal'    => $value === null ? '—' : number_format((float) $value, 1),
            'decimal2'   => $value === null ? '—' : number_format((float) $value, 2),
            'porcentaje' => $value === null ? '—' : number_format((float) $value, 1) . '%',
            'litros'  => $value === null ? '—' : number_format((float) $value, 0) . ' L',
            default   => Scorecard::format($value === null ? null : (float) $value, KpiDefinition::UNIT_UNIDADES),
        };
    }
}
