<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiSalesPlan;
use App\Cascadeo\Models\KpiSupervisorTarget;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\SalesPlan;
use App\Cascadeo\Services\Scorecard;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Litros contra plan o contra meta (decisiones del 11 y 25 nov 2026): el supervisor se califica
 * contra su meta operativa y no ve su plan; los perfiles de arriba lo ven contra el plan repartido
 * (referencia). La zona, la región y la dirección se califican contra el plan de la Plataforma KPI
 * (su meta de litros, el Monto_Plan del cubo) con la meta operativa de sus supervisores debajo.
 *
 * Zona 06-99, septiembre: plan 1,000 L = ATQ 600 (contado 100, crédito 500) + EC 350 (contado
 * 250, crédito 100) + muelles 50 (contado). Lo que no es ATQ (EC + muelles = 400) se reparte junto.
 */
class CascadeoSalesPlanTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private OrgNode $dir;
    private OrgNode $zona;
    private OrgNode $atq1;
    private OrgNode $atq2;
    private OrgNode $ec1;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);

        Role::firstOrCreate(['slug' => 'kpi'], ['name' => 'kpi']);
        config(['cascadeo.company_ids' => [$this->company->id], 'cascadeo.litros_supervisor_contado' => false]);

        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->dir  = $this->node(null, OrgNode::KIND_DIRECCION, 'Dirección', '06');
        $region     = $this->node($this->dir, OrgNode::KIND_REGION, 'Región', '06-R');
        $this->zona = $this->node($region, OrgNode::KIND_ZONA, 'Zona 99', '06-99');
        $this->atq1 = $this->node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio ATQ 1', 'A1', 'atq');
        $this->atq2 = $this->node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio ATQ 2', 'A2', 'atq');
        $this->ec1  = $this->node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio EC 1', 'E1', 'ec');

        KpiSalesPlan::create(['zone_key' => '06-99', 'year' => 2026, 'month' => 9, 'total' => 1000, 'atq' => 600, 'ec' => 350, 'muelles' => 50,
            'contado' => 400, 'contado_atq' => 100, 'contado_ec' => 250, 'contado_muelles' => 50, 'credito' => 600]);

        // Metas operativas de Comercial: contado + crédito
        foreach ([[$this->atq1, 60, 300], [$this->atq2, 20, 100], [$this->ec1, 200, 50]] as [$node, $contado, $credito]) {
            KpiSupervisorTarget::create(['org_node_id' => $node->id, 'year' => 2026, 'month' => 9, 'contado' => $contado, 'credito' => $credito]);
        }
    }

    private function node(?OrgNode $parent, string $kind, string $name, string $key, ?string $segment = null): OrgNode
    {
        return OrgNode::create(['company_id' => $this->company->id, 'parent_id' => $parent?->id, 'kind' => $kind, 'name' => $name, 'external_key' => $key, 'segment' => $segment]);
    }

    private function user(OrgNode $node): User
    {
        $user = User::factory()->create([
            'role_id' => Role::where('slug', 'kpi')->value('id'), 'company_id' => $this->company->id, 'group_id' => $this->company->group_id,
            'scope_level' => 'company', 'module_access' => 'cumplimiento',
        ]);
        $user->orgNodes()->attach($node->id);

        return $user;
    }

    private function litros(OrgNode $node, ?float $target, float $result): void
    {
        $defId = KpiDefinition::where('key', 'litros_vendidos')->value('id');
        if ($target !== null) {
            KpiTarget::create(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => 9, 'target' => $target]);
        }
        KpiResult::create(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => 9, 'week' => 0, 'value' => $result]);
    }

    public function test_zone_plan_is_split_by_segment_with_cash_and_credit_by_each_target(): void
    {
        $split = app(SalesPlan::class)->split($this->zona, 2026, 9);

        // ATQ 1: contado 60/80 × 100 = 75 + crédito 300/400 × 500 = 375 · ATQ 2: 25 + 125 · EC 1: todo lo no-ATQ (EC + muelles)
        $this->assertEquals(['contado' => 75, 'credito' => 375, 'total' => 450], $split['supervisors'][$this->atq1->id]);
        $this->assertEquals(150, $split['supervisors'][$this->atq2->id]['total']);
        $this->assertEquals(400, $split['supervisors'][$this->ec1->id]['total']);
        $this->assertEquals(0, $split['rest']);
        $this->assertEquals(1000, array_sum(array_column($split['supervisors'], 'total')) + $split['rest']);
    }

    public function test_sales_of_people_outside_the_tree_keep_their_share_of_the_plan(): void
    {
        // En el cubo, la mitad de la venta EC es de alguien que no está en el árbol (otra ratio)
        DB::table('cascadeo_meter_months')->insert([
            ['zone_key' => '06-99', 'year' => 2026, 'month' => 9, 'meter_key' => 'EC UNO', 'supervisor_key' => 'E1', 'liters' => 300],
            ['zone_key' => '06-99', 'year' => 2026, 'month' => 9, 'meter_key' => 'EC DOS', 'supervisor_key' => 'X9', 'liters' => 300],
            ['zone_key' => '06-99', 'year' => 2026, 'month' => 9, 'meter_key' => '101', 'supervisor_key' => 'A1', 'liters' => 400],
        ]);

        $split = app(SalesPlan::class)->split($this->zona, 2026, 9);

        $this->assertEquals(200, $split['supervisors'][$this->ec1->id]['total']);   // la mitad del plan no-ATQ
        $this->assertEquals(450, $split['supervisors'][$this->atq1->id]['total']);  // ATQ: todo es del árbol
        $this->assertEquals(200, $split['rest']);                                   // la otra mitad, de alguien fuera del árbol
    }

    public function test_a_supervisor_with_atqs_and_stations_gets_plan_from_both_segments(): void
    {
        // EC 1 vende 300 L en estaciones y plantas y 100 L en un ATQ: 75 % de su meta va a no-ATQ y 25 % a ATQ
        DB::table('cascadeo_meter_months')->insert([
            ['zone_key' => '06-99', 'year' => 2026, 'month' => 9, 'meter_key' => 'E.C. UNO', 'supervisor_key' => 'E1', 'liters' => 200],
            ['zone_key' => '06-99', 'year' => 2026, 'month' => 9, 'meter_key' => 'PTA UNO', 'supervisor_key' => 'E1', 'liters' => 100],
            ['zone_key' => '06-99', 'year' => 2026, 'month' => 9, 'meter_key' => '202', 'supervisor_key' => 'E1', 'liters' => 100],
            ['zone_key' => '06-99', 'year' => 2026, 'month' => 9, 'meter_key' => '101', 'supervisor_key' => 'A1', 'liters' => 300],
            ['zone_key' => '06-99', 'year' => 2026, 'month' => 9, 'meter_key' => '102', 'supervisor_key' => 'A2', 'liters' => 100],
        ]);

        $split = app(SalesPlan::class)->split($this->zona, 2026, 9);

        // No-ATQ: todo (400). ATQ: contado 100 × 50/130 + crédito 500 × 12.5/412.5 = 53.61
        $this->assertEqualsWithDelta(453.61, $split['supervisors'][$this->ec1->id]['total'], 0.05);
        $this->assertEqualsWithDelta(1000, array_sum(array_column($split['supervisors'], 'total')) + $split['rest'], 0.05);
        $this->assertEqualsWithDelta(0, $split['rest'], 0.05);
    }

    public function test_cash_targets_sum_both_zones_skip_vacant_rows_and_set_the_segment_from_the_job(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'contado') . '.csv';
        file_put_contents($file, implode("\n", [
            'mes,zona_id,zona,tipo,perfil,correo,supervisor,empleados,meta_supervisor',
            '9,99,ZONA 99,ATQ,1,a1@example.com,Ratio ATQ 1,10,100',
            '9,98,ZONA 98,ATQ,1,a1@example.com,Ratio ATQ 1,4,50',      // la misma persona en otra zona: se suma
            '9,99,ZONA 99,otro,9,NULL,NULL,0,700',                       // puesto sin supervisor: se omite
            '9,99,ZONA 99,ATQ,2,e1@example.com,Ratio EC 1,8,80',       // su puesto es ATQ
        ]));

        $this->artisan('cascadeo:metas-contado', ['archivo' => $file, 'periodo' => '2026'])
            ->expectsOutputToContain('puesto sin supervisor')
            ->expectsOutputToContain('su puesto en la base de metas es ATQ')
            ->assertSuccessful();
        @unlink($file);

        $this->assertEquals(150, KpiSupervisorTarget::where(['org_node_id' => $this->atq1->id, 'year' => 2026, 'month' => 9])->value('contado'));
        $this->assertSame('atq', $this->ec1->fresh()->segment);
    }

    public function test_supervisor_litros_are_only_against_its_target(): void
    {
        $this->litros($this->atq1, 360, 405);

        $item = app(Scorecard::class)->build($this->atq1, 2026, 9)['items']->firstWhere('key', 'litros_vendidos');

        $this->assertSame(112.5, $item['pct']);         // califica contra su meta
        $this->assertSame('meta', $item['basis']);
        $this->assertNull($item['operative']);
        $this->assertNotSame('Vs plan', $item['tag']);
        $this->assertEquals(450, $item['plan']);        // su parte del plan (referencia)
        $this->assertSame(90.0, $item['plan_pct']);     // 405 ÷ 450

        // El supervisor no ve su plan
        $this->actingAs($this->user($this->atq1))
            ->get(route('cascadeo.index', ['periodo' => '2026-09']))
            ->assertOk()
            ->assertDontSee('Meta operativa:')
            ->assertDontSee('Plan:');

        // Dirección, al abrir su boleta, sí lo ve como referencia
        $this->actingAs($this->user($this->dir))
            ->get(route('cascadeo.show', ['orgNode' => $this->atq1, 'periodo' => '2026-09']))
            ->assertOk()
            ->assertSee('Plan: ', false)
            ->assertSee('90.0%');
    }

    public function test_zone_and_up_are_scored_against_the_plan_with_the_operative_target_as_reference(): void
    {
        $this->litros($this->zona, 1000, 960);   // meta de la zona = plan del cubo
        $this->litros($this->atq1, 360, 405);
        $this->litros($this->atq2, 120, 100);
        $this->litros($this->ec1, 250, 330);

        $scorecard = app(Scorecard::class);
        $item      = $scorecard->build($this->zona, 2026, 9)['items']->firstWhere('key', 'litros_vendidos');

        $this->assertSame(96.0, $item['pct']);           // califica contra el plan
        $this->assertSame('plan', $item['basis']);
        $this->assertSame('Vs plan', $item['tag']);
        // Meta operativa: metas de sus supervisores (730) contra lo que ellos vendieron (835)
        $this->assertEquals(730, $item['operative']['target']);
        $this->assertEquals(835, $item['operative']['result']);
        $this->assertSame(114.4, $item['operative']['pct']);

        // La dirección suma a todos los supervisores debajo de ella
        $dirItem = $scorecard->build($this->dir, 2026, 9)['items']->firstWhere('key', 'litros_vendidos');
        $this->assertEquals(730, $dirItem['operative']['target']);

        // El resto de la zona ya no lleva plan repartido
        $rest = Scorecard::remainder($item, $scorecard->children($this->zona, 2026, 9));
        $this->assertEquals(125, $rest['value']);        // 960 − 835
        $this->assertEquals(0, $rest['plan']);           // 1,000 − (450 + 150 + 400)

        // Gerente de zona: plan y, debajo, la meta operativa; sus supervisores contra plan con su meta debajo
        $this->actingAs($this->user($this->zona))
            ->get(route('cascadeo.index', ['periodo' => '2026-09']))
            ->assertOk()
            ->assertSee('Meta operativa:')
            ->assertSee('114.4%')
            ->assertSee('Venta de su ratio (litros) vs plan')
            ->assertSee('Meta: ', false);

        // Dirección: en el desglose, la región contra el plan
        $this->actingAs($this->user($this->dir))
            ->get(route('cascadeo.index', ['periodo' => '2026-09']))
            ->assertOk()
            ->assertSee('vs plan');
    }
}
