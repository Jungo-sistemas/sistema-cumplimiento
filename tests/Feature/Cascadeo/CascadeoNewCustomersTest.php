<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiLeverValue;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\CustomerHistory;
use App\Cascadeo\Services\Levers;
use App\Models\Company;
use App\Models\Group;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class CascadeoNewCustomersTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = '%Key_Filial,%Key_FechaID,%Key_Empresa,Venta Litros,TipoPuntoVta_Sistema,Region,Num_Emp_FTP,Nom_Vend_FTP,Num_Sup_FTP,%Key_Cliente,Cliente,Tipo Condicion de Pago,Monto_Plan';

    private OrgNode $direccion;
    private OrgNode $zona;
    private OrgNode $supAtq;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $group   = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        config(['cascadeo.company_ids' => [$company->id]]);

        $this->seed(CascadeoKpiCatalogSeeder::class);

        $node = fn (?OrgNode $parent, string $kind, string $key, ?string $segment = null) => OrgNode::create([
            'company_id' => $company->id, 'parent_id' => $parent?->id, 'kind' => $kind,
            'name' => "Nodo {$key}", 'external_key' => $key, 'segment' => $segment,
        ]);

        $this->direccion = $node(null, OrgNode::KIND_DIRECCION, '06');
        $this->zona      = $node($this->direccion, OrgNode::KIND_ZONA, '06-01');
        $this->supAtq    = $node($this->zona, OrgNode::KIND_SUPERVISOR, '1001', 'atq');

        $this->dir = sys_get_temp_dir() . '/cascadeo_clientes_' . uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['cascadeo.cubos_path' => $this->dir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    /** @param array<int, array{0: string, 1: float, 2: string, 3: string, 4?: string}> $sales [fecha AAAAMMDD, litros, supervisor, cliente, condición de pago (Crédito)] */
    private function cube(string $name, array $sales): void
    {
        $rows = array_map(
            fn ($s) => sprintf('01,%s,06,%s,AtqGas,Centro,,,%s,%s,Cliente %s,%s,', $s[0], $s[1], $s[2], $s[3], $s[3], $s[4] ?? 'Crédito'),
            $sales
        );

        file_put_contents("{$this->dir}/{$name}", self::HEADER . "\n" . implode("\n", $rows) . "\n");
    }

    /** Valor de un corte; sin corte, el del último (el acumulado del mes). */
    private function nuevos(OrgNode $node, ?int $week = null): ?float
    {
        $value = KpiResult::where('org_node_id', $node->id)
            ->where('kpi_definition_id', KpiDefinition::where('key', 'litros_nuevos_clientes')->value('id'))
            ->where('year', 2026)->where('month', 8)
            ->when($week, fn ($q) => $q->where('week', $week))
            ->orderByDesc('week')
            ->value('value');

        return $value === null ? null : (float) $value;
    }

    public function test_lookback_is_the_six_previous_months(): void
    {
        $this->assertSame([[2025, 8], [2025, 9], [2025, 10], [2025, 11], [2025, 12], [2026, 1]], CustomerHistory::lookback(2026, 2));
    }

    public function test_customers_without_purchases_in_the_last_six_months_are_new(): void
    {
        // Historial feb-jul en un solo archivo: el cliente VIEJO compró en marzo. Enero no cuenta.
        $this->cube('VentasSup_202602_202607_Jungo.txt', [
            ['20260310', 500, '1001', 'VIEJO'],
        ]);
        $this->cube('VentasSup_202601_Jungo.txt', [['20260115', 500, '1001', 'NUEVO1']]);

        $this->cube('VentasSup_202608_Jungo.txt', [
            ['20260803', 100, '1001', 'VIEJO'],   // ya compraba
            ['20260803', 300, '1001', 'NUEVO1'],  // compró en enero: fuera de los 6 meses → nuevo
            ['20260820', 50, '', 'NUEVO2'],       // sin supervisor: cuenta para zona y dirección
        ]);

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])
            ->expectsOutputToContain('VentasSup_202602_202607_Jungo.txt')
            ->assertSuccessful();

        $this->assertSame(300.0, $this->nuevos($this->supAtq));
        $this->assertSame(0.0, $this->nuevos($this->supAtq, 1));   // corte 1 (1-2 ago): aún nada
        $this->assertSame(350.0, $this->nuevos($this->zona));
        $this->assertSame(350.0, $this->nuevos($this->direccion));

        $lever = KpiLeverValue::where('org_node_id', $this->zona->id)->where('lever_key', Levers::CLIENTES_NUEVOS)->firstOrFail();
        $this->assertSame(2, $lever->summary['clientes']);
        $this->assertSame('NUEVO1', $lever->detail[0]['cliente']); // ordenado por litros

        // Feb-jul quedaron guardados (incluso los meses sin clientes) y agosto también.
        foreach ([[2026, 2], [2026, 7], [2026, 8]] as [$y, $m]) {
            $this->assertTrue(DB::table('cascadeo_customer_months')->where('year', $y)->where('month', $m)->exists());
        }
    }

    public function test_a_new_customer_keeps_counting_for_the_rest_of_the_year(): void
    {
        // Enero ya guardado (sin clientes), para que el lookback de julio (ene-jun) esté completo
        app(CustomerHistory::class)->storeMonth('06', 2026, 1, []);

        // JULIO compra por primera vez en julio (nuevo en julio); VIEJO compra desde marzo
        $this->cube('VentasSup_202602_202607_Jungo.txt', [
            ['20260310', 500, '1001', 'VIEJO'],
            ['20260715', 700, '1001', 'JULIO'],
        ]);
        $this->cube('VentasSup_202608_Jungo.txt', [
            ['20260803', 100, '1001', 'VIEJO'],
            ['20260810', 250, '1001', 'JULIO'],   // ya no es "nuevo" por los 6 meses, pero entró este año
        ]);

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();
        $this->assertSame(250.0, $this->nuevos($this->supAtq));

        // Con la regla anterior (solo el mes de alta) no contaría
        config(['cascadeo.nuevos_todo_el_anio' => false]);
        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();
        $this->assertSame(0.0, $this->nuevos($this->supAtq));
    }

    public function test_only_credit_liters_of_new_customers_count(): void
    {
        app(CustomerHistory::class)->storeMonth('06', 2026, 1, []);

        $this->cube('VentasSup_202602_202607_Jungo.txt', [
            ['20260310', 500, '1001', 'VIEJO', 'Crédito'],
            ['20260715', 700, '1001', 'JULIO', 'Contado'],   // entró como nuevo en julio, pero de contado
        ]);
        $this->cube('VentasSup_202608_Jungo.txt', [
            ['20260803', 100, '1001', 'VIEJO', 'Crédito'],   // ya compraba: no cuenta
            ['20260805', 80, '1001', 'NUEVO', 'Contado'],    // nuevo, de contado: no cuenta
            ['20260806', 40, '1001', 'NUEVO', 'Crédito'],    // nuevo, a crédito: cuenta
            ['20260810', 250, '1001', 'JULIO', 'Crédito'],   // entró este año (de contado) y ahora compra a crédito: cuenta
        ]);

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();

        $this->assertSame(290.0, $this->nuevos($this->supAtq));
        $this->assertSame(290.0, $this->nuevos($this->zona));

        // El listado de clientes nuevos trae solo sus litros a crédito
        $lever = KpiLeverValue::where('org_node_id', $this->zona->id)->where('lever_key', Levers::CLIENTES_NUEVOS)->firstOrFail();
        $this->assertSame(['JULIO' => 250.0, 'NUEVO' => 40.0], collect($lever->detail)->mapWithKeys(fn ($r) => [$r['cliente'] => (float) $r['litros']])->all());

        // Comprar de contado sí cuenta como compra para el historial (VIEJO, NUEVO y JULIO quedan guardados)
        $this->assertSame(3, DB::table('cascadeo_customer_months')->where('year', 2026)->where('month', 8)->where('customer_key', '!=', '*')->count());
    }

    public function test_history_is_read_once_and_then_reused(): void
    {
        $this->cube('VentasSup_202602_202607_Jungo.txt', [['20260310', 500, '1001', 'VIEJO']]);
        $this->cube('VentasSup_202608_Jungo.txt', [['20260803', 100, '1001', 'NUEVO']]);

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();

        // Sin el archivo histórico, la segunda corrida usa lo guardado.
        File::delete("{$this->dir}/VentasSup_202602_202607_Jungo.txt");

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])
            ->doesntExpectOutputToContain('Historial de clientes completado')
            ->assertSuccessful();

        $this->assertSame(100.0, $this->nuevos($this->supAtq));
    }

    public function test_without_full_history_new_customers_are_not_calculated(): void
    {
        $this->cube('VentasSup_202607_Jungo.txt', [['20260710', 500, '1001', 'VIEJO']]); // solo julio
        $this->cube('VentasSup_202608_Jungo.txt', [['20260803', 100, '1001', 'VIEJO']]);

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])
            ->expectsOutputToContain('Nuevos clientes de la empresa 06 no calculados')
            ->assertSuccessful();

        $this->assertNull($this->nuevos($this->supAtq));
        $this->assertSame(0, KpiLeverValue::where('lever_key', Levers::CLIENTES_NUEVOS)->count());
    }
}
