# 03 — Registro de Decisiones de Arquitectura — ADRs (`AudFact`)

> **Fecha de levantamiento:** 2026-11-30  
> **Alcance:** Responde en detalle la **Pregunta Clave 6** de la Etapa 03 consolidando las decisiones arquitectónicas activas y verificadas en el código fuente actual.

---

## Índice Resumen de Decisiones Vigentes

| ID | Decisión Arquitectónica | Estado | Componentes Principales |
| --- | --- | --- | --- |
| **ADR-001** | Micro-framework MVC propio (`core/`) sin frameworks pesados | Aceptado | `core/*`, `public/index.php` |
| **ADR-002** | Integración directa SQL Server (`Discolnet`) con conexión dual (`db2`/`default`) y PDO efímero | Aceptado | `core/Database.php`, `core/SqlServerConnectionExecutor.php`, `app/Models/*` |
| **ADR-003** | Redis 7 (Streams + Lua + AOF `always` + `noeviction`) como bus, estado y caché unificados | Aceptado | `core/RedisClient.php`, `docker-compose.yml` |
| **ADR-004** | Protocolo de Ejecución Durable v2 con planificación justa Round-Robin (`cap=1`) y mantenimiento aislado | Aceptado | `FairAuditTaskQueue.php`, `AuditExecutionMaintenance.php` |
| **ADR-005** | Aislamiento de carriles `priority` (VIP) vs `batch` con presupuesto global único de cuota Gemini | Aceptado | `AuditEventPublisher.php`, `GeminiQuotaBudget.php`, `bin/audit-worker.php` |
| **ADR-006** | Desacoplamiento total de I/O HTTP en `policy` mediante homologación semántica asíncrona agrupada | Aceptado | `RulesEvaluationWorker.php`, `SemanticEvaluationWorker.php`, `SemanticBatchContract.php` |
| **ADR-007** | Almacenamiento documental híbrido (Drive + BLOB) con caché en tránsito acotada y compuerta 90/70 | Aceptado | `AttachmentDownloadService.php`, `AuditDocumentCache.php`, `AuditDocumentPrefetchGate.php` |
| **ADR-008** | Cola de persistencia particionada con slots estables por job (`AuditPersistenceQueue`) | Aceptado | `AuditPersistenceQueue.php`, `AuditPersistenceWorker.php` |
| **ADR-009** | Proxy reverso BFF en Next.js (`/api/backend/*`) y build `standalone` sin URLs de backend en cliente | Aceptado | `frontend/app/api/backend/[[...path]]/route.ts`, `docker/frontend.Dockerfile` |
| **ADR-010** | Despliegue productivo *Zero-Source* en LAN con imágenes GHCR, Nginx `least_conn` y PHP-FPM estático | Aceptado | `.github/workflows/deploy-production.yml`, `docker/*`, `docker-compose.yml` |
| **ADR-011** | Servidor MCP desacoplado como consumidor HTTP de la API REST interna | Aceptado | `app/wrap/*` |
| **ADR-012** | Seguridad perimetral con `AuthMiddleware` en DLQ/MCP y deuda controlada de autenticación de usuario (`TODO #3`) | Parcial / Deuda Activa | `core/AuthMiddleware.php`, `app/Routes/web.php` |

---

## Detalle de Decisiones Arquitectónicas (Pregunta 6)

### ADR-001: Micro-framework MVC propio (`core/`) en lugar de Laravel o Symfony
- **Contexto:** El sistema ejecuta simultáneamente decenas de contenedores worker CLI de larga vida (`512M` RAM) además del pool PHP-FPM, requiriendo control estricto de memoria, cursores PDO `sqlsrv` y sockets Redis sin sobrecarga de arranque ni contenedores IoC complejos.
- **Decisión:** Mantener un núcleo propio ligero en `core/` (~15 clases PSR-4 sin dependencias externas) e incorporar únicamente librerías puntuales (`guzzle`, `php-jwt`, `predis`).
- **Alternativas descartadas:** Laravel / Symfony completo (mayor huella de memoria por worker, abstracciones ORM propensas a retener conexiones o cursores abiertos sobre vistas legacy de SQL Server).
- **Trade-offs:** Máximo rendimiento, transparencia y huella mínima, a cambio de mantener internamente utilidades base como `Router`, `Validator` y `AuthMiddleware`.

### ADR-002: Topología dual de conexiones SQL Server (`db2` / `default`) y PDO fresco por operación
- **Contexto:** AudFact lee datos maestros y adjuntos pesados de un ERP en producción (`Discolnet`) mientras persiste resultados transaccionales; además, en demonios CLI de larga duración las conexiones TCP inactivas hacia SQL Server suelen cortarse o degradarse.
- **Decisión:** Separar lecturas operativas hacia `db2` y escrituras hacia `default` (con excepción deliberada en `AuditStatusModel`, que lee de `default` con fallback a `db2` para garantizar consistencia *read-your-writes*), ejecutando cada operación en `SqlServerConnectionExecutor` con conexión PDO fresca y reintentos `1/5/30 s` exclusivamente para modos `READ` e `IDEMPOTENT_WRITE`.
- **Alternativas descartadas:** Conexión singleton persistente en workers (causaba errores fatales por sockets muertos) o lectura post-escritura desde réplica secundaria sin consistencia inmediata.
- **Trade-offs:** Elimina fallos por conexiones obsoletas y aísla carga de lectura, asumiendo el ligero costo de handshake TCP en operaciones puntuales.

### ADR-003: Redis 7 con AOF estricto y scripts Lua como bus de eventos, coordinador y caché
- **Contexto:** Coordinar múltiples etapas asíncronas, contadores de completitud documental, colas justas, cuotas de API y cachés entre más de 100 procesos PHP concurrentes requiere operaciones atómicas de baja latencia sin pérdidas ante reinicios.
- **Decisión:** Adoptar Redis 7 (`redis:7-alpine`) configurado obligatoriamente con `--appendonly yes`, `--appendfsync always` y `--maxmemory-policy noeviction` (verificado por `durability-check`), ejecutando todas las transiciones críticas de estado y poda de streams mediante scripts Lua atómicos (`EVAL`).
- **Alternativas descartadas:** RabbitMQ/Kafka adicionales (mayor complejidad operativa para un despliegue LAN en servidor único) o Redis volátil con política `allkeys-lru` (riesgo de desalojar estados de planes o recibos de tareas activas).
- **Trade-offs:** Infraestructura compacta y atomicidad garantizada; exige acotar rigurosamente en aplicación el uso de RAM de cachés temporales (`AuditDocumentCache`) para no llenar la memoria bajo `noeviction`.

### ADR-004: Ejecución Durable v2 con `FairAuditTaskQueue` (Round-Robin `cap=1`) y mantenimiento separado
- **Contexto:** En una cola FIFO simple sobre streams, un lote masivo de una EPS acaparaba todos los workers dejando en espera los lotes posteriores, y mezclar reparación de tareas vencidas con llamadas HTTP largas complicaba la recuperación ante caídas.
- **Decisión:** Implementar el protocolo único v2 (`AuditExecutionConfig::VERSION = 2`) con `FairAuditTaskQueue` (FIFO dentro de cada job, Round-Robin entre jobs con `DEFAULT_JOB_SLOTS = 1`, leases con *fencing tokens* y *receipts* idempotentes) y extraer toda tarea de *housekeeping* (heartbeat, outbox, reparación de leases/jobs y GC paginado) al servicio dedicado `worker-execution-maintenance`.
- **Alternativas descartadas:** Consumir directamente de `XREADGROUP` sin planificador por job (inanición entre clientes) o ejecutar GC/reparación dentro de los mismos workers de IA.
- **Trade-offs:** Equidad predecible multi-cliente y recuperación determinista ante crashes, a cambio de mayor complejidad en estructuras de estado Redis y dependencia del heartbeat de mantenimiento para admitir carga nueva.

### ADR-005: Aislamiento de carriles VIP (`priority`) vs Masivo (`batch`) con cuota Gemini compartida
- **Contexto:** Los auditores humanos que disparan una auditoría individual interactiva (`POST /audit/single`) necesitan respuesta en decenas de segundos, incluso mientras corren jobs nocturnos o diarios de miles de facturas (`POST /audit/async`).
- **Decisión:** Duplicar físicamente los streams (`*.priority` vs `*.batch`) y desplegar pools separados de workers (`--priority-only` y `--batch-only`) en descarga, extracción y semántica, reservando además 25% de la caché documental para VIP, pero gobernando todas las llamadas a IA mediante un único `GeminiQuotaBudget` compartido por proyecto/modelo.
- **Alternativas descartadas:** Un solo stream compartido (alta latencia interactiva) o contadores de cuota independientes por carril (riesgo de exceder el límite real RPM/TPM de Google AI Studio y provocar cascadas `429`).
- **Trade-offs:** Latencia interactiva protegida sin violar los límites globales del proveedor IA; requiere mayor número de contenedores activos en `docker-compose.yml`.

### ADR-006: Evaluación de políticas libre de HTTP y homologación semántica asíncrona por olas
- **Contexto:** Invocar a Gemini síncronamente desde `RulesEvaluationWorker` bloqueaba workers de CPU barata durante segundos de red, multiplicaba llamadas individuales duplicadas y dificultaba el control de cuotas.
- **Decisión:** Hacer que `RulesEvaluationWorker` (`policy`) sea 100% determinista en PHP puro: recolecta candidatos pendientes (`SemanticCandidateCollector`), persiste un plan en `SemanticEvaluationStore` (con deduplicación *single-flight* y caché contextual v6 compartida entre pacientes para `PRODUCT` y aislada por `document_context` para `PERSON`) y delega las llamadas remotas en lotes (`SemanticBatchContract`) a `SemanticEvaluationWorker`, reanudando `policy` cuando llega `semantic_resolved`. Erradicar por completo la ruta individual legacy v1 (`clean-rebuild-policy`).
- **Alternativas descartadas:** Llamadas HTTP inline dentro de `DocumentPolicyEngine` (bloqueo de workers y divergencia de prompts).
- **Trade-offs:** Escalado independiente entre cómputo PHP y llamadas LLM con fuente única de contrato (`SemanticBatchContract`), introduciendo un salto adicional de eventos Redis cuando hay candidatos nuevos no cacheados.

### ADR-007: Almacenamiento híbrido de adjuntos y caché en tránsito con histéresis 90/70
- **Contexto:** Los soportes históricos viven como columnas BLOB en SQL Server mientras los recientes residen en Google Drive; pasar binarios multimillonarios directamente en eventos de Redis Streams agotaría la RAM.
- **Decisión:** Soportar ambos orígenes transparentemente en `AttachmentDownloadService` (exigiendo `bytes === DATALENGTH` en BLOBs), guardar los bytes temporalmente en `AuditDocumentCache` (tope global 256 MiB / 1024 entradas), regular la ingesta con `AuditDocumentPrefetchGate` (pausa al 90%, reanuda al 70%), borrar el binario apenas termina la extracción y re-descargar desde origen validando `SHA-256` si expiró.
- **Alternativas descartadas:** Embeber base64 dentro del payload de los streams Redis (explosión de memoria en AOF/PEL) o usar sistema de archivos compartido NFS entre contenedores.
- **Trade-offs:** Memoria Redis acotada y predecible sin volúmenes compartidos entre workers; en picos extremos puede re-descargar algún adjunto expirado de forma segura.

### ADR-008: Cola de persistencia con slots estables por job (`AuditPersistenceQueue`)
- **Contexto:** Cuando decenas de extractores terminan simultáneamente auditorías de un mismo lote, escribir todas a la vez contra `AudDispEst` y `AdjuntosDispensacion` genera contención de locks/deadlocks en SQL Server.
- **Decisión:** Canalizar todo `rules_evaluated` exclusivamente por `AuditPersistenceQueue`, que asigna un número fijo de slots concurrentes por job en Redis (default `2`/`6`), mantiene orden FIFO por slot y libera el turno en la misma operación de cierre o paso a DLQ.
- **Alternativas descartadas:** Publicar `rules_evaluated` directo a un stream libre con 16 workers compitiendo sin límite por job.
- **Trade-offs:** Protege la estabilidad transaccional del SQL Server corporativo permitiendo a la vez paralelismo entre jobs distintos.

### ADR-009: BFF Proxy en Next.js (`/api/backend/*`) y bundle libre de URLs internas
- **Contexto:** En despliegues LAN y contenedores, acoplar la URL del backend en variables `NEXT_PUBLIC_*` obliga a recompilar imágenes por entorno y expone puertos internos o problemas de CORS en los clientes.
- **Decisión:** Compilar Next.js en modo `standalone` haciendo que tanto el navegador como SSR consuman rutas relativas `/api/backend/*`, resueltas en runtime por el Route Handler `app/api/backend/[[...path]]/route.ts` hacia `INTERNAL_API_URL` (`http://nginx` en Docker), bloqueando en CI/build cualquier aparición de `localhost:8080` en `.next/static`.
- **Alternativas descartadas:** Llamadas CORS directas desde el navegador al puerto `:8080` de Nginx con URLs inyectadas en tiempo de compilación.
- **Trade-offs:** Portabilidad total de la imagen `audfact-frontend` entre entornos y superficie de red simplificada, añadiendo un salto ligero HTTP local dentro de la red Docker.

### ADR-010: Producción *Zero-Source* en LAN con imágenes GHCR, Nginx `least_conn` y PHP-FPM estático
- **Contexto:** El servidor productivo vive en red interna LAN (`172.16.0.3`) sin exposición SSH pública a internet y debe impedir modificaciones manuales de código en caliente (*configuration drift*).
- **Decisión:** Construir y publicar imágenes etiquetadas por SHA en GHCR (`audfact-php` con artefactos de build purgados, `audfact-nginx` con `public/` embebido y balanceo `least_conn`, `audfact-frontend`), configurar PHP-FPM en *static pool* y desplegar mediante el runner self-hosted `audfact-prod-lan` que purga el código fuente del host dejando únicamente `docker-compose.yml`, `.env` generado desde GitHub Secrets/Variables y `logs/`.
- **Alternativas descartadas:** Hacer `git pull` + `docker compose build` en el servidor productivo (deriva de código, exposición de credenciales de repositorio y rollbacks lentos).
- **Trade-offs:** Inmutabilidad total y rollback determinista en minutos cambiando `AUDFACT_IMAGE_TAG`; requiere sincronizar estrictamente toda nueva variable de entorno en GitHub antes de desplegar.

### ADR-011: Integración MCP como capa adaptadora sobre la API REST
- **Contexto:** Se requería exponer consultas operativas a agentes de IA corporativos bajo Model Context Protocol sin duplicar consultas SQL ni validaciones.
- **Decisión:** Implementar `app/wrap/` como un adaptador ligero JSON-RPC 2.0 autenticado con `MCP_WEBHOOK_SECRET` cuyas herramientas invocan internamente los endpoints REST existentes mediante `ApiClient`.
- **Alternativas descartadas:** Conectar las tools MCP directamente a los modelos SQL Server.
- **Trade-offs:** Cero duplicación de reglas y mantenimiento mínimo, a cambio de una llamada HTTP loopback interna por invocación de tool.

### ADR-012: Seguridad perimetral actual y deuda técnica controlada (`TODO #3`)
- **Contexto:** El sistema nació operando dentro de una red LAN corporativa controlada, priorizando primero la resiliencia del pipeline masivo y la protección de endpoints destructivos/externos.
- **Decisión:** Proteger las operaciones administrativas críticas (`/audit/dlq`, `/audit/dlq/reprocess` vía `Core\AuthMiddleware`) y el webhook MCP mediante secreto compartido (`X-API-KEY` / `Bearer` con comparación en tiempo constante `hash_equals`), aplicando `RateLimit` distribuido y CORS estricto en producción, mientras se mantiene registrada explícitamente en `app/Routes/web.php:33` la deuda técnica (`TODO #3`) de incorporar autenticación JWT/sesión de usuarios para las rutas operativas `/clients*`, `/invoices*`, `/dispensation*` y `/audit*`.
- **Trade-offs:** Evita bloqueos operativos en la LAN interna actual, pero constituye un requisito indispensable de seguridad antes de cualquier exposición fuera del perímetro interno.
