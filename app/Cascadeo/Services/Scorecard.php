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
 *
 * Reglas de cumplimiento (config cascadeo.cumplimiento, ver compliance()):
 *   - cada KPI califica entre el piso (0 %) y el tope (150 %); "pct_real" guarda el % sin topar;
 *   - meta negativa (p. ej. una utilidad que se espera en pérdida): 100 + (real − meta) ÷ |meta|;
 *   - conteos "menos es mejor" (accidentes, incidentes): (meta + 1) ÷ (real + 1), que funciona
 *     también con meta 0: 0 → 100 %, 1 → 50 %, 2 → 33 %;
 *   - techo (cartera): 100 % sin rebasarlo; arriba, techo ÷ real.
 */
class Scorecard
{
    /** Explicación de las etiquetas que acompañan al nombre del KPI. */
    public const TAG_HELP = [
        'Solo contado'          => 'Mientras no haya meta de crédito, se compara la venta de contado contra la meta de contado',
        'Acumulado'             => 'El valor de cada mes es el total acumulado desde que arrancó el programa (no solo el del mes), contra la meta acumulada de ese mes',
        'Utilidad de operación' => 'Se mide la utilidad de operación de sus ATQs y estaciones: no hay utilidad neta por medidor',
        'Incremento máximo'     => 'Se mide cuánto subió el saldo contra el cierre del mes anterior; la meta es el aumento máximo permitido. Si no lo rebasa, cumple',
        'No se mide'            => 'Todavía no se mide (decisión del piloto 2026): no entra en la calificación y su peso se reparte entre los demás indicadores',
        'Calculado'             => 'No se captura: es el promedio del cumplimiento general de sus reportes directos en el mes (en la vista anual, el promedio de los meses)',
        'Vs plan'               => 'Se compara contra el plan de venta de la Plataforma KPI (plan estratégico). Debajo, la meta operativa: la suma de las metas de contado y crédito de sus supervisores contra lo que ellos vendieron',
    ];

    /** KPIs cuyo resultado es la suma del de los hijos más un resto (ver isAdditive). */
    public const ADDITIVE = ['litros_vendidos', 'litros_nuevos_clientes', 'utilidad_neta', 'margen_contribucion', 'gasto_operativo'];

    public const AGG_SUM  = 'suma';
    public const AGG_AVG  = 'promedio';
    public const AGG_LAST = 'ultimo';

    /**
     * KPI de litros: el supervisor se califica contra su meta operativa (contado + crédito de
     * Comercial); la zona, la región y la dirección contra el plan de la Plataforma KPI (es su meta
     * de litros, el Monto_Plan del cubo) y además muestran la meta operativa de sus supervisores
     * (operativeFields). Decisión del 25 nov 2026.
     */
    public const PLAN_KPI = 'litros_vendidos';

    /** Niveles que se califican contra el plan en el KPI de litros. */
    public const PLAN_KINDS = [OrgNode::KIND_ZONA, OrgNode::KIND_REGION, OrgNode::KIND_DIRECCION];

    /** Con memoria (resumen): catálogo por perfil y metas/resultados del año completo de cada nodo. */
    private bool $remember = false;
    private array $catalogs = [];
    private array $values = [];

    /** @var array<int, array<int, int>> supervisores medidos debajo de cada nodo */
    private array $supervisorsUnder = [];

    public function __construct(private SalesPlan $plans) {}

    /**
     * Guarda en memoria lo que lee para las siguientes boletas de esta instancia. Para pantallas que
     * calculan muchas boletas de los mismos nodos (el resumen arma la de cada mes para la tendencia);
     * no se usa donde los datos cambian entre una boleta y otra.
     */
    public function remember(): static
    {
        $this->remember = true;

        return $this;
    }

    /**
     * @param bool $withReference  calcula la meta operativa de referencia de litros (las boletas de la tendencia no la usan)
     */
    public function build(OrgNode $node, int $year, int $month, bool $annual = false, bool $withReference = true): array
    {
        $catalog = $this->remember
            ? ($this->catalogs[$node->cascadeoProfile() ?? ''] ??= $node->kpiCatalog())
            : $node->kpiCatalog();
        $defIds  = $catalog->pluck('kpi_definition_id');
        $months  = $annual ? range(1, $month) : [$month];

        // Con memoria se lee el año completo una vez por nodo; las búsquedas son por mes, así que
        // los meses de más no estorban
        [$targets, $results] = $this->remember
            ? ($this->values["{$node->id}-{$year}"] ??= $this->values($node, $year, range(1, 12), $defIds))
            : $this->values($node, $year, $months, $defIds);

        $objectiveIndex = $catalog->pluck('objective')->filter()->unique()->values()->flip();

        $prorated     = config('cascadeo.prorrateo_kpis', []);
        $onlyContado  = $node->kind === OrgNode::KIND_SUPERVISOR && config('cascadeo.litros_supervisor_contado');

        $vsPlan = in_array($node->kind, self::PLAN_KINDS, true);

        $items = $catalog->map(function ($row) use ($targets, $results, $objectiveIndex, $prorated, $onlyContado, $year, $months, $annual, $node, $withReference, $vsPlan) {
            $definition  = $row->definition;
            $isFlow      = in_array($definition->key, $prorated, true);
            $notMeasured = in_array($definition->key, config('cascadeo.kpis_no_medidos', []), true);
            // Cumplimiento de objetivos individuales: el general de sus reportes directos, no se captura
            $fromReports = in_array($definition->key, config('cascadeo.kpis_de_reportes_directos', []), true);

            // Por mes: meta, meta al corte (prorrateada si es de flujo y el resultado es de un corte) y resultado.
            $perMonth = [];
            foreach ($months as $m) {
                $t = $targets->get($row->kpi_definition_id)?->get($m);
                if ($fromReports) {
                    $score        = $this->directReportsScore($node, $year, $m);
                    $perMonth[$m] = ['target' => $t, 'target_cut' => $t, 'result' => $score, 'week' => $score !== null ? 0 : null, 'factor' => 1.0];
                    continue;
                }
                $r = $results->get($row->kpi_definition_id)?->get($m);
                $factor = ($t !== null && $r && $r->week >= 1 && $isFlow) ? CutCalendar::prorationFactor($year, $m, $r->week) : 1.0;
                $perMonth[$m] = ['target' => $t, 'target_cut' => $t !== null ? $t * $factor : null, 'result' => $r ? (float) $r->value : null, 'week' => $r?->week, 'factor' => $factor];
            }

            $agg   = $annual ? self::combine($perMonth, self::aggregation($definition)) : self::single($perMonth[end($months)]);
            $value = $agg['result'];
            $targetCut = $agg['target_cut'] !== null ? round($agg['target_cut'], 2) : null;

            $isCeiling = in_array($definition->key, config('cascadeo.kpis_techo', []), true);
            $isCount   = in_array($definition->key, config('cascadeo.kpis_conteo', []), true);
            $pctReal   = match (true) {
                $targetCut === null || $value === null => null,
                $isCeiling                             => self::ceilingCompliance($targetCut, $value),
                $isCount                               => self::countCompliance($targetCut, $value),
                default                                => self::compliance($targetCut, $value, $definition->isLowerBetter()),
            };
            // Meta del mes por debajo del mínimo (cascadeo.metas_minimas): se muestra el real, no califica
            $minimum      = config('cascadeo.metas_minimas', [])[$definition->key] ?? null;
            $monthlyMeta  = $agg['target'] !== null ? $agg['target'] / max(1, $annual ? count($agg['months'] ?? []) : 1) : null;
            $belowMinimum = $minimum !== null && $monthlyMeta !== null && $monthlyMeta < $minimum;
            if ($belowMinimum || $notMeasured) {
                $pctReal = null;
            }
            $pct = self::bounded($pctReal);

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
                    $notMeasured                                                                         => 'No se mide',
                    $fromReports                                                                         => 'Calculado',
                    $belowMinimum                                                                        => 'No califica',
                    $onlyContado && $definition->key === 'litros_vendidos'                               => 'Solo contado',
                    $vsPlan && $definition->key === self::PLAN_KPI                                       => 'Vs plan',
                    in_array($definition->key, config('cascadeo.kpis_acumulados', []), true)             => 'Acumulado',
                    $definition->key === 'utilidad_neta' && $node->kind === OrgNode::KIND_SUPERVISOR     => 'Utilidad de operación',
                    $isCeiling                                                                           => 'Incremento máximo',
                    default                                                                              => null,
                },
                'tag_help'        => match ($tag) {
                    'Utilidad de operación' => self::TAG_HELP[$tag] . (config('cascadeo.utilidad_supervisores.con_planta') ? '. Incluye su parte de la planta de la zona, por litros' : '. Sin la planta de la zona'),
                    'No califica'           => 'La meta del mes es menor a ' . number_format((float) $minimum, 0) . ' ' . $definition->unit
                        . ': con tan poco volumen el porcentaje no es representativo. Se muestra el real, pero no entra en la calificación (su peso se reparte entre los demás indicadores)',
                    default                 => self::TAG_HELP[$tag] ?? null,
                },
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
                // % con piso y tope (el que califica) y el % sin topar, para mostrarlo
                'pct'             => $pct,
                'pct_real'        => $pctReal,
                'bounded'         => $pctReal !== null && $pct !== $pctReal,
                'status'          => $notMeasured ? ['color' => 'none', 'label' => 'No se mide'] : self::status($pct),
                'origin_note'     => $fromReports ? 'Promedio del cumplimiento general de sus reportes directos' : null,
                // Zona hacia arriba, litros: su meta es el plan; la meta operativa va de referencia
                'basis'           => $vsPlan && $definition->key === self::PLAN_KPI ? 'plan' : 'meta',
                'operative'       => $withReference && $vsPlan && $definition->key === self::PLAN_KPI
                    ? $this->operativeFields($node, $year, $months, $row->kpi_definition_id)
                    : null,
            ] + ($withReference && $node->kind === OrgNode::KIND_SUPERVISOR && $definition->key === self::PLAN_KPI
                // Supervisor: su parte del plan, como referencia para los perfiles de arriba (no califica)
                ? $this->planFields($node, $year, $months, $results->get($row->kpi_definition_id))
                : ['plan' => null]);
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
     * Metas ([definición][mes] => meta) y resultados del último corte ([definición][mes] => KpiResult;
     * el valor es acumulado desde el día 1) de un nodo en esos meses.
     *
     * @return array{0: Collection, 1: Collection}
     */
    private function values(OrgNode $node, int $year, array $months, Collection $defIds): array
    {
        $targets = KpiTarget::where('org_node_id', $node->id)
            ->where('year', $year)
            ->whereIn('month', $months)
            ->whereIn('kpi_definition_id', $defIds)
            ->get()
            ->groupBy('kpi_definition_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($t) => [$t->month => (float) $t->target]));

        $results = KpiResult::where('org_node_id', $node->id)
            ->where('year', $year)
            ->whereIn('month', $months)
            ->whereIn('kpi_definition_id', $defIds)
            ->orderByDesc('week')
            ->get()
            ->unique(fn ($r) => "{$r->kpi_definition_id}-{$r->month}")
            ->groupBy('kpi_definition_id')
            ->map(fn ($rows) => $rows->keyBy('month'));

        return [$targets, $results];
    }

    /**
     * Plan de la Plataforma KPI del supervisor como referencia del KPI de litros (no califica): su
     * parte del plan de la zona (SalesPlan). Lo ven los perfiles de arriba, no el supervisor (la
     * vista decide con User::cascadeoSeesSupervisorPlan). Se prorratea al corte igual que la meta;
     * en la vista anual suma los meses que tienen plan y resultado.
     *
     * @param  Collection<int, KpiResult>|null  $results  resultado del último corte por mes
     * @return array{plan: ?float, plan_cut?: float, plan_result?: ?float, plan_pct?: ?float, plan_status?: array}
     */
    private function planFields(OrgNode $node, int $year, array $months, ?Collection $results): array
    {
        $plan = $cut = $result = 0.0;
        $used = $withResult = 0;
        foreach ($months as $m) {
            $value = $this->plans->forSupervisor($node, $year, $m)['total'] ?? null;
            $r     = $results?->get($m);
            if ($value === null || (count($months) > 1 && ! $r)) {
                continue;
            }

            $factor  = $r && $r->week >= 1 ? CutCalendar::prorationFactor($year, $m, $r->week) : 1.0;
            $plan   += $value;
            $cut    += $value * $factor;
            $result += $r ? (float) $r->value : 0.0;
            $used++;
            $withResult += $r ? 1 : 0;
        }

        if ($used === 0) {
            return ['plan' => null];
        }

        $pct = $withResult > 0 && $cut > 0 ? round($result / $cut * 100, 1) : null;

        return [
            'plan'        => round($plan, 2),
            'plan_cut'    => round($cut, 2),
            'plan_result' => $withResult > 0 ? round($result, 2) : null,
            'plan_pct'    => $pct,
            'plan_status' => self::status(self::bounded($pct)),
        ];
    }

    /**
     * Promedio del cumplimiento general (mensual) de los reportes directos medidos del nodo que
     * tienen calificación ese mes; null si ninguno la tiene. Para "Cumplimiento de objetivos
     * individuales" (cascadeo.kpis_de_reportes_directos).
     */
    private function directReportsScore(OrgNode $node, int $year, int $month): ?float
    {
        $totals = $node->children()
            ->measured()
            ->get()
            ->map(fn (OrgNode $child) => $this->build($child, $year, $month, false, withReference: false)['total'])
            ->filter(fn ($total) => $total !== null);

        return $totals->isEmpty() ? null : round($totals->avg(), 1);
    }

    /**
     * Meta operativa de referencia del KPI de litros de una zona, región o dirección (no califica):
     * la suma de las metas de sus supervisores (contado + crédito de Comercial) contra lo que esos
     * mismos supervisores vendieron. No incluye la venta sin supervisor (planta, ajustes), que no
     * tiene meta operativa. Se prorratea al corte igual que la meta; en la vista anual entran los
     * meses que tienen resultado.
     *
     * @param  array<int, int>  $months
     * @return array{target: float, target_cut: float, result: ?float, pct: ?float, status: array}|null
     */
    private function operativeFields(OrgNode $node, int $year, array $months, int $definitionId): ?array
    {
        $supervisors = $this->supervisorsUnder[$node->id] ??= OrgNode::whereIn('id', $node->subtreeIds())
            ->where('kind', OrgNode::KIND_SUPERVISOR)
            ->measured()
            ->pluck('id')
            ->all();
        if (! $supervisors) {
            return null;
        }

        $targets = KpiTarget::whereIn('org_node_id', $supervisors)
            ->where(['kpi_definition_id' => $definitionId, 'year' => $year])
            ->whereIn('month', $months)
            ->get(['month', 'target'])
            ->groupBy('month');
        if ($targets->isEmpty()) {
            return null;
        }

        // Último corte de cada supervisor en cada mes
        $results = KpiResult::whereIn('org_node_id', $supervisors)
            ->where(['kpi_definition_id' => $definitionId, 'year' => $year])
            ->whereIn('month', $months)
            ->orderByDesc('week')
            ->get(['org_node_id', 'month', 'week', 'value'])
            ->unique(fn ($r) => "{$r->org_node_id}-{$r->month}")
            ->groupBy('month');

        $target = $cut = $result = 0.0;
        $withResult = false;
        foreach ($months as $m) {
            $monthResults = $results->get($m);
            if (! $targets->has($m) || (count($months) > 1 && ! $monthResults)) {
                continue;
            }
            $week   = $monthResults?->max('week');
            $factor = $week >= 1 ? CutCalendar::prorationFactor($year, $m, $week) : 1.0;
            $sum    = (float) $targets[$m]->sum('target');

            $target += $sum;
            $cut    += $sum * $factor;
            if ($monthResults) {
                $result    += (float) $monthResults->sum('value');
                $withResult = true;
            }
        }

        if ($target == 0.0) {
            return null;
        }

        $pct = $withResult ? self::compliance($cut, $result, false) : null;

        return [
            'target'     => round($target, 2),
            'target_cut' => round($cut, 2),
            'result'     => $withResult ? round($result, 2) : null,
            'pct'        => $pct,
            'status'     => self::status(self::bounded($pct)),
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

        // Ya vienen acumulados: el último mes es el total.
        if (in_array($definition->key, config('cascadeo.kpis_acumulados', []), true)) {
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
            ->inTreeOrder()
            ->get()
            ->map(fn (OrgNode $child) => $this->build($child, $year, $month, $annual));
    }

    /**
     * ¿El resultado de este KPI se reparte entre los hijos? Los de flujo en litros o dinero que se
     * cargan solos (litros, nuevos clientes, utilidad, margen, gasto): el del jefe es la suma de su
     * equipo más lo que no está a nombre de nadie (remainder). Un porcentaje, un saldo o un valor
     * capturado a mano no se reparte.
     */
    public static function isAdditive(array $item): bool
    {
        return $item['source'] === 'auto' && in_array($item['key'], self::ADDITIVE, true);
    }

    /**
     * ¿El resultado se reparte entre estos hijos? Como isAdditive, salvo los litros del supervisor
     * medidos solo en contado (cascadeo.litros_supervisor_contado): los de la zona son totales y
     * no se pueden comparar.
     */
    public static function splitsAmong(array $item, Collection $children): bool
    {
        if (! self::isAdditive($item) || $children->isEmpty()) {
            return false;
        }

        return ! ($item['key'] === 'litros_vendidos' && config('cascadeo.litros_supervisor_contado')
            && $children->first()['node']->kind === OrgNode::KIND_SUPERVISOR);
    }

    /** % del resultado del jefe que aporta un hijo (null si el KPI no se reparte o el total es 0). */
    public static function shareOf(array $item, ?array $childItem): ?float
    {
        if (! $childItem || ! self::isAdditive($item) || $item['result'] === null || $childItem['result'] === null || abs($item['result']) < 0.01) {
            return null;
        }

        return round($childItem['result'] / $item['result'] * 100, 1);
    }

    /**
     * Parte del resultado de un nodo que no aparece en ninguno de sus hijos, para que el desglose
     * cuadre. Cada nivel se calcula por su cuenta: la zona incluye la venta sin supervisor (planta,
     * ajustes, vendedor estándar) y, en dinero, lo que solo se registra en la zona; la región y la
     * dirección, zonas o regiones que no están en el árbol. Solo aplica a KPIs que se reparten
     * (isAdditive).
     *
     * @return array{plan: ?float, label: string, help: ?string, value: float, share: float}|null
     */
    public static function remainder(array $item, Collection $children): ?array
    {
        if (! self::splitsAmong($item, $children) || $item['result'] === null) {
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

        $kind  = $children->first()['node']->kind;
        $money = $item['unit'] === KpiDefinition::UNIT_MONEDA;

        // Plan de la zona que no está a nombre de un supervisor (muelles, segmentos sin supervisor con meta)
        $childPlans = $children->map(fn ($child) => $child['items']->firstWhere('key', $item['key'])['plan_cut'] ?? null)->filter(fn ($v) => $v !== null);
        $restPlan   = $kind === OrgNode::KIND_SUPERVISOR && $item['key'] === self::PLAN_KPI && $childPlans->isNotEmpty() && $item['target_cut'] !== null
            ? round($item['target_cut'] - $childPlans->sum(), 2)   // la meta de la zona es su plan
            : null;

        return [
            'plan'  => $restPlan,
            'label' => match (true) {
                $kind === OrgNode::KIND_SUPERVISOR && $money => 'Resto de la zona',
                $kind === OrgNode::KIND_SUPERVISOR           => 'Sin supervisor asignado',
                $kind === OrgNode::KIND_ZONA                 => 'Otras zonas (fuera del Cascadeo)',
                $kind === OrgNode::KIND_REGION               => 'Otras regiones (fuera del Cascadeo)',
                default                                      => 'Sin asignar',
            },
            'help'  => $kind === OrgNode::KIND_SUPERVISOR ? self::zoneRemainderHelp($item['key']) : null,
            'value' => $value,
            'share' => $item['result'] != 0 ? round($value / $item['result'] * 100, 1) : 0.0,
        ];
    }

    /** Qué hay en lo que la zona mide y no está a nombre de un supervisor, según el KPI. */
    private static function zoneRemainderHelp(string $key): string
    {
        $plant = config('cascadeo.utilidad_supervisores.con_planta');

        return match ($key) {
            'utilidad_neta'       => 'La zona se mide con utilidad neta y cada supervisor con la utilidad de operación de sus medidores'
                . ($plant ? ' (con su parte de la planta)' : '; la planta se queda en la zona')
                . '. Aquí queda lo que solo se registra en la zona: gastos administrativos y comunes no repartidos, ajustes y medidores sin supervisor.',
            'gasto_operativo'     => 'Cada supervisor responde por el gasto controlable de sus medidores; la zona, por todo su gasto operativo y administrativo. Aquí queda el resto: planta, administración, gasto fijo común y medidores sin supervisor.',
            'margen_contribucion' => 'Margen de los medidores que no están a nombre de un supervisor (planta, ajustes).',
            default               => 'Venta de la zona que no está a nombre de un supervisor: planta, ajustes y ventas con vendedor estándar.',
        };
    }

    /**
     * % de cumplimiento, sin piso ni tope. Si "menos es mejor" (gasto) se invierte: meta / real.
     * Con meta negativa (más es mejor), real ÷ meta da al revés (perder menos saldría por debajo
     * de 100 %), así que se mide la mejora sobre la meta: 100 + (real − meta) ÷ |meta|.
     */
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

        return $target < 0
            ? round(100 + ($result - $target) / abs($target) * 100, 1)
            : round($result / $target * 100, 1);
    }

    /**
     * % de cumplimiento de un conteo donde menos es mejor (accidentes, incidentes):
     * (meta + 1) ÷ (real + 1). Con meta 0: 0 → 100 %, 1 → 50 %, 2 → 33 %; con meta 5: 10 → 55 %.
     */
    public static function countCompliance(float $target, float $result): float
    {
        return round((max($target, 0) + 1) / (max($result, 0) + 1) * 100, 1);
    }

    /** "Tope · real 3,483.3 %" o "Piso · real −109.0 %" para un KPI que pegó en el tope o el piso; null si no. */
    public static function boundedNote(array $item): ?string
    {
        if (empty($item['bounded'])) {
            return null;
        }

        return ($item['pct_real'] > $item['pct'] ? 'Tope' : 'Piso') . ' · real ' . number_format($item['pct_real'], 1) . ' %';
    }

    /** Aplica el piso y el tope de cascadeo.cumplimiento a un % de cumplimiento. */
    public static function bounded(?float $pct): ?float
    {
        if ($pct === null) {
            return null;
        }
        $floor   = config('cascadeo.cumplimiento.piso');
        $ceiling = config('cascadeo.cumplimiento.tope');

        return (float) min($ceiling ?? INF, max($floor ?? -INF, $pct));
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

        // Sin persona asignada ni responsable en el organigrama: el nodo se mide igual y suma hacia
        // arriba. Si por estructura no lleva responsable (Administración, Monclova, Laredo:
        // cascadeo.sin_responsable) se nombra el nodo; si falta alguien, "Vacante" con su lugar
        // ("Vacante Región Centro", 10 dic 2026).
        return match (true) {
            $names->isNotEmpty()                                                       => $names->join(', '),
            (bool) $node->responsible                                                  => $node->responsible,
            in_array($node->external_key, config('cascadeo.sin_responsable', []), true) => $node->name,
            default                                                                    => self::vacantName($node),
        };
    }

    /** "Vacante Región Centro", "Vacante Zona Monclova"; solo "Vacante" en dirección y supervisores. */
    private static function vacantName(OrgNode $node): string
    {
        $place = self::placeLabel($node);

        return match (true) {
            $place && $node->kind === OrgNode::KIND_REGION => "Vacante Región {$place}",
            $place && $node->kind === OrgNode::KIND_ZONA   => "Vacante Zona {$place}",
            default                                        => 'Vacante',
        };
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
            OrgNode::PROFILE_REGION,
            OrgNode::PROFILE_REGION_ESTE,
            OrgNode::PROFILE_REGION_SUR     => 'Gerente regional',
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
