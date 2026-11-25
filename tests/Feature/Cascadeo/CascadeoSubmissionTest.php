<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiPeriodClosure;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiResultSubmission;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\CaptureRights;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Captura con validación (25 nov 2026): el gerente de zona captura accidentes e incidentes de su
 * zona y sus supervisores; no cuenta hasta que dirección valida; al validar se suman zona y región.
 */
class CascadeoSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private OrgNode $dir;
    private OrgNode $region;
    private OrgNode $zona;
    private OrgNode $supA;
    private OrgNode $supB;
    private User $gerente;
    private User $fede;

    protected function setUp(): void
    {
        parent::setUp();

        $group         = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Empresa Piloto', 'group_id' => $group->id]);
        foreach (['kpi', 'admin'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }
        config(['cascadeo.company_ids' => [$this->company->id]]);
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->dir    = $this->node(null, OrgNode::KIND_DIRECCION, 'Dirección', '06');
        $this->region = $this->node($this->dir, OrgNode::KIND_REGION, 'Región Centro', '06-CENTRO');
        $this->zona   = $this->node($this->region, OrgNode::KIND_ZONA, 'Zona 01', '06-01');
        $this->supA   = $this->node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio A', 'S1', 'atq');
        $this->supB   = $this->node($this->zona, OrgNode::KIND_SUPERVISOR, 'Ratio B', 'S2', 'ec');

        $this->gerente = $this->user('kpi', $this->zona);
        $this->fede    = $this->user('kpi', $this->dir);
    }

    private function node(?OrgNode $parent, string $kind, string $name, string $key, ?string $segment = null): OrgNode
    {
        return OrgNode::create(['company_id' => $this->company->id, 'parent_id' => $parent?->id, 'kind' => $kind, 'name' => $name, 'external_key' => $key, 'segment' => $segment]);
    }

    private function user(string $role, ?OrgNode $node): User
    {
        $user = User::factory()->create([
            'role_id' => Role::where('slug', $role)->value('id'), 'company_id' => $this->company->id, 'group_id' => $this->company->group_id,
            'scope_level' => 'company', 'module_access' => 'cumplimiento',
        ]);
        if ($node) {
            $user->orgNodes()->attach($node->id);
        }

        return $user;
    }

    private function def(string $key): int
    {
        return KpiDefinition::where('key', $key)->value('id');
    }

    private function stored(OrgNode $node, string $key): ?float
    {
        $v = KpiResult::where(['org_node_id' => $node->id, 'kpi_definition_id' => $this->def($key), 'year' => 2026, 'month' => 10])->value('value');

        return $v === null ? null : (float) $v;
    }

    public function test_the_zone_manager_captures_safety_of_its_zone_and_supervisors_only(): void
    {
        $capturable = app(CaptureRights::class)->capturable($this->gerente);

        $this->assertEqualsCanonicalizing([$this->zona->id, $this->supA->id, $this->supB->id], $capturable->keys()->all());
        $this->assertEqualsCanonicalizing(['accidentes', 'incidentes'], $capturable[$this->supA->id]['kpis']->pluck('definition.key')->all());

        $this->actingAs($this->gerente)->get(route('cascadeo.submissions.index', ['periodo' => '2026-10']))
            ->assertOk()->assertSee('Mis capturas')->assertSee('Accidentes de su ratio')->assertDontSee('NPS');

        // Un supervisor no captura nada
        $this->actingAs($this->user('kpi', $this->supA))->get(route('cascadeo.submissions.index'))->assertForbidden();
    }

    public function test_captures_count_only_after_validation_and_roll_up(): void
    {
        $this->actingAs($this->gerente)->post(route('cascadeo.submissions.store', ['periodo' => '2026-10']), ['values' => [
            $this->supA->id => [$this->def('accidentes') => '1', $this->def('incidentes') => '0'],
            $this->supB->id => [$this->def('accidentes') => '2', $this->def('incidentes') => '3'],
            $this->dir->id  => [$this->def('accidentes') => '99'],   // no le toca: se ignora
        ]])->assertRedirect();

        $this->assertSame(4, KpiResultSubmission::where('status', 'pendiente')->count());
        $this->assertNull($this->stored($this->supA, 'accidentes'));   // todavía no cuenta

        // Dirección ve lo pendiente y lo valida
        $this->actingAs($this->fede)->get(route('cascadeo.validations.index'))->assertOk()->assertSee('4 pendientes');
        $ids = KpiResultSubmission::pluck('id')->all();
        $this->actingAs($this->fede)->post(route('cascadeo.validations.decide'), ['validar' => $ids])->assertRedirect();

        $this->assertSame(1.0, $this->stored($this->supA, 'accidentes'));
        $this->assertSame($this->gerente->id, KpiResult::where(['org_node_id' => $this->supA->id, 'kpi_definition_id' => $this->def('accidentes')])->value('captured_by'));
        // Se suman hacia arriba: zona = sus supervisores; región Centro = accidentes + incidentes de sus zonas
        $this->assertSame(3.0, $this->stored($this->zona, 'accidentes'));
        $this->assertSame(3.0, $this->stored($this->zona, 'incidentes'));
        $this->assertSame(6.0, $this->stored($this->region, 'accidentes_incidentes'));
        $this->assertSame(0, KpiResultSubmission::where('status', 'pendiente')->count());
    }

    public function test_a_rejection_needs_a_reason_that_the_capturer_sees(): void
    {
        $this->actingAs($this->gerente)->post(route('cascadeo.submissions.store', ['periodo' => '2026-10']), ['values' => [
            $this->supA->id => [$this->def('accidentes') => '7'],
        ]]);
        $submission = KpiResultSubmission::first();

        $this->actingAs($this->fede)->post(route('cascadeo.validations.decide'), ['rechazar' => $submission->id])
            ->assertSessionHas('capture_errors');
        $this->actingAs($this->fede)->post(route('cascadeo.validations.decide'), ['rechazar' => $submission->id, 'motivo' => [$submission->id => 'Fueron 2, revisa el reporte']]);

        $this->assertSame('rechazado', $submission->fresh()->status);
        $this->assertNull($this->stored($this->supA, 'accidentes'));
        $this->actingAs($this->gerente)->get(route('cascadeo.submissions.index', ['periodo' => '2026-10']))
            ->assertSee('Fueron 2, revisa el reporte');
    }

    public function test_closed_months_are_not_captured_and_others_cannot_validate(): void
    {
        $this->actingAs($this->gerente)->post(route('cascadeo.submissions.store', ['periodo' => '2026-10']), ['values' => [
            $this->supA->id => [$this->def('accidentes') => '1'],
        ]]);

        // Ni el gerente ni un supervisor validan
        $this->actingAs($this->gerente)->get(route('cascadeo.validations.index'))->assertForbidden();

        KpiPeriodClosure::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'closed_at' => now()]);
        $this->actingAs($this->gerente)->post(route('cascadeo.submissions.store', ['periodo' => '2026-10']), ['values' => [
            $this->supB->id => [$this->def('accidentes') => '1'],
        ]])->assertSessionHas('error');
        $this->assertSame(1, KpiResultSubmission::count());

        $this->actingAs($this->fede)->post(route('cascadeo.validations.decide'), ['validar' => KpiResultSubmission::pluck('id')->all()])
            ->assertSessionHas('capture_errors');
        $this->assertNull($this->stored($this->supA, 'accidentes'));
    }

    public function test_a_person_without_node_captures_what_the_command_allows(): void
    {
        $rh = $this->user('kpi', null);

        $this->artisan('cascadeo:permisos', ['accion' => 'agregar', '--correo' => $rh->email, '--kpi' => ['rotacion_personal', 'cobertura_posiciones']])
            ->assertSuccessful();

        $capturable = app(CaptureRights::class)->capturable($rh);
        $this->assertSame([$this->dir->id], $capturable->keys()->all());
        $this->assertEqualsCanonicalizing(['rotacion_personal', 'cobertura_posiciones'], $capturable[$this->dir->id]['kpis']->pluck('definition.key')->all());

        // Sin nodo propio: el inicio del Cascadeo lo lleva a su captura
        $this->actingAs($rh)->get(route('cascadeo.index'))->assertRedirect(route('cascadeo.submissions.index'));

        $this->artisan('cascadeo:permisos', ['accion' => 'listar'])->expectsOutputToContain('rotacion_personal')->assertSuccessful();
        $this->artisan('cascadeo:permisos', ['accion' => 'quitar', '--correo' => $rh->email, '--kpi' => ['rotacion_personal', 'cobertura_posiciones']]);
        $this->assertTrue(app(CaptureRights::class)->capturable($rh)->isEmpty());
    }
}
