# 10b — Handover Técnico y Guía Operativa (`AudFact`)

> **Fecha de levantamiento:** 2026-12-01  
> **Fuentes verificadas:** `composer.json`, `frontend/package.json`, `phpunit.xml`, `scripts/{lint-php.php,audit-import.test.mjs,sync-github-production-env.sh,setup-production-cron.sh}`, `app/Services/Audit/ResponseIADiskStore.php`, `.agent/skills/{audfact-incident-diagnosis,audfact-production-ops,audfact-runtime-docker}/SKILL.md`, `AGENTS.md`

---

## 1. Guía y Control de la Etapa 10 (Parte B: Handover Técnico)

### Objetivo
Proveer una **guía práctica de onboarding, validación local, diagnóstico RCA y reglas operativas críticas** para que cualquier ingeniero pueda desarrollar, depurar y operar **AudFact** con seguridad desde el primer día.

### Actividades Realizadas
- [x] Documentar comandos verificados de testing, linting, frontend y diagnóstico (`logs/responseIA`, PHPUnit unitario + integración Redis).
- [x] Consolidar el protocolo determinista de diagnóstico RCA en 5 capas y señales clave de `/health` y `/metrics/async`.
- [x] Recopilar las **reglas de oro y zonas frágiles** del sistema (contratos de identidad, Redis `noeviction`, sincronización `.env` → GitHub, locks y compatibilidad de imágenes).

---

## 2. Configuración y Validación del Entorno Local (Pregunta 3)

### 2.1 Comandos oficiales de verificación (verificados en `composer.json`, `phpunit.xml` y `frontend/package.json`)

| Ámbito | Comando | Propósito |
| --- | --- | --- |
| **Lint PHP (todo el repo)** | `composer lint` *(o `php scripts/lint-php.php`)* | Verifica sintaxis `php -l` en `app/`, `core/`, `public/`, `bin/` y `tests/`. |
| **Suite Unitaria PHPUnit** | `composer test` *(o `vendor/bin/phpunit --configuration phpunit.xml --testsuite Unit`)* | Ejecuta la suite unitaria completa (`failOnWarning="true"`, `failOnRisky="true"`). |
| **Contratos Redis v2 (aislado)** | `RUN_REDIS_INTEGRATION=1 vendor/bin/phpunit --configuration phpunit.xml tests/Integration` | Ejecuta pruebas reales contra Redis (requiere `appendonly yes`, `appendfsync always`, `noeviction`). |
| **Frontend Next.js** | `cd frontend && npm run typecheck && npm run lint && npm run build` | Valida TypeScript strict (`tsc --noEmit`), ESLint y compilación `standalone`. |
| **Validación de skills** | `node .agent/skills/_shared/scripts/validate-skills.mjs` | Obligatorio tras editar `.agent/skills/*` (`pre-commit` también lo exige). |
| **Arranque stack Docker local** | `docker compose up --build -d` *(añadir `--profile frontend --profile docs` si se requiere UI/Docusaurus en Docker)* | Levanta Nginx `:8080`, PHP-FPM, Redis y los 11 servicios de workers/mantenimiento. |

### 2.2 Depuración con `logs/responseIA` (`ResponseIADiskStore`)
- En desarrollo (`APP_ENV=development` y `AUDIT_RESPONSE_IA_ENABLED=1`), `GeminiGateway` persiste cada llamada `:generateContent` en `logs/responseIA/{disDetNro}_{status}_{timestamp}_{rand}.json` **redactando automáticamente `inlineData.data`** (conserva `data_sha256` y tamaño).
- **Seguridad en producción:** `ResponseIADiskStore` posee un *hard-deny* estricto (`if ($appEnv !== 'development') return false`), garantizando que nunca se escriban payloads clínicos en disco en `production`.

### 2.3 Cuidados con el árbol local y hooks
- Antes de desarrollar sobre `staging`, revisar `git status --short`: tras `b2f8481` hay cambios ya validados sin commitear en el pipeline semántico y MCP (`SemanticBatchContract.php`, `TextNormalization.php`, `IdentityDocNormalizer.php`, `DocumentPolicyEngine.php`, `ExtractionPromptBuilder.php`, `FieldValueResolver.php`, `SemanticEvaluationStore.php`, `GetDispensation.php`, `capabilities.php`, tests y docs/`.knowledge`), además de `.agent/hooks.json` deshabilitado (`ISS-04`), que deben ordenarse antes de hacer commit/push.
- Instalar hooks Husky localmente con `composer prepare-hooks` (`bash scripts/install-hooks.sh --install`). Recuerda que `pre-push` rechaza cualquier push si el árbol está sucio o si cambió `.env.example` sin acreditar sincronización en GitHub.

---

## 3. Protocolo Rápido de Diagnóstico de Incidentes (Pregunta 4)

Basado en `.agent/skills/audfact-incident-diagnosis/SKILL.md` (**principio rector: medir y capturar evidencia antes de reiniciar o mutar Redis/Docker**):

### Paso 0 — Triaje HTTP de solo lectura (`:8080`)
1. **`GET /health`:** Verifica latencia y conectividad de SQL `default`, SQL `db2`, `redis` y espacio en `disk`.
2. **`GET /metrics/async`:** Diagnóstico central del pipeline v2.
   - Si responde **`503`**: Redis caído o `audit:execution:version != 2`.
   - `executionMaintenance.heartbeatAgeMs > 10000` o `null`: `worker-execution-maintenance` caído → causa `503 audit_capacity_unavailable` al admitir auditorías e impide `resume`.
   - `documentCache >= 90%` o `prefetch_pauses` subiendo: el descargador está en **pausa intencional** por `AuditDocumentPrefetchGate` — investigar lentitud aguas abajo en `extraction`/Gemini, no en `downloader`.
   - `geminiBudget` cerca del tope o `executionScheduler.extraction/semantic.*.delayed` alto: saturación de cuota Gemini (`429`/cuota RPM/TPM).
   - `persistenceScheduler.pending` alto con `active` inmóvil: contención o bloqueos en SQL Server `default`.
   - `deadLetterDepth > 0`: inspeccionar `GET /audit/dlq` (requiere `X-API-KEY` o `Bearer` con `MCP_WEBHOOK_SECRET`).
3. **`GET /audit/jobs` y `GET /audit/jobs/{jobId}`:** Confirmar progreso real comparando **dos lecturas separadas ≥ 60 s** antes de declarar un lote estancado. *(Recordar que en `/metrics/async`, `jobs.pending` significa jobs sin auditorías creadas aún; usar `/audit/jobs/{id}` para ver `total`, `done`, `failed` y `failed_stage` real).*

### Comandos operativos clave (local o vía `Invoke-AudFactProdSsh.ps1` en `172.16.0.3`)
- **Verificar durabilidad Redis:** `docker compose exec -T php php bin/audit-execution-maintenance.php durability-check`
- **Reconciliar colas/planes/outbox sin mutar:** `docker compose exec -T php php bin/audit-execution-maintenance.php reconcile`
- **Modo drenaje seguro (detiene nueva admisión/batch pero deja terminar lo en curso):** `php bin/audit-execution-maintenance.php observe`
- **Pausa total / Reanudación:** `php bin/audit-execution-maintenance.php pause` / `resume` *(recordar que en `redis-cli` manual las claves llevan el prefijo `REDIS_PREFIX`, por defecto `audfact:`, el cual `Core\RedisClient` antepone automáticamente)*.

---

## 4. Reglas de Oro y Zonas Frágiles (Pregunta 5)

| Zona crítica | Regla innegociable | Por qué es frágil |
| --- | --- | --- |
| **Identidad SQL (`DisId` vs `FacNro`)** | `AudDispEst.FacNro` almacena **`DisDetNro`** (PK operativa); `FacSec` conserva **`DisId`**. No invertir ni usar `AdjDisId` para cruzar `NitDocumentos` (cruza por `NitMedDocId = AdjDisDocId AND NitSec = DisNitSec`). | Un cruce erróneo marca soportes de otros clientes o falla en silencio. |
| **Redis v2 (`noeviction` + AOF)** | Jamás habilitar políticas de evicción (`volatile-lru`, `allkeys-lru`). Mantener `appendonly yes`, `appendfsync always` y `maxmemory-policy noeviction`. | Si Redis evicta `audit:*:state`, reservas `disdetnro:*` o tareas de `FairAuditTaskQueue`, se pierden auditorías o se rompe la exclusividad `1:1`. |
| **Ranking de Fase 3 (`INV-1`)** | En `DocumentPolicyEngine::evaluateArticleSetField()`, `rankUnmatchedCandidates()` debe depender únicamente del estado congelado pre-Fase 3 (`$assignedBeforeSemantic`), nunca del mapa vivo mutado durante la Fase 3. | De lo contrario, `plan()` y `evaluateResolved()` generan pares distintos en la ola semántica y lanzan `semantic_result_missing`. |
| **Schema Gemini desde Redis** | Conservar `GeminiGateway::normalizeSchemaProperties()` para convertir `"properties" => []` en `stdClass` (`{}`). | `json_decode(..., true)` desde Redis transforma objetos vacíos en arrays PHP `[]`, causando HTTP `400` en Gemini API. |
| **Variables `.env` → GitHub** | Toda variable nueva agregada en PHP/Next.js debe ir simultáneamente a `.env.example`, `AGENTS.md` y GitHub Environment `production` (`scripts/sync-github-production-env.sh`), cuidando el tope de **100 variables** de GitHub. | `ci.yml` y `pre-commit` bloquean el commit si falta en `.env.example`, y `deploy-production.yml` regenera el `.env` remoto exclusivamente desde GitHub. |
| **Zero-Source y Proxy Frontend** | Nunca hornear `localhost:8080` en `NEXT_PUBLIC_*`, ni habilitar hot-reload en producción, ni añadir SQL Server a `docker-compose.yml`. | `frontend-ci.yml` y `deploy-production.yml` fallan si `.next/static` contiene URLs locales; PHP y workers corren código empaquetado. |
| **Rollback en producción (`DEC-11`)** | Nunca forzar rollback de datos si `rollback-batch-v2` aborta por jobs/reservas activas ni volver a imágenes sin `AuditDocumentInput.php`. | Corrompe reservas e impide recuperar misses de la caché documental acotada; corregir hacia adelante (*forward-fix*). |

---

## 5. Mapa de Referencia Rápida (`.knowledge/`)

| Documento | Qué consultar ahí |
| --- | --- |
| `01-reconocimiento/overview.md` | Propósito de negocio, actores, estructura del repo y arranque rápido |
| `02-stack-tecnologico/technology-stack.md` | Versiones exactas PHP, Node/Next.js, Nginx, Redis, SQL Server y dependencias |
| `03-arquitectura/architecture.md` y `architecture-decisions.md` | Capas MVC + EDA v2, 12 ADRs activos y límites de responsabilidad |
| `04-base-de-datos/database-model.md` | Modelo dual SQL Server `db2`/`default` + 14 familias de claves Redis v2 |
| `05-funcionalidades/functional-modules.md` | 7 módulos, 36 rutas REST, 14 vistas UI, CLI batch/import y 4 tools MCP |
| `06-reglas-de-negocio/business-rules.md` | POS/MIPRES, `Autorizacion`, reconciliación 1:1, 6 `TipoCampo`, 13 `TipoDato`, `VigenciaEntrega` y persistencia |
| `07-flujos-e2e/end-to-end-flows.md` | Flujos VIP, Batch, motor durable v2, olas semánticas, persistencia, DLQ, mantenimiento y SSE |
| `08-integraciones/integrations.md` | Gemini API, Google Drive JWT, SQL Server, TRM Colombia, MCP y proxy BFF Next.js |
| `09-devops/ci-cd-deployment.md` | Dockerfiles, `docker-compose.yml`, Husky, GitHub Actions, GHCR y runbook LAN `172.16.0.3` |
