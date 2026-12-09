<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\CaptureWorkbookTemplate;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * Excel de captura por zona o región (13 nov 2026): se descarga desde la pantalla y, al subir una
 * sola zona, región y dirección se recalculan con lo ya guardado de las demás zonas.
 */
class CascadeoCaptureByZoneTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private OrgNode $dir;
    private OrgNode $region;
    private OrgNode $zoneA;
    private OrgNode $zoneB;
    private OrgNode $supA;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        Role::firstOrCreate(['slug' => 'kpi'], ['name' => 'kpi']);
        Role::firstOrCreate(['slug' => 'admin'], ['name' => 'admin']);
        config(['cascadeo.company_ids' => [$this->company->id]]);
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $node = fn (?OrgNode $parent, string $kind, string $name, string $key, ?string $segment = null) => OrgNode::create([
            'company_id' => $this->company->id, 'parent_id' => $parent?->id, 'kind' => $kind, 'name' => $name, 'external_key' => $key, 'segment' => $segment,
        ]);
        $this->dir    = $node(null, OrgNode::KIND_DIRECCION, 'Dirección', '06');
        $this->region = $node($this->dir, OrgNode::KIND_REGION, 'Región Centro', '06-CENTRO');
        $this->zoneA  = $node($this->region, OrgNode::KIND_ZONA, 'Zona 01 · Uno', '06-01');
        $this->zoneB  = $node($this->region, OrgNode::KIND_ZONA, 'Zona 02 · Dos', '06-02');
        $this->supA   = $node($this->zoneA, OrgNode::KIND_SUPERVISOR, 'Ratio A', 'A1', 'atq');
        $node($this->zoneB, OrgNode::KIND_SUPERVISOR, 'Ratio B', 'B1', 'atq');

        // Ya guardado de la zona B (de una carga anterior): 2 accidentes y 1 incidente en septiembre
        $this->saved($this->zoneB, 'accidentes', 2);
        $this->saved($this->zoneB, 'incidentes', 1);
    }

    private function saved(OrgNode $node, string $key, float $value): void
    {
        KpiResult::create(['org_node_id' => $node->id, 'kpi_definition_id' => KpiDefinition::where('key', $key)->value('id'), 'year' => 2026, 'month' => 9, 'week' => 0, 'value' => $value]);
    }

    private function stored(OrgNode $node, string $key): ?float
    {
        $v = KpiResult::where(['org_node_id' => $node->id, 'kpi_definition_id' => KpiDefinition::where('key', $key)->value('id'), 'year' => 2026, 'month' => 9, 'week' => 0])->value('value');

        return $v === null ? null : (float) $v;
    }

    /** Escribe un valor en la fila (nodo, kpi, fila) del mes, buscando por las columnas ocultas. */
    private function fill(Spreadsheet $book, OrgNode $node, string $key, string $row, int $month, float $value): void
    {
        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->toArray(null, false, false, false) as $i => $cells) {
                if (($cells[18] ?? null) == $node->id && ($cells[19] ?? null) === $key && ($cells[20] ?? null) === $row) {
                    $sheet->setCellValue([5 + $month, $i + 1], $value);
                    return;
                }
            }
        }
        $this->fail("No está la fila {$key}/{$row} de {$node->name}");
    }

    public function test_zone_workbook_has_its_supervisors_and_uploading_it_recalculates_region_and_direction(): void
    {
        $out = app(CaptureWorkbookTemplate::class)->build([$this->company->id], 2026, CaptureWorkbookTemplate::SCOPE_ZONE, $this->zoneA);
        $this->assertSame(['Instrucciones', 'Zona 01 · Uno'], $out['spreadsheet']->getSheetNames());
        $this->assertSame('Captura Cascadeo 2026 · Zona 01 Uno.xlsx', $out['filename']);

        $this->fill($out['spreadsheet'], $this->supA, 'accidentes', 'real', 9, 3);
        $this->fill($out['spreadsheet'], $this->supA, 'incidentes', 'real', 9, 0);
        $path = tempnam(sys_get_temp_dir(), 'captura') . '.xlsx';
        CaptureWorkbookTemplate::save($out['spreadsheet'], $path);

        $this->artisan('cascadeo:captura', ['archivo' => $path, 'anio' => 2026])->assertSuccessful();
        @unlink($path);

        $this->assertSame(3.0, $this->stored($this->zoneA, 'accidentes'));             // suma de su supervisor
        $this->assertSame(5.0, $this->stored($this->dir, 'accidentes'));               // 3 de A (archivo) + 2 de B (guardado)
        $this->assertSame(6.0, $this->stored($this->region, 'accidentes_incidentes')); // (3 + 0) + (2 + 1)
        $this->assertSame(2.0, $this->stored($this->zoneB, 'accidentes'));             // la zona B no se toca
    }

    public function test_admin_downloads_by_scope_and_uploads_from_the_capture_screen(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('slug', 'admin')->value('id'), 'company_id' => $this->company->id, 'group_id' => $this->company->group_id,
            'scope_level' => 'company', 'module_access' => 'cumplimiento',
        ]);

        $this->actingAs($admin)->get(route('cascadeo.capture.index', ['periodo' => '2026-09']))
            ->assertOk()->assertSee('Descargar Excel')->assertSee('Región Centro')->assertSee('Zona 02 · Dos');

        $response = $this->actingAs($admin)->get(route('cascadeo.capture.workbook', ['periodo' => '2026-09', 'alcance' => "region:{$this->region->id}"]));
        $response->assertOk();
        $this->assertStringContainsString('Regi%C3%B3n%20Centro.xlsx', $response->headers->get('content-disposition'));

        $path = tempnam(sys_get_temp_dir(), 'descarga') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        $this->assertSame(['Instrucciones', 'Región Centro', 'Zona 01 · Uno', 'Zona 02 · Dos'], $book->getSheetNames());

        $this->fill($book, $this->supA, 'accidentes', 'real', 9, 1);
        $this->fill($book, $this->supA, 'incidentes', 'real', 9, 0);
        CaptureWorkbookTemplate::save($book, $path);

        $this->actingAs($admin)->post(route('cascadeo.capture.workbook.import', ['periodo' => '2026-09']), [
            'excel' => new UploadedFile($path, 'Captura Cascadeo 2026 · Región Centro.xlsx', null, null, true),
        ])->assertRedirect()->assertSessionHas('success');
        @unlink($path);

        $this->assertSame(1.0, $this->stored($this->zoneA, 'accidentes'));
        $this->assertSame(3.0, $this->stored($this->dir, 'accidentes'));
    }
}
