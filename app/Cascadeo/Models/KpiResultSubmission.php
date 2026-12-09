<?php

namespace App\Cascadeo\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Real de captura manual capturado por alguien que no es admin. No cuenta en la boleta hasta que
 * se valida: al validarse se escribe en cascadeo_results (CaptureRights / CascadeoSubmissionController).
 * Por nodo, KPI y mes hay a lo más una pendiente: capturar de nuevo la reemplaza.
 */
class KpiResultSubmission extends Model
{
    public const PENDING   = 'pendiente';
    public const VALIDATED = 'validado';
    public const REJECTED  = 'rechazado';

    protected $table = 'cascadeo_result_submissions';

    protected $fillable = [
        'org_node_id', 'kpi_definition_id', 'year', 'month', 'value', 'note',
        'submitted_by', 'status', 'reviewed_by', 'reviewed_at', 'review_note',
    ];

    protected $casts = [
        'year'        => 'integer',
        'month'       => 'integer',
        'value'       => 'decimal:4',
        'reviewed_at' => 'datetime',
    ];

    public function node()
    {
        return $this->belongsTo(OrgNode::class, 'org_node_id');
    }

    public function definition()
    {
        return $this->belongsTo(KpiDefinition::class, 'kpi_definition_id');
    }

    public function submittedBy()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewedBy()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
