<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Carga metas y resultados del Cascadeo desde un CSV (la plantilla de captura manual o la
 * exportación de los cubos). Columnas obligatorias: tipo, anio, mes, nodo_id, kpi, valor;
 * opcional: corte. Las demás columnas (nombre del nodo, del KPI…) se ignoran.
 *
 *   tipo   meta | resultado
 *   corte  solo resultados: 1-6 = corte semanal acumulado; vacío o 0 = valor mensual
 *   valor  vacío = la fila se omite (plantilla sin llenar). Acepta "$", "%" y comas de miles.
 *
 * Todo o nada: si una sola fila tiene error no se guarda ninguna, para que una plantilla a medias
 * no deje el mes mezclado. Un mes cerrado rechaza la captura manual, pero no la carga de cubos.
 * Cada carga queda en cascadeo_import_runs.
 */
class KpiCsvImporter
{
    private const REQUIRED = ['tipo', 'anio', 'mes', 'nodo_id', 'kpi', 'valor'];

    public function __construct(private KpiValueWriter $writer) {}

    /** Limita la carga a nodos de estas empresas (la pantalla pasa las del admin que sube el archivo). */
    public function onlyCompanies(array $companyIds): self
    {
        $this->writer->onlyCompanies($companyIds);

        return $this;
    }

    public function import(string $path, string $origin, ?User $user = null, bool $dryRun = false, ?string $fileName = null): KpiImportRun
    {
        if (! in_array($origin, [KpiTarget::ORIGIN_MANUAL, KpiTarget::ORIGIN_CUBO], true)) {
            throw new RuntimeException("Origen inválido: {$origin}");
        }

        $rows    = $this->readCsv($path);
        $errors  = [];
        $valid   = [];
        $skipped = 0;

        foreach ($rows as $line => $row) {
            if (trim((string) ($row['valor'] ?? '')) === '') {
                $skipped++;
                continue;
            }

            $rowErrors = [];
            $entry     = $this->parseRow($row, $origin, $rowErrors);

            foreach ($rowErrors as $message) {
                $errors[] = "Fila {$line}: {$message}";
            }

            if (! $rowErrors) {
                $valid[] = $entry;
            }
        }

        $run = KpiImportRun::create([
            'file_name'    => $fileName ?? basename($path),
            'origin'       => $origin,
            'user_id'      => $user?->id,
            'dry_run'      => $dryRun,
            'status'       => $errors ? 'failed' : 'ok',
            'rows_read'    => count($rows),
            'rows_skipped' => $skipped,
            'errors'       => $errors ?: null,
        ]);

        if (! $errors && ! $dryRun) {
            $this->writer->save($valid, $origin, $user, $run);
        }

        return $run->refresh();
    }

    /** @return array<int, array<string, string>> número de fila (como en Excel) => columnas */
    private function readCsv(string $path): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el archivo: {$path}");
        }

        $handle = fopen($path, 'r');
        $header = (string) fgets($handle);
        $header = preg_replace('/^\xEF\xBB\xBF/', '', $header); // BOM de Excel

        // Excel en español a veces guarda con ";" en lugar de ",".
        $delimiter = substr_count($header, ';') > substr_count($header, ',') ? ';' : ',';

        $columns = array_map(fn ($c) => $this->normalizeHeader($c), str_getcsv(trim($header), $delimiter, '"', ''));

        if ($missing = array_diff(self::REQUIRED, $columns)) {
            fclose($handle);
            throw new RuntimeException('Faltan columnas en el archivo: ' . implode(', ', $missing));
        }

        $rows = [];
        $line = 1;

        while (($values = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $line++;

            if (count(array_filter($values, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }

            $values      = array_pad(array_slice($values, 0, count($columns)), count($columns), '');
            $rows[$line] = array_combine($columns, array_map(fn ($v) => (string) $v, $values));
        }

        fclose($handle);

        return $rows;
    }

    private function normalizeHeader(string $column): string
    {
        $column = Str::lower(Str::ascii(trim($column)));

        return $column === 'ano' ? 'anio' : $column;
    }

    private function parseRow(array $row, string $origin, array &$errors): array
    {
        $type = Str::lower(trim($row['tipo']));
        if (! in_array($type, ['meta', 'resultado'], true)) {
            $errors[] = "tipo debe ser \"meta\" o \"resultado\" (llegó \"{$row['tipo']}\")";
        }

        $year  = filter_var(trim($row['anio']), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
        $month = filter_var(trim($row['mes']), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
        if ($year === false) {
            $errors[] = "anio inválido (\"{$row['anio']}\")";
        }
        if ($month === false) {
            $errors[] = "mes inválido (\"{$row['mes']}\"), debe ser 1-12";
        }

        $week   = KpiResult::WEEK_MONTHLY;
        $rawCut = trim($row['corte'] ?? '');
        if ($type === 'resultado' && $rawCut !== '') {
            $week = filter_var($rawCut, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 6]]);
            if ($week === false) {
                $errors[] = "corte inválido (\"{$rawCut}\"), debe ser 1-6 o vacío para valor mensual";
            }
        }

        $node = $this->writer->node(trim($row['nodo_id']));
        if (! $node) {
            $errors[] = "nodo_id \"{$row['nodo_id']}\" no existe, está inactivo o no pertenece a una empresa con el Cascadeo a tu cargo";
        }

        $key   = trim($row['kpi']);
        $defId = $this->writer->definitionId($key);
        if (! $defId) {
            $errors[] = "KPI \"{$key}\" no existe en el catálogo";
        } elseif ($node && ! $this->writer->catalogRow($node, $key)) {
            $errors[] = "el KPI \"{$key}\" no aplica al perfil de \"{$node->name}\"";
        }

        $value = KpiValueWriter::parseNumber($row['valor']);
        if ($value === null) {
            $errors[] = "valor no numérico (\"{$row['valor']}\")";
        }

        if ($origin === KpiTarget::ORIGIN_MANUAL && $node && $year !== false && $month !== false
            && $this->writer->isClosed($node->company_id, $year, $month)) {
            $errors[] = sprintf('el mes %02d/%d está cerrado; un admin debe reabrirlo para capturar', $month, $year);
        }

        return [
            'type'          => $type,
            'year'          => $year,
            'month'         => $month,
            'week'          => $week,
            'node_id'       => $node?->id,
            'definition_id' => $defId,
            'value'         => $value,
        ];
    }
}
