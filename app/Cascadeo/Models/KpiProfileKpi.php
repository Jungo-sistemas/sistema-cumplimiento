<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un KPI asignado a un perfil del Cascadeo (OrgNode::cascadeoProfile()), con su nombre visible,
 * objetivo, ponderación, palancas y de dónde sale el dato.
 */
class KpiProfileKpi extends Model
{
    protected $table = 'cascadeo_profile_kpis';

    public const SOURCE_AUTO   = 'auto';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_HIDDEN = 'hidden';

    protected $fillable = [
        'profile', 'kpi_definition_id', 'display_name', 'objective', 'weight', 'levers',
        'source', 'target_note', 'sort_order', 'is_active',
    ];

    protected $casts = [
        'weight'    => 'decimal:2',
        'levers'    => 'array',
        'is_active' => 'boolean',
    ];

    public function definition()
    {
        return $this->belongsTo(KpiDefinition::class, 'kpi_definition_id');
    }

    /** KPIs visibles de un perfil, en orden de pantalla (los "hidden" no se muestran ni califican). */
    public function scopeForProfile($query, string $profile)
    {
        return $query->where('profile', $profile)
            ->where('is_active', true)
            ->where('source', '!=', self::SOURCE_HIDDEN)
            ->orderBy('sort_order');
    }

    public function isManual(): bool
    {
        return $this->source === self::SOURCE_MANUAL;
    }
}
