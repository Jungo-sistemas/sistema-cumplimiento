<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

class KpiDriverMonth extends Model
{
    protected $table = 'cascadeo_driver_months';

    protected $fillable = [
        'zone_key', 'year', 'month', 'driver_key', 'driver_name', 'supervisor_key', 'days_with_sales', 'liters',
    ];

    protected $casts = [
        'days_with_sales' => 'integer',
        'liters'          => 'float',
    ];
}
