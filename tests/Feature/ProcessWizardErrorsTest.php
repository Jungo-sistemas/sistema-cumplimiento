<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Group;
use App\Models\ProcessType;
use App\Models\Regulation;
use App\Models\Role;
use App\Models\User;
use App\Services\AiProcedureGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Si el servidor rechaza el wizard (p. ej. un texto largo), la página debe decir por qué — antes
 * regresaba con el formulario lleno y sin ningún mensaje, como si no hubiera pasado nada.
 */
class ProcessWizardErrorsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Regulation $regulation;
    private ProcessType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $group = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $company = Company::create(['name' => 'SAVSA', 'group_id' => $group->id, 'show_in_processes' => true]);
        $this->admin = User::factory()->create([
            'group_id' => $group->id, 'scope_level' => 'group', 'status' => 'active',
            'role_id' => Role::create(['name' => 'Administrador', 'slug' => 'admin'])->id,
        ]);
        $this->type = ProcessType::create(['group_id' => $group->id, 'name' => 'OPERACIONES', 'is_active' => true]);
        $this->regulation = Regulation::create([
            'group_id' => $group->id, 'company_id' => $company->id, 'process_type_id' => $this->type->id,
            'code' => 'P-SAV-001', 'name' => 'GESTION DEL CAMBIO', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        $fields = array_fill_keys(AiProcedureGenerationService::DETAIL_FIELDS, 'Texto');

        return $overrides + $fields + [
            'process_type_id' => $this->type->id, 'document_type' => 'Procedimiento', 'nombre' => 'GESTION DEL CAMBIO',
            'codigo' => 'P-SAV-001', 'quien_elabora' => 'Ana', 'quien_aprueba' => 'Beto',
            'fecha_vigencia' => '2026-12-01', 'motivo_creacion' => 'Actualización',
        ];
    }

    public function test_un_error_de_validacion_se_muestra_en_el_wizard_de_edicion(): void
    {
        $this->actingAs($this->admin)
            ->from(route('processes.edit', $this->regulation))
            ->post(route('processes.preview.generateEdit', $this->regulation), $this->payload(['meta_valor' => str_repeat('x', 2100)]))
            ->assertRedirect(route('processes.edit', $this->regulation))
            ->assertSessionHasErrors('meta_valor');

        $this->actingAs($this->admin)->get(route('processes.edit', $this->regulation))
            ->assertOk()
            ->assertSee('No se generó el documento')
            ->assertSee('meta_valor', false);
    }

    public function test_los_campos_de_una_linea_aceptan_mas_de_255_caracteres(): void
    {
        $this->mock(AiProcedureGenerationService::class)
            ->shouldReceive('generate')->once()
            ->andReturn(['details' => [], 'documento' => [], 'documento_html' => '<p>x</p>']);

        $this->actingAs($this->admin)
            ->post(route('processes.preview.generateEdit', $this->regulation), $this->payload(['areas_roles_mapa' => str_repeat('Área, ', 80)]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('processes.preview.show'));
    }
}
