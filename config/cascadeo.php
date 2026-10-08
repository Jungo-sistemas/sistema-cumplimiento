<?php

return [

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

];
