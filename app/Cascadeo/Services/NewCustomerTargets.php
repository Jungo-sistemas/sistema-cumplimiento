<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiLeverValue;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Metas de "Litros de crédito de nuevos clientes" (cascadeo:metas-nuevos). No hay fuente oficial,
 * así que se calculan con lo vendido (regla provisional, KPIs/PROVISIONALES.md 2.3 y 2.4):
 *
 *   supervisor y zona   por camada (9 dic 2026), como región y dirección, con el detalle de clientes
 *                       nuevos del nodo; el mes de entrada de cada cliente es el de las zonas. Un
 *                       supervisor sin meses base (llegó después) toma el ritmo de su zona. Sin
 *                       detalle de clientes: promedio del real de los meses base + incremento, la
 *                       misma meta todos los meses. --meta=clave=litros fija una meta plana.
 *   región y dirección  por camada (13 nov 2026): ritmo × número de mes, con ritmo = litros promedio
 *                       que trae la camada de clientes nuevos de un mes base (sus zonas) + incremento.
 *                       Sin detalle de clientes, la suma de las metas de sus zonas.
 *
 * Al supervisor solo se le pone meta en los meses en que tenía la ratio (SupervisorLitrosTargets::heldBy):
 * con el cubo del mes ya cargado, si tiene litros; con el cubo aún sin cargar (meses por venir), sí.
 *
 * Se guardan como captura manual, para que ninguna carga automática las pise. Al volver a correr se
 * reemplazan las de corridas anteriores (bitácora "Metas nuevos clientes…"); las capturadas en
 * pantalla o en el Excel de captura se conservan, y los meses cerrados no se tocan.
 */
class NewCustomerTargets
{
    public const RUN_PREFIX = 'Metas nuevos clientes';

    public const OK        = 'ok';
    public const MANUAL    = 'manual';
    public const CERRADO   = 'cerrado';
    public const NO_ERA    = 'no_era_supervisor';

    public function __construct(private KpiValueWriter $writer, private SupervisorLitrosTargets $holders) {}

    /**
     * @param array<int, int>     $months   meses que reciben meta
     * @param array<int, int>     $base     meses cuyo real se promedia
     * @param array<string, float> $fixed   external_key => meta mensual fija
     * @return array{run: KpiImportRun, rows: array<int, array>, unknown: array<int, string>, saved: int}
     */
    public function calculate(int $year, array $months, array $base, float $increase, array $fixed, ?User $user = null, bool $dryRun = false): array
    {
        $kpi = $this->writer->definitionId(SalesCubeLoader::KPI_NUEVOS)
            ?? throw new RuntimeException('Falta el KPI "' . SalesCubeLoader::KPI_NUEVOS . '" en el catálogo: corre CascadeoSeeder.');

        $nodes = OrgNode::measured()
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->get()
            ->filter(fn (OrgNode $n) => $this->writer->catalogRow($n, SalesCubeLoader::KPI_NUEVOS) !== null);

        $unknown = array_values(array_diff(array_keys($fixed), $nodes->pluck('external_key')->map(fn ($k) => (string) $k)->all()));

        $rows    = [];
        $entries = [];
        $zoneMeta = []; // zona => mes => meta vigente (la que se escribe o la que se conserva)

        // 1) Zonas y supervisores (zonas primero: un supervisor sin meses base toma el ritmo de su zona).
        //    Por camada (9 dic 2026), igual que región y dirección, si el nodo tiene el detalle de
        //    clientes nuevos del cubo: la meta plana iba contra "nuevo todo el año" (bajísima en
        //    ene–may, arriba de 400 % en sep–nov). El mes de entrada de cada cliente es el de la zona,
        //    para que a quien recibe una ratio a medio año no le cuenten como camada los que heredó.
        //    Sin detalle, el promedio plano de antes. --meta fija una meta plana para el nodo.
        $entry     = $this->entryMonths($nodes->where('kind', OrgNode::KIND_ZONA)->pluck('id')->all(), $year);
        $zoneRates = [];
        foreach ($nodes->whereIn('kind', [OrgNode::KIND_ZONA, OrgNode::KIND_SUPERVISOR])->sortBy(fn (OrgNode $n) => $n->kind === OrgNode::KIND_ZONA ? 0 : 1) as $node) {
            $key     = (string) $node->external_key;
            $cohorts = isset($fixed[$key]) ? [] : $this->cohorts([$node->id], $year, $entry);
            $inBase  = array_intersect_key($cohorts, array_flip($base));
            $rate    = $inBase ? array_sum($inBase) / count($inBase) * (1 + $increase / 100) : null;
            $inherit = false;
            if ($cohorts && ! $inBase && $node->kind === OrgNode::KIND_SUPERVISOR && isset($zoneRates[$node->parent_id])) {
                $rate    = $zoneRates[$node->parent_id];   // llegó después de los meses base
                $inherit = true;
            }
            if ($node->kind === OrgNode::KIND_ZONA && $rate !== null) {
                $zoneRates[$node->id] = $rate;
            }

            if ($cohorts) {
                $row = ['node' => $node, 'base' => $inBase, 'average' => $inBase ? array_sum($inBase) / count($inBase) : null, 'meta' => null,
                    'fixed' => false, 'months' => [], 'by_month' => [], 'cohort_rate' => $rate ?? 0.0, 'inherited' => $inherit];
            } else {
                $real = $this->monthlyResults($node, $kpi, $year, $base);
                $meta = isset($fixed[$key])
                    ? round($fixed[$key], 2)
                    : ($real ? round(array_sum($real) / count($real) * (1 + $increase / 100), -2) : null);
                $row  = ['node' => $node, 'base' => $real, 'average' => $real ? array_sum($real) / count($real) : null, 'meta' => $meta, 'fixed' => isset($fixed[$key]), 'months' => []];
            }

            foreach ($months as $m) {
                $meta = $cohorts ? ($rate ? round($rate * $m, -2) : 0.0) : $row['meta'];
                if ($meta === null) {
                    continue;
                }
                $status = $this->status($node, $kpi, $year, $m);
                if ($status === null) {
                    continue;
                }
                if ($meta <= 0) {
                    // Sin clientes nuevos en los meses base: sin meta (se quita la de una corrida anterior)
                    if ($status === self::OK) {
                        $entries[] = ['type' => 'meta', 'year' => $year, 'month' => $m, 'week' => 0, 'node_id' => $node->id, 'definition_id' => $kpi, 'value' => null];
                    }
                    continue;
                }
                $row['months'][$m] = $status;
                if ($cohorts) {
                    $row['by_month'][$m] = $meta;
                }
                if ($status === self::OK) {
                    $entries[] = $this->entry($node, $kpi, $year, $m, $meta);
                }
                if ($node->kind === OrgNode::KIND_ZONA) {
                    $zoneMeta[$node->id][$m] = $status === self::OK ? $meta : $this->currentTarget($node, $kpi, $year, $m);
                }
            }
            if ($cohorts) {
                $row['meta'] = $row['by_month'] ? max($row['by_month']) : null;
            }
            $rows[] = $row;
        }

        // 2) Región y dirección: meta por camada (13 nov 2026). Con muchos clientes, cada mes entra una
        //    camada de clientes nuevos y las anteriores siguen sumando ("nuevo todo el año"), así que
        //    la meta crece con los meses: ritmo × número de mes, con ritmo = litros promedio que trae
        //    la camada de un mes base + incremento. Sin detalle de clientes, la suma de sus zonas.
        $zones = $nodes->where('kind', OrgNode::KIND_ZONA);
        foreach ($nodes->whereIn('kind', [OrgNode::KIND_REGION, OrgNode::KIND_DIRECCION]) as $node) {
            $subtree = $node->subtreeIds();
            $mine    = $zones->filter(fn (OrgNode $z) => $subtree->contains($z->id));
            $cohorts = $this->cohorts($mine->pluck('id')->all(), $year);
            $inBase  = array_intersect_key($cohorts, array_flip($base));
            $rate    = $inBase ? array_sum($inBase) / count($inBase) * (1 + $increase / 100) : null;
            $row     = ['node' => $node, 'base' => $inBase, 'average' => $inBase ? array_sum($inBase) / count($inBase) : null, 'meta' => null, 'fixed' => false, 'months' => [], 'by_month' => []]
                + ($rate ? ['cohort_rate' => $rate] : ['sum_of' => $mine->count()]);

            foreach ($months as $m) {
                $sum = $rate
                    ? round($rate * $m, -2)
                    : $mine->sum(fn (OrgNode $z) => $zoneMeta[$z->id][$m] ?? 0);
                if ($sum <= 0) {
                    continue;
                }
                $status = $this->status($node, $kpi, $year, $m);
                $row['months'][$m]   = $status;
                $row['by_month'][$m] = $sum;
                if ($status === self::OK) {
                    $entries[] = $this->entry($node, $kpi, $year, $m, $sum);
                }
            }
            $row['meta'] = $row['by_month'] ? max($row['by_month']) : null;
            $rows[]      = $row;
        }

        $run = KpiImportRun::create([
            'file_name' => sprintf('%s %d (promedio %s + %s %%, solo crédito; por camada)', self::RUN_PREFIX, $year, self::range($base), rtrim(rtrim(number_format($increase, 2), '0'), '.')),
            'origin'    => KpiTarget::ORIGIN_MANUAL,
            'user_id'   => $user?->id,
            'dry_run'   => $dryRun,
            'status'    => 'ok',
            'rows_read' => count($rows),
            'errors'    => $unknown ? array_map(fn ($k) => "--meta={$k}: no hay un nodo medido con esa clave", $unknown) : null,
        ]);

        $saved = 0;
        if (! $dryRun && $entries) {
            $saved = $this->writer->save($entries, KpiTarget::ORIGIN_MANUAL, $user, $run)['targets'];
        }

        return ['run' => $run->refresh(), 'rows' => $rows, 'unknown' => $unknown, 'saved' => $saved];
    }

    /**
     * Camada de cada mes: litros a crédito que dieron, en el mes en que entraron, los clientes que
     * fueron nuevos ese mes, en estas zonas. Sale del detalle de la palanca de clientes nuevos que
     * guarda el cubo (un renglón por cliente y mes); el mes de entrada es el primero en que aparece.
     *
     * @param  array<int, int>  $zoneIds
     * @return array<int, float> mes => litros de la camada (solo meses con cubo cargado)
     */
    private function cohorts(array $zoneIds, int $year, ?array $entry = null): array
    {
        $byMonth = $this->clientsByMonth($zoneIds, $year);
        $own     = $this->entryMonths($zoneIds, $year);
        $entry ??= $own;

        $cohorts = [];
        foreach ($byMonth as $m => $clients) {
            $cohorts[$m] = 0.0;
            foreach ($clients as $client => $liters) {
                // Mes de entrada: el de las zonas; si la zona no lo trae, el primero en este nodo
                if (($entry[$client] ?? $own[$client]) === $m) {
                    $cohorts[$m] += $liters;
                }
            }
        }

        return $cohorts;
    }

    /** @return array<int, array<string, float>> mes => cliente => litros, del detalle de la palanca de clientes nuevos */
    private function clientsByMonth(array $nodeIds, int $year): array
    {
        $byMonth = [];
        foreach (KpiLeverValue::whereIn('org_node_id', $nodeIds)->where(['lever_key' => Levers::CLIENTES_NUEVOS, 'year' => $year])->get() as $lever) {
            $byMonth[$lever->month] ??= [];
            foreach ($lever->detail ?? [] as $r) {
                $byMonth[$lever->month][$r['cliente']] = ($byMonth[$lever->month][$r['cliente']] ?? 0) + (float) ($r['litros'] ?? 0);
            }
        }
        ksort($byMonth);

        return $byMonth;
    }

    /** @return array<string, int> cliente => primer mes en que aparece en esos nodos */
    private function entryMonths(array $nodeIds, int $year): array
    {
        $entry = [];
        foreach ($this->clientsByMonth($nodeIds, $year) as $m => $clients) {
            foreach (array_keys($clients) as $client) {
                $entry[$client] ??= $m;
            }
        }

        return $entry;
    }

    /** @return array<int, float> mes => real del último corte, solo meses con resultado */
    private function monthlyResults(OrgNode $node, int $kpi, int $year, array $months): array
    {
        return KpiResult::where(['org_node_id' => $node->id, 'kpi_definition_id' => $kpi, 'year' => $year])
            ->whereIn('month', $months)
            ->orderByDesc('week')
            ->get()
            ->unique('month')
            ->sortBy('month')
            ->mapWithKeys(fn (KpiResult $r) => [$r->month => (float) $r->value])
            ->all();
    }

    /** ¿Se escribe la meta de ese mes? null = no aplica (no era el supervisor). */
    private function status(OrgNode $node, int $kpi, int $year, int $month): ?string
    {
        if ($node->kind === OrgNode::KIND_SUPERVISOR && $this->holders->heldBy($node, $year, $month) === false) {
            return null;
        }
        if ($this->writer->isClosed($node->company_id, $year, $month)) {
            return self::CERRADO;
        }

        $current = KpiTarget::with('importRun')->where(['org_node_id' => $node->id, 'kpi_definition_id' => $kpi, 'year' => $year, 'month' => $month])->first();
        $ours    = $current?->origin === KpiTarget::ORIGIN_MANUAL && str_starts_with((string) $current->importRun?->file_name, self::RUN_PREFIX);

        return $current?->origin === KpiTarget::ORIGIN_MANUAL && ! $ours ? self::MANUAL : self::OK;
    }

    private function currentTarget(OrgNode $node, int $kpi, int $year, int $month): ?float
    {
        $value = KpiTarget::where(['org_node_id' => $node->id, 'kpi_definition_id' => $kpi, 'year' => $year, 'month' => $month])->value('target');

        return $value === null ? null : (float) $value;
    }

    private function entry(OrgNode $node, int $kpi, int $year, int $month, float $value): array
    {
        return ['type' => 'meta', 'year' => $year, 'month' => $month, 'week' => 0, 'node_id' => $node->id, 'definition_id' => $kpi, 'value' => $value];
    }

    /** "feb–ago" para [2..8]; "jul, sep" si no son seguidos. */
    public static function range(array $months): string
    {
        $names = [1 => 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        sort($months);
        $continuous = count($months) > 2 && end($months) - reset($months) === count($months) - 1;

        return $continuous
            ? $names[reset($months)] . '–' . $names[end($months)]
            : implode(', ', array_map(fn ($m) => $names[$m], $months));
    }

    /** Meses de un texto "1-12", "11,12" o "2-8". @return array<int, int> */
    public static function parseMonths(string $raw): array
    {
        $months = [];
        foreach (explode(',', $raw) as $part) {
            if (! preg_match('/^\s*(\d{1,2})\s*(?:-\s*(\d{1,2}))?\s*$/', $part, $m)) {
                throw new RuntimeException("Meses inválidos: \"{$raw}\" (usa p. ej. 1-12 o 11,12)");
            }
            $from = (int) $m[1];
            $to   = isset($m[2]) ? (int) $m[2] : $from;
            if ($from < 1 || $to > 12 || $from > $to) {
                throw new RuntimeException("Meses inválidos: \"{$raw}\" (del 1 al 12)");
            }
            $months = array_merge($months, range($from, $to));
        }

        return array_values(array_unique($months));
    }
}
