<?php

namespace Tests\Feature;

use App\Application\Cascadeo\Scorecard;
use App\Models\Company;
use App\Models\Group;
use App\Models\KpiDefinition;
use App\Models\KpiResult;
use App\Models\KpiTarget;
use App\Models\OrgNode;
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

    public function test_without_data_every_kpi_is_sin_datos(): void
    {
        $card = app(Scorecard::class)->build($this->supA, 2026, 10);

        $this->assertCount(9, $card['items']);
        $this->assertNull($card['total']);
        $this->assertSame(9, $card['counts']['none']);
    }

    public function test_uses_last_cut_and_weights_only_kpis_with_data(): void
    {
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
