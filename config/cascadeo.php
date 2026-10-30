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
    | Zonas medidas (piloto)
    |--------------------------------------------------------------------------
    |
    | El árbol tiene el organigrama completo (cascadeo:organigrama), pero solo
    | estas zonas reciben datos: sus supervisores también, y su región y la
    | dirección se marcan medidas y suman solo estas zonas (litros, utilidad,
    | margen, eficiencia, cartera). Las demás aparecen en el resumen como
    | "Fuera del piloto". Claves de zona del cubo, separadas por comas: "06-01".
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
    | Prorrateo de metas
    |--------------------------------------------------------------------------
    |
    | KPIs de flujo (se acumulan durante el mes): a mitad de mes se comparan
    | contra la meta prorrateada al corte por días hábiles (lunes a sábado),
    | como el dashboard KPI. Los de saldo (cartera) y los porcentajes no se
    | prorratean. No hay tope de cumplimiento.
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
    | KPIs cuya meta es del año (p. ej. "+60 ATQ"): cada mes se captura el total
    | que va del año, contra la meta anual. En la vista anual se toma el último
    | mes (no se suman los meses). En pantalla llevan la etiqueta "Acumulado del año".
    */

    'kpis_acumulado_del_anio' => ['atq_nuevos', 'ec_nuevas'],

    /*
    | Litros de nuevos clientes: un cliente que entró como nuevo (sin compras en
    | los 6 meses anteriores) sigue contando como nuevo el resto del año.
    */

    'nuevos_todo_el_anio' => true,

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
