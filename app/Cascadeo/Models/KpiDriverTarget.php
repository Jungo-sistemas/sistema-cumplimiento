<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

class KpiDriverTarget extends Model
{
    protected $table = 'cascadeo_driver_targets';

    protected $fillable = ['org_node_id', 'year', 'month', 'driver_key', 'driver_name', 'target', 'import_run_id'];

    protected $casts = [
        'target' => 'float',
    ];
}
