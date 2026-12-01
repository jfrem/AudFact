# 02 — Stack Tecnológico (`AudFact`)

> **Fecha de levantamiento:** 2026-11-30  
> **Fuentes verificadas:** `composer.json`, `composer.lock`, `frontend/package.json`, `frontend/package-lock.json`, `frontend/next.config.ts`, `website/package.json`, `docker/*`, `docker-compose.yml`, `phpunit.xml`, `.husky/*`, `.agent/hooks.json`

---

## 1. Guía y Control de la Etapa 02

### Objetivo
Comprender en detalle los lenguajes, versiones exactas, runtimes, frameworks, librerías de producción y desarrollo, extensiones nativas del sistema operativo y herramientas de calidad que conforman cada capa de **AudFact**, así como los módulos consumidores y las restricciones técnicas vigentes.

### Actividades Realizadas
- [x] **Auditar manifiesto y lockfile del backend (`composer.json` / `composer.lock`):** Verificadas las versiones instaladas (`guzzlehttp/guzzle` `7.11.0`, `firebase/php-jwt` `v7.0.5`, `predis/predis` `v2.4.1`, `phpunit/phpunit` `10.5.63`), scripts y mapeo PSR-4 (`App\`, `Core\`, `Tests\`).
- [x] **Inspeccionar los 4 Dockerfiles (`docker/*`):** Levantadas imágenes base exactas (`php:8.2.35-fpm-bookworm`, `composer:2`, `nginx:1.25-alpine`, `node:22-alpine`), drivers (`msodbcsql18`, `sqlsrv-5.11.1`, `pdo_sqlsrv-5.11.1`, `apcu`), binarios nativos (`ghostscript`, `poppler-utils`, `gettext-base`) y configuración de runtime (`memory_limit = 768M`).
- [x] **Revisar manifiesto y configuración del frontend (`frontend/`):** Clasificadas todas las dependencias de `package.json` / `package-lock.json` (`next` `15.5.15` en modo `standalone`, `react` `19.2.5`, `tailwindcss` `4.2.2`, `@tanstack/react-query` `5.99.0`, `zustand` `5.0.14`, `@xyflow/react` `12.11.0`, `zod` `3.25.76`, `react-hook-form` `7.72.1`).
- [x] **Revisar el stack del portal documental (`website/`):** Verificado Docusaurus `3.10.2` sobre React `19` y TypeScript `~6.0.2`, empaquetado estáticamente sobre `nginx:1.25-alpine`.
- [x] **Verificar motor de datos, colas y caché (`docker-compose.yml`, `core/`):** Confirmados Redis `7-alpine` con AOF (`appendfsync always`, `noeviction`), `Core\RedisClient` (Streams + Lua + modos standalone/sentinel/cluster) y `Core\Database` (PDO `sqlsrv` dual con UTF-8 y prepared statements nativos).
- [x] **Identificar herramientas de calidad, pruebas y hooks:** Mapeados PHPUnit `10.5.63`, `scripts/lint-php.php`, `scripts/validate-docs-mdx.mjs`, ESLint `9.39.4`, `tsc`, Husky (`pre-commit` y `pre-push`) y lifecycle hooks en `.agent/hooks.json`.

### Herramientas Utilizadas
- Lectura directa de manifiestos, lockfiles y Dockerfiles.
- Extracción determinista de versiones exactas desde `composer.lock` y `frontend/package-lock.json`.
- Cruce de consumidores reales en código mediante `git grep` sobre `app/` y `core/`.

### Criterio de Finalización Cumplido
- 100% de paquetes externos y binarios nativos inventariados con versión declarada, versión instalada en lockfile y archivos consumidores verificados.
- Las 7 preguntas clave del stack tecnológico respondidas con evidencia directa del repositorio.

---

## 2. Matriz Consolidada de Runtimes e Imágenes Base

| Servicio / Capa | Lenguaje / Motor | Imagen Base / Runtime | Puerto Interno / Host | Configuración Clave |
| --- | --- | --- | --- | --- |
| **API Backend & Pool de Workers (10 servicios)** | PHP `8.2.35` (`strict_types=1`) | `php:8.2.35-fpm-bookworm` (multi-stage con `composer:2`) | `:9000` (FastCGI interno) | `memory_limit=768M` en PHP; límite de contenedor `512M` (`1G` en extractores Gemini); `ENABLE_XDEBUG=0` por defecto. |
| **Reverse Proxy & Estáticos API** | Nginx `1.25` | `nginx:1.25-alpine` | `:80` → Host `:8080` | Renderizado dinámico de `nginx-ha.conf.template` vía `envsubst` (`NGINX_ENVSUBST_FILTER="AUDIT_"`), `read_timeout=3600s`. |
| **Broker de Eventos, Estado y Caché** | Redis `7.x` + Lua `5.1` | `redis:7-alpine` | `:6379` (interno Docker) | Persistencia mixta AOF (`--appendonly yes --appendfsync always`) + RDB (`--save 60 1000`), `--maxmemory-policy noeviction`. |
| **Portal Web ("Mesa de Evidencia")** | TypeScript `5.9` / Node.js `22` | `node:22-alpine` (`output: "standalone"`) | `:3000` → Host `:3100` (prod) / `:3000` (dev) | Usuario sin privilegios `nextjs`, `NEXT_TELEMETRY_DISABLED=1`, proxy SSR/API `/api/backend/*` hacia `INTERNAL_API_URL`. |
| **Portal Documental (`/docs/`)** | TypeScript `6.0` / MDX | Build: `node:22-alpine` → Runtime: `nginx:1.25-alpine` | `:80` (alias `audfact-docs`) | Compila `website/` + `plans/` + `README.md`/`BUSINESS.md`/`DESIGN.md` en bundle estático servido por Nginx. |
| **Base de Datos Transaccional** | T-SQL (SQL Server) | Instancia corporativa externa (`Discolnet`) | `:1433` (`DB_*` y `DB2_*`) | Driver cliente `msodbcsql18` + `pdo_sqlsrv 5.11.1` en UTF-8, `ATTR_EMULATE_PREPARES=false`. |

---

## 3. Inventario Detallado por Capa y Consumidores Reales

### 3.1 Backend PHP (`composer.json` / `composer.lock` y `core/`)

| Paquete / Módulo | Rango Declarado | Versión Lock | Rol Técnico y Consumidores Verificados en Código |
| --- | --- | --- | --- |
| `Core\*` (`core/`) | Propio (PSR-4) | In-tree | Micro-framework MVC sin dependencias pesadas: `Router`, `Route`, `Middleware`, `AuthMiddleware`, `Validator`, `Response`, `Env`, `Logger`, `Cache`, `RateLimit`, `Database`, `SqlServerConnectionExecutor`, `RedisClient`. |
| `ext-pdo` + `pdo_sqlsrv` / `sqlsrv` | `*` / PECL `5.11.1` | `5.11.1` | Conectividad nativa a SQL Server en `Core\Database`, `Core\SqlServerConnectionExecutor` y los 9 modelos de `app/Models/*` (incluyendo streams binarios `PDO::SQLSRV_ENCODING_BINARY` para BLOBs). |
| `guzzlehttp/guzzle` | `^7.10` | `7.11.0` | Cliente HTTP PSR-7/PSR-18 usado en `GeminiGateway.php` (llamadas a Gemini API), `GoogleDriveAuthService.php` (token OAuth2), `AttachmentDownloadService.php` (descarga Drive API v3) y `app/wrap/core/ApiClient.php` (MCP). *(Nota: `CurrencyExchangeService.php` usa `ext-curl` nativo).* |
| `firebase/php-jwt` | `^7.0` | `v7.0.5` | Firma criptográfica RS256 de Service Account JWT en `app/Services/GoogleDriveAuthService.php` para obtener access tokens de Google Drive sin SDK pesado de Google. |
| `predis/predis` | `^2.0` | `v2.4.1` | Cliente Redis puro en PHP encapsulado en `Core\RedisClient`: soporta `standalone`, `sentinel` y `cluster`, comandos de Redis Streams (`XADD`, `XREADGROUP`, `XACK`, `XPENDING`, `XCLAIM`, `XRANGE`) y ejecución atómica `EVAL` de scripts Lua. |
| `phpunit/phpunit` *(dev)* | `^10.0` | `10.5.63` | Suite de pruebas unitarias e integración (`tests/`), configurada en modo estricto (`failOnWarning`, `failOnRisky`, `beStrictAboutOutputDuringTests`). |

### 3.2 Extensiones PHP y Binarios del Sistema Operativo (`docker/Dockerfile`)

| Componente en SO / PHP | Tipo | Consumidor en AudFact | Impacto si falta |
| --- | --- | --- | --- |
| `msodbcsql18` + `unixodbc-dev` | Driver C Microsoft | `pdo_sqlsrv` / `sqlsrv` (`Core\Database`) | Falla total de conexión a SQL Server (`Discolnet` y persistencia de auditorías). |
| `ghostscript` (`gs`) + `fontconfig` + `poppler-data` | Binario OS + fuentes CJK/estándar | `DocumentPdfRasterizer` (motor primario) | Pierde reparación tolerante a fallos y sustitución de fuentes no incrustadas al rasterizar PDFs escaneados/malformados a JPEG para Gemini. |
| `poppler-utils` (`pdfinfo`, `pdftoppm`) | Binarios OS | `DocumentPdfRasterizer` (sonda + fallback) | Sin `pdfinfo` se pierde el conteo ultrarrápido (<5 ms) de páginas para aplicar `PDF_MAX_PAGES`; sin `pdftoppm` cae el motor secundario de rasterización. Si faltan ambos (`gs` y `pdftoppm`), la extracción de PDFs lanza excepción fatal. |
| `apcu` (PECL) | Extensión PHP memoria compartida | `Core\RateLimit` | Si Redis cae, `RateLimit` pierde el primer fallback en RAM por contenedor y degrada directo a bloqueo en disco (`/tmp/audfact-runtime/ratelimit`). |
| `zip` (`libzip-dev`) + `git` + `unzip` | Extensión PHP + binarios | `composer` en build y entrypoint | Necesarios para instalar/actualizar paquetes Composer sin red de desarrollo. |
| `gettext-base` (`envsubst`) | Binario OS | `docker-entrypoint.sh` y `nginx:1.25-alpine` | Impide inyectar variables de entorno en `www.conf.template` (PHP-FPM) y `nginx-ha.conf.template`. |
| `xdebug` (PECL condicional) | Extensión PHP debug | Solo si `ENABLE_XDEBUG=1` en build | Desinstalado/eliminado explícitamente en builds productivos (`ENABLE_XDEBUG=0`) para evitar penalización de CPU/latencia en workers. |

### 3.3 Frontend Web (`frontend/package.json` / `package-lock.json`)

| Categoría | Paquetes | Versión Lock | Rol en el Portal "Mesa de Evidencia" |
| --- | --- | --- | --- |
| **Framework & Core** | `next`, `react`, `react-dom`, `typescript` | `15.5.15` / `19.2.5` / `5.9.3` | App Router con `output: "standalone"`, rutas agrupadas `(dashboard)`, Route Handlers para healthcheck (`/api/health`) y proxy reverso interno (`/api/backend/[[...path]]`). |
| **Estilos & Sistema de Diseño** | `tailwindcss`, `@tailwindcss/postcss`, `tw-animate-css`, `class-variance-authority`, `clsx`, `tailwind-merge`, `next-themes`, `lucide-react` | `4.2.2` (Tailwind v4) | Tokens de color OKLCH en `app/globals.css`, modo claro/oscuro de alto contraste, variantes tipadas de componentes e iconografía semántica de estado. |
| **Primitivas UI Accesibles (shadcn/ui)** | `@radix-ui/react-{dialog,select,tabs,popover,tooltip,checkbox,switch,label,slot}`, `cmdk`, `sonner`, `react-day-picker` | Radix `1.x–2.x` | Modales de detalle/evidencia, selectores de EPS, filtros de rangos de fechas, command palette y notificaciones toast. |
| **Estado Remoto & Polling** | `@tanstack/react-query` | `5.99.0` | Caché declarativa, invalidación e intervalos de polling configurables (`NEXT_PUBLIC_POLLING_JOBS_MS`, `NEXT_PUBLIC_POLLING_HEALTH_MS`) en `frontend/lib/query/*`. |
| **Estado Cliente / Tiempo Real** | `zustand` | `5.0.14` | Store reactivo ligero (`store/use-audit-flow-store.ts`) alimentado por eventos SSE (`use-audit-telemetry.ts`). |
| **Visualización de Pipeline** | `@xyflow/react` | `12.11.0` | Construcción y renderizado interactivo del grafo dirigido (DAG) del ciclo de vida de cada auditoría (`lib/audit-flow/dag-builder.ts`, `/audit/flow/[id]`). |
| **Formularios, Esquemas y Utilidades** | `react-hook-form`, `@hookform/resolvers`, `zod`, `uuid` | `7.72.1` / `3.25.76` | Validación tipada de contratos REST y formularios (`lib/schemas/domain.ts`), más generación de `X-Idempotency-Key` UUID para lotes asíncronos. |

### 3.4 Portal de Documentación (`website/`)
- **Generador:** `@docusaurus/core` `3.10.2`, `@docusaurus/preset-classic` `3.10.2` y `@docusaurus/faster` `3.10.2` (bundler optimizado Rspack/SWC) sobre Node.js `>=20.0` (`node:22-alpine` en Docker).
- **Extensiones técnicas:** `@docusaurus/theme-mermaid` (diagramas de arquitectura/secuencia), `remark-math` `6.0.0` + `rehype-katex` `7.0.1` (fórmulas LaTeX) y `prism-react-renderer` `2.3.0`.

### 3.5 Herramientas de Calidad, Validación y Gobernanza

| Herramienta / Script | Ubicación | Qué valida |
| --- | --- | --- |
| **PHPUnit 10** | `phpunit.xml`, `tests/` | Pruebas unitarias de controladores, modelos, normalización, motor de políticas, contratos Gemini y pruebas de integración con Redis (`RUN_REDIS_INTEGRATION=1`). |
| **Linter paralelo de sintaxis PHP** | `scripts/lint-php.php` | Verifica `php -l` sobre todo el código fuente antes de tests y commits. |
| **Validador MDX Docusaurus** | `scripts/validate-docs-mdx.mjs` | Previene llaves `{}` o etiquetas sin escapar en `plans/*.md` y docs raíz que romperían el build de Docusaurus. |
| **Validador de Skills de Agentes** | `.agent/skills/_shared/scripts/validate-skills.mjs` | Verifica integridad de frontmatter, referencias y catálogo de `.agent/skills/`. |
| **ESLint 9 + TypeScript Compiler** | `frontend/eslint.config.mjs`, `npm run typecheck` | Reglas `eslint-config-next` y chequeo estático `tsc --noEmit` sin emisión. |
| **Git Hooks (Husky)** | `.husky/pre-commit`, `.husky/pre-push` | `pre-commit`: lint PHP sobre blobs staged, escaneo de secretos, contrato `.env.example`, skills y MDX. `pre-push`: working tree limpio, coincidencia con `HEAD` y suite PHPUnit en verde. |
| **Guardia anti-localhost en Bundle** | `docker/frontend.Dockerfile`, `.github/workflows/frontend-ci.yml` | Falla el build si `.next/static` contiene referencias hardcodeadas a `localhost:8080` o `127.0.0.1:8080`. |

---

## 4. Respuestas a las Preguntas Clave

### 4.1 ¿Qué lenguajes, versiones exactas de runtime e imágenes base ejecutan cada servicio del sistema?
- **Backend API y los 10 servicios de workers asíncronos:** **PHP `8.2.35`** sobre Debian Bookworm (`php:8.2.35-fpm-bookworm`), con `composer:2` como stage constructor.
- **Servidor web de entrada y servidor del portal documental:** **Nginx `1.25`** sobre Alpine (`nginx:1.25-alpine`).
- **Frontend interactivo y compilación de documentación:** **TypeScript `5.9` / `6.0`** ejecutado sobre **Node.js `22` LTS** (`node:22-alpine`).
- **Cola de eventos, bloqueos y caché:** **Redis `7`** (`redis:7-alpine`) con motor embebido **Lua `5.1`** para transaccionalidad atómica.
- **Persistencia relacional:** **SQL Server** corporativo consumido mediante ODBC 18 y T-SQL parametrizado.

### 4.2 ¿Por qué el backend usa un micro-framework MVC propio (`core/`) en lugar de Laravel/Symfony y qué paquetes externos delega a Composer?
El backend y los workers de larga duración (`bin/audit-worker.php`) requieren **arranque mínimo en memoria, control explícito del ciclo de vida de conexiones PDO/Redis en demonios CLI de larga ejecución** (decenas de réplicas concurrentes en contenedores de `512M`) y cero magia de contenedor IoC/ORM que oculte bloqueos o fugas de cursores en SQL Server. Por ello `core/` implementa en ~15 clases ligeras el enrutamiento, validación, respuestas JSON, logging con redacción PII, rate limit y acceso a datos, delegando a Composer **únicamente 3 paquetes de producción focalizados**:
1. `guzzlehttp/guzzle` (`7.11.0`) para transporte HTTP hacia Gemini, Google Drive y MCP.
2. `firebase/php-jwt` (`v7.0.5`) para autenticación JWT RS256 contra Google Cloud sin arrastrar `google/apiclient`.
3. `predis/predis` (`v2.4.1`) para comunicación completa con Redis Streams, Sentinel y Cluster sin depender de compilación específica de `ext-redis`.

### 4.3 ¿Qué extensiones nativas de PHP y binarios de sistema operativo son indispensables en el contenedor y qué falla si no están presentes?
- **`msodbcsql18` + `pdo_sqlsrv` / `sqlsrv` (`5.11.1`):** Indispensables; sin ellos ningún endpoint de lectura (`Discolnet`) ni el worker de persistencia pueden abrir conexión SQL Server.
- **`ghostscript` (`gs`) + `poppler-utils` (`pdfinfo`, `pdftoppm`) + `poppler-data` + `fontconfig`:** Críticos para la etapa de extracción documental (`DocumentPdfRasterizer`). `pdfinfo` mide en milisegundos el número de páginas para bloquear PDFs gigantes (`PDF_MAX_PAGES`), `ghostscript` rasteriza PDFs tolerando estructuras corruptas o fuentes faltantes, y `pdftoppm` actúa como fallback rápido. Si faltan ambos motores, ningún adjunto PDF puede convertirse a imagen para Gemini.
- **`apcu`:** Provee memoria compartida ultrarrápida para `Core\RateLimit` cuando Redis no responde.
- **`gettext-base` (`envsubst`) y `ext-zip`:** Necesarios para parametrizar plantillas de PHP-FPM/Nginx al arrancar el contenedor y soportar operaciones de Composer.

### 4.4 ¿Cómo está compuesto el stack del frontend (`frontend/`) y qué responsabilidad cumple cada librería clave?
Está construido sobre **Next.js `15.5.15` (App Router)** y **React `19.2.5`** compilado con `output: "standalone"` para producir una imagen Docker ligera autónoma (`node server.js`) que enruta todas las peticiones de navegador y SSR hacia el backend por la ruta interna `/api/backend/*` (eliminando acoplamiento de IPs/CORS en el bundle cliente):
- **UI y accesibilidad:** **Tailwind CSS v4** (paleta OKLCH de alto contraste estilo *Mesa de evidencia*) + primitivas **Radix UI / shadcn/ui** + `lucide-react` + `sonner`.
- **Datos remotos y sincronización:** **TanStack React Query (`5.99.0`)** gestiona lecturas paginadas, caché y polling adaptativo de jobs y salud.
- **Telemetría en vivo y grafos:** **Zustand (`5.0.14`)** almacena el flujo de eventos SSE de cada auditoría y **XYFlow (`@xyflow/react` `12.11.0`)** dibuja en tiempo real el DAG de ejecución por etapa/documento.
- **Formularios y contratos:** **React Hook Form (`7.72.1`)** + **Zod (`3.25.76`)** validan filtros de búsqueda, disparos de auditoría y edición de `audit-config`.

### 4.5 ¿Qué tecnologías sostienen el almacenamiento de datos, las colas asíncronas y la caché, y qué primitivas específicas emplean?
1. **SQL Server (PDO `sqlsrv` en topología dual):** Usa sentencias preparadas nativas (`ATTR_EMULATE_PREPARES = false`), codificación UTF-8, streams binarios (`SQLSRV_ENCODING_BINARY`) para adjuntos BLOB, separación física/lógica entre `db2` (lecturas operativas) y `default` (escrituras transaccionales y lectura post-escritura en `AuditStatusModel`), y reconexión fresca con reintentos `1/5/30 s` vía `SqlServerConnectionExecutor` para operaciones idempotentes.
2. **Redis 7 (`redis:7-alpine`):** Actúa simultáneamente como:
   - *Bus event-driven:* **Redis Streams** con grupos de consumidores (`XREADGROUP`) y reclamo periódico de mensajes pendientes abandonados (`PEL`).
   - *Coordinador transaccional v2:* **Scripts Lua atómicos (`EVAL`)** en `AuditStateStore`, `BatchJobStore`, `FairAuditTaskQueue`, `SemanticEvaluationStore` y `GeminiQuotaBudget` para garantizar planificación Round-Robin (`cap=1`), fences/receipts durables y control de concurrencia sin condiciones de carrera.
   - *Caché acotada con backpressure:* Caché temporal de BLOBs en tránsito (con compuerta de histéresis 90%/70%), caché de extracciones por SHA-256, caché semántica versionada y caché de TRM (24h).
3. **APCu + Filesystem:** Capas secundarias de degradación local para `Core\RateLimit`.

### 4.6 ¿Qué herramientas garantizan la calidad del código, pruebas automatizadas y documentación técnica en desarrollo y CI?
- **Backend:** `scripts/lint-php.php` (`php -l`) y **PHPUnit `10.5.63`** (pruebas unitarias puras más suite `tests/Integration` contra Redis real en `.github/workflows/ci.yml`).
- **Frontend:** `eslint` `9.39.4`, `tsc --noEmit`, `next build` y verificación grep anti-URLs locales sobre `.next/static` en `.github/workflows/frontend-ci.yml`.
- **Documentación y gobernanza:** **Docusaurus `3.10.2`** validado previamente con `scripts/validate-docs-mdx.mjs`, validador de skills (`validate-skills.mjs`), hooks Git en `.husky/{pre-commit,pre-push}` y hooks de ciclo de vida del agente en `.agent/hooks.json`.

### 4.7 ¿Existen deudas técnicas, fijaciones de versión críticas o restricciones de compatibilidad en el stack actual?
1. **TLS diferido temporalmente en SQL Server (`DB_ENCRYPT=no`, `TrustServerCertificate=yes`):** Documentado en `README.md`; el driver `msodbcsql18` exige TLS estricto por defecto, pero la infraestructura actual de SQL Server aún no cuenta con certificado verificable por CA interna.
2. **Cliente Redis en PHP puro (`predis/predis`) frente a `ext-redis` en C:** Facilita portabilidad multi-plataforma y soporte uniforme de Lua/Streams/Sentinel, aunque implica mayor overhead de CPU/serialización en cargas extremas de payloads grandes (mitigado por el presupuesto de 256 MiB y histéresis en `AuditDocumentCache`).
3. **Incompatibilidad de sintaxis MDX en documentación compartida:** Dado que `docker/docs.Dockerfile` copia `plans/*.md`, `README.md`, `BUSINESS.md` y `DESIGN.md` dentro de Docusaurus 3 (MDX v3), caracteres como `<`, `>` o `{}` fuera de bloques de código rompen la compilación si no se validan con `validate-docs-mdx.mjs`.
4. **Inconsistencia menor de transporte HTTP interno:** Conviven `GuzzleHttp` (Gemini, Drive, MCP) y `cURL` nativo (`CurrencyExchangeService`); ambos funcionan correctamente, pero mantienen dos configuraciones distintas de timeouts y enmascaramiento de errores.
5. **Autenticación pendiente en endpoints REST operativos:** Existe `Core\AuthMiddleware` (activo en `/audit/dlq*` y webhook MCP con `X-API-KEY`), pero la protección JWT/sesión sobre `/clients*`, `/invoices*`, `/dispensation*` y `/audit*` está diferida como deuda conocida de seguridad.
