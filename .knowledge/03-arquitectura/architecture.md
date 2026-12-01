# 03 — Arquitectura del Sistema (`AudFact`)

> **Fecha de levantamiento:** 2026-11-30  
> **Fuentes verificadas en código:** `public/index.php`, `app/Routes/web.php`, `core/*`, `bin/audit-worker.php`, `bin/audit-execution-maintenance.php`, `app/Services/Audit/Pipeline/*`, `frontend/app/api/backend/[[...path]]/route.ts`, `docker-compose.yml`

---

## 1. Guía y Control de la Etapa 03

### Objetivo
Comprender el diseño arquitectónico integral de **AudFact**: topología de contenedores, separación interna por capas, protocolo asíncrono durable v2 sobre Redis Streams con aislamiento de carriles VIP/Batch, mecanismos de idempotencia/resiliencia y desacoplamiento entre el motor determinista de reglas en PHP y las llamadas remotas a Google Gemini.

### Actividades Realizadas
- [x] **Contrastar documentación histórica (`plans/architecture.md`, `plans/architecture-decisions.md`) contra código vivo:** Identificados y corregidos desfases documentales menores (inclusión de `AuditCostController` y `AuditCostModel` para completar 13 controladores y 9 modelos; verificación de que `Core\AuthMiddleware` ya existe y protege `/audit/dlq*`, quedando pendiente únicamente la autenticación de usuario final en rutas operativas; confirmación de los 10 servicios de workers + mantenimiento en `docker-compose.yml`).
- [x] **Trazar el ciclo de vida HTTP síncrono:** Verificado el flujo `Nginx` → `public/index.php` (headers de seguridad, `.env`, exception handler, CORS, `RateLimit`, registro de `AuthMiddleware`) → `Core\Router` → `Controller` → `Model`/`Service` → `Core\Response`.
- [x] **Mapear la topología del pipeline durable v2:** Verificados en `AuditEventPublisher`, `AuditTaskStage`, `AuditExecutionConfig`, `bin/audit-worker.php` y `bin/audit-execution-maintenance.php` los streams, grupos de consumidores, carriles `priority`/`batch` y etapas gobernadas por `FairAuditTaskQueue`.
- [x] **Catalogar mecanismos de resiliencia e idempotencia:** Confirmados en código `WORK_STREAM_LUA` (poda segura respetando `XPENDING`), `DEAD_LETTER_LUA`, `AuditDocumentPrefetchGate` (90/70), `GeminiQuotaBudget`, `GeminiResponseGuard`, `AuditPersistenceQueue` y `SqlServerConnectionExecutor`.
- [x] **Analizar fronteras Frontend BFF y MCP:** Verificado el proxy streaming Node.js en `frontend/app/api/backend/[[...path]]/route.ts` y el adaptador JSON-RPC 2.0 en `app/wrap/`.
- [x] **Consolidar el catálogo de ADRs:** Documentadas las 12 decisiones arquitectónicas estructurales en `architecture-decisions.md`.

### Herramientas Utilizadas
- Inspección directa de entrypoints (`public/index.php`, `bin/*.php`), clases de infraestructura (`core/*`) y pipeline (`app/Services/Audit/Pipeline/*`).
- Revisión de topología declarativa en `docker-compose.yml` y rutas en `app/Routes/web.php`.

### Criterio de Finalización Cumplido
- Diagramas de contenedores y flujos alineados al protocolo único activo (`AuditExecutionConfig::VERSION = 2`).
- Preguntas clave 1 a 5 respondidas en este documento y pregunta 6 desarrollada a profundidad en `architecture-decisions.md`.

---

## 2. Estilo Arquitectónico y Vista de Contenedores (Pregunta 1)

AudFact implementa una arquitectura híbrida **Monolito Modular API REST + Pipeline Event-Driven Asíncrono Durable (v2)** desplegada en contenedores inmutables (*Zero-Source*), con un **Backend-For-Frontend (BFF) Proxy** en Next.js.

```mermaid
flowchart TB
    User["👤 Auditor / Operador<br/>(Navegador Web)"]
    Agent["🤖 Asistente IA Externo<br/>(Cliente MCP)"]

    subgraph DockerHost["Servidor Docker (Local / Producción LAN 172.16.0.3)"]
        FE["Frontend Next.js 15 (BFF)<br/>:3000 -> Host :3100<br/>Proxy /api/backend/*"]
        Nginx["Nginx 1.25 (least_conn)<br/>:80 -> Host :8080<br/>Assets estáticos + Reverse Proxy"]
        FPM["Pool PHP 8.2-FPM (×5 réplicas)<br/>:9000 FastCGI<br/>API REST + SSE + MCP"]
        Docs["Portal Docusaurus<br/>(perfil docs, audfact-docs)"]
        Redis[("Redis 7 (AOF always, noeviction)<br/>Streams + Scripts Lua + Cachés")]

        subgraph Workers["Clúster de Workers CLI (bin/audit-worker.php)"]
            WBatch["worker-batch (×4)"]
            WOrch["worker-orchestrator (×12)"]
            WDl["worker-downloader<br/>VIP (×4) | Batch (×16)"]
            WExt["worker-extraction<br/>VIP (×6) | Batch (×36)"]
            WNorm["worker-normalizer (×4)"]
            WPol["worker-policy (×12)"]
            WSem["worker-semantic<br/>VIP (×3) | Batch (×12)"]
            WPer["worker-persistence (×16)"]
            WMaint["worker-execution-maintenance (×1)<br/>(bin/audit-execution-maintenance.php)"]
        end
    end

    SQL[("Microsoft SQL Server (Discolnet)<br/>Conexión 'db2' (Lectura)<br/>Conexión 'default' (Escritura / Post-Write)")]
    Gemini["☁️ Google Gemini API<br/>(Structured Outputs Multimodal)"]
    Drive["☁️ Google Drive API v3<br/>(OAuth2 JWT Service Account)"]
    TRM["☁️ APIs TRM Colombia<br/>(Datos Abiertos Socrata / DólarAPI)"]

    User -->|HTTPS / HTTP| FE
    FE -->|HTTP interno /api/backend/*| Nginx
    Agent -->|POST /app/wrap/webhook.php| Nginx
    Nginx -->|FastCGI :9000| FPM
    Nginx -.->|/docs/| Docs
    FPM <-->|Streams, Estado, Caché, RateLimit| Redis
    FPM <-->|PDO sqlsrv| SQL
    FPM -->|Loopback HTTP MCP| Nginx

    Workers <-->|XREADGROUP + Lua EVAL| Redis
    WBatch & WOrch & WDl & WPer <-->|PDO sqlsrv fresco| SQL
    WDl & WExt -->|Descarga / Recovery| Drive
    WExt & WSem -->|HTTPS generateContent| Gemini
    WPer -->|Consulta TRM con caché 24h| TRM
```

---

## 3. Organización Interna por Capas y Límites de Responsabilidad (Pregunta 2)

El código aplica una separación estricta en 5 capas unidireccionales donde la lógica de negocio nunca depende del transporte HTTP:

| Capa | Ubicación | Responsabilidad Exclusiva | Límites y Reglas |
| --- | --- | --- | --- |
| **1. Presentación y Proxy BFF** | `frontend/` | UI *Mesa de evidencia*, estado de vista, caché React Query, consumo SSE y reenvío transparente `/api/backend/*` (`route.ts` con `duplex: "half"`, `cache: "no-store"`, limpieza de headers *hop-by-hop*). | Prohibido embeber `localhost:8080`, secretos o duplicar reglas de validación clínica del backend. |
| **2. Bootstrap y Transporte HTTP** | `public/index.php`, `core/{Router,Route,Middleware,AuthMiddleware,RateLimit,Response}` | Cabeceras de seguridad (`nosniff`, `DENY`), CORS por entorno, rate limiting por IP, autenticación `X-API-KEY`/`Bearer`, routing dinámico y serialización JSON sin `exit()` prematuro. | No contiene consultas SQL ni lógica de auditoría; traduce `HttpResponseException` y errores no controlados. |
| **3. Controladores REST (13)** | `app/Controllers/*`, `app/Routes/web.php` | Sanitización y validación de entrada (`Core\Validator`), invocación a servicios/modelos y formateo HTTP (`200`, `202`, `400`, `404`, `409`, `429`, `503`). | Un controlador por recurso REST; las operaciones pesadas (`/audit/single`, `/audit/async`) solo validan admisión, encolan en Redis y responden `202 Accepted`. |
| **4. Dominio y Pipeline Asíncrono** | `app/Services/Audit/*`, `app/Services/Finance/*`, `app/Services/GoogleDrive*`, `bin/*` | Orquestación documental, contratos de extracción/semántica Gemini, normalización, motor determinista de reglas (`DocumentPolicyEngine`), planificación justa de tareas v2, cálculo de vigencias, duplicados y costos TRM. | Los evaluadores de reglas (`DocumentPolicyEngine`, `DeliveryValidityEvaluator`, `VisualCheckEvaluator`) son deterministas en PHP puro y no abren sockets HTTP ni conexiones SQL directas. |
| **5. Acceso a Datos e Infraestructura** | `app/Models/*` (9 modelos), `core/{Database,SqlServerConnectionExecutor,RedisClient,Cache,Logger}` | Consultas T-SQL parametrizadas (`PDO::prepare`), lectura streaming de BLOBs, escritura transaccional de auditorías/costos y operaciones atómicas Redis/Lua. | Los modelos heredan `Model.php` y ejecutan callbacks `read()`, `idempotentWrite()` o `nonReplayableWrite()` con PDO efímero sin retener conexiones abiertas entre eventos. |

> **Frontera MCP (`app/wrap/`):** El servidor JSON-RPC 2.0 (`MCPServer.php`) vive aislado del dominio; sus 4 tools consumen la API REST interna a través de `ApiClient.php`, reutilizando exactamente las mismas validaciones y contratos.

---

## 4. Protocolo de Ejecución Durable v2 sobre Redis Streams (Pregunta 3)

`AuditExecutionConfig::VERSION = 2` es el único protocolo soportado en runtime. Combina **aislamiento físico de carriles**, **grupos de consumidores en Redis Streams** y un **planificador justo durable (`FairAuditTaskQueue`)**.

### 4.1 Flujo Secuencial de Etapas y Eventos

```mermaid
flowchart LR
    API["POST /audit/single (VIP)<br/>POST /audit/async (Batch)<br/>schedule-daily-batches.php"]
    BatchW["1. BatchRequestedWorker<br/>(batch)"]
    Orch["2. DocumentAuditOrchestrator<br/>(orchestrator) [FairQueue]"]
    Dl["3. AttachmentDownloadWorker<br/>(downloader VIP/Batch)"]
    Ext["4. DocumentExtractionWorker<br/>(extraction VIP/Batch) [FairQueue + Gemini]"]
    Norm["5. DocumentNormalizer<br/>(normalizer)"]
    Pol["6. RulesEvaluationWorker<br/>(policy) [FairQueue, PHP puro]"]
    Sem["6b. SemanticEvaluationWorker<br/>(semantic VIP/Batch) [FairQueue + Gemini]"]
    PersQ["AuditPersistenceQueue<br/>(Slots estables por job)"]
    PersW["7. AuditPersistenceWorker<br/>(persistence -> SQL Server)"]

    API -->|batch_requested| BatchW
    BatchW -->|audit_created| Orch
    API -->|audit_created| Orch
    Orch -->|document_registered| Dl
    Orch -->|document_rejected MAP| Pol
    Dl -->|document_downloaded| Ext
    Ext -->|document_extracted| Norm
    Ext -->|document_rejected CONTENT| Pol
    Norm -->|document_normalized| Pol
    Pol <-->|semantic_requested /<br/>semantic_resolved (olas)| Sem
    Pol -->|rules_evaluated| PersQ
    PersQ -->|turno por slot| PersW
```

### 4.2 Mapa Verificado de Streams y Consumer Groups (`AuditEventPublisher`)

| Stream Redis (con prefijo `audfact:`) | Carril | Productor(es) | Grupo(s) Consumidor(es) | Eventos Transportados |
| --- | --- | --- | --- | --- |
| `audit.batch.inbox` | Batch | `AuditController::async`, `schedule-daily-batches.php` | `batch-workers` | `batch_requested` |
| `audit.inbox.priority` / `audit.inbox.batch` | VIP / Batch | `AuditController::single`, `BatchRequestedWorker` | `orchestrator` | `audit_created`, `batch_created` |
| `audit.documents.priority` / `audit.documents.batch` | VIP / Batch | `Orchestrator`, `Downloader`, `Extractor`, `Normalizer`, `SemanticWorker` | `downloaders`, `extractors`, `normalizers`, `policy` | `document_registered`, `document_downloaded`, `document_extracted`, `document_rejected`, `document_normalized`, `semantic_resolved` |
| `audit.semantic.priority` / `audit.semantic.batch` | VIP / Batch | `RulesEvaluationWorker` (`SemanticEvaluationStore`) | `semantic` | `semantic_requested` |
| `audit.persistence.priority` / `audit.persistence.batch` | VIP / Batch | `AuditPersistenceQueue` (exclusivo) | `persistence` | `rules_evaluated` |
| `audit.results.priority` / `audit.results.batch` | VIP / Batch | `AuditPersistenceWorker`, `AuditEventConsumer` | Consumidores terminales / estado | `audit_completed`, `audit_failed`, `batch_completed`, `batch_completed_with_errors` |
| `audit.telemetry` | Transversal | `TelemetryPublisher` (todos los workers) | `AuditFlowController` (SSE) | Eventos de telemetría de fase en vivo |
| `audit.dlq` | Transversal | `AuditEventConsumer` (vía `DEAD_LETTER_LUA`) | `AuditDlqController` | `dead_letter` |

### 4.3 Aislamiento de Carriles, Planificación Justa y Mantenimiento Durable
1. **Propagación inmutable de carril (`AuditEvent::followUp`):** El carril VIP se determina explícitamente por `payload.source === 'single'` o `payload.is_priority === true` (nunca infiriéndolo de `job_id`). Cada evento hijo hereda esa marca de enrutamiento de principio a fin. Los servicios críticos (`downloader`, `extraction`, `semantic`) tienen pools de contenedores dedicados `--priority-only` y `--batch-only` para evitar bloqueo de cabeza de línea (*Head-of-Line Blocking*) cuando entra un lote de 5,000 facturas.
2. **Cuatro etapas gobernadas por `FairAuditTaskQueue` (`AuditTaskStage`):** `orchestration`, `extraction`, `policy` y `semantic` convierten los mensajes entrantes en **tareas durables** en Redis con orden **FIFO dentro de cada job** y **Round-Robin entre jobs activos** (`AUDIT_<STAGE>_JOB_SLOTS = 1` por defecto = contrato `cap=1`). Un job masivo de una EPS no puede monopolizar los workers frente al job de otra EPS.
3. **Leases, Fences y Receipts:** Cada ejecución adquiere un lease (`LEASE_MS = 600,000 ms`, `DEADLINE_MS = 450,000 ms`) con token monotónico (*fencing token*). Al confirmar (`AuditTaskCommitter`), un script Lua valida el fence para impedir que un worker lento o zombi sobrescriba resultados ya reasignados, y registra un *receipt* idempotente.
4. **Demonio `worker-execution-maintenance` (`bin/audit-execution-maintenance.php`):** Proceso independiente (`tick` cada 100 ms) separado del I/O HTTP que renueva `audit:execution:heartbeat` (TTL `30 s`), publica el *outbox* transaccional pendiente, repara leases expirados y jobs estancados, ejecuta recolección de basura (*GC*) paginada con presupuesto estricto de tiempo/memoria y expone controles operativos seguros (`pause`, `observe`, `resume`, `durability-check`).

---

## 5. Idempotencia, Backpressure y Tolerancia a Fallos (Pregunta 4)

| Mecanismo | Componente | Garantía Arquitectónica |
| --- | --- | --- |
| **Idempotencia de Admisión y Reserva** | `AuditController::async`, `BatchJobStore` | Exige cabecera `X-Idempotency-Key` (reintentos dentro del TTL devuelven `409` con el job existente) y reserva atómica por llave canónica `DisId` en Redis para impedir auditorías duplicadas concurrentes. |
| **Control de Admisión y Backpressure VIP** | `AuditAdmissionGuard`, `AuditController::single` | Verifica protocolo v2 activo, `heartbeat` vigente (`<= 30 s`) y cola bajo `maxQueued` (`20,000`); si falla responde `503 Retry-After: 5`. Si la espera VIP supera `AUDIT_PRIORITY_ADMISSION_MAX_WAIT_MS`, responde `429 Retry-After: 60`. |
| **Compuerta de Memoria Documental (90/70)** | `AuditDocumentCache` + `AuditDocumentPrefetchGate` | Acota BLOBs en Redis (default `256 MiB` / `1024` entradas, reservando `25%` para VIP). Pausa lecturas nuevas en `downloader` al 90% y reanuda al 70% mientras `extraction` drena y libera bytes tras extraer. Si un BLOB expira antes de extraerse, `AuditDocumentInput` lo re-descarga desde origen validando el mismo `SHA-256`. |
| **Poda Segura de Streams Multi-Grupo** | `AuditEventPublisher::WORK_STREAM_LUA` | Calcula en Lua la frontera mínima entre `last-delivered-id` y el menor ID en `XPENDING` de **todos** los grupos de `WORK_GROUPS` antes de ejecutar `XTRIM MINID ~`: ningún consumer group pierde mensajes pendientes. |
| **Presupuesto Global y Guardias Gemini** | `GeminiQuotaBudget`, `GeminiGateway`, `GeminiResponseGuard` | Coordina `countTokens` y `generateContent` entre todos los workers (RPM, TPM, RPD y `max_inflight`), abre circuit breaker ante fallas sostenidas y clasifica bloqueos/truncamientos (`non-STOP`) como cierres técnicos sin fabricar hallazgos clínicos falsos; conserva artefactos de respuesta antes del commit para no repetir gasto HTTP si falla el commit local. |
| **Concurrencia SQL Acotada y Reintentos Seguros** | `AuditPersistenceQueue` + `SqlServerConnectionExecutor` | Limita escrituras simultáneas por job mediante slots fijos (default `2`/`6`), usa conexión PDO fresca por operación con retry `1/5/30 s` solo en `READ` e `IDEMPOTENT_WRITE`, y dirige lecturas de `AuditStatusModel` a `default` para consistencia inmediata post-escritura (*read-your-writes*). |
| **Separación Fallo Técnico vs Decisión Clínica + DLQ** | `AuditEventConsumer`, `AuditDlqController` | Errores de red, SQL, Drive o truncamiento BLOB (`bytes !== DATALENGTH`) jamás generan un rechazo documental clínico: tras `AUDIT_EVENT_MAX_RETRIES` (`3`), pasan atómicamente a `audit.dlq` (`DEAD_LETTER_LUA`). El reproceso administrativo crea una ejecución nueva idempotente enlazada al intento fallido sin corromper métricas históricas. |

---

## 6. Desacoplamiento entre Reglas PHP e IA Remota (Pregunta 5)

Una invariante central de la arquitectura v2 es que **`RulesEvaluationWorker` (`policy`) jamás realiza llamadas HTTP** y **la respuesta remota de Gemini nunca decide por sí sola la auditoría**:

1. **Filtro temprano de mapeo (`DocumentAuditOrchestrator`):** Reconcilia globalmente 1:1 documentos requeridos contra adjuntos físicos (`DocumentAttachmentMatcher` en 3 pasadas: nombre normalizado, ID corroborado, alias único). Si falta un soporte, es ambiguo o está vacío, emite `document_rejected` (`category=DOCUMENT_MAPPING`) directo a `policy` ahorrando el 100% del costo de descarga y Gemini.
2. **Extracción acotada a hechos visibles (`DocumentExtractionWorker`):** Gemini recibe esquemas JSON cerrados (`responseSchema`) generados desde `audit-config` para transcribir campos, ítems y checks visuales, o declarar no-conformidad tipológica. Es el único productor autorizado de `document_rejected` por contenido, validado contra la allowlist `DocumentRejectionReason`.
3. **Evaluación pura en memoria y arbitraje semántico en dos fases (`DocumentPolicyEngine` ↔ `SemanticEvaluationWorker`):**
   - Cuando `RulesEvaluationWorker` evalúa un documento normalizado, ejecuta primero `DocumentPolicyEngine` con un recolector en memoria (`SemanticCandidateCollector`): las reglas exactas (`E`), de negocio (`B` como sumatorias de cantidades y vigencias), visuales (`V`) y coincidencias léxicas se resuelven instantáneamente en PHP.
   - Si algún campo `article_name` o `person_name` requiere desempate semántico IA y no está en caché Redis (`semantic:match:v6:*`), `SemanticEvaluationStore` persiste el plan durable y publica `semantic_requested` hacia `worker-semantic-*`, liberando de inmediato al worker de `policy`.
   - `SemanticEvaluationWorker` ejecuta el lote mediante `SemanticBatchContract` (schema unificado `{pair_id, is_match, reasoning}`, validación estricta de formato y cardinalidad/unicidad de `pair_id`, y versionado automático de caché vía `promptHash()`), guarda los veredictos en Redis y emite `semantic_resolved`.
   - Finalmente, `RulesEvaluationWorker` rehidrata el snapshot con `ResolvedSemanticResolver` y consolida de forma determinista la decisión final (`completed` vs `manual_review`).
