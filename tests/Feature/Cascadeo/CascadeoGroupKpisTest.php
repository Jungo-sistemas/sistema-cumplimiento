<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\GroupKpi;
use App\Cascadeo\Models\GroupUnit;
use App\Cascadeo\Models\KpiImportRun;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Vista de grupo: carga de los KPIs y metas mensuales de cada unidad de negocio (cascadeo:kpis-grupo)
 * y la leyenda de qué incluye cada unidad.
 */
class CascadeoGroupKpisTest extends TestCase
{
    use RefreshDatabase;

    private const MONTHS = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];

    private Company $alcom;
    private Company $outside;
    private string $dir;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $vigia         = Group::create(['name' => 'Vigia', 'slug' => 'vigia', 'is_active' => true]);
        $intera        = Group::create(['name' => 'Intera', 'slug' => 'intera', 'is_active' => true]);
        $this->alcom   = Company::create(['name' => 'ALCOM', 'group_id' => $vigia->id]);
        $this->outside = Company::create(['name' => 'JUNGO', 'group_id' => $intera->id]);
        foreach (['superadmin', 'admin', 'operative', 'readonly', 'auditor', 'kpi'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }

        config([
            'cascadeo.company_ids'      => [],
            'cascadeo.grupo.directores' => ['director@example.com'],
        ]);

        $this->root = $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kpis_grupo_' . uniqid();
        File::makeDirectory($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    /**
     * Archivo con la forma de los reales: título y leyenda arriba, encabezado en la fila 4, objetivo
     * solo en la primera fila de sus KPIs, una fila de sección, celdas amarillas y la leyenda abajo.
     */
    private function alcomFile(string $name = 'Alcom Objetivos KPIs y Metas Mensuales 2027.xlsx', bool $short = false): string
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Objetivos KPIs metas mensuales');
        $sheet->setCellValue('A1', 'ALCOM – Objetivos, KPIs y metas mensuales 2027');
        $sheet->setCellValue('A2', 'Verde = ligado a Fuente PE · Amarillo = por definir o por confirmar');
        $sheet->fromArray(['Objetivo', '#', 'KPI', 'Origen del KPI', '¿Plan Estratégico 2027?', 'Unidad', 'Sentido', 'Base 2026', ...self::MONTHS, 'Meta 2027', 'Fuente de la meta'], null, 'A4');

        $rows = [
            ['Asegurar la rentabilidad', 1.1, 'Utilidad neta', 'Hoshin 2027', 'Sí – Empuje', '$ M', '↑ (≥ meta)', 33.7, ...[4, 3, 5, 3, 5, 3, 3, 5, 2, 3, 5, 4.5], 45.5, 'PE 2027 – ER'],
            [null, 1.2, 'TIR nominal', 'Hoshin 2027', 'Sí – Empuje', '%', '↑', 0.25, ...array_fill(0, 11, '—'), 0.27, 0.27, 'PE 2027 – TIR'],
            ['Garantizar la seguridad', 2.1, 'Accidentes', 'Tablero', 'No – Mantenimiento', '#', '↓ (≤ meta)', 1, ...array_fill(0, 12, 0), 0, null],
            [null, 2.2, 'NPS', 'Ambos', 'Sí – Empuje', 'Puntos', '↑', null, ...array_fill(0, 12, null), 'Por definir', null],
            [null, 2.3, 'Rotación de personal', 'Tablero', 'No – Mantenimiento', '%', '↓', 0.04, ...array_fill(0, 12, 0.03), 0.03, null],
            ['Cumplir fiscalmente', null, null, null, null, null, null, null],
            [null, 3.1, 'Cumplimiento fiscal', 'Hoshin 2027', 'Sí – Empuje', '%', '↑', 1, ...array_fill(0, 12, 1), 1, null],
        ];
        if ($short) {
            $rows = [$rows[0]];
        }
        $sheet->fromArray($rows, null, 'A5', true);

        // Amarillo: NPS todo el año y la meta anual (FFF2CC); rotación de enero a marzo (FFFF99)
        if (! $short) {
            $sheet->getStyle('I8:U8')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF2CC');
            $sheet->getStyle('I9:K9')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFFF99');
            // Naranja (propuesta) no es "por confirmar"
            $sheet->getStyle('I7:T7')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8CBAD');
            // Leyenda de colores al final: no son KPIs
            $sheet->fromArray([[null, null, 'Leyenda'], [null, null, 'Amarillo = por definir o por confirmar']], null, 'A14');
        }

        $book->createSheet()->setTitle('Notas y pendientes')->setCellValue('A1', 'Notas');

        $path = $this->dir . DIRECTORY_SEPARATOR . $name;
        (new Xlsx($book))->save($path);

        return $path;
    }

    /** Forma de Soltrack: encabezado en la fila 5, meses "Ene-27", sin "Origen del KPI", filas de sección combinadas. */
    private function soltrackFile(): string
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Objetivos KPIs metas mensuales');
        $sheet->setCellValue('A1', 'SOLTRACK · Objetivos, KPIs y metas mensuales 2027');
        $sheet->fromArray(['Objetivo', '#', 'KPI', '¿Plan Estratégico 2027?', 'Unidad', 'Sentido', 'Base 2026', ...array_map(fn ($m) => "{$m}-27", self::MONTHS), 'Meta 2027', 'Fuente de la meta'], null, 'A5');
        $sheet->setCellValue('A6', '1. Asegurar la rentabilidad')->mergeCells('A6:F6');
        $sheet->fromArray([
            ['1. Asegurar la rentabilidad', 1.1, 'Utilidad neta', 'Sí – Empuje', 'Miles MXN', '↑', 4608, ...array_fill(0, 12, 1000), 12000, 'PE · ER Mensual'],
            ['1. Asegurar la rentabilidad', 1.2, 'Churn', 'Sí – Empuje', '%', '↓ (máximo)', 0.03, ...array_fill(0, 12, 0.0265), 0.0265, null],
            ['1. Asegurar la rentabilidad', 1.3, 'Calificación del proyecto', 'Sí – Empuje', 'Calificación', '↑ (mínimo)', null, ...array_fill(0, 12, 0.95), 0.95, null],
        ], null, 'A7', true);

        $path = $this->dir . DIRECTORY_SEPARATOR . 'Soltrack Objetivos KPIs y Metas Mensuales 2027.xlsx';
        (new Xlsx($book))->save($path);

        return $path;
    }

    private function director(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('slug', 'admin')->value('id'), 'company_id' => $this->outside->id, 'group_id' => $this->outside->group_id,
            'scope_level' => 'company', 'module_access' => 'cumplimiento', 'status' => 'active', 'email' => 'director@example.com',
        ]);
    }

    public function test_a_folder_loads_each_unit_with_its_monthly_targets(): void
    {
        $this->alcomFile();
        $this->soltrackFile();

        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $this->dir])
            ->expectsOutputToContain('9 KPIs de 2 unidades')
            ->expectsOutputToContain('Soltrack: no existe la empresa "SOLTRACK"')
            ->assertSuccessful();

        $alcom = GroupUnit::where('name', 'ALCOM')->firstOrFail();
        $this->assertSame($this->alcom->id, $alcom->company_id, 'la unidad sale del nombre del archivo');
        $this->assertSame(6, $alcom->kpis()->count(), 'sin la fila de sección ni la leyenda de abajo');

        $kpi = fn (string $number, string $unit = 'ALCOM') => GroupKpi::whereHas('unit', fn ($q) => $q->where('name', $unit))->where('number', $number)->with('targets')->firstOrFail();

        $utilidad = $kpi('1.1');
        $this->assertSame('Utilidad neta', $utilidad->name);
        $this->assertSame('Asegurar la rentabilidad', $utilidad->objective);
        $this->assertSame(2027, $utilidad->year);
        $this->assertSame('up', $utilidad->direction);
        $this->assertFalse($utilidad->is_percent);
        $this->assertSame(12, $utilidad->targets->count());
        $this->assertSame(4.5, $utilidad->targets->firstWhere('month', 12)->value);
        $this->assertSame(45.5, $utilidad->annual_value);
        $this->assertSame(33.7, $utilidad->base_value);
        $this->assertSame('PE 2027 – ER', $utilidad->source);
        $this->assertSame('Hoshin 2027', $utilidad->origin);
        $this->assertSame('Sí – Empuje', $utilidad->strategic);

        // El objetivo vale para las filas de abajo; el guion es "sin meta en ese mes"
        $tir = $kpi('1.2');
        $this->assertSame('Asegurar la rentabilidad', $tir->objective);
        $this->assertTrue($tir->is_percent);
        $this->assertSame([12], $tir->targets->pluck('month')->all());
        $this->assertSame('27%', $tir->display($tir->annual_value));

        $accidentes = $kpi('2.1');
        $this->assertSame('down', $accidentes->direction);
        $this->assertFalse($accidentes->targets->contains('is_pending', true), 'el naranja (propuesta) no es "por confirmar"');

        // Amarillo: por definir o por confirmar, con o sin valor
        $nps = $kpi('2.2');
        $this->assertSame(12, $nps->targets->where('is_pending', true)->count());
        $this->assertNull($nps->targets->first()->value);
        $this->assertTrue($nps->annual_pending);
        $this->assertSame('Por definir', $nps->annual_text);
        $this->assertFalse($nps->hasMonthlyTargets());

        $rotacion = $kpi('2.3');
        $this->assertSame([1, 2, 3], $rotacion->targets->where('is_pending', true)->pluck('month')->values()->all());
        $this->assertSame(0.03, $rotacion->targets->firstWhere('month', 1)->value);

        $this->assertSame('Cumplir fiscalmente', $kpi('3.1')->objective, 'la fila de sección cambia el objetivo');

        // Soltrack: meses "Ene-27", sin origen, objetivo sin numeración, calificación como %
        $churn = $kpi('1.2', 'Soltrack');
        $this->assertSame('Asegurar la rentabilidad', $churn->objective);
        $this->assertSame('down', $churn->direction);
        $this->assertNull($churn->origin);
        $this->assertSame(12, $churn->targets->count());
        $this->assertTrue($kpi('1.3', 'Soltrack')->is_percent);
        $this->assertSame('95%', $kpi('1.3', 'Soltrack')->display(0.95));
        $this->assertSame('12,000', $kpi('1.1', 'Soltrack')->display(12000));

        // Bitácora de cargas: una por archivo
        $this->assertSame(2, KpiImportRun::where('origin', 'grupo')->where('dry_run', false)->count());
    }

    public function test_reloading_replaces_only_that_unit_and_bad_files_load_nothing(): void
    {
        $this->alcomFile();
        $this->soltrackFile();
        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $this->dir])->assertSuccessful();

        $other = $this->dir . DIRECTORY_SEPARATOR . 'nuevo';
        File::makeDirectory($other);
        $this->dir = $other;
        $fixed     = $this->alcomFile(short: true);

        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $fixed, '--dry-run' => true])
            ->expectsOutputToContain('Simulación')
            ->assertSuccessful();
        $this->assertSame(9, GroupKpi::count());

        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $fixed, '--anio' => 2027])->assertSuccessful();
        $this->assertSame(1, GroupKpi::whereHas('unit', fn ($q) => $q->where('name', 'ALCOM'))->count());
        $this->assertSame(3, GroupKpi::whereHas('unit', fn ($q) => $q->where('name', 'Soltrack'))->count(), 'las demás unidades no se tocan');

        // Otro año, nombre sin unidad, --unidad con carpeta: no carga nada
        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $fixed, '--anio' => 2028])
            ->expectsOutputToContain('trae metas de 2027')
            ->assertFailed();
        $unknown = $this->alcomFile('Metas finales.xlsx', short: true);
        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $unknown])
            ->expectsOutputToContain('No sé de qué unidad')
            ->assertFailed();
        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $this->dir, '--unidad' => 'Pacto'])->assertFailed();
        $this->assertSame(4, GroupKpi::count());

        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $unknown, '--unidad' => 'Pacto'])->assertSuccessful();
        $this->assertSame(1, GroupUnit::where('name', 'Pacto')->firstOrFail()->kpis()->count());
    }

    public function test_the_legend_says_what_each_unit_includes(): void
    {
        $cases = [
            'MDI'            => 'completo',
            'ALCOM'          => 'completo',
            'Kiwigas'        => 'propuesto',
            'GVR'            => 'propuesto',
            'Terrenos Vigía' => 'estrategico',
            'pacto'          => 'estrategico',
            'SAVSA'          => 'pendiente',
        ];
        foreach ($cases as $name => $key) {
            $this->assertSame($key, (new GroupUnit(['name' => $name]))->coverage()['key'], $name);
        }
        $this->assertSame('Incluye: solo estratégico (pendiente Tablero de Indicadores)', (new GroupUnit(['name' => 'Jungo']))->coverage()['label']);
        $this->assertNull((new GroupUnit(['name' => 'Nueva UN']))->coverage());
    }

    public function test_the_group_view_shows_the_legend_and_the_monthly_targets(): void
    {
        $this->alcomFile();
        $this->soltrackFile();
        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $this->dir])->assertSuccessful();

        $this->actingAs($this->director())->get(route('cascadeo.grupo'))
            ->assertOk()
            ->assertSee('9 KPIs con meta mensual')
            ->assertSee('Incluye: estratégico + operativo')
            ->assertSee('Estratégico + operativo')
            ->assertSee('Asegurar la rentabilidad')
            ->assertSee('TIR nominal')
            ->assertSee('27%')
            ->assertSee('45.5')
            ->assertSee('↓ Menos')
            ->assertSee('Meta por definir o por confirmar con la unidad de negocio')
            ->assertSee('Fuente: PE 2027 – TIR')
            ->assertDontSee('Objetivos del Hoshin (', false);
    }

    public function test_a_unit_with_hoshin_objectives_and_kpis_shows_both_tabs(): void
    {
        $this->alcomFile();
        $this->artisan('cascadeo:kpis-grupo', ['ruta' => $this->dir])->assertSuccessful();

        $unit = GroupUnit::where('name', 'ALCOM')->firstOrFail();
        \App\Cascadeo\Models\GroupObjective::create(['group_unit_id' => $unit->id, 'year' => 2027, 'number' => 1, 'objective' => 'Asegurar la rentabilidad', 'target' => 'Utilidad neta $45 M']);

        $this->actingAs($this->director())->get(route('cascadeo.grupo'))
            ->assertOk()
            ->assertSee('KPIs y metas mensuales 2027 (6)')
            ->assertSee('Objetivos del Hoshin (1)')
            ->assertSee('Utilidad neta $45 M')
            ->assertSee('6 KPIs');
    }
}
