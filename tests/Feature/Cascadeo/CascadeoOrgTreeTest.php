<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Árbol de prueba (mismo forma que el piloto, con datos inventados):
 *
 *   Dirección → Región → Zona → 2 supervisores ATQ + 1 supervisor EC
 */
class CascadeoOrgTreeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private int $kpiRoleId;

    /** @var array<string, User> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);

        foreach (['superadmin', 'admin', 'kpi'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }

        $this->kpiRoleId = Role::where('slug', 'kpi')->value('id');

        config(['cascadeo.company_ids' => [$this->company->id]]);

        $direccion = $this->node(null, OrgNode::KIND_DIRECCION, 'Dirección', 'direccion');
        $region    = $this->node($direccion, OrgNode::KIND_REGION, 'Región Norte', 'region');
        $zona      = $this->node($region, OrgNode::KIND_ZONA, 'Zona 99', 'zona');

        $this->node($zona, OrgNode::KIND_SUPERVISOR, 'Supervisor ATQ A', 'sup_atq_a', 'atq');
        $this->node($zona, OrgNode::KIND_SUPERVISOR, 'Supervisor ATQ B', 'sup_atq_b', 'atq');
        $this->node($zona, OrgNode::KIND_SUPERVISOR, 'Supervisor EC A', 'sup_ec_a', 'ec');
    }

    private function node(?OrgNode $parent, string $kind, string $name, string $userKey, ?string $segment = null): OrgNode
    {
        $node = OrgNode::create([
            'company_id' => $this->company->id,
            'parent_id'  => $parent?->id,
            'kind'       => $kind,
            'name'       => $name,
            'segment'    => $segment,
        ]);

        $user = User::factory()->create([
            'name'          => $name,
            'role_id'       => $this->kpiRoleId,
            'company_id'    => $this->company->id,
            'group_id'      => $this->company->group_id,
            'scope_level'   => 'company',
            'module_access' => 'cumplimiento',
        ]);

        $user->orgNodes()->attach($node->id);
        $this->users[$userKey] = $user;

        return $node;
    }

    public function test_each_level_sees_its_node_and_everything_below(): void
    {
        $this->assertSame(6, $this->users['direccion']->visibleOrgNodeIds()->count());
        $this->assertSame(5, $this->users['region']->visibleOrgNodeIds()->count());
        $this->assertSame(4, $this->users['zona']->visibleOrgNodeIds()->count());
        $this->assertSame(1, $this->users['sup_atq_a']->visibleOrgNodeIds()->count());
    }

    public function test_supervisor_does_not_see_peers(): void
    {
        $peer = OrgNode::where('name', 'Supervisor EC A')->firstOrFail();

        $this->assertNotContains($peer->id, $this->users['sup_atq_a']->visibleOrgNodeIds());
    }

    public function test_inactive_assignment_hides_the_subtree(): void
    {
        OrgNode::where('kind', OrgNode::KIND_ZONA)->update(['is_active' => false]);

        $this->assertSame(0, $this->users['zona']->visibleOrgNodeIds()->count());
    }

    public function test_admin_of_enabled_company_sees_whole_tree(): void
    {
        $admin = User::factory()->create([
            'role_id'     => Role::where('slug', 'admin')->value('id'),
            'company_id'  => $this->company->id,
            'group_id'    => $this->company->group_id,
            'scope_level' => 'company',
        ]);

        $this->assertSame(6, $admin->visibleOrgNodeIds()->count());
    }

    public function test_cascadeo_page_lists_only_visible_nodes(): void
    {
        $this->actingAs($this->users['sup_atq_b'])
            ->get(route('cascadeo.index'))
            ->assertOk()
            ->assertSee('Supervisor ATQ B')
            ->assertDontSee('Supervisor ATQ A');
    }
}
