<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Group;
use App\Models\ProcessType;
use App\Models\Regulation;
use App\Models\RegulationVersion;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Filtro "Estado" de la lista de procedimientos y aviso preventivo de los que vencen en 60 días.
 */
class ProcessStatusFilterTest extends TestCase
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
            'group_id' => $this->group->id, 'scope_level' => 'group', 'status' => 'active',
            'role_id' => Role::create(['name' => 'Administrador', 'slug' => 'admin'])->id,
        ]);
    }

    private function process(string $code, ?string $status, ?string $validUntil): Regulation
    {
        $regulation = Regulation::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'process_type_id' => $this->type->id,
            'code' => $code, 'name' => "PROCESO {$code}", 'is_active' => true, 'approval_status' => $status,
        ]);
        RegulationVersion::create([
            'regulation_id' => $regulation->id, 'version_number' => 1, 'is_current' => true,
            'file_path' => 'regulations/test/fake.docx', 'original_name' => 'fake.docx', 'disk' => 'private',
            'issued_at' => '2026-01-01', 'valid_until' => $validUntil,
        ]);

        return $regulation;
    }

    private function codes(string $estado): array
    {
        return Regulation::where('group_id', $this->group->id)->withStatus($estado)->orderByExpiry()->orderBy('code')->pluck('code')->all();
    }

    public function test_cada_estado_trae_lo_que_le_corresponde(): void
    {
        $this->process('P-LEJOS', 'approved', '2027-12-01');   // vigente
        $this->process('P-40D', 'approved', '2027-01-24');     // por vencer (40 días)
        $this->process('P-10D', 'approved', '2026-12-25');     // por vencer (10 días)
        $this->process('P-60D', 'approved', '2027-02-13');     // por vencer (justo 60 días)
        $this->process('P-VENC', 'approved', '2026-11-30');    // vencido
        $this->process('P-HOY', 'approved', '2026-12-15');     // vence hoy: ya sale vencido, igual que el semáforo
        $this->process('P-REV', 'pending_review', null)->update(['impact_level' => 'bajo']);
        $this->process('P-SIN', null, null);
        $this->process('REG-VIEJO', 'outdated', '2026-12-20'); // desactualizado: no cuenta como por vencer

        // Por vencer: del más próximo al más lejano.
        $this->assertSame(['P-10D', 'P-40D', 'P-60D'], $this->codes('por_vencer'));
        $this->assertSame(['P-VENC', 'P-HOY'], $this->codes('vencido'));
        $this->assertSame(['P-LEJOS'], $this->codes('vigente'));
        $this->assertSame(['P-REV'], $this->codes('en_revision'));
        $this->assertSame(['P-SIN'], $this->codes('sin_flujo'));

        // "En revisión" sin nivel de flujo (regla vieja): en la lista sale con "Asignar flujo",
        // así que cuenta como sin flujo y no como en revisión.
        Regulation::where('code', 'P-REV')->update(['impact_level' => null]);
        $this->assertSame([], $this->codes('en_revision'));
        $this->assertSame(['P-REV', 'P-SIN'], $this->codes('sin_flujo'));
        $this->assertSame(['REG-VIEJO'], $this->codes('desactualizado'));
        $this->assertCount(6, $this->codes('aprobado'));
    }

    public function test_la_lista_filtra_por_estado_y_ordena_por_vencimiento(): void
    {
        $this->process('P-AAA', 'approved', '2027-02-01');  // por vencer, más lejos
        $this->process('P-ZZZ', 'approved', '2026-12-20');  // por vencer, más cerca
        $this->process('P-LEJOS', 'approved', '2027-12-01');

        $response = $this->actingAs($this->admin)
            ->get(route('processes.index', ['company_id' => $this->company->id, 'estado' => 'por_vencer']))
            ->assertOk()
            ->assertSee('del más próximo a vencer')
            ->assertSeeInOrder(['P-ZZZ', 'P-AAA'])
            ->assertDontSee('P-LEJOS');

        // Sin filtro, el aviso preventivo cuenta los que vencen en 60 días y lleva al filtro.
        $this->actingAs($this->admin)
            ->get(route('processes.index', ['company_id' => $this->company->id]))
            ->assertOk()
            ->assertSee('vencen en los próximos 60 días', false)
            ->assertSee('Ver por vencer');
    }

    public function test_desde_las_tarjetas_de_empresas_el_filtro_busca_en_todas(): void
    {
        $this->process('P-ZZZ', 'approved', '2026-12-20');

        $this->actingAs($this->admin)
            ->get(route('processes.index'))
            ->assertOk()
            ->assertSee('Ver por vencer');

        $this->actingAs($this->admin)
            ->get(route('processes.index', ['estado' => 'por_vencer']))
            ->assertOk()
            ->assertSee('P-ZZZ');
    }
}
