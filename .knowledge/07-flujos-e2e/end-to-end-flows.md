# 07 — Flujos End-to-End (`AudFact`)

> **Fecha de levantamiento:** 2026-11-30  
> **Fuentes verificadas:** `app/Controllers/{AuditController,AuditFlowController,AuditDlqController}.php`, `app/Services/Audit/AuditBatchOrchestrator.php`, `app/Services/Audit/Telemetry/TelemetryPublisher.php`, `app/Services/Audit/Pipeline/{AuditEvent,AuditEventPublisher,AuditEventConsumer,AuditAdmissionGuard,AuditExecutionConfig,AuditExecutionMaintenance,AuditTaskStage,FairAuditTaskQueue,AuditTaskRunner,AuditTaskCommitter,AuditTaskOutbox,BatchRequestedWorker,DocumentAuditOrchestrator,AttachmentDownloadWorker,AuditDocumentPrefetchGate,DocumentExtractionWorker,GeminiQuotaBudget,DocumentNormalizer,RulesEvaluationWorker,SemanticEvaluationWorker,AuditPersistenceQueue,AuditPersistenceWorker,AuditFailureFinalizer}.php`, `bin/{audit-worker,audit-execution-maintenance}.php`

---

## 1. Guía y Control de la Etapa 07

### Objetivo
Trazar de punta a punta los **flujos operativos críticos** de AudFact —desde el ingreso HTTP/CLI hasta la persistencia en SQL Server, observabilidad SSE y recuperación ante fallos— documentando con exactitud la secuencia de eventos, carriles (`priority` vs `batch`), colas y streams Redis, transiciones de estado del motor durable v2 y diagramas de secuencia/flujo verificados en código.

### Actividades Realizadas
- [x] **Trazar auditoría individual VIP y reauditoría selectiva:** Verificados `AuditController::single()`, `AuditAdmissionGuard`, `AuditStateStore`, `DocumentAuditOrchestrator::filterSelectiveReaudit()` y `AuditController::status()`.
- [x] **Trazar auditoría masiva asíncrona (Batch):** Verificados `AuditController::async()` (`X-Idempotency-Key`, `INV-03`), `BatchRequestedWorker`, `AuditBatchOrchestrator` (lock con fencing `generation_epoch`, congelación única de candidatas, chunks de `50` y continuaciones `R-CONT`) y cierre en `BatchJobStore`.
- [x] **Inspeccionar el motor durable de tareas v2:** Verificados `AuditTaskStage`, `FairAuditTaskQueue`, `AuditTaskRunner`, `AuditTaskCommitter`, `AuditTaskOutbox`, `AuditDocumentPrefetchGate`, `DocumentExtractionWorker`, `GeminiQuotaBudget`, `SemanticEvaluationStore`, `SemanticEvaluationWorker` y `SemanticFlightStore`.
- [x] **Trazar la persistencia atómica y post-commit:** Verificados `AuditPersistenceQueue`, `AuditPersistenceWorker` y `AuditResultPersistenceModel` (SQL + cierre Redis + `refreshPersistedTimings` + liberación de reserva y turno).
- [x] **Inspeccionar resiliencia, cuotas, DLQ y reproceso:** Verificados `QuotaDeferredException`, reintentos/backoff en `AuditTaskRunner` y `AuditEventConsumer`, `AuditFailureFinalizer` y `AuditDlqController::reprocess()`.
- [x] **Inspeccionar mantenimiento continuo y telemetría SSE:** Verificados `bin/audit-execution-maintenance.php`, `AuditExecutionMaintenance::tick()`, `TelemetryPublisher` y `AuditFlowController::stream()`.

### Herramientas Utilizadas
- Lectura directa de controladores, workers, scripts Lua en Redis (`FairAuditTaskQueue`, `AuditTaskCommitter`, `AuditTaskOutbox`, `AuditExecutionMaintenance`, `AuditEventPublisher`) y binarios CLI en `bin/`.

### Criterio de Finalización Cumplido
- Los 6 flujos críticos trazados con eventos exactos, streams/claves Redis, workers, condiciones de transición y diagramas Mermaid verificados.
- Las 6 preguntas clave respondidas con evidencia directa del código vigente.

---

## 2. Mapa Maestro de Topología Event-Driven v2

### 2.1 Streams Redis, Grupos Consumidores y Poda Segura (`AuditEventPublisher`)

| Stream Redis | Carril | Eventos transportados | Grupo(s) Consumidor(es) |
| --- | --- | --- | --- |
| `audit.inbox.priority` | VIP | `audit_created`, `batch_created` | `orchestrator` |
| `audit.inbox.batch` | Masivo | `audit_created`, `batch_created` | `orchestrator` |
| `audit.documents.priority` | VIP | `document_registered`, `document_downloaded`, `document_extracted`, `document_rejected`, `document_normalized`, `semantic_evaluation_resolved` | `downloaders`, `extractors`, `normalizers`, `policy` |
| `audit.documents.batch` | Masivo | *(mismos 6 eventos documentales)* | `downloaders`, `extractors`, `normalizers`, `policy` |
| `audit.semantic.priority` | VIP | `semantic_evaluation_requested` | `semantic` |
| `audit.semantic.batch` | Masivo | `semantic_evaluation_requested` | `semantic` |
| `audit.persistence.priority` | VIP | `rules_evaluated` | `persistence` |
| `audit.persistence.batch` | Masivo | `rules_evaluated` | `persistence` |
| `audit.batch.inbox` | Batch | `batch_requested` | `batch-workers` |
| `audit.dlq` *(configurable `AUDIT_DLQ_STREAM`)* | Transversal | `dead_letter` (con recibo Lua `event:{eventId}:dead_letter`) | Lectura administrativa (`GET /audit/dlq`) |
| `audit.telemetry` (`MAXLEN 1000`) | Transversal | Telemetría *best-effort* (`started`, `completed`, `rejected`, `failed`) | Lectura SSE (`AuditFlowController`) |

- **Poda segura (`WORK_STREAM_LUA`):** Con meta `AUDIT_STREAM_MAXLEN` (default `3000`), antes de podar calcula la frontera mínima entre `last-delivered-id` y el ID más antiguo en PEL (`XPENDING`) de **todos los grupos requeridos** del stream, ejecutando `XTRIM <stream> MINID ~ <frontier> LIMIT 5000` para no perder jamás mensajes pendientes ni sin entregar.

### 2.2 Dos Modos de Ejecución en `bin/audit-worker.php`

`AuditEventConsumer::run()` bifurca la ejecución de los **8 roles de worker** según `taskStage()`:

| Modo | Roles (`bin/audit-worker.php`) | Mecanismo de consumo y commit |
| --- | --- | --- |
| **4 Etapas Planificadas v2 (`AuditTaskStage`)** | `orchestrator` (`orchestration`), `extraction`, `policy`, `semantic` | `audit-execution-maintenance.php run` drena sus streams vía `intakeAll()` hacia **`FairAuditTaskQueue`** (`audit:tasks:v2:{stage}:{lane}:*`) y hace `XACK`. Los workers ejecutan **`AuditTaskRunner::tick()`**, preparan efectos puros (`prepareTask`) y confirman atómicamente en Lua (**`AuditTaskCommitter`**) escribiendo salidas en **`audit:outbox:v2:pending`**. |
| **4 Consumidores Directos de Stream (`taskStage() === null`)** | `batch`, `downloader`, `normalizer`, `persistence` | Consumen directamente vía `XREADGROUP` (`xReadGroupMulti`) con reclamo periódico de PEL (`reclaimPendingIfDue`). `downloader` se regula por **`AuditDocumentPrefetchGate`** y `persistence` por **`AuditPersistenceQueue`**. |

---

## 3. Flujo E2E — Auditoría Individual VIP y Reauditoría Selectiva (`POST /audit/single` — Pregunta 1)

```mermaid
sequenceDiagram
    participant C as "Cliente / UI"
    participant API as "AuditController::single"
    participant R as "Redis (State + Streams + FairQueue)"
    participant M as "Maintenance Daemon"
    participant W as "Workers VIP (Orch → Down → Extr → Norm → Pol/Sem)"
    participant P as "AuditPersistenceWorker"
    participant SQL as "SQL Server (Discolnet)"

    C->>API: POST /audit/single (disDetNro, disId?, attachmentId?)
    API->>SQL: Resolver DisId (si falta) y validar cabecera FDV
    API->>R: AuditAdmissionGuard (assertAccepting + priorityLaneAtCapacity)
    alt Capacidad / Heartbeat inválido
        API-->>C: 503 Retry-After: 5
    else Cola VIP saturada
        API-->>C: 429 Retry-After: 60
    else Admitida
        API->>R: initAudit (audit:{id}:state = pending) + XADD audit.inbox.priority (audit_created)
        API-->>C: 202 Accepted (audit_id, status=pending)
    end
    M->>R: intakeAll (audit.inbox.priority → FairAuditTaskQueue orchestration:priority)
    W->>R: Ciclo documental + olas semánticas (si aplica) → outbox rules_evaluated
    M->>R: AuditTaskOutbox::flush → AuditPersistenceQueue → audit.persistence.priority
    P->>SQL: Transacción atómica (AudDispEst + AdjuntosDispensacion + Detalle + AudDispCosto)
    P->>R: completeAudit + liberación de reserva + advance()
    C->>API: GET /audit/status/{auditId} (o SSE /flow-stream)
    API-->>C: 200 OK (status final, is_terminal=true)
```

### Detalle paso a paso
1. **Resolución de identidad:** Valida `disDetNro` (obligatorio), `disId` (si se omite lo consulta en `DispensacionDetalleServicio`; `404` si no existe) y `attachmentId` opcional. Luego verifica existencia de la FDV (`getDispensation`) y extrae `NitSec`.
2. **Doble compuerta de admisión (`AuditAdmissionGuard`):**
   - `assertAccepting()`: valida protocolo `audit:execution:version = 2`, que ni `audit:admission:paused` ni `audit:execution:paused` estén en `'1'`, configuración válida de `GeminiQuotaBudget`, frescura del latido `audit:execution:heartbeat` (`<= 30,000 ms`), ocupación de cola por etapa `< 80%` de `maxQueued` (`16,000` de `20,000`) y memoria Redis `< 80%` de `maxmemory`. Si falla → **`503 Retry-After: 5`**.
   - `priorityLaneAtCapacity()`: inspecciona `oldest_wait_ms` en todas las etapas del carril `priority`. Si alguna alcanza `AUDIT_PRIORITY_ADMISSION_MAX_WAIT_MS` → **`429 Retry-After: 60`** (`503 Retry-After: 5` si fallan las métricas).
3. **Publicación compensable:** Inicializa `audit:{auditId}:state` (`status = pending`, TTL `86,400 s`) y publica `audit_created` con `source = 'single'`, `is_priority = true` y `attachment_id` en `audit.inbox.priority`. Si falla el `XADD`, compensa borrando `audit:{auditId}:state`. Responde **`202 Accepted`**.
4. **Variante de reauditoría selectiva (`attachmentId !== null`):** En `DocumentAuditOrchestrator`, `getAttachments()` filtra al adjunto indicado, `filterSelectiveReaudit()` elimina rechazos `DOCUMENT_ATTACHMENT_MISSING` de los demás documentos lógicos y `resolveTotalDocuments()` fija `docs_total` solo a los soportes efectivamente involucrados.
5. **Seguimiento:** `GET /audit/status/{auditId}` devuelve `status`, `docs_total`, `docs_extracted`, `docs_done`, `docs_evaluated`, `is_terminal` y `error_message` (cuando termina en `error` o `failed`).

---

## 4. Flujo E2E — Auditoría Masiva Asíncrona (`POST /audit/async` — Pregunta 2)

```mermaid
flowchart TD
    REQ["POST /audit/async (facNitSec, date, dateTo?, limit, X-Idempotency-Key)"]
    IDEM{"claimIdempotencyKey (TTL 300s)"}
    EXCL{"initJobExclusive (INV-03: NIT + rango solapado)"}
    PUB["XADD audit.batch.inbox (batch_requested) → 202 Accepted"]
    BRW["BatchRequestedWorker (grupo batch-workers)"]
    LOCK{"claimJobGenerationFencedLock (R-EPOCH, TTL 1800s)"}
    FREEZE["Chunk 0: Freeze SQL único (≤ 50,000 candidatas) → job:{id}:candidates"]
    CHUNK["Slice de 50 candidatas: UUID determinista (R-PREPUB) + SETNX reserva DisDetNro (INV-04) + XADD audit.inbox.batch"]
    MORE{"¿has_more = true?"}
    CONT["XADD audit.batch.inbox (chunk_index + 1, candidate_offset) + markContinuationDispatched (R-CONT)"]
    SEAL["Sellar job (sealed = true)"]
    CLOSE["markAuditCompletedInJob: done + failed == total → completed / completed_with_errors / failed"]

    REQ --> IDEM
    IDEM -- "Repetida" --> R409A["409 Conflict (job_id existente)"]
    IDEM -- "Nueva" --> EXCL
    EXCL -- "Solapado" --> R409B["409 Conflict (active_job_id)"]
    EXCL -- "Creado" --> PUB --> BRW --> LOCK
    LOCK -- "BUSY" --> PEL["JobGenerationBusyException (queda en PEL sin quemar intentos)"]
    LOCK -- "Adquirido" --> FREEZE --> CHUNK --> MORE
    MORE -- "Sí" --> CONT --> BRW
    MORE -- "No" --> SEAL --> CLOSE
```

### Reglas e invariantes verificadas del flujo Batch
1. **Admisión HTTP (`AuditController::async`):** Exige cabecera `X-Idempotency-Key` (`400` si falta), verifica `assertAuditAdmission()` (`503`), reclama clave de idempotencia (`AUDIT_IDEMPOTENCY_KEY_TTL = 300 s`, `409` si ya existe) y crea el job exclusivo (`initJobExclusive`, `INV-03`, `409` con `active_job_id` si se solapa con otro job activo del mismo cliente). Ante cualquier fallo posterior aplica compensación *best-effort* (`deleteJob` / `releaseIdempotencyKeyIfMatches`).
2. **Validación de arranque en `BatchRequestedWorker` (`DEC-12 / R-SQLTO`):** Antes de consumir valida `4 * freezeTimeout + 36 < min(lockTtl, reclaimIdleSeconds)` (`reclaimIdle = 1,800,000 ms`, `lockTtl = 1,800 s`); si no cabe, aborta el arranque (`batch_freeze_timeout_exceeds_lock_window`). Además detiene la lectura (`intakeBlocked`) cuando `audit:admission:paused = 1` o el sistema está al 80% de capacidad.
3. **Orquestación por chunks (`AuditBatchOrchestrator::enqueueBatch`):**
   - **Idempotencia temprana:** si el job ya está sellado/terminal o el `chunk_index` ya fue confirmado y su continuación despachada, retorna inmediatamente sin adquirir lock ni tocar SQL.
   - **Congelación única (`job:{id}:candidates`):** consulta SQL Server una sola vez por job (`getInvoicesForAuditBatch`, techo `MAX_FREEZE_LIMIT = 50,000`) evitando re-escaneos costosos en chunks siguientes.
   - **Chunks de `50` (`DEFAULT_CHUNK_SIZE = 50`):** genera `audit_id` determinista por `(jobId, disDetNro)` (`R-PREPUB`), toma reserva `1:1` atómica en `audit:reservation:disdetnro:{disDetNro}` (`INV-04`), registra el estado en Redis y publica `audit_created` en `audit.inbox.batch`.
   - **Continuación atómica (`R-CONT`):** publica el evento `batch_requested` del chunk `k + 1` portando `candidate_offset` y confirma `markContinuationDispatched(k)` **antes** de hacer `XACK` del chunk `k`.
4. **Cierre del job (`BatchJobStore`):** Cuando `sealed = true` y `done + failed == total`:
   - `failed === 0` → **`completed`**
   - `done > 0 && failed > 0` → **`completed_with_errors`**
   - `done === 0 && failed > 0` → **`failed`**

---

## 5. Motor Durable de Tareas v2, Caché/Prefetch y Olas Semánticas (Pregunta 3)

```mermaid
flowchart LR
    ORCH["1. orchestration (v2)<br/>DocumentAuditOrchestrator"]
    DOWN["2. downloader (stream)<br/>AttachmentDownloadWorker + PrefetchGate"]
    EXTR["3. extraction (v2)<br/>DocumentExtractionWorker + GeminiQuotaBudget"]
    NORM["4. normalizer (stream)<br/>DocumentNormalizer"]
    POL["5. policy (v2)<br/>RulesEvaluationWorker"]
    SEM["6. semantic (v2)<br/>SemanticEvaluationWorker + FlightStore"]
    PERS["7. persistence (queue)<br/>AuditPersistenceQueue → Worker"]

    ORCH -- "document_registered" --> DOWN
    ORCH -- "document_rejected (MAP)" --> POL
    DOWN -- "document_downloaded + audit:blob:*" --> EXTR
    EXTR -- "document_extracted" --> NORM
    EXTR -- "document_rejected (INTEGRIDAD)" --> POL
    NORM -- "document_normalized" --> POL
    POL -- "semantic_evaluation_requested (Olas)" --> SEM
    SEM -- "semantic_evaluation_resolved (READY)" --> POL
    POL -- "rules_evaluated (todos los docs evaluados)" --> PERS
```

### 5.1 Mecánica interna de las 4 etapas planificadas (`FairAuditTaskQueue` + `AuditTaskRunner` + `AuditTaskCommitter`)
1. **Planificación justa por job y carril (`FairAuditTaskQueue`):**
   - Mantiene listas round-robin de scopes (`audit:tasks:v2:{stage}:{lane}:jobs`), pendientes ordenados (`:job:{scope}:pending`), activos (`:active`), leases (`:leases`) y diferidos (`:delayed`).
   - Limita la concurrencia por job mediante `jobSlots(stage)` (`AUDIT_<STAGE>_JOB_SLOTS`, default `1`, máx `96`), asigna un `lease` de **`600,000 ms` (10 min)** con `fence` incremental y, en workers de carril `all`, alterna `priority` vs `batch` en proporción **`3:1`** (`lane_turn % 4 === 3`).
2. **Confirmación atómica con validación en seco (`AuditTaskCommitter::COMMIT` Lua):**
   - Verifica vigencia de `fence`, `lease_owner`, `lease_until_ms` y `evaluation_revision` optimista (si cambió concurrentemente devuelve **`RETRY_PREPARE`** y `AuditTaskRunner` reintenta hasta 3 veces antes de diferir `100 ms`).
   - Simula las transiciones en copia temporal antes de mutar Redis; al confirmar aplica `state_transitions`, `gemini_attempts`, `semantic_changes`, compacta el documento cuando llega a `evaluated` (borra `extraction_contract`, `fields_config`, `system_prompt` e `items` FDV), libera payload/artefactos de la tarea y encola los eventos salientes en **`audit:outbox:v2:pending`**.

### 5.2 Descarga regulada por `AuditDocumentPrefetchGate` (`AttachmentDownloadWorker`)
- Lee hasta `AUDIT_DOCUMENT_STREAM_READ_COUNT` mensajes (default `5`, rango `1..50`) solo si `AuditDocumentPrefetchGate::canRead()` está abierto (evaluado cada `1,000 ms`).
- **Histéresis anti-saturación de memoria Redis:**
  - **Cierra compuerta (`PAUSED`)** si `AuditDocumentCache` alcanza **`≥ 90%`** de bytes o entradas, o si con ocupación `≥ 10%` el blob más antiguo supera **`≥ 50%` del TTL**.
  - **Reabre compuerta (`WAITED`)** cuando bytes y entradas bajan a **`≤ 70%`** y la edad del blob más antiguo cae a **`≤ 25%` del TTL**.
- Tras descargar de Google Drive o SQL BLOB, calcula SHA-256 (`document_hash`), guarda en `audit:blob:{auditId}:{documentId}:{hash}` y publica `document_downloaded`. Si el metadato optimista del evento (`physical_attachment`) falla por `SOURCE_EMPTY` o `SOURCE_NOT_FOUND` (por ejemplo, migración `BLOB → URL` en el ERP entre orquestación y descarga), `AttachmentDownloadService` refresca una sola vez la fila desde SQL y reintenta únicamente si cambió el origen o `AdjDisDocUrl`.

### 5.3 Extracción multimodal y presupuesto global (`DocumentExtractionWorker` + `GeminiQuotaBudget`)
- `AuditDocumentInput` recupera el binario desde `AuditDocumentCache` o lo re-descarga desde origen verificando el SHA-256 esperado.
- Ejecuta `DocumentIntegrityValidator` y `DocumentPdfRasterizer` (si rechaza, emite `mark_rejected` + `document_rejected` sin gastar cuota).
- Consulta `ExtractionCacheManager` (`TTL 86,400 s`). En *cache miss*, reserva presupuesto en **`GeminiQuotaBudget`** (`gemini:quota:v2:{scopeHash}:{modelHash}:*`) validando `RPM` (default `20,000`), `TPM` (`20,000,000`), `RPD` (`100,000,000` en ventana diaria `America/Los_Angeles`) y `MAX_INFLIGHT` (`64`, tope `128`). Si la cuota se difiere, lanza `QuotaDeferredException`.
- Tras invocar `GeminiGateway`, registra `gemini:attempt:v2:{attemptId}`, confirma `mark_extracted` y publica `document_extracted` eliminando claves transitorias pesadas (`fuente_verdad`, `extraction_contract`, `system_prompt`).

### 5.4 Normalización y bucle de olas semánticas (`DocumentNormalizer` → `RulesEvaluationWorker` ↔ `SemanticEvaluationWorker`)
- `DocumentNormalizer` canoniza campos, ítems, fechas, documentos de identidad y checks visuales, marca `docs_done++` y publica `document_normalized`.
- `RulesEvaluationWorker::prepareTask()` ejecuta `DocumentPolicyEngine::plan()`:
  - **Sin semántica pendiente:** confirma `mark_evaluated` inmediatamente.
  - **Con candidatos semánticos:** congela un snapshot liviano en `SemanticEvaluationStore` (`create_plan`, estado `waiting`, excluyendo `extraction_contract`, `extraction_result`, `normalized_result` y `system_prompt`) y encola Ola 1 (`semantic_evaluation_requested` → `audit.semantic.{priority,batch}`).
- `SemanticEvaluationWorker::prepareTask()`:
  - Revisa caché `semantic:match:v6:...` y deduplica concurrencia con `SemanticFlightStore::claim()`. Si otro worker ya tiene en vuelo el mismo par, lanza `QuotaDeferredException` (`+250 ms`, `semantic_singleflight`).
  - Evalúa lotes de hasta **`MAX_PAIRS = 16`** pares; si el payload excede `MAX_REQUEST_BYTES` (`32,768` bytes → `semantic_input_too_large`), parte el lote a la mitad automáticamente.
  - Persiste en caché, invoca `SemanticEvaluationStore::advance($plan)` y encola siguientes olas (`semantic_evaluation_requested`) o, al quedar el plan en estado **`ready`**, publica **`semantic_evaluation_resolved`** de regreso a `policy`.
- `RulesEvaluationWorker` recibe `semantic_evaluation_resolved`, ejecuta `evaluateResolved()`, elimina el plan (`state = consumed`) y, cuando `docs_evaluated >= docs_total` y `(docs_done + docs_rejected) >= docs_total`, calcula `aggregateRulesEvaluation` y deposita **`rules_evaluated`** en el outbox con destino `persistence_queue`.

---

## 6. Flujo de Persistencia Desacoplada y Post-Commit (`AuditPersistenceWorker` — Pregunta 4)

1. **Regulación por job (`AuditPersistenceQueue`):**
   - Usa claves `audit.persistence:{queue}:*` (`TTL 86,400 s`) con un límite de **`AUDIT_PERSISTENCE_JOB_SLOTS`** escrituras simultáneas por job (default **`2`**, rango `1..16`) para evitar contención/deadlocks en SQL Server.
   - Al drenar `rules_evaluated` desde el outbox, si el job tiene slot libre publica en `audit.persistence.{priority,batch}` (`ENQUEUE_DISPATCHED`); si está ocupado lo encola en el ZSET `:pending` del job (`ENQUEUE_PENDING`).
2. **Secuencia de cierre en `AuditPersistenceWorker::handle()`:**
   - **Paso 1 — Transacción SQL Server (`AuditResultPersistenceModel::persist`):** Upsert serializable en `AudDispEst`, `UPDATE` set-based en `AdjuntosDispensacion`, sello en `DispensacionDetalleServicio` e inserción inmutable en `AudDispCosto` + invalidación de caché versionada de resultados (`Cache::invalidateQueryResults`).
   - **Paso 2 — Cierre Redis (`AuditStateStore::completeAudit`):** Marca la auditoría en estado terminal (`completed`, `manual_review` o `error`).
   - **Paso 3 — Actualización de timings finales (`refreshPersistedTimings`):** Ejecuta `updateFinalTimings()` en `AudDispEst` incorporando `sql_persist_ms` y `redis_complete_ms` en `Hallazgos.timings` y `DuracionProcesamientoMs`.
   - **Paso 4 — Avance del job, reserva y slot:** Si `jobId !== null` llama `markAuditCompletedInJob()`, libera la reserva `1:1` de `DisDetNro` (`releaseAuditReservationFromAudit`) y ejecuta `persistenceQueue->advance($event)` para despachar la siguiente auditoría encolada del mismo job.

---

## 7. Resiliencia, Cuotas, Reintentos, DLQ y Reproceso (Pregunta 5)

### 7.1 Comparativa de manejo de fallos

| Escenario | Etapas Planificadas v2 (`AuditTaskRunner`) | Consumidores Directos (`AuditEventConsumer`) |
| --- | --- | --- |
| **Diferimiento sin quemar intentos** | `QuotaDeferredException` (cuota Gemini o `semantic_singleflight`) → `:delayed` hasta `dueAtMs`; `RETRY_PREPARE` tras 3 intentos → `+100 ms` (`commit_contention`). | `JobGenerationBusyException` en `BatchRequestedWorker` queda en PEL sin incrementar intentos (`INV-02`). |
| **Errores transitorios (reintentables)** | Hasta **`operation_attempt < 2`** (3 ejecuciones totales): backoff `1,000 ms + jitter(0..250)` en intento 1 y `5,000 ms + jitter(0..250)` en intento 2, respetando `retryAfterMs` de Gemini. | Incrementa contador por `event_id` hasta **`AUDIT_EVENT_MAX_RETRIES`** (default **`3`**); re-entregado por `reclaimPending` tras `pendingReclaimIdleMs` (`600 s` general / `1,800 s` batch). |
| **Errores permanentes (sin reintento)** | `DomainException`, `InvalidArgumentException`, `GeminiResponseException` no retryable, `GeminiOperationException` HTTP `400/401/403/404`, `recovery_count > 3`. | `DomainException`, `InvalidArgumentException`, `SqlServerOperationException` (incluso envuelta en `JobGenerationFailedException`), `GeminiResponseException` / `AttachmentDownloadException` no retryables. |
| **Cierre terminal y DLQ** | Commit Lua atómico: `fail_audit` + outbox **`audit_failed`** (`destination = failure_finalize`) + outbox **`dead_letter`** (`destination = dead_letter`). | `finalizeDeadLetterAudit()` + `publishDeadLetter()` en `audit.dlq` (recibo Lua `event:{eventId}:dead_letter`) + `afterTerminalFailure()` (en `persistence` llama `advanceAfterFailure()`) + **`TERMINAL_ACK_LUA`** (exige recibo DLQ antes de `XACK` y le aplica `EXPIRE 86400`). |

### 7.2 Cierre limpio de auditoría fallida (`AuditFailureFinalizer`)
Al drenar el efecto `failure_finalize` desde el outbox:
1. Actualiza el job batch vía `BatchJobStore::markAuditCompletedInJob(..., 'failed', 0, $failedStage)`.
2. Libera la reserva `1:1` de `DisDetNro` (`releaseAuditReservationFromAudit`).
3. Ejecuta `FINALIZE_FAILED_AUDIT_LUA`: incrementa `terminal_failures` de forma idempotente (`failure_counted = true`) y compacta `audit:{id}:state` eliminando `documents`, `rules_evaluated_result`, `audit_result`, `operation_receipts`, `event_timings`, `synthetic_rejections` y `reservation_token`.

### 7.3 Reproceso administrativo (`POST /audit/dlq/reprocess`)
1. Protegido por `AuthMiddleware` (`X-API-KEY` / `Bearer`). Valida `streamId` (`^\d+-\d+$`) y lee la entrada exacta en `audit.dlq` vía `XRANGE`.
2. Reconstruye `original_event` (`AuditEvent::fromArray`), verifica que tenga `audit_id` (`409` si no aplica) y crea un nuevo `audit_created` independiente con `source = 'dlq_recovery'`, `parentEventId = $original->eventId` y preservando `is_priority`.
3. Ejecuta `AuditStateStore::recoverFailedAudit($recovery, $failedAuditId)` de forma idempotente (`409` si ya existe recuperación previa o estado incompatible; `503 Retry-After: 5` si Redis falla).

---

## 8. Mantenimiento Continuo y Telemetría SSE en Tiempo Real (Pregunta 6)

### 8.1 Demonio de mantenimiento (`php bin/audit-execution-maintenance.php run`)
Ejecuta `AuditExecutionMaintenance::tick()` cada **`100 ms`** con presupuesto acotado a **`TICK_BUDGET_MS = 2,500 ms`**:

1. **Recuperación de cuotas:** `GeminiQuotaBudget::recoverExpired()` libera reservas de cuota de tareas vencidas.
2. **Drenaje de outbox (`AuditTaskOutbox::flush`):** Hasta `20` lotes de `100` efectos por tick. Para streams publica atómicamente con `XADD` + `DEL` + `ZREM` en Lua (`PUBLISH`); para `persistence_queue`, `failure_finalize` y `dead_letter` reclama un lease de `600 s` (`CLAIM`), ejecuta el destino y confirma con `CONFIRM`.
3. **Intake de streams (`intakeAll`):** Si `audit:execution:paused !== '1'`, lee en bloques de `200` (priorizando `.priority` sobre `.batch`), admite tareas en `FairAuditTaskQueue` y confirma `XACK` en chunks de `1,000`.
4. **GC incremental y *reaper* (cada `5,000 ms` o bajo presión de capacidad):** Recorre de forma reanudable (`audit:execution:gc:cursors`, presupuesto `500 ms`, máx `500` ítems, tope blando `256 MiB`) las **7 familias de claves** (`audit:task:v2:*`, `audit:semantic:v2:*`, `audit:*:state`, `gemini:attempt:v2:*`, `job:*:state`, `audit:reservation:disdetnro:*`, `batch:idem:*`), cierra jobs batch estancados (*stale job reaper*), libera reservas huérfanas marcando `orphaned_job_terminal` (`GC_RELEASE_ORPHAN_RESERVATION_LUA`) y poda los work streams (`trimWorkStreams`).
5. **Latido (`audit:execution:heartbeat`):** Renueva TTL `30 s` y metadatos (`audit:execution:heartbeat:meta`, TTL `60 s`). Sin este latido fresco, `AuditAdmissionGuard` rechaza tráfico nuevo con `503`.
- **Subcomandos CLI operativos disponibles:** `pause`, `observe`, `resume`, `protocol`, `durability-check` (verifica `appendonly=yes`, `appendfsync=always`, `maxmemory-policy=noeviction`), `outbox`, `reconcile`, `gc`, `idem-expire-legacy`, `migrate-batch-v2`, `rollback-batch-v2` y `repair-jobs`.

### 8.2 Telemetría SSE en vivo (`TelemetryPublisher` + `GET /audit/{id}/flow-stream`)
- **Emisión:** Cada worker reporta hitos *best-effort* (`started`, `completed`, `rejected`, `failed`) en `audit.telemetry` (`MAXLEN 1000`) indicando `node_id` (`orchestration`, `download`, `extraction`, `normalization`, `policy`, `aggregation`), `audit_id`, `job_id`, `document_id`, `dis_det_nro` y `duration_ms`.
- **Consumo (`AuditFlowController::stream`):**
  1. Valida UUID v4 y resuelve enrutamiento dual revisando `audit:{id}:state` o `job:{id}:state` (`404` si expiró o no existe).
  2. Configura cabeceras SSE (`Content-Type: text/event-stream`, `Cache-Control: no-cache`, `X-Accel-Buffering: no`) y emite `event: connected` (`type = audit|job`).
  3. Lee `XREAD` bloqueante (`1,000 ms`, `10` mensajes) desde `HTTP_LAST_EVENT_ID` (default `0-0`), filtrando por `audit_id` o `job_id` y emitiendo `event: telemetry` con `id: <streamId>`.
  4. Envía `: keepalive` cada **`5 s`** y cierra controladamente a los **`30 s`** emitiendo `event: timeout` (`{"reason":"max_duration","reconnect_ms":1000}`) para no retener workers PHP-FPM indefinidamente, permitiendo reconexión transparente desde el último `Last-Event-ID`.
