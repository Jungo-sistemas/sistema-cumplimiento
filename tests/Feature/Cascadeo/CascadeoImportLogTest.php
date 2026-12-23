<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\ImportLog;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pantalla "Cargas": lo que tiene el mes por fuente y la bitácora (cascadeo_import_runs). */
class CascadeoImportLogTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private OrgNode $zona;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        foreach (['kpi', 'admin'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }
        config(['cascadeo.company_ids' => [$this->company->id]]);
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $dir        = OrgNode::create(['company_id' => $this->company->id, 'kind' => OrgNode::KIND_DIRECCION, 'name' => 'Dirección', 'external_key' => '06']);
        $this->zona = OrgNode::create(['company_id' => $this->company->id, 'parent_id' => $dir->id, 'kind' => OrgNode::KIND_ZONA, 'name' => 'Zona 01', 'external_key' => '06-01']);

        $this->admin = $this->user('admin');
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role_id' => Role::where('slug', $role)->value('id'), 'company_id' => $this->company->id, 'group_id' => $this->company->group_id,
            'scope_level' => 'company', 'module_access' => 'cumplimiento',
        ]);
    }

    private function importRun(string $file, string $origin = 'cubo', array $extra = []): KpiImportRun
    {
        return KpiImportRun::create($extra + ['file_name' => $file, 'origin' => $origin, 'status' => 'ok']);
    }

    private function storeResult(KpiImportRun $run, OrgNode $node, string $key, int $month = 10): void
    {
        KpiResult::create([
            'org_node_id' => $node->id, 'kpi_definition_id' => KpiDefinition::where('key', $key)->value('id'),
            'year' => 2026, 'month' => $month, 'week' => KpiResult::WEEK_MONTHLY, 'value' => 1, 'origin' => $run->origin, 'import_run_id' => $run->id,
        ]);
    }

    public function test_each_loader_name_maps_to_its_source(): void
    {
        $cases = [
            'VentasSup_20261124_Jungo.txt'                            => 'cubo',
            'dashboard KPI · kpi_detail_items'                        => 'kpi',
            'Plan de venta 2026 (Plataforma KPI)'                     => 'plan',
            'Finanzas OCTUBRE'                                        => 'finanzas',
            'utilidadsupervisor_ajustado_2026_1105.json (ajustado, con planta)' => 'utilidad',
            'metas_credito_supervisor_2026_10.json'                   => 'credito',
            'meta_x_supervisor_todoaslaszonas_202610.csv'             => 'contado',
        ];
        foreach ($cases as $file => $source) {
            $this->assertSame($source, ImportLog::source(new KpiImportRun(['file_name' => $file, 'origin' => 'cubo'])), $file);
        }

        // Las metas de nuevos clientes dicen "crédito" pero son su propia fuente
        $this->assertSame('nuevos', ImportLog::source(new KpiImportRun(['file_name' => 'Metas nuevos clientes 2026 (promedio feb–ago + 5 %, solo crédito)', 'origin' => 'manual'])));
        foreach (['Captura en pantalla', 'Validación de capturas', 'Captura Cascadeo 2026.xlsx'] as $file) {
            $this->assertSame('captura', ImportLog::source(new KpiImportRun(['file_name' => $file, 'origin' => 'manual'])), $file);
        }
    }

    public function test_the_month_shows_what_each_source_left_and_the_log_lists_the_runs(): void
    {
        $cubo = $this->importRun('VentasSup_20261031_Jungo.txt', 'cubo', ['user_id' => $this->admin->id, 'rows_read' => 1200, 'results_saved' => 2]);
        $this->storeResult($cubo, $this->zona, 'litros_vendidos');
        $this->storeResult($cubo, $this->zona, 'accidentes');
        KpiTarget::create(['org_node_id' => $this->zona->id, 'kpi_definition_id' => KpiDefinition::where('key', 'litros_vendidos')->value('id'),
            'year' => 2026, 'month' => 10, 'target' => 5, 'origin' => 'manual', 'import_run_id' => $this->importRun('Captura en pantalla', 'manual')->id]);

        $this->importRun('Finanzas OCTUBRE', 'cubo', ['status' => 'failed', 'errors' => ['No se encontró el ER de octubre']]);
        $this->importRun('VentasSup_20261107_Jungo.txt', 'cubo', ['dry_run' => true, 'rows_read' => 900]);

        // Otra empresa: su carga no se ve aquí
        $other = Company::create(['name' => 'Otra', 'group_id' => $this->company->group_id]);
        $node  = OrgNode::create(['company_id' => $other->id, 'kind' => OrgNode::KIND_ZONA, 'name' => 'Zona X', 'external_key' => '99']);
        $this->storeResult($this->importRun('VentasSup_ajena.txt'), $node, 'litros_vendidos');

        $page = $this->actingAs($this->admin)->get(route('cascadeo.imports.index', ['periodo' => '2026-10']));

        $page->assertOk()
            ->assertSee('Octubre 2026: datos por fuente')
            ->assertSee('VentasSup_20261031_Jungo.txt')
            ->assertSee('Captura en pantalla')
            ->assertSee('Sin datos de octubre 2026')          // Finanzas no dejó nada
            ->assertSee('No se encontró el ER de octubre')
            ->assertSee('Falló')
            ->assertDontSee('VentasSup_20261107_Jungo.txt')   // pruebas ocultas por omisión
            ->assertDontSee('VentasSup_ajena.txt');

        $rows = $page->viewData('month');
        $this->assertSame(2, $rows['cubo']['results']);
        $this->assertSame($cubo->id, $rows['cubo']['last']->id);
        $this->assertSame(1, $rows['captura']['targets']);
        $this->assertNull($rows['finanzas']['last']);

        $this->actingAs($this->admin)->get(route('cascadeo.imports.index', ['pruebas' => 1]))
            ->assertSee('VentasSup_20261107_Jungo.txt')->assertSee('Prueba');

        $this->actingAs($this->admin)->get(route('cascadeo.imports.index', ['fuente' => 'finanzas']))
            ->assertSee('Finanzas OCTUBRE')->assertDontSee('VentasSup_20261031_Jungo.txt');

        $this->actingAs($this->admin)->get(route('cascadeo.imports.index', ['estado' => 'failed']))
            ->assertSee('Finanzas OCTUBRE')->assertDontSee('VentasSup_20261031_Jungo.txt');
    }

    public function test_only_the_admin_sees_the_log(): void
    {
        $this->actingAs($this->user('kpi'))->get(route('cascadeo.imports.index'))->assertForbidden();
    }
}
