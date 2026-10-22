<?php

namespace App\Cascadeo\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class KpiImportRun extends Model
{
    protected $table = 'cascadeo_import_runs';

    protected $fillable = [
        'file_name', 'origin', 'user_id', 'dry_run', 'status',
        'rows_read', 'targets_saved', 'results_saved', 'rows_skipped', 'errors',
    ];

    protected $casts = [
        'dry_run' => 'boolean',
        'errors'  => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
