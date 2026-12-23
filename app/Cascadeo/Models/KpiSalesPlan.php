<?php

namespace App\Cascadeo\Models;

use Illuminate\Database\Eloquent\Model;

/** Plan de venta (litros) de una zona en un mes, de la Plataforma KPI. Ver SalesPlan. */
class KpiSalesPlan extends Model
{
    protected $table = 'cascadeo_sales_plans';

    public const FIELDS = ['total', 'atq', 'ec', 'muelles', 'contado', 'contado_atq', 'contado_ec', 'contado_muelles', 'credito'];

    protected $fillable = ['zone_key', 'year', 'month', 'import_run_id', ...self::FIELDS];

    protected $casts = [
        'total'           => 'float',
        'atq'             => 'float',
        'ec'              => 'float',
        'muelles'         => 'float',
        'contado'         => 'float',
        'contado_atq'     => 'float',
        'contado_ec'      => 'float',
        'contado_muelles' => 'float',
        'credito'         => 'float',
    ];

    /**
     * Plan de contado y de crédito de un segmento del reparto: "atq", o "ec" = todo lo que no es ATQ
     * (EC + muelles: cada zona pone sus plantas en uno u otro). El plan trae el total y el contado
     * de cada segmento; el crédito es la diferencia.
     *
     * @return array{0: float, 1: float} [contado, crédito]
     */
    public function segmentPlan(string $segment): array
    {
        $parts   = $segment === 'atq' ? ['atq'] : ['ec', 'muelles'];
        $total   = array_sum(array_map(fn ($p) => (float) $this->{$p}, $parts));
        $contado = array_sum(array_map(fn ($p) => (float) $this->{"contado_{$p}"}, $parts));

        return [$contado, max(0.0, $total - $contado)];
    }
}
