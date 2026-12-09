<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un campo que cambió en una transacción existente durante una importación del Excel. */
class ClaraImportChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['clara_import_id', 'clara_transaction_id', 'transaction_uuid', 'field', 'old_value', 'new_value'];

    public function import(): BelongsTo
    {
        return $this->belongsTo(ClaraImport::class, 'clara_import_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(ClaraTransaction::class, 'clara_transaction_id');
    }
}
