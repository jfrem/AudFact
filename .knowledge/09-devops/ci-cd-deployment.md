# 09 — DevOps, CI/CD y Despliegue (`AudFact`)

> **Fecha de levantamiento:** 2026-11-30  
> **Fuentes verificadas:** `docker-compose.yml`, `docker/{Dockerfile,nginx.Dockerfile,nginx-ha.conf.template,nginx.conf,frontend.Dockerfile,docs.Dockerfile,docs-nginx.conf,docker-entrypoint.sh,php-fpm-pool.conf.template}`, `.github/workflows/{ci.yml,frontend-ci.yml,publish-images.yml,deploy-production.yml}`, `.husky/{pre-commit,pre-push}`, `scripts/{setup-production-cron.sh,sync-github-production-env.sh}`, `.env.example`, `.agent/skills/{audfact-production-ops,audfact-runtime-docker}/SKILL.md`

---

## 1. Guía y Control de la Etapa 09

### Objetivo
Documentar la **infraestructura Docker, automatización de calidad (hooks locales + CI), pipelines de publicación/despliegue en GitHub Actions y operación en producción LAN** bajo el modelo *Zero-Source*, detallando imágenes, servicios, durabilidad de Redis, gestión de secretos/variables y procedimientos seguros de deploy y rollback.

### Actividades Realizadas
- [x] **Inspeccionar Dockerfiles y `docker-compose.yml`:** Verificadas las 4 imágenes (`audfact-php`, `audfact-nginx`, `audfact-frontend`, `audfact-docs`), perfiles (`frontend`, `docs`), 15 servicios runtime (incluyendo 11 servicios de workers/mantenimiento) y parámetros de durabilidad Redis.
- [x] **Inspeccionar compuertas locales y CI:** Verificados `.husky/pre-commit`, `.husky/pre-push`, `.github/workflows/ci.yml` y `.github/workflows/frontend-ci.yml`.
- [x] **Inspeccionar publicación GHCR y despliegue en producción:** Verificados `.github/workflows/publish-images.yml` y `.github/workflows/deploy-production.yml` sobre runner self-hosted (`audfact-prod-lan`, `nodo1` en `172.16.0.3`).
- [x] **Inspeccionar gobernanza de entorno y secretos:** Verificados `.env.example`, generación dinámica de `.env` en producción y `scripts/sync-github-production-env.sh`.
- [x] **Inspeccionar operación continua (logs, `/docs/`, cron):** Verificados `docker-entrypoint.sh`, `Core\Logger` en producción, `docker/docs.Dockerfile` + `docs-nginx.conf` y `scripts/setup-production-cron.sh`.

### Herramientas Utilizadas
- Lectura directa de manifiestos Docker, templates Nginx/PHP-FPM, workflows GitHub Actions, hooks Git y scripts Bash de automatización.

### Criterio de Finalización Cumplido
- Cobertura completa de imágenes, réplicas, durabilidad, pipelines CI/CD, modelo Zero-Source y runbook de deploy/rollback.
- Las 6 preguntas clave respondidas con valores, comandos y rutas exactas del repositorio.

---

## 2. Arquitectura de Contenedores, Imágenes y Durabilidad (`docker-compose.yml` — Pregunta 1)

### 2.1 Las 4 Imágenes Inmutables (Zero-Source)
En producción, el host (`admon@172.16.0.3:/home/admon/audfact-prod`) **no almacena código fuente**: únicamente conserva `docker-compose.yml`, el `.env` generado dinámicamente y la carpeta `./logs`. Todo el código vive compilado dentro de 4 imágenes alojadas en **GHCR**:

| Imagen GHCR (`ghcr.io/jfrem/*`) | Dockerfile | Base y contenido empaquetado | Notas operativas clave |
| --- | --- | --- | --- |
| **`audfact-php`** | `docker/Dockerfile` | `php:8.2.35-fpm-bookworm` + `msodbcsql18` + `sqlsrv-5.11.1` + `pdo_sqlsrv` + `apcu` + `zip` + `poppler-utils` + `ghostscript` + `fontconfig` | `ENABLE_XDEBUG=0` en prod; `memory_limit=768M`; copia `vendor/` (composer `--no-dev --optimize-autoloader`), `app/`, `core/`, `public/`, `bin/`. |
| **`audfact-nginx`** | `docker/nginx.Dockerfile` | `nginx:1.25-alpine` | Usa `docker/nginx-ha.conf.template` (con `envsubst` sobre `AUDIT_*`) y assets estáticos de `public/`. |
| **`audfact-frontend`** | `docker/frontend.Dockerfile` | `node:22-alpine` (multi-stage) | Compila Next.js con `output: "standalone"`; verifica en build que `.next/static` no contenga `localhost:8080` ni `127.0.0.1:8080`. Corre en puerto interno `3000` (host `AUDFACT_FRONTEND_HOST_PORT=3100`). |
| **`audfact-docs`** | `docker/docs.Dockerfile` | `node:22-alpine` → `nginx:1.25-alpine` | Compila Docusaurus (`website/`) ingiriendo `plans/`, `README.md`, `BUSINESS.md`, `DESIGN.md` bajo `/docs/`. Perfil opcional `docs`. |

### 2.2 Topología de Servicios y Defaults en `docker-compose.yml`

| Servicio | Perfil | Comando / Puerto | Réplicas default | Límites (RAM / CPU) |
| --- | --- | --- | --- | --- |
| `frontend` | `frontend` | `node server.js` (`3100:3000`) | 1 | — |
| `nginx` | default | Nginx (`8080:80`) | 1 | — |
| `php` | default | PHP-FPM (`:9000`, `pm = static`, `pm.max_children = 10`, `request_terminate_timeout = ${AUDIT_FPM_TERMINATE_TIMEOUT}s`) | **`5`** | `512M` / `0.5` |
| `redis` | default | `redis:7-alpine` (`:6379`) | 1 | `${REDIS_CONTAINER_MEMORY:-28G}` |
| `docs` | `docs` | Nginx Docusaurus (`audfact-docs:80`, proxied vía `/docs/`) | 1 | — |
| `worker-execution-maintenance` | default | `php bin/audit-execution-maintenance.php run` | **`1`** | `512M` / `0.5` |
| `worker-orchestrator` | default | `php bin/audit-worker.php orchestrator` | `${AUDIT_WORKER_ORCHESTRATOR_REPLICAS:-12}` | `512M` / `0.5` |
| `worker-batch` | default | `php bin/audit-worker.php batch` | `${AUDIT_WORKER_BATCH_REPLICAS:-4}` | `512M` / `0.5` |
| `worker-downloader-vip` | default | `php bin/audit-worker.php downloader --priority-only` | `${AUDIT_WORKER_DOWNLOADER_VIP_REPLICAS:-4}` | `512M` / `0.5` |
| `worker-downloader-batch` | default | `php bin/audit-worker.php downloader --batch-only` | `${AUDIT_WORKER_DOWNLOADER_REPLICAS:-16}` | `512M` / `0.5` |
| `worker-extraction-vip` | default | `php bin/audit-worker.php extraction --priority-only` | `${AUDIT_WORKER_EXTRACTION_VIP_REPLICAS:-6}` | **`1G`** / **`0.8`** |
| `worker-extraction-batch` | default | `php bin/audit-worker.php extraction --batch-only` | `${AUDIT_WORKER_EXTRACTION_BATCH_REPLICAS:-36}` | **`1G`** / **`0.8`** |
| `worker-normalizer` | default | `php bin/audit-worker.php normalizer` | `${AUDIT_WORKER_NORMALIZER_REPLICAS:-4}` | `512M` / `0.5` |
| `worker-policy` | default | `php bin/audit-worker.php policy` | `${AUDIT_WORKER_POLICY_REPLICAS:-12}` | `512M` / `0.5` |
| `worker-semantic-vip` | default | `php bin/audit-worker.php semantic --priority-only` | `${AUDIT_WORKER_SEMANTIC_VIP_REPLICAS:-3}` | `512M` / `0.5` |
| `worker-semantic-batch` | default | `php bin/audit-worker.php semantic --batch-only` | `${AUDIT_WORKER_SEMANTIC_BATCH_REPLICAS:-12}` | `512M` / `0.5` |
| `worker-persistence` | default | `php bin/audit-worker.php persistence` | `${AUDIT_WORKER_PERSISTENCE_REPLICAS:-16}` | `512M` / `0.5` |

- **Regla estricta de durabilidad Redis v2:** Tanto `docker-compose.yml` como `deploy-production.yml` y `audit-execution-maintenance.php durability-check` exigen `--appendonly yes`, `--appendfsync always`, `--maxmemory-policy noeviction`, `--save 60 1000` y volumen persistente `redis_data:/data`. *(Nota: una fila heredada en `.agent/skills/audfact-runtime-docker/SKILL.md` menciona `volatile-lru`, pero el runtime real y el código v2 prohíben evicción).*

---

## 3. Compuertas de Calidad Locales (Husky) y CI (Pregunta 2)

### 3.1 Git Hooks Locales (`.husky/`)
- **`.husky/pre-commit`** *(inspecciona únicamente archivos staged con delimitador NUL y `git show :file`)*:
  1. **Lint PHP (`php -l`)** sobre cada `.php` staged.
  2. **Escaneo de secretos** en el diff staged (`PRIVATE KEY`, claves `AIza...`, literales `password/secret/api_key/access_token`) con redacción segura en consola.
  3. **`composer validate --strict`** si cambiaron `composer.json`/`composer.lock`.
  4. **Contrato `.env.example`:** Todo `getenv()`/`Env::get()` en PHP y `process.env.*` en `frontend/` debe existir en `.env.example`.
  5. **Validación de skills:** Ejecuta `node .agent/skills/_shared/scripts/validate-skills.mjs` si se tocó `.agent/skills/`.
  6. **Validación MDX (Docusaurus):** Ejecuta `node scripts/validate-docs-mdx.mjs --staged` si cambiaron `plans/**/*.md`, `README.md`, `BUSINESS.md` o `DESIGN.md`.
- **`.husky/pre-push`**:
  1. Exige **árbol de trabajo 100% limpio** (`git status --porcelain -uall`) y coincidencia exacta entre el commit enviado y `HEAD`.
  2. Ejecuta **`phpunit --configuration phpunit.xml --testsuite Unit`**.
  3. Si algún commit saliente modificó `.env.example`, exige acreditación explícita (`CONFIRMO` en TTY o `CONFIRM_ENV_SYNC=1`) de que las variables/secretos fueron sincronizados en GitHub `production`.

### 3.2 Workflows de Integración Continua (`.github/workflows/`)
- **`ci.yml` (`CI - AudFact`, en `push` a `main/Dev/staging` y `PR` a `main/staging`):**
  - Job **`lint`**: PHP 8.2 + `pdo_sqlsrv`, `php -l` paralelo en todo el repo, `composer validate --strict`, validación estructural de directorios, **paridad estricta entre el registro de `bin/audit-worker.php` y los servicios `worker-*` en `docker-compose.yml`** (prohíbe `docker-compose.prod.yml`), detección de secretos hardcodeados, **suite unitaria PHPUnit** completa y **validación completa del contrato `.env.example`**.
  - Job **`redis-integration`**: Levanta `redis:7-alpine` configurado con `appendonly yes appendfsync always maxmemory-policy noeviction` y ejecuta `RUN_REDIS_INTEGRATION=1 vendor/bin/phpunit --configuration phpunit.xml tests/Integration`.
- **`frontend-ci.yml` (`Frontend CI - AudFact`):** Node 22, `npm ci`, `npm run typecheck`, `npm run build` y guardia que bloquea el build si `.next/static` embebe `localhost:8080` o `127.0.0.1:8080`.

---

## 4. Publicación GHCR y Pipeline de Despliegue Zero-Source (Pregunta 3)

```mermaid
flowchart LR
    PUSH["Push / Merge a main"] --> CI["1. CI - AudFact + Frontend CI"]
    CI -- "success en main" --> PUB["2. Publish Images - AudFact<br/>Build & Push a ghcr.io (:SHA y :latest)"]
    PUB -- "completed + success" --> DEP["3. Deploy Production - AudFact<br/>Runner self-hosted [audfact-prod-lan, nodo1]"]
```

1. **`publish-images.yml` (`Publish Images - AudFact`):** Tras `CI - AudFact` exitoso en `main` (o `workflow_dispatch`), construye y publica en `ghcr.io` las 4 imágenes etiquetadas dualmente con `:<RELEASE_SHA>` y `:latest`.
2. **`deploy-production.yml` (`Deploy Production - AudFact`):** Se ejecuta en el **runner self-hosted dentro de la LAN** (`runs-on: [self-hosted, audfact-prod-lan, nodo1]`, entorno GitHub `production`) bajo el modelo **Zero-Source**:
   - Solo copia `docker-compose.yml` a `$DEPLOY_DIR` (`/home/admon/audfact-prod`).
   - Genera `$DEPLOY_DIR/.env` desde GitHub Environment Secrets/Variables (`umask 077`, `chmod 600`), forzando `APP_ENV=production` y excluyendo intencionalmente `AUDIT_RESPONSE_IA_ENABLED`.
   - Autentica en GHCR con `GITHUB_TOKEN`, descarga imágenes con `docker compose pull` y levanta contenedores con `docker compose --profile frontend --profile docs up -d --no-deps --no-build`.

---

## 5. Gestión de Variables, Secretos y Contrato GitHub ↔ Código (Pregunta 4)

- **Regla de gobernanza (`AGENTS.md` + `ci.yml` + `pre-commit` + `pre-push`):**
  1. Toda clave nueva leída en PHP (`Env::get`/`getenv`) o Next.js (`process.env`) debe declararse en `.env.example` o CI/pre-commit rechazan el cambio.
  2. Antes de hacer push a `main`, debe sincronizarse en GitHub Environment `production` mediante `gh variable set` / `gh secret set` o **`scripts/sync-github-production-env.sh`** (`--dry-run` / `--apply`), que clasifica automáticamente secretos (`DB_USER`, `DB_PASS`, `DB2_USER`, `DB2_PASS`, `GEMINI_API_KEY`, `GOOGLE_DRIVE_PRIVATE_KEY`, `MCP_WEBHOOK_SECRET`, `REDIS_PASSWORD`) vs variables no sensibles sin imprimir valores, excluyendo claves solo-desarrollo como `AUDIT_RESPONSE_IA_ENABLED`.
  3. **Validaciones duras en `deploy-production.yml`:**
     - Exige `GEMINI_QUOTA_SCOPE` distinto de `'UNCONFIGURED'` y enteros positivos en `GEMINI_QUOTA_RPM`, `GEMINI_QUOTA_TPM`, `GEMINI_QUOTA_RPD`, `GEMINI_QUOTA_MAX_INFLIGHT` (`1..128`).
     - Exige `DB_HOST` y `DB2_HOST` limpios (sin `\instancia` ni `,puerto`; `DB_PORT=1433`) y `DB_ENCRYPT=no` + `DB_TRUST_SERVER_CERT=yes` hasta remediar TLS SQL Server.
     - Construye dinámicamente `ALLOWED_ORIGINS` agregando `http://localhost:3000,http://172.16.0.3:${FRONTEND_HOST_PORT}` e inyecta `AUDFACT_IMAGE_TAG=${IMAGE_TAG}`.

---

## 6. Secuencia de Despliegue Seguro, Mantenimiento y Rollback (Pregunta 5)

### 6.1 Despliegue normal (`operation=deploy`)
1. **Preflight SQL Server:** Ejecuta `SELECT 1` (`LoginTimeout=5`) contra `default` y `db2` dentro de un contenedor efímero con el `.env` recién generado antes de detener nada.
2. **Asegurar Redis v2:** Verifica `redis` sin recrearlo, crea marca `/data/execution-durable-v2`, aplica `appendonly yes`, `appendfsync always`, `maxmemory-policy noeviction` y fija `${REDIS_PREFIX}audit:execution:version = 2`.
3. **Barrera de cutover:** Ejecuta `bin/audit-execution-maintenance.php pause`, espera hasta `30 s` a que termine cualquier `schedule-daily-batches.php`, detiene `php` y todos los workers (`docker stop -t 30`) y purga posibles contenedores heredados `worker-downloader`.
4. **Migración y reparación idempotente:** Ejecuta `migrate-batch-v2 --clear-claims`, `repair-jobs` y `reconcile`.
5. **Orden estricto de actualización:** Verifica que la imagen nueva contenga `AuditDocumentInput.php`, levanta primero `worker-extraction-vip` y `worker-extraction-batch` (validando su Image ID exacto), ejecuta `protocol`, levanta el resto del stack (`--profile frontend --profile docs --no-build`), espera hasta `30 s` por un heartbeat fresco ejecutando **`ctl resume`**, y finalmente corre los **Health Checks** (bundle sin `localhost:8080`, `:8080/health`, `:8080/docs/`, `:3100/api/health`, `:3100/api/backend/health` y `:3100/clients`).

### 6.2 Rollback controlado (`operation=rollback` + `image_tag=<SHA>`)
1. **Precheck sobre imagen destino:** Descarga `${PHP_IMAGE}:${IMAGE_TAG}` y verifica que incluya `AuditDocumentInput.php`; si no lo tiene, **bloquea el rollback** para no perder recuperación ante caché acotada.
2. **Pausa y rollback de esquema:** Antes de sobrescribir `docker-compose.yml`, ejecuta `ctl pause`, detiene servicios v2 y corre `ctl rollback-batch-v2`. Bajo la regla **DEC-11 (forward-fix only)**, si existen jobs activos o reservas `disdetnro:*`, `rollback-batch-v2` aborta el rollback y relanza el stack v2 en pausa para corregir hacia adelante sin corromper datos.
3. Si revierte datos con éxito, regenera `.env` con el SHA destino, levanta el stack y reanuda (`ctl resume` + health check).

---

## 7. Logs, Sitio de Documentación (`/docs/`) y Cronjobs Operativos (Pregunta 6)

- **Estrategia de Logs (`docker/docker-entrypoint.sh` + `docker-compose.yml`):**
  - El directorio `./logs` del host se monta en `/var/www/html/logs` en `php` y todos los workers.
  - Con `APP_ENV=production`, `Core\Logger` escribe directamente a `stderr` (capturado por Docker y `catch_workers_output = yes` en PHP-FPM) en lugar de archivos rotativos locales, y `ResponseIADiskStore` queda bloqueado por *hard-deny* en código.
- **Documentación Humana (`/docs/`):**
  - El servicio opcional `docs` (`--profile docs`, alias de red `audfact-docs`) sirve el build estático de Docusaurus en el puerto `80` interno usando `docker/docs-nginx.conf` (`location /docs/ { alias /usr/share/nginx/html/; }`). `nginx-ha.conf.template` hace proxy inverso dinámico de `^~ /docs/` hacia `audfact-docs:80`.
- **Cronjobs diarios (`scripts/setup-production-cron.sh`):**
  - Configura de forma idempotente en el `crontab` del host 4 ejecuciones diarias por defecto (`"0 11,15,19,23 * * *"` UTC = **06:00 AM, 10:00 AM, 02:00 PM y 06:00 PM Colombia**):
    `cd $DEPLOY_DIR && docker compose exec -T php php bin/schedule-daily-batches.php --limit=${CRON_LIMIT:-3000} >> $DEPLOY_DIR/logs/cron-batch.log 2>&1`
