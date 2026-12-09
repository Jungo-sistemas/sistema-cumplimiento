<?php

namespace App\Services\Clara;

/**
 * Convierte una transacción de /api/v3/transactions en una fila de clara_transactions.
 *
 * Va con la estructura que Clara regresa en realidad (probada 26-nov-2026), que difiere de su
 * documentación: el monto viene en amountValue.amount (no .value), el usuario sin correo
 * (user.holderName) y las banderas como objetos ({hasInvoice: {value: true}}).
 */
class ClaraTransactionMapper
{
    public function toRow(array $t, int $accountId): array
    {
        $type = $t['type'] ?? null;
        $amount = (float) data_get($t, 'amountValue.amount', 0);
        $original = data_get($t, 'originalAmount.amount');

        // Una devolución resta al gasto, como en el Excel del portal (montos negativos).
        if ($type === 'REFUND' && $amount > 0) {
            $amount = -$amount;
            $original = $original !== null ? -abs((float) $original) : null;
        }

        $maskedPan = data_get($t, 'card.maskedPan');

        return [
            'clara_account_id'       => $accountId,
            'uuid'                   => $t['uuid'],
            'type'                   => $type,
            'status'                 => $t['status'] ?? null,
            'operation_date'         => data_get($t, 'audit.operationDate'),
            'accounting_date'        => data_get($t, 'audit.accountingDate'),
            'last_update_date'       => data_get($t, 'audit.lastUpdateDate'),
            'merchant_name'          => data_get($t, 'merchant.name') ?? ($t['transactionLabel'] ?? null),
            'merchant_category'      => data_get($t, 'merchant.category'),
            'merchant_category_code' => data_get($t, 'merchant.categoryCode'),
            'mcc'                    => data_get($t, 'merchant.mcc'),
            'amount_mxn'             => round($amount, 2),
            'original_amount'        => $original !== null ? round((float) $original, 2) : null,
            'original_currency'      => data_get($t, 'originalAmount.currency'),
            'card_uuid'              => data_get($t, 'card.uuid'),
            'card_last4'             => $maskedPan ? substr($maskedPan, -4) : null,
            'holder_uuid'            => data_get($t, 'user.uuid'),
            'holder_name'            => $this->clean(data_get($t, 'user.holderName') ?? data_get($t, 'user.fullName')),
            'authorization_number'   => $t['authorizationNumber'] ?? null,
            'has_invoice'            => $this->flag($t['hasInvoice'] ?? null),
            'has_attachments'        => $this->flag($t['hasAttachments'] ?? null),
            'validation_status'      => data_get($t, 'validationStatus.status'),
            'accounting_status'      => data_get($t, 'accountingStatus.status'),
            'billing_period_start'   => data_get($t, 'billingStatement.periodStartDate'),
            'billing_period_end'     => data_get($t, 'billingStatement.periodEndDate'),
            'labels'                 => isset($t['labels']) ? json_encode($t['labels'], JSON_UNESCAPED_UNICODE) : null,
            'comment'                => $t['comment'] ?? null,
            'source'                 => 'api',
            'payload'                => json_encode($t, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    /** Clara manda las banderas como {value: bool}; la documentación, como bool. Se aceptan ambas. */
    private function flag(mixed $value): bool
    {
        return (bool) (is_array($value) ? ($value['value'] ?? false) : $value);
    }

    /** El portal deja espacios de más en los nombres ("Juan Pérez "): se quitan para poder agrupar. */
    private function clean(?string $value): ?string
    {
        $value = $value !== null ? trim(preg_replace('/\s+/u', ' ', $value)) : null;

        return $value === '' ? null : $value;
    }
}
