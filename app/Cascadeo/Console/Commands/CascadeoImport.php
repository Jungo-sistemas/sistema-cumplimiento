<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Services\KpiCsvImporter;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga metas y resultados del Cascadeo desde un CSV (plantilla de cascadeo:template o
 * exportación de los cubos). Todo o nada: si hay errores no guarda ninguna fila.
 */
class CascadeoImport extends Command
{
    protected $signature = 'cascadeo:import
                            {archivo : Ruta del CSV}
                            {--origen=manual : manual (captura) o cubo (exportación de los cubos)}
                            {--usuario= : Correo de quien capturó (queda en la bitácora)}
                            {--dry-run : Valida el archivo sin guardar nada}';

    protected $description = 'Carga metas y resultados del Cascadeo de objetivos desde un CSV';

    public function handle(KpiCsvImporter $importer): int
    {
        $origin = $this->option('origen');

        if (! in_array($origin, [KpiTarget::ORIGIN_MANUAL, KpiTarget::ORIGIN_CUBO], true)) {
            $this->error('--origen debe ser "manual" o "cubo".');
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
            $run = $importer->import($this->argument('archivo'), $origin, $user, (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->table(['Filas leídas', 'Omitidas (sin valor)', 'Metas', 'Resultados', 'Errores'], [[
            $run->rows_read, $run->rows_skipped, $run->targets_saved, $run->results_saved, count($run->errors ?? []),
        ]]);

        if ($run->errors) {
            $this->error('No se guardó nada. Corrige estos errores y vuelve a cargar el archivo:');
            foreach ($run->errors as $error) {
                $this->line("  · {$error}");
            }
            return self::FAILURE;
        }

        $this->info($run->dry_run
            ? 'Validación correcta (dry-run): no se guardó nada.'
            : "Carga #{$run->id} guardada.");

        return self::SUCCESS;
    }
}
