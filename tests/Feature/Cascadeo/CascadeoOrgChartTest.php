<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\Scorecard;
use App\Cascadeo\Services\Summary;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CascadeoOrgChartTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        config(['cascadeo.company_ids' => [$this->company->id], 'cascadeo.kpi_empresa' => '06', 'cascadeo.zonas_medidas' => ['06-01']]);
        $this->seed(CascadeoKpiCatalogSeeder::class);

        // Piloto que ya existe: dirección → Centro → Zona 01 → supervisor 1001
        $dir  = OrgNode::create(['company_id' => $this->company->id, 'kind' => OrgNode::KIND_DIRECCION, 'name' => 'Dirección MDI', 'external_key' => '06']);
        $reg  = OrgNode::create(['company_id' => $this->company->id, 'parent_id' => $dir->id, 'kind' => OrgNode::KIND_REGION, 'name' => 'Región CENTRO', 'external_key' => '06-CENTRO']);
        $zona = OrgNode::create(['company_id' => $this->company->id, 'parent_id' => $reg->id, 'kind' => OrgNode::KIND_ZONA, 'name' => 'Zona 01 · San Nicolás', 'external_key' => '06-01']);
        OrgNode::create(['company_id' => $this->company->id, 'parent_id' => $zona->id, 'kind' => OrgNode::KIND_SUPERVISOR, 'name' => 'Ratio Piloto', 'segment' => 'atq', 'external_key' => '1001']);

        DB::table('cascadeo_zones')->insert([
            ['zone_key' => '06-01', 'empresa' => '06', 'name' => 'SAN NICOLAS', 'region' => 'CENTRO'],
            ['zone_key' => '06-04', 'empresa' => '06', 'name' => 'REYNOSA', 'region' => 'CENTRO'],
            ['zone_key' => '06-33', 'empresa' => '06', 'name' => 'ALAMO', 'region' => 'ESTE'],
            ['zone_key' => '06-58', 'empresa' => '06', 'name' => 'LAREDO', 'region' => 'ADMINISTRACION'],
        ]);
        DB::table('cascadeo_meter_months')->insert([
            ['zone_key' => '06-04', 'year' => 2026, 'month' => 10, 'meter_key' => 'E.C. CENTRO', 'supervisor_key' => '2001', 'liters' => 900],
            ['zone_key' => '06-04', 'year' => 2026, 'month' => 10, 'meter_key' => '310', 'supervisor_key' => '2001', 'liters' => 100],
            ['zone_key' => '06-33', 'year' => 2026, 'month' => 10, 'meter_key' => '412', 'supervisor_key' => '3001', 'liters' => 500],
            ['zone_key' => '06-33', 'year' => 2026, 'month' => 10, 'meter_key' => 'PLANTA ALAMO', 'supervisor_key' => '3001', 'liters' => 9000], // planta: no cuenta
        ]);

        $this->files['zonales'] = $this->tmp('csv', implode("\n", [
            'mes,zona_id,zona,perfil,gerente,correo,numempleado',
            '9,1,SAN NICOLAS,2,GERENTE VIEJO,a@empresa.test,100',
            '10,1,SAN NICOLAS,2,GERENTE UNO,a@empresa.test,101',
            '10,4,REYNOSA,8,GERENTE DOS,b@empresa.test,102',
            '10,33,Alamo,41,GERENTE TRES,c@empresa.test,103',
            '10,58,LAREDO,NULL,NULL,NULL,Gerente Administrativo58',
        ]));
        $this->files['regionales'] = $this->tmp('csv', implode("\n", [
            'zona_id,zona,perfil_regional,regional,correo,ultimo_cambio',
            '1,SAN NICOLAS,75,NULL,x@empresa.test,2026-08-14',
            '33,Alamo,69,REGIONAL ESTE,y@empresa.test,2026-04-09',
        ]));
        $this->files['supervisores'] = $this->tmp('json', json_encode([
            'ultimo_mes_registrado' => '2026-10',
            'regiones' => [[
                'region' => 'Centro',
                'zonas'  => [
                    ['zona' => 'SAN NICOLAS', 'supervisores' => [['num_sup' => 1001, 'supervisor' => 'SUPERVISOR PILOTO', 'metas' => ['2026-10' => 10]]]],
                    ['zona' => 'REYNOSA', 'supervisores' => [
                        ['num_sup' => 2001, 'supervisor' => 'SUPERVISOR EC', 'metas' => ['2026-10' => 50]],
                        ['num_sup' => 4001, 'supervisor' => 'SUPERVISOR DOBLE', 'metas' => ['2026-10' => 100]],
                        ['num_sup' => 5001, 'supervisor' => 'SIN EQUIPO', 'metas' => ['2026-10' => null]],
                    ]],
                ],
            ], [
                'region' => 'Este',
                'zonas'  => [['zona' => 'ALAMO', 'supervisores' => [
                    ['num_sup' => 3001, 'supervisor' => 'SUPERVISOR ATQ', 'metas' => ['2026-10' => 70]],
                    ['num_sup' => 4001, 'supervisor' => 'SUPERVISOR DOBLE', 'metas' => ['2026-10' => 500]],
                ]]],
            ]],
        ]));
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);

        parent::tearDown();
    }

    private function tmp(string $ext, string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'arbol') . ".{$ext}";
        file_put_contents($file, $content);

        return $file;
    }

    private function runOrgChart(): void
    {
        $this->artisan('cascadeo:organigrama', [
            '--zonales' => $this->files['zonales'], '--regionales' => $this->files['regionales'], '--supervisores' => $this->files['supervisores'],
        ])->assertSuccessful();
    }

    private function node(string $key): OrgNode
    {
        return OrgNode::where('external_key', $key)->firstOrFail();
    }

    public function test_builds_the_full_org_chart_and_marks_only_the_measured_zones(): void
    {
        $this->runOrgChart();

        // Regiones y zonas del catálogo, con su gerente del último mes del CSV
        $this->assertSame('Región Este', $this->node('06-ESTE')->name);
        $this->assertSame('REGIONAL ESTE', $this->node('06-ESTE')->responsible);
        $this->assertSame('Zona 04 · Reynosa', $this->node('06-04')->name);
        $this->assertSame('GERENTE DOS', $this->node('06-04')->responsible);
        $this->assertSame('102', $this->node('06-04')->responsible_key);
        $this->assertNull($this->node('06-58')->responsible);            // "Gerente Administrativo": sin gerente
        $this->assertNull($this->node('06-CENTRO')->responsible);        // el CSV no trae nombre del regional de Centro

        // Los nodos del piloto conservan nombre y padre; solo se les agrega el responsable
        $this->assertSame('Zona 01 · San Nicolás', $this->node('06-01')->name);
        $this->assertSame('GERENTE UNO', $this->node('06-01')->responsible);

        // Supervisores: ATQ o EC por sus medidores; el que está en dos zonas queda en la de mayor meta
        $this->assertSame('ec', $this->node('2001')->segment);
        $this->assertSame('atq', $this->node('3001')->segment);
        $this->assertSame($this->node('06-33')->id, $this->node('4001')->parent_id);
        $this->assertFalse(OrgNode::where('external_key', '5001')->exists()); // sin meta en el mes: no está activo

        // Medidos: la zona 01, su supervisor, su región y la dirección; nada más
        $measured = OrgNode::where('is_measured', true)->pluck('external_key')->sort()->values()->all();
        $this->assertSame(['06', '06-01', '06-CENTRO', '1001'], $measured);

        // Se puede volver a correr sin duplicar nada
        $count = OrgNode::count();
        $this->runOrgChart();
        $this->assertSame($count, OrgNode::count());
    }

    public function test_unmeasured_nodes_only_show_in_the_summary_tree(): void
    {
        $this->runOrgChart();
        Role::firstOrCreate(['slug' => 'admin'], ['name' => 'admin']);
        $admin = User::factory()->create([
            'role_id' => Role::where('slug', 'admin')->value('id'), 'company_id' => $this->company->id,
            'group_id' => $this->company->group_id, 'scope_level' => 'company', 'module_access' => 'cumplimiento',
        ]);

        // Boleta de la región: el desglose solo trae zonas medidas
        $children = app(Scorecard::class)->children($this->node('06-CENTRO'), 2026, 10);
        $this->assertSame(['06-01'], $children->map(fn ($c) => $c['node']->external_key)->all());

        // Resumen: todo el organigrama en el árbol; fuera del piloto sin boleta ni renglón en el mapa de calor
        $summary = app(Summary::class)->build($admin, 2026, 10);
        $this->assertSame(['06', '06-CENTRO', '06-01', '1001'], $summary['rows']->map(fn ($r) => $r['node']->external_key)->all());
        $this->assertCount(3, $summary['tree'][0]['children']); // Centro, Este, Administración

        $this->actingAs($admin)
            ->get(route('cascadeo.summary', ['periodo' => '2026-10']))
            ->assertOk()
            ->assertSee('Fuera del piloto')
            ->assertSee('GERENTE DOS')
            ->assertSee('Gerente de zona · San Nicolás')
            ->assertSee('Supervisor EC · Reynosa');
    }
}
