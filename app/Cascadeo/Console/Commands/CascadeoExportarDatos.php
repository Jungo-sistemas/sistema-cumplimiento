<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\CascadeoTransfer;
use App\Models\Company;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Exporta los datos del Cascadeo de una empresa a un JSON para llevarlos a otra base (local →
 * producción) con cascadeo:importar-datos. Ver CascadeoTransfer. El archivo trae datos de clientes
 * y nombres reales: no va a git y se borra del servidor después de importar.
 */
class CascadeoExportarDatos extends Command
{
    protected $signature = 'cascadeo:exportar-datos
                            {archivo : Ruta del JSON que se genera (fuera del repositorio o en KPIs/, que no se sube)}
                            {--empresa= : Id de la empresa (por defecto la primera de CASCADEO_COMPANY_IDS)}
                            {--excluir=* : Reales de prueba que no se llevan (la meta del mes sí): kpi@external_key@AAAA-MM}';

    protected $description = 'Exporta organigrama, metas, reales y detalle del Cascadeo a un JSON';

    public function handle(CascadeoTransfer $transfer): int
    {
        $company = Company::find($this->option('empresa') ?: (config('cascadeo.company_ids')[0] ?? null));
        if (! $company) {
            $this->error('No encontré la empresa: pasa --empresa o configura CASCADEO_COMPANY_IDS.');
            return self::FAILURE;
        }

        $path = $this->argument('archivo');
        if (file_exists($path)) {
            $this->error("{$path} ya existe: no se sobrescribe.");
            return self::FAILURE;
        }

        try {
            $data = $transfer->export($company, $this->option('excluir'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        // Con sangría, un campo por línea, para poder revisarlo a mano
        if (file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false) {
            $this->error("No se pudo escribir {$path}.");
            return self::FAILURE;
        }

        $this->table(['Tabla', 'Renglones', 'Suma'], collect($data['manifiesto']['tablas'])->map(fn ($t, $name) => [
            $name, number_format($t['renglones']), $t['suma'] === null ? '—' : number_format($t['suma'], 2),
        ])->values()->all());
        $this->line('Corridas de carga: ' . count($data['tablas']['cascadeo_import_runs']) . ". Excluidos como prueba: {$data['excluidos']}.");
        foreach (array_filter($data['omitidas']) as $table => $count) {
            $this->warn("No se llevan {$count} renglones de {$table} (dependen de usuarios de esta base).");
        }
        $this->info("Listo: {$path} (" . number_format(filesize($path) / 1048576, 1) . ' MB), empresa ' . $company->name . '.');

        return self::SUCCESS;
    }
}
