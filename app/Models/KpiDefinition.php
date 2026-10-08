<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KpiDefinition extends Model
{
    public const UNIT_MONEDA     = 'moneda';
    public const UNIT_LITROS     = 'litros';
    public const UNIT_PORCENTAJE = 'porcentaje';
    public const UNIT_UNIDADES   = 'unidades';
    public const UNIT_PUNTOS     = 'puntos';

    public const DIRECTION_HIGHER = 'higher';
    public const DIRECTION_LOWER  = 'lower';

    protected $fillable = ['key', 'name', 'unit', 'direction', 'description', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function profileKpis()
    {
        return $this->hasMany(KpiProfileKpi::class);
    }

    public function isLowerBetter(): bool
    {
        return $this->direction === self::DIRECTION_LOWER;
    }
}
