<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Models\KpiImportRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Cierre del mes en un solo paso: corre en orden las cargas del Cascadeo (cubo, metas, Plataforma
 * KPI, Finanzas, utilidad de supervisores, Excel de captura) y al final muestra el estado de cada
 * una y lo que guardó en la bitácora (cascadeo_import_runs). Si un paso falla, se saltan los que
 * dependen de él y los demás siguen.
 *
 * Solo corre lo que tiene archivo: el cubo se busca solo en CASCADEO_CUBOS_PATH y Finanzas en
 * CASCADEO_FINANZAS_PATH; las metas, el JSON de utilidad y el Excel de captura se pasan como
 * opciones. No cierra el mes: eso se hace en la pantalla, después de revisar.
 *
 *   php artisan cascadeo:cierre 2026-11 --dry-run
 *   php artisan cascadeo:cierre 2026-11 --contado=metas.csv --choferes=choferes.csv \
 *       --utilidad=utilidadsupervisor_ajustado_20261205.json --captura="Captura Cascadeo 2026.xlsx"
 *   php artisan cascadeo:cierre 2026-11 --solo-semanal      (corte de la semana: cubo y Plataforma KPI)
 */
class CascadeoCierre extends Command
{
    protected $signature = 'cascadeo:cierre
                            {periodo : Mes, AAAA-MM}
                            {--contado= : CSV de metas de contado por supervisor del mes (cascadeo:metas-contado)}
                            {--choferes= : CSV de metas por chofer (va con --contado)}
                            {--credito= : JSON de metas de crédito, si llegó uno nuevo (cascadeo:metas-credito, todo el año)}
                            {--utilidad= : JSON utilidadsupervisor_ajustado_<fecha>.json (cascadeo:utilidad-supervisores, solo este mes)}
                            {--captura= : Excel de captura (cascadeo:captura)}
                            {--plan : También vuelve a leer el plan de venta del año (cascadeo:plan)}
                            {--sin-finanzas : No corre cascadeo:finanzas (Finanzas aún no entrega el mes)}
                            {--sin-kpi : No lee la Plataforma KPI (cascadeo:kpi-detalle)}
                            {--solo-semanal : Solo el corte de la semana: cubo y Plataforma KPI}
                            {--usuario= : Correo de quien corre el cierre (queda en la bitácora de cada carga)}
                            {--detalle : Muestra la salida completa de cada comando}
                            {--dry-run : Corre todo sin guardar nada}';

    protected $description = 'Corre en orden las cargas del mes del Cascadeo y resume cómo quedó cada una';

    public function handle(): int
    {
        $period = (string) $this->argument('periodo');
        if (! preg_match('/^(\d{4})-(\d{2})$/', $period, $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            $this->error('El periodo debe ser AAAA-MM, p. ej. 2026-11.');
            return self::FAILURE;
        }
        $year = $m[1];

        foreach (['contado', 'choferes', 'credito', 'utilidad', 'captura'] as $option) {
            if (($path = $this->option($option)) && ! is_readable($path)) {
                $this->error("No se puede leer el archivo de --{$option}: {$path}");
                return self::FAILURE;
            }
        }
        if ($this->option('choferes') && ! $this->option('contado')) {
            $this->error('--choferes va junto con --contado.');
            return self::FAILURE;
        }

        $common = array_filter([
            '--usuario' => $this->option('usuario'),
            '--dry-run' => (bool) $this->option('dry-run'),
        ]);
        $weekly = (bool) $this->option('solo-semanal');

        // Orden del mes (KPIs/DESPLIEGUE_PRODUCCION.md, sección 7). "after": pasos de los que depende.
        $steps = [
            'plan' => [
                'label' => 'Plan de venta del año', 'command' => 'cascadeo:plan', 'args' => ['anio' => $year],
                'run' => $this->option('plan') && ! $weekly, 'why' => 'Una vez al año: --plan',
            ],
            'cubo' => [
                'label' => 'Cubo de ventas', 'command' => 'cascadeo:cubo', 'args' => ['periodo' => $period],
                'run' => true,
            ],
            'contado' => [
                'label' => 'Metas de contado', 'command' => 'cascadeo:metas-contado',
                'args' => array_filter(['archivo' => $this->option('contado'), 'periodo' => $period, '--choferes' => $this->option('choferes')]),
                'run' => $this->option('contado') && ! $weekly, 'why' => 'Sin --contado', 'after' => ['cubo'],
            ],
            'credito' => [
                'label' => 'Metas de crédito', 'command' => 'cascadeo:metas-credito', 'args' => ['archivo' => $this->option('credito'), 'anio' => $year],
                'run' => $this->option('credito') && ! $weekly, 'why' => 'Sin --credito (solo si llegó un JSON nuevo)', 'after' => ['cubo'],
            ],
            // Con metas nuevas el cubo se vuelve a correr: arma la palanca por chofer y la meta del supervisor
            'cubo2' => [
                'label' => 'Cubo otra vez (con las metas nuevas)', 'command' => 'cascadeo:cubo', 'args' => ['periodo' => $period],
                'run' => ($this->option('contado') || $this->option('credito')) && ! $weekly, 'why' => 'Sin metas nuevas',
                'after' => ['contado', 'credito'],
            ],
            'kpi' => [
                'label' => 'Plataforma KPI (cartera, listados)', 'command' => 'cascadeo:kpi-detalle', 'args' => ['periodo' => $period],
                'run' => ! $this->option('sin-kpi'), 'why' => '--sin-kpi',
            ],
            'finanzas' => [
                'label' => 'Reportes de Finanzas', 'command' => 'cascadeo:finanzas', 'args' => ['periodo' => $period],
                'run' => ! $this->option('sin-finanzas') && ! $weekly, 'why' => $weekly ? 'Corte semanal' : '--sin-finanzas', 'after' => ['cubo'],
            ],
            'utilidad' => [
                'label' => 'Utilidad de supervisores', 'command' => 'cascadeo:utilidad-supervisores',
                'args' => ['archivo' => $this->option('utilidad'), '--meses' => $period],
                'run' => $this->option('utilidad') && ! $weekly, 'why' => 'Sin --utilidad', 'after' => ['finanzas'],
            ],
            'captura' => [
                'label' => 'Excel de captura', 'command' => 'cascadeo:captura', 'args' => ['archivo' => $this->option('captura'), 'anio' => $year],
                'run' => $this->option('captura') && ! $weekly, 'why' => 'Sin --captura',
            ],
        ];

        $this->info(($this->option('dry-run') ? 'DRY-RUN · ' : '') . "Cierre del Cascadeo {$period}" . ($weekly ? ' (corte semanal)' : ''));

        $status = [];
        $rows   = [];
        $failed = false;
        foreach ($steps as $key => $step) {
            if (! $step['run']) {
                $status[$key] = 'omitido';
                $rows[] = [$step['label'], '—', $weekly && ! in_array($key, ['cubo', 'kpi'], true) ? 'Corte semanal' : ($step['why'] ?? ''), '', ''];
                continue;
            }
            // Un paso que depende de otro que falló no corre (si el otro solo se omitió, sí)
            $blocked = collect($step['after'] ?? [])->first(fn ($dep) => ($status[$dep] ?? null) === 'error');
            if ($blocked) {
                $status[$key] = 'error';
                $rows[] = [$step['label'], '<fg=yellow>no corrió</>', "Falló: {$steps[$blocked]['label']}", '', ''];
                $failed = true;
                continue;
            }

            $this->line("→ {$step['label']} <fg=gray>({$step['command']})</>");
            $lastRun = (int) KpiImportRun::max('id');
            $started = microtime(true);
            $output  = new BufferedOutput();
            $code    = Artisan::call($step['command'], $step['args'] + $common, $output);
            $seconds = round(microtime(true) - $started, 1);
            $text    = trim($output->fetch());

            if ($this->option('detalle') && $text !== '') {
                $this->line($text);
            }

            $runs = KpiImportRun::where('id', '>', $lastRun)->orderBy('id')->get();
            $saved = $runs->isEmpty() ? '' : $runs->map(fn ($r) => "#{$r->id}: " . ($r->dry_run
                ? number_format((int) $r->rows_read) . ' leídos (dry-run)'
                : (int) $r->results_saved . ' reales, ' . (int) $r->targets_saved . ' metas' . ($r->rows_skipped ? ", {$r->rows_skipped} omitidos" : '')))->join(' · ');

            if ($code === self::SUCCESS) {
                $status[$key] = 'ok';
                $rows[] = [$step['label'], '<fg=green>ok</>', $this->lastLine($text), $saved, "{$seconds} s"];
            } else {
                $status[$key] = 'error';
                $failed = true;
                $rows[] = [$step['label'], '<fg=red>error</>', $this->lastLine($text), $saved, "{$seconds} s"];
                if (! $this->option('detalle') && $text !== '') {
                    $this->error(collect(explode("\n", $text))->take(-8)->join("\n"));
                }
            }
        }

        $this->newLine();
        $this->table(['Paso', 'Estado', 'Nota', 'Bitácora', 'Tiempo'], $rows);

        if ($failed) {
            $this->error('Hubo pasos con error: corrígelos y vuelve a correr el cierre (cada carga reemplaza su propio dato del mes).');
            return self::FAILURE;
        }
        $this->info($this->option('dry-run')
            ? 'Dry-run: no se guardó nada. Quita --dry-run para cargar.'
            : 'Listo. Revisa las boletas y, si todo cuadra, cierra el mes en "Captura de KPIs".');

        return self::SUCCESS;
    }

    /** Última línea con texto de la salida de un comando (su resumen), sin estilos. */
    private function lastLine(string $text): string
    {
        $line = collect(explode("\n", $text))->map(fn ($l) => trim(strip_tags($l)))
            ->reject(fn ($l) => $l === '' || str_starts_with($l, '+') || str_starts_with($l, '|'))
            ->last() ?? '';

        return mb_strimwidth($line, 0, 90, '…');
    }
}
