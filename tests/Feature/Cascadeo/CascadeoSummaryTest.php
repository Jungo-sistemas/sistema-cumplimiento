<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\Summary;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CascadeoSummaryTest extends TestCase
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
        config(['cascadeo.company_ids' => [$this->company->id], 'cascadeo.prorrateo_kpis' => []]);

        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->zona = $this->node(null, OrgNode::KIND_ZONA, 'Zona 99');
        $this->supA = $this->node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio A', 'atq');
        $this->supB = $this->node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio B', 'ec');

        $this->zonaUser = $this->user('Gerente Zona 99', $this->zona);
        $this->supAUser = $this->user('Supervisor Uno', $this->supA);
        $this->user('Supervisor Dos', $this->supB);

        // Octubre: zona en 90 % (septiembre 80 %), supervisor A en 130 %, supervisor B en negativo
        $this->load($this->zona, 'litros_vendidos', 9, 1000, 800);
        $this->load($this->zona, 'litros_vendidos', 10, 1000, 900);
        $this->load($this->supA, 'litros_vendidos', 10, 1000, 1300);
        $this->load($this->supB, 'utilidad_neta', 10, 100, -50);
    }

    private function node(?OrgNode $parent, string $kind, string $name, ?string $segment = null): OrgNode
    {
        return OrgNode::create(['company_id' => $this->company->id, 'parent_id' => $parent?->id, 'kind' => $kind, 'name' => $name, 'segment' => $segment]);
    }

    private function user(string $name, OrgNode $node): User
    {
        $user = User::factory()->create([
            'name' => $name, 'role_id' => Role::where('slug', 'kpi')->value('id'), 'company_id' => $this->company->id,
            'group_id' => $this->company->group_id, 'scope_level' => 'company', 'module_access' => 'cumplimiento',
        ]);
        $user->orgNodes()->attach($node->id);

        return $user;
    }

    private function load(OrgNode $node, string $key, int $month, float $target, float $result): void
    {
        $defId = KpiDefinition::where('key', $key)->value('id');
        KpiTarget::create(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => $month, 'target' => $target]);
        KpiResult::create(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => $month, 'week' => 0, 'value' => $result]);
    }

    public function test_tree_and_heatmap_are_built_from_the_scorecards(): void
    {
        $summary = app(Summary::class)->build($this->zonaUser, 2026, 10);

        // Árbol: la zona y sus dos supervisores, con la boleta de cada uno
        $this->assertCount(1, $summary['tree']);
        $this->assertCount(2, $summary['tree'][0]['children']);
        $this->assertSame([0, 1, 1], $summary['rows']->pluck('depth')->all());

        $zona = $summary['rows'][0];
        $this->assertSame(90.0, $zona['card']['total']);
        $this->assertSame(10.0, $zona['trend']);   // 90 % contra 80 % de septiembre
        $this->assertEquals(20, $zona['measured']); // solo litros (20 de 100 puntos) tiene meta y resultado

        $this->assertSame(130.0, $summary['rows'][1]['card']['total']);
        $this->assertSame(0.0, $summary['rows'][2]['card']['total']); // −50 % de utilidad: califica en el piso (0 %)

        // Columnas: solo los KPIs con dato en algún nodo, en el orden de la ficha; los demás se cuentan como ocultos
        $this->assertSame(['utilidad_neta', 'litros_vendidos'], array_keys($summary['columns']));
        $this->assertGreaterThan(0, $summary['hidden_columns']);
    }

    public function test_summary_page_shows_the_branch_of_the_user(): void
    {
        $this->actingAs($this->zonaUser)
            ->get(route('cascadeo.summary', ['periodo' => '2026-10']))
            ->assertOk()
            ->assertSee('Árbol de cumplimiento')
            ->assertSee('Supervisor Uno')
            ->assertSee('Supervisor Dos')
            ->assertSee('130.0%')
            ->assertSee('cs-node-green-2', false)  // arriba de 120 %: verde más intenso
            ->assertSee('width: 100%', false)      // la barra no pasa de 100 %
            ->assertSee('width: 0%', false)        // negativo: barra vacía, número real
            ->assertSee('De dónde salen sus puntos')
            ->assertSee('cs-trend-' . $this->zona->id, false)
            ->assertSee('Abrir todo');

        // Un supervisor solo ve su tarjeta
        $this->actingAs($this->supAUser)
            ->get(route('cascadeo.summary', ['periodo' => '2026-10', 'vista' => 'anual']))
            ->assertOk()
            ->assertSee('Supervisor Uno')
            ->assertDontSee('Supervisor Dos')
            ->assertDontSee('Gerente Zona 99');
    }

    public function test_points_breakdown_adds_up_to_the_general_compliance_and_series_feed_the_trend(): void
    {
        // Zona: utilidad 120 % (peso 30) y litros 90 % (peso 20) → general (30×120 + 20×90) ÷ 50 = 108 %
        $this->load($this->zona, 'utilidad_neta', 10, 100, 120);
        $summary = app(Summary::class)->build($this->zonaUser, 2026, 10);
        $zona    = $summary['rows'][0];

        $contrib = Summary::contributions($zona['card']);
        $this->assertSame(108.0, $zona['card']['total']);
        $this->assertSame(['utilidad_neta' => 72.0, 'litros_vendidos' => 36.0], $contrib['measured']->pluck('points', 'key')->all());
        $this->assertSame(108.0, $contrib['measured']->sum('points'));
        $this->assertEquals(50, $contrib['weight_measured']);
        $this->assertTrue($contrib['unmeasured']->isNotEmpty()); // margen, gasto, manuales…

        // Serie enero–octubre para la gráfica: solo septiembre y octubre tienen dato
        $this->assertSame(range(1, 10), array_keys($zona['series']));
        $this->assertSame([9 => 80.0, 10 => 108.0], array_filter($zona['series'], fn ($v) => $v !== null));
        $this->assertSame(28.0, $zona['trend']);
        $this->assertTrue($summary['tree'][0]['has_data']); // rama con datos: abierta por omisión
    }

    public function test_team_contribution_splits_the_boss_result_with_the_rest_of_the_zone(): void
    {
        // Litros de la zona: 900 = A 600 + B 200 + 100 sin supervisor. Utilidad: 1,000 = A 700 + B −50 + 350 de la zona.
        $this->load($this->supB, 'litros_vendidos', 10, 1000, 200);
        KpiResult::where('org_node_id', $this->supA->id)->update(['value' => 600]);
        $this->load($this->zona, 'utilidad_neta', 10, 1000, 1000);
        $this->load($this->supA, 'utilidad_neta', 10, 500, 700);

        $summary = app(Summary::class)->build($this->zonaUser, 2026, 10);
        $team    = collect($summary['rows'][0]['team'])->keyBy('key');

        $litros = $team['litros_vendidos'];
        $this->assertEquals(900, $litros['total']);
        $this->assertSame(['Supervisor Uno' => 66.7, 'Supervisor Dos' => 22.2], collect($litros['rows'])->pluck('share', 'name')->all());
        $this->assertSame('Sin supervisor asignado', $litros['rest']['label']);
        $this->assertSame(100.0, $litros['rest']['value']);

        $utilidad = $team['utilidad_neta'];
        $this->assertSame(['Supervisor Uno' => 70.0, 'Supervisor Dos' => -5.0], collect($utilidad['rows'])->pluck('share', 'name')->all());
        $this->assertSame('Resto de la zona', $utilidad['rest']['label']);
        $this->assertSame(350.0, $utilidad['rest']['value']);

        // Los supervisores no tienen equipo; la página muestra el panel
        $this->assertSame([], $summary['rows'][1]['team']);
        $this->actingAs($this->zonaUser)
            ->get(route('cascadeo.summary', ['periodo' => '2026-10']))
            ->assertOk()
            ->assertSee('Aporte de su equipo')
            ->assertSee('66.7%')
            ->assertSee('Resto de la zona');
    }

    public function test_heat_tones_and_bar_width(): void
    {
        $this->assertSame('none', Summary::heat(null));
        $this->assertSame('red', Summary::heat(-109.0));
        $this->assertSame('gold', Summary::heat(85.0));
        $this->assertSame('green', Summary::heat(100.0));
        $this->assertSame('green-2', Summary::heat(130.0));
        $this->assertSame('green-3', Summary::heat(311.0));

        $this->assertSame(100.0, Summary::barWidth(311.0));
        $this->assertSame(0.0, Summary::barWidth(-109.0));
        $this->assertSame(55.5, Summary::barWidth(55.5));
    }
}
