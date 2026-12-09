<?php

return [

    /*
    | Indicadores de procesos: un procedimiento en flujo de autorización queda "fuera de plazo"
    | cuando lleva más de estos días (naturales) desde que se envió a autorizar.
    */
    'plazo_autorizacion_dias' => (int) env('PROCESOS_PLAZO_AUTORIZACION_DIAS', 14),

    /*
    | Colores de antigüedad de "Procedimientos abiertos por persona": hasta el primer número es verde,
    | hasta el segundo amarillo y más de eso rojo (días).
    */
    'antiguedad_dias' => [30, 60],

];
