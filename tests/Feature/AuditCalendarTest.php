<?php

namespace Tests\Feature;

use App\Models\Audit;
use App\Models\Company;
use App\Models\Group;
use App\Models\ProcessType;
use App\Models\Regulation;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditCalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Calendario de auditorías: periodicidad por impacto (alto 3 meses, medio 6, bajo 12) y la regla
 * de proceso nuevo (primera auditoría a los 3 meses de creado, sin importar el impacto).
 */
class AuditCalendarTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;
    private Company $company;
    private ProcessType $type;
    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 4, 10, 0));

        $this->group = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'ALCOM', 'group_id' => $this->group->id]);
        $this->type = ProcessType::create(['group_id' => $this->group->id, 'name' => 'Operaciones', 'is_active' => true]);
        $this->auditor = User::factory()->create([
            'name' => 'Daniel Ruiz', 'group_id' => $this->group->id, 'company_id' => $this->company->id,
            'scope_level' => 'group', 'status' => 'active',
            'role_id' => Role::firstOrCreate(['slug' => 'auditor'], ['name' => 'Auditor'])->id,
        ]);
    }

    private function process(string $code, ?string $impact, string $createdAt): Regulation
    {
        $regulation = Regulation::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'process_type_id' => $this->type->id,
            'code' => $code, 'name' => "Proceso {$code}", 'is_active' => true, 'approval_status' => 'approved',
            'evaluation_impact' => $impact,
        ]);
        $regulation->forceFill(['created_at' => $createdAt])->saveQuietly();

        return $regulation->fresh();
    }

    private function completedAudit(Regulation $regulation, string $completedAt): void
    {
        Audit::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'regulation_id' => $regulation->id,
            'auditor_id' => $this->auditor->id, 'planned_for' => '2026-01-01', 'status' => Audit::STATUS_COMPLETED,
            'completed_at' => $completedAt,
        ]);
    }

    private function rows()
    {
        $months = collect(range(0, 11))->map(fn ($i) => Carbon::create(2026, 12, 1)->addMonthsNoOverflow($i));

        return app(AuditCalendarService::class)
            ->rows(Regulation::orderBy('code')->get(), $months, Carbon::create(2026, 12, 4))
            ->keyBy(fn ($r) => $r->regulation->code);
    }

    public function test_un_proceso_nuevo_toca_a_los_tres_meses_sin_importar_el_impacto(): void
    {
        $this->process('P-ALC-001', 'bajo', '2026-11-10');
        $this->process('P-ALC-002', 'alto', '2026-11-10');
        $this->process('P-ALC-003', null, '2026-11-10');

        $rows = $this->rows();

        foreach (['P-ALC-001', 'P-ALC-002', 'P-ALC-003'] as $code) {
            $this->assertTrue($rows[$code]->isNew);
            $this->assertSame('2027-02-10', $rows[$code]->nextDue->toDateString(), $code);
            $this->assertSame(AuditCalendarService::STATUS_ON_TIME, $rows[$code]->status);
        }
    }

    public function test_ya_auditado_sigue_la_periodicidad_de_su_impacto(): void
    {
        foreach (['alto' => '2027-01-15', 'medio' => '2027-04-15', 'bajo' => '2027-10-15'] as $impact => $expected) {
            $regulation = $this->process('P-' . strtoupper($impact), $impact, '2026-01-01');
            $this->completedAudit($regulation, '2026-10-15 11:00:00');
        }

        $rows = $this->rows();

        $this->assertSame('2027-01-15', $rows['P-ALTO']->nextDue->toDateString());
        $this->assertSame('2027-04-15', $rows['P-MEDIO']->nextDue->toDateString());
        $this->assertSame('2027-10-15', $rows['P-BAJO']->nextDue->toDateString());
        $this->assertFalse($rows['P-ALTO']->isNew);

        // Alto: le toca cada 3 meses dentro de la franja de 12 meses.
        $this->assertSame(['2027-01', '2027-04', '2027-07', '2027-10'], $rows['P-ALTO']->dueMonths);
        $this->assertSame(['2027-10'], $rows['P-BAJO']->dueMonths);
    }

    public function test_vencida_este_mes_programada_y_sin_impacto(): void
    {
        $this->process('P-VENC', 'medio', '2026-08-01');           // nuevo: tocaba el 1-nov
        $this->process('P-MES', 'bajo', '2026-09-20');             // nuevo: toca el 20-dic
        $prog = $this->process('P-PROG', 'alto', '2026-08-01');    // vencido, pero ya programado
        Audit::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'regulation_id' => $prog->id,
            'auditor_id' => $this->auditor->id, 'planned_for' => '2026-12-01', 'scheduled_at' => '2026-12-15 10:00:00',
            'status' => Audit::STATUS_PLANNED,
        ]);
        $sin = $this->process('P-SIN', null, '2026-01-01');
        $this->completedAudit($sin, '2026-06-01 10:00:00');

        $rows = $this->rows();

        $this->assertSame(AuditCalendarService::STATUS_OVERDUE, $rows['P-VENC']->status);
        $this->assertSame('2026-12', $rows['P-VENC']->dueMonths[0]); // pendiente desde este mes
        $this->assertSame(AuditCalendarService::STATUS_THIS_MONTH, $rows['P-MES']->status);
        $this->assertSame(AuditCalendarService::STATUS_SCHEDULED, $rows['P-PROG']->status);
        $this->assertSame(AuditCalendarService::STATUS_NO_IMPACT, $rows['P-SIN']->status);
        $this->assertNull($rows['P-SIN']->nextDue);
    }

    private function userWithRole(string $name, string $slug): User
    {
        return User::factory()->create([
            'name' => $name, 'group_id' => $this->group->id, 'company_id' => $this->company->id,
            'scope_level' => 'group', 'status' => 'active',
            'role_id' => Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)])->id,
        ]);
    }

    public function test_solo_el_admin_ve_el_calendario(): void
    {
        $operativo = $this->userWithRole('Olga Operativa', 'operative');

        $this->actingAs($this->auditor)->get(route('auditorias.calendar'))->assertForbidden();
        $this->actingAs($operativo)->get(route('auditorias.calendar'))->assertForbidden();
        $this->actingAs($operativo)->get(route('auditorias.audits.index'))->assertForbidden();

        $this->actingAs($this->auditor)->get(route('auditorias.audits.index'))
            ->assertOk()
            ->assertDontSee(route('auditorias.calendar'));
    }

    public function test_el_admin_ve_como_va_cada_auditor(): void
    {
        $admin = $this->userWithRole('Laura Admin', 'admin');
        $otro = $this->userWithRole('Beatriz Auditora', 'auditor');

        // Daniel: un proceso alto auditado hace 2 meses (le tocan 4 en 12 meses, lleva 1).
        $alto = $this->process('P-ALTO', 'alto', '2026-01-01');
        $this->completedAudit($alto, '2026-10-15 11:00:00');
        // Beatriz: un proceso nuevo vencido, ya programado con ella.
        $prog = $this->process('P-PROG', 'medio', '2026-08-01');
        Audit::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'regulation_id' => $prog->id,
            'auditor_id' => $otro->id, 'planned_for' => '2026-12-01', 'scheduled_at' => '2026-12-15 10:00:00',
            'status' => Audit::STATUS_PLANNED,
        ]);
        // Nadie: proceso nuevo sin auditor.
        $this->process('P-NUEVO', 'bajo', '2026-11-20');

        $byAuditor = app(AuditCalendarService::class)
            ->byAuditor($this->rows()->values(), User::whereIn('id', [$this->auditor->id, $otro->id])->get())
            ->keyBy('name');

        $this->assertSame(1, $byAuditor['Daniel Ruiz']->processes);
        $this->assertSame(4, $byAuditor['Daniel Ruiz']->expected);
        $this->assertSame(1, $byAuditor['Daniel Ruiz']->done);
        $this->assertSame(1, $byAuditor['Beatriz Auditora']->scheduled);
        $this->assertSame(1, $byAuditor['Sin auditor']->processes);

        $this->actingAs($admin)->get(route('auditorias.calendar', ['auditor' => $otro->id]))
            ->assertOk()
            ->assertSee('Por auditor')
            ->assertSee('P-PROG ·', false)
            ->assertDontSee('P-ALTO ·', false);

        $this->actingAs($admin)->get(route('auditorias.calendar', ['auditor' => 'sin']))
            ->assertOk()
            ->assertSee('P-NUEVO ·', false)
            ->assertDontSee('P-PROG ·', false);

        // En la lista de Auditorías el admin también filtra por auditor.
        $this->actingAs($admin)->get(route('auditorias.audits.index', ['auditor' => $this->auditor->id]))
            ->assertOk()
            ->assertDontSee('P-PROG · Proceso P-PROG', false);
        $this->actingAs($admin)->get(route('auditorias.audits.index', ['auditor' => $otro->id]))
            ->assertOk()
            ->assertSee('P-PROG · Proceso P-PROG', false);
    }

    public function test_la_pantalla_muestra_solo_procesos_auditables(): void
    {
        $this->process('P-ALC-010', 'alto', '2026-11-10');
        $this->process('REG-ALC-010', 'alto', '2026-11-10');
        $admin = $this->userWithRole('Laura Admin', 'admin');

        $this->actingAs($admin)
            ->get(route('auditorias.calendar'))
            ->assertOk()
            ->assertSee('Calendario de auditorías')
            ->assertSee('P-ALC-010')
            ->assertDontSee('REG-ALC-010')
            ->assertSee('Nuevo')
            ->assertSee('Cada 3 meses');

        $this->actingAs($admin)
            ->get(route('auditorias.calendar', ['impacto' => 'bajo']))
            ->assertOk()
            ->assertDontSee('P-ALC-010 ·', false);
    }

    public function test_en_tablet_la_columna_procedimiento_queda_fija_y_por_auditor_cabe(): void
    {
        $this->process('P-ALC-010', 'alto', '2026-11-10');
        $admin = $this->userWithRole('Laura Admin', 'admin');

        $html = $this->actingAs($admin)->get(route('auditorias.calendar'))->assertOk()->getContent();
        // Los 12 meses se deslizan a lo ancho, pero la columna Procedimiento se queda fija a la izquierda.
        $this->assertStringContainsString('<th class="sticky left-0 z-10 bg-gray-50', $html);
        $this->assertSame(1, preg_match_all('/<td class="sticky left-0 z-10 [^"]*">\s*<a [^>]*>P-ALC-010 ·/u', $html), 'La celda del procedimiento debe quedarse fija.');
        // "Por auditor": debajo de 640 px (sm) cada auditor es una tarjeta con sus números etiquetados.
        $this->assertMatchesRegularExpression('/<tr class="grid grid-cols-3 [^"]*sm:table-row/', $html);
        $this->assertStringContainsString('sm:hidden">Programadas</span>', $html);
    }
}
