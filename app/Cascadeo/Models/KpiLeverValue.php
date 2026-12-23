<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

class KpiLeverValue extends Model
{
    protected $table = 'cascadeo_lever_values';

    protected $fillable = [
        'org_node_id', 'lever_key', 'year', 'month', 'as_of_day', 'summary', 'detail', 'origin', 'import_run_id',
    ];

    protected $casts = [
        'summary' => 'array',
        'detail'  => 'array',
    ];

    public function node()
    {
        return $this->belongsTo(OrgNode::class, 'org_node_id');
    }
}
