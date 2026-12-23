<?php

namespace App\Cascadeo\Concerns;

use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use Illuminate\Support\Collection;

/**
 * Permisos y visibilidad del módulo "Cascadeo de objetivos" (piloto MDI). Vive en el módulo y
 * User solo lo incluye, para que el piloto toque lo mínimo del modelo compartido. Con el módulo
 * apagado (cascadeo.enabled) nadie es usuario kpi ni tiene acceso.
 */
trait HasCascadeo
{
    public function isKpi(): bool
    {
        return config('cascadeo.enabled') && $this->role?->slug === config('cascadeo.role');
    }

    /**
     * Acceso al Cascadeo (sección de Objetivos): superadmin siempre; admin del Cascadeo y rol kpi
     * solo si pueden ver alguna de las empresas habilitadas en config/cascadeo.php. El rol kpi no
     * necesita el módulo Objetivos asignado, porque Objetivos es lo único que ve.
     */
    public function canAccessCascadeo(): bool
    {
        if (! config('cascadeo.enabled')) {
            return false;
        }

        if ($this->isSuperAdmin() || $this->isCascadeoGroupDirector()) {
            return true;
        }

        if (! $this->isKpi() && ! $this->isCascadeoAdmin()) {
            return false;
        }

        return $this->cascadeoCompanies()->isNotEmpty();
    }

    /**
     * Captura de metas y resultados, cierre de mes, Cargas y validación: el admin del Cascadeo y el
     * director de grupo (decisión del 23 dic 2026: los pocos que ven INTERA y MDI también editan). No
     * el superadmin, que se reserva para lo que afecta a todas las empresas.
     */
    public function canManageCascadeo(): bool
    {
        return config('cascadeo.enabled')
            && ($this->isCascadeoAdmin() || $this->isCascadeoGroupDirector())
            && $this->cascadeoCompanies()->isNotEmpty();
    }

    /**
     * Admin del Cascadeo: rol admin con el módulo Objetivos del portal (App\Support\PortalModules)
     * y, si cascadeo.admins trae correos (CASCADEO_ADMINS), que el suyo esté en la lista. Sin lista,
     * cualquier admin con Objetivos, como antes.
     */
    public function isCascadeoAdmin(): bool
    {
        if ($this->role?->slug !== 'admin' || ! $this->canEnterPortalModule('objetivos')) {
            return false;
        }

        $admins = config('cascadeo.admins', []);

        return $admins === [] || in_array(strtolower(trim((string) $this->email)), $admins, true);
    }

    /**
     * Director de grupo: su correo está en cascadeo.grupo.directores (CASCADEO_DIRECTORES_GRUPO) y
     * tiene el módulo Objetivos (o el rol kpi, que solo ve Objetivos). Ve la vista de grupo y todo
     * el Cascadeo de MDI, sin importar su grupo o empresa en el sistema: las unidades de negocio
     * están en varios grupos (VIGIA, DAVAL, INTERA). Desde el 23 dic también captura, cierra el mes,
     * ve Cargas y valida, igual que el admin del Cascadeo (canManageCascadeo).
     */
    public function isCascadeoGroupDirector(): bool
    {
        if (! config('cascadeo.enabled') || ! in_array(strtolower(trim((string) $this->email)), config('cascadeo.grupo.directores', []), true)) {
            return false;
        }

        return $this->role?->slug === config('cascadeo.role') || $this->canEnterPortalModule('objetivos');
    }

    /** Vista de grupo: superadmin y directores de grupo, si ya se cargaron las unidades. */
    public function seesCascadeoGroup(): bool
    {
        return config('cascadeo.enabled')
            && ($this->isSuperAdmin() || $this->isCascadeoGroupDirector())
            && \App\Cascadeo\Models\GroupUnit::anyActive();
    }

    /**
     * Leyenda de la unidad de negocio (qué incluyen sus objetivos) en la boleta y el resumen: perfiles
     * tipo admin (admin, superadmin, director de grupo) y dirección (rol kpi con el nodo de dirección).
     * Regionales, gerentes de zona y supervisores no la ven (pedido del 18 dic 2026).
     */
    public function cascadeoSeesUnitLegend(): bool
    {
        if (! $this->canAccessCascadeo()) {
            return false;
        }
        if (! $this->isKpi() || $this->isCascadeoGroupDirector()) {
            return true;
        }

        return $this->orgNodes()->where('kind', OrgNode::KIND_DIRECCION)->where('is_active', true)->exists();
    }

    /**
     * Empresas con el Cascadeo habilitado (config/cascadeo.php) a las que el usuario tiene acceso. El
     * director de grupo, todas: entra por su correo, aunque en el sistema sea de otra empresa o grupo.
     */
    public function cascadeoCompanies(): Collection
    {
        $companyIds = config('cascadeo.company_ids', []);

        if (empty($companyIds)) {
            return collect();
        }

        $director = $this->isCascadeoGroupDirector();

        return Company::whereIn('id', $companyIds)
            ->orderBy('name')
            ->get()
            ->filter(fn (Company $company) => $director || $this->canAccessCompany($company))
            ->values();
    }

    public function orgNodes()
    {
        return $this->belongsToMany(OrgNode::class, 'cascadeo_user_nodes');
    }

    /**
     * Nodos desde los que el usuario ve el Cascadeo: los que tiene asignados (rol kpi) o, para
     * admin y superadmin, las raíces de las empresas habilitadas a las que tienen acceso. El
     * director de grupo, todas las raíces (aunque sea kpi o de otro grupo del sistema).
     */
    public function cascadeoRootNodes(): Collection
    {
        if (! $this->canAccessCascadeo()) {
            return collect();
        }

        $director = $this->isCascadeoGroupDirector();

        if ($this->isKpi() && ! $director) {
            return $this->orgNodes()->where('is_active', true)->get();
        }

        return OrgNode::whereNull('parent_id')
            ->where('is_active', true)
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->with('company')
            ->get()
            ->filter(fn (OrgNode $node) => $this->isSuperAdmin() || $director || $this->canAccessCompany($node->company))
            ->values();
    }

    /**
     * ¿Ve a los supervisores contra el plan de la Plataforma KPI? Sí los perfiles de arriba (gerente
     * de zona, regional, dirección, admin), que conocen el plan: en el desglose el supervisor sale
     * contra plan y su meta como referencia. El supervisor no ve su plan: su meta suele ser más
     * alta (decisiones del 11 y 25 nov 2026). Su calificación siempre es contra su meta.
     */
    public function cascadeoSeesSupervisorPlan(): bool
    {
        $roots = $this->cascadeoRootNodes();

        return $roots->isEmpty() || $roots->contains(fn (OrgNode $node) => $node->kind !== OrgNode::KIND_SUPERVISOR);
    }

    /**
     * Zonas medidas que el usuario ve, agrupadas por el nombre de su región, para saltar directo a
     * una zona (boleta) o filtrar el resumen. Vacío si ve una sola zona o ninguna (gerente de zona,
     * supervisor): para ellos no tiene caso.
     *
     * @return Collection<string, Collection<int, OrgNode>>
     */
    public function cascadeoZoneOptions(): Collection
    {
        $zones = OrgNode::whereIn('id', $this->visibleOrgNodeIds())
            ->where('kind', OrgNode::KIND_ZONA)
            ->measured()
            ->with(['parent', 'users:id,name'])
            ->inTreeOrder()
            ->get();

        return $zones->count() > 1 ? $zones->groupBy(fn (OrgNode $zone) => $zone->parent?->name ?? '') : collect();
    }

    /** Ids de todos los nodos que el usuario puede ver: sus nodos raíz y todo lo que cuelga de ellos. */
    public function visibleOrgNodeIds(): Collection
    {
        return $this->cascadeoRootNodes()
            ->flatMap(fn (OrgNode $node) => $node->subtreeIds())
            ->unique()
            ->values();
    }
}
