<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CascadeoUsuariosTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));

        parent::tearDown();
    }

    private function csv(array $lines): string
    {
        $this->files[] = $file = tempnam(sys_get_temp_dir(), 'usuarios') . '.csv';
        file_put_contents($file, implode("\n", $lines));

        return $file;
    }

    public function test_creates_kpi_users_from_the_org_chart_with_each_level_email(): void
    {
        $group   = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        Role::firstOrCreate(['slug' => 'kpi'], ['name' => 'kpi']);
        config(['cascadeo.company_ids' => [$company->id]]);

        $node   = fn (?OrgNode $parent, string $kind, string $key, ?string $responsible) => OrgNode::create([
            'company_id' => $company->id, 'parent_id' => $parent?->id, 'kind' => $kind, 'name' => "Nodo {$key}", 'external_key' => $key, 'responsible' => $responsible,
        ]);
        $region = $node(null, OrgNode::KIND_REGION, '06-ESTE', 'PERSONA REGIONAL');
        $zona   = $node($region, OrgNode::KIND_ZONA, '06-99', 'PERSONA GERENTE');
        $sup    = $node($zona, OrgNode::KIND_SUPERVISOR, '111', 'PERSONA GERENTE');      // gerente que también lleva ratio
        $sup2   = $node($zona, OrgNode::KIND_SUPERVISOR, '222', 'PERSONA SUPERVISORA');
        $vacant = $node($region, OrgNode::KIND_ZONA, '06-98', null);                       // sin gerente: no se crea nadie

        $this->artisan('cascadeo:usuarios', [
            '--zonales'      => $this->csv(['mes,zona_id,zona,perfil,gerente,correo,numempleado', '1,99,Z,1,PERSONA REGIONAL,viejo.zona@vigia.test,1', '9,99,Z,1,PERSONA GERENTE,gerente@vigia.test,2']),
            '--regionales'   => $this->csv(['zona_id,zona,perfil_regional,regional,correo,ultimo_cambio', '99,Z,1,PERSONA REGIONAL,regional@vigia.test,2026-01-01']),
            '--supervisores' => $this->csv(['mes,zona_id,zona,tipo,perfil,correo,supervisor,empleados,meta_supervisor', '9,99,Z,ATQ,1,supervisora@vigia.test,PERSONA SUPERVISORA,5,100']),
            '--correo-local' => true,
        ])->assertSuccessful();

        // Cada nivel con el correo de su archivo, en @example.com; el gerente con ratio es un solo usuario en sus dos nodos
        $this->assertSame([$region->id], User::where('email', 'regional@example.com')->firstOrFail()->orgNodes()->pluck('cascadeo_org_nodes.id')->all());
        $this->assertEqualsCanonicalizing([$zona->id, $sup->id], User::where('email', 'gerente@example.com')->firstOrFail()->orgNodes()->pluck('cascadeo_org_nodes.id')->all());
        $this->assertSame([$sup2->id], User::where('email', 'supervisora@example.com')->firstOrFail()->orgNodes()->pluck('cascadeo_org_nodes.id')->all());
        $this->assertTrue(User::where('email', 'supervisora@example.com')->first()->isKpi());
        $this->assertSame(3, User::count());
        $this->assertSame(0, $vacant->users()->count());
    }
}
