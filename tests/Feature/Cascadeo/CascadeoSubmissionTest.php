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

    public function test_direction_captures_new_customers_and_sla_and_it_counts_at_once(): void
    {
        // Dirección: ATQs/EC nuevos en su nodo y SLA en su rama (27 nov); accidentes no
        $capturable = app(CaptureRights::class)->capturable($this->fede);
        $this->assertEqualsCanonicalizing(['atq_nuevos', 'ec_nuevas'], $capturable[$this->dir->id]['kpis']->pluck('definition.key')->all());
        $this->assertEqualsCanonicalizing(['sla_surtido'], $capturable[$this->supA->id]['kpis']->pluck('definition.key')->all());
        $this->assertNotContains('sla_surtido', $capturable[$this->dir->id]['kpis']->pluck('definition.key')->all());

        $this->actingAs($this->fede)->get(route('cascadeo.submissions.index', ['periodo' => '2026-10']))
            ->assertOk()->assertSee('cuenta en la boleta de inmediato')->assertSee('Guardar');

        // Lo que captura quien valida esa rama se guarda ya validado, a su nombre
        $this->actingAs($this->fede)->post(route('cascadeo.submissions.store', ['periodo' => '2026-10']), ['values' => [
            $this->dir->id  => [$this->def('atq_nuevos') => '44'],
            $this->supA->id => [$this->def('sla_surtido') => '96.5', $this->def('accidentes') => '5'],   // accidentes no le toca
        ]])->assertSessionHas('success', 'Se guardaron 2 valores: ya cuentan en la boleta.');

        $this->assertSame(44.0, $this->stored($this->dir, 'atq_nuevos'));
        $this->assertSame(96.5, $this->stored($this->supA, 'sla_surtido'));
        $this->assertNull($this->stored($this->supA, 'accidentes'));
        $this->assertSame(0, KpiResultSubmission::where('status', 'pendiente')->count());
        $this->assertSame($this->fede->id, KpiResultSubmission::where('status', 'validado')->value('reviewed_by'));

        // El gerente de zona sigue mandando a validar
        $this->actingAs($this->gerente)->get(route('cascadeo.submissions.index', ['periodo' => '2026-10']))
            ->assertSee('Mandar a validar')->assertDontSee('SLA');
    }

    public function test_link_command_names_direction_and_vacancies(): void
    {
        $centro = $this->node($this->dir, OrgNode::KIND_REGION, 'Región CENTRO', '06-CENTRO-2');
        $admin  = $this->node($this->dir, OrgNode::KIND_REGION, 'Región Administracion', '06-ADMINISTRACION');
        $laredo = $this->node($admin, OrgNode::KIND_ZONA, 'Zona 58 · Laredo', '06-58');

        // Falta alguien: Vacante con su lugar. Sin responsable por estructura: el nombre del nodo.
        $this->assertSame('Vacante Región Centro', \App\Cascadeo\Services\Scorecard::responsibleName($centro));
        $this->assertSame('Vacante Zona Apodaca', \App\Cascadeo\Services\Scorecard::responsibleName(
            $this->node($centro, OrgNode::KIND_ZONA, 'Zona 77 · APODACA', '06-77')));
        $this->assertSame('Región Administracion', \App\Cascadeo\Services\Scorecard::responsibleName($admin));
        $this->assertSame('Zona 58 · Laredo', \App\Cascadeo\Services\Scorecard::responsibleName($laredo));

        // Usuario nuevo: necesita nombre; se crea kpi, solo Objetivos, y se liga
        $this->artisan('cascadeo:ligar', ['correo' => 'nueva.dir@example.com', 'nodo' => '06'])->assertFailed();
        $this->artisan('cascadeo:ligar', ['correo' => 'nueva.dir@example.com', 'nodo' => '06', '--nombre' => 'Persona De Prueba'])
            ->expectsOutputToContain('El nodo también tiene a')
            ->assertSuccessful();
        $user = User::where('email', 'nueva.dir@example.com')->first();
        $this->assertSame('kpi', $user->role->slug);
        $this->assertSame(['objetivos'], $user->portal_modules);
        $this->assertTrue($user->orgNodes()->where('cascadeo_org_nodes.id', $this->dir->id)->exists());

        // Existente kpi: le actualiza el nombre; --quitar lo desliga
        $this->artisan('cascadeo:ligar', ['correo' => $this->fede->email, 'nodo' => (string) $this->dir->id, '--nombre' => 'Nombre Real'])->assertSuccessful();
        $this->assertSame('Nombre Real', $this->fede->fresh()->name);
        $this->artisan('cascadeo:ligar', ['correo' => 'nueva.dir@example.com', 'nodo' => '06', '--quitar' => true])->assertSuccessful();
        $this->assertSame('Nombre Real', \App\Cascadeo\Services\Scorecard::responsibleName($this->dir->fresh()));
    }

    public function test_admin_direct_capture_replaces_a_pending_submission(): void
    {
        $this->actingAs($this->gerente)->post(route('cascadeo.submissions.store', ['periodo' => '2026-10']), ['values' => [
            $this->supA->id => [$this->def('accidentes') => '3'],
        ]]);
        $admin = $this->user('admin', null);

        // En Captura de KPIs la celda va marcada y arriba sale el aviso
        $this->actingAs($admin)->get(route('cascadeo.capture.index', ['periodo' => '2026-10', 'empresa' => $this->company->id]))
            ->assertOk()
            ->assertSee('espera validación')
            ->assertSee('Por validar: 3');

        // El admin escribe directo otro valor: manda el suyo y la pendiente se cierra con motivo
        $this->actingAs($admin)->post(route('cascadeo.capture.save'), [
            'periodo' => '2026-10', 'empresa' => $this->company->id,
            'values'  => [$this->supA->id => [$this->def('accidentes') => ['resultado' => '2']]],
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'quedó reemplazada'));

        $submission = KpiResultSubmission::first();
        $this->assertSame('rechazado', $submission->status);
        $this->assertStringContainsString('El admin capturó directo este real: 2', $submission->review_note);
        $this->assertSame(2.0, $this->stored($this->supA, 'accidentes'));
        $this->assertTrue(app(CaptureRights::class)->pendingFor($this->fede)->isEmpty());
    }

    public function test_nodes_in_al_final_go_last_in_tree_and_lists(): void
    {
        // La región de setUp se creó primero; marcada al final, queda detrás de una creada después
        $este = $this->node($this->dir, OrgNode::KIND_REGION, 'Región Este', '06-ESTE');
        $zonaEste = $this->node($este, OrgNode::KIND_ZONA, 'Zona 30', '06-30');
        config(['cascadeo.al_final' => ['06-CENTRO']]);

        $this->assertSame([$este->id, $this->region->id], $this->dir->children()->inTreeOrder()->pluck('id')->all());
        $this->assertSame(1, OrgNode::atEnd($this->supA));   // lo de abajo también
        $this->assertSame(0, OrgNode::atEnd($zonaEste));

        $this->assertSame(['Región Este', 'Región Centro'], $this->fede->cascadeoZoneOptions()->keys()->all());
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
