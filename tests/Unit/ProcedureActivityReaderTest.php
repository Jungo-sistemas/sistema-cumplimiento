<?php

namespace Tests\Unit;

use App\Services\ProcedureActivityReader;
use PHPUnit\Framework\TestCase;

/**
 * Lector de pasos de los procedimientos P subidos en Word o PDF. Los textos son inventados: los
 * procedimientos reales son confidenciales y no se suben al repositorio.
 */
class ProcedureActivityReaderTest extends TestCase
{
    public function test_lee_cada_paso_con_sus_campos_sin_encabezados_ni_pies(): void
    {
        $pages = [
            "VIGÍA · Procedimiento de prueba\nCódigo: P-TST-001\n"
            . "1. Objetivo\nDescribir la recepción.\n"
            . "Descripción del proceso / Actividades\n"
            . "Paso 1. Recepción del carrotanque\n"
            . "Responsable: Jefe de patio\n"
            . "Quién: Operador de patio.\n"
            . "Qué: Recibe el carrotanque\ny revisa los sellos.\n"
            . "Cómo:\n1. Verifica el número del carro.\n2.Revisa los sellos\ncontra la guía.\n"
            . "Página 1 de 2",
            "VIGÍA · Procedimiento de prueba\nCódigo: P-TST-001\n"
            . "Cuándo: Al llegar el tren.\n"
            . "Dónde: Patio 3.\n"
            . "Evidencia requerida: Formato F-\nALC-005 firmado.\n"
            . "Paso 2. Descarga\n"
            . "Responsable: Operador\n"
            . "Qué: Descarga el producto.\n"
            . "Resultado / Entregable\nCarrotanque descargado.\n"
            . "Página 2 de 2",
        ];

        $steps = ProcedureActivityReader::steps($pages);

        $this->assertCount(2, $steps);
        $this->assertSame([
            'numero' => '1', 'titulo' => 'Recepción del carrotanque', 'responsable' => 'Jefe de patio',
            'quien' => 'Operador de patio.', 'que' => 'Recibe el carrotanque y revisa los sellos.',
            'como' => ['1. Verifica el número del carro.', '2. Revisa los sellos contra la guía.'],
            'cuando' => 'Al llegar el tren.', 'donde' => 'Patio 3.', 'evidencia' => 'Formato F-ALC-005 firmado.', 'otros' => [], 'encabezado' => [],
            'parte_de' => '',
        ], $steps[0]);
        $this->assertSame(['2', 'Descarga', 'Operador', 'Descarga el producto.'], [$steps[1]['numero'], $steps[1]['titulo'], $steps[1]['responsable'], $steps[1]['que']]);
        $this->assertSame('', $steps[1]['evidencia']); // lo de "Resultado / Entregable" ya no es del paso
    }

    public function test_plantilla_anterior_y_etiquetas_propias_del_paso(): void
    {
        $steps = ProcedureActivityReader::steps(["Descripción del proceso / Actividades\n"
            . "1. Revisión de documentos\n"
            . "Responsable: Analista fiscal\n"
            . "Qué: Revisa que la factura esté completa.\n"
            . "Cómo — Preparación: Junta la factura y el pedido.\n"
            . "Cómo — Revisión: Compara los montos.\n"
            . "Riesgo de Seguridad y Sanciones: Multa del SAT\nsi no se corrige.\n"
            . "2. Archivo\n"
            . "Responsable: Auxiliar\n"
            . "Evidencia: Expediente digital.\n"]);

        $this->assertCount(2, $steps);
        $this->assertSame(['1', 'Revisión de documentos'], [$steps[0]['numero'], $steps[0]['titulo']]);
        $this->assertSame(['Preparación: Junta la factura y el pedido.', 'Revisión: Compara los montos.'], $steps[0]['como']);
        $this->assertSame([['etiqueta' => 'Riesgo de Seguridad y Sanciones', 'texto' => 'Multa del SAT si no se corrige.']], $steps[0]['otros']);
        $this->assertSame(['2', 'Archivo', 'Expediente digital.'], [$steps[1]['numero'], $steps[1]['titulo'], $steps[1]['evidencia']]);
    }

    public function test_omite_la_funcion_transversal_sin_pegarla_al_paso_anterior(): void
    {
        $steps = ProcedureActivityReader::steps(["Descripción del proceso / Actividades\n"
            . "Paso 1. Atención al cliente\n"
            . "Responsable: Ejecutivo de cuenta\n"
            . "Qué: Atiende la solicitud.\n"
            . "Evidencia requerida: Correo con la\nrespuesta al cliente.\n"
            . "Función Transversal — Calidad (supervisión durante toda la\njornada)\n"
            . "Responsable: Gerente de calidad\n"
            . "Qué: Revisa todos los pasos.\n"
            . "Paso 2. Seguimiento\n"
            . "Responsable: Ejecutivo de cuenta\n"
            . "Qué: Da seguimiento al pago.\n"]);

        $this->assertSame(['1', '2'], array_column($steps, 'numero'));
        $this->assertSame('Correo con la respuesta al cliente.', $steps[0]['evidencia']);
        $this->assertSame('Da seguimiento al pago.', $steps[1]['que']);
    }

    public function test_lee_los_pasos_con_letra_como_1a_y_1b(): void
    {
        $steps = ProcedureActivityReader::steps(["Descripción del proceso / Actividades\n"
            . "Detonante del proceso:\nUn documento nuevo o un cambio.\n"
            . "Paso 1A. Alta del documento\n"
            . "Responsable: Propietario\n"
            . "Qué: Captura el documento nuevo.\n"
            . "Paso 1b. Edición del documento\n"
            . "Responsable: Propietario\n"
            . "Qué: Edita el documento vigente.\n"
            . "Paso 2. Baja del documento\n"
            . "Responsable: Control de documentos\n"]);

        // "1b" se muestra como "1B"; lo de antes del primer paso (el detonante) no es paso.
        $this->assertSame(['1A', '1B', '2'], array_column($steps, 'numero'));
        $this->assertSame(['Alta del documento', 'Captura el documento nuevo.'], [$steps[0]['titulo'], $steps[0]['que']]);
        $this->assertSame('Edita el documento vigente.', $steps[1]['que']);
    }

    public function test_la_etiqueta_entre_el_titulo_y_el_responsable_no_se_pega_al_titulo(): void
    {
        $steps = ProcedureActivityReader::steps(["Descripción del proceso / Actividades\n"
            . "Paso 1. Aviso a los destinatarios y registro de\nlectura\n"
            . "Aplica a: documentos nuevos o modificados.\n"
            . "Responsable: Propietario\n"
            . "Qué: Avisa al personal.\n"
            . "Paso 2. Baja\n"
            . "Aplica a: documentos que ya no se usan,\nsin excepción.\n"
            . "Responsable: Control de documentos\n"]);

        // El título en dos renglones se sigue uniendo; "Aplica a:" (aunque siga en otro renglón) va aparte.
        $this->assertSame(['Aviso a los destinatarios y registro de lectura', 'Baja'], array_column($steps, 'titulo'));
        $this->assertSame(['Aplica a: documentos nuevos o modificados.'], $steps[0]['encabezado']);
        $this->assertSame(['Aplica a: documentos que ya no se usan, sin excepción.'], $steps[1]['encabezado']);
        $this->assertSame(['Propietario', 'Avisa al personal.'], [$steps[0]['responsable'], $steps[0]['que']]);
    }

    public function test_solo_aplica_a_va_aparte_aunque_el_titulo_y_la_etiqueta_ocupen_dos_renglones(): void
    {
        $steps = ProcedureActivityReader::steps(["Descripción del proceso / Actividades\n"
            . "Paso 1. Registro del pedido en el\nsistema\n"
            . "Aplica a: pedidos nacionales y de\nimportación.\n"
            . "Responsable: Compras\n"
            . "Paso 2. Alta del pedido en el sistema\nSAP: liberación\n"
            . "Responsable: Compras\n"
            . "Paso 3. Cierre\nAplica a: pedidos abiertos.\nAplica para: Compras y Almacén.\n"
            . "Responsable: Compras\n"]);

        // Paso 1: "Responsable:" llega en el 4.º renglón y el paso no se pierde. Paso 2: "SAP:" no es
        // "Aplica a:", es el segundo renglón del título. Paso 3: dos "Aplica" seguidos, cada uno aparte.
        $this->assertSame(['Registro del pedido en el sistema', 'Alta del pedido en el sistema SAP: liberación', 'Cierre'], array_column($steps, 'titulo'));
        $this->assertSame([['Aplica a: pedidos nacionales y de importación.'], [], ['Aplica a: pedidos abiertos.', 'Aplica para: Compras y Almacén.']], array_column($steps, 'encabezado'));
    }

    public function test_cada_subpaso_es_un_paso_y_guarda_de_que_paso_es_parte(): void
    {
        $steps = ProcedureActivityReader::steps(["Descripción del proceso / Actividades\n"
            . "PASO 1. Difusión en redes sociales\n"
            . "Responsable: Ejecutivo de marketing\n"
            . "1.1 Publicación del calendario mensual\n"
            . "Responsable: Ejecutivo de marketing\n"
            . "Qué: Publica el calendario aprobado.\n"
            . "Cómo: Revisa el calendario.\n1.1 Programa las publicaciones.\n"
            . "Cuándo: Cada mes.\n"
            . "Dónde: Redes sociales.\n"
            . "Evidencia requerida: Bitácora de publicaciones.\n"
            . "1.2 Campañas pagadas\n"
            . "Responsable: Ejecutivo de marketing\n"
            . "Qué: Activa las campañas.\n"
            . "PASO 2. Configuración de canales\n"
            . "Responsable: Equipo de marketing\n"
            . "Qué: Configura cada canal.\n"
            . "PASO 3. Producción de artes\n"
            . "Responsable: Diseño\n"
            . "3.1 Solicitud de arte\n"
            . "Responsable: Gerente\n"
            . "Qué: Pide el arte.\n"]);

        // Los PASO 1 y 3 no traen campos propios: no son pasos; sus subpasos sí, con el paso que los contiene.
        $this->assertSame(['1.1', '1.2', '2', '3.1'], array_column($steps, 'numero'));
        $this->assertSame(['Paso 1. Difusión en redes sociales', 'Paso 1. Difusión en redes sociales', '', 'Paso 3. Producción de artes'], array_column($steps, 'parte_de'));
        // El punto "1.1" de Cómo no tiene "Responsable:" después: se queda en el Cómo, no es un subpaso.
        $this->assertSame(['Revisa el calendario.', '1.1 Programa las publicaciones.'], $steps[0]['como']);
        $this->assertSame(['Ejecutivo de marketing', 'Publica el calendario aprobado.', 'Bitácora de publicaciones.'], [$steps[0]['responsable'], $steps[0]['que'], $steps[0]['evidencia']]);
    }

    public function test_un_punto_de_como_justo_antes_del_siguiente_paso_no_es_subpaso(): void
    {
        $steps = ProcedureActivityReader::steps(["Descripción del proceso / Actividades\n"
            . "Paso 2. Revisión\n"
            . "Responsable: Jefe de área\n"
            . "Cómo:\n2.1 Revisa la firma.\n"
            . "Paso 3. Archivo\n"
            . "Responsable: Jefe de área\n"
            . "Qué: Archiva el expediente.\n"]);

        // El "Responsable:" que sigue al punto 2.1 es del Paso 3: el punto se queda en el Cómo del Paso 2.
        $this->assertSame(['2', '3'], array_column($steps, 'numero'));
        $this->assertSame(['2.1 Revisa la firma.'], $steps[0]['como']);
    }

    public function test_subpaso_con_el_numero_pegado_y_el_aplica_a_de_su_paso(): void
    {
        $steps = ProcedureActivityReader::steps(["Descripción del proceso / Actividades\n"
            . "PASO 1. Producción de artes\n"
            . "Aplica a: piezas impresas.\n"
            . "Responsable: Diseño\n"
            . "1.1Solicitud de arte\n"
            . "Responsable: Gerente\n"
            . "Qué: Pide el arte.\n"
            . "Función Transversal — Calidad\n"
            . "Responsable: Gerente de calidad\n"
            . "1.2 Entrega del arte\n"
            . "Aplica a: solo eventos.\n"
            . "Responsable: Diseño\n"
            . "Qué: Entrega el arte.\n"]);

        // "1.1Solicitud" (el PDF pegó el número) también es subpaso; la Función Transversal de en medio no le
        // quita al 1.2 su "Parte de"; el "Aplica a" del paso va primero en cada subpaso, antes del suyo.
        $this->assertSame(['1.1', '1.2'], array_column($steps, 'numero'));
        $this->assertSame(['Solicitud de arte', 'Entrega del arte'], array_column($steps, 'titulo'));
        $this->assertSame(['Paso 1. Producción de artes', 'Paso 1. Producción de artes'], array_column($steps, 'parte_de'));
        $this->assertSame([['Aplica a: piezas impresas.'], ['Aplica a: piezas impresas.', 'Aplica a: solo eventos.']], array_column($steps, 'encabezado'));
    }

    public function test_bytes_que_no_son_utf8_no_rompen_la_lectura(): void
    {
        // "\xF3" es una "ó" que no viene en UTF-8 (así la dejan algunas fuentes del PDF): sale "?" y el paso se lee.
        $steps = ProcedureActivityReader::steps(["Descripción del proceso / Actividades\n"
            . "Paso 1. Recepci\xF3n del carro\n"
            . "Responsable: Jefe de patio\n"
            . "Qué: Recibe el carro.\n"]);

        $this->assertSame(['Recepci?n del carro', 'Jefe de patio', 'Recibe el carro.'], [$steps[0]['titulo'], $steps[0]['responsable'], $steps[0]['que']]);
    }

    public function test_sin_pasos_no_regresa_nada(): void
    {
        $this->assertSame([], ProcedureActivityReader::steps([]));
        $this->assertSame([], ProcedureActivityReader::steps(["Objetivo\n1. Alcance\nAplica a todo el personal.\n"]));
    }
}
