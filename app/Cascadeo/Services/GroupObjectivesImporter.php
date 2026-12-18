<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\GroupObjective;
use App\Cascadeo\Models\GroupUnit;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Throwable;

/**
 * Carga los objetivos de la vista de grupo desde el Excel "Hoshins": la hoja con las columnas
 * "Incluir en Cumple", "Unidad de Negocio", "Objetivo estratégico" y "Meta AAAA". Solo toma las
 * filas con "Si" en "Incluir en Cumple" y la meta del año pedido (las de los otros años se
 * ignoran). Cada carga reemplaza los objetivos de ese año: se puede volver a correr con el Excel
 * corregido. Las unidades se ligan a su empresa con cascadeo.grupo.unidades.
 */
class GroupObjectivesImporter
{
    /** Metas que en el Excel significan "sin meta". */
    private const NO_TARGET = ['', '-', '—', '–', 'n/a'];

    /**
     * @return array{units: array<int, array{name: string, company: ?string, objectives: int, without_target: int}>, skipped: int, warnings: array<int, string>}
     */
    public function import(string $path, int $year, bool $dryRun = false): array
    {
        ['rows' => $rows, 'skipped' => $skipped, 'warnings' => $warnings] = $this->read($path, $year);

        if ($rows === []) {
            throw new RuntimeException('El Excel no tiene objetivos marcados con "Si" en "Incluir en Cumple".');
        }

        $warnings = [...$warnings, ...$this->linkWarnings($rows)];

        $byUnit = collect($rows)->groupBy('unit');
        $summary = [];

        DB::beginTransaction();
        try {
            GroupObjective::where('year', $year)->delete();

            foreach ($byUnit as $name => $objectives) {
                [$companyId, $companyName, $warning] = $this->company($name);
                if ($warning) {
                    $warnings[] = $warning;
                }

                $unit = GroupUnit::updateOrCreate(['name' => $name], [
                    'company_id' => $companyId,
                    'sort_order' => $this->sortOrder($name, $byUnit->keys()->search($name)),
                ]);

                foreach ($objectives->values() as $i => $row) {
                    GroupObjective::create([
                        'group_unit_id' => $unit->id,
                        'year'          => $year,
                        'number'        => $row['number'],
                        'objective'     => $row['objective'],
                        'target'        => $row['target'],
                        'sort_order'    => $i + 1,
                    ]);
                }

                $summary[] = [
                    'name'           => $name,
                    'company'        => $companyName,
                    'objectives'     => $objectives->count(),
                    'without_target' => $objectives->whereNull('target')->count(),
                ];
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        usort($summary, fn ($a, $b) => $this->sortOrder($a['name'], 0) <=> $this->sortOrder($b['name'], 0));

        return ['units' => $summary, 'skipped' => $skipped, 'warnings' => $warnings];
    }

    /**
     * Filas del Excel que entran (Incluir en Cumple = Si), con su meta del año.
     *
     * @return array{rows: array<int, array{number: int, unit: string, objective: string, target: ?string}>, skipped: int, warnings: array<int, string>}
     */
    public function read(string $path, int $year): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("No existe el archivo {$path}.");
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $book = $reader->load($path);

        foreach ($book->getAllSheets() as $sheet) {
            $data = $sheet->toArray(null, true, false, false);
            [$headerRow, $columns] = $this->header($data, $year);
            if ($headerRow === null) {
                continue;
            }

            return $this->rows(array_slice($data, $headerRow + 1), $columns, $headerRow + 2);
        }

        throw new RuntimeException("No encontré una hoja con las columnas \"Incluir en Cumple\", \"Unidad de Negocio\", \"Objetivo estratégico\" y \"Meta {$year}\".");
    }

    /** @return array{0: ?int, 1: array<string, int>} fila del encabezado (índice 0) y columnas */
    private function header(array $data, int $year): array
    {
        $wanted = [
            'include'   => 'incluir en cumple',
            'unit'      => 'unidad de negocio',
            'objective' => 'objetivo estrategico',
            'target'    => "meta {$year}",
        ];

        foreach (array_slice($data, 0, 15, true) as $index => $row) {
            $labels  = array_map(fn ($v) => self::normalize($v), $row);
            $columns = [];
            foreach ($wanted as $key => $label) {
                $col = array_search($label, $labels, true);
                if ($col === false) {
                    continue 2;
                }
                $columns[$key] = $col;
            }
            $no = array_search('no', $labels, true);
            if ($no !== false) {
                $columns['number'] = $no;
            }

            return [$index, $columns];
        }

        return [null, []];
    }

    private function rows(array $data, array $columns, int $firstLine): array
    {
        $rows     = [];
        $skipped  = 0;
        $warnings = [];
        $numbers  = [];

        foreach ($data as $offset => $row) {
            $line = $firstLine + $offset;
            $unit = trim((string) ($row[$columns['unit']] ?? ''));
            if ($unit === '') {
                continue;
            }

            if (self::normalize($row[$columns['include']] ?? '') !== 'si') {
                $skipped++;
                continue;
            }

            $objective = trim((string) ($row[$columns['objective']] ?? ''));
            if ($objective === '') {
                $warnings[] = "Fila {$line} ({$unit}): sin objetivo estratégico, no se cargó.";
                continue;
            }

            $number = isset($columns['number']) && is_numeric($row[$columns['number']] ?? null)
                ? (int) $row[$columns['number']]
                : $line;
            if (isset($numbers[$number])) {
                throw new RuntimeException("El No. {$number} está repetido (filas {$numbers[$number]} y {$line}).");
            }
            $numbers[$number] = $line;

            $target = self::target($row[$columns['target']] ?? null);
            if ($target !== null && str_ends_with($target, ':')) {
                $warnings[] = "No. {$number} ({$unit}): la meta \"{$target}\" no trae valor.";
            }

            $rows[] = ['number' => $number, 'unit' => $unit, 'objective' => $objective, 'target' => $target];
        }

        return ['rows' => $rows, 'skipped' => $skipped, 'warnings' => $warnings];
    }

    /**
     * Revisa las ligas a KPIs (cascadeo.grupo.kpis): van por No. del Excel, así que si lo
     * renumeran un No. puede quedar en otra unidad o desaparecer.
     *
     * @return array<int, string>
     */
    private function linkWarnings(array $rows): array
    {
        $warnings = [];
        $byNumber = collect($rows)->keyBy('number');
        $keys     = \App\Cascadeo\Models\KpiDefinition::pluck('key')->all();

        foreach (config('cascadeo.grupo.kpis', []) as $unit => $links) {
            foreach ($links as $number => $kpis) {
                $row = $byNumber->get($number);
                if (! $row || self::normalize($row['unit']) !== self::normalize($unit)) {
                    $warnings[] = "Liga a KPI: el No. {$number} ya no es de {$unit} en este Excel; revisar cascadeo.grupo.kpis.";
                }
                foreach (array_diff($kpis, $keys) as $missing) {
                    $warnings[] = "Liga a KPI: no existe el KPI \"{$missing}\" (No. {$number} de {$unit}).";
                }
            }
        }

        return $warnings;
    }

    /** Meta en texto, sin espacios de más; null si viene vacía o con guion. */
    public static function target(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $lines = array_map(fn ($l) => trim(preg_replace('/[ \t]+/u', ' ', $l)), preg_split('/\R/u', (string) $value));
        $text  = trim(implode("\n", array_filter($lines, fn ($l) => $l !== '')));

        return in_array(mb_strtolower($text), self::NO_TARGET, true) ? null : $text;
    }

    /** @return array{0: ?int, 1: ?string, 2: ?string} id y nombre de la empresa, y aviso si no se ligó */
    private function company(string $unit): array
    {
        $map = collect(config('cascadeo.grupo.unidades', []));
        $key = $map->keys()->first(fn ($k) => self::normalize($k) === self::normalize($unit));

        if ($key === null) {
            return [null, null, "{$unit}: no está en cascadeo.grupo.unidades, queda sin empresa."];
        }
        if ($map[$key] === null) {
            return [null, null, null];
        }

        $company = Company::whereRaw('UPPER(name) = ?', [mb_strtoupper($map[$key])])->first();

        return $company
            ? [$company->id, $company->name, null]
            : [null, null, "{$unit}: no existe la empresa \"{$map[$key]}\", queda sin empresa."];
    }

    /** Orden de cascadeo.grupo.unidades; las que no están ahí, al final en el orden del Excel. */
    private function sortOrder(string $unit, int|false $appearance): int
    {
        $keys  = array_keys(config('cascadeo.grupo.unidades', []));
        $index = collect($keys)->search(fn ($k) => self::normalize($k) === self::normalize($unit));

        return $index !== false ? $index + 1 : 100 + (int) $appearance;
    }

    private static function normalize(mixed $value): string
    {
        return preg_replace('/\s+/u', ' ', trim(Str::ascii(mb_strtolower((string) $value))));
    }
}
