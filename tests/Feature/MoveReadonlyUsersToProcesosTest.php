<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Solo Vista con solo Procesos y Auditorías (users:readonly-to-procesos).
 */
class MoveReadonlyUsersToProcesosTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIRMATION = 'Se cambiarán 2 usuarios Solo Vista a solo Procesos y Auditorías (pierden Fiscal, Regulatorio y los demás módulos). ¿Continuar?';

    private Group $group;

    private Company $videnci;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->group = Group::create(['name' => 'VIGIA', 'slug' => 'vigia', 'is_active' => true]);
        $this->videnci = Company::create(['name' => 'VIDENCI', 'group_id' => $this->group->id]);

        foreach (['admin' => 'Administrador', 'operative' => 'Operativo', 'readonly' => 'Solo Vista', 'auditor' => 'Auditor'] as $slug => $name) {
            Role::create(['slug' => $slug, 'name' => $name]);
        }
    }

    /** Usuario de VIDENCI con Fiscal y Regulatorio, como los dejó la carga masiva. */
    private function user(string $email, string $role = 'readonly', array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'email'          => $email,
            'role_id'        => Role::where('slug', $role)->value('id'),
            'company_id'     => $this->videnci->id,
            'group_id'       => $this->group->id,
            'scope_level'    => 'company',
            'module_access'  => 'cumplimiento',
            'portal_modules' => ['fiscal', 'regulatorio'],
        ]);
    }

    private function modules(User $user): array
    {
        $user->refresh();

        return [$user->module_access, $user->portal_modules];
    }

    public function test_en_modo_prueba_muestra_a_quien_cambiaria_sin_guardar(): void
    {
        $ana = $this->user('ana@vigia.com.mx');
        $this->user('luis@vigia.com.mx', attributes: ['company_id' => null, 'scope_level' => 'group']);

        $this->artisan('users:readonly-to-procesos', ['--dry-run' => true])
            ->expectsOutputToContain('[Prueba] Grupo VIGIA')
            ->expectsOutputToContain('Se quedarían con solo Procesos y Auditorías: 2')
            ->expectsOutputToContain('Cumplimiento Fiscal + Cumplimiento Regulatorio')
            ->expectsOutputToContain('Todo el grupo VIGIA')
            ->expectsOutputToContain('No se guardó nada. Sin --dry-run se cambiarían 2 usuarios.')
            ->assertSuccessful();

        $this->assertSame(['cumplimiento', ['fiscal', 'regulatorio']], $this->modules($ana));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_deja_a_los_solo_vista_del_grupo_con_solo_procesos_y_guarda_un_respaldo(): void
    {
        $ana  = $this->user('ana@vigia.com.mx');
        $luis = $this->user('luis@vigia.com.mx', attributes: ['module_access' => 'all', 'portal_modules' => null]);
        $ya   = $this->user('ya@vigia.com.mx', attributes: ['module_access' => 'procesos', 'portal_modules' => null]);

        // No se tocan: otros roles y otro grupo.
        $admin     = $this->user('admin@vigia.com.mx', 'admin');
        $operative = $this->user('operativo@vigia.com.mx', 'operative');
        $intera    = Group::create(['name' => 'INTERA', 'slug' => 'intera', 'is_active' => true]);
        $otro      = $this->user('otro@intera.mx', attributes: ['group_id' => $intera->id, 'company_id' => null, 'scope_level' => 'group']);
        $yaUpdatedAt = $ya->updated_at;
        $this->travel(5)->minutes(); // Si se tocara a $ya, su updated_at cambiaría.

        $this->artisan('users:readonly-to-procesos')
            ->expectsOutputToContain('Todos los módulos')
            ->expectsOutputToContain('Ya tienen solo Procesos y Auditorías (no se tocan): 1')
            ->expectsConfirmation(self::CONFIRMATION, 'yes')
            ->expectsOutputToContain('Listo: 2 usuarios Solo Vista quedaron con solo Procesos y Auditorías.')
            ->assertSuccessful();

        $this->assertSame(['procesos', null], $this->modules($ana));
        $this->assertSame(['procesos', null], $this->modules($luis));
        $this->assertEquals($yaUpdatedAt, $ya->fresh()->updated_at);

        foreach ([$admin, $operative, $otro] as $untouched) {
            $this->assertSame(['cumplimiento', ['fiscal', 'regulatorio']], $this->modules($untouched));
        }

        // Respaldo con los módulos que tenía cada uno.
        $files = Storage::disk('local')->files('respaldos');
        $this->assertCount(1, $files);
        $rows = array_map('str_getcsv', array_filter(explode("\n", Storage::disk('local')->get($files[0]))));
        $this->assertSame(['id', 'email', 'name', 'module_access', 'portal_modules'], $rows[0]);
        $this->assertEqualsCanonicalizing([
            [(string) $ana->id, 'ana@vigia.com.mx', $ana->name, 'cumplimiento', '["fiscal","regulatorio"]'],
            [(string) $luis->id, 'luis@vigia.com.mx', $luis->name, 'all', ''],
        ], array_slice($rows, 1));
    }

    public function test_si_no_se_confirma_no_cambia_nada(): void
    {
        $ana = $this->user('ana@vigia.com.mx');
        $this->user('luis@vigia.com.mx');

        $this->artisan('users:readonly-to-procesos')
            ->expectsConfirmation(self::CONFIRMATION, 'no')
            ->expectsOutput('No se hizo nada.')
            ->assertSuccessful();

        $this->assertSame(['cumplimiento', ['fiscal', 'regulatorio']], $this->modules($ana));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_se_salta_a_quien_su_licencia_no_incluye_procesos(): void
    {
        $ana = $this->user('ana@vigia.com.mx');
        $this->group->licenses()->create([
            'includes_procesos' => false, 'price' => 0, 'status' => 'active',
            'activated_at' => now()->subMonth(), 'expires_at' => now()->addYear(), 'activated_by' => $ana->id,
        ]);

        $this->artisan('users:readonly-to-procesos')
            ->expectsOutputToContain('Se saltan porque la licencia de su empresa no incluye Procesos (se quedan como están): 1')
            ->expectsOutputToContain('VIDENCI: 1')
            ->expectsOutput('No hay usuarios Solo Vista que cambiar.')
            ->assertSuccessful();

        $this->assertSame(['cumplimiento', ['fiscal', 'regulatorio']], $this->modules($ana));
    }
}
