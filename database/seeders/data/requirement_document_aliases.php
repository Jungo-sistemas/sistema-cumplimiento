<?php

// Alias de nombres de archivo -> nombre exacto del RequirementTemplate en el catálogo.
// Se usa cuando el documento que entregan no trae el nombre exacto del requerimiento,
// pero sabemos que corresponde a ese mismo requerimiento (confirmado manualmente),
// y no queremos depender de que renombren el archivo cada vez que llega una carpeta nueva.
// Se agrupa por nombre de AssetType (EC, ES, Plantas, Tracto, Semirremolque, ATQ, ...).

return [
    'ES' => [
        'Informe Preventivo' => 'Manifiesto de Impacto Ambiental / Informe Preventivo',
        'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        // Los paréntesis finales se quitan antes de buscar el alias (mismo criterio que con
        // archivos, ver Título de Permiso), así que aquí va sin el "(EVIS)".
        'Resolutivo de Evaluación de Impacto Social'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        // Variante donde el proveedor pone ", EVIS" tras coma en vez de "(EVIS)" entre paréntesis
        // (ese sufijo entre paréntesis sí se recorta antes de buscar alias, la coma no).
        'Resolutivo de Evaluación de Impacto Social, EVIS'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        // Confirmado con negocio: mismo requerimiento, redactado sin "Resolutivo de" (ES Barquito).
        'Evaluación de Impacto Social, EVIS'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        'Evaluación de Impacto Social'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        // Confirmado con negocio: mismo requerimiento, sin la coma antes de "EVIS" en el Excel
        // de vigencias (ES Mezquital).
        'Resolutivo de Evaluación de Impacto Social EVIS'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        // Confirmado con negocio: mismo requerimiento, sin "Resolutivo de" ni la coma antes de
        // "EVIS" en el Excel de vigencias (ES Papantla).
        'Evaluación de Impacto Social EVIS'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',

        // Nombres del Excel de vigencias (fechas de emisión/vigencia por documento) que no
        // calzan literal con el catálogo — confirmado manualmente que es el mismo requerimiento.
        'Pólizas de Seguros RC y RCA - Determinación de Límites' => 'Pólizas de seguros RC y RCA+ Determinación de los Límites',
        // Confirmado con negocio: mismo requerimiento, redactado distinto en el Excel de vigencias (ES Crucero).
        'Pólizas de seguros RC y RCA - Límites' => 'Pólizas de seguros RC y RCA+ Determinación de los Límites',
        // Confirmado con negocio: mismo requerimiento, sin el "+" ni el guion (ES Los Angeles).
        'Pólizas de seguros RC y RCA Determinación de los Límites' => 'Pólizas de seguros RC y RCA+ Determinación de los Límites',
        'Vo.Bo. Inicio de Operaciones - Protección Civil' => 'Vobo de Inicio de Operaciones Protección Civil',
        // Confirmado con negocio: mismo requerimiento, nombre abreviado en archivo y CSV (ES Los Angeles).
        'Vo Bo Protección Civil' => 'Vobo de Inicio de Operaciones Protección Civil',
        // Confirmado con negocio: la licencia federal ASEA, identificada por los logos de ASEA
        // dentro del propio documento (ES Los Angeles).
        'Licencia de Funcionamiento' => 'Licencia Ambiental Única / Licencia de Funcionamiento',
        'Pruebas de Integridad Mecánica PH' => 'Pruebas de integridad mecánica',
        'SASISOPA - Implementación' => 'SASISOPA Implementación',

        // El catálogo de producción todavía no lleva el año de la norma en el nombre del
        // requerimiento (confirmado contra producción: "NOM-005-ASEA- Dictamen de Construcción",
        // sin "2016"), mientras que el catálogo local sí lo tiene. Los archivos y el CSV de
        // vigencias siempre traen el año, así que se mapean aquí al nombre sin año. En local,
        // donde el catálogo ya tiene el año, estos alias no se usan (el nombre completo matchea
        // directo) y solo generan un warning de "alias mal configurado" al importar, que es
        // inofensivo.
        'NOM-004-ASEA-2017 Informe de Prueba Periódica del SRV' => 'NOM-004-ASEA- Informe de Prueba Periódica del SRV',
        'NOM-004-ASEA-2017 Informe Inicial del SRV' => 'NOM-004-ASEA- Informe Inicial del SRV',
        'NOM-004-ASEA-2017 Proyecto Ejecutivo SRV' => 'NOM-004-ASEA- Proyecto Ejecutivo SRV',
        'NOM-005-ASEA-2016 Dictamen de Construcción' => 'NOM-005-ASEA- Dictamen de Construcción',
        'NOM-005-ASEA-2016 Dictamen de Diseño' => 'NOM-005-ASEA- Dictamen de Diseño',
        // Confirmado con negocio: mismo requerimiento; el Excel de vigencias pegó el nombre de
        // la estación directo al texto, sin guion ni el código de norma (ES Mil Cumbres).
        'Dictamen Diseño Mil Cumbres' => 'NOM-005-ASEA- Dictamen de Diseño',
        'NOM-005-ASEA-2016 Dictamen de operación y mantenimiento' => 'NOM-005-ASEA- Dictamen de operación y mantenimiento',
        // Confirmado con negocio: mismo requerimiento, al Excel de vigencias le falta el "de" (ES Colonias).
        'NOM-005-ASEA-2016 Dictamen Operación y Mantenimiento' => 'NOM-005-ASEA- Dictamen de operación y mantenimiento',
        'NOM-005-ASEA-2016 Dossier de obra' => 'NOM-005-ASEA- Dossier de obra',
        'NOM-005-ASEA-2016 Proyecto Ejecutivo' => 'NOM-005-ASEA- Proyecto Ejecutivo',
        'NOM-016-CRE-2016 Dictamen de Calidad de Petroliferos' => 'NOM-016-- Dictamen de Calidad de Petroliferos',
        'NOM-016-CRE-2016 Muestreo de laboratorio de Calidad de Petroliferos' => 'NOM-016-- Muestreo de laboratorio de Calidad de Petroliferos',
        'NOM-185-SCFI-2011 Modelo prototipo software de dispensarios' => 'NOM-185-SCFI- Modelo prototipo software de dispensarios',
        // Confirmado con negocio: mismo requerimiento (no el de NOM-185), con typo "dipensarios"
        // en el Excel de vigencias (ES Mezquital).
        'Modelo prototipo de los dipensarios' => 'Modelo prototipo de los dispensario',

        // Confirmado con negocio: mismo requerimiento, redactado con guion entre el código de
        // norma y la descripción en el Excel de vigencias (ES Mante 1).
        'NOM-005-ASEA-2016 - Dictamen de Construcción' => 'NOM-005-ASEA- Dictamen de Construcción',
        'NOM-005-ASEA-2016 - Dictamen de Diseño' => 'NOM-005-ASEA- Dictamen de Diseño',
        'NOM-005-ASEA-2016 - Dictamen de Operación y Mantenimiento' => 'NOM-005-ASEA- Dictamen de operación y mantenimiento',
        'NOM-016-CRE-2016 - Dictamen de Calidad de Petrolíferos' => 'NOM-016-- Dictamen de Calidad de Petroliferos',
        'NOM-016-CRE-2016 - Muestreo de Laboratorio' => 'NOM-016-- Muestreo de laboratorio de Calidad de Petroliferos',
        // Confirmado con negocio: iniciales ARSH = Análisis de Riesgo del Sector de Hidrocarburos (ES Mante 1).
        'ARSH' => 'Analisis de Riesgo del Sector de Hidrocarburos',
        // Confirmado con negocio: mismo requerimiento, al Excel de vigencias le falta el "de"
        // antes de "Hidrocarburos" (ES Mezquital).
        'Analisis de Riesgo del Sector Hidrocarburos' => 'Analisis de Riesgo del Sector de Hidrocarburos',

        // Confirmado con negocio: mismo requerimiento con nombre abreviado en la carpeta
        // entregada por la estación ES Linares 3.
        'Controles volumetricos' => 'ANEXO 21-22 Certificado de Control Volúmetrico',
        // Confirmado con negocio: mismo requerimiento, con "/" en vez de "-" en el Excel de
        // vigencias (ES Mante 1).
        'ANEXO 21/22 Certificado de Control Volumétrico' => 'ANEXO 21-22 Certificado de Control Volúmetrico',
        'Manifiesto de Impacto Ambiental' => 'Manifiesto de Impacto Ambiental / Informe Preventivo',
        'Pólizas de seguros RC' => 'Pólizas de seguros RC y RCA+ Determinación de los Límites',
        // Confirmado con negocio: mismo requerimiento, "Seguro" en singular en el Excel de
        // vigencias (ES Mante 1).
        'Pólizas de Seguro RC' => 'Pólizas de seguros RC y RCA+ Determinación de los Límites',
        // Confirmado con negocio: mismo requerimiento, "Póliza" y "Seguro" en singular en el
        // Excel de vigencias (ES Mante 3).
        'Póliza de Seguro RC' => 'Pólizas de seguros RC y RCA+ Determinación de los Límites',
        // Confirmado con negocio: mismo requerimiento, segundo documento/copia (ES Mante 3).
        'Licencia de Uso de Suelo 2' => 'Licencia de Uso de Suelo',
        // Confirmado con negocio: mismo requerimiento, redactado distinto en el Excel de vigencias (ES Libramiento).
        'Pólizas de Seguros RC y RCA' => 'Pólizas de seguros RC y RCA+ Determinación de los Límites',
        'NOM-016-CRE-2016 Muestreo de Laboratorio' => 'NOM-016-CRE-2016 Muestreo de laboratorio de Calidad de Petroliferos',
        // Confirmado con negocio: mismo requerimiento, al Excel de vigencias le falta el "de" (ES Libramiento).
        'NOM-016-CRE-2016 Muestreo Laboratorio' => 'NOM-016-- Muestreo de laboratorio de Calidad de Petroliferos',
        'Escritura de inmueble o Contrato de Arrendamiento'
            => 'Escritura de inmueble o Contrato de Arrendamiento que avale propiedad o posesión del inmueble',
        // Confirmado con negocio: mismo requerimiento, redactado con "/" en vez de "o" en el
        // Excel de vigencias (ES Mante 3).
        'Escritura de Inmueble / Contrato de Arrendamiento'
            => 'Escritura de inmueble o Contrato de Arrendamiento que avale propiedad o posesión del inmueble',
        // Confirmado con negocio: mismo requerimiento, redactado distinto en el Excel de vigencias (ES Ebano).
        'Escritura de inmueble'
            => 'Escritura de inmueble o Contrato de Arrendamiento que avale propiedad o posesión del inmueble',
        // Confirmado con negocio: mismo requerimiento "Acta Constitutiva", con texto de más
        // agregado por el proveedor (ES Ebano).
        'Acta Constitutiva de la empresa' => 'Acta Constitutiva',
        // Confirmado con negocio: mismo requerimiento, redactado distinto en el Excel de vigencias (ES Barquito).
        'Escritura/Contrato de Arrendamiento'
            => 'Escritura de inmueble o Contrato de Arrendamiento que avale propiedad o posesión del inmueble',
        // Confirmado con negocio: mismo requerimiento, con "del inmueble" agregado al final en
        // el Excel de vigencias (ES Morones 2).
        'Escritura/Contrato de Arrendamiento del inmueble'
            => 'Escritura de inmueble o Contrato de Arrendamiento que avale propiedad o posesión del inmueble',
        // Confirmado con negocio: mismo requerimiento, redactado distinto en el Excel de vigencias (ES Crucero).
        'Contrato de arrendamiento'
            => 'Escritura de inmueble o Contrato de Arrendamiento que avale propiedad o posesión del inmueble',

        // Confirmado con negocio: "PH" en el alias de arriba es "Prueba de Hermeticidad", así
        // que la prueba de hermeticidad se archiva bajo el mismo requerimiento.
        'Prueba de hermeticidad' => 'Pruebas de integridad mecánica',
        // Confirmado con negocio: mismo requerimiento, redactado distinto en el Excel de
        // vigencias (ES Allende-Cadereyta).
        'Planos Oficiales Aprobados' => 'Planos Oficiales aprobados por Municipio y tercero autorizado',
    ],

    'EC' => [
        // Mismas variantes ya confirmadas para ES (ver arriba): el catálogo de EC tiene el mismo
        // nombre completo de requerimiento, y el Excel/archivos de vigencias traen las mismas
        // formas abreviadas (EC Almaguer, EC Almaguer (Alamo)).
        'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        'Resolutivo de Evaluación de Impacto Social'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        'Resolutivo de Evaluación de Impacto Social, EVIS'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        'Evaluación de Impacto Social, EVIS'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        'Evaluación de Impacto Social'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        'Resolutivo de Evaluación de Impacto Social EVIS'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
        'Evaluación de Impacto Social EVIS'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',

        // Confirmado con negocio: mismo requerimiento, el Excel de vigencias no lleva los
        // paréntesis alrededor de "EC" que sí trae el nombre oficial (EC Altamira).
        'NOM-003-SEDG-2004 Dictamen de Construcción EC' => 'NOM-003-SEDG-2004 Dictamen de Construcción (EC)',
        // Mismo requerimiento sin ninguna mención a "EC" — en el catálogo de EC no hay otro
        // "Dictamen de Construcción" con el que se pueda confundir (EC Cintermex).
        'NOM-003-SEDG-2004 Dictamen de Construcción' => 'NOM-003-SEDG-2004 Dictamen de Construcción (EC)',

        // Confirmado con negocio: mismo requerimiento, redactado distinto en el Excel de
        // vigencias ("PC" = Protección Civil, "factibilidad de inicio de operaciones" = Vo.Bo.
        // de Inicio de Operaciones) (EC Altamira).
        'Dictamen PC factibilidad de inicio de operaciones' => 'Vobo de Inicio de Operaciones Protección Civil',

        // Confirmado con negocio: mismo requerimiento, "IP" es "Informe Preventivo" (EC America
        // Española).
        'Resolutivo IP' => 'Manifiesto de Impacto Ambiental / Informe Preventivo',
        // Mismo alias que ya existe para ES; el Excel de vigencias solo trae "Informe Preventivo"
        // (EC Carr Cd Valles).
        'Informe Preventivo' => 'Manifiesto de Impacto Ambiental / Informe Preventivo',
        // Mismo alias que ya existe para ES: el archivo/Excel de vigencias solo trae la primera
        // mitad del nombre (EC Cintermex).
        'Manifiesto de Impacto Ambiental' => 'Manifiesto de Impacto Ambiental / Informe Preventivo',
        // Nombre completo pero sin las comas antes de "MISSE" y "EVIS" en el Excel de vigencias
        // (EC Carr Cd Valles).
        'Resolutivo del Manifestación de Impacto Social en el Sector Energético MISSE o Evaluación de Impacto Social EVIS'
            => 'Resolutivo del Manifestación de Impacto Social en el Sector Energético, MISSE o Evaluación de Impacto Social, EVIS',
    ],

    'Plantas' => [
        // Mismo caso ya confirmado para ES/EC (ver arriba): el Excel de vigencias trae el nombre
        // abreviado del requerimiento, sin "y RCA+ Determinación de los Límites" (PLA Abasolo).
        'Pólizas de seguros RC' => 'Pólizas de seguros RC y RCA+ Determinación de los Límites',
        // El catálogo de Plantas usa el nombre corto "Resolutivo del MISSE o EVIS" (distinto al
        // nombre largo de ES/EC), y el archivo/Excel de vigencias solo trae "Resolutivo EVIS"
        // (PLA Alamo).
        'Resolutivo EVIS' => 'Resolutivo del MISSE o EVIS',
        // Misma variante, con "de" (PLA Altamira).
        'Resolutivo de EVIS' => 'Resolutivo del MISSE o EVIS',
        // El archivo/Excel de vigencias trae el nombre abreviado, sin "Licencia de" (PLA Dr Arroyo).
        'Uso de suelo' => 'Licencia de Uso de Suelo',
        // El catálogo junta "MIA / IP" (Manifiesto de Impacto Ambiental / Informe Preventivo) en un
        // solo requerimiento, y el archivo/Excel de vigencias solo trae "MIA" (PLA Linares).
        'MIA' => 'MIA / IP',
    ],

    'Almacenamiento' => [
        // Terminal ALCOM (dic 2026): los PDF y la hoja «vencimientos» de Cumplimiento traen el
        // nombre corto del documento, sin el número de permiso u oficio ni la aclaración entre
        // paréntesis que sí lleva el checklist.
        'Constancia de compatibilidad de uso de suelo' => 'Constancia de compatibilidad de uso de suelo SEDUEM-E-052-2024',
        'Constancia de inicio de operaciones SICT' => 'Constancia de inicio de operaciones SICT (plazo de 180 días)',
        'Dictamen de pre-arranque' => 'Dictamen de pre-arranque (revisión de seguridad de pre-arranque)',
        'Escritura de propiedad del predio' => 'Escritura de propiedad del predio (130,447.84 m²)',
        'Permiso de Almacenamiento' => 'Permiso de Almacenamiento de GLP LP/26139/ALM/2024 (RES/2574/2024)',
        'Permiso SICT de Servicio Auxiliar de Transbordo y Transvase de Líquidos'
            => 'Permiso SICT de Servicio Auxiliar de Transbordo y Transvase de Líquidos SCT-DGDFM-04-010-B/0049',
        'Resolutivo de MIA' => 'Resolutivo de MIA ASEA/UGI/DGGPI/2664/2023 (autorización condicionada)',
        // Un nombre de archivo no puede llevar "/", así que el PDF trae "-" en su lugar.
        'Evaluación-Manifestación de Impacto Social' => 'Evaluación / Manifestación de Impacto Social',
        // Mismo documento con otra puntuación: "." en el PDF y ":" en el checklist.
        'SASISOPA. Registro de la conformación del sistema' => 'SASISOPA: registro de la conformación del sistema',
        // La carga del checklist quita "CNE" del nombre (regla del seeder de Transporte); el PDF y
        // la hoja «vencimientos» sí lo traen.
        'Pago de supervisión CNE' => 'Pago de supervisión',
    ],
];
