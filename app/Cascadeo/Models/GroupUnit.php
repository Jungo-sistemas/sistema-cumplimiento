<?php

namespace App\Cascadeo\Models;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;

/**
 * Unidad de negocio de la vista de grupo (Excel "Hoshins"). La que tiene empresa con el Cascadeo
 * (MDI) liga a su árbol completo; las demás solo muestran sus objetivos.
 */
class GroupUnit extends Model
{
    protected $table = 'cascadeo_group_units';

    protected $fillable = ['name', 'company_id', 'sort_order', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function objectives()
    {
        return $this->hasMany(GroupObjective::class)->orderBy('sort_order')->orderBy('number');
    }

    /** ¿Hay unidades cargadas? Sin ellas no hay vista de grupo y todo sigue como antes. */
    public static function anyActive(): bool
    {
        return self::where('is_active', true)->exists();
    }

    /** Raíz del Cascadeo de su empresa (Dirección MDI), si la empresa tiene el Cascadeo. */
    public function cascadeoRoot(): ?OrgNode
    {
        if (! $this->company_id || ! in_array($this->company_id, config('cascadeo.company_ids', []), true)) {
            return null;
        }

        return OrgNode::whereNull('parent_id')->where('company_id', $this->company_id)->where('is_active', true)->orderBy('id')->first();
    }
}
