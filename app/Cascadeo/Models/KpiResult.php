<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Valor ACUMULADO desde el día 1 del mes al corte "week" (1-6), igual que el repo KPI.
 * week = 0 → valor mensual sin corte (captura manual).
 */
class KpiResult extends Model
{
    protected $table = 'cascadeo_results';

    public const WEEK_MONTHLY = 0;

    protected $fillable = [
        'org_node_id', 'kpi_definition_id', 'year', 'month', 'week', 'value', 'origin', 'captured_by', 'import_run_id',
    ];

    protected $casts = [
        'year'  => 'integer',
        'month' => 'integer',
        'week'  => 'integer',
        'value' => 'decimal:4',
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
