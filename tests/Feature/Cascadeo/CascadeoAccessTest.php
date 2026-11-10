<?php

namespace Tests\Feature\Cascadeo;

use App\Models\Company;
use App\Models\Group;
use App\Models\JobPosition;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoJobPositionSeeder;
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
        $this->actingAs($superadmin)->get(route('superadmin.dashboard'))->assertSee('Cascadeo de objetivos');

        config(['cascadeo.enabled' => false]);

        $this->assertFalse($this->makeUser('kpi', $this->mdi)->isKpi());
        $this->assertFalse($this->makeUser('admin', $this->mdi)->canManageCascadeo());
        $this->assertFalse($superadmin->canAccessCascadeo());
        $this->actingAs($superadmin)->get(route('superadmin.dashboard'))->assertOk()->assertDontSee('Cascadeo de objetivos');
    }

    public function test_cascadeo_is_its_own_module_in_the_selector(): void
    {
        $admin = $this->makeUser('admin', $this->mdi);

        // En Cumplimiento: el Cascadeo solo aparece en el selector, no en el menú lateral
        $this->actingAs($admin)->get(route('assets.index'))
            ->assertOk()
            ->assertSee(route('cascadeo.index'), false)
            ->assertDontSee('Resumen del Cascadeo');

        // En el Cascadeo: su propio menú, sin los enlaces de Cumplimiento
        $this->actingAs($admin)->get(route('cascadeo.index'))
            ->assertOk()
            ->assertSee('Resumen del Cascadeo')
            ->assertSee('Captura de objetivos')
            ->assertDontSee('Energético');

        // Quien no tiene acceso al Cascadeo no lo ve en el selector
        $this->actingAs($this->makeUser('operative', $this->mdi))->get(route('assets.index'))
            ->assertOk()
            ->assertDontSee(route('cascadeo.index'), false);
    }

    public function test_cascadeo_access_does_not_depend_on_module_access(): void
    {
        // Un usuario kpi marcado "Solo Procesos" entra igual: el Cascadeo usa sus propias reglas
        $kpi = $this->makeUser('kpi', $this->mdi);
        $kpi->update(['module_access' => 'procesos']);

        // y en el selector solo ve el Cascadeo (ni Procesos ni Cumplimiento)
        $this->actingAs($kpi)->get(route('cascadeo.index'))
            ->assertOk()
            ->assertSee('Resumen del Cascadeo')
            ->assertDontSee(route('processes.dashboard'), false)
            ->assertDontSee('>Cumplimiento<', false)
            ->assertDontSee('Energético');
    }

    public function test_cascadeo_positions_are_seeded_and_excluded_from_approval_positions(): void
    {
        JobPosition::create(['group_id' => $this->mdi->group_id, 'slug' => 'gerente', 'name' => 'Gerente']);

        $this->seed(CascadeoJobPositionSeeder::class);

        $this->assertSame(
            4,
            JobPosition::where('group_id', $this->mdi->group_id)
                ->whereIn('slug', array_keys(JobPosition::CASCADEO_POSITIONS))
                ->count()
        );

        $this->assertSame(
            ['gerente'],
            JobPosition::where('group_id', $this->mdi->group_id)->approval()->pluck('slug')->all()
        );
    }
}
