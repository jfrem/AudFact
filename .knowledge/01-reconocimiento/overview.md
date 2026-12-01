# 01 — Reconocimiento General del Proyecto (`AudFact`)

> **Fecha de levantamiento:** 2026-11-30  
> **Repositorio principal:** `https://github.com/jfrem/AudFact.git` (monorepo)  
> **Ramas troncales:** `main` (producción) · `staging` (integración)

---

## 1. Actividades de Reconocimiento Realizadas

- [x] **Identificar el repositorio principal:** Monorepo Git `jfrem/AudFact` que centraliza el backend API REST y workers en PHP, el portal web en Next.js (`frontend/`), el sitio de documentación en Docusaurus (`website/`), la infraestructura Docker (`docker/`, `docker-compose.yml`), las migraciones SQL (`database/`, `app/Models/migration/`), las especificaciones SDD (`plans/`) y las especificaciones agnósticas DDF (`opt/`).
- [x] **Revisar el `README.md` y documentos base (`AGENTS.md`, `BUSINESS.md`, `PRODUCT.md`):** Verificados el propósito de negocio en Discolmets, el catálogo de 36 endpoints REST, las variables de entorno, el contrato de identidad (`DisId` ↔ `FacSec`, `DisDetNro` ↔ `FacNro`) y el flujo operativo del pipeline durable v2.
- [x] **Inspeccionar el árbol de directorios:** Mapeada la estructura completa del repositorio y la separación entre framework propio (`core/`), aplicación MVC + pipeline (`app/`), entrypoints HTTP/CLI (`public/`, `bin/`), frontend (`frontend/`), documentación (`plans/`, `website/`, `.knowledge/`), pruebas (`tests/`) y operación (`docker/`, `scripts/`, `.github/`).
- [x] **Identificar archivos de configuración:** Localizados todos los manifiestos de dependencias, runtime, contenedores, testing y CI/CD (detallados en la Sección 2.2).
- [x] **Identificar los módulos principales:** Clasificados los 7 subsistemas funcionales y técnicos del monorepo (detallados en la Sección 2.3).
- [x] **Comprender cómo se ejecuta localmente:** Verificados los comandos de arranque con Docker Compose, ejecución del frontend Next.js, portal Docusaurus, workers asíncronos y suite de pruebas PHPUnit (detallados en la Sección 2.4).

---

## 2. Evidencia Estructural del Repositorio

### 2.1 Árbol de Directorios Principal

```text
AudFact/
├── app/                        # Aplicación backend MVC y dominio de auditoría
│   ├── Controllers/            # 13 controladores HTTP REST (incluye base Controller.php)
│   ├── Models/                 # 9 modelos PDO SQL Server (incluye base Model.php) + scripts SQL
│   ├── Routes/web.php          # Registro centralizado de las 36 rutas REST
│   ├── Services/               # Lógica de dominio e integraciones externas
│   │   ├── Audit/              # Contratos Gemini, normalización, tipos de campo, juez semántico
│   │   │   └── Pipeline/       # Workers Redis Streams, DocumentPolicyEngine, estado y colas v2
│   │   ├── Finance/            # CurrencyExchangeService (resolución TRM USD→COP)
│   │   └── GoogleDrive/        # Autenticación JWT y descarga de adjuntos desde Drive API v3
│   └── wrap/                   # Servidor e integración MCP (webhook + 4 tools)
├── bin/                        # CLI: audit-worker.php, audit-execution-maintenance.php, schedule-daily-batches.php, audit-import.php
├── core/                       # Micro-framework propio (Router, Database, SqlServerConnectionExecutor, RedisClient, Cache, Validator, Response, Logger, RateLimit, AuthMiddleware)
├── database/migrations/        # Migraciones SQL incrementales del catálogo y configuración de auditoría
├── docker/                     # Dockerfiles (PHP, Nginx, Frontend, Docs), nginx.conf, templates HA/FPM, healthcheck y entrypoint
├── frontend/                   # Aplicación web SPA/SSR en Next.js 15 (App Router) + React 19
├── website/                    # Portal de documentación estática en Docusaurus 3.10 (servido en /docs/)
├── plans/                      # Fuente de verdad técnica, arquitectura y especificaciones SDD
├── opt/                        # Especificaciones formales agnósticas DDF (DOC-01 a DOC-07)
├── public/index.php            # Punto de entrada HTTP del backend (CORS, RateLimit, ErrorHandler, Router)
├── scripts/                    # Utilidades de lint PHP, validación MDX, cron y sincronización de secretos GitHub
├── tests/                      # Suite de pruebas unitarias y de integración (PHPUnit 10)
├── logs/                       # Logs rotativos en desarrollo y snapshots locales (logs/responseIA)
└── .github/workflows/          # Pipelines CI/CD (ci.yml, frontend-ci.yml, publish-images.yml, deploy-production.yml)
```

### 2.2 Archivos de Configuración Clave

| Categoría | Archivos | Propósito |
| --- | --- | --- |
| **Variables de entorno** | `.env.example`, `.env` | Contrato de variables de conexión SQL Server dual (`DB_*` / `DB2_*`), Redis, Google Gemini, Google Drive, réplicas de workers, límites de memoria/colas y parámetros públicos `NEXT_PUBLIC_*`. |
| **Backend PHP y Testing** | `composer.json`, `composer.lock`, `phpunit.xml` | Autoload PSR-4 (`App\` → `app/`, `Core\` → `core/`, `Tests\` → `tests/`), dependencias PHP y configuración estricta de PHPUnit 10. |
| **Contenedores y Web Server** | `docker-compose.yml`, `docker/Dockerfile`, `docker/nginx.Dockerfile`, `docker/frontend.Dockerfile`, `docker/docs.Dockerfile`, `docker/nginx.conf`, `docker/nginx-ha.conf.template`, `docker/php-fpm-pool.conf.template`, `docker/xdebug.ini` | Orquestación unificada de servicios (`php`, `nginx`, `redis`, 10 servicios de workers, `frontend` y `docs` por profiles), drivers ODBC 18 SQL Server y tuning PHP-FPM/Nginx. |
| **Frontend Next.js** | `frontend/package.json`, `frontend/next.config.ts`, `frontend/tsconfig.json`, `frontend/components.json`, `frontend/postcss.config.mjs`, `frontend/eslint.config.mjs` | Dependencias React 19 / Next.js 15, Tailwind CSS 4, shadcn/ui, TypeScript y reglas de compilación/linting. |
| **Documentación Humana** | `website/package.json`, `website/docusaurus.config.ts` | Configuración del sitio Docusaurus con soporte Mermaid y KaTeX. |
| **CI/CD y Gobernanza** | `.github/workflows/*.yml`, `.agent/hooks.json` | Validación continua de backend/frontend, publicación de imágenes inmutables en GHCR, despliegue Zero-Source en runner self-hosted LAN y hooks locales de calidad. |

### 2.3 Módulos Principales del Sistema

1. **Micro-framework Core (`core/`):** Enrutador HTTP con middlewares, manejo global de errores, validación de payloads, cliente Redis resiliente (standalone/sentinel/cluster), rate limiting por IP (Redis → APCu → archivo) y ejecutor SQL Server con reconexión PDO fresca por operación.
2. **API REST de Negocio y Operación (`app/Controllers/`, `app/Routes/web.php`):** 36 endpoints agrupados en salud/métricas (`/health`, `/metrics/async`, `/config/public`), clientes y parametrización (`/clients*`, `/audit/field-catalog`), consulta operativa (`/invoices`, `/dispensation*`), ejecución y monitoreo de auditorías (`/audit/single`, `/audit/async`, `/audit/jobs*`, `/audit/status/*`, `/audit/results*`, `/audit/stats*`, `/audit/documents-history`, `/audit/{auditId}/flow-stream`), resiliencia (`/audit/dlq*`) y costos IA (`/audit/costs*`).
3. **Capa de Acceso a Datos SQL Server (`app/Models/`):** Separa lecturas sobre `db2` (`ClientsModel`, `InvoicesModel`, `DispensationModel`, `AttachmentsModel`) de escrituras y lecturas consistentes post-escritura sobre `default` (`AuditConfigModel`, `AuditResultPersistenceModel`, `AuditStatusModel`, `AuditCostModel`).
4. **Pipeline Event-Driven de Auditoría IA (`app/Services/Audit/`, `bin/audit-worker.php`):** Ejecución durable v2 sobre Redis Streams con aislamiento de carriles (`priority`/VIP para unitarias y `batch` para masivas), planificación justa Round-Robin por job (`FairAuditTaskQueue`) y 8 roles de worker (`batch`, `orchestrator`, `downloader`, `extraction`, `normalizer`, `policy`, `semantic`, `persistence`) acompañados por `bin/audit-execution-maintenance.php`.
5. **Servicios de Integración Documental y Financiera (`app/Services/GoogleDrive/`, `app/Services/Finance/`):** Descarga autenticada de soportes desde Google Drive o BLOB SQL Server, y cálculo de costos de tokens IA convertidos a pesos colombianos con TRM vigente (`CurrencyExchangeService`).
6. **Portal Web "Mesa de Evidencia" (`frontend/`):** Interfaz operativa en Next.js 15 que consume el backend mediante el proxy interno `/api/backend/*`, ofreciendo dashboard ejecutivo, buscador de facturas y dispensaciones con visor de adjuntos, lanzador unitario/batch, monitor de jobs, grafo DAG en tiempo real vía SSE (`/audit/flow/[id]`), bandeja de resultados/hallazgos, editor `audit-config` por EPS y panel de observabilidad.
7. **Integración MCP (`app/wrap/`):** Servidor ligero compatible con Model Context Protocol autenticado por `X-API-KEY` que expone 4 herramientas de consulta (`GetClients`, `GetInvoices`, `GetDispensation`, `GetAttachments`) para asistentes de IA.

### 2.4 Cómo se Ejecuta Localmente

1. **Preparar variables de entorno y dependencias PHP:**
   ```bash
   cp .env.example .env
   # Configurar en .env: DB_*/DB2_* (SQL Server), GEMINI_API_KEY, GOOGLE_DRIVE_* y REDIS_*
   composer install
   ```
2. **Levantar infraestructura Backend + Nginx + Redis + Workers con Docker:**
   ```bash
   docker compose up -d --build
   # API REST disponible en: http://localhost:8080 (healthcheck: GET http://localhost:8080/health)
   # Ver estado y logs: docker compose ps && docker compose logs -f
   ```
   *(Nota: para pruebas rápidas solo del router HTTP sin workers ni Nginx puede ejecutarse `php -S localhost:8000 -t public/`).*
3. **Levantar el Frontend Next.js en modo desarrollo:**
   ```bash
   cd frontend
   npm ci
   npm run dev
   # Portal disponible en: http://localhost:3000
   ```
   *(Opcionalmente, para probar la imagen productiva del frontend en Docker: `docker compose --profile frontend up -d`, expuesta en `http://localhost:3100`).*
4. **Ejecutar validaciones, pruebas y portal documental:**
   ```bash
   php scripts/lint-php.php
   vendor/bin/phpunit
   # Pruebas de integración con Redis activo:
   RUN_REDIS_INTEGRATION=1 vendor/bin/phpunit --configuration phpunit.xml tests/Integration
   # Portal Docusaurus (opcional):
   cd website && npm ci && npm start
   ```

---

## 3. Respuestas a las Preguntas Clave

### 3.1 ¿Qué problema resuelve el sistema?

AudFact resuelve el problema de las **glosas (objeciones y rechazos de pago) en la facturación de dispensación de medicamentos e insumos médicos** de **Discolmets** (gestor farmacéutico nacional en Colombia) frente a las **EPS y aseguradoras** (actualmente 22 clientes activos en regímenes **POS** y **MIPRES**).

Cada entrega de medicamentos genera un expediente de soportes escaneados (**Fórmula Médica**, **Autorización**, **Acta de Entrega / Dispensa** firmada, y en MIPRES documentos adicionales como **Validador de Derechos** o **Testigo a Ruego**). Antes de radicar la factura ante la EPS, Discolmets debe asegurar que:
- Lo entregado físicamente coincida con lo formulado por el médico y lo autorizado por la EPS.
- Los documentos pertenezcan al paciente correcto, sean legibles, íntegros, no presenten alteraciones y cuenten con las firmas exigidas.
- Las cantidades entregadas no excedan lo prescrito/autorizado y la entrega ocurra dentro de la ventana de vigencia de la autorización.

Revisar manualmente miles de expedientes mensuales es lento, costoso y propenso a error humano. AudFact automatiza esta auditoría previa a la radicación combinando visión/extracción multimodal con IA (**Google Gemini**) y un motor determinista de reglas por cliente en PHP que contrasta los soportes contra la **Fuente de Verdad** transaccional (`Discolnet` en SQL Server), aprobando sin intervención los casos conformes (`completed`) y focalizando al equipo humano únicamente en las discrepancias reales (`manual_review`).

### 3.2 ¿Quién utiliza el sistema?

1. **Auditores médicos y analistas internos de cuentas médicas / facturación (Discolmets):** Usuarios principales del portal web. Lanzan auditorías individuales o por lotes, inspeccionan los expedientes marcados en `manual_review` comparando los hallazgos contra la imagen/PDF del soporte y toman decisiones de subsanación antes de radicar facturas ante la EPS.
2. **Líderes y coordinadores de auditoría / operaciones:** Configuran las reglas dinámicas y documentos obligatorios específicos de cada una de las 22 EPS (`audit-config`), supervisan el rendimiento mensual de conformidad por cliente y controlan el gasto de IA en USD/COP.
3. **Equipo técnico de Operaciones / Soporte / Ingeniería:** Monitorea en tiempo real el estado de los contenedores y colas (`/health`, `/metrics/async`, grafo SSE `/audit/flow/[id]`), opera la programación diaria en lote (`bin/schedule-daily-batches.php`) y administra/reprocesa eventos fallidos en la `Dead Letter Queue` (`/audit/dlq`).
4. **Asistentes y agentes de IA corporativos:** Consumen información estructurada de clientes, facturas, dispensaciones y adjuntos a través del webhook **MCP** (`app/wrap/webhook.php`).

### 3.3 ¿Cuáles son sus funcionalidades principales?

1. **Configuración dinámica de auditoría por EPS (`audit-config`):** Definición por cliente del catálogo documental exigido y de los campos a evaluar bajo 4 modalidades: **Exacta (`E`)**, **Semántica (`S`)**, **Regla de Negocio (`B`)** (sumatorias multi-ítem, topes de cantidades y días de vigencia) y **Visual (`V`)** (presencia de firmas autógrafas, huellas o sellos de entrega a domicilio).
2. **Auditoría automatizada individual (VIP) y masiva en lote (Batch / Cron):**
   - Reconciliación global 1:1 entre documentos lógicos requeridos y archivos adjuntos físicos (evitando ambigüedades o reutilización de soportes).
   - Validación estructural de PDFs/imágenes (límite de páginas, integridad binaria) y extracción estructurada multimodal con Google Gemini (`Structured Outputs`).
   - Evaluación campo a campo en `DocumentPolicyEngine` con homologación semántica agrupada asíncrona (`SemanticBatchContract`) para medicamentos, insumos y nombres de personas.
   - Persistencia transaccional idempotente del dictamen (`completed` vs `manual_review`) y sus hallazgos detallados (`COINCIDE`, `VALOR_DISTINTO`, `NO_ENCONTRADO`, `NO_CONCLUYENTE`, `OMITIDO`).
3. **Consulta de facturas, dispensaciones y visor unificado de soportes:** Búsqueda paginada de facturas pendientes de auditar, inspección del registro maestro de dispensación y descarga/previsualización transparente de adjuntos desde Google Drive o BLOB en SQL Server.
4. **Analítica operativa y control financiero de costos IA (`AudDispCosto`):** Dashboard de KPIs globales, reporte de rendimiento mensual por EPS (exportable), historial de documentos auditados y trazabilidad financiera por intento de auditoría en tokens, USD y COP aplicando la TRM oficial del día.
5. **Observabilidad en vivo, resiliencia y protocolo MCP:** Telemetría paso a paso mediante Server-Sent Events (SSE) visualizada como grafo interactivo, métricas de lag/PEL de Redis Streams, gestión y reproceso idempotente de `Dead Letter Queue` (DLQ), y herramientas MCP para agentes externos.

### 3.4 ¿Qué tecnologías utiliza?

| Capa | Tecnologías verificadas en el repositorio |
| --- | --- |
| **Backend & Workers** | **PHP 8.2** (`php:8.2.35-fpm-bookworm`), arquitectura MVC propia (`Core\*`, `App\*` bajo PSR-4), extensiones `sqlsrv` / `pdo_sqlsrv` `5.11.1` (MS ODBC 18), `apcu`, `zip`; librerías `guzzlehttp/guzzle` `^7.10`, `firebase/php-jwt` `^7.0`, `predis/predis` `^2.0`; binarios `poppler-utils` y `ghostscript`. |
| **Mensajería, Colas y Caché** | **Redis 7** (`redis:7-alpine`, persistencia AOF + scripts Lua atómicos) para **Redis Streams** (`XREADGROUP`), scheduler justo `FairAuditTaskQueue` (protocolo durable v2), control global de cuotas Gemini (`GeminiQuotaBudget`), caché de documentos/extracciones/semántica/TRM y rate limiting. |
| **Base de Datos** | **Microsoft SQL Server** consumido vía PDO con topología de doble conexión (`db2` para lecturas operativas y `default` para escrituras transaccionales y lecturas consistentes post-escritura). |
| **Inteligencia Artificial** | **Google Gemini API** (`v1beta/models/{model}:generateContent`) con JSON `responseSchema` estricto y `thinkingConfig` independiente para extracción multimodal y arbitraje semántico (modelo activo configurable, ej. `gemini-3.8-flash`). |
| **Frontend Web** | **Next.js `^15.2` (App Router)**, **React `19`**, **TypeScript `5.7`**, **Tailwind CSS `4`**, **Radix UI / shadcn/ui**, **TanStack React Query `^5.64`**, **Zustand `^5.0`**, **React Hook Form + Zod**, **XYFlow (`@xyflow/react` `^12.11`)** y **Lucide Icons**. |
| **Documentación** | **Docusaurus `3.10.2`** (React 19, Mermaid, KaTeX) en `website/` y especificaciones Markdown en `plans/` y `opt/`. |
| **Servidor Web, Contenedores y CI/CD** | **Nginx `1.25`**, **Docker & Docker Compose** (despliegue inmutable *Zero-Source* desde **GHCR**), **PHPUnit `10.x`** y **GitHub Actions** con runner self-hosted en LAN (`audfact-prod-lan`). |

### 3.5 ¿Qué dependencias externas tiene?

1. **Base de datos corporativa Microsoft SQL Server (`Discolnet`):** Dependencia crítica donde reside la Fuente de Verdad del ERP farmacéutico (vistas/tablas `vw_discolnet_dispensas`, `NIT`/`Clientes`, `AdjuntosDispensacion`) y las tablas donde AudFact escribe resultados, configuraciones y costos (`dbo.AudDispEst`, `AdjuntosDispensacionDetalle`, `DispensacionDetalleServicio`, `AudDisp`, `AudDispCampo`, `AudDispCampoCatalogo`, `AudDispCosto`).
2. **Google Gemini API (`generativelanguage.googleapis.com`):** Dependencia externa crítica de IA generativa multimodal para OCR/extracción estructurada de soportes médicos y evaluación de equivalencia semántica; protegida con presupuesto global de cuota, reintentos y circuit breaker.
3. **Google Cloud OAuth2 & Google Drive API v3 (`oauth2.googleapis.com`, `www.googleapis.com`):** Servicio externo de almacenamiento documental; el backend se autentica con credenciales de Service Account firmando assertions JWT (`RS256`) para descargar soportes cuyos binarios no están almacenados como BLOB directo en SQL Server.
4. **APIs externas de Tasa Representativa del Mercado — TRM Colombia (`CurrencyExchangeService`):**
   - **Proveedor primario:** *Datos Abiertos Colombia* — Socrata API v3 (`www.datos.gov.co`, dataset `32sa-8pi3` de la Superintendencia Financiera de Colombia).
   - **Proveedor secundario (fallback):** *DólarAPI Colombia* (`/v1/trm`).
   - *(Cuenta con caché Redis de 24h y tasa fija de contingencia local para no detener nunca el pipeline si no hay salida a internet).*
5. **GitHub & GitHub Container Registry (`github.com`, `ghcr.io`):** Infraestructura externa de integración continua, gestión centralizada de secretos/variables del entorno `production` y registro de imágenes Docker consumidas por el servidor productivo LAN (`172.16.0.3`).
