<?php

namespace Tests\Feature;

use App\Enums\RequirementStatus;
use App\Models\AssetRequirement;
use App\Models\Company;
use App\Models\Group;
use App\Models\RequirementTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Carga del checklist de un tipo de activo desde el Excel de Cumplimiento
 * (requirements:import-checklist).
 */
class ImportRequirementChecklistCommandTest extends TestCase
{
    use RefreshDatabase;

    private int $transporte;
    private int $almacenamiento;
    private int $pipaConFecha;
    private int $pipaSinFecha;
    private int $terminal;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $group   = Group::create(['name' => 'VIGIA', 'slug' => 'vigia', 'is_active' => true]);
        $company = Company::create(['name' => 'MERCANTIL DISTRIBUIDORA', 'group_id' => $group->id]);

        // Las migraciones ya dan de alta algunos tipos de activo (Transporte entre ellos).
        $type = fn (string $name) => DB::table('asset_types')->where('name', $name)->value('id') ?? DB::table('asset_types')->insertGetId([
            'name' => $name, 'slug' => Str::slug($name), 'priority_level' => 1, 'warning_days' => 60, 'danger_days' => 30,
        ]);
        $this->transporte     = $type('Transporte');
        $this->almacenamiento = $type('Almacenamiento');

        $asset = fn (int $typeId, string $name, ?string $due = null) => DB::table('assets')->insertGetId([
            'company_id' => $company->id, 'asset_type_id' => $typeId, 'name' => $name, 'status' => 'active', 'compliance_due_date' => $due,
        ]);
        $this->pipaConFecha = $asset($this->transporte, 'Permiso PL/1/TRA', '2027-06-30');
        $this->pipaSinFecha = $asset($this->transporte, 'Permiso PL/2/TRA');
        $this->terminal     = $asset($this->almacenamiento, 'Terminal Salinas Victoria');
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));

        parent::tearDown();
    }

    /**
     * Guarda un Excel con una hoja por elemento (título => filas desde la A1) y regresa su ruta.
     *
     * @param  array<string, list<array<int, mixed>>>  $sheets
     * @param  list<string>  $hidden
     */
    private function xlsx(array $sheets, array $hidden = []): string
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);

        foreach ($sheets as $title => $rows) {
            $sheet = $book->createSheet()->setTitle($title);
            $sheet->fromArray($rows, null, 'A1', true);

            if (in_array($title, $hidden, true)) {
                $sheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
            }
        }

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'checklist-' . Str::random(8) . '.xlsx';
        (new Xlsx($book))->save($path);

        return $this->files[] = $path;
    }

    /** Como la hoja TRA-OM de Marlene: datos del permiso arriba y los encabezados en la fila 5. */
    private function transporteFile(array $extraRows = []): string
    {
        return $this->xlsx(['TRA-OM' => [
            ['Expediente Único para Transporte de Petrolíferos'],
            [],
            ['Número de Permiso CRE/CNE:'],
            ['ANDRE', null, 'ANDRE', 'ANDRE', 'ANDRE', 'ANDRE', 'MARLENE'],
            ['DEPENDENCIA', null, 'CUMPLIMIENTO NORMATIVO', 'FRECUENCIA', 'ÁREA RESPONSABLE', 'NIVEL DE RIESGO / POR INCUMPLIMIENTO', 'REQUISITO', 'Si', 'No'],
            ['Notaría', 1, 'Acta Constitutiva', 'Único', 'LEGAL', 'Bajo', 'Acta de la empresa'],
            ['CNE', 2, 'Pago de supervisión 2025 CRE', 'Anual', 'TRAMITES FEDERALES', 'Medio'],
            [null, 3, 'Dictamen NOM-016-CRE-2016 de calidad', 'Anual', "OPERACIÓN\nTRAMITES FEDERALES", 'Alto'],
            ...$extraRows,
        ]]);
    }

    private function template(string $name): RequirementTemplate
    {
        return RequirementTemplate::where('name', $name)->sole();
    }

    public function test_en_modo_prueba_muestra_lo_que_haria_sin_guardar(): void
    {
        $this->artisan('requirements:import-checklist', ['archivo' => $this->transporteFile(), '--tipo' => 'Transporte', '--dry-run' => true])
            ->expectsOutputToContain("[Prueba] Checklist de Transporte (tipo {$this->transporte}) · hoja «TRA-OM» · encabezados en la fila 5")
            ->expectsOutputToContain('Columnas que no se cargan')
            ->expectsOutputToContain('REQUISITO')
            ->expectsOutputToContain('«Pago de supervisión 2025 CRE» → «Pago de supervisión»')
            ->expectsOutputToContain('No se guardó nada. Sin --dry-run: plantillas nuevas: 3, actualizadas: 0, iguales: 0; activos: 2, requerimientos nuevos: 6.')
            ->assertSuccessful();

        $this->assertSame(0, RequirementTemplate::count());
        $this->assertSame(0, AssetRequirement::count());
    }

    public function test_carga_las_plantillas_y_les_agrega_los_requerimientos_a_los_activos_del_tipo(): void
    {
        $this->artisan('requirements:import-checklist', ['archivo' => $this->transporteFile(), '--tipo' => 'transporte'])
            ->expectsConfirmation('Se va a guardar: plantillas nuevas: 3, actualizadas: 0, iguales: 0; activos: 2, requerimientos nuevos: 6. ¿Continuar?', 'yes')
            ->expectsOutputToContain('Listo:')
            ->assertSuccessful();

        $acta = $this->template('Acta Constitutiva');
        $this->assertSame(
            [$this->transporte, 'NOTARÍA', 'baja', 'LEGAL', 'Frecuencia: Único', 'otro'],
            [$acta->asset_type_id, $acta->authority, $acta->priority, $acta->responsible_area, $acta->description, $acta->subtype]
        );

        // Año y "CRE" sueltos se quitan del nombre; los que son parte del código NOM se quedan.
        $this->assertSame(['CNE', 'media'], [$this->template('Pago de supervisión')->authority, $this->template('Pago de supervisión')->priority]);

        // Sin autoridad en su renglón: toma la de arriba. El salto de línea del área se vuelve espacio.
        $nom = $this->template('Dictamen NOM-016-CRE-2016 de calidad');
        $this->assertSame(['CNE', 'alta', 'OPERACION TRAMITES FEDERALES', 'nom'], [$nom->authority, $nom->priority, $nom->responsible_area, $nom->subtype]);

        // Cada activo de Transporte recibe las 3, en Pendiente, con su fecha de cumplimiento o a un año.
        $this->assertSame(3, AssetRequirement::where('asset_id', $this->pipaConFecha)->count());
        $this->assertSame(3, AssetRequirement::where('asset_id', $this->pipaSinFecha)->count());
        $this->assertSame(0, AssetRequirement::where('asset_id', $this->terminal)->count());

        $requirement = AssetRequirement::where('asset_id', $this->pipaConFecha)->where('requirement_template_id', $acta->id)->sole();
        $this->assertSame([RequirementStatus::PENDING, '2027-06-30', 'initial'], [$requirement->status, $requirement->due_date->toDateString(), $requirement->type]);
        $this->assertSame(
            now()->addYear()->toDateString(),
            AssetRequirement::where('asset_id', $this->pipaSinFecha)->where('requirement_template_id', $acta->id)->sole()->due_date->toDateString()
        );
    }

    public function test_al_volver_a_cargar_actualiza_sin_duplicar_ni_tocar_lo_que_ya_tiene_cada_activo(): void
    {
        $acta = DB::table('requirement_templates')->insertGetId([
            'asset_type_id' => $this->transporte, 'name' => 'Acta Constitutiva', 'authority' => 'NOTARÍA', 'priority' => 'media',
            'responsible_area' => 'LEGAL', 'description' => 'Frecuencia: Único', 'subtype' => 'otro',
        ]);
        DB::table('requirement_templates')->insert(['asset_type_id' => $this->transporte, 'name' => 'Póliza vieja']);
        DB::table('asset_requirements')->insert([
            'company_id' => Company::value('id'), 'asset_id' => $this->pipaConFecha, 'requirement_template_id' => $acta,
            'type' => 'initial', 'status' => 'completed', 'due_date' => '2026-01-15',
        ]);

        $this->artisan('requirements:import-checklist', ['archivo' => $this->transporteFile(), '--tipo' => 'Transporte'])
            ->expectsOutputToContain('Cambia: nivel de riesgo')
            ->expectsOutputToContain('Plantillas de Transporte que no vienen en este archivo: 1 (se quedan como están).')
            ->expectsConfirmation('Se va a guardar: plantillas nuevas: 2, actualizadas: 1, iguales: 0; activos: 2, requerimientos nuevos: 5. ¿Continuar?', 'yes')
            ->assertSuccessful();

        $this->assertSame([$acta, 'baja'], [$this->template('Acta Constitutiva')->id, $this->template('Acta Constitutiva')->priority]);
        $this->assertSame(1, RequirementTemplate::where('name', 'Póliza vieja')->count());

        // El requerimiento que ya tenía la pipa no cambia ni se duplica.
        $kept = AssetRequirement::where('asset_id', $this->pipaConFecha)->where('requirement_template_id', $acta)->sole();
        $this->assertSame([RequirementStatus::COMPLETED, '2026-01-15'], [$kept->status, $kept->due_date->toDateString()]);
        $this->assertSame(6, AssetRequirement::count());

        // Con el mismo archivo otra vez, ya no hay nada que hacer.
        $this->artisan('requirements:import-checklist', ['archivo' => $this->transporteFile(), '--tipo' => 'Transporte'])
            ->expectsConfirmation('Se va a guardar: plantillas nuevas: 0, actualizadas: 0, iguales: 3; activos: 2, requerimientos nuevos: 0. ¿Continuar?', 'yes')
            ->assertSuccessful();

        $this->assertSame(4, RequirementTemplate::count());
        $this->assertSame(6, AssetRequirement::count());
    }

    public function test_solo_actualiza_la_plantilla_del_expediente_aunque_alta_tenga_el_mismo_nombre(): void
    {
        // Como en ATQ: el mismo documento en Expediente y en Alta son dos requerimientos distintos.
        $expediente = DB::table('requirement_templates')->insertGetId([
            'asset_type_id' => $this->transporte, 'name' => 'Tarjeta de circulación vigente', 'category' => 'expediente', 'priority' => 'media',
        ]);
        $alta = DB::table('requirement_templates')->insertGetId([
            'asset_type_id' => $this->transporte, 'name' => 'Tarjeta de circulación vigente', 'category' => 'alta', 'priority' => 'alta',
        ]);

        $path = $this->transporteFile([['SICT', 4, 'Tarjeta de circulación vigente', 'Anual', 'OPERACIÓN', 'Bajo']]);

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--tipo' => 'Transporte'])
            ->expectsOutputToContain('Plantillas de Transporte que no vienen en este archivo: 1 (se quedan como están).')
            ->expectsConfirmation('Se va a guardar: plantillas nuevas: 3, actualizadas: 1, iguales: 0; activos: 2, requerimientos nuevos: 8. ¿Continuar?', 'yes')
            ->assertSuccessful();

        $this->assertSame('baja', RequirementTemplate::find($expediente)->priority);
        $this->assertSame('alta', RequirementTemplate::find($alta)->priority);
        $this->assertSame(0, AssetRequirement::where('requirement_template_id', $alta)->count());

        // Las que crea el comando también van al Expediente.
        $this->assertSame('expediente', $this->template('Acta Constitutiva')->category);
    }

    public function test_si_la_hoja_no_trae_una_columna_la_plantilla_conserva_ese_dato(): void
    {
        $acta = DB::table('requirement_templates')->insertGetId([
            'asset_type_id' => $this->almacenamiento, 'name' => 'Acta Constitutiva', 'authority' => 'NOTARÍA', 'priority' => 'media',
            'responsible_area' => 'LEGAL', 'description' => 'Frecuencia: Único', 'subtype' => 'otro',
        ]);

        // Formato «Check list PC»: no trae nivel de riesgo ni área.
        $path = $this->xlsx(['Check list PC' => [
            ['#', 'Documento / obligación', 'Autoridad', 'Periodicidad'],
            [1, 'Acta Constitutiva', 'Notaría', 'Anual'],
        ]]);

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--tipo' => 'Almacenamiento'])
            ->expectsOutputToContain('Cambia: frecuencia |')
            ->expectsConfirmation('Se va a guardar: plantillas nuevas: 0, actualizadas: 1, iguales: 0; activos: 1, requerimientos nuevos: 1. ¿Continuar?', 'yes')
            ->assertSuccessful();

        // La frecuencia sí viene y se actualiza; el riesgo y el área se quedan como estaban.
        $acta = RequirementTemplate::find($acta);
        $this->assertSame(['Frecuencia: Anual', 'media', 'LEGAL'], [$acta->description, $acta->priority, $acta->responsible_area]);
    }

    public function test_si_no_se_confirma_no_guarda_y_termina_con_error(): void
    {
        $this->artisan('requirements:import-checklist', ['archivo' => $this->transporteFile(), '--tipo' => 'Transporte'])
            ->expectsConfirmation('Se va a guardar: plantillas nuevas: 3, actualizadas: 0, iguales: 0; activos: 2, requerimientos nuevos: 6. ¿Continuar?', 'no')
            ->expectsOutput('No se hizo nada.')
            ->assertFailed();

        // Con -n (sin preguntas) Artisan contesta que no: tampoco debe parecer que quedó cargado.
        // Va con Artisan::call porque $this->artisan() siempre espera una respuesta a la pregunta.
        $exitCode = Artisan::call('requirements:import-checklist', ['archivo' => $this->transporteFile(), '--tipo' => 'Transporte', '--no-interaction' => true]);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('No se hizo nada.', Artisan::output());

        $this->assertSame(0, RequirementTemplate::count());
        $this->assertSame(0, AssetRequirement::count());
    }

    public function test_si_una_fila_trae_un_error_no_guarda_nada(): void
    {
        $path = $this->transporteFile([
            ['Notaría', 4, 'ACTA  constitutiva', 'Único', 'LEGAL', 'Bajo'],
            ['SICT', 5, 'Tarjeta de circulación', 'Anual', 'OPERACIÓN', 'Crítico'],
        ]);

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--tipo' => 'Transporte'])
            ->expectsOutputToContain('Fila 9: «ACTA constitutiva» ya viene en la fila 6.')
            ->expectsOutputToContain('Fila 10: el nivel de riesgo «Crítico» debe ser Alto, Medio o Bajo.')
            ->expectsOutputToContain('No se guardó nada. Corrige el Excel')
            ->assertFailed();

        $this->assertSame(0, RequirementTemplate::count());
        $this->assertSame(0, AssetRequirement::count());
    }

    public function test_lee_el_formato_de_almacenamiento_sin_nivel_de_riesgo_ni_area(): void
    {
        $path = $this->xlsx(['Check list PC' => [
            ['#', 'Documento / obligación', 'Autoridad', 'Estatus', 'Fecha límite', 'Periodicidad', 'Fase'],
            [1, 'Dictamen NOM-016-CRE-2016 (calidad del GLP)', 'CNE (antes CRE)', 'Obtenido', 46000, 'Anual', '4. Operación'],
            [2, 'Permiso de Almacenamiento de GLP LP/26139/ALM/2024', 'CNE', 'Obtenido', null, 'Vigencia 30 años', '1. Obtenido'],
            [3, 'Análisis de laboratorio', 'Laboratorio acreditado y aprobado', 'Pendiente', null, null, '4. Operación'],
        ]]);

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--tipo' => 'Almacenamiento'])
            ->expectsOutputToContain('hoja «Check list PC» · encabezados en la fila 1')
            ->expectsOutputToContain('Estatus')
            ->expectsOutputToContain('«CNE (antes CRE)» → CNE')
            ->expectsConfirmation('Se va a guardar: plantillas nuevas: 3, actualizadas: 0, iguales: 0; activos: 1, requerimientos nuevos: 3. ¿Continuar?', 'yes')
            ->assertSuccessful();

        // Los códigos con año y sigla se quedan completos; "acreditado" no es la CRE.
        $nom = $this->template('Dictamen NOM-016-CRE-2016 (calidad del GLP)');
        $this->assertSame(['CNE', null, null, 'Frecuencia: Anual'], [$nom->authority, $nom->priority, $nom->responsible_area, $nom->description]);
        $this->assertSame('Frecuencia: Vigencia 30 años', $this->template('Permiso de Almacenamiento de GLP LP/26139/ALM/2024')->description);
        $lab = $this->template('Análisis de laboratorio');
        $this->assertSame(['LABORATORIO ACREDITADO Y APROBADO', null], [$lab->authority, $lab->description]);

        $this->assertSame(3, AssetRequirement::where('asset_id', $this->terminal)->count());
    }

    public function test_lee_el_formato_de_terminal_alcom_con_la_columna_riesgo(): void
    {
        // Como el Excel corregido de Almacenamiento (11-dic-2026): los encabezados debajo de los
        // datos de la terminal, «RIESGO» en lugar de «Nivel de riesgo» y otra hoja con las fechas.
        $path = $this->xlsx([
            'Terminal ALCOM' => [
                ['Expediente Único para Almacenamiento de Gas L.P.'],
                [],
                ['DEPENDENCIA', '#', 'CUMPLIMIENTO NORMATIVO', 'FRECUENCIA', 'ÁREA RESPONSABLE', 'RIESGO', 'REQUISITO', 'FECHA/PLAZO', 'SI', 'NO', 'ETAPA', 'ESTATUS ACTUAL', 'OBSERVACIONES'],
                ['CNE', 1, 'Pago de supervisión CNE', 'Anual', 'TRÁMITES FEDERALES', 'Alto'],
                [null, 2, 'Dictamen NOM-016-CRE-2016 (calidad del GLP)', 'Anual', 'OPERACIÓN', 'Medio'],
                ['MUNICIPIO', 3, 'Constancia de compatibilidad de uso de suelo SEDUEM-E-052-2024', 'Único', 'EXPANSIÓN', 'Bajo'],
                ['Secretaría de Economía', 4, 'Aviso de importación', 'Por evento', 'LOGÍSTICA', 'Medio'],
            ],
            'vencimientos' => [['Nombre del documento', 'Fecha de Emisión', 'Fecha de Vigencia']],
        ]);

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--tipo' => 'Almacenamiento', '--hoja' => 'Terminal ALCOM'])
            ->expectsOutputToContain('hoja «Terminal ALCOM» · encabezados en la fila 3')
            ->expectsOutputToContain('ESTATUS ACTUAL')
            ->expectsOutputToContain('«Secretaría de Economía» → SECRETARÍA DE ECONOMÍA')
            ->expectsOutputToContain('«Pago de supervisión CNE» → «Pago de supervisión»')
            ->expectsConfirmation('Se va a guardar: plantillas nuevas: 4, actualizadas: 0, iguales: 0; activos: 1, requerimientos nuevos: 4. ¿Continuar?', 'yes')
            ->assertSuccessful();

        // «RIESGO» llena el nivel de riesgo igual que «Nivel de riesgo» en Transporte.
        $pago = $this->template('Pago de supervisión');
        $this->assertSame(['CNE', 'alta', 'TRAMITES FEDERALES'], [$pago->authority, $pago->priority, $pago->responsible_area]);
        $nom = $this->template('Dictamen NOM-016-CRE-2016 (calidad del GLP)');
        $this->assertSame(['CNE', 'media'], [$nom->authority, $nom->priority]);
        $this->assertSame('baja', $this->template('Constancia de compatibilidad de uso de suelo SEDUEM-E-052-2024')->priority);

        // «Secretaría» contiene las letras «cre», pero no es la CRE.
        $this->assertSame('SECRETARÍA DE ECONOMÍA', $this->template('Aviso de importación')->authority);

        $this->assertSame(4, AssetRequirement::where('asset_id', $this->terminal)->count());
    }

    public function test_lee_el_formato_de_importacion_con_la_columna_responsable(): void
    {
        // Como el Excel de Importación (15-dic-2026): «RESPONSABLE» en lugar de «Área
        // responsable», Dependencia y Frecuencia vacías, y una lista de autoridades en el nombre.
        if (! DB::table('asset_types')->where('name', 'Importación')->exists()) {
            DB::table('asset_types')->insert(['name' => 'Importación', 'slug' => 'importacion', 'priority_level' => 1, 'warning_days' => 60, 'danger_days' => 30]);
        }

        $path = $this->xlsx(['Importación' => [
            ['Expediente Único para Importación'],
            ['Número de Permiso SENER:', null, '1702C126001167'],
            ['DEPENDENCIA', '#', 'CUMPLIMIENTO NORMATIVO', 'FRECUENCIA', 'NIVEL DE RIESGO', 'RESPONSABLE'],
            [null, 2, 'Permiso de importación SENER', null, 'Alto', 'Permisos y Licencias'],
            [null, 12, 'Permisos CNE / SENER / SICT vigentes de terceros (transporte, almacenamiento, distribución)', null, 'Alto', 'Permisos y Licencias'],
            [null, 15, 'Reporte de Consumo del permiso (semanal)', null, 'Alto', 'Gerente de nuevos proyectos'],
        ]]);

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--tipo' => 'Importación', '--hoja' => 'Importación'])
            ->expectsOutputToContain('encabezados en la fila 3')
            ->doesntExpectOutputToContain('Permisos / SENER')
            ->expectsConfirmation('Se va a guardar: plantillas nuevas: 3, actualizadas: 0, iguales: 0; activos: 0, requerimientos nuevos: 0. ¿Continuar?', 'yes')
            ->assertSuccessful();

        // La CNE de la lista se queda; «RESPONSABLE» llena el área; lo vacío queda sin dato.
        $terceros = $this->template('Permisos CNE / SENER / SICT vigentes de terceros (transporte, almacenamiento, distribución)');
        $this->assertSame(['PERMISOS Y LICENCIAS', 'alta', null, null], [$terceros->responsible_area, $terceros->priority, $terceros->authority, $terceros->description]);
        $this->assertSame('GERENTE DE NUEVOS PROYECTOS', $this->template('Reporte de Consumo del permiso (semanal)')->responsible_area);
    }

    public function test_pide_la_hoja_y_el_tipo_cuando_faltan_o_no_existen(): void
    {
        $path = $this->xlsx([
            'TRA-OM'            => [['CUMPLIMIENTO NORMATIVO', 'FRECUENCIA'], ['Acta Constitutiva', 'Único']],
            'CENTRAL DE GUARDA' => [['CUMPLIMIENTO NORMATIVO', 'FRECUENCIA'], ['Contrato CFE', 'Único']],
            'Hoja1'             => [['Borrador']],
        ], hidden: ['Hoja1']);

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--tipo' => 'Transporte'])
            ->expectsOutputToContain('El archivo tiene varias hojas: elige una con --hoja.')
            ->expectsOutput('Hojas: TRA-OM, CENTRAL DE GUARDA')
            ->assertFailed();

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--tipo' => 'Barcos', '--hoja' => 'TRA-OM'])
            ->expectsOutputToContain('No existe el tipo de activo «Barcos».')
            ->expectsOutputToContain('Tipos de activo: ')
            ->assertFailed();

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--hoja' => 'TRA-OM'])
            ->expectsOutputToContain('Falta --tipo')
            ->assertFailed();

        $this->artisan('requirements:import-checklist', ['archivo' => $path, '--tipo' => 'Transporte', '--hoja' => 'central de guarda', '--dry-run' => true])
            ->expectsOutputToContain('Contrato CFE')
            ->assertSuccessful();

        $this->assertSame(0, RequirementTemplate::count());
    }
}
