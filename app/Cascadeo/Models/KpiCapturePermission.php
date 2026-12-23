<?php

namespace App\Cascadeo\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Permiso de una persona para capturar o validar reales de captura manual: de un KPI o de todos
 * (kpi_definition_id null), en un nodo y los de abajo o en todos (org_node_id null). Ver
 * CaptureRights y el comando cascadeo:permisos.
 */
class KpiCapturePermission extends Model
{
    public const ROLE_CAPTURE  = 'captura';
    public const ROLE_VALIDATE = 'valida';

    protected $table = 'cascadeo_capture_permissions';

    protected $fillable = ['user_id', 'role', 'kpi_definition_id', 'org_node_id'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function definition()
    {
        return $this->belongsTo(KpiDefinition::class, 'kpi_definition_id');
    }

    public function node()
    {
        return $this->belongsTo(OrgNode::class, 'org_node_id');
    }
}
