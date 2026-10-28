<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Boleta de KPIs de un nodo del Cascadeo: catálogo de su perfil + meta + resultado + % de
 * cumplimiento + semáforo + calificación ponderada. Dos modos:
 *
 *   mensual  el mes seleccionado: resultado del último corte cargado contra la meta del mes
 *            (prorrateada al corte en los KPIs de flujo)
 *   anual    acumulado de enero al mes seleccionado, según el tipo de KPI (aggregation()):
 *            suma de meses, promedio, o el último mes (saldos). Solo cuentan los meses que
 *            tienen resultado y meta, para no comparar venta de un mes contra meta de otro.
 *
 * Un KPI sin meta o sin resultado queda "Sin datos" y no entra en la calificación; la
 * calificación general se normaliza sobre el peso de los KPIs que sí tienen datos.
 */
class Scorecard
{
    /** Explicación de las etiquetas que acompañan al nombre del KPI. */
    public const TAG_HELP = [
        'Solo contado'          => 'Mientras no haya meta de crédito, se compara la venta de contado contra la meta de contado',
        'Acumulado del año'     => 'El valor de cada mes es el total que va del año, contra la meta anual',
        'Utilidad de operación' => 'Se mide la utilidad de operación de sus ATQs y estaciones: no hay utilidad neta por medidor',
        'Incremento máximo'     => 'Se mide cuánto subió el saldo contra el cierre del mes anterior; la meta es el aumento máximo permitido. Si no lo rebasa, cumple',
    ];

    public const AGG_SUM  = 'suma';
    public const AGG_AVG  = 'promedio';
    public const AGG_LAST = 'ultimo';

    public function build(OrgNode $node, int $year, int $month, bool $annual = false): array
    {
        $catalog = $node->kpiCatalog();
        $defIds  = $catalog->pluck('kpi_definition_id');
        $months  = $annual ? range(1, $month) : [$month];

        // [definición][mes] => meta
        $targets = KpiTarget::where('org_node_id', $node->id)
            ->where('year', $year)
            ->whereIn('month', $months)
            ->whereIn('kpi_definition_id', $defIds)
            ->get()
            ->groupBy('kpi_definition_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($t) => [$t->month => (float) $t->target]));

        // [definición][mes] => resultado del último corte (el valor es acumulado desde el día 1)
        $results = KpiResult::where('org_node_id', $node->id)
            ->where('year', $year)
            ->whereIn('month', $months)
            ->whereIn('kpi_definition_id', $defIds)
            ->orderByDesc('week')
            ->get()
            ->unique(fn ($r) => "{$r->kpi_definition_id}-{$r->month}")
            ->groupBy('kpi_definition_id')
            ->map(fn ($rows) => $rows->keyBy('month'));

        $objectiveIndex = $catalog->pluck('objective')->filter()->unique()->values()->flip();

        $prorated     = config('cascadeo.prorrateo_kpis', []);
        $onlyContado  = $node->kind === OrgNode::KIND_SUPERVISOR && config('cascadeo.litros_supervisor_contado');

        $items = $catalog->map(function ($row) use ($targets, $results, $objectiveIndex, $prorated, $onlyContado, $year, $months, $annual, $node) {
            $definition = $row->definition;
            $isFlow     = in_array($definition->key, $prorated, true);

            // Por mes: meta, meta al corte (prorrateada si es de flujo y el resultado es de un corte) y resultado.
            $perMonth = [];
            foreach ($months as $m) {
                $t = $targets->get($row->kpi_definition_id)?->get($m);
                $r = $results->get($row->kpi_definition_id)?->get($m);
                $factor = ($t !== null && $r && $r->week >= 1 && $isFlow) ? CutCalendar::prorationFactor($year, $m, $r->week) : 1.0;
                $perMonth[$m] = ['target' => $t, 'target_cut' => $t !== null ? $t * $factor : null, 'result' => $r ? (float) $r->value : null, 'week' => $r?->week, 'factor' => $factor];
            }

            $agg   = $annual ? self::combine($perMonth, self::aggregation($definition)) : self::single($perMonth[end($months)]);
            $value = $agg['result'];
            $targetCut = $agg['target_cut'] !== null ? round($agg['target_cut'], 2) : null;

            $isCeiling = in_array($definition->key, config('cascadeo.kpis_techo', []), true);
            $pct = match (true) {
                $targetCut === null || $value === null => null,
                $isCeiling                             => self::ceilingCompliance($targetCut, $value),
                default                                => self::compliance($targetCut, $value, $definition->isLowerBetter()),
            };

            return [
                'key'             => $definition->key,
                'name'            => $row->display_name,
                'objective'       => $row->objective,
                'objective_index' => $row->objective !== null ? $objectiveIndex[$row->objective] + 1 : null,
                'weight'          => (float) $row->weight,
                'levers'          => $row->levers ?? [],
                'source'          => $row->source,
                // Aclaración junto al nombre (p. ej. litros del supervisor medidos solo en contado)
                'tag'             => $tag = match (true) {
                    $onlyContado && $definition->key === 'litros_vendidos'                               => 'Solo contado',
                    in_array($definition->key, config('cascadeo.kpis_acumulado_del_anio', []), true)     => 'Acumulado del año',
                    $definition->key === 'utilidad_neta' && $node->kind === OrgNode::KIND_SUPERVISOR     => 'Utilidad de operación',
                    $isCeiling                                                                           => 'Incremento máximo',
                    default                                                                              => null,
                },
                'tag_help'        => self::TAG_HELP[$tag] ?? null,
                'target_note'     => $row->target_note,
                'unit'            => $definition->unit,
                'lower_better'    => $definition->isLowerBetter(),
                'target'          => $agg['target'],
                // Meta contra la que se calcula el %: la del mes, o la prorrateada al corte
                'target_cut'      => $targetCut,
                'prorated'        => $agg['prorated'],
                'result'          => $value,
                'week'            => $agg['week'],
                // Vista anual: meses que entran al acumulado y meses que se dejan fuera por no tener meta o resultado
                'months'          => $agg['months'] ?? null,
                'months_out'      => $agg['months_out'] ?? [],
                'aggregation'     => $annual ? self::aggregation($definition) : null,
                'pct'             => $pct,
                'status'          => self::status($pct),
            ];
        });

        $withData    = $items->whereNotNull('pct');
        $weightTotal = $withData->sum('weight');

        $total = $weightTotal > 0
            ? round($withData->sum(fn ($it) => $it['weight'] * $it['pct']) / $weightTotal, 1)
            : null;

        return [
            'node'      => $node,
            'items'     => $items->values(),
            'total'     => $total,
            'status'    => self::status($total),
            'counts'    => [
                'green' => $items->where('status.color', 'green')->count(),
                'gold'  => $items->where('status.color', 'gold')->count(),
                'red'   => $items->where('status.color', 'red')->count(),
                'none'  => $items->where('status.color', 'none')->count(),
            ],
            'with_data' => $withData->count(),
            'top'       => $withData->sortByDesc(fn ($it) => $it['weight'] * $it['pct'])->first(),
            // null = sin resultados · 0 = solo valores mensuales · 1-6 = último corte semanal
            'last_week' => $items->pluck('week')->reject(fn ($w) => $w === null)->max(),
            'annual'    => $annual,
            // Vista anual: último mes con algún resultado
            'last_month' => $annual ? $items->pluck('months')->flatten()->filter()->max() : null,
        ];
    }

    /**
     * Cómo se acumula un KPI en la vista anual: los de flujo (litros, dinero, conteos) se suman,
     * los porcentajes y puntos se promedian y los saldos (cartera) toman el último mes.
     * cascadeo.acumulado_anual permite fijarlo por KPI.
     */
    public static function aggregation(KpiDefinition $definition): string
    {
        $override = config("cascadeo.acumulado_anual.{$definition->key}");
        if ($override) {
            return $override;
        }

        // Ya vienen acumulados del año: el último mes es el total.
        if (in_array($definition->key, config('cascadeo.kpis_acumulado_del_anio', []), true)) {
            return self::AGG_LAST;
        }

        return in_array($definition->unit, [KpiDefinition::UNIT_PORCENTAJE, KpiDefinition::UNIT_PUNTOS], true)
            ? self::AGG_AVG
            : self::AGG_SUM;
    }

    /** Modo mensual: el único mes, tal cual. */
    private static function single(array $m): array
    {
        return [
            'target'     => $m['target'],
            'target_cut' => $m['target_cut'],
            'result'     => $m['result'],
            'week'       => $m['week'],
            'prorated'   => $m['target'] !== null && $m['factor'] < 1.0,
        ];
    }

    /**
     * Modo anual: combina los meses que tienen resultado y meta. Si ninguno tiene las dos cosas,
     * muestra el resultado acumulado sin meta (queda "Sin datos", como en la vista mensual).
     *
     * @param array<int, array{target: ?float, target_cut: ?float, result: ?float, week: ?int, factor: float}> $perMonth
     */
    private static function combine(array $perMonth, string $mode): array
    {
        $both       = array_filter($perMonth, fn ($m) => $m['target'] !== null && $m['result'] !== null);
        $withResult = array_filter($perMonth, fn ($m) => $m['result'] !== null);
        $used       = $both ?: $withResult;
        $hasTarget  = (bool) $both;

        $months = array_keys($used);
        $out    = array_keys(array_filter($perMonth, fn ($m, $k) => ! isset($used[$k]) && ($m['result'] !== null || $m['target'] !== null), ARRAY_FILTER_USE_BOTH));

        if (! $used) {
            return ['target' => null, 'target_cut' => null, 'result' => null, 'week' => null, 'prorated' => false, 'months' => [], 'months_out' => $out];
        }

        $pick = fn (string $field) => array_column($used, $field);

        [$result, $target, $targetCut] = match ($mode) {
            self::AGG_LAST => [end($used)['result'], end($used)['target'], end($used)['target_cut']],
            self::AGG_AVG  => [
                array_sum($pick('result')) / count($used),
                $hasTarget ? array_sum($pick('target')) / count($used) : null,
                $hasTarget ? array_sum($pick('target_cut')) / count($used) : null,
            ],
            default => [
                array_sum($pick('result')),
                $hasTarget ? array_sum($pick('target')) : null,
                $hasTarget ? array_sum($pick('target_cut')) : null,
            ],
        };

        return [
            'target'     => $hasTarget ? $target : null,
            'target_cut' => $hasTarget ? $targetCut : null,
            'result'     => $result,
            'week'       => null,
            'prorated'   => $hasTarget && abs($targetCut - $target) > 0.01,
            'months'     => $months,
            'months_out' => $out,
        ];
    }

    /**
     * Boletas de los nodos del nivel inmediato inferior (para el "Desglose del resultado").
     *
     * @return Collection<int, array>
     */
    public function children(OrgNode $node, int $year, int $month, bool $annual = false): Collection
    {
        return $node->children()
            ->measured()
            ->with('users:id,name')
            ->orderBy('id')
            ->get()
            ->map(fn (OrgNode $child) => $this->build($child, $year, $month, $annual));
    }

    /**
     * Parte del resultado de un nodo que no aparece en ninguno de sus hijos, para que el desglose
     * cuadre. Cada nivel se calcula del cubo por su cuenta (SalesCubeLoader): la zona incluye la
     * venta sin supervisor y, en el piloto, la región y la dirección incluyen zonas y regiones que
     * aún no están en el árbol. Solo aplica a KPIs de volumen que salen de los cubos; un
     * porcentaje o un valor capturado a mano no se reparte entre los hijos.
     *
     * @return array{label: string, value: float, share: float}|null
     */
    public static function remainder(array $item, Collection $children): ?array
    {
        if ($item['source'] !== 'auto' || $item['unit'] !== KpiDefinition::UNIT_LITROS || $item['result'] === null || $children->isEmpty()) {
            return null;
        }

        // Los litros del supervisor son solo contado y los de la zona son totales: la diferencia
        // no es "venta sin supervisor", así que no se muestra.
        if ($item['key'] === 'litros_vendidos' && config('cascadeo.litros_supervisor_contado')
            && $children->first()['node']->kind === OrgNode::KIND_SUPERVISOR) {
            return null;
        }

        $childValues = $children
            ->map(fn ($child) => $child['items']->firstWhere('key', $item['key'])['result'] ?? null)
            ->filter(fn ($value) => $value !== null);

        if ($childValues->isEmpty()) {
            return null;
        }

        $value = round($item['result'] - $childValues->sum(), 2);

        if (abs($value) < 1) {
            return null;
        }

        return [
            'label' => match ($children->first()['node']->kind) {
                OrgNode::KIND_SUPERVISOR => 'Sin supervisor asignado',
                OrgNode::KIND_ZONA       => 'Otras zonas (fuera del Cascadeo)',
                OrgNode::KIND_REGION     => 'Otras regiones (fuera del Cascadeo)',
                default                  => 'Sin asignar',
            },
            'value' => $value,
            'share' => $item['result'] != 0 ? round($value / $item['result'] * 100, 1) : 0.0,
        ];
    }

    /** % de cumplimiento. Si "menos es mejor" (gasto, cartera) se invierte: meta / real. */
    public static function compliance(float $target, float $result, bool $lowerBetter): ?float
    {
        if ($lowerBetter) {
            if ($result <= 0) {
                return $target >= 0 ? 100.0 : null;
            }

            return round($target / $result * 100, 1);
        }

        if ($target == 0.0) {
            return null;
        }

        return round($result / $target * 100, 1);
    }

    /**
     * % de cumplimiento de una meta de techo (incremento máximo permitido, p. ej. cartera): sin
     * rebasar el techo cumple al 100 %; si lo rebasa, baja en proporción (techo ÷ real).
     */
    public static function ceilingCompliance(float $ceiling, float $result): ?float
    {
        if ($result <= $ceiling) {
            return 100.0;
        }

        return $ceiling > 0 ? round($ceiling / $result * 100, 1) : 0.0;
    }

    public static function status(?float $pct): array
    {
        if ($pct === null) {
            return ['color' => 'none', 'label' => 'Sin datos'];
        }

        $verde   = config('cascadeo.semaforo.verde', 100);
        $naranja = config('cascadeo.semaforo.naranja', 80);

        return match (true) {
            $pct >= $verde   => ['color' => 'green', 'label' => 'En meta'],
            $pct >= $naranja => ['color' => 'gold', 'label' => 'Requiere atención'],
            default          => ['color' => 'red', 'label' => 'Fuera de meta'],
        };
    }

    public static function format(?float $value, string $unit): string
    {
        if ($value === null) {
            return '—';
        }

        return match ($unit) {
            // Montos chicos (gasto por litro) con centavos
            KpiDefinition::UNIT_MONEDA     => ($value < 0 ? '-$' : '$') . number_format(abs($value), abs($value) < 100 ? 2 : 0),
            KpiDefinition::UNIT_LITROS     => number_format($value, 0) . ' L',
            KpiDefinition::UNIT_PORCENTAJE => number_format($value, 2) . '%',
            KpiDefinition::UNIT_PUNTOS     => number_format($value, 0) . ' pts',
            default                        => number_format($value, 0),
        };
    }

    /**
     * Nombre a mostrar del nodo: sus usuarios asignados; si no tiene, el responsable del
     * organigrama (cascadeo:organigrama); si tampoco, el nombre del nodo.
     */
    public static function responsibleName(OrgNode $node): string
    {
        $names = $node->relationLoaded('users') ? $node->users->pluck('name') : $node->users()->pluck('name');

        return $names->isNotEmpty() ? $names->join(', ') : ($node->responsible ?: $node->name);
    }

    /** Nivel con su lugar: "Gerente de zona · San Nicolás", "Supervisor ATQ · Reynosa", "Dirección". */
    public static function levelWithPlace(OrgNode $node): string
    {
        $place = self::placeLabel($node);

        return self::levelLabel($node) . ($place ? " · {$place}" : '');
    }

    /** Lugar del nodo para acompañar su nivel: la zona (de la zona y sus supervisores) o la región. */
    public static function placeLabel(OrgNode $node): ?string
    {
        $short = fn (OrgNode $n) => trim(str_contains($n->name, '·') ? \Illuminate\Support\Str::after($n->name, '·') : preg_replace('/^Regi[oó]n\s+/iu', '', $n->name));
        $title = fn (string $s) => mb_convert_case(mb_strtolower($s), MB_CASE_TITLE, 'UTF-8');

        return match ($node->kind) {
            OrgNode::KIND_ZONA, OrgNode::KIND_REGION => $title($short($node)),
            OrgNode::KIND_SUPERVISOR                 => $node->parent ? $title($short($node->parent)) : null,
            default                                  => null,
        };
    }

    public static function levelLabel(OrgNode $node): string
    {
        return match ($node->cascadeoProfile()) {
            OrgNode::PROFILE_DIRECCION      => 'Dirección',
            OrgNode::PROFILE_REGION         => 'Gerente regional',
            OrgNode::PROFILE_ZONA           => 'Gerente de zona',
            OrgNode::PROFILE_SUPERVISOR_ATQ => 'Supervisor ATQ',
            OrgNode::PROFILE_SUPERVISOR_EC  => 'Supervisor EC',
            default                         => ucfirst($node->kind),
        };
    }

    /** Ruta desde un nodo raíz visible hasta el nodo actual, para el breadcrumb. */
    public static function trail(OrgNode $node, User $user): Collection
    {
        $visible = $user->visibleOrgNodeIds();
        $trail   = collect();

        for ($current = $node; $current && $visible->contains($current->id); $current = $current->parent) {
            $trail->prepend($current);
        }

        return $trail;
    }
}
