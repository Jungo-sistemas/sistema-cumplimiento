<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\SalesCubeLoader;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga al Cascadeo los litros vendidos por corte desde el cubo VentasSup (ver SalesCubeLoader).
 * Se puede correr las veces que haga falta: actualiza los cortes del mes sin duplicar.
 */
class CascadeoCubo extends Command
{
    protected $signature = 'cascadeo:cubo
                            {periodo : Mes a cargar, AAAA-MM}
                            {--archivo= : Ruta del cubo; si no se da, se busca VentasSup_* en CASCADEO_CUBOS_PATH}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Calcula y muestra los valores sin guardar nada}';

    protected $description = 'Carga los litros vendidos del Cascadeo desde el cubo VentasSup';

    public function handle(SalesCubeLoader $loader): int
    {
        if (! preg_match('/^(\d{4})-(\d{2})$/', $this->argument('periodo'), $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            $this->error('El periodo debe ser AAAA-MM, p. ej. 2026-08.');
            return self::FAILURE;
        }
        [$year, $month] = [(int) $m[1], (int) $m[2]];

        $path = $this->option('archivo') ?: SalesCubeLoader::findFile(config('cascadeo.cubos_path'), $year, $month);
        if (! $path) {
            $this->error(sprintf('No hay un cubo VentasSup para %04d-%02d en %s', $year, $month, config('cascadeo.cubos_path')));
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

        $this->info('Leyendo ' . basename($path) . '…');

        // Cubos de otros meses (choferes del mes anterior, clientes de los últimos 6 meses): solo se
        // leen la primera vez; después quedan guardados.
        $fileFor = fn (int $y, int $m) => SalesCubeLoader::findFile(config('cascadeo.cubos_path'), $y, $m);

        try {
            $result = $loader->load($path, $year, $month, $user, (bool) $this->option('dry-run'), $fileFor);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        if (! $result['cuts']) {
            $this->warn('El cubo no trae ventas de ese mes.');
            return self::FAILURE;
        }

        if ($result['history']['files']) {
            $this->line('Historial de clientes completado con: ' . implode(', ', $result['history']['files']));
        }

        $cuts = $result['cuts'];
        $last = array_key_last($cuts);
        $this->table(
            array_merge(['Nodo', 'Clave'], array_map(fn ($w, $d) => "C{$w} (1-{$d})", array_keys($cuts), $cuts), ['Nuevos clientes (C' . $last . ')']),
            array_map(fn ($n) => array_merge(
                ["{$n['node']->name}", $n['node']->external_key],
                array_map(fn ($v) => number_format($v, 0), $n[SalesCubeLoader::KPI_LITROS] ?? []),
                [isset($n[SalesCubeLoader::KPI_NUEVOS]) ? number_format($n[SalesCubeLoader::KPI_NUEVOS][$last], 0) : '—']
            ), $result['nodes'])
        );

        foreach ($result['history']['incomplete'] as $empresa => $months) {
            $this->warn("Nuevos clientes de la empresa {$empresa} no calculados: faltan cubos de " . implode(', ', $months) . '.');
        }

        if ($result['levers']) {
            $this->newLine();
            $this->info('Venta cero por chofer (mes anterior: ' . ($result['previous'] ?? 'no disponible, universo solo con este mes') . ')');
            $this->table(
                ['Supervisor', 'Choferes', 'Días sin venta', 'Litros perdidos (est.)', 'Sin actividad (no cuentan)'],
                array_map(fn ($l) => [
                    $l['node']->name,
                    $l['summary']['choferes'],
                    $l['summary']['dias'],
                    number_format($l['summary']['litros'], 0),
                    count($l['summary']['sin_actividad']),
                ], $result['levers'])
            );
        }

        foreach ($result['missing'] as $missing) {
            $this->warn("Sin ventas en el cubo: {$missing}. Revisa su external_key.");
        }

        $run = $result['run'];
        $this->info($run->dry_run
            ? 'Dry-run: no se guardó nada.'
            : "Carga #{$run->id} guardada: {$run->results_saved} resultados.");

        return self::SUCCESS;
    }
}
