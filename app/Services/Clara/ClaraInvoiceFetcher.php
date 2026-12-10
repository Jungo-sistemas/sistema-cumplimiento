<?php

namespace App\Services\Clara;

use App\Models\ClaraAccount;
use App\Models\ClaraTransaction;

/**
 * Trae el folio fiscal (UUID del CFDI) de las transacciones que Clara marca con factura.
 *
 * Se usa GET /api/v3/transactions/{uuid}/invoices, una llamada por transacción: es la única
 * consulta que dice con certeza a qué compra pertenece cada factura (la lista general de
 * /api/v3/invoices filtra por fecha de la factura, y una factura subida un mes después de la
 * compra quedaría fuera de la ventana).
 *
 * Para cuidar las llamadas del plan:
 *   - Solo se consultan transacciones con has_invoice = true y sin folio que no se han consultado
 *     o que Clara modificó después de la última consulta. El histórico entra gratis con el Excel.
 *   - Un tope por actualización (services.clara.invoice_lookups, 0 = apagado); lo que falte se
 *     completa en las siguientes actualizaciones, empezando por lo más reciente.
 *   - Si Clara limita las llamadas, se detiene y sigue al día siguiente.
 */
class ClaraInvoiceFetcher
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** Nombres en los que puede venir el folio fiscal, del más al menos específico. */
    private const FOLIO_KEYS = ['invoiceid', 'foliofiscal', 'fiscalfolio', 'fiscaluuid', 'uuidfiscal', 'cfdiuuid', 'satuuid', 'invoiceuuid', 'uuid'];

    /** Transacciones de la cuenta a las que les falta el folio (las más recientes primero). */
    public function pending(ClaraAccount $account, int $limit)
    {
        return ClaraTransaction::where('clara_account_id', $account->getKey())
            ->where('has_invoice', true)
            ->whereNull('invoice_uuid')
            // Nunca consultada, o Clara la actualizó después de la última consulta (p. ej. la
            // factura se subió o se validó después): vale la pena volver a preguntar.
            ->where(fn ($q) => $q->whereNull('invoice_checked_at')
                ->orWhereRaw('last_update_date > DATE(invoice_checked_at)'))
            ->orderByDesc('operation_date')
            ->limit($limit)
            ->get(['id', 'uuid']);
    }

    /**
     * Consulta las pendientes con el cliente de la actualización en curso (las llamadas quedan en
     * la misma bitácora). Regresa cuántos folios encontró.
     */
    public function fetchPending(ClaraClient $client, ClaraAccount $account): int
    {
        $limit = (int) config('services.clara.invoice_lookups', 25);
        if ($limit <= 0) {
            return 0;
        }

        $found = 0;
        foreach ($this->pending($account, $limit) as $transaction) {
            try {
                $found += $this->fetch($client, $transaction) ? 1 : 0;
            } catch (ClaraApiException $e) {
                // Sin facturas para esa compra: se marca para no volver a gastar la llamada.
                if ($e->status === 404) {
                    $transaction->forceFill(['invoice_checked_at' => now()])->save();
                    continue;
                }

                break; // ráfaga agotada, credenciales, red…: se reintenta en la siguiente actualización
            }
        }

        return $found;
    }

    /** Consulta una transacción y guarda lo que regrese Clara. true si trajo folio. */
    public function fetch(ClaraClient $client, ClaraTransaction $transaction): bool
    {
        $response = $client->transactionInvoices($transaction->uuid);
        $folio = $this->folio($response['invoices'] ?? $response['content'] ?? $response);

        $transaction->forceFill([
            'invoice_checked_at' => now(),
            'invoice_payload'    => $response,
            'invoice_uuid'       => $folio ?? $transaction->invoice_uuid,
        ])->save();

        return $folio !== null;
    }

    /**
     * Busca el folio fiscal en la respuesta. Probado 9-dic-2026 (Migar): viene en
     * invoices[].invoiceId (documentUuid es un id interno de Clara y se ignora). Se aceptan otros
     * nombres por si Clara lo cambia, siempre con forma de UUID. Con varias facturas se guarda la
     * marcada isSelectedInvoice (la respuesta completa queda en invoice_payload).
     */
    public function folio(mixed $data): ?string
    {
        if (! is_array($data)) {
            return null;
        }

        // Con varias facturas, primero la que Clara marca como vigente (isSelectedInvoice).
        if (array_is_list($data)) {
            usort($data, fn ($a, $b) => (int) (bool) data_get($b, 'isSelectedInvoice') <=> (int) (bool) data_get($a, 'isSelectedInvoice'));
        }

        $candidates = [];
        $walk = function (array $node) use (&$walk, &$candidates) {
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $walk($value);
                    continue;
                }

                $name = is_string($key) ? strtolower(str_replace(['_', '-'], '', $key)) : null;
                $priority = $name !== null ? array_search($name, self::FOLIO_KEYS, true) : false;
                if ($priority !== false && is_string($value) && preg_match(self::UUID, trim($value))) {
                    $candidates[] = [$priority, strtoupper(trim($value))];
                }
            }
        };
        $walk($data);

        if ($candidates === []) {
            return null;
        }

        usort($candidates, fn ($a, $b) => $a[0] <=> $b[0]);

        return $candidates[0][1];
    }
}
