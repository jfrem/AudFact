# Arquitectura — AudFact

## Visión General

Desde 2026-10-16, `AuditDocumentPrefetchGate` regula nuevas descargas con
histéresis global por bytes/entradas: pausa al 90% y reanuda al 70% de ambos
límites, revisando cada 1000 ms. `AuditDocumentCache::usage()` poda reservas
vencidas aun con prefetch pausado. El control ocurre después de recuperar
pendientes y antes de leer mensajes nuevos; los extractores siguen drenando.
`GeminiResponseGuard` clasifica bloqueo, candidato ausente, truncamiento y
terminación insegura mediante tipos cerrados. Solo candidato ausente admite
reintento; los demás cierran técnicamente sin producir evidencia clínica.
El protocolo v2 y la rotación RR entre jobs conservan su contrato vigente; el cupo de tareas simultáneas por job y etapa es configurable (`AUDIT_<ETAPA>_JOB_SLOTS`, default `1` = cap1).

Desde 2026-10-08, `AuditDocumentCache` acota globalmente bytes JSON/entradas
de adjuntos y `AuditDocumentInput` recupera cache misses desde origen verificando
hash. El downloader publica referencias incluso si no cabe el BLOB; el extractor
lo libera después de publicar el efecto. Los consumers filtran tipos antes de
lecturas/telemetría y omiten trabajo terminal después de recuperar cierres DLQ.
Trabajo pendiente se conserva por todos los grupos/PEL; reproceso DLQ crea una
raíz independiente idempotente, preservando el job original. Ver
[contratos, límites y rollout](ajustes-alto-volumen-2026-10-08.md).

AudFact sigue una arquitectura **desacoplada**. Cuenta con un **Frontend SPA moderno** construido en **Next.js (React)** que consume un **Backend REST API en PHP (custom MVC)**. El backend cuenta con un balanceador **Nginx (`least_conn`)** que reparte el tráfico sobre **múltiples réplicas Docker de PHP-FPM (static pool)** y se comunica con SQL Server para datos, Gemini API para IA, y Google Drive para almacenamiento documental. La arquitectura soporta **Alta Disponibilidad (HA)** aislando recursos compartidos (como logs multi-nodo) para evitar race-conditions en concurrencia.

### Frontend Next.js (`frontend/`)

El frontend se organiza como una mesa operativa de evidencia sobre **Next.js App Router**. Las páginas de `frontend/app/(dashboard)/` conservan el límite de renderizado por ruta y delegan la interacción en componentes de dominio; `frontend/lib/api/`, `frontend/lib/query/` y los schemas Zod mantienen los contratos con el proxy relativo `/api/backend/*`. React Query gestiona consultas y polling, mientras la telemetría SSE alimenta las vistas de trazabilidad sin duplicar reglas del backend.

La capa de presentación reconstruida se divide en cuatro niveles:

| Nivel | Responsabilidad |
|---|---|
| `app/globals.css` | Tokens OKLCH, tipografía, superficies, estados semánticos y reglas de foco/movimiento reducido. |
| `components/ui/` | Primitivas accesibles y planas para botones, inputs, tablas, tabs, diálogos y overlays. |
| `components/layout/` y `components/shared/` | Shell responsivo, navegación, encabezados, paneles, estados vacíos y feedback transversal. |
| Componentes por dominio | Clientes, facturas, dispensación, auditoría individual/batch, jobs, resultados, adjuntos y observabilidad. |

Los estados operativos nunca dependen solo del color: badges y nodos combinan icono, texto y tono semántico. Las sombras quedan restringidas a overlays con elevación real; las vistas persistentes usan bordes, jerarquía tipográfica y densidad de datos. El clean rebuild no modifica rutas, payloads, schemas, React Query keys, eventos SSE ni contratos REST. En producción, el rollback consiste en redeplegar el SHA anterior de la imagen inmutable `AUDFACT_FRONTEND_IMAGE` desde GHCR.

---

## Desglose de Componentes

### Core Framework (`core/`)

| Archivo | Responsabilidad |
|---|---|
| `Router.php` | Despacho de rutas, manejo de métodos HTTP |
| `Route.php` | Registro de rutas con middleware |
| `Database.php` | Fábrica de conexiones PDO nombradas; expone conexión cacheada para health/HTTP y apertura fresca para operaciones SQL |
| `SqlServerConnectionExecutor.php` | Ejecuta cada operación con PDO fresco, clasifica fase/modo y aplica retry acotado solo cuando el replay es seguro |
| `SqlServerOperationMode.php` | Modos `READ`, `IDEMPOTENT_WRITE` y `NON_REPLAYABLE_WRITE` |
| `SqlServerOperationException.php` | Excepción técnica sanitizada con conexión, fase, modo, intentos y SQLSTATE |
| `RedisClient.php` | Cliente Redis distribuido; implementa Sliding Window, streams, pub/sub y mutex Lua; usado por pipeline, rate limit y cache |
| `RedisUnavailableException.php` | Excepción tipada para fallo de Redis; permite que workers y controladores degraden gracefully |
| `Cache.php` | Abstracción de caché read-through sobre RedisClient con mutex distribuido anti-stampede e invalidación por hash |
| `Middleware.php` | Pipeline de middleware |
| `Validator.php` | Validación de datos de entrada |
| `Response.php` | Respuestas JSON estandarizadas |
| `Logger.php` | Logging estructurado con rotación diaria |
| `Env.php` | Carga de `.env` por entorno |
| `RateLimit.php` | Rate limiting por IP: **Redis como backend primario** (distribuido entre réplicas), APCu como primer fallback (per-proceso) y archivo como último fallback |

**Dependencias**: Ninguna externa (framework standalone).
**Interfaz**: Cada módulo es invocado desde `public/index.php` o los controladores.

---

### Controllers (`app/Controllers/`)

| Controlador | Responsabilidad | Modelo |
|---|---|---|
| `Controller.php` | Base — `validate()`, manejo de errores | — |
| `HealthController.php` | Health check (`GET /health`) | — |
| `ObservabilityController.php` | Métricas async del pipeline Redis (`GET /metrics/async`) | Redis |
| `ConfigController.php` | Configuración pública del frontend (`GET /config/public`) | — |
| `ClientsController.php` | CRUD clientes/EPS | `ClientsModel` |
| `AuditConfigController.php` | Configuración dinámica de auditoría por cliente | `AuditConfigModel` |
| `InvoicesController.php` | Búsqueda de facturas | `InvoicesModel` |
| `AttachmentsController.php` | Descarga/previsualización de documentos (BLOB/URL) con detección MIME por magic bytes | `AttachmentsModel` |
| `DispensationController.php` | Datos de dispensación | `DispensationModel` |
| `AuditController.php` | Orquestador de auditoría IA + resultados persistidos | Todos los modelos |
| `AuditDlqController.php` | Consulta y reproceso de eventos DLQ | Redis |
| `AuditFlowController.php` | Stream SSE de telemetría live por auditoría o job (`GET /audit/{auditId}/flow-stream`); dual-routing Redis: detecta `audit:{id}:state` o `job:{id}:state` | Redis |

**Dependencias**: `core/Validator`, `core/Response`, `core/Logger`, Modelos.
**Interfaz**: REST JSON vía `app/Routes/web.php`.

---

### Models (`app/Models/`)

| Modelo | Tabla/Vista Principal | Operaciones |
|---|---|---|
| `Model.php` | Base de ejecución SQL | Callbacks `read()`, `idempotentWrite()`, `nonReplayableWrite()` sin retener PDO. `AuditStatusModel` añade `readWithFallback()` local: intenta `default` primero (consistencia post-escritura), degrada a `db2` si falla |
| `ClientsModel.php` | `NIT` + `Clientes` | `getClientById()`, `getAllClients()` |
| `InvoicesModel.php` | `Factura` + dispensación/kardex | `searchInvoices()`/`countInvoices()` exponen búsqueda interactiva paginada; `getInvoicesForAuditBatch()` usa keyset interno con fecha efectiva por cursor en `#DISP` para batches y selecciona `DisId` como llave canónica |
| `AttachmentsModel.php` | `AdjuntosDispensacion` + `NitDocumentos` + `DispensacionDetalleServicio` + `vw_discolnet_dispensas` | Metadata pública, stream HTTP y materialización BLOB para pipeline con `bytes === DATALENGTH` en la misma consulta; `countAuditHistory()` y `getAuditHistory()` para el endpoint `GET /audit/documents-history` |
| `DispensationModel.php` | `vw_discolnet_dispensas` | `getDispensationData()` expone `facsecF AS FacSec` |
| `AuditConfigModel.php` | `AudDisp` + `AudDispCampo` + `AudDispCampoCatalogo` + `NitDocumentos` | `getConfig()` (JOIN con catálogo), `saveConfig()`, `catalog()` |
| `AuditStatusModel.php` | `Discolnet.dbo.AudDispEst` | `searchAuditSummaries()`, `countAudits()`, `getAuditDetailByFacNro()`, `getTimingsByFacNro()`, `getStateSummary()`. Usa `default` como `readConnectionName` (excepción a la regla `db2`) para garantizar consistencia de lectura tras escritura |
| `AuditResultPersistenceModel.php` | `Discolnet.dbo.AudDispEst` + `AdjuntosDispensacion` + `DispensacionDetalleServicio` | `persist()` transaccional y `updateFinalTimings()` sin read-before-write |

**Dependencias**: `core/SqlServerConnectionExecutor` sobre `core/Database` (PDO sqlsrv). Los modelos no conservan conexiones entre eventos.
**Interfaz**: Invocados por Controllers y Worker.

---

### Servicios de Auditoría IA (`app/Services/Audit/`)

Componentes de dominio compartidos que no pertenecen al ciclo de vida de un worker específico:

| Archivo | Responsabilidad |
|---|---|
| `GeminiGateway.php` | Cliente HTTP (Guzzle) hacia la API de Gemini; implementa Circuit Breaker, retry/backoff y manejo de cuota |
| `GeminiConfig.php` | Configuración por entorno; modelo actual/default gemini-3.8-flash, thinkingLevel low/medium/high (MINIMAL devuelve error en ese modelo). El perfil semántico agrupado (`GEMINI_SEMANTIC_BATCH_*`) usa 8192 tokens y `low` por defecto. `temperature`/`topP`/`topK` se envían si están configurados, pero Gemini ≥ 3.6 los ignora: la reproducibilidad depende de `GEMINI_SEED` (ver AGENTS.md › Determinismo de decisiones IA). |
| `GeminiCallMetrics.php` | Métricas de latencia y uso por llamada a Gemini |
| `SemanticMatchJudge.php` | Ejecutor de homologación semántica agrupada (`evaluateBatch()`) usado por `SemanticEvaluationWorker` sobre `GeminiGateway` |
| `SemanticBatchContract.php` | Única fuente de verdad del contrato Structured Output (prompts, schema y validación estricta) para homologación semántica de productos y personas en ejecución v2 |
| `AuditBatchOrchestrator.php` | Coordina la ejecución de auditorías batch desde el endpoint `POST /audit/async` |
| `AuditComparisonType.php` | Enum de tipos de comparación: `exact`, `semantic`, `business`, `visual`, `internal`, `presence` |
| `AuditFieldValueType.php` | Tipos de valor de campo extraído; determina cómo normaliza `FieldValueResolver` |
| `AuditFindingResult.php` | Value-object inmutable de resultado de hallazgo: `COINCIDE`, `VALOR_DISTINTO`, `NO_ENCONTRADO`, `OMITIDO`, `INCONCLUSO` |
| `AuditFindingRules.php` | Reglas de evaluación de hallazgos por tipo de campo y severidad |
| `AuditSeverity.php` | Enum de severidad: `alta`, `media`, `baja` |
| `DeliveryValidityEvaluator.php` | Calcula vigencia con fechas de FDV: evidencia visual, plazo del cliente o fallback de 60 días |
| `DeliveryValiditySource.php` | Enum interno del origen del plazo; evita strings de control y no cambia HTTP/Redis |
| `DocumentDuplicationEvaluator.php` | Detecta documentos binariamente idénticos (SHA-256) cargados en distintas ranuras de la misma auditoría |
| `DocumentQuality.php` | Enum de calidad documental: `legible`, `parcialmente_legible`, `ilegible` |
| `IdentityDocNormalizer.php` | Normalización de nombres y documentos de identidad para comparación determinista |
| `TextNormalization.php` | Utilidades de normalización de texto (mayúsculas, tildes, espacios) usadas en múltiples evaluadores |
| `ResponseIADiskStore.php` | Persistencia en disco de payloads de la IA para trazabilidad (solo `APP_ENV=development` y `AUDIT_RESPONSE_IA_ENABLED=1`) |

**Dependencias**: Guzzle HTTP, `core/Logger`, `core/RedisClient`, `core/Database`, `core/SqlServerConnectionExecutor`.
**Interfaz**: Invocados por los Workers del Pipeline, `AuditFlowController` o directamente desde Controladores.

---

### Telemetría (`app/Services/Audit/Telemetry/`)

| Archivo | Responsabilidad |
|---|---|
| `TelemetryPublisher.php` | Publica eventos de telemetría al stream `audit.telemetry` en Redis; consumidos por `AuditFlowController` para el SSE live de la vista de trazabilidad |

**Dependencias**: `core/RedisClient`.
**Interfaz**: Invocado por los workers del Pipeline para emitir eventos de fase en tiempo real.

---

### Pipeline Event-Driven (`app/Services/Audit/Pipeline/`)

| Worker / Componente | Responsabilidad |
|---|---|
| `AuditEvent.php` | Value-object inmutable; `followUp()` conserva identidad, correlación y metadatos `source` / `is_priority` del padre sin copiar el payload funcional anterior ni inferir el origen |
| `AuditEventPublisher.php` | Publica a los streams canónicos duales (`audit.inbox.priority`, `audit.inbox.batch`, `audit.documents.priority`, `audit.documents.batch`, `audit.results.priority`, `audit.results.batch`), `audit.batch.inbox` y `audit.dlq`; rechaza `rules_evaluated` para impedir bypass del scheduler |
| `AuditEventConsumer.php` | Base abstracta: `xReadGroupMulti` sobre `streams() = [STREAM_PRIORITY, STREAM_BATCH]`, recuperación de pending, ACK por stream, reintentos y DLQ durable; receipt idempotente permite reanudar hooks terminales antes del ACK sin repetir handler |
| `AuditStateStore.php` | Claves Redis de estado de auditoría individual (`audit:{id}:*`, contadores, `event_timings`, `aggregation_timings`) |
| `BatchJobStore.php` | Claves Redis de jobs/reservas y transición atómica de métricas según el estado anterior del job, incluyendo terminal directo de lotes de una auditoría |
| `bin/schedule-daily-batches.php` | Script CLI (cron): encola auditorías batch diarias para todos los clientes configurados (`BatchRequestedWorker` vía `audit.batch.inbox`) con rango dinámico anual. Límite configurable vía `AUDIT_BATCH_CRON_LIMIT` (default: 5000) o `--limit` CLI |
| `AuditDataService.php` + `AttachmentDownloadService.php` | Acceso directo a FDV, adjuntos y catálogo sin HTTP loopback; distingue fuente ausente/vacía, transferencia incompleta y fallo externo como errores técnicos |
| `BatchRequestedWorker.php` | Worker: consume `batch_requested` de `audit.batch.inbox`, realiza la consulta SQL pesada, efectúa reservas idempotentes en Redis por `DisId`, y publica eventos `audit_created` en `audit.inbox.batch` |
| `DocumentAuditOrchestrator.php` | Consume `audit.inbox.priority` y `audit.inbox.batch`, ejecuta la reconciliación global 1:1 y publica `document_registered` en el stream correspondiente (`priority` o `batch`); registra y publica `document_rejected` para fallos de mapping sin invocar Gemini |
| `DocumentAttachmentMatcher.php` | Matcher puro y determinista en tres pasadas: nombre exacto normalizado, ID corroborado y alias único |
| `DocumentAttachmentMatchResult.php` | DTO readonly que impide `logical_doc_id` o `attachment_id` duplicados en matches |
| `DocumentMappingRejectionReason.php` | Taxonomía cerrada de rechazos `DOCUMENT_MAPPING`: missing, ambiguous, no content y reused |
| `AttachmentDownloadWorker.php` | Worker: consume `audit.documents.priority` y `audit.documents.batch`, descarga y almacena el adjunto en Redis; publica `document_downloaded` en el stream de origen y propaga cualquier fallo técnico sin crear decisiones documentales |
| `DocumentRejectionReason.php` | Allowlist cerrada de razones de contenido válidas para `document_rejected` (incluyendo `DOCUMENT_EXCEEDS_PAGE_LIMIT`) y `describeForAuditor()` con mensajes claros en español |
| `DocumentIntegrityValidator.php` | Gate de integridad estructural (magic bytes, tamaño y MIME) para validar documentos pre-Gemini |
| `DocumentPdfRasterizer.php` | Renderizador determinista PDF a JPEG (200 DPI) con Ghostscript y fallback Poppler; doble capa contra exceso de páginas (`PDF_MAX_PAGES`, default `10`, rango `1-100`): sonda rápida `pdfinfo` (`3s`) y rasterización acotada `maxPages + 1`, emitiendo `DOCUMENT_EXCEEDS_PAGE_LIMIT` además de diagnósticos de PDF sin páginas/corrupto, nunca ante errores operativos |
| `RasterizationProcessResult.php`, `PdfContentFailure.php`, `RasterizationFailureException.php` | Clasificación interna de diagnósticos de parser PDF para separar contenido no procesable de fallos técnicos sin exponer salida de binarios |
| `ExtractionCacheManager.php` | Caché Redis de extracción particionada por `:maxp:{maxPages}` con normalización compartida `normalizeMaxPages()` y envelope obligatorio `['extracted', 'page_count']` que invalida entradas legacy o fuera de límite |
| `ExtractionPromptBuilder.php` | Constructor de prompts deterministas de extracción para Gemini con schema estructurado |
| `DocumentExtractionWorker.php` | Productor exclusivo de `document_rejected` de categoría de contenido; consume bytes de `audit.documents.priority` y `audit.documents.batch`, valida integridad y extrae con Gemini; publica `document_extracted` en el stream respectivo |
| `DocumentNormalizer.php` | Worker: consume `audit.documents.priority` y `audit.documents.batch`, normalización determinística PHP, publica `document_normalized` respetando prioridad |
| `RulesEvaluationWorker.php` | Consume `audit.documents.priority` y `audit.documents.batch`, evalúa por documento; encola `rules_evaluated` hacia `audit.persistence.priority` o `audit.persistence.batch` vía `AuditPersistenceQueue` |
| `AuditPersistenceQueue.php` | Único productor de `audit.persistence.priority` y `audit.persistence.batch`; Redis/Lua fija slots por job (default 2), recupera metadata desde scopes existentes, deduplica, mantiene FIFO por slot y recupera fallos terminales; single conserva turno por auditId. El índice de métricas incorpora legacy mediante reconciliación incremental al primer uso o si se pierde |
| `DocumentPolicyEngine.php` | Orquestador de la evaluación de políticas de documento |
| `VisualCheckEvaluator.php` | Evaluación de discrepancias visuales vs legibles |
| `FieldValueResolver.php` | Resolución tipada del valor extraído según `AuditFieldValueType` |
| `AuditTimingSummarizer.php` | Cálculo de latencias de pipeline, telemetría por stream desagregado (`by_stream`) y tiempos de persistencia |
| `AuditPersistenceWorker.php` | Worker: consume `audit.persistence.priority` y `audit.persistence.batch`, persiste SQL, libera el turno, recalcula timings y publica el terminal en `audit.results.priority` o `audit.results.batch` |

**Dependencias**: Todo el stack de IA, base de datos y Redis.

El transporte se conserva en cada etapa derivada mediante `AuditEvent::followUp()`.
Esto incluye la división documental del orquestador: registros y rechazos por
mapping heredan el mismo padre y su carril, sin inferir prioridad desde `job_id`.
El argumento obligatorio `documentId` distingue explícitamente documento de
consolidación (null); `inheritRoutingMetadata()` aplica la lista cerrada de
claves de transporte sin mezclar esa responsabilidad con identidad/correlación.
El clasificador existente del publisher y el scheduler siguen leyendo el contrato
JSON activo; no hay consultas adicionales a Redis para deducir prioridad. La
terminalización técnica se publica desde `AuditEventConsumer`, incluyendo fallos
anteriores a SQL. Contrato, despliegue y recuperación de eventos antiguos:
[flujo de auditoría](features/audit-workflow.md#continuidad-del-carril-de-auditoría).

**Interfaz**: CLI (`php bin/audit-worker.php <worker_name>`). Defaults Compose: batch=2, orchestrator=3, downloader=12, extraction VIP=2/batch=12, normalizer=4, policy=8, semantic VIP=1/batch=2, persistence=6 y mantenimiento independiente (`worker-execution-maintenance`). Consumidores de stream usan reclaim PEL (`AUDIT_PENDING_RECLAIM_IDLE_MS`/`INTERVAL_MS`) y etapas planificadas recuperan leases de tareas.

> [!NOTE]
> **Workers que usan Gemini**: `extraction` y `semantic`. `policy` planifica y evalúa reglas en PHP sin HTTP. Las claves por carril comparten presupuesto por proyecto/modelo; no multiplican cuota.

### Ejecución durable v2 — protocolo único activo

`AUDIT_PIPELINE_EXECUTION_VERSION=2` es el único protocolo soportado y activo (v1 erradicada). Incorpora
`AuditTaskStage`/`AuditTaskState`, `FairAuditTaskQueue`, `AuditTaskRunner` y
`AuditTaskCommitter`: turno FIFO dentro del job, round-robin entre jobs y un
lease por job/etapa/carril en orquestación, extracción, policy y semántica.
Intake/repair/outbox/GC pertenecen a `AuditExecutionMaintenance`, independiente
del HTTP de las tareas. Fences y receipts protegen confirmaciones tardías.

`SemanticCandidateCollector` y `ResolvedSemanticResolver` separan planificación
de evaluación. `SemanticEvaluationStore` conserva snapshot/filas/pares; el
worker semántico procesa ondas de hasta 16 pares, 32768 bytes y 8192 tokens de
entrada, con schema/validación estrictos. El perfil usa caché contextual v6 y
single-flight con owner/fence; fallos de integración terminan técnicamente.

`GeminiQuotaBudget` coordina countTokens y generateContent, incluyendo retries:
RPM/TPM deslizantes, RPD por día de Los Ángeles e inflight compartido. Artifacts
conservan respuestas antes del commit; un crash con resultado incierto mantiene
cargos. La entrega de rules_evaluated continúa exclusivamente en el scheduler
SQL con sus slots actuales. Estado/tareas/planes/outbox activos no expiran;
bytes cacheados sí pueden expirar y se recuperan desde locator/hash original.

Startup y admisión exigen protocolo coherente (`AUDIT_PIPELINE_EXECUTION_VERSION=2`),
Redis standalone/Sentinel con `appendonly yes`, `appendfsync always`,
`maxmemory-policy noeviction` y `REDIS_PREFIX` propagado al contenedor Redis,
cuotas explícitas verificadas (`GEMINI_QUOTA_SCOPE`, `GEMINI_QUOTA_RPM`,
`GEMINI_QUOTA_TPM`, `GEMINI_QUOTA_RPD`, `GEMINI_QUOTA_MAX_INFLIGHT`) y heartbeat
saludable. Los servicios `worker-semantic-vip`, `worker-semantic-batch` y
`worker-execution-maintenance` son servicios core en `docker-compose.yml` sin
perfiles opcionales ni código puente v1. Ver [SDD de remediación v2](sdd-remediacion-hallazgos-auditoria-v2.md).

> [!NOTE]
> `bin/schedule-daily-batches.php` es un script CLI independiente ubicado en `bin/` (no en `app/Services/Audit/Pipeline/`). Se ejecuta como cron dentro del contenedor PHP: `docker compose exec php php bin/schedule-daily-batches.php`.


---

### MCP Integration (`app/wrap/`)

| Archivo | Responsabilidad |
|---|---|
| `webhook.php` | Entry point MCP (JSON-RPC 2.0) |
| `capabilities.php` | Declaración de tools disponibles |
| `core/MCPServer.php` | Servidor MCP (routing de tools) |
| `core/ApiClient.php` | Cliente HTTP interno (llama a la API REST) |
| `core/tools/*.php` | 4 tools: GetClients, GetInvoices, GetDispensation, GetAttachments |

**Dependencias**: API REST interna (vía `ApiClient`).
**Interfaz**: JSON-RPC 2.0 vía `POST /app/wrap/webhook.php` (prefijo `/app/` requerido por la regla `location /app/wrap/` de Nginx).

---

## Modos de Ejecución Docker

| Modo | Compose | Descripción |
|---|---|---|
| Local | `docker-compose.yml` | Build desde repo: `php` x5, `redis`, `nginx` y workers `batch`, `orchestrator`, `downloader`, `extraction`, `normalizer`, `policy`, `persistence`. |
| Producción LAN | `docker-compose.yml` + `--profile frontend` | Imágenes GHCR para frontend, PHP, Nginx y los 7 workers (`batch`, `orchestrator`, `downloader`, `extraction`, `normalizer`, `policy`, `persistence`). |

---

## Decisiones de Diseño

| Decisión | Justificación |
|---|---|
| Framework PHP custom | Control total sobre el pipeline, sin overhead de frameworks grandes |
| PDO sqlsrv | Acceso nativo a SQL Server con prepared statements |
| Slots estables por job | Limita concurrencia por job y permite aprovechar réplicas globales; conserva la transacción principal y la actualización final de timings |
| `aggregation` como nombre de telemetría | Compatibilidad temporal limitada al contrato del DAG. Responsable: Pipeline/Frontend. Retiro: migrar schema y store UI a `persistence`. Validación: `ObservabilityControllerTest` + typecheck frontend. El runtime y las clases no conservan el agregador |
| Gemini Flash (no Pro) | Balance costo/velocidad para análisis multimodal masivo |
| Dual storage (BLOB + Drive URL) | Compatibilidad con documentos legacy (BLOB) y nuevos (Drive) |
| MCP como capa separada | Reutiliza la API REST existente sin duplicar lógica |
| Docker multi-container | Separación Nginx/PHP-FPM para escalabilidad independiente de las fases de request/processing |
| Load Balancing (Nginx least_conn) | El tráfico a Gemini es variable en tiempo (5s a 25s). `least_conn` asegura que Nginx no envíe N peticiones pesadas a la misma réplica estática. |
| PHP-FPM (Static Pool) | Evita overhead the spawn processes (Dynamic/Ondemand) bajo peaks de carga concurrente. Asigna inmediatamente memoria a procesos `www-data` para latencias consistentes. |
| Nginx Bundle (Assets) | Elimina el bind mount de la carpeta `public/`. Los assets se inyectan en el build de Nginx, garantizando que el servidor web sea una unidad inmutable y atómica. |
| Zero-Source Host | El Runner de CI/CD elimina todo rastro de código fuente, `.git` y docs del host tras el despliegue exitoso (`Host Purge`), dejando solo `.env`, `docker-compose.yml` y `logs/`. |
| PHP Artifact Purge | El Dockerfile de PHP elimina `composer.json`, `docker/` y archivos de orquestación tras el build para reducir la superficie de ataque dentro del contenedor. |

## Integraciones Externas

| Servicio | Protocolo | Autenticación |
|---|---|---|
| Google Gemini API | HTTPS REST | API Key (env `GEMINI_API_KEY`) |
| Google Drive | HTTPS REST | JWT Service Account (env `GOOGLE_*`) |
| SQL Server | TCP/TDS | User/Password (env `DB_*`) |
