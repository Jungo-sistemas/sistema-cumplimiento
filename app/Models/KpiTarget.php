<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KpiTarget extends Model
{
    public const ORIGIN_CUBO   = 'cubo';
    public const ORIGIN_MANUAL = 'manual';

    protected $fillable = [
        'org_node_id', 'kpi_definition_id', 'year', 'month', 'target', 'origin', 'captured_by', 'import_run_id',
    ];

    protected $casts = [
        'target' => 'decimal:4',
    ];

    public function node()
    {
        return $this->belongsTo(OrgNode::class, 'org_node_id');
    }

    public function definition()
    {
        return $this->belongsTo(KpiDefinition::class, 'kpi_definition_id');
    }
}
