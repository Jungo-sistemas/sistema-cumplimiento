<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\CascadeoTransfer;
use App\Models\Company;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Importa el JSON de cascadeo:exportar-datos. Sin --meses, solo en una base sin datos del Cascadeo
 * (primer despliegue); con --meses reemplaza solo esos meses. Todo en una transacción que se
 * compara contra el manifiesto del archivo: si algo no cuadra, no queda nada. Ver CascadeoTransfer.
 */
class CascadeoImportarDatos extends Command
{
    protected $signature = 'cascadeo:importar-datos
                            {archivo : JSON de cascadeo:exportar-datos}
                            {--usuario= : Correo del admin a cuyo nombre quedan las cargas y capturas (obligatorio)}
                            {--empresa= : Id de la empresa de destino (por defecto la primera de CASCADEO_COMPANY_IDS)}
                            {--meses= : Solo estos meses, AAAA-MM separados por coma; reemplaza lo que haya en destino}
                            {--reemplazar-capturas : Con --meses, reemplaza también lo capturado a mano en destino}
                            {--dry-run : Hace todo y lo comprueba, pero deshace la transacción}';

    protected $description = 'Importa los datos del Cascadeo desde un JSON de cascadeo:exportar-datos';

    public function handle(CascadeoTransfer $transfer): int
    {
        $user = User::where('email', (string) $this->option('usuario'))->first();
        if (! $user) {
            $this->error('Pasa --usuario con el correo de un usuario que exista (el admin del Cascadeo).');
            return self::FAILURE;
        }

        $company = Company::find($this->option('empresa') ?: (config('cascadeo.company_ids')[0] ?? null));
        if (! $company) {
            $this->error('No encontré la empresa: pasa --empresa o configura CASCADEO_COMPANY_IDS.');
            return self::FAILURE;
        }

        $data = json_decode((string) @file_get_contents($this->argument('archivo')), true);
        if (! is_array($data)) {
            $this->error('No se pudo leer el JSON: ' . $this->argument('archivo'));
            return self::FAILURE;
        }

        $months = $this->option('meses') ? array_filter(array_map('trim', explode(',', $this->option('meses')))) : null;
        $dryRun = (bool) $this->option('dry-run');

        try {
            $report = $transfer->import($data, $company, $user, $months, (bool) $this->option('reemplazar-capturas'), $dryRun);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->line("Archivo generado {$report['generated']}, empresa de origen: {$report['source_company']}.");
        $this->line("Empresa de destino: {$company->name} (id {$company->id}). Cargas a nombre de {$user->email}.");
        $this->line($months ? 'Meses: ' . implode(', ', $months) : 'Import completo.');

        $this->table(['Tabla', 'Renglones', 'Suma', 'Reemplazados'], collect($report['manifest']['tablas'])->map(fn ($t, $name) => [
            $name, number_format($t['renglones']), $t['suma'] === null ? '—' : number_format($t['suma'], 2), $report['replaced'][$name] ?? '—',
        ])->values()->all());
        $this->line("Nodos: {$report['nodes_created']} creados, {$report['nodes_updated']} actualizados. Cuadra con el manifiesto del archivo.");

        $this->info($dryRun ? 'Dry-run: se comprobó todo y se deshizo; no se guardó nada.' : 'Importado.');

        return self::SUCCESS;
    }
}
