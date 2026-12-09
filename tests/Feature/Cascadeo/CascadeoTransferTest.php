<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** cascadeo:exportar-datos y cascadeo:importar-datos: llevar el Cascadeo de local a producción. */
class CascadeoTransferTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;
    private Company $source;
    private User $sourceAdmin;
    private OrgNode $dir;
    private OrgNode $zona;
    private OrgNode $sup;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group  = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->source = Company::create(['name' => 'MERCANTIL DISTRIBUIDORA', 'group_id' => $this->group->id]);
        foreach (['kpi', 'admin'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }
        config(['cascadeo.company_ids' => [$this->source->id]]);
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->sourceAdmin = $this->user('admin', 'mdi@example.com', $this->source);

        $this->dir  = OrgNode::create(['company_id' => $this->source->id, 'kind' => OrgNode::KIND_DIRECCION, 'name' => 'Dirección MDI', 'external_key' => '06', 'is_measured' => true]);
        $this->zona = OrgNode::create(['company_id' => $this->source->id, 'parent_id' => $this->dir->id, 'kind' => OrgNode::KIND_ZONA, 'name' => 'Zona 01', 'external_key' => '06-01', 'is_measured' => true, 'responsible' => 'Gerente Uno']);
        $this->sup  = OrgNode::create(['company_id' => $this->source->id, 'parent_id' => $this->zona->id, 'kind' => OrgNode::KIND_SUPERVISOR, 'name' => 'Supervisor Uno', 'external_key' => '06-01-S1', 'is_measured' => true]);

        // Dirección toma su nombre del usuario ligado (no tiene responsible)
        $this->user('kpi', 'direccion@example.com', $this->source, 'Persona de Dirección')->orgNodes()->attach($this->dir->id);

        $run = KpiImportRun::create(['file_name' => 'VentasSup_202610_Jungo.txt', 'origin' => 'cubo', 'status' => 'ok', 'user_id' => $this->sourceAdmin->id]);
        foreach ([[$this->zona, 9, 100], [$this->zona, 10, 110], [$this->sup, 10, 40]] as [$node, $month, $value]) {
            $this->storeTarget($node, 'litros_vendidos', $month, $value * 2, $run);
            $this->storeResult($node, 'litros_vendidos', $month, $value, $run);
        }
        // Dato de prueba que no se lleva
        $this->storeTarget($this->dir, 'atq_nuevos', 10, 60, null, 'manual');
        $this->storeResult($this->dir, 'atq_nuevos', 10, 44, null, 'manual');

        DB::table('cascadeo_lever_values')->insert(['org_node_id' => $this->sup->id, 'lever_key' => 'venta_cero', 'year' => 2026, 'month' => 10, 'summary' => json_encode(['n' => 3]), 'origin' => 'cubo', 'import_run_id' => $run->id]);
        DB::table('cascadeo_zones')->insert(['zone_key' => '06-01', 'empresa' => '06', 'name' => 'San Nicolás']);
        DB::table('cascadeo_driver_months')->insert(['zone_key' => '06-01', 'year' => 2026, 'month' => 10, 'driver_key' => '140011', 'driver_name' => 'Chofer', 'days_with_sales' => 20, 'liters' => 1500.5]);

        $this->file = tempnam(sys_get_temp_dir(), 'cascadeo') . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function user(string $role, string $email, Company $company, ?string $name = null): User
    {
        return User::factory()->create(array_filter([
            'role_id' => Role::where('slug', $role)->value('id'), 'company_id' => $company->id, 'group_id' => $company->group_id,
            'scope_level' => 'company', 'module_access' => 'cumplimiento', 'email' => $email, 'name' => $name,
        ]));
    }

    private function kpi(string $key): int
    {
        return KpiDefinition::where('key', $key)->value('id');
    }

    private function storeTarget(OrgNode $node, string $key, int $month, float $value, ?KpiImportRun $run, string $origin = 'cubo'): void
    {
        KpiTarget::create(['org_node_id' => $node->id, 'kpi_definition_id' => $this->kpi($key), 'year' => 2026, 'month' => $month, 'target' => $value,
            'origin' => $origin, 'captured_by' => $this->sourceAdmin->id, 'import_run_id' => $run?->id]);
    }

    private function storeResult(OrgNode $node, string $key, int $month, float $value, ?KpiImportRun $run, string $origin = 'cubo'): void
    {
        KpiResult::create(['org_node_id' => $node->id, 'kpi_definition_id' => $this->kpi($key), 'year' => 2026, 'month' => $month, 'week' => KpiResult::WEEK_MONTHLY,
            'value' => $value, 'origin' => $origin, 'captured_by' => $this->sourceAdmin->id, 'import_run_id' => $run?->id]);
    }

    private function export(): void
    {
        $this->artisan('cascadeo:exportar-datos', ['archivo' => $this->file, '--excluir' => ['atq_nuevos@06@2026-10']])->assertSuccessful();
    }

    /** Deja la base como producción antes del primer despliegue: catálogo de KPIs y nada más. */
    private function wipeCascadeo(): void
    {
        foreach (['cascadeo_results', 'cascadeo_targets', 'cascadeo_lever_values', 'cascadeo_driver_targets', 'cascadeo_supervisor_targets',
            'cascadeo_user_nodes', 'cascadeo_period_closures', 'cascadeo_import_runs', 'cascadeo_zones', 'cascadeo_sales_plans',
            'cascadeo_driver_months', 'cascadeo_meter_months', 'cascadeo_customer_months'] as $table) {
            DB::table($table)->delete();
        }
        OrgNode::whereNull('parent_id')->delete();   // en cascada
    }

    /** Empresa y admin de "producción", con otros ids que los de origen. */
    private function destination(): array
    {
        $company = Company::create(['name' => 'MERCANTIL DISTRIBUIDORA', 'group_id' => $this->group->id]);
        config(['cascadeo.company_ids' => [$company->id]]);

        return [$company, $this->user('admin', 'admin.real@example.com', $company)];
    }

    public function test_full_import_rebuilds_the_tree_and_data_on_another_company(): void
    {
        $this->export();
        $this->wipeCascadeo();
        [$company, $admin] = $this->destination();

        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $admin->email])->assertSuccessful();

        $dir  = OrgNode::where('company_id', $company->id)->where('external_key', '06')->firstOrFail();
        $zona = OrgNode::where('company_id', $company->id)->where('external_key', '06-01')->firstOrFail();
        $sup  = OrgNode::where('company_id', $company->id)->where('external_key', '06-01-S1')->firstOrFail();
        $this->assertSame($dir->id, $zona->parent_id);
        $this->assertSame($zona->id, $sup->parent_id);
        $this->assertSame('Persona de Dirección', $dir->responsible, 'el nombre del usuario ligado viaja en responsible');
        $this->assertSame('Gerente Uno', $zona->responsible);

        $this->assertSame(3, KpiTarget::where('kpi_definition_id', $this->kpi('litros_vendidos'))->count());
        $this->assertEquals(110, KpiResult::where('org_node_id', $zona->id)->where('month', 10)->value('value'));
        $this->assertSame(0, KpiResult::where('kpi_definition_id', $this->kpi('atq_nuevos'))->count(), 'el dato de prueba no se lleva');
        $this->assertSame(1, KpiTarget::where('kpi_definition_id', $this->kpi('atq_nuevos'))->count(), 'la meta de ese mes sí viaja');

        // Usuarios de origen: no viajan; lo cargado queda a nombre del admin de destino
        $this->assertSame([$admin->id], KpiTarget::pluck('captured_by')->unique()->values()->all());
        $run = KpiImportRun::firstOrFail();
        $this->assertSame($admin->id, $run->user_id);
        $this->assertSame([$run->id], KpiResult::pluck('import_run_id')->unique()->values()->all());
        $this->assertSame(0, DB::table('cascadeo_user_nodes')->count());

        $this->assertSame(1, DB::table('cascadeo_lever_values')->where('org_node_id', $sup->id)->count());
        $this->assertSame(['n' => 3], json_decode(DB::table('cascadeo_lever_values')->value('summary'), true), 'el json regresa igual');
        $this->assertEquals(1500.5, DB::table('cascadeo_driver_months')->value('liters'));

        // El archivo es legible: un campo por línea y el json como objeto, no como texto escapado
        $text = file_get_contents($this->file);
        $this->assertGreaterThan(100, substr_count($text, "\n"));
        $this->assertStringContainsString('"summary": {', $text);
    }

    public function test_full_import_refuses_a_destination_with_data_and_dry_run_leaves_nothing(): void
    {
        $this->export();

        // Origen sigue con datos: el import completo no se mezcla
        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $this->sourceAdmin->email])
            ->expectsOutputToContain('ya tiene datos')->assertFailed();

        $this->wipeCascadeo();
        [, $admin] = $this->destination();
        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $admin->email, '--dry-run' => true])
            ->expectsOutputToContain('Dry-run')->assertSuccessful();
        $this->assertSame(0, OrgNode::count());
        $this->assertSame(0, KpiTarget::count());
        $this->assertSame(0, KpiImportRun::count());

        // Sin usuario de destino no corre
        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file])->assertFailed();
    }

    public function test_months_mode_replaces_only_those_months_and_protects_closed_months_and_captures(): void
    {
        $this->export();
        $this->wipeCascadeo();
        [$company, $admin] = $this->destination();
        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $admin->email])->assertSuccessful();

        $zona = OrgNode::where('company_id', $company->id)->where('external_key', '06-01')->firstOrFail();
        // En destino cambian septiembre y octubre; el archivo solo debe pisar octubre
        KpiResult::where('org_node_id', $zona->id)->update(['value' => 999]);

        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $admin->email, '--meses' => '2026-10'])->assertSuccessful();
        $this->assertEquals(110, KpiResult::where('org_node_id', $zona->id)->where('month', 10)->value('value'));
        $this->assertEquals(999, KpiResult::where('org_node_id', $zona->id)->where('month', 9)->value('value'));
        $this->assertSame(3, OrgNode::where('company_id', $company->id)->count(), 'no duplica nodos');

        // Una captura a mano en destino que el archivo trae igual no estorba…
        KpiResult::where('org_node_id', $zona->id)->where('month', 10)->update(['origin' => 'manual']);
        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $admin->email, '--meses' => '2026-10'])->assertSuccessful();
        // …pero una distinta no se pisa sin confirmarlo
        KpiResult::where('org_node_id', $zona->id)->where('month', 10)->update(['origin' => 'manual', 'value' => 555]);
        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $admin->email, '--meses' => '2026-10'])
            ->expectsOutputToContain('--reemplazar-capturas')->assertFailed();

        // Un mes cerrado no se toca
        DB::table('cascadeo_period_closures')->insert(['company_id' => $company->id, 'year' => 2026, 'month' => 10, 'closed_by' => $admin->id, 'closed_at' => now()]);
        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $admin->email, '--meses' => '2026-10', '--reemplazar-capturas' => true])
            ->expectsOutputToContain('cerrados')->assertFailed();
    }

    public function test_import_refuses_a_company_outside_the_cascadeo_config_and_missing_kpis(): void
    {
        $this->export();
        $this->wipeCascadeo();
        [$company, $admin] = $this->destination();
        $other = Company::create(['name' => 'Otra', 'group_id' => $this->group->id]);

        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $admin->email, '--empresa' => $other->id])
            ->expectsOutputToContain('CASCADEO_COMPANY_IDS')->assertFailed();

        KpiDefinition::where('key', 'litros_vendidos')->delete();
        $this->artisan('cascadeo:importar-datos', ['archivo' => $this->file, '--usuario' => $admin->email])
            ->expectsOutputToContain('litros_vendidos')->assertFailed();
        $this->assertSame(0, OrgNode::where('company_id', $company->id)->count());
    }
}
