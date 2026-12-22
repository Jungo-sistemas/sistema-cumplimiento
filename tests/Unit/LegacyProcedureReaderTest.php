<?php

namespace Tests\Unit;

use App\Services\LegacyProcedureReader;
use PHPUnit\Framework\TestCase;

/**
 * Lector de puntos de los procedimientos heredados (REG-): temas "a)", puntos "1." y subpuntos "1.1"
 * en la sección "I. Actividades:". Los textos son inventados: los procedimientos reales son
 * confidenciales y no se suben al repositorio.
 */
class LegacyProcedureReaderTest extends TestCase
{
    public function test_cada_punto_es_un_paso_con_su_tema_y_sus_subpuntos(): void
    {
        $pages = [
            "DOCUMENTO CONFIDENCIAL 1 02/10/26\nCLAVE:\nREG-TST-316\nCOMPULSAS DE CARTERA",
            "DOCUMENTO CONFIDENCIAL 2 02/10/26\nI. Objetivo:\nOrdenar las compulsas.\n"
            . "II.Tópicos:\na)Compulsas\nb)Depuración de saldos\n"
            . "IV.Anexos:\n1.Método de selección",
            "DOCUMENTO CONFIDENCIAL 3 02/10/26\nI. Actividades:\n"
            . "a)Compulsas\n"
            . "1.El Jefe Administrativo propondrá la cartera a compulsar\nen el mes de junio. NCM\n"
            . "2.El Auxiliar enviará las compulsas al cliente.\n"
            . "2.1Si el cliente no contesta, lo llamará por teléfono.\n"
            . "2.2El Auxiliar guardará las respuestas\nen OneDrive.\n"
            . "10\nREGLAMENTO PARA COMPULSAS Y\nDEPURACION DE CARTERA",
            "DOCUMENTO CONFIDENCIAL 4 02/10/26\n"
            . "b)Depuración de saldos NCM\n"
            . "1.El Auxiliar aplicará los saldos menores a 100 pesos.\n"
            . "Anexo 1: “Método de selección”\n"
            . "1.El Jefe Administrativo propondrá la cartera a compulsar.",
        ];

        $steps = LegacyProcedureReader::steps($pages);

        $this->assertSame(['a.1', 'a.2', 'b.1'], array_column($steps, 'numero'));
        $this->assertSame([
            'numero' => 'a.1', 'titulo' => 'El Jefe Administrativo propondrá la cartera a compulsar en el mes de junio. NCM',
            'responsable' => '', 'quien' => '', 'que' => '', 'como' => [], 'cuando' => '', 'donde' => '', 'evidencia' => '',
            'otros' => [], 'encabezado' => [], 'parte_de' => 'a) Compulsas', 'ncm' => true,
        ], $steps[0]);
        // Los subpuntos van dentro de su punto; el número de página y el título del pie no se pegan.
        $this->assertSame('El Auxiliar enviará las compulsas al cliente.', $steps[1]['titulo']);
        $this->assertSame(['2.1 Si el cliente no contesta, lo llamará por teléfono.', '2.2 El Auxiliar guardará las respuestas en OneDrive.'], $steps[1]['como']);
        $this->assertFalse($steps[1]['ncm']);
        // NCM en el título del tema: todos sus puntos lo llevan. El anexo que repite un punto ya no cuenta.
        $this->assertSame('b) Depuración de saldos NCM', $steps[2]['parte_de']);
        $this->assertTrue($steps[2]['ncm']);
    }

    public function test_un_punto_que_solo_es_titulo_se_divide_en_sus_subpuntos(): void
    {
        $steps = LegacyProcedureReader::steps(["I.Actividades:\n"
            . "a)Agencia de Seguridad (ASEA)\n"
            . "1.Manifestación de Impacto Ambiental\n"
            . "1.1El Gerente de UN asegurará las condicionantes del oficio.\n"
            . "1.2El Gerente de Seguridad llevará la bitácora de residuos.\n"
            . "2.El Gerente de UN presentará el informe anual.\n"
            . "2.1Lo agregará en el Anexo 1.",
        ]);

        $this->assertSame(['a.1.1', 'a.1.2', 'a.2'], array_column($steps, 'numero'));
        $this->assertSame('El Gerente de UN asegurará las condicionantes del oficio.', $steps[0]['titulo']);
        $this->assertSame('a) Agencia de Seguridad (ASEA) · 1. Manifestación de Impacto Ambiental', $steps[0]['parte_de']);
        $this->assertSame([], $steps[0]['como']);
        // El punto 2 sí es una obligación completa: sus subpuntos siguen dentro de él.
        $this->assertSame(['2.1 Lo agregará en el Anexo 1.'], $steps[2]['como']);
        $this->assertSame('a) Agencia de Seguridad (ASEA)', $steps[2]['parte_de']);
    }

    public function test_los_incisos_de_un_punto_no_abren_un_tema(): void
    {
        $steps = LegacyProcedureReader::steps(["a)Generales\n"
            . "1.Todas las compras se harán por licitación.\n"
            . "I. Actividades:\n"
            . "b)Archivos\n"
            . "1.El Contador llevará un archivo general:\n"
            . "a)Egresos: estado de cuenta del banco.\n"
            . "c)Activo Fijo: las facturas de activo fijo.\n"
            . "2.El Contador renovará estas partidas:\n"
            . "d)Seguros\ne)Fianzas\n"
            . "c)Actividades mensuales\n"
            . "Dentro de las actividades del Contador está la revisión\nde las cuentas de balance.\n"
            . "1.Bancos. Realizar las conciliaciones bancarias.",
        ]);

        // "I. Actividades:" puede llegar después del tema a); "a)Egresos:", "c)Activo Fijo:" y la lista
        // "d)Seguros", "e)Fianzas" son parte del punto; el tema c) trae un párrafo antes de su punto 1.
        $this->assertSame(['a.1', 'b.1', 'b.2', 'c.1'], array_column($steps, 'numero'));
        $this->assertSame('El Contador llevará un archivo general: a)Egresos: estado de cuenta del banco. c)Activo Fijo: las facturas de activo fijo.', $steps[1]['titulo']);
        $this->assertSame('El Contador renovará estas partidas: d)Seguros e)Fianzas', $steps[2]['titulo']);
        $this->assertSame(['c) Actividades mensuales', 'Bancos. Realizar las conciliaciones bancarias.'], [$steps[3]['parte_de'], $steps[3]['titulo']]);
    }

    public function test_un_solo_tema_no_se_confunde_con_la_lista_de_topicos(): void
    {
        $steps = LegacyProcedureReader::steps(["II.Tópicos:\na)Compulsas\nIV.Anexos:\n1.Método de selección\n"
            . "I. Actividades:\na)Compulsas\n1.El Jefe propondrá la cartera.\n2.El Auxiliar enviará las compulsas.",
        ]);

        $this->assertSame(['a.1', 'a.2'], array_column($steps, 'numero'));
        $this->assertSame('El Jefe propondrá la cartera.', $steps[0]['titulo']);
    }

    public function test_en_un_documento_corto_el_tema_al_inicio_de_pagina_no_es_encabezado(): void
    {
        // 4 páginas: con 2 repeticiones ya parece encabezado. Cada tema sale en Tópicos y al abrir una página.
        $steps = LegacyProcedureReader::steps([
            "DOCUMENTO CONFIDENCIAL 1\nREG-TST-001",
            "DOCUMENTO CONFIDENCIAL 2\nII.Tópicos:\na)Compulsas\nb)Depuración de saldos\nIII.Indicadores:\n1.Cartera compulsada",
            "DOCUMENTO CONFIDENCIAL 3\na)Compulsas\n1.El Jefe propondrá la cartera.",
            "DOCUMENTO CONFIDENCIAL 4\nb)Depuración de saldos\n1.El Auxiliar aplicará los saldos menores.",
        ]);

        $this->assertSame(['a.1', 'b.1'], array_column($steps, 'numero'));
        $this->assertSame('b) Depuración de saldos', $steps[1]['parte_de']);
    }

    public function test_la_seccion_termina_en_su_anexo_o_en_otra_seccion_no_en_un_anexo_citado(): void
    {
        $steps = LegacyProcedureReader::steps(["a)Compulsas\n"
            . "1.El Auxiliar registrará las respuestas en el\n"
            . "Anexo 2: “Control de compulsas” y las archivará.\n"
            . "2.El Jefe revisará el resultado.\n"
            . "II.Indicadores:\nCartera compulsada al 100%",
        ]);

        // El "Anexo 2:" cortado a media frase es parte del punto 1; "II.Indicadores:" ya no es del punto 2.
        $this->assertSame(['a.1', 'a.2'], array_column($steps, 'numero'));
        $this->assertSame('El Auxiliar registrará las respuestas en el Anexo 2: “Control de compulsas” y las archivará.', $steps[0]['titulo']);
        $this->assertSame('El Jefe revisará el resultado.', $steps[1]['titulo']);
    }

    public function test_titulo_de_tema_en_dos_renglones_y_ncm_en_mayusculas_o_en_el_ultimo_subpunto(): void
    {
        $steps = LegacyProcedureReader::steps(["a)Agencia de Seguridad, Energía y Ambiente\n"
            . "(ASEA) NCM\n"
            . "1.El Gerente presentará el informe anual.\n"
            . "b)Permisos\n"
            . "1.El Gerente tramitará los permisos ante la\nASEA, SEMARNAT. NCM\n"
            . "2.El Auxiliar enviará las compulsas.\n2.1Si no contesta, llamará.\n2.2Guardará las respuestas. NCM\n"
            . "3.El Auxiliar archivará los acuses.",
        ]);

        $this->assertSame('a) Agencia de Seguridad, Energía y Ambiente (ASEA) NCM', $steps[0]['parte_de']);
        $this->assertTrue($steps[0]['ncm']);
        // El renglón en mayúsculas con NCM es texto del punto, no el pie de la página.
        $this->assertSame('El Gerente tramitará los permisos ante la ASEA, SEMARNAT. NCM', $steps[1]['titulo']);
        $this->assertTrue($steps[1]['ncm']);
        // El NCM del último subpunto marca a su punto; el punto 3 no lo trae.
        $this->assertSame([true, false], [$steps[2]['ncm'], $steps[3]['ncm']]);
    }

    public function test_sin_temas_con_puntos_no_hay_pasos(): void
    {
        // Solo la lista de Tópicos (sin puntos) y un procedimiento P: no es un REG con actividades.
        $this->assertSame([], LegacyProcedureReader::steps(["II.Tópicos:\na)Compulsas\nb)Depuración\nIII.Indicadores:\n1.Cartera compulsada"]));
        $this->assertSame([], LegacyProcedureReader::steps(["Paso 1. Recepción\nResponsable: Jefe de patio\nQué: Recibe el carro."]));
    }

    public function test_temas_con_punto_final_en_mayuscula_o_con_ncm_tras_dos_puntos(): void
    {
        $steps = LegacyProcedureReader::steps(["Actividades :\n"
            . "A) Programa de visita mensual.\n"
            . "1. El Director actualizará la lista de clientes.\n"
            . "b) Reclutamiento de operadores: NCM\n"
            . "1. El Auxiliar generará el flujo de vacantes.",
        ]);

        $this->assertSame(['a.1', 'b.1'], array_column($steps, 'numero'));
        $this->assertSame(['A) Programa de visita mensual.', 'b) Reclutamiento de operadores: NCM'], array_column($steps, 'parte_de'));
        $this->assertSame([false, true], array_column($steps, 'ncm'));
    }

    public function test_puntos_numerados_con_parentesis_guion_numero_repetido_o_sin_punto(): void
    {
        $steps = LegacyProcedureReader::steps(["I. Actividades:\n"
            . "a) Generales\n"
            . "1) Auditoría documental: revisa la cartera activa.\n"
            . "2) Cartera legal: revisa la cartera vencida.\n"
            . "b) Cierre de operación\n"
            . "1.- Limpieza de vehículos: los operadores limpiarán sus carros.\n"
            . "2-. Carga a la corriente: conectarán los vagones.\n"
            . "c) Niveles de inventario\n"
            . "1. 1. El Gerente revisará cada mes:\n"
            . "2) Las piezas de mayor consumo.\n"
            . "2. El Director autorizará el inventario.\n"
            . "d) Junta de apertura\n"
            . "El Coordinador reunirá a su personal para revisar:\n"
            . "1 Uniforme del personal: camisa con logo.\n"
            . "2 Asistencia del personal: de acuerdo con la fase.",
        ]);

        $this->assertSame(['a.1', 'a.2', 'b.1', 'b.2', 'c.1', 'c.2', 'd.1', 'd.2'], array_column($steps, 'numero'));
        $this->assertSame('Carga a la corriente: conectarán los vagones.', $steps[3]['titulo']);
        // El estilo lo pone el primer punto del tema: en un tema con "1." el "2)" es un inciso del punto.
        $this->assertSame('El Gerente revisará cada mes: 2) Las piezas de mayor consumo.', $steps[4]['titulo']);
        $this->assertSame('Uniforme del personal: camisa con logo.', $steps[6]['titulo']);
    }

    public function test_tema_sin_puntos_y_tema_a_que_sigue_otra_numeracion(): void
    {
        // Un tema a) sin puntos (un diagrama): la sección empieza igual y el tema b) se lee.
        $steps = LegacyProcedureReader::steps(["II. Tópicos:\na) Diagrama de actividades\nb) Generales\nIII. Indicadores:\n1. Notas emitidas\n"
            . "I. Actividades:\na) Diagrama de actividades\nREGLAMENTO PARA NOTAS DE CREDITO\n"
            . "b) Generales\n1. El encargado elaborará la nota de crédito.",
        ]);
        $this->assertSame(['b.1'], array_column($steps, 'numero'));
        $this->assertSame('b) Generales', $steps[0]['parte_de']);

        // Word siguió la numeración de una lista anterior: el tema a) empieza en "4.".
        $actividades = "a) Propuesta y seguimiento\n4. Planeación del proyecto\n4.1 Cada verificador será notificado.\n"
            . "4.2 El Jefe publicará el avance.\nb) Informes\n1. El Jefe enviará el informe mensual.";
        $steps = LegacyProcedureReader::steps(["I. Actividades:\n" . $actividades]);
        $this->assertSame(['a.4.1', 'a.4.2', 'b.1'], array_column($steps, 'numero'));
        // Solo justo después del encabezado: si no, un "a)" con "4." no abre la sección.
        $this->assertSame([], LegacyProcedureReader::steps([$actividades]));
    }

    public function test_una_lista_dentro_de_un_punto_no_abre_tema_aunque_traiga_numeros_o_punto_final(): void
    {
        $steps = LegacyProcedureReader::steps(["I. Actividades:\n"
            . "a) Compulsa\n1. El Jefe revisará:\nf) Catálogo de conceptos.\n1. Las cuentas de balance.\n2. El Jefe enviará el correo.\n"
            . "b) Depuración\n1. El Contador revisará lo siguiente:\na) Ingresos\n1. Facturas emitidas.\n"
            . "2. El Contador cerrará el mes.",
        ]);

        // "f)" salta letras con punto final y "a)" va antes del tema en curso: los dos son parte del punto.
        $this->assertSame(['a.1', 'a.2', 'b.1', 'b.2'], array_column($steps, 'numero'));
        $this->assertSame('El Jefe revisará: f) Catálogo de conceptos. 1. Las cuentas de balance.', $steps[0]['titulo']);
        $this->assertSame('El Contador cerrará el mes.', $steps[3]['titulo']);
    }

    public function test_tema_en_mayuscula_al_inicio_de_pagina_en_un_documento_corto(): void
    {
        // 3 páginas: el tema que abre una página y también sale en Tópicos no se quita como encabezado.
        $steps = LegacyProcedureReader::steps([
            "Objetivo: ordenar las visitas.\nI. Actividades:",
            "A) Programa de visita\n1) El Director actualizará la lista.\n2) El Director enviará la lista.",
            "II. Tópicos:\nA) Programa de visita\nIII. Indicadores:\n1. Visitas",
        ]);

        $this->assertSame(['a.1', 'a.2'], array_column($steps, 'numero'));
    }

    public function test_la_palabra_actividades_en_un_renglon_cortado_se_queda_en_el_punto(): void
    {
        $steps = LegacyProcedureReader::steps(["a) Compulsa\n1. El Jefe revisará el diagrama de\nactividades\ny lo firmará."]);

        $this->assertSame('El Jefe revisará el diagrama de actividades y lo firmará.', $steps[0]['titulo']);
    }

    public function test_la_seccion_termina_en_la_lista_de_anexos_aunque_antes_venga_una_firma(): void
    {
        $steps = LegacyProcedureReader::steps(["a) Resumen mensual\n1. El coordinador hará el resumen mensual.\n"
            . "C. Juan Pérez Gerente de Operación\nAnexo 1: Reporte administrativo\nAnexo 2: Pronóstico semanal\n"
            . "Para ingresar, respeta las indicaciones:\n1.- Llevar zapato cerrado.\n2.- Dejar los objetos personales con un familiar.",
        ]);

        // Sin punto final antes de "Anexo 1:" parecería un anexo citado; el "Anexo 2:" que sigue lo confirma como lista.
        $this->assertSame(['a.1'], array_column($steps, 'numero'));
        $this->assertStringNotContainsString('Anexo', $steps[0]['titulo']);
    }

    public function test_un_anexo_sin_espacio_antes_del_numero_tambien_termina_la_seccion(): void
    {
        $steps = LegacyProcedureReader::steps(["a) Ratificación de la ruta\n1. El Jefe de Logística confirmará la ruta.\n"
            . "2. El Jefe de Logística notificará los cambios al cliente.\nAnexo1: Pasos para calcular la ruta",
        ]);

        $this->assertSame(['a.1', 'a.2'], array_column($steps, 'numero'));
        $this->assertSame('El Jefe de Logística notificará los cambios al cliente.', $steps[1]['titulo']);
    }

    public function test_dos_anexos_seguidos_sin_dos_puntos_terminan_la_seccion(): void
    {
        // Después de los anexos viene su contenido: un título y una carta con "1." no deben abrir un tema b).
        $steps = LegacyProcedureReader::steps(["a) Actividades mensuales\n1. El Gerente de Cobranza conciliará los saldos.\n"
            . "Anexo 2  Evidencia de solución a NCM\nAnexo 1 Escalaciones del personal\nb)Suspensión de clientes\n"
            . "Estimado cliente: le invitamos a realizar sus pagos.\n1. Pagar antes del día 5 del mes.",
        ]);

        $this->assertSame(['a.1'], array_column($steps, 'numero'));
        $this->assertStringNotContainsString('Anexo', $steps[0]['titulo']);
    }

    public function test_las_cajas_de_un_diagrama_entre_dos_temas_no_cortan_la_seccion(): void
    {
        // LibreOffice saca como texto las cajas del diagrama del tema a): muchos renglones cortos.
        $diagrama = "Inicio\nEncender\nServidores\nVerificar\nTaquillas, Puntos\nde Venta,\nEncender\nConmutador\nRevisar\nFuncionan?\nFin";
        $steps = LegacyProcedureReader::steps(["Actividades:\na) Diagrama de actividades\n{$diagrama}\n"
            . "b) Inicio de operación\n1. El Responsable encenderá los servidores.\n2. El Responsable avisará al Gerente.",
        ]);

        $this->assertSame(['b.1', 'b.2'], array_column($steps, 'numero'));
    }

    public function test_un_renglon_con_numero_sin_punto_no_le_gana_al_punto_1(): void
    {
        $steps = LegacyProcedureReader::steps(["I. Actividades:\n"
            . "a) Compulsa\nCada mes, cuando el cierre termine y el auditor lo apruebe:\n1 Vez concluido, el Jefe revisa\n"
            . "1. El Jefe enviará el correo.\n2. El Contador cierra.",
        ]);

        $this->assertSame(['a.1', 'a.2'], array_column($steps, 'numero'));
        $this->assertSame('El Contador cierra.', $steps[1]['titulo']);
    }
}
