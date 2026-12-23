<?php

namespace Tests\Feature;

use App\Models\Audit;
use App\Models\ChecklistSelection;
use App\Models\Company;
use App\Models\Group;
use App\Models\ProcessType;
use App\Models\Regulation;
use App\Models\RegulationVersion;
use App\Models\Role;
use App\Models\User;
use App\Services\ChecklistCriteriaSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Procedimientos con más de 50 criterios (REG- largos): los NCM entran siempre, la IA elige el resto
 * y la elección se guarda por versión. La IA nunca se llama de verdad: se reemplaza ask().
 */
class ChecklistCriteriaSelectorTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;
    private Company $company;
    private Regulation $regulation;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('private');
        $this->travelTo(Carbon::create(2026, 12, 22, 10, 0));

        $this->group = Group::create(['name' => 'VIGIA', 'slug' => 'vigia', 'is_active' => true]);
        $this->company = Company::create(['name' => 'SAVSA', 'group_id' => $this->group->id]);
        $type = ProcessType::create(['group_id' => $this->group->id, 'name' => 'Operaciones', 'is_active' => true]);
        $this->regulation = Regulation::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'process_type_id' => $type->id,
            'code' => 'REG-SAV-900', 'name' => 'Operación del almacén', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    /** Versión vigente; con $steps > 0 trae body_html con "Paso 1." … "Paso N.". */
    private function version(int $steps = 0): RegulationVersion
    {
        $html = implode('', array_map(fn ($n) => "<p>Paso {$n}. Actividad {$n}</p>", $steps ? range(1, $steps) : []));

        return RegulationVersion::create([
            'regulation_id' => $this->regulation->id, 'version_number' => 1, 'is_current' => true, 'body_html' => $html,
        ]);
    }

    /** Pasos como los del lector REG: "a.1" … "a.N"; los números de $ncm traen la marca NCM. */
    private static function steps(int $count, array $ncm = [], string $title = 'Punto'): array
    {
        return array_map(fn ($n) => [
            'numero' => "a.{$n}", 'titulo' => "{$title} {$n}", 'parte_de' => 'a) Almacén', 'ncm' => in_array($n, $ncm, true),
        ], range(1, $count));
    }

    private static function numeros(array $steps): array
    {
        return array_column($steps, 'numero');
    }

    /** Reemplaza la llamada a la IA: $answer es lo que "contesta", una excepción si falla o una función que contesta. */
    private function fakeAi(array|\Throwable|\Closure $answer, int $times = 1, ?\Closure $check = null): void
    {
        $this->partialMock(ChecklistCriteriaSelector::class, function (MockInterface $mock) use ($answer, $times, $check) {
            $expectation = $mock->shouldAllowMockingProtectedMethods()->shouldReceive('ask')->times($times);
            if ($check) {
                $expectation->withArgs($check);
            }
            match (true) {
                $answer instanceof \Throwable => $expectation->andThrow($answer),
                $answer instanceof \Closure => $expectation->andReturnUsing($answer),
                default => $expectation->andReturn($answer),
            };
        });
    }

    public function test_con_50_criterios_o_menos_no_se_llama_a_la_ia(): void
    {
        $this->fakeAi([], times: 0);
        $steps = self::steps(50);

        $this->assertSame($steps, app(ChecklistCriteriaSelector::class)->select($this->version(), $steps));
        $this->assertSame(0, ChecklistSelection::count());
    }

    public function test_los_ncm_siempre_entran_y_la_ia_elige_el_resto_hasta_50(): void
    {
        // 60 puntos, 3 con NCM (a.58 a a.60): la IA recibe los otros 57 y elige 47.
        $steps = self::steps(60, ncm: [58, 59, 60]);
        $this->fakeAi(array_map(fn ($n) => "a.{$n}", range(57, 11)), check: function ($version, $candidates, $count) {
            return count($candidates) === 57 && $count === 47
                && ! in_array('a.58', array_column($candidates, 'numero'), true);
        });
        $version = $this->version();

        $kept = app(ChecklistCriteriaSelector::class)->select($version, $steps);

        // En el orden del documento (no en el que contestó la IA), con los NCM al final como en el documento.
        $expected = array_map(fn ($n) => "a.{$n}", range(11, 60));
        $this->assertSame($expected, self::numeros($kept));
        $saved = ChecklistSelection::sole();
        $this->assertSame($version->id, $saved->regulation_version_id);
        $this->assertEqualsCanonicalizing($expected, $saved->numeros);
        $this->assertSame(config('services.anthropic.model'), $saved->model);
    }

    public function test_la_eleccion_se_guarda_por_version_y_se_repite_si_cambia_la_lista(): void
    {
        $this->fakeAi(array_map(fn ($n) => "a.{$n}", range(1, 50)), times: 3);
        $version = $this->version();
        $selector = app(ChecklistCriteriaSelector::class);

        $first = $selector->select($version, self::steps(70));
        $this->assertSame($first, $selector->select($version, self::steps(70)), 'La segunda vez sale de lo guardado, sin IA');

        // El lector cambió y la lista ya no es la misma: se vuelve a elegir (segunda llamada) y se reemplaza.
        $selector->select($version, self::steps(70, title: 'Punto corregido'));
        $this->assertSame(1, ChecklistSelection::count());
        $this->assertSame(ChecklistCriteriaSelector::hash(self::steps(70, title: 'Punto corregido')), ChecklistSelection::sole()->steps_hash);

        // Mismos títulos, pero el lector ahora marca un NCM más: también se vuelve a elegir (tercera llamada).
        $selector->select($version, self::steps(70, ncm: [5], title: 'Punto corregido'));
        $this->assertSame(ChecklistCriteriaSelector::hash(self::steps(70, ncm: [5], title: 'Punto corregido')), ChecklistSelection::sole()->steps_hash);
    }

    public function test_solo_cuentan_numeros_de_la_lista_y_si_faltan_se_completa_en_orden(): void
    {
        // De 49 pedidos, 30 sirven (a.31 a a.60); también contesta uno que no existe, uno NCM, uno repetido y uno que no es texto.
        $this->fakeAi(array_merge(['a.99', 'a.1', 'a.31', ['x']], array_map(fn ($n) => "a.{$n}", range(31, 60))));
        $steps = self::steps(60, ncm: [1]);

        $kept = app(ChecklistCriteriaSelector::class)->select($this->version(), $steps);

        // a.1 (NCM), los 30 de la IA y los primeros del documento hasta completar 50 (a.2 a a.20).
        $expected = array_merge(array_map(fn ($n) => "a.{$n}", range(1, 20)), array_map(fn ($n) => "a.{$n}", range(31, 60)));
        $this->assertSame($expected, self::numeros($kept));
        $this->assertEqualsCanonicalizing($expected, ChecklistSelection::sole()->numeros);
    }

    public function test_si_la_ia_falla_quedan_los_ncm_y_el_orden_del_documento_sin_guardar(): void
    {
        $this->fakeAi(new RuntimeException('Sin conexión'), times: 2);
        $version = $this->version();
        $steps = self::steps(60, ncm: [55, 60]);
        $selector = app(ChecklistCriteriaSelector::class);

        $kept = $selector->select($version, $steps);

        $this->assertSame(array_merge(array_map(fn ($n) => "a.{$n}", range(1, 48)), ['a.55', 'a.60']), self::numeros($kept));
        $this->assertSame(0, ChecklistSelection::count());

        // No se guardó: la siguiente vez vuelve a intentar con la IA (segunda llamada).
        $selector->select($version, $steps);
    }

    public function test_una_respuesta_con_menos_de_la_mitad_de_numeros_validos_cuenta_como_falla(): void
    {
        // Pide 50 y solo 24 están escritos como en la lista (el resto en mayúsculas o inventados): no se guarda.
        $this->fakeAi(array_merge(array_map(fn ($n) => "a.{$n}", range(27, 50)), array_map(fn ($n) => "A.{$n}", range(1, 26)), ['b.1']));
        $steps = self::steps(55);

        $kept = app(ChecklistCriteriaSelector::class)->select($this->version(), $steps);

        $this->assertSame(array_map(fn ($n) => "a.{$n}", range(1, 50)), self::numeros($kept));
        $this->assertSame(0, ChecklistSelection::count());
    }

    public function test_el_checklist_lleva_los_50_elegidos_y_la_vista_previa_no_repite_la_llamada(): void
    {
        // Procedimiento con 60 pasos (body_html con "Paso N."); la IA elige del 11 al 60.
        $this->fakeAi(array_map(fn ($n) => (string) $n, range(60, 11)));
        $this->version(60);
        $auditor = User::factory()->create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'scope_level' => 'group', 'status' => 'active',
            'role_id' => Role::firstOrCreate(['slug' => 'auditor'], ['name' => 'Auditor'])->id,
        ]);
        $audit = Audit::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'regulation_id' => $this->regulation->id,
            'auditor_id' => $auditor->id, 'planned_for' => '2026-12-01', 'scheduled_at' => '2026-12-29 09:00:00',
        ]);

        // Antes del día se ve la vista previa (se arma en cada visita): la IA solo se llama la primera vez.
        $html = $this->actingAs($auditor)->get(route('auditorias.audits.checklist', $audit))->assertOk()->getContent();
        $this->assertTrue(str_contains($html, '. Actividad 11</h3>'), 'La vista previa trae los elegidos');
        $this->assertFalse(str_contains($html, '. Actividad 10</h3>'), 'La vista previa no trae los que no eligió la IA');
        $this->actingAs($auditor)->get(route('auditorias.audits.checklist', $audit))->assertOk();

        // El día de la auditoría se copian: la pregunta fija y los 50 elegidos, en orden.
        $audit->update(['scheduled_at' => '2026-12-22 09:00:00', 'started_at' => '2026-12-22 09:05:00']);
        $this->actingAs($auditor)->get(route('auditorias.audits.checklist', $audit))->assertOk();
        $items = $audit->checklistItems()->orderBy('position')->get();
        $this->assertCount(51, $items);
        $this->assertSame('Actividad 11', $items[1]->text);
        $this->assertSame('Actividad 60', $items[50]->text);
    }

    public function test_la_ia_se_llama_fuera_de_la_transaccion_y_no_se_duplican_los_criterios(): void
    {
        $this->version(60);
        $auditor = User::factory()->create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'scope_level' => 'group', 'status' => 'active',
            'role_id' => Role::firstOrCreate(['slug' => 'auditor'], ['name' => 'Auditor'])->id,
        ]);
        $audit = Audit::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'regulation_id' => $this->regulation->id,
            'auditor_id' => $auditor->id, 'planned_for' => '2026-12-01', 'scheduled_at' => '2026-12-22 09:00:00', 'started_at' => '2026-12-22 09:05:00',
        ]);
        $outside = DB::transactionLevel(); // RefreshDatabase ya abrió una

        // Mientras la IA "piensa", otra visita copia los criterios (aquí, uno solo).
        $this->fakeAi(function () use ($audit, $outside) {
            $this->assertSame($outside, DB::transactionLevel(), 'La IA no debe llamarse dentro de la transacción');
            $audit->checklistItems()->create(['position' => 0, 'source' => 'fija', 'text' => 'Copiado por otra visita']);

            return array_map('strval', range(11, 60));
        });

        $this->actingAs($auditor)->get(route('auditorias.audits.checklist', $audit))->assertOk();

        $this->assertSame(['Copiado por otra visita'], $audit->checklistItems()->pluck('text')->all(), 'No se agregan encima de los que ya copió la otra visita');
    }
}
