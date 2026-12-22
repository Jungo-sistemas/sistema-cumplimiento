<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\GroupKpisImporter;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga los KPIs y metas mensuales de las unidades de negocio para la vista de grupo (App\Cascadeo\
 * Services\GroupKpisImporter): un archivo o la carpeta con los de todas. Reemplaza los KPIs de cada
 * unidad que trae; se puede volver a correr.
 */
class CascadeoKpisGrupo extends Command
{
    protected $signature = 'cascadeo:kpis-grupo
        {ruta : Archivo "<Unidad> Objetivos KPIs y Metas Mensuales AAAA.xlsx" o la carpeta con todos}
        {--anio= : Revisa que las metas sean de ese año (columna "Meta AAAA")}
        {--unidad= : Unidad de negocio del archivo, si su nombre no empieza con ella (solo con un archivo)}
        {--dry-run : Revisa y muestra lo que cargaría sin guardar nada}';

    protected $description = 'Carga los KPIs y metas mensuales de las unidades de negocio para la vista de grupo';

    public function handle(GroupKpisImporter $importer): int
    {
        $year = $this->option('anio') !== null ? (int) $this->option('anio') : null;
        if ($year !== null && ($year < 2000 || $year > 2100)) {
            $this->error('El año no es válido: --anio=2027');
            return self::FAILURE;
        }

        try {
            $out = $importer->import($this->argument('ruta'), $year, (bool) $this->option('dry-run'), $this->option('unidad') ?: null);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->table(
            ['Unidad de negocio', 'Empresa en el sistema', 'Año', 'KPIs', 'Con meta mensual', 'Solo meta anual', 'Sin meta', 'Celdas por confirmar'],
            array_map(fn ($f) => [$f['unit'], $f['company'] ?? '—', $f['year'], $f['kpis'], $f['monthly'], $f['annual'] ?: '', $f['none'] ?: '', $f['pending'] ?: ''], $out['files'])
        );

        $this->line(sprintf('%d KPIs de %d unidades.', array_sum(array_column($out['files'], 'kpis')), count($out['files'])));

        foreach ($out['warnings'] as $warning) {
            $this->warn($warning);
        }

        $this->option('dry-run')
            ? $this->info('Simulación (--dry-run): no se guardó nada.')
            : $this->info('Listo: los KPIs de esas unidades se reemplazaron con los de los archivos.');

        return self::SUCCESS;
    }
}
