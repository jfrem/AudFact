# 05 — Módulos Funcionales (`AudFact`)

> **Fecha de levantamiento:** 2026-11-30  
> **Fuentes verificadas:** `app/Routes/web.php` (36 rutas), `app/Controllers/*.php` (13 controladores), `frontend/lib/constants/navigation.ts`, `frontend/lib/api/endpoints.ts`, `frontend/app/(dashboard)/**/page.tsx`, `frontend/lib/export/*`, `bin/{schedule-daily-batches,audit-import}.php`, `app/wrap/capabilities.php`

---

## 1. Guía y Control de la Etapa 05

### Objetivo
Mapear exhaustivamente las capacidades funcionales de **AudFact** articulando vistas del portal web (*Mesa de evidencia*), endpoints REST, herramientas CLI de operación masiva y tools MCP, detallando entradas, salidas, códigos de estado y límites operativos reales del código.

### Actividades Realizadas
- [x] **Auditar las 36 rutas REST y los 13 controladores:** Verificadas validaciones, límites de paginación, cabeceras requeridas (`X-Idempotency-Key`, `X-API-KEY` / `Bearer`), caché *read-through* y códigos HTTP (`200`, `202`, `400`, `404`, `409`, `422`, `429`, `503`).
- [x] **Inspeccionar la navegación y vistas del portal web (`frontend/`):** Mapeadas las 11 entradas de menú (`01` a `11` en `Operación`, `Consulta` y `Configuración`) más las 3 rutas dinámicas de detalle (`/dispensation/[disId]/[disDetNro]`, `/audit/jobs/[jobId]`, `/audit/flow/[id]`).
- [x] **Revisar utilidades CLI de negocio y exportación:** Verificados `bin/schedule-daily-batches.php` (cron diario multi-cliente), `bin/audit-import.php` (importador nativo `.csv`/`.xlsx` hacia `/audit/single`) y `monthly-performance-export.ts` (exportación CSV anti-inyección de fórmulas y XLSX nativo).
- [x] **Revisar capacidades MCP (`app/wrap/`):** Documentadas las 4 herramientas JSON-RPC 2.0 expuestas a agentes externos.
- [x] **Construir la Matriz Maestra de Trazabilidad Funcional:** Cruzados Módulos ↔ Pantallas UI ↔ Endpoints REST ↔ Controladores y Modelos/Servicios.

### Herramientas Utilizadas
- Inspección directa de `app/Routes/web.php`, `app/Controllers/*.php`, `frontend/lib/constants/navigation.ts`, `frontend/lib/api/endpoints.ts`, `frontend/lib/export/monthly-performance-export.ts`, `bin/*.php` y `app/wrap/capabilities.php`.

### Criterio de Finalización Cumplido
- Cobertura del 100% de las 36 rutas REST, las 14 vistas Next.js, los 2 CLI operativos de negocio y las 4 tools MCP.
- Las 6 preguntas clave respondidas con reglas y límites verificados en código.

---

## 2. Matriz Maestra de Trazabilidad Funcional (Pregunta 1)

El sistema se estructura funcionalmente en **7 módulos de dominio**, reflejados en las 3 secciones del menú lateral del frontend (`Operación`, `Consulta`, `Configuración`):

| Módulo Funcional | Vistas Frontend (`frontend/app/(dashboard)`) | Endpoints REST (`app/Routes/web.php`) | Controlador(es) | Modelos / Servicios Clave |
| --- | --- | --- | --- | --- |
| **M1. Clientes y Configuración Dinámica (`audit-config`)** | `[08] /clients`<br/>`[11] /clients/audit-config` | `GET /clients`<br/>`GET /clients/{clientId}`<br/>`GET /clients/{clientId}/documents`<br/>`POST /clients`<br/>`GET /clients/{clientId}/audit-config`<br/>`POST /clients/{clientId}/audit-config`<br/>`GET /audit/field-catalog` | `ClientsController`<br/>`AuditConfigController` | `ClientsModel`, `AuditConfigModel` |
| **M2. Facturas, Dispensación y Visor Documental** | `[07] /invoices`<br/>`[09] /dispensation`<br/>`/dispensation/[disId]/[disDetNro]` | `GET /invoices` · `POST /invoices`<br/>`GET /dispensation/{DisId}/{DisDetNro}`<br/>`POST /dispensation`<br/>`GET /dispensation/{disDetNro}/attachments`<br/>`GET /dispensation/{disDetNro}/attachments/{nitSec}`<br/>`GET /dispensation/{disDetNro}/attachments/download/{attachmentId}` | `InvoicesController`<br/>`DispensationController`<br/>`AttachmentsController` | `InvoicesModel`, `DispensationModel`, `AttachmentsModel`, `AttachmentDownloadService`, `GoogleDriveAuthService` |
| **M3. Ejecución y Monitoreo de Auditorías IA (VIP y Batch)** | `[02] /audit/single`<br/>`[03] /audit/batch`<br/>`[04] /audit/jobs`<br/>`/audit/jobs/[jobId]`<br/>*(+ CLI `schedule-daily-batches.php` y `audit-import.php`)* | `POST /audit/single`<br/>`POST /audit/async`<br/>`GET /audit/status/{auditId}`<br/>`GET /audit/jobs`<br/>`GET /audit/jobs/{jobId}` | `AuditController` | `AuditAdmissionGuard`, `AuditStateStore`, `BatchJobStore`, `AuditEventPublisher`, Pipeline v2 |
| **M4. Mesa de Control, Resultados y Analítica** | `[01] /dashboard`<br/>`[05] /audit/results`<br/>`[06] /audit/documents-history` | `GET /audit/stats`<br/>`GET /audit/stats/monthly`<br/>`GET /audit/results`<br/>`GET /audit/results/{facNro}`<br/>`GET /audit/documents-history`<br/>`GET /audit/{facNro}/timings` | `AuditController` | `AuditStatusModel`, `AttachmentsModel`, `Core\Cache`, `monthly-performance-export.ts` |
| **M5. Control Financiero de Costos IA y TRM** | Integrado en modales de `/dashboard` y detalle de `/audit/results` | `GET /audit/costs`<br/>`GET /audit/costs/clients`<br/>`GET /audit/costs/trm`<br/>`GET /audit/costs/{facNro}` | `AuditCostController` | `AuditCostModel`, `CurrencyExchangeService` |
| **M6. Observabilidad en Vivo, Telemetría SSE y DLQ** | `[10] /observability`<br/>`/audit/flow/[id]` | `GET /health` · `GET /` · `GET /config/public`<br/>`GET /metrics/async`<br/>`GET /audit/{auditId}/flow-stream`<br/>`GET /audit/dlq` *(auth)*<br/>`POST /audit/dlq/reprocess` *(auth)* | `Controller`, `HealthController`, `ConfigController`, `ObservabilityController`, `AuditFlowController`, `AuditDlqController` | `RedisClient`, `FairAuditTaskQueue`, `GeminiQuotaBudget`, `AuditStateStore` |
| **M7. Integración para Agentes IA (MCP)** | Consumido por clientes MCP externos | `POST /app/wrap/webhook.php`<br/>`GET /app/wrap/capabilities.php` | `MCPServer` | `ApiClient` + 4 tools (`GetClients`, `GetInvoices`, `GetDispensation`, `GetAttachments`) |

---

## 3. Detalle Funcional y Respuestas a las Preguntas Clave

### 3.1 Gestión de Clientes/EPS y Configuración Dinámica (`M1` — Pregunta 2)
- **Directorio de EPS activas (`/clients`):** Permite listar las aseguradoras habilitadas para dispensación (`ParEpsSec > 0`, `PerCliCod = '2'`), buscar por código/NIT y consultar los tipos documentales obligatorios (`NitMedDocOpc = 'N'`) parametrizados en el ERP para cada cliente (`GET /clients/{clientId}/documents`).
- **Configuración de auditoría conducida por catálogo (`audit-config`):**
  - `GET /audit/field-catalog` entrega todos los campos y checks visuales soportados por la plataforma con su `TipoCampo` base (`E`, `S`, `B`, `V`), `TipoDato`, severidad y descripción por defecto.
  - `GET` / `POST /clients/{clientId}/audit-config` permite activar/desactivar la auditoría del cliente, definir `systemPrompt` personalizado, `factorConv`, plazo propio de `diasVigencia` y configurar por cada documento qué campos y `visualChecks` evaluar, en qué `orden`, para qué modalidad (`aplicaServicio`: `TODOS`, `POS`, `MIPRES`), si es multi-ítem (`esMultiItem`) y con qué overrides de severidad o descripción.

---

### 3.2 Facturas Pendientes, Fuente de Verdad y Visor Documental (`M2` — Pregunta 3)
- **Búsqueda de facturas pendientes (`/invoices`):** Recibe `facNitSec` y rango `dateFrom` / `dateTo` con paginación `page` / `pageSize` (tope `1..100`, default `20`; soporta tanto `GET` como `POST`). Filtra automáticamente entregas activas con soportes obligatorios pendientes de auditar (`estSop = 'P'`), sin unidades pendientes y sin factura comercial ya radicada activa.
- **Inspección de Dispensación / FDV (`/dispensation`):** Permite consultar el expediente maestro en `vw_discolnet_dispensas` por llave compuesta `(DisId, DisDetNro)` o lookup JSON, exponiendo cabecera (paciente, médico, IPS, CIE, fechas, autorización, MIPRES) y líneas de medicamentos/lotes/cantidades entregadas.
- **Listado y descarga dual de adjuntos (`/dispensation/{disDetNro}/attachments*`):**
  - Resuelve automáticamente el `NitSec` si no se envía en la URL.
  - El endpoint `download/{attachmentId}` opera en **modo dual según cabecera `Accept`**:
    1. Si `Accept: application/json` (usado internamente/programáticamente): retorna `{mime, data}` en base64 vía `AttachmentDownloadService`.
    2. Navegador/UI estándar: transmite en *streaming* directo el binario desde **Google Drive** (descarga temporal limpia con detección MIME real) o desde **SQL Server BLOB** (`PDO::PARAM_LOB`), asegurando extensión de archivo válida y sanitización de nombre.

---

### 3.3 Modos de Ejecución de Auditoría IA: Individual, Batch API, Importador y Cron (`M3` — Pregunta 4)

| Modalidad | Punto de Entrada | Carril | Límites, Idempotencia y Reglas Operativas |
| --- | --- | --- | --- |
| **1. Individual Interactiva (1:1 / Reauditoría)** | `POST /audit/single` (UI `/audit/single` o desde detalle) | **VIP (`priority`)** | Recibe `disDetNro` (obligatorio), `disId` (opcional; si se omite lo resuelve desde BD) y `attachmentId` opcional (permite reauditar un adjunto puntual). Responde `202` con `audit_id`. Si la cola VIP supera `AUDIT_PRIORITY_ADMISSION_MAX_WAIT_MS` responde `429 Retry-After: 60`; si el sistema no admite carga responde `503 Retry-After: 5`. Seguimiento vía `GET /audit/status/{auditId}`. |
| **2. Lote Asíncrono bajo Demanda** | `POST /audit/async` (UI `/audit/batch`) | **Masivo (`batch`)** | Recibe `facNitSec`, `date`, `dateTo` (opcional) y `limit` (`1..10,000` en validador del controlador; default `100`). **Exige `X-Idempotency-Key`** (`400` si falta; `409` con el `job_id` previo si se repite en `300 s`). Aplica exclusividad `INV-03`: rechaza con **`409`** (`active_job_id`) si el mismo cliente ya tiene un job activo en un rango de fechas solapado. Seguimiento en `/audit/jobs` (enriquecido con nombre de EPS) y `/audit/jobs/{jobId}`. |
| **3. Programación Automática Diaria (Cron)** | `php bin/schedule-daily-batches.php` | **Masivo (`batch`)** | Recorre todos los clientes activos que tengan `audit-config` habilitada y con documentos; rango por defecto `YYYY-01-01` → hoy, tope `AUDIT_BATCH_CRON_LIMIT` (default `5,000`), ventana de idempotencia de **4 horas** (`14,400 s`), filtro opcional `--client`/`--nit` y simulación segura `--dry-run`. |
| **4. Importación Masiva desde Archivo** | `php bin/audit-import.php <csv\|xlsx>` | **VIP regulado** | Lee listas de `DisDetNro` desde `.csv` o `.xlsx` (lector nativo `SimpleXlsxReader` sin librerías externas) e invoca `/audit/single` con *throttling* configurable (`--delay-ms=650`, <100 req/min), soporte de reanudación (`--resume`) sobre CSV de salida y modo `--dry-run`. |

---

### 3.4 Resultados, Analítica Exportable y Control de Costos IA (`M4` y `M5` — Pregunta 5)
- **Mesa de Control (`/dashboard` → `GET /audit/stats`, `GET /audit/stats/monthly`):**
  - Resumen global cacheado (`30 s`) con conteo real por estado (`completed`, `manual_review`, etc.), total de soportes auditados por `'Z-IA'` y fecha de última auditoría.
  - Rendimiento mensual por año (`year`, cacheado `60 s`) desglosando facturas y soportes conformes vs objetados por EPS y tasa global de conformidad.
  - **Exportación nativa en cliente (`monthly-performance-export.ts`):** Descarga el consolidado mensual tanto en **CSV** (con BOM UTF-8, `sep=,` y blindaje contra *CSV Formula Injection* anteponiendo `'` a celdas que inicien con `=`, `+`, `@`, `-`) como en **XLSX** generado en navegador mediante `stored-zip.ts`.
- **Explorador de Resultados y Evidencia (`/audit/results` → `GET /audit/results`, `GET /audit/results/{facNro}`, `GET /audit/{facNro}/timings`):**
  - Bandeja paginada (`pageSize` `1..100`, caché versionada por cliente de `60 s` que se invalida automáticamente al persistir una auditoría nueva) filtrable por EPS, `facNro` y fechas.
  - Vista de detalle por factura con dictamen por documento, hallazgos campo a campo (valor FDV vs valor extraído, severidad, código y justificación clínica IA) y desglose de latencias por etapa/stream (`timings`).
- **Historial Documental (`/audit/documents-history` → `GET /audit/documents-history`):** Trazabilidad individual de adjuntos calificados en `AdjuntosDispensacion` filtrable por cliente y factura.
- **Libro Mayor de Costos IA y TRM (`AuditCostController`):**
  - `GET /audit/costs`: reporte paginado por intento con totales del período y TRM activa.
  - `GET /audit/costs/clients`: consolidado financiero acumulado por EPS/aseguradora.
  - `GET /audit/costs/trm`: inspección en vivo de la tasa USD→COP vigente y qué proveedor de la cascada la sirvió (`cache`, Socrata, DólarAPI o contingencia).
  - `GET /audit/costs/{facNro}`: historial cronológico de todos los intentos de una factura con sumatoria de tokens, USD y COP.

---

### 3.5 Observabilidad en Tiempo Real, Gestión de DLQ y Herramientas MCP (`M6` y `M7` — Pregunta 6)
- **Salud y Métricas Asíncronas (`GET /health`, `GET /metrics/async`, UI `/observability`):**
  - `/metrics/async` inspecciona en vivo todos los grupos de Redis Streams (`pending`, `lag`), colas internas de `FairAuditTaskQueue`, ocupación de `AuditPersistenceQueue`, estado de cuotas de `GeminiQuotaBudget`, métricas de caché documental (`prefetch_pauses`) y profundidad de DLQ; devuelve `503` si la medición es parcial o Redis falla.
- **Telemetría SSE Dual en Tiempo Real (`GET /audit/{id}/flow-stream`, UI `/audit/flow/[id]`):**
  - `AuditFlowController` detecta automáticamente si `{id}` corresponde a una auditoría individual (`audit:{id}:state`) o a un lote (`job:{id}:state`).
  - Transmite eventos del stream `audit.telemetry` con desactivación de buffering Nginx (`X-Accel-Buffering: no`), *keep-alive* cada `5 s` y cierre controlado a los `30 s` indicando `reconnect_ms: 1000` (soportando reanudación exacta vía `Last-Event-ID`), que el frontend renderiza como grafo DAG interactivo con `@xyflow/react`.
- **Administración y Reproceso de DLQ (`GET /audit/dlq`, `POST /audit/dlq/reprocess`):**
  - Protegidos por `AuthMiddleware` (`X-API-KEY` o `Authorization: Bearer`).
  - Permiten inspeccionar la causa raíz del fallo (`failed_stage`, `attempts`, `last_error_code`, `last_error_message`) y disparar una **recuperación idempotente** a partir del `streamId`, creando un nuevo `audit_created` (`source = dlq_recovery`) vinculado al intento fallido sin alterar el historial previo.
- **Exposición MCP (`app/wrap/webhook.php` y `capabilities.php`):**
  - Publica 4 herramientas listas para orquestadores de IA externos: `GetClients` (lista o detalle por `clientId`), `GetInvoices` (`facNitSec` + `date` paginado), `GetDispensation` (FDV por `DisDetNro`) y `GetAttachments` (listado por `DisDetNro + nitSec` o descarga por `DisDetNro + attachmentId`).
