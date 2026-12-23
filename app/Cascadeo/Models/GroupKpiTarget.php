<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

/** Meta de un mes de un KPI de la vista de grupo. */
class GroupKpiTarget extends Model
{
    protected $table = 'cascadeo_group_kpi_targets';

    protected $fillable = ['group_kpi_id', 'month', 'value', 'text', 'is_pending'];

    protected $casts = [
        'month'      => 'integer',
        'value'      => 'float',
        'is_pending' => 'boolean',
    ];

    public function kpi()
    {
        return $this->belongsTo(GroupKpi::class, 'group_kpi_id');
    }
}
