<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\ContadoTargetImporter;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga las metas mensuales de contado por supervisor (y, con --choferes, por chofer) de la base de
 * metas como meta del KPI de litros de cada supervisor. Ver ContadoTargetImporter.
 */
class CascadeoMetasContado extends Command
{
    protected $signature = 'cascadeo:metas-contado
                            {archivo : CSV de metas por supervisor (tipo, perfil, correo, supervisor, empleados, meta_supervisor; opcional: mes)}
                            {periodo : AAAA-MM para un mes, o AAAA para todos los meses del archivo (columna "mes")}
                            {--choferes= : CSV de metas por chofer (palanca de cumplimiento por chofer)}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Muestra el cruce sin guardar nada}';

    protected $description = 'Carga las metas de contado por supervisor del Cascadeo';

    private const STATUS = [
        'ok'                => 'se carga',
        'manual'            => 'se conserva la meta capturada',
        'no_era_supervisor' => 'no era el supervisor ese mes (se omite)',
        'sin_cruce'         => 'SIN CRUCE',
        'sin_supervisor'    => 'puesto sin supervisor (cuenta para la zona)',
        'error'             => 'meta inválida',
    ];

    public function handle(ContadoTargetImporter $importer): int
    {
        if (! preg_match('/^(\d{4})(?:-(\d{2}))?$/', $this->argument('periodo'), $m) || (isset($m[2]) && ((int) $m[2] < 1 || (int) $m[2] > 12))) {
            $this->error('El periodo debe ser AAAA-MM (un mes) o AAAA (todos los meses del archivo).');
            return self::FAILURE;
        }
        $year  = (int) $m[1];
        $month = isset($m[2]) ? (int) $m[2] : null;

        $user = null;
        if ($email = $this->option('usuario')) {
            $user = User::where('email', $email)->first();
            if (! $user) {
                $this->error("No existe un usuario con el correo {$email}.");
                return self::FAILURE;
            }
        }

        try {
            $result = $importer->import($this->argument('archivo'), $year, $month, $user, (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->table(['Mes', 'Supervisor (CSV)', 'Meta de contado', 'Nodo del Cascadeo', 'Resultado'], array_map(fn ($r) => [
            sprintf('%04d-%02d', $year, $r['month']),
            $r['supervisor'],
            $r['meta'] === null ? '—' : number_format($r['meta'], 0),
            $r['node']?->name ?? '—',
            self::STATUS[$r['status']],
        ], $result['rows']));

        foreach ($result['run']->errors ?? [] as $error) {
            $this->warn($error);
        }
        foreach ($result['notes'] ?? [] as $note) {
            $this->line("<comment>Segmento:</comment> {$note}");
        }

        $run = $result['run'];
        $this->info($run->dry_run ? 'Dry-run: no se guardó nada.' : "Carga #{$run->id}: {$run->targets_saved} metas guardadas.");

        if ($driversFile = $this->option('choferes')) {
            try {
                $drivers = $importer->importDrivers($driversFile, $year, $month, $user, (bool) $this->option('dry-run'));
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());
                return self::FAILURE;
            }

            $this->newLine();
            $this->table(['Supervisor (CSV)', 'Metas por chofer', 'Suma de metas', 'Nodo del Cascadeo', 'Meses omitidos'], array_map(
                fn ($name, $s) => [
                    $name, $s['drivers'], number_format($s['target'], 0), $s['node']?->name ?? 'SIN CRUCE',
                    $s['skipped_months'] ? implode(', ', $s['skipped_months']) : '—',
                ],
                array_keys($drivers['by_supervisor']),
                $drivers['by_supervisor']
            ));
            foreach ($drivers['run']->errors ?? [] as $error) {
                $this->warn($error);
            }
            if (! $drivers['run']->dry_run) {
                $this->info("{$drivers['saved']} metas por chofer guardadas. Corre cascadeo:cubo de cada mes para actualizar la palanca.");
            }
        }

        return $run->errors && ! $run->dry_run && ! $run->targets_saved ? self::FAILURE : self::SUCCESS;
    }
}
