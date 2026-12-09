<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una actualización de una cuenta de Clara contra la API: cuándo, cuántas llamadas y qué trajo. */
class ClaraSyncRun extends Model
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_OK      = 'ok';
    public const STATUS_ERROR   = 'error';

    protected $fillable = [
        'clara_account_id', 'synced_on', 'status', 'api_calls', 'fetched', 'created_count', 'updated_count', 'invoices_found',
        'window_start', 'error', 'triggered_by', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'synced_on'    => 'date',
            'window_start' => 'date',
            'started_at'   => 'datetime',
            'finished_at'  => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ClaraAccount::class, 'clara_account_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
