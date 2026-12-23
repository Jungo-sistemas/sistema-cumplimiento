<?php

namespace Tests\Feature;

use App\Models\ChecklistSelection;
use App\Models\Company;
use App\Models\Group;
use App\Models\ProcessType;
use App\Models\Regulation;
use App\Models\RegulationVersion;
use App\Services\ChecklistCriteriaSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/** audits:pick-criteria: deja elegidos de una vez los criterios de los procedimientos con más de 50. */
class PickChecklistCriteriaCommandTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;
    private Company $company;
    private ProcessType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group = Group::create(['name' => 'VIGIA', 'slug' => 'vigia', 'is_active' => true]);
        $this->company = Company::create(['name' => 'SAVSA', 'group_id' => $this->group->id]);
        $this->type = ProcessType::create(['group_id' => $this->group->id, 'name' => 'Operaciones', 'is_active' => true]);
    }

    /** Un procedimiento con su versión vigente de $steps pasos ("Paso 1." … en body_html). */
    private function regulation(string $code, int $steps, array $extra = []): Regulation
    {
        $regulation = Regulation::create($extra + [
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'process_type_id' => $this->type->id,
            'code' => $code, 'name' => "Procedimiento {$code}", 'is_active' => true, 'approval_status' => 'approved',
        ]);
        RegulationVersion::create([
            'regulation_id' => $regulation->id, 'version_number' => 1, 'is_current' => true,
            'body_html' => implode('', array_map(fn ($n) => "<p>Paso {$n}. Actividad {$n}</p>", range(1, $steps))),
        ]);

        return $regulation;
    }

    private function fakeAi(int $times): void
    {
        $this->partialMock(ChecklistCriteriaSelector::class, fn (MockInterface $mock) => $mock
            ->shouldAllowMockingProtectedMethods()->shouldReceive('ask')->times($times)
            ->andReturn(array_map('strval', range(1, 50))));
    }

    public function test_simular_lista_los_largos_sin_llamar_a_la_ia(): void
    {
        $this->fakeAi(times: 0);
        $this->regulation('REG-SAV-901', 60);
        $this->regulation('REG-SAV-902', 20);
        $this->regulation('P-SAV-903', 70); // no es REG: no se revisa si no se pide por código
        $this->regulation('REG-SAV-904', 80, ['is_annex' => true]);

        $this->artisan('audits:pick-criteria', ['--simular' => true])
            ->expectsOutput('REG-SAV-901: 60 criterios, falta elegir.')
            ->doesntExpectOutputToContain('REG-SAV-902')
            ->doesntExpectOutputToContain('P-SAV-903')
            ->doesntExpectOutputToContain('REG-SAV-904')
            ->expectsOutput('2 procedimientos revisados, 1 con más de 50 criterios.')
            ->assertSuccessful();
        $this->assertSame(0, ChecklistSelection::count());
    }

    public function test_elige_y_guarda_una_sola_vez_por_version(): void
    {
        $this->fakeAi(times: 1);
        $this->regulation('REG-SAV-901', 60);

        $this->artisan('audits:pick-criteria')
            ->expectsOutput('REG-SAV-901: 60 → 50 criterios, elegidos por la IA y guardados.')
            ->assertSuccessful();
        $this->assertSame(1, ChecklistSelection::count());

        $this->artisan('audits:pick-criteria')
            ->expectsOutput('REG-SAV-901: 60 criterios, ya tiene elección guardada.')
            ->assertSuccessful();
    }

    public function test_solo_los_codigos_pedidos(): void
    {
        $this->fakeAi(times: 1);
        $this->regulation('REG-SAV-901', 60);
        $this->regulation('P-SAV-903', 70);

        $this->artisan('audits:pick-criteria', ['codigos' => ['p-sav-903']])
            ->expectsOutput('P-SAV-903: 70 → 50 criterios, elegidos por la IA y guardados.')
            ->doesntExpectOutputToContain('REG-SAV-901')
            ->assertSuccessful();
    }

    public function test_si_la_ia_falla_lo_dice_y_no_guarda(): void
    {
        $this->partialMock(ChecklistCriteriaSelector::class, fn (MockInterface $mock) => $mock
            ->shouldAllowMockingProtectedMethods()->shouldReceive('ask')->once()->andThrow(new \RuntimeException('Sin saldo')));
        $this->regulation('REG-SAV-901', 60);

        $this->artisan('audits:pick-criteria')
            ->expectsOutput('REG-SAV-901: 60 → 50 criterios, la IA falló (revisa el log); se vuelve a intentar en la siguiente corrida.')
            ->assertSuccessful();
        $this->assertSame(0, ChecklistSelection::count());
    }

    public function test_un_grupo_que_no_existe(): void
    {
        $this->artisan('audits:pick-criteria', ['--grupo' => 'NADA'])
            ->expectsOutput('No existe el grupo NADA.')
            ->assertFailed();
    }
}
