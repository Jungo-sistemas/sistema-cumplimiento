<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;

/**
 * KPIs sin meta oficial que se comparan contra el real del mes anterior (cascadeo.kpis_meta_mes_anterior;
 * margen de contribución, decisión del 9 dic 2026: no hay presupuesto de margen por zona ni por
 * supervisor). Meta del mes = último real del mes anterior del mismo nodo.
 *
 * Se recalcula al final de cascadeo:finanzas y cascadeo:utilidad-supervisores (que borran la meta del
 * margen al cargar), para el mes cargado y el siguiente; cascadeo:metas-mes-anterior lo hace para todo
 * el año. Solo reemplaza las metas que puso esta regla: una meta capturada a mano o una que traiga
 * Finanzas se conserva, y los meses cerrados no se tocan.
 */
class PreviousMonthTargets
{
    public const RUN_PREFIX = 'Meta = real del mes anterior';

    public const OK      = 'ok';
    public const KEPT    = 'conservada';
    public const CLOSED  = 'cerrado';
    public const NO_PREV = 'sin mes anterior';

    public function __construct(private KpiValueWriter $writer) {}

    /**
     * @param array<int, int> $months meses cargados; también se recalcula el siguiente de cada uno
     * @return array{run: ?KpiImportRun, rows: array<int, array{node: OrgNode, kpi: string, year: int, month: int, target: ?float, status: string}>, saved: int}
     */
    public function apply(int $year, array $months, ?User $user = null, bool $dryRun = false): array
    {
        $keys = config('cascadeo.kpis_meta_mes_anterior', []);
        if (! $keys || ! $months) {
            return ['run' => null, 'rows' => [], 'saved' => 0];
        }

        $periods = collect($months)
            ->flatMap(fn ($m) => [[$year, (int) $m], $m == 12 ? [$year + 1, 1] : [$year, (int) $m + 1]])
            ->unique(fn ($p) => "{$p[0]}-{$p[1]}")
            ->sortBy(fn ($p) => $p[0] * 100 + $p[1])
            ->values();

        $nodes = OrgNode::measured()->whereIn('company_id', config('cascadeo.company_ids', []))->orderBy('id')->get();

        $rows    = [];
        $entries = [];
        foreach ($keys as $key) {
            $defId = $this->writer->definitionId($key);
            if (! $defId) {
                continue;
            }
            foreach ($nodes as $node) {
                if (! $this->writer->catalogRow($node, $key)) {
                    continue;
                }
                foreach ($periods as [$y, $m]) {
                    [$py, $pm] = $m === 1 ? [$y - 1, 12] : [$y, $m - 1];
                    $prev    = KpiResult::where(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => $py, 'month' => $pm])->orderByDesc('week')->value('value');
                    $current = KpiTarget::with('importRun')->where(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => $y, 'month' => $m])->first();
                    $ours    = $current && str_starts_with((string) $current->importRun?->file_name, self::RUN_PREFIX);

                    $status = match (true) {
                        $this->writer->isClosed($node->company_id, $y, $m) => self::CLOSED,
                        $current && ! $ours                                 => self::KEPT,
                        $prev === null                                      => self::NO_PREV,
                        default                                             => self::OK,
                    };

                    if ($status === self::OK) {
                        $entries[] = ['type' => 'meta', 'year' => $y, 'month' => $m, 'week' => 0, 'node_id' => $node->id, 'definition_id' => $defId, 'value' => round((float) $prev, 4)];
                    } elseif ($status === self::NO_PREV && $ours) {
                        // El mes anterior se quedó sin real: se quita la meta que había puesto esta regla
                        $entries[] = ['type' => 'meta', 'year' => $y, 'month' => $m, 'week' => 0, 'node_id' => $node->id, 'definition_id' => $defId, 'value' => null];
                    }

                    $rows[] = ['node' => $node, 'kpi' => $key, 'year' => $y, 'month' => $m, 'target' => $status === self::OK ? (float) $prev : ($current ? (float) $current->target : null), 'status' => $status];
                }
            }
        }

        if (! $entries) {
            return ['run' => null, 'rows' => $rows, 'saved' => 0];
        }

        $run = KpiImportRun::create([
            'file_name' => self::RUN_PREFIX . ' (' . implode(', ', $keys) . ')',
            'origin'    => KpiTarget::ORIGIN_CUBO,
            'user_id'   => $user?->id,
            'dry_run'   => $dryRun,
            'status'    => 'ok',
            'rows_read' => count($rows),
        ]);

        $saved = $dryRun ? 0 : $this->writer->save($entries, KpiTarget::ORIGIN_CUBO, $user, $run)['targets'];

        return ['run' => $run->refresh(), 'rows' => $rows, 'saved' => $saved];
    }
}
