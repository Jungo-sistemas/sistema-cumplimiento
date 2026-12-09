<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\SalesPlan;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Trae de la Plataforma KPI (solo lectura) el plan de venta en litros de todas las zonas para un
 * año: total, por segmento (ATQ, EC, muelles) y contado. Con él se muestra el plan de cada
 * supervisor como referencia ("vs plan"); ver SalesPlan. No cambia las metas ni la calificación.
 */
class CascadeoPlan extends Command
{
    protected $signature = 'cascadeo:plan
                            {anio : Año (AAAA)}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Muestra el plan sin guardar nada}';

    protected $description = 'Carga el plan de venta de la Plataforma KPI (todas las zonas) para el plan de referencia del Cascadeo';

    public function handle(SalesPlan $plans): int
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
            $result = $plans->load((int) $this->argument('anio'), $user, (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->table(
            ['Zona', 'Clave', 'En el organigrama', 'Meses', 'Plan del año (L)'],
            collect($result['zones'])->map(fn ($z, $key) => [
                $z['name'], $key, $z['node'] ? ($z['node']->is_measured ? 'sí (medida)' : 'sí') : 'no', $z['months'], number_format($z['total'], 0),
            ])->values()->all()
        );

        foreach ($result['notes'] as $note) {
            $this->warn($note);
        }

        $run = $result['run'];
        $this->info($run->dry_run ? 'Dry-run: no se guardó nada.' : "Carga #{$run->id}: {$run->targets_saved} planes de zona-mes guardados.");

        return self::SUCCESS;
    }
}
