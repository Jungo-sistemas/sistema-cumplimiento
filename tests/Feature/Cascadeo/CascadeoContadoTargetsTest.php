<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiDriverTarget;
use App\Cascadeo\Models\KpiLeverValue;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\Levers;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CascadeoContadoTargetsTest extends TestCase
{
    use RefreshDatabase;

    private OrgNode $supA;
    private OrgNode $supB;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $group   = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        // Los tests del importador de contado usan el modo "solo contado"; contado + crédito se prueba aparte
        config(['cascadeo.company_ids' => [$company->id], 'cascadeo.litros_supervisor_contado' => true]);
        Role::firstOrCreate(['slug' => 'kpi'], ['name' => 'kpi']);

        $this->seed(CascadeoKpiCatalogSeeder::class);

        $zona       = OrgNode::create(['company_id' => $company->id, 'kind' => OrgNode::KIND_ZONA, 'name' => 'Zona 01', 'external_key' => '06-01']);
        $this->supA = OrgNode::create(['company_id' => $company->id, 'parent_id' => $zona->id, 'kind' => OrgNode::KIND_SUPERVISOR, 'name' => 'Nodo A', 'segment' => 'atq', 'external_key' => '1001']);
        $this->supB = OrgNode::create(['company_id' => $company->id, 'parent_id' => $zona->id, 'kind' => OrgNode::KIND_SUPERVISOR, 'name' => 'Nodo B', 'segment' => 'ec', 'external_key' => '1002']);

        // A: misma cuenta antes de la @ (las cuentas del piloto son @example.com). B: por nombre.
        $userA = User::factory()->create(['email' => 'supatq12.mdi@example.com', 'name' => 'Persona A', 'company_id' => $company->id,
            'role_id' => Role::where('slug', 'kpi')->value('id')]);
        $userA->orgNodes()->attach($this->supA->id);
        $userB = User::factory()->create(['email' => 'otro@example.com', 'name' => 'María Pérez López', 'company_id' => $company->id,
            'role_id' => Role::where('slug', 'kpi')->value('id')]);
        $userB->orgNodes()->attach($this->supB->id);

        $this->file = tempnam(sys_get_temp_dir(), 'metas') . '.csv';
        file_put_contents($this->file, implode("\n", [
            'tipo,perfil,correo,supervisor,empleados,meta_supervisor',
            'ATQ,3,supatq12.mdi@empresa.test,PERSONA A,23,265000',
            'EC,5,supec2.mdi@empresa.test,MARIA PEREZ LOPEZ,27,525000',
            'ATQ,9,nadie@empresa.test,NO EXISTE,1,100',
        ]) . "\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    private function target(OrgNode $node): ?float
    {
        $value = KpiTarget::where('org_node_id', $node->id)
            ->where('kpi_definition_id', KpiDefinition::where('key', 'litros_vendidos')->value('id'))
            ->where('year', 2026)->where('month', 8)
            ->value('target');

        return $value === null ? null : (float) $value;
    }

    public function test_loads_cash_targets_matching_by_email_or_name(): void
    {
        $this->artisan('cascadeo:metas-contado', ['archivo' => $this->file, 'periodo' => '2026-08'])
            ->expectsOutputToContain('NO EXISTE (nadie@empresa.test) no corresponde')
            ->assertSuccessful();

        $this->assertSame(265000.0, $this->target($this->supA));
        $this->assertSame(525000.0, $this->target($this->supB));
        $this->assertSame(2, KpiTarget::count());
    }

    public function test_driver_targets_feed_the_cash_compliance_lever(): void
    {
        $drivers = tempnam(sys_get_temp_dir(), 'choferes') . '.csv';
        file_put_contents($drivers, implode("\n", [
            'tipo,supervisor_correo,supervisor,chofer,chofer_nombre,meta_chofer,porcentaje',
            'ATQ,supatq12.mdi@empresa.test,PERSONA A,9001,CHOFER UNO,1000,50',
            'ATQ,supatq12.mdi@empresa.test,PERSONA A,9002,CHOFER SIN VENTA,1000,50',
            'ATQ,nadie@empresa.test,NO EXISTE,9003,OTRO,500,100',
        ]) . "\n");

        $dir = sys_get_temp_dir() . '/cascadeo_metas_' . uniqid();
        mkdir($dir);
        config(['cascadeo.cubos_path' => $dir]);
        // Agosto completo (venta el 31) → meta al corte = meta del mes
        file_put_contents("{$dir}/VentasSup_202608_Jungo.txt", implode("\n", [
            '%Key_Filial,%Key_FechaID,%Key_Empresa,Venta Litros,TipoPuntoVta_Sistema,Region,Num_Emp_FTP,Nom_Vend_FTP,Num_Sup_FTP,%Key_Cliente,Cliente,Tipo Condicion de Pago,Monto_Plan',
            '01,20260810,06,900,AtqGas,Centro,9001,CHOFER UNO,1001,,,Contado,',
            '01,20260831,06,300,AtqGas,Centro,9001,CHOFER UNO,1001,,,Contado,',
            '01,20260831,06,5000,AtqGas,Centro,9001,CHOFER UNO,1001,,,Credito,', // crédito: no cuenta
        ]) . "\n");

        $this->artisan('cascadeo:metas-contado', ['archivo' => $this->file, 'periodo' => '2026-08', '--choferes' => $drivers])
            ->expectsOutputToContain('NO EXISTE no corresponde')
            ->assertSuccessful();
        $this->assertSame(2, KpiDriverTarget::count());

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();

        $lever = KpiLeverValue::where('org_node_id', $this->supA->id)->where('lever_key', Levers::META_CONTADO_CHOFERES)->firstOrFail();
        $this->assertSame(2, $lever->summary['choferes']);
        $this->assertSame(1, $lever->summary['en_meta']);
        $this->assertEquals(60.0, $lever->summary['pct']);          // 1,200 / 2,000
        $this->assertSame('9002', $lever->detail[0]['chofer']);    // primero el de menor cumplimiento (0 %)
        $this->assertEquals(120.0, $lever->detail[1]['pct']);

        @unlink($drivers);
        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }

    public function test_a_target_captured_on_screen_is_not_overwritten(): void
    {
        KpiTarget::create([
            'org_node_id' => $this->supA->id, 'kpi_definition_id' => KpiDefinition::where('key', 'litros_vendidos')->value('id'),
            'year' => 2026, 'month' => 8, 'target' => 999, 'origin' => KpiTarget::ORIGIN_MANUAL,
        ]);

        $this->artisan('cascadeo:metas-contado', ['archivo' => $this->file, 'periodo' => '2026-08'])
            ->expectsOutputToContain('se conserva la meta capturada')
            ->assertSuccessful();

        $this->assertSame(999.0, $this->target($this->supA));
        $this->assertSame(525000.0, $this->target($this->supB));
    }

    public function test_multi_month_file_skips_months_when_the_person_was_not_the_supervisor(): void
    {
        $litros = KpiDefinition::where('key', 'litros_vendidos')->value('id');
        $result = fn (OrgNode|int $node, int $month) => KpiResult::create([
            'org_node_id' => $node instanceof OrgNode ? $node->id : $node, 'kpi_definition_id' => $litros,
            'year' => 2026, 'month' => $month, 'week' => 5, 'value' => 1000, 'origin' => 'cubo',
        ]);
        // Cubo cargado en enero y febrero (la zona tiene litros); A solo vendió en febrero.
        $result($this->supA->parent_id, 1);
        $result($this->supA->parent_id, 2);
        $result($this->supA, 2);

        $file = tempnam(sys_get_temp_dir(), 'metas') . '.csv';
        file_put_contents($file, implode("\n", [
            'mes,tipo,perfil,correo,supervisor,empleados,meta_supervisor',
            '1,ATQ,3,supatq12.mdi@empresa.test,PERSONA A,1,100',  // enero: la ratio era de otro → se omite
            '2,ATQ,3,supatq12.mdi@empresa.test,PERSONA A,1,200',  // febrero: sí era el supervisor
            '3,ATQ,3,supatq12.mdi@empresa.test,PERSONA A,1,300',  // marzo: cubo sin cargar → se carga
        ]) . "\n");

        $this->artisan('cascadeo:metas-contado', ['archivo' => $file, 'periodo' => '2026'])
            ->expectsOutputToContain('no era el supervisor ese mes')
            ->assertSuccessful();

        $target = fn (int $month) => KpiTarget::where(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $litros, 'month' => $month])->value('target');
        $this->assertNull($target(1));
        $this->assertEquals(200, $target(2));
        $this->assertEquals(300, $target(3));

        // Con AAAA-MM solo carga ese mes del archivo
        KpiTarget::query()->delete();
        $this->artisan('cascadeo:metas-contado', ['archivo' => $file, 'periodo' => '2026-03'])->assertSuccessful();
        $this->assertSame(1, KpiTarget::count());

        @unlink($file);
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->artisan('cascadeo:metas-contado', ['archivo' => $this->file, 'periodo' => '2026-08', '--dry-run' => true])
            ->assertSuccessful();

        $this->assertSame(0, KpiTarget::count());
    }

    /** JSON del modelo de metas de crédito: A con meta en agosto, B sin equipo (null), otro supervisor fuera del árbol. */
    private function creditFile(array $metasA = ['2026-07' => 90000, '2026-08' => 100000]): string
    {
        $file = tempnam(sys_get_temp_dir(), 'credito') . '.json';
        file_put_contents($file, json_encode([
            'unidad'   => 'litros de credito',
            'regiones' => [[
                'region' => 'Centro',
                'zonas'  => [[
                    'zona'         => 'ZONA 01',
                    'supervisores' => [
                        ['num_sup' => 1001, 'supervisor' => 'PERSONA A', 'metas' => $metasA],
                        ['num_sup' => 1002, 'supervisor' => 'PERSONA B', 'metas' => ['2026-08' => null]],
                        ['num_sup' => 9999, 'supervisor' => 'OTRA ZONA', 'metas' => ['2026-08' => 5000]],
                    ],
                ]],
            ]],
        ]));

        return $file;
    }

    public function test_supervisor_liters_target_is_cash_plus_credit(): void
    {
        config(['cascadeo.litros_supervisor_contado' => false]);
        $credit = $this->creditFile();

        // Crédito primero: sin contado todavía, A no tiene meta de litros (no se compara contra una meta parcial)
        $this->artisan('cascadeo:metas-credito', ['archivo' => $credit, 'anio' => '2026'])
            ->expectsOutputToContain('1 supervisores del archivo no están en el árbol')
            ->assertSuccessful();
        $this->assertNull($this->target($this->supA));

        // Con contado: A = 265,000 + 100,000; B no tiene crédito en agosto → sin meta
        $this->artisan('cascadeo:metas-contado', ['archivo' => $this->file, 'periodo' => '2026-08'])->assertSuccessful();
        $this->assertSame(365000.0, $this->target($this->supA));
        $this->assertNull($this->target($this->supB));

        // Recargar uno de los dos no pierde el otro
        $this->artisan('cascadeo:metas-credito', ['archivo' => $this->creditFile(['2026-08' => 120000]), 'anio' => '2026'])->assertSuccessful();
        $this->assertSame(385000.0, $this->target($this->supA));
        $this->artisan('cascadeo:metas-contado', ['archivo' => $this->file, 'periodo' => '2026-08'])->assertSuccessful();
        $this->assertSame(385000.0, $this->target($this->supA));

        $this->assertDatabaseHas('cascadeo_supervisor_targets', ['org_node_id' => $this->supA->id, 'year' => 2026, 'month' => 8, 'contado' => 265000, 'credito' => 120000]);
        @unlink($credit);
    }

    public function test_credit_targets_skip_months_when_not_the_supervisor_and_keep_captured_ones(): void
    {
        config(['cascadeo.litros_supervisor_contado' => false]);
        $litros = KpiDefinition::where('key', 'litros_vendidos')->value('id');

        // Julio: el cubo está cargado (la zona tiene litros) y A no tiene venta → no era el supervisor
        KpiResult::create(['org_node_id' => $this->supA->parent_id, 'kpi_definition_id' => $litros, 'year' => 2026, 'month' => 7, 'week' => 0, 'value' => 500]);
        // Agosto: meta capturada en pantalla → se conserva
        KpiTarget::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $litros, 'year' => 2026, 'month' => 8, 'target' => 1234, 'origin' => KpiTarget::ORIGIN_MANUAL]);

        $this->artisan('cascadeo:metas-credito', ['archivo' => $credit = $this->creditFile(), 'anio' => '2026'])->assertSuccessful();

        $this->assertSame(1234.0, $this->target($this->supA));
        $this->assertDatabaseMissing('cascadeo_supervisor_targets', ['org_node_id' => $this->supA->id, 'month' => 7]);
        $this->assertDatabaseMissing('cascadeo_supervisor_targets', ['org_node_id' => $this->supA->id, 'month' => 8]);
        @unlink($credit);
    }
}
