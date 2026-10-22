<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Services\FinanzasLoader;
use App\Cascadeo\Services\Scorecard;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga los KPIs financieros del mes (utilidad, margen, gasto, eficiencia) desde los reportes de
 * Finanzas en Excel. Ver FinanzasLoader. Correr después de cascadeo:cubo del mismo mes (usa el
 * supervisor de cada ATQ que guarda el cubo).
 */
class CascadeoFinanzas extends Command
{
    protected $signature = 'cascadeo:finanzas
                            {periodo : Mes a cargar, AAAA-MM}
                            {--finanzas= : Excel FINANZAS (estado de resultados de MDI) de ese mes}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Muestra lo que cargaría sin guardar nada}';

    protected $description = 'Carga utilidad, margen, gasto y eficiencia del Cascadeo desde los reportes de Finanzas';

    public function handle(FinanzasLoader $loader): int
    {
        if (! preg_match('/^(\d{4})-(\d{2})$/', $this->argument('periodo'), $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            $this->error('El periodo debe ser AAAA-MM, p. ej. 2026-09.');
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
            $result = $loader->load((int) $m[1], (int) $m[2], $this->option('finanzas'), $user, (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->line('Archivos: ' . collect($result['files'])->map(fn ($f, $k) => "{$k}: " . ($f ?? '—'))->join(' · '));

        $units = KpiDefinition::pluck('unit', 'key');
        $this->table(['Nodo', 'KPI', 'Resultado', 'Meta'], array_map(fn ($r) => [
            $r['node']->name,
            $r['kpi'],
            Scorecard::format($r['resultado'], $units[$r['kpi']] ?? 'moneda'),
            Scorecard::format($r['meta'], $units[$r['kpi']] ?? 'moneda'),
        ], $result['values']));

        foreach ($result['notes'] as $note) {
            $this->warn($note);
        }

        $run = $result['run'];
        $this->info($run->dry_run ? 'Dry-run: no se guardó nada.' : "Carga #{$run->id}: {$run->results_saved} resultados y {$run->targets_saved} metas.");

        return self::SUCCESS;
    }
}
