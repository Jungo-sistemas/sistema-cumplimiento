<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\CaptureWorkbookImporter;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga el Excel anual de captura manual (supervisores, zona, región y dirección). Ver
 * CaptureWorkbookImporter. Se puede correr cada mes con el mismo archivo: lo vacío no borra nada.
 */
class CascadeoCaptura extends Command
{
    protected $signature = 'cascadeo:captura
                            {archivo : Excel de captura (.xlsx)}
                            {anio : Año de las columnas Ene … Dic, AAAA (las columnas con fecha llevan su propio año)}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Muestra lo que se cargaría sin guardar nada}';

    protected $description = 'Carga el Excel de captura manual del Cascadeo';

    public function handle(CaptureWorkbookImporter $importer): int
    {
        if (! preg_match('/^\d{4}$/', $this->argument('anio'))) {
            $this->error('El año debe ser AAAA.');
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
            $result = $importer->import($this->argument('archivo'), (int) $this->argument('anio'), $user, (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        // Solo los resultados que no son captura directa: los que se calcularon de abajo hacia arriba
        $derived = array_filter($result['results'], fn ($r) => $r['source'] !== 'directo');
        if ($derived) {
            $this->table(['Nodo', 'KPI', 'Mes', 'Resultado', 'De dónde sale'], array_map(fn ($r) => [
                $r['node']->name, $r['kpi'], CaptureWorkbookImporter::monthName($r['month']) . " {$r['year']}",
                rtrim(rtrim(number_format($r['value'], 2), '0'), '.'), CaptureWorkbookImporter::SOURCE_LABELS[$r['source']],
            ], $derived));
        }

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        $run = $result['run'];
        foreach ($run->errors ?? [] as $error) {
            $this->error($error);
        }

        if ($run->errors) {
            $this->error('No se guardó nada: corrige el Excel y vuelve a cargarlo.');
            return self::FAILURE;
        }

        $this->info($run->dry_run
            ? sprintf('Dry-run: no se guardó nada (%d celdas leídas, %d resultados).', $run->rows_read, count($result['results']))
            : "Carga #{$run->id}: {$run->targets_saved} metas y {$run->results_saved} resultados guardados.");

        return self::SUCCESS;
    }
}
