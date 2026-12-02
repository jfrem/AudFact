# 04 — Modelo de Base de Datos y Estado Persistente (`AudFact`)

> **Fecha de levantamiento:** 2026-11-30  
> **Fuentes verificadas:** `app/Models/*.php` (9 modelos), `database/migrations/*.sql`, `app/Models/migration/*.sql`, `core/{Database,SqlServerConnectionExecutor}.php`, `app/Services/Audit/Pipeline/{AuditStateStore,BatchJobStore,SemanticEvaluationStore,AuditDocumentCache}.php`

---

## 1. Guía y Control de la Etapa 04

### Objetivo
Comprender la arquitectura de persistencia híbrida de **AudFact** sobre **Microsoft SQL Server** y **Redis 7**: la frontera entre tablas heredadas del ERP (`Discolnet`), tablas mixtas y tablas propias de auditoría; el Contrato de Identidad (`DisId`/`FacSec` vs `DisDetNro`/`FacNro`); las garantías transaccionales e idempotentes; las políticas de conexión/rendimiento y el espacio de claves Redis.

### Actividades Realizadas
- [x] **Contrastar `plans/database-schema.md` y `plans/audit-identity-contract.md` contra SQL vivo en `app/Models/*`:** Corregida la relación real `NitDocumentos` ↔ `AdjuntosDispensacion` (`n.NitMedDocId = a.AdjDisDocId AND n.NitSec = disp.DisNitSec`, evitando producto cartesiano) y documentada la dependencia cross-database con `DiscolmetsGx2QA` en `InvoicesModel`.
- [x] **Inspeccionar migraciones e índices DDL:** Revisados `001`–`005` y `optimize_audit_indexes.sql` en `database/migrations/`, además de `migration_AudDispEst_updated.sql`, `migration_AudDispCosto.sql`, `invoices.sql` y `update.sql` en `app/Models/migration/`.
- [x] **Auditar los 9 modelos PHP:** Mapeadas todas las operaciones (`read`, `idempotentWrite`, `nonReplayableWrite`), conexiones (`db2` vs `default`) y estructuras JSON/BLOB.
- [x] **Levantar el modelo de claves Redis:** Clasificados los espacios de nombres durables (sin expiración en vuelo) frente a los espacios con TTL explícito.
- [x] **Analizar consultas críticas y reglas del driver `pdo_sqlsrv`:** Documentadas las tablas temporales `#DISP/#CRUZE/#Sopo` de `InvoicesModel`, la verificación `DATALENGTH` de BLOBs y las restricciones nativas de `pdo_sqlsrv` (no CTEs con parámetros nombrados, no arrays bindeados).

### Herramientas Utilizadas
- Lectura directa de los 9 archivos en `app/Models/` y los 11 scripts `.sql` del repositorio.
- Inspección de stores Redis en `app/Services/Audit/Pipeline/*` y `app/Services/Finance/CurrencyExchangeService.php`.

### Criterio de Finalización Cumplido
- Diagrama ER alineado con los JOINs reales del código productivo.
- Las 6 preguntas clave respondidas con exactitud a nivel de tabla, columna, índice y transacción.

---

## 2. Diagrama Entidad-Relación Verificado

```mermaid
erDiagram
    NIT ||--o{ Clientes : "NitSec"
    NIT ||--o{ NitDocumentos : "NitSec"
    NIT ||--o{ Dispensacion : "NitSec = DisNitSec"
    NIT ||--o| AudDisp : "NitSec = FacNitSec"

    AudDisp ||--o{ AudDispCampo : "FacNitSec"
    NitDocumentos ||--o{ AudDispCampo : "NitSec + NitMedDocId"
    AudDispCampoCatalogo ||--o{ AudDispCampo : "CampoNombre"

    Dispensacion ||--o{ DispensacionDetalleServicio : "DisId"
    DispensacionDetalleServicio ||--o{ Factura : "DisId + DisDetId"
    Factura ||--o{ FacturaKardex : "FacSec"
    DispensacionDetalleServicio ||--o{ AdjuntosDispensacion : "DisId + DisDetId"
    NitDocumentos ||--o{ AdjuntosDispensacion : "NitMedDocId = AdjDisDocId (+ NitSec)"

    DispensacionDetalleServicio ||--o| AudDispEst : "DisDetNro = FacNro (1:1)"
    AudDispEst ||--o{ AudDispCosto : "FacNro (1:N por Intento)"

    NIT {
        int NitSec PK
        varchar NitCom
    }
    NitDocumentos {
        int NitMedDocId PK
        int NitSec FK
        varchar NitMedDocNom
        varchar NitMedDocCodAlt
        char NitMedDocOpc
    }
    Dispensacion {
        varchar DisId PK
        int DisNitSec FK
        datetime DisFecSol
    }
    DispensacionDetalleServicio {
        varchar DisId PK
        int DisDetId PK
        varchar DisDetNro UK
        char DisDetEst
        varchar DisDetUsuAud
        datetime DisDetFecAud
    }
    AdjuntosDispensacion {
        int AdjDisId PK
        varchar DisId FK
        int DisDetId FK
        int AdjDisDocId FK
        varchar AdjDisNom
        varbinary AdjDisDoc
        varchar AdjDisDocUrl
        char AdjDisOpc
        char AdjDisEstSop
        char AdjDisRec
        int RecConSopCod
        varchar AdjDisObsRec
        varchar AdjDisUsuAudi
        datetime AdJDisFecAudi
    }
    AudDisp {
        varchar FacNitSec PK
        nvarchar SystemPrompt
        bit Activo
        bit FactorConv
        int DiasVigencia
    }
    AudDispCampoCatalogo {
        varchar CampoNombre PK
        varchar TipoCampo
        varchar TipoDato
        bit EsVisual
        varchar Severidad
        varchar CodigoCampo
    }
    AudDispCampo {
        varchar FacNitSec PK
        int NitMedDocId PK
        varchar CampoNombre PK
        bit Activo
        int Orden
        char TipoCampoOverride
        varchar SeveridadOverride
        varchar DescripcionOverride
        varchar AplicaServicio
        bit EsMultiItem
    }
    AudDispEst {
        nvarchar FacNro PK
        nvarchar FacSec
        bit EstAud
        varchar EstadoDetallado
        bit RequiereRevisionHumana
        varchar Severidad
        nvarchar Hallazgos
        nvarchar DetalleError
        int DocumentosProcesados
        varchar DocumentoFallido
        int DuracionProcesamientoMs
        varchar FacNitSec
        varchar JobId
    }
    AudDispCosto {
        bigint AudCostoId PK
        varchar FacNro FK
        varchar FacNitSec
        nvarchar FacSec
        int Intento
        bigint TokensEntrada
        bigint TokensSalida
        bigint TokensPensamiento
        bigint TotalTokens
        varchar ModeloIA
        decimal CostoUSD
        decimal TrmAplicada
        decimal CostoCOP
        int DocsProcesados
        int DocsCacheHit
        bit EsCacheHitTotal
    }
```

---

## 3. Respuestas a las Preguntas Clave

### 3.1 ¿Qué tablas y vistas conforman el esquema de SQL Server y cómo se dividen entre el ERP (`Discolnet`) y `AudFact`?

> [!WARNING]
> **Dependencia topológica cross-database:** Las consultas combinan la base configurada en `DB_NAME`/`DB2_NAME` con referencias explícitas a `Discolnet.dbo.*` y, en `InvoicesModel`, exclusiones contra `DiscolmetsGx2QA.dbo.*`. Todas estas bases deben coexistir en la **misma instancia de SQL Server**.

| Clasificación | Objeto SQL Server | Modelo(s) PHP | Operación en AudFact |
| --- | --- | --- | --- |
| **ERP — Solo Lectura** | `vw_discolnet_dispensas` (Vista FDV) | `DispensationModel`, `AttachmentsModel` | Fuente de Verdad consolidada de entrega: paciente, médico, CIE, fechas, productos, `CUM`, `Lote`, cantidades e IDs MIPRES. |
| **ERP — Solo Lectura** | `NIT`, `Clientes`, `PerfilDeClientes`, `NitDocumentos` | `ClientsModel`, `AuditConfigModel`, `InvoicesModel`, `AttachmentsModel` | Maestro de EPS/clientes (`ParEpsSec > 0`, `PerCliCod = '2'`) y catálogo de soportes documentales exigidos (`NitMedDocOpc = 'N'`). |
| **ERP — Solo Lectura** | `Dispensacion`, `Factura`, `FacturaKardex`, `Tipos`, `DatosMipresDetalle` | `InvoicesModel`, `DispensationModel` | Filtrado de dispensaciones pendientes de auditar (sin saldos pendientes ni factura comercial activa sin nota crédito) y cruce de número de entrega MIPRES (`DatMipDirNoEnt`). |
| **ERP — Lectura + Escritura Parcial (`Z-IA`)** | `AdjuntosDispensacion` | `AttachmentsModel` (R), `AuditResultPersistenceModel` (W), `AuditStatusModel` (R) | Lectura de metadatos/BLOB/URL y marcación set-based por adjunto (`AdjDisEstSop = 'C'|'R'`, `AdjDisRec = 'N'|'S'`, `RecConSopCod = 30`, `AdjDisObsRec`, usuario `'Z-IA'`). |
| **ERP — Lectura + Escritura Parcial (`Z-IA`)** | `DispensacionDetalleServicio` | `InvoicesModel` (R), `AttachmentsModel` (R), `AuditResultPersistenceModel` (W) | Resolución `DisDetNro` ↔ `(DisId, DisDetId)` y sello de auditoría (`DisDetUsuAud = 'Z-IA'`, `DisDetFecAud = GETDATE()`). |
| **Propias AudFact (`Discolnet.dbo`)** | `AudDisp`, `AudDispCampo`, `AudDispCampoCatalogo` | `AuditConfigModel` | Parametrización dinámica de prompts, vigencia, campos y checks visuales por EPS. *(Existen además las migraciones `001`–`003` para `AudCatalogoCampo`, `AudCatalogoAlias` y `AudDocTipoCanonicoMap`).* |
| **Propias AudFact (`Discolnet.dbo`)** | `AudDispEst` | `AuditResultPersistenceModel` (W), `AuditStatusModel` (R) | Estado consolidado `1:1` por dispensación auditada, severidad, JSON completo de `Hallazgos`/timings y duración. |
| **Propias AudFact (`Discolnet.dbo`)** | `AudDispCosto` | `AuditCostModel` (R/W), `AuditResultPersistenceModel` (W) | Libro contable histórico `1:N` por intento con consumo de tokens Gemini, tarifa USD, TRM vigente y costo en COP. |

---

### 3.2 ¿Cómo funciona el Contrato de Identidad (`DisId`/`FacSec` vs `DisDetNro`/`FacNro`) y la cardinalidad entre entidades?

El sistema separa rigurosamente el identificador de agrupación de la orden/dispensación (`DisId`) del identificador único de la entrega documental auditable (`DisDetNro`):

```text
vw_discolnet_dispensas.DisId    == AudDispEst.FacSec == AudDispCosto.FacSec   (columna legacy de trazabilidad; relación 1:N)
DispensacionDetalleServicio.DisDetNro == vw_discolnet_dispensas.Dispensa == AudDispEst.FacNro (PK real 1:1)
```

- **Cardinalidades clave:**
  - **Cliente/EPS (`NitSec`) → Dispensaciones (`DisId`):** `1:N`.
  - **Dispensación cabecera (`DisId`) → Entregas (`DisDetNro`):** `1:N` (dos entregas hermanas pueden compartir el mismo `DisId`, pero tienen distinto `DisDetNro` y distinto `DisDetId`).
  - **Entrega (`DisDetNro`) → Adjuntos físicos (`AdjDisId`):** `1:N` (resueltos siempre vía `DisDetNro` → `DisId + DisDetId`, nunca solo por `DisId`).
  - **Entrega (`DisDetNro`) → Resultado de Auditoría (`AudDispEst.FacNro`):** **`1:1`** (PK clustered). La reserva atómica en Redis también usa `audit:reservation:disdetnro:{DisDetNro}` para no bloquear entregas hermanas.
  - **Resultado (`FacNro`) → Historial de Costos (`AudDispCosto`):** **`1:N`** (clave única lógica `(FacNro, Intento)` para conservar cada reauditoría).
- **Guardia de integridad:** Si el `dis_id`, `dis_det_nro` o `fac_nit_sec` del evento no coinciden con la cabecera devuelta por `vw_discolnet_dispensas`, el orquestador aborta con `AUDIT_IDENTITY_MISMATCH`. *(Nota: la columna `vw_discolnet_dispensas.facsec` minúscula es legacy y nunca debe usarse como `DisId`; asimismo, `AudDispEst.JobId` existe en tabla pero hoy no se puebla en SQL sino que se consulta desde Redis).*

---

### 3.3 ¿Cómo está estructurada la configuración dinámica por cliente (`audit-config`)?

Se modela en tres tablas normalizadas bajo `Discolnet.dbo` gestionadas por `AuditConfigModel`:
1. **`AudDisp` (Cabecera 1:1 por `FacNitSec`):** Guarda `Activo`, `SystemPrompt`, `FactorConv` y `DiasVigencia` (`INT NULL`, migración `004`: cuando es `NULL`, `AuditConfigModel` devuelve `null` y `DeliveryValidityEvaluator` aplica el fallback global de 60 días; en `MERGE` de actualización, `ISNULL(:dvU, target.DiasVigencia)` preserva el plazo previo si no se envía).
2. **`AudDispCampoCatalogo` (Catálogo maestro de campos):** Define `CampoNombre`, estrategia base `TipoCampo` (`E`, `S`, `B`, `V`), `TipoDato` explícito (`text`, `date`, `quantity`, `money`, `identity_doc_type`, `identity_doc_number`, `code`, `trace_token`, `person_name`, `institution_name`, `article_name`, `nit`), flag `EsVisual`, `Descripcion`, `Severidad` y `CodigoCampo` (prefijo `-COD-` en hallazgos).
3. **`AudDispCampo` (Matriz activa Cliente × Documento × Campo):** Enlaza `(FacNitSec, NitMedDocId, CampoNombre)` filtrando documentos obligatorios (`NitMedDocOpc = 'N'`) y permite personalizar por documento `Orden`, `DescripcionOverride`, `SeveridadOverride`, `AplicaServicio` (`TODOS`, `POS`, `MIPRES`), `EsMultiItem` (`items[]` vs `fields`) y `TipoCampoOverride` (`CHAR(1) NULL`, migración `005`, usado p. ej. para evaluar `Medico` en `FORMULA MEDICA` con `'P'` = presencia bilateral mediante `COALESCE(ac.TipoCampoOverride, cat.TipoCampo)`). Al guardar (`saveConfig`), ejecuta `MERGE` en `AudDisp` + reemplazo transaccional `DELETE + INSERT` en `AudDispCampo` bajo `nonReplayableWrite`.

---

### 3.4 ¿Cómo se persisten transaccionalmente resultados, hallazgos documentales y costos IA?

`AuditResultPersistenceModel::persist()` encapsula **4 escrituras coordinadas dentro de una única transacción SQL** en `idempotentWrite()` sobre la conexión `default`:

1. **Upsert serializable en `AudDispEst` (`upsertAuditResult`):** Ejecuta `UPDATE Discolnet.dbo.AudDispEst WITH (UPDLOCK, SERIALIZABLE) WHERE [FacNro] = @FacNro; IF @@ROWCOUNT = 0 INSERT ...` evitando condiciones de carrera (*merge hazards* o *read-before-write*). Almacena en `Hallazgos` (`NVARCHAR(MAX)`) el objeto JSON completo (`items`, decisiones por campo/documento, métricas y timings).
2. **Actualización *set-based* de `AdjuntosDispensacion` (`executeAttachmentUpdates`):** Empareja cada decisión documental prioritariamente por `attachment_id` (`AdjDisId`) y como respaldo por nombre normalizado; si existe una decisión rechazada sin archivo físico (ej. documento faltante `MAP`), la asigna al soporte fallback (`DISPENSA`). Actualiza todos los adjuntos en **una sola sentencia `UPDATE ... FROM AdjuntosDispensacion INNER JOIN (VALUES ...)`** marcando usuario `'Z-IA'`, `AdjDisEstSop` (`'C'` conforme / `'R'` rechazado), `AdjDisRec` (`'N'` / `'S'`), `RecConSopCod = 30` y `AdjDisObsRec`.
3. **Trazabilidad en `DispensacionDetalleServicio`:** Actualiza `DisDetUsuAud = 'Z-IA'` y `DisDetFecAud = GETDATE()` para `(DisId, DisDetId)`.
4. **Registro contable en `AudDispCosto` (`AuditCostModel::recordCost`):** Calcula `NextIntento = COALESCE(MAX(Intento), 0) + 1` bajo bloqueo `WITH (UPDLOCK, HOLDLOCK)` por `FacNro`, liquida `CostoUSD` con precisión de 8 decimales sobre tokens de entrada y `salida + pensamiento`, multiplica por la `TrmAplicada` vigente (`CurrencyExchangeService`) e inserta la fila del intento.

Tras confirmar el `COMMIT`, invalida el namespace de caché de consultas del cliente y `AuditPersistenceWorker` invoca `updateFinalTimings()` (`nonReplayableWrite`) para sellar la duración total end-to-end.

---

### 3.5 ¿Qué política de conexiones, BLOBs, paginación e índices protege el rendimiento de SQL Server?

- **Separación de conexiones y consistencia post-escritura:**
  - `db2` (`DB2_*`): Todas las lecturas operativas pesadas (`InvoicesModel`, `DispensationModel`, `AttachmentsModel`, `ClientsModel`, `AuditConfigModel::getConfig`).
  - `default` (`DB_*`): Todas las escrituras y, por diseño deliberado, las lecturas de `AuditStatusModel` (con degradación automática a `db2` en `readWithFallback()`) y `AuditCostModel`, garantizando que el frontend vea de inmediato una auditoría recién persistida.
- **Conexiones efímeras y política de reintento (`SqlServerConnectionExecutor`):** Hasta 4 intentos con pausas `1s / 5s / 30s`; solo repite errores transitorios de red/apertura (`08*`, `SHUTDOWN`, `HYT00` en login) en operaciones `READ` o `IDEMPOTENT_WRITE`, cerrando siempre `closeCursor()` y descartando el `PDO` al terminar el callback.
- **Integridad y streaming de BLOBs (`AttachmentsModel`):** Para descargas HTTP transmite con `PDO::PARAM_LOB` cerrando stream y cursor; para el pipeline IA consulta `AdjDisDoc` y `DATALENGTH(AdjDisDoc)` juntos y aborta técnicamente si `strlen($bytes) !== $expectedLength` (evitando pasar documentos truncados a Gemini).
- **Optimización de búsqueda y lotes (`InvoicesModel` + índices):** Materializa tablas temporales `#DISP`, `#CRUZE`, `#ADJ` y `#Sopo` acotando rangos de fechas semi-abiertos (`>= @from AND < DATEADD(day, 1, @to)`) para preservar sargability de índices; prepara el script multi-sentencia con `PDO::SQLSRV_ATTR_DIRECT_QUERY => true` (evitando `sp_prepexec` antes de que existan las `#temp` y sus índices clustered) y enlaza `:facNitSec` como `string` (`PDO::PARAM_STR`, acorde a `Dispensacion.DisNitSec NVARCHAR(20)`) para evitar `CONVERT_IMPLICIT`. Limita páginas interactivas a `100` filas y usa barrido *keyset* en congelación batch (hasta `50,000`). En `AudDispEst` operan los índices `PK_AudDispEst (FacNro)`, `IX_AudDispEst_FacSec`, `IX_AudDispEst_NitFecha (FacNitSec, FechaCreacion DESC) INCLUDE (...)` e índices de severidad (`optimize_audit_indexes.sql`).
- **Guardrails específicos de `pdo_sqlsrv`:** Prohibido usar CTEs (`WITH ... AS`) junto a parámetros nombrados `:param` (dispara `SQLSTATE[07002]`), prohibido pasar arrays en `bindValue` (`SQLSTATE[IMSSP]`), obligatorio usar `WITH (NOLOCK)` en consultas operativas de solo lectura sobre el nodo primario (incluida `vw_discolnet_dispensas` en `DispensationModel` con `RCSI = OFF`), y obligatorio usar `PDO::SQLSRV_ATTR_DIRECT_QUERY => true` en scripts multi-sentencia con `#temp` junto a `PDO::PARAM_STR` para `:facNitSec` (`NVARCHAR(20)`).

---

### 3.6 ¿Qué modelo de datos complementario vive en Redis (claves, estructuras y expiración)?

Todas las claves llevan el prefijo `REDIS_PREFIX` (por defecto `audfact:`):

| Espacio de Claves | Tipo Redis | Expiración (TTL) | Propósito |
| --- | --- | --- | --- |
| `audit.batch.inbox`, `audit.{inbox,documents,semantic,persistence,results}.{priority,batch}`, `audit.telemetry`, `audit.dlq` | `Stream` | Sin TTL; poda segura `MINID` (`WORK_STREAM_LUA`) | Bus de eventos por carril, telemetría SSE y cola de fallos definitivos. |
| `audit:execution:{version,heartbeat,paused}`, `audit:admission:paused`, colas/leases/fences/outbox de `FairAuditTaskQueue` | `String` / `Hash` / `List` / `ZSet` | Sin TTL en estructuras activas (`heartbeat` = `30 s`) | Estado del protocolo durable v2, turnos Round-Robin y recibos de ejecución; depurado por `gc()` de `worker-execution-maintenance`. |
| `audit:reservation:disdetnro:{DisDetNro}` | `String` (JSON) | Sin TTL mientras viva la auditoría | Candado idempotente `1:1` con `AudDispEst.FacNro` que impide auditar dos veces la misma entrega en paralelo. |
| `audit:{auditId}:state` (y sub-claves de documentos/timings) | `String` / `Hash` | Sin TTL en curso; `AUDIT_STATE_TTL` (`86,400 s`) al terminar | Máquina de estados de cada auditoría individual y consolidación previa a SQL. |
| `job:{jobId}:{state,audits,by_dispensa,candidates}`, `jobs:active:nit:{nit}` | `String` / `Hash` / `List` | Activos sin TTL; terminales `AUDIT_JOB_TTL` (`86,400 s`) | Progreso atómico de lotes masivos, mapeo `(jobId, DisDetNro) -> auditId` y bloqueo de lotes concurrentes por NIT. |
| `audit:semantic:v2:{auditId}:{docId}:{planId}`, `semantic:match:v6:{modelHash}:{purpose}:{cacheHash}`, *flight locks* | `Hash` / `String` | Plan activo sin TTL; veredictos/caché `86,400 s+` | Planes de olas semánticas, deduplicación *single-flight* y caché contextual de pares evaluados. |
| Caché documental (`AuditDocumentCache`) y extracción (`ExtractionCacheManager` `:maxp:{N}`) | `String` / `Hash` / `ZSet` | TTL configurable + poda activa de reservas | Bytes temporales de soportes (tope `256 MiB` / `1024` entradas) y resultados JSON de extracción por `SHA-256`. |
| `audit:persistence:*` | `List` / `Hash` / `Set` | `AUDIT_PERSISTENCE_QUEUE_TTL` (`604,800 s`) | Particionado de slots SQL estables por job y deduplicación de `rules_evaluated`. |
| `finance:trm:usd_cop`, cuotas `GeminiQuotaBudget`, `RateLimit`, barrera `X-Idempotency-Key` | `String` / `ZSet` / `Hash` | TRM `86,400 s`; idempotencia `300 s`; ventanas deslizantes `60 s` / `1 d` | Caché financiera USD→COP, control compartido RPM/TPM/RPD de Gemini y protección de entrada HTTP. |
