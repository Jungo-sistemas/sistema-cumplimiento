<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiLeverValue;
use App\Cascadeo\Models\KpiProfileKpi;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Fuente provisional del piloto: copia a cascadeo_lever_values los listados por ATQ que ya calcula el
 * dashboard KPI (tabla kpi_detail_items de su base), para mostrarlos como palancas de la zona.
 * Solo lectura sobre la base de KPI. La zona se cruza por número de zona:
 * cascadeo_org_nodes.external_key "06-01" ↔ zones.zona_id = 1.
 */
class KpiDashboardDetailLoader
{
    public const CONNECTION = 'cascadeo_kpi';

    /** indicadores.id del dashboard KPI => palanca (Levers::DEFINITIONS) */
    public const INDICATORS = [
        15 => 'kpi_venta_cero',
        16 => 'kpi_venta_cero_15',
        6  => 'kpi_atq_bajo_objetivo',
        11 => 'kpi_atq_bajo_servicios',
    ];

    /** indicadores.id de "Cartera vencida > 60 días" en el dashboard KPI (saldo vencido por zona y corte). */
    public const CARTERA_INDICATOR = 21;

    public function __construct(private KpiValueWriter $writer) {}

    public function connection(): ConnectionInterface
    {
        config(['database.connections.' . self::CONNECTION => config('cascadeo.kpi_db')]);

        try {
            $connection = DB::connection(self::CONNECTION);
            $connection->getPdo();
        } catch (Throwable $e) {
            throw new RuntimeException('No se pudo conectar a la base del dashboard KPI (CASCADEO_KPI_DB_*): ' . $e->getMessage());
        }

        return $connection;
    }

    /**
     * @return array{run: KpiImportRun, zones: array<int, array{node: OrgNode, levers: array<string, int>}>}
     */
    public function load(int $year, int $month, ?User $user = null, bool $dryRun = false): array
    {
        $kpi     = $this->connection();
        $empresa = config('cascadeo.kpi_empresa');

        $zones = OrgNode::measured()
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->where('kind', OrgNode::KIND_ZONA)
            ->where('external_key', 'like', "{$empresa}-%")
            ->get();

        $loaded = [];

        foreach ($zones as $node) {
            $zonaId = (int) substr($node->external_key, strlen($empresa) + 1);

            $rows = $kpi->table('kpi_detail_items')
                ->join('zones', 'zones.id', '=', 'kpi_detail_items.zone_id')
                ->where('zones.zona_id', $zonaId)
                ->where('kpi_detail_items.year', $year)
                ->where('kpi_detail_items.month', $month)
                ->whereIn('kpi_detail_items.indicador_id', array_keys(self::INDICATORS))
                ->pluck('kpi_detail_items.items', 'kpi_detail_items.indicador_id');

            $levers = [];
            foreach (self::INDICATORS as $indicator => $leverKey) {
                if (! isset($rows[$indicator])) {
                    continue;
                }
                $items             = array_values(json_decode($rows[$indicator], true) ?: []);
                $levers[$leverKey] = $items;
            }

            $loaded[] = ['node' => $node, 'levers' => $levers];
        }

        $cartera = $this->cartera($kpi, $year, $month);

        $run = KpiImportRun::create([
            'file_name' => 'dashboard KPI · kpi_detail_items',
            'origin'    => KpiTarget::ORIGIN_CUBO,
            'user_id'   => $user?->id,
            'dry_run'   => $dryRun,
            'status'    => 'ok',
            'rows_read' => array_sum(array_map(fn ($z) => count($z['levers']), $loaded)),
        ]);

        if (! $dryRun && $cartera['entries']) {
            $this->writer->save($cartera['entries'], KpiTarget::ORIGIN_CUBO, $user, $run);
        }

        if (! $dryRun) {
            DB::transaction(function () use ($loaded, $year, $month, $run) {
                foreach ($loaded as $zone) {
                    foreach ($zone['levers'] as $leverKey => $items) {
                        $detail = array_map(fn ($item) => array_diff_key($item, ['detalle_dias' => true]), $items);

                        KpiLeverValue::updateOrCreate(
                            ['org_node_id' => $zone['node']->id, 'lever_key' => $leverKey, 'year' => $year, 'month' => $month],
                            [
                                'summary'       => Levers::summarize($leverKey, $detail),
                                'detail'        => $detail,
                                'origin'        => KpiTarget::ORIGIN_CUBO,
                                'import_run_id' => $run->id,
                            ]
                        );
                    }
                }
            });
        }

        return [
            'run'     => $run,
            'zones'   => array_map(fn ($z) => ['node' => $z['node'], 'levers' => array_map('count', $z['levers'])], $loaded),
            'cartera' => $cartera['value'],
        ];
    }

    /**
     * Cartera vencida > 60 días de la dirección, como el dashboard KPI: INCREMENTO del saldo vencido
     * contra el cierre del mes anterior (saldo del último corte − "resultado_mes_anterior"), sumando
     * las zonas medidas (en el piloto, San Nicolás). Meta: el plan del dashboard, que es el aumento máximo
     * permitido del mes (cascadeo.kpis_techo); sin plan, la de cascadeo.metas_fijas. Una meta
     * capturada a mano manda.
     *
     * @return array{value: ?float, entries: array<int, array>}
     */
    private function cartera(ConnectionInterface $kpi, int $year, int $month): array
    {
        if (! $kpi->getSchemaBuilder()->hasTable('kpi_weekly_values')) {
            return ['value' => null, 'entries' => []];
        }

        // Zonas medidas ("06-01") → zona_id del dashboard (1)
        $empresa = config('cascadeo.kpi_empresa');
        $zonaIds = array_map(fn ($key) => (int) substr($key, strlen($empresa) + 1),
            array_filter(OrgNode::measuredZoneKeys(), fn ($key) => str_starts_with($key, "{$empresa}-")));

        // [zona][semana][slug] del último corte con saldo
        $byZone = $kpi->table('kpi_weekly_values as v')
            ->join('kpi_row_types as rt', 'rt.id', '=', 'v.kpi_row_type_id')
            ->join('zones as z', 'z.id', '=', 'v.zone_id')
            ->whereIn('z.zona_id', $zonaIds)
            ->where('rt.indicador_id', self::CARTERA_INDICATOR)
            ->whereIn('rt.slug', ['valor_indicador', 'resultado_mes_anterior'])
            ->where('v.year', $year)
            ->where('v.month', $month)
            ->get(['v.zone_id', 'v.week', 'rt.slug', 'v.value'])
            ->groupBy('zone_id')
            ->map(function ($rows) {
                $last = $rows->where('slug', 'valor_indicador')->sortBy('week')->last();
                if (! $last) {
                    return null;
                }
                $prev = $rows->where('slug', 'resultado_mes_anterior')->firstWhere('week', $last->week)
                    ?? $rows->where('slug', 'resultado_mes_anterior')->sortBy('week')->last();

                return (float) $last->value - (float) ($prev->value ?? 0);
            })
            ->filter(fn ($v) => $v !== null);

        if ($byZone->isEmpty()) {
            return ['value' => null, 'entries' => []];
        }

        $value = round($byZone->sum(), 2);
        $plan  = $kpi->getSchemaBuilder()->hasTable('kpi_monthly_plans')
            ? (float) $kpi->table('kpi_monthly_plans')
                ->where(['indicador_id' => self::CARTERA_INDICATOR, 'year' => $year, 'month' => $month])
                ->whereIn('zone_id', $byZone->keys())
                ->sum('plan_mensual')
            : 0.0;
        $node  = OrgNode::measured()
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->where('kind', OrgNode::KIND_DIRECCION)
            ->where('external_key', config('cascadeo.kpi_empresa'))
            ->first();

        $row = $node ? $this->writer->catalogRow($node, 'cartera_vencida_60') : null;
        if (! $row || $row->source !== KpiProfileKpi::SOURCE_AUTO) {
            return ['value' => $value, 'entries' => []];
        }

        $defId   = $this->writer->definitionId('cartera_vencida_60');
        $base    = ['year' => $year, 'month' => $month, 'week' => 0, 'node_id' => $node->id, 'definition_id' => $defId];
        $entries = [['type' => 'resultado', 'value' => $value] + $base];

        $meta   = $plan ?: config('cascadeo.metas_fijas.cartera_vencida_60');
        $manual = KpiTarget::where(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => $year, 'month' => $month])
            ->where('origin', KpiTarget::ORIGIN_MANUAL)->exists();
        if ($meta && ! $manual) {
            $entries[] = ['type' => 'meta', 'value' => (float) $meta] + $base;
        }

        return ['value' => $value, 'entries' => $entries];
    }
}
