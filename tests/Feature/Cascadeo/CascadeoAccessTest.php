<?php

namespace Tests\Feature\Cascadeo;

use App\Models\Company;
use App\Models\Group;
use App\Models\JobPosition;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CascadeoAccessTest extends TestCase
{
    use RefreshDatabase;

    private Company $mdi;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $group              = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->mdi          = Company::create(['name' => 'MERCANTIL DISTRIBUIDORA', 'group_id' => $group->id]);
        $this->otherCompany = Company::create(['name' => 'Otra', 'group_id' => $group->id]);

        foreach (['superadmin', 'admin', 'operative', 'readonly', 'kpi'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }

        config(['cascadeo.company_ids' => [$this->mdi->id]]);
    }

    private function makeUser(string $role, ?Company $company, string $scope = 'company'): User
    {
        return User::factory()->create([
            'role_id'       => Role::where('slug', $role)->value('id'),
            'company_id'    => $company?->id,
            'group_id'      => $company?->group_id,
            'scope_level'   => $scope,
            'module_access' => 'cumplimiento',
            'status'        => 'active',
        ]);
    }

    public function test_kpi_user_of_enabled_company_sees_cascadeo(): void
    {
        $this->actingAs($this->makeUser('kpi', $this->mdi))
            ->get(route('cascadeo.index'))
            ->assertOk()
            ->assertSee('Cascadeo de objetivos')
            ->assertDontSee('Energético');
    }

    public function test_kpi_user_is_sent_back_to_cascadeo_from_other_sections(): void
    {
        $user = $this->makeUser('kpi', $this->mdi);

        foreach (['/dashboard', '/assets', '/documents', '/procesos'] as $uri) {
            $this->actingAs($user)->get($uri)->assertRedirect(route('cascadeo.index'));
        }
    }

    public function test_kpi_user_of_other_company_is_forbidden(): void
    {
        $this->actingAs($this->makeUser('kpi', $this->otherCompany))
            ->get(route('cascadeo.index'))
            ->assertForbidden();
    }

    public function test_admin_of_enabled_company_and_superadmin_have_access(): void
    {
        $this->actingAs($this->makeUser('admin', $this->mdi))
            ->get(route('cascadeo.index'))
            ->assertOk();

        $this->actingAs($this->makeUser('superadmin', null, 'global'))
            ->get(route('cascadeo.index'))
            ->assertOk();
    }

    public function test_other_roles_and_other_companies_are_forbidden(): void
    {
        $this->actingAs($this->makeUser('operative', $this->mdi))
            ->get(route('cascadeo.index'))
            ->assertForbidden();

        $this->actingAs($this->makeUser('admin', $this->otherCompany))
            ->get(route('cascadeo.index'))
            ->assertForbidden();
    }

    public function test_nobody_but_superadmin_has_access_when_no_company_is_configured(): void
    {
        config(['cascadeo.company_ids' => []]);

        $this->actingAs($this->makeUser('admin', $this->mdi))
            ->get(route('cascadeo.index'))
            ->assertForbidden();
    }

    public function test_switched_off_module_is_hidden_for_everyone(): void
    {
        $superadmin = $this->makeUser('superadmin', null, 'global');
        // El superadmin no tiene selector: el Cascadeo va en su menú, debajo de Sistema
        $this->actingAs($superadmin)->get(route('superadmin.dashboard'))->assertSee(route('cascadeo.summary'), false);

        config(['cascadeo.enabled' => false]);

        $this->assertFalse($this->makeUser('kpi', $this->mdi)->isKpi());
        $this->assertFalse($this->makeUser('admin', $this->mdi)->canManageCascadeo());
        $this->assertFalse($superadmin->canAccessCascadeo());
        $this->actingAs($superadmin)->get(route('superadmin.dashboard'))->assertOk()->assertDontSee(route('cascadeo.summary'), false);
    }

    public function test_cascadeo_is_the_cascadeo_section_of_objetivos(): void
    {
        $admin = $this->makeUser('admin', $this->mdi);

        // En Regulatorio: Objetivos en el selector lleva al Cascadeo; su menú no sale ahí
        $this->actingAs($admin)->get(route('assets.index'))
            ->assertOk()
            ->assertSee(route('cascadeo.index'), false)
            ->assertDontSee(route('cascadeo.summary'), false);

        // En el Cascadeo: el menú de Objetivos, con la sección Cascadeo real en lugar de su "Próximamente"
        $this->actingAs($admin)->get(route('cascadeo.index'))
            ->assertOk()
            ->assertSee(route('cascadeo.summary'), false)
            ->assertSee('Captura de KPIs')
            ->assertSee(route('coming-soon', ['section' => 'planeacion-estrategica']), false)
            ->assertSee(route('coming-soon', ['section' => 'hoshin']), false)
            ->assertDontSee(route('coming-soon', ['section' => 'cascadeo']), false);

        // Quien no tiene acceso al Cascadeo ve el "Próximamente" de productivo
        $this->actingAs($this->makeUser('operative', $this->mdi))->get(route('coming-soon', ['section' => 'hoshin']))
            ->assertOk()
            ->assertDontSee(route('cascadeo.index'), false)
            ->assertSee(route('coming-soon', ['section' => 'cascadeo']), false);
    }

    public function test_admin_without_objetivos_does_not_see_cascadeo(): void
    {
        // Los módulos del portal se asignan por usuario: sin Objetivos, sin Cascadeo en el menú
        $admin = $this->makeUser('admin', $this->mdi);
        $admin->update(['portal_modules' => ['regulatorio']]);

        $this->actingAs($admin)->get(route('assets.index'))
            ->assertOk()
            ->assertDontSee(route('cascadeo.index'), false);

        // ni entrando directo por la URL
        $this->actingAs($admin)->get(route('cascadeo.index'))->assertForbidden();
        $this->assertFalse($admin->canManageCascadeo());
    }

    public function test_admin_list_limits_which_admins_see_and_operate_cascadeo(): void
    {
        $listed     = $this->makeUser('admin', $this->mdi);
        $unlisted   = $this->makeUser('admin', $this->mdi);
        $groupAdmin =$this->makeUser('admin', $this->mdi, 'group');

        // Todos tienen Objetivos (portal_modules vacío = todos los módulos); la lista decide
        config(['cascadeo.admins' => [strtolower($listed->email)]]);

        $this->actingAs($listed)->get(route('cascadeo.index'))->assertOk();
        $this->assertTrue($listed->canManageCascadeo());

        foreach ([$unlisted, $groupAdmin] as $admin) {
            $this->actingAs($admin)->get(route('cascadeo.index'))->assertForbidden();
            $this->assertFalse($admin->canManageCascadeo());
            // Sin Cascadeo, Objetivos queda como en productivo ("Próximamente")
            $this->actingAs($admin)->get(route('assets.index'))->assertOk()->assertDontSee(route('cascadeo.index'), false);
        }

        // La lista no aplica al superadmin ni al rol kpi
        $this->actingAs($this->makeUser('superadmin', null, 'global'))->get(route('cascadeo.index'))->assertOk();
        $this->actingAs($this->makeUser('kpi', $this->mdi))->get(route('cascadeo.index'))->assertOk();

        // El correo se compara sin importar mayúsculas
        config(['cascadeo.admins' => [strtolower($unlisted->email)]]);
        $unlisted->update(['email' => strtoupper($unlisted->email)]);
        $this->assertTrue($unlisted->fresh()->canManageCascadeo());
    }

    public function test_kpi_user_only_sees_objetivos(): void
    {
        $kpi = $this->makeUser('kpi', $this->mdi);

        // Selector solo con Objetivos (ni Regulatorio, ni Procesos y Auditorías); Planeación y Hoshin
        // siguen como "Próximamente" y se pueden abrir
        $this->actingAs($kpi)->get(route('cascadeo.index'))
            ->assertOk()
            ->assertSee(route('cascadeo.summary'), false)
            ->assertDontSee(route('assets.index'), false)
            ->assertDontSee(route('mi-espacio.home'), false)
            ->assertDontSee('Procesos y Auditorías');
        $this->actingAs($kpi)->get(route('coming-soon', ['section' => 'hoshin']))->assertOk();
    }

    public function test_cascadeo_seeder_does_not_touch_job_positions(): void
    {
        JobPosition::create(['group_id' => $this->mdi->group_id, 'slug' => 'gerente', 'name' => 'Gerente']);

        $this->seed(CascadeoSeeder::class);

        // Solo el rol kpi y el catálogo: los puestos de productivo quedan como estaban
        $this->assertTrue(Role::where('slug', 'kpi')->exists());
        $this->assertSame(['gerente'], JobPosition::pluck('slug')->all());
    }
}
