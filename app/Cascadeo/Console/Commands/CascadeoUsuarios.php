<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Services\Scorecard;
use App\Cascadeo\Services\UserProvisioner;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Crea los usuarios kpi de gerentes de zona, gerentes regionales y supervisores y los liga a su
 * nodo del organigrama, con el correo de los archivos de origen. Ver UserProvisioner.
 */
class CascadeoUsuarios extends Command
{
    protected $signature = 'cascadeo:usuarios
                            {--zonales= : CSV de gerentes de zona (gerente, correo; el del organigrama)}
                            {--regionales= : CSV de gerentes regionales (regional, correo)}
                            {--supervisores= : CSV de metas de contado de todas las zonas (supervisor, correo)}
                            {--correo-local : Usa <usuario>@example.com en lugar del correo real (ambientes de prueba)}
                            {--dry-run : Muestra lo que haría sin crear nada}';

    protected $description = 'Crea los usuarios del Cascadeo desde el organigrama y los liga a su nodo';

    public function handle(UserProvisioner $provisioner): int
    {
        foreach (['zonales', 'regionales', 'supervisores'] as $option) {
            if (! $this->option($option)) {
                $this->error("Falta --{$option}.");
                return self::FAILURE;
            }
        }

        try {
            $result = $provisioner->provision(
                $this->option('zonales'), $this->option('regionales'), $this->option('supervisores'),
                (bool) $this->option('correo-local'), (bool) $this->option('dry-run')
            );
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->table(['Nivel', 'Persona', 'Correo', 'Acción', 'Nota'], array_map(fn ($r) => [
            Scorecard::levelWithPlace($r['node']), $r['person'], $r['email'] ?? '—', $r['action'], $r['note'] ?? '',
        ], $result['rows']));

        $this->info(($this->option('dry-run') ? 'Dry-run: se crearían ' : 'Creados: ') . "{$result['created']} usuarios; ligados a su nodo: {$result['linked']} existentes.");
        if (! $this->option('dry-run') && $result['created']) {
            $this->line('Los usuarios nuevos entran con "¿Olvidaste tu contraseña?" (contraseña al azar).');
        }

        return self::SUCCESS;
    }
}
