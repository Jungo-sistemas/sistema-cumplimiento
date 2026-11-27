<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\Scorecard;
use App\Cascadeo\Services\UserProvisioner;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Liga a una persona con su nodo del Cascadeo cuando no viene en los archivos del organigrama
 * (dirección, o un gerente nuevo antes de que salga en los CSV). Si no existe la crea con rol kpi
 * y solo el módulo Objetivos; su nombre es el que sale en la boleta, el árbol y el resumen.
 *
 *   php artisan cascadeo:ligar direccion@empresa.com 06 --nombre="Nombre Apellido"
 *   php artisan cascadeo:ligar gerente@empresa.com 06-CENTRO --nombre="Nombre Apellido"
 *   php artisan cascadeo:ligar gerente@empresa.com 06-CENTRO --quitar
 *
 * El nodo va por su clave (06 = dirección MDI, 06-CENTRO = región, 06-01 = zona) o por id.
 */
class CascadeoLigar extends Command
{
    protected $signature = 'cascadeo:ligar
                            {correo : Correo de la persona}
                            {nodo : Clave o id del nodo (06 = dirección, 06-CENTRO, 06-01...)}
                            {--nombre= : Nombre completo (obligatorio si el usuario no existe; si existe y es kpi, lo actualiza)}
                            {--quitar : Desliga a la persona del nodo (no borra el usuario)}';

    protected $description = 'Liga una persona a su nodo del Cascadeo (dirección o quien no venga en los CSV)';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('correo')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("Correo no válido: {$email}");
            return self::FAILURE;
        }

        $companyIds = config('cascadeo.company_ids', []);
        $value      = (string) $this->argument('nodo');
        $node = OrgNode::whereIn('company_id', $companyIds)->where('external_key', $value)->first()
            ?? (ctype_digit($value) ? OrgNode::whereIn('company_id', $companyIds)->find((int) $value) : null);
        if (! $node) {
            $this->error("No existe el nodo {$value} en la empresa del Cascadeo.");
            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();
        $name = trim((string) $this->option('nombre'));

        if ($this->option('quitar')) {
            if (! $user || ! $user->orgNodes()->where('cascadeo_org_nodes.id', $node->id)->exists()) {
                $this->warn("{$email} no estaba ligado a {$node->name}.");
                return self::SUCCESS;
            }
            $user->orgNodes()->detach($node->id);
            $this->info("{$user->name} ya no está ligado a {$node->name}. Ahí se muestra: " . Scorecard::responsibleName($node->fresh()));
            return self::SUCCESS;
        }

        if (! $user) {
            if ($name === '') {
                $this->error('El usuario no existe: indica su nombre con --nombre="Nombre Apellido".');
                return self::FAILURE;
            }
            $company = Company::find($node->company_id);
            $roleId  = Role::where('slug', config('cascadeo.role'))->value('id');
            if (! $company || ! $roleId) {
                $this->error('Falta el rol kpi (db:seed --class=CascadeoSeeder).');
                return self::FAILURE;
            }
            $user = UserProvisioner::createUser($name, $email, $company, $roleId);
            $this->info("Usuario creado: {$user->name} <{$email}>, rol kpi. Entra con \"¿Olvidaste tu contraseña?\".");
        } elseif ($name !== '' && $name !== $user->name) {
            if ($user->role?->slug === config('cascadeo.role')) {
                $user->update(['name' => $name]);
                $this->info("Nombre actualizado: {$name}.");
            } else {
                $this->warn("{$email} tiene rol {$user->role?->slug}: no se le cambia el nombre.");
            }
        }

        $others = $node->users()->where('users.id', '!=', $user->id)->pluck('name');
        $user->orgNodes()->syncWithoutDetaching([$node->id]);

        $this->info("{$user->name} ligado a " . Scorecard::levelWithPlace($node) . " ({$node->name}).");
        if ($others->isNotEmpty()) {
            $this->warn('El nodo también tiene a: ' . $others->join(', ') . '. Si ya no le corresponde, quítalo con --quitar.');
        }

        return self::SUCCESS;
    }
}
