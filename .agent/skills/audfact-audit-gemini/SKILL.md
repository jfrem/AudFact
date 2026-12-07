---
name: audfact-audit-gemini
description: Trabajar en el pipeline de auditoría IA event-driven de AudFact sobre Redis Streams. Usar cuando se modifique app/Services/Audit/Pipeline/*, bin/audit-worker.php, contratos de eventos (audit_created, batch_created, batch_requested, document_registered, document_downloaded, document_extracted, document_rejected, document_normalized, rules_evaluated, audit_completed, audit_failed, batch_completed, batch_completed_with_errors, dead_letter), el contrato Gemini `extraction_contract` con Structured Outputs (responseSchema) o el manejo de DLQ.
---

# AudFact Audit Gemini (Event-Driven)

## Objetivo
Mantener confiable el pipeline event-driven de auditoría documental con Redis Streams, extracción Gemini por Structured Outputs nativos (`responseSchema`), normalización y policy en PHP puro, y persistencia final en SQL Server.

## Prefetch y respuestas Gemini — 2026-10-16

- `AuditDocumentPrefetchGate`/`AuditDocumentPrefetchEvent`: histéresis 90/70 por bytes/entradas, revisión monotónica cada1000ms. `AuditDocumentCache::usage()` poda64 reservas vencidas aun con intake detenido. Hook `canReadNewMessages()` después de reclaim, antes de XREADGROUP; downloader sigue usando el loop no programado también en v2.
- `GeminiResponseFailureReason`/`GeminiResponseException`/`GeminiResponseGuard`: bloqueo, ausencia, truncamiento y non-STOP. Solo ausencia admite retry. Contexto cerrado sin contenido; guard antes de parsers y propagación tipada en `SemanticMatchJudge::evaluateBatch()`. Contrato semántico único vía `SemanticBatchContract` (schema unificado `{pair_id, is_match, reasoning}` y versionado automático en caché por SHA-256 mediante `SemanticBatchContract::promptHash($purpose)`).
- `invalidateTaskResponses(false)` marca contrato fallido conservando respuesta permanente y cargos para reanudar commit sin HTTP. Runner usa operación generate_content para el retry de respuesta y solo cleanup(true) después de COMMITTED/ALREADY_COMMITTED, incluyendo cierre técnico. STALE/RETRY_PREPARE conservan BLOB; extractor libera en hook DLQ.
- Métricas agregan prefetch_pauses/prefetch_wait_ms (suma por proceso); startup downloader incluye límites/umbrales/intervalo. No confundir esa suma con elapsed global.
- Este bloque no activa v2, no cambia RR/cap1, cuota, modelo, perfiles de generación ni SQL. La SDD de correcciones sigue pendiente para sus demás requisitos y benchmark.

## Ejecución durable v2 (protocolo canónico activo — v1 erradicada)

- Fuente contractual/evidencia: `plans/sdd-homologacion-semantica-asincrona-ejecucion-justa.md`, §19. **El protocolo v2 (`AuditExecutionConfig::VERSION = 2`) es el único modelo de ejecución activo y canónico**; las rutas de código v1 (ejecución directa FIFO por streams en etapas planificadas, llamadas síncronas a Gemini dentro de `RulesEvaluationWorker`, bifurcaciones `version === 1` y TTLs volátiles sobre estados raíz activos) fueron erradicadas.
- Componentes centrales v2: `FairAuditTaskQueue` (Round-Robin por Job con `cap=1` por etapa/carril), `AuditTaskRunner`/`Effects`/`Committer`/`Outbox`, `AuditExecutionConfig`/`AdmissionGuard`/`Inspector`/`Maintenance`, `GeminiQuotaBudget`, `SemanticEvaluationStore`/`Worker`/`FlightStore` y `SemanticBatchContract`/`CandidateCollector`/`ResolvedSemanticResolver`.
- `RulesEvaluationWorker` (`policy`) es 100% libre de llamadas HTTP y de `GEMINI_API_KEY`: evalúa reglas deterministas en PHP puro y, cuando existen pares de homologación semántica pendientes, registra un plan en `SemanticEvaluationStore` y publica `semantic_requested` hacia `SemanticEvaluationWorker` (`worker-semantic-vip` y `worker-semantic-batch`, servicios core en `docker-compose.yml`).
- `worker-execution-maintenance` (`bin/audit-execution-maintenance.php`) corre como servicio core por defecto, emitiendo el heartbeat `audit:execution:heartbeat`, drenando streams hacia `FairAuditTaskQueue`, recuperando leases vencidos y reparando commits/outbox.
- State/tareas/planes/receipts/outbox activos no expiran; la caché BLOB sí tiene TTL/bypass. Locator/hash originales permiten recuperación; fuente ausente/modificada es técnica, nunca hallazgo clínico inventado. Retención de streams protege lag/PEL de todos los grupos; DLQ no se poda automáticamente.
- Protocolos Redis multillave exigen standalone/Sentinel, AOF/fsync always/noeviction reales y `REDIS_PREFIX` coherente entre contenedores. `GeminiQuotaBudget` exige configuración explícita de `GEMINI_QUOTA_SCOPE`, `GEMINI_MODEL`, `GEMINI_QUOTA_RPM`, `GEMINI_QUOTA_TPM`, `GEMINI_QUOTA_RPD` y `GEMINI_QUOTA_MAX_INFLIGHT` (rechaza variables ausentes, `UNCONFIGURED` o `<= 0`).
- Reconciliación y GC (`AuditExecutionInspector::reconcile()` y `AuditExecutionMaintenance::gc()`): `reconcile` opera bajo pausa (`audit:admission:paused=1` y `audit:execution:paused=1`) reconstruyendo índices de `FairAuditTaskQueue` y planes semánticos sin tocar slots SQL. `gc` retira estados terminales (`audit:*:state`, `job:*:state` + `jobs:index`) de cualquier versión tras la ventana de retención y libera reservas `audit:reservation:disid:*` cuyo `audit_id` ya es terminal o inexistente.
- Timings v2 distinguen pares, generaciones exitosas, countTokens, intentos fallidos/unknown y espera. `/metrics/async` usa executionVersion/executionScheduler/geminiBudget/executionMaintenance; backlog incluye tareas ACKed durables.

## Archivos clave

### Servicios del pipeline event-driven

| Archivo | Rol |
|---|---|
| `app/Services/Audit/Pipeline/AuditEvent.php` | Value-object inmutable; `followUp()` deriva etapas de la misma auditoría conservando identidad, correlación y `source` / `is_priority` del padre |
| `app/Services/Audit/Pipeline/AuditEventPublisher.php` | Publica a streams duales `.priority` y `.batch` (`audit.inbox.*`, `audit.documents.*`, `audit.results.*`, `audit.dlq`); enrutamiento automático de prioridad para auditorías interactivas 1:1; `rules_evaluated` debe pasar exclusivamente por `AuditPersistenceQueue` |
| `app/Services/Audit/Pipeline/AuditEventConsumer.php` | Base abstracta multi-stream: consume prioritariamente con `xReadGroupMulti` (`.priority` antes de `.batch`), ack, reintentos y DLQ; cierre terminal recuperable con recibo idempotente si el mensaje ya llegó a DLQ |
| `app/Services/Audit/Pipeline/AuditStateStore.php` | Claves Redis de estado (`audit:{id}:*`, `job:{id}:*`, contadores, FDV cache) |
| `app/Services/Audit/Pipeline/AuditDataService.php` | Facade concreta de acceso interno a FDV, audit-config y catálogo documental usado por workers (no consultas SQL directas) |
| `app/Services/Audit/Pipeline/AttachmentDownloadService.php` | Descarga Drive/BLOB, delega tokens OAuth2 a `GoogleDriveAuthService` con caché en Redis y mutex atómico, valida bytes esperados y clasifica fallos técnicos |
| `app/Services/Audit/Pipeline/AttachmentStorageType.php` | Enum tipado (`URL`, `BLOB`) para almacenamiento físico de adjuntos con resolución unificada vía `fromTransport()` |
| `app/Services/Audit/Pipeline/AttachmentDownloadException.php` | Taxonomía tipada de fuente ausente/vacía, transferencia incompleta, fallo externo y clasificación `retryable()` para fallos transitorios de red/DNS |
| `app/Services/Audit/Pipeline/AttachmentDownloadWorker.php` | Consume `document_registered`, descarga con metadata precalculada e inyección de `GoogleDriveAuthService`, admite BLOB en caché global acotada cuando cabe y publica referencias recuperables en `document_downloaded`; propaga fallos técnicos |
| `app/Services/Audit/Pipeline/AuditDocumentCache.php` | Presupuesto global atómico por bytes JSON/entradas; TTL 3600 s, bypass al llenarse, poda de 64 reservas vencidas por admisión y liberación idempotente |
| `app/Services/Audit/Pipeline/AuditDocumentInput.php` | Lee caché o vuelve a descargar desde fuente durante extracción; verifica SHA256 de base64 y propaga fallos técnicos sin convertirlos en rechazo funcional |
| `app/Services/Audit/Pipeline/DocumentRejectionReason.php` | Allowlist cerrada para rechazos comprobados de contenido (`CORRUPTED_DOCUMENT`, `EMPTY_PDF_NO_PAGES`, `ENCRYPTED_DOCUMENT`, `DOCUMENT_EXCEEDS_PAGE_LIMIT`, etc.) y `describeForAuditor()` para mensajes claros en español al auditor |
| `app/Services/Audit/Pipeline/DocumentMappingRejectionReason.php` | Categoría y allowlist cerrada para rechazos de asociación lógica/física |
| `app/Services/Audit/Pipeline/DocumentAttachmentMatcher.php` | Matcher puro, determinista y global 1:1 por nombre, ID corroborado y alias único, priorizando registros con contenido descargable (`URL`, `BLOB`) sobre registros vacíos |
| `app/Services/Audit/Pipeline/DocumentAttachmentMatchResult.php` | DTO readonly que impide IDs lógicos o físicos duplicados en matches |
| `app/Services/Audit/Pipeline/DocumentIntegrityValidator.php` | Validación preventiva de integridad documental de adjuntos vacíos, corruptos o con MIME inconsistente antes de Gemini |
| `app/Services/Audit/Pipeline/DocumentAuditOrchestrator.php` | Consume `audit_created`, reconcilia todos los adjuntos físicos 1:1, reconstruye `extraction_contract` dinámico en `Autorizacion = 'N'`, resuelve limbo en `Autorizacion = 'R'` sin contenido generando hallazgo sintético `'AUT'`, publica matches y emite rechazos `DOCUMENT_MAPPING` controlados |
| `app/Services/Audit/Pipeline/DocumentExtractionContractBuilder.php` | Construye `response_schema` Gemini plano y unificado: `document_conformity` (tipología con short-circuit y directiva dinámica `TipoDocumento`/`TIP`), `fields`, `items` y `visual_checks` solo cuando aplican; `document_quality` y `quality_notes` siempre. Invalida cache deterministamente mediante `contract_hash`. |
| `app/Services/Audit/Pipeline/DocumentExtractionWorker.php` | Orquestador delgado que consume `document_downloaded`, delega estado a Redis, genera prompts y parsea respuestas. Produce rechazos `document_content`. |
| `app/Services/Audit/Pipeline/DocumentPdfRasterizer.php` | PDF a JPEG (200 DPI): doble capa contra exceso de páginas gobernada por `PDF_MAX_PAGES` (default `10`, rango `1-100`): capa 1 sonda rápida `pdfinfo` (`3s`, multiplataforma con `bypass_shell` en Windows) y capa 2 rasterización acotada `maxPages + 1` con fallback Ghostscript/Poppler y limpieza global en `finally`. Fallos técnicos nunca devuelven éxito parcial; diagnósticos inequívocos (incluido `DOCUMENT_EXCEEDS_PAGE_LIMIT`) generan rechazo tipado hacia `manual_review`. |
| `app/Services/Audit/Pipeline/RasterizationProcessResult.php`, `PdfContentFailure.php`, `RasterizationFailureException.php` | Resultado interno del proceso y taxonomía cerrada de fallos de contenido PDF; la salida de Ghostscript/Poppler no se propaga a eventos ni logs. |
| `app/Services/Audit/Pipeline/ExtractionCacheManager.php` | Administra estado transitorio y cache de extracción Gemini en Redis mediante `HSET`/`HGET` particionada por `:maxp:{maxPages}` (`normalizeMaxPages()`) y envelope obligatorio `['extracted' => ..., 'page_count' => int]` que invalida entradas legacy o fuera de límite. |
| `app/Services/Audit/Pipeline/ExtractionPromptBuilder.php` | Construye prompts del sistema y usuario para Structured Outputs de Gemini; inyecta directivas específicas de tipología (`TipoDocumento`/`TIP`) en la regla 1 de conformidad documental y `semantic_product_rules` del cliente cuando existen candidatos de artículo (`items`). |
| `app/Services/Audit/Pipeline/GeminiResponseParser.php` | Parsea JSON text generado por Gemini Structured Output y rehidrata campos planos a la shape canónica `{valor, presente, estadoExtraccion}`. |
| `app/Services/Audit/Pipeline/ExtractionState.php` | Enum tipado para el estado de extracción de campos (`FOUND`, `FOUND_IN_LIST`, `NOT_FOUND`, `ILLEGIBLE`) |
| `app/Services/Audit/Pipeline/ExtractedEvidence.php` | DTO tipado para representar de forma determinista la evidencia extraída y normalizada |
| `app/Services/Audit/AuditBatchOrchestrator.php` | Servicio que encapsula la orquestación asíncrona de lotes (reserva de slots Redis y rollback transaccional) |
| `app/Services/Audit/Pipeline/BatchRequestedWorker.php` | Worker que consume `batch_requested` de `audit.batch.inbox`, realiza consultas pesadas en SQL Server y reserva idempotencia por `DisId` en Redis |
| `bin/schedule-daily-batches.php` | CLI Cron: encola auditorías batch diarias emitiendo `batch_requested` para todos los clientes configurados, validando campos activos e idempotencia por cliente. Límite configurable vía `AUDIT_BATCH_CRON_LIMIT` (default: 5000) o `--limit` CLI. |
| `app/Services/Audit/Pipeline/DocumentNormalizer.php` | Worker autocontenido: consume `document_extracted`, normaliza `fields` / `items` / `visual_checks` (fechas ISO, identidad documental, numéricos canónicos y evidencia visual estructurada) y publica `document_normalized` |
| `app/Services/Audit/Pipeline/DocumentPolicyEngine.php` | Motor determinista por documento: delega reglas complejas y orquesta COINCIDE / VALOR_DISTINTO / NO_ENCONTRADO / OMITIDO / NO_CONCLUYENTE |
| `app/Services/Audit/Pipeline/VisualCheckEvaluator.php` | Servicio delegado de `DocumentPolicyEngine` que evalúa evidencia visual y resuelve discrepancias de calidad documental. |
| `app/Services/Audit/DocumentDuplicationEvaluator.php` | Servicio funcional que evalúa colisiones SHA256 para prevenir fraude por duplicación documental. |
| `app/Services/Audit/Pipeline/FieldValueResolver.php` | Utilidad que extrae y normaliza el valor del documento (header vs items), incluyendo candidatos `valores` de evidencia v1, resolviendo dependencias de normalización cruzada. |
| `app/Services/Audit/Pipeline/ResolvedAuditValue.php` | DTO inmutable para comparar FDV y documento con el mismo contrato (`displayValue`, `values`, `normalizedValues`, `ambiguous`, `evidenceMeta`). |
| `app/Services/Audit/Pipeline/RulesEvaluationWorker.php` | Consume `document_normalized` y `document_rejected`, consolida hallazgos, métricas, `audit_result_data` y decisiones documentales (con descripciones humanas de `DocumentRejectionReason::describeForAuditor()`), guarda el outcome y lo entrega a `AuditPersistenceQueue` cuando todos los documentos están evaluados |
| `app/Services/Audit/Pipeline/AuditPersistenceQueue.php` | Scheduler Redis/Lua: fija slots por job (default 2, 1..16), recupera metadata desde `seen.__job_slots` y scopes existentes, mantiene un activo por slot e índice de backlog reconciliado con legacy; conserva deduplicación, reproceso y recuperación terminal |
| `app/Services/Audit/Pipeline/AuditPersistenceWorker.php` | Consume `rules_evaluated`, persiste en SQL, cierra Redis, libera el turno y publica eventos terminales. No toma decisiones funcionales de auditoría. |
| `app/Models/AuditResultPersistenceModel.php` | Escritura SQL transaccional del resumen, hallazgos por adjunto y trazabilidad de la factura |
| `app/Services/Audit/Pipeline/AuditTimingSummarizer.php` | Agrega duraciones de las fases del pipeline y extrae los `phase_timings` para reporte. |
| `app/Services/Audit/Telemetry/TelemetryPublisher.php` | Publica telemetría live best-effort en `audit.telemetry` desde cada worker en su fase real (`orchestration`, `download`, `extraction`, `normalization`, `policy`, `aggregation`). |
| `app/Services/Audit/AuditFindingRules.php` | Utilidad compartida para normalizar valores, sumar métricas y resolver severidad |
| `app/Services/Audit/Pipeline/BatchJobStore.php` | Estado batch, reservas y métricas atómicas; las transiciones usan `job.status` y cubren `pending -> completed` directo |
| `app/Services/Audit/AuditComparisonType.php` | Enum `EXACT/SEMANTIC/BUSINESS/VISUAL/INTERNAL/PRESENCE` + `fromTipoCampo()` (mapea `E/S/B/V/I/P` desde BD). `PRESENCE` evalúa existencia bilateral obligatoria sin exigir identidad de persona/valor. — métodos `isDateField/isQuantityField/isNumberField` son puentes `@deprecated` que delegan a `AuditFieldValueType` |
| `app/Services/Audit/AuditFieldValueType.php` | Enum strategy-based de `TipoDato` explícito en `audit-config`: `TEXT/DATE/QUANTITY/MONEY/IDENTITY_DOC_TYPE/IDENTITY_DOC_NUMBER/CODE/TRACE_TOKEN/PERSON_NAME/INSTITUTION_NAME/ARTICLE_NAME/NIT`. Métodos de comportamiento: `requiresSubsetComparison()` (CODE), `requiresTraceSetComparison()` (TRACE_TOKEN), `requiresArticleSetComparison()` (ARTICLE_NAME), `requiresTokenSortComparison()` (PERSON_NAME), `allowsMultiValueDocument()` (CODE, TRACE_TOKEN, ARTICLE_NAME), `allowsSemanticGeminiFallback()` (ARTICLE_NAME y PERSON_NAME), `allowsAlphabeticTypoTolerance(string $tipoCampo)` (PERSON_NAME, INSTITUTION_NAME y TEXT solo bajo `TipoCampo='S'`; excluye ARTICLE_NAME y todo campo `E`/`B`). `NIT` normaliza el número tributario colombiano eliminando el dígito de verificación (`-X`) y separadores de miles. Prohibido inferir tipos por nombre del campo. |
| `app/Services/Audit/GeminiConfig.php` | Value Object de configuración Gemini, incluyendo overrides por tarea (`GEMINI_EXTRACTION_*`, `GEMINI_SEMANTIC_*`) y opt-in explícito de `mediaResolution` |
| `app/Services/Audit/GeminiGateway.php` | Cliente HTTP para Gemini API con retry, timeout, function calling, perfiles explícitos (`extraction`, `semantic_match`) y métricas `X-Audit-Metrics` |
| `app/Services/Audit/SemanticMatchJudge.php` | Ejecutor agrupado (`evaluateBatch()`) invocado exclusivamente por `SemanticEvaluationWorker`; delega prompts, schema y validación a `SemanticBatchContract` (`systemInstruction`/`promptHash` combinan la base global con `semantic_product_rules` o `semantic_person_rules` del cliente y `SemanticEvaluationStore` aísla `cacheHash` y `waves()` por regla) |
| `app/Services/Audit/GeminiCallMetrics.php` | Normaliza métricas Gemini por tarea: latencia, tokens de prompt/output/thinking/total y cache hits |
| `app/Services/Audit/ResponseIADiskStore.php` | Persiste snapshots de request/response Gemini en `logs/responseIA` solo cuando `APP_ENV=development` y `AUDIT_RESPONSE_IA_ENABLED=1` |

### Workers bootstrap (largas ejecuciones)

Tras la consolidación AUDIT-015 (2026-04-27), existe **un único launcher** `bin/audit-worker.php` que recibe el nombre de worker como primer argumento CLI y selecciona el consumer mediante un registry interno:

| Comando | Stream consumido | Consumer group |
|---|---|---|
| `php bin/audit-worker.php batch` | `audit.batch.inbox` | `batch-workers` |
| `php bin/audit-worker.php orchestrator` | `audit.inbox.priority` / `audit.inbox.batch` | `orchestrator` |
| `php bin/audit-worker.php downloader` | `audit.documents.priority` / `audit.documents.batch` | `downloaders` |
| `php bin/audit-worker.php extraction` | `audit.documents.priority` / `audit.documents.batch` (filtrados por carril) | `extractors` |
| `php bin/audit-worker.php normalizer` | `audit.documents.priority` / `audit.documents.batch` | `normalizers` |
| `php bin/audit-worker.php policy` | `audit.documents.priority` / `audit.documents.batch` | `policy` |
| `php bin/audit-worker.php persistence` | `audit.persistence.priority` / `audit.persistence.batch` | `persistence` |

El launcher carga `.env`, instancia el consumer correspondiente, registra SIGTERM/SIGINT para stop gracioso y llama `run()`; `pcntl_signal_dispatch` se procesa dentro del loop del consumer base. Los consumer names son únicos por rol + hostname + PID para que Redis refleje réplicas reales. El inicio registra grupo, consumer, carril, streams, bloqueo, reintentos y límites de reclaim. Compose separa extracción en servicios VIP y batch usando el mismo launcher.

### Controllers y endpoints

| Archivo | Endpoints |
|---|---|
| `app/Controllers/AuditController.php` | `POST /audit/single` (202), `POST /audit/async` (202), `GET /audit/jobs/{job_id}` |
| `app/Controllers/AuditDlqController.php` | `GET /audit/dlq`, `POST /audit/dlq/reprocess` (protegidos por `Core\AuthMiddleware` con `X-API-KEY` / `Bearer`): nueva raíz independiente idempotente mediante `audit_created`; conserva el job histórico |

## Streams y eventos

### Invariante de transporte (2026-09-23)

Orquestación, descarga, extracción (éxito/cache/rechazo), normalización, reglas, persistencia y
fallo terminal usan `AuditEvent::followUp(eventType, payload, documentId)`.
Conserva `audit_id`, `job_id` y referencia al evento padre; `documentId` es un
argumento obligatorio: ID en etapas documentales y null explícito en etapas
consolidadas. El payload funcional no puede reemplazar
`source` o `is_priority`: esas claves provienen exclusivamente del evento padre.
No inferir `source=single` desde prioridad o `job_id=null`; no copiar todo el
payload anterior para conservar solo transporte. El clasificador sigue siendo
`AuditEventPublisher::isPriorityEvent()` (`source === 'single'` o booleano true).
Cada señal basta aunque falte la otra; eventos directos sin ambas quedan en batch,
independientemente de `job_id`. No aceptar strings o enteros como booleano true.
El orquestador usa `followUp()` tanto para registros como para rechazos de mapping;
`buildDocumentState()` construye solo contexto funcional, sin copiar transporte.
La lista cerrada `ROUTING_PAYLOAD_KEYS` y el helper privado
`inheritRoutingMetadata()` concentran la copia de transporte; no duplicar esa
lógica en workers ni exponer helpers productivos solo para pruebas.

`RulesEvaluationWorker` aplica transporte después de recuperar el outcome
canónico de Redis, por lo que un reintento conserva origen y carril.
`audit_failed` se publica en `AuditEventConsumer`; `audit_completed`, en
`AuditPersistenceWorker`, después del cierre Redis. No publicar
`rules_evaluated` fuera de `AuditPersistenceQueue`.

PEL no equivale a backlog sin entregar: `/metrics/async` suma PEL de varios
grupos y no demuestra bloqueo en policy. El despliegue no corrige eventos
antiguos sin metadatos. Diagnóstico y recuperación: ver
`plans/features/audit-workflow.md`, sección «Despliegue, diagnóstico y recuperación
del desvío a batch». Mantener consumidores batch activos durante el drenaje;
no borrar ni duplicar mensajes para adelantar una auditoría.

| Stream | Productor | Eventos |
|---|---|---|
| `audit.batch.inbox` | `AuditController` / `BatchRequestedWorker` (re-encolado) | `batch_requested` (con cursor keyset y chunk_index para ingesta fair-queuing) |
| `audit.inbox.priority` / `audit.inbox.batch` | `BatchRequestedWorker` / `AuditController` | `audit_created`, `batch_created` |
| `audit.documents.priority` / `audit.documents.batch` | Orchestrator (`registered`/mapping `rejected`), Downloader (`downloaded`), Extractor (`extracted`/content `rejected`), Normalizer (`normalized`) | `document_registered`, `document_downloaded`, `document_extracted`, `document_rejected`, `document_normalized` |
| `audit.persistence.priority` / `audit.persistence.batch` | `AuditPersistenceQueue` | `rules_evaluated` |
| `audit.results.priority` / `audit.results.batch` | Persistence Worker / Consumer base | `audit_completed`, `audit_failed`, `batch_completed(_with_errors)` |
| `audit.telemetry` | Workers de auditoría | Eventos live `started`, `completed`, `failed`, `rejected` por fase real del DAG |
| `audit.dlq` | Cualquier worker | `dead_letter` (despliega payload original + etapa, attempts, `last_error_*` y `provider_context` seguro para `GeminiResponseException` / `GeminiOperationException`) |

## Variables de entorno relevantes

Persistencia: conservar `updateFinalTimings`; los timings SQL finales no existen antes de persistir. Cambiar slots no redistribuye jobs. Primer cutover y rollback a imágenes anteriores requieren drenaje coordinado de policy/persistence. TTL no recupera mensajes. `/metrics/async` agrega lag e índice interno sin cambiar campos PEL existentes; falla con 503 registrado. Redis Cluster no queda certificado: los streams no comparten el hashtag del scheduler. Ver `plans/sdd-optimizacion-cuello-botella-persistencia.md`.

Si falta `:slots`, inspeccionar los 17 scopes posibles; recuperar N del campo
interno `__job_slots` de seen. Los scopes particionados anteriores sin N sólo
admiten operaciones de auditorías conocidas para drenar/reprocesar; nunca
reparticionar ni admitir auditorías nuevas adivinando N. Resolver y mutar el
turno verifican el contador; las pruebas cubren pérdida entre ambas operaciones.
Las métricas reconcilian active/pending por SCAN en páginas antes de la primera
lectura o si se pierde el índice; el miembro `__ready` no cuenta como scope.

| Variable | Uso |
|---|---|
| `GEMINI_API_KEY` | Credencial obligatoria para el extractor (fallback general) |
| `GEMINI_API_KEY_PRIORITY` | Credencial opcional dedicada para el carril VIP / prioritario (`--priority-only`) |
| `GEMINI_API_KEY_BATCH` | Credencial opcional dedicada para el carril Batch / masivo (`--batch-only`) |
| `GEMINI_MODEL` | Modelo configurable; default de `GeminiConfig` y `.env.example`: `gemini-3.8-flash` |
| `GEMINI_TIMEOUT`, `GEMINI_MAX_OUTPUT_TOKENS`, `GEMINI_MEDIA_RESOLUTION`, `GEMINI_THINKING_BUDGET`, `GEMINI_THINKING_LEVEL` | Configuración base de generación Gemini (`thinkingLevel` en 3.8: `low`/`medium`/`high`; `minimal` devuelve error; `thinkingBudget` solo Gemini 2.5) |
| `GEMINI_SEED` | **Obligatoria en todo entorno que audite** (repo/prod: `42`). Única palanca de reproducibilidad: sin ella la misma entrada puede cambiar de decisión. No forma parte de las claves de caché: al cambiarla purgar `semantic:match:*` y `extraction:cache:v1:*` |
| `GEMINI_TEMPERATURE`, `GEMINI_TOP_P`, `GEMINI_TOP_K` | Se envían si están configuradas, pero Gemini ≥ 3.6 las ignora (deprecadas). No usarlas como garantía de determinismo |
| `GEMINI_EXTRACTION_MAX_OUTPUT_TOKENS`, `GEMINI_EXTRACTION_THINKING_LEVEL`, `GEMINI_EXTRACTION_THINKING_BUDGET` | Perfil de generación para extracción documental |
| `GEMINI_SEMANTIC_BATCH_MAX_OUTPUT_TOKENS`, `GEMINI_SEMANTIC_BATCH_THINKING_LEVEL`, `GEMINI_SEMANTIC_BATCH_THINKING_BUDGET` | Perfil de generación para homologación semántica en lote cerrado (hasta 16 pares, default 8192 tokens y `thinkingLevel: low`) |
| `AUDIT_WORKER_LANE` | Filtro de carril en `AuditEventConsumer` (`all`, `priority`, `batch`) |
| `AUDIT_WORKER_EXTRACTION_VIP_REPLICAS` | Réplicas dedicadas para el worker VIP (`worker-extraction-vip`, default 2) |
| `AUDIT_WORKER_EXTRACTION_BATCH_REPLICAS` | Réplicas batch dedicadas (`worker-extraction-batch`, default Compose 12); verificar despliegue efectivo |
| `AUDIT_STREAM_BLOCK_MS` | Bloqueo `XREADGROUP` |
| `AUDIT_EVENT_MAX_RETRIES` | Reintentos por evento antes de DLQ |
| `AUDIT_DLQ_STREAM` | Stream DLQ (default `audit.dlq`) |
| `AUDIT_CACHE_TTL`, `AUDIT_EXTRACTION_CACHE_TTL` | TTL de caché general y de extracción Gemini, respectivamente |
| `AUDIT_DOCUMENT_CACHE_MAX_BYTES`, `AUDIT_DOCUMENT_CACHE_MAX_ENTRIES` | Presupuesto global: 268435456 bytes JSON y 1024 entradas; no multiplicar por réplicas |
| `AUDIT_BATCH_CHUNK_SIZE` | Tamaño de chunk para ingesta fair-queuing de lotes masivos (default 50) |
| `AUDIT_BATCH_LOCK_TTL_SECONDS` | TTL del lock atómico de generación distribuida por chunk (default 300) |
| `AUDIT_JOB_TTL` | TTL de estado de jobs batch async en Redis (default 604800) |
| `AUDIT_STATE_TTL` | TTL de estado transitorio de auditorias en Redis (default 604800) |
| `AUDIT_RESERVATION_TTL` | TTL de reservas por `DisId` en Redis (default 86400) |
| `AUDIT_WORKER_PERSISTENCE_REPLICAS` | Réplicas SQL globales (default 6); la cola limita a un activo por slot |
| `AUDIT_PERSISTENCE_JOB_SLOTS` | Slots 1..16 (default 2), fijados en Redis al primer uso; cambios afectan jobs nuevos |
| `AUDIT_ORCHESTRATION_JOB_SLOTS` / `AUDIT_EXTRACTION_JOB_SLOTS` / `AUDIT_POLICY_JOB_SLOTS` / `AUDIT_SEMANTIC_JOB_SLOTS` | Tareas simultáneas por job y etapa en `FairAuditTaskQueue` (1..96, default 1 = RR/cap1); `:active` guarda el contador de turnos por scope |
| `AUDIT_PERSISTENCE_QUEUE_TTL` | TTL de turnos, pendientes y deduplicación de persistencia (default 604800) |
| `AUDIT_FDV_TTL` | TTL de la FDV completa en Redis |
| `AUDIT_INTERNAL_API_BASE` | Base URL que los workers usan para la API interna (FDV/catalogos/adjuntos) |
| `PDF_MAX_PAGES` | Límite máximo de páginas PDF antes de rechazo preventivo `DOCUMENT_EXCEEDS_PAGE_LIMIT` (default `10`, rango `1-100`) |
| `PDF_RASTERIZER_TIMEOUT_SECONDS` | Timeout en segundos para rasterización de PDFs (default `60` en código, `120` en `.env.example`/producción) |
| `AUDIT_RESPONSE_IA_ENABLED` | Controla snapshots Gemini locales en `logs/responseIA` (`APP_ENV=development`); producción nunca persiste snapshots ni recibe esta variable |
| `AUDIT_VERSION_EXTRACTOR`, `AUDIT_VERSION_NORMALIZER`, `AUDIT_VERSION_RULES` | Versionado para trazabilidad en `AuditEvent` |

`GEMINI_MODEL` es el único selector de versión de modelo usado por el gateway. `GeminiConfig` conserva un fallback local si la variable falta, pero `GEMINI_EXTRACTION_*` y `GEMINI_SEMANTIC_*` son perfiles de generación del mismo modelo configurado; no implementan fallback ni redirección a otra versión Gemini.

## Flujo técnico

1. `POST /audit/single` valida `DisDetNro` → publica `audit_created` en `audit.inbox.priority` → retorna 202 con `audit_id`.
2. `DocumentAuditOrchestrator` consume `audit_created`, resuelve FDV, `audit-config`, catálogo y todos los adjuntos físicos. Ejecuta una sola reconciliación global mediante `DocumentAttachmentMatcher`: nombre exacto normalizado, ID corroborado y alias único. Cada `attachment_id` se usa como máximo una vez. Los matches publican `document_registered` con trazabilidad lógica/física; missing, ambiguous, no content y reused se registran como rechazados y publican `document_rejected` con `rejection_category=DOCUMENT_MAPPING`, sin descarga ni Gemini. La regla `Autorizacion=R` reutiliza ese mismo resultado y solo transforma ausencia real en el hallazgo sintético `AUT` existente.
3. `AttachmentDownloadWorker` consume `document_registered`, descarga el adjunto y lo almacena temporalmente en Redis con key lógica `audit:blob:*` (`RedisClient` aplica `REDIS_PREFIX`). Para BLOB exige `bytes === DATALENGTH`. Si el metadato precalculado del evento (`physical_attachment`) resulta obsoleto por migración `BLOB → URL` o cambio de `AdjDisDocUrl` (`SOURCE_EMPTY`/`SOURCE_NOT_FOUND`), `AttachmentDownloadService` refresca una sola vez la fila desde SQL antes de fallar. Publica `document_downloaded`; fuente ausente/vacía, transferencia parcial, SQL o Drive son fallos técnicos y se propagan, nunca publican `document_rejected`.
4. `DocumentExtractionWorker` consume `document_downloaded`, lee el BLOB desde Redis y evalúa su integridad estructural mediante `DocumentIntegrityValidator`. Es el único productor autorizado de rechazos de contenido: todo rechazo incluye `rejection_class=document_content`, origen exacto y razón de `DocumentRejectionReason`. Si es válido, calcula `document_hash`, arma prompt compacto, consulta cache; si no hay hit, invoca Gemini con Structured Outputs nativos (`responseSchema` y `responseMimeType: application/json`). Si Gemini lanza HTTP 400 por error de decodificación o archivo corrupto confirmado, emite el rechazo tipado. Si es exitoso, parsea, rehidrata los campos planos a la forma canónica y publica `document_extracted`.
5. `DocumentNormalizer` normaliza `fields`/`items`/`visual_checks` (fechas ISO, identidad documental, numéricos canónicos, evidencia visual estructurada, null para vacío) y emite `document_normalized` con `normalization_log` sin PII cruda.
6. `RulesEvaluationWorker` evalúa `document_normalized` contra FDV usando `DocumentPolicyEngine`; FDV y documento se resuelven primero como `ResolvedAuditValue`. Valida dos contratos cerrados sin fallback: contenido solo desde `DocumentExtractionWorker` y mapping solo desde `DocumentAuditOrchestrator`. Mapping genera hallazgo `MAP`, severidad alta, `RECHAZADO` e `integrity`, preservando `logical_doc_id` y candidatos. Cualquier evento legacy o `DOWNLOAD_ERROR` falla técnicamente. Espera `docs_done + docs_rejected >= docs_total`, guarda el outcome y lo encola en `AuditPersistenceQueue`.
7. `AuditPersistenceQueue` publica un turno activo por slot en `audit.persistence.priority` o `audit.persistence.batch`; fija la cantidad de slots por job en Redis y conserva scopes legacy. Sin job usa un scope por auditId. Réplicas limitan concurrencia global. `audit.persistence:{queue}:*` contiene claves de scheduling e índice operacional, no streams.
8. `AuditPersistenceWorker` aplica una barrera independiente contra `DOWNLOAD_ERROR` y contratos de rechazo inválidos, ejecuta la transacción dual idempotente sobre `AudDispEst` + `AdjuntosDispensacion` + `DispensacionDetalleServicio`, libera el turno y publica `audit_completed`.
9. SQL usa PDO fresco por operación y replay interno solo para lectura/escritura idempotente, con pausas de 1/5/30 segundos. Al agotar SQL o ante un fallo técnico tipado de descarga, `AuditEventConsumer` genera `dead_letter`, hace ACK y ejecuta el cierre terminal en la misma entrega; no espera `XAUTOCLAIM`.

### Resiliencia y Manejo de Errores Documentales (Pre-IA y Post-IA)

```mermaid
flowchart TD
    A[Descarga de Documento / BLOB] --> B[Nivel 1: DocumentIntegrityValidator]
    B -->|PDF sin %%EOF o Truncado| C[Rechazo Preventivo: CORRUPTED_DOCUMENT]
    B -->|PDF sin Páginas| D[Rechazo Preventivo: EMPTY_PDF_NO_PAGES]
    B -->|PDF con Password| E[Rechazo Preventivo: ENCRYPTED_DOCUMENT]
    B -->|Estructura Válida| R[Rasterizador: DocumentPdfRasterizer]
    R -->|Páginas > PDF_MAX_PAGES| E2[Rechazo Preventivo: DOCUMENT_EXCEEDS_PAGE_LIMIT]
    R -->|PDF rasterizado OK| F[Llamada a Google Gemini API - Structured Output]

    F -->|200 OK| G[document_extracted]
    F -->|400 Decode Error / Corrupt File| H[Nivel 2: DocumentExtractionWorker]
    H -->|Clasificación Determinista| I[Rechazo: GEMINI_DECODE_FAILURE]

    C --> J[Emitir document_rejected]
    D --> J
    E --> J
    E2 --> J
    I --> J
    J --> K[Incrementar docs_done 3/3]
    G --> K
    K --> L[RulesEvaluationWorker: Sellar Auditoría y Batch al 100%]
```

## Reglas de implementación (estrictas)

1. **IA sólo extrae**: Gemini nunca toma decisiones de negocio finales; la comparación y aplicación de **severidades dinámicas** (CRITICO, ALTA, MEDIA, BAJA, INFO) viven en `DocumentPolicyEngine` según el `audit-config`. Las señales de disconformidad tipológica (`document_conformity.matches_expected_type === false`) emiten hallazgo `TIP` con resultado `NO_CONCLUYENTE` y derivación a revisión humana, evitando rechazos definitivos automáticos basados en un único booleano de la IA.
2. **TipoCampo gobierna la comparación y TipoDato gobierna el valor** — fuente de verdad: columnas `TipoCampo` y `TipoDato` en `Discolnet.dbo.AudDispCampo`.
   - `TipoCampo=E` → `EXACT` (igualdad normalizada)
   - `TipoCampo=S` → `SEMANTIC` (umbral 0.82 para no-personas; tolerancia ortográfica Damerau-Levenshtein = 1 para `person_name`, `institution_name` y `text`; Gemini solo si `TipoDato=article_name` o `person_name`)
   - `TipoCampo=B` → `BUSINESS` (sumatoria de items + comparación numérica; solo `TipoDato=quantity`)
   - `TipoCampo=V` → `VISUAL` (vive en `visualChecks[]`; no usa `TipoDato`)
   - `TipoDato` permitido: `text`, `date`, `quantity`, `money`, `identity_doc_type`, `identity_doc_number`, `code`, `trace_token`, `person_name`, `institution_name`, `article_name`, `nit`, `auth_number`.
   Prohibido inferir `TipoDato` por nombre del campo. `AuditFieldValueType::fromInput()` debe recibir metadata explícita del `audit-config`. La ubicación `extract_fields` vs `extract_items` la define `DocumentExtractionContractBuilder` con reglas explícitas de dominio para evitar mezclar cabecera y líneas.
3. **[AUDIT-016] Subset matching para `CODE`**: Campos con `AuditFieldValueType::CODE` usan `evaluateSubsetField()`. Si el FDV tiene un código (ej. `S202`) y el documento lista múltiples (ej. `S202, S273, F432`), se evalúa como `COINCIDE` con `tipo_auditoria=exact`. Si la evidencia llega como `valor=null`, `valores=[...]` y `FOUND_IN_LIST`, `FieldValueResolver` debe usar `valores` como evidencia encontrada, no emitir `NO_ENCONTRADO`. `tokenizeCodeField()` separa por coma, punto y coma o barra; normaliza a mayúsculas. El hallazgo incluye `valueType=code` y `valoresDocumento` (array de tokens).
4. **[TRACE_TOKEN] Set-based matching para Trazabilidad**: Campos como `Lote` usan `TRACE_TOKEN`. FDV y documento se resuelven como sets desde `ResolvedAuditValue`; si ambos sets son iguales, es `COINCIDE`. Si el documento trae solo una parte de un FDV múltiple, es `NO_CONCLUYENTE` (evidencia parcial). Si trae un lote no registrado en FDV, es `VALOR_DISTINTO`. El hallazgo incluye `valoresFuenteVerdad` y `valoresDocumento`.
5. **[AUDIT-016 / SDD-TOL-001] Token-sort y tolerancia ortográfica controlada (`PERSON_NAME`, `INSTITUTION_NAME`, `TEXT`)**: Campos `PERSON_NAME` en modo semántico (`TipoCampo='S'`) evalúan primero `samePersonNameTokenSet()` (independiente del orden, con `normalizeText()` aplicando `strtoupper(stripAccents())` para preservar diacríticos y `ñ` en minúscula). Luego `allowsAlphabeticTypoTolerance('S')` aplica `TextNormalization::matchTokenSetWithMinorAlphabeticTypo()` (Damerau-Levenshtein = 1 sobre tokens `/^[A-Z]+$/`, `min(len) >= 5` multi-token / `>= 7` mono-token no-persona, bloqueo de flexión de género terminal `A`/`O` y sufijo `-A` con raíz `>= 4`, guarda de cardinalidad `<= 1` fuera de `PERSON_NAME`, y ancla obligatoria de `DocumentoPaciente` verificado para `NombrePaciente`). `PERSON_NAME` no usa el atajo asimétrico `similarity()`/`substring` y delega casos no resueltos a Capa 2 (`SemanticBatchContract::promptHash(SemanticMatchPurpose::PERSON)`), manteniendo aislada la caché `PRODUCT` (`promptHash(PRODUCT)`) y excluyendo siempre `ARTICLE_NAME` y campos `E`/`B`.
6. **[AUDIT-016] No data-loss en multi-item/lista divergente (CAT-1)**: Si `resolveDocumentValue()` encuentra múltiples items con valores distintos en un campo no sumable, o una evidencia escalar con varios candidatos `valores`, emite `NO_CONCLUYENTE` con `detalle: {ambiguous: true, valores: [...]}`. Un único candidato en `valores` se usa como escalar. Ya no se descarta silenciosamente el campo ni se convierte en `NO_ENCONTRADO` cuando existe evidencia.
7. **[AUDIT-016] Hallazgo canónico v1**: `buildDataFinding()` inyecta `valueType`; para `CODE` y `TRACE_TOKEN` agrega `valoresFuenteVerdad` y/o `valoresDocumento` cuando existen tokens/set evaluables. Las cantidades `TipoCampo=B` reportan `valorFuenteVerdad` y `valorDocumento` como sumatoria agregada de items. Si un hallazgo configurable falla y existe `codigoCampo`, el `detalle` se enriquece con el prefijo textual `-CODIGO- detalle`.
8. **Items y Reconciliación Multilote**: no derivar `items` desde `fields` y viceversa. `FdvItemAggregator` consolida previamente la FDV agrupando por campos no sumables (código de producto, lote, CUM, etc., sin importar si `tipoCampo` es `B`, `E` o `S`), calculando con precisión `$expectedItemsCount` para documentos consolidados (ej. autorizaciones multilote). Si el extractor detecta segmentación incompleta, emite el warning `ITEM_SEGMENTATION_INCOMPLETE` en el payload. Luego, `DocumentPolicyEngine` evalúa primero si la comparación cuantitativa directa resulta en `COINCIDE` (balance 100% satisfecho); de ser así emite `COINCIDE` con telemetría en `extraction_meta`. Si el balance no coincide (faltante real), fuerza `NO_CONCLUYENTE` a nivel de línea (`TipoCampo=B`) para evitar sumatorias parciales peligrosas.
9. **Prompt compacto de extracción**: Gemini no recibe valores esperados de FDV (`Campos de cabecera esperados`, `Campos de línea esperados`, diagnósticos, fechas, identidad, etc.). Solo recibe contexto estructural: documento objetivo, campos solicitados, separación identidad, ubicación `fields`/`items`, checks visuales y segmentación de filas cuando aplican. El schema puede usar descripciones configuradas del `audit-config` como `valor.description` y conserva las descripciones PHP solo como fallback; el system prompt personalizado se deduplica contra esas descripciones antes de calcular `prompt_context_hash`. En el schema Gemini, `valores` se declara como array de strings solo para `TRACE_TOKEN`; los campos `CODE` son escalares y se tokenizan en PHP; `DocumentNormalizer` reconstruye `valores` desde `valor` para escalares. Las pistas de artículo para documentos prescriptivos se permiten solo cuando `NombreArticulo` está en `items`, e incluyen directiva en `ExtractionPromptBuilder` para no truncar artículos combinados al primer componente e integrar especificaciones técnicas (talla, capacidad, calibre, dimensiones) o concentraciones completas desde columnas complementarias de la misma fila (`Observaciones`, `Indicaciones/Recomendaciones`) sin posología ni cantidad total.
10. **Comparación determinista y alcance cuantitativo/monetario**: umbrales `persona 0.85`, `artículo 0.82`, `texto 0.90`; numéricos/IDs/fechas con igualdad normalizada. En campos `quantity` (`CantidadEntregada`, `CantidadPrescrita`), `FieldValueResolver::filterItemsMatchingSourceTruthCodes()` toma dinámicamente los campos `tipoDato = 'code'` del contrato (`fields_config`) y acota las filas documentales cuando hay coincidencia en `FDV.items`; y en campos `MONEY` con valor `0` en FDV (`0`, `.00`, `0.00`), si el documento soporte omite el campo (`null`), se resuelve como `OMITIDO` (manteniendo `VALOR_DISTINTO` si el soporte cobra > 0).
11. **Cadena documental**: Fórmula → Autorización → Dispensa. El `audit-config` runtime no persiste `rol`; todo campo activo en `fields` se evalúa según `TipoCampo` y severidad.
12. **Entrega parcial** válida: `cantidad_entregada_total <= cantidad_autorizada` (o `cantidad_prescrita` si no hay autorización).
13. **Exclusiones documentales**: no documentar campos como "informativos" si el `audit-config` real no trae esa marca. Para omitir un campo de auditoría debe no estar activo en `fields`; `omitirSi` no está implementado en el runtime actual.
14. **Evolución limpia**: refactorización incremental para contratos activos; eliminar código reemplazado sin consumidores y seguir `clean-rebuild-policy` para migración y rollback.
15. **XACK solo tras éxito**: acknowledge después de publicar el evento siguiente o persistir resultado final.
16. **Errores técnicos de Gemini no son detalle funcional**: loguear el error, devolver `NO_CONCLUYENTE` limpio y no cachear fallos transitorios del fallback semántico.
17. **Métricas Gemini por tarea**: preservar `gemini_extraction`, `gemini_semantic` y `gemini_total` en `phase_timings`, incluyendo respuestas malformadas cuando Gemini entregue `usageMetadata`.
18. **Perfiles Gemini aislados**: `mediaResolution` solo se permite en perfil `extraction`; `semantic_match` debe ser text-only, con caché semántica versionada automáticamente por SHA-256 de la instrucción (`SemanticBatchContract::promptHash($purpose)`). Política de homologación `PRODUCT`: schema unificado `{pair_id, is_match, reasoning}`; para **medicamentos**, equivalencia estricta por principio activo y concentración (aceptando conversiones equivalentes de unidades y haciendo prevalecer la concentración porcentual explícita cuando el documento añade descripciones redundantes de peso/volumen de envase como `2%` + `2 G / 30 Ml-tubo`), ignorando presentación, forma farmacéutica, posología, vía de administración, marca y empaque; para **dispositivos médicos e insumos** sin principio activo (tiras de glucometría, lancetas, jeringas, etc.), equivalencia por tipo de producto y especificación técnica (capacidad, dimensiones, calibre o talla), ignorando marca comercial o modelo del equipo cuando aparezca solo en uno de los lados y rechazando solo cuando ambos lados especifican marcas o modelos distintos; `DocumentPolicyEngine` omite `document_context` en candidatos `PRODUCT` para compartir caché Redis entre pacientes y lo conserva únicamente en `PERSON`; cualquier diferencia real o falta de evidencia técnica resuelve conservadoramente (`is_match=false` → `INCONCLUSIVE`). En PHP, `article_name` (set y escalar) no aplica atajos difusos (`tokenSortedJaccard` ni `similarity() >= umbral`) para evitar colisiones clínicas (`GLARGINA` vs `GLULISINA`, `50MG` vs `100MG`); solo resuelve localmente por coincidencia léxica estricta tras `normalizeArticleName()` (`===`, `sameTokenSet()`, o subcadena no residual) y escala lo demás a Gemini; Fase 3 agrupa candidatos restantes desde Ola 2 (`SemanticEvaluationStore::waves()`), ordena con `TextNormalization::articleRankingScore()` (ponderando cobertura sobre tokens FDV + Jaccard, compactando `<número><unidad>` incluido `CC`, limpiando conteos de embalaje `C*<n>` y normalizando plural `-S`) y reporta el motivo del candidato con mayor puntaje léxico.
19. **Visuales calculables**: `VigenciaEntrega` no se cierra como booleano en `DocumentPolicyEngine`; Gemini extrae `valor`, `unidad` y `fecha_base`, `DocumentNormalizer` los canoniza y `RulesEvaluationWorker` calcula `FechaEntrega <= fecha_base + valor`. Si falta evidencia suficiente en un visual activo, el resultado agregado es `NO_CONCLUYENTE`.
20. **Identidad canónica E2E**: `DisId` de auditoría debe cumplir `vw_discolnet_dispensas.DisId == AudDispEst.FacSec` (columna legacy). `DisDetNro`/`Dispensa` se persiste como `AudDispEst.FacNro`, que es la PK operativa de resultados; `AuditResultPersistenceModel` hace el upsert serializable y `AuditStatusModel` consulta detalle y timings por `FacNro`. Ver `plans/audit-identity-contract.md`.
21. **Persistencia justa y atómica**: un evento SQL activo por slot, default dos slots fijados por job; nunca separar resumen, hallazgos y trazabilidad en transacciones distintas.
22. **Sin bypass de scheduling**: está prohibido publicar `rules_evaluated` mediante `AuditEventPublisher`; usar siempre `AuditPersistenceQueue`.
23. **Fallo técnico no es rechazo documental**: PDO, SQL Server, Drive, fuente ausente/vacía durante descarga y transferencia parcial deben propagarse como excepciones técnicas. Está prohibido emitir `DOWNLOAD_ERROR`, `document_rejected` o un hallazgo funcional desde descarga. La ausencia o falta de contenido detectada durante la reconciliación de metadata sí pertenece a `DOCUMENT_MAPPING` y ocurre antes de encolar descarga.
24. **Productores segregados y defensa en profundidad**: `DocumentAuditOrchestrator` solo publica rechazos `DOCUMENT_MAPPING`; `DocumentExtractionWorker` solo publica rechazos `document_content`. `RulesEvaluationWorker` valida categoría/clase, origen y allowlist, y `AuditPersistenceWorker` repite la barrera antes de SQL.
25. **Reconciliación cerrada 1:1**: no seleccionar el primer candidato ni reutilizar un `attachment_id`. La única API del matcher es `matchAll()` y las únicas estrategias válidas son `exact_name`, `validated_id` y `unique_alias`.
26. **Backlog de alto volumen**: el TTL de BLOB no decide la validez del trabajo. Recuperar desde origen y verificar hash; liberar caché después de publicar el efecto. Actualizar extractores antes que downloaders. Leer BLOBs históricos sigue siendo un contrato activo.
    Reentrega con extracción persistida y mismos hashes de documento/contrato/prompt
    republica el resultado sin descargar ni invocar Gemini; conservar métricas originales.
27. **Retención segura**: inbox/documents/batch conservan entradas necesarias por cualquier grupo (last-delivered-id y PEL). `AUDIT_STREAM_MAXLEN` es una meta; poda MINID acotada a 1000 entradas por publicación. DLQ requiere archivo/verificación antes de borrado manual.
    No podar antes de crear todos los grupos obligatorios del stream; incluir
    también consumidores adicionales en el mínimo de retención.
28. **Consumidores selectivos**: cada implementador declara `eventTypes()`; ACK de eventos ajenos sin recibos, HTTP ni telemetría de ejecución. Los terminales se omiten después de recuperar cierres DLQ; persistencia conserva recuperación de slots.
29. **Reproceso real**: `/audit/dlq/reprocess` crea una nueva raíz independiente idempotente por auditoría fallida, sin reabrir contadores. Estado activo, exitoso o ausente produce 409. `rules_evaluated` se reconstruye desde raíz y llega al scheduler habitual.

## Aplicabilidad condicional por servicio (`AplicaServicio`)

### Vigencia de entrega por cliente

`DocumentAuditOrchestrator` copia `auditConfig.diasVigencia` a `dias_vigencia`
del estado Redis. Conserva null y evita otra consulta desde policy.
`DeliveryValidityEvaluator` prioriza evidencia visual completa, luego entero
positivo configurado y finalmente 60 días. Usa el enum interno
`DeliveryValiditySource` para distinguir el origen en `detalle`; no serializa
el enum ni cambia la firma pública `evaluate(array, array)`.


El sistema soporta aplicabilidad condicional declarativa por modalidad de servicio (`AplicaServicio`: `TODOS`, `POS`, `MIPRES`, etc.):
- `DocumentAuditOrchestrator::resolveServiceType()` extrae dinámicamente la clave canónica `'Tipo'` de los ítems de la Fuente de Verdad (`$fuenteVerdad['items']`).
- Al armar `configuredDocuments`, `DocumentAuditOrchestrator` filtra en memoria los `fields` y `visualChecks` según el servicio resuelto (`$aplica === 'TODOS' || $serviceType === 'TODOS' || $aplica === $serviceType`).
- Los campos o checks visuales no aplicables (por ejemplo `FirmaPrescriptor` con `AplicaServicio = 'POS'` en una entrega con `Tipo = 'MIPRES'`) se eliminan en PHP antes de compilar el contrato de Gemini (`DocumentExtractionContractBuilder`), ahorrando tokens y previniendo falsos rechazos en prescripciones electrónicas.
- `AuditConfigModel::getConfig()` retorna `aplicaServicio` en cada campo y check visual; `AuditConfigController::sanitizeFields()` lo valida y `AuditConfigModel::replaceFields()` lo persiste en `Discolnet.dbo.AudDispCampo`.

Implicación operativa:
- Si un campo tiene `AplicaServicio = 'TODOS'`, se audita siempre en cualquier tipo de entrega.
- Si un campo tiene `AplicaServicio = 'POS'`, solo se audita cuando `items[].Tipo === 'POS'`.
- Si un campo tiene `AplicaServicio = 'MIPRES'`, solo se audita cuando `items[].Tipo === 'MIPRES'`.
- `OMITIDO` puede aparecer adicionalmente por condiciones internas del engine cuando hay ausencia simultánea de valor FDV y valor documental auditable.

## Agregación de items en reglas `B`

Para `TipoCampo = B`, `DocumentPolicyEngine` **suma los items de la FDV** antes de comparar contra `valorDocumento`. Caso real `T38250701547` (NitSec 2426): la FDV tiene 2 items con `CantidadEntregada = 20` y `30`; el hallazgo persistido reporta `valorFuenteVerdad: "50"`, `valorDocumento: "50"`, `tipo_auditoria: "business"`, `resultado: COINCIDE`. Implicación: nunca documentar reglas `B` como "campo a campo" — son agregadas a nivel documento.

## Contrato real de hallazgo (v1 — AUDIT-016)

Forma canónica del objeto en `AudDispEst.Hallazgos[*]`:

```json
{
  "severidad":          "alta|media|baja",
  "campo":              "<nombre>",
  "documento":          "DISPENSA|AUTORIZACION|FORMULA MEDICA|...",
  "valorDocumento":     "<valor extraído por Gemini>",
  "valorFuenteVerdad":  "<valor de la FDV>",
  "resultado":          "COINCIDE|VALOR_DISTINTO|NO_ENCONTRADO|OMITIDO|NO_CONCLUYENTE|RECHAZADO",
  "detalle":            "<string|null>",
  "tipo_auditoria":     "exact|semantic|business|visual|integrity",
  "valueType":          "text|date|quantity|money|identity_doc_type|identity_doc_number|code|trace_token|person_name|institution_name|article_name",
  "valoresFuenteVerdad":["5D03364","5G00989"],    // opcional para CODE/TRACE_TOKEN
  "valoresDocumento":   ["5D03364","5G00989"]     // opcional para CODE/TRACE_TOKEN
}
```

> [!NOTE]
> `valueType`, `valoresFuenteVerdad` y `valoresDocumento` son campos v1 inyectados por `buildDataFinding()`. `valueType` debe salir del `TipoDato` explícito del `audit-config`, no del nombre del campo.
> Para resultados fallidos (`VALOR_DISTINTO`, `NO_ENCONTRADO`, `NO_CONCLUYENTE` y `RECHAZADO` cuando haya código disponible), el `detalle` inicia con el prefijo textual `-<codigoCampo>- ` tomado de `AudDispCampo.CodigoCampo`; no se agrega una propiedad pública separada.

El contrato runtime actual no incluye `rol` en hallazgos. Visual checks booleanos emiten un objeto similar, sin `valueType`; los visuales calculables como `VigenciaEntrega` emiten `tipo_auditoria: "visual"` desde la agregación de reglas.

## Nota Gemini 3.x — thinking tokens

En Gemini 3.x los thinking tokens pueden superar **4×** los output tokens (caso `T38250701547`: 5 594 thinking vs 1 177 output en extracción). Considerar al ajustar `GEMINI_*_MAX_OUTPUT_TOKENS` y `GEMINI_*_THINKING_BUDGET` para no truncar respuestas válidas.

## Anti-patterns ⚠️

1. **No** consultar vistas SQL directamente desde workers para FDV/adjuntos — usar `AuditDataService` y `AttachmentDownloadService`.
2. **No** incluir base64, binarios o credenciales en el payload de eventos (solo en claves de estado Redis).
3. **No** inyectar valores FDV esperados en el prompt de extracción; Gemini extrae evidencia visible y PHP compara.
4. **No** fabricar `items` desde `fields` en normalizador o policy.
5. **No** borrar mensajes de streams; dejar ack/retry/DLQ hacer su trabajo.
6. **No** mezclar dos responsabilidades en un worker: cada etapa publica exactamente un evento siguiente.

## Ejemplos

### Validar contrato `POST /audit/single`
```bash
curl -X POST http://localhost:8080/audit/single \
  -H "Content-Type: application/json" \
  -d '{"disDetNro":"T38250701547"}'
# Respuesta esperada: 202 { "data": { "audit_id": "...", "status": "pending", ... } }
```

### Golden case (validación humana obligatoria)
```powershell
Invoke-RestMethod -Uri "http://localhost:8080/audit/single" `
  -Method POST -ContentType "application/json" `
  -Body '{"disDetNro":"T38250701547"}' | ConvertTo-Json -Depth 20
```
Resultado esperado: `EstadoDetallado: "manual_review"`, 34 coincidencias, 1 discrepancia (NO_ENCONTRADO `CodigoDiagnostico` en FORMULA MEDICA), 1 NO_CONCLUYENTE (`NombreArticulo` por homologación de artículo).

### Levantar los workers localmente
```bash
php bin/audit-worker.php orchestrator &
php bin/audit-worker.php downloader &
php bin/audit-worker.php extraction &
php bin/audit-worker.php normalizer &
php bin/audit-worker.php policy &
php bin/audit-worker.php persistence &
```

### Listar DLQ
```bash
curl -H "X-API-KEY: $MCP_WEBHOOK_SECRET" "http://localhost:8080/audit/dlq?limit=20"
```

## Checklist rápido

1. `POST /audit/single` responde 202 con `audit_id`.
2. `POST /audit/async` responde 202 con `job_id`.
3. Workers procesan el flujo completo para `T38250701547` (cliente 2426).
4. Búsqueda de nombres legacy de cola y llamadas Redis list (`LPUSH`/`BRPOP`) sin coincidencias; tampoco debe existir orquestador monolítico anterior en `app/Services/Audit/`.
5. `audit.dlq` recibe `dead_letter` al agotar reintentos.
6. Persistencia final transaccional en `AudDispEst` + `AdjuntosDispensacion` + `DispensacionDetalleServicio`.
7. PHPUnit completo verde antes de merge; suite organizada bajo `tests/`.
8. `php vendor/bin/phpunit tests/Services/Audit/GoldenSetReplayTest.php --no-coverage` valida los fixtures golden.
9. Hallazgos de tipo `CODE`/`TRACE_TOKEN` incluyen `valueType` y arrays de valores FDV/documento cuando aplican.
10. Multi-item divergente emite `NO_CONCLUYENTE` con `ambiguous=true`, no silencio.

## ⚠️ Auto-Sync (OBLIGATORIO post-implementación)

Después de cualquier cambio en el pipeline event-driven:

1. Verificar que los archivos listados en "Archivos clave" existan.
2. Confirmar que streams y consumer groups siguen alineados con `AuditEventPublisher` y `AuditEventConsumer`.
3. Ejecutar `audfact-docs-sync` como segunda capa.


> [!CAUTION]
> Dejar la skill desactualizada genera drift que confunde a agentes futuros.

## Referencias

- Sprint checkpoints: `plans/checkpoints/`
- Skill asociada para modelos SQL: `audfact-sqlsrv-models`
- Mapeo TipoCampo → tipo de comparación: `app/Services/Audit/AuditComparisonType.php`
- TipoDato explícito y reglas de compatibilidad TipoCampo/TipoDato: `app/Services/Audit/AuditFieldValueType.php`
- Casos de validación E2E: `plans/changelog.md` (entradas DOCS-SYNC y AUDIT-014/015)
