<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * KPI de una unidad de negocio en la vista de grupo, con su meta de cada mes (archivo "Objetivos
 * KPIs y metas mensuales"; cascadeo:kpis-grupo). Son los objetivos del Gerente / Director de la unidad.
 */
class GroupKpi extends Model
{
    protected $table = 'cascadeo_group_kpis';

    protected $fillable = [
        'group_unit_id', 'year', 'number', 'objective', 'name', 'origin', 'strategic', 'unit', 'direction',
        'is_percent', 'base_value', 'base_text', 'annual_value', 'annual_text', 'annual_pending', 'source', 'sort_order',
    ];

    protected $casts = [
        'year'           => 'integer',
        'is_percent'     => 'boolean',
        'base_value'     => 'float',
        'annual_value'   => 'float',
        'annual_pending' => 'boolean',
    ];

    public function unit()
    {
        return $this->belongsTo(GroupUnit::class, 'group_unit_id');
    }

    public function targets()
    {
        return $this->hasMany(GroupKpiTarget::class)->orderBy('month');
    }

    public function isDown(): bool
    {
        return $this->direction === 'down';
    }

    /** ¿Trae meta en algún mes? */
    public function hasMonthlyTargets(): bool
    {
        return $this->targets->contains(fn (GroupKpiTarget $t) => $t->value !== null);
    }

    /** Valor como se muestra: los % (fracción) por 100 y con "%"; lo demás con separador de miles. */
    public function display(?float $value): string
    {
        if ($value === null) {
            return '';
        }

        return $this->is_percent
            ? self::trim(number_format($value * 100, 1)) . '%'
            : self::trim(number_format($value, abs($value) >= 1000 ? 0 : (abs($value) >= 100 ? 1 : 2)));
    }

    /** "95.0" → "95", "4.10" → "4.1" */
    private static function trim(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}
