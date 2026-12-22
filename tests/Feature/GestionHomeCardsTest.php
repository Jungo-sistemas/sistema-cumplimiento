<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Group;
use App\Models\JobPosition;
use App\Models\ProcessType;
use App\Models\Regulation;
use App\Models\RegulationApproval;
use App\Models\RegulationVersion;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * JD-1121: «Ver procedimientos» de las tarjetas «Liberados» y «Por vencer» del inicio de Gestión
 * abre la lista filtrada por estado, con los mismos procesos que cuenta la tarjeta.
 */
class GestionHomeCardsTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;
    private Company $company;
    private User $admin;
    private ProcessType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 15, 10, 0));

        $this->group   = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'ALCOM', 'group_id' => $this->group->id, 'show_in_processes' => true]);
        $this->type    = ProcessType::create(['group_id' => $this->group->id, 'name' => 'Operaciones', 'is_active' => true]);
        $this->admin   = User::factory()->create([
            'group_id' => $this->group->id, 'scope_level' => 'group', 'status' => 'active', 'module_access' => 'procesos',
            'role_id' => Role::create(['name' => 'Administrador', 'slug' => 'admin'])->id,
        ]);

        // Hoy es 15/12/2026.
        $this->process('LIB-A', 'approved', '2027-06-30');      // liberado, vence en más de 60 días
        $this->process('LIB-B', 'approved', null);              // liberado, sin fecha de vigencia
        $this->process('LIB-C', 'approved', '2027-01-20');      // liberado y por vencer (36 días: antes no entraba con 30)
        $this->process('VEN-A', 'approved', '2026-12-01');      // aprobado pero vencido: no es liberado
        $this->process('HOY-A', 'approved', '2026-12-15');      // vence hoy: ya es vencido (rojo), no liberado
        $this->process('REV-A', 'pending_review', '2027-01-10'); // por vencer aunque no esté aprobado
        $this->process('DES-A', 'outdated', '2027-01-05');      // desactualizado: no cuenta en ninguna
    }

    private function process(string $code, ?string $status, ?string $validUntil): Regulation
    {
        $regulation = Regulation::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'process_type_id' => $this->type->id,
            'code' => $code, 'name' => "PROCESO {$code}", 'is_active' => true, 'approval_status' => $status,
            'impact_level' => $status === 'pending_review' ? 'bajo' : null,
        ]);
        RegulationVersion::create([
            'regulation_id' => $regulation->id, 'version_number' => 1, 'is_current' => true,
            'file_path' => 'regulations/test/fake.docx', 'original_name' => 'fake.docx', 'disk' => 'private',
            'issued_at' => '2026-01-01', 'valid_until' => $validUntil,
        ]);

        return $regulation;
    }

    /** Códigos que muestra la lista de procesos con ?estado=… */
    private function listCodes(string $estado): array
    {
        return $this->actingAs($this->admin)->get(route('processes.index', ['estado' => $estado]))
            ->assertOk()
            ->viewData('regulations')->pluck('code')->sort()->values()->all();
    }

    public function test_las_tarjetas_cuentan_liberados_y_por_vencer_a_60_dias(): void
    {
        $html = $this->actingAs($this->admin)->get(route('gestion.home'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/>Liberados<\/h2>\s*<div[^>]*>3<\/div>/', $html), 'La tarjeta Liberados debe decir 3.');
        $this->assertSame(1, preg_match('/>Por vencer<\/h2>\s*<div[^>]*>2<\/div>/', $html), 'La tarjeta Por vencer debe decir 2.');
        $this->assertStringContainsString('en los próximos 60 días', $html);
        $this->assertStringNotContainsString('próximos 30 días', $html);
    }

    public function test_ver_procedimientos_abre_la_lista_filtrada_por_estado(): void
    {
        $html = $this->actingAs($this->admin)->get(route('gestion.home'))->getContent();

        $this->assertStringContainsString('href="' . route('processes.index', ['estado' => 'liberado']) . '"', $html);
        $this->assertStringContainsString('href="' . route('processes.index', ['estado' => 'por_vencer']) . '"', $html);
    }

    public function test_la_lista_filtrada_tiene_los_mismos_procesos_que_cuenta_la_tarjeta(): void
    {
        $home = $this->actingAs($this->admin)->get(route('gestion.home'));

        $liberados = $this->listCodes('liberado');
        $porVencer = $this->listCodes('por_vencer');

        $this->assertSame(['LIB-A', 'LIB-B', 'LIB-C'], $liberados);
        $this->assertSame(['LIB-C', 'REV-A'], $porVencer);
        $this->assertSame($home->viewData('released'), count($liberados));
        $this->assertSame($home->viewData('dueSoon'), count($porVencer));
    }

    public function test_el_filtro_estado_ofrece_liberado_y_lo_deja_seleccionado(): void
    {
        $html = $this->actingAs($this->admin)->get(route('processes.index', ['estado' => 'liberado']))->getContent();

        $this->assertSame(1, preg_match('/<option value="liberado"\s+selected[^>]*>Liberado \(aprobado y vigente\)<\/option>/', $html), 'El menú Estado debe tener «Liberado» seleccionado.');
    }

    public function test_requiere_atencion_no_repite_un_proceso_que_ya_sale_como_rechazado_o_por_aprobar(): void
    {
        // Dos por vencer que ya salen arriba en la lista: uno rechazado y uno que le toca aprobar al admin.
        $this->process('RECH-A', 'rejected', '2027-01-12');
        RegulationApproval::create([
            'regulation_id' => Regulation::where('code', 'REV-A')->value('id'), 'step_number' => 1, 'user_id' => $this->admin->id,
            'job_position_id' => JobPosition::create(['group_id' => $this->group->id, 'slug' => 'lider', 'name' => 'Líder'])->id,
            'requires_all' => true, 'status' => 'pending',
        ]);

        $home   = $this->actingAs($this->admin)->get(route('gestion.home'))->assertOk();
        $states = $home->viewData('attention')->groupBy('name')->map(fn ($items) => $items->pluck('state')->all());

        $this->assertSame(['Rechazado, por corregir'], $states['PROCESO RECH-A']);
        $this->assertSame(['Te toca aprobar'], $states['PROCESO REV-A']);
        $this->assertSame(['Vence el 20/01/2027'], $states['PROCESO LIB-C']);
        $this->assertSame(3, $home->viewData('dueSoon'), 'La tarjeta Por vencer sigue contando los tres.');
    }
}
