<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiDriverTarget;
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
 * Carga al Cascadeo lo que sale del cubo de Qlik "VentasSup" (export de venta por supervisor:
 * un renglón por ticket, con el supervisor ya resuelto por el catálogo FTP):
 *
 *   - litros vendidos y litros de crédito de nuevos clientes, acumulados por corte (CutCalendar).
 *     Para los supervisores, litros totales (o solo contado con cascadeo.litros_supervisor_contado);
 *   - la meta de litros de zona, región y dirección: el plan mensual del cubo (Monto_Plan);
 *   - palancas: venta cero por chofer (supervisores ATQ) y clientes nuevos del mes.
 *
 * Cada nodo del árbol se cruza con el cubo por su cascadeo_org_nodes.external_key:
 *
 *   dirección   "06"          %Key_Empresa (el cubo trae otras empresas del grupo)
 *   región      "06-CENTRO"   empresa + Region
 *   zona        "06-01"       empresa + %Key_Filial (2 dígitos)
 *   supervisor  "100123"      Num_Sup_FTP: supervisor del chofer o, si el chofer no está en
 *                             FTP, el del medidor. Es número de empleado (único en el grupo).
 *
 * La zona suma todo lo de su territorio, también lo que no tiene supervisor (p. ej. ventas con
 * "VENDEDOR ESTANDAR"), así que la suma de los supervisores puede ser menor que la zona. La
 * región y la dirección suman solo sus zonas medidas (OrgNode::measuredZoneKeys): en el piloto,
 * San Nicolás.
 *
 * Datos de meses anteriores que se necesitan (choferes del mes anterior, clientes de los últimos
 * 6 meses) se leen de sus cubos solo la primera vez y quedan guardados.
 */
class SalesCubeLoader
{
    public const KPI_LITROS  = 'litros_vendidos';
    public const KPI_NUEVOS  = 'litros_nuevos_clientes';

    /** Renglones que se guardan en el listado de clientes nuevos de cada nodo (los de más litros). */
    private const NEW_CUSTOMERS_DETAIL = 100;

    private const COLUMNS = [
        '%Key_FechaID', '%Key_Empresa', '%Key_Filial', 'Region', 'Venta Litros', 'Num_Sup_FTP',
        'TipoPuntoVta_Sistema', 'Num_Emp_FTP', 'Nom_Vend_FTP', '%Key_Cliente', 'Cliente', 'Tipo Condicion de Pago', 'Monto_Plan',
    ];

    public function __construct(
        private KpiValueWriter $writer,
        private DriverZeroSales $zeroSales,
        private CustomerHistory $customers,
    ) {}

    /**
     * Archivo del cubo para el mes: "VentasSup_202608_Jungo.txt" o uno de varios meses que lo
     * incluya ("VentasSup_202601_202607_Jungo.txt"). Prefiere el de un solo mes, que es más chico.
     */
    public static function findFile(string $directory, int $year, int $month): ?string
    {
        $ym     = $year * 100 + $month;
        $ranges = [];

        foreach (glob(rtrim($directory, '/\\') . '/VentasSup_*') ?: [] as $path) {
            if (! $range = CustomerHistory::fileRange($path)) {
                continue;
            }
            [$from, $to] = $range;

            if ($ym >= $from && $ym <= $to) {
                $ranges[$to - $from][] = $path;
            }
        }

        ksort($ranges);

        return $ranges ? reset($ranges)[0] : null;
    }

    /**
     * Lee el cubo y suma los litros por día para cada clave de nodo.
     *
     * @param array<string, array<string, true>|null>|null $known clientes con compra en los meses
     *        anteriores, por empresa; null (o null en una empresa) = no se calculan nuevos clientes
     * @param array<int, string>|null $pilotZones zonas que suman a región y dirección; null = todas
     * @return array{daily: array, daily_new: array, new_customers: array, customers: array, drivers: array, last_day: int, rows_read: int, rows_in_month: int}
     *         daily[kind][external_key][día] = litros
     */
    public function aggregate(string $path, int $year, int $month, ?array $known = null, ?array $empresas = null, array $acquired = [], ?array $pilotZones = null): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el archivo: {$path}");
        }

        $handle = fopen($path, 'r');
        $header = preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($handle));
        $index  = array_flip(array_map('trim', str_getcsv(trim($header), ',', '"', '')));

        if ($missing = array_diff(self::COLUMNS, array_keys($index))) {
            fclose($handle);
            throw new RuntimeException('El archivo no parece un cubo VentasSup; faltan columnas: ' . implode(', ', $missing));
        }

        [$cFecha, $cEmpresa, $cFilial, $cRegion, $cLitros, $cSup, $cTipo, $cChofer, $cNombre, $cCliente, $cClienteNombre, $cPago, $cPlan]
            = array_map(fn ($c) => $index[$c], self::COLUMNS);

        $prefix       = sprintf('%04d%02d', $year, $month);
        $empty        = [OrgNode::KIND_DIRECCION => [], OrgNode::KIND_REGION => [], OrgNode::KIND_ZONA => [], OrgNode::KIND_SUPERVISOR => []];
        $daily        = $empty;
        $dailyNew     = $empty;
        $newCustomers = $empty;
        $mix          = $empty;
        $contado      = [];   // supervisor => día => litros de contado
        $plan         = [];   // kind => external_key => Monto_Plan del mes (litros)
        $driverCash   = [];   // empleado (Num_Emp_FTP) => litros de contado del mes
        $meterCash    = [];   // zona => medidor (%Key_Medidor) => litros de contado del mes (metas de EC por estación)
        $cMedidor     = $index['%Key_Medidor'] ?? null; // opcional
        // Opcionales, para el catálogo de zonas y de medidores (reportes de Finanzas, ver FinanzasLoader)
        $cFilialName  = $index['Filial'] ?? null;
        $cNumEco      = $index['%Key_Num_Economico'] ?? null;
        $cTanque      = $index['NombreTanque'] ?? null;
        $zones        = [];   // zona => [nombre, región => litros]
        $meters       = [];   // zona => medidor => supervisor ('' = sin supervisor) => litros
        $customers    = [];
        $drivers      = [];
        $read         = 0;
        $inMonth      = 0;
        $lastDay      = 0;

        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $read++;
            $fecha = trim($row[$cFecha] ?? '');

            if (! str_starts_with($fecha, $prefix) || strlen($fecha) !== 8) {
                continue;
            }

            // Solo las empresas del árbol: el cubo trae otras del grupo (B1, B3) y claves como el
            // medidor se repiten entre empresas.
            if ($empresas !== null && ! in_array(trim($row[$cEmpresa] ?? ''), $empresas, true)) {
                continue;
            }

            // Renglones de plan: el plan mensual de litros de cada filial, con su región. Es la meta
            // de la zona; sumado, la de la región y la de la empresa (dirección).
            $montoPlan = (float) ($row[$cPlan] ?? 0);
            if ($montoPlan != 0.0) {
                $planEmpresa = trim($row[$cEmpresa] ?? '');
                $planFilial  = trim($row[$cFilial] ?? '');
                $planRegion  = mb_strtoupper(trim($row[$cRegion] ?? ''));
                $planZone    = $planFilial !== '' ? $planEmpresa . '-' . str_pad(ltrim($planFilial, '0') ?: '0', 2, '0', STR_PAD_LEFT) : null;
                $planKeys    = $planZone !== null ? [[OrgNode::KIND_ZONA, $planZone]] : [];
                if (self::rollsUp($planZone, $pilotZones)) {
                    $planKeys[] = [OrgNode::KIND_DIRECCION, $planEmpresa];
                    if ($planRegion !== '') {
                        $planKeys[] = [OrgNode::KIND_REGION, "{$planEmpresa}-{$planRegion}"];
                    }
                }
                foreach ($planKeys as [$kind, $key]) {
                    $plan[$kind][$key] = ($plan[$kind][$key] ?? 0) + $montoPlan;
                }
            }

            $litros = (float) ($row[$cLitros] ?? 0);
            if ($litros == 0.0) {
                continue; // renglones de plan y tickets en cero
            }

            $inMonth++;
            $day     = (int) substr($fecha, 6, 2);
            $lastDay = max($lastDay, $day);
            $empresa = trim($row[$cEmpresa] ?? '');
            $filial  = trim($row[$cFilial] ?? '');
            $region  = mb_strtoupper(trim($row[$cRegion] ?? ''));
            $sup     = self::normalizeKey($row[$cSup] ?? '');
            $zoneKey = $filial !== '' ? $empresa . '-' . str_pad(ltrim($filial, '0') ?: '0', 2, '0', STR_PAD_LEFT) : null;

            // Claves de nodo a las que suma esta venta
            $targets = $zoneKey !== null ? [[OrgNode::KIND_ZONA, $zoneKey]] : [];
            if (self::rollsUp($zoneKey, $pilotZones)) {
                $targets[] = [OrgNode::KIND_DIRECCION, $empresa];
                if ($region !== '') {
                    $targets[] = [OrgNode::KIND_REGION, "{$empresa}-{$region}"];
                }
            }
            if ($sup !== '') {
                $targets[] = [OrgNode::KIND_SUPERVISOR, $sup];
            }

            // Condición de pago: "Contado" o, cualquier otro valor no vacío, crédito (el acento de
            // "Crédito" viene corrupto en el export, por eso se detecta por exclusión).
            $pago = trim($row[$cPago] ?? '');
            $pago = $pago === '' ? null : (strcasecmp($pago, 'Contado') === 0 ? 'contado' : 'credito');

            foreach ($targets as [$kind, $key]) {
                $daily[$kind][$key][$day] = ($daily[$kind][$key][$day] ?? 0) + $litros;
                if ($pago !== null) {
                    $mix[$kind][$key][$pago] = ($mix[$kind][$key][$pago] ?? 0) + $litros;
                }
            }
            if ($sup !== '' && $pago === 'contado') {
                $contado[$sup][$day] = ($contado[$sup][$day] ?? 0) + $litros;
            }

            // Catálogo: nombre y región de la zona; supervisor de cada ATQ (número económico) o estación (nombre).
            if ($zoneKey !== null) {
                if ($cFilialName !== null && ! isset($zones[$zoneKey]['name']) && ($fname = XlsxReader::key($row[$cFilialName] ?? '')) !== '') {
                    $zones[$zoneKey]['name'] = $fname;
                }
                if ($region !== '') {
                    $zones[$zoneKey]['regions'][$region] = ($zones[$zoneKey]['regions'][$region] ?? 0) + $litros;
                }
                $eco   = $cNumEco !== null ? ltrim(trim($row[$cNumEco] ?? ''), '0') : '';
                $meter = $eco !== '' ? $eco : ($cTanque !== null ? XlsxReader::key($row[$cTanque] ?? '') : '');
                if ($meter !== '' && $litros > 0) {
                    $meters[$zoneKey][$meter][$sup] = ($meters[$zoneKey][$meter][$sup] ?? 0) + $litros;
                }
            }

            // Contado por chofer / despachador (ATQ y EC), para su cumplimiento de meta de contado.
            $empleado = self::normalizeKey($row[$cChofer] ?? '');
            if ($empleado !== '' && $pago === 'contado') {
                $driverCash[$empleado] = ($driverCash[$empleado] ?? 0) + $litros;
            }
            if ($cMedidor !== null && $pago === 'contado' && ($medidor = trim($row[$cMedidor] ?? '')) !== '') {
                // Por zona: el mismo medidor se repite entre filiales.
                $meterCash[$zoneKey ?? ''][$medidor] = ($meterCash[$zoneKey ?? ''][$medidor] ?? 0) + $litros;
            }

            // Nuevos clientes (CustomerHistory): sin compras en los meses anteriores. El historial
            // cuenta cualquier compra (contado o crédito); el KPI suma solo sus litros a crédito.
            $cliente = mb_strtoupper(trim($row[$cCliente] ?? ''));
            if ($cliente !== '' && $litros > 0) {
                $customers[$empresa][$cliente] = true;

                // Nuevo: sin compras en los meses anteriores, o ya entró como nuevo este año (sigue contando)
                if ($pago === 'credito' && isset($known[$empresa]) && (! isset($known[$empresa][$cliente]) || isset($acquired[$empresa][$cliente]))) {
                    foreach ($targets as [$kind, $key]) {
                        $dailyNew[$kind][$key][$day] = ($dailyNew[$kind][$key][$day] ?? 0) + $litros;
                        $c = &$newCustomers[$kind][$key][$cliente];
                        $c ??= ['cliente' => $cliente, 'nombre' => trim($row[$cClienteNombre] ?? '') ?: null, 'litros' => 0.0];
                        $c['litros'] += $litros;
                        unset($c);
                    }
                }
            }

            // Venta ATQ por chofer identificado en FTP, para venta cero por chofer (DriverZeroSales).
            $chofer = self::normalizeKey($row[$cChofer] ?? '');
            if ($zoneKey !== null && $chofer !== '' && $litros > 0 && strcasecmp(trim($row[$cTipo] ?? ''), 'AtqGas') === 0) {
                $d = &$drivers[$zoneKey][$chofer];
                $d ??= ['name' => trim($row[$cNombre] ?? '') ?: null, 'sup' => null, 'days' => [], 'liters' => 0.0, 'last' => 0];
                $d['days'][$day] = true;
                $d['liters']    += $litros;
                if ($day >= $d['last'] && $sup !== '') {
                    $d['sup']  = $sup;
                    $d['last'] = $day;
                }
                unset($d);
            }
        }

        fclose($handle);

        return [
            'daily'         => $daily,
            'daily_new'     => $dailyNew,
            'new_customers' => $newCustomers,
            'mix'           => $mix,
            'contado'       => $contado,
            'plan'          => $plan,
            'driver_cash'   => $driverCash,
            'meter_cash'    => $meterCash,
            'zones'         => $zones,
            'meters'        => $meters,
            'customers'     => $customers,
            'drivers'       => $drivers,
            'last_day'      => $lastDay,
            'rows_read'     => $read,
            'rows_in_month' => $inMonth,
        ];
    }

    /**
     * Calcula y guarda (salvo dry-run) los KPIs y palancas del cubo para cada nodo con external_key.
     *
     * @param callable|null $fileFor fn (int $year, int $month): ?string — cubo de otro mes, para
     *        completar el historial de choferes y clientes la primera vez que hace falta
     * @return array{run: KpiImportRun, nodes: array<int, array>, missing: array<int, string>, cuts: array<int, int>, levers: array<int, array>, previous: ?string, history: array}
     */
    public function load(string $path, int $year, int $month, ?User $user = null, bool $dryRun = false, ?callable $fileFor = null): array
    {
        $candidates = OrgNode::with('parent')
            ->measured()
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->whereNotNull('external_key')
            ->orderBy('id')
            ->get();

        [$known, $history, $acquired] = $this->customerHistory($candidates, $year, $month, $fileFor);

        $data = $this->aggregate($path, $year, $month, $known, self::treeEmpresas($candidates), $acquired, OrgNode::measuredZoneKeys());
        $cuts = CutCalendar::cutsWithData($year, $month, $data['last_day']);

        $definitionIds = [];
        foreach ([self::KPI_LITROS, self::KPI_NUEVOS] as $kpi) {
            $definitionIds[$kpi] = $this->writer->definitionId($kpi)
                ?? throw new RuntimeException("Falta el KPI \"{$kpi}\" en el catálogo: corre CascadeoSeeder.");
        }

        $entries = [];
        $nodes   = [];
        $missing = [];

        foreach ($candidates as $node) {
            $days = $data['daily'][$node->kind][$node->external_key] ?? null;

            if ($days === null) {
                if ($this->isAuto($node, self::KPI_LITROS)) {
                    $missing[] = "{$node->name} ({$node->kind} {$node->external_key})";
                }
                continue;
            }

            $row = ['node' => $node];

            // Supervisor: litros totales, contra meta de contado + crédito; solo contado si así está
            // configurado (cascadeo.litros_supervisor_contado).
            $litrosByDay = $node->kind === OrgNode::KIND_SUPERVISOR && config('cascadeo.litros_supervisor_contado')
                ? ($data['contado'][$node->external_key] ?? [])
                : $days;

            // Zona, región y dirección: el plan del cubo es su meta de litros, salvo que un admin
            // haya capturado otra.
            $plan = $data['plan'][$node->kind][$node->external_key] ?? null;
            if ($node->kind !== OrgNode::KIND_SUPERVISOR && $plan > 0 && $this->isAuto($node, self::KPI_LITROS)
                && ! KpiTarget::where(['org_node_id' => $node->id, 'kpi_definition_id' => $definitionIds[self::KPI_LITROS], 'year' => $year, 'month' => $month])
                    ->where('origin', KpiTarget::ORIGIN_MANUAL)->exists()) {
                $entries[]   = [
                    'type' => 'meta', 'year' => $year, 'month' => $month, 'week' => 0,
                    'node_id' => $node->id, 'definition_id' => $definitionIds[self::KPI_LITROS], 'value' => round($plan, 2),
                ];
                $row['plan'] = round($plan, 0);
            }

            foreach ([self::KPI_LITROS => $litrosByDay, self::KPI_NUEVOS => $data['daily_new'][$node->kind][$node->external_key] ?? []] as $kpi => $byDay) {
                // Nuevos clientes solo si el historial de su empresa está completo.
                if (! $this->isAuto($node, $kpi) || ($kpi === self::KPI_NUEVOS && ! isset($known[self::empresaOf($node)]))) {
                    continue;
                }

                foreach ($cuts as $week => $untilDay) {
                    $value     = round(array_sum(array_filter($byDay, fn ($d) => $d <= $untilDay, ARRAY_FILTER_USE_KEY)), 2);
                    $row[$kpi][$week] = $value;
                    $entries[] = [
                        'type' => 'resultado', 'year' => $year, 'month' => $month, 'week' => $week,
                        'node_id' => $node->id, 'definition_id' => $definitionIds[$kpi], 'value' => $value,
                    ];
                }
            }

            $nodes[] = $row;
        }

        $run = KpiImportRun::create([
            'file_name'    => basename($path),
            'origin'       => KpiTarget::ORIGIN_CUBO,
            'user_id'      => $user?->id,
            'dry_run'      => $dryRun,
            'status'       => 'ok',
            'rows_read'    => $data['rows_read'],
            'rows_skipped' => $data['rows_read'] - $data['rows_in_month'],
            'errors'       => $missing ? array_map(fn ($m) => "Sin ventas en el cubo: {$m}", $missing) : null,
        ]);

        [$zeroLevers, $previousSource, $previousDrivers] = $this->zeroSalesLevers($candidates, $data, $year, $month, $fileFor);
        $otherLevers = array_merge(
            $this->newCustomerLevers($candidates, $data, $known),
            $this->dailySalesLevers($candidates, $data),
            $this->mixLevers($candidates, $data),
            $this->cashTargetLevers($candidates, $data, $year, $month, $cuts),
        );

        if (! $dryRun) {
            if ($entries) {
                $this->writer->save($entries, KpiTarget::ORIGIN_CUBO, $user, $run);
            }

            DB::transaction(function () use ($data, $known, $previousDrivers, $zeroLevers, $otherLevers, $history, $year, $month, $run) {
                $this->zeroSales->storeMonth($year, $month, $data['drivers']);

                if ($previousDrivers !== null) {
                    [$py, $pm] = self::previousMonth($year, $month);
                    $this->zeroSales->storeMonth($py, $pm, $previousDrivers);
                }

                foreach ($history['to_store'] as [$empresa, $y, $m, $set]) {
                    $this->customers->storeMonth($empresa, $y, $m, $set);
                }
                $this->storeCatalogs($data, $year, $month);

                foreach (array_intersect_key($data['customers'], $known) as $empresa => $set) {
                    $this->customers->storeMonth((string) $empresa, $year, $month, $set);
                }

                foreach (array_merge($zeroLevers, $otherLevers) as $lever) {
                    KpiLeverValue::updateOrCreate(
                        ['org_node_id' => $lever['node']->id, 'lever_key' => $lever['key'], 'year' => $year, 'month' => $month],
                        [
                            'as_of_day'     => $data['last_day'],
                            'summary'       => $lever['summary'],
                            'detail'        => $lever['rows'],
                            'origin'        => KpiTarget::ORIGIN_CUBO,
                            'import_run_id' => $run->id,
                        ]
                    );
                }
            });
        }

        return [
            'run'      => $run->refresh(),
            'nodes'    => $nodes,
            'missing'  => $missing,
            'cuts'     => $cuts,
            'levers'   => $zeroLevers,
            'other'    => $otherLevers,
            'previous' => $previousSource,
            'history'  => $history,
        ];
    }

    /**
     * Clientes con compra en los 6 meses anteriores, por empresa. Los meses que falten se leen
     * de sus cubos (cada archivo una sola vez); si aun así falta alguno, esa empresa queda en
     * null y no se calculan sus nuevos clientes.
     *
     * @return array{0: array<string, array<string, true>|null>, 1: array{incomplete: array<string, array<int, string>>, files: array<int, string>, to_store: array}}
     */
    private function customerHistory(Collection $candidates, int $year, int $month, ?callable $fileFor): array
    {
        $empresas = $candidates
            ->filter(fn (OrgNode $n) => $n->kind !== OrgNode::KIND_SUPERVISOR && $this->isAuto($n, self::KPI_NUEVOS))
            ->map(fn (OrgNode $n) => self::empresaOf($n))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $missing = [];
        foreach ($empresas as $empresa) {
            foreach ($this->customers->missingMonths($empresa, $year, $month) as [$y, $m]) {
                $missing[$empresa]["{$y}-{$m}"] = [$y, $m];
            }
        }

        // Leer cada archivo que cubra algún mes faltante, una sola vez.
        $files = [];
        foreach ($missing as $months) {
            foreach ($months as [$y, $m]) {
                if ($fileFor && ($file = $fileFor($y, $m))) {
                    $files[$file] = true;
                }
            }
        }

        $read = [];
        foreach (array_keys($files) as $file) {
            foreach ($this->customers->readFile($file, $empresas) as $ym => $byEmpresa) {
                foreach ($byEmpresa as $empresa => $set) {
                    $read[$ym][$empresa] = ($read[$ym][$empresa] ?? []) + $set;
                }
            }

            // Un mes que el archivo cubre pero sin ventas de la empresa también está leído (sin clientes).
            [$from, $to] = CustomerHistory::fileRange($file) ?? [0, -1];
            foreach ($missing as $empresa => $months) {
                foreach ($months as $ym => [$y, $m]) {
                    if ($y * 100 + $m >= $from && $y * 100 + $m <= $to) {
                        $read[$ym][$empresa] ??= [];
                    }
                }
            }
        }

        $known      = [];
        $acquired   = [];
        $incomplete = [];
        $toStore    = [];

        foreach ($empresas as $empresa) {
            $stillMissing = [];
            foreach ($missing[$empresa] ?? [] as $ym => [$y, $m]) {
                if (isset($read[$ym][$empresa])) {
                    $toStore[] = [$empresa, $y, $m, $read[$ym][$empresa]];
                } else {
                    $stillMissing[] = sprintf('%04d-%02d', $y, $m);
                }
            }

            if ($stillMissing) {
                $known[$empresa]      = null;
                $incomplete[$empresa] = $stillMissing;
                continue;
            }

            $set = $this->customers->knownCustomers($empresa, $year, $month);
            foreach ($toStore as [$e, , , $monthSet]) {
                if ($e === $empresa) {
                    $set += $monthSet;
                }
            }
            $known[$empresa] = $set;

            // Clientes que ya entraron como nuevos este año (cascadeo.nuevos_todo_el_anio)
            if (config('cascadeo.nuevos_todo_el_anio', true)) {
                $extra = [];
                foreach ($toStore as [$e, $y, $m, $monthSet]) {
                    if ($e === $empresa) {
                        $extra["{$y}-{$m}"] = $monthSet;
                    }
                }
                $acquired[$empresa] = $this->customers->acquiredThisYear($empresa, $year, $month, $extra);
            }
        }

        return [$known, ['incomplete' => $incomplete, 'files' => array_map('basename', array_keys($files)), 'to_store' => $toStore], $acquired];
    }

    /** Palanca "clientes nuevos del mes" de cada nodo con el KPI de nuevos clientes. */
    private function newCustomerLevers(Collection $candidates, array $data, array $known): array
    {
        $levers = [];

        foreach ($candidates as $node) {
            if (! $this->isAuto($node, self::KPI_NUEVOS) || ! isset($known[self::empresaOf($node)])
                || ! isset($data['daily'][$node->kind][$node->external_key])) {
                continue;
            }

            $rows = array_values($data['new_customers'][$node->kind][$node->external_key] ?? []);
            usort($rows, fn ($a, $b) => $b['litros'] <=> $a['litros']);
            $rows = array_map(fn ($r) => ['litros' => round($r['litros'], 0)] + $r, $rows);

            $levers[] = [
                'node'    => $node,
                'key'     => Levers::CLIENTES_NUEVOS,
                'summary' => Levers::summarize(Levers::CLIENTES_NUEVOS, $rows),
                'rows'    => array_slice($rows, 0, self::NEW_CUSTOMERS_DETAIL),
            ];
        }

        return $levers;
    }

    /** Venta diaria por chofer ATQ (litros ÷ días con venta) de cada supervisor ATQ. */
    private function dailySalesLevers(Collection $candidates, array $data): array
    {
        $levers = [];

        foreach ($candidates as $node) {
            $zoneKey = $node->parent?->external_key;
            if ($node->kind !== OrgNode::KIND_SUPERVISOR || $node->segment !== 'atq' || ! isset($data['drivers'][$zoneKey])) {
                continue;
            }

            $rows = [];
            foreach ($data['drivers'][$zoneKey] as $driverKey => $d) {
                if ($d['sup'] !== $node->external_key) {
                    continue;
                }
                $days   = count($d['days']);
                $rows[] = [
                    'chofer' => (string) $driverKey,
                    'nombre' => $d['name'] ?? (string) $driverKey,
                    'dias'   => $days,
                    'litros' => round($d['liters'], 0),
                    'diaria' => round($d['liters'] / max($days, 1), 0),
                ];
            }
            usort($rows, fn ($a, $b) => $a['diaria'] <=> $b['diaria']);

            $totalDays = array_sum(array_column($rows, 'dias'));
            $levers[]  = [
                'node'    => $node,
                'key'     => Levers::VENTA_DIARIA,
                'rows'    => $rows,
                'summary' => Levers::summarize(Levers::VENTA_DIARIA, $rows, [
                    'diaria' => $totalDays > 0 ? round(array_sum(array_column($rows, 'litros')) / $totalDays, 0) : 0,
                ]),
            ];
        }

        return $levers;
    }

    /**
     * Cumplimiento de la meta de contado de cada chofer / despachador del supervisor (metas de
     * cascadeo_driver_targets, cargadas con cascadeo:metas-contado --choferes). Incluye a los que no
     * vendieron. La meta se prorratea al último corte, igual que el KPI.
     */
    private function cashTargetLevers(Collection $candidates, array $data, int $year, int $month, array $cuts): array
    {
        if (! $cuts) {
            return [];
        }

        // Metas en 0 (estaciones EC sin meta) no se califican.
        $targets = KpiDriverTarget::where('year', $year)->where('month', $month)->where('target', '>', 0)->get()->groupBy('org_node_id');
        $factor  = CutCalendar::prorationFactor($year, $month, array_key_last($cuts));
        $levers  = [];

        foreach ($candidates as $node) {
            if ($node->kind !== OrgNode::KIND_SUPERVISOR || ! isset($targets[$node->id])) {
                continue;
            }

            $zoneKey = $node->parent?->external_key ?? '';
            $rows = $targets[$node->id]->map(function (KpiDriverTarget $t) use ($data, $factor, $zoneKey) {
                $atCut   = round($t->target * $factor, 0);
                // La base de metas trae choferes (número de empleado) y algunas estaciones EC (medidor de su zona).
                $contado = round($data['driver_cash'][$t->driver_key] ?? $data['meter_cash'][$zoneKey][$t->driver_key] ?? 0, 0);

                return [
                    'chofer'     => $t->driver_key,
                    'nombre'     => $t->driver_name ?? $t->driver_key,
                    'meta'       => round($t->target, 0),
                    'meta_corte' => $atCut,
                    'contado'    => $contado,
                    'pct'        => $atCut > 0 ? round($contado / $atCut * 100, 1) : null,
                ];
            })->sortBy(fn ($r) => $r['pct'] ?? INF)->values()->all();

            $atCutTotal = array_sum(array_column($rows, 'meta_corte'));
            $levers[]   = [
                'node'    => $node,
                'key'     => Levers::META_CONTADO_CHOFERES,
                'rows'    => $rows,
                'summary' => Levers::summarize(Levers::META_CONTADO_CHOFERES, $rows, [
                    'en_meta' => count(array_filter($rows, fn ($r) => ($r['pct'] ?? 0) >= 100)),
                    'pct'     => $atCutTotal > 0 ? round(array_sum(array_column($rows, 'contado')) / $atCutTotal * 100, 1) : null,
                ]),
            ];
        }

        return $levers;
    }

    /** Mix crédito vs contado de cada nodo con "Margen de contribución" en su catálogo. */
    private function mixLevers(Collection $candidates, array $data): array
    {
        $levers = [];

        foreach ($candidates as $node) {
            $mix = $data['mix'][$node->kind][$node->external_key] ?? null;
            if ($mix === null || ! $this->writer->catalogRow($node, Levers::DEFINITIONS[Levers::MIX_CREDITO]['kpi'])) {
                continue;
            }

            $credito  = round($mix['credito'] ?? 0, 0);
            $contado  = round($mix['contado'] ?? 0, 0);
            $levers[] = [
                'node'    => $node,
                'key'     => Levers::MIX_CREDITO,
                'rows'    => [],
                'summary' => [
                    'pct_credito' => $credito + $contado > 0 ? round($credito / ($credito + $contado) * 100, 1) : 0,
                    'credito'     => $credito,
                    'contado'     => $contado,
                ],
            ];
        }

        return $levers;
    }

    /**
     * Venta cero por chofer de cada supervisor ATQ cuya zona tenga external_key.
     *
     * @return array{0: array<int, array>, 1: ?string, 2: ?array} [palancas, de dónde salió el mes anterior, choferes del mes anterior leídos del archivo]
     */
    private function zeroSalesLevers(Collection $candidates, array $data, int $year, int $month, ?callable $fileFor): array
    {
        $supervisors = $candidates->filter(fn (OrgNode $n) => $n->kind === OrgNode::KIND_SUPERVISOR && $n->segment === 'atq'
            && $n->parent?->external_key !== null && isset($data['drivers'][$n->parent->external_key]));

        if ($supervisors->isEmpty()) {
            return [[], null, null];
        }

        [$py, $pm]       = self::previousMonth($year, $month);
        $previous        = DriverZeroSales::storedMonth($py, $pm);
        $previousSource  = $previous !== null ? 'guardado' : null;
        $previousDrivers = null;

        if ($previous === null && $fileFor && ($previousPath = $fileFor($py, $pm))) {
            $previousDrivers = $this->aggregate($previousPath, $py, $pm, null, self::treeEmpresas($candidates))['drivers'];
            $previous        = DriverZeroSales::summarizeMonth($previousDrivers);
            $previousSource  = basename($previousPath);
        }

        $byZone = [];
        $levers = [];

        foreach ($supervisors as $node) {
            $zoneKey = $node->parent->external_key;
            $byZone[$zoneKey] ??= $this->zeroSales->compute($data['drivers'][$zoneKey], $previous[$zoneKey] ?? [], $year, $month, $data['last_day']);

            $group    = $byZone[$zoneKey][$node->external_key] ?? ['rows' => [], 'inactive' => []];
            $levers[] = [
                'node'    => $node,
                'key'     => Levers::VENTA_CERO_CHOFERES,
                'rows'    => $group['rows'],
                'summary' => Levers::summarize(Levers::VENTA_CERO_CHOFERES, $group['rows'], ['sin_actividad' => $group['inactive']]),
            ];
        }

        return [$levers, $previousSource, $previousDrivers];
    }

    /**
     * Guarda el catálogo de zonas (nombre y región) y, del mes, el supervisor principal de cada
     * ATQ o estación: el que más litros le vendió ('' = la mayor parte no tiene supervisor).
     */
    private function storeCatalogs(array $data, int $year, int $month): void
    {
        foreach ($data['zones'] as $zoneKey => $z) {
            if (empty($z['name'])) {
                continue;
            }
            $regions = $z['regions'] ?? [];
            arsort($regions);
            DB::table('cascadeo_zones')->updateOrInsert(
                ['zone_key' => $zoneKey],
                ['empresa' => strtok($zoneKey, '-'), 'name' => $z['name'], 'region' => array_key_first($regions), 'updated_at' => now(), 'created_at' => now()]
            );
        }

        DB::table('cascadeo_meter_months')->where('year', $year)->where('month', $month)->delete();
        foreach ($data['meters'] as $zoneKey => $meters) {
            $rows = [];
            foreach ($meters as $meter => $bySup) {
                arsort($bySup);
                $rows[] = [
                    'zone_key' => $zoneKey, 'year' => $year, 'month' => $month, 'meter_key' => (string) $meter,
                    'supervisor_key' => (string) array_key_first($bySup) ?: null, 'liters' => round(array_sum($bySup), 2),
                ];
            }
            foreach (array_chunk($rows, 300) as $chunk) {
                DB::table('cascadeo_meter_months')->insert($chunk);
            }
        }
    }

    /**
     * Empresas (%Key_Empresa) de los nodos del árbol con external_key: las únicas que se leen del
     * cubo. null = no hay nodos con clave (se lee todo).
     *
     * @return array<int, string>|null
     */
    private static function treeEmpresas(Collection $candidates): ?array
    {
        $empresas = $candidates
            ->map(fn (OrgNode $n) => self::empresaOf($n))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $empresas ?: null;
    }

    private function isAuto(OrgNode $node, string $kpi): bool
    {
        return $this->writer->catalogRow($node, $kpi)?->source === KpiProfileKpi::SOURCE_AUTO;
    }

    /**
     * Empresa (%Key_Empresa) de un nodo: la de su external_key ("06", "06-01", "06-CENTRO") o,
     * para un supervisor, la de su zona.
     */
    private static function empresaOf(OrgNode $node): ?string
    {
        if ($node->kind === OrgNode::KIND_SUPERVISOR) {
            return $node->parent?->external_key ? strtok($node->parent->external_key, '-') : null;
        }

        return strtok((string) $node->external_key, '-') ?: null;
    }

    /** @return array{0: int, 1: int} */
    public static function previousMonth(int $year, int $month): array
    {
        return $month === 1 ? [$year - 1, 12] : [$year, $month - 1];
    }

    /** ¿Lo de esta zona suma a su región y a la dirección? null en $pilotZones = todas las zonas. */
    private static function rollsUp(?string $zoneKey, ?array $pilotZones): bool
    {
        return $pilotZones === null || ($zoneKey !== null && in_array($zoneKey, $pilotZones, true));
    }

    /** "100123", "100123.0" y " 100123 " son la misma clave. */
    public static function normalizeKey(string $raw): string
    {
        $raw = trim($raw);

        return preg_match('/^(\d+)\.0+$/', $raw, $m) ? $m[1] : $raw;
    }
}
