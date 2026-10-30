<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiDriverMonth;
use App\Cascadeo\Models\KpiLeverValue;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\KpiDashboardDetailLoader;
use App\Cascadeo\Services\Levers;
use App\Cascadeo\Services\Scorecard;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CascadeoLeversTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = '%Key_Filial,%Key_FechaID,%Key_Empresa,Venta Litros,TipoPuntoVta_Sistema,Region,Num_Emp_FTP,Nom_Vend_FTP,Num_Sup_FTP,%Key_Cliente,Cliente,Tipo Condicion de Pago,Monto_Plan';

    private Company $company;
    private OrgNode $zona;
    private OrgNode $supAtq;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        config(['cascadeo.company_ids' => [$this->company->id]]);
        Role::firstOrCreate(['slug' => 'kpi'], ['name' => 'kpi']);

        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->zona   = OrgNode::create(['company_id' => $this->company->id, 'kind' => OrgNode::KIND_ZONA, 'name' => 'Zona 01', 'external_key' => '06-01']);
        $this->supAtq = OrgNode::create([
            'company_id' => $this->company->id, 'parent_id' => $this->zona->id, 'kind' => OrgNode::KIND_SUPERVISOR,
            'name' => 'Ratio ATQ', 'external_key' => '1001', 'segment' => 'atq',
        ]);

        $this->dir = sys_get_temp_dir() . '/cascadeo_levers_' . uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['cascadeo.cubos_path' => $this->dir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    /** @param array<int, array{0: string, 1: int, 2: float, 3?: string}> $sales [chofer, día, litros, condición de pago] (todos del supervisor 1001) */
    private function cube(string $name, string $ym, array $sales): void
    {
        $rows = array_map(
            fn ($s) => sprintf('01,%s%02d,06,%s,AtqGas,Centro,%s,Chofer %s,1001,,,%s', $ym, $s[1], $s[2], $s[0], $s[0], $s[3] ?? 'Contado'),
            $sales
        );

        file_put_contents("{$this->dir}/{$name}", self::HEADER . "\n" . implode("\n", $rows) . "\n");
    }

    private function julyInCache(string $driver, int $days, float $liters): void
    {
        KpiDriverMonth::create([
            'zone_key' => '06-01', 'year' => 2026, 'month' => 7, 'driver_key' => $driver,
            'driver_name' => "Chofer {$driver}", 'supervisor_key' => '1001', 'days_with_sales' => $days, 'liters' => $liters,
        ]);
    }

    public function test_zero_sales_per_driver_skips_sundays_and_inactive_drivers(): void
    {
        // Agosto 2026: el 1 es sábado y el 2 domingo. Datos hasta el día 8 → días hábiles 1, 3-8 (7).
        $this->cube('VentasSup_202608_Jungo.txt', '202608', [
            ['7001', 1, 100], ['7001', 3, 100], ['7001', 4, 100], ['7001', 5, 100], ['7001', 6, 100], // 5 días: falta 7 y 8
            ['7002', 8, 900],                                                                    // 1 día, pero 20 en julio
            ['7004', 3, 50],                                                                     // ocasional: 1 día ahora y 1 en julio
        ]);
        $this->julyInCache('7002', 20, 20000); // 1,000 L/día
        $this->julyInCache('7003', 10, 5000);  // vendió en julio, nada en agosto → sin actividad
        $this->julyInCache('7004', 1, 50);

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();

        $lever = KpiLeverValue::where('org_node_id', $this->supAtq->id)->where('lever_key', Levers::VENTA_CERO_CHOFERES)->firstOrFail();

        $this->assertSame(8, $lever->as_of_day);
        $this->assertSame(2, $lever->summary['choferes']);
        $this->assertEquals(8, $lever->summary['dias']);        // 7002: 6 días · 7001: 2 días
        $this->assertEquals(6200, $lever->summary['litros']);   // 6 × 1,000 + 2 × 100 (tasa del mes, sin julio)
        $this->assertSame(['7003'], array_column($lever->summary['sin_actividad'], 'chofer'));
        $this->assertSame('7002', $lever->detail[0]['chofer']); // ordenado por días sin venta

        // Agosto queda guardado como "mes anterior" de septiembre
        $this->assertSame(5, KpiDriverMonth::where('year', 2026)->where('month', 8)->where('driver_key', '7001')->value('days_with_sales'));
    }

    public function test_daily_sales_per_driver_and_credit_mix(): void
    {
        $this->cube('VentasSup_202608_Jungo.txt', '202608', [
            ['7001', 1, 1000], ['7001', 3, 2000],             // 2 días, 3,000 L → 1,500 L/día
            ['7002', 1, 500, 'CrÃ©dito'],                     // 1 día, 500 L → 500 L/día (acento corrupto como en el export)
        ]);

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();

        $daily = KpiLeverValue::where('org_node_id', $this->supAtq->id)->where('lever_key', Levers::VENTA_DIARIA)->firstOrFail();
        $this->assertSame(2, $daily->summary['choferes']);
        $this->assertEquals(1167, $daily->summary['diaria']);          // 3,500 L ÷ 3 días-chofer
        $this->assertSame('7002', $daily->detail[0]['chofer']);        // primero el de menor venta diaria
        $this->assertEquals(1500, $daily->detail[1]['diaria']);

        foreach ([$this->supAtq, $this->zona] as $node) {
            $mix = KpiLeverValue::where('org_node_id', $node->id)->where('lever_key', Levers::MIX_CREDITO)->firstOrFail();
            $this->assertEquals(500, $mix->summary['credito']);
            $this->assertEquals(3000, $mix->summary['contado']);
            $this->assertEquals(14.3, $mix->summary['pct_credito']);
        }
    }

    public function test_previous_month_is_read_from_its_cube_once_when_not_cached(): void
    {
        $this->cube('VentasSup_202608_Jungo.txt', '202608', [['7001', 1, 100]]);
        $this->cube('VentasSup_202607_Jungo.txt', '202607', array_map(fn ($d) => ['7001', $d, 500], [1, 2, 3, 4, 6, 7]));

        $this->artisan('cascadeo:cubo', ['periodo' => '2026-08'])->assertSuccessful();

        $this->assertSame(6, KpiDriverMonth::where('month', 7)->where('driver_key', '7001')->value('days_with_sales'));

        $lever = KpiLeverValue::where('org_node_id', $this->supAtq->id)->where('lever_key', Levers::VENTA_CERO_CHOFERES)->firstOrFail();
        $this->assertSame(0, $lever->summary['choferes']); // solo hay datos del día 1 y ese día vendió
    }

    public function test_overdue_receivables_of_the_direction_come_from_the_dashboard(): void
    {
        config(['cascadeo.kpi_db' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $kpi    = app(KpiDashboardDetailLoader::class)->connection();
        $schema = Schema::connection(KpiDashboardDetailLoader::CONNECTION);
        $schema->create('zones', fn (Blueprint $t) => [$t->id(), $t->integer('zona_id')]);
        $schema->create('kpi_detail_items', fn (Blueprint $t) => [$t->id(), $t->integer('indicador_id'), $t->integer('zone_id'), $t->integer('year'), $t->integer('month'), $t->json('items')]);
        $schema->create('kpi_row_types', fn (Blueprint $t) => [$t->id(), $t->integer('indicador_id'), $t->string('slug')]);
        $schema->create('kpi_weekly_values', fn (Blueprint $t) => [$t->id(), $t->integer('kpi_row_type_id'), $t->integer('zone_id'), $t->integer('year'), $t->integer('month'), $t->integer('week'), $t->decimal('value', 14, 2)]);
        $schema->create('kpi_monthly_plans', fn (Blueprint $t) => [$t->id(), $t->integer('indicador_id'), $t->integer('zone_id'), $t->integer('year'), $t->integer('month'), $t->decimal('plan_mensual', 14, 2)]);

        $kpi->table('zones')->insert([['id' => 1, 'zona_id' => 1], ['id' => 2, 'zona_id' => 4], ['id' => 3, 'zona_id' => 5]]);
        $kpi->table('kpi_row_types')->insert([
            ['id' => 61, 'indicador_id' => 21, 'slug' => 'valor_indicador'],
            ['id' => 62, 'indicador_id' => 21, 'slug' => 'plan_acumulado'],
            ['id' => 63, 'indicador_id' => 21, 'slug' => 'resultado_mes_anterior'],
        ]);
        $kpi->table('kpi_weekly_values')->insert([
            ['kpi_row_type_id' => 61, 'zone_id' => 1, 'year' => 2026, 'month' => 9, 'week' => 4, 'value' => 2500000],
            ['kpi_row_type_id' => 61, 'zone_id' => 1, 'year' => 2026, 'month' => 9, 'week' => 5, 'value' => 1686788], // último corte de la zona
            ['kpi_row_type_id' => 63, 'zone_id' => 1, 'year' => 2026, 'month' => 9, 'week' => 5, 'value' => 4158447], // cierre de agosto
            ['kpi_row_type_id' => 61, 'zone_id' => 2, 'year' => 2026, 'month' => 9, 'week' => 5, 'value' => 313212],
            ['kpi_row_type_id' => 63, 'zone_id' => 2, 'year' => 2026, 'month' => 9, 'week' => 5, 'value' => 300000],
            ['kpi_row_type_id' => 62, 'zone_id' => 1, 'year' => 2026, 'month' => 9, 'week' => 5, 'value' => 999999],  // otro renglón: no cuenta
        ]);
        $kpi->table('kpi_monthly_plans')->insert([
            ['indicador_id' => 21, 'zone_id' => 1, 'year' => 2026, 'month' => 9, 'plan_mensual' => 57420],
            ['indicador_id' => 21, 'zone_id' => 2, 'year' => 2026, 'month' => 9, 'plan_mensual' => 31887],
            ['indicador_id' => 21, 'zone_id' => 3, 'year' => 2026, 'month' => 9, 'plan_mensual' => 10000], // zona sin saldo: no cuenta
        ]);

        $direccion = OrgNode::create(['company_id' => $this->company->id, 'kind' => OrgNode::KIND_DIRECCION, 'name' => 'Dirección', 'external_key' => '06']);

        $this->artisan('cascadeo:kpi-detalle', ['periodo' => '2026-09'])->assertSuccessful();

        // Incremento contra el cierre del mes anterior, solo de la zona medida (01): 1,686,788 − 4,158,447.
        // La zona 04 tiene saldo pero no está en el piloto.
        $defId = KpiDefinition::where('key', 'cartera_vencida_60')->value('id');
        $this->assertEquals(-2471659, KpiResult::where(['org_node_id' => $direccion->id, 'kpi_definition_id' => $defId])->value('value'));
        // Meta: aumento máximo permitido del plan del dashboard, de la misma zona
        $this->assertEquals(57420, KpiTarget::where(['org_node_id' => $direccion->id, 'kpi_definition_id' => $defId])->value('target'));
    }

    public function test_ceiling_targets_comply_until_they_are_exceeded(): void
    {
        $this->assertSame(100.0, Scorecard::ceilingCompliance(89307, -2458447)); // bajó la cartera
        $this->assertSame(100.0, Scorecard::ceilingCompliance(89307, 50000));    // subió, dentro del techo
        $this->assertSame(50.0, Scorecard::ceilingCompliance(100, 200));         // rebasó el techo al doble
        $this->assertSame(0.0, Scorecard::ceilingCompliance(0, 10));
    }

    public function test_dashboard_detail_lists_are_copied_to_the_zone(): void
    {
        config(['cascadeo.kpi_db' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $kpi = app(KpiDashboardDetailLoader::class)->connection();

        Schema::connection(KpiDashboardDetailLoader::CONNECTION)->create('zones', function (Blueprint $t) {
            $t->id();
            $t->integer('zona_id');
        });
        Schema::connection(KpiDashboardDetailLoader::CONNECTION)->create('kpi_detail_items', function (Blueprint $t) {
            $t->id();
            $t->integer('indicador_id');
            $t->integer('zone_id');
            $t->integer('year');
            $t->integer('month');
            $t->json('items');
        });

        $kpi->table('zones')->insert([['id' => 10, 'zona_id' => 1], ['id' => 11, 'zona_id' => 4]]);
        $kpi->table('kpi_detail_items')->insert([
            ['indicador_id' => 15, 'zone_id' => 10, 'year' => 2026, 'month' => 8, 'items' => json_encode([
                ['id' => '030CZ-01', 'nombre' => 'ATQ 209', 'num_eco' => '209', 'dias_sin_venta' => 6, 'litros_perdidos_estimados' => 11460],
                ['id' => '030UD-01', 'nombre' => 'ATQ 203', 'num_eco' => '203', 'dias_sin_venta' => 4, 'litros_perdidos_estimados' => 9000],
            ])],
            ['indicador_id' => 15, 'zone_id' => 11, 'year' => 2026, 'month' => 8, 'items' => json_encode([['id' => 'X', 'dias_sin_venta' => 99]])],
            ['indicador_id' => 11, 'zone_id' => 10, 'year' => 2026, 'month' => 8, 'items' => json_encode([
                ['id' => '0303M-01', 'nombre' => 'ATQ 291', 'num_eco' => '291', 'dias_bajo_objetivo' => 11, 'perdida_estimada' => 1912, 'detalle_dias' => [['fecha' => '2026-08-01']]],
            ])],
        ]);

        $this->artisan('cascadeo:kpi-detalle', ['periodo' => '2026-08'])->assertSuccessful();

        $ventaCero = KpiLeverValue::where('org_node_id', $this->zona->id)->where('lever_key', 'kpi_venta_cero')->firstOrFail();
        $this->assertSame(['atqs' => 2, 'dias_sin_venta' => 10, 'litros_perdidos_estimados' => 20460], array_map(
            fn ($v) => is_float($v) ? (int) $v : $v, $ventaCero->summary
        ));

        $servicios = KpiLeverValue::where('lever_key', 'kpi_atq_bajo_servicios')->firstOrFail();
        $this->assertArrayNotHasKey('detalle_dias', $servicios->detail[0]); // el detalle por día no se copia

        $this->assertSame(2, KpiLeverValue::count()); // la zona 04 no está en el Cascadeo
    }

    public function test_levers_accumulate_in_the_annual_view(): void
    {
        $lever = fn (string $key, int $month, array $summary, array $detail = []) => KpiLeverValue::create([
            'org_node_id' => $this->supAtq->id, 'lever_key' => $key, 'year' => 2026, 'month' => $month,
            'as_of_day' => 28, 'summary' => $summary, 'detail' => $detail, 'origin' => 'cubo',
        ]);

        $lever(Levers::VENTA_DIARIA, 1, ['choferes' => 1, 'diaria' => 1000], [['chofer' => '9001', 'nombre' => 'UNO', 'dias' => 2, 'litros' => 2000, 'diaria' => 1000]]);
        $lever(Levers::VENTA_DIARIA, 2, ['choferes' => 2, 'diaria' => 1500], [
            ['chofer' => '9001', 'nombre' => 'UNO', 'dias' => 2, 'litros' => 4000, 'diaria' => 2000],
            ['chofer' => '9002', 'nombre' => 'DOS', 'dias' => 1, 'litros' => 500, 'diaria' => 500],
        ]);
        $lever(Levers::MIX_CREDITO, 1, ['pct_credito' => 50, 'credito' => 100, 'contado' => 100]);
        $lever(Levers::MIX_CREDITO, 2, ['pct_credito' => 75, 'credito' => 300, 'contado' => 100]);

        $levers = Levers::forNode($this->supAtq, 2026, 2, true)->flatten(1)->keyBy('key');

        $daily = $levers[Levers::VENTA_DIARIA]['value'];
        $this->assertSame(2, $daily->summary['choferes']);
        $this->assertEquals(1300, $daily->summary['diaria']);           // 6,500 L ÷ 5 días
        $uno = collect($daily->detail)->firstWhere('chofer', '9001');
        $this->assertEquals(4, $uno['dias']);
        $this->assertEquals(1500, $uno['diaria']);                      // recalculado, no sumado
        $this->assertSame([1, 2], $daily->summary['meses']);

        $mix = $levers[Levers::MIX_CREDITO]['value'];
        $this->assertEquals(400, $mix->summary['credito']);
        $this->assertEquals(66.7, $mix->summary['pct_credito']);

        // Mensual: solo febrero
        $this->assertEquals(75, Levers::forNode($this->supAtq, 2026, 2)->flatten(1)->keyBy('key')[Levers::MIX_CREDITO]['value']->summary['pct_credito']);
    }

    public function test_hidden_levers_are_loaded_but_not_shown(): void
    {
        foreach (['kpi_venta_cero', 'kpi_atq_bajo_objetivo'] as $key) {
            KpiLeverValue::create([
                'org_node_id' => $this->zona->id, 'lever_key' => $key, 'year' => 2026, 'month' => 8,
                'summary' => ['atqs' => 1], 'detail' => [], 'origin' => 'cubo',
            ]);
        }

        config(['cascadeo.palancas_ocultas' => ['kpi_atq_bajo_objetivo']]);
        $this->assertSame(['kpi_venta_cero'], Levers::forNode($this->zona, 2026, 8)->flatten(1)->pluck('key')->all());

        // También por perfil: "clave:perfil"
        config(['cascadeo.palancas_ocultas' => ['kpi_venta_cero:' . OrgNode::PROFILE_ZONA]]);
        $this->assertSame(['kpi_atq_bajo_objetivo'], Levers::forNode($this->zona, 2026, 8)->flatten(1)->pluck('key')->all());
    }

    public function test_levers_show_under_their_kpi(): void
    {
        KpiLeverValue::create([
            'org_node_id' => $this->supAtq->id, 'lever_key' => Levers::VENTA_CERO_CHOFERES, 'year' => 2026, 'month' => 8, 'as_of_day' => 31,
            'summary' => ['choferes' => 1, 'dias' => 3, 'litros' => 4500, 'sin_actividad' => [['chofer' => '7003', 'nombre' => 'Chofer Baja']]],
            'detail'  => [['chofer' => '7002', 'nombre' => 'Chofer Uno', 'dias' => 3, 'tasa' => 1500, 'litros' => 4500]],
            'origin'  => 'cubo',
        ]);

        $user = User::factory()->create([
            'role_id' => Role::where('slug', 'kpi')->value('id'), 'company_id' => $this->company->id,
            'group_id' => $this->company->group_id, 'scope_level' => 'company',
        ]);
        $user->orgNodes()->attach($this->supAtq->id);

        $this->actingAs($user)
            ->get(route('cascadeo.index', ['periodo' => '2026-08']))
            ->assertOk()
            ->assertSee('Palancas medidas')
            ->assertSee('Venta cero por chofer')
            ->assertSee('4,500 L')
            ->assertSee('Chofer Uno')
            ->assertSee('Chofer Baja');
    }
}
