<?php

namespace App\Console\Commands;

use App\Models\ClaraAccount;
use App\Models\ClaraTransaction;
use App\Services\Clara\ClaraApiException;
use App\Services\Clara\ClaraClient;
use App\Services\Clara\ClaraInvoiceFetcher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * PRUEBA (1 llamada + token si venció): pide UNA página de la lista de facturas de una empresa
 * (GET /api/v3/invoices, hasta 100) para decidir si los folios se pueden traer de 100 en 100 en
 * lugar de 1 llamada por compra. No guarda nada. Revisa:
 *   1. Si cada factura trae algún campo que diga a qué transacción pertenece.
 *   2. Si no, cuántas facturas se pueden emparejar con una compra pendiente de folio por monto
 *      total exacto + fecha (la factura emitida entre la compra y N días después), sin ambigüedad.
 *
 *   php artisan clara:invoices-list IBPME
 *   php artisan clara:invoices-list IBPME --desde=2026-11-10 --dias=45
 */
class ClaraInvoicesList extends Command
{
    protected $signature = 'clara:invoices-list
                            {account : id o nombre de clara_accounts}
                            {--desde= : Fecha de factura inicial (por defecto, la compra pendiente más vieja menos 3 días)}
                            {--hasta= : Fecha de factura final (por defecto, hoy)}
                            {--dias=45 : Días máximos entre la compra y la fecha de la factura para emparejar}';

    protected $description = 'Prueba la lista de facturas de Clara (1 llamada): ¿trae el ID de la transacción o se puede emparejar?';

    public function handle(ClaraInvoiceFetcher $fetcher): int
    {
        $arg = $this->argument('account');
        $account = ClaraAccount::where(is_numeric($arg) ? 'id' : 'name', $arg)->first();
        if (! $account) {
            $this->error("No encontré la cuenta \"$arg\".");

            return self::FAILURE;
        }

        $pending = ClaraTransaction::where('clara_account_id', $account->id)
            ->where('has_invoice', true)->whereNull('invoice_uuid')
            ->get(['id', 'uuid', 'operation_date', 'amount_mxn', 'merchant_name']);

        $today = CarbonImmutable::now(config('services.clara.timezone', 'America/Mexico_City'));
        $from = $this->option('desde') ?: ($pending->min('operation_date')?->subDays(3)->toDateString() ?? $today->subDays(30)->toDateString());
        $to = $this->option('hasta') ?: $today->toDateString();

        $client = new ClaraClient($account);
        try {
            $page = $client->invoices([
                'page' => 0, 'size' => 100,
                'documentDateRangeStart' => $from, 'documentDateRangeEnd' => $to,
            ]);
        } catch (ClaraApiException $e) {
            $this->error($e->getMessage());
            $this->line("Llamadas usadas: {$client->calls}");

            return self::FAILURE;
        }

        $items = $page['content'] ?? [];
        $this->info("{$account->name} · facturas del $from al $to: " . ($page['totalElements'] ?? count($items))
            . ' en total, ' . ($page['totalPages'] ?? 1) . ' página(s) de 100. Esta página trae ' . count($items) . '.');
        $this->line('Compras pendientes de folio: ' . $pending->count());

        if ($items === []) {
            $this->warn('Clara no regresó facturas en ese rango.');
            $this->line("Llamadas usadas: {$client->calls}");

            return self::SUCCESS;
        }

        // 1. ¿Algún campo que apunte a la transacción?
        $keys = [];
        $walk = function (array $node, string $prefix) use (&$walk, &$keys) {
            foreach ($node as $key => $value) {
                $path = $prefix === '' ? (string) $key : "$prefix.$key";
                is_array($value) && ! array_is_list($value) ? $walk($value, $path) : $keys[$path] = true;
            }
        };
        foreach ($items as $item) {
            $walk($item, '');
        }
        $linkKeys = array_values(array_filter(array_keys($keys), fn ($k) => preg_match('/transaction|movement|charge|card/i', $k)));

        $this->newLine();
        $this->line('Campos de cada factura: ' . implode(', ', array_keys($keys)));
        $linkKeys
            ? $this->info('✔ Trae campos que apuntan a la transacción: ' . implode(', ', $linkKeys))
            : $this->warn('✘ Ninguna factura trae el ID de la transacción.');

        // Si trae el ID, cuántas facturas corresponden a compras pendientes.
        if ($linkKeys) {
            $pendingUuids = $pending->pluck('uuid')->map(fn ($u) => strtolower($u))->flip();
            $direct = collect($items)->filter(fn ($i) => isset($pendingUuids[strtolower((string) data_get($i, $linkKeys[0]))]))->count();
            $this->line("Facturas de esta página que corresponden a compras pendientes (por ID): $direct");
        }

        // 2. Plan B: emparejar por monto total exacto + fecha.
        $days = max(0, (int) $this->option('dias'));
        $unique = $ambiguous = $none = 0;
        $examples = [];
        foreach ($items as $item) {
            $total = round((float) data_get($item, 'amount.total', 0), 2);
            $date = data_get($item, 'documentDate');
            if (! $date || $total <= 0) {
                $none++;
                continue;
            }
            $invoiceDate = CarbonImmutable::parse(substr($date, 0, 10));
            $candidates = $pending->filter(fn ($t) => $t->operation_date
                && round((float) $t->amount_mxn, 2) === $total
                && $t->operation_date->lte($invoiceDate->addDay())
                && $t->operation_date->gte($invoiceDate->subDays($days)));

            match ($candidates->count()) {
                0 => $none++,
                1 => $unique++,
                default => $ambiguous++,
            };
            if ($candidates->count() === 1 && count($examples) < 5) {
                $t = $candidates->first();
                $examples[] = [$fetcher->folio([$item]) ?? '—', '$' . number_format($total, 2), substr($date, 0, 10), $t->operation_date->format('Y-m-d'), $t->merchant_name];
            }
        }

        $this->newLine();
        $this->line("Emparejar por monto exacto + fecha (factura hasta $days días después de la compra):");
        $this->table(['Resultado', 'Facturas'], [
            ['Una sola compra posible (se puede ligar)', $unique],
            ['Varias compras posibles (ambiguo)', $ambiguous],
            ['Ninguna compra pendiente coincide', $none],
        ]);
        if ($examples) {
            $this->table(['Folio', 'Monto', 'Fecha factura', 'Fecha compra', 'Comercio'], $examples);
        }

        $this->line('Primera factura tal como la manda Clara:');
        $this->line(json_encode($items[0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->line("Llamadas usadas: {$client->calls}");

        return self::SUCCESS;
    }
}
