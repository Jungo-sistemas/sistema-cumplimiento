<?php

namespace App\Support;

use DOMElement;
use Generator;
use InvalidArgumentException;
use XMLReader;
use ZipArchive;

/**
 * Lee la primera hoja de un .xlsx fila por fila (XMLReader sobre el zip), sin cargar el libro
 * entero en memoria: un reporte de 15 mil filas × 31 columnas con PhpSpreadsheet ocupa cientos
 * de MB. Pareja de App\Support\StreamingXlsxWriter.
 *
 * Cada fila sale como [índice de columna (A = 0) => valor]; las celdas vacías no vienen. Los
 * valores son texto o número tal como los guarda Excel: las fechas llegan como número de serie
 * (ver excelDate()).
 */
final class StreamingXlsxReader
{
    /** @return Generator<int, array<int, string|int|float|bool|null>> */
    public static function rows(string $path): Generator
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('No se pudo abrir el archivo: ¿es un Excel (.xlsx) válido?');
        }
        $sheet = self::firstSheetPath($zip);
        $zip->close();

        $shared = self::sharedStrings($path);

        $reader = new XMLReader();
        if (! $reader->open('zip://' . $path . '#' . $sheet)) {
            throw new InvalidArgumentException('No se pudo leer la hoja del archivo de Excel.');
        }

        $row = null;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row') {
                yield $row ?? [];
                $row = null;
                continue;
            }

            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            if ($reader->localName === 'row') {
                $row = [];
                if ($reader->isEmptyElement) {
                    yield [];
                    $row = null;
                }
                continue;
            }

            if ($reader->localName === 'c' && $row !== null) {
                $column = self::columnIndex((string) $reader->getAttribute('r'));
                $type = $reader->getAttribute('t');
                $node = $reader->expand();

                if ($node instanceof DOMElement && $column !== null) {
                    $row[$column] = self::cellValue($node, $type, $shared);
                }
            }
        }

        $reader->close();
    }

    /** Número de serie de Excel (días desde 1900) a 'Y-m-d'; también acepta texto de fecha. */
    public static function excelDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return gmdate('Y-m-d', (int) round(((float) $value - 25569) * 86400));
        }

        $time = strtotime((string) $value);

        return $time ? date('Y-m-d', $time) : null;
    }

    private static function cellValue(DOMElement $cell, ?string $type, array $shared): string|int|float|bool|null
    {
        if ($type === 'inlineStr') {
            $text = '';
            foreach ($cell->getElementsByTagName('t') as $t) {
                $text .= $t->textContent;
            }

            return $text;
        }

        $v = $cell->getElementsByTagName('v')->item(0)?->textContent;
        if ($v === null) {
            return null;
        }

        return match ($type) {
            's'     => $shared[(int) $v] ?? '',
            'b'     => $v === '1',
            'e'     => null,
            'str'   => $v,
            default => is_numeric($v) ? $v + 0 : $v,
        };
    }

    /** Cadenas compartidas (xl/sharedStrings.xml), en orden. */
    private static function sharedStrings(string $path): array
    {
        $strings = [];
        $reader = new XMLReader();

        if (! @$reader->open('zip://' . $path . '#xl/sharedStrings.xml')) {
            return $strings;
        }

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $node = $reader->expand();
                $text = '';
                if ($node instanceof DOMElement) {
                    foreach ($node->getElementsByTagName('t') as $t) {
                        // Las lecturas fonéticas (rPh) no son parte del texto.
                        if ($t->parentNode?->localName !== 'rPh') {
                            $text .= $t->textContent;
                        }
                    }
                }
                // Sin next(): read() sigue dentro del <si> (sus <t> no son <si>) y no se salta al siguiente.
                $strings[] = $text;
            }
        }

        $reader->close();

        return $strings;
    }

    /** Ruta en el zip de la primera hoja del libro (workbook.xml + sus relaciones). */
    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        $rels = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');

        if (preg_match('/<sheet\b[^>]*\br:id="([^"]+)"/', $workbook, $sheet)
            && preg_match_all('/<Relationship\b[^>]*>/', $rels, $relationships)) {
            foreach ($relationships[0] as $relationship) {
                if (str_contains($relationship, 'Id="' . $sheet[1] . '"')
                    && preg_match('/\bTarget="([^"]+)"/', $relationship, $target)) {
                    $path = ltrim($target[1], '/');

                    return str_starts_with($path, 'xl/') ? $path : 'xl/' . $path;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** "AB12" → 27. */
    private static function columnIndex(string $reference): ?int
    {
        if (! preg_match('/^([A-Z]+)/', $reference, $m)) {
            return null;
        }

        $index = 0;
        foreach (str_split($m[1]) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }
}
