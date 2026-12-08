<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesGroupOption;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use App\Services\LicenseService;
use App\Support\PortalModules;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Deja a los usuarios Solo Vista de un grupo con solo "Procesos y Auditorías" (decisión del 8 de
 * diciembre de 2026). Pierden Cumplimiento Fiscal, Regulatorio y los demás módulos, y toda la
 * plataforma es para ellos Mi espacio. Es lo mismo que marcarles solo esa casilla en Usuarios.
 *
 * No toca otros roles, otros grupos ni a quien ya está así. Se salta a quien su licencia no incluye
 * Procesos, porque se quedaría sin ningún módulo. Antes de cambiar a nadie guarda un respaldo con
 * los módulos que tenía cada uno.
 */
class MoveReadonlyUsersToProcesos extends Command
{
    use ResolvesGroupOption;

    protected $signature = 'users:readonly-to-procesos
                            {--group= : Grupo de los usuarios (por defecto, el de la empresa VIDENCI)}
                            {--dry-run : Muestra a quién cambiaría, sin guardar nada}';

    protected $description = 'Deja a los usuarios Solo Vista con solo el módulo Procesos y Auditorías';

    public function handle(LicenseService $licenses): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $group  = $this->group();

        if (! $group) {
            $this->error('No encontré el grupo (se toma el de la empresa VIDENCI). Pásalo con --group=ID.');

            return self::FAILURE;
        }

        $readonly = Role::where('slug', 'readonly')->first();

        if (! $readonly) {
            $this->error('No existe el rol Solo Vista (readonly).');

            return self::FAILURE;
        }

        // Lo que guarda Usuarios al marcar solo "Procesos y Auditorías".
        $target = PortalModules::fromSelection(['procesos']);

        $users = User::with(['role', 'company'])
            ->where('group_id', $group->id)
            ->where('role_id', $readonly->id)
            ->orderBy('name')
            ->get();

        [$already, $pending] = $users->partition(
            fn (User $user) => $user->module_access === $target['module_access'] && $user->portal_modules === $target['portal_modules']
        );

        // La licencia es la misma para todos los de una empresa: se consulta una vez por empresa.
        $grants = [];
        [$toChange, $withoutLicense] = $pending->partition(function (User $user) use ($licenses, &$grants) {
            return $grants[$user->company_id ?? 'grupo'] ??= $licenses->hasProcesosAccessForUser($user);
        });

        $this->info(($dryRun ? '[Prueba] ' : '') . "Grupo {$group->name} (id {$group->id}) · usuarios Solo Vista: {$users->count()}");
        $this->report($toChange, $already, $withoutLicense, $group);

        if ($dryRun) {
            $this->info('No se guardó nada. Sin --dry-run se cambiarían ' . $this->users($toChange->count()) . '.');

            return self::SUCCESS;
        }

        if ($toChange->isEmpty()) {
            $this->info('No hay usuarios Solo Vista que cambiar.');

            return self::SUCCESS;
        }

        if (! $this->confirm('Se cambiarán ' . $this->users($toChange->count()) . ' Solo Vista a solo Procesos y Auditorías (pierden Fiscal, Regulatorio y los demás módulos). ¿Continuar?')) {
            $this->info('No se hizo nada.');

            return self::SUCCESS;
        }

        $backup = $this->backup($toChange);

        if (! $backup) {
            $this->error('No pude guardar el respaldo en storage/app/private/respaldos. No se cambió a nadie.');

            return self::FAILURE;
        }

        // Un solo UPDATE: cambian todos o ninguno.
        User::whereKey($toChange->modelKeys())->update($target);

        $this->info('Listo: ' . $this->users($toChange->count()) . ' Solo Vista quedaron con solo Procesos y Auditorías.');
        $this->line("Respaldo de los módulos que tenían: {$backup}");

        return self::SUCCESS;
    }

    private function report(Collection $toChange, Collection $already, Collection $withoutLicense, Group $group): void
    {
        $this->newLine();
        $this->line('Se quedarían con solo Procesos y Auditorías: ' . $toChange->count());

        if ($toChange->isNotEmpty()) {
            $this->table(['Módulos que tienen ahora', 'Usuarios'], $this->countBy($toChange, fn (User $user) => $this->modules($user)));
            $this->table(['Empresa', 'Usuarios'], $this->countBy($toChange, fn (User $user) => $this->company($user, $group)));
        }

        if ($already->isNotEmpty()) {
            $this->line('Ya tienen solo Procesos y Auditorías (no se tocan): ' . $already->count());
        }

        if ($withoutLicense->isNotEmpty()) {
            $this->warn('Se saltan porque la licencia de su empresa no incluye Procesos (se quedan como están): ' . $withoutLicense->count());

            foreach ($this->countBy($withoutLicense, fn (User $user) => $this->company($user, $group)) as [$company, $count]) {
                $this->line("  {$company}: {$count}");
            }
        }
    }

    /** @return list<array{0: string, 1: int}> */
    private function countBy(Collection $users, callable $label): array
    {
        return $users->countBy($label)->sortKeys()->map(fn ($count, $key) => [(string) $key, $count])->values()->all();
    }

    private function modules(User $user): string
    {
        $modules = $user->portalModules();

        return match (count($modules)) {
            0                            => '(ninguno)',
            count(PortalModules::LABELS) => 'Todos los módulos',
            default                      => implode(' + ', array_map(fn (string $module) => PortalModules::LABELS[$module], $modules)),
        };
    }

    private function company(User $user, Group $group): string
    {
        return $user->company->name ?? ($user->scope_level === 'companies' ? 'Varias empresas' : "Todo el grupo {$group->name}");
    }

    private function users(int $count): string
    {
        return $count === 1 ? '1 usuario' : "{$count} usuarios";
    }

    /** CSV con los módulos que tenía cada uno, para poder regresarlos. Regresa su ruta, o null si no se pudo guardar. */
    private function backup(Collection $users): ?string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['id', 'email', 'name', 'module_access', 'portal_modules'], ',', '"', '');

        foreach ($users as $user) {
            fputcsv($stream, [
                $user->id,
                $user->email,
                $user->name,
                $user->module_access,
                $user->portal_modules === null ? '' : json_encode($user->portal_modules),
            ], ',', '"', '');
        }

        rewind($stream);
        $file = 'respaldos/solo-vista-a-procesos-' . now()->format('Y-m-d_His') . '.csv';
        $saved = Storage::disk('local')->put($file, stream_get_contents($stream));
        fclose($stream);

        return $saved ? Storage::disk('local')->path($file) : null;
    }
}
