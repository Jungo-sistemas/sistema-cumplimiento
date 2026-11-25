<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\CaptureWorkbookTemplate;
use Illuminate\Console\Command;

/**
 * Genera el Excel de captura manual (el mismo que se descarga en la pantalla de Captura): todo, una
 * región o una zona. Se carga con cascadeo:captura o desde la pantalla. Ver CaptureWorkbookTemplate.
 */
class CascadeoPlantillaCaptura extends Command
{
    protected $signature = 'cascadeo:plantilla-captura
                            {anio : Año (AAAA)}
                            {--zona= : Clave de la zona (p. ej. 06-01): solo esa zona}
                            {--region= : Clave de la región (p. ej. 06-CENTRO): la región y sus zonas}
                            {--salida= : Ruta del archivo (por omisión, storage/app/cascadeo/<nombre>.xlsx)}';

    protected $description = 'Genera el Excel de captura manual del Cascadeo (todo, una región o una zona)';

    public function handle(CaptureWorkbookTemplate $template): int
    {
        if (! preg_match('/^\d{4}$/', $this->argument('anio'))) {
            $this->error('El año debe ser AAAA.');
            return self::FAILURE;
        }

        [$scope, $node] = [CaptureWorkbookTemplate::SCOPE_ALL, null];
        foreach (['zona' => OrgNode::KIND_ZONA, 'region' => OrgNode::KIND_REGION] as $option => $kind) {
            if ($key = $this->option($option)) {
                $node = OrgNode::measured()->where('kind', $kind)->where('external_key', $key)->first();
                if (! $node) {
                    $this->error("No hay una {$option} medida con la clave {$key}.");
                    return self::FAILURE;
                }
                $scope = $option === 'zona' ? CaptureWorkbookTemplate::SCOPE_ZONE : CaptureWorkbookTemplate::SCOPE_REGION;
            }
        }

        $out  = $template->build(config('cascadeo.company_ids', []), (int) $this->argument('anio'), $scope, $node);
        $path = $this->option('salida') ?: storage_path('app/cascadeo/' . $out['filename']);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        CaptureWorkbookTemplate::save($out['spreadsheet'], $path);

        $this->info("Listo: {$path} ({$out['spreadsheet']->getSheetCount()} hojas).");

        return self::SUCCESS;
    }
}
