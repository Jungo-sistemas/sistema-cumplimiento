<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Carga el Excel anual de captura manual del Cascadeo (NPS, accidentes, incidentes, proyectos,
 * indicadores fiscales y de personal…). Cada hoja con datos trae un encabezado con las columnas
 * ocultas nodo_id, kpi y fila, y una columna por mes: "Ene … Dic" (del año que se indica al cargar)
 * o una fecha ("oct 2026", o una celda con formato de fecha), que puede pasar a otro año. Las filas son:
 *
 *   meta       meta del mes
 *   real       resultado del mes (en la zona, el "real directo")
 *   encuestas  número de encuestas del NPS de un supervisor (solo para ponderar, no se guarda)
 *
 * Cualquier otra fila (las calculadas con fórmula) se ignora: los niveles de arriba se calculan
 * aquí, con las mismas reglas que muestran las fórmulas del Excel:
 *
 *   - Accidentes e incidentes se suman de abajo hacia arriba (zona = sus supervisores; región =
 *     accidentes + incidentes de sus zonas; dirección = sus zonas). Manda el detalle: el real
 *     directo solo se usa si falta algún supervisor (o zona) que estaba en el puesto ese mes.
 *   - El NPS no se suma: manda el real directo y, si no hay, se pondera por encuestas (zona) o
 *     se toma el de la zona (región con una sola zona medida).
 *
 * Una celda vacía no borra nada. Los meses en que una persona no era la supervisora y los meses
 * cerrados se omiten con aviso. Todo o nada: si hay errores no se guarda ninguna celda. También es
 * error que el nombre del indicador de un renglón se parezca más a otro KPI que al de su columna
 * oculta (renglones movidos o borrados a medias).
 */
class CaptureWorkbookImporter
{
    private const MONTHS = ['ENE' => 1, 'FEB' => 2, 'MAR' => 3, 'ABR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AGO' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DIC' => 12];

    private const ROWS = ['meta', 'real', 'encuestas'];

    /** KPIs que se calculan con los datos del nivel de abajo (ver resolve). */
    private const DERIVED = [
        OrgNode::KIND_ZONA      => ['accidentes', 'incidentes', 'nps'],
        // Centro y Este juntan accidentes e incidentes; Sur los trae por separado (su ficha)
        OrgNode::KIND_REGION    => ['accidentes_incidentes', 'accidentes', 'incidentes', 'nps'],
        OrgNode::KIND_DIRECCION => ['accidentes', 'incidentes'],
    ];

    public const SOURCE_LABELS = [
        'directo'   => 'real directo',
        'detalle'   => 'suma de abajo',
        'ponderado' => 'promedio ponderado por encuestas',
        'zona'      => 'el de su zona',
    ];

    /** @var array<int, array<string, array<string, array<int, float>>>> nodo => kpi => fila => mes => valor (del año en proceso) */
    private array $data = [];

    /** @var array<int, array<int, array<string, array<string, array<int, float>>>>> año => nodo => kpi => fila => mes => valor */
    private array $byYear = [];

    /** @var array<string, array{value: float, source: string}|null> */
    private array $resolved = [];

    private array $warnings = [];

    private int $year;

    /** @var array<int, true> nodos que traen al menos un renglón en el archivo (año en proceso) */
    private array $inFile = [];

    /** @var array<int, array<string, array<int, float>>>|null reales guardados de los nodos que no vienen en el archivo */
    private ?array $stored = null;

    public function __construct(private KpiValueWriter $writer, private SupervisorLitrosTargets $holders) {}

    /**
     * @return array{run: KpiImportRun, results: array<int, array{node: OrgNode, kpi: string, month: int, value: float, source: string}>, warnings: array<int, string>}
     */
    public function import(string $path, int $year, ?User $user = null, bool $dryRun = false, ?string $fileName = null): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el archivo: {$path}");
        }

        $this->byYear   = [];
        $this->warnings = [];
        $errors         = [];
        $cells          = $this->read($path, $year, $errors);

        $entries = [];
        $results = [];
        ksort($this->byYear);
        foreach ($this->byYear as $y => $data) {
            $this->year     = $y;
            $this->data     = $data;
            $this->resolved = [];
            $this->importYear($entries, $results, $errors);
        }
        $errors = array_values(array_unique($errors));

        $run = KpiImportRun::create([
            'file_name' => $fileName ?? basename($path),
            'origin'    => KpiTarget::ORIGIN_MANUAL,
            'user_id'   => $user?->id,
            'dry_run'   => $dryRun,
            'status'    => $errors ? 'failed' : 'ok',
            'rows_read' => $cells,
            'errors'    => $errors ?: null,
        ]);

        if (! $errors && ! $dryRun && $entries) {
            $this->writer->save($entries, KpiTarget::ORIGIN_MANUAL, $user, $run);
            // Capturas por validar de esas mismas celdas: las reemplaza el Excel
            if ($closed = app(CaptureRights::class)->supersede($run, $user)) {
                $this->warnings[] = "{$closed} " . ($closed === 1 ? 'captura por validar quedó reemplazada' : 'capturas por validar quedaron reemplazadas')
                    . ' por este Excel (se cerraron con motivo; quien capturó lo ve en "Mis capturas").';
            }
        }

        return ['run' => $run->refresh(), 'results' => $results, 'warnings' => array_values(array_unique($this->warnings))];
    }

    /** Metas y resultados de los meses de $this->year. */
    private function importYear(array &$entries, array &$results, array &$errors): void
    {
        $year = $this->year;

        // Los niveles que se calculan de abajo hacia arriba entran aunque su hoja no venga en el archivo,
        // pero solo los que están arriba de algo que sí viene (un archivo de una zona recalcula su
        // región y la dirección, no las demás). Lo que no viene se toma de lo ya guardado (value()).
        $this->inFile = array_fill_keys(array_keys($this->data), true);
        $touched      = $this->inFile;
        foreach (OrgNode::whereIn('id', array_keys($this->inFile))->get() as $node) {
            foreach ($node->ancestorIds() as $id) {
                $touched[$id] = true;
            }
        }
        $this->stored = null;

        foreach (OrgNode::measured()->whereIn('company_id', config('cascadeo.company_ids', []))->whereIn('kind', array_keys(self::DERIVED))->whereIn('id', array_keys($touched))->get() as $node) {
            foreach (self::DERIVED[$node->kind] as $key) {
                if ($this->writer->catalogRow($node, $key)) {
                    $this->data[$node->id][$key] ??= [];
                }
            }
        }

        $nodes = [];
        foreach (array_keys($this->data) as $nodeId) {
            if ($node = $this->writer->node($nodeId)) {
                $nodes[$nodeId] = $node;
            }
        }

        foreach ($this->data as $nodeId => $kpis) {
            $node = $nodes[$nodeId] ?? null;
            if (! $node || ! $node->is_measured) {
                $errors[] = "nodo_id {$nodeId} no existe o no está en el piloto";
                continue;
            }

            foreach ($kpis as $key => $rows) {
                $catalog = $this->writer->catalogRow($node, $key);
                if (! $catalog) {
                    $errors[] = "el KPI \"{$key}\" no aplica a {$node->name}";
                    continue;
                }
                $percent = $catalog->definition->unit === KpiDefinition::UNIT_PORCENTAJE;

                for ($m = 1; $m <= 12; $m++) {
                    if (! $this->held($node, $m)) {
                        if (isset($rows['meta'][$m]) || isset($rows['real'][$m])) {
                            $this->warnings[] = sprintf('%s no era el supervisor en %s: se omite %s', $node->name, $this->period($m), $key);
                        }
                        continue;
                    }

                    $meta   = $rows['meta'][$m] ?? null;
                    $result = $this->resolve($node, $key, $m);

                    foreach (array_filter([$meta, $result['value'] ?? null], fn ($v) => $v !== null) as $v) {
                        if ($percent && $v > 0 && $v < 1) {
                            $this->warnings[] = sprintf('%s · %s · %s: %s parece fracción; los %% se escriben como 95, no 0.95', $node->name, $key, $this->period($m), $v);
                        }
                    }

                    if (($meta !== null || $result !== null) && $this->writer->isClosed($node->company_id, $year, $m)) {
                        $this->warnings[] = sprintf('%s está cerrado: se omite %s de %s', $this->period($m), $key, $node->name);
                        continue;
                    }

                    $base = ['year' => $year, 'month' => $m, 'week' => KpiResult::WEEK_MONTHLY, 'node_id' => $node->id, 'definition_id' => $catalog->kpi_definition_id];
                    if ($meta !== null) {
                        $entries[] = $base + ['type' => 'meta', 'value' => $meta];
                    }
                    if ($result !== null) {
                        $entries[] = $base + ['type' => 'resultado', 'value' => $result['value']];
                        $results[] = ['node' => $node, 'kpi' => $key, 'year' => $year, 'month' => $m, 'value' => $result['value'], 'source' => $result['source']];
                    }
                }
            }
        }
    }

    /**
     * Resultado de un nodo en un mes y de dónde sale. null = sin dato.
     *
     * @return array{value: float, source: string}|null
     */
    private function resolve(OrgNode $node, string $key, int $m): ?array
    {
        $memo = "{$node->id}-{$key}-{$m}";
        if (array_key_exists($memo, $this->resolved)) {
            return $this->resolved[$memo];
        }

        $direct = $this->value($node, $key, 'real', $m);
        $direct = $direct === null ? null : ['value' => $direct, 'source' => 'directo'];

        $result = match (true) {
            $node->kind === OrgNode::KIND_ZONA && in_array($key, ['accidentes', 'incidentes'], true)
                => $this->sum($node, $key, $m, $direct, $this->supervisors($node, $m)->map(fn ($s) => [$s->name, $this->resolve($s, $key, $m)])),
            in_array($node->kind, [OrgNode::KIND_DIRECCION, OrgNode::KIND_REGION], true) && in_array($key, ['accidentes', 'incidentes'], true)
                => $this->sum($node, $key, $m, $direct, $this->zones($node)->map(fn ($z) => [$z->name, $this->resolve($z, $key, $m)])),
            $node->kind === OrgNode::KIND_REGION && $key === 'accidentes_incidentes'
                => $this->sum($node, $key, $m, $direct, $this->zones($node)->flatMap(fn ($z) => [
                    ["{$z->name} (accidentes)", $this->resolve($z, 'accidentes', $m)],
                    ["{$z->name} (incidentes)", $this->resolve($z, 'incidentes', $m)],
                ])),
            $node->kind === OrgNode::KIND_ZONA && $key === 'nps'
                => $direct ?? $this->weighted($this->supervisors($node, $m)->map(fn ($s) => [$this->resolve($s, 'nps', $m), $this->value($s, 'nps', 'encuestas', $m)])),
            $node->kind === OrgNode::KIND_REGION && $key === 'nps'
                => $direct ?? $this->regionNps($node, $m),
            default => $direct,
        };

        return $this->resolved[$memo] = $result;
    }

    /**
     * Suma de abajo hacia arriba: si están todos, la suma; si no, el real directo; si no hay
     * directo y solo están algunos, no se calcula y se avisa quién falta.
     *
     * @param Collection<int, array{0: string, 1: array{value: float, source: string}|null}> $parts
     */
    private function sum(OrgNode $node, string $key, int $m, ?array $direct, Collection $parts): ?array
    {
        $missing = $parts->filter(fn ($p) => $p[1] === null);

        if ($parts->isNotEmpty() && $missing->isEmpty()) {
            return ['value' => $parts->sum(fn ($p) => $p[1]['value']), 'source' => 'detalle'];
        }
        if ($direct) {
            return $direct;
        }
        if ($missing->count() < $parts->count()) {
            $this->warnings[] = sprintf('%s · %s · %s: falta el dato de %s; no se calcula', $node->name, $key, $this->period($m), $missing->pluck(0)->join(', '));
        }

        return null;
    }

    /** @param Collection<int, array{0: array{value: float, source: string}|null, 1: ?float}> $parts NPS y encuestas */
    private function weighted(Collection $parts): ?array
    {
        if ($parts->isEmpty() || $parts->contains(fn ($p) => $p[0] === null || $p[1] === null)) {
            return null;
        }
        $total = $parts->sum(fn ($p) => $p[1]);

        return $total > 0
            ? ['value' => round($parts->sum(fn ($p) => $p[0]['value'] * $p[1]) / $total, 2), 'source' => 'ponderado']
            : null;
    }

    /** NPS de una región sin dato directo: el de su zona si solo tiene una medida; si no, ponderado por encuestas. */
    private function regionNps(OrgNode $region, int $m): ?array
    {
        $zones = $this->zones($region);

        if ($zones->count() === 1) {
            $zone = $this->resolve($zones->first(), 'nps', $m);

            return $zone ? ['value' => $zone['value'], 'source' => 'zona'] : null;
        }

        return $this->weighted($zones->map(function ($z) use ($m) {
            $surveys = $this->supervisors($z, $m)->map(fn ($s) => $this->value($s, 'nps', 'encuestas', $m));

            return [$this->resolve($z, 'nps', $m), $surveys->contains(null) ? null : $surveys->sum()];
        }));
    }

    /** Supervisores medidos de una zona que estaban en el puesto ese mes. */
    private function supervisors(OrgNode $zone, int $m): Collection
    {
        return $zone->children()->measured()->where('kind', OrgNode::KIND_SUPERVISOR)->orderBy('id')->get()
            ->filter(fn (OrgNode $s) => $this->held($s, $m))
            ->values();
    }

    /** Zonas medidas debajo de una región o de la dirección. */
    private function zones(OrgNode $node): Collection
    {
        return OrgNode::measured()->where('kind', OrgNode::KIND_ZONA)->whereIn('id', $node->subtreeIds())->orderBy('id')->get();
    }

    private function held(OrgNode $node, int $m): bool
    {
        return $node->kind !== OrgNode::KIND_SUPERVISOR || $this->holders->heldBy($node, $this->year, $m) !== false;
    }

    private function value(OrgNode $node, string $key, string $row, int $m): ?float
    {
        $value = $this->data[$node->id][$key][$row][$m] ?? null;
        if ($value !== null || $row !== 'real') {
            return $value;
        }

        // Celda vacía o nodo que no viene en el archivo (carga de una zona o región): su real ya
        // guardado. Una celda vacía no borra nada, tampoco para calcular los niveles de arriba.
        return $this->stored()[$node->id][$key][$m] ?? null;
    }

    /** @return array<int, array<string, array<int, float>>> nodo => kpi => mes => real mensual guardado del año en proceso */
    private function stored(): array
    {
        if ($this->stored !== null) {
            return $this->stored;
        }

        $keys = KpiDefinition::whereIn('key', ['accidentes', 'incidentes', 'accidentes_incidentes', 'nps'])->pluck('key', 'id');
        $this->stored = [];
        foreach (KpiResult::where('year', $this->year)->where('week', KpiResult::WEEK_MONTHLY)->whereIn('kpi_definition_id', $keys->keys())->get() as $r) {
            $this->stored[$r->org_node_id][$keys[$r->kpi_definition_id]][$r->month] = (float) $r->value;
        }

        return $this->stored;
    }

    /**
     * Lee todas las hojas con encabezado nodo_id / kpi / fila en $this->byYear. Las filas sin valores
     * quedan en $year, para que se validen igual. Devuelve cuántas celdas con valor leyó.
     */
    private function read(string $path, int $year, array &$errors): int
    {
        $cells = 0;
        $seen  = [];
        $found = false;

        foreach (XlsxReader::sheetNames($path) as $sheet) {
            $rows   = XlsxReader::rows($path, $sheet);
            $header = null;
            $cols   = [];
            $months = [];

            foreach ($rows as $i => $row) {
                $labels = array_map(fn ($v) => Str::lower(trim((string) $v)), $row);
                if (in_array('nodo_id', $labels, true) && in_array('kpi', $labels, true) && in_array('fila', $labels, true)) {
                    $header = $i;
                    $cols   = array_flip(array_filter($labels, fn ($v) => in_array($v, ['nodo_id', 'kpi', 'fila', 'indicador'], true)));
                    foreach ($row as $c => $v) {
                        if ($period = self::monthHeader($v, $year)) {
                            $months[$c] = $period;
                        }
                    }
                    break;
                }
            }

            if ($header === null) {
                continue;
            }
            $found = true;
            if (! $months) {
                $errors[] = "Hoja {$sheet}: el encabezado no trae los meses (Ene … Dic, o fechas como \"oct 2026\")";
                continue;
            }

            foreach (array_slice($rows, $header + 1, null, true) as $i => $row) {
                $nodeId = $row[$cols['nodo_id']] ?? null;
                $key    = trim((string) ($row[$cols['kpi']] ?? ''));
                $type   = Str::lower(trim((string) ($row[$cols['fila']] ?? '')));
                if (! is_numeric($nodeId) || $key === '' || ! in_array($type, self::ROWS, true)) {
                    continue;
                }
                $nodeId = (int) $nodeId;

                if (isset($seen[$nodeId][$key][$type])) {
                    $errors[] = "Hoja {$sheet}, fila " . ($i + 1) . ": la fila {$type} de {$key} (nodo {$nodeId}) está repetida";
                    continue;
                }
                $seen[$nodeId][$key][$type] = true;
                $this->byYear[$year][$nodeId][$key][$type] ??= [];

                $label = isset($cols['indicador']) ? trim((string) ($row[$cols['indicador']] ?? '')) : '';
                if ($label !== '') {
                    $this->checkLabel($sheet, $nodeId, $key, $label, $errors);
                }

                foreach ($months as $c => [$y, $m]) {
                    $raw = $row[$c] ?? null;
                    if ($raw === null || trim((string) $raw) === '') {
                        continue;
                    }
                    $value = is_float($raw) ? $raw : KpiValueWriter::parseNumber((string) $raw);
                    if ($value === null) {
                        $errors[] = "Hoja {$sheet}, fila " . ($i + 1) . ', ' . self::monthName($m) . " {$y}: \"{$raw}\" no es un número";
                        continue;
                    }
                    $this->byYear[$y][$nodeId][$key][$type][$m] = $value;
                    $cells++;
                }
            }
        }

        if (! $found) {
            throw new RuntimeException('El Excel no trae ninguna hoja de captura (encabezado con nodo_id, kpi y fila).');
        }

        return $cells;
    }

    /**
     * [año, mes] de un encabezado: "Ene" (del año que se carga), "oct 2026", "Oct-27" o una fecha
     * de Excel (número de días, de 1950 a 2100). null si no es un mes.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function monthHeader(mixed $v, int $year): ?array
    {
        if (is_float($v) || is_int($v)) {
            if ($v < 18264 || $v > 73051) {
                return null;
            }
            $date = (new \DateTimeImmutable('1899-12-30'))->modify('+' . (int) $v . ' days');

            return [(int) $date->format('Y'), (int) $date->format('n')];
        }

        $text = Str::upper(Str::ascii(trim((string) $v)));
        if (! preg_match('/^([A-Z]{3})[A-Z.]*(?:[\s\/-]*(\d{4}|\d{2}))?$/', $text, $match) || ! isset(self::MONTHS[$match[1]])) {
            return null;
        }
        $y = isset($match[2]) ? (int) $match[2] : $year;

        return [$y < 100 ? 2000 + $y : $y, self::MONTHS[$match[1]]];
    }

    /**
     * Error si el nombre del indicador de un renglón se parece más a otro KPI del nodo que al de su
     * columna oculta: pasa cuando se mueven o borran renglones solo en la parte visible.
     */
    private function checkLabel(string $sheet, int $nodeId, string $key, string $label, array &$errors): void
    {
        $node    = $this->writer->node($nodeId);
        $catalog = $node ? $this->writer->catalog($node) : [];
        if (! isset($catalog[$key])) {
            return; // ya se reporta como KPI que no aplica
        }

        $norm  = fn (?string $s) => preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii((string) $s)));
        $name  = fn ($row) => $row->display_name ?: $row->definition->name;
        $score = function (string $k) use ($catalog, $norm, $name, $label) {
            similar_text($norm($label), $norm($name($catalog[$k])), $pct);

            return $pct;
        };

        $best = $key;
        $top  = $score($key);
        foreach (array_keys($catalog) as $k) {
            if ($k !== $key && ($s = $score($k)) > $top) {
                [$best, $top] = [$k, $s];
            }
        }

        if ($best !== $key) {
            $errors[] = sprintf(
                'Hoja %s: el renglón "%s" tiene en su columna oculta el KPI "%s" (%s), pero se parece más a "%s". ¿Se movieron o borraron renglones solo en la parte visible?',
                $sheet, $label, $key, $name($catalog[$key]), $name($catalog[$best])
            );
        }
    }

    /** "Oct 2026": mes del año en proceso, para los avisos. */
    private function period(int $m): string
    {
        return self::monthName($m) . " {$this->year}";
    }

    public static function monthName(int $m): string
    {
        $name = array_search($m, self::MONTHS, true);

        return $name ? Str::ucfirst(Str::lower($name)) : (string) $m;
    }
}
