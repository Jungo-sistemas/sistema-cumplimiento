<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\Scorecard;
use App\Models\Company;
use App\Models\Group;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Utilidad, gasto y margen de supervisores desde el JSON de Finanzas, y reglas de cumplimiento (piso, tope, conteos). */
class CascadeoSupervisorProfitTest extends TestCase
{
    use RefreshDatabase;

    private OrgNode $zona;
    private OrgNode $supA;
    private OrgNode $supB;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $group   = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        config(['cascadeo.company_ids' => [$company->id], 'cascadeo.utilidad_supervisores' => ['fuente' => 'json', 'con_planta' => false]]);
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $node = fn (?OrgNode $parent, string $kind, string $key, ?string $segment = null) => OrgNode::create([
            'company_id' => $company->id, 'parent_id' => $parent?->id, 'kind' => $kind, 'name' => "Nodo {$key}", 'external_key' => $key, 'segment' => $segment,
        ]);
        $dir        = $node(null, OrgNode::KIND_DIRECCION, '06');
        $region     = $node($dir, OrgNode::KIND_REGION, '06-CENTRO');
        $this->zona = $node($region, OrgNode::KIND_ZONA, '06-01');
        $this->supA = $node($this->zona, OrgNode::KIND_SUPERVISOR, '1001', 'atq');
        $this->supB = $node($this->zona, OrgNode::KIND_SUPERVISOR, '1002', 'ec');

        $month = fn (float $util, float $planta, float $meta, float $gasto, float $metaGasto) => [
            'utilidad_medidores' => $util, 'planta' => $planta, 'utilidad' => $util + $planta, 'meta_utilidad' => $meta,
            'margen_contribucion' => 900, 'gasto' => $gasto, 'meta_gasto' => $metaGasto,
        ];
        $this->file = tempnam(sys_get_temp_dir(), 'utilidad') . '.json';
        file_put_contents($this->file, json_encode([
            'version'  => 'ajustado',
            'meses'    => ['2026-08', '2026-09'],
            'regiones' => [['region' => 'Centro', 'zonas' => [['zona' => 'SAN NICOLAS', 'supervisores' => [
                ['num_sup' => 1001, 'supervisor' => 'A', 'meses' => [
                    '2026-08' => $month(500, 200, 400, 100, 120),
                    '2026-09' => $month(300, 100, 600, 80, 100),
                ]],
                ['num_sup' => 1002, 'supervisor' => 'B', 'meses' => [
                    '2026-09' => $month(-140, 50, -180, 50, 40),   // meta negativa: perder menos que la meta cumple
                ]],
                ['num_sup' => 9999, 'supervisor' => 'Fuera del piloto', 'meses' => ['2026-09' => $month(1, 1, 1, 1, 1)]],
            ]]]]],
        ]));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    private function value(OrgNode $node, string $key, int $month, string $type = 'result'): ?float
    {
        $where = ['org_node_id' => $node->id, 'kpi_definition_id' => KpiDefinition::where('key', $key)->value('id'), 'year' => 2026, 'month' => $month];
        $v     = $type === 'result' ? KpiResult::where($where)->value('value') : KpiTarget::where($where)->value('target');

        return $v === null ? null : (float) $v;
    }

    public function test_loads_profit_expense_and_margin_without_the_plant(): void
    {
        // Resto de la carga anterior por litros: B no tenía medidores en agosto, se borra
        KpiResult::create(['org_node_id' => $this->supB->id, 'kpi_definition_id' => KpiDefinition::where('key', 'utilidad_neta')->value('id'),
            'year' => 2026, 'month' => 8, 'week' => 0, 'value' => 777, 'origin' => 'cubo']);

        $this->artisan('cascadeo:utilidad-supervisores', ['archivo' => $this->file])
            ->expectsOutputToContain('planta en la zona')
            ->assertSuccessful();

        $this->assertSame(500.0, $this->value($this->supA, 'utilidad_neta', 8));          // sin los 200 de la planta
        $this->assertSame(400.0, $this->value($this->supA, 'utilidad_neta', 8, 'target'));
        $this->assertSame(100.0, $this->value($this->supA, 'gasto_operativo', 8));
        $this->assertSame(120.0, $this->value($this->supA, 'gasto_operativo', 8, 'target'));
        $this->assertSame(900.0, $this->value($this->supA, 'margen_contribucion', 8));
        $this->assertNull($this->value($this->supA, 'margen_contribucion', 8, 'target'));
        $this->assertNull($this->value($this->supB, 'utilidad_neta', 8));

        // Con la planta, el supervisor suma su parte
        config(['cascadeo.utilidad_supervisores.con_planta' => true]);
        $this->artisan('cascadeo:utilidad-supervisores', ['archivo' => $this->file])->assertSuccessful();
        $this->assertSame(700.0, $this->value($this->supA, 'utilidad_neta', 8));
    }

    public function test_targets_captured_on_screen_are_kept(): void
    {
        KpiTarget::create(['org_node_id' => $this->supA->id, 'kpi_definition_id' => KpiDefinition::where('key', 'utilidad_neta')->value('id'),
            'year' => 2026, 'month' => 9, 'target' => 1234, 'origin' => KpiTarget::ORIGIN_MANUAL]);

        $this->artisan('cascadeo:utilidad-supervisores', ['archivo' => $this->file])->assertSuccessful();

        $this->assertSame(1234.0, $this->value($this->supA, 'utilidad_neta', 9, 'target'));
        $this->assertSame(300.0, $this->value($this->supA, 'utilidad_neta', 9));
    }

    public function test_compliance_has_a_floor_a_ceiling_and_handles_negative_targets_and_counts(): void
    {
        $this->artisan('cascadeo:utilidad-supervisores', ['archivo' => $this->file])->assertSuccessful();

        // Meta negativa: −140 contra −180 → 100 + 40 / 180 = 122.2 %
        $this->assertSame(122.2, Scorecard::compliance(-180, -140, false));
        $card = app(Scorecard::class)->build($this->supB, 2026, 9);
        $util = $card['items']->firstWhere('key', 'utilidad_neta');
        $this->assertSame(122.2, $util['pct']);
        $this->assertFalse($util['bounded']);

        // Gasto (menos es mejor): 50 contra meta 40 → 80 %
        $this->assertSame(80.0, $card['items']->firstWhere('key', 'gasto_operativo')['pct']);

        // Tope 150 % y piso 0 %: el % real queda para mostrarlo
        $this->assertSame(150.0, Scorecard::bounded(3483.3));
        $this->assertSame(0.0, Scorecard::bounded(-109.0));
        $this->assertSame('Tope · real 3,483.3 %', Scorecard::boundedNote(['bounded' => true, 'pct' => 150.0, 'pct_real' => 3483.3]));
        $this->assertSame('Piso · real -109.0 %', Scorecard::boundedNote(['bounded' => true, 'pct' => 0.0, 'pct_real' => -109.0]));
        $this->assertNull(Scorecard::boundedNote(['bounded' => false, 'pct' => 90.0, 'pct_real' => 90.0]));

        // Conteos (accidentes): (meta + 1) ÷ (real + 1), también con meta 0
        $this->assertSame(100.0, Scorecard::countCompliance(0, 0));
        $this->assertSame(50.0, Scorecard::countCompliance(0, 1));
        $this->assertSame(33.3, Scorecard::countCompliance(0, 2));
        $this->assertSame(54.5, Scorecard::countCompliance(5, 10));
    }
}
