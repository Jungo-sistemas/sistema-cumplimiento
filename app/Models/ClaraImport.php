<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Una importación del Excel de Clara: quién, qué archivo y qué cambió. Ver create_clara_imports_table. */
class ClaraImport extends Model
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_OK      = 'ok';
    public const STATUS_ERROR   = 'error';

    protected $fillable = [
        'user_id', 'file_name', 'status', 'rows', 'created_count', 'updated_count', 'unchanged_count',
        'duplicates_in_file', 'mapping', 'error', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'mapping'     => 'array',
            'finished_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(ClaraImportChange::class);
    }
}
