<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Models\KpiCapturePermission;
use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Permisos de captura y validación de reales de captura manual para una persona (ver
 * CaptureRights). Las reglas por nivel (gerente de zona: accidentes e incidentes; dirección
 * valida) están en config cascadeo.captura y no necesitan esto.
 *
 *   php artisan cascadeo:permisos listar
 *   php artisan cascadeo:permisos agregar --correo=rh@empresa.com --kpi=rotacion_personal --kpi=cobertura_posiciones
 *   php artisan cascadeo:permisos agregar --correo=pmo@empresa.com --kpi=proyecto_mdi_470 --nodo=06-CENTRO
 *   php artisan cascadeo:permisos agregar --correo=persona@empresa.com --rol=valida
 *   php artisan cascadeo:permisos quitar --correo=rh@empresa.com --kpi=rotacion_personal
 */
class CascadeoPermisos extends Command
{
    protected $signature = 'cascadeo:permisos
                            {accion : listar | agregar | quitar}
                            {--correo= : Correo de la persona}
                            {--rol=captura : captura | valida}
                            {--kpi=* : Clave del KPI (se puede repetir). Sin --kpi: todos los de captura manual}
                            {--nodo= : Clave o id del nodo (aplica a él y a los de abajo). Sin --nodo: toda la empresa}';

    protected $description = 'Da, quita o lista permisos para capturar o validar reales del Cascadeo';

    public function handle(): int
    {
        $action = $this->argument('accion');

        if ($action === 'listar') {
            return $this->list();
        }
        if (! in_array($action, ['agregar', 'quitar'], true)) {
            $this->error('La acción debe ser listar, agregar o quitar.');
            return self::FAILURE;
        }

        $role = $this->option('rol');
        if (! in_array($role, [KpiCapturePermission::ROLE_CAPTURE, KpiCapturePermission::ROLE_VALIDATE], true)) {
            $this->error('--rol debe ser captura o valida.');
            return self::FAILURE;
        }

        $user = User::where('email', (string) $this->option('correo'))->first();
        if (! $user) {
            $this->error('No existe un usuario con ese correo (--correo). Créalo antes desde Usuarios o con cascadeo:usuarios.');
            return self::FAILURE;
        }

        $node = null;
        if ($value = $this->option('nodo')) {
            $node = OrgNode::where('external_key', $value)->first() ?? (ctype_digit($value) ? OrgNode::find((int) $value) : null);
            if (! $node) {
                $this->error("No existe el nodo {$value}.");
                return self::FAILURE;
            }
        }

        $definitions = [null];
        if ($keys = $this->option('kpi')) {
            $definitions = KpiDefinition::whereIn('key', $keys)->get();
            if ($missing = array_diff($keys, $definitions->pluck('key')->all())) {
                $this->error('No existen estos KPIs: ' . implode(', ', $missing));
                return self::FAILURE;
            }
            $definitions = $definitions->all();
        }

        foreach ($definitions as $definition) {
            $keys = ['user_id' => $user->id, 'role' => $role, 'kpi_definition_id' => $definition?->id, 'org_node_id' => $node?->id];
            if ($action === 'agregar') {
                KpiCapturePermission::firstOrCreate($keys);
            } else {
                KpiCapturePermission::where($keys)->delete();
            }
        }

        $this->info(sprintf('%s: %s %s %s en %s.',
            $action === 'agregar' ? 'Listo' : 'Quitado',
            $user->name,
            $role === KpiCapturePermission::ROLE_CAPTURE ? 'captura' : 'valida',
            $this->option('kpi') ? implode(', ', $this->option('kpi')) : 'todos los KPIs de captura manual',
            $node ? "{$node->name} y lo de abajo" : 'toda la empresa'
        ));

        return self::SUCCESS;
    }

    private function list(): int
    {
        $this->line('Reglas por nivel (config cascadeo.captura):');
        foreach (config('cascadeo.captura.por_nivel', []) as $kpi => $kind) {
            $this->line("  · {$kpi}: lo captura el responsable de cada {$kind} (su nodo y los de abajo)");
        }
        $this->line('  · Validan los responsables de ' . config('cascadeo.captura.valida_nivel') . ' en su rama, y el admin de la empresa.');

        $rows = KpiCapturePermission::with(['user:id,name,email', 'definition:id,key', 'node:id,name'])->orderBy('user_id')->get();
        if ($rows->isEmpty()) {
            $this->line('Sin permisos asignados a personas.');
            return self::SUCCESS;
        }

        $this->table(['Persona', 'Correo', 'Rol', 'KPI', 'Nodo'], $rows->map(fn ($p) => [
            $p->user?->name, $p->user?->email, $p->role, $p->definition?->key ?? 'todos (manuales)', $p->node?->name ?? 'toda la empresa',
        ]));

        return self::SUCCESS;
    }
}
