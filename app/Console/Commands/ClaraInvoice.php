<?php

namespace App\Console\Commands;

use App\Models\ClaraTransaction;
use App\Services\Clara\ClaraApiException;
use App\Services\Clara\ClaraClient;
use App\Services\Clara\ClaraInvoiceFetcher;
use Illuminate\Console\Command;

/**
 * Prueba la consulta de facturas de UNA transacción (1 llamada, más el token si no está en caché).
 * Muestra el folio que se extrajo, lo compara con el que ya teníamos (del Excel) y enseña la
 * respuesta de Clara. Sin --save no guarda nada.
 *
 *   php artisan clara:invoice 7cb3cdd5-b9cc-4252-9fc8-cf3913d1c919
 *   php artisan clara:invoice 7cb3cdd5-… --save
 */
class ClaraInvoice extends Command
{
    protected $signature = 'clara:invoice
                            {transaction : uuid de la transacción (columna uuid de clara_transactions)}
                            {--save : Guarda el folio y la respuesta en la transacción}';

    protected $description = 'Consulta en Clara las facturas de una transacción (prueba del folio fiscal; 1 llamada)';

    public function handle(ClaraInvoiceFetcher $fetcher): int
    {
        $transaction = ClaraTransaction::with('account')->where('uuid', strtolower($this->argument('transaction')))->first();
        if (! $transaction) {
            $this->error('No encontré esa transacción en clara_transactions.');

            return self::FAILURE;
        }

        $client = new ClaraClient($transaction->account);

        try {
            $response = $client->transactionInvoices($transaction->uuid);
        } catch (ClaraApiException $e) {
            $this->error($e->getMessage());
            $this->line("Llamadas usadas: {$client->calls}");

            return self::FAILURE;
        }

        $folio = $fetcher->folio($response['invoices'] ?? $response['content'] ?? $response);
        $known = $transaction->invoice_uuid ? strtoupper($transaction->invoice_uuid) : null;

        $this->table(['Dato', 'Valor'], [
            ['Cuenta', $transaction->account->name],
            ['Compra', $transaction->operation_date?->format('d/m/Y') . ' · ' . $transaction->merchant_name . ' · $' . number_format((float) $transaction->amount_mxn, 2)],
            ['Folio que ya teníamos', $known ?? '—'],
            ['Folio extraído de Clara', $folio ?? 'no encontré un campo con forma de folio'],
            ['¿Coinciden?', $known && $folio ? ($known === $folio ? 'Sí' : 'NO') : '—'],
        ]);

        $this->line('Respuesta de Clara:');
        $this->line(json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->line("Llamadas usadas: {$client->calls}");

        if ($this->option('save')) {
            $transaction->forceFill([
                'invoice_checked_at' => now(),
                'invoice_payload'    => $response,
                'invoice_uuid'       => $folio ?? $transaction->invoice_uuid,
            ])->save();
            $this->info('Guardado.');
        }

        return self::SUCCESS;
    }
}
