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

/**
 * Dirección y regionales: ir directo a la boleta de una zona y filtrar el resumen por zonas
 * (25 nov 2026). Dirección → Región Norte (Zona Alfa, Zona Beta) y Región Sur (Zona Gamma).
 */
class CascadeoZoneSelectorTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private OrgNode $dir;
    private OrgNode $norte;
    private OrgNode $alfa;
    private OrgNode $beta;
    private OrgNode $gamma;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);

        Role::firstOrCreate(['slug' => 'kpi'], ['name' => 'kpi']);
        config(['cascadeo.company_ids' => [$this->company->id]]);
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->dir   = $this->node(null, OrgNode::KIND_DIRECCION, 'Dirección', '06');
        $this->norte = $this->node($this->dir, OrgNode::KIND_REGION, 'Región Norte', '06-NORTE');
        $sur         = $this->node($this->dir, OrgNode::KIND_REGION, 'Región Sur', '06-SUR');
        $this->alfa  = $this->node($this->norte, OrgNode::KIND_ZONA, 'Zona Alfa', '06-01');
        $this->beta  = $this->node($this->norte, OrgNode::KIND_ZONA, 'Zona Beta', '06-02');
        $this->gamma = $this->node($sur, OrgNode::KIND_ZONA, 'Zona Gamma', '06-03');
        $this->node($this->alfa, OrgNode::KIND_SUPERVISOR, 'Ratio Alfa', 'S1', 'atq');

        $defId = KpiDefinition::where('key', 'litros_vendidos')->value('id');
        foreach ([$this->dir, $this->norte, $sur, $this->alfa, $this->beta, $this->gamma] as $node) {
            KpiTarget::create(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => 10, 'target' => 1000]);
            KpiResult::create(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => 10, 'week' => 0, 'value' => 900]);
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

    public function test_direction_and_regional_can_jump_to_a_zone_and_a_zone_manager_cannot(): void
    {
        // Dirección: todas las zonas, agrupadas por región
        $this->actingAs($this->user($this->dir))
            ->get(route('cascadeo.index', ['periodo' => '2026-10']))
            ->assertOk()
            ->assertSee('Ir a zona…')
            ->assertSee('<optgroup label="Región Norte">', false)
            ->assertSee(route('cascadeo.show', ['orgNode' => $this->gamma, 'periodo' => '2026-10']), false);

        // Regional: solo sus zonas
        $regional = $this->user($this->norte);
        $this->assertSame([$this->alfa->id, $this->beta->id], $regional->cascadeoZoneOptions()->flatten()->pluck('id')->all());

        // Gerente de zona: una sola zona, sin selector
        $this->actingAs($this->user($this->alfa))
            ->get(route('cascadeo.index', ['periodo' => '2026-10']))
            ->assertOk()
            ->assertDontSee('Ir a zona…');
    }

    public function test_summary_can_be_filtered_by_zones(): void
    {
        $user = $this->user($this->dir);

        $summary = app(Summary::class)->build($user, 2026, 10, zoneIds: [$this->alfa->id]);
        $names   = $summary['rows']->pluck('node.name')->all();

        // La zona con su equipo y los niveles de arriba que la contienen; nada de las otras
        $this->assertSame(['Dirección', 'Región Norte', 'Zona Alfa', 'Ratio Alfa'], $names);
        // El resto de un nivel de arriba incluiría zonas no elegidas: no se muestra
        $norte = $summary['rows']->firstWhere('node.name', 'Región Norte');
        $this->assertNull(collect($norte['team'])->firstWhere('key', 'litros_vendidos')['rest']);

        $this->actingAs($user)
            ->get(route('cascadeo.summary', ['periodo' => '2026-10', 'zonas' => [$this->alfa->id, $this->gamma->id]]))
            ->assertOk()
            ->assertSee('Zonas: 2 de 3')
            ->assertSee('Solo las zonas')
            ->assertSee('name="zonas[]" value="' . $this->gamma->id . '"', false);
    }

    public function test_direction_individual_objectives_are_the_average_of_its_regions(): void
    {
        // Región Norte y Región Sur: solo litros con dato, 900 de 1,000 → 90 % cada una
        $defId = \App\Cascadeo\Models\KpiDefinition::where('key', 'cumplimiento_objetivos')->value('id');
        KpiTarget::create(['org_node_id' => $this->dir->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => 10, 'target' => 90]);

        $item = app(\App\Cascadeo\Services\Scorecard::class)->build($this->dir, 2026, 10)['items']->firstWhere('key', 'cumplimiento_objetivos');

        $this->assertEquals(90, $item['result']);
        $this->assertSame(100.0, $item['pct']);
        $this->assertSame('Calculado', $item['tag']);
    }

    public function test_zones_outside_the_users_branch_are_ignored(): void
    {
        $regional = $this->user($this->norte);

        // Gamma es de otra región: el filtro la ignora y queda sin filtro
        $this->actingAs($regional)
            ->get(route('cascadeo.summary', ['periodo' => '2026-10', 'zonas' => [$this->gamma->id]]))
            ->assertOk()
            ->assertSee('Zonas: todas')
            ->assertDontSee('Zona Gamma');
    }
}
