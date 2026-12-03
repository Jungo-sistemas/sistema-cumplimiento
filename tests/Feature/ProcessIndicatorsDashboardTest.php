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
use Tests\TestCase;

/**
 * Indicadores de procesos: etapas (liberado, flujo, revisión; en pausa y sin iniciar no se cuentan
 * y los obsoletos no entran), pendientes por autorizar con el plazo, por empresa y abiertos por persona.
 */
class ProcessIndicatorsDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;
    private Company $alcom;
    private Company $biomex;
    private User $admin;
    private User $gerente;
    private User $anna;
    private ProcessType $type;

    protected function setUp(): void
    {
        parent::setUp();
        config(['procesos.plazo_autorizacion_dias' => 14]);

        $this->group  = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->alcom  = Company::create(['name' => 'ALCOM', 'group_id' => $this->group->id, 'show_in_processes' => true]);
        $this->biomex = Company::create(['name' => 'BIOMEX', 'group_id' => $this->group->id, 'show_in_processes' => true]);
        $this->admin  = User::factory()->create([
            'name' => 'Laura Admin', 'group_id' => $this->group->id, 'scope_level' => 'group', 'status' => 'active',
            'role_id' => Role::create(['name' => 'Administrador', 'slug' => 'admin'])->id,
        ]);
        $operative     = Role::create(['name' => 'Operativo', 'slug' => 'operative'])->id;
        $this->gerente = User::factory()->create(['name' => 'Gerardo López', 'group_id' => $this->group->id, 'status' => 'active', 'role_id' => $operative]);
        $this->anna    = User::factory()->create(['name' => 'Anna Regina', 'group_id' => $this->group->id, 'status' => 'active', 'role_id' => $operative]);
        $this->type    = ProcessType::create(['group_id' => $this->group->id, 'name' => 'Operaciones', 'is_active' => true]);
    }

    private function regulation(string $code, Company $company, array $attributes = [], bool $withVersion = true): Regulation
    {
        $regulation = Regulation::create($attributes + [
            'group_id' => $this->group->id, 'company_id' => $company->id, 'process_type_id' => $this->type->id,
            'code' => $code, 'name' => "PROCESO {$code}", 'is_active' => true, 'approval_status' => 'approved',
            'created_by' => $this->admin->id,
        ]);
        if ($withVersion) {
            RegulationVersion::create([
                'regulation_id' => $regulation->id, 'version_number' => 1, 'is_current' => true,
                'file_path' => 'regulations/test/fake.docx', 'original_name' => 'fake.docx', 'disk' => 'private',
                'issued_at' => now()->toDateString(),
            ]);
        }

        return $regulation;
    }

    private function inFlow(string $code, Company $company, int $days): Regulation
    {
        $regulation = $this->regulation($code, $company, ['approval_status' => 'pending_authorization']);
        $regulation->responsables()->attach($this->anna->id);
        $position = JobPosition::firstOrCreate(
            ['group_id' => $this->group->id, 'slug' => 'gerente'],
            ['name' => 'Gerente', 'sort_order' => 3, 'is_active' => true]
        );
        $approval = RegulationApproval::create([
            'regulation_id' => $regulation->id, 'step_number' => 1, 'job_position_id' => $position->id, 'user_id' => $this->gerente->id,
            'requires_all' => false, 'status' => 'pending', 'sequence_order' => 1,
        ]);
        $approval->forceFill(['created_at' => now()->subDays($days)])->saveQuietly();

        return $regulation;
    }

    public function test_cuenta_las_etapas_y_los_fuera_de_plazo(): void
    {
        $this->regulation('P-ALC-001', $this->alcom);                                         // liberado
        $this->inFlow('P-ALC-002', $this->alcom, 30);                                          // flujo, fuera de plazo
        $this->inFlow('P-BIO-003', $this->biomex, 3);                                          // flujo, en plazo
        $this->regulation('P-ALC-004', $this->alcom, ['approval_status' => 'rejected']);       // revisión
        $this->regulation('P-ALC-005', $this->alcom, ['obsoleted_at' => now()]);               // obsoleto: no entra
        $this->regulation('REG-006', $this->alcom, ['approval_status' => 'outdated']);         // en pausa
        $this->regulation('P-ALC-007', $this->alcom, ['approval_status' => null], false);      // sin iniciar
        $this->regulation('F-ALC-008', $this->alcom, ['is_annex' => true]);                    // anexo: no cuenta

        $this->actingAs($this->admin)->get(route('processes.dashboard'))
            ->assertOk()
            ->assertViewHas('counts', fn ($c) => $c->all() === ['liberado' => 1, 'flujo' => 2, 'revision' => 1, 'pausa' => 1, 'sin_iniciar' => 1])
            ->assertViewHas('tracked', 4)
            ->assertViewHas('universe', 6)
            ->assertDontSee('dados de baja')->assertDontSee('obsoletos ·')
            ->assertViewHas('overdue', 1)
            ->assertSee('1 fuera de plazo')
            ->assertSeeInOrder(['P-ALC-002', 'Gerardo López', '+16 días', 'P-BIO-003', 'En plazo'])
            ->assertSee('Seguimiento: Anna Regina')
            ->assertViewHas('byCompany', fn ($rows) => $rows->firstWhere('name', 'ALCOM')['total'] === 5
                && $rows->firstWhere('name', 'ALCOM')['liberado'] === 1
                && $rows->firstWhere('name', 'ALCOM')['curso'] === 2
                && $rows->firstWhere('name', 'BIOMEX')['total'] === 1);
    }

    public function test_abiertos_por_persona_usa_a_quien_autoriza_o_a_quien_da_seguimiento(): void
    {
        $this->inFlow('P-ALC-002', $this->alcom, 70);
        $this->inFlow('P-BIO-003', $this->biomex, 10);
        $rejected = $this->regulation('P-ALC-004', $this->alcom, ['approval_status' => 'rejected']);
        $rejected->responsables()->attach($this->anna->id);

        $this->actingAs($this->admin)->get(route('processes.dashboard'))
            ->assertViewHas('byPerson', function ($people) {
                $gerente = $people->firstWhere('name', 'Gerardo López');
                $anna = $people->firstWhere('name', 'Anna Regina');

                return $gerente['count'] === 2 && $gerente['max'] === 70 && $gerente['red'] === 1 && $gerente['green'] === 1
                    && $anna['count'] === 1 && $anna['docs'][0]['code'] === 'P-ALC-004';
            });
    }

    public function test_filtros_por_empresa_persona_y_procedimiento(): void
    {
        $this->regulation('P-ALC-001', $this->alcom);
        $this->inFlow('P-BIO-003', $this->biomex, 3);

        $this->actingAs($this->admin)->get(route('processes.dashboard', ['company_id' => $this->biomex->id]))
            ->assertViewHas('universe', 1)
            // La gráfica por empresa sigue mostrando todas para poder cambiar de empresa.
            ->assertViewHas('byCompany', fn ($rows) => $rows->firstWhere('name', 'ALCOM')['total'] === 1);

        $this->actingAs($this->admin)->get(route('processes.dashboard', ['persona' => $this->gerente->id]))
            ->assertViewHas('universe', 1)
            ->assertSee('P-BIO-003');

        $this->actingAs($this->admin)->get(route('processes.dashboard', ['q' => 'alc-001']))
            ->assertViewHas('universe', 1)
            ->assertViewHas('counts', fn ($c) => $c['liberado'] === 1);
    }
}
