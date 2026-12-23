<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Módulo encendido
    |--------------------------------------------------------------------------
    |
    | Apagado, App\Cascadeo\CascadeoServiceProvider no registra rutas,
    | migraciones ni comandos, y el menú no muestra el Cascadeo. El código
    | vive en app/Cascadeo y las tablas llevan el prefijo cascadeo_.
    |
    */

    'enabled' => (bool) env('CASCADEO_ENABLED', false),

    // Rol de los usuarios del piloto (dirección, gerentes y supervisores): solo ven el Cascadeo
    'role' => 'kpi',

    /*
    |--------------------------------------------------------------------------
    | Empresas con el módulo "Cascadeo de objetivos"
    |--------------------------------------------------------------------------
    |
    | Piloto: solo MERCANTIL DISTRIBUIDORA. Se configura por id (no por nombre,
    | para que no se rompa si renombran la empresa) y vía .env porque el id
    | cambia entre local y producción. Lista separada por comas: "3" o "3,7".
    | Vacío = el módulo no aparece para nadie, salvo el superadmin.
    |
    */

    'company_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('CASCADEO_COMPANY_IDS', ''))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Admins del Cascadeo
    |--------------------------------------------------------------------------
    |
    | Correos, separados por comas, de los admins que ven el Cascadeo completo y
    | lo operan (captura, cierre de mes, Cargas). Vacío = cualquier admin de la
    | empresa con el módulo Objetivos, como antes (así están local y las pruebas).
    | En producción conviene llenarla: un admin de grupo con portal_modules
    | vacío tiene todos los módulos, Objetivos incluido. No aplica al superadmin.
    |
    */

    'admins' => array_values(array_filter(array_map(
        fn ($email) => strtolower(trim($email)),
        explode(',', (string) env('CASCADEO_ADMINS', ''))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Vista de grupo (objetivos Hoshin de las unidades de negocio)
    |--------------------------------------------------------------------------
    |
    | Árbol de dos niveles: el grupo y sus unidades de negocio, cada una con sus
    | objetivos estratégicos y su meta del año (cascadeo:objetivos-grupo carga el
    | Excel "Hoshins"). Solo consulta. La unidad cuya empresa tiene el Cascadeo
    | (CASCADEO_COMPANY_IDS) liga a su boleta completa para seguir bajando y
    | muestra su cumplimiento del periodo; el resultado del grupo es el promedio
    | de las unidades que tienen resultado (hoy solo MDI; provisional).
    |
    |   directores  correos (CASCADEO_DIRECTORES_GRUPO, separados por comas) de
    |               quienes ven la vista de grupo y, debajo, todo el Cascadeo de
    |               MDI, sin importar su grupo en el sistema (las unidades están
    |               en VIGIA, DAVAL e INTERA). Desde el 23 dic también capturan,
    |               cierran el mes, ven Cargas y validan, como CASCADEO_ADMINS.
    |               Necesitan el módulo Objetivos (o el rol kpi). El superadmin
    |               siempre la ve.
    |   unidades    "Unidad de Negocio" del Excel => nombre de su empresa en el
    |               sistema (null = sin empresa). El orden es el de la pantalla.
    |               Las que no estén aquí se cargan igual, sin empresa.
    |
    */

    'grupo' => [
        // Nombre del nodo de arriba (decisión del 9 dic 2026: INTERA, antes "Grupo Vigía")
        'nombre' => env('CASCADEO_GRUPO_NOMBRE', 'INTERA'),

        'directores' => array_values(array_filter(array_map(
            fn ($email) => strtolower(trim($email)),
            explode(',', (string) env('CASCADEO_DIRECTORES_GRUPO', ''))
        ))),

        // Decisión del 9 dic 2026
        'unidades' => [
            'MDI'            => 'MERCANTIL DISTRIBUIDORA',
            'Kiwigas'        => 'KIWI GAS',
            'GVR'            => 'VILLA DE REYES',
            'Gasolinas'      => 'COMBUSTIBLES TG',
            'Propane'        => 'PROPANE SERVICES',
            'ALCOM'          => 'ALCOM',
            'Migar'          => 'MIGAR',
            'Daval'          => 'DAVAL',
            'Soltrack'       => 'SOLTRACK',
            'Jungo'          => 'JUNGO',
            'Terrenos Vigia' => 'Terrenos Vigia',
            'SAVSA'          => null,
            'Biomex'         => 'BIOMEX',
            'Pacto'          => 'PACTO',
        ],

        /*
        | Leyenda arriba de cada unidad de negocio: qué incluyen sus objetivos, para que quede claro
        | en cuáles todavía hay que trabajar el Tablero de Indicadores (pedido del 18 dic 2026).
        | Por ahora los objetivos de cada empresa son los del Gerente / Director de la unidad.
        */
        'cobertura' => [
            'tipos' => [
                'completo'    => ['label' => 'Incluye: estratégico + operativo', 'short' => 'Estratégico + operativo'],
                'propuesto'   => ['label' => 'Incluye: estratégico + operativo (operativo propuesto con base en el tablero de MDI)', 'short' => 'Operativo propuesto'],
                'estrategico' => ['label' => 'Incluye: solo estratégico (pendiente Tablero de Indicadores)', 'short' => 'Solo estratégico'],
                'pendiente'   => ['label' => 'Pendiente de definir', 'short' => 'Pendiente de definir'],
            ],
            'unidades' => [
                'MDI'            => 'completo',
                'ALCOM'          => 'completo',
                'Migar'          => 'completo',
                'Daval'          => 'completo',
                'Soltrack'       => 'completo',
                'Kiwigas'        => 'propuesto',
                'GVR'            => 'propuesto',
                'Gasolinas'      => 'estrategico',
                'Propane'        => 'estrategico',
                'Jungo'          => 'estrategico',
                'Terrenos Vigia' => 'estrategico',
                'Biomex'         => 'estrategico',
                'Pacto'          => 'estrategico',
                'SAVSA'          => 'pendiente',
            ],
        ],

        /*
        | Objetivos del Hoshin ligados a KPIs de la boleta de la raíz del Cascadeo de su unidad
        | (Dirección MDI): unidad => [No. del Excel => claves de KPI]. Con la liga, la vista de
        | grupo muestra la meta y el real del periodo elegido y el cumplimiento, como la boleta.
        | Sin liga (litros por ATQ y por EC, plantas, procesos: no hay KPI), solo el texto.
        | Por No. del Excel: si renumeran, cascadeo:objetivos-grupo avisa. Decisión del 9 dic 2026.
        */
        'kpis' => [
            'MDI' => [
                1  => ['utilidad_neta'],
                2  => ['tir'],
                3  => ['atq_nuevos'],
                4  => ['ec_nuevas'],
                8  => ['nps'],
                9  => ['cobertura_posiciones'],
                10 => ['accidentes', 'incidentes'],
                12 => ['cumplimiento_regulatorio', 'cumplimiento_en_tiempo'],
                13 => ['contingencias_fiscales', 'obligaciones_fiscales'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Zonas medidas (piloto)
    |--------------------------------------------------------------------------
    |
    | El árbol tiene el organigrama completo (cascadeo:organigrama), pero solo
    | estas zonas reciben datos: sus supervisores también, y su región y la
    | dirección se marcan medidas y suman solo estas zonas (litros, utilidad,
    | margen, eficiencia, cartera). Las demás aparecen en el resumen como
    | "Fuera del piloto". Claves de zona del cubo, separadas por comas: "06-01";
    | "*" mide todas las zonas del organigrama (decisión del 11 nov 2026: las 23).
    | Al cambiarla hay que volver a correr cascadeo:organigrama y las cargas.
    |
    */

    'zonas_medidas' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CASCADEO_ZONAS_MEDIDAS', ''))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Semáforo (% de cumplimiento)
    |--------------------------------------------------------------------------
    |
    | Igual que el prototipo: >= verde → en meta · >= naranja → requiere
    | atención · por debajo → fuera de meta.
    |
    */

    'semaforo' => [
        'verde'   => 100,
        'naranja' => 80,
    ],

    /*
    |--------------------------------------------------------------------------
    | Piso y tope del cumplimiento (decisión del 2 nov 2026)
    |--------------------------------------------------------------------------
    |
    | Cada KPI califica entre el piso y el tope: un solo KPI no puede cargar
    | la calificación general (nuevos clientes de Wong: 3,483 %) ni restarle
    | a los demás (utilidad de Salas: −109 %). La boleta muestra también el %
    | real. null = sin piso o sin tope.
    |
    | Conteos donde menos es mejor (kpis_conteo): (meta + 1) ÷ (real + 1),
    | para que una meta de 0 no sea todo o nada: 0 → 100 %, 1 → 50 %,
    | 2 → 33 %; con meta 5, 10 → 55 %.
    |
    */

    'cumplimiento' => [
        'piso' => 0,
        'tope' => 150,
    ],

    'kpis_conteo' => ['accidentes', 'incidentes', 'accidentes_incidentes'],

    /*
    | KPIs de la ficha que todavía no se miden (Excel de permisos del piloto: "No usar en piloto";
    | NPS: "todavía no se mide"). Se muestran como "No se mide" y no entran en la calificación
    | aunque tengan meta o resultado; su peso se reparte entre los demás. Decisión del 25 nov 2026.
    */
    'kpis_no_medidos' => [
        'contingencias_fiscales', 'obligaciones_fiscales',
        'cumplimiento_regulatorio', 'cumplimiento_en_tiempo',
        'nps',
    ],

    /*
    | KPIs que se calculan con las boletas de sus reportes directos, no se capturan:
    | "Cumplimiento de objetivos individuales" de dirección = promedio del cumplimiento general de
    | sus regiones (Excel de permisos: "automatizar con la suma de sus reportes directos").
    */
    'kpis_de_reportes_directos' => ['cumplimiento_objetivos'],

    /*
    | Quién captura y quién valida los reales de captura manual (Excel de permisos del piloto,
    | 25 nov 2026). Las metas solo las captura el admin. Lo que captura alguien que no es admin
    | queda "por validar" y no cuenta en la boleta hasta que se valida.
    |
    |   por_nivel     KPI => nivel: el responsable de un nodo de ese nivel captura ese KPI en su
    |                 nodo y en los de abajo (el gerente de zona, accidentes e incidentes de sus
    |                 supervisores; la zona, la región y la dirección se suman solas al validar).
    |                 ATQs/EC nuevos y SLA los capturan dirección y el admin (27 nov).
    |   valida_nivel  los responsables de ese nivel validan todo lo de su rama (dirección: Fede).
    |                 Lo que ellos mismos capturan en su rama se guarda ya validado.
    |
    | A personas sin nodo (p. ej. RH para rotación y cobertura) se les da permiso con
    | cascadeo:permisos. Los proyectos MDI llegarán por una conexión automática (pendiente). El
    | admin de la empresa también valida.
    */
    'captura' => [
        'por_nivel' => [
            'accidentes'  => 'zona',
            'incidentes'  => 'zona',
            'atq_nuevos'  => 'direccion',
            'ec_nuevas'   => 'direccion',
            'sla_surtido' => 'direccion',
        ],
        'valida_nivel' => 'direccion',
    ],

    /*
    |--------------------------------------------------------------------------
    | Prorrateo de metas
    |--------------------------------------------------------------------------
    |
    | KPIs de flujo (se acumulan durante el mes): a mitad de mes se comparan
    | contra la meta prorrateada al corte por días hábiles (lunes a sábado),
    | como el dashboard KPI. Los de saldo (cartera) y los porcentajes no se
    | prorratean.
    |
    */

    'prorrateo_kpis' => [
        'litros_vendidos', 'litros_nuevos_clientes', 'utilidad_neta', 'margen_contribucion', 'gasto_operativo',
    ],

    /*
    |--------------------------------------------------------------------------
    | Vista anual: cómo se acumula cada KPI
    |--------------------------------------------------------------------------
    |
    | Por omisión: litros, dinero y conteos se suman (enero al mes elegido);
    | porcentajes y puntos se promedian. Aquí van las excepciones:
    | suma · promedio · ultimo (el último mes con dato, para saldos).
    |
    */

    'acumulado_anual' => [
        'gasto_operativo_por_litro' => 'promedio',  // es un cociente, no se suma
    ],

    /*
    | KPIs acumulados (p. ej. "+60 ATQ"): cada mes se captura el total acumulado
    | desde que arrancó el programa (para ATQs y EC nuevas, octubre 2026), contra
    | la meta acumulada de ese mes; no se reinicia en enero (8 nov 2026). En la vista
    | anual se toma el último mes (no se suman los meses). En pantalla llevan la
    | etiqueta "Acumulado".
    */

    'kpis_acumulados' => ['atq_nuevos', 'ec_nuevas'],

    /*
    | Litros de nuevos clientes: un cliente que entró como nuevo (sin compras en
    | los 6 meses anteriores) sigue contando como nuevo el resto del año.
    */

    'nuevos_todo_el_anio' => true,

    /*
    | Meta mínima para calificar (decisión del 13 nov 2026). Con una meta del mes
    | menor a esta, el % no es representativo (fuera de San Nicolás casi no hay
    | venta a crédito a clientes nuevos: metas de 200–500 L o de 0 daban 1,000 %
    | o 0 %). El KPI se muestra con su real pero no entra en la calificación; su
    | peso se reparte entre los demás, como un KPI sin datos. En la vista anual
    | se compara la meta promedio de los meses que entran.
    */

    'metas_minimas' => [
        'litros_nuevos_clientes' => 5000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reportes de Finanzas (cascadeo:finanzas)
    |--------------------------------------------------------------------------
    |
    | Carpeta con los Excel del mes: "ER POR ZONA <MES>", "PPTOS INDICADORES
    | HOJA <MES>", "MARGEN CON GASTOS XLS <MES>" y "GASTOS <MES>".
    |
    */

    'finanzas_path' => env('CASCADEO_FINANZAS_PATH') ?: storage_path('app/cascadeo/finanzas'),

    /*
    | Utilidad, gasto y margen de los supervisores (decisión del 2 nov 2026):
    |   fuente      "json"     el JSON "ajustado" de Finanzas (cascadeo:utilidad-supervisores):
    |                          medidor a su titular, meta por medidor con su historia y
    |                          gasto controlable real (ver KPIs/Utilidad/UTILIDAD_SUPERVISORES.md)
    |               "finanzas" el reparto por litros de cascadeo:finanzas (cálculo anterior)
    |   con_planta  true (decisión del 2 nov 2026) = el supervisor suma su parte de la utilidad
    |               de las plantas de la zona (Termoroma), repartida por litros como en el JSON;
    |               su meta también la incluye. false = solo sus medidores (la meta del JSON
    |               seguiría con planta: no se miden igual). Al cambiarlo hay que volver a
    |               cargar el JSON.
    */

    'utilidad_supervisores' => [
        'fuente'     => env('CASCADEO_UTILIDAD_SUPERVISORES', 'json'),
        'con_planta' => (bool) env('CASCADEO_UTILIDAD_CON_PLANTA', true),
    ],

    // Plan anual de Finanzas ("PLAN 2026 MDI GAS.xlsx"): plan de utilidad neta por zona y mes.
    // "{anio}" se reemplaza por el año que se carga.
    'plan_anual' => env('CASCADEO_PLAN_ANUAL'),

    /*
    | Metas fijas de la ficha que se cargan solas mientras no haya fuente
    | (provisional). Clave del KPI => meta mensual. Una meta capturada a mano manda.
    */

    'metas_fijas' => [],

    /*
    | Metas de techo: la meta es el aumento máximo permitido contra el cierre del
    | mes anterior (cartera, como el dashboard KPI). Sin rebasarlo se cumple al
    | 100 %; si se rebasa, el cumplimiento baja (techo ÷ real).
    */

    'kpis_techo' => ['cartera_vencida_60'],

    /*
    | KPIs sin meta oficial que se comparan contra el real del mes anterior del
    | mismo nodo (App\Cascadeo\Services\PreviousMonthTargets). Margen de
    | contribución: Finanzas no tiene presupuesto de margen por zona ni por
    | supervisor (decisión del 9 dic 2026). Una meta a mano o de Finanzas manda.
    */

    'kpis_meta_mes_anterior' => ['margen_contribucion'],

    /*
    |--------------------------------------------------------------------------
    | Litros del supervisor: contado + crédito
    |--------------------------------------------------------------------------
    |
    | false: el KPI de litros del supervisor compara su venta total contra
    | meta de contado (base de metas) + meta de crédito (modelo de metas de
    | crédito); un mes sin alguno de los dos componentes queda sin meta.
    | true: solo contado contra meta de contado (lo que se usó mientras no
    | había meta de crédito). Al cambiarlo hay que recargar los cubos
    | (cascadeo:cubo) y las metas. Zona, región y dirección: litros totales.
    |
    */

    'litros_supervisor_contado' => false,

    /*
    | Ficha (perfil del catálogo) de cada región, por la parte de su clave después del guion
    | ("06-ESTE" → "ESTE"). Fichas Objetivos Individuales MDI (versión final, nov 2026): Este y Sur
    | tienen la suya; Centro y las que no aparecen aquí (Administración: Monclova y Laredo, sin
    | gerente regional) usan la de Región Centro.
    */
    'fichas_region' => [
        'ESTE' => 'region_este',
        'SUR'  => 'region_sur',
    ],

    /*
    | Nodos que no tienen responsable porque así es la estructura, no porque falte alguien (27 nov):
    | se nombran con el nodo ("Región Administracion", "Zona 08 · Monclova") en vez de "Vacante".
    | Cualquier otro nodo medido sin persona ligada ni responsable en el organigrama sale como
    | "Vacante" (p. ej. Región Centro mientras no haya gerente regional). Claves externas del nodo.
    */
    'sin_responsable' => ['06-ADMINISTRACION', '06-08', '06-58'],

    /*
    | Nodos que van hasta el final, con todo lo que tienen debajo, en el árbol, el mapa de calor, el
    | desglose, los selectores de zona y las pantallas y el Excel de captura (27 nov). Claves externas.
    */
    'al_final' => ['06-ADMINISTRACION'],

    /*
    |--------------------------------------------------------------------------
    | Palancas medidas que no se muestran
    |--------------------------------------------------------------------------
    |
    | Claves de App\Cascadeo\Services\Levers que se siguen cargando pero no
    | aparecen en pantalla: las que no están en la ficha del Excel. Se ocultan
    | de todos los perfiles, o solo de algunos con "clave:perfil".
    |
    */

    'palancas_ocultas' => [
        'kpi_venta_cero_15',        // dashboard KPI: ATQs con más de 15 días en venta cero
        'kpi_atq_bajo_objetivo',    // dashboard KPI: ATQs proyectando bajo 15,000 L
        'kpi_atq_bajo_servicios',   // dashboard KPI: ATQs bajo 15 servicios diarios
        'mix_credito:direccion',    // en la ficha de dirección las palancas de margen son descuentos y notas de crédito
    ],

    /*
    |--------------------------------------------------------------------------
    | Carpeta de los cubos de Qlik
    |--------------------------------------------------------------------------
    |
    | Donde cascadeo:cubo busca los exports (VentasSup_AAAAMM_*.txt). Puede
    | apuntar a la carpeta sincronizada de OneDrive. Los cubos no se suben al
    | repo: pesan cientos de MB y traen datos de clientes.
    |
    */

    'cubos_path' => env('CASCADEO_CUBOS_PATH') ?: storage_path('app/cascadeo/cubos'),

    /*
    |--------------------------------------------------------------------------
    | Base del dashboard KPI (solo lectura) — fuente provisional del piloto
    |--------------------------------------------------------------------------
    |
    | cascadeo:kpi-detalle lee de aquí los listados por ATQ (kpi_detail_items)
    | de venta cero y ATQs bajo objetivo. Se registra como conexión
    | "cascadeo_kpi" solo al usarse. "empresa" es la %Key_Empresa del cubo que
    | corresponde a ese dashboard: sus zonas son las de cascadeo_org_nodes con
    | external_key "06-NN".
    |
    */

    'kpi_db' => [
        'driver'    => env('CASCADEO_KPI_DB_DRIVER', 'mysql'),
        'host'      => env('CASCADEO_KPI_DB_HOST', '127.0.0.1'),
        'port'      => env('CASCADEO_KPI_DB_PORT', '3306'),
        'database'  => env('CASCADEO_KPI_DB_DATABASE'),
        'username'  => env('CASCADEO_KPI_DB_USERNAME'),
        'password'  => env('CASCADEO_KPI_DB_PASSWORD', ''),
        'charset'   => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix'    => '',
    ],

    'kpi_empresa' => env('CASCADEO_KPI_EMPRESA', '06'),

];
