<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\GroupKpi;
use App\Cascadeo\Models\GroupKpiTarget;
use App\Cascadeo\Models\GroupUnit;
use App\Cascadeo\Models\KpiImportRun;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Throwable;

/**
 * Carga los KPIs de cada unidad de negocio con su meta de cada mes, desde los archivos "<Unidad>
 * Objetivos KPIs y Metas Mensuales AAAA.xlsx" (uno por unidad). Solo se lee la hoja "Objetivos KPIs
 * metas mensuales"; las demás son de apoyo.
 *
 * - La unidad sale del inicio del nombre del archivo ("Alcom Objetivos…" → ALCOM) o de --unidad.
 * - El año sale de la columna "Meta AAAA".
 * - Los archivos no son idénticos: el encabezado está en la fila 3, 4 o 5; los meses pueden ser
 *   "Ene" o "Ene-27"; "Origen del KPI" puede no venir; el objetivo puede venir en celdas
 *   combinadas, en una fila propia sin KPI o solo en la primera fila de sus KPIs.
 * - Celdas en amarillo, o con "Por definir" / "Pendiente": meta por definir o por confirmar.
 * - Cada carga reemplaza los KPIs de esa unidad y ese año; las demás unidades no se tocan.
 */
class GroupKpisImporter
{
    public const SHEET = 'objetivos kpis metas mensuales';

    private const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    /** Rellenos amarillos de los archivos ("Amarillo = por definir o por confirmar"). */
    private const YELLOW = ['FFF2CC', 'FFFF00', 'FFFF99'];

    private const DASH = ['', '-', '—', '–', 'n/a', 'na'];

    /**
     * @param  string  $path  archivo .xlsx o carpeta con los archivos
     * @return array{files: array<int, array>, warnings: array<int, string>}
     */
    public function import(string $path, ?int $year = null, bool $dryRun = false, ?string $unitName = null, ?int $userId = null): array
    {
        $files = $this->files($path);
        if ($unitName !== null && count($files) > 1) {
            throw new RuntimeException('--unidad solo sirve con un archivo, no con una carpeta.');
        }

        // Primero se leen todos: si uno falla no se guarda nada
        $parsed = [];
        foreach ($files as $file) {
            $unit = $unitName ?? $this->unitFromFileName($file);
            $data = $this->read($file);
            if ($year !== null && $data['year'] !== $year) {
                throw new RuntimeException(basename($file) . ": trae metas de {$data['year']}, no de {$year}.");
            }
            if ($data['rows'] === []) {
                throw new RuntimeException(basename($file) . ': no encontré KPIs en la hoja "Objetivos KPIs metas mensuales".');
            }
            $parsed[] = ['file' => $file, 'unit' => $unit] + $data;
        }

        $dupes = collect($parsed)->groupBy(fn ($p) => GroupUnit::normalize($p['unit']) . '|' . $p['year'])->filter(fn ($g) => $g->count() > 1);
        if ($dupes->isNotEmpty()) {
            $names = $dupes->flatten(1)->map(fn ($p) => basename($p['file']))->implode(', ');
            throw new RuntimeException("Hay más de un archivo para la misma unidad y año: {$names}.");
        }

        $summary  = [];
        $warnings = [];

        DB::beginTransaction();
        try {
            foreach ($parsed as $i => $data) {
                [$unit, $warning] = GroupUnit::findOrCreateByName($data['unit'], 50 + $i);
                if ($warning) {
                    $warnings[] = $warning;
                }

                $saved = $this->save($unit, $data);

                foreach ($data['warnings'] as $w) {
                    $warnings[] = "{$unit->name}: {$w}";
                }

                $summary[] = [
                    'unit'     => $unit->name,
                    'company'  => $unit->company?->name,
                    'file'     => basename($data['file']),
                    'year'     => $data['year'],
                    'kpis'     => count($data['rows']),
                    'monthly'  => collect($data['rows'])->filter(fn ($r) => collect($r['months'])->whereNotNull('value')->isNotEmpty())->count(),
                    'annual'   => collect($data['rows'])->filter(fn ($r) => collect($r['months'])->whereNotNull('value')->isEmpty() && $r['annual']['value'] !== null)->count(),
                    'none'     => collect($data['rows'])->filter(fn ($r) => collect($r['months'])->whereNotNull('value')->isEmpty() && $r['annual']['value'] === null)->count(),
                    'pending'  => collect($data['rows'])->sum(fn ($r) => collect($r['months'])->where('pending', true)->count() + ($r['annual']['pending'] ? 1 : 0)),
                    'targets'  => $saved,
                    'skipped'  => $data['skipped'],
                ];
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // Bitácora de cargas, una por archivo (también la simulación, como las demás cargas)
        foreach ($summary as $row) {
            KpiImportRun::create([
                'file_name'     => $row['file'],
                'origin'        => 'grupo',
                'user_id'       => $userId,
                'dry_run'       => $dryRun,
                'status'        => 'ok',
                'rows_read'     => $row['kpis'],
                'targets_saved' => $dryRun ? 0 : $row['targets'],
                'rows_skipped'  => $row['skipped'],
            ]);
        }

        usort($summary, fn ($a, $b) => GroupUnit::sortOrderFor($a['unit'], 99) <=> GroupUnit::sortOrderFor($b['unit'], 99));

        return ['files' => $summary, 'warnings' => $warnings];
    }

    /** Reemplaza los KPIs de la unidad en ese año. @return int metas mensuales guardadas */
    private function save(GroupUnit $unit, array $data): int
    {
        GroupKpi::where('group_unit_id', $unit->id)->where('year', $data['year'])->delete();

        $saved = 0;
        foreach ($data['rows'] as $i => $row) {
            $kpi = GroupKpi::create([
                'group_unit_id'  => $unit->id,
                'year'           => $data['year'],
                'number'         => $row['number'],
                'objective'      => $row['objective'],
                'name'           => $row['name'],
                'origin'         => $row['origin'],
                'strategic'      => $row['strategic'],
                'unit'           => $row['unit'],
                'direction'      => $row['direction'],
                'is_percent'     => $row['is_percent'],
                'base_value'     => $row['base']['value'],
                'base_text'      => $row['base']['text'],
                'annual_value'   => $row['annual']['value'],
                'annual_text'    => $row['annual']['text'],
                'annual_pending' => $row['annual']['pending'],
                'source'         => $row['source'],
                'sort_order'     => $i + 1,
            ]);

            foreach ($row['months'] as $month => $cell) {
                if ($cell['value'] === null && $cell['text'] === null && ! $cell['pending']) {
                    continue;
                }
                GroupKpiTarget::create([
                    'group_kpi_id' => $kpi->id,
                    'month'        => $month,
                    'value'        => $cell['value'],
                    'text'         => $cell['text'],
                    'is_pending'   => $cell['pending'],
                ]);
                $saved++;
            }
        }

        return $saved;
    }

    /** @return array<int, string> */
    private function files(string $path): array
    {
        if (is_dir($path)) {
            $files = array_values(array_filter(
                glob(rtrim($path, '/\\') . DIRECTORY_SEPARATOR . '*.xlsx') ?: [],
                fn ($f) => ! str_starts_with(basename($f), '~$')
            ));
            sort($files);
            if ($files === []) {
                throw new RuntimeException("La carpeta {$path} no tiene archivos .xlsx.");
            }

            return $files;
        }
        if (! is_file($path)) {
            throw new RuntimeException("No existe el archivo o carpeta {$path}.");
        }

        return [$path];
    }

    /** "Terrenos Vigia Objetivos KPIs…" → "Terrenos Vigia": la unidad conocida más larga con la que empieza. */
    public function unitFromFileName(string $file): string
    {
        $name       = GroupUnit::normalize(pathinfo($file, PATHINFO_FILENAME)) . ' ';
        $candidates = collect(array_keys(config('cascadeo.grupo.unidades', [])))
            ->merge(GroupUnit::pluck('name'))
            ->unique(fn ($n) => GroupUnit::normalize($n))
            ->sortByDesc(fn ($n) => mb_strlen($n));

        $unit = $candidates->first(fn ($n) => str_starts_with($name, GroupUnit::normalize($n) . ' '));
        if ($unit === null) {
            throw new RuntimeException('No sé de qué unidad es "' . basename($file) . '": el nombre debe empezar con la unidad (p. ej. "MDI Objetivos KPIs…"), o usa --unidad=.');
        }

        return $unit;
    }

    /**
     * Lee la hoja "Objetivos KPIs metas mensuales".
     *
     * @return array{year: int, rows: array<int, array>, skipped: int, warnings: array<int, string>}
     */
    public function read(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $book   = $reader->load($path);

        $sheet = collect($book->getAllSheets())->first(fn (Worksheet $s) => str_starts_with(GroupUnit::normalize($s->getTitle()), self::SHEET));
        if (! $sheet) {
            throw new RuntimeException(basename($path) . ': no tiene la hoja "Objetivos KPIs metas mensuales".');
        }

        [$headerRow, $cols, $year] = $this->header($sheet, basename($path));

        $rows      = [];
        $warnings  = [];
        $numbers   = [];
        $skipped   = 0;
        $objective = null;
        $lastRow   = $sheet->getHighestDataRow();

        for ($r = $headerRow + 1; $r <= $lastRow; $r++) {
            $text = fn (?int $col) => $col === null ? null : self::clean($this->value($sheet->getCell([$col, $r])));

            // El objetivo vale para las filas de abajo hasta que cambie (celdas combinadas, filas de sección)
            $obj = $text($cols['objective'] ?? null);
            if ($obj !== null) {
                $objective = preg_replace('/^\d+\.\s*/u', '', $obj);
            }

            $name   = $text($cols['kpi']);
            $number = $this->number($this->value($sheet->getCell([$cols['number'], $r])));
            if ($name === null || $number === null) {
                // Fila de objetivo, renglón vacío o la leyenda de colores al final
                if ($name !== null) {
                    $skipped++;
                }
                continue;
            }

            if (isset($numbers[$number])) {
                $warnings[] = "el # {$number} está repetido (filas {$numbers[$number]} y {$r}).";
            }
            $numbers[$number] = $r;

            $months = [];
            foreach ($cols['months'] as $m => $col) {
                $months[$m] = $this->cell($sheet->getCell([$col, $r]));
            }
            $annual = $this->cell($sheet->getCell([$cols['annual'], $r]));
            $base   = isset($cols['base']) ? $this->cell($sheet->getCell([$cols['base'], $r]), false) : ['value' => null, 'text' => null, 'pending' => false];
            $unit   = $text($cols['unit'] ?? null);

            [$direction, $known] = $this->direction($text($cols['direction'] ?? null));
            if (! $known) {
                $warnings[] = "# {$number} ({$name}): sin sentido (↑ / ↓), se toma \"más es mejor\".";
            }

            $values    = collect($months)->pluck('value')->push($annual['value'])->filter(fn ($v) => $v !== null);
            $isPercent = str_contains((string) $unit, '%')
                || (str_starts_with(GroupUnit::normalize($unit), 'calificacion') && $values->isNotEmpty() && $values->every(fn ($v) => abs($v) <= 1.5));
            if ($isPercent && $values->contains(fn ($v) => abs($v) > 1.5)) {
                $warnings[] = "# {$number} ({$name}): es % pero trae valores mayores a 150 %; los % deben venir como fracción (0.95 = 95 %).";
            }

            $rows[] = [
                'number'     => $number,
                'objective'  => $objective !== null ? mb_substr($objective, 0, 255) : null,
                'name'       => $name,
                'origin'     => self::short($text($cols['origin'] ?? null)),
                'strategic'  => self::short($text($cols['strategic'] ?? null)),
                'unit'       => self::short($unit),
                'direction'  => $direction,
                'is_percent' => $isPercent,
                'base'       => $base,
                'annual'     => $annual,
                'months'     => $months,
                'source'     => $text($cols['source'] ?? null),
            ];
        }

        return ['year' => $year, 'rows' => $rows, 'skipped' => $skipped, 'warnings' => $warnings];
    }

    /** @return array{0: int, 1: array, 2: int} fila del encabezado, columnas (base 1) y año de la meta */
    private function header(Worksheet $sheet, string $file): array
    {
        $lastCol = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        for ($r = 1; $r <= 15; $r++) {
            $cols = ['months' => []];
            $year = null;
            for ($c = 1; $c <= $lastCol; $c++) {
                $label = GroupUnit::normalize($this->value($sheet->getCell([$c, $r])));
                if ($label === '') {
                    continue;
                }
                $month = array_search(mb_substr($label, 0, 3), self::MONTHS, true);
                match (true) {
                    $label === 'objetivo'                                      => $cols['objective'] ??= $c,
                    $label === '#' || $label === 'no' || $label === 'no.'      => $cols['number'] ??= $c,
                    $label === 'kpi'                                           => $cols['kpi'] ??= $c,
                    str_starts_with($label, 'origen')                          => $cols['origin'] ??= $c,
                    str_contains($label, 'plan estrategico')                   => $cols['strategic'] ??= $c,
                    $label === 'unidad'                                        => $cols['unit'] ??= $c,
                    $label === 'sentido'                                       => $cols['direction'] ??= $c,
                    str_starts_with($label, 'base')                            => $cols['base'] ??= $c,
                    str_starts_with($label, 'fuente')                          => $cols['source'] ??= $c,
                    (bool) preg_match('/^meta (\d{4})$/', $label, $m)          => [$cols['annual'], $year] = [$c, (int) $m[1]],
                    $month !== false && preg_match('/^[a-z]{3}(-\d{2})?$/', $label) === 1 => $cols['months'][$month + 1] ??= $c,
                    default                                                    => null,
                };
            }

            if (isset($cols['kpi'])) {
                $missing = array_filter([
                    '#'          => isset($cols['number']),
                    'Meta AAAA'  => isset($cols['annual']),
                    'los 12 meses (Ene … Dic)' => count($cols['months']) === 12,
                ], fn ($ok) => ! $ok);
                if ($missing) {
                    throw new RuntimeException("{$file}: al encabezado (fila {$r}) le falta " . implode(', ', array_keys($missing)) . '.');
                }

                return [$r, $cols, $year];
            }
        }

        throw new RuntimeException("{$file}: no encontré el encabezado (Objetivo, #, KPI, …, Meta AAAA) en las primeras 15 filas.");
    }

    /**
     * Valor de una celda de meta: número, texto (si no es guion) y si está por definir o confirmar.
     *
     * @return array{value: ?float, text: ?string, pending: bool}
     */
    private function cell(Cell $cell, bool $checkPending = true): array
    {
        $raw   = $this->value($cell);
        $value = null;
        $text  = null;

        if (is_int($raw) || is_float($raw)) {
            $value = (float) $raw;
        } elseif (($clean = self::clean($raw)) !== null && ! in_array(mb_strtolower($clean), self::DASH, true)) {
            $plain = str_replace([',', '$', ' '], '', $clean);
            is_numeric($plain) ? $value = (float) $plain : $text = mb_substr($clean, 0, 255);
        }

        $pending = $checkPending && (
            $this->isYellow($cell)
            || ($text !== null && preg_match('/por definir|por confirmar|pendiente/iu', $text) === 1)
        );

        return ['value' => $value, 'text' => $text, 'pending' => $pending];
    }

    /** Valor guardado de la celda; en fórmulas, el último que calculó Excel (pueden ligar a otras hojas o archivos). */
    private function value(Cell $cell): mixed
    {
        if ($cell->isFormula()) {
            $cached = $cell->getOldCalculatedValue();
            if ($cached !== null) {
                return $cached;
            }
            try {
                return $cell->getCalculatedValue();
            } catch (Throwable) {
                return null;
            }
        }

        $value = $cell->getValue();

        return $value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText ? $value->getPlainText() : $value;
    }

    private function isYellow(Cell $cell): bool
    {
        $fill = $cell->getStyle()->getFill();

        return $fill->getFillType() === Fill::FILL_SOLID
            && in_array(strtoupper($fill->getStartColor()->getRGB()), self::YELLOW, true);
    }

    /** "1.1", 1.1, 3 → "1.1", "1.1", "3"; vacío → null */
    private function number(mixed $raw): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            return rtrim(rtrim(number_format((float) $raw, 4, '.', ''), '0'), '.');
        }
        $text = self::clean($raw);

        return $text === null || in_array($text, self::DASH, true) ? null : mb_substr($text, 0, 20);
    }

    /** @return array{0: string, 1: bool} up/down y si se reconoció */
    private function direction(?string $text): array
    {
        $t = GroupUnit::normalize($text);
        if ($text !== null && (str_contains($text, '↓') || str_contains($text, '≤') || str_starts_with($t, 'menor') || str_starts_with($t, 'bajar'))) {
            return ['down', true];
        }
        if ($text !== null && (str_contains($text, '↑') || str_contains($text, '≥') || str_starts_with($t, 'mayor') || str_starts_with($t, 'subir'))) {
            return ['up', true];
        }

        return ['up', false];
    }

    private static function clean(mixed $value): ?string
    {
        if ($value === null || is_bool($value)) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', (string) $value));

        return $text === '' ? null : $text;
    }

    private static function short(?string $text): ?string
    {
        return $text === null ? null : mb_substr($text, 0, 60);
    }
}
