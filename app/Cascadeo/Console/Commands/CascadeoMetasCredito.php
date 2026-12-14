<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\CreditTargetImporter;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga las metas mensuales de crédito por supervisor (JSON del modelo de metas de crédito) como
 * componente de crédito de la meta de litros de cada supervisor. Ver CreditTargetImporter.
 */
class CascadeoMetasCredito extends Command
{
    protected $signature = 'cascadeo:metas-credito
                            {archivo : JSON de metas de crédito por supervisor (regiones → zonas → supervisores → metas)}
                            {anio : Año a cargar (AAAA): se toman todos sus meses del archivo}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Muestra el cruce sin guardar nada}';

    protected $description = 'Carga las metas de crédito por supervisor del Cascadeo';

    public function handle(CreditTargetImporter $importer): int
    {
        if (! preg_match('/^\d{4}$/', $this->argument('anio'))) {
            $this->error('El año debe ser AAAA.');
            return self::FAILURE;
        }
        $year = (int) $this->argument('anio');

        $user = null;
        if ($email = $this->option('usuario')) {
            $user = User::where('email', $email)->first();
            if (! $user) {
                $this->error("No existe un usuario con el correo {$email}.");
                return self::FAILURE;
            }
        }

        try {
            $result = $importer->import($this->argument('archivo'), $year, $user, (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $months = fn ($rows, $status) => $rows->where('status', $status)->pluck('month')->sort()->implode(', ') ?: '—';

        $this->table(['Supervisor', 'Nodo del Cascadeo', 'Meses que se cargan', 'Meta de crédito (suma)', 'No era supervisor', 'Meta capturada (se conserva)'],
            collect($result['rows'])->groupBy('key')->map(fn ($rows) => [
                $rows->first()['supervisor'],
                $rows->first()['node']->name,
                $months($rows, 'ok'),
                number_format($rows->where('status', 'ok')->sum('meta'), 0),
                $months($rows, 'no_era_supervisor'),
                $months($rows, 'manual'),
            ])->values()->all());

        $this->line("{$result['outside']} supervisores del archivo no están en el árbol del Cascadeo (otras zonas).");

        $run = $result['run'];
        $this->info($run->dry_run
            ? 'Dry-run: no se guardó nada.'
            : "Carga #{$run->id}: {$result['saved']} metas de litros actualizadas (contado + crédito; sin contado del mes, queda sin meta).");

        return self::SUCCESS;
    }
}
