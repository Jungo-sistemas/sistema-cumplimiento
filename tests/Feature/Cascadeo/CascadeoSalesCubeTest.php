<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\CutCalendar;
use App\Cascadeo\Services\SalesCubeLoader;
use App\Models\Company;
use App\Models\Group;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class CascadeoSalesCubeTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = '%Key_Filial,%Key_FechaID,%Key_Empresa,Venta Litros,Filial,TipoPuntoVta_Sistema,Region,Num_Emp_FTP,Num_Sup_FTP,Nom_Vend_FTP,%Key_Cliente,Cliente,Tipo Condicion de Pago,Monto_Plan';

    private OrgNode $direccion;
    private OrgNode $zona;
    private OrgNode $supAtq;
    private OrgNode $supEc;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $group   = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        // Estas pruebas cubren los litros totales por nivel; el supervisor en contado va aparte.
        config(['cascadeo.company_ids' => [$company->id], 'cascadeo.litros_supervisor_contado' => false]);

        $this->seed(CascadeoKpiCatalogSeeder::class);

        $node = fn (?OrgNode $parent, string $kind, string $key, ?string $segment = null) => OrgNode::create([
            'company_id' => $company->id, 'parent_id' => $parent?->id, 'kind' => $kind,
            'name' => "Nodo {$key}", 'external_key' => $key, 'segment' => $segment,
        ]);

        $this->direccion = $node(null, OrgNode::KIND_DIRECCION, '06');
        $region          = $node($this->direccion, OrgNode::KIND_REGION, '06-CENTRO');
        $this->zona      = $node($region, OrgNode::KIND_ZONA, '06-01');
        $this->supAtq    = $node($this->zona, OrgNode::KIND_SUPERVISOR, '1001', 'atq');
        $this->supEc     = $node($this->zona, OrgNode::KIND_SUPERVISOR, '1002', 'ec');

        $this->dir = sys_get_temp_dir() . '/cascadeo_cubos_' . uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['cascadeo.cubos_path' => $this->dir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    /** Agosto 2026: cortes en domingo (2, 9, 16, 23, 30) y cierre el 31. */
    private function cube(string $name = 'VentasSup_202608_Jungo.txt'): string
    {
        $rows = [
            // filial, fecha, empresa, litros, filial, tipo, región, chofer, supervisor
            '01,20260801,06,,SAN NICOLAS,,Centro,,',                          // renglón de plan, sin litros
            '01,20260801,06,100,SAN NICOLAS,AtqGas,Centro,5001,1001',
            '01,20260805,06,50.5,SAN NICOLAS,AtqGas,Centro,5001,1001.0',      // misma clave con ".0"
            '01,20260820,06,200,SAN NICOLAS,EC,Centro,5002,1002',
            '01,20260831,06,30,SAN NICOLAS,AtqGas,Centro,,',                  // sin supervisor: solo zona
            '04,20260810,06,1000,REYNOSA,AtqGas,Centro,5003,2001',            // otra zona de la región
            '101,20260810,B1,9999,VILLA REYES,AtqGas,Sur,5004,1001',          // otra empresa, mismo supervisor: no cuenta
            '01,20260731,06,777,SAN NICOLAS,AtqGas,Centro,5001,1001',         // otro mes
        ];

        $path = "{$this->dir}/{$name}";
        file_put_contents($path, "\xEF\xBB\xBF" . self::HEADER . "\n" . implode("\n", $rows) . "\n");

        return $path;
    }

    private function value(OrgNode $node, int $week): ?float
    {
        $value = KpiResult::where('org_node_id', $node->id)
            ->where('kpi_definition_id', KpiDefinition::where('key', 'litros_vendidos')->value('id'))
            ->where('year', 2026)->where('month', 8)->where('week', $week)
            ->value('value');

        return $value === null ? null : (float) $value;
    }

    public function test_cut_calendar_matches_the_kpi_dashboard(): void
    {
        $this->assertSame([1 => 2, 2 => 9, 3 => 16, 4 => 23, 5 => 30, 6 => 31], CutCalendar::cuts(2026, 8));
        $this->assertSame([1 => 5, 2 => 12, 3 => 19, 4 => 26, 5 => 31], CutCalendar::cuts(2026, 7));   // rejilla vieja
        $this->assertSame([1 => 6, 2 => 13, 3 => 20, 4 => 27, 5 => 30], CutCalendar::cuts(2026, 9));   // termina en miércoles

        // Mes a medias: datos hasta el día 10 → corte 1 completo, corte 2 hasta el 10.
        $this->assertSame([1 => 6, 2 => 10], CutCalendar::cutsWithData(2026, 9, 10));
    }

    public function test_loads_cumulative_liters_per_cut_for_every_level(): void
    {
        $this->cube();

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();

        // Supervisor ATQ: 100 el día 1, 50.5 el 5 → acumulado
        $this->assertSame(100.0, $this->value($this->supAtq, 1));
        $this->assertSame(150.5, $this->value($this->supAtq, 2));
        $this->assertSame(150.5, $this->value($this->supAtq, 6));

        // Supervisor EC: nada hasta el 20
        $this->assertSame(0.0, $this->value($this->supEc, 3));
        $this->assertSame(200.0, $this->value($this->supEc, 4));

        // Zona: incluye lo que no tiene supervisor; no incluye la otra empresa ni julio
        $this->assertSame(380.5, $this->value($this->zona, 6));
        $this->assertSame(350.5, $this->value($this->zona, 5));

        // Región y dirección: solo sus zonas medidas (la 01; Reynosa no está en el piloto), nada de la B1
        $this->assertSame(380.5, $this->value($this->direccion, 6));
        $this->assertSame(380.5, $this->value($this->zona->parent, 6));

        $run = KpiImportRun::latest('id')->first();
        $this->assertSame('cubo', $run->origin);
        $this->assertSame('VentasSup_202608_Jungo.txt', $run->file_name);
        $this->assertSame('cubo', KpiResult::first()->origin);
    }

    public function test_supervisor_liters_are_cash_only_and_zone_target_comes_from_the_plan(): void
    {
        config(['cascadeo.litros_supervisor_contado' => true]);

        // filial, fecha, empresa, litros, filial, tipo, región, chofer, supervisor, nombre, cliente, nombre, pago, plan
        file_put_contents("{$this->dir}/VentasSup_202608_Jungo.txt", self::HEADER . "\n" . implode("\n", [
            '01,20260801,06,,SAN NICOLAS,,Centro,,,,,,,3835526',           // plan de la zona
            '01,20260803,06,100,SAN NICOLAS,AtqGas,Centro,5001,1001,,,,Contado,',
            '01,20260803,06,400,SAN NICOLAS,AtqGas,Centro,5001,1001,,,,CrÃ©dito,',
        ]) . "\n");

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();

        $this->assertSame(100.0, $this->value($this->supAtq, 2)); // solo contado
        $this->assertSame(500.0, $this->value($this->zona, 2));   // la zona, total

        $litros = KpiDefinition::where('key', 'litros_vendidos')->value('id');
        $this->assertEquals(3835526, KpiTarget::where('org_node_id', $this->zona->id)->where('kpi_definition_id', $litros)->value('target'));
        // Región y dirección: suma de los planes de sus filiales (aquí solo hay una)
        $this->assertEquals(3835526, KpiTarget::where('org_node_id', $this->direccion->id)->where('kpi_definition_id', $litros)->value('target'));
        $this->assertEquals(3835526, KpiTarget::where('org_node_id', $this->zona->parent_id)->where('kpi_definition_id', $litros)->value('target'));
        $this->assertNull(KpiTarget::where('org_node_id', $this->supAtq->id)->value('target')); // el supervisor no usa el plan

        // Una meta capturada a mano no la pisa el plan del cubo.
        KpiTarget::where('org_node_id', $this->zona->id)->update(['target' => 4000000, 'origin' => KpiTarget::ORIGIN_MANUAL]);
        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();
        $this->assertEquals(4000000, KpiTarget::where('org_node_id', $this->zona->id)->value('target'));
    }

    public function test_reloading_updates_without_duplicating(): void
    {
        $this->cube();

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();
        $count = KpiResult::count();
        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();

        $this->assertSame($count, KpiResult::count());
        $this->assertSame(5 * 6, $count); // 5 nodos × 6 cortes
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->cube();

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08', '--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, KpiResult::count());
        $this->assertTrue(KpiImportRun::firstOrFail()->dry_run);
    }

    public function test_node_whose_key_is_not_in_the_cube_is_reported(): void
    {
        $this->cube();
        $this->supEc->update(['external_key' => '9999999']);

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])
            ->expectsOutputToContain('Sin ventas en el cubo: Nodo 1002')
            ->assertSuccessful();

        $this->assertSame(0, KpiResult::where('org_node_id', $this->supEc->id)->count());
    }

    public function test_prefers_the_single_month_file_over_a_range(): void
    {
        $range  = $this->cube('VentasSup_202601_202612_Jungo.txt');
        $single = $this->cube();

        $this->assertSame($single, SalesCubeLoader::findFile($this->dir, 2026, 8));
        $this->assertSame($range, SalesCubeLoader::findFile($this->dir, 2026, 3));
        $this->assertNull(SalesCubeLoader::findFile($this->dir, 2025, 8));

        $this->artisan('cascadeo:cubo', ['periodo' => '2025-08'])->assertFailed();
    }
}
