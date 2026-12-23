# Cambios mientras André estuvo fuera (diciembre de 2026)

André salió de vacaciones el 4 de diciembre de 2026. Desde entonces Alberto (`AlbertoReyesJungo`) revisa y mezcla los PR a `dev`, pasa `dev` a `main` y despliega en producción.

Aquí queda lo que tocó las áreas de André (Usuarios, Procesos, Inversiones, Cumplimiento Regulatorio, tablas y menú) y los avisos que se le dejaron:
- **Sección 1:** lo que espera una decisión o una revisión de André. Es lo primero que hay que leer.
- **Secciones 2 y 3:** lo que ya cambió, con PR o a mano en producción.
- **Sección 4:** lo que está en curso.
- **Sección 5:** los mensajes que se le redactaron.

Cada aviso nuevo se agrega aquí con su fecha. Hay temas de seguridad que no se escriben porque el repositorio es público; Alberto los comenta en persona.

> Para Claude: si André pregunta qué cambió durante su ausencia, resume este archivo empezando por la sección 1.

## 1. Pendientes para André

1. **Tres temas de seguridad, en persona.** No se escriben aquí porque el repositorio es público.

2. **No correr `compliance:backfill-plantas-requirements` en producción.**
   - El comentario de `BackfillPlantasRequirements` dice que no toca el avance de los requerimientos que ya existen.
   - Pero `SyncAssetRequirementsService::handle()` usa `updateOrCreate`, así que los regresa a Pendiente y les cambia la fecha.
   - Dentro de la app no pasa, porque el servicio solo corre al crear un activo o al cambiarle el tipo. El riesgo es solo si alguien corre el comando.

3. **Procesos valida la síntesis de cambios con `mimes:`.**
   - Está en `RegulationApprovalController.php:75` y `RegulationController.php:1138`.
   - El servidor detecta los Word y Excel modernos como ZIP (tu `b0ba2f9`), así que esos archivos pueden rechazarse en producción.
   - Inversiones y Auditorías ya validan con `extensions:`. Esto no se tocó.

4. **Autotanques (ATQ).**
   - Marlene pidió el 11-dic "bajar lo que hay y subir" un checklist nuevo.
   - Su archivo es un diseño de pantalla (cada punto con formulario, imagen o PDF) y una lista de 529 autotanques de MERCANTIL DISTRIBUIDORA en 23 plantas.
   - Las plantillas actuales vienen de `VehiculosRequirementTemplateSeeder`, que comparten Tracto, Semirremolque, Carro tanque y Cilindrera. Reemplazarlas borra requerimientos y documentos.
   - En producción (11-dic) hay 57 plantillas de ATQ (35 de expediente, 16 de alta y 6 de baja), 381 autotanques, 21,717 requerimientos (381 × 57) y **un solo documento subido**.
   - Muchas de las 57 son datos (No. Económico, marca, número de póliza, "Carbura con…") que se piden como documento. El archivo de Marlene separa 17 documentos o fotos para subir y 22 datos para capturar en un formulario.
   - Su hoja «DATOS ATQ» trae 529 autotanques de MERCANTIL DISTRIBUIDORA.
   - Queda para trabajarlo contigo. No está en JD-1068.

5. **TRONCALNET con solo Procesos.**
   - Desde el 8-dic los usuarios Solo Vista solo ven Procesos y Auditorías (ver la sección 2).
   - Un usuario con una sola empresa en TRONCALNET (id 11) ve Procesos vacío. Esa empresa tiene `show_in_processes` en falso, y tu migración `2026_07_07` (f0a066d) pasó sus procesos a SOLTRACK / TRONCALNET (id 10).
   - Falta decidir si esos usuarios pasan a la empresa 10.

6. **Documentos legados de Procesos que faltan.**
   - Regina lo reportó el 7-dic: DAVAL nunca entró en tu `regulations:import-legacy` de septiembre, y JUNGO y PACTO se crearon después de esa carga.
   - Para cargarlos hace falta el CSV maestro y los archivos de SoftExpert. ¿Los tienes tú?
   - No se ha cargado nada.

7. **Columnas viejas de Inversiones.** Desde JD-1048 ya no se escriben `file_path`, `original_name`, `mime_type` ni `file_size` de `investment_requests`. Siguen en `$fillable` con un comentario. Quitarlas queda para un PR contigo.

8. **El código 2FA se manda sin cola.**
   - `TwoFactorController::generateAndSendCode` envía el correo en la misma petición.
   - Si muchas personas inician sesión a la vez, el límite de Microsoft 365 (unos 30 por minuto) puede hacer que algunos códigos no lleguen. Pasó por la capacitación del 8-dic, con unos 700 usuarios nuevos.
   - No se tocó.

9. **PR #23, Cascadeo (Erick).**
   - Toca tus áreas: el trait `HasCascadeo` en `User`, el menú en `vigia.blade.php`, el rol `kpi` (solo lo crea `CascadeoSeeder`) y el comando `cascadeo:usuarios`, que crea usuarios.
   - Espera cambios de Erick. Alberto decide si también espera tu revisión.

10. **Paquetes de Composer.**
    - El despliegue del PR #10 (noviembre) se saltó `composer install`. `smalot/pdfparser` nunca llegó a producción y el checklist no leía los pasos de ningún PDF. Se instaló el 10-dic (ver la sección 3).
    - `phpoffice/phpspreadsheet` dejó de usarse con tu `StreamingXlsxReader`/`StreamingXlsxWriter` (18-nov). Ahora la usa `requirements:import-checklist` (JD-1068): no la quites.

11. **Los seeders de checklist limpian los textos cada uno con su propia copia (11-dic).**
    - `TransporteRequirementTemplateSeeder`, `EsRequirementTemplateSeeder`, `ECRequirementTemplateSeeder`, `PlantasRequirementTemplateSeeder` y `ComercializacionRequirementTemplateSeeder` tienen cada uno sus funciones privadas para limpiar nombres y autoridades.
    - Siguen convirtiendo en CRE cualquier autoridad que contenga las letras "cre", por ejemplo "Secretaría de Economía" (`TransporteRequirementTemplateSeeder.php:257`). También cortan un año o una sigla dentro de un código, como en "Dictamen NOM-016-CRE-2016", cuando el nombre no empieza con NOM.
    - `requirements:import-checklist` usa el trait `App\Console\Commands\Concerns\NormalizesChecklistText`, que es tu misma lógica con esos dos arreglos (ver la sección 2).
    - Propuesta: que los cinco seeders usen el trait. Mientras tanto, no vuelvas a correr un seeder sobre un tipo que se cargó con el comando: los nombres pueden salir distintos, y como el seeder busca con `updateOrCreate` por el nombre exacto, crearía plantillas duplicadas.

## 2. Cambios con PR

| Fecha | PR | Qué cambió | Qué toca de lo tuyo |
|---|---|---|---|
| 4-dic | #15 | El Anexo 8 de Inversiones acepta Word, validado por extensión (JD-991). Los Excel probablemente ya fallaban en producción por `mimes`. | Inversiones |
| 7-dic | #16 → #17 | Comando `users:import` para dar de alta usuarios invitados desde un CSV. Es un archivo nuevo; no cambia `UserController`. En producción dio de alta 727 usuarios Solo Vista del grupo VIGIA. | Usuarios |
| 8-dic | #18 → #19 | Comando `users:readonly-to-procesos`: los usuarios Solo Vista quedan con solo Procesos y Auditorías (`module_access = procesos`), y `users:import` ya los crea así. En producción cambió 693 usuarios y dejó un respaldo CSV en `storage/app/private/respaldos`. | Usuarios |
| 8-dic | #20 → #21 | El checklist lee pasos con letra (1A, 1B) y la línea "Aplica a". | Auditorías |
| 9-dic | #24 → #25 | Hallazgos: número de paso en el criterio, título fijo, archivos validados por extensión y vista previa de PDF y fotos. Agrega las rutas `auditorias/soportes/{file}/ver` y `mi-espacio/hallazgos/archivos/{file}/ver`. | Mi espacio (vista del auditado) |
| 9-dic | #26 → #27 | Hasta 5 archivos "Anexo 8" por solicitud de inversión (JD-1048). Tabla nueva `investment_request_files`; la migración copió el archivo de cada solicitud (en producción, 2 de 2). Se quitaron `hasFile()`, `isPreviewable()` y `PREVIEWABLE_MIME_TYPES` del modelo. Ver y Descargar van por archivo con los mismos nombres de ruta, así que tu middleware no cambia. La búsqueda usa `whereLike()`. | Inversiones (tabla nueva) |
| 10-dic | #29 → #30 | El checklist lee sub-pasos "1.1" como criterios. Arregla un error 500 del checklist cuando el PDF trae UTF-8 inválido, que venía desde el PR #10. | Auditorías |
| 9 a 11-dic | #22, #28, #31 | Tarjeta Clara (Kenneth). Su `1847ee7` traía un `routes/web.php` viejo que quitaba 3 rutas: la vista previa de Inversiones, los soportes de Auditorías y los archivos de hallazgos. Kenneth lo corrigió en `84c9445`. | Rutas |
| 10-dic | `7d4d4a7` | Kenneth subió un commit directo a `main` (mensaje "1234"). Alberto lo pasó a `dev`. | — |
| 11-dic | `e215534` | Kenneth subió otro commit directo a `main`: en Tarjeta Clara, el botón «Buscar folio» solo aparece en compras de hace más de 120 días. Alberto avanzó `dev` hasta `main` (fast-forward). | — |
| 11 a 13-dic | #32 → #33 | Comando `requirements:import-checklist` para cargar el checklist de un tipo de activo desde un Excel (JD-1068, checklists de Marlene). Agrega 10 alias de Almacenamiento para tu `requirements:import-documents`. El detalle está abajo. | Cumplimiento Regulatorio (plantillas y alias) |
| 15-dic | #40, #41 | `requirements:import-checklist` lee el formato del checklist de Importación (JD-1068). El #40 entró directo a `main` y el #41 lo pasó a `dev`. El detalle está abajo. | — |
| 18-dic | #45 → #46 | «Ver procedimientos» de las tarjetas «Liberados» y «Por vencer» del inicio de Gestión abre la lista filtrada (`?estado=liberado` y `?estado=por_vencer`) con los mismos procesos que cuenta la tarjeta (JD-1121, punto 2 de Procedimientos del correo de Regina del 11-dic). Tu filtro Estado tiene una opción nueva, «Liberado (aprobado y vigente)», en `STATUS_FILTERS` y `scopeWithStatus`. Las dos tarjetas cuentan ahora con `withStatus()`: «Por vencer» usa tus 60 días (`DUE_SOON_DAYS`) y, como tu filtro, también cuenta los no aprobados; se quitó la constante de 30 días de `GestionController`. | Procesos (tu filtro de `e31a5bd`) |
| 18-dic | #49 → #50 | Responsables de activos y tareas cuando la persona trabaja en varias empresas del grupo (JD-1068: Marlene pidió que Carlos Vargas, de MIGAR CAPITAL, sea responsable de los activos de Transporte de TRANSPORTES MIGAR y de SOLUCIONES SOLTRACK / PROPANE LOGISTICA). El detalle está abajo. | `User.php`, Cumplimiento Regulatorio (activos, requerimientos y tareas) |
| 18-dic | #53 → #54 | Ajuste del anterior: en la lista de responsables ya no salen todos los usuarios de alcance de grupo o global, solo quienes tienen la empresa. El detalle está abajo. | `User.php` |
| 22-dic | #66 → #67 | En el Tablero de Cumplimiento Regulatorio, tabla «Próximos a vencer», debajo del nombre del activo sale su código (número de permiso, ID CNE…). Lo pidió Leslie Karen: los dos permisos de Comercialización de PROPANE SERVICES (activos 683 y 684) tienen el mismo checklist y sus filas se veían repetidas. `ComplianceLevelService::upcoming()` trae además `assets.code as asset_code`; un activo sin código se ve igual que antes. Prueba nueva en `ComplianceLevelDashboardTest`. | Tablero (`ComplianceLevelService`, `dashboard.blade.php`) |

La flecha (→) separa el PR a `dev` del PR que lo pasó a `main`.

### Detalle de los responsables de varias empresas (18-dic)

- **El problema:** «Nuevo activo» solo listaba a usuarios con `company_id` igual a la empresa del activo. Una empresa nueva no tiene a nadie, y un usuario con varias empresas tiene `company_id` vacío, así que no salía en ninguna.
- **Método nuevo `User::regulatorioResponsiblesFor(Company, ?keepUserId)`:** a quién puede elegir ese usuario como responsable en una empresa.
  - Con alcance de grupo o global: los del grupo que pueden entrar a la empresa (`canAccessCompany`) y a Regulatorio (`canEnterPortalModule('regulatorio')`). Ya no salen quienes después recibirían un 403 o no podrían entrar: solo Procesos, auditores o gente de otra empresa.
  - Con alcance de empresa o de varias: los de esa empresa, por `company_id` o por `user_companies` (scope nuevo `inCompany` / `User::whereInCompany`).
  - `keepUserId` agrega al responsable actual aunque ya no pase el filtro, para que no desaparezca del select al editar.
- **Dónde se usa:** `AssetController::create` y `edit`, `RequirementTaskController::create`, `edit` y el Check out (`checkout`), y `AssetRequirementController::show`. Con alcance de grupo, «Editar activo» ya no lista a todo el grupo: aplica el mismo filtro y conserva al responsable actual.
- **Validación:** en `StoreAssetRequest`, `UpdateAssetRequest`, `StoreTaskRequest` y `UpdateTaskRequest`, las ramas de alcance de empresa y de varias empresas aceptan también a quien tiene la empresa en `user_companies` (`User::whereInCompany`) y al responsable actual que la pantalla conserva. La rama de grupo no cambió.
- `Store/UpdateTaskRequest` tienen ahora la rama de alcance global sin filtro, como `StoreAssetRequest`; antes caía en `else`.
- El Check out con un responsable que no puede trabajar en la empresa regresa un error de validación junto al select, no un 404.
- Los selects de responsable muestran «nombre — correo», porque ahora pueden juntar homónimos de varias empresas.
- **Lo que no se tocó (lo encontró la revisión de código, ya existía antes):**
  - en las ramas de grupo, la validación sigue aceptando a cualquiera del grupo; el filtro nuevo solo está en las listas;
  - los usuarios invitados que todavía no activan su cuenta también salen como responsables (los responsables nuevos se crean así);
  - en `AssetController::create`, un usuario global sin empresa recibe «No tienes ninguna empresa asignada».
- Pruebas: `tests/Feature/AssetCreateResponsiblesTest.php` (8).
- **Ajuste (#53 → #54):**
  - El problema: con alcance de grupo o global, la lista también traía a todos los usuarios de alcance `group`/`global` del grupo, porque pueden entrar a cualquier empresa. En producción salían muchos administradores en la lista de cada empresa.
  - El cambio: en la rama de grupo de `regulatorioResponsiblesFor` se quitó `whereIn('scope_level', ['group', 'global'])`. Quedó solo `inCompany($company->id)`: `company_id` o `user_companies`.
  - Siguen los filtros de área, Regulatorio, auditor y `canAccessCompany`, y `keepUserId`.
  - Aplica a las 4 pantallas que llaman al método: Nuevo activo, Editar activo, tareas y Check in.
  - Consecuencia: un administrador de grupo solo sale como responsable en la empresa de su `company_id`, a menos que se le agreguen más empresas en Usuarios.
  - La validación no cambió. La rama de grupo sigue aceptando a cualquiera del grupo, así que un activo que ya tenga un responsable de grupo se sigue pudiendo guardar.
  - La prueba de alcance de grupo revisa ahora que salga un usuario de grupo con la empresa y que no salga uno sin ella.

### Detalle de JD-1068 (#32 → #33)

- Lo pidió Marlene el 10 y el 11-dic. Se desplegó el 13-dic sin detener Apache ni el worker.
- Uso: `requirements:import-checklist {archivo} --tipo= --hoja= --dry-run`.
  - Crea o actualiza plantillas en `requirement_templates`, sin duplicar ni borrar.
  - A los activos del tipo les agrega en Pendiente solo los requerimientos que les faltan. No cambia ninguna tabla.
- Limpia los nombres con las reglas de tu `TransporteRequirementTemplateSeeder`, más dos arreglos:
  - Un año o una sigla pegados a "-" o "/" se quedan. Tu protección de `dc791f2` solo cubre los nombres que empiezan con NOM, y el Excel de Almacenamiento trae códigos a media frase, como "Dictamen NOM-016-CRE-2016".
  - Las siglas de autoridad cuentan solo como palabra completa: "Secretaría" no es la CRE.
- Ajustes de la revisión de código (11-dic):
  - solo compara contra las plantillas de la categoría `expediente`, y las nuevas se crean ahí. Una de Alta o Baja con el mismo nombre (pasa en ATQ) es otro requerimiento y no se toca;
  - si el Excel no trae una columna (por ejemplo, la de riesgo), ese dato de las plantillas existentes se queda como está;
  - si no se confirma la carga, también con `-n`, termina con código 1 (error).
- Agrega un grupo `'Almacenamiento'` con 10 alias en `database/seeders/data/requirement_document_aliases.php`, para que tu `requirements:import-documents` encuentre los 21 PDF de la terminal ALCOM. Los grupos que ya existen no cambian.
- En producción, Transporte ya tenía las 41 plantillas de tu seeder (10-ago). Simulando el `--dry-run` con ellas, las 41 salen "Igual" al Excel nuevo de Marlene, así que Transporte no se volvió a cargar. Faltan los activos de Transporte: en producción no hay ninguno.
- Almacenamiento (hoja «Terminal ALCOM», 85 plantillas) se cargó en producción el 13-dic (ver la sección 3).
- **#40 → #41 (15-dic), formato de Importación.** El Excel de Importación trae el área en una columna «RESPONSABLE» y una lista de autoridades en el nombre («Permisos CNE / SENER / SICT vigentes de terceros…»).
  - `ImportRequirementChecklist`: el encabezado «RESPONSABLE» se lee como área responsable.
  - `NormalizesChecklistText`: una CNE/CRE dentro de una lista con « / » ya no se borra del nombre.
  - Con los Excel de Transporte (41) y Almacenamiento (85), todo sale «Igual»: no cambia lo ya cargado.
  - El #40 se fusionó directo a `main` por error. El #41 pasó `main` a `dev`, y las dos ramas quedaron con el mismo contenido.

## 3. Cambios a mano en producción (sin PR)

- **10-dic, `composer install`**, con Apache y el worker detenidos. Instaló `smalot/pdfparser`, `phpoffice/phpspreadsheet` y 4 dependencias.
- **11-dic, puesto Consejo para Regina**, a petición de la cliente (por medio de Karen), para que vea la carpeta confidencial DIRECCIÓN.
  - Se hizo con tinker, porque no hay cuenta superadmin para editar a un admin desde Usuarios.
  - Solo cambió su fila en `user_job_positions` (el Consejo de su grupo).
  - Efecto: ahora entra en los flujos de aprobación como Consejo, en los confidenciales y en el paso 4 de los de impacto Alto, cuando no se eligen aprobadores. Si un flujo espera su firma, es por esto.
  - Para deshacerlo: `detach` del Consejo de su grupo.
- **13-dic, catálogo de Almacenamiento (JD-1068).**
  - Con `requirements:import-checklist` y la hoja «Terminal ALCOM» del Excel de Marlene se crearon 85 plantillas de Almacenamiento (tipo 1), todas en la categoría `expediente`.
  - No hay activos de Almacenamiento, así que no se creó ningún requerimiento. Transporte (41 plantillas) y Autotanques (57) no cambiaron.
  - Antes se sacó un respaldo de la base con `pg_dump` (`respaldo-antes-almacenamiento.dump`, en el servidor).
  - Para deshacerlo, mientras no haya activos de Almacenamiento, basta con borrar las plantillas del tipo 1.
- **15-dic, documentos de la Terminal ALCOM (JD-1068).**
  - La cliente dio de alta el activo #677 «Terminal ALCOM» (Almacenamiento, código LP/26139/ALM/2024), que recibió los 85 requerimientos.
  - Con tu `requirements:import-documents --asset=677 --alias=ALCOM` se subieron sus 21 PDF, con las fechas de emisión y vigencia de un CSV. El CSV se generó con fechas día-mes-año, porque el Excel de Marlene las guarda como mes/día y el comando las lee como día/mes.
  - Respaldo previo: `respaldo-antes-pdf-alcom.dump`, en el servidor.
  - Se volvió a correr una vez por error: no duplicó nada (`ya existentes: 21`) y reescribió las mismas fechas.
- **15-dic, catálogo de Importación (JD-1068).**
  - Con `requirements:import-checklist` (hoja «Importación» del Excel de Marlene) se crearon 8 plantillas del tipo Importación (tipo 5), en `expediente`, sin autoridad ni frecuencia porque el Excel no las trae.
  - No hay activos de Importación todavía. Los da de alta la cliente (empresa PROPANE SERVICES, permiso SENER 1702C126001167).
  - Respaldo previo: `respaldo-antes-importacion.dump`, en el servidor.
  - Para deshacerlo, mientras no haya activos de Importación, basta con borrar las plantillas del tipo 5.
- **18-dic, catálogo de Comercialización (JD-1068).**
  - Marlene mandó `Checklist_Comercializacion_Final.xlsx` (22 documentos) para reemplazar el checklist que cargó tu `ComercializacionRequirementTemplateSeeder` (32 plantillas, tipo 2).
  - Con `requirements:import-checklist` se actualizaron 19 plantillas y se crearon 3.
    - Las 19 recibieron el nivel de riesgo, que no tenían.
    - Su descripción quedó solo «Frecuencia: …», sin «Dependencia #» ni «Tipo documento».
  - Con tinker se borraron las 13 que ya no vienen en el Excel: ids 1, 2, 3, 5, 6, 7, 8, 12, 13, 14, 17, 20 y 33.
    - La 3, «Permiso de expendio de petrolíferos /», es el mismo documento que la nueva «… CRE/CNE»: tu seeder quita «CRE» y «CNE» del nombre y deja la diagonal.
    - La 33, «Due diligence… VENTA», en el Excel nuevo es «… COMPRA».
  - No había activos de Comercialización, así que no se tocó ningún requerimiento ni documento. El activo lo da de alta la cliente.
  - Respaldo previo: `respaldo-antes-comercializacion.dump`, en el servidor.
  - **Ojo con `ProductionSeeder`:** llama a `ComercializacionRequirementTemplateSeeder`. Si se vuelve a correr con tu CSV, regresan las 13 plantillas borradas, porque busca por nombre.
- **18-dic, empresas TRANSPORTES MIGAR (id 45) y SOLUCIONES SOLTRACK / PROPANE LOGISTICA (id 46) (JD-1068).**
  - Marlene las pidió para dar de alta activos de Transporte. No existían en VIGIA; SOLTRACK / TRONCALNET (id 10) es otra empresa.
  - Se crearon con tinker (`firstOrCreate`) en el grupo VIGIA, con `show_in_processes = false` (no salen como carpeta en Procesos) y sin límite de activos. Es lo mismo que guarda el formulario de superadmin, que no se usó porque solo dev2.int y Kenneth son superadmin.
  - La copia de demostración SOLUCIONES TECNOLOGICAS PARA EL TRANSPORTE (id 26, grupo INTERA) no se tocó.
  - Al principio se pensó en dar de alta un responsable por empresa, porque la lista «Responsable» del activo filtraba por `company_id`. Marlene pidió un solo responsable para las dos, y eso se resolvió con el cambio de código de la sección 2 (18-dic, «responsables de varias empresas») y con la entrada siguiente.
  - Para deshacerlo, mientras no tengan activos, basta con borrar las dos empresas, después de quitárselas a Carlos (id 43) en Usuarios.
- **18-dic, responsables de Transporte y de TOTAL PROPANE, editados desde Usuarios (JD-1068).**
  - Marlene pidió por correo a Carlos Alonso Vargas Rojas (id 43) como responsable de TRANSPORTES MIGAR y de SOLUCIONES SOLTRACK / PROPANE LOGISTICA. Después pidieron a Oscar Eleno Villarreal Cruz (id 82) como responsable en TOTAL PROPANE (id 17).
  - Se hizo desde la pantalla de Usuarios (no con tinker), después de desplegar el cambio de código (main `806ea90`).
  - Antes → después:

    | Usuario | Alcance | Empresas | Área | Módulos del portal | Puestos |
    |---|---|---|---|---|---|
    | Carlos (43), antes | `company` | MIGAR CAPITAL (13) | `procesos` | vacío | 2 |
    | Carlos (43), después | `companies` | MIGAR CAPITAL, TRANSPORTES MIGAR, SOLUCIONES SOLTRACK / PROPANE LOGISTICA | `all` | `["regulatorio"]` | 2 (sin cambio) |
    | Oscar (82), antes | `companies` | PROPANE SERVICES, VIDENCI | `procesos` | vacío | 1 |
    | Oscar (82), después | `companies` | PROPANE SERVICES, TOTAL PROPANE, VIDENCI | `all` | `["regulatorio"]` | 1 (sin cambio) |

  - El área pasó de `procesos` a `all` porque un usuario solo de Procesos no entra a Activos y no sale en la lista de responsables. Los dos siguen viendo Procesos igual que antes.
  - Oscar sigue en estado `invited`: nunca aceptó su invitación.
  - Para deshacerlo: en Usuarios, regresar a cada uno al alcance, empresas y área de la tabla «antes». Si para entonces ya son responsables de activos, primero hay que cambiar el responsable de esos activos.
- **22-dic, empresa CORPORACIÓN ENERGÍA VERITAS (id 47).**
  - Leslie Karen la pidió para dar de alta su permiso de Comercialización H/19135/COM/2016 con el mismo checklist. Confirmó que es otra razón social que VERITAS ENERGÍA (KIWI GAS) (id 14).
  - Se creó con tinker (`firstOrCreate`) en el grupo VIGIA, con `show_in_processes = false` y sin límite de activos, igual que TRANSPORTES MIGAR y SOLUCIONES SOLTRACK / PROPANE LOGISTICA.
  - Responsable: Oscar Eleno Villarreal Cruz (id 82). Desde Usuarios solo se le agregó la empresa; ahora tiene PROPANE SERVICES, TOTAL PROPANE, VIDENCI y CORPORACIÓN ENERGÍA VERITAS.
  - **23-dic, activo de Comercialización.** Por excepción, Alberto lo dio de alta desde «+ Nuevo activo», con los datos que mandó Leslie (en los demás casos lo crea la cliente):
    - nombre «Corporación Energía Veritas Propano, GLP y Diésel» (mismo patrón que «Propane Services GLP»), código `H/19135/COM/2016`, responsable Oscar;
    - vigencia del permiso: 30/06/2016 a 30/06/2046 (30 años), usada como fechas de inicio y límite, así que sus 22 requerimientos tienen fecha límite 30/06/2046;
    - domicilio: el fiscal de su constancia (Monterrey, Nuevo León), porque no tiene instalaciones.
  - Para deshacerlo: borrar primero el activo; después quitarle la empresa a Oscar en Usuarios y borrar la empresa.
- **Auditorías #1 (P-ALC-002) y #15 (P-SOL-324).** Se abrieron cuando faltaba pdfparser y se quedaron con solo la pregunta fija. Eran de prueba y se dejaron así.
- **Los archivos que tienes modificados a mano en el servidor no se tocaron.** Alberto te dice cuáles son.
- **Despliegues:**
  - Siempre con la guía de `docs/PROCESOS.md` §16, revisando antes que `dev` tuviera todo lo de `main`.
  - Con migración o cambios en la cola, se detuvieron Apache y `VigiaQueueWorker`. Con solo PHP y vistas, no se detuvo nada.

## 4. En curso o planeado (todavía sin PR)

- **JD-924, vista del líder de auditorías.** Lo que se platicó contigo el 3-dic:
  - una regla en `User` (admin + Gerente + solo Procesos) que deja al líder fuera de la carpeta DIRECCIÓN, de los flujos de aprobación y del selector de aprobadores;
  - una columna `type` en `audits`;
  - una tabla de invitados del equipo auditor, aparte de `audit_user`;
  - una tabla de solicitudes de reprogramación (JD-929);
  - el seeder del programa 2027, solo para local;
  - la página de Indicadores de auditorías y la tarjeta de Auditorías en el inicio de Gestión.
- **JD-1040, Auditorías en tablet.** Va a cambiar `h-screen` por `h-dvh` en `vigia.blade.php`, con `h-screen` de respaldo.
- **Anexos del PR #11:**
  - #5: un auditor de una sola empresa recibe 403 en los anexos de otra empresa del grupo;
  - #9: solo se buscan anexos de la misma empresa.

## 5. Mensajes que se te redactaron

Puede que no todos se hayan enviado; por eso su contenido también está en las secciones de arriba. Los avisos de noviembre ya se atendieron (por ejemplo, el 500 de `Company` ya usa `Auth::hasUser()`), salvo uno de los temas de seguridad.

### 3-dic, antes de irte

> Hola André, antes de que te vayas te cuento qué voy a tocar de tu parte en Auditorías y te dejo unas preguntas:
>
> **Lo que voy a cambiar mientras no estás:**
> - una columna de tipo en `audits` (plan / reauditoría / dirigida);
> - un seeder con el programa 2027 del Excel, solo para local (en producción mandaría avisos a auditados reales);
> - una tabla nueva de invitados del equipo auditor, aparte de `audit_user`, para que no les lleguen los avisos de los auditados;
> - una tabla de solicitudes de reprogramación: "Reprogramar" ya no cambia la fecha directo, sino que manda una solicitud que aprueba el líder de auditorías, y el correo a los auditados sale al aprobarse. "Poner fecha" (la primera vez) y tu comando `audits:set-date` se quedan como están.
>
> **Preguntas:**
> 1. **Líder de auditorías como admin con puesto Gerente.** Vi dos efectos en el código:
>    - entra al paso 3 de los flujos de aprobación de impacto medio-alto y alto (cuando no se eligen aprobadores específicos), y como ese paso pide que aprueben todos, los flujos esperarían su firma;
>    - como admin con solo Procesos, ve la carpeta confidencial DIRECCIÓN.
>
>    ¿Está bien así o lo ajustamos?
> 2. ¿Quién revisa y mezcla los PR a `dev`, y quién sube `dev` a `main`, mientras no estás?
> 3. ¿Te parece bien que cambie "Reprogramar" como te conté arriba?
> 4. La página de Indicadores de auditorías y la tarjeta de Auditorías en el inicio de Gestión siguen "en construcción". ¿Las dejas para tu regreso o las tomo yo?
> 5. Los pendientes de anexos del PR #11 (#5 y #9) los tomo yo, salvo que prefieras otra cosa.
>
> ¡Felices vacaciones!

Lo que se decidió está en la sección 4 (JD-924).

### 4-dic, Inversiones acepta Word (PR #15)

> Inversiones ya valida el Anexo 8 por extensión, igual que tu arreglo de Procesos. Los Excel quizá ya fallaban en producción por la misma razón (`mimes`).

### 7-dic, carga masiva de usuarios (PR #16 y #17)

> Existe un comando nuevo, `users:import`, para dar de alta usuarios invitados desde un CSV. No cambia tu `UserController`. Ya se corrió en producción: 727 usuarios Solo Vista del grupo VIGIA.

### 9-dic, varios archivos en Inversiones (JD-1048)

> André, la clienta pidió poder subir varios archivos en las solicitudes de inversión (por ejemplo, Word y Excel), hasta 5, cada uno con "Anexo 8" en el nombre. Voy a agregar una tabla `investment_request_files` (un renglón por archivo); la migración copia ahí el archivo de las solicitudes que ya existen. No borro ni cambio las columnas `file_*` de `investment_requests`. Ticket JD-1048.

### 11-dic, checklists de Marlene (JD-1068)

> André, para JD-1068 (checklists de Marlene) agrego un grupo `'Almacenamiento'` con 10 alias en `database/seeders/data/requirement_document_aliases.php`. Así tu `requirements:import-documents` encuentra los PDF de la terminal ALCOM, que traen el nombre corto, sin número de permiso. No toco los grupos que ya existen. También agrego un comando nuevo, `requirements:import-checklist`, que crea plantillas en `requirement_templates` y requerimientos en `asset_requirements` sin cambiar las tablas. Aparte: `compliance:backfill-plantas-requirements` regresa a Pendiente los requerimientos que ya existen (porque `SyncAssetRequirementsService` usa `updateOrCreate`), así que mejor no correrlo en producción.
