<?php

namespace Tests\Feature;

use App\Mail\UserInvitationMail;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Alta masiva de usuarios desde el CSV del cliente (users:import).
 */
class ImportUsersCommandTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Nombre completo,Correo de la empresa,Empresa,Qué hará,Áreas';

    private Group $group;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        Mail::fake();

        $this->group = Group::create(['name' => 'VIGIA', 'slug' => 'vigia', 'is_active' => true]);

        foreach ([
            ['name' => 'VIDENCI', 'process_name' => 'SAVSA'],
            ['name' => 'ASESORÍAS DAVAL', 'process_name' => 'DAVAL'],
            ['name' => 'SOLTRACK / TRONCALNET'],
            ['name' => 'MERCANTIL DISTRIBUIDORA'],
            ['name' => 'MIGAR CAPITAL'],
            ['name' => 'MIGAR REAL STATE'],
            ['name' => 'DIRECCIÓN', 'is_restricted' => true],
            ['name' => 'GASERA LA LUZ', 'otras' => true],
        ] as $company) {
            Company::create($company + ['group_id' => $this->group->id]);
        }

        // Otra empresa de otro grupo: no debe encontrarse.
        $intera = Group::create(['name' => 'INTERA', 'slug' => 'intera', 'is_active' => true]);
        Company::create(['name' => 'BIOMEX', 'group_id' => $intera->id]);

        foreach (['admin' => 'Administrador', 'operative' => 'Operativo', 'readonly' => 'Solo Vista'] as $slug => $name) {
            Role::create(['slug' => $slug, 'name' => $name]);
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));

        parent::tearDown();
    }

    /** Escribe el CSV como lo guarda Excel ("CSV UTF-8", con BOM) y regresa su ruta. */
    private function csv(array $lines, string $header = self::HEADER, string $prefix = "\xEF\xBB\xBF"): string
    {
        $path = tempnam(sys_get_temp_dir(), 'usuarios');
        file_put_contents($path, $prefix . implode("\r\n", [$header, ...$lines]) . "\r\n");

        return $this->files[] = $path;
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->sole();
    }

    public function test_en_modo_prueba_muestra_el_plan_sin_guardar_ni_enviar(): void
    {
        $path = $this->csv([
            'Ana López,ana@vigia.com.mx,SAVSA,Consultar,',
            'Luis Mora,luis@vigia.com.mx,,Consultar,',
        ]);

        $this->artisan('users:import', ['archivo' => $path, '--dry-run' => true])
            ->expectsOutputToContain('[Prueba] Grupo VIGIA')
            ->expectsOutputToContain('"Activar cuenta" de la invitación lleva a ' . config('app.url'))
            ->expectsOutputToContain('por su nombre en Procesos')
            ->expectsOutputToContain('Todo el grupo VIGIA')
            ->expectsOutputToContain('Procesos y Auditorías')
            ->expectsOutputToContain('No se guardó nada')
            ->assertSuccessful();

        $this->assertSame(0, User::count());
        Mail::assertNothingQueued();
    }

    public function test_crea_a_cada_uno_invitado_como_en_usuarios_y_espacia_las_invitaciones(): void
    {
        $path = $this->csv([
            'Ana  López,ANA@Vigia.com.mx,SAVSA,Consultar,',
            'Luis Mora,luis@vigia.com.mx,,Consultar,Ambas',
            'Eva Ruiz,eva@vigia.com.mx,Daval,Capturar información,Cumplimiento Fiscal',
            'Iván Gil,ivan@vigia.com.mx,Soltrack,Consultar,Cumplimiento Regulatorio',
        ]);

        $this->artisan('users:import', ['archivo' => $path])
            ->expectsOutputToContain('por parecido: revisa que sea la correcta')
            ->expectsConfirmation('Se crearán 4 usuarios y se les enviará su invitación. ¿Continuar?', 'yes')
            ->expectsOutputToContain('Listo: se crearon 4 usuarios')
            ->assertSuccessful();

        // Correo en minúsculas, nombre sin espacios de más, empresa por su nombre en Procesos.
        $ana = $this->user('ana@vigia.com.mx');
        $this->assertSame('Ana López', $ana->name);
        $this->assertSame(['readonly', 'VIDENCI', 'company', $this->group->id], [$ana->role->slug, $ana->company->name, $ana->scope_level, $ana->group_id]);
        // Solo Vista: solo Procesos y Auditorías.
        $this->assertSame(['procesos', null], [$ana->module_access, $ana->portal_modules]);
        $this->assertSame('invited', $ana->status);
        $this->assertNull($ana->password);
        $this->assertSame(64, strlen($ana->invite_token));
        $this->assertTrue($ana->invite_expires_at->between(now()->addDays(3)->subMinute(), now()->addDays(3)));

        // Sin empresa: todo el grupo.
        $luis = $this->user('luis@vigia.com.mx');
        $this->assertSame([null, 'group', $this->group->id], [$luis->company_id, $luis->scope_level, $luis->group_id]);

        $eva = $this->user('eva@vigia.com.mx');
        $this->assertSame(['operative', 'ASESORÍAS DAVAL', 'cumplimiento', ['fiscal']], [$eva->role->slug, $eva->company->name, $eva->module_access, $eva->portal_modules]);

        // A Solo Vista no le cuenta «Áreas».
        $ivan = $this->user('ivan@vigia.com.mx');
        $this->assertSame(['SOLTRACK / TRONCALNET', 'procesos', null], [$ivan->company->name, $ivan->module_access, $ivan->portal_modules]);

        // Una invitación por persona, por la cola y a 3 segundos una de otra (20 por minuto).
        Mail::assertQueuedCount(4);
        foreach (['ana@vigia.com.mx' => 0, 'luis@vigia.com.mx' => 3, 'eva@vigia.com.mx' => 6, 'ivan@vigia.com.mx' => 9] as $email => $delay) {
            Mail::assertQueued(UserInvitationMail::class, fn (UserInvitationMail $mail) => $mail->hasTo($email) && $mail->delay === $delay);
        }
    }

    public function test_salta_a_quien_ya_tiene_cuenta_sin_cambiarle_nada(): void
    {
        $existing = User::factory()->create([
            'name' => 'Ya Existe', 'email' => 'Existe@vigia.com.mx', 'status' => 'active',
            'role_id' => Role::where('slug', 'admin')->value('id'), 'group_id' => $this->group->id, 'scope_level' => 'group',
        ]);

        $path = $this->csv([
            'Otro Nombre,existe@vigia.com.mx,SAVSA,Consultar,',
            'Nuevo,nuevo@vigia.com.mx,SAVSA,Consultar,',
        ]);

        $this->artisan('users:import', ['archivo' => $path])
            ->expectsOutputToContain('Ya tienen cuenta (se saltan, no se les cambia nada): 1')
            ->expectsOutputToContain('existe@vigia.com.mx (Otro Nombre)')
            ->expectsConfirmation('Se crearán 1 usuario y se les enviará su invitación. ¿Continuar?', 'yes')
            ->assertSuccessful();

        $existing->refresh();
        $this->assertSame(['Ya Existe', 'admin', 'active', null], [$existing->name, $existing->role->slug, $existing->status, $existing->company_id]);
        $this->assertSame(2, User::count());
        Mail::assertQueuedCount(1);
        Mail::assertQueued(UserInvitationMail::class, fn ($mail) => $mail->hasTo('nuevo@vigia.com.mx'));
    }

    public function test_si_una_fila_trae_un_error_no_guarda_nada(): void
    {
        $path = $this->csv([
            'Bien,bien@vigia.com.mx,SAVSA,Consultar,',
            'Correo Malo,correo-malo,SAVSA,Consultar,',
            'Repetido,bien@vigia.com.mx,SAVSA,Consultar,',
            'Jefa,jefa@vigia.com.mx,SAVSA,Administrar,',
            'Sin Area,area@vigia.com.mx,SAVSA,Capturar,Procesos',
            ',sinnombre@vigia.com.mx,SAVSA,Consultar,',
            'Kiwi,kiwi@vigia.com.mx,Kiwi Gas,Consultar,',
            'Otro Grupo,biomex@vigia.com.mx,Biomex,Consultar,',
            'Confidencial,dir@vigia.com.mx,Dirección,Consultar,',
            'Ambigua,migar@vigia.com.mx,Migar,Consultar,',
        ]);

        $this->artisan('users:import', ['archivo' => $path])
            ->expectsOutputToContain('Fila 3: el correo «correo-malo» no es válido.')
            ->expectsOutputToContain('Fila 4: el correo bien@vigia.com.mx ya viene en la fila 2.')
            ->expectsOutputToContain('Fila 5: «Qué hará» debe ser Consultar o Capturar')
            ->expectsOutputToContain('Fila 6: para Capturar, «Áreas» debe ser')
            ->expectsOutputToContain('Fila 7: falta el nombre')
            ->expectsOutputToContain('Empresa «Kiwi Gas» (fila 8): no hay una empresa así en el grupo')
            ->expectsOutputToContain('Empresa «Biomex»')
            ->expectsOutputToContain('Empresa «Dirección»')
            ->expectsOutputToContain('coincide con varias (MIGAR CAPITAL, MIGAR REAL STATE); elige una con --alias')
            ->expectsOutputToContain('No se guardó nada')
            ->assertFailed();

        $this->assertSame(0, User::count());
        Mail::assertNothingQueued();
    }

    public function test_alias_elige_la_empresa_que_no_se_encuentra_sola(): void
    {
        $path = $this->csv(['Ambigua,migar@vigia.com.mx,Migar,Consultar,']);

        $this->artisan('users:import', ['archivo' => $path, '--alias' => ['Migar=NO EXISTE']])
            ->expectsOutputToContain('no apunta a una empresa del grupo')
            ->assertFailed();

        $this->artisan('users:import', ['archivo' => $path, '--alias' => ['migar=Migar Capital']])
            ->expectsOutputToContain('por --alias')
            ->expectsConfirmation('Se crearán 1 usuario y se les enviará su invitación. ¿Continuar?', 'yes')
            ->assertSuccessful();

        $this->assertSame('MIGAR CAPITAL', $this->user('migar@vigia.com.mx')->company->name);
    }

    public function test_si_no_se_confirma_no_crea_nada(): void
    {
        $path = $this->csv(['Ana,ana@vigia.com.mx,SAVSA,Consultar,']);

        $this->artisan('users:import', ['archivo' => $path])
            ->expectsConfirmation('Se crearán 1 usuario y se les enviará su invitación. ¿Continuar?', 'no')
            ->expectsOutput('No se hizo nada.')
            ->assertSuccessful();

        $this->assertSame(0, User::count());
    }

    public function test_con_la_cola_en_sync_solo_corre_en_modo_prueba(): void
    {
        config(['queue.default' => 'sync']);
        $path = $this->csv(['Ana,ana@vigia.com.mx,SAVSA,Consultar,']);

        $this->artisan('users:import', ['archivo' => $path])
            ->expectsOutputToContain('La cola está en "sync"')
            ->assertFailed();

        $this->artisan('users:import', ['archivo' => $path, '--dry-run' => true])
            ->expectsOutputToContain('Ojo: la cola está en "sync"')
            ->assertSuccessful();

        $this->assertSame(0, User::count());
    }

    public function test_lee_el_csv_de_excel_en_windows_1252_y_con_punto_y_coma(): void
    {
        $path = $this->csv(
            [mb_convert_encoding('José Pérez;jose@vigia.com.mx;Asesorías Daval;Consultar;', 'Windows-1252', 'UTF-8')],
            mb_convert_encoding('Nombre completo;Correo de la empresa;Empresa;Qué hará;Áreas', 'Windows-1252', 'UTF-8'),
            '',
        );

        $this->artisan('users:import', ['archivo' => $path])
            ->expectsConfirmation('Se crearán 1 usuario y se les enviará su invitación. ¿Continuar?', 'yes')
            ->assertSuccessful();

        $jose = $this->user('jose@vigia.com.mx');
        $this->assertSame(['José Pérez', 'ASESORÍAS DAVAL'], [$jose->name, $jose->company->name]);
    }

    public function test_avisa_si_al_csv_le_faltan_columnas(): void
    {
        $path = $this->csv(['Ana,ana@vigia.com.mx'], 'Nombre,Correo');

        $this->artisan('users:import', ['archivo' => $path, '--dry-run' => true])
            ->expectsOutputToContain('Al CSV le faltan columnas')
            ->assertFailed();
    }
}
