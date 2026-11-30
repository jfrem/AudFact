# 08 — Integraciones Externas e Inter-Sistema (`AudFact`)

> **Fecha de levantamiento:** 2026-11-30  
> **Fuentes verificadas:** `app/Services/Audit/{GeminiGateway,GeminiConfig,GeminiResponseGuard,GeminiResponseException,GeminiOperationException}.php`, `app/Services/Audit/Pipeline/{GeminiQuotaBudget,AttachmentDownloadService,AttachmentDownloadException}.php`, `app/Services/GoogleDriveAuthService.php`, `app/Services/Finance/CurrencyExchangeService.php`, `core/{Database,SqlServerConnectionExecutor,SqlServerOperationMode,AuthMiddleware}.php`, `app/Models/Model.php`, `app/wrap/{webhook,capabilities}.php`, `app/wrap/core/{MCPServer,ApiClient}.php`, `app/wrap/core/tools/*.php`, `frontend/app/api/backend/[[...path]]/route.ts`, `frontend/lib/api/{server-config,client,config}.ts`, `docker/nginx.conf`, `public/index.php`, `.env.example`

---

## 1. Guía y Control de la Etapa 08

### Objetivo
Documentar de forma exhaustiva todas las **integraciones externas e inter-sistema** de AudFact —Google Gemini API, Google Drive API, SQL Server (`Discolnet`), proveedores de TRM USD→COP, webhook MCP y proxy BFF Next.js ↔ Nginx/PHP-FPM— especificando endpoints, autenticación, timeouts, cuotas/reintentos, estrategias de caché/fallback y hallazgos contractuales reales.

### Actividades Realizadas
- [x] **Inspeccionar integración Google Gemini API:** Verificados `GeminiGateway`, `GeminiConfig`, `GeminiQuotaBudget`, `GeminiResponseGuard`, separación de API keys por carril, `:countTokens` previo a `:generateContent`, timeouts, Circuit Breaker fallback y traducción de errores HTTP `400`.
- [x] **Inspeccionar integración Google Drive API y BLOBs:** Verificados `GoogleDriveAuthService` (JWT RS256, caché Redis + mutex distribuido) y `AttachmentDownloadService` (streaming a temporal, invalidación `401`, permanente `404` y validación de integridad BLOB).
- [x] **Inspeccionar integración SQL Server (`Discolnet`):** Verificados `Core\Database` (`default` vs `db2`), `App\Models\Model` y `SqlServerConnectionExecutor` (modos idempotente vs no repetible, backoff `1s/5s/30s` y `SQLSTATE` reintentables).
- [x] **Inspeccionar proveedores externos de TRM:** Verificado `CurrencyExchangeService` (cascada Redis `24h` → Datos Abiertos Socrata v3 → DólarAPI → `$3,200` estático, manejo de corte `16:30–17:00 COT` y timeouts `2s/3s`).
- [x] **Inspeccionar integración MCP (`app/wrap/`):** Verificados `webhook.php`, `capabilities.php`, `MCPServer`, `ApiClient` y las 4 tools, incluyendo validación real de protocolo y discrepancia detectada en `GetDispensation`.
- [x] **Inspeccionar proxy BFF Next.js ↔ Nginx/PHP-FPM:** Verificados `[[...path]]/route.ts`, `server-config.ts`, `docker/nginx.conf` (`resolver 127.0.0.11`, SSE sin buffering) y CORS/RateLimit en `public/index.php`.

### Herramientas Utilizadas
- Inspección directa de servicios de integración, adaptadores HTTP/PDO, Nginx, Route Handlers de Next.js y `.env.example`.

### Criterio de Finalización Cumplido
- Las 6 integraciones documentadas con endpoints reales, credenciales/variables, timeouts, estrategias de caché/fallback y manejo de errores.
- Las 6 preguntas clave respondidas con trazabilidad exacta a archivos del repositorio.

---

## 2. Mapa General de Integraciones

| Sistema / Servicio | Dirección | Protocolo / Transporte | Mecanismo de Auth | Timeout clave |
| --- | --- | --- | --- | --- |
| **Google Gemini API** (`generativelanguage.googleapis.com`) | Saliente | HTTPS REST JSON (`generateContent` / `countTokens`) | Header `x-goog-api-key` por carril | `20s` (`countTokens`) / `300s` (`GEMINI_TIMEOUT`, acotado a deadline `450s`) |
| **Google Drive API v3** (`oauth2.googleapis.com` / `googleapis.com/drive/v3`) | Saliente | HTTPS OAuth2 JWT Bearer + streaming `alt=media` | Service Account JWT `RS256` + `Bearer` | `60s` HTTP; lock OAuth `10s` |
| **SQL Server `Discolnet`** (`db2` lectura, `default` escritura) | Bidireccional | TCP/1433 PDO `sqlsrv` | Usuario/password SQL (`DB_*`, `DB2_*`) | `LoginTimeout = 30s`; freeze `300s` |
| **TRM Colombia (`datos.gov.co` + `co.dolarapi.com`)** | Saliente | HTTPS REST JSON (cURL) | `app_token` Socrata / público DólarAPI | `2s` conexión / `3s` transferencia |
| **Agentes IA (`app/wrap/webhook.php`)** | Entrante / Interna | HTTP POST JSON (`{"tools": [...]}`) → `ApiClient` | Header `X-API-KEY` (`MCP_WEBHOOK_SECRET`, `hash_equals`) | `REQUEST_TIMEOUT_MS` (`60000ms` en `.env.example`) |
| **Next.js BFF ↔ Nginx ↔ PHP-FPM** | Interna Docker | HTTP `fetch` streaming → FastCGI (`php:9000`) | Red interna Docker (`INTERNAL_API_URL=http://nginx`) | `fastcgi_read_timeout 3600s` |

---

## 3. Integración con Google Gemini API (`GeminiGateway` — Pregunta 1)

### 3.1 Endpoints, modelo y separación de credenciales por carril
- **Endpoints (`v1beta`):**
  - `POST https://generativelanguage.googleapis.com/v1beta/models/{model}:countTokens`
  - `POST https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent`
- **Modelo por defecto:** `gemini-3.8-flash` (`GEMINI_MODEL`).
- **Aislamiento de API Keys por carril (`GeminiGateway::create`):** Selecciona `GEMINI_API_KEY_PRIORITY` para `priority` y `GEMINI_API_KEY_BATCH` para `batch`; si está vacía hace fallback a `GEMINI_API_KEY`.

### 3.2 Perfil de generación y Structured Outputs (`GeminiConfig`)
- **Envoltorio base:** `systemInstruction`, `contents` (prompt de texto + documentos inline en `inlineData {mimeType, data}` únicamente en `TASK_EXTRACTION`; prohibido enviar archivos en `TASK_SEMANTIC_MATCH`), `generationConfig` y `safetySettings` (`BLOCK_NONE` en las 4 categorías de daño para no censurar terminología médica/diagnósticos).
- **Salidas Estructuradas:** Fija `generationConfig.responseMimeType = 'application/json'` y `generationConfig.responseSchema`. `normalizeSchemaProperties()` recorre el árbol convirtiendo recursivamente `"properties" => []` (producto de `json_decode(..., true)` desde Redis) en `new \stdClass()` para evitar errores HTTP `400` de Gemini al recibir JSON arrays en lugar de `{}`.
- **Parámetros específicos:** `thinkingLevel` (ej. `low` en Gemini 3; valida `['low','medium','high']` si `gemini-3.8-flash`), `thinkingBudget` (Gemini 2.5), `maxOutputTokens` (`8192`), `mediaResolution` (`MEDIA_RESOLUTION_HIGH`, inyectado solo en `extraction`), `seed` (`42` en `.env.example`).

### 3.3 Ciclo con presupuesto de cuota v2, guardias y Circuit Breaker
1. **Ejecución en tareas v2 (`executeTaskRequest`):**
   - Si no conoce tokens previos para el `body_hash`, ejecuta primero `:countTokens` (`timeout <= 20 s`) y guarda `token_counts`.
   - En etapa `semantic`, si `$tokens > MAX_INPUT_TOKENS` (`8,192`), lanza `DomainException('semantic_input_too_large')` para que el worker divida el lote.
   - Antes de cada operación reserva en **`GeminiQuotaBudget`** (`tokens = 0` para `count_tokens`; `ceil($tokens * 1.05)` para `generate_content`). Si devuelve `DEFERRED`, lanza `QuotaDeferredException` sin llamar a Google.
   - Ejecuta `:generateContent` con header `x-goog-api-key`, `connect_timeout = min(10, $timeout)` y `timeout = min(GEMINI_TIMEOUT, tiempo_restante_hasta_deadline_450s)`.
   - Persiste respuesta/uso en `stage_artifact` de la tarea antes de invocar `quota->finish()`, permitiendo reanudar tras caídas parciales sin repetir el cobro HTTP.
2. **Guardias de respuesta y errores:**
   - **`GeminiResponseGuard::assertUsable()`** inspecciona `promptFeedback.blockReason` (`PROVIDER_BLOCKED`), ausencia de candidato (`MISSING_CANDIDATE`, único `GeminiResponseException` con `retryable() === true`), `finishReason === 'MAX_TOKENS'` (`OUTPUT_TRUNCATED`) y `finishReason !== 'STOP'` (`UNSAFE_FINISH_REASON`).
   - **Traducción HTTP `400` en extracción (`executeSingleOperation`):** Mensajes de Gemini como `no pages`, `corrupt`, `could not be decoded` o `unsupported file/media/format` se mapean a códigos `DocumentRejectionReason` (`EMPTY_PDF_NO_PAGES`, `CORRUPTED_DOCUMENT`, `GEMINI_DECODE_FAILURE`, `UNSUPPORTED_MIME`).
   - **Fallback síncrono v1 (`executePost`):** Conserva hasta `3` reintentos exponenciales sobre `[429, 503, 500, 502, 504]` y un **Circuit Breaker en Redis por carril** (`cb:gemini[:lane]:state`, umbral `CB_GEMINI_THRESHOLD = 3`, cooldown `CB_GEMINI_COOLDOWN = 60 s`).

---

## 4. Integración con Google Drive API y BLOBs SQL (`GoogleDriveAuthService` — Pregunta 2)

### 4.1 Autenticación OAuth2 Service Account (`GoogleDriveAuthService`)
- **Credenciales:** `GOOGLE_DRIVE_CLIENT_EMAIL` y `GOOGLE_DRIVE_PRIVATE_KEY` (normalizando `\n` escapados a saltos reales).
- **Flujo de firma JWT:** Genera un JWT `RS256` con `Firebase\JWT\JWT::encode` (`scope = https://www.googleapis.com/auth/drive.readonly`, `aud = https://oauth2.googleapis.com/token`, vigencia `3,600 s`) y lo intercambia por `access_token` vía `grant_type = urn:ietf:params:oauth:grant-type:jwt-bearer` (`timeout = 60 s`, `verify = GOOGLE_DRIVE_TLS_VERIFY`).
- **Caché distribuida + Mutex anti-tormenta (`getAccessToken`):**
  1. **Nivel 1 (Memoria PHP):** Reutiliza `$this->accessToken` si faltan `> 30 s` para expirar.
  2. **Nivel 2 (Redis):** Lee `audit:oauth:google_drive_token` si su TTL supera `30 s` (al guardar descuenta `300 s` de reserva, mínimo `60 s`).
  3. **Nivel 3 (Lock distribuido):** Toma `SETNX` en `audit:oauth:google_drive_lock` (`TTL = 10 s`). Si otro worker ya posee el lock, espera hasta `10 × 300 ms` (`awaitConcurrentRefresh()`) leyendo Redis antes de intentar renovación directa; libera el lock por Lua compare-and-delete.

### 4.2 Descarga dual Drive vs BLOB (`AttachmentDownloadService`)
`AttachmentStorageType::fromTransport()` enruta dinámicamente según `AdjuntosDispensacion`:

| Origen | Mecanismo | Validaciones y manejo de fallos |
| --- | --- | --- |
| **Google Drive (`Url`)** | `GET https://www.googleapis.com/drive/v3/files/{AdjDisDocUrl}?alt=media` transmitido con Guzzle `'sink'` a temporal en `/tmp/audfact/adj_*` (`unlink` garantizado en `finally`). | • Verifica tamaño `> 0` y codifica en base64.<br/>• Ante HTTP **`401`**: invoca `clearCachedToken()` (purga memoria + Redis) y lanza `EXTERNAL_TRANSFER_FAILED` *(reintentable)*.<br/>• Ante HTTP **`404`**: lanza `SOURCE_NOT_FOUND` *(no reintentable)*. |
| **SQL Server (`Blob`)** | Consulta streaming en `AttachmentsModel::getAttachmentBlobBytesByIdForDisDetNro()`. | • Exige `expected_size > 0` y `strlen($raw) === $expectedSize`; desajustes lanzan `INCOMPLETE_TRANSFER` *(reintentable)*.<br/>• Detecta MIME por extensión de `AdjDisNom` o *magic bytes*. |

---

## 5. Contrato con el ERP Legacy `Discolnet` sobre SQL Server (Pregunta 3)

### 5.1 Segregación de conexiones (`Core\Database` + `App\Models\Model`)
- **Lecturas por defecto (`db2` / `DB2_*`):** Aisladas hacia la réplica o conexión secundaria para proteger el ERP transaccional (`InvoicesModel`, `ClientsModel`, `DispensationModel`, `AttachmentsModel`, `AuditConfigModel`, `AuditCostModel`).
- **Escrituras (`default` / `DB_*`):** Usadas exclusivamente en operaciones mutantes (`AuditResultPersistenceModel`, `AuditConfigModel::save`).
- **Excepción *Read-Your-Own-Writes*:** `AuditStatusModel` sobreescribe `$readConnectionName = 'default'` para leer de inmediato el resultado recién persistido, con fallback local a `db2`.
- **Parámetros PDO (`Database::createConnection`):** Driver `sqlsrv`, `ATTR_EMULATE_PREPARES => false`, `SQLSRV_ENCODING_UTF8`, `ConnectionPooling=1` (`DB_POOLING`), `LoginTimeout` (`30 s` por `DB_TIMEOUT`/`DB2_TIMEOUT`), caché de conexiones indexado por fingerprint SHA-256 que incluye el hash de la contraseña.

### 5.2 Resiliencia y modos de operación (`SqlServerConnectionExecutor`)
Cada consulta en `App\Models\Model` declara explícitamente uno de 3 modos (`SqlServerOperationMode`):

| Modo | Intentos máximos | Backoff | Errores SQL reintentables |
| --- | --- | --- | --- |
| `READ` (`read()`) | **`4`** | `1 s → 5 s → 30 s` | Fallos de conexión `SQLSTATE 08*`, `HYT00` en conexión, `'SHUTDOWN is in progress'` |
| `IDEMPOTENT_WRITE` (`idempotentWrite()`) | **`4`** | `1 s → 5 s → 30 s` | *(mismos transitorios de conexión/shutdown)* |
| `NON_REPLAYABLE_WRITE` (`nonReplayableWrite()`) | **`1`** *(sin replay)* | — | Ninguno (ej. `updateFinalTimings` de timings post-commit) |

- Si agota intentos o recibe un error SQL no reintentable, lanza **`SqlServerOperationException`** (tratada como error **no reintentable** en `AuditEventConsumer`, enviando directamente a DLQ para evitar tormentas de reintentos sobre bloqueos SQL Server `HYT00`).

---

## 6. Proveedores Externos de TRM USD→COP (`CurrencyExchangeService` — Pregunta 4)

La liquidación financiera en `AudDispCosto` consulta `getUsdCopRate()`, diseñada con una **cascada de 4 niveles** para que la auditoría **nunca falle por indisponibilidad de Internet**:

| Tier | Fuente | Detalles técnicos y reglas de negocio |
| --- | --- | --- |
| **Tier 1** | **Caché Redis** (`finance:trm:usd_cop`) | `TTL = 86,400 s` (24 h). Resolución en `< 1 ms`; preserva el `origin` que pobló la caché. |
| **Tier 2** | **Datos Abiertos Colombia (Socrata API v3)** | `GET https://www.datos.gov.co/api/v3/views/32sa-8pi3/query.json?pageNumber=1&pageSize=5&app_token=...`. Evalúa `[vigenciadesde, vigenciahasta]` contra la fecha oficial en `America/Bogota` para evitar tomar anticipadamente la TRM del día hábil siguiente publicada entre las `16:30` y `17:00 COT`. |
| **Tier 3** | **DólarAPI Colombia** | `GET https://co.dolarapi.com/v1/trm` (soporta campos `'valor'` y `'venta'`). |
| **Tier 4** | **Contingencia estática** | Retorna **`DEFAULT_FALLBACK_TRM = 3200.00`** (`source = 'static_fallback'`), sin cachearlo en Redis para permitir recuperación automática al restablecer conectividad. |

- **Transporte HTTP estricto:** cURL con `CONNECTTIMEOUT = 2 s`, `TIMEOUT = 3 s` y enmascaramiento de tokens en logs (`sanitizeUrlForLogs`).

---

## 7. Integración MCP (`app/wrap/` — Pregunta 5)

- **Puntos de entrada:** Expuestos por Nginx bajo `/app/wrap/`:
  - `GET /app/wrap/capabilities.php`: publica el catálogo JSON de 4 herramientas y sus parámetros.
  - `POST /app/wrap/webhook.php`: autentica la petición con `X-API-KEY` validada en tiempo constante (`hash_equals`) contra `MCP_WEBHOOK_SECRET` (`401` si falta o no coincide).
- **Contrato de payload real (hallazgo de código):** Aunque en documentación general se alude a MCP/JSON-RPC, `webhook.php` + `MCPServer.php` implementan un contrato JSON propio que espera `{"tools": [{"tool": "<Nombre>", "params": {...}}]}` (`400` si falta `'tools'`) y responde un array secuencial con el resultado de cada tool.
- **Puente interno (`ApiClient`):** Cada tool instancia `ApiClient`, que consume la API REST vía `WRAP_API_BASE` (default `http://localhost:8001`; `http://nginx` en `.env.example`) con timeout `REQUEST_TIMEOUT_MS` (`60,000 ms`).

| Tool (`app/wrap/core/tools/`) | Endpoint interno invocado | Notas verificadas en código |
| --- | --- | --- |
| `GetClients` | `GET /clients` o `GET /clients/{clientId}` | Operativo |
| `GetInvoices` | `GET /invoices?facNitSec=...&dateFrom=...` | Mapea `date` → `dateFrom`; acepta `page`/`pageSize` |
| `GetAttachments` | `GET /dispensation/{DisDetNro}/attachments/{nitSec}` o `.../download/{attachmentId}` | En descarga envía `Accept: application/json` para recibir `{mime, data}` en base64 |
| `GetDispensation` | `GET /dispensation/{DisDetNro}` | ⚠️ **Desalineación detectada:** `app/Routes/web.php` solo registra `GET /dispensation/{DisId}/{DisDetNro}` y `POST /dispensation`, por lo que esa URL devolvería `404` hasta alinear la tool. |

---

## 8. Proxy BFF Next.js ↔ Nginx ↔ PHP-FPM (Pregunta 6)

```mermaid
flowchart LR
    B["Navegador (UI)"] -- "Same-Origin /api/backend/*" --> NJS["Next.js Route Handler<br/>frontend/app/api/backend/[[...path]]/route.ts"]
    NJS -- "fetch (no-store, streaming, INTERNAL_API_URL)" --> NGX["Nginx :80<br/>docker/nginx.conf"]
    NGX -- "FastCGI php:9000 (DNS 127.0.0.11 valid=10s)" --> FPM["PHP-FPM (public/index.php)"]
```

1. **Aislamiento Same-Origin y BFF (`[[...path]]/route.ts`):**
   - El navegador nunca llama directo a Nginx ni conoce `INTERNAL_API_URL`: todas las peticiones en cliente van a `/api/backend/*` (`buildApiUrl`), eliminando fricción de CORS en el navegador.
   - El Route Handler (`runtime = "nodejs"`, `dynamic = "force-dynamic"`) soporta `GET`, `POST`, `PUT`, `PATCH`, `DELETE`, `HEAD`, `OPTIONS`, elimina cabeceras *hop-by-hop* (`host`, `connection`, `content-length`, `transfer-encoding`, `accept-encoding`, etc.), agrega `x-forwarded-host` y `x-forwarded-proto`, y hace **proxy en streaming directo de `response.body`** (`cache: "no-store"`, `redirect: "manual"`, `duplex: "half"`), permitiendo transportar tanto JSON como descargas binarias y eventos SSE sin almacenar en buffer.
   - Resuelve el destino mediante `INTERNAL_API_URL` (`http://nginx` en Docker Compose; `http://127.0.0.1:8080` en desarrollo si no se define; falla con `500` `ApiConfigurationError` en `production` si falta y con `502` si Nginx no responde).
2. **Nginx y PHP-FPM (`docker/nginx.conf` + `public/index.php`):**
   - `resolver 127.0.0.11 valid=10s ipv6=off` fuerza resolución DNS dinámica sobre `php:9000` para soportar escalado de réplicas PHP-FPM (`replicas: 5`) sin quedar anclado a IPs antiguas tras redeploys.
   - `client_max_body_size 10m`, `fastcgi_read_timeout 3600`, y bloque dedicado para `^/audit/[^/]+/flow-stream$` con `fastcgi_buffering off`, `gzip off` y `X-Accel-Buffering no always`.
   - En `public/index.php`, `APP_ENV=production` exige coincidencia de `HTTP_ORIGIN` contra `ALLOWED_ORIGINS` (`403` si no está autorizado) y aplica `RateLimit::check(RateLimit::getClientIp())` detrás del proxy.
