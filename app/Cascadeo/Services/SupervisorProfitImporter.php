<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiProfileKpi;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use RuntimeException;

/**
 * Utilidad, gasto y margen de los supervisores desde el JSON que genera Finanzas
 * (utilidadsupervisor_<versión>_<fecha>.json, del notebook utilidadSupervisor). Estructura:
 *
 *   meses: ["2026-01", …]
 *   regiones[].zonas[].supervisores[]: num_sup, supervisor, meses{"2026-09": {…}}
 *
 * Por supervisor y mes se toman:
 *   utilidad_neta        utilidad_medidores: Σ (Utilidad de Operación 2 − Gasto Fijo Común × k) de
 *                        sus medidores. Con cascadeo.utilidad_supervisores.con_planta, "utilidad"
 *                        (más su parte de la planta de la zona, por litros).
 *   meta de utilidad     meta_utilidad: por medidor, su utilidad esperada (suavizado exponencial de
 *                        sus meses anteriores) más el resto del plan de la zona repartido por litros
 *   gasto_operativo      gasto: gasto controlable de GASTOS (tiempo extra, comisiones, combustible,
 *                        mantenimiento, electricidad, agua); meta_gasto con la misma lógica que la
 *                        meta de utilidad
 *   margen_contribucion  margen de contribución de sus medidores; meta = meta_margen_contribucion del
 *                        JSON (hoy viene null: Finanzas no tiene presupuesto de margen)
 *
 * El supervisor se cruza por num_sup con la external_key de su nodo. En los meses que se cargan, un
 * supervisor medido sin datos (no tenía medidores) queda sin valores: se borra lo de cargas
 * anteriores. Las metas capturadas en pantalla nunca se sobrescriben ni se borran.
 *
 * Meses congelados: cada JSON nuevo recalcula las metas de todos sus meses (la parte no asignable
 * de la zona y los titulares salen de todo el año), así que la operación mensual carga solo el mes
 * nuevo ($onlyMonths, --meses). Los meses cerrados nunca se tocan.
 */
class SupervisorProfitImporter
{
    public function __construct(private KpiValueWriter $writer, private PreviousMonthTargets $previous) {}

    /**
     * @param array<int, string>|null $onlyMonths meses a cargar (AAAA-MM); null = todos los del JSON
     * @return array{run: KpiImportRun, version: ?string, con_planta: bool, rows: array<int, array>, notes: array<int, string>, months: array<int, string>, replaced: array<int, string>}
     */
    public function import(string $path, ?User $user = null, bool $dryRun = false, ?array $onlyMonths = null): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el archivo: {$path}");
        }
        $json = json_decode(file_get_contents($path), true);
        if (! is_array($json) || ! isset($json['meses'], $json['regiones'])) {
            throw new RuntimeException('El archivo no parece el JSON de utilidad por supervisor (faltan "meses" o "regiones").');
        }

        $withPlant = (bool) config('cascadeo.utilidad_supervisores.con_planta');
        $nodes     = OrgNode::measured()
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->where('kind', OrgNode::KIND_SUPERVISOR)
            ->whereNotNull('external_key')
            ->get()
            ->keyBy(fn ($n) => SalesCubeLoader::normalizeKey($n->external_key));

        $months = [];
        foreach ($json['meses'] as $ym) {
            if (! preg_match('/^(\d{4})-(\d{2})$/', (string) $ym, $m)) {
                throw new RuntimeException("Mes inválido en el JSON: \"{$ym}\" (se espera AAAA-MM)");
            }
            $months[$ym] = [(int) $m[1], (int) $m[2]];
        }

        if ($onlyMonths !== null) {
            $missing = array_diff($onlyMonths, array_keys($months));
            if ($missing) {
                throw new RuntimeException(sprintf('El JSON no trae %s (trae %s a %s).', implode(', ', $missing), array_key_first($months), array_key_last($months)));
            }
            $months = array_intersect_key($months, array_flip($onlyMonths));
        }

        $notes = [];
        foreach ($months as $ym => [$year, $month]) {
            $closed = collect(config('cascadeo.company_ids', []))->contains(fn ($company) => $this->writer->isClosed((int) $company, $year, $month));
            if ($closed) {
                $notes[] = "{$ym} está cerrado: no se tocó (un admin debe reabrirlo para recargarlo)";
                unset($months[$ym]);
            }
        }

        // Meses que ya tenían utilidad de alguna carga anterior (se reemplazan, metas incluidas)
        $replaced = [];
        $utilidad = $this->writer->definitionId('utilidad_neta');
        foreach ($months as $ym => [$year, $month]) {
            $loaded = KpiResult::whereIn('org_node_id', $nodes->pluck('id'))
                ->where(['kpi_definition_id' => $utilidad, 'year' => $year, 'month' => $month])
                ->whereNotNull('value')
                ->exists();
            if ($loaded) {
                $replaced[] = $ym;
            }
        }

        // [nodo][mes] => valores (se suman si el supervisor aparece en dos zonas)
        $values = [];
        foreach ($json['regiones'] as $region) {
            foreach ($region['zonas'] ?? [] as $zone) {
                foreach ($zone['supervisores'] ?? [] as $sup) {
                    $node = $nodes->get(SalesCubeLoader::normalizeKey((string) ($sup['num_sup'] ?? '')));
                    if (! $node) {
                        continue;
                    }
                    foreach ($sup['meses'] ?? [] as $ym => $v) {
                        if (! isset($months[$ym])) {
                            continue;
                        }
                        $acc = &$values[$node->id][$ym];
                        $acc ??= ['utilidad' => 0.0, 'meta_utilidad' => null, 'gasto' => 0.0, 'meta_gasto' => null, 'margen' => 0.0, 'meta_margen' => null, 'planta' => 0.0, 'zona' => $zone['zona'] ?? null];
                        $acc['utilidad']      += (float) ($withPlant ? ($v['utilidad'] ?? 0) : ($v['utilidad_medidores'] ?? $v['utilidad'] ?? 0));
                        $acc['planta']        += (float) ($v['planta'] ?? 0);
                        $acc['gasto']         += (float) ($v['gasto'] ?? 0);
                        $acc['margen']        += (float) ($v['margen_contribucion'] ?? 0);
                        $acc['meta_utilidad']  = self::add($acc['meta_utilidad'], $v['meta_utilidad'] ?? null);
                        $acc['meta_gasto']     = self::add($acc['meta_gasto'], $v['meta_gasto'] ?? null);
                        $acc['meta_margen']    = self::add($acc['meta_margen'], $v['meta_margen_contribucion'] ?? null);
                        unset($acc);
                    }
                }
            }
        }

        $entries = [];
        $rows    = [];
        foreach ($nodes as $node) {
            if ($months && ! isset($values[$node->id])) {
                $notes[] = "{$node->name} ({$node->external_key}) no aparece en el JSON en los meses cargados: quedan sin utilidad, gasto ni margen";
            }
            foreach ($months as $ym => [$year, $month]) {
                $v = $values[$node->id][$ym] ?? null;
                $this->put($entries, $node, 'utilidad_neta', $year, $month, $v ? $v['utilidad'] : null, $v['meta_utilidad'] ?? null);
                $this->put($entries, $node, 'gasto_operativo', $year, $month, $v ? $v['gasto'] : null, $v['meta_gasto'] ?? null);
                $this->put($entries, $node, 'margen_contribucion', $year, $month, $v ? $v['margen'] : null, $v['meta_margen'] ?? null);
                if ($v) {
                    $rows[] = ['node' => $node, 'month' => $ym] + $v;
                }
            }
        }

        $run = KpiImportRun::create([
            'file_name' => basename($path) . ' (' . ($json['version'] ?? 'sin versión') . ($withPlant ? ', con planta' : ', sin planta') . ')',
            'origin'    => KpiTarget::ORIGIN_CUBO,
            'user_id'   => $user?->id,
            'dry_run'   => $dryRun,
            'status'    => 'ok',
            'rows_read' => count($rows),
            'errors'    => $notes ?: null,
        ]);

        if (! $dryRun && $entries) {
            $this->writer->save($entries, KpiTarget::ORIGIN_CUBO, $user, $run);
            // Sin meta de margen en el JSON: se vuelve a poner la del mes anterior (PreviousMonthTargets)
            foreach (collect($months)->groupBy(fn ($p) => $p[0]) as $y => $periods) {
                $this->previous->apply((int) $y, $periods->pluck(1)->all(), $user);
            }
        }

        return [
            'run' => $run->refresh(), 'version' => $json['version'] ?? null, 'con_planta' => $withPlant, 'rows' => $rows, 'notes' => $notes,
            'months' => array_keys($months), 'replaced' => $replaced,
        ];
    }

    /**
     * Resultado y meta del mes. null = se borra lo que haya (sin datos ese mes); una meta
     * capturada en pantalla no se toca.
     */
    private function put(array &$entries, OrgNode $node, string $kpi, int $year, int $month, ?float $result, ?float $target): void
    {
        $row = $this->writer->catalogRow($node, $kpi);
        if (! $row || $row->source !== KpiProfileKpi::SOURCE_AUTO) {
            return;
        }
        $base = ['year' => $year, 'month' => $month, 'week' => 0, 'node_id' => $node->id, 'definition_id' => $row->kpi_definition_id];

        $entries[] = ['type' => 'resultado', 'value' => $result === null ? null : round($result, 2)] + $base;

        $manual = KpiTarget::where(['org_node_id' => $node->id, 'kpi_definition_id' => $row->kpi_definition_id, 'year' => $year, 'month' => $month])
            ->where('origin', KpiTarget::ORIGIN_MANUAL)->exists();
        if (! $manual) {
            $entries[] = ['type' => 'meta', 'value' => $target === null ? null : round($target, 2)] + $base;
        }
    }

    private static function add(?float $a, mixed $b): ?float
    {
        return is_numeric($b) ? ($a ?? 0.0) + (float) $b : $a;
    }
}
