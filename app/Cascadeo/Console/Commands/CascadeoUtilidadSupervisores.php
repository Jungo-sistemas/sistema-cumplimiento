<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\SupervisorProfitImporter;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga la utilidad, el gasto y el margen de los supervisores desde el JSON de Finanzas
 * (versión "ajustado"). Ver SupervisorProfitImporter y cascadeo.utilidad_supervisores.
 */
class CascadeoUtilidadSupervisores extends Command
{
    protected $signature = 'cascadeo:utilidad-supervisores
                            {archivo : JSON utilidadsupervisor_ajustado_<fecha>.json}
                            {--meses= : Solo estos meses, AAAA-MM separados por coma (p. ej. 2026-10). Los demás se quedan como están}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Muestra lo que cargaría sin guardar nada}';

    protected $description = 'Carga utilidad, gasto y margen de los supervisores desde el JSON de Finanzas';

    public function handle(SupervisorProfitImporter $importer): int
    {
        if (config('cascadeo.utilidad_supervisores.fuente') !== 'json') {
            $this->warn('cascadeo.utilidad_supervisores.fuente no es "json": cascadeo:finanzas volvería a calcular a los supervisores por litros.');
        }

        $user = null;
        if ($email = $this->option('usuario')) {
            $user = User::where('email', $email)->first();
            if (! $user) {
                $this->error("No existe un usuario con el correo {$email}.");
                return self::FAILURE;
            }
        }

        $months = null;
        if ($this->option('meses') !== null) {
            $months = array_values(array_unique(array_filter(array_map('trim', explode(',', $this->option('meses'))))));
            $bad    = array_filter($months, fn ($m) => ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m));
            if (! $months || $bad) {
                $this->error('--meses espera AAAA-MM separados por coma, p. ej. --meses=2026-10');
                return self::FAILURE;
            }
        }

        try {
            $result = $importer->import($this->argument('archivo'), $user, (bool) $this->option('dry-run'), $months);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $money = fn (?float $v) => $v === null ? '—' : '$' . number_format($v, 0);
        $this->line(sprintf('Versión del JSON: %s · planta %s', $result['version'] ?? '—', $result['con_planta'] ? 'incluida en el supervisor' : 'en la zona (no se suma al supervisor)'));
        $this->line('Meses que se cargan: ' . ($result['months'] ? implode(', ', $result['months']) : 'ninguno'));
        if ($result['replaced'] && $months === null) {
            $this->warn(sprintf(
                'Se reemplazan meses ya cargados (%s), metas incluidas: el JSON nuevo recalcula las metas de todo el año. Para cargar solo el mes nuevo: --meses=%s',
                implode(', ', $result['replaced']),
                last($result['months'])
            ));
        }
        $this->table(['Supervisor', 'Mes', 'Utilidad', 'Meta', 'Gasto', 'Meta gasto', 'Margen', 'Planta (no suma)'], array_map(fn ($r) => [
            $r['node']->name, $r['month'], $money($r['utilidad']), $money($r['meta_utilidad']), $money($r['gasto']), $money($r['meta_gasto']), $money($r['margen']),
            $result['con_planta'] ? '—' : $money($r['planta']),
        ], $result['rows']));

        foreach ($result['notes'] as $note) {
            $this->warn($note);
        }

        $run = $result['run'];
        $this->info($run->dry_run ? 'Dry-run: no se guardó nada.' : "Carga #{$run->id}: {$run->results_saved} resultados y {$run->targets_saved} metas.");

        return self::SUCCESS;
    }
}
