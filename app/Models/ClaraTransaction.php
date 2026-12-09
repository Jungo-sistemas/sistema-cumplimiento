<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Transacción de Tarjeta Clara (de la API o del Excel del portal). Ver create_clara_transactions_table. */
class ClaraTransaction extends Model
{
    public const STATUS_AUTHORIZED = 'AUTHORIZED';
    public const STATUS_REJECTED   = 'REJECTED';

    public const SOURCE_API   = 'api';
    public const SOURCE_EXCEL = 'excel';

    protected $fillable = [
        'clara_account_id', 'uuid', 'type', 'status',
        'operation_date', 'accounting_date', 'last_update_date',
        'merchant_name', 'merchant_category', 'merchant_category_code', 'mcc',
        'amount_mxn', 'original_amount', 'original_currency',
        'card_uuid', 'card_last4', 'holder_uuid', 'holder_name', 'holder_email', 'holder_groups', 'location',
        'authorization_number', 'has_invoice', 'has_attachments', 'invoice_uuid', 'invoice_checked_at', 'invoice_payload',
        'approval_status', 'approver_name', 'validation_status', 'accounting_status',
        'billing_period_start', 'billing_period_end', 'labels', 'comment',
        'source', 'payload',
    ];

    protected $hidden = ['payload', 'invoice_payload'];

    protected function casts(): array
    {
        return [
            'operation_date'       => 'date',
            'accounting_date'      => 'date',
            'last_update_date'     => 'date',
            'billing_period_start' => 'date',
            'billing_period_end'   => 'date',
            'amount_mxn'           => 'decimal:2',
            'original_amount'      => 'decimal:2',
            'has_invoice'          => 'boolean',
            'has_attachments'      => 'boolean',
            'labels'               => 'array',
            'payload'              => 'array',
            'invoice_payload'      => 'array',
            'invoice_checked_at'   => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ClaraAccount::class, 'clara_account_id');
    }
}
