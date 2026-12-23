<?php

namespace App\Cascadeo\Models;

use App\Cascadeo\Services\NewCustomerTargets;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class KpiTarget extends Model
{
    protected $table = 'cascadeo_targets';

    public const ORIGIN_CUBO   = 'cubo';
    public const ORIGIN_MANUAL = 'manual';

    protected $fillable = [
        'org_node_id', 'kpi_definition_id', 'year', 'month', 'target', 'origin', 'captured_by', 'import_run_id',
    ];

    protected $casts = [
        'target' => 'decimal:4',
    ];

    public function node()
    {
        return $this->belongsTo(OrgNode::class, 'org_node_id');
    }

    public function definition()
    {
        return $this->belongsTo(KpiDefinition::class, 'kpi_definition_id');
    }

    public function capturedBy()
    {
        return $this->belongsTo(User::class, 'captured_by');
    }

    public function importRun()
    {
        return $this->belongsTo(KpiImportRun::class, 'import_run_id');
    }

    /** De dónde salió la meta, para mostrarlo junto a ella: "Capturada por …", "Plan del cubo"… */
    public function originLabel(): string
    {
        $file = (string) $this->importRun?->file_name;

        // Metas calculadas (cascadeo:metas-nuevos): se guardan como manuales, pero no las capturó nadie
        if ($this->origin === self::ORIGIN_MANUAL && str_starts_with($file, NewCustomerTargets::RUN_PREFIX)) {
            return $file;
        }

        if ($this->origin === self::ORIGIN_MANUAL) {
            return 'Capturada' . ($this->capturedBy ? ' por ' . $this->capturedBy->name : '');
        }

        return match (true) {
            str_starts_with($file, 'VentasSup_')                   => 'Plan del cubo',
            stripos($file, 'metas por supervisor') !== false       => 'Base de metas',
            $file !== ''                                           => $file,
            default                                                => 'Carga automática',
        };
    }
}
