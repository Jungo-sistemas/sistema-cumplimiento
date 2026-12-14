<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiLeverValue;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\Levers;
use App\Models\Company;
use App\Models\Group;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

class CascadeoFinanzasTest extends TestCase
{
    use RefreshDatabase;

    private OrgNode $direccion;
    private OrgNode $region;
    private OrgNode $zona;
    private OrgNode $supA;
    private OrgNode $supB;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $group   = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        config(['cascadeo.company_ids' => [$company->id]]);
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $node = fn (?OrgNode $parent, string $kind, string $key, ?string $segment = null) => OrgNode::create([
            'company_id' => $company->id, 'parent_id' => $parent?->id, 'kind' => $kind, 'name' => "Nodo {$key}", 'external_key' => $key, 'segment' => $segment,
        ]);
        $this->direccion = $node(null, OrgNode::KIND_DIRECCION, '06');
        $this->region    = $node($this->direccion, OrgNode::KIND_REGION, '06-CENTRO');
        $this->zona      = $node($this->region, OrgNode::KIND_ZONA, '06-01');
        $this->supA      = $node($this->zona, OrgNode::KIND_SUPERVISOR, '1001', 'atq');
        $this->supB      = $node($this->zona, OrgNode::KIND_SUPERVISOR, '1002', 'ec');

        // Catálogos que deja cascadeo:cubo
        DB::table('cascadeo_zones')->insert([
            ['zone_key' => '06-01', 'empresa' => '06', 'name' => 'SAN NICOLAS', 'region' => 'CENTRO'],
            ['zone_key' => '06-04', 'empresa' => '06', 'name' => 'REYNOSA', 'region' => 'CENTRO'],
        ]);
        DB::table('cascadeo_meter_months')->insert([
            ['zone_key' => '06-01', 'year' => 2026, 'month' => 9, 'meter_key' => '187', 'supervisor_key' => '1001', 'liters' => 800],
            ['zone_key' => '06-01', 'year' => 2026, 'month' => 9, 'meter_key' => 'E.C. MADERO', 'supervisor_key' => '1002', 'liters' => 700],
            ['zone_key' => '06-01', 'year' => 2026, 'month' => 9, 'meter_key' => '198', 'supervisor_key' => null, 'liters' => 500],
        ]);

        $this->dir = sys_get_temp_dir() . '/cascadeo_finanzas_' . uniqid();
        File::ensureDirectoryExists($this->dir);
        // Estas pruebas cubren también el reparto anterior a supervisores (por litros); el del JSON va en CascadeoSupervisorProfitTest
        config(['cascadeo.finanzas_path' => $this->dir, 'cascadeo.plan_anual' => null, 'cascadeo.utilidad_supervisores.fuente' => 'finanzas']);

        $this->xlsx('ER POR ZONA SEPTIEMBRE.xlsx', [
            ['Filial_Edo', 'Totales', 'REYNOSA', 'SAN NICOLAS', 'SA DE CV'],
            ['Venta Total (Lts)', 3000, 1000, 2000, 0],
            ['Inventario', 450, 150, 300, 0],
            ['% Efic.', 0.18, 0.18, 0.18, 0],
            ['Gasto Operativo', 800, 300, 500, 0],
            ['Gasto Administrativo', 100, 0, 100, 0],
            ['Gastos Fijos Comunes', 300, 100, 200, 0],
            ['Utilidad de Operacion Zona', 1400, 400, 1000, 0],
            ['Utilidad Neta', 600, 300, 800, -500],
        ]);
        $this->xlsx('PPTOS INDICADORES HOJA SEPTIEMBRE.xlsx', [
            ['Filial_Edo', 'Venta Total (Lts) Ac', 'Venta Total (Lts) AA', 'Venta Total (Lts) Pl', 'Descuentos Act', 'Descuentos AA', 'Descuentos Plan',
                '% Efic Act', '% Efic  AA', '% Efic  Plan', 'Gasto Operativo Act', 'Gasto Operativo AA', 'Gasto Operativo Plan',
                'Cartera Act', 'Cartera AA', 'Cartera Plan', 'Utilidad Operación Z Act', 'Utilidad Operación Z AA', 'Utilidad Operación Z Plan'],
            ['REYNOSA', 1000, 1000, 1100, 0.1, 0.1, 0.1, 0.15, 0.15, 0.16, 300, 300, 350, 0, 0, 0, 400, 300, 500],
            ['SAN NICOLAS', 2000, 1900, 2200, 0.5, 0.4, 0.45, 0.17, 0.16, 0.15, 600, 550, 650, 0, 0, 0, 1000, 900, 800],
        ]);
        $this->xlsx('MARGEN CON GASTOS XLS SEPTIEMBRE.xlsx', [
            ['Filial_Edo', 'TipoTanque', '%Key_Medidor', 'Vta. Prom.', 'Vta. Lts.', 'Var. Inv.', 'Venta Total', 'Desc.', 'Desc. cts.', 'Vta. Neta', 'Costo', 'Margen Bruto', 'Gasto', 'Margen de Contribucion'],
            ['SAN NICOLAS', 'Autotanque', 187, 0, 800, 0, 0, 0, 0, 0, 0, 0, 50, 900],
            [null, 'Estaciones', 'E.C. MADERO', 0, 700, 0, 0, 0, 0, 0, 0, 0, 80, 600],
            [null, 'Autotanque', 198, 0, 500, 0, 0, 0, 0, 0, 0, 0, 20, 300],
        ]);
        // Gasto fijo común de los medidores = 250; el del ER = 200 → se ajusta × 0.8
        $this->xlsx('GASTOS SEPTIEMBRE.xlsx', [
            ['Filial_Edo', '%Key_Medidor', 'Vta. Lts.', 'Utilidad de Operacion 2', 'Gasto Fijo Comun'],
            ['Totales', null, 2000, 1000, 250],
            ['SAN NICOLAS', 187, 800, 500, 100],
            [null, 'E.C. MADERO', 700, 400, 100],
            [null, 198, 500, 100, 50],
            [null, '-', 0, 200, 0],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    /** .xlsx mínimo (una hoja, texto en línea): lo que lee XlsxReader. Con $sheet la hoja lleva ese nombre. */
    private function xlsx(string $name, array $rows, ?string $sheet = null): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $i => $row) {
            $xml .= '<row r="' . ($i + 1) . '">';
            foreach (array_values($row) as $j => $v) {
                $ref = chr(65 + $j % 26);
                $ref = $j >= 26 ? chr(64 + intdiv($j, 26)) . $ref : $ref;
                $ref .= $i + 1;
                if ($v === null) {
                    continue;
                }
                $xml .= is_numeric($v)
                    ? "<c r=\"{$ref}\"><v>{$v}</v></c>"
                    : "<c r=\"{$ref}\" t=\"inlineStr\"><is><t>" . htmlspecialchars($v) . '</t></is></c>';
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData></worksheet>';

        $zip = new ZipArchive();
        $zip->open("{$this->dir}/{$name}", ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        if ($sheet !== null) {
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
                . '<sheet name="Otra" sheetId="1" r:id="rId9"/><sheet name="' . htmlspecialchars($sheet) . '" sheetId="2" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        }
        $zip->close();
    }

    private function value(OrgNode $node, string $key, string $type = 'result'): ?float
    {
        $defId = KpiDefinition::where('key', $key)->value('id');
        $v = $type === 'result'
            ? KpiResult::where(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => 9])->value('value')
            : KpiTarget::where(['org_node_id' => $node->id, 'kpi_definition_id' => $defId, 'year' => 2026, 'month' => 9])->value('target');

        return $v === null ? null : round((float) $v, 4);
    }

    public function test_loads_financial_kpis_for_every_level(): void
    {
        $this->artisan('cascadeo:finanzas', ['periodo' => '2026-09'])->assertSuccessful();

        // Zona: utilidad de operación del ER contra el plan; gasto contra plan; margen = suma de medidores
        $this->assertSame(1000.0, $this->value($this->zona, 'utilidad_neta'));
        $this->assertSame(800.0, $this->value($this->zona, 'utilidad_neta', 'target'));
        $this->assertSame(600.0, $this->value($this->zona, 'gasto_operativo'));
        $this->assertSame(650.0, $this->value($this->zona, 'gasto_operativo', 'target'));
        $this->assertSame(1800.0, $this->value($this->zona, 'margen_contribucion'));
        $this->assertNull($this->value($this->zona, 'margen_contribucion', 'target')); // margen: meta a mano

        // Región: solo sus zonas medidas (Reynosa está en el ER pero no en el piloto); gasto por litro = gasto ÷ litros
        $this->assertSame(1000.0, $this->value($this->region, 'utilidad_neta'));
        $this->assertSame(800.0, $this->value($this->region, 'utilidad_neta', 'target'));
        $this->assertSame(0.3, $this->value($this->region, 'gasto_operativo_por_litro'));        // 600 / 2000
        $this->assertSame(0.2955, $this->value($this->region, 'gasto_operativo_por_litro', 'target')); // 650 / 2200

        // Dirección: también solo zonas medidas; eficiencia = inventario ÷ (venta − inventario) de esas zonas
        $this->assertSame(1000.0, $this->value($this->direccion, 'utilidad_neta'));
        $this->assertSame(800.0, $this->value($this->direccion, 'utilidad_neta', 'target'));
        $this->assertSame(1800.0, $this->value($this->direccion, 'margen_contribucion'));
        $this->assertNull($this->value($this->direccion, 'margen_contribucion', 'target'));
        $this->assertSame(17.65, $this->value($this->direccion, 'eficiencia_plan'));
        $this->assertSame(15.0, $this->value($this->direccion, 'eficiencia_plan', 'target'));

        // Supervisores: utilidad con el gasto fijo ajustado al ER (× 0.8); meta = plan de la zona × su % de litros
        $this->assertSame(420.0, $this->value($this->supA, 'utilidad_neta'));        // 500 − 100 × 0.8
        $this->assertSame(320.0, $this->value($this->supA, 'utilidad_neta', 'target')); // 800 × 800 / 2000
        $this->assertSame(900.0, $this->value($this->supA, 'margen_contribucion'));
        $this->assertSame(50.0, $this->value($this->supA, 'gasto_operativo'));
        $this->assertSame(65.0, $this->value($this->supA, 'gasto_operativo', 'target')); // 650 plan × 150/600 directo × 800/2000 L
        $this->assertSame(320.0, $this->value($this->supB, 'utilidad_neta'));        // EC: 400 − 100 × 0.8
        $this->assertSame(80.0, $this->value($this->supB, 'gasto_operativo'));        // el gasto EC ya es automático

        $lever = KpiLeverValue::where(['org_node_id' => $this->zona->id, 'lever_key' => Levers::DESCUENTOS])->firstOrFail();
        $this->assertEquals(['real' => 0.5, 'plan' => 0.45, 'anio_anterior' => 0.4], $lever->summary);
    }

    public function test_net_profit_is_measured_against_the_annual_plan(): void
    {
        // Plan anual: hoja "UTILIDAD NETA POR ZONA", zona en la columna B y enero a diciembre en C a N
        $row = fn (string $name, float $sep) => array_merge(['', $name], array_fill(0, 8, 0), [$sep, 0, 0, 0]);
        $this->xlsx('PLAN 2026 MDI GAS.xlsx', [
            ['', 'UTILIDAD NETA POR ZONA'],
            ['', 'ZONA', 'ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'],
            $row('SAN NICOLAS', 700),
            $row('REYNOSA', 200),
            $row('UTILIDAD NETA', 900),
        ], 'UTILIDAD NETA POR ZONA');
        config(['cascadeo.plan_anual' => "{$this->dir}/PLAN {anio} MDI GAS.xlsx"]);

        $this->artisan('cascadeo:finanzas', ['periodo' => '2026-09'])->assertSuccessful();

        // Zona, región y dirección: utilidad neta del ER contra el plan neto, solo de la zona medida
        $this->assertSame(800.0, $this->value($this->zona, 'utilidad_neta'));
        $this->assertSame(700.0, $this->value($this->zona, 'utilidad_neta', 'target'));
        $this->assertSame(800.0, $this->value($this->region, 'utilidad_neta'));
        $this->assertSame(700.0, $this->value($this->region, 'utilidad_neta', 'target'));
        $this->assertSame(800.0, $this->value($this->direccion, 'utilidad_neta'));
        $this->assertSame(700.0, $this->value($this->direccion, 'utilidad_neta', 'target'));

        // Supervisores: siguen con utilidad de operación (no hay neta por medidor)
        $this->assertSame(420.0, $this->value($this->supA, 'utilidad_neta'));
        $this->assertSame(320.0, $this->value($this->supA, 'utilidad_neta', 'target'));
    }

    public function test_targets_captured_on_screen_are_kept(): void
    {
        KpiTarget::create([
            'org_node_id' => $this->zona->id, 'kpi_definition_id' => KpiDefinition::where('key', 'utilidad_neta')->value('id'),
            'year' => 2026, 'month' => 9, 'target' => 1234, 'origin' => KpiTarget::ORIGIN_MANUAL,
        ]);

        // Meta del margen de dirección que dejó una carga anterior (del FINANZAS de toda MDI): se borra
        KpiTarget::create([
            'org_node_id' => $this->direccion->id, 'kpi_definition_id' => KpiDefinition::where('key', 'margen_contribucion')->value('id'),
            'year' => 2026, 'month' => 9, 'target' => 6000, 'origin' => KpiTarget::ORIGIN_CUBO,
        ]);

        $this->artisan('cascadeo:finanzas', ['periodo' => '2026-09'])->assertSuccessful();

        $this->assertSame(1234.0, $this->value($this->zona, 'utilidad_neta', 'target'));
        $this->assertNull($this->value($this->direccion, 'margen_contribucion', 'target'));
    }

    public function test_supervisor_without_meters_that_month_gets_no_financial_data(): void
    {
        // Persona que ese mes no era supervisora de ningún ATQ o estación (p. ej. la ratio era de otro)
        $supC = OrgNode::create([
            'company_id' => $this->zona->company_id, 'parent_id' => $this->zona->id, 'kind' => OrgNode::KIND_SUPERVISOR,
            'name' => 'Nodo 1003', 'external_key' => '1003', 'segment' => 'atq',
        ]);
        // Resto de una carga anterior: se borra
        KpiResult::create(['org_node_id' => $supC->id, 'kpi_definition_id' => KpiDefinition::where('key', 'utilidad_neta')->value('id'),
            'year' => 2026, 'month' => 9, 'week' => 0, 'value' => 0, 'origin' => 'cubo']);

        $this->artisan('cascadeo:finanzas', ['periodo' => '2026-09'])->assertSuccessful();

        $this->assertNull($this->value($supC, 'utilidad_neta'));
        $this->assertNull($this->value($supC, 'utilidad_neta', 'target'));
        $this->assertNull($this->value($supC, 'gasto_operativo'));
        $this->assertSame(420.0, $this->value($this->supA, 'utilidad_neta'));
    }

    public function test_missing_reports_stop_the_load(): void
    {
        $this->artisan('cascadeo:finanzas', ['periodo' => '2026-08'])
            ->expectsOutputToContain('ER POR ZONA AGOSTO.xlsx')
            ->assertFailed();
    }
}
