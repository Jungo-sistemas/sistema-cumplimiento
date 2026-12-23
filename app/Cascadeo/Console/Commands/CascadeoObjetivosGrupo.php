<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\GroupObjectivesImporter;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga los objetivos de la vista de grupo desde el Excel "Hoshins" (App\Cascadeo\Services\
 * GroupObjectivesImporter). Reemplaza los objetivos del año: se puede volver a correr.
 */
class CascadeoObjetivosGrupo extends Command
{
    protected $signature = 'cascadeo:objetivos-grupo
        {archivo : Excel "Hoshins" con la hoja de objetivos}
        {--anio= : Año de la meta que se toma (columna "Meta AAAA"), obligatorio}
        {--dry-run : Revisa y muestra lo que cargaría sin guardar nada}';

    protected $description = 'Carga los objetivos estratégicos de las unidades de negocio para la vista de grupo';

    public function handle(GroupObjectivesImporter $importer): int
    {
        $year = (int) $this->option('anio');
        if ($year < 2000 || $year > 2100) {
            $this->error('Indica el año de la meta: --anio=2027');
            return self::FAILURE;
        }

        try {
            $out = $importer->import($this->argument('archivo'), $year, (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->table(
            ['Unidad de negocio', 'Empresa en el sistema', 'Objetivos', 'Sin meta'],
            array_map(fn ($u) => [$u['name'], $u['company'] ?? '—', $u['objectives'], $u['without_target'] ?: ''], $out['units'])
        );

        $total = array_sum(array_column($out['units'], 'objectives'));
        $this->line(sprintf('%d objetivos de %d unidades con meta %d · %d filas con "No" en "Incluir en Cumple" no se cargaron.',
            $total, count($out['units']), $year, $out['skipped']));

        foreach ($out['warnings'] as $warning) {
            $this->warn($warning);
        }

        $this->option('dry-run')
            ? $this->info('Simulación (--dry-run): no se guardó nada.')
            : $this->info("Listo: los objetivos {$year} se reemplazaron con los del archivo.");

        return self::SUCCESS;
    }
}
