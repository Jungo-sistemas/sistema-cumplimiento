<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\PreviousMonthTargets;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Meta = real del mes anterior para los KPIs sin meta oficial (cascadeo.kpis_meta_mes_anterior, hoy el
 * margen de contribución). cascadeo:finanzas y cascadeo:utilidad-supervisores ya lo recalculan para
 * el mes que cargan; este comando lo hace para todo el año. Ver PreviousMonthTargets.
 */
class CascadeoMetasMesAnterior extends Command
{
    protected $signature = 'cascadeo:metas-mes-anterior
                            {anio : Año (AAAA)}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Muestra las metas sin guardar nada}';

    protected $description = 'Pone como meta el real del mes anterior en los KPIs sin meta oficial (margen)';

    public function handle(PreviousMonthTargets $targets): int
    {
        if (! preg_match('/^\d{4}$/', $this->argument('anio'))) {
            $this->error('El año debe ser AAAA.');
            return self::FAILURE;
        }

        $user = null;
        if ($email = $this->option('usuario')) {
            if (! $user = User::where('email', $email)->first()) {
                $this->error("No existe un usuario con el correo {$email}.");
                return self::FAILURE;
            }
        }

        // Enero toma diciembre del año anterior; los meses 1–11 dejan además la meta del siguiente
        $result = $targets->apply((int) $this->argument('anio'), range(1, 11), $user, (bool) $this->option('dry-run'));

        $byStatus = collect($result['rows'])->countBy('status');
        $this->table(['Nodo', 'KPI', 'Meses con meta del mes anterior', 'Otros'], collect($result['rows'])
            ->groupBy(fn ($r) => $r['node']->id . $r['kpi'])
            ->map(fn ($rows) => [
                $rows->first()['node']->name,
                $rows->first()['kpi'],
                $rows->where('status', PreviousMonthTargets::OK)->map(fn ($r) => $r['month'])->implode(', ') ?: '—',
                $rows->where('status', '!=', PreviousMonthTargets::OK)->groupBy('status')->map(fn ($g, $s) => "{$s}: " . $g->pluck('month')->implode(','))->implode(' · ') ?: '—',
            ])->values()->all());

        $this->line($byStatus->map(fn ($n, $s) => "{$s}: {$n}")->implode(' · '));
        $this->info(! $result['run'] || $result['run']->dry_run
            ? 'Dry-run o sin cambios: no se guardó nada.'
            : "Carga #{$result['run']->id}: {$result['saved']} metas.");

        return self::SUCCESS;
    }
}
