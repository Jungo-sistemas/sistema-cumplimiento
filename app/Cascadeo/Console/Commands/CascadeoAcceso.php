<?php

namespace App\Cascadeo\Console\Commands;

use App\Models\Company;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Diagnóstico de solo lectura: ¿por qué esta persona ve o no ve el Cascadeo? Revisa cada candado de
 * HasCascadeo (módulo encendido, rol, CASCADEO_ADMINS, área, módulo Objetivos, alcance a la empresa)
 * y dice qué cambiar. No modifica nada.
 */
class CascadeoAcceso extends Command
{
    protected $signature = 'cascadeo:acceso {correo : Correo del usuario}';

    protected $description = 'Explica por qué un usuario ve o no ve el Cascadeo (solo lectura)';

    public function handle(): int
    {
        $user = User::with(['role', 'company', 'companies'])->where('email', $this->argument('correo'))->first();
        if (! $user) {
            $this->error('No existe un usuario con ese correo.');
            return self::FAILURE;
        }

        $role      = $user->role?->slug;
        $admins    = config('cascadeo.admins', []);
        $companies = Company::whereIn('id', config('cascadeo.company_ids', []))->get();
        $ok        = fn (bool $v) => $v ? 'sí' : 'NO';

        $rows = [
            ['Cascadeo encendido (CASCADEO_ENABLED)', $ok((bool) config('cascadeo.enabled')), 'Poner CASCADEO_ENABLED=true'],
            ['Empresas del Cascadeo (CASCADEO_COMPANY_IDS)', $companies->map(fn ($c) => "{$c->id} {$c->name}")->implode(', ') ?: 'NINGUNA', 'Poner el id de MDI'],
            ['Rol', (string) $role, 'Debe ser admin (o superadmin, o kpi para los del piloto)'],
            ['Estado de la cuenta', (string) $user->status, 'Debe estar activa'],
        ];

        if ($role === 'admin') {
            $rows[] = ['Está en CASCADEO_ADMINS', $admins === [] ? 'lista vacía (cualquier admin)' : $ok(in_array(strtolower($user->email), $admins, true)), 'Agregar su correo a CASCADEO_ADMINS y config:clear'];
            $rows[] = ['Área Cumplimiento (module_access)', $ok($user->canAccessModule('cumplimiento')) . " ({$user->module_access})", 'En Usuarios: área "Todas" o "Cumplimiento"'];
            $rows[] = ['Módulo Objetivos (portal_modules)', $ok($user->canEnterPortalModule('objetivos')) . ' (' . ($user->portal_modules === null ? 'todos' : implode(', ', $user->portal_modules)) . ')', 'En Usuarios: marcar Objetivos'];
        }

        // Director de grupo: entra y edita por su correo, sin importar rol de admin ni alcance a la empresa
        $directors = config('cascadeo.grupo.directores', []);
        if (in_array(strtolower(trim((string) $user->email)), $directors, true)) {
            $rows[] = ['Director de grupo (CASCADEO_DIRECTORES_GRUPO)', 'sí', ''];
            if ($role !== config('cascadeo.role')) {
                $rows[] = ['Módulo Objetivos (portal_modules)', $ok($user->canEnterPortalModule('objetivos')) . ' (' . ($user->portal_modules === null ? 'todos' : implode(', ', $user->portal_modules)) . ')', 'En Usuarios: área "Todas" o "Cumplimiento" y marcar Objetivos'];
            }
            $rows[] = ['Unidades del grupo cargadas', $ok(\App\Cascadeo\Models\GroupUnit::anyActive()), 'Correr cascadeo:objetivos-grupo'];
        }

        $scope = match ($user->scope_level) {
            'global'    => 'global',
            'group'     => "grupo {$user->group_id}",
            'companies' => 'empresas: ' . $user->companies->pluck('name')->implode(', '),
            default     => 'empresa: ' . ($user->company?->name ?? '—'),
        };
        $director = $user->isCascadeoGroupDirector();
        foreach ($companies as $company) {
            $rows[] = ["Alcanza a {$company->name} (grupo {$company->group_id})", $ok($user->canAccessCompany($company)) . " — su alcance: {$scope}"
                . ($director ? ' (no hace falta: entra como director de grupo)' : ''),
                'En Usuarios: alcance de grupo (el de la empresa) o "varias empresas" incluyéndola'];
        }

        $this->table(['Candado', 'Cómo está', 'Si dice NO'], $rows);

        $this->line('Ve el Cascadeo: ' . $ok($user->canAccessCascadeo()) . ' · Captura, cierra el mes y ve Cargas: ' . $ok($user->canManageCascadeo())
            . ' · Vista de grupo: ' . $ok($user->seesCascadeoGroup()));
        if ($user->canAccessCascadeo()) {
            $this->info('Árbol que ve: ' . $user->cascadeoRootNodes()->pluck('name')->implode(', '));
        }

        return self::SUCCESS;
    }
}
