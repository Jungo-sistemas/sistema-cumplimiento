<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiPeriodClosure;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class CascadeoCaptureTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private Company $other;
    private OrgNode $sup;
    private OrgNode $otherSup;
    private User $admin;
    private int $nps;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        $this->other   = Company::create(['name' => 'Otra Empresa', 'group_id' => $group->id]);
        config(['cascadeo.company_ids' => [$this->company->id, $this->other->id]]);

        foreach (['superadmin', 'admin', 'kpi'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }

        $this->seed(CascadeoKpiCatalogSeeder::class);
        $this->nps = KpiDefinition::where('key', 'nps')->value('id');

        $zona = OrgNode::create(['company_id' => $this->company->id, 'kind' => 'zona', 'name' => 'Zona 99']);
        $this->sup = OrgNode::create([
            'company_id' => $this->company->id, 'parent_id' => $zona->id, 'kind' => 'supervisor', 'name' => 'Ratio A', 'segment' => 'atq',
        ]);
        $this->otherSup = OrgNode::create([
            'company_id' => $this->other->id, 'kind' => 'supervisor', 'name' => 'Ratio Otra', 'segment' => 'atq',
        ]);

        $this->admin = $this->user('admin', $this->company);
    }

    private function user(string $role, ?Company $company, string $scope = 'company'): User
    {
        return User::factory()->create([
            'role_id'     => Role::where('slug', $role)->value('id'),
            'company_id'  => $company?->id,
            'group_id'    => $company?->group_id,
            'scope_level' => $scope,
        ]);
    }

    /** Guarda en la vista de resultados o, con vista=metas, en la de metas. */
    private function save(array $values, array $extra = [])
    {
        return $this->actingAs($this->admin)->post(route('cascadeo.capture.save'), [
            'periodo' => '2026-09',
            'empresa' => $this->company->id,
            'values'  => $values,
        ] + $extra);
    }

    private function saveTargets(array $values, array $extra = [])
    {
        return $this->save($values, ['vista' => 'metas'] + $extra);
    }

    public function test_only_the_company_admin_can_capture(): void
    {
        $this->actingAs($this->admin)
            ->get(route('cascadeo.capture.index', ['periodo' => '2026-09']))
            ->assertOk()
            ->assertSee('NPS de su ratio')
            ->assertSee('Supervisor ATQ');

        $this->actingAs($this->user('superadmin', null, 'global'))
            ->get(route('cascadeo.capture.index'))->assertForbidden();

        $this->actingAs($this->user('kpi', $this->company))
            ->get(route('cascadeo.capture.index'))->assertForbidden();
    }

    public function test_saves_targets_and_monthly_results(): void
    {
        $this->saveTargets([$this->sup->id => [$this->nps => ['meta' => '70']]])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->save([$this->sup->id => [$this->nps => ['resultado' => '63']]])
            ->assertSessionHas('success');

        $target = KpiTarget::firstOrFail();
        $result = KpiResult::firstOrFail();

        $this->assertEquals(70, $target->target);
        $this->assertSame(KpiResult::WEEK_MONTHLY, $result->week);
        $this->assertSame('manual', $result->origin);
        $this->assertSame($this->admin->id, $result->captured_by);
        $this->assertSame('Captura en pantalla', KpiImportRun::firstOrFail()->file_name);
        $this->assertSame('manual', $target->origin);
    }

    public function test_only_changed_values_are_written_and_empty_deletes(): void
    {
        $this->saveTargets([$this->sup->id => [$this->nps => ['meta' => '70']]]);
        $this->save([$this->sup->id => [$this->nps => ['resultado' => '63']]]);
        $firstRun = KpiTarget::firstOrFail()->import_run_id;

        // Misma meta: no se reescribe (conserva la carga original). Resultado vacío: se borra.
        $this->saveTargets([$this->sup->id => [$this->nps => ['meta' => '70']]]);
        $this->save([$this->sup->id => [$this->nps => ['resultado' => '']]]);

        $this->assertSame($firstRun, KpiTarget::firstOrFail()->import_run_id);
        $this->assertSame(0, KpiResult::count());
    }

    public function test_invalid_value_saves_nothing(): void
    {
        $this->save([$this->sup->id => [$this->nps => ['resultado' => 'abc']]])
            ->assertSessionHas('capture_errors');

        $this->assertSame(0, KpiTarget::count() + KpiResult::count());
    }

    public function test_closed_month_blocks_manual_capture_but_not_cube_loads(): void
    {
        $this->actingAs($this->admin)->post(route('cascadeo.capture.close'), ['periodo' => '2026-09', 'empresa' => $this->company->id]);
        $this->assertTrue(KpiPeriodClosure::isMonthClosed($this->company->id, 2026, 9));

        // Pantalla
        $this->saveTargets([$this->sup->id => [$this->nps => ['meta' => '70']]])->assertSessionHas('error');
        $this->assertSame(0, KpiTarget::count());

        // Plantilla manual por línea de comandos
        $csv = tempnam(sys_get_temp_dir(), 'cas') . '.csv';
        file_put_contents($csv, "tipo,anio,mes,corte,nodo_id,kpi,valor\nmeta,2026,9,,{$this->sup->id},nps,70\n");
        $this->artisan('cascadeo:import', ['archivo' => $csv])->assertFailed();

        // Cubos: sí entra
        $this->artisan('cascadeo:import', ['archivo' => $csv, '--origen' => 'cubo'])->assertSuccessful();
        $this->assertSame(1, KpiTarget::count());
        @unlink($csv);

        // Reabrir y capturar
        $this->actingAs($this->admin)->post(route('cascadeo.capture.reopen'), ['periodo' => '2026-09', 'empresa' => $this->company->id]);
        $this->save([$this->sup->id => [$this->nps => ['resultado' => '63']]])->assertSessionHas('success');
        $this->assertSame(1, KpiResult::count());
    }

    public function test_template_download_and_upload_restricted_to_own_company(): void
    {
        $this->actingAs($this->admin)
            ->get(route('cascadeo.capture.template', ['periodo' => '2026-09']))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->assertDownload('plantilla_cascadeo_2026-09.csv');

        $file = UploadedFile::fake()->createWithContent('captura.csv',
            "tipo,anio,mes,corte,nodo_id,kpi,valor\n"
            . "meta,2026,9,,{$this->sup->id},nps,70\n"
            . "meta,2026,9,,{$this->otherSup->id},nps,70\n" // nodo de otra empresa
        );

        $this->actingAs($this->admin)
            ->post(route('cascadeo.capture.import'), ['periodo' => '2026-09', 'archivo' => $file])
            ->assertSessionHas('capture_errors');

        $this->assertSame(0, KpiTarget::count());
    }

    public function test_save_and_leave_only_redirects_inside_the_app(): void
    {
        $values = [$this->sup->id => [$this->nps => ['resultado' => '70']]];

        $this->save($values, ['redirect_to' => route('cascadeo.index')])->assertRedirect(route('cascadeo.index'));
        $this->save($values, ['redirect_to' => 'https://evil.example.com'])
            ->assertRedirect(route('cascadeo.capture.index', ['periodo' => '2026-09', 'empresa' => $this->company->id]));
    }

    public function test_targets_tab_lists_every_kpi_with_its_origin(): void
    {
        $litros = KpiDefinition::where('key', 'litros_vendidos')->value('id');
        $run    = KpiImportRun::create(['file_name' => 'metas por supervisor agosto.csv', 'origin' => 'cubo', 'status' => 'ok']);
        KpiTarget::create([
            'org_node_id' => $this->sup->id, 'kpi_definition_id' => $litros, 'year' => 2026, 'month' => 9,
            'target' => 265000, 'origin' => 'cubo', 'import_run_id' => $run->id,
        ]);

        // Resultados: solo KPIs manuales
        $this->actingAs($this->admin)->get(route('cascadeo.capture.index', ['periodo' => '2026-09']))
            ->assertOk()
            ->assertSee('NPS de su ratio')
            ->assertDontSee('Venta de su ratio (litros) vs meta');

        // Metas: también los automáticos, con el origen de su meta
        $this->actingAs($this->admin)->get(route('cascadeo.capture.index', ['periodo' => '2026-09', 'vista' => 'metas']))
            ->assertOk()
            ->assertSee('Venta de su ratio (litros) vs meta')
            ->assertSee('resultado automático')
            ->assertSee('265000')
            ->assertSee('Base de metas');

        // Capturar encima la vuelve manual
        $this->saveTargets([$this->sup->id => [$litros => ['meta' => '300000']]])
            ->assertRedirect(route('cascadeo.capture.index', ['periodo' => '2026-09', 'empresa' => $this->company->id, 'vista' => 'metas']));

        $target = KpiTarget::where('kpi_definition_id', $litros)->firstOrFail();
        $this->assertEquals(300000, $target->target);
        $this->assertSame('manual', $target->origin);
        $this->assertStringStartsWith('Capturada por', $target->originLabel());
    }

    public function test_results_tab_does_not_touch_targets(): void
    {
        $this->saveTargets([$this->sup->id => [$this->nps => ['meta' => '70']]]);

        // Un formulario de resultados no trae metas: no debe borrarlas.
        $this->save([$this->sup->id => [$this->nps => ['resultado' => '63']]]);

        $this->assertSame(1, KpiTarget::count());
        $this->assertSame(1, KpiResult::count());
    }

    public function test_capture_link_only_for_admins(): void
    {
        $this->actingAs($this->admin)->get(route('cascadeo.index'))->assertSee('Captura de objetivos');

        $kpiUser = $this->user('kpi', $this->company);
        $kpiUser->orgNodes()->attach($this->sup->id);
        $this->actingAs($kpiUser)->get(route('cascadeo.index'))->assertDontSee('Captura de objetivos');
    }
}
