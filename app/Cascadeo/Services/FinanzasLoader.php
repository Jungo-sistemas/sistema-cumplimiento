<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiLeverValue;
use App\Cascadeo\Models\KpiProfileKpi;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Carga al Cascadeo los KPIs financieros de un mes desde los reportes de Finanzas (Excel), que
 * vienen por nombre de filial y por medidor (ATQ o estación). Archivos del mes, en
 * cascadeo.finanzas_path, con el nombre del mes en mayúsculas:
 *
 *   ER POR ZONA <MES>             estado de resultados por filial: utilidad de operación de la
 *                                 zona, gasto, litros e inventario (% de eficiencia)
 *   PPTOS INDICADORES HOJA <MES>  real / año anterior / plan por filial: utilidad de operación,
 *                                 gasto operativo, descuentos y % de eficiencia
 *   MARGEN CON GASTOS XLS <MES>   por medidor: margen de contribución y gasto directo
 *   GASTOS <MES>                  por medidor: utilidad de operación (para repartir a supervisores)
 *
 * Reglas (provisionales del piloto, ver KPIs/PROVISIONALES.md):
 *   - Región y dirección suman solo sus zonas medidas (OrgNode::measuredZoneKeys); en el piloto,
 *     San Nicolás. La eficiencia y el gasto por litro se recalculan con lo de esas zonas.
 *   - Utilidad de zona, región y dirección = utilidad NETA del ER contra el plan neto del plan anual
 *     ("PLAN <año> MDI GAS", hoja "UTILIDAD NETA POR ZONA"), sin corporativo. Sin plan anual:
 *     utilidad de operación contra PPTOS.
 *   - Supervisores: solo con cascadeo.utilidad_supervisores.fuente = "finanzas" (cálculo anterior,
 *     por litros). Con "json" (lo normal) los carga cascadeo:utilidad-supervisores. Reglas del
 *     cálculo anterior:
 *   - Supervisor: utilidad de OPERACIÓN (no hay neta por medidor).
 *   - Supervisor: suma de sus ATQs y estaciones (supervisor principal del mes, cascadeo_meter_months).
 *     Su utilidad usa el gasto fijo común del ER: el de GASTOS se ajusta en proporción para que
 *     la suma de la zona sea la del ER. Su meta de utilidad = plan de la zona × su % de litros.
 *   - Gasto del supervisor = gasto directo de sus medidores; meta = plan de gasto de la zona × (gasto
 *     directo de la zona ÷ gasto real de la zona) × su % de litros.
 *   - Margen de contribución: suma de los medidores; sin presupuesto por zona (meta a mano). El
 *     presupuesto del archivo FINANZAS es de toda MDI, así que ya no se usa para la dirección.
 *   - Las metas capturadas en pantalla nunca se sobrescriben.
 */
class FinanzasLoader
{
    public const MESES = [1 => 'ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    private const K_UTILIDAD = 'utilidad_neta';
    private const K_MARGEN   = 'margen_contribucion';
    private const K_GASTO    = 'gasto_operativo';
    private const K_GASTO_L  = 'gasto_operativo_por_litro';
    private const K_EFIC     = 'eficiencia_plan';

    /** @var array{zones: array<string, float>, total: ?float}|null plan neto del mes */
    private ?array $planNeta = null;

    /** @var array<int, string> zonas medidas ("06-01"): las únicas que suman a región y dirección */
    private array $pilotZones = [];

    private array $entries = [];
    private array $levers  = [];
    private array $notes   = [];
    private array $definitionIds = [];

    public function __construct(private KpiValueWriter $writer, private PreviousMonthTargets $previous) {}

    /** @return array{run: KpiImportRun, files: array<string, ?string>, values: array<int, array>, notes: array<int, string>} */
    public function load(int $year, int $month, ?User $user = null, bool $dryRun = false): array
    {
        $this->entries = $this->levers = $this->notes = [];
        $dir   = rtrim(config('cascadeo.finanzas_path'), '/\\');
        $mes   = self::MESES[$month];
        $files = [
            'er'      => "{$dir}/ER POR ZONA {$mes}.xlsx",
            'pptos'   => "{$dir}/PPTOS INDICADORES HOJA {$mes}.xlsx",
            'margen'  => "{$dir}/MARGEN CON GASTOS XLS {$mes}.xlsx",
            'gastos'  => "{$dir}/GASTOS {$mes}.xlsx",
        ];
        $files = array_map(fn ($f) => $f && is_readable($f) ? $f : null, $files);

        if (! $files['er'] || ! $files['pptos']) {
            throw new RuntimeException("Faltan los reportes de {$mes} en {$dir}: se necesitan al menos \"ER POR ZONA {$mes}.xlsx\" y \"PPTOS INDICADORES HOJA {$mes}.xlsx\".");
        }

        $er     = $this->readEr($files['er']);
        $pptos  = $this->readPptos($files['pptos']);
        $margen = $files['margen'] ? $this->readMeters($files['margen'], 'margen') : [];
        $gastos = $files['gastos'] ? $this->readMeters($files['gastos'], 'gastos') : [];

        $planFile = config('cascadeo.plan_anual');
        $planFile = $planFile ? str_replace('{anio}', (string) $year, $planFile) : null;
        $this->planNeta = $planFile && is_readable($planFile) ? $this->readPlanNeta($planFile, $month) : null;
        $files['plan'] = $this->planNeta ? $planFile : null;
        if (! $this->planNeta) {
            $this->notes[] = 'Sin plan anual (cascadeo.plan_anual): zona, región y dirección usan utilidad de operación contra PPTOS';
        }

        $zones = DB::table('cascadeo_zones')->get()->keyBy('zone_key');
        $this->pilotZones = OrgNode::measuredZoneKeys();
        $nodes = OrgNode::with('parent')
            ->measured()
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->whereNotNull('external_key')
            ->get();

        foreach ($nodes as $node) {
            match ($node->kind) {
                OrgNode::KIND_ZONA       => $this->zone($node, $zones, $er, $pptos, $margen),
                OrgNode::KIND_REGION     => $this->region($node, $zones, $er, $pptos, $margen),
                OrgNode::KIND_DIRECCION  => $this->direction($node, $zones, $er, $pptos, $margen),
                // Con fuente "json" los supervisores los carga cascadeo:utilidad-supervisores
                OrgNode::KIND_SUPERVISOR => config('cascadeo.utilidad_supervisores.fuente') === 'finanzas'
                    ? $this->supervisor($node, $zones, $er, $pptos, $margen, $gastos, $year, $month)
                    : null,
                default                  => null,
            };
        }

        $run = KpiImportRun::create([
            'file_name' => "Finanzas {$mes}",
            'origin'    => KpiTarget::ORIGIN_CUBO,
            'user_id'   => $user?->id,
            'dry_run'   => $dryRun,
            'status'    => 'ok',
            'rows_read' => count($this->entries),
            'errors'    => $this->notes ?: null,
        ]);

        $entries = $this->withoutManualTargets($year, $month);

        if (! $dryRun) {
            $this->writer->save($entries, KpiTarget::ORIGIN_CUBO, $user, $run);
            // El margen no tiene meta: se compara contra el mes anterior (este mes y el siguiente)
            $this->previous->apply($year, [$month], $user);
            foreach ($this->levers as [$node, $key, $summary]) {
                KpiLeverValue::updateOrCreate(
                    ['org_node_id' => $node->id, 'lever_key' => $key, 'year' => $year, 'month' => $month],
                    ['summary' => $summary, 'detail' => [], 'origin' => KpiTarget::ORIGIN_CUBO, 'import_run_id' => $run->id, 'as_of_day' => null]
                );
            }
        }

        return [
            'run'    => $run->refresh(),
            'files'  => array_map(fn ($f) => $f ? basename($f) : null, $files),
            'values' => $this->summaryRows($entries),
            'notes'  => $this->notes,
        ];
    }

    // ------------------------------------------------------------------ niveles

    private function zone(OrgNode $node, Collection $zones, array $er, array $pptos, array $margen): void
    {
        $name = $zones->get($node->external_key)?->name;
        if (! $name || ! isset($er['zones'][$name])) {
            $this->notes[] = "Zona {$node->name}: no aparece en el ER (corre cascadeo:cubo para el catálogo de zonas)";
            return;
        }
        $z = $er['zones'][$name];
        $p = $pptos[$name] ?? null;

        $this->planNeta
            ? $this->put($node, self::K_UTILIDAD, $z['neta'], $this->planNeta['zones'][$name] ?? null)
            : $this->put($node, self::K_UTILIDAD, $z['uo'], $p['uo'][2] ?? null);
        $this->put($node, self::K_GASTO, $p['gasto'][0] ?? ($z['gasto_op'] + $z['gasto_admin']), $p['gasto'][2] ?? null);
        if ($margen) {
            $this->put($node, self::K_MARGEN, array_sum(array_column($margen[$name] ?? [], 'mc')), null);
        }
        if ($p) {
            $this->lever($node, Levers::DESCUENTOS, ['real' => $p['desc'][0], 'plan' => $p['desc'][2], 'anio_anterior' => $p['desc'][1]]);
            $this->lever($node, Levers::EFICIENCIA, ['real' => $z['efic'], 'plan' => round($p['efic'][2] * 100, 2), 'anio_anterior' => round($p['efic'][1] * 100, 2)]);
        }
    }

    private function region(OrgNode $node, Collection $zones, array $er, array $pptos, array $margen): void
    {
        [$empresa, $region] = array_pad(explode('-', $node->external_key, 2), 2, '');
        $names = $this->pilotNames($zones->filter(fn ($z) => $z->empresa === $empresa && $z->region === $region), $er);

        if ($names->isEmpty()) {
            $this->notes[] = "Región {$node->name}: sin zonas medidas en el ER";
            return;
        }

        $sum = fn (callable $f) => $names->sum(fn ($n) => $f($er['zones'][$n], $pptos[$n] ?? null, $n));

        $lts       = $sum(fn ($z) => $z['lts']);
        $ltsPlan   = $sum(fn ($z, $p) => $p['lts'][2] ?? 0);
        $ltsAA     = $sum(fn ($z, $p) => $p['lts'][1] ?? 0);
        $gasto     = $sum(fn ($z, $p) => $p['gasto'][0] ?? ($z['gasto_op'] + $z['gasto_admin']));
        $gastoPlan = $sum(fn ($z, $p) => $p['gasto'][2] ?? 0);
        $inv       = $sum(fn ($z) => $z['inv']);

        $this->planNeta
            ? $this->put($node, self::K_UTILIDAD, $sum(fn ($z) => $z['neta']), $sum(fn ($z, $p, $n) => $this->planNeta['zones'][$n] ?? 0))
            : $this->put($node, self::K_UTILIDAD, $sum(fn ($z) => $z['uo']), $sum(fn ($z, $p) => $p['uo'][2] ?? 0));
        $this->put($node, self::K_GASTO, $gasto, $gastoPlan ?: null);
        $this->put($node, self::K_GASTO_L, $lts > 0 ? round($gasto / $lts, 4) : null, $ltsPlan > 0 ? round($gastoPlan / $ltsPlan, 4) : null);
        if ($margen) {
            $this->put($node, self::K_MARGEN, $sum(fn ($z, $p, $n) => array_sum(array_column($margen[$n] ?? [], 'mc'))), null);
        }

        // Palancas ponderadas por litros (real con los reales, plan con los del plan)
        $this->lever($node, Levers::DESCUENTOS, [
            'real'          => $lts > 0 ? round($sum(fn ($z, $p) => ($p['desc'][0] ?? 0) * $z['lts']) / $lts, 4) : null,
            'plan'          => $ltsPlan > 0 ? round($sum(fn ($z, $p) => ($p['desc'][2] ?? 0) * ($p['lts'][2] ?? 0)) / $ltsPlan, 4) : null,
            'anio_anterior' => $ltsAA > 0 ? round($sum(fn ($z, $p) => ($p['desc'][1] ?? 0) * ($p['lts'][1] ?? 0)) / $ltsAA, 4) : null,
        ]);
        $this->lever($node, Levers::EFICIENCIA, [
            'real' => $lts - $inv > 0 ? round($inv / ($lts - $inv) * 100, 2) : null,
            'plan' => $ltsPlan > 0 ? round($sum(fn ($z, $p) => ($p['efic'][2] ?? 0) * ($p['lts'][2] ?? 0)) / $ltsPlan * 100, 2) : null,
        ]);
    }

    private function direction(OrgNode $node, Collection $zones, array $er, array $pptos, array $margen): void
    {
        $names = $this->pilotNames($zones->filter(fn ($z) => $z->empresa === $node->external_key), $er);
        if ($names->isEmpty()) {
            $this->notes[] = 'Dirección: sin zonas medidas en el ER';
            return;
        }
        $sum = fn (callable $f) => $names->sum(fn ($n) => $f($er['zones'][$n], $pptos[$n] ?? null, $n));

        // Eficiencia: inventario ÷ (venta − inventario) de sus zonas (misma fórmula que el dashboard KPI)
        $lts     = $sum(fn ($z) => $z['lts']);
        $inv     = $sum(fn ($z) => $z['inv']);
        $ltsPlan = $sum(fn ($z, $p) => $p['lts'][2] ?? 0);
        $this->put(
            $node,
            self::K_EFIC,
            $lts - $inv > 0 ? round($inv / ($lts - $inv) * 100, 2) : null,
            $ltsPlan > 0 ? round($sum(fn ($z, $p) => ($p['efic'][2] ?? 0) * ($p['lts'][2] ?? 0)) / $ltsPlan * 100, 2) : null
        );

        $this->planNeta
            ? $this->put($node, self::K_UTILIDAD, $sum(fn ($z) => $z['neta']), $sum(fn ($z, $p, $n) => $this->planNeta['zones'][$n] ?? 0))
            : $this->put($node, self::K_UTILIDAD, $sum(fn ($z) => $z['uo']), $sum(fn ($z, $p) => $p['uo'][2] ?? 0));

        // Margen: el de sus zonas, sin presupuesto (el de FINANZAS es de toda MDI); se borra el que haya quedado
        if ($margen) {
            $this->put($node, self::K_MARGEN, $sum(fn ($z, $p, $n) => array_sum(array_column($margen[$n] ?? [], 'mc'))), null);
            $this->clearTarget($node, self::K_MARGEN);
        }
    }

    /**
     * Nombres de filial (como vienen en el ER) de las zonas medidas de ese grupo del catálogo.
     *
     * @return Collection<int, string>
     */
    private function pilotNames(Collection $zones, array $er): Collection
    {
        return $zones->filter(fn ($z, $key) => in_array($key, $this->pilotZones, true))
            ->pluck('name')
            ->filter(fn ($n) => isset($er['zones'][$n]))
            ->values();
    }

    private function supervisor(OrgNode $node, Collection $zones, array $er, array $pptos, array $margen, array $gastos, int $year, int $month): void
    {
        $zoneKey = $node->parent?->external_key;
        $name    = $zoneKey ? $zones->get($zoneKey)?->name : null;
        if (! $name || ! isset($er['zones'][$name])) {
            return;
        }

        $map = DB::table('cascadeo_meter_months')->where(['zone_key' => $zoneKey, 'year' => $year, 'month' => $month])
            ->pluck('supervisor_key', 'meter_key');
        if ($map->isEmpty()) {
            $this->notes[] = "Supervisores de {$node->parent->name}: falta cargar el cubo de {$year}-{$month} (supervisor de cada ATQ)";
            return;
        }
        $mine = fn (string $meter) => (string) ($map[$meter] ?? '') === $node->external_key;

        // Sin ATQs ni estaciones en el mes, no era el supervisor: no hay datos (y se borra lo de cargas anteriores).
        if (! $map->contains(fn ($sup) => (string) $sup === $node->external_key)) {
            foreach ([self::K_UTILIDAD, self::K_MARGEN, self::K_GASTO] as $kpi) {
                $this->clear($node, $kpi);
            }
            return;
        }

        // Utilidad de operación por medidor, con el gasto fijo común ajustado al del ER
        $z   = $er['zones'][$name];
        $gfc = array_sum(array_column($gastos[$name] ?? [], 'gfc'));
        $k   = $gfc != 0.0 ? $z['gfc'] / $gfc : 1.0;
        $uo  = $lts = 0.0;
        foreach ($gastos[$name] ?? [] as $meter => $m) {
            if ($mine((string) $meter)) {
                $uo  += $m['uo2'] - $m['gfc'] * $k;
                $lts += $m['lts'];
            }
        }

        $plan = $pptos[$name]['uo'][2] ?? null;
        if ($gastos) {
            $this->put($node, self::K_UTILIDAD, round($uo, 2), $plan !== null && $z['lts'] > 0 ? round($plan * $lts / $z['lts'], 2) : null);
        }

        if ($margen) {
            $mc = $g = $lts = 0.0;
            foreach ($margen[$name] ?? [] as $meter => $m) {
                if ($mine((string) $meter)) {
                    $mc  += $m['mc'];
                    $g   += $m['gasto'];
                    $lts += $m['lts'];
                }
            }

            // Meta de gasto: del plan de la zona solo la parte de gasto directo (gasto de los medidores
            // ÷ gasto real de la zona), repartida por su % de litros.
            $zoneLts    = array_sum(array_column($margen[$name] ?? [], 'lts'));
            $zoneDirect = array_sum(array_column($margen[$name] ?? [], 'gasto'));
            $zoneGasto  = $pptos[$name]['gasto'][0] ?? ($z['gasto_op'] + $z['gasto_admin']);
            $gastoPlan  = $pptos[$name]['gasto'][2] ?? null;
            $meta = $gastoPlan !== null && $zoneGasto > 0 && $zoneLts > 0
                ? round($gastoPlan * $zoneDirect / $zoneGasto * $lts / $zoneLts, 2)
                : null;

            $this->put($node, self::K_MARGEN, round($mc, 2), null);
            $this->put($node, self::K_GASTO, round($g, 2), $meta);
        }
    }

    // ------------------------------------------------------------------ lectura

    /** @return array{zones: array<string, array>, total: array} */
    private function readEr(string $path): array
    {
        $rows = XlsxReader::rows($path);
        $head = array_map(fn ($v) => XlsxReader::key($v), $rows[0] ?? []);
        $byConcept = [];
        foreach (array_slice($rows, 1) as $r) {
            if (isset($r[0])) {
                $byConcept[XlsxReader::key($r[0])] = $r;
            }
        }
        $find = function (string $prefix) use ($byConcept) {
            foreach ($byConcept as $k => $r) {
                if (str_starts_with($k, $prefix)) {
                    return $r;
                }
            }
            throw new RuntimeException("El ER no trae el renglón \"{$prefix}\": ¿cambió el formato?");
        };
        $rLts = $find('VENTA TOTAL (LTS)'); $rInv = $find('INVENTARIO'); $rGo = $find('GASTO OPERATIVO');
        $rGa = $find('GASTO ADMINISTRATIVO'); $rGfc = $find('GASTOS FIJOS COMUNES'); $rUo = $find('UTILIDAD DE OPERACION');
        $rNeta = $find('UTILIDAD NETA');

        $col = fn (array $r, int $j) => XlsxReader::num($r[$j] ?? null);
        $zones = [];
        $total = null;
        foreach ($head as $j => $name) {
            if ($j === 0 || $name === '') {
                continue;
            }
            $v = [
                'lts' => $col($rLts, $j), 'inv' => $col($rInv, $j), 'gasto_op' => $col($rGo, $j), 'gasto_admin' => $col($rGa, $j),
                'gfc' => $col($rGfc, $j), 'uo' => $col($rUo, $j), 'neta' => $col($rNeta, $j),
            ];
            $v['efic'] = $v['lts'] - $v['inv'] > 0 ? round($v['inv'] / ($v['lts'] - $v['inv']) * 100, 2) : null;
            $name === 'TOTALES' ? $total = $v : $zones[$name] = $v;
        }

        return ['zones' => $zones, 'total' => $total ?? throw new RuntimeException('El ER no trae la columna "Totales".')];
    }

    /** @return array<string, array<string, array{0: float, 1: float, 2: float}>> filial => concepto => [real, año anterior, plan] */
    private function readPptos(string $path): array
    {
        $rows = XlsxReader::rows($path);
        $head = array_map(fn ($v) => XlsxReader::key($v), $rows[0] ?? []);
        $groups = ['lts' => 'VENTA TOTAL', 'desc' => 'DESCUENTOS', 'efic' => '% EFIC', 'gasto' => 'GASTO OPERATIVO', 'cartera' => 'CARTERA', 'uo' => 'UTILIDAD OPERACI'];
        $start = [];
        foreach ($groups as $g => $prefix) {
            $j = array_search(true, array_map(fn ($h) => str_starts_with($h, $prefix), $head), true);
            if ($j === false) {
                throw new RuntimeException("PPTOS INDICADORES no trae \"{$prefix}\": ¿cambió el formato?");
            }
            $start[$g] = $j; // real, año anterior y plan, en ese orden
        }

        $out = [];
        foreach (array_slice($rows, 1) as $r) {
            if (! isset($r[0])) {
                continue;
            }
            foreach ($start as $g => $j) {
                $out[XlsxReader::key($r[0])][$g] = [XlsxReader::num($r[$j] ?? null), XlsxReader::num($r[$j + 1] ?? null), XlsxReader::num($r[$j + 2] ?? null)];
            }
        }

        return $out;
    }

    /**
     * MARGEN CON GASTOS y GASTOS: renglones por medidor bajo el nombre de su filial.
     *
     * @return array<string, array<string, array<string, float>>> filial => medidor => valores
     */
    private function readMeters(string $path, string $type): array
    {
        $rows = XlsxReader::rows($path);
        $head = array_map(fn ($v) => trim((string) $v), $rows[0] ?? []);
        $need = $type === 'margen'
            ? ['Filial_Edo', '%Key_Medidor', 'Vta. Lts.', 'Gasto', 'Margen de Contribucion']
            : ['Filial_Edo', '%Key_Medidor', 'Vta. Lts.', 'Utilidad de Operacion 2', 'Gasto Fijo Comun'];
        $idx = [];
        foreach ($need as $c) {
            $j = array_search($c, $head, true);
            if ($j === false) {
                throw new RuntimeException(basename($path) . " no trae la columna \"{$c}\": ¿cambió el formato?");
            }
            $idx[$c] = $j;
        }

        $out = [];
        $filial = null;
        foreach (array_slice($rows, 1) as $r) {
            $f = XlsxReader::key($r[$idx['Filial_Edo']] ?? '');
            if ($f === 'TOTALES') {
                continue;
            }
            $filial = $f !== '' ? $f : $filial;
            $meter  = self::meterKey($r[$idx['%Key_Medidor']] ?? null);
            if ($filial === null || $meter === '' || $meter === '-') {
                // Renglones sin medidor (ajustes): cuentan para la zona en el ER, no para un supervisor.
                continue;
            }
            $acc = &$out[$filial][$meter];
            $acc ??= ['lts' => 0.0, 'gasto' => 0.0, 'mc' => 0.0, 'uo2' => 0.0, 'gfc' => 0.0];
            $acc['lts'] += XlsxReader::num($r[$idx['Vta. Lts.']] ?? null);
            if ($type === 'margen') {
                $acc['gasto'] += XlsxReader::num($r[$idx['Gasto']] ?? null);
                $acc['mc']    += XlsxReader::num($r[$idx['Margen de Contribucion']] ?? null);
            } else {
                $acc['uo2'] += XlsxReader::num($r[$idx['Utilidad de Operacion 2']] ?? null);
                $acc['gfc'] += XlsxReader::num($r[$idx['Gasto Fijo Comun']] ?? null);
            }
            unset($acc);
        }

        return $out;
    }

    /**
     * Plan de utilidad neta del mes por zona (hoja "UTILIDAD NETA POR ZONA" del plan anual): nombre
     * de zona en la columna B y enero a diciembre en C a N; el renglón "UTILIDAD NETA" es el total.
     *
     * @return array{zones: array<string, float>, total: ?float}
     */
    private function readPlanNeta(string $path, int $month): array
    {
        $zones = [];
        $total = null;
        foreach (XlsxReader::rows($path, 'UTILIDAD NETA POR ZONA') as $r) {
            $name = XlsxReader::key($r[1] ?? '');
            $v    = $r[1 + $month] ?? null;
            if ($name === '' || ! is_numeric($v)) {
                continue;
            }
            $name === 'UTILIDAD NETA' ? $total = (float) $v : $zones[$name] = (float) $v;
        }
        if (! $zones) {
            throw new RuntimeException(basename($path) . ': la hoja "UTILIDAD NETA POR ZONA" no trae zonas para el mes');
        }

        return ['zones' => $zones, 'total' => $total ?? array_sum($zones)];
    }

    /** ATQ: número económico sin ceros ("076" → "76"); estación: nombre normalizado. Igual que el catálogo del cubo. */
    public static function meterKey(mixed $v): string
    {
        if (is_float($v) || is_int($v)) {
            return (string) (int) $v;
        }
        $v = trim((string) $v);

        return ctype_digit($v) ? (ltrim($v, '0') ?: '0') : XlsxReader::key($v);
    }

    // ------------------------------------------------------------------ escritura

    private function put(OrgNode $node, string $kpi, ?float $result, ?float $target): void
    {
        $row = $this->writer->catalogRow($node, $kpi);
        if (! $row || $row->source !== KpiProfileKpi::SOURCE_AUTO) {
            return;
        }
        $defId = $this->definitionIds[$kpi] ??= $this->writer->definitionId($kpi);

        foreach (['resultado' => $result, 'meta' => $target] as $type => $value) {
            if ($value !== null) {
                $this->entries[] = ['type' => $type, 'year' => null, 'month' => null, 'week' => 0, 'node_id' => $node->id, 'definition_id' => $defId, 'value' => round($value, 4), '_node' => $node, '_kpi' => $kpi];
            }
        }
    }

    /** Borra el resultado y la meta automática del mes (value null = borrar, ver KpiValueWriter). */
    private function clear(OrgNode $node, string $kpi): void
    {
        if (! $this->writer->catalogRow($node, $kpi)) {
            return;
        }
        $defId = $this->definitionIds[$kpi] ??= $this->writer->definitionId($kpi);
        foreach (['resultado', 'meta'] as $type) {
            $this->entries[] = ['type' => $type, 'year' => null, 'month' => null, 'week' => 0, 'node_id' => $node->id, 'definition_id' => $defId, 'value' => null, '_node' => $node, '_kpi' => $kpi];
        }
    }

    /** Borra la meta automática del mes (la que haya dejado una carga anterior). */
    private function clearTarget(OrgNode $node, string $kpi): void
    {
        $defId = $this->definitionIds[$kpi] ??= $this->writer->definitionId($kpi);
        $this->entries[] = ['type' => 'meta', 'year' => null, 'month' => null, 'week' => 0, 'node_id' => $node->id, 'definition_id' => $defId, 'value' => null, '_node' => $node, '_kpi' => $kpi];
    }

    private function lever(OrgNode $node, string $key, array $summary): void
    {
        $this->levers[] = [$node, $key, $summary];
    }

    /** Agrega año y mes, y deja fuera las metas que un admin capturó a mano. */
    private function withoutManualTargets(int $year, int $month): array
    {
        $out = [];
        foreach ($this->entries as $e) {
            $e['year'] = $year;
            $e['month'] = $month;
            if ($e['type'] === 'meta' && KpiTarget::where(['org_node_id' => $e['node_id'], 'kpi_definition_id' => $e['definition_id'], 'year' => $year, 'month' => $month])
                ->where('origin', KpiTarget::ORIGIN_MANUAL)->exists()) {
                continue;
            }
            $out[] = $e;
        }

        return $out;
    }

    /** Para la tabla del comando: nodo, KPI, resultado y meta. */
    private function summaryRows(array $entries): array
    {
        $rows = [];
        foreach ($entries as $e) {
            if ($e['value'] === null) {
                continue;
            }
            $r = &$rows["{$e['node_id']}-{$e['_kpi']}"];
            $r ??= ['node' => $e['_node'], 'kpi' => $e['_kpi'], 'resultado' => null, 'meta' => null];
            $r[$e['type']] = $e['value'];
            unset($r);
        }

        return array_values($rows);
    }
}
