<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Group;
use App\Models\InvestmentApprovalStep;
use App\Models\InvestmentEntity;
use App\Models\InvestmentRequest;
use App\Models\InvestmentRequestFile;
use App\Models\Role;
use App\Models\User;
use App\Notifications\InvestmentApprovalRequestedNotification;
use App\Services\InvestmentApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Anexos 8: la lista "Empresa" es la de razones sociales del cliente, cada una con su flujo fijo de
 * aprobación. Al capturar se copia ese flujo y se avisa al primero; cada quien la ve en
 * "Mis aprobaciones de inversión".
 */
class InvestmentApprovalFlowTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;
    private Company $company;
    private InvestmentEntity $entity;
    private User $admin;
    private User $dd;
    private User $cfo;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();

        $this->group   = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->company = Company::create(['name' => 'ALCOM', 'group_id' => $this->group->id]);
        $this->entity  = InvestmentEntity::create([
            'group_id' => $this->group->id, 'company_id' => $this->company->id,
            'holding' => 'Vigia Combustibles', 'name' => 'Alcom', 'sort_order' => 1,
        ]);

        $adminRole = Role::create(['name' => 'Administrador', 'slug' => 'admin']);
        $opRole    = Role::create(['name' => 'Operativo', 'slug' => 'operative']);

        $this->admin = User::factory()->create([
            'name' => 'Laura Admin', 'group_id' => $this->group->id, 'scope_level' => 'group',
            'status' => 'active', 'role_id' => $adminRole->id,
        ]);
        $this->dd = User::factory()->create([
            'name' => 'José Daniel Aguirre Chavarría', 'group_id' => $this->group->id, 'company_id' => $this->company->id,
            'scope_level' => 'company', 'status' => 'active', 'role_id' => $opRole->id,
        ]);
        $this->cfo = User::factory()->create([
            'name' => 'Luvia Hernandez', 'group_id' => $this->group->id, 'company_id' => $this->company->id,
            'scope_level' => 'company', 'status' => 'active', 'role_id' => $opRole->id,
        ]);
    }

    private function flow(array $steps, ?InvestmentEntity $entity = null): void
    {
        foreach (array_values($steps) as $i => [$position, $user]) {
            InvestmentApprovalStep::create([
                'investment_entity_id' => ($entity ?? $this->entity)->id,
                'sequence_order'       => $i + 1,
                'position'             => $position,
                'approver_name'        => $user instanceof User ? $user->name : $user,
                'user_id'              => $user instanceof User ? $user->id : null,
            ]);
        }
    }

    // $file: un archivo o un arreglo de archivos (el formulario manda "files[]"). Sin él, sube "Anexo 8 - Tanque.pdf".
    private function submit(?InvestmentEntity $entity = null, UploadedFile|array|null $file = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->post(route('investment-requests.store'), [
            'entity_id' => ($entity ?? $this->entity)->id,
            'concept'   => 'Compra de tanque',
            'amount'    => '$150,000',
            'files'     => is_array($file) ? $file : [$file ?? UploadedFile::fake()->create('Anexo 8 - Tanque.pdf', 100, 'application/pdf')],
        ]);
    }

    // Un .docx de verdad (por dentro es un ZIP) con sus partes en otro orden que el de Word: así el
    // servidor no lo reconoce como Word, como pasa con muchos archivos en producción.
    private function docxAsZip(string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach (['docProps/app.xml', 'docProps/core.xml', '[Content_Types].xml', '_rels/.rels', 'word/document.xml'] as $part) {
            $zip->addFromString($part, '<x/>');
        }
        $zip->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    public function test_al_capturar_arranca_el_flujo_fijo_de_la_razon_social(): void
    {
        $this->flow([['DD', $this->dd], ['CFO', $this->cfo]]);

        // El modal recibe el flujo de cada razón social para mostrarlo al elegirla.
        $this->actingAs($this->admin)->get(route('investment-requests.index'))
            ->assertOk()->assertSee('José Daniel Aguirre Chavarría', false)->assertDontSee('approver_ids');

        $this->submit()->assertRedirect(route('investment-requests.index'));

        $request = InvestmentRequest::sole();
        $this->assertSame([$this->company->id, $this->entity->id], [$request->company_id, $request->investment_entity_id]);
        $this->assertSame('Alcom', $request->displayCompanyName());
        $this->assertSame(
            [['DD', $this->dd->id, 'pending'], ['CFO', $this->cfo->id, 'waiting']],
            $request->approvals->map(fn ($a) => [$a->position, $a->user_id, $a->status])->all()
        );
        Notification::assertSentTo($this->dd, InvestmentApprovalRequestedNotification::class);
        Notification::assertNotSentTo($this->cfo, InvestmentApprovalRequestedNotification::class);
    }

    public function test_la_lista_es_la_de_razones_sociales_en_su_orden(): void
    {
        // Dos razones sociales de la misma empresa, una sin empresa en el sistema y una oculta.
        $biomex = Company::create(['name' => 'BIOMEX', 'group_id' => $this->group->id]);
        InvestmentEntity::create(['group_id' => $this->group->id, 'company_id' => $biomex->id, 'holding' => 'Biomex', 'name' => 'Parque Estrella', 'sort_order' => 3]);
        InvestmentEntity::create(['group_id' => $this->group->id, 'company_id' => $biomex->id, 'holding' => 'Biomex', 'name' => 'IBPME', 'sort_order' => 4]);
        InvestmentEntity::create(['group_id' => $this->group->id, 'holding' => 'Vigia Combustibles', 'name' => 'Grupo Vigía', 'sort_order' => 2]);
        InvestmentEntity::create(['group_id' => $this->group->id, 'name' => 'Vieja', 'sort_order' => 5, 'is_active' => false]);
        Company::create(['name' => 'CAPITAL HUMANO', 'group_id' => $this->group->id]);

        $entities = $this->actingAs($this->admin)->get(route('investment-requests.index'))
            ->assertOk()->assertDontSee('CAPITAL HUMANO')->viewData('entities');

        $this->assertSame(['Alcom', 'Grupo Vigía', 'Parque Estrella', 'IBPME'], $entities->pluck('name')->all());

        // Quien es de una sola empresa solo ve las razones sociales de esa empresa.
        $entities = $this->actingAs($this->dd)->get(route('investment-requests.index'))->viewData('entities');
        $this->assertSame(['Alcom'], $entities->pluck('name')->all());
    }

    public function test_una_razon_social_sin_empresa_queda_a_nivel_grupo(): void
    {
        $grupo = InvestmentEntity::create(['group_id' => $this->group->id, 'name' => 'Grupo Vigía', 'sort_order' => 2]);
        $this->flow([['CFO', $this->cfo]], $grupo);

        $this->submit($grupo)->assertRedirect(route('investment-requests.index'));

        $request = InvestmentRequest::sole();
        $this->assertNull($request->company_id);
        $this->assertSame('Grupo Vigía', $request->displayCompanyName());
        Notification::assertSentTo($this->cfo, InvestmentApprovalRequestedNotification::class);
    }

    public function test_no_se_puede_capturar_sin_flujo_o_con_personas_sin_usuario(): void
    {
        $this->submit()->assertSessionHasErrorsIn('createInvestmentRequest', 'entity_id');

        $this->flow([['Gerente', 'Vicente Saint Martin Ochoa'], ['DD', $this->dd]]);

        $this->submit()->assertSessionHasErrorsIn('createInvestmentRequest', [
            'entity_id' => 'Falta dar de alta en el sistema a: Vicente Saint Martin Ochoa (Gerente).',
        ]);

        // Ni una razón social que no está en su lista.
        $otherGroup = Group::create(['name' => 'Otro', 'slug' => 'otro', 'is_active' => true]);
        $ajena = InvestmentEntity::create(['group_id' => $otherGroup->id, 'name' => 'Ajena']);
        $this->submit($ajena)->assertSessionHasErrorsIn('createInvestmentRequest', 'entity_id');

        $this->assertSame(0, InvestmentRequest::count());
    }

    public function test_acepta_el_anexo_8_en_word_aunque_el_servidor_no_lo_reconozca(): void
    {
        $this->flow([['DD', $this->dd]]);

        $docx = $this->docxAsZip('Anexo 8 - Tanque.docx');
        $this->assertNotSame('docx', $docx->guessExtension(), 'El .docx de prueba no debe parecer Word.');

        $this->submit(file: $docx)->assertSessionHasNoErrors();
        $this->submit(file: UploadedFile::fake()->create('Anexo 8 - Tanque.doc', 100, 'application/msword'))
            ->assertSessionHasNoErrors();

        // Siguen fuera otro formato de Office y un Word sin "Anexo 8" en el nombre.
        $this->submit(file: UploadedFile::fake()->create('Anexo 8 - Tanque.pptx', 100))
            ->assertSessionHasErrorsIn('createInvestmentRequest', ['files.0' => '"Anexo 8 - Tanque.pptx" debe ser PDF, JPG, PNG, Excel (XLS, XLSX) o Word (DOC, DOCX).']);
        $this->submit(file: UploadedFile::fake()->create('Tanque.docx', 100))
            ->assertSessionHasErrorsIn('createInvestmentRequest', 'files.0');

        $requests = InvestmentRequest::orderBy('id')->get();
        $this->assertSame(['Anexo 8 - Tanque.docx', 'Anexo 8 - Tanque.doc'], $requests->map(fn ($r) => $r->files()->sole()->original_name)->all());

        // El navegador no puede mostrar un Word: hay "Descargar", pero no "Ver".
        foreach ($requests as $request) {
            $file = $request->files()->sole();
            $this->actingAs($this->admin)->get(route('investment-requests.show', $request))
                ->assertOk()
                ->assertSee(route('investment-requests.download', [$request, $file]), false)
                ->assertDontSee(route('investment-requests.preview', [$request, $file]), false);
        }
    }

    public function test_cada_aprobador_ve_su_turno_en_mis_aprobaciones(): void
    {
        $this->flow([['DD', $this->dd], ['CFO', $this->cfo]]);
        $this->submit();
        $request = InvestmentRequest::sole();

        $this->actingAs($this->dd)->get(route('investment-requests.my-approvals'))
            ->assertOk()->assertSee('Compra de tanque')->assertSee('Mis aprobaciones de inversión');
        $this->actingAs($this->cfo)->get(route('investment-requests.my-approvals'))
            ->assertOk()->assertSee('Todo al día');

        // La campana dice de qué tipo es la aprobación.
        $this->actingAs($this->dd)->get(route('investment-requests.my-approvals'))
            ->assertSee('Aprobación de solicitudes de inversión (Anexos 8)')
            ->assertDontSee('Aprobación de procesos');

        $this->actingAs($this->dd)->post(route('investment-requests.approve', $request))->assertRedirect();

        $this->actingAs($this->cfo)->get(route('investment-requests.my-approvals'))
            ->assertOk()->assertDontSee('Todo al día')->assertSee('Compra de tanque');
        $this->actingAs($this->dd)->get(route('investment-requests.my-approvals'))
            ->assertSee('Todo al día')->assertSee('Aprobó');
    }

    public function test_un_aprobador_sin_cumplimiento_aprueba_desde_procesos_y_solo_ve_lo_suyo(): void
    {
        $this->cfo->update(['module_access' => 'procesos', 'scope_level' => 'group', 'company_id' => null]);
        $this->flow([['DD', $this->dd], ['CFO', $this->cfo]]);
        $this->submit();
        $request = InvestmentRequest::sole();
        $this->actingAs($this->dd)->post(route('investment-requests.approve', $request));

        // Le llega en la campana y en el menú de Procesos; abre y aprueba la solicitud.
        $this->actingAs($this->cfo)->get(route('investment-requests.my-approvals'))
            ->assertOk()->assertSee('Compra de tanque')->assertSee('Aprobación de solicitudes de inversión (Anexos 8)');
        $this->actingAs($this->cfo)->get(route('investment-requests.show', $request))
            ->assertOk()->assertSee(route('investment-requests.my-approvals'), false);
        $this->actingAs($this->cfo)->post(route('investment-requests.approve', $request))->assertRedirect();
        $this->assertSame('approved', $request->fresh()->status->value);

        // Pero no el resto de Cumplimiento ni solicitudes donde no está en el flujo.
        $this->actingAs($this->cfo)->get(route('investment-requests.index'))->assertRedirect();
        $this->actingAs($this->cfo)->get(route('assets.index'))->assertRedirect();

        $this->flow([['Gerente', $this->dd]], $otra = InvestmentEntity::create(['group_id' => $this->group->id, 'company_id' => $this->company->id, 'name' => 'Otra']));
        $this->submit($otra);
        $this->actingAs($this->cfo)->get(route('investment-requests.show', InvestmentRequest::latest('id')->first()))->assertForbidden();
    }

    public function test_el_comando_carga_la_lista_y_liga_a_las_personas_por_nombre_sin_acentos(): void
    {
        Company::create(['name' => 'BIOMEX', 'group_id' => $this->group->id]);

        $this->artisan('investments:sync-approval-flows')->assertSuccessful();

        $alcom = InvestmentEntity::where('name', 'Alcom')->sole();
        $this->assertSame($this->company->id, $alcom->company_id);
        $this->assertSame($this->entity->id, $alcom->id); // la que ya existía se actualiza, no se duplica

        $steps = $alcom->steps->keyBy('position');
        $this->assertSame(['Gerente', 'DD', 'CFO', 'CEO', 'Dirección de Consejo'], $steps->keys()->all());
        $this->assertSame('Vicente Saint Martin Ochoa', $steps['Gerente']->approver_name);
        $this->assertNull($steps['Gerente']->user_id);              // aún no tiene usuario
        $this->assertSame($this->dd->id, $steps['DD']->user_id);    // "Jose Daniel Aguirre Chavarria" sin acentos
        $this->assertSame($this->cfo->id, $steps['CFO']->user_id);

        // Toda la lista del cliente, aunque la empresa no exista todavía en el sistema.
        $this->assertSame(26, InvestmentEntity::where('is_active', true)->count());
        $this->assertNull(InvestmentEntity::where('name', 'Grupo Vigía')->sole()->company_id);
        $this->assertSame(2, InvestmentEntity::whereHas('company', fn ($q) => $q->where('name', 'BIOMEX'))->count());
    }

    public function test_el_admin_que_aprueba_en_el_flujo_lo_edita_y_aplica_a_las_nuevas(): void
    {
        $this->flow([['Gerente', $this->admin], ['DD', $this->dd]]);
        $this->submit(); // una solicitud ya en flujo: no debe cambiar
        $nuevo = User::factory()->create(['name' => 'Nora Nueva', 'group_id' => $this->group->id, 'status' => 'active', 'role_id' => $this->dd->role_id]);

        $this->actingAs($this->admin)->get(route('investment-requests.flows'))
            ->assertOk()->assertSee('Alcom')->assertSee('Nora Nueva'); // Nora sale en el buscador
        $this->actingAs($this->admin)->get(route('investment-requests.my-approvals'))
            ->assertSee('Editar flujos de aprobación');

        // Quita a DD, agrega a Luvia y a Nora (con un puesto nuevo) y reordena.
        $this->actingAs($this->admin)->put(route('investment-requests.flows.update', $this->entity), ['steps' => [
            ['position' => 'CFO', 'user_id' => $this->cfo->id],
            ['position' => 'Gerente', 'user_id' => $this->admin->id],
            ['position' => 'Contralor', 'user_id' => $nuevo->id],
        ]])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(
            [['CFO', $this->cfo->id], ['Gerente', $this->admin->id], ['Contralor', $nuevo->id]],
            $this->entity->fresh()->steps->map(fn ($s) => [$s->position, $s->user_id])->all()
        );
        $this->assertSame($this->admin->id, $this->entity->fresh()->flow_edited_by);

        // La que ya estaba sigue con su flujo; la nueva toma el editado.
        $this->assertSame([$this->admin->id, $this->dd->id], InvestmentRequest::sole()->approvals->pluck('user_id')->all());
        $this->submit();
        $this->assertSame([$this->cfo->id, $this->admin->id, $nuevo->id], InvestmentRequest::latest('id')->first()->approvals->pluck('user_id')->all());
    }

    public function test_solo_edita_el_admin_que_esta_en_el_flujo(): void
    {
        $this->flow([['DD', $this->dd]]);
        $steps = ['steps' => [['position' => 'DD', 'user_id' => $this->cfo->id]]];

        // Admin que no aprueba en este flujo.
        $this->actingAs($this->admin)->get(route('investment-requests.flows'))->assertForbidden();
        $this->actingAs($this->admin)->put(route('investment-requests.flows.update', $this->entity), $steps)->assertForbidden();

        // Aprueba en el flujo pero no es admin.
        $this->actingAs($this->dd)->put(route('investment-requests.flows.update', $this->entity), $steps)->assertForbidden();

        $this->assertSame([$this->dd->id], $this->entity->fresh()->steps->pluck('user_id')->all());
    }

    public function test_no_se_guarda_un_flujo_vacio_ni_con_una_persona_repetida(): void
    {
        $this->flow([['Gerente', $this->admin], ['DD', $this->dd]]);
        $url = route('investment-requests.flows.update', $this->entity);

        $this->actingAs($this->admin)->put($url, ['steps' => []])->assertSessionHasErrors('steps');
        $this->actingAs($this->admin)->put($url, ['steps' => [
            ['position' => 'Gerente', 'user_id' => $this->admin->id],
            ['position' => 'DD', 'user_id' => $this->admin->id],
        ]])->assertSessionHasErrors('steps');
        $this->actingAs($this->admin)->put($url, ['steps' => [['position' => 'DD', 'user_id' => null]]])
            ->assertSessionHasErrors('steps');

        $this->assertSame([$this->admin->id, $this->dd->id], $this->entity->fresh()->steps->pluck('user_id')->all());
    }

    public function test_el_comando_no_pisa_un_flujo_editado_en_la_app(): void
    {
        $this->flow([['Gerente', $this->admin]]);
        $this->actingAs($this->admin)->put(route('investment-requests.flows.update', $this->entity), ['steps' => [
            ['position' => 'Gerente', 'user_id' => $this->admin->id],
            ['position' => 'DD', 'user_id' => $this->dd->id],
        ]]);

        $this->artisan('investments:sync-approval-flows')->assertSuccessful();
        $this->assertSame([$this->admin->id, $this->dd->id], $this->entity->fresh()->steps->pluck('user_id')->all());

        $this->artisan('investments:sync-approval-flows', ['--sobrescribir-editados' => true])->assertSuccessful();
        $this->assertSame(['Gerente', 'DD', 'CFO', 'CEO', 'Dirección de Consejo'], $this->entity->fresh()->steps->pluck('position')->all());
        $this->assertNull($this->entity->fresh()->flow_edited_at);
    }

    public function test_el_comando_liga_a_quien_esta_con_su_nombre_completo(): void
    {
        $this->cfo->update(['name' => 'Luvia Hernández García']);

        $this->artisan('investments:sync-approval-flows')->assertSuccessful();

        $cfoStep = InvestmentEntity::where('name', 'Alcom')->sole()->steps->firstWhere('position', 'CFO');
        $this->assertSame($this->cfo->id, $cfoStep->user_id);
    }

    public function test_el_nombre_corto_no_liga_si_hay_dos_personas_que_coinciden(): void
    {
        $this->cfo->update(['name' => 'Luvia Hernández García']);
        User::factory()->create([
            'name' => 'Luvia Hernández López', 'group_id' => $this->group->id, 'company_id' => $this->company->id,
            'scope_level' => 'company', 'status' => 'active', 'role_id' => $this->cfo->role_id,
        ]);

        $this->artisan('investments:sync-approval-flows')->assertSuccessful();

        $this->assertNull(InvestmentEntity::where('name', 'Alcom')->sole()->steps->firstWhere('position', 'CFO')->user_id);
    }

    public function test_la_migracion_copia_el_archivo_de_las_solicitudes_que_ya_existen(): void
    {
        $data = [
            'group_id' => $this->group->id, 'company_id' => $this->company->id, 'investment_entity_id' => $this->entity->id,
            'concept' => 'Compra de tanque', 'amount' => 150000, 'uploaded_by' => $this->admin->id,
        ];
        $withFile = InvestmentRequest::create($data + [
            'file_path' => 'investment-requests/1/1/anexo8.pdf', 'original_name' => 'Anexo 8 - Tanque.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 2048,
        ]);
        $withoutFile = InvestmentRequest::create($data);

        // Vuelve a correr la migración como si estas solicitudes ya existieran antes de ella.
        $migration = require database_path('migrations/2026_12_09_120000_create_investment_request_files_table.php');
        $migration->down();
        $migration->up();

        $file = $withFile->files()->sole();
        $this->assertSame('investment-requests/1/1/anexo8.pdf', $file->file_path);
        $this->assertSame('Anexo 8 - Tanque.pdf', $file->original_name);
        $this->assertSame('application/pdf', $file->mime_type);
        $this->assertEquals(2048, $file->file_size);
        $this->assertCount(0, $withoutFile->files);
    }

    public function test_cada_archivo_del_anexo_8_se_ve_y_se_descarga_desde_su_solicitud(): void
    {
        $this->flow([['DD', $this->dd]]);
        $this->submit(file: [
            UploadedFile::fake()->create('Anexo 8 - Tanque.pdf', 100, 'application/pdf'),
            UploadedFile::fake()->create('Anexo 8 - Tanque.xlsx', 100),
        ])->assertSessionHasNoErrors();
        $request = InvestmentRequest::sole();

        // Cada archivo queda como renglón de investment_request_files, en el orden en que se eligieron.
        [$pdf, $xlsx] = $request->files->all();
        $this->assertSame(['Anexo 8 - Tanque.pdf', 'Anexo 8 - Tanque.xlsx'], [$pdf->original_name, $xlsx->original_name]);
        Storage::disk('private')->assertExists([$pdf->file_path, $xlsx->file_path]);

        // La ficha lista los dos; "Ver" solo para el PDF.
        $this->actingAs($this->admin)->get(route('investment-requests.show', $request))
            ->assertOk()
            ->assertSeeInOrder(['Anexo 8 - Tanque.pdf', 'Anexo 8 - Tanque.xlsx'])
            ->assertSee(route('investment-requests.preview', [$request, $pdf]), false)
            ->assertDontSee(route('investment-requests.preview', [$request, $xlsx]), false)
            ->assertSee(route('investment-requests.download', [$request, $xlsx]), false);

        $this->actingAs($this->admin)->get(route('investment-requests.preview', [$request, $pdf]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->admin)->get(route('investment-requests.download', [$request, $xlsx]))
            ->assertOk()->assertDownload('Anexo 8 - Tanque.xlsx');

        // El listado cuenta los archivos y la búsqueda encuentra cualquiera de ellos.
        $this->actingAs($this->admin)->get(route('investment-requests.index', ['q' => 'tanque.xlsx']))
            ->assertOk()->assertSee('Compra de tanque')->assertSee('(2 archivos)');
        $this->actingAs($this->admin)->get(route('investment-requests.index', ['q' => 'tanque.docx']))
            ->assertOk()->assertDontSee('Compra de tanque');

        // El correo de aprobación nombra todos los archivos.
        $mail = (string) (new InvestmentApprovalRequestedNotification($request))->toMail($this->dd)->render();
        $this->assertStringContainsString('Anexo 8 - Tanque.pdf, Anexo 8 - Tanque.xlsx', $mail);

        // Con la dirección de otra solicitud, el archivo no se encuentra.
        $this->submit();
        $other = InvestmentRequest::latest('id')->first();
        $this->actingAs($this->admin)->get(route('investment-requests.download', [$other, $pdf]))->assertNotFound();
    }

    public function test_se_suben_hasta_5_archivos_y_cada_aviso_nombra_su_archivo(): void
    {
        $this->flow([['DD', $this->dd]]);
        $anexo = fn (string $name) => UploadedFile::fake()->create($name, 100);

        // El formulario manda "files[]" y deja agregar renglones.
        $this->actingAs($this->admin)->get(route('investment-requests.index'))
            ->assertOk()->assertSee('name="files[]"', false)->assertSee('+ Agregar otro archivo');

        // Sin archivos, o con más de 5, no se guarda.
        $this->submit(file: [])
            ->assertSessionHasErrorsIn('createInvestmentRequest', ['files' => 'Adjunta al menos un archivo del Anexo 8.']);
        $six = array_map(fn ($i) => $anexo("Anexo 8 - Parte {$i}.pdf"), range(1, 6));
        $this->submit(file: $six)
            ->assertSessionHasErrorsIn('createInvestmentRequest', ['files' => 'Puedes adjuntar hasta 5 archivos.']);

        // Si alguno falla, el aviso dice cuál y no se guarda ninguno.
        $this->submit(file: [$anexo('Anexo 8 - Tanque.docx'), $anexo('Cotización.xlsx'), $anexo('Anexo 8 - Fotos.zip')])
            ->assertSessionHasErrorsIn('createInvestmentRequest', [
                'files.1' => 'El nombre de "Cotización.xlsx" debe incluir "Anexo 8" (ej. "Anexo 8 - Compra de equipo.xlsx").',
                'files.2' => '"Anexo 8 - Fotos.zip" debe ser PDF, JPG, PNG, Excel (XLS, XLSX) o Word (DOC, DOCX).',
            ]);
        $this->assertSame(0, InvestmentRequest::count());

        // El formulario se vuelve a abrir con los dos avisos.
        $this->actingAs($this->admin)->get(route('investment-requests.index'))
            ->assertSee('El nombre de "Cotización.xlsx" debe incluir "Anexo 8"')
            ->assertSee('"Anexo 8 - Fotos.zip" debe ser PDF');

        // Con 5 se guardan los 5.
        $this->submit(file: array_slice($six, 0, 5))->assertSessionHasNoErrors();
        $this->assertSame(5, InvestmentRequest::sole()->files()->count());
    }

    public function test_si_algo_falla_al_guardar_no_queda_una_solicitud_a_medias(): void
    {
        $this->flow([['DD', $this->dd]]);

        // Simula una falla después de guardar los archivos: al arrancar el flujo de aprobación.
        $this->partialMock(InvestmentApprovalService::class)
            ->shouldReceive('start')->andThrow(new \RuntimeException('Falla de prueba'));

        $this->submit(file: [
            UploadedFile::fake()->create('Anexo 8 - Tanque.pdf', 100, 'application/pdf'),
            UploadedFile::fake()->create('Anexo 8 - Tanque.xlsx', 100),
        ])->assertServerError();

        // Ni la solicitud, ni sus renglones de archivos, ni los archivos en el disco.
        $this->assertSame(0, InvestmentRequest::count());
        $this->assertSame(0, InvestmentRequestFile::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_quien_no_tiene_acceso_a_la_solicitud_no_ve_ni_descarga_sus_archivos(): void
    {
        $this->flow([['DD', $this->dd]]);
        $this->submit();
        $request = InvestmentRequest::sole();
        $file = $request->files()->sole();

        // Alguien de otra empresa del grupo, con el módulo Flujos, que no está en el flujo.
        $otra = Company::create(['name' => 'BIOMEX', 'group_id' => $this->group->id]);
        $ajeno = User::factory()->create([
            'name' => 'Pedro Ajeno', 'group_id' => $this->group->id, 'company_id' => $otra->id,
            'scope_level' => 'company', 'status' => 'active', 'role_id' => $this->dd->role_id,
        ]);
        $this->assertTrue($ajeno->canEnterPortalModule('flujos'));

        $this->actingAs($ajeno)->get(route('investment-requests.preview', [$request, $file]))->assertForbidden();
        $this->actingAs($ajeno)->get(route('investment-requests.download', [$request, $file]))->assertForbidden();

        // Quien aprueba en el flujo sí puede.
        $this->actingAs($this->dd)->get(route('investment-requests.download', [$request, $file]))->assertOk();
    }
}
