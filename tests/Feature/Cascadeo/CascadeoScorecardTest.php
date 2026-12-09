<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\Scorecard;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CascadeoScorecardTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private OrgNode $zona;
    private OrgNode $supA;
    private OrgNode $supB;
    private User $zonaUser;
    private User $supAUser;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);

        Role::firstOrCreate(['slug' => 'kpi'], ['name' => 'kpi']);
        config(['cascadeo.company_ids' => [$this->company->id]]);

        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->zona = $this->node(null, OrgNode::KIND_ZONA, 'Zona 99');
        $this->supA = $this->node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio A', 'atq');
        $this->supB = $this->node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio B', 'ec');

        $this->zonaUser = $this->user('Gerente Zona 99', $this->zona);
        $this->supAUser = $this->user('Supervisor Uno', $this->supA);
        $this->user('Supervisor Dos', $this->supB);
    }

    private function node(?OrgNode $parent, string $kind, string $name, ?string $segment = null): OrgNode
    {
        return OrgNode::create([
            'company_id' => $this->company->id,
            'parent_id'  => $parent?->id,
            'kind'       => $kind,
            'name'       => $name,
            'segment'    => $segment,
        ]);
    }

    private function user(string $name, OrgNode $node): User
    {
        $user = User::factory()->create([
            'name'          => $name,
            'role_id'       => Role::where('slug', 'kpi')->value('id'),
            'company_id'    => $this->company->id,
            'group_id'      => $this->company->group_id,
            'scope_level'   => 'company',
            'module_access' => 'cumplimiento',
        ]);
        $user->orgNodes()->attach($node->id);

        return $user;
    }

    private function load(OrgNode $node, string $key, float $target, array $weeks): void
    {
        $defId = KpiDefinition::where('key', $key)->value('id');

        KpiTarget::create(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => 10, 'target' => $target]);

        foreach ($weeks as $week => $value) {
            KpiResult::create(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => 10, 'week' => $week, 'value' => $value]);
        }
    }

    public function test_compliance_and_status(): void
    {
        $this->assertSame(110.0, Scorecard::compliance(1000, 1100, false));
        $this->assertSame(80.0, Scorecard::compliance(1000, 1250, true)); // gasto: menos es mejor
        $this->assertNull(Scorecard::compliance(0, 500, false));

        $this->assertSame('green', Scorecard::status(100.0)['color']);
        $this->assertSame('gold', Scorecard::status(85.0)['color']);
        $this->assertSame('red', Scorecard::status(79.9)['color']);
        $this->assertSame('none', Scorecard::status(null)['color']);
    }

    public function test_new_customers_below_the_minimum_target_do_not_score(): void
    {
        config(['cascadeo.prorrateo_kpis' => [], 'cascadeo.metas_minimas' => ['litros_nuevos_clientes' => 5000]]);

        // Meta de 300 L y venta de 900 L: daría 300 %, pero la meta es menor al mínimo
        $this->load($this->supA, 'litros_nuevos_clientes', 300, [0 => 900]);
        $this->load($this->supA, 'litros_vendidos', 1000, [0 => 900]);

        $card = app(Scorecard::class)->build($this->supA, 2026, 10);
        $item = $card['items']->firstWhere('key', 'litros_nuevos_clientes');

        $this->assertEquals(900, $item['result']);   // el real se ve
        $this->assertNull($item['pct']);              // pero no califica
        $this->assertSame('No califica', $item['tag']);
        $this->assertSame(90.0, $card['total']);       // el general es solo litros

        // Con meta arriba del mínimo sí califica
        KpiTarget::where('org_node_id', $this->supA->id)->where('kpi_definition_id', KpiDefinition::where('key', 'litros_nuevos_clientes')->value('id'))->update(['target' => 6000]);
        $this->assertSame(15.0, app(Scorecard::class)->build($this->supA, 2026, 10)['items']->firstWhere('key', 'litros_nuevos_clientes')['pct']);
    }

    public function test_without_data_every_kpi_is_sin_datos(): void
    {
        $card = app(Scorecard::class)->build($this->supA, 2026, 10);

        $this->assertCount(9, $card['items']);
        $this->assertNull($card['total']);
        $this->assertSame(9, $card['counts']['none']);
    }

    public function test_uses_last_cut_and_weights_only_kpis_with_data(): void
    {
        config(['cascadeo.prorrateo_kpis' => []]); // el prorrateo se prueba aparte

        // Litros: meta 1000, cortes acumulados 300 → 900 (último corte manda) = 90 %
        $this->load($this->supA, 'litros_vendidos', 1000, [1 => 300, 2 => 900]);
        // Gasto: meta 500, real 400 → menos es mejor = 125 %
        $this->load($this->supA, 'gasto_operativo', 500, [1 => 400]);

        $card  = app(Scorecard::class)->build($this->supA, 2026, 10);
        $items = $card['items']->keyBy('key');

        $this->assertSame(90.0, $items['litros_vendidos']['pct']);
        $this->assertSame(2, $items['litros_vendidos']['week']);
        $this->assertSame(125.0, $items['gasto_operativo']['pct']);
        $this->assertSame(2, $card['with_data']);
        $this->assertSame(101.7, $card['total']); // (20·90 + 10·125) / 30
    }

    public function test_supervisor_screen_shows_own_kpis(): void
    {
        $this->actingAs($this->supAUser)
            ->get(route('cascadeo.index', ['periodo' => '2026-10']))
            ->assertOk()
            ->assertSee('Supervisor Uno')
            ->assertSee('Venta de su ratio (litros) vs meta')
            ->assertSee('Venta diaria ATQ')
            ->assertSee('Captura manual')
            ->assertSee('Sin datos')
            ->assertDontSee('Supervisor Dos');
    }

    public function test_zone_manager_sees_supervisors_in_breakdown_and_can_open_them(): void
    {
        $this->actingAs($this->zonaUser)
            ->get(route('cascadeo.index'))
            ->assertOk()
            ->assertSee('Supervisor Uno')
            ->assertSee('Supervisor Dos');

        $this->actingAs($this->zonaUser)
            ->get(route('cascadeo.show', $this->supB))
            ->assertOk()
            ->assertSee('Supervisor EC');
    }

    public function test_prorates_flow_kpis_by_working_days_at_the_cut(): void
    {
        // Septiembre 2026: 26 días hábiles (lun-sáb). Corte 2 = día 13 → 11 días hábiles.
        $litros = KpiDefinition::where('key', 'litros_vendidos')->value('id');
        KpiTarget::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $litros, 'year' => 2026, 'month' => 9, 'target' => 26000]);
        KpiResult::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $litros, 'year' => 2026, 'month' => 9, 'week' => 2, 'value' => 11000]);

        // SLA (no es de flujo) con valor mensual: sin prorrateo
        $sla = KpiDefinition::where('key', 'sla_surtido')->value('id');
        KpiTarget::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $sla, 'year' => 2026, 'month' => 9, 'target' => 70]);
        KpiResult::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $sla, 'year' => 2026, 'month' => 9, 'week' => 0, 'value' => 63]);

        $items = app(Scorecard::class)->build($this->supA, 2026, 9)['items']->keyBy('key');

        $this->assertEquals(11000, $items['litros_vendidos']['target_cut']);
        $this->assertSame(100.0, $items['litros_vendidos']['pct']);
        $this->assertTrue($items['litros_vendidos']['prorated']);
        $this->assertNull($items['litros_vendidos']['tag']); // litros totales (contado + crédito): sin etiqueta

        $this->assertFalse($items['sla_surtido']['prorated']);
        $this->assertSame(90.0, $items['sla_surtido']['pct']);
    }

    public function test_kpis_not_measured_yet_do_not_count_even_with_data(): void
    {
        // NPS: "todavía no se mide" (cascadeo.kpis_no_medidos)
        $nps = KpiDefinition::where('key', 'nps')->value('id');
        KpiTarget::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $nps, 'year' => 2026, 'month' => 9, 'target' => 70]);
        KpiResult::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $nps, 'year' => 2026, 'month' => 9, 'week' => 0, 'value' => 63]);

        $item = app(Scorecard::class)->build($this->supA, 2026, 9)['items']->firstWhere('key', 'nps');

        $this->assertNull($item['pct']);
        $this->assertSame('No se mide', $item['tag']);
        $this->assertSame('No se mide', $item['status']['label']);
        $this->assertEquals(63, $item['result']);   // el real se sigue viendo
    }

    public function test_annual_view_accumulates_from_january_to_the_selected_month(): void
    {
        $add = function (string $key, int $month, ?float $target, ?float $value, int $week) {
            $defId = KpiDefinition::where('key', $key)->value('id');
            if ($target !== null) {
                KpiTarget::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => $month, 'target' => $target]);
            }
            if ($value !== null) {
                KpiResult::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => $month, 'week' => $week, 'value' => $value]);
            }
        };

        // Litros (se suma). Ene y feb completos (último corte); mar con venta pero sin meta: no entra.
        $add('litros_vendidos', 1, 1000, 900, 5);
        $add('litros_vendidos', 2, 1000, 1100, 5);
        $add('litros_vendidos', 3, null, 500, 5);
        // NPS (puntos: se promedia)
        $add('nps', 1, 70, 63, 0);
        $add('nps', 2, 70, 77, 0);

        $scorecard = app(Scorecard::class);
        $items     = $scorecard->build($this->supA, 2026, 3, true)['items']->keyBy('key');

        $this->assertEquals(2000, $items['litros_vendidos']['result']);
        $this->assertEquals(2000, $items['litros_vendidos']['target']);
        $this->assertSame(100.0, $items['litros_vendidos']['pct']);
        $this->assertSame([1, 2], $items['litros_vendidos']['months']);
        $this->assertSame([3], $items['litros_vendidos']['months_out']);
        $this->assertEquals(70, $items['nps']['result']);
        $this->assertSame('promedio', $items['nps']['aggregation']);

        // KPIs que ya vienen acumulados del año (meta anual): se toma el último mes, no se suman
        $this->assertSame(Scorecard::AGG_LAST, Scorecard::aggregation(KpiDefinition::where('key', 'atq_nuevos')->firstOrFail()));
        $this->assertSame(Scorecard::AGG_SUM, Scorecard::aggregation(KpiDefinition::where('key', 'litros_vendidos')->firstOrFail()));

        // Vista mensual de marzo: no cambia
        $march = $scorecard->build($this->supA, 2026, 3)['items']->keyBy('key');
        $this->assertEquals(500, $march['litros_vendidos']['result']);
        $this->assertNull($march['litros_vendidos']['pct']);

        // Viendo febrero en anual: solo ene-feb
        $this->assertEquals(2000, $scorecard->build($this->supA, 2026, 2, true)['items']->firstWhere('key', 'litros_vendidos')['result']);

        $this->actingAs($this->supAUser)
            ->get(route('cascadeo.index', ['periodo' => '2026-03', 'vista' => 'anual']))
            ->assertOk()
            ->assertSee('Vista anual')
            ->assertSee('Meta acumulada (Ene–Mar)')
            ->assertSee('Suma de 2 meses')
            ->assertSee('sin Mar');

        $this->actingAs($this->supAUser)
            ->get(route('cascadeo.index', ['periodo' => '2026-03']))
            ->assertOk()
            ->assertSee('Meta (Marzo)')
            ->assertDontSee('Meta acumulada');
    }

    public function test_breakdown_shows_liters_without_supervisor(): void
    {
        config(['cascadeo.litros_supervisor_contado' => false]);

        $this->load($this->zona, 'litros_vendidos', 1000, [1 => 1000]);
        $this->load($this->supA, 'litros_vendidos', 500, [1 => 600]);
        $this->load($this->supB, 'litros_vendidos', 500, [1 => 300]);

        $scorecard = app(Scorecard::class);
        $item      = $scorecard->build($this->zona, 2026, 10)['items']->firstWhere('key', 'litros_vendidos');
        $rest      = Scorecard::remainder($item, $scorecard->children($this->zona, 2026, 10));

        $this->assertSame('Sin supervisor asignado', $rest['label']);
        $this->assertSame(100.0, $rest['value']);
        $this->assertSame(10.0, $rest['share']);

        // Un KPI que no es de volumen no se reparte
        $nps = $scorecard->build($this->zona, 2026, 10)['items']->firstWhere('key', 'nps');
        $this->assertNull(Scorecard::remainder($nps, $scorecard->children($this->zona, 2026, 10)));

        $this->actingAs($this->zonaUser)
            ->get(route('cascadeo.index', ['periodo' => '2026-10']))
            ->assertSee('Sin supervisor asignado')
            ->assertSee('planta, ajustes y ventas con vendedor estándar')
            ->assertSee('10.0% del total')   // resto
            ->assertSee('60.0% del total');  // supervisor A: 600 de 1,000

        // Con los supervisores medidos solo en contado, la diferencia no es "venta sin supervisor".
        config(['cascadeo.litros_supervisor_contado' => true]);
        $this->assertNull(Scorecard::remainder($item, $scorecard->children($this->zona, 2026, 10)));
    }

    public function test_supervisor_cannot_open_a_peer_node(): void
    {
        $this->actingAs($this->supAUser)
            ->get(route('cascadeo.show', $this->supB))
            ->assertForbidden();
    }

    public function test_user_without_node_sees_empty_state(): void
    {
        $user = User::factory()->create([
            'role_id'     => Role::where('slug', 'kpi')->value('id'),
            'company_id'  => $this->company->id,
            'group_id'    => $this->company->group_id,
            'scope_level' => 'company',
        ]);

        $this->actingAs($user)
            ->get(route('cascadeo.index'))
            ->assertOk()
            ->assertSee('Aún no tienes objetivos asignados');
    }
}
