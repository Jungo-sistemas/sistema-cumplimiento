<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiPeriodClosure;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use App\Models\Group;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CascadeoNewCustomerTargetsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private OrgNode $region;
    private OrgNode $zona;
    private OrgNode $supA;
    private OrgNode $supB;
    private int $nuevos;
    private int $litros;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        config(['cascadeo.company_ids' => [$this->company->id]]);

        $this->seed(CascadeoKpiCatalogSeeder::class);
        $this->nuevos = KpiDefinition::where('key', 'litros_nuevos_clientes')->value('id');
        $this->litros = KpiDefinition::where('key', 'litros_vendidos')->value('id');

        $node = fn (?OrgNode $parent, string $kind, string $key, ?string $segment = null) => OrgNode::create([
            'company_id' => $this->company->id, 'parent_id' => $parent?->id, 'kind' => $kind,
            'name' => "Nodo {$key}", 'external_key' => $key, 'segment' => $segment,
        ]);

        $direccion    = $node(null, OrgNode::KIND_DIRECCION, '06');
        $this->region = $node($direccion, OrgNode::KIND_REGION, '06-CENTRO');
        $this->zona   = $node($this->region, OrgNode::KIND_ZONA, '06-01');
        $this->supA   = $node($this->zona, OrgNode::KIND_SUPERVISOR, '1001', 'atq');
        $this->supB   = $node($this->zona, OrgNode::KIND_SUPERVISOR, '1002', 'atq');
        config(['cascadeo.zonas_medidas' => ['06-01']]);

        // Cubos cargados de enero a octubre: la zona y A todos los meses; B llegó en julio.
        foreach (range(1, 10) as $m) {
            $this->real($this->zona, $this->litros, $m, 50000);
            $this->real($this->supA, $this->litros, $m, 20000);
            if ($m >= 7) {
                $this->real($this->supB, $this->litros, $m, 10000);
            }
        }

        // Real de nuevos clientes (feb–ago). Abril de A con dos cortes: cuenta el último.
        foreach (range(2, 8) as $m) {
            $this->real($this->zona, $this->nuevos, $m, 2000);
            $this->real($this->supA, $this->nuevos, $m, $m === 4 ? 2000 : 1000, 5);
        }
        $this->real($this->supA, $this->nuevos, 4, 100, 1);
        $this->real($this->supB, $this->nuevos, 7, 500);
        $this->real($this->supB, $this->nuevos, 8, 700);
    }

    private function real(OrgNode $node, int $kpi, int $month, float $value, int $week = 5): void
    {
        KpiResult::create(['org_node_id' => $node->id, 'kpi_definition_id' => $kpi, 'year' => 2026, 'month' => $month, 'week' => $week, 'value' => $value, 'origin' => 'cubo']);
    }

    /** @return array<int, float> mes => meta de nuevos clientes */
    private function targets(OrgNode $node): array
    {
        return KpiTarget::where(['org_node_id' => $node->id, 'kpi_definition_id' => $this->nuevos, 'year' => 2026])
            ->orderBy('month')->pluck('target', 'month')->map(fn ($v) => (float) $v)->all();
    }

    private function manualTarget(OrgNode $node, int $month, float $value, string $runName): void
    {
        $run = KpiImportRun::create(['file_name' => $runName, 'origin' => KpiTarget::ORIGIN_MANUAL, 'status' => 'ok', 'rows_read' => 1]);
        KpiTarget::create(['org_node_id' => $node->id, 'kpi_definition_id' => $this->nuevos, 'year' => 2026, 'month' => $month, 'target' => $value, 'origin' => KpiTarget::ORIGIN_MANUAL, 'import_run_id' => $run->id]);
    }

    public function test_average_of_base_months_plus_increase_for_every_month_the_person_had_the_ratio(): void
    {
        $this->artisan('cascadeo:metas-nuevos', ['anio' => 2026])->assertSuccessful();

        // A: (6 × 1,000 + 2,000) ÷ 7 × 1.10 = 1,257 → 1,300, de enero a diciembre (nov y dic aún sin cubo)
        $this->assertSame(array_fill(1, 12, 1300.0), $this->targets($this->supA));

        // B: (500 + 700) ÷ 2 × 1.10 = 660 → 700, solo de julio en adelante
        $this->assertSame(array_fill(7, 6, 700.0), $this->targets($this->supB));

        // Zona: 2,000 × 1.10; región: suma de sus zonas medidas
        $this->assertSame(array_fill(1, 12, 2200.0), $this->targets($this->zona));
        $this->assertSame(array_fill(1, 12, 2200.0), $this->targets($this->region));

        // Quedan como manuales (ninguna carga las pisa) y la boleta dice de dónde salieron
        $target = KpiTarget::where(['org_node_id' => $this->zona->id, 'kpi_definition_id' => $this->nuevos, 'month' => 1])->first();
        $this->assertSame(KpiTarget::ORIGIN_MANUAL, $target->origin);
        $this->assertStringContainsString('promedio feb–ago + 10 %, solo crédito', $target->originLabel());
    }

    public function test_region_and_direction_targets_grow_by_monthly_cohort(): void
    {
        // Detalle de clientes nuevos de la zona: X entra en febrero (1,000 L) y sigue; Y entra en
        // abril (3,000 L) y se va; Z entra en junio (500 L). Camadas feb–ago: 1,000, 0, 3,000, 0, 500, 0, 0
        $detail = [
            2 => [['cliente' => 'X', 'litros' => 1000]],
            3 => [['cliente' => 'X', 'litros' => 1200]],
            4 => [['cliente' => 'X', 'litros' => 900], ['cliente' => 'Y', 'litros' => 3000]],
            5 => [['cliente' => 'X', 'litros' => 1000]],
            6 => [['cliente' => 'X', 'litros' => 1000], ['cliente' => 'Z', 'litros' => 500]],
            7 => [['cliente' => 'X', 'litros' => 1000], ['cliente' => 'Z', 'litros' => 400]],
            8 => [['cliente' => 'X', 'litros' => 1000], ['cliente' => 'Z', 'litros' => 600]],
        ];
        foreach ($detail as $m => $rows) {
            \App\Cascadeo\Models\KpiLeverValue::create([
                'org_node_id' => $this->zona->id, 'lever_key' => \App\Cascadeo\Services\Levers::CLIENTES_NUEVOS, 'year' => 2026, 'month' => $m,
                'summary' => ['clientes' => count($rows), 'litros' => array_sum(array_column($rows, 'litros'))], 'detail' => $rows, 'origin' => 'cubo',
            ]);
        }

        $this->artisan('cascadeo:metas-nuevos', ['anio' => 2026])->expectsOutputToContain('por camada')->assertSuccessful();

        // Ritmo = (1,000 + 0 + 3,000 + 0 + 500 + 0 + 0) ÷ 7 × 1.10 = 707 L por mes; meta = ritmo × mes
        $targets = $this->targets($this->region);
        $this->assertSame(700.0, $targets[1]);
        $this->assertSame(2800.0, $targets[4]);
        $this->assertSame(8500.0, $targets[12]);

        // La zona también va por camada (9 dic 2026), con el mismo detalle
        $this->assertSame([1 => 700.0, 4 => 2800.0, 12 => 8500.0], array_intersect_key($this->targets($this->zona), [1 => 0, 4 => 0, 12 => 0]));
    }

    public function test_supervisors_by_cohort_without_inherited_clients_and_late_arrivals_take_the_zone_rate(): void
    {
        $lever = fn (OrgNode $node, int $m, array $rows) => \App\Cascadeo\Models\KpiLeverValue::create([
            'org_node_id' => $node->id, 'lever_key' => \App\Cascadeo\Services\Levers::CLIENTES_NUEVOS, 'year' => 2026, 'month' => $m,
            'summary' => ['clientes' => count($rows), 'litros' => array_sum(array_column($rows, 'litros'))], 'detail' => $rows, 'origin' => 'cubo',
        ]);
        // Zona: X entra en febrero (1,000 L) y Y en abril (3,000 L): ritmo (1,000 + 0 + 3,000) ÷ 3 × 1.10 = 1,466.67
        $lever($this->zona, 2, [['cliente' => 'X', 'litros' => 1000]]);
        $lever($this->zona, 3, [['cliente' => 'X', 'litros' => 1000]]);
        $lever($this->zona, 4, [['cliente' => 'X', 'litros' => 1000], ['cliente' => 'Y', 'litros' => 3000]]);

        // A recibe a X en junio (heredado: entró a la zona en febrero, no es camada de A) y gana a W en julio
        $lever($this->supA, 6, [['cliente' => 'X', 'litros' => 500]]);
        $lever($this->supA, 7, [['cliente' => 'X', 'litros' => 500], ['cliente' => 'W', 'litros' => 800]]);
        $lever($this->supA, 8, [['cliente' => 'X', 'litros' => 500], ['cliente' => 'W', 'litros' => 900]]);
        // B solo tiene detalle en septiembre: no tiene meses base y toma el ritmo de su zona
        $lever($this->supB, 9, [['cliente' => 'V', 'litros' => 50]]);

        $this->artisan('cascadeo:metas-nuevos', ['anio' => 2026])->expectsOutputToContain('ritmo de su zona')->assertSuccessful();

        // A: camadas jun 0, jul 800, ago 0 → 266.67 × 1.10 = 293.33 L por mes × número de mes
        $this->assertSame([1 => 300.0, 6 => 1800.0, 12 => 3500.0], array_intersect_key($this->targets($this->supA), [1 => 0, 6 => 0, 12 => 0]));
        // B: 1,466.67 × mes, de julio (cuando tomó la ratio) en adelante
        $this->assertSame([7 => 10300.0, 8 => 11700.0, 9 => 13200.0, 10 => 14700.0, 11 => 16100.0, 12 => 17600.0], $this->targets($this->supB));
        $this->assertSame([1 => 1500.0, 12 => 17600.0], array_intersect_key($this->targets($this->zona), [1 => 0, 12 => 0]));
    }

    public function test_reruns_replace_their_own_targets_but_keep_captures_and_closed_months(): void
    {
        $this->manualTarget($this->supA, 3, 999, 'Captura en pantalla');                                // capturada: se conserva
        $this->manualTarget($this->zona, 1, 149800, 'Metas nuevos clientes 2026 (promedio feb–ago + 10 %)'); // del script anterior: se reemplaza
        $this->manualTarget($this->zona, 2, 5000, 'Captura en pantalla');                                // la región la suma tal cual
        KpiPeriodClosure::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 5, 'closed_at' => now()]);

        $this->artisan('cascadeo:metas-nuevos', ['anio' => 2026, '--meses' => '1-6', '--meta' => ['1002=300', '9999=1']])
            ->expectsOutputToContain('--meta=9999')
            ->assertSuccessful();

        $this->assertSame([1 => 1300.0, 2 => 1300.0, 3 => 999.0, 4 => 1300.0, 6 => 1300.0], $this->targets($this->supA));
        $this->assertSame([], $this->targets($this->supB)); // meta fija, pero de enero a junio no era el supervisor
        $this->assertSame([1 => 2200.0, 2 => 5000.0, 3 => 2200.0, 4 => 2200.0, 6 => 2200.0], $this->targets($this->zona));
        $this->assertSame([1 => 2200.0, 2 => 5000.0, 3 => 2200.0, 4 => 2200.0, 6 => 2200.0], $this->targets($this->region));

        // Meta fija de B en los meses en que sí tiene la ratio
        $this->artisan('cascadeo:metas-nuevos', ['anio' => 2026, '--meses' => '7-8', '--meta' => ['1002=300']])->assertSuccessful();
        $this->assertSame([7 => 300.0, 8 => 300.0], $this->targets($this->supB));
    }

    public function test_dry_run_saves_nothing_and_bad_options_fail(): void
    {
        $this->artisan('cascadeo:metas-nuevos', ['anio' => 2026, '--dry-run' => true])
            ->expectsOutputToContain('Dry-run')
            ->assertSuccessful();
        $this->assertSame(0, KpiTarget::count());

        $this->artisan('cascadeo:metas-nuevos', ['anio' => 2026, '--meses' => '13'])->assertFailed();
        $this->artisan('cascadeo:metas-nuevos', ['anio' => 2026, '--meta' => ['1001']])->assertFailed();
    }
}
