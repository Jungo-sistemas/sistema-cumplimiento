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
     * Acceso al Cascadeo (sección de Objetivos): superadmin siempre; admin y rol kpi solo si
     * pueden ver alguna de las empresas habilitadas en config/cascadeo.php. El admin además
     * necesita tener asignado el módulo Objetivos del portal (App\Support\PortalModules); el rol
     * kpi no, porque Objetivos es lo único que ve.
     */
    public function canAccessCascadeo(): bool
    {
        if (! config('cascadeo.enabled')) {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        if (! $this->isKpi() && ! ($this->isAdmin() && $this->canEnterPortalModule('objetivos'))) {
            return false;
        }

        return $this->cascadeoCompanies()->isNotEmpty();
    }

    /**
     * Captura de metas y resultados y cierre de mes: solo el admin de la empresa con Objetivos (no
     * el superadmin, que se reserva para lo que afecta a todas las empresas).
     */
    public function canManageCascadeo(): bool
    {
        return config('cascadeo.enabled') && $this->role?->slug === 'admin'
            && $this->canEnterPortalModule('objetivos') && $this->cascadeoCompanies()->isNotEmpty();
    }

    /** Empresas con el Cascadeo habilitado (config/cascadeo.php) a las que el usuario tiene acceso. */
    public function cascadeoCompanies(): Collection
    {
        $companyIds = config('cascadeo.company_ids', []);

        if (empty($companyIds)) {
            return collect();
        }

        return Company::whereIn('id', $companyIds)
            ->orderBy('name')
            ->get()
            ->filter(fn (Company $company) => $this->canAccessCompany($company))
            ->values();
    }

    public function orgNodes()
    {
        return $this->belongsToMany(OrgNode::class, 'cascadeo_user_nodes');
    }

    /**
     * Nodos desde los que el usuario ve el Cascadeo: los que tiene asignados (rol kpi) o, para
     * admin y superadmin, las raíces de las empresas habilitadas a las que tienen acceso.
     */
    public function cascadeoRootNodes(): Collection
    {
        if (! $this->canAccessCascadeo()) {
            return collect();
        }

        if ($this->isKpi()) {
            return $this->orgNodes()->where('is_active', true)->get();
        }

        return OrgNode::whereNull('parent_id')
            ->where('is_active', true)
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->with('company')
            ->get()
            ->filter(fn (OrgNode $node) => $this->isSuperAdmin() || $this->canAccessCompany($node->company))
            ->values();
    }

    /**
     * ¿Ve los litros de los supervisores contra el plan en lugar de contra su meta operativa?
     * Dirección y región conocen el plan de la Plataforma KPI, no las metas de Comercial
     * (decisión del 11 nov 2026). Los demás ven la meta y el plan como referencia.
     */
    public function cascadeoPlanFirst(): bool
    {
        return $this->isKpi()
            && $this->cascadeoRootNodes()->contains(fn (OrgNode $node) => in_array($node->kind, [OrgNode::KIND_DIRECCION, OrgNode::KIND_REGION], true));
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
