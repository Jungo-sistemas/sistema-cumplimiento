<?php

namespace App\Models\Concerns;

use App\Models\Company;
use App\Models\OrgNode;
use Illuminate\Support\Collection;

/**
 * Permisos y visibilidad del módulo "Cascadeo de objetivos" (piloto MDI). Vive aparte de User
 * para que el piloto toque lo mínimo del modelo compartido.
 */
trait HasCascadeo
{
    public function isKpi(): bool
    {
        return $this->role?->slug === 'kpi';
    }

    /**
     * Acceso al módulo "Cascadeo de objetivos": superadmin siempre; admin y rol kpi solo si
     * pueden ver alguna de las empresas habilitadas en config/cascadeo.php.
     */
    public function canAccessCascadeo(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if (! $this->isAdmin() && ! $this->isKpi()) {
            return false;
        }

        return $this->cascadeoCompanies()->isNotEmpty();
    }

    /**
     * Captura de metas y resultados y cierre de mes: solo el admin de la empresa (no el
     * superadmin, que se reserva para lo que afecta a todas las empresas).
     */
    public function canManageCascadeo(): bool
    {
        return $this->role?->slug === 'admin' && $this->cascadeoCompanies()->isNotEmpty();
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
        return $this->belongsToMany(OrgNode::class, 'user_org_assignments');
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

    /** Ids de todos los nodos que el usuario puede ver: sus nodos raíz y todo lo que cuelga de ellos. */
    public function visibleOrgNodeIds(): Collection
    {
        return $this->cascadeoRootNodes()
            ->flatMap(fn (OrgNode $node) => $node->subtreeIds())
            ->unique()
            ->values();
    }
}
