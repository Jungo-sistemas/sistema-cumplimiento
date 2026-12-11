<?php

namespace App\Http\Controllers;

use App\Models\ClaraSyncRun;
use App\Models\ClaraTransaction;
use App\Services\Clara\ClaraApiException;
use App\Services\Clara\ClaraClient;
use App\Services\Clara\ClaraInvoiceFetcher;
use App\Services\Clara\ClaraSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Tarjeta Clara › Buscar a mano el folio fiscal de UNA compra (1 llamada a Clara, más el token si
 * venció). Solo para compras más viejas que la ventana automática (services.clara.invoice_window_days,
 * 120 días): las de la ventana se buscan con la lista de facturas. Solo administradores; el tablero
 * pide confirmación antes.
 * La llamada queda en clara_sync_runs como type = manual (cuenta en el consumo del mes, pero no
 * como la actualización del día).
 */
class ClaraInvoiceController extends Controller
{
    public function store(Request $request, string $uuid, ClaraInvoiceFetcher $fetcher, ClaraSyncService $sync): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $uuid), 404);

        $transaction = ClaraTransaction::with('account')->where('uuid', strtolower($uuid))->firstOrFail();
        $account = $transaction->account;

        if ($transaction->invoice_uuid) {
            return back()->with('success', 'Esa compra ya tiene folio fiscal: ' . $transaction->invoice_uuid . '.');
        }
        // Las compras dentro de la ventana se resuelven solas con la lista de facturas (más barato).
        $cutoff = $fetcher->windowStart();
        if ($transaction->operation_date && $transaction->operation_date->toDateString() >= $cutoff->toDateString()) {
            return back()->with('error', 'Esa compra es posterior al ' . $cutoff->format('d/m/Y')
                . ': su folio se busca solo con la lista de facturas en la siguiente actualización de la empresa.');
        }
        if ($reason = $sync->blockedReason($account)) {
            return back()->with('error', "No se puede consultar Clara para {$account->name}: $reason");
        }

        $run = $account->syncRuns()->create([
            'type'         => ClaraSyncRun::TYPE_MANUAL,
            'synced_on'    => ClaraSyncService::today()->toDateString(),
            'status'       => ClaraSyncRun::STATUS_RUNNING,
            'triggered_by' => $request->user()->id,
            'started_at'   => now(),
        ]);
        $client = new ClaraClient($account);
        $label = trim(($transaction->merchant_name ?? 'la compra') . ' del ' . $transaction->operation_date?->format('d/m/Y'));

        try {
            $found = $fetcher->fetch($client, $transaction);
            $run->update(['status' => ClaraSyncRun::STATUS_OK, 'invoices_found' => $found ? 1 : 0]);
            $transaction->refresh();
            $message = $found
                ? "Folio de $label: {$transaction->invoice_uuid}."
                : "Clara respondió, pero no trae folio para $label.";
            $flash = $found ? 'success' : 'error';
        } catch (ClaraApiException $e) {
            if ($e->status === 404) {
                // Sin factura en Clara: se marca revisada para no volver a gastar la llamada sola.
                $transaction->forceFill(['invoice_checked_at' => now()])->save();
                $run->update(['status' => ClaraSyncRun::STATUS_OK]);
                $message = "Clara no tiene factura para $label.";
            } else {
                $run->update(['status' => ClaraSyncRun::STATUS_ERROR, 'error' => $e->getMessage()]);
                $message = 'No se pudo consultar Clara: ' . $e->getMessage();
            }
            $flash = 'error';
        } catch (\Throwable $e) {
            Log::error('Clara: falló la búsqueda manual de folio', ['transaction' => $transaction->uuid, 'exception' => $e]);
            $run->update(['status' => ClaraSyncRun::STATUS_ERROR, 'error' => Str::limit($e->getMessage(), 500)]);
            $message = 'Error inesperado al consultar Clara.';
            $flash = 'error';
        }

        $run->update(['api_calls' => $client->calls, ...$client->callColumns(), 'finished_at' => now()]);

        return back()->with($flash, $message . " Se usaron {$client->calls} " . ($client->calls === 1 ? 'llamada' : 'llamadas') . ' de la API.');
    }
}
