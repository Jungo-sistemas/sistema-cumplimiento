<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Razón social que se elige al capturar un Anexo 8. Tiene su flujo fijo de aprobación y, si ya
 * existe, la empresa del sistema a la que pertenece (company_id vacío = solicitud a nivel grupo).
 */
class InvestmentEntity extends Model
{
    protected $fillable = [
        'group_id',
        'company_id',
        'holding',
        'unit',
        'name',
        'sort_order',
        'is_active',
        'flow_edited_by',
        'flow_edited_at',
    ];

    protected $casts = [
        'is_active'      => 'boolean',
        'flow_edited_at' => 'datetime',
    ];

    /**
     * Razones sociales cuyo flujo puede editar el usuario: solo admins, y solo en los flujos donde
     * ellos mismos aprueban (pidió el cliente el 3-dic-2026).
     */
    public function scopeFlowEditableBy($query, User $user)
    {
        if (! $user->isAdmin()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('group_id', $user->group_id)
            ->where('is_active', true)
            ->whereHas('steps', fn ($q) => $q->where('user_id', $user->id));
    }

    public function canEditFlowBy(User $user): bool
    {
        return static::query()->flowEditableBy($user)->whereKey($this->id)->exists();
    }

    public function flowEditor()
    {
        return $this->belongsTo(User::class, 'flow_edited_by');
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function steps()
    {
        return $this->hasMany(InvestmentApprovalStep::class)->orderBy('sequence_order');
    }
}
