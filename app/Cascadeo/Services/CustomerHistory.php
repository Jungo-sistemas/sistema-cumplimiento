<?php

namespace App\Cascadeo\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Historial de compras por cliente y mes (cascadeo_customer_months) para "litros de nuevos clientes".
 *
 * Regla provisional del piloto: un cliente es NUEVO en un mes si no compró en ninguno de los
 * LOOKBACK_MONTHS meses anteriores en la misma empresa. Por eso el cálculo exige tener esos
 * meses completos en el historial; si falta alguno, no se calcula (daría clientes "nuevos" que
 * en realidad ya compraban).
 */
class CustomerHistory
{
    public const LOOKBACK_MONTHS = 6;

    private const TABLE = 'cascadeo_customer_months';

    /** customer_key que marca un mes como cargado (no es un cliente). */
    private const MONTH_MARKER = '*';

    /** @return array{0: int, 1: int}|null meses AAAAMM que cubre un cubo según su nombre (VentasSup_202601_202607_…) */
    public static function fileRange(string $path): ?array
    {
        if (! preg_match('/^VentasSup_(\d{6})(?:_(\d{6}))?_/i', basename($path), $m)) {
            return null;
        }

        return [(int) $m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : (int) $m[1]];
    }

    /** @return array<int, array{0: int, 1: int}> los LOOKBACK_MONTHS meses anteriores a year-month, del más antiguo al más reciente */
    public static function lookback(int $year, int $month): array
    {
        $months = [];
        for ($i = self::LOOKBACK_MONTHS; $i >= 1; $i--) {
            $t        = mktime(0, 0, 0, $month - $i, 1, $year);
            $months[] = [(int) date('Y', $t), (int) date('n', $t)];
        }

        return $months;
    }

    /** @return array<int, array{0: int, 1: int}> meses del lookback que la empresa aún no tiene en el historial */
    public function missingMonths(string $empresa, int $year, int $month): array
    {
        return array_values(array_filter(
            self::lookback($year, $month),
            fn ($ym) => ! DB::table(self::TABLE)->where('empresa', $empresa)->where('year', $ym[0])->where('month', $ym[1])->exists()
        ));
    }

    /**
     * Lee un cubo y devuelve los clientes con compra en cada mes que trae.
     *
     * @param array<int, string>|null $empresas solo estas empresas (null = todas)
     * @return array<string, array<string, array<string, true>>> "AAAA-M" => empresa => cliente => true
     */
    public function readFile(string $path, ?array $empresas = null): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el archivo: {$path}");
        }

        $handle = fopen($path, 'r');
        $header = preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($handle));
        $index  = array_flip(array_map('trim', str_getcsv(trim($header), ',', '"', '')));

        foreach (['%Key_FechaID', '%Key_Empresa', '%Key_Cliente', 'Venta Litros'] as $column) {
            if (! isset($index[$column])) {
                fclose($handle);
                throw new RuntimeException("El archivo no trae la columna {$column}: " . basename($path));
            }
        }

        [$cFecha, $cEmpresa, $cCliente, $cLitros] = [$index['%Key_FechaID'], $index['%Key_Empresa'], $index['%Key_Cliente'], $index['Venta Litros']];
        $months = [];

        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $cliente = trim($row[$cCliente] ?? '');
            $fecha   = trim($row[$cFecha] ?? '');

            if ($cliente === '' || strlen($fecha) !== 8 || (float) ($row[$cLitros] ?? 0) <= 0) {
                continue;
            }

            $empresa = trim($row[$cEmpresa] ?? '');
            if ($empresas !== null && ! in_array($empresa, $empresas, true)) {
                continue;
            }

            $months[(int) substr($fecha, 0, 4) . '-' . (int) substr($fecha, 4, 2)][$empresa][mb_strtoupper($cliente)] = true;
        }

        fclose($handle);

        return $months;
    }

    /**
     * Guarda los clientes de un mes de una empresa (reemplaza lo que hubiera de ese mes).
     *
     * @param array<string, true> $customers cliente => true
     */
    public function storeMonth(string $empresa, int $year, int $month, array $customers): void
    {
        DB::transaction(function () use ($empresa, $year, $month, $customers) {
            DB::table(self::TABLE)->where('empresa', $empresa)->where('year', $year)->where('month', $month)->delete();

            // MONTH_MARKER: marca de "mes cargado", para que un mes sin clientes no cuente como faltante.
            foreach (array_chunk(array_merge([self::MONTH_MARKER], array_map('strval', array_keys($customers))), 500) as $chunk) {
                DB::table(self::TABLE)->insert(array_map(fn ($customer) => [
                    'empresa' => $empresa, 'customer_key' => (string) $customer, 'year' => $year, 'month' => $month,
                ], $chunk));
            }
        });
    }

    /**
     * Clientes que entraron como nuevos en algún mes anterior del mismo año (enero a month − 1): un
     * cliente nuevo sigue contando como nuevo el resto del año. Un mes cuenta si su propio lookback
     * está completo en el historial (más los meses recién leídos de los cubos, $extra).
     *
     * @param array<string, array<string, true>> $extra "AAAA-M" => clientes, meses leídos que aún no se guardan
     * @return array<string, true>
     */
    public function acquiredThisYear(string $empresa, int $year, int $month, array $extra = []): array
    {
        if ($month <= 1) {
            return [];
        }

        // Meses necesarios: los 6 anteriores a enero y de enero a month − 1
        $sets = [];
        $rows = DB::table(self::TABLE)
            ->where('empresa', $empresa)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('year', $year - 1)->where('month', '>=', 7))
                ->orWhere(fn ($q) => $q->where('year', $year)->where('month', '<', $month)))
            ->get(['year', 'month', 'customer_key']);
        foreach ($rows as $r) {
            $set = &$sets["{$r->year}-{$r->month}"];
            $set ??= [];
            if ($r->customer_key !== self::MONTH_MARKER) {
                $set[$r->customer_key] = true;
            }
            unset($set);
        }
        foreach ($extra as $ym => $set) {
            $sets[$ym] = ($sets[$ym] ?? []) + $set;
        }

        $acquired = [];
        for ($m = 1; $m < $month; $m++) {
            $buyers = $sets["{$year}-{$m}"] ?? null;
            $prev   = [];
            $complete = $buyers !== null;
            foreach (self::lookback($year, $m) as [$y, $mm]) {
                if (! isset($sets["{$y}-{$mm}"])) {
                    $complete = false;
                    break;
                }
                $prev += $sets["{$y}-{$mm}"];
            }
            if ($complete) {
                $acquired += array_diff_key($buyers, $prev);
            }
        }

        return $acquired;
    }

    /** @return array<string, true> clientes de la empresa con compra en el lookback del mes */
    public function knownCustomers(string $empresa, int $year, int $month): array
    {
        $known = [];

        foreach (self::lookback($year, $month) as [$y, $m]) {
            foreach (DB::table(self::TABLE)->where('empresa', $empresa)->where('year', $y)->where('month', $m)->pluck('customer_key') as $customer) {
                $known[$customer] = true;
            }
        }

        return $known;
    }
}
