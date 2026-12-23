<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiSalesPlan;
use App\Cascadeo\Models\KpiSupervisorTarget;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Plan de venta (litros) de la Plataforma KPI y su reparto entre supervisores.
 *
 * El plan es el que conoce dirección: se hace una vez al año por zona y no se ajusta. La zona,
 * la región y la dirección ya se califican contra él (es el Monto_Plan del cubo). El supervisor
 * se califica contra su meta operativa (contado + crédito de Comercial), que se ajusta cada mes;
 * el plan del supervisor es solo referencia ("vs plan"), decisión del 11 nov 2026. Lo ven los
 * perfiles de arriba (gerente de zona, regional, dirección, admin), que conocen el plan; el propio
 * supervisor no, porque su meta suele ser más alta (decisión del 25 nov 2026).
 *
 * Reparto (método B): el plan de cada segmento de la zona (ATQ, EC) se divide entre los
 * supervisores de ese segmento, el contado según su meta de contado y el crédito según su meta
 * de crédito (cascadeo_supervisor_targets). Solo entran los supervisores con meta ese mes (los
 * meses en que tenían la ratio). Lo que no se reparte (muelles, segmentos sin supervisor con
 * meta) queda como "Sin supervisor asignado": los planes de los supervisores más el resto suman
 * el plan de la zona.
 *
 * Con plan por ATQ (se espera para 2027), el plan del supervisor sería la suma del plan de sus
 * ATQs (cascadeo_meter_months dice de quién es cada ATQ cada mes): solo cambia split().
 */
class SalesPlan
{
    /** indicadores.id de la Plataforma KPI => columna de cascadeo_sales_plans */
    public const INDICATORS = [
        1  => 'total',
        2  => 'atq',
        3  => 'ec',
        4  => 'muelles',
        7  => 'contado',
        8  => 'contado_atq',
        9  => 'contado_ec',
        10 => 'contado_muelles',
        13 => 'credito',
    ];

    public const SEGMENTS = ['atq', 'ec'];

    public const RUN_PREFIX = 'Plan de venta';

    /** @var array<string, ?array> reparto ya calculado por zona-año-mes */
    private array $splits = [];

    /** @var \Illuminate\Support\Collection<string, OrgNode>|null zonas por clave */
    private ?\Illuminate\Support\Collection $zoneNodes = null;

    public function __construct(private KpiDashboardDetailLoader $kpi) {}

    /**
     * Trae de la Plataforma KPI el plan de todas las zonas para el año y lo guarda (reemplaza el
     * del año completo, zona por zona).
     *
     * @return array{run: KpiImportRun, zones: array<string, array{name: string, node: ?OrgNode, months: int, total: float}>, notes: array<int, string>}
     */
    public function load(int $year, ?User $user = null, bool $dryRun = false): array
    {
        $empresa = config('cascadeo.kpi_empresa');

        $rows = $this->kpi->connection()->table('kpi_monthly_plans as p')
            ->join('zones as z', 'z.id', '=', 'p.zone_id')
            ->where('p.year', $year)
            ->whereIn('p.indicador_id', array_keys(self::INDICATORS))
            ->get(['z.zona_id', 'z.name', 'p.month', 'p.indicador_id', 'p.plan_mensual']);

        // [zone_key][mes][campo] => litros
        $plans = [];
        $names = [];
        foreach ($rows as $r) {
            $key = $empresa . '-' . str_pad((string) $r->zona_id, 2, '0', STR_PAD_LEFT);
            $names[$key] = $r->name;
            $plans[$key][(int) $r->month][self::INDICATORS[(int) $r->indicador_id]] = (float) $r->plan_mensual;
        }
        ksort($plans);

        $zoneNodes = OrgNode::where('kind', OrgNode::KIND_ZONA)->get()->keyBy('external_key');
        $notes     = [];
        if (! $plans) {
            $notes[] = "La Plataforma KPI no tiene plan para {$year}";
        }
        foreach (array_diff(array_keys($plans), $zoneNodes->keys()->all()) as $key) {
            $notes[] = "{$names[$key]} ({$key}) tiene plan pero no está en el organigrama: se guarda igual";
        }
        foreach ($zoneNodes->keys()->diff(array_keys($plans)) as $key) {
            $notes[] = "{$zoneNodes[$key]->name} ({$key}) no tiene plan en la Plataforma KPI";
        }

        $count = array_sum(array_map('count', $plans));
        $run   = KpiImportRun::create([
            'file_name'     => self::RUN_PREFIX . " {$year} (Plataforma KPI)",
            'origin'        => KpiTarget::ORIGIN_CUBO,
            'user_id'       => $user?->id,
            'dry_run'       => $dryRun,
            'status'        => 'ok',
            'rows_read'     => $count,
            'targets_saved' => $dryRun ? 0 : $count,
            'errors'        => $notes ?: null,
        ]);

        if (! $dryRun && $plans) {
            DB::transaction(function () use ($plans, $year, $run) {
                foreach ($plans as $key => $months) {
                    foreach ($months as $month => $values) {
                        KpiSalesPlan::updateOrCreate(
                            ['zone_key' => $key, 'year' => $year, 'month' => $month],
                            $values + array_fill_keys(KpiSalesPlan::FIELDS, null) + ['import_run_id' => $run->id]
                        );
                    }
                }
            });
            $this->splits = [];
        }

        $zones = [];
        foreach ($plans as $key => $months) {
            $zones[$key] = [
                'name'   => $names[$key],
                'node'   => $zoneNodes->get($key),
                'months' => count($months),
                'total'  => array_sum(array_column($months, 'total')),
            ];
        }

        return ['run' => $run->refresh(), 'zones' => $zones, 'notes' => $notes];
    }

    /** Plan total de la zona en el mes (null si no hay). */
    public function forZone(OrgNode $zone, int $year, int $month): ?float
    {
        return $this->split($zone, $year, $month)['zone'] ?? null;
    }

    /**
     * Plan del supervisor en el mes: contado, crédito y total. Es la suma de su parte en cada zona
     * donde vende (casi siempre una; un supervisor con ATQs en dos zonas recibe de las dos, igual
     * que su real del cubo). null si no hay plan o si ese mes no tenía meta (no tenía la ratio).
     *
     * @return array{contado: float, credito: float, total: float}|null
     */
    public function forSupervisor(OrgNode $supervisor, int $year, int $month): ?array
    {
        $keys = $this->meters($year, $month)
            ->where('supervisor_key', (string) $supervisor->external_key)
            ->pluck('zone_key')
            ->push($supervisor->parent?->external_key)
            ->filter()
            ->unique();

        $this->zoneNodes ??= OrgNode::where('kind', OrgNode::KIND_ZONA)->get()->keyBy(fn ($z) => (string) $z->external_key);

        $total = null;
        foreach ($keys as $zoneKey) {
            if (! $zone = $this->zoneNodes->get((string) $zoneKey)) {
                continue;
            }
            if ($part = $this->split($zone, $year, $month)['supervisors'][$supervisor->id] ?? null) {
                $total ??= ['contado' => 0.0, 'credito' => 0.0, 'total' => 0.0];
                foreach ($part as $k => $v) {
                    $total[$k] = round($total[$k] + $v, 2);
                }
            }
        }

        return $total;
    }

    /**
     * Reparto del plan de la zona en el mes (método B, ver la clase).
     *
     * @return array{zone: float, supervisors: array<int, array{contado: float, credito: float, total: float}>, rest: float}|null
     */
    public function split(OrgNode $zone, int $year, int $month): ?array
    {
        $key = "{$zone->id}-{$year}-{$month}";
        if (array_key_exists($key, $this->splits)) {
            return $this->splits[$key];
        }

        $plan = KpiSalesPlan::where(['zone_key' => $zone->external_key, 'year' => $year, 'month' => $month])->first();
        if (! $plan || $plan->total === null) {
            return $this->splits[$key] = null;
        }

        $meters   = $this->meters($year, $month);
        $zoneRows = $meters->where('zone_key', $zone->external_key);
        $supKeys  = $zoneRows->pluck('supervisor_key')->unique()->values();
        $nodes    = OrgNode::where('kind', OrgNode::KIND_SUPERVISOR)
            ->where(fn ($q) => $q->where('parent_id', $zone->id)->orWhereIn('external_key', $supKeys))
            ->get(['id', 'parent_id', 'segment', 'external_key']);
        $targets  = KpiSupervisorTarget::whereIn('org_node_id', $nodes->pluck('id'))
            ->where(['year' => $year, 'month' => $month])
            ->get()
            ->keyBy('org_node_id');

        // weight[nodo][segmento]: qué parte de su meta del mes corresponde a este segmento de esta zona
        $weight   = [];
        $coverage = array_fill_keys(self::SEGMENTS, 1.0);

        if ($zoneRows->isEmpty()) {
            // Sin cubo del mes: los supervisores de la zona, cada uno en el segmento de su nodo
            foreach ($nodes->where('parent_id', $zone->id) as $node) {
                if ($targets->has($node->id) && in_array($node->segment, self::SEGMENTS, true)) {
                    $weight[$node->id][$node->segment] = 1.0;
                }
            }
        } else {
            $total = $covered = array_fill_keys(self::SEGMENTS, 0.0);
            $byKey = $nodes->keyBy(fn ($n) => (string) $n->external_key);

            foreach ($zoneRows as $row) {
                $segment = self::meterSegment((string) $row->meter_key);
                $total[$segment] += (float) $row->liters;
                $node = $byKey->get((string) $row->supervisor_key);
                if ($node && $targets->has($node->id)) {
                    $covered[$segment] += (float) $row->liters;
                    $weight[$node->id][$segment] = ($weight[$node->id][$segment] ?? 0.0) + (float) $row->liters;
                }
            }

            // Litros de este segmento en esta zona ÷ todos sus litros del mes (todas sus zonas)
            foreach ($weight as $nodeId => $bySegment) {
                $all = $meters->where('supervisor_key', (string) $nodes->firstWhere('id', $nodeId)->external_key)
                    ->sum(fn ($r) => (float) $r->liters);
                foreach ($bySegment as $segment => $liters) {
                    $weight[$nodeId][$segment] = $all > 0 ? $liters / $all : 0.0;
                }
            }

            foreach (self::SEGMENTS as $segment) {
                $coverage[$segment] = $total[$segment] > 0 ? min(1.0, $covered[$segment] / $total[$segment]) : 1.0;
            }

            // Supervisores de la zona con meta y sin venta en el mes: su parte del plan, en el
            // segmento de su nodo (su cumplimiento contra plan sale en 0 %)
            foreach ($nodes->where('parent_id', $zone->id) as $node) {
                if ($targets->has($node->id) && ! isset($weight[$node->id]) && in_array($node->segment, self::SEGMENTS, true)
                    && $meters->where('supervisor_key', (string) $node->external_key)->isEmpty()) {
                    $weight[$node->id][$node->segment] = 1.0;
                }
            }
        }

        $onlyContado = (bool) config('cascadeo.litros_supervisor_contado');
        $out = [];
        foreach (self::SEGMENTS as $segment) {
            $members = array_filter(array_map(fn ($w) => $w[$segment] ?? 0.0, $weight));
            if (! $members) {
                continue;
            }

            // Solo la parte del plan que corresponde a la venta de supervisores del árbol con meta
            [$segContado, $segCredito] = $plan->segmentPlan($segment);
            $planContado = $segContado * $coverage[$segment];
            $planCredito = $onlyContado ? 0.0 : $segCredito * $coverage[$segment];
            $contados    = [];
            $creditos    = [];
            foreach ($members as $nodeId => $w) {
                $contados[$nodeId] = (float) $targets[$nodeId]->contado * $w;
                $creditos[$nodeId] = (float) $targets[$nodeId]->credito * $w;
            }
            $sumContado = array_sum($contados);
            $sumCredito = array_sum($creditos);

            foreach (array_keys($members) as $nodeId) {
                $contado = $sumContado > 0 ? $contados[$nodeId] / $sumContado * $planContado : 0.0;
                $credito = $sumCredito > 0 ? $creditos[$nodeId] / $sumCredito * $planCredito : 0.0;

                $acc = &$out[$nodeId];
                $acc ??= ['contado' => 0.0, 'credito' => 0.0, 'total' => 0.0];
                $acc['contado'] = round($acc['contado'] + $contado, 2);
                $acc['credito'] = round($acc['credito'] + $credito, 2);
                $acc['total']   = round($acc['contado'] + $acc['credito'], 2);
                unset($acc);
            }
        }

        return $this->splits[$key] = [
            'zone'        => (float) $plan->total,
            'supervisors' => $out,
            'rest'        => round((float) $plan->total - array_sum(array_column($out, 'total')), 2),
        ];
    }

    /**
     * Segmento de un medidor del cubo: clave numérica = ATQ; todo lo demás (estaciones "EC…",
     * plantas "PTA…", carburación, muelles, medidores con nombre) = "ec", que en el plan es EC +
     * muelles (KpiSalesPlan::segmentPlan). Cada zona clasifica distinto sus plantas en el plan
     * (Varagas y Álamo las tienen en muelles; Santa Catarina, Montemorelos o Aldama en EC), así
     * que no se separan: el plan no-ATQ se reparte entre quienes venden fuera de ATQ.
     */
    public static function meterSegment(string $meterKey): string
    {
        return preg_match('/^\d+$/', trim($meterKey)) ? 'atq' : 'ec';
    }

    /** @var array<string, \Illuminate\Support\Collection> medidores del cubo por año-mes (todas las zonas) */
    private array $meterCache = [];

    /**
     * Medidores del cubo del mes, de todas las zonas. Incluye la venta sin supervisor: cuenta en el
     * total del segmento (no cubierta), así su parte del plan queda en "Sin supervisor asignado".
     */
    private function meters(int $year, int $month): \Illuminate\Support\Collection
    {
        return $this->meterCache["{$year}-{$month}"] ??= DB::table('cascadeo_meter_months')
            ->where(['year' => $year, 'month' => $month])
            ->get(['zone_key', 'meter_key', 'supervisor_key', 'liters']);
    }
}
