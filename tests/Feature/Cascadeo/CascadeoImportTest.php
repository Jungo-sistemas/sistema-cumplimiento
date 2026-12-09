<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CascadeoImportTest extends TestCase
{
    use RefreshDatabase;

    private OrgNode $zona;
    private OrgNode $supAtq;
    private OrgNode $supEc;
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $group   = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        config(['cascadeo.company_ids' => [$company->id]]);

        $this->seed(CascadeoKpiCatalogSeeder::class);

        $node = fn (?OrgNode $parent, string $kind, string $name, ?string $segment = null) => OrgNode::create([
            'company_id' => $company->id, 'parent_id' => $parent?->id, 'kind' => $kind, 'name' => $name, 'segment' => $segment,
        ]);

        $this->zona   = $node(null, OrgNode::KIND_ZONA, 'Zona 99');
        $this->supAtq = $node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio ATQ', 'atq');
        $this->supEc  = $node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio EC', 'ec');
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function csv(string $content): string
    {
        $path          = tempnam(sys_get_temp_dir(), 'cascadeo') . '.csv';
        $this->files[] = $path;
        file_put_contents($path, $content);

        return $path;
    }

    public function test_template_has_a_target_and_a_result_row_per_manual_kpi(): void
    {
        $path          = sys_get_temp_dir() . '/plantilla_test.csv';
        $this->files[] = $path;

        $this->artisan('cascadeo:template', ['periodo' => '2026-09', '--salida' => $path])->assertSuccessful();

        $lines = array_filter(explode("\n", trim(file_get_contents($path))));

        // Zona 4 manuales + Sup. ATQ 4 + Sup. EC 3 = 11 KPIs × (meta + resultado) + encabezado
        $this->assertCount(23, $lines);
        $this->assertStringContainsString('nps', file_get_contents($path));
        $this->assertStringNotContainsString(',litros_vendidos,', file_get_contents($path));
    }

    public function test_imports_targets_and_results_with_audit_trail(): void
    {
        $user = User::factory()->create([
            'email'   => 'captura@example.com',
            'role_id' => Role::firstOrCreate(['slug' => 'admin'], ['name' => 'admin'])->id,
        ]);
        $path = $this->csv(
            "tipo,anio,mes,corte,nodo_id,kpi,valor\n"
            . "meta,2026,9,,{$this->supAtq->id},nps,70\n"
            . "resultado,2026,9,,{$this->supAtq->id},nps,63\n"
            . "resultado,2026,9,3,{$this->supAtq->id},litros_vendidos,120000\n"
            . "meta,2026,9,,{$this->supAtq->id},sla_surtido,\n" // sin valor: se omite
        );

        $this->artisan('cascadeo:import', ['archivo' => $path, '--usuario' => 'captura@example.com'])->assertSuccessful();

        $this->assertSame(1, KpiTarget::count());
        $this->assertSame(2, KpiResult::count());

        $nps = KpiResult::where('week', KpiResult::WEEK_MONTHLY)->firstOrFail();
        $this->assertSame('manual', $nps->origin);
        $this->assertSame($user->id, $nps->captured_by);

        $run = KpiImportRun::firstOrFail();
        $this->assertSame('ok', $run->status);
        $this->assertSame(1, $run->rows_skipped);
        $this->assertSame($run->id, $nps->import_run_id);
    }

    public function test_one_bad_row_saves_nothing(): void
    {
        $path = $this->csv(
            "tipo,anio,mes,corte,nodo_id,kpi,valor\n"
            . "meta,2026,9,,{$this->supAtq->id},nps,70\n"
            . "meta,2026,13,,{$this->supAtq->id},nps,70\n"           // mes inválido
            . "meta,2026,9,,{$this->supEc->id},sla_surtido,90\n"     // EC no tiene SLA
            . "resultado,2026,9,,99999,nps,10\n"                     // nodo inexistente
            . "resultado,2026,9,,{$this->supAtq->id},nps,abc\n"      // valor no numérico
        );

        $this->artisan('cascadeo:import', ['archivo' => $path])->assertFailed();

        $this->assertSame(0, KpiTarget::count() + KpiResult::count());

        $errors = KpiImportRun::firstOrFail()->errors;
        $this->assertCount(4, $errors);
        $this->assertStringContainsString('Fila 3', $errors[0]);
        $this->assertStringContainsString('no aplica al perfil', implode(' ', $errors));
    }

    public function test_accepts_excel_spanish_format(): void
    {
        $path = $this->csv(
            "\xEF\xBB\xBFTipo;Año;Mes;Corte;Nodo_ID;Nodo;KPI;Valor\n"
            . "meta;2026;9;;{$this->zona->id};Zona 99;gasto_operativo;\"$1,250,000.50\"\n"
        );

        $this->artisan('cascadeo:import', ['archivo' => $path])->assertSuccessful();

        $this->assertEqualsWithDelta(1250000.50, (float) KpiTarget::firstOrFail()->target, 0.001);
    }

    public function test_dry_run_saves_nothing(): void
    {
        $path = $this->csv("tipo,anio,mes,corte,nodo_id,kpi,valor\nmeta,2026,9,,{$this->supAtq->id},nps,70\n");

        $this->artisan('cascadeo:import', ['archivo' => $path, '--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, KpiTarget::count());
        $this->assertTrue(KpiImportRun::firstOrFail()->dry_run);
    }

    public function test_imported_values_show_up_in_the_scorecard(): void
    {
        Role::firstOrCreate(['slug' => 'kpi'], ['name' => 'kpi']);
        $user = User::factory()->create([
            'role_id'     => Role::where('slug', 'kpi')->value('id'),
            'company_id'  => $this->zona->company_id,
            'scope_level' => 'company',
        ]);
        $user->orgNodes()->attach($this->supAtq->id);

        $path = $this->csv(
            "tipo,anio,mes,corte,nodo_id,kpi,valor\n"
            . "meta,2026,9,,{$this->supAtq->id},sla_surtido,70\n"
            . "resultado,2026,9,,{$this->supAtq->id},sla_surtido,63\n"
        );
        $this->artisan('cascadeo:import', ['archivo' => $path])->assertSuccessful();

        $this->actingAs($user)
            ->get(route('cascadeo.index', ['periodo' => '2026-09']))
            ->assertOk()
            ->assertSee('90.0%')          // 63 / 70
            ->assertSee('Cierre mensual');
    }
}
