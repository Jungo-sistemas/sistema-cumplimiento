# Cumplimiento — cómo funciona el área

Guía para entender qué hace el área de Cumplimiento de Jungo Cumple (Fiscal y Regulatorio), cómo está
armada en el código y qué reglas no hay que romper. Está escrita para quien va a darle soporte,
programar en ella o revisar un problema en producción. Refleja el estado del código a diciembre de
2026. La parte de Procesos y Auditorías está en [PROCESOS.md](PROCESOS.md).

---

## 1. Qué es Cumplimiento, en una frase

Es el lugar donde cada empresa del grupo lleva el control de **lo que la ley le exige**:

- **Cumplimiento Regulatorio:** sus **activos** (estaciones, plantas, autotanques, semirremolques…)
  y, por cada uno, el **checklist de requerimientos** (permisos, dictámenes, pólizas, NOM…) con su
  documento oficial, su vigencia y quién lo trae.
- **Cumplimiento Fiscal:** los **documentos generales** de la empresa (actas, poderes, escrituras,
  contratos…) con su archivo vigente y su histórico.

El **Tablero** junta todo el regulatorio en un "nivel de cumplimiento" por impacto, empresa, tipo de
activo y entidad (ASEA, CRE…).

---

## 2. Vocabulario

| Término en pantalla | En el código | Qué es |
|---|---|---|
| Activo | `Asset` (tabla `assets`) | Lo que se tiene que mantener en regla: una estación, una planta, un ATQ. Puede tener un **padre** (`parent_asset_id`), p. ej. un ATQ cuelga de su planta. |
| Tipo de activo | `AssetType` (tabla `asset_types`) | EC, ES, Plantas, ATQ, Semirremolque, Transporte… **Decide el checklist.** |
| Checklist / plantilla | `RequirementTemplate` (tabla `requirement_templates`) | Cada renglón del checklist de un tipo de activo: nombre, autoridad, categoría, subtipo, prioridad, área responsable. |
| Requerimiento | `AssetRequirement` (tabla `asset_requirements`) | El renglón del checklist **para un activo concreto**: su estado, fecha límite, vigencia y documento vigente. |
| Documento oficial | `AssetRequirementDocument` | El archivo que demuestra el cumplimiento. Tiene versiones; solo uno es el vigente (`is_current`). |
| Tarea | `Task` (+ `TaskDocument`) | Trabajo asignado a personas dentro de un requerimiento: inicial, renovación, check-in, revisión, manual. |
| Bodega | `asset_requirements.bodega` | Dónde está guardado el documento **físico**. Solo la cambia un admin y queda en el historial. |
| Documentos extra | `AssetExtraDocument` | Archivos del activo que no son de ningún requerimiento. |
| Impacto | `requirement_templates.priority` | alta, media o baja. Es lo que usa el Tablero. No tiene que ver con el semáforo de vencimiento. |
| Entidad | `requirement_templates.authority` | La autoridad que lo pide (ASEA, CRE, CNE, STPS…). Filtro del Tablero. |
| Documento general | `Document` + `DocumentVersion` + `DocumentFolder` | Documento fiscal/legal de la empresa (Cumplimiento Fiscal), sección 9. |
| Empresas "otras" | `companies.otras = true` | Gasolineras externas del grupo. Salen aparte, bajo "Otras empresas". No aparecen en Procesos. |

---

## 3. Quién puede hacer qué

Los roles son los mismos que en Procesos: **superadmin**, **admin**, **operative** (operativo) y
**readonly** (solo lectura). Ver [PROCESOS.md §3](PROCESOS.md#3-quién-puede-hacer-qué).

### Acceso al área

- Cada usuario tiene marcados los **módulos del portal** que ve (`users.portal_modules`, casillas en
  "Agregar usuario"). Cumplimiento son dos: **Fiscal** y **Regulatorio**. Se revisa con
  `User::canEnterPortalModule()`. De ahí se deriva `module_access` (`all`, `cumplimiento`,
  `procesos`), que sigue usándose para avisos, admins por área y licencia.
- Un admin **"Solo Procesos" no entra a Cumplimiento** (los admins ya no se saltan `module_access`).
- Cada admin solo da o quita los módulos que él mismo tiene (`grantablePortalModules`).

### Qué puede hacer cada rol en Regulatorio

| Acción | Admin | Operativo | Solo lectura |
|---|---|---|---|
| Ver activos y requerimientos de sus empresas | ✔ | ✔ | ✔ |
| Crear, editar, desactivar activos | ✔ | ✔ (sus empresas) | — |
| Subir documento oficial | ✔ con fechas | ✔ **sin fechas** (las fechas las pone un admin) | — |
| Corregir fechas de un documento | ✔ | — | — |
| Marcar "En trámite" | ✔ | ✔ | — |
| Cambiar la bodega | ✔ | — | — |
| Exportar reporte de activos | ✔ | — | — |

### Empresas que ve cada quien

- Sin empresa asignada = ve **todas** las del grupo. Con una o varias = solo esas
  (`accessibleCompanyIds()`, `canAccessCompany()`).
- El filtro de empresa de Activos y de Documentos tiene la opción **"Otras"** para las externas.

---

## 4. Activos

- **Estados** (`Asset::STATUSES`): `active` = Operando, `under_construction` = En construcción,
  `inactive` = Sin operación. Un activo inactivo **no acepta documentos oficiales**.
- **Vehículos** (`Asset::VEHICLE_TYPES`: Tracto, Semirremolque, ATQ, Carro tanque, Cilindrera) tienen
  campos propios: número económico, NIV, marca, modelo, placas, recipiente y capacidad. El formulario
  los muestra solo para esos tipos.
- **Dirección** en formato México: calle, colonia, municipio, CP y estado (`MEXICO_STATES`).
- **Padre-hijo:** un ATQ se liga a su planta y un semirremolque a su permiso de transporte.
- **Licencia:** al crear un activo se revisa el límite del plan (`LicenseService::hasCapacity()`).
  Si se llegó al tope, no deja crear más (sección 11).
- **Eliminar** solo se puede si el activo no tiene requerimientos. Lo normal es **desactivarlo**.

### Cómo se arma su checklist

`SyncAssetRequirementsService::handle()`:

1. Al **crear** un activo se crea un requerimiento por cada plantilla de su tipo, en `pending`, con
   fecha límite = `compliance_due_date` del activo o, si no tiene, **un año desde hoy**.
2. Al **cambiar el tipo** de un activo se vuelve a sincronizar con `removeObsolete: true`.

> **Cuidado:** cambiar el tipo de un activo **borra los requerimientos que no existan en el checklist
> del tipo nuevo**, con todo su avance. Para plantillas nuevas en activos que ya existen se usan los
> comandos de *backfill* (sección 12), que solo agregan lo que falta y no tocan lo registrado.

### Lista y reporte

- `/assets`: filtros por empresa (o "Otras"), tipo, estatus, ubicación y buscador. **Recuerda** el
  último filtro y pestaña de cada usuario.
- La selección para el **reporte Excel** vive en el navegador (`sessionStorage`,
  `assets-report-selection:<userId>`), así no se pierde al buscar. "Seleccionar los N de <filtro>"
  usa `filteredIds`.
- El reporte (`AssetComplianceReportController`) se escribe en **streaming**
  (`App\Support\StreamingXlsxWriter`) y carga los requerimientos de 100 en 100 activos. El grupo
  completo tarda unos 19 s.

---

## 5. Checklists (plantillas de requerimientos)

Cada `RequirementTemplate` pertenece a un **tipo de activo** y tiene:

| Campo | Valores | Para qué |
|---|---|---|
| `category` | `expediente`, `alta` (Alta / Modificación), `baja` | Ciclo de vida. Los vehículos usan las tres; si un tipo tiene `alta`/`baja` la ficha se ve por categorías. |
| `subtype` | identificación, permiso, licencia, contrato, póliza, recipiente, ubicación, combustible, NOM, dictamen, aviso, estudio, fotografía, otro | Orden en que se agrupan en la ficha (`SUBTYPE_ORDER`). |
| `priority` | alta, media, baja | **Impacto** en el Tablero. Vacío = "Sin impacto definido". |
| `authority` | ASEA, CRE, CNE, STPS… | **Entidad** en el Tablero. |
| `responsible_area` | texto | Área que normalmente lo tramita (filtro en la ficha). |

### Estado de los checklists (base local, dic 2026)

| Tipo | Activos | Plantillas | Sin prioridad |
|---|---|---|---|
| ATQ | 381 | 57 | 57 |
| EC | 222 | 66 | 0 |
| Semirremolque | 129 | 57 | 57 |
| Plantas | 61 | 71 | 1 |
| ES | 56 | 72 | 0 |
| Comercialización | 4 | 32 | 32 |
| Transporte | 3 | 41 | 0 |
| Almacenamiento | 1 | 1 | 1 |
| Tracto, Carro tanque, Cilindrera | 0 | 57 c/u | 57 c/u |
| Importación | 0 | 0 | 0 |

**Lo que falta:**

- **Migrar los activos** que todavía no están (Tracto, Carro tanque, Cilindrera, más vehículos y
  plantas). Se cargan con seeders desde los CSV de `database/seeders/examples/`.
- **Checklists incompletos:** Almacenamiento (1 plantilla) e Importación (ninguna).
- **Prioridad:** los checklists de vehículos y Comercialización no la tienen, así que en el Tablero
  salen como "Sin impacto definido". El cliente tiene que asignarla.

---

## 6. Requerimientos: estados y ciclo de vida

### Estado (`asset_requirements.status`, enum `RequirementStatus`)

| Valor | En pantalla | Significa |
|---|---|---|
| `pending` | Pendiente | Recién creado; nadie ha hecho nada. |
| `in_progress` | En proceso | Tiene tareas avanzadas, o se reabrió. |
| `in_transit` | En trámite | Ya se metió ante la autoridad y se espera la resolución. **No vence mientras esté así.** |
| `completed` | Completado | Tiene documento oficial vigente. |
| `expired` | Expirado | Pasó la fecha límite sin completarse. |
| `cancelled` | Cancelado | No aplica. No cuenta en el Tablero. |

### Cómo se mueve

1. **Subir documento oficial** (`UploadOfficialDocumentService`) es lo que lo **completa**. En una
   sola transacción:
   - guarda el archivo como versión nueva (el anterior queda en el histórico, `replaced`);
   - pone el requerimiento en `completed` con `issued_at`, `expires_at` y `current_document_id`;
   - cierra la tarea de renovación abierta, si había.
2. Al subir se elige el **modo de fechas**: *sin fechas*, *solo emisión* o *con renovación* (pide
   vencimiento). Se pueden subir **hasta 5 archivos** a la vez (PDF, JPG, PNG o ZIP; máx. 50 MB c/u).
3. Si tiene vencimiento, se **sugiere una tarea de renovación** para 60 días antes ("Renovar X
   2027"), asignada al responsable del activo. La tarea **se sugiere, no se crea sola**.
4. **En trámite** solo se puede marcar si todas sus tareas están terminadas.
5. **Reabrir** lo regresa a `in_progress`.
6. **Expirar:** el comando diario `requirements:expire` pasa a `expired` los que tienen `due_date`
   vencida y no están completados, cancelados ni en trámite.

### Semáforo de la ficha (`AssetRequirement::risk_level`)

Por cercanía a la fecha límite: **expirado**, **peligro** (≤ 30 días), **advertencia** (≤ 60 días) o
normal. Es distinto del **impacto** (prioridad fija del checklist).

### Préstamo del documento físico (check-out / check-in)

Si alguien se lleva el documento físico, se registra un **check-out** con fecha de regreso y
responsable de la misma empresa. Se crea una tarea de **check-in** que queda abierta hasta que lo
regresa. Solo se puede si el requerimiento ya tiene documento oficial.

### Historial

Cada requerimiento tiene **historial de documentos** (versiones con fechas) y **bitácora**
(`AuditLog` vía `AuditLogger`): tareas creadas, editadas, completadas, reabiertas y borradas, y
cambios de bodega (de → a).

---

## 7. El Tablero (Nivel de cumplimiento)

`/dashboard` → `ComplianceDashboardController` + `App\Application\Compliance\ComplianceLevelService`.

Muestra dos cosas: el **nivel de cumplimiento** y la tabla **"Próximos a vencer"** (de 20 en 20).
Las tarjetas y pestañas viejas de Requerimientos/Tareas se quitaron a petición del cliente
(`ComplianceDashboardService` quedó sin uso).

**Estados del Tablero** (`stateCondition()`):

| Estado | Regla |
|---|---|
| Cumplido | `completed` y sin vencimiento, o con vencimiento de hoy en adelante. |
| En trámite | `in_transit`. |
| Pendiente | No completado, no en trámite, no expirado y fecha límite de hoy en adelante (o sin fecha). |
| Vencido | Completado pero su documento ya venció, **o** `expired`, **o** pasó la fecha límite sin completarse. |
| *(Cancelados)* | No cuentan. |

- Se agrupa por **impacto**, **empresa**, **tipo de activo** y **entidad**, y se filtra por
  cualquiera de ellos (`?empresa=`, `tipo_activo`, `impacto`, `entidad`).
- **Próximos a vencer:** para los completados usa la vigencia del documento (`expires_at`); para los
  demás, la fecha límite (`due_date`).
- **Exportar** (`dashboard.level.export`) baja el detalle a Excel en streaming.

---

## 8. Correos y avisos de Cumplimiento

| Aviso | Cuándo | A quién |
|---|---|---|
| Requerimiento próximo a vencer (`RequirementDueSoonNotification`) | `requirements:notify-due-soon`, diario 8:00, a **60, 30, 7 y 1 día** de la fecha límite. Uno por persona con todos sus requerimientos. | Al **responsable del activo**. Por correo y en la campana. |
| Licencia por vencer / vencida | `licenses:check`, diario 7:00 | Al superadmin (sección 11). |

> **Hueco conocido:** el aviso solo revisa la **fecha límite de requerimientos no completados**. Un
> requerimiento **completado cuyo documento está por vencer** (`expires_at`) no manda correo: sale en
> "Próximos a vencer" del Tablero y depende de la tarea de renovación. Tampoco hay aviso por correo de
> documentos generales por vencer. Si un activo no tiene responsable, nadie recibe el aviso.

Los correos usan la plantilla de Jungo Cumple y salen por la cola (**VigiaQueueWorker** en
producción). Para verlos en local: `/dev/correos`.

---

## 9. Cumplimiento Fiscal: Documentos generales

`/documents` → `DocumentController`, `DocumentVersionController`.

- **Carpetas del grupo** (`DocumentFolder`): Corporativos / societarios, Inmobiliarios, Comerciales /
  contractuales, Operativos críticos, y En trámite y regularización. Adentro se filtra por empresa
  (con "Otras") y por tipo, con buscador por nombre o referencia.
- **Tipos** (`Document::DOCUMENT_TYPES`): acta constitutiva, actas, poderes, escrituras, contratos,
  convenios, recibos, pagaré, títulos de concesión, etc.
- Cada documento tiene **referencia**, **bodega**, **responsables** (texto separado por comas) y
  **Accesos** (personas, solo informativo; no controla quién lo ve).
- **Un solo archivo vigente:** subir uno nuevo (con su vigencia) manda el anterior al **"Histórico
  documental"**. Modos de fecha: sin fechas, solo emisión o emisión y vencimiento.
- **Vigencia** (`vigenciaStatus()`): vencido, por vencer (≤ 60 días), vigente o sin vencimiento.
- **Papelera:** solo admins. Se guarda 2 meses y el comando diario `documents:purge-trash` (1:00) la
  purga sola.
- **Quién lo ve:** si tiene empresa, quien tenga acceso a esa empresa; si no tiene empresa, todo el
  grupo.
- Reporte semanal: `/documents/report/weekly`.

> Decisión del cliente (oct 2026): se construyeron y **se descartaron** la carga múltiple, el botón
> "Reemplazar", el ZIP y una reestructura "estilo carpeta" con oficio/bodega por archivo. Si se vuelve
> a pedir, plantearlo primero en papel.

---

## 10. Secciones del portal que aún no existen

`App\Support\PortalModules::COMING_SOON` muestra "Próximamente" en: **Expediente Fiscal y Legal**,
**Agente InfoSAT y MP12** (Fiscal), **Marcas** y **Terrenos** (Regulatorio). Al construir una, se
quita de esa lista.

---

## 11. Licencias

`LicenseService`, tabla `licenses` (de una empresa o de un grupo), comando `licenses:check`.

- **Precio** = plan de activos (Básico, Profesional, Empresarial, Enterprise) **+ $6,000/mes si
  incluye Procesos**.
- Si la empresa es de un grupo, **la licencia es del grupo**.
- El plan define el **límite de activos**: al llegar al tope ya no deja crear más.
- Se activan por **un mes** desde Superadmin → Empresas / Grupos. El superadmin recibe recordatorios
  antes de vencer. Al vencer, la empresa o grupo queda con `is_active = false` y
  `EnsureLicenseActive` saca a todos sus usuarios, **incluido su admin**.

> **Regla que no hay que romper:** si una empresa o grupo **nunca ha tenido licencia**, no se
> restringe nada (`isAccessAllowed()` / `hasProcesosAccess()` devuelven `true`). Así no se bloqueó a
> los clientes actuales al lanzar las licencias.

---

## 12. Comandos útiles

| Comando | Para qué |
|---|---|
| `requirements:expire [--dry-run]` | Pasa a Expirado lo que venció (diario 0:05). |
| `requirements:notify-due-soon [--dry-run]` | Avisos de 60/30/7/1 días (diario 8:00). |
| `documents:purge-trash` | Purga la papelera de Documentos generales (diario 1:00). |
| `licenses:check` | Recordatorios y corte de licencias (diario 7:00). |
| `requirements:import-documents {carpeta} [--asset=] [--alias=*] [--dry-run]` | Carga masiva de documentos de un activo hacia sus requerimientos; la versión más reciente queda vigente. Si trae CSV, actualiza fechas. |
| `documents:import-general` | Carga masiva de Documentos generales desde CSV. |
| `documents:retype-otros` | Reasigna documentos que quedaron como "Otros". |
| `compliance:backfill-ec-es-requirements [--dry-run]` | Agrega a EC/ES existentes los requerimientos del checklist nuevo, sin tocar los registrados. |
| `compliance:backfill-plantas-requirements [--dry-run]` | Lo mismo para Plantas. |
| `compliance:cleanup-legacy-ec-es [--dry-run]` | Borra plantillas viejas de EC/ES (reasignando antes sus documentos). |
| `compliance:normalize-global-catalog [--dry-run]` | Une plantillas duplicadas por nombre. |
| `requirements:fix-nom-names` | Restaura el año en nombres de NOM que un seeder recortó. |
| `groups:merge-intera-into-vigia [--dry-run]` | Movió las empresas de INTERA a VIGIA (ya se corrió). |

Seeders de activos: `AtqKiwiSeeder`, `AtqMdiSeeder`, `SemirremolquePropaneSeeder`,
`SemirremolqueMigarSeeder`, `EsSeeder`, `PlantasSeeder`. Checklists: `VehiculosRequirementTemplateSeeder`
(expediente 35 + alta 16 + baja 6) y los de EC/ES/Plantas.

---

## 13. API para otros sistemas

`routes/api.php`, prefijo `/api/v1`, protegido con token (`api.token` → `ValidateApiToken`). Los
tokens los crea el superadmin en **Superadmin → API tokens**.

- `GET asset-types` y `GET asset-types/{slug}/requirements`: tipos de activo y su checklist.
- `GET companies` y `GET companies/{company}/assets`: empresas y sus activos.

---

## 14. Seguridad de acceso

- **2FA por correo:** código de 6 dígitos que vence en 10 minutos (máximo 5 intentos). En local
  siempre es `111111`.
- **"Confiar en este equipo":** cookie `jc_trusted_device` por `auth.two_factor_remember_days` días
  (3 por defecto).
- Usuarios por **invitación** con enlace (`/invitation/{token}`). Solo el superadmin borra admins.

---

## 15. Archivos clave

```
app/Models/Asset.php                       Activo: estados, vehículos, padre-hijo
app/Models/AssetRequirement.php            Requerimiento: semáforo, expiración, en trámite, completar
app/Models/RequirementTemplate.php         Checklist: categorías, subtipos, prioridad
app/Models/AssetRequirementDocument.php    Documento oficial y sus versiones
app/Models/Task.php                        Tareas (inicial, renovación, check-in, revisión)
app/Models/Document.php                    Documentos generales (Fiscal): tipos, vigencia
app/Enums/RequirementStatus.php            Estados del requerimiento
app/Services/SyncAssetRequirementsService.php          Arma el checklist de un activo
app/Services/Requirements/UploadOfficialDocumentService.php  Subir documento oficial = completar
app/Application/Compliance/ComplianceLevelService.php  Tablero: estados, filtros, próximos a vencer
app/Services/LicenseService.php            Planes, límite de activos, licencias
app/Support/StreamingXlsxWriter.php        Excel grandes sin agotar memoria
app/Support/PortalModules.php              Módulos del portal y secciones "Próximamente"
app/Http/Controllers/AssetController.php                Activos: lista, ficha, alta, edición
app/Http/Controllers/AssetRequirementController.php     Completar, en trámite, reabrir, bodega
app/Http/Controllers/AssetRequirementDocumentController.php  Subir, fechas, historial, renovación
app/Http/Controllers/RequirementTaskController.php      Tareas, check-out / check-in
app/Http/Controllers/AssetComplianceReportController.php  Reporte Excel de activos
app/Http/Controllers/ComplianceDashboardController.php  Tablero y su exportación
app/Http/Controllers/DocumentController.php             Documentos generales
resources/views/assets/, dashboard/, documents/          Vistas
database/seeders/examples/                 CSV de activos para migrar
```

---

## 16. Producción: lo que hay que saber

El servidor, el despliegue y el uso de tinker son los mismos que en
[PROCESOS.md §16](PROCESOS.md#16-producción-lo-que-hay-que-saber). Lo propio de Cumplimiento:

- Los archivos están en el disco `private`:
  - documentos oficiales: `storage/app/private/companies/{empresa}/requirements/{requerimiento}/official-documents/`;
  - documentos generales: `storage/app/private/documents/{empresa}/{documento}/versions/`.
- Los avisos y la expiración dependen del **programador** (tarea `LaravelScheduler-Cumplimiento`) y
  de la **cola** (VigiaQueueWorker). Si alguno está detenido, no salen los correos o no se marcan los
  vencidos.
- Antes de un comando de carga o de backfill, correrlo con `--dry-run` y revisar la salida.
- El respaldo (`C:\Users\adminvigia\Backup.ps1`, fuera del repo) copia `storage\app\private` de forma
  incremental y la base con `pg_dump`. No volver a copias completas por fecha: llenaron el disco el
  31-oct-2026.
