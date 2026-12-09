<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiPeriodClosure;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\PreviousMonthTargets;
use App\Models\Company;
use App\Models\Group;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Margen de contribución sin presupuesto: meta = real del mes anterior (9 dic 2026). */
class CascadeoPreviousMonthTargetsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private OrgNode $zona;
    private int $margen;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        config(['cascadeo.company_ids' => [$this->company->id], 'cascadeo.kpis_meta_mes_anterior' => ['margen_contribucion']]);
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $dir        = OrgNode::create(['company_id' => $this->company->id, 'kind' => OrgNode::KIND_DIRECCION, 'name' => 'Dirección', 'external_key' => '06', 'is_measured' => true]);
        $this->zona = OrgNode::create(['company_id' => $this->company->id, 'parent_id' => $dir->id, 'kind' => OrgNode::KIND_ZONA, 'name' => 'Zona 01', 'external_key' => '06-01', 'is_measured' => true]);
        $this->margen = KpiDefinition::where('key', 'margen_contribucion')->value('id');
    }

    private function margin(int $month, float $value): void
    {
        KpiResult::updateOrCreate(
            ['org_node_id' => $this->zona->id, 'kpi_definition_id' => $this->margen, 'year' => 2026, 'month' => $month, 'week' => KpiResult::WEEK_MONTHLY],
            ['value' => $value, 'origin' => 'cubo']
        );
    }

    private function target(int $month): ?float
    {
        $value = KpiTarget::where(['org_node_id' => $this->zona->id, 'kpi_definition_id' => $this->margen, 'year' => 2026, 'month' => $month])->value('target');

        return $value === null ? null : (float) $value;
    }

    public function test_the_target_of_a_month_is_the_real_of_the_month_before(): void
    {
        $this->margin(9, 100);
        $this->margin(10, 120);

        app(PreviousMonthTargets::class)->apply(2026, [10]);

        $this->assertNull($this->target(9), 'solo el mes cargado y el siguiente');
        $this->assertSame(100.0, $this->target(10));
        $this->assertSame(120.0, $this->target(11), 'el mes siguiente ya tiene con qué compararse');

        // Si el real del mes anterior cambia (recarga), la meta lo sigue
        $this->margin(9, 90);
        app(PreviousMonthTargets::class)->apply(2026, [10]);
        $this->assertSame(90.0, $this->target(10));

        // Y si el mes anterior se queda sin real, se quita la meta que puso la regla
        KpiResult::where(['org_node_id' => $this->zona->id, 'month' => 9])->delete();
        app(PreviousMonthTargets::class)->apply(2026, [10]);
        $this->assertNull($this->target(10));
    }

    public function test_a_target_from_capture_or_finanzas_and_closed_months_are_kept(): void
    {
        $this->margin(9, 100);
        $this->margin(10, 120);

        $run = KpiImportRun::create(['file_name' => 'Captura en pantalla', 'origin' => 'manual', 'status' => 'ok']);
        KpiTarget::create(['org_node_id' => $this->zona->id, 'kpi_definition_id' => $this->margen, 'year' => 2026, 'month' => 10, 'target' => 500, 'origin' => 'manual', 'import_run_id' => $run->id]);
        KpiPeriodClosure::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'closed_at' => now()]);

        $result = app(PreviousMonthTargets::class)->apply(2026, [10]);

        $this->assertSame(500.0, $this->target(10));
        $this->assertNull($this->target(11));
        $this->assertEqualsCanonicalizing(
            [PreviousMonthTargets::KEPT, PreviousMonthTargets::CLOSED],
            collect($result['rows'])->where('node.id', $this->zona->id)->pluck('status')->all()
        );
    }

    public function test_the_command_fills_the_whole_year_and_the_kpi_list_turns_it_off(): void
    {
        foreach ([1 => 10, 2 => 20, 3 => 30] as $month => $value) {
            $this->margin($month, $value);
        }

        $this->artisan('cascadeo:metas-mes-anterior', ['anio' => '2026', '--dry-run' => true])->assertSuccessful();
        $this->assertNull($this->target(2));

        $this->artisan('cascadeo:metas-mes-anterior', ['anio' => '2026'])->assertSuccessful();
        $this->assertNull($this->target(1), 'enero no tiene diciembre del año anterior');
        $this->assertSame([2 => 10.0, 3 => 20.0, 4 => 30.0], array_filter(array_map(fn ($m) => $this->target($m), array_combine(range(1, 12), range(1, 12)))));

        KpiTarget::query()->delete();
        config(['cascadeo.kpis_meta_mes_anterior' => []]);
        $this->artisan('cascadeo:metas-mes-anterior', ['anio' => '2026'])->assertSuccessful();
        $this->assertSame(0, KpiTarget::count());
    }
}
