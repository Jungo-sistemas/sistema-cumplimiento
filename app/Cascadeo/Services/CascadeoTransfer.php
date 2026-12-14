<?php

namespace App\Cascadeo\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Lleva los datos del Cascadeo de una base a otra (local → producción) en un JSON, sin depender de
 * los ids de la base de origen:
 *
 * - Nodos por external_key (y su padre igual); KPIs por key; corridas de carga por su id de origen,
 *   que se renumera al insertar. La empresa es la de destino (--empresa).
 * - Usuarios: no viajan. captured_by, user_id, closed_by y reopened_by quedan a nombre de quien
 *   importa. cascadeo_user_nodes, permisos de captura y capturas por validar no se llevan: dependen
 *   de usuarios de la base de origen y se arman en destino (cascadeo:usuarios, cascadeo:ligar,
 *   cascadeo:permisos). Un nodo que toma su nombre del usuario ligado (dirección) lleva ese nombre
 *   en "responsible", para que no salga como Vacante.
 * - Manifiesto: renglones y sumas por tabla y por KPI. El import compara contra él dentro de la
 *   transacción; si algo no cuadra, no deja nada.
 *
 * Dos modos de import: completo (destino sin datos del Cascadeo) y por meses (--meses), que
 * reemplaza solo esos meses y actualiza el organigrama, para sincronizar mientras las cargas no
 * corran en destino.
 */
class CascadeoTransfer
{
    public const FORMAT = 'cascadeo-export-v1';

    /** Tablas con org_node_id, en orden de inserción; columna numérica que se suma en el manifiesto. */
    private const NODE_TABLES = [
        'cascadeo_targets'            => 'target',
        'cascadeo_results'            => 'value',
        'cascadeo_lever_values'       => null,
        'cascadeo_driver_targets'     => 'target',
        'cascadeo_supervisor_targets' => 'contado',
    ];

    /** Tablas por zona o empresa del cubo (sin org_node_id). zones no es mensual. */
    private const ZONE_TABLES = [
        'cascadeo_zones'           => null,
        'cascadeo_sales_plans'     => 'total',
        'cascadeo_driver_months'   => 'liters',
        'cascadeo_meter_months'    => 'liters',
        'cascadeo_customer_months' => null,
    ];

    /** Dependen de usuarios de la base de origen: no se llevan. */
    private const SKIPPED = ['cascadeo_user_nodes', 'cascadeo_capture_permissions', 'cascadeo_result_submissions'];

    private const USER_COLUMNS = ['captured_by', 'user_id', 'closed_by', 'reopened_by'];

    /** Columnas json: en el archivo van como objetos (legibles), no como texto escapado. */
    private const JSON_COLUMNS = ['summary', 'detail', 'errors'];

    private static function readable(array $row): array
    {
        foreach (self::JSON_COLUMNS as $column) {
            if (isset($row[$column]) && is_string($row[$column])) {
                $decoded = json_decode($row[$column], true);
                $row[$column] = json_last_error() === JSON_ERROR_NONE ? $decoded : $row[$column];
            }
        }

        return $row;
    }

    private static function storable(array $row): array
    {
        foreach (self::JSON_COLUMNS as $column) {
            if (isset($row[$column]) && is_array($row[$column])) {
                $row[$column] = json_encode($row[$column], JSON_UNESCAPED_UNICODE);
            }
        }

        return $row;
    }

    /**
     * @param array<int, string> $exclude "kpi@external_key@AAAA-MM": reales que no se llevan (capturas de prueba); la meta de ese mes sí viaja
     */
    public function export(Company $company, array $exclude = []): array
    {
        $nodes = $this->nodesInTreeOrder($company);
        $ids   = $nodes->pluck('id')->all();
        $kpis  = DB::table('cascadeo_kpi_definitions')->pluck('key', 'id')->all();
        $keyOf = $nodes->pluck('external_key', 'id')->all();

        $excluded = [];
        foreach ($exclude as $rule) {
            [$kpi, $node, $period] = array_pad(explode('@', $rule), 3, null);
            if (! $kpi || ! $node || ! preg_match('/^(\d{4})-(\d{2})$/', (string) $period, $m)) {
                throw new RuntimeException("Exclusión inválida \"{$rule}\": usa kpi@external_key@AAAA-MM");
            }
            $excluded[] = [$kpi, $node, (int) $m[1], (int) $m[2]];
        }
        $isExcluded = fn (array $row) => collect($excluded)->contains(fn ($e) => $kpis[$row['kpi_definition_id']] === $e[0]
            && ($keyOf[$row['org_node_id']] ?? null) === $e[1] && (int) $row['year'] === $e[2] && (int) $row['month'] === $e[3]);

        // Nombre del nodo que hoy sale del usuario ligado (dirección): se guarda en responsible
        $linked = DB::table('cascadeo_user_nodes as un')->join('users as u', 'u.id', '=', 'un.user_id')
            ->whereIn('un.org_node_id', $ids)->orderBy('u.name')->get(['un.org_node_id', 'u.name'])
            ->groupBy('org_node_id')->map(fn ($g) => $g->pluck('name')->unique()->join(', '));

        $tables = ['cascadeo_org_nodes' => $nodes->map(function ($n) use ($linked) {
            $row = (array) $n;
            if (blank($row['responsible']) && $linked->has($row['id'])) {
                $row['responsible'] = $linked[$row['id']];
            }
            unset($row['company_id']);

            return $row;
        })->values()->all()];

        $removed = 0;
        foreach (array_keys(self::NODE_TABLES) as $table) {
            $rows = DB::table($table)->whereIn('org_node_id', $ids)->orderBy('id')->get()->map(fn ($r) => self::readable((array) $r));
            if ($table === 'cascadeo_results') {
                $before = $rows->count();
                $rows   = $rows->reject($isExcluded);
                $removed += $before - $rows->count();
            }
            $tables[$table] = $rows->values()->all();
        }
        foreach (array_keys(self::ZONE_TABLES) as $table) {
            $tables[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        $tables['cascadeo_period_closures'] = DB::table('cascadeo_period_closures')->where('company_id', $company->id)
            ->get()->map(fn ($r) => (array) $r)->all();

        $runIds = collect($tables)->flatten(1)->pluck('import_run_id')->filter()->unique()->all();
        $tables = ['cascadeo_import_runs' => DB::table('cascadeo_import_runs')->whereIn('id', $runIds)->orderBy('id')
            ->get()->map(fn ($r) => self::readable((array) $r))->all()] + $tables;

        return [
            'formato'    => self::FORMAT,
            'generado'   => now()->toIso8601String(),
            'empresa'    => $company->name,
            'kpis'       => $kpis,
            'omitidas'   => collect(self::SKIPPED)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all(),
            'excluidos'  => $removed,
            'manifiesto' => $this->fileManifest($tables, $kpis),
            'tablas'     => $tables,
        ];
    }

    /**
     * @param array<int, string>|null $months "AAAA-MM"; null = import completo (destino vacío)
     * @return array{manifest: array, nodes_created: int, nodes_updated: int, replaced: array<string, int>}
     */
    public function import(array $data, Company $company, ?User $user, ?array $months = null, bool $replaceCaptures = false, bool $dryRun = false): array
    {
        $this->checkFile($data, $company);
        $periods = $months === null ? null : $this->parseMonths($months);

        $kpiIds = DB::table('cascadeo_kpi_definitions')->pluck('id', 'key')->all();
        if ($missing = array_diff(array_values($data['kpis']), array_keys($kpiIds))) {
            throw new RuntimeException('Faltan KPIs en el catálogo de destino (corre db:seed --class=CascadeoSeeder): ' . implode(', ', $missing));
        }
        $kpiMap = collect($data['kpis'])->map(fn ($key) => $kpiIds[$key])->all();   // id origen => id destino

        $tables = $data['tablas'];
        if ($periods !== null) {
            $tables = $this->onlyMonths($tables, $periods);
        }

        DB::beginTransaction();
        try {
            $report = $periods === null
                ? $this->importAll($tables, $company, $user, $kpiMap)
                : $this->importMonths($tables, $company, $user, $kpiMap, $periods, $replaceCaptures);

            $expected = $this->fileManifest($tables, $data['kpis']);
            $actual   = $this->dbManifest($company, $periods, array_keys($expected['tablas']));
            if ($diff = $this->compare($expected, $actual)) {
                throw new RuntimeException("Lo importado no cuadra con el manifiesto del archivo; no se guardó nada:\n- " . implode("\n- ", $diff));
            }
            $report['manifest']       = $actual;
            $report['source_company'] = $data['empresa'];
            $report['generated']      = $data['generado'];

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $report;
    }

    private function importAll(array $tables, Company $company, ?User $user, array $kpiMap): array
    {
        $busy = collect(['cascadeo_org_nodes', ...array_keys(self::NODE_TABLES), ...array_keys(self::ZONE_TABLES), 'cascadeo_import_runs'])
            ->filter(fn ($t) => DB::table($t)->exists());
        if ($busy->isNotEmpty()) {
            throw new RuntimeException('El destino ya tiene datos del Cascadeo (' . $busy->join(', ') . '). El import completo es solo para una base vacía; para sincronizar meses usa --meses.');
        }

        $runMap = $this->insertRuns($tables['cascadeo_import_runs'] ?? [], $user);
        [$nodeMap, $created] = $this->upsertNodes($tables['cascadeo_org_nodes'], $company);

        foreach (array_keys(self::NODE_TABLES) as $table) {
            $this->insertRows($table, $tables[$table] ?? [], $nodeMap, $kpiMap, $runMap, $user);
        }
        foreach (array_keys(self::ZONE_TABLES) as $table) {
            $this->insertRows($table, $tables[$table] ?? [], [], [], $runMap, $user);
        }
        $this->insertRows('cascadeo_period_closures', $tables['cascadeo_period_closures'] ?? [], [], [], $runMap, $user, $company);

        return ['nodes_created' => $created, 'nodes_updated' => 0, 'replaced' => []];
    }

    private function importMonths(array $tables, Company $company, ?User $user, array $kpiMap, array $periods, bool $replaceCaptures): array
    {
        $closed = DB::table('cascadeo_period_closures')->where('company_id', $company->id)->whereNull('reopened_at')
            ->get()->filter(fn ($c) => in_array([(int) $c->year, (int) $c->month], $periods, true));
        if ($closed->isNotEmpty()) {
            throw new RuntimeException('Estos meses están cerrados en destino y no se tocan: ' . $closed->map(fn ($c) => sprintf('%d-%02d', $c->year, $c->month))->join(', '));
        }

        $nodeIds = DB::table('cascadeo_org_nodes')->where('company_id', $company->id)->pluck('id');
        if ($nodeIds->isEmpty()) {
            throw new RuntimeException('El destino no tiene organigrama del Cascadeo para esta empresa: primero el import completo.');
        }

        $inMonths = function ($query) use ($periods) {
            $query->where(function ($q) use ($periods) {
                foreach ($periods as [$y, $m]) {
                    $q->orWhere(fn ($w) => $w->where('year', $y)->where('month', $m));
                }
            });
        };

        $runMap = $this->insertRuns($tables['cascadeo_import_runs'] ?? [], $user);
        [$nodeMap, $created, $updated] = $this->upsertNodes($tables['cascadeo_org_nodes'], $company);
        $nodeIds = DB::table('cascadeo_org_nodes')->where('company_id', $company->id)->pluck('id');

        // Una captura a mano hecha en destino que el archivo no trae igual se perdería: se pide confirmarlo
        $lost = 0;
        foreach (['cascadeo_targets' => 'target', 'cascadeo_results' => 'value'] as $table => $column) {
            $week    = $table === 'cascadeo_results';
            $fromFile = [];
            foreach ($tables[$table] ?? [] as $row) {
                $key = implode('-', [$nodeMap[$row['org_node_id']] ?? 0, $kpiMap[$row['kpi_definition_id']], $row['year'], $row['month'], $week ? $row['week'] : 0]);
                $fromFile[$key] = (float) $row[$column];
            }
            foreach (DB::table($table)->whereIn('org_node_id', $nodeIds)->where('origin', 'manual')->where($inMonths)->get() as $row) {
                $key = implode('-', [$row->org_node_id, $row->kpi_definition_id, $row->year, $row->month, $week ? $row->week : 0]);
                if (! array_key_exists($key, $fromFile) || abs($fromFile[$key] - (float) $row->{$column}) > 0.0001) {
                    $lost++;
                }
            }
        }
        if ($lost > 0 && ! $replaceCaptures) {
            throw new RuntimeException("Destino tiene {$lost} metas o reales capturados a mano en esos meses que el archivo no trae igual. Si el archivo es lo bueno, repite con --reemplazar-capturas.");
        }

        $replaced = [];
        foreach (array_keys(self::NODE_TABLES) as $table) {
            $replaced[$table] = DB::table($table)->whereIn('org_node_id', $nodeIds)->where($inMonths)->delete();
            $this->insertRows($table, $tables[$table] ?? [], $nodeMap, $kpiMap, $runMap, $user);
        }
        foreach (array_keys(self::ZONE_TABLES) as $table) {
            if ($table === 'cascadeo_zones') {
                foreach ($tables[$table] ?? [] as $row) {
                    DB::table($table)->updateOrInsert(['zone_key' => $row['zone_key']], Arr::except($row, ['id', 'zone_key']));
                }
                continue;
            }
            $replaced[$table] = DB::table($table)->where($inMonths)->delete();
            $this->insertRows($table, $tables[$table] ?? [], [], [], $runMap, $user);
        }

        return ['nodes_created' => $created, 'nodes_updated' => $updated, 'replaced' => $replaced];
    }

    /** @return array<int, int> id de origen => id de destino */
    private function insertRuns(array $rows, ?User $user): array
    {
        $map = [];
        foreach ($rows as $row) {
            $old = $row['id'];
            unset($row['id']);
            $row['user_id'] = $user?->id;
            $map[$old] = DB::table('cascadeo_import_runs')->insertGetId(self::storable($row));
        }

        return $map;
    }

    /**
     * Crea o actualiza los nodos por external_key (padres primero).
     *
     * @return array{0: array<int, int>, 1: int, 2: int} [id de origen => id de destino, creados, actualizados]
     */
    private function upsertNodes(array $rows, Company $company): array
    {
        $existing = DB::table('cascadeo_org_nodes')->where('company_id', $company->id)->pluck('id', 'external_key');
        $map      = [];
        $created  = $updated = 0;

        foreach ($rows as $row) {
            if (blank($row['external_key'])) {
                throw new RuntimeException("El nodo \"{$row['name']}\" no tiene external_key: no se puede cruzar.");
            }
            if ($row['parent_id'] !== null && ! isset($map[$row['parent_id']])) {
                throw new RuntimeException("El padre del nodo {$row['external_key']} no viene antes en el archivo.");
            }
            $old    = $row['id'];
            $values = Arr::except($row, ['id']);
            $values['company_id'] = $company->id;
            $values['parent_id']  = $row['parent_id'] === null ? null : $map[$row['parent_id']];

            if ($id = $existing[$row['external_key']] ?? null) {
                DB::table('cascadeo_org_nodes')->where('id', $id)->update(Arr::except($values, ['created_at']));
                $updated++;
            } else {
                $id = DB::table('cascadeo_org_nodes')->insertGetId($values);
                $created++;
            }
            $map[$old] = $id;
        }

        return [$map, $created, $updated];
    }

    private function insertRows(string $table, array $rows, array $nodeMap, array $kpiMap, array $runMap, ?User $user, ?Company $company = null): void
    {
        $out = [];
        foreach ($rows as $row) {
            unset($row['id']);
            if (array_key_exists('org_node_id', $row)) {
                $row['org_node_id'] = $nodeMap[$row['org_node_id']] ?? throw new RuntimeException("{$table}: nodo de origen {$row['org_node_id']} sin cruce");
            }
            if (array_key_exists('kpi_definition_id', $row)) {
                $row['kpi_definition_id'] = $kpiMap[$row['kpi_definition_id']];
            }
            if (array_key_exists('import_run_id', $row) && $row['import_run_id'] !== null) {
                $row['import_run_id'] = $runMap[$row['import_run_id']] ?? null;
            }
            if ($company && array_key_exists('company_id', $row)) {
                $row['company_id'] = $company->id;
            }
            foreach (self::USER_COLUMNS as $column) {
                if (array_key_exists($column, $row) && $row[$column] !== null) {
                    $row[$column] = $user?->id;
                }
            }
            $out[] = self::storable($row);
        }

        foreach (array_chunk($out, 500) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function checkFile(array $data, Company $company): void
    {
        if (($data['formato'] ?? null) !== self::FORMAT || ! isset($data['tablas'], $data['kpis'], $data['manifiesto'])) {
            throw new RuntimeException('El archivo no es un export del Cascadeo (' . self::FORMAT . ').');
        }
        if (! config('cascadeo.enabled')) {
            throw new RuntimeException('El Cascadeo está apagado (CASCADEO_ENABLED): sin él no existen sus tablas.');
        }
        foreach (array_keys($data['tablas']) as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Falta la tabla {$table}: corre las migraciones del Cascadeo.");
            }
        }
        if (! in_array($company->id, config('cascadeo.company_ids', []), true)) {
            throw new RuntimeException("La empresa {$company->id} ({$company->name}) no está en CASCADEO_COMPANY_IDS.");
        }
    }

    /** @return array<int, array{0: int, 1: int}> */
    private function parseMonths(array $months): array
    {
        return collect($months)->map(function ($p) {
            if (! preg_match('/^(\d{4})-(\d{2})$/', trim($p), $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
                throw new RuntimeException("Mes inválido \"{$p}\": usa AAAA-MM");
            }

            return [(int) $m[1], (int) $m[2]];
        })->unique(fn ($p) => "{$p[0]}-{$p[1]}")->values()->all();
    }

    /** Solo los renglones de esos meses (nodos y zonas completos); y las corridas que usan. */
    private function onlyMonths(array $tables, array $periods): array
    {
        $in = fn (array $row) => in_array([(int) $row['year'], (int) $row['month']], $periods, true);
        foreach ([...array_keys(self::NODE_TABLES), ...array_keys(self::ZONE_TABLES)] as $table) {
            if ($table !== 'cascadeo_zones') {
                $tables[$table] = array_values(array_filter($tables[$table] ?? [], $in));
            }
        }
        unset($tables['cascadeo_period_closures']);

        $runIds = collect($tables)->except('cascadeo_import_runs')->flatten(1)->pluck('import_run_id')->filter()->unique()->all();
        $tables['cascadeo_import_runs'] = array_values(array_filter($tables['cascadeo_import_runs'] ?? [], fn ($r) => in_array($r['id'], $runIds)));

        return $tables;
    }

    private function nodesInTreeOrder(Company $company): Collection
    {
        $all   = DB::table('cascadeo_org_nodes')->where('company_id', $company->id)->orderBy('id')->get();
        $out   = collect();
        $level = $all->whereNull('parent_id');
        while ($level->isNotEmpty()) {
            $out   = $out->concat($level);
            $ids   = $level->pluck('id')->all();
            $level = $all->filter(fn ($n) => in_array($n->parent_id, $ids, true));
        }
        if ($out->count() !== $all->count()) {
            throw new RuntimeException('Hay nodos cuyo padre no es de esta empresa: revisa cascadeo_org_nodes.');
        }

        return $out->values();
    }

    /** Renglones y sumas por tabla; sumas de metas y reales por KPI. */
    private function fileManifest(array $tables, array $kpis): array
    {
        $out = ['tablas' => [], 'kpis' => []];
        foreach (['cascadeo_org_nodes' => null, ...self::NODE_TABLES, ...self::ZONE_TABLES, 'cascadeo_period_closures' => null] as $table => $column) {
            if (! array_key_exists($table, $tables)) {
                continue;
            }
            $rows = $tables[$table];
            $out['tablas'][$table] = ['renglones' => count($rows), 'suma' => $column ? round(array_sum(array_map(fn ($r) => (float) $r[$column], $rows)), 2) : null];
        }
        foreach (['cascadeo_targets' => 'target', 'cascadeo_results' => 'value'] as $table => $column) {
            $sums = [];
            foreach ($tables[$table] ?? [] as $row) {
                $key        = $kpis[$row['kpi_definition_id']];
                $sums[$key] = ($sums[$key] ?? 0) + (float) $row[$column];
            }
            // Se redondea al final: redondear renglón por renglón acumula centavos de diferencia
            $out['kpis'][$table] = array_map(fn ($s) => round($s, 2), $sums);
        }

        return $out;
    }

    private function dbManifest(Company $company, ?array $periods, array $tables): array
    {
        $nodeIds  = DB::table('cascadeo_org_nodes')->where('company_id', $company->id)->pluck('id');
        $inMonths = function ($query) use ($periods) {
            if ($periods === null) {
                return;
            }
            $query->where(function ($q) use ($periods) {
                foreach ($periods as [$y, $m]) {
                    $q->orWhere(fn ($w) => $w->where('year', $y)->where('month', $m));
                }
            });
        };

        $out = ['tablas' => [], 'kpis' => []];
        foreach (['cascadeo_org_nodes' => null, ...self::NODE_TABLES, ...self::ZONE_TABLES, 'cascadeo_period_closures' => null] as $table => $column) {
            if (! in_array($table, $tables, true)) {
                continue;
            }
            $query = match (true) {
                $table === 'cascadeo_org_nodes'       => DB::table($table)->where('company_id', $company->id),
                $table === 'cascadeo_period_closures' => DB::table($table)->where('company_id', $company->id)->where($inMonths),
                $table === 'cascadeo_zones'           => DB::table($table),
                array_key_exists($table, self::NODE_TABLES) => DB::table($table)->whereIn('org_node_id', $nodeIds)->where($inMonths),
                default                               => DB::table($table)->where($inMonths),
            };
            $out['tablas'][$table] = ['renglones' => (clone $query)->count(), 'suma' => $column ? round((float) (clone $query)->sum($column), 2) : null];
        }
        if ($periods !== null) {
            // En modo por meses el organigrama de destino puede tener nodos que el archivo no trae
            unset($out['tablas']['cascadeo_org_nodes'], $out['tablas']['cascadeo_zones'], $out['tablas']['cascadeo_period_closures']);
        }
        foreach (['cascadeo_targets' => 'target', 'cascadeo_results' => 'value'] as $table => $column) {
            $out['kpis'][$table] = DB::table("{$table} as t")->join('cascadeo_kpi_definitions as d', 'd.id', '=', 't.kpi_definition_id')
                ->whereIn('t.org_node_id', $nodeIds)->where($inMonths)->groupBy('d.key')
                ->selectRaw("d.key, sum(t.{$column}) as s")->pluck('s', 'key')->map(fn ($s) => round((float) $s, 2))->all();
        }

        return $out;
    }

    /** @return array<int, string> diferencias */
    private function compare(array $expected, array $actual): array
    {
        $diff = [];
        foreach ($actual['tablas'] as $table => $a) {
            $e = $expected['tablas'][$table] ?? ['renglones' => 0, 'suma' => null];
            if ($e['renglones'] !== $a['renglones']) {
                $diff[] = "{$table}: {$a['renglones']} renglones, el archivo trae {$e['renglones']}";
            } elseif ($e['suma'] !== null && abs($e['suma'] - $a['suma']) > 0.05) {
                $diff[] = "{$table}: suma {$a['suma']}, el archivo trae {$e['suma']}";
            }
        }
        foreach (['cascadeo_targets', 'cascadeo_results'] as $table) {
            $keys = array_unique([...array_keys($expected['kpis'][$table] ?? []), ...array_keys($actual['kpis'][$table] ?? [])]);
            foreach ($keys as $key) {
                $e = $expected['kpis'][$table][$key] ?? 0;
                $a = $actual['kpis'][$table][$key] ?? 0;
                if (abs($e - $a) > 0.05) {
                    $diff[] = "{$table} · {$key}: {$a}, el archivo trae {$e}";
                }
            }
        }

        return $diff;
    }
}
