<?php

namespace App\Services\Clara;

use App\Models\ClaraAccount;
use App\Models\ClaraTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Trae el folio fiscal (UUID del CFDI) de las compras que Clara marca con factura.
 *
 * Pendiente de folio = has_invoice, sin folio y nunca revisada (o modificada por Clara después
 * de la última revisión). El histórico entra gratis con el Excel.
 *
 * Automático, al actualizar una empresa (fetchPending):
 *   1. LISTA de facturas, GET /api/v3/invoices, 100 por llamada. Aunque la documentación no lo
 *      dice, cada factura trae transaction.uuid (probado 10-dic-2026 con IBPME): se liga con
 *      certeza. Rango: desde la compra pendiente más vieja (menos 3 días) hasta hoy, nunca más
 *      atrás de services.clara.invoice_window_days (120).
 *   2. Máximo services.clara.invoice_pages (12) llamadas por actualización. Si el rango tiene más
 *      páginas, se guarda dónde quedó (clara_accounts.invoice_scan) y se sigue en la siguiente.
 *   3. Se deja de paginar en cuanto ya no queda ninguna compra pendiente en el rango.
 *   4. Si quedan menos compras pendientes que páginas por recorrer, sale más barato consultarlas
 *      una por una (GET /api/v3/transactions/{uuid}/invoices) y se hace eso.
 *   5. Revisión completa: las compras del rango que no aparecieron se marcan revisadas (solo se
 *      vuelven a buscar si Clara las modifica).
 *
 * Compras más viejas que la ventana: no entran en lo automático. Se buscan con el botón manual del
 * tablero (ClaraInvoiceController), 1 llamada por compra, con confirmación.
 * Si Clara limita las llamadas, se detiene y sigue en la siguiente actualización.
 */
class ClaraInvoiceFetcher
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** Nombres en los que puede venir el folio fiscal, del más al menos específico. */
    private const FOLIO_KEYS = ['invoiceid', 'foliofiscal', 'fiscalfolio', 'fiscaluuid', 'uuidfiscal', 'cfdiuuid', 'satuuid', 'invoiceuuid', 'uuid'];

    /** Compras de la cuenta a las que les falta el folio y vale la pena buscarlo. */
    public function pendingQuery(ClaraAccount $account): Builder
    {
        return ClaraTransaction::where('clara_account_id', $account->getKey())
            ->where('has_invoice', true)
            ->whereNull('invoice_uuid')
            // Nunca revisada, o Clara la actualizó después de la última revisión (p. ej. la
            // factura se subió o se validó después): vale la pena volver a buscar.
            ->where(fn ($q) => $q->whereNull('invoice_checked_at')
                ->orWhereRaw('last_update_date > DATE(invoice_checked_at)'));
    }

    /** Primer día que cubre lo automático (hoy menos services.clara.invoice_window_days). */
    public function windowStart(): CarbonImmutable
    {
        return ClaraSyncService::today()->subDays(max(1, (int) config('services.clara.invoice_window_days', 120)));
    }

    /** Folios de la actualización en curso (mismo cliente: las llamadas quedan en su bitácora). */
    public function fetchPending(ClaraClient $client, ClaraAccount $account): int
    {
        $budget = (int) config('services.clara.invoice_pages', 12);
        if ($budget <= 0) {
            return 0;
        }

        $scan = $account->invoice_scan ?: $this->newScan($account);
        if (! $scan) {
            return 0;
        }

        $found = 0;
        $calls = 0;

        try {
            while ($calls < $budget) {
                $pending = $this->inScan($account, $scan);
                $left = $pending->count();

                // Ya no falta nada en el rango: no se piden más páginas.
                if ($left === 0) {
                    $scan['done'] = true;
                    break;
                }

                // Quedan menos compras que páginas: más barato preguntar compra por compra.
                $pagesLeft = isset($scan['total_pages']) ? $scan['total_pages'] - $scan['page'] : null;
                if ($pagesLeft !== null && $left < $pagesLeft) {
                    [$hits, $used] = $this->lookupEach($client, $pending->limit($budget - $calls)->get(['id', 'uuid']));
                    $found += $hits;
                    $calls += $used;
                    if ($this->inScan($account, $scan)->doesntExist()) {
                        $scan['done'] = true;
                    }
                    break;
                }

                $data = $client->invoices([
                    'page'                   => $scan['page'],
                    'size'                   => 100,
                    'documentDateRangeStart' => $scan['start'],
                    'documentDateRangeEnd'   => $scan['end'],
                ]);
                $calls++;
                $found += $this->applyList($data['content'] ?? [], $account);
                $scan['total_pages'] = max(1, (int) ($data['totalPages'] ?? 1));
                $scan['page']++;

                if ($scan['page'] >= $scan['total_pages']) {
                    $scan['done'] = true;
                    break;
                }
            }
        } catch (ClaraApiException) {
            // Ráfaga agotada, red…: lo encontrado ya quedó guardado; se sigue en la siguiente.
        }

        if (! empty($scan['done'])) {
            // Lo que no apareció en el rango completo se marca revisado.
            $this->inScan($account, $scan)->update(['invoice_checked_at' => now()]);
            $account->forceFill(['invoice_scan' => null])->save();
        } else {
            $account->forceFill(['invoice_scan' => $scan])->save();
        }

        return $found;
    }

    /** Rango de una revisión nueva, o null si no hay compras pendientes dentro de la ventana. */
    private function newScan(ClaraAccount $account): ?array
    {
        $windowStart = $this->windowStart();
        $oldest = $this->pendingQuery($account)->where('operation_date', '>=', $windowStart->toDateString())->min('operation_date');
        if (! $oldest) {
            return null;
        }

        return [
            'start' => CarbonImmutable::parse(substr((string) $oldest, 0, 10))->subDays(3)->max($windowStart)->toDateString(),
            'end'   => ClaraSyncService::today()->toDateString(),
            'page'  => 0,
        ];
    }

    /** Compras pendientes que cubre la revisión (las marcadas después de que empezó, no). */
    private function inScan(ClaraAccount $account, array $scan): Builder
    {
        return $this->pendingQuery($account)
            ->where('operation_date', '>=', CarbonImmutable::parse($scan['start'])->addDays(3)->max($this->windowStart())->toDateString())
            ->where(fn ($q) => $q->whereNull('last_update_date')->orWhere('last_update_date', '<=', $scan['end']));
    }

    /**
     * Consulta compra por compra (1 llamada c/u). Regresa [folios encontrados, llamadas hechas].
     * Una compra sin factura en Clara (404) se marca revisada. Otro error detiene el recorrido.
     */
    private function lookupEach(ClaraClient $client, Collection $transactions): array
    {
        $found = $calls = 0;
        foreach ($transactions as $transaction) {
            $calls++;
            try {
                $found += $this->fetch($client, $transaction) ? 1 : 0;
            } catch (ClaraApiException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
                $transaction->forceFill(['invoice_checked_at' => now()])->save();
            }
        }

        return [$found, $calls];
    }

    /** Guarda el folio de las facturas de una página de la lista cuya compra está sin folio. */
    private function applyList(array $items, ClaraAccount $account): int
    {
        // Una compra puede traer varias facturas: se queda la vigente (isSelectedInvoice).
        $byTransaction = [];
        foreach ($items as $item) {
            $uuid = strtolower((string) data_get($item, 'transaction.uuid'));
            if (preg_match(self::UUID, $uuid) && (! isset($byTransaction[$uuid]) || data_get($item, 'isSelectedInvoice'))) {
                $byTransaction[$uuid] = $item;
            }
        }
        if ($byTransaction === []) {
            return 0;
        }

        $found = 0;
        $transactions = ClaraTransaction::where('clara_account_id', $account->getKey())
            ->whereIn('uuid', array_keys($byTransaction))
            ->whereNull('invoice_uuid')
            ->get(['id', 'uuid']);

        foreach ($transactions as $transaction) {
            $item = $byTransaction[strtolower($transaction->uuid)];
            if ($folio = $this->folio([$item])) {
                $transaction->forceFill([
                    'invoice_uuid'       => $folio,
                    'has_invoice'        => true,
                    'invoice_checked_at' => now(),
                    'invoice_payload'    => $item,
                ])->save();
                $found++;
            }
        }

        return $found;
    }

    /** Consulta UNA compra (1 llamada) y guarda lo que regrese Clara. true si trajo folio. */
    public function fetch(ClaraClient $client, ClaraTransaction $transaction): bool
    {
        $response = $client->transactionInvoices($transaction->uuid);
        $folio = $this->folio($response['invoices'] ?? $response['content'] ?? $response);

        $transaction->forceFill(array_filter([
            'invoice_checked_at' => now(),
            'invoice_payload'    => $response,
            'invoice_uuid'       => $folio,
            'has_invoice'        => $folio ? true : null,
        ], fn ($value) => $value !== null))->save();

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

        // La referencia a la compra (transaction.uuid / links) no es el folio: fuera.
        if (array_is_list($data)) {
            $data = array_map(fn ($invoice) => is_array($invoice) ? array_diff_key($invoice, ['transaction' => true, 'transactionUuid' => true]) : $invoice, $data);
        } else {
            unset($data['transaction'], $data['transactionUuid']);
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
