<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\OrgChartImporter;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Arma o actualiza el organigrama completo del árbol del Cascadeo (regiones, zonas y
 * supervisores con sus responsables) y marca qué nodos se miden. Ver OrgChartImporter.
 */
class CascadeoOrganigrama extends Command
{
    protected $signature = 'cascadeo:organigrama
                            {--zonales= : CSV de gerentes de zona (mes, zona_id, zona, perfil, gerente, correo, numempleado)}
                            {--regionales= : CSV de gerentes regionales (zona_id, zona, perfil_regional, regional, correo, ultimo_cambio)}
                            {--supervisores= : JSON de metas de crédito por supervisor (regiones → zonas → supervisores)}
                            {--mes= : Mes de referencia AAAA-MM para saber qué supervisores están activos (por omisión, el último del JSON)}
                            {--dry-run : Muestra lo que haría sin guardar nada}';

    protected $description = 'Arma el organigrama completo del Cascadeo y marca las zonas medidas';

    public function handle(OrgChartImporter $importer): int
    {
        foreach (['zonales', 'regionales', 'supervisores'] as $option) {
            if (! $this->option($option)) {
                $this->error("Falta --{$option}.");
                return self::FAILURE;
            }
        }

        try {
            $result = $importer->import($this->option('zonales'), $this->option('regionales'), $this->option('supervisores'), $this->option('mes'), (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->table(['Nodos nuevos', 'Regiones', 'Zonas', 'Supervisores'], [['', $result['created']['region'], $result['created']['zona'], $result['created']['supervisor']]]);
        $zones = config('cascadeo.zonas_medidas', []);
        $this->line('Zonas medidas (cascadeo.zonas_medidas): ' . (in_array('*', $zones, true) ? 'todas (*)' : (implode(', ', $zones) ?: 'ninguna')));
        $this->line("Nodos medidos: {$result['measured']} · fuera del piloto: {$result['unmeasured']}");
        foreach (array_unique($result['notes']) as $note) {
            $this->warn($note);
        }
        $this->info($this->option('dry-run') ? 'Dry-run: no se guardó nada.' : 'Organigrama actualizado.');

        return self::SUCCESS;
    }
}
