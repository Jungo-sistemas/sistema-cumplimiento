<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\CaptureWorkbookImporter;
use App\Models\Company;
use App\Models\Group;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class CascadeoCaptureWorkbookTest extends TestCase
{
    use RefreshDatabase;

    private const MONTHS = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];

    private OrgNode $direccion;
    private OrgNode $region;
    private OrgNode $zona;
    private OrgNode $supA;
    private OrgNode $supB;
    private string $file;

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

        // En marzo la zona vendió y supB no: supB no tenía la ratio ese mes
        $litros = KpiDefinition::where('key', 'litros_vendidos')->value('id');
        foreach ([$this->zona, $this->supA] as $n) {
            KpiResult::create(['org_node_id' => $n->id, 'kpi_definition_id' => $litros, 'year' => 2026, 'month' => 3, 'week' => 0, 'value' => 100, 'origin' => 'cubo']);
        }

        $this->file = tempnam(sys_get_temp_dir(), 'captura') . '.xlsx';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    /** Fila del Excel de captura: [nodo, kpi, fila, [columna de mes (1 = la primera) => valor], indicador] */
    private function row(OrgNode $node, string $kpi, string $fila, array $values, ?string $label = null): array
    {
        return [$node, $kpi, $fila, $values, $label];
    }

    /**
     * .xlsx con varias hojas, con el encabezado que genera generar_captura.py (Indicador, Dato, Ene … Dic,
     * nodo_id, kpi, fila). $months cambia los encabezados de los meses (texto o número de fecha de Excel).
     */
    private function workbook(array $sheets, array $months = self::MONTHS): void
    {
        $zip = new ZipArchive();
        $zip->open($this->file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $entries = '';
        $rels    = '';
        $i       = 0;

        foreach ($sheets as $name => $rows) {
            $i++;
            $grid = [array_merge(['Indicador', 'Dato'], $months, ['nodo_id', 'kpi', 'fila'])];
            foreach ($rows as [$node, $kpi, $fila, $values, $label]) {
                $cells = array_fill(0, count($months), null);
                foreach ($values as $m => $v) {
                    $cells[$m - 1] = $v;
                }
                $grid[] = array_merge([$label, $fila], $cells, [$node->id, $kpi, $fila]);
            }

            $xml = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
                . '<row r="1"><c r="A1" t="inlineStr"><is><t>Captura</t></is></c></row>';
            foreach ($grid as $r => $row) {
                $n    = $r + 3;   // el encabezado no va en la primera fila
                $xml .= "<row r=\"{$n}\">";
                foreach ($row as $c => $v) {
                    if ($v === null) {
                        continue;
                    }
                    $ref  = chr(65 + $c) . $n;
                    $xml .= is_int($v) || is_float($v)
                        ? "<c r=\"{$ref}\"><v>{$v}</v></c>"
                        : "<c r=\"{$ref}\" t=\"inlineStr\"><is><t>" . htmlspecialchars($v) . '</t></is></c>';
                }
                $xml .= '</row>';
            }
            $zip->addFromString("xl/worksheets/sheet{$i}.xml", $xml . '</sheetData></worksheet>');
            $entries .= '<sheet name="' . htmlspecialchars($name) . "\" sheetId=\"{$i}\" r:id=\"rId{$i}\"/>";
            $rels    .= "<Relationship Id=\"rId{$i}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$i}.xml\"/>";
        }

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . "xmlns:r=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships\"><sheets>{$entries}</sheets></workbook>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
        $zip->close();
    }

    private function fullWorkbook(array $extraSupervisorRows = []): void
    {
        $this->workbook([
            'Supervisores' => array_merge([
                $this->row($this->supA, 'accidentes', 'meta', [8 => 0, 9 => 0]),
                $this->row($this->supA, 'accidentes', 'real', [8 => 1, 9 => 1]),
                $this->row($this->supA, 'incidentes', 'real', [9 => 0]),
                $this->row($this->supA, 'nps', 'real', [8 => 10, 9 => 40]),
                $this->row($this->supA, 'nps', 'encuestas', [8 => 1, 9 => 10]),
                $this->row($this->supB, 'accidentes', 'real', [9 => 2]),
                $this->row($this->supB, 'incidentes', 'real', [9 => 1]),
                $this->row($this->supB, 'nps', 'real', [8 => 20, 9 => 70]),
                $this->row($this->supB, 'nps', 'encuestas', [8 => 1, 9 => 30]),
            ], $extraSupervisorRows),
            'Zona' => [
                $this->row($this->zona, 'accidentes', 'meta', [9 => 0]),
                $this->row($this->zona, 'accidentes', 'calculado', [9 => 999]),   // fórmula: se ignora
                $this->row($this->zona, 'accidentes', 'real', [8 => 5, 9 => 50]), // directo: solo si falta detalle
                $this->row($this->zona, 'incidentes', 'meta', [9 => 0]),
                $this->row($this->zona, 'nps', 'real', [8 => 55]),
            ],
            'Región' => [
                $this->row($this->region, 'accidentes_incidentes', 'meta', [9 => 0]),
                $this->row($this->region, 'nps', 'meta', [9 => 50]),
                $this->row($this->region, 'proyecto_mdi_470', 'real', [9 => 85]),
            ],
            'Dirección' => [
                $this->row($this->direccion, 'accidentes', 'meta', [9 => 0]),
                $this->row($this->direccion, 'incidentes', 'meta', [9 => 0]),
                $this->row($this->direccion, 'contingencias_fiscales', 'real', [9 => '95%']),
            ],
        ]);
    }

    private function savedResult(OrgNode $node, string $key, int $month): ?float
    {
        $v = KpiResult::where(['org_node_id' => $node->id, 'kpi_definition_id' => KpiDefinition::where('key', $key)->value('id'), 'year' => 2026, 'month' => $month])->value('value');

        return $v === null ? null : (float) $v;
    }

    public function test_sums_up_the_tree_and_weights_the_nps(): void
    {
        $this->fullWorkbook();
        $out = app(CaptureWorkbookImporter::class)->import($this->file, 2026);

        $this->assertNull($out['run']->errors);

        // Septiembre: todos los supervisores tienen dato → manda la suma, no el directo
        $this->assertSame(3.0, $this->savedResult($this->zona, 'accidentes', 9));
        $this->assertSame(1.0, $this->savedResult($this->zona, 'incidentes', 9));
        $this->assertSame(4.0, $this->savedResult($this->region, 'accidentes_incidentes', 9));
        $this->assertSame(3.0, $this->savedResult($this->direccion, 'accidentes', 9));
        $this->assertSame(1.0, $this->savedResult($this->direccion, 'incidentes', 9));

        // Agosto: falta supB → la zona usa su real directo; sin incidentes la región no se calcula
        $this->assertSame(5.0, $this->savedResult($this->zona, 'accidentes', 8));
        $this->assertSame(5.0, $this->savedResult($this->direccion, 'accidentes', 8));
        $this->assertNull($this->savedResult($this->region, 'accidentes_incidentes', 8));

        // NPS: ponderado por encuestas (40×10 + 70×30) / 40; con directo, manda el directo
        $this->assertSame(62.5, $this->savedResult($this->zona, 'nps', 9));
        $this->assertSame(62.5, $this->savedResult($this->region, 'nps', 9));
        $this->assertSame(55.0, $this->savedResult($this->zona, 'nps', 8));

        // Capturas directas y metas
        $this->assertSame(85.0, $this->savedResult($this->region, 'proyecto_mdi_470', 9));
        $this->assertSame(95.0, $this->savedResult($this->direccion, 'contingencias_fiscales', 9));
        $this->assertSame(0.0, (float) KpiTarget::where(['org_node_id' => $this->supA->id, 'year' => 2026, 'month' => 9])
            ->where('kpi_definition_id', KpiDefinition::where('key', 'accidentes')->value('id'))->value('target'));
        $this->assertSame(50.0, (float) KpiTarget::where(['org_node_id' => $this->region->id, 'year' => 2026, 'month' => 9])
            ->where('kpi_definition_id', KpiDefinition::where('key', 'nps')->value('id'))->value('target'));
    }

    public function test_skips_months_without_the_ratio_and_never_deletes_with_blanks(): void
    {
        $this->fullWorkbook([$this->row($this->supB, 'nps', 'real', [3 => 20])]);
        $this->artisan('cascadeo:captura', ['archivo' => $this->file, 'anio' => 2026])->assertFailed(); // fila repetida

        $this->fullWorkbook();
        app(CaptureWorkbookImporter::class)->import($this->file, 2026);

        // Un segundo archivo sin septiembre no borra nada; marzo de supB se omite con aviso
        $this->workbook(['Supervisores' => [
            $this->row($this->supA, 'accidentes', 'real', [3 => 4]),
            $this->row($this->supB, 'accidentes', 'real', [3 => 9]),
        ]]);
        $out = app(CaptureWorkbookImporter::class)->import($this->file, 2026);

        $this->assertSame(3.0, $this->savedResult($this->zona, 'accidentes', 9));
        $this->assertSame(4.0, $this->savedResult($this->zona, 'accidentes', 3)); // supB no estaba: la zona es solo supA
        $this->assertNull($this->savedResult($this->supB, 'accidentes', 3));
        $this->assertStringContainsString('no era el supervisor en Mar', implode("\n", $out['warnings']));
    }

    public function test_dry_run_and_errors_save_nothing(): void
    {
        $this->fullWorkbook();
        $this->artisan('cascadeo:captura', ['archivo' => $this->file, 'anio' => 2026, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, KpiResult::where('origin', 'manual')->count());

        $this->workbook(['Supervisores' => [
            $this->row($this->supA, 'accidentes', 'real', [9 => 1]),
            $this->row($this->supB, 'accidentes', 'real', [9 => 'dos']),
        ]]);
        $this->artisan('cascadeo:captura', ['archivo' => $this->file, 'anio' => 2026])
            ->expectsOutputToContain('no es un número')
            ->assertFailed();
        $this->assertSame(0, KpiResult::where('origin', 'manual')->count());
    }

    private function savedTarget(OrgNode $node, string $key, int $year, int $month): ?float
    {
        $v = KpiTarget::where(['org_node_id' => $node->id, 'kpi_definition_id' => KpiDefinition::where('key', $key)->value('id'), 'year' => $year, 'month' => $month])->value('target');

        return $v === null ? null : (float) $v;
    }

    public function test_date_headers_load_each_month_in_its_year(): void
    {
        // Fecha de Excel (1 oct 2026 = 46296), texto con año y texto de dos dígitos
        $this->workbook(['Dirección' => [
            $this->row($this->direccion, 'atq_nuevos', 'meta', [1 => 22, 2 => 41, 3 => 60, 4 => 60], 'ATQs nuevos operando'),
            $this->row($this->direccion, 'ec_nuevas', 'meta', [4 => 1], 'EC nuevas operando'),
        ]], [46296, 'nov 2026', 'Dic-26', 'Ene 27']);

        $out = app(CaptureWorkbookImporter::class)->import($this->file, 2026);

        $this->assertNull($out['run']->errors);
        $this->assertSame(22.0, $this->savedTarget($this->direccion, 'atq_nuevos', 2026, 10));
        $this->assertSame(41.0, $this->savedTarget($this->direccion, 'atq_nuevos', 2026, 11));
        $this->assertSame(60.0, $this->savedTarget($this->direccion, 'atq_nuevos', 2026, 12));
        $this->assertSame(60.0, $this->savedTarget($this->direccion, 'atq_nuevos', 2027, 1));
        $this->assertSame(1.0, $this->savedTarget($this->direccion, 'ec_nuevas', 2027, 1));
        $this->assertNull($this->savedTarget($this->direccion, 'atq_nuevos', 2026, 1));
    }

    public function test_rejects_rows_whose_label_belongs_to_another_kpi_and_sheets_without_months(): void
    {
        // Renglones movidos en la parte visible: dice "EC nuevas" pero la columna oculta es atq_nuevos
        $this->workbook(['Dirección' => [
            $this->row($this->direccion, 'atq_nuevos', 'meta', [10 => 22], 'EC nuevas operando'),
            $this->row($this->direccion, 'accidentes', 'meta', [10 => 0], 'Número accidentes'), // con errores de dedo, sí cuadra
        ]]);
        $this->artisan('cascadeo:captura', ['archivo' => $this->file, 'anio' => 2026])
            ->expectsOutputToContain('se parece más a "EC nuevas operando"')
            ->assertFailed();
        $this->assertNull($this->savedTarget($this->direccion, 'atq_nuevos', 2026, 10));

        $this->workbook(['Dirección' => [$this->row($this->direccion, 'atq_nuevos', 'meta', [1 => 22])]], ['Mes 1']);
        $this->artisan('cascadeo:captura', ['archivo' => $this->file, 'anio' => 2026])
            ->expectsOutputToContain('el encabezado no trae los meses')
            ->assertFailed();
    }
}
