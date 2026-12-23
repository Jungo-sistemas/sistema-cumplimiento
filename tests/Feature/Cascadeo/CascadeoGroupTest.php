<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\GroupObjective;
use App\Cascadeo\Models\GroupUnit;
use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\Scorecard;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Vista de grupo: carga de los objetivos del Excel "Hoshins" (cascadeo:objetivos-grupo) y quién la
 * ve (superadmin y CASCADEO_DIRECTORES_GRUPO, que además ven todo el Cascadeo de MDI y, desde el
 * 23 dic, también capturan, cierran el mes y validan).
 */
class CascadeoGroupTest extends TestCase
{
    use RefreshDatabase;

    private Company $mdi;
    private Company $kiwi;
    private Company $outside;
    private OrgNode $dir;
    private OrgNode $zone;
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $vigia         = Group::create(['name' => 'Vigia', 'slug' => 'vigia', 'is_active' => true]);
        $intera        = Group::create(['name' => 'Intera', 'slug' => 'intera', 'is_active' => true]);
        $this->mdi     = Company::create(['name' => 'MERCANTIL DISTRIBUIDORA', 'group_id' => $vigia->id]);
        $this->kiwi    = Company::create(['name' => 'KIWI GAS', 'group_id' => $vigia->id]);
        $this->outside = Company::create(['name' => 'JUNGO', 'group_id' => $intera->id]);
        foreach (['superadmin', 'admin', 'operative', 'readonly', 'auditor', 'kpi'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->dir  = OrgNode::create(['company_id' => $this->mdi->id, 'kind' => OrgNode::KIND_DIRECCION, 'name' => 'Dirección', 'external_key' => '06', 'is_measured' => true]);
        $this->zone = OrgNode::create(['company_id' => $this->mdi->id, 'parent_id' => $this->dir->id, 'kind' => OrgNode::KIND_ZONA, 'name' => 'Zona 01', 'external_key' => '06-01', 'is_measured' => true]);

        config([
            'cascadeo.company_ids'        => [$this->mdi->id],
            'cascadeo.admins'             => ['admin@example.com'],
            'cascadeo.grupo.directores'   => ['director@example.com'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function user(string $role, ?Company $company, string $scope = 'company', ?string $email = null, array $extra = []): User
    {
        return User::factory()->create(array_filter([
            'role_id' => Role::where('slug', $role)->value('id'), 'company_id' => $company?->id, 'group_id' => $company?->group_id ?? $this->mdi->group_id,
            'scope_level' => $scope, 'module_access' => 'cumplimiento', 'status' => 'active', 'email' => $email,
        ]) + $extra);
    }

    /** Excel con la forma del "Hoshins": título, encabezado en la fila 3 y una hoja extra sin las columnas. */
    private function workbook(array $rows, array $header = ['No', 'Incluir en Cumple', 'Unidad de Negocio', 'Objetivo estratégico', 'Meta 2027', 'Meta 2028 ']): string
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Objetivos');
        $sheet->setCellValue('B1', 'Objetivos a corto y largo plazo');
        $sheet->fromArray([null, ...$header], null, 'A3');
        foreach (array_values($rows) as $i => $row) {
            $sheet->fromArray([null, ...$row], null, 'A' . ($i + 4));
        }
        $book->createSheet()->setTitle('Iniciativas')->fromArray([['No', 'Unidad de Negocio', 'Iniciativa'], [1, 'ALCOM', 'Algo']]);

        $path = tempnam(sys_get_temp_dir(), 'hoshin') . '.xlsx';
        (new Xlsx($book))->save($path);

        return $this->files[] = $path;
    }

    private function sample(): string
    {
        return $this->workbook([
            [1, 'Si', 'MDI', 'Asegurar la rentabilidad', 'Utilidad neta $47 M', 'Utilidad neta $295 M'],
            [2, 'Si', 'MDI', 'Asegurar la rentabilidad', 'TIR 6%', 'TIR 20%'],
            [3, 'Si', 'MDI', 'Incrementar los puntos de venta', ' -', ' + 60 ATQs'],
            [4, 'Si', 'Kiwigas', 'Garantizar la seguridad en la operación', "0 accidentes\n0 incidentes", 'x'],
            [5, 'Si', 'MDI', 'Incrementar la venta por punto de venta', '1,100 litros por ATQ', 'x'],
            [15, 'No', 'Intera', 'No va', 'Nada', 'Nada'],
            [6, 'Si', 'SAVSA', 'Buscar eficiencias', 'Proyectos de eficiencia al 100%', 'x'],
            [7, 'Si', 'Nueva UN', 'Asegurar la rentabilidad', 'Utilidad neta:', null],
        ]);
    }

    public function test_import_takes_only_included_rows_and_the_target_of_the_year(): void
    {
        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $this->sample(), '--anio' => 2027])
            ->expectsOutputToContain('1 filas con "No"')
            ->expectsOutputToContain('Nueva UN: no está en cascadeo.grupo.unidades')
            ->expectsOutputToContain('la meta "Utilidad neta:" no trae valor')
            // En este Excel el No. 4 es de Kiwigas: la liga de MDI No. 4 (EC nuevas) ya no cuadra
            ->expectsOutputToContain('el No. 4 ya no es de MDI')
            ->assertSuccessful();

        $this->assertSame(7, GroupObjective::where('year', 2027)->count());
        $this->assertNull(GroupUnit::where('name', 'Intera')->first(), 'las de "No" no se cargan');

        $mdi = GroupUnit::where('name', 'MDI')->firstOrFail();
        $this->assertSame($this->mdi->id, $mdi->company_id);
        $this->assertSame(1, $mdi->sort_order, 'el orden es el de cascadeo.grupo.unidades');
        $this->assertSame($this->kiwi->id, GroupUnit::where('name', 'Kiwigas')->value('company_id'));
        $this->assertNull(GroupUnit::where('name', 'SAVSA')->value('company_id'), 'SAVSA no tiene empresa');
        $this->assertTrue($mdi->cascadeoRoot()->is($this->dir), 'MDI liga a su Cascadeo');
        $this->assertNull(GroupUnit::where('name', 'Kiwigas')->first()->cascadeoRoot());

        $this->assertSame('Utilidad neta $47 M', GroupObjective::where('number', 1)->value('target'), 'toma la meta 2027, no la 2028');
        $this->assertNull(GroupObjective::where('number', 3)->value('target'), 'el guion es "sin meta"');
        $this->assertSame("0 accidentes\n0 incidentes", GroupObjective::where('number', 4)->value('target'));
    }

    public function test_reloading_replaces_the_year_and_dry_run_saves_nothing(): void
    {
        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $this->sample(), '--anio' => 2027])->assertSuccessful();

        $fixed = $this->workbook([[1, 'Si', 'MDI', 'Asegurar la rentabilidad', 'Utilidad neta $50 M', null]]);

        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $fixed, '--anio' => 2027, '--dry-run' => true])
            ->expectsOutputToContain('Simulación')
            ->assertSuccessful();
        $this->assertSame(7, GroupObjective::count());

        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $fixed, '--anio' => 2027])->assertSuccessful();
        $this->assertSame(1, GroupObjective::count());
        $this->assertSame('Utilidad neta $50 M', GroupObjective::value('target'));

        // Sin la columna del año o sin año: no carga nada
        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $fixed, '--anio' => 2030])->assertFailed();
        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $fixed])->assertFailed();
        $this->assertSame(1, GroupObjective::count());
    }

    public function test_repeated_numbers_are_rejected(): void
    {
        $file = $this->workbook([
            [1, 'Si', 'MDI', 'Uno', 'A', null],
            [1, 'Si', 'MDI', 'Dos', 'B', null],
        ]);

        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $file, '--anio' => 2027])
            ->expectsOutputToContain('repetido')
            ->assertFailed();
        $this->assertSame(0, GroupObjective::count());
    }

    public function test_the_group_director_sees_the_group_and_manages_the_whole_cascadeo(): void
    {
        // Director de otro grupo del sistema (INTERA): no alcanza a MDI por su alcance, sí por la lista
        $director = $this->user('admin', $this->outside, 'company', 'director@example.com');
        $this->assertFalse($director->canAccessCompany($this->mdi));

        // Sin unidades cargadas todo sigue como antes: no hay vista de grupo
        $this->assertFalse($director->seesCascadeoGroup());
        $this->actingAs($director)->get(route('cascadeo.grupo'))->assertForbidden();

        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $this->sample(), '--anio' => 2027])->assertSuccessful();

        $this->assertTrue($director->canAccessCascadeo());
        $this->assertTrue($director->canManageCascadeo(), 'desde el 23 dic el director también edita');
        $this->assertSame([$this->mdi->id], $director->cascadeoCompanies()->pluck('id')->all());
        $this->assertTrue(app(\App\Cascadeo\Services\CaptureRights::class)->isValidator($director));
        $this->assertTrue($director->cascadeoRootNodes()->contains($this->dir));

        $this->actingAs($director)->get(route('cascadeo.index'))->assertRedirect(route('cascadeo.grupo'));
        $this->actingAs($director)->get(route('cascadeo.grupo'))
            ->assertOk()
            ->assertSee('INTERA')
            ->assertSee('Utilidad neta $47 M')
            ->assertSee('Proyectos de eficiencia al 100%')
            ->assertDontSee('Utilidad neta $295 M')
            ->assertSee('Ver boleta de MDI')
            ->assertSee(route('cascadeo.show', $this->dir), false);

        // Baja por todo el árbol de MDI, con la ruta que regresa al grupo
        $this->actingAs($director)->get(route('cascadeo.show', $this->dir))->assertOk()->assertSee('Volver a INTERA');
        $this->actingAs($director)->get(route('cascadeo.show', $this->zone))->assertOk();
        $this->actingAs($director)->get(route('cascadeo.summary'))->assertOk();

        // Captura, Cargas y Por validar de MDI, aunque en el sistema sea de otra empresa
        foreach (['cascadeo.capture.index', 'cascadeo.imports.index', 'cascadeo.validations.index'] as $name) {
            $this->actingAs($director)->get(route($name))->assertOk();
        }
        $this->actingAs($director)->get(route('cascadeo.grupo'))->assertSee('Captura de KPIs')->assertSee('Cargas');

        // Cierra el mes de MDI
        $this->actingAs($director)->post(route('cascadeo.capture.close'), ['empresa' => $this->mdi->id, 'periodo' => '2026-10'])
            ->assertRedirect();
        $this->assertDatabaseHas('cascadeo_period_closures', ['company_id' => $this->mdi->id, 'year' => 2026, 'month' => 10]);

        // También con el rol kpi, sin nodos ligados
        $kpi = $this->user('kpi', $this->outside, 'company', 'Director@Example.com');
        $this->assertTrue($kpi->seesCascadeoGroup());
        $this->assertTrue($kpi->canManageCascadeo());
        $this->actingAs($kpi)->get(route('cascadeo.show', $this->zone))->assertOk();

        // Un admin de otra empresa que no está en ninguna lista sigue sin entrar
        $other = $this->user('admin', $this->outside, 'company', 'otro@example.com');
        $this->assertFalse($other->canAccessCascadeo());
        $this->assertFalse($other->canManageCascadeo());
        $this->actingAs($other)->get(route('cascadeo.capture.index'))->assertForbidden();
    }

    public function test_mdi_result_feeds_the_group_result(): void
    {
        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $this->sample(), '--anio' => 2027])->assertSuccessful();
        $director = $this->user('admin', $this->outside, 'company', 'director@example.com');

        // Un KPI de dirección capturado en octubre: 9 de 10
        $kpi = KpiDefinition::where('key', 'atq_nuevos')->value('id');
        KpiTarget::create(['org_node_id' => $this->dir->id, 'kpi_definition_id' => $kpi, 'year' => 2026, 'month' => 10, 'target' => 10]);
        KpiResult::create(['org_node_id' => $this->dir->id, 'kpi_definition_id' => $kpi, 'year' => 2026, 'month' => 10, 'week' => 0, 'value' => 9]);

        $expected = app(Scorecard::class)->build($this->dir, 2026, 10)['total'];
        $this->assertNotNull($expected);

        $response = $this->actingAs($director)->get(route('cascadeo.grupo', ['periodo' => '2026-10']))
            ->assertOk()
            ->assertViewHas('groupTotal', round($expected, 1))
            ->assertViewHas('groupCount', 1)
            ->assertSee('1 de 4 unidades con resultado')
            ->assertSee(number_format($expected, 1) . '%')
            // Los KPI del Hoshin de MDI con su indicador de la boleta: No. 3 → ATQs nuevos, 9 de 10
            ->assertSee('Indicador en el Cascadeo')
            ->assertSee('ATQs nuevos operando')
            ->assertSee('Sin indicador en el Cascadeo');

        $mdi = GroupUnit::where('name', 'MDI')->value('id');
        $result = $response->viewData('results')[$mdi];
        $this->assertSame('atq_nuevos', $result['links'][3][0]['key']);
        $this->assertSame(90.0, $result['links'][3][0]['pct']);
        $this->assertSame('tir', $result['links'][2][0]['key'], 'TIR está en la boleta, sin dato');
        $this->assertNull($result['links'][2][0]['pct']);
        $this->assertSame([], $result['links'][5], 'litros por ATQ no tiene indicador');
        $this->assertSame(90.0, $result['hoshin'], 'solo cuentan los ligados con meta y real');

        // Mes sin datos: sin resultado del grupo
        $this->actingAs($director)->get(route('cascadeo.grupo', ['periodo' => '2026-08']))
            ->assertOk()
            ->assertViewHas('groupTotal', null)
            ->assertViewHas('groupCount', 0);
    }

    public function test_nobody_else_sees_the_group(): void
    {
        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $this->sample(), '--anio' => 2027])->assertSuccessful();

        // Superadmin: siempre
        $super = $this->user('superadmin', null, 'global');
        $this->actingAs($super)->get(route('cascadeo.index'))->assertRedirect(route('cascadeo.grupo'));
        $this->actingAs($super)->get(route('cascadeo.grupo'))->assertOk();

        // Admin del Cascadeo de MDI: su boleta, sin vista de grupo
        $admin = $this->user('admin', $this->mdi, 'company', 'admin@example.com');
        $this->actingAs($admin)->get(route('cascadeo.index'))->assertOk();
        $this->actingAs($admin)->get(route('cascadeo.grupo'))->assertForbidden();

        $cases = [
            'director sin Objetivos'      => $this->user('admin', $this->mdi, 'company', 'director@example.com', ['portal_modules' => ['regulatorio']]),
            'admin de grupo fuera de la lista' => $this->user('admin', $this->mdi, 'group'),
            'kpi de MDI'                  => $this->user('kpi', $this->mdi),
            'solo vista de MDI'           => $this->user('readonly', $this->mdi),
        ];
        foreach ($cases as $who => $user) {
            $this->assertFalse($user->seesCascadeoGroup(), $who);
            $this->actingAs($user)->get(route('cascadeo.grupo'))->assertForbidden();
        }
        $this->assertFalse($cases['director sin Objetivos']->canAccessCascadeo());

        // Con el módulo apagado, nadie
        config(['cascadeo.enabled' => false]);
        $this->assertFalse($super->fresh()->seesCascadeoGroup());
    }

    public function test_direction_and_admins_see_the_unit_legend_in_the_scorecard_and_summary(): void
    {
        $legend = 'Incluye: estratégico + operativo';

        // Sin la vista de grupo cargada no hay leyenda
        $admin = $this->user('admin', $this->mdi, 'company', 'admin@example.com');
        $this->actingAs($admin)->get(route('cascadeo.index'))->assertOk()->assertDontSee($legend);

        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $this->sample(), '--anio' => 2027])->assertSuccessful();

        $direccion = $this->user('kpi', $this->mdi);
        $direccion->orgNodes()->attach($this->dir);
        $gerente = $this->user('kpi', $this->mdi);
        $gerente->orgNodes()->attach($this->zone);

        foreach (['admin' => $admin, 'dirección' => $direccion] as $who => $user) {
            $this->assertTrue($user->cascadeoSeesUnitLegend(), $who);
            $this->actingAs($user)->get(route('cascadeo.index'))->assertOk()->assertSee($legend)->assertSee('MDI');
            $this->actingAs($user)->get(route('cascadeo.show', $this->zone))->assertOk()->assertSee($legend);
            $this->actingAs($user)->get(route('cascadeo.summary'))->assertOk()->assertSee($legend);
        }

        // Gerente de zona (y regionales, supervisores): no
        $this->assertFalse($gerente->cascadeoSeesUnitLegend());
        $this->actingAs($gerente)->get(route('cascadeo.index'))->assertOk()->assertDontSee($legend);
        $this->actingAs($gerente)->get(route('cascadeo.summary'))->assertOk()->assertDontSee($legend);
    }

    public function test_the_access_command_explains_the_director(): void
    {
        $this->user('admin', $this->outside, 'company', 'director@example.com');

        $this->artisan('cascadeo:acceso', ['correo' => 'director@example.com'])
            ->expectsOutputToContain('Director de grupo')
            ->expectsOutputToContain('Vista de grupo: NO')
            ->assertSuccessful();

        $this->artisan('cascadeo:objetivos-grupo', ['archivo' => $this->sample(), '--anio' => 2027])->assertSuccessful();

        $this->artisan('cascadeo:acceso', ['correo' => 'director@example.com'])
            ->expectsOutputToContain('Captura, cierra el mes y ve Cargas: sí · Vista de grupo: sí')
            ->expectsOutputToContain('Árbol que ve: Dirección')
            ->assertSuccessful();
    }
}
