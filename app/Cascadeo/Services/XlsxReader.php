<?php

namespace App\Cascadeo\Services;

use RuntimeException;
use ZipArchive;

/**
 * Lector mínimo de .xlsx (primera hoja, solo valores) para los reportes de Finanzas del
 * Cascadeo. Un .xlsx es un zip con XML: basta leer las cadenas compartidas y la hoja. Evita
 * agregar una dependencia al proyecto para leer tablas simples.
 */
final class XlsxReader
{
    /**
     * @return array<int, array<int, string|float|null>> renglones (desde 0) con sus celdas por columna (desde 0)
     */
    public static function rows(string $path, ?string $sheetName = null): array
    {
        [$zip, $copy] = self::open($path);

        $shared = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            foreach (simplexml_load_string($xml)->si as $si) {
                // Texto simple (<t>) o con formato (<r><t>…</t></r>)
                $shared[] = isset($si->t) ? (string) $si->t : implode('', array_map('strval', $si->xpath('.//*[local-name()="t"]')));
            }
        }

        $sheetPath = self::sheetPath($zip, $sheetName);
        if ($sheetPath === null) {
            $zip->close();
            throw new RuntimeException("El Excel no tiene la hoja \"{$sheetName}\": {$path}");
        }
        $sheet     = $zip->getFromName($sheetPath);
        $zip->close();
        if ($copy) {
            @unlink($copy);
        }

        if ($sheet === false) {
            throw new RuntimeException("El Excel no tiene hojas: {$path}");
        }

        $rows = [];
        foreach (simplexml_load_string($sheet)->sheetData->row as $row) {
            $r     = (int) $row['r'] - 1;
            $cells = [];
            foreach ($row->c as $c) {
                $col  = self::column((string) $c['r']);
                $type = (string) $c['t'];
                $cells[$col] = match ($type) {
                    's'         => $shared[(int) $c->v] ?? null,
                    'inlineStr' => (string) ($c->is->t ?? ''),
                    'str', 'b'  => (string) $c->v,
                    default     => isset($c->v) && (string) $c->v !== '' ? (float) $c->v : null,
                };
            }
            $rows[$r] = $cells;
        }
        ksort($rows);

        return array_values($rows);
    }

    /** @return array<int, string> nombres de las hojas, en orden */
    public static function sheetNames(string $path): array
    {
        [$zip, $copy] = self::open($path);
        $workbook = $zip->getFromName('xl/workbook.xml');
        $zip->close();
        if ($copy) {
            @unlink($copy);
        }

        if (! $workbook) {
            return [];
        }
        $wb = simplexml_load_string($workbook);
        $wb->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return array_map(fn ($s) => (string) $s['name'], $wb->xpath('//m:sheets/m:sheet'));
    }

    /** @return array{0: ZipArchive, 1: ?string} el zip abierto y, si se usó, la copia temporal que hay que borrar */
    private static function open(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) === true) {
            return [$zip, null];
        }

        // Abierto en Excel (Windows lo bloquea): se lee una copia temporal.
        $copy = tempnam(sys_get_temp_dir(), 'xlsx');
        if (! @copy($path, $copy) || $zip->open($copy) !== true) {
            @unlink($copy);
            throw new RuntimeException("No se puede abrir el Excel: {$path}");
        }

        return [$zip, $copy];
    }

    /** Ruta de la hoja con ese nombre (o la primera si no se pide nombre). null = no existe. */
    private static function sheetPath(ZipArchive $zip, ?string $name): ?string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels     = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbook && $rels) {
            $wb  = simplexml_load_string($workbook);
            $wb->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $sheets = $wb->xpath('//m:sheets/m:sheet');
            $first  = $name === null
                ? ($sheets[0] ?? null)
                : (collect($sheets)->first(fn ($s) => self::key($s['name']) === self::key($name)));
            if ($name !== null && ! $first) {
                return null;
            }
            if ($first) {
                $rid = (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach (simplexml_load_string($rels)->Relationship as $rel) {
                    if ((string) $rel['Id'] === $rid) {
                        $target = ltrim((string) $rel['Target'], '/');
                        return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** "C12" → 2 */
    private static function column(string $ref): int
    {
        $letters = preg_replace('/\d+/', '', $ref);
        $n       = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    /** Número de una celda: los reportes traen "-" o texto en celdas vacías. */
    public static function num(mixed $v): float
    {
        return is_numeric($v) ? (float) $v : 0.0;
    }

    /** Nombre de filial normalizado para cruzar reportes con el cubo ("Cd Valles" = "CD VALLES"). */
    public static function key(mixed $v): string
    {
        return preg_replace('/\s+/', ' ', mb_strtoupper(trim((string) $v)));
    }
}
