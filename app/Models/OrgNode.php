<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Nodo del árbol del Cascadeo de objetivos (dirección → región → zona → supervisor).
 */
class OrgNode extends Model
{
    public const KIND_DIRECCION  = 'direccion';
    public const KIND_REGION     = 'region';
    public const KIND_ZONA       = 'zona';
    public const KIND_SUPERVISOR = 'supervisor';

    /** Puesto (JobPosition::CASCADEO_POSITIONS) que corresponde a quien gestiona cada tipo de nodo. */
    public const POSITION_BY_KIND = [
        self::KIND_DIRECCION  => 'kpi_direccion',
        self::KIND_REGION     => 'kpi_gerente_region',
        self::KIND_ZONA       => 'kpi_gerente_zona',
        self::KIND_SUPERVISOR => 'kpi_supervisor',
    ];

    protected $fillable = [
        'company_id', 'parent_id', 'kind', 'name', 'code', 'segment', 'external_key', 'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'user_org_assignments');
    }

    /**
     * Ids de este nodo y de todos sus descendientes. Recorre el árbol por niveles: son pocos
     * niveles (4) y pocos nodos, así que una consulta por nivel basta.
     */
    public function subtreeIds(): Collection
    {
        $ids      = collect([$this->id]);
        $frontier = [$this->id];

        while (! empty($frontier)) {
            $frontier = self::whereIn('parent_id', $frontier)->pluck('id')->all();
            $ids      = $ids->merge($frontier);
        }

        return $ids->unique()->values();
    }
}
