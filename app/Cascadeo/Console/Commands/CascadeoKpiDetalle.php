<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\KpiDashboardDetailLoader;
use App\Cascadeo\Services\Levers;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Trae del dashboard KPI los listados por ATQ (venta cero, ATQs bajo objetivo…) de cada zona
 * del Cascadeo para mostrarlos como palancas. Fuente provisional del piloto.
 */
class CascadeoKpiDetalle extends Command
{
    protected $signature = 'cascadeo:kpi-detalle
                            {periodo : Mes a cargar, AAAA-MM}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Muestra lo que encontró sin guardar nada}';

    protected $description = 'Trae del dashboard KPI los listados por ATQ de cada zona del Cascadeo';

    public function handle(KpiDashboardDetailLoader $loader): int
    {
        if (! preg_match('/^(\d{4})-(\d{2})$/', $this->argument('periodo'), $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            $this->error('El periodo debe ser AAAA-MM, p. ej. 2026-08.');
            return self::FAILURE;
        }

        $user = null;
        if ($email = $this->option('usuario')) {
            $user = User::where('email', $email)->first();
            if (! $user) {
                $this->error("No existe un usuario con el correo {$email}.");
                return self::FAILURE;
            }
        }

        try {
            $result = $loader->load((int) $m[1], (int) $m[2], $user, (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        if (! $result['zones']) {
            $this->warn('No hay zonas del Cascadeo con external_key "' . config('cascadeo.kpi_empresa') . '-NN".');
            return self::FAILURE;
        }

        $keys = array_values(KpiDashboardDetailLoader::INDICATORS);
        $this->table(
            array_merge(['Zona'], array_map(fn ($k) => Levers::DEFINITIONS[$k]['label'], $keys)),
            array_map(fn ($z) => array_merge(
                [$z['node']->name],
                array_map(fn ($k) => isset($z['levers'][$k]) ? $z['levers'][$k] . ' ATQs' : 'sin datos', $keys)
            ), $result['zones'])
        );

        if ($result['cartera'] !== null) {
            $this->line('Incremento de cartera vencida > 60 días de MDI contra el mes anterior (dirección): ' . number_format($result['cartera'], 0));
        }

        $this->info($result['run']->dry_run ? 'Dry-run: no se guardó nada.' : 'Listados guardados.');

        return self::SUCCESS;
    }
}
