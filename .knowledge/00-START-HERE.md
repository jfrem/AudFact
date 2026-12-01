# Base de Conocimiento Técnica — AudFact (`00-START-HERE`)

> **Fecha de cierre:** 2026-12-01  
> **Rama base verificada:** `staging`  
> **Principio rector:** Todo el contenido de `.knowledge/` fue levantado empíricamente contrastando el código fuente, configuración Docker/CI/CD y datos reales del repositorio frente a la documentación previa (`README.md`, `BUSINESS.md`, `AGENTS.md`, `plans/*`).

---

## 1. Guía y Control de Cierre

### Objetivo
Servir como **punto de entrada e índice maestro** de `.knowledge/` para que cualquier integrante del equipo navegue con rapidez las 10 etapas del sistema, ubique rutas de lectura según su rol y mantenga sincronizada esta base de conocimiento conforme evoluciona **AudFact**.

### Actividades Realizadas
- [x] Verificar los 12 entregables completados en `.knowledge/01..10` (nombres, rutas y cobertura integral).
- [x] Definir rutas de lectura sugeridas según el rol del ingeniero u operador (Pregunta 1).
- [x] Construir el mapa completo de las 10 etapas separando estado productivo de cambios WIP en `staging` (Pregunta 2).
- [x] Establecer reglas prácticas de mantenimiento y actualización continua de `.knowledge/` (Pregunta 3).

---

## 2. Rutas de Lectura según tu Rol (Pregunta 1)

| Perfil / Objetivo | Secuencia recomendada |
| --- | --- |
| **Onboarding rápido (Día 1)** | `01-reconocimiento/overview.md` → `02-stack-tecnologico/technology-stack.md` → `03-arquitectura/architecture.md` → `10-apropiacion-tecnica/technical-handover.md` |
| **Desarrollo Backend / Pipeline IA** | `03-arquitectura/architecture-decisions.md` → `04-base-de-datos/database-model.md` → `06-reglas-de-negocio/business-rules.md` → `07-flujos-e2e/end-to-end-flows.md` → `10-apropiacion-tecnica/known-issues.md` |
| **Desarrollo Frontend (`Next.js`)** | `01-reconocimiento/overview.md` → `02-stack-tecnologico/technology-stack.md` → `05-funcionalidades/functional-modules.md` → `08-integraciones/integrations.md` *(sección Proxy BFF)* |
| **Negocio / Auditoría Clínica** | `01-reconocimiento/overview.md` → `05-funcionalidades/functional-modules.md` → `06-reglas-de-negocio/business-rules.md` → `10-apropiacion-tecnica/known-issues.md` |
| **DevOps / SRE / Soporte Producción** | `07-flujos-e2e/end-to-end-flows.md` → `08-integraciones/integrations.md` → `09-devops/ci-cd-deployment.md` → `10-apropiacion-tecnica/technical-handover.md` |

---

## 3. Mapa Maestro de las 10 Etapas (Pregunta 2)

| Etapa | Documento | Alcance principal verificado |
| --- | --- | --- |
| **01. Reconocimiento** | [`01-reconocimiento/overview.md`](./01-reconocimiento/overview.md) | Problema de negocio (prevención de glosas para Discolmets), actores, módulos del repo y ejecución local. |
| **02. Stack Tecnológico** | [`02-stack-tecnologico/technology-stack.md`](./02-stack-tecnologico/technology-stack.md) | Versiones exactas: PHP `8.2.35`, Next.js `15.2` / React `19`, Nginx `1.25`, Redis `7`, SQL Server `pdo_sqlsrv`, Gemini `3.8 Flash`, Ghostscript/Poppler y Docusaurus. |
| **03. Arquitectura** | [`03-arquitectura/architecture.md`](./03-arquitectura/architecture.md)<br/>[`03-arquitectura/architecture-decisions.md`](./03-arquitectura/architecture-decisions.md) | Híbrido MVC REST + Event-Driven Durable v2 sobre Redis Streams; los **12 ADRs activos** y fronteras de responsabilidad. |
| **04. Base de Datos** | [`04-base-de-datos/database-model.md`](./04-base-de-datos/database-model.md) | Segregación SQL Server `db2` (lectura) / `default` (escritura transaccional), tablas y vistas `Discolnet` y las **14 familias de claves Redis v2**. |
| **05. Funcionalidades** | [`05-funcionalidades/functional-modules.md`](./05-funcionalidades/functional-modules.md) | **7 módulos funcionales**, **36 rutas REST**, **13 controladores**, **14 vistas Next.js**, CLI (`schedule-daily-batches.php`, `audit-import.php`), exportación CSV/XLSX y **4 tools MCP**. |
| **06. Reglas de Negocio** | [`06-reglas-de-negocio/business-rules.md`](./06-reglas-de-negocio/business-rules.md) | Modalidades `POS`/`MIPRES`, regla `Autorizacion` (`N/R/S`), reconciliación `1:1`, filtros pre-Gemini (`14` causales), **6 `TipoCampo`**, **13 `TipoDato`**, ancla de cédula, cobertura `N:1`, `FactorConv`, `VigenciaEntrega`, `DUP` SHA-256 y sellado `AudDispEst`/`AdjuntosDispensacion`. |
| **07. Flujos End-to-End** | [`07-flujos-e2e/end-to-end-flows.md`](./07-flujos-e2e/end-to-end-flows.md) | Flujos VIP y Batch, motor durable v2 (`FairAuditTaskQueue`, `AuditTaskRunner`, `AuditTaskCommitter`, `Outbox`), `PrefetchGate`, olas semánticas, `AuditPersistenceQueue`, DLQ, `audit-execution-maintenance.php` y SSE dual. |
| **08. Integraciones** | [`08-integraciones/integrations.md`](./08-integraciones/integrations.md) | Gemini API (keys por carril, cuota, guardias), Google Drive JWT `RS256`, SQL Server resiliente, cascada TRM `datos.gov.co`/`dolarapi`, MCP `app/wrap/` y proxy BFF Next.js ↔ Nginx. |
| **09. DevOps y CI/CD** | [`09-devops/ci-cd-deployment.md`](./09-devops/ci-cd-deployment.md) | Zero-Source (`4` imágenes GHCR), `docker-compose.yml`, durabilidad AOF/`noeviction`, Husky (`pre-commit`/`pre-push`), CI/CD, preflight SQL, cutover, rollback DEC-11 y cron diario. |
| **10. Apropiación Técnica** | [`10-apropiacion-tecnica/known-issues.md`](./10-apropiacion-tecnica/known-issues.md)<br/>[`10-apropiacion-tecnica/technical-handover.md`](./10-apropiacion-tecnica/technical-handover.md) | Cierre de `ISS-01..ISS-03` en `staging` (guardia molecular, `PRODUCT` compartido entre pacientes, extracción en columnas complementarias, filtro dinámico de códigos en `quantity`, `MONEY=0` ausente, Fase 3/Ola 2, `GetDispensation` MCP) y validación 1:1 (`20/23 completed`); avisos (`ISS-04..ISS-05`), deuda (`TODO #3`, TLS SQL), testing y RCA en 5 capas. |

### Distinción clave: Código Productivo vs Trabajo Local en `staging`
- Los cambios locales en curso sobre `staging` posteriores a `b2f8481` (`SemanticBatchContract.php`, `TextNormalization.php`, `IdentityDocNormalizer.php`, `DocumentPolicyEngine.php`, `ExtractionPromptBuilder.php`, `FieldValueResolver.php`, `SemanticEvaluationStore.php`, `GetDispensation.php`, `capabilities.php`, `.agent/hooks.json` deshabilitado y los borradores `plans/sdd-optimizacion-semantica-tres-palancas.md` / `plans/sdd-identidad-molecular-cobertura-articulos.md`) están documentados explícitamente en [`06-reglas-de-negocio/business-rules.md`](./06-reglas-de-negocio/business-rules.md) y [`10-apropiacion-tecnica/known-issues.md`](./10-apropiacion-tecnica/known-issues.md) para no confundir el trabajo local validado en `staging` con lo ya publicado en `main`.

---

## 4. Gobernanza y Mantenimiento de `.knowledge/` (Pregunta 3)

1. **Cuándo actualizar `.knowledge/`:**
   - **Endpoints, controladores o vistas UI:** actualizar `05-funcionalidades/functional-modules.md`.
   - **Tablas SQL, índices o prefijos/TTLs de Redis:** actualizar `04-base-de-datos/database-model.md`.
   - **Reglas de auditoría, `TipoCampo`/`TipoDato`, prompts/contratos Gemini o severidades:** actualizar `06-reglas-de-negocio/business-rules.md`.
   - **Streams, workers, colas o manejo de fallos/DLQ:** actualizar `07-flujos-e2e/end-to-end-flows.md`.
   - **Integraciones externas, Dockerfiles, workflows CI/CD o secretos:** actualizar `08-integraciones/integrations.md` o `09-devops/ci-cd-deployment.md`.
   - **Cierre o aparición de incidentes/bugs (`ISS-*`):** actualizar `10-apropiacion-tecnica/known-issues.md`.
2. **Regla de oro documental:** No copiar especificaciones históricas de `plans/` sin verificarlas primero contra el código real vigente (`app/`, `core/`, `frontend/`, `docker-compose.yml`, `.github/workflows/`), manteniendo siempre el sincronismo exigido por `AGENTS.md` y la skill `audfact-docs-sync`.
