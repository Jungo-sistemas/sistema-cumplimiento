<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiProfileKpi;
use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use App\Models\Group;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CascadeoKpiCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CascadeoKpiCatalogSeeder::class);
    }

    private function node(string $kind, ?string $segment = null): OrgNode
    {
        $group   = Group::firstOrCreate(['slug' => 'test'], ['name' => 'Test', 'is_active' => true]);
        $company = Company::firstOrCreate(['name' => 'Empresa'], ['group_id' => $group->id]);

        return OrgNode::create([
            'company_id' => $company->id,
            'kind'       => $kind,
            'name'       => $kind,
            'segment'    => $segment,
        ]);
    }

    public function test_weights_add_up_to_100_for_every_profile(): void
    {
        $totals = KpiProfileKpi::where('is_active', true)
            ->get()
            ->groupBy('profile')
            ->map(fn ($rows) => (float) $rows->sum('weight'));

        $this->assertCount(5, $totals);

        foreach ($totals as $profile => $total) {
            $this->assertEqualsWithDelta(100.0, $total, 0.001, "Las ponderaciones de {$profile} no suman 100");
        }
    }

    public function test_each_node_gets_the_catalog_of_its_profile(): void
    {
        $this->assertSame(18, $this->node(OrgNode::KIND_DIRECCION)->kpiCatalog()->count());
        $this->assertSame(11, $this->node(OrgNode::KIND_REGION)->kpiCatalog()->count());
        $this->assertSame(9, $this->node(OrgNode::KIND_ZONA)->kpiCatalog()->count());
        $this->assertSame(9, $this->node(OrgNode::KIND_SUPERVISOR, 'atq')->kpiCatalog()->count());
        $this->assertSame(8, $this->node(OrgNode::KIND_SUPERVISOR, 'ec')->kpiCatalog()->count());
    }

    public function test_supervisor_without_segment_has_no_catalog(): void
    {
        $this->assertSame(0, $this->node(OrgNode::KIND_SUPERVISOR)->kpiCatalog()->count());
    }

    public function test_catalog_keeps_excel_names_order_and_levers(): void
    {
        $catalog = $this->node(OrgNode::KIND_SUPERVISOR, 'atq')->kpiCatalog();

        $this->assertSame('Utilidad neta de su ratio vs ppto', $catalog->first()->display_name);
        $this->assertSame(
            ['Venta diaria ATQ', 'Venta cero de la región', 'Visitas a clientes top', 'Visitas a clientes con mayor variación de consumo'],
            $catalog->firstWhere('definition.key', 'litros_vendidos')->levers
        );
    }

    public function test_sources_follow_the_excel_colors(): void
    {
        $sources = fn (string $profile) => KpiProfileKpi::where('profile', $profile)->pluck('source')->countBy()->all();

        $this->assertSame(['auto' => 6, 'manual' => 12], $sources(OrgNode::PROFILE_DIRECCION));
        $this->assertSame(['auto' => 5, 'manual' => 4], $sources(OrgNode::PROFILE_SUPERVISOR_ATQ));
        // En EC el gasto operativo era captura manual (beige en el Excel); ahora sale del reporte de Finanzas.
        $this->assertSame(['auto' => 5, 'manual' => 3], $sources(OrgNode::PROFILE_SUPERVISOR_EC));
    }

    public function test_hidden_kpis_are_left_out_of_the_catalog(): void
    {
        KpiProfileKpi::where('profile', OrgNode::PROFILE_SUPERVISOR_ATQ)
            ->whereHas('definition', fn ($q) => $q->where('key', 'nps'))
            ->update(['source' => KpiProfileKpi::SOURCE_HIDDEN]);

        $catalog = $this->node(OrgNode::KIND_SUPERVISOR, 'atq')->kpiCatalog();

        $this->assertSame(8, $catalog->count());
        $this->assertNull($catalog->firstWhere('definition.key', 'nps'));
    }

    public function test_cost_and_safety_kpis_are_lower_is_better(): void
    {
        foreach (['gasto_operativo', 'cartera_vencida_60', 'accidentes', 'rotacion_personal'] as $key) {
            $this->assertTrue(KpiDefinition::where('key', $key)->first()->isLowerBetter(), $key);
        }

        $this->assertFalse(KpiDefinition::where('key', 'litros_vendidos')->first()->isLowerBetter());
    }

    public function test_seeder_is_idempotent(): void
    {
        $before = KpiProfileKpi::count();

        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->assertSame($before, KpiProfileKpi::count());
        $this->assertSame(26, KpiDefinition::count());
    }
}
