<?php

namespace App\Cascadeo\Models;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Nodo del árbol del Cascadeo de objetivos (dirección → región → zona → supervisor).
 */
class OrgNode extends Model
{
    protected $table = 'cascadeo_org_nodes';

    public const KIND_DIRECCION  = 'direccion';
    public const KIND_REGION     = 'region';
    public const KIND_ZONA       = 'zona';
    public const KIND_SUPERVISOR = 'supervisor';

    public const PROFILE_DIRECCION      = 'direccion';
    public const PROFILE_REGION         = 'region';        // ficha de Región Centro (y de las regiones sin ficha propia)
    public const PROFILE_REGION_ESTE    = 'region_este';
    public const PROFILE_REGION_SUR     = 'region_sur';

    /** Perfiles de gerente regional (cada región puede tener su ficha: cascadeo.fichas_region). */
    public const REGION_PROFILES = [self::PROFILE_REGION, self::PROFILE_REGION_ESTE, self::PROFILE_REGION_SUR];
    public const PROFILE_ZONA           = 'zona';
    public const PROFILE_SUPERVISOR_ATQ = 'supervisor_atq';
    public const PROFILE_SUPERVISOR_EC  = 'supervisor_ec';

    protected $fillable = [
        'company_id', 'parent_id', 'kind', 'name', 'code', 'segment', 'external_key', 'is_active',
        'is_measured', 'responsible', 'responsible_key',
    ];

    protected $casts = [
        'is_active'   => 'boolean',
        'is_measured' => 'boolean',
    ];

    /**
     * Nodos que reciben datos: activos y medidos. Los del organigrama fuera del piloto
     * (is_measured = false) solo aparecen en el árbol del resumen.
     */
    public function scopeMeasured($query)
    {
        return $query->where('is_active', true)->where('is_measured', true);
    }

    /**
     * Ids de los nodos que van al final del árbol y de las listas (cascadeo.al_final: Región
     * Administración) con todo lo que tienen debajo. Una vez por petición.
     *
     * @return array<int, int>
     */
    public static function lastIds(): array
    {
        return once(fn () => self::whereIn('external_key', config('cascadeo.al_final', []))
            ->get()
            ->flatMap(fn (self $node) => $node->subtreeIds())
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all());
    }

    /** Orden del árbol y de las listas: por id, con los de cascadeo.al_final hasta abajo. */
    public function scopeInTreeOrder($query)
    {
        $id = $query->getModel()->qualifyColumn('id');
        if ($last = self::lastIds()) {
            $query->orderByRaw("case when {$id} in (" . implode(',', $last) . ') then 1 else 0 end');
        }

        return $query->orderBy($id);
    }

    /** Para ordenar colecciones igual que inTreeOrder(): 1 si va al final. */
    public static function atEnd(self|int $node): int
    {
        return in_array($node instanceof self ? $node->id : $node, self::lastIds(), true) ? 1 : 0;
    }

    /**
     * Claves externas ("06-01") de las zonas medidas. Región y dirección suman solo estas zonas:
     * en el piloto, sus números son los de San Nicolás y no los de todo su territorio.
     *
     * @return array<int, string>
     */
    public static function measuredZoneKeys(): array
    {
        return self::measured()
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->where('kind', self::KIND_ZONA)
            ->whereNotNull('external_key')
            ->pluck('external_key')
            ->all();
    }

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
        return $this->belongsToMany(User::class, 'cascadeo_user_nodes');
    }

    public function targets()
    {
        return $this->hasMany(KpiTarget::class);
    }

    public function results()
    {
        return $this->hasMany(KpiResult::class);
    }

    /**
     * Perfil del catálogo de KPIs (cascadeo_profile_kpis.profile) que aplica a este nodo. Los
     * supervisores se separan por segmento porque el PDF les asigna KPIs distintos; un
     * supervisor sin segmento no tiene catálogo (null). Cada región usa la ficha que le toca en
     * cascadeo.fichas_region (por la parte de su clave después del guion: "06-ESTE" → "ESTE");
     * las que no aparecen ahí, la de Región Centro.
     */
    public function cascadeoProfile(): ?string
    {
        return match ($this->kind) {
            self::KIND_DIRECCION  => self::PROFILE_DIRECCION,
            self::KIND_REGION     => config('cascadeo.fichas_region', [])[mb_strtoupper(\Illuminate\Support\Str::after((string) $this->external_key, '-'))]
                ?? self::PROFILE_REGION,
            self::KIND_ZONA       => self::PROFILE_ZONA,
            self::KIND_SUPERVISOR => match ($this->segment) {
                'atq'   => self::PROFILE_SUPERVISOR_ATQ,
                'ec'    => self::PROFILE_SUPERVISOR_EC,
                default => null,
            },
            default => null,
        };
    }

    /** KPIs del catálogo que le tocan a este nodo, en orden, con su definición. */
    public function kpiCatalog(): Collection
    {
        $profile = $this->cascadeoProfile();

        if (! $profile) {
            return collect();
        }

        return KpiProfileKpi::forProfile($profile)->with('definition')->get();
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

    /** Ids de los nodos de arriba: padre, abuelo… hasta la raíz. */
    public function ancestorIds(): Collection
    {
        $ids  = collect();
        $node = $this;

        while ($node->parent_id && ! $ids->contains($node->parent_id)) {
            $ids->push($node->parent_id);
            $node = $node->parent;
        }

        return $ids;
    }
}
