<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JobPosition extends Model
{
    /**
     * Niveles del módulo "Cascadeo de objetivos", de mayor a menor. Viven en la misma tabla que
     * los puestos de aprobación pero NO participan en ApprovalFlowService (sus slugs no están en
     * FLOWS), así que no convierten a nadie en aprobador de Procesos.
     */
    public const CASCADEO_POSITIONS = [
        'kpi_direccion'      => 'Cascadeo · Dirección',
        'kpi_gerente_region' => 'Cascadeo · Gerente de región',
        'kpi_gerente_zona'   => 'Cascadeo · Gerente de zona',
        'kpi_supervisor'     => 'Cascadeo · Supervisor',
    ];

    protected $fillable = ['group_id', 'slug', 'name', 'sort_order', 'is_active'];

    public function scopeApproval($query)
    {
        return $query->whereNotIn('slug', array_keys(self::CASCADEO_POSITIONS));
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'user_job_positions');
    }
}
