<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Responsables en Cumplimiento Regulatorio (User::regulatorioResponsiblesFor). Con alcance de grupo
 * salen los usuarios que tienen la empresa (company_id o varias empresas) y pueden trabajar en ella:
 * entrar a ella y a Regulatorio. Así una empresa nueva, sin usuarios propios, tiene de responsable a
 * alguien de otra empresa del grupo (dic 2026: TRANSPORTES MIGAR con un usuario de MIGAR CAPITAL que
 * tiene las dos), no sale quien después recibiría un 403 o no podría entrar, y tampoco los de
 * alcance de grupo sin esa empresa. Con alcance de empresa no cambia nada.
 */
class AssetCreateResponsiblesTest extends TestCase
{
    use RefreshDatabase;

    private Company $migarCapital;
    private Company $transportesMigar;
    private User $admin;
    private User $carlos;
    private Role $operativeRole;
    private int $transporte;

    protected function setUp(): void
    {
        parent::setUp();

        $group = Group::create(['name' => 'VIGIA', 'slug' => 'vigia', 'is_active' => true]);

        $this->migarCapital     = Company::create(['name' => 'MIGAR CAPITAL', 'group_id' => $group->id]);
        $this->transportesMigar = Company::create(['name' => 'TRANSPORTES MIGAR', 'group_id' => $group->id]);

        $adminRole           = Role::create(['name' => 'Administrador', 'slug' => 'admin']);
        $this->operativeRole = Role::create(['name' => 'Operativo', 'slug' => 'operative']);

        $this->admin = User::factory()->create([
            'name' => 'Marlene', 'email' => 'marlene@example.com', 'group_id' => $group->id, 'company_id' => null,
            'scope_level' => 'group', 'status' => 'active', 'role_id' => $adminRole->id,
        ]);

        // Como quedará Carlos en producción: sus dos empresas y Procesos + Cumplimiento.
        $this->carlos = $this->user('Carlos', 'companies', null, [$this->migarCapital, $this->transportesMigar], 'all');

        $this->transporte = DB::table('asset_types')->insertGetId([
            'name' => 'Transporte', 'slug' => 'transporte', 'priority_level' => 1, 'warning_days' => 60, 'danger_days' => 30,
        ]);
        DB::table('requirement_templates')->insert([
            ['name' => 'Permiso de transporte', 'asset_type_id' => $this->transporte, 'category' => 'expediente'],
            ['name' => 'Póliza de seguro', 'asset_type_id' => $this->transporte, 'category' => 'expediente'],
        ]);
    }

    /** @param  list<Company>  $companies */
    private function user(string $name, string $scope, ?Company $company, array $companies = [], ?string $area = 'all', array $extra = []): User
    {
        $user = User::factory()->create([
            'name' => $name, 'group_id' => $this->migarCapital->group_id, 'company_id' => $company?->id,
            'scope_level' => $scope, 'status' => 'active', 'role_id' => $this->operativeRole->id, 'module_access' => $area,
            ...$extra,
        ]);
        $user->companies()->attach(collect($companies)->pluck('id'));

        return $user;
    }

    private function storeAsset(User $as, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as)->post(route('assets.store'), [
            'company_id'            => $this->transportesMigar->id,
            'asset_type_id'         => $this->transporte,
            'name'                  => 'Permiso de transporte Migar',
            'responsible_user_id'   => $this->carlos->id,
            'compliance_start_date' => '2026-12-18',
            'compliance_due_date'   => '2027-12-18',
            ...$overrides,
        ]);
    }

    public function test_con_alcance_de_grupo_solo_salen_quienes_pueden_trabajar_en_la_empresa(): void
    {
        // De grupo, pero con TRANSPORTES MIGAR como su empresa: sí sale.
        $grupoTransportes = $this->user('Grupo Transportes', 'group', $this->transportesMigar);
        $soloCapital   = $this->user('Solo Capital', 'company', $this->migarCapital);
        $soloProcesos  = $this->user('Solo Procesos', 'companies', null, [$this->migarCapital, $this->transportesMigar], 'procesos');
        $sinRegulatorio = $this->user('Sin Regulatorio', 'group', null, [], 'all', ['portal_modules' => ['fiscal']]);
        $auditor       = $this->user('Auditor', 'group', null, [], 'all', [
            'role_id' => Role::create(['name' => 'Auditor', 'slug' => 'auditor'])->id,
        ]);
        $otroGrupo = Group::create(['name' => 'Otro', 'slug' => 'otro', 'is_active' => true]);
        $ajeno = User::factory()->create([
            'name' => 'Ajeno', 'group_id' => $otroGrupo->id, 'scope_level' => 'group', 'status' => 'active',
            'role_id' => $this->operativeRole->id,
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('assets.create', ['company_id' => $this->transportesMigar->id]))
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->carlos->id, $grupoTransportes->id],
            $response->viewData('responsibles')->pluck('id')->all(),
            'Solo quienes tienen la empresa (Carlos y Grupo Transportes); no ' . implode(', ', [
                $this->admin->name . ' (grupo sin la empresa)', $soloCapital->name, $soloProcesos->name,
                $sinRegulatorio->name, $auditor->name, $ajeno->name,
            ]) . '.'
        );
        $response->assertSee('Carlos — ' . $this->carlos->email);
    }

    public function test_con_alcance_de_grupo_se_guarda_el_activo_con_ese_responsable_y_su_checklist(): void
    {
        $this->storeAsset($this->admin)->assertSessionHasNoErrors()->assertRedirect();

        $asset = Asset::where('name', 'Permiso de transporte Migar')->firstOrFail();

        $this->assertSame($this->transportesMigar->id, (int) $asset->company_id);
        $this->assertSame($this->carlos->id, (int) $asset->responsible_user_id);
        $this->assertSame(2, $asset->requirements()->where('company_id', $this->transportesMigar->id)->count());
    }

    public function test_el_responsable_sale_en_las_tareas_y_en_el_requerimiento_y_puede_abrir_el_activo(): void
    {
        $this->storeAsset($this->admin)->assertSessionHasNoErrors();
        $asset = Asset::where('name', 'Permiso de transporte Migar')->firstOrFail();
        $requirement = $asset->requirements()->firstOrFail();

        $tasks = $this->actingAs($this->admin)->get(route('requirements.tasks.create', $requirement))->assertOk();
        $this->assertTrue($tasks->viewData('responsibles')->contains('id', $this->carlos->id));
        $this->assertSame($this->carlos->id, (int) $tasks->viewData('defaultResponsibleId'));

        $show = $this->actingAs($this->admin)->get(route('assets.requirements.show', [$asset, $requirement]))->assertOk();
        $this->assertTrue($show->viewData('responsibles')->contains('id', $this->carlos->id));

        $this->actingAs($this->carlos)->get(route('assets.show', $asset))->assertOk();
    }

    public function test_con_varias_empresas_se_lista_y_se_acepta_a_quien_tiene_la_empresa_en_sus_varias(): void
    {
        $this->storeAsset($this->admin)->assertSessionHasNoErrors();
        $requirement = Asset::where('name', 'Permiso de transporte Migar')->firstOrFail()->requirements()->firstOrFail();

        $tasks = $this->actingAs($this->carlos)->get(route('requirements.tasks.create', $requirement))->assertOk();
        $this->assertTrue($tasks->viewData('responsibles')->contains('id', $this->carlos->id));

        $this->actingAs($this->carlos)->post(route('requirements.tasks.store', $requirement), [
            'title' => 'Subir el permiso', 'responsible_user_id' => $this->carlos->id,
        ])->assertSessionHasNoErrors();

        $this->assertTrue($requirement->tasks()->where('title', 'Subir el permiso')->exists());
    }

    public function test_al_editar_no_desaparece_el_responsable_actual_aunque_ya_no_pase_el_filtro(): void
    {
        $this->storeAsset($this->admin)->assertSessionHasNoErrors();
        $asset = Asset::where('name', 'Permiso de transporte Migar')->firstOrFail();
        $requirement = $asset->requirements()->firstOrFail();

        // Después pasó a "Solo Procesos": ya no entra a Regulatorio, pero sigue asignado.
        $this->carlos->update(['module_access' => 'procesos']);

        $edit = $this->actingAs($this->admin)->get(route('assets.requirements.show', [$asset, $requirement]))->assertOk();
        $this->assertTrue($edit->viewData('responsibles')->contains('id', $this->carlos->id));

        $create = $this->actingAs($this->admin)->get(route('assets.create', ['company_id' => $this->transportesMigar->id]))->assertOk();
        $this->assertFalse($create->viewData('responsibles')->contains('id', $this->carlos->id), 'En un activo nuevo ya no se ofrece.');
    }

    public function test_con_varias_empresas_al_editar_el_activo_se_conserva_el_responsable(): void
    {
        $this->storeAsset($this->admin)->assertSessionHasNoErrors();
        $asset = Asset::where('name', 'Permiso de transporte Migar')->firstOrFail();

        $edit = $this->actingAs($this->carlos)->get(route('assets.edit', $asset))->assertOk();
        $this->assertTrue($edit->viewData('responsibles')->contains('id', $this->carlos->id));

        $this->actingAs($this->carlos)->put(route('assets.update', $asset), [
            'name' => 'Permiso de transporte Migar (editado)', 'asset_type_id' => $this->transporte,
            'responsible_user_id' => $this->carlos->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->carlos->id, (int) $asset->fresh()->responsible_user_id);
    }

    public function test_la_validacion_acepta_al_responsable_del_activo_que_la_pantalla_ofrece(): void
    {
        // El activo es de Marlene (grupo, sin empresa): para Carlos no es de la empresa, pero la
        // pantalla de Nueva tarea la ofrece como responsable del activo y se debe poder guardar.
        $this->storeAsset($this->admin, ['responsible_user_id' => $this->admin->id])->assertSessionHasNoErrors();
        $requirement = Asset::where('name', 'Permiso de transporte Migar')->firstOrFail()->requirements()->firstOrFail();

        $create = $this->actingAs($this->carlos)->get(route('requirements.tasks.create', $requirement))->assertOk();
        $this->assertTrue($create->viewData('responsibles')->contains('id', $this->admin->id));

        $this->actingAs($this->carlos)->post(route('requirements.tasks.store', $requirement), [
            'title' => 'Revisar el permiso', 'responsible_user_id' => $this->admin->id,
        ])->assertSessionHasNoErrors();

        $task = $requirement->tasks()->where('title', 'Revisar el permiso')->firstOrFail();

        $this->actingAs($this->carlos)->put(route('requirements.tasks.update', [$requirement, $task]), [
            'title' => 'Revisar el permiso vigente', 'responsible_user_id' => $this->admin->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Revisar el permiso vigente', $task->fresh()->title);
    }

    public function test_con_alcance_de_empresa_salen_los_de_su_empresa_tambien_con_varias_empresas(): void
    {
        $operativo = $this->user('Operativo Capital', 'company', $this->migarCapital);
        $companero = $this->user('Compañero', 'company', $this->migarCapital);
        $this->user('De Transportes', 'company', $this->transportesMigar);

        $ids = $this->actingAs($operativo)
            ->get(route('assets.create'))
            ->assertOk()
            ->viewData('responsibles')
            ->pluck('id');

        // Los de su empresa: por company_id y Carlos, que la tiene entre sus varias empresas.
        $this->assertEqualsCanonicalizing([$operativo->id, $companero->id, $this->carlos->id], $ids->all());
    }
}
