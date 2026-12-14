<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

/** Meta de litros del supervisor en un mes, por componente: contado y crédito. */
class KpiSupervisorTarget extends Model
{
    protected $table = 'cascadeo_supervisor_targets';

    protected $fillable = ['org_node_id', 'year', 'month', 'contado', 'credito'];

    protected $casts = [
        'contado' => 'float',
        'credito' => 'float',
    ];

    public function node()
    {
        return $this->belongsTo(OrgNode::class, 'org_node_id');
    }
}
