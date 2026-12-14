<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\KpiCsvTemplate;
use Illuminate\Console\Command;

/**
 * Genera la plantilla CSV de captura del Cascadeo para un mes (ver KpiCsvTemplate). Se abre en
 * Excel, se llena la columna "valor" y se carga con cascadeo:import o desde la pantalla de captura.
 */
class CascadeoTemplate extends Command
{
    protected $signature = 'cascadeo:template
                            {periodo? : Mes en formato AAAA-MM (por defecto, el mes actual)}
                            {--todos : Incluye también los KPIs automáticos (útil para cargar a mano lo que aún no sale de los cubos)}
                            {--salida= : Ruta del archivo (por defecto storage/app/cascadeo/plantilla_cascadeo_AAAA-MM.csv)}';

    protected $description = 'Genera la plantilla CSV de captura manual de metas y resultados del Cascadeo de objetivos';

    public function handle(KpiCsvTemplate $template): int
    {
        $periodo = $this->argument('periodo') ?? now()->format('Y-m');

        if (! preg_match('/^(\d{4})-(\d{2})$/', $periodo, $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            $this->error('El periodo debe tener formato AAAA-MM, por ejemplo 2026-09.');
            return self::FAILURE;
        }

        [$year, $month] = [(int) $m[1], (int) $m[2]];

        $rows = $template->rows(config('cascadeo.company_ids', []), $year, $month, (bool) $this->option('todos'));

        if (empty($rows)) {
            $this->error('No hay nodos activos con KPIs en las empresas de CASCADEO_COMPANY_IDS.');
            return self::FAILURE;
        }

        $path = $this->option('salida') ?: storage_path(sprintf('app/cascadeo/plantilla_cascadeo_%04d-%02d.csv', $year, $month));

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        $handle = fopen($path, 'w');
        $template->write($handle, $rows);
        fclose($handle);

        $this->info(sprintf('Plantilla generada: %s (%d filas).', $path, count($rows)));
        $this->line('Llena la columna "valor" y cárgala con: php artisan cascadeo:import "' . $path . '"');

        return self::SUCCESS;
    }
}
