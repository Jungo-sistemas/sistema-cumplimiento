<?php

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use App\Models\Group;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'company_id',
        'group_id',
        'scope_level',
        'role_id',
        'module_access',
        'status',
        'invite_token',
        'invite_expires_at',
        'invitation_accepted_at',
        'invited_by',
        'email_verified_at',
        'two_factor_code',
        'two_factor_expires_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'invite_token',
        'two_factor_code',
    ];

    protected $with = ['role', 'company'];

    protected function casts(): array
    {
        return [
            'email_verified_at'      => 'datetime',
            'invite_expires_at'      => 'datetime',
            'invitation_accepted_at' => 'datetime',
            'two_factor_expires_at'  => 'datetime',
            'password'               => 'hashed',
        ];
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function tasks()
    {
        return $this->belongsToMany(Task::class);
    }

    public function invitedBy()
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function jobPositions()
    {
        return $this->belongsToMany(JobPosition::class, 'user_job_positions');
    }

    public function isAdmin(): bool
    {
        return in_array($this->role?->slug, ['admin', 'superadmin']);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role?->slug === 'superadmin';
    }

    public function isGlobalScope(): bool
    {
        return $this->scope_level === 'global';
    }

    public function isOperative(): bool
    {
        return $this->role?->slug === 'operative';
    }

    public function isReadOnly(): bool
    {
        return $this->role?->slug === 'readonly';
    }

    public function isAuditor(): bool
    {
        return $this->role?->slug === 'auditor';
    }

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

        $companyIds = config('cascadeo.company_ids', []);

        if (empty($companyIds)) {
            return false;
        }

        return Company::whereIn('id', $companyIds)
            ->get()
            ->contains(fn (Company $company) => $this->canAccessCompany($company));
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

    public function isInvited(): bool
    {
        return $this->status === 'invited';
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function hasGroupScope(): bool
    {
        return $this->scope_level === 'group';
    }

    public function hasCompanyScope(): bool
    {
        return $this->scope_level === 'company';
    }

    public function canAccessCompany(?Company $company): bool
    {
        if (! $company) {
            return false;
        }

        if ($this->isGlobalScope()) {
            return true;
        }

        if ($this->hasGroupScope()) {
            return $this->group_id === $company->group_id;
        }

        return $this->company_id === $company->id;
    }

    public function canAccessGroup(Group $group): bool
    {
        if ($this->isGlobalScope()) {
            return true;
        }

        return $this->group_id === $group->id;
    }

    public function canAccessModule(string $module): bool
    {
        $access = $this->module_access ?? 'all';
        return $access === 'all' || $access === $module;
    }

    public function accessibleModules(): array
    {
        $access = $this->module_access ?? 'all';
        return $access === 'all' ? ['cumplimiento', 'procesos'] : [$access];
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}