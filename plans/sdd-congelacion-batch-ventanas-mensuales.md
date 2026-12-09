# SDD — Congelación Batch Incremental por Ventanas Mensuales (`SDD-BATCH-MONTHLY-WINDOWS-001`)

- **Identificador:** `SDD-BATCH-MONTHLY-WINDOWS-001`
- **Fecha:** `2026-12-09`
- **Perfil:** Completo (Riesgo Alto — afecta generación batch en producción sobre `worker-batch` y lecturas SQL Server `db2`; sin migración SQL/Redis ni cambio de contratos externos)
- **Estado:** Borrador para análisis y aprobación
- **Política aplicada:** `clean-rebuild-policy` (Refactorización incremental — Alternativa mínima Opción A-1)

---

## Clasificación del Cambio (Triage)

| Dimensión | Valor |
| --- | --- |
| Tipo | Refactor |
| Riesgo | Alto (`[CONFIRMADO]` afecta la generación de lotes en producción en `worker-batch`, la interacción con el lock de generación `DEC-12` y el patrón de consultas sobre `db2`) |
| Persistencia afectada | No (`[CONFIRMADO]` no se modifican tablas ni columnas SQL Server, ni claves ni estructura JSON de Redis `job:{id}:state` ni `job:{id}:candidates`) |
| Contrato externo afectado | No (`[CONFIRMADO]` `POST /audit/async`, `GET /audit/jobs`, `GET /audit/jobs/{jobId}`, `batch_requested`, `audit_created` y `batch_created` mantienen exactamente sus esquemas actuales) |
| Cambio arquitectónico | No (`[CONFIRMADO]` conserva intacta la arquitectura durable `SDD-BATCH-001` de congelación única en `job:{id}:candidates` + despacho por chunks; encapsula la partición mensual en `AuditBatchOrchestrator::freezeCandidates()`) |
| Producción afectada | Sí (`[CONFIRMADO]` réplicas `worker-batch` en `nodo1` LAN) |
| Requiere 0.3.1 (cobertura de abstracciones) | No (`[CONFIRMADO]` no reemplaza ningún mapeo estático por una abstracción dinámica) |

---

## FASE 0 — Descubrimiento Empírico Obligatorio

### 0.1 Perímetro de Impacto

| Archivo | Ruta | Categoría | Propósito | Líneas Afectadas | Verificado por Lectura |
| --- | --- | --- | --- | --- | --- |
| `AuditBatchOrchestrator.php` | `app/Services/Audit/AuditBatchOrchestrator.php` | `MODIFIED` | Particionar `[dateFrom, dateTo]` en ventanas mensuales contiguas dentro de `freezeCandidates()`, renovar el lock antes y después de cada consulta SQL, deduplicar por `Dispensa`, aplicar corte temprano al alcanzar el límite y enriquecer el log estructurado con `windows_total`, `windows_scanned` y `max_window_sql_ms`. | `415-491` + helpers privados `buildMonthlyWindows()` y `resolveCursorDate()` | Sí (`1-978` leído completo) |
| `FakeBatchInvoicesModel.php` | `tests/Support/FakeBatchInvoicesModel.php` | `MODIFIED` | Filtrar `$this->invoices` por rango `[dateFrom, dateTo]` sobre `DisFecSol` (prefijo `YYYY-MM-DD`) cuando la fila posea fecha válida, preservando compatibilidad con `$cursor` y `array_slice(..., $limit)`. | `32-65` | Sí (`1-80` leído) |
| `AuditBatchOrchestratorTest.php` | `tests/Services/Audit/AuditBatchOrchestratorTest.php` | `MODIFIED` | Añadir pruebas unitarias de congelación multi-mes (límites exactos de mes y año bisiesto, corte temprano por `limit` y `MAX_FREEZE_LIMIT`, deduplicación por `Dispensa`, cadencia `W + 1` de `renewJobGenerationLock`, salto de meses previos con cursor v1, propagación de `HYT00` con `epoch` en ventana intermedia y campos de observabilidad sin NIT crudo). | Nuevos métodos al final del archivo | Sí (`1-100`, `155-210`, `290-360`, `390-455`, `1045-1095`, `1110-1170` leídos) |
| `InvoicesModel.php` | `app/Models/InvoicesModel.php` | `IMPACTED` | Recibe múltiples invocaciones acotadas `[windowFrom, windowTo]` desde `freezeCandidates()` con `PDO::SQLSRV_ATTR_DIRECT_QUERY => true` y `PDO::SQLSRV_ATTR_QUERY_TIMEOUT = 300`; su código no cambia. | `120-226`, `261-356` (solo lectura) | Sí (`1-357` leído completo) |
| `BatchRequestedWorker.php` | `app/Services/Audit/Pipeline/BatchRequestedWorker.php` | `INSPECTED` | Invoca `AuditBatchOrchestrator::enqueueBatch()` y valida `DEC-12` (`assertFreezeTimeoutFitsLockWindow()`); no requiere modificación. | N/A | Sí (`1-264` leído completo) |
| `BatchJobStore.php` | `app/Services/Audit/Pipeline/BatchJobStore.php` | `INSPECTED` | `storeFrozenCandidates()` (`STORE_FROZEN_CANDIDATES_LUA`), `readFrozenCandidates()`, `commitChunkCheckpoint()`, `markContinuationDispatched()`, `sealJob()`, `publishEmptyBatch()`, `MIGRATE_JOB_KEY_LUA` y `ROLLBACK_JOB_KEY_LUA` permanecen intactos. | N/A | Sí (`520-620`, `1520-1625`, `1720-1790`, `2470-2540` leídos) |
| `AuditEventConsumer.php` | `app/Services/Audit/Pipeline/AuditEventConsumer.php` | `INSPECTED` | Mantiene `$nonRetryable` para `JobGenerationFailedException` con causa `SqlServerOperationException` (`HYT00` hacia DLQ) y log estructurado de inicio (`run()`). | N/A | Sí (`30-70`, `200-230`, `630-810` leídos) |
| `AuditExecutionConfig.php` | `app/Services/Audit/Pipeline/AuditExecutionConfig.php` | `INSPECTED` | Provee `freezeQueryTimeoutSeconds()` (`300`), `batchLockTtlSeconds()` (`1800`) y `jobStaleAfterSeconds()` (`21600`); sin nuevas variables de entorno. | N/A | Sí (`170-213` leído) |
| `BatchChunkState.php` | `app/Services/Audit/BatchChunkState.php` | `INSPECTED` | Estructura inmutable de chunk sin alteraciones. | N/A | Sí (`1-76` leído completo) |
| `AuditController.php` | `app/Controllers/AuditController.php` | `INSPECTED` | Endpoints `POST /audit/async`, `GET /audit/jobs` y `GET /audit/jobs/{jobId}` (`formatJobStatus()`) permanecen sin cambios. | N/A | Sí (`395-480`, `575-630` leídos) |
| `schedule-daily-batches.php` | `bin/schedule-daily-batches.php` | `INSPECTED` | Sigue enviando un único job anual (`YYYY-01-01` hasta hoy) por cliente, delegando el particionamiento mensual a `AuditBatchOrchestrator::freezeCandidates()`. | N/A | Sí (`1-269` leído completo) |
| `BatchRequestedWorkerTest.php` | `tests/Services/Audit/Events/BatchRequestedWorkerTest.php` | `INSPECTED` | Todos sus casos usan rango de 1 mes (`2026-06-01`..`2026-06-30`); sin regresión. | N/A | Sí (`1-120`, `530-650` leídos) |
| `BatchGenerationRecoveryRedisTest.php` | `tests/Integration/BatchGenerationRecoveryRedisTest.php` | `INSPECTED` | Todos sus casos usan rango de 1 mes (`2026-06-01`..`2026-06-30`) y filas con `DisFecSol = 2026-06-12...`; mantiene `getCalls() === 1`. | N/A | Sí (`60-155` leído) |
| `docker-compose.yml` | `docker-compose.yml` | `INSPECTED` | Define servicio `worker-batch` (`AUDIT_WORKER_BATCH_REPLICAS:-4`, `512M`); sin cambios. | N/A | Sí (`135-185` leído) |
| `.env.example` | `.env.example` | `INSPECTED` | Contiene `AUDIT_BATCH_LOCK_TTL_SECONDS=1800`, `AUDIT_BATCH_FREEZE_QUERY_TIMEOUT_SECONDS=300`, `AUDIT_BATCH_PENDING_RECLAIM_IDLE_MS=1800000`; sin variables nuevas. | N/A | Sí (`135-176` leído) |
| `deploy-production.yml` | `.github/workflows/deploy-production.yml` | `INSPECTED` | Propaga las variables `AUDIT_BATCH_*` sin requerir adiciones en GitHub Environment `production`. | N/A | Sí (`1-100`, `455-525` leídos) |

#### Criterio de Cierre del Perímetro

| Método de Búsqueda | Patrón | Resultado | Evidencia |
| --- | --- | --- | --- |
| Búsqueda por símbolo | `storeFrozenCandidates\|readFrozenCandidates\|candidates_frozen\|candidates_count\|next_candidate_offset\|getInvoicesForAuditBatch` | Consumidores únicamente en `AuditBatchOrchestrator.php`, `BatchJobStore.php`, `InvoicesModel.php`, `FakeBatchInvoicesModel.php` y `InvoicesModelTest.php` | `Select-String` sobre `app/**/*.php` y `bin/*.php` |
| Búsqueda por importación/require | `use App\Services\Audit\AuditBatchOrchestrator` / `BatchChunkState` | Consumidores en `BatchRequestedWorker.php`, `AuditBatchOrchestratorTest.php`, `BatchRequestedWorkerTest.php`, `BatchGenerationRecoveryRedisTest.php` | `Select-String` sobre `app/**/*.php` y `tests/**/*.php` |
| Búsqueda textual | `freezeQueryTimeout\|MAX_RETRIES\|markJobFailed\|JobGenerationFailedException` | Trazada la ruta completa de timeout SQL `300 s` (`HYT00` -> `AuditEventConsumer` -> `BatchJobStore::markJobFailed()`) | `Select-String` sobre `app/Services/Audit/*.php` y `app/Services/Audit/Pipeline/*.php` |
| Búsqueda en configuración | `AUDIT_BATCH_FREEZE_QUERY_TIMEOUT\|AUDIT_EVENT_MAX_RETRIES\|AUDIT_BATCH_LOCK\|AUDIT_BATCH_PENDING_RECLAIM` | Presentes en `.env.example` (`147-155`), `docker-compose.yml` (`138-161`) y `AuditExecutionConfig.php` (`174-193`) | `Select-String` sobre `.env.example` y `docker-compose.yml` |
| Búsqueda en tests | `*Batch*` y `getCalls\|calls\|FakeBatchInvoicesModel\|2026-` | Inventariados 13 archivos de prueba batch y verificados los rangos de fechas en `AuditBatchOrchestratorTest.php`, `BatchRequestedWorkerTest.php` y `BatchGenerationRecoveryRedisTest.php` | `Get-ChildItem -Recurse tests -Filter '*Batch*'` + `Select-String` |
| Búsqueda en workflows/CI | `AUDIT_BATCH_FREEZE_QUERY_\|AUDIT_BATCH_LOCK_TTL_\|worker-batch` | Confirmada propagación de variables en `.github/workflows/deploy-production.yml` (`458-510`) sin nuevas claves | `Select-String` sobre `docker-compose.yml` y `.github/workflows/deploy-production.yml` |

---

### 0.2 Grafo de Dependencias Acopladas

| Archivo Afectado | Dependencia | Ruta Dependencia | Línea(s) | Relación | Mecanismo | Tipo de Consumidor |
| --- | --- | --- | --- | --- | --- | --- |
| `AuditBatchOrchestrator` | `BatchRequestedWorker` | `app/Services/Audit/Pipeline/BatchRequestedWorker.php` | `163-178` | Directa | Estática (`enqueueBatch`) | Repositorio local |
| `AuditBatchOrchestrator` | `InvoicesModel` | `app/Models/InvoicesModel.php` | `261-356` | Directa | Estática (`getInvoicesForAuditBatch`) | Repositorio local |
| `AuditBatchOrchestrator` | `BatchJobStore` | `app/Services/Audit/Pipeline/BatchJobStore.php` | `523-539`, `1398` | Directa | Estática (`storeFrozenCandidates`, `publishEmptyBatch`, `renewJobGenerationLock`) | Repositorio local |
| `AuditBatchOrchestrator` | `AuditExecutionConfig` | `app/Services/Audit/Pipeline/AuditExecutionConfig.php` | `189-193` | Directa | Estática (`freezeQueryTimeoutSeconds`) | Repositorio local |
| `BatchRequestedWorker` | `audit-worker.php` | `bin/audit-worker.php` | `123-156` | Directa | Operacional (`php bin/audit-worker.php batch`) | Repositorio local |
| `BatchRequestedWorker` | `AuditController::async` / `schedule-daily-batches.php` | `app/Controllers/AuditController.php`, `bin/schedule-daily-batches.php` | `397-480`, `214-228` | Transitiva | Contractual (stream `audit.batch.inbox`, evento `batch_requested`) | Repositorio local |
| `AuditBatchOrchestrator` | Suites unitarias e integración | `tests/Services/Audit/AuditBatchOrchestratorTest.php`, `tests/Services/Audit/Events/BatchRequestedWorkerTest.php`, `tests/Integration/BatchGenerationRecoveryRedisTest.php` | `65`, `68`, `63` | Directa | Estática (inyección de `FakeBatchInvoicesModel`) | Repositorio local |
| `AuditBatchOrchestrator` | Consumidores externos | N/A | N/A | Ninguna (`[CONFIRMADO]` clase interna de servicio sin endpoints públicos directos; verificada búsqueda en `app/`, `bin/` y `public/`) | N/A | Ninguno |

---

### 0.3 Análisis de Impacto Inverso (Regresiones)

| Cambio Propuesto | Componente Afectado | Ruta:Línea | Tipo de Regresión | Corrección |
| --- | --- | --- | --- | --- |
| Invocar `getInvoicesForAuditBatch()` múltiples veces en rangos multi-mes | `FakeBatchInvoicesModel::getInvoicesForAuditBatch()` | `tests/Support/FakeBatchInvoicesModel.php:32-65` | `Test` | Filtrar `$this->invoices` por rango `[dateFrom, dateTo]` comparando el prefijo `YYYY-MM-DD` de `DisFecSol` antes de aplicar `$cursor` y `array_slice(..., $limit)`. |
| Iterar por ventanas mensuales cuando un job v1 migrado trae `$freezeCursor !== null` | `AuditBatchOrchestrator::freezeCandidates()` | `app/Services/Audit/AuditBatchOrchestrator.php:428` | `Runtime` / `Data` | Extraer `YYYY-MM-DD` de `$freezeCursor['date']` mediante `resolveCursorDate($freezeCursor)`, omitir ventanas con `windowTo < cursorDate`, enviar `$freezeCursor` únicamente en la primera ventana elegible y `null` en las posteriores. |
| Acumular resultados de múltiples consultas SQL en `$compact` | `AuditBatchOrchestrator::freezeCandidates()` | `app/Services/Audit/AuditBatchOrchestrator.php:478-484` | `Data` | Deduplicar por `Dispensa` no vacía (`$seenDispensas`) manteniendo preservación de filas con `Dispensa` vacía para su registro/descarte en `resolveInvoiceIdentity()`. |
| Renovar el lock alrededor de cada ventana SQL | `testFreezeExecutesSqlOnceAndChunksFromCandidatesAndEnforcesFencingEpoch()` | `tests/Services/Audit/AuditBatchOrchestratorTest.php:326` | `Test` | Ejecutar `renewLockOrFail()` una vez antes del bucle y una vez inmediatamente después de cada consulta SQL; para 1 mes mantiene exactamente la secuencia `['renew', 'sql', 'renew']`. |
| Particionar por mes calendario | Pruebas de rango de 1 mes (`AuditBatchOrchestratorTest`, `BatchGenerationRecoveryRedisTest`) | `tests/Services/Audit/AuditBatchOrchestratorTest.php:320`, `tests/Integration/BatchGenerationRecoveryRedisTest.php:145` | `Test` | `buildMonthlyWindows('2026-06-01', '2026-06-30')` produce exactamente 1 ventana `['2026-06-01', '2026-06-30']`, preservando `getCalls() === 1`. |

---

### 0.4 Verificación de Semántica de Herramientas

| Herramienta | Regla Relevante | Tipo de Evidencia | Evidencia | Cambio Compatible |
| --- | --- | --- | --- | --- |
| PHP 8.2 `DateTimeImmutable` | `createFromFormat('!Y-m-d', $date)` con `!` reinicia la hora a `00:00:00`; `modify('last day of this month')` calcula el último día exacto (28, 29, 30 o 31) sin desbordamiento | Estática + Documental | Uso estándar PHP 8.2; cubre años bisiestos (`2028-02-29`) | Sí |
| SQL Server (`sqlsrv` PDO) + `InvoicesModel` | Filtro `d.DisFecSol >= CAST(:dateFromD AS date) AND d.DisFecSol < DATEADD(day, 1, CAST(:dateToD AS date))` con `PDO::SQLSRV_ATTR_QUERY_TIMEOUT` | Estática + Empírica | `app/Models/InvoicesModel.php:136, 307-310`; prueba empírica en producción (`2026-12-08`) con `24/24` ventanas mensuales sin `HYT00` | Sí |
| Redis Lua (`STORE_FROZEN_CANDIDATES_LUA`) | Empuja candidatos en bloques de 500 elementos a `job:{id}:candidates`, fija `candidates_frozen = true` y valida `generation_epoch` | Estática | `app/Services/Audit/Pipeline/BatchJobStore.php:1582-1609` | Sí |
| PHPUnit `10.5.63` | Suite unitaria ejecutada con `php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml` | Empírica | Ejecución verificada en sesión (`Tests: 1542, Assertions: 9107, Skipped: 162, exit 0`) | Sí |
| GitHub Actions CI (`ci.yml`) | Valida sintaxis PHP, `composer validate --strict`, PHPUnit, integración Redis y cobertura en `.env.example` | Estática | `.github/workflows/ci.yml:32-165` | Sí (sin nuevas variables de entorno) |

---

### 0.5 Matriz de Entornos de Ejecución

| Entorno | Flujo | Invocación Típica | Compatible | Evidencia |
| --- | --- | --- | --- | --- |
| Desarrollo local | Docker Compose / PHP 8.2 CLI | `php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml` | Sí | `phpunit.xml` + `docker-compose.yml` |
| CI automatizado | GitHub Actions (`ci.yml`) | Push/PR a `staging` y `main`: PHPUnit + `tests/Integration` Redis 7 + env check | Sí | `.github/workflows/ci.yml:13-165` |
| Staging / Preproducción | Rama `staging` en GitHub (`ci.yml` + `frontend-ci.yml`) | `git push origin staging` (no existe host de staging separado documentado en workflows) | Sí | `.github/workflows/ci.yml:5`, `.github/workflows/frontend-ci.yml:5` |
| Producción | GitHub Actions `publish-images.yml` -> `deploy-production.yml` en `nodo1` (`172.16.0.3`) | `php bin/audit-worker.php batch` (4 réplicas) consumiendo `audit.batch.inbox` | Sí | `.github/workflows/deploy-production.yml:40-47`, `docker-compose.yml:138-161` |
| Testing aislado | PHPUnit unitario (`tests/Services/Audit`) | `FakeBatchInvoicesModel` + `InMemoryBatchJobStore` | Sí | `tests/Support/FakeBatchInvoicesModel.php:12-65` |

---

### 0.6 Inventario de Información

| Elemento | Estado | Evidencia (ruta:línea) |
| --- | --- | --- |
| Timeout SQL `300 s` por defecto en congelación (`AUDIT_BATCH_FREEZE_QUERY_TIMEOUT_SECONDS`) | `[CONFIRMADO]` | `app/Services/Audit/Pipeline/AuditExecutionConfig.php:189-193`, `.env.example:152` |
| Fallo `failed` en `301 000 ms` (`total: 0`, `sealed: true`) para clientes `2426` y `1165` en corridas anuales | `[CONFIRMADO]` | Respuesta en producción (`2026-12-08T19:23Z` y `19:27Z`) sobre `aaf2e6ec...` y `6e9d72cf...`; ruta DLQ en `app/Services/Audit/Pipeline/AuditEventConsumer.php:649-664, 765-795` |
| Ejecución mensual `2026-01..2026-12` completa sin `HYT00` (`24/24` jobs; `2426`: `597/597`; `1165`: `1361/1363`, meses vacíos en `2-5 s`) | `[CONFIRMADO]` | Prueba empírica controlada en producción (`2026-12-08T20:43Z..21:19Z`) |
| `bin/schedule-daily-batches.php` encola por defecto `YYYY-01-01` hasta `date('Y-m-d')` | `[CONFIRMADO]` | `bin/schedule-daily-batches.php:47-53` |
| Lock TTL (`1800 s`) y `pendingReclaimIdleMs` (`1800000 ms`) cumplen `4*T+36 < min(lockTtl, reclaimIdle)` | `[CONFIRMADO]` | `app/Services/Audit/Pipeline/BatchRequestedWorker.php:65-84`, `.env.example:147-152` |
| `BatchJobStore::storeFrozenCandidates()` limpia `job:{id}:candidates` una vez y marca `candidates_frozen = true` | `[CONFIRMADO]` | `app/Services/Audit/Pipeline/BatchJobStore.php:1582-1609` |
| Orden SQL de `getInvoicesForAuditBatch()` es `ORDER BY s.fecha ASC, s.DisId ASC, s.Dispensa ASC` | `[CONFIRMADO]` | `app/Models/InvoicesModel.php:298` |

---

### 0.7 Información Faltante Crítica

| Dato | Motivo | Impacto |
| --- | --- | --- |
| Ninguna | Todo el perímetro, contratos, esquema Redis y comportamiento SQL están verificados por lectura directa y prueba empírica | Ninguno |

---

### 0.8 Información Faltante Importante

| Dato | Motivo | Impacto |
| --- | --- | --- |
| Ninguna | Los riesgos operativos remanentes están acotados y formalizados en 0.10 como supuestos S2 `Mitigado` | Ninguno |

---

### 0.9 Información Faltante Opcional

| Dato | Motivo | Impacto |
| --- | --- | --- |
| Tiempos SQL exactos por mes calendario para los clientes `2624`, `1163`, `1181` y `33527` | La prueba empírica mensual se ejecutó únicamente sobre `2426` y `1165`; los demás clientes sí completaron en consultas anuales | No bloquea implementación ni validación; el log `snapshot SQL batch congelado` registrará sus tiempos por ventana tras el despliegue |

---

### 0.10 Supuestos Declarados

| ID | Supuesto | Base | Consecuencia si es Falso | Severidad | Estado | Mitigación y Detección | Condición de Cierre |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `SUP-01` | Ninguna ventana mensual individual de clientes actuales o futuros supera `AUDIT_BATCH_FREEZE_QUERY_TIMEOUT_SECONDS` (`300 s`) | `[INFERIDO]` basado en prueba empírica de `24/24` meses en `2426` y `1165` (diciembre `1165` con `939` facturas completó en `840 s` totales incluyendo procesamiento; meses vacíos en `2-5 s`) | Si una ventana mensual supera `300 s`, esa consulta lanzará `SqlServerOperationException` (`HYT00`) y el job cerrará en `failed` sin generar auditorías | `S2` | `Mitigado` | Mitigación en 17 (`AUDIT_BATCH_FREEZE_QUERY_TIMEOUT_SECONDS` por ventana y futuro ajuste SQL); detección en 19 (`max_window_sql_ms >= 180000` y `status = failed` en `/audit/jobs`); acción en 14 y 20 | Medir `max_window_sql_ms` en logs tras 7 días de corridas cron con todos los clientes |
| `SUP-02` | La suma de duraciones SQL de todas las ventanas de un job no supera `AUDIT_BATCH_PENDING_RECLAIM_IDLE_MS` (`1800 s`) | `[INFERIDO]` basado en `2-5 s` por mes vacío y `~12` ventanas por año (`~30-60 s` típicos) | Si la suma excede `1800 s`, otra réplica de `worker-batch` intentará reclamar el mensaje PEL, pero será rechazada con `BUSY` gracias a `renewLockOrFail()` sin duplicar el trabajo | `S2` | `Mitigado` | Mitigación en 17 (renovación del lock en cada ventana + corte temprano por `limit`); detección en 19 (`batch_generation_sql_ms >= 600000`); acción en 14 y 20 | Medir `batch_generation_sql_ms` p95 en logs de `worker-batch` tras 7 días |
| `SUP-03` | Al escalar a 22+ clientes, `22 * 12 = 264` consultas cortas por corrida cron no degradan la disponibilidad de `db2` | `[INFERIDO]` basado en ejecución paralela acotada a 4 réplicas `worker-batch` (`docker-compose.yml:157`) y `2-5 s` por ventana vacía | Si aumenta la carga concurrente en `db2`, subirá `services.database_read.latency_ms` en `/health` | `S2` | `Mitigado` | Mitigación en 17 (concurrencia acotada a 4 réplicas `worker-batch` y lecturas `WITH (NOLOCK)`); detección en 19 (`services.database_read.latency_ms >= 3000`); acción en 14 y 20 | Observar `services.database_read.latency_ms` durante corridas cron |

---

### 0.11 Clasificación de Completitud Inicial

- **Nivel:** `Nivel A — Implementable`
- **Justificación:** `[CONFIRMADO]` El perímetro está cerrado (`0.1`), todos los archivos afectados tienen `Verificado por Lectura = Sí`, todas las aristas de `0.2` y regresiones de `0.3` tienen corrección determinista, no existen elementos en `0.7` ni `0.8`, no existen supuestos `S3` o `S4`, y los tres supuestos `S2` de `0.10` cumplen las 4 condiciones del estado `Mitigado` (referencias explícitas a las secciones 14, 17, 19 y 20).

---

## FASE 1 — Especificación

### 1. Objetivo

- **Problema actual:** Los jobs batch anuales (`2026-01-01` hasta hoy) de `POSITIVA` (`2426`) y `SANITAS` (`1165`) fallan sistemáticamente con `status: "failed"`, `total: 0`, `sealed: true` y `elapsed_ms: 301000`.
- **Causa raíz:** [`AuditBatchOrchestrator::freezeCandidates()`](file:///c:/Users/USER/Desktop/AudFact/app/Services/Audit/AuditBatchOrchestrator.php#L434-L442) invoca `InvoicesModel::getInvoicesForAuditBatch()` una sola vez con el rango completo `[dateFrom, dateTo]`. Para `2426` y `1165`, materializar `#DISP`, `#CRUZE`, `#ADJ` y `#Sopo` sobre todo el año supera los `300 s` de `AUDIT_BATCH_FREEZE_QUERY_TIMEOUT_SECONDS`, provocando `SqlServerOperationException` (`HYT00`), que `AuditEventConsumer` clasifica como `$nonRetryable` y envía a `audit.dlq` cerrando el job como `failed`.
- **Impacto actual:** Las dispensaciones pendientes de `2426` y `1165` no se auditan en las corridas automáticas del cron (`1960` facturas acumuladas descubiertas durante la prueba empírica del `2026-12-08`, con `1958` recuperadas al lanzar ventanas mensuales manuales).
- **Resultado esperado:** Mantener **1 único Job lógico por cliente** en `POST /audit/async`, `GET /audit/jobs` y la UI cubriendo el año completo, mientras `AuditBatchOrchestrator::freezeCandidates()` particiona internamente `[dateFrom, dateTo]` en ventanas mensuales contiguas, renueva el lock en cada ventana, acumula y deduplica las candidatas con corte temprano por `limit` y congela el consolidado mediante `BatchJobStore::storeFrozenCandidates()`.
- **Por qué existe este cambio:** Cumplir la exigencia de negocio de auditar el periodo `01 de enero` hasta la fecha actual sin multiplicar Jobs por cliente en la UI ni alterar la arquitectura durable `SDD-BATCH-001`.

---

### 2. Alcance

#### Incluido
- Particionamiento determinista de `[dateFrom, dateTo]` en ventanas mensuales calendario contiguas dentro de `AuditBatchOrchestrator::freezeCandidates()`.
- Renovación explícita del lock de generación (`renewLockOrFail()`) antes y después de cada consulta SQL mensual (`W + 1` renovaciones para `W` ventanas).
- Deduplicación de filas acumuladas por `Dispensa` (`DisDetNro`) no vacía y corte temprano en cuanto `count($collected) >= $remainingLimit`.
- Compatibilidad con jobs legacy v1 que traigan `$freezeCursor` no nulo (salto de ventanas anteriores a `cursorDate` y uso del cursor únicamente en la primera ventana elegible).
- Registro de campos de observabilidad (`windows_total`, `windows_scanned`, `max_window_sql_ms`) en el log `AuditBatchOrchestrator: snapshot SQL batch congelado` sin exponer PII ni NIT sin enmascarar.
- Actualización de `FakeBatchInvoicesModel::getInvoicesForAuditBatch()` para filtrar por `[dateFrom, dateTo]` y adición de pruebas unitarias en `AuditBatchOrchestratorTest`.

#### Excluido
- Modificación de scripts Lua o estructura de `job:{id}:state` / `job:{id}:candidates` en `BatchJobStore.php`.
- Protocolo multi-evento `batch_requested` para dividir ventanas entre turnos distintos de workers.
- Cambios en endpoints REST (`AuditController`), `bin/schedule-daily-batches.php` o componentes del frontend Next.js.
- Nuevas variables de entorno en `.env.example` o GitHub Environment `production`.
- Modificación de la consulta SQL o creación de índices en `InvoicesModel.php` / `Discolnet` / `DiscolmetsGx2QA`.
- Remediación de los fallos individuales de extracción (`failed_stage: "extraction"`) en `NUEVA EPS` (`2624`) o `SANITAS` (`1165`).

---

### 3. Non Goals

- Subdivisión adaptativa recursiva (semanal o diaria) cuando una sola ventana mensual falle por `HYT00`.
- Reemplazo del orden cronológico `ASC` por prioridad LIFO (diciembre hacia enero).
- Paginación keyset intra-ventana cuando un solo mes calendario supere el `limit` solicitado.
- Exposición de progreso de escaneo por ventana (`scan_windows_done`) en `GET /audit/jobs`.

---

### 4. Estado Actual

El flujo actual de generación batch ejecuta una única consulta SQL para todo el rango del job:

```mermaid
flowchart LR
    A["Cron / POST /audit/async"] --> B["initJobExclusive (1 job anual)"]
    B --> C["Stream audit.batch.inbox (batch_requested)"]
    C --> D["BatchRequestedWorker"]
    D --> E["AuditBatchOrchestrator::freezeCandidates()"]
    E --> F["1x SQL getInvoicesForAuditBatch(dateFrom..dateTo)"]
    F --> G["BatchJobStore::storeFrozenCandidates()"]
    G --> H["Chunks via readFrozenCandidates() + sealJob()"]
```

Limitación verificada en `app/Services/Audit/AuditBatchOrchestrator.php:431-458`:
- Cuando `dateFrom = '2026-01-01'` y `dateTo = '2026-12-08'`, `freezeCandidates()` realiza una sola llamada a `InvoicesModel::getInvoicesForAuditBatch()` con `queryTimeoutSeconds = 300`.
- En `2426` y `1165`, esa consulta única supera los `300 s`, lanza `SqlServerOperationException` (`HYT00`) y cierra el job como `failed` a los `301 000 ms`.

---

### 5. Estado Objetivo

El flujo objetivo mantiene intactos la creación del job, el stream `audit.batch.inbox`, `BatchJobStore` y el despacho por chunks; únicamente sustituye la consulta única en `freezeCandidates()` por un ciclo controlado de ventanas mensuales contiguas:

1. Calcular `windows = buildMonthlyWindows(dateFrom, dateTo)` en orden cronológico ascendente (`[windowFrom, windowTo]`).
2. Si `$freezeCursor !== null`, extraer `cursorDate = resolveCursorDate($freezeCursor)` para omitir ventanas con `windowTo < cursorDate` y usar `$freezeCursor` únicamente en la primera ventana elegible.
3. Invocar `$this->renewLockOrFail($jobId, $workerToken, $epoch, $lockTtl)` antes de iniciar el ciclo de consultas.
4. Para cada ventana elegible, mientras `count($snapshot) < $remainingLimit`:
   - calcular `$windowNeed = $remainingLimit - count($snapshot)`;
   - medir tiempo de la ventana (`hrtime(true)`) y ejecutar `$this->invoicesModel->getInvoicesForAuditBatch($facNitSec, $windowFrom, $windowTo, $windowNeed, $windowCursor, $jobId, AuditExecutionConfig::freezeQueryTimeoutSeconds())`;
   - renovar inmediatamente el lock con `$this->renewLockOrFail($jobId, $workerToken, $epoch, $lockTtl)`;
   - anexar cada fila deduplicando por `Dispensa` no vacía (`$seenDispensas`) hasta completar `$remainingLimit`.
5. Registrar en `Logger::info('AuditBatchOrchestrator: snapshot SQL batch congelado', ...)` el consolidado con `windows_total`, `windows_scanned`, `candidates_count`, `batch_generation_sql_ms` y `max_window_sql_ms`.
6. Si `$snapshot === []`, ejecutar `publishEmptyBatch()` (chunk 1) o `sealJob()` (job v1 migrado). Si no está vacío, compactar las 4 columnas (`NitSec`, `DisId`, `Dispensa`, `DisFecSol`) y llamar a `$this->jobStore->storeFrozenCandidates($jobId, $compact, $epoch)`.

---

### 6. Decisiones Arquitectónicas

| ID | Decisión | Alternativas Rechazadas | Justificación |
| --- | --- | --- | --- |
| `DEC-MW-01` | Encapsular el escaneo por ventanas mensuales dentro de `AuditBatchOrchestrator::freezeCandidates()` (Opción A-1) | 1) Cron lanzando 12 jobs por cliente (264 jobs en UI con 22 clientes). 2) Opción A-2 multi-evento con `APPEND_WINDOW_CANDIDATES_LUA` y nuevos campos en `job:{id}:state`. | Preserva 1 único Job por cliente en UI, evita tocar 15 scripts Lua y `R-CONT`, y resuelve el `HYT00` validado empíricamente (`24/24` meses exitosos). |
| `DEC-MW-02` | Particionar por mes calendario fijo mediante `DateTimeImmutable` sin crear nueva variable de entorno | Variable `AUDIT_BATCH_SCAN_WINDOW_DAYS` en `.env.example` y GitHub Environment | Evita cambios de infraestructura/CI y reproduce exactamente la granularidad mensual validada en producción (`2026-12-08`). |
| `DEC-MW-03` | Mantener orden cronológico ascendente (primer mes hacia último mes) | Orden inverso (último mes hacia enero) | Mantiene compatibilidad exacta con `ORDER BY s.fecha ASC` de `InvoicesModel.php:298` y con `$freezeCursor` de jobs migrados v1. |
| `DEC-MW-04` | Renovar el lock de generación 1 vez antes del ciclo y 1 vez después de cada consulta SQL (`W + 1` renovaciones) | Renovar solo antes y después de todo el bucle, o renovar 2 veces por cada ventana | Protege contra expiración del lock (`1800 s`) entre ventanas consecutivas y preserva exactamente `['renew', 'sql', 'renew']` cuando el job abarca 1 mes (`W = 1`). |
| `DEC-MW-05` | Deduplicar filas acumuladas por `Dispensa` no vacía manteniendo filas inválidas con `Dispensa` vacía para su manejo en `resolveInvoiceIdentity()` | Sin deduplicación entre ventanas | Previene duplicados en `job:{id}:candidates` si una dispensación cambia de `DisFecSol` entre consultas de ventanas adyacentes, sin romper el logging controlado de filas inválidas. |
| `DEC-MW-06` | Validar y parsear `[dateFrom, dateTo]` con fallback a `[[dateFrom, dateTo]]` si la fecha no coincide con `Y-m-d` estricto | Lanzar excepción nueva si un test usa formato distinto | Garantiza retrocompatibilidad total si alguna llamada interna pasa fechas no normalizadas. |

#### 6.1 Estrategia de Cambio y Excepciones

| Dimensión | Valor |
| --- | --- |
| Estrategia | Refactorización incremental |
| Fila de la compuerta aplicada | Componente productivo con API, datos persistidos o consumidores activos (`AuditBatchOrchestrator`, `InvoicesModel`, `BatchJobStore`, estado Redis v2) |
| Candidatas descartadas y desempate | Clean rebuild / cambio de máquina de estados de `BatchJobStore` (`APPEND_WINDOW_CANDIDATES_LUA`); descartada por regla de desempate (prevalece refactorización incremental conservadora para no alterar contratos persistidos ni requerir migración/rollback de esquema Redis) |
| Fuente del alcance MVP | Solicitud directa del usuario (`2026-12-09`) basada en requerimiento de negocio (`01-ene` hasta hoy) y prueba empírica en producción (`2026-12-08`) |

**Excepciones:** `Ninguna`

---

### 7. Dependencias

| Dependencia | Tipo | Versión | Impacto |
| --- | --- | --- | --- |
| PHP Runtime (`DateTimeImmutable`, `hrtime`) | Lenguaje / Runtime | PHP `8.2.x` (`8.2.12` local / `8.2.35` prod) | Cómputo de ventanas mensuales y medición de latencia por ventana |
| SQL Server (`db2`) vía `InvoicesModel` | Base de datos | `pdo_sqlsrv` | Ejecuta `getInvoicesForAuditBatch()` por ventana mensual bajo `PDO::SQLSRV_ATTR_QUERY_TIMEOUT` |
| Redis v2 vía `BatchJobStore` | Cola / Estado | Redis `7-alpine` | `renewJobGenerationLock()`, `storeFrozenCandidates()`, `publishEmptyBatch()`, `sealJob()` sin cambio de esquema |
| PHPUnit | Testing | `10.5.63` | Ejecución de pruebas unitarias con `FakeBatchInvoicesModel` e `InMemoryBatchJobStore` |

#### 7.1 Fuentes de Verdad

| Artefacto | Fuente de Verdad | Evidencia | ¿Conflicto Detectado? |
| --- | --- | --- | --- |
| Timeout de congelación SQL (`300 s`) | `AuditExecutionConfig::freezeQueryTimeoutSeconds()` | `app/Services/Audit/Pipeline/AuditExecutionConfig.php:189-193` | No |
| Límite máximo de congelación (`50000`) | `AuditBatchOrchestrator::MAX_FREEZE_LIMIT` | `app/Services/Audit/AuditBatchOrchestrator.php:35` | No |
| Filtro de fechas SQL en batch | `InvoicesModel::buildOptimizedBatchSql()` | `app/Models/InvoicesModel.php:136` | No |
| Contrato de escritura en `job:{id}:candidates` | `BatchJobStore::STORE_FROZEN_CANDIDATES_LUA` | `app/Services/Audit/Pipeline/BatchJobStore.php:1582-1609` | No |

`[CONFIRMADO]` Sin conflictos detectados entre fuentes de verdad (`AuditExecutionConfig.php:189-193`, `AuditBatchOrchestrator.php:35`, `InvoicesModel.php:136` y `BatchJobStore.php:1582-1609`).

---

### 8. Invariantes

| Invariante | Enforcement | Validación |
| --- | --- | --- |
| `INV-01` (una dispensa por job) y `INV-04` (reservas 1:1 `disdetnro:*`) | `BatchJobStore::registerAuditInJob()` + `claimAuditReservation()` | Presos en `AuditBatchOrchestrator::generateChunk()` (`311-362`), sin cambios |
| `INV-03` (un solo job activo por NIT y rango solapado) | `BatchJobStore::initJobExclusive()` | `AuditController::async()` (`458-478`) y `AuditBatchOrchestrator::initJobOrFail()` |
| `R-EPOCH` (solo el propietario con epoch vigente muta el job; lock renovado alrededor de cada SQL) | `renewLockOrFail()` antes y después de cada ventana SQL + `expectedEpoch` en Lua | Test `testMultiMonthFreezeRenewsLockAroundEachWindowAndMaintainsFencing()` |
| `DEC-12` (`4 * T + 36 < min(lockTtl, reclaimIdle)`) | `BatchRequestedWorker::assertFreezeTimeoutFitsLockWindow()` | Sin cambios (`BatchRequestedWorkerTest.php:596`) |
| `R-EMPTY` (chunk 1 vacío usa `publishEmptyBatch`) | `freezeCandidates()` cuando `$snapshot === []` | Test `testMultiMonthEmptyRangesCloseWithPublishEmptyBatch()` |
| `R-PII` (NIT enmascarado `***NNN` en todo log) | `AuditBatchOrchestrator::maskNit()` en `$logContext` | Aserción `assertStringNotContainsString` en tests de log |
| `INV-MW-01` (partición exacta sin huecos ni solapes de `[dateFrom, dateTo]`) | `AuditBatchOrchestrator::buildMonthlyWindows()` | Test con rangos intra-mes, multi-mes, cruce de año y año bisiesto |
| `INV-MW-02` (cardinalidad congelada menor o igual a `min($limit, MAX_FREEZE_LIMIT) - $accepted`) | `$remainingLimit` y corte temprano en el bucle de ventanas | Tests de corte temprano por `limit` y `MAX_FREEZE_LIMIT` |

---

### 9. Modelo de Datos

`[CONFIRMADO]` **Sin impacto en persistencia.** Evidencia verificada por lectura directa:
- `InvoicesModel::getInvoicesForAuditBatch()` (`app/Models/InvoicesModel.php:261-356`) ejecuta exclusivamente consultas `SELECT` de solo lectura sobre tablas temporales de sesión (`#DISP`, `#CRUZE`, `#ADJ`, `#Sopo`) sin modificar tablas permanentes en SQL Server.
- `BatchJobStore::storeFrozenCandidates()` (`app/Services/Audit/Pipeline/BatchJobStore.php:523-539, 1582-1609`) mantiene idéntica la estructura JSON de `job:{id}:state` (`candidates_frozen`, `candidates_count`, `next_candidate_offset`) y los elementos compactos (`NitSec`, `DisId`, `Dispensa`, `DisFecSol`) en la lista `job:{id}:candidates`.

#### Script de Cambio
`N/A` (`[CONFIRMADO]` Sin impacto en persistencia).

#### Orden de Ejecución
`N/A` (`[CONFIRMADO]` Sin impacto en persistencia).

#### Migración de Datos
`N/A` (`[CONFIRMADO]` Sin impacto en persistencia).

#### Rollback
`N/A` (`[CONFIRMADO]` Sin impacto en persistencia).

---

### 10. Contratos

Los contratos externos (`POST /audit/async`, `GET /audit/jobs`, `GET /audit/jobs/{jobId}`), el evento `batch_requested` en `audit.batch.inbox` y los eventos salientes `batch_created` / `audit_created` no cambian. Únicamente se documentan el consumo interno de `InvoicesModel`, el uso preservado de `storeFrozenCandidates()` y los campos aditivos en el log operativo.

#### Contrato 1 — Llamada interna a `InvoicesModel::getInvoicesForAuditBatch()`

| Dimensión | Valor |
| --- | --- |
| Tipo | Mensaje interno (llamada PHP) |
| Visibilidad | Interno |
| Productor | `AuditBatchOrchestrator::freezeCandidates()` |
| Consumidores | `InvoicesModel::getInvoicesForAuditBatch()` y `FakeBatchInvoicesModel` |
| Versionado | N/A |
| Compatibilidad requerida | Ambas (firma PHP exacta preservada) |
| Enforcement | Tipos estrictos PHP 8.2 + suite `AuditBatchOrchestratorTest` |

- **Antes:** 1 invocación con `($facNitSec, $dateFrom, $dateTo, $remainingLimit, $freezeCursor, $jobId, $timeout)`.
- **Después:** `1..W` invocaciones secuenciales, una por cada ventana mensual `($windowFrom, $windowTo)`, con `$limit = $remainingLimit - count($snapshot)`, `$cursor = $freezeCursor` solo en la primera ventana elegible (y `null` en las siguientes) y mismo `$timeout`.

#### Contrato 2 — Log estructurado `AuditBatchOrchestrator: snapshot SQL batch congelado`

| Dimensión | Valor |
| --- | --- |
| Tipo | Observabilidad / Log JSON |
| Visibilidad | Interno operativo (`logs/*.log` / stderr Docker) |
| Productor | `AuditBatchOrchestrator::freezeCandidates()` |
| Consumidores | Operación / Diagnóstico RCA (`audfact-incident-diagnosis`) |
| Versionado | No |
| Compatibilidad requerida | Backward (conserva todas las llaves existentes y agrega 3 métricas aditivas) |
| Enforcement | Pruebas de captura de logs en `AuditBatchOrchestratorTest` |

- **Antes:** `job_id`, `fac_nit_sec_masked`, `date_from`, `date_to`, `limit`, `candidates_count`, `batch_generation_sql_ms`.
- **Después:** conserva exactamente las 7 llaves previas y agrega:
  - `windows_total` (`int`): total de ventanas mensuales planificadas para `[dateFrom, dateTo]`.
  - `windows_scanned` (`int`): cantidad de ventanas ejecutadas efectivamente (menor o igual que `windows_total` si hubo corte temprano o salto por cursor).
  - `max_window_sql_ms` (`int`): duración máxima observada en milisegundos entre las ventanas ejecutadas.

---

### 11. Trazabilidad de Requisitos

| ID | Requisito | Implementación | Validación |
| --- | --- | --- | --- |
| `REQ-MW-01` | Particionar `[dateFrom, dateTo]` en ventanas mensuales calendario contiguas sin huecos ni solapes | `AuditBatchOrchestrator::buildMonthlyWindows()` | `testBuildMonthlyWindowsSplitsMultiMonthLeapAndYearBoundaries()` |
| `REQ-MW-02` | Preservar 1 único Job lógico en UI (`storeFrozenCandidates` o `publishEmptyBatch` único sobre el consolidado) | `AuditBatchOrchestrator::freezeCandidates()` | `testMultiMonthFreezeConsolidatesIntoSingleFrozenJobAndSingleSqlPerMonth()` y `testMultiMonthEmptyRangesCloseWithPublishEmptyBatch()` |
| `REQ-MW-03` | Renovar el lock de generación antes y después de cada consulta SQL mensual (`W + 1` renovaciones) | `AuditBatchOrchestrator::freezeCandidates()` (`renewLockOrFail`) | `testMultiMonthFreezeRenewsLockAroundEachWindowAndMaintainsFencing()` + `testFreezeExecutesSqlOnceAndChunksFromCandidatesAndEnforcesFencingEpoch()` |
| `REQ-MW-04` | Aplicar corte temprano en cuanto se alcance `min($limit, MAX_FREEZE_LIMIT) - $accepted` | `AuditBatchOrchestrator::freezeCandidates()` | `testMultiMonthFreezeStopsEarlyWhenLimitOrMaxFreezeLimitIsReached()` |
| `REQ-MW-05` | Deduplicar candidatas por `Dispensa` no vacía entre ventanas sin descartar logging seguro de filas inválidas | `AuditBatchOrchestrator::freezeCandidates()` (`$seenDispensas`) | `testMultiMonthFreezeDeduplicatesDispensaAcrossWindows()` |
| `REQ-MW-06` | Preservar compatibilidad con jobs v1 migrados (`$freezeCursor` en ventana elegible) | `AuditBatchOrchestrator::resolveCursorDate()` + `freezeCandidates()` | `testMultiMonthFreezeWithV1CursorSkipsPriorWindowsAndAppliesCursorOnce()` |
| `REQ-MW-07` | Propagar `JobGenerationFailedException` con `epoch` si una ventana intermedia falla por `HYT00` | `AuditBatchOrchestrator::enqueueBatch()` + `freezeCandidates()` | `testMultiMonthFreezePropagatesSqlTimeoutWithEpochWhenMiddleWindowFails()` |
| `REQ-MW-08` | Registrar `windows_total`, `windows_scanned` y `max_window_sql_ms` en el log estructurado sin exponer NIT crudo (`R-PII`) | `AuditBatchOrchestrator::freezeCandidates()` (`$logContext`) | Aserciones en `testMultiMonthFreezeConsolidatesIntoSingleFrozenJobAndSingleSqlPerMonth()` |

---

### 12. Impact Analysis

| Componente | Dependencia | Impacto | Cambio Requerido | Evidencia |
| --- | --- | --- | --- | --- |
| `AuditBatchOrchestrator::freezeCandidates()` | `InvoicesModel::getInvoicesForAuditBatch()` | Alto (cambia de 1 consulta anual a `W` consultas mensuales secuenciales) | Sí (`[MODIFY]`) | `app/Services/Audit/AuditBatchOrchestrator.php:415-491` |
| `InvoicesModel::getInvoicesForAuditBatch()` | SQL Server `db2` | Positivo (consultas acotadas a 1 mes calendario en lugar de 1 año) | No | `app/Models/InvoicesModel.php:261-356` |
| `BatchJobStore::storeFrozenCandidates()` | Redis `job:{id}:candidates` | Ninguno (recibe exactamente el mismo arreglo compacto de hasta `MAX_FREEZE_LIMIT`) | No | `app/Services/Audit/Pipeline/BatchJobStore.php:523-539` |
| `BatchRequestedWorker` | `AuditBatchOrchestrator::enqueueBatch()` | Ninguno (la firma, retorno y excepción `JobGenerationFailedException` son idénticos) | No | `app/Services/Audit/Pipeline/BatchRequestedWorker.php:170-208` |
| `FakeBatchInvoicesModel` | `AuditBatchOrchestratorTest` | Medio (debe respetar `$dateFrom` y `$dateTo` para simular consultas mensuales) | Sí (`[MODIFY]`) | `tests/Support/FakeBatchInvoicesModel.php:32-65` |
| `AuditBatchOrchestratorTest` | `AuditBatchOrchestrator` | Aditivo (nuevos casos multi-mes; los existentes de 1 mes conservan `getCalls() === 1`) | Sí (`[MODIFY]`) | `tests/Services/Audit/AuditBatchOrchestratorTest.php:294-359` |
| `BatchRequestedWorkerTest` y `BatchGenerationRecoveryRedisTest` | `FakeBatchInvoicesModel` | Ninguno (todas sus fechas están en `2026-06-01..2026-06-30` con filas `2026-06-12`) | No | `tests/Services/Audit/Events/BatchRequestedWorkerTest.php:108-109`, `tests/Integration/BatchGenerationRecoveryRedisTest.php:109-124` |

---

### 13. Cambios por Archivo

#### 13.1 `[MODIFY]` `app/Services/Audit/AuditBatchOrchestrator.php`

- **Clase afectada:** `App\Services\Audit\AuditBatchOrchestrator`
- **Métodos afectados:** `AuditBatchOrchestrator::freezeCandidates()` (líneas observadas: `415-491`), más nuevos métodos privados `buildMonthlyWindows()` y `resolveCursorDate()`.

**Antes (`app/Services/Audit/AuditBatchOrchestrator.php`, líneas `415-491`):**
```php
    private function freezeCandidates(
        string $jobId,
        int $facNitSec,
        string $dateFrom,
        string $dateTo,
        int $limit,
        BatchChunkState $chunkState,
        string $workerToken,
        int $epoch,
        int $lockTtl,
        array $summary
    ): ?array {
        // Permite migrar y completar jobs v1 en curso sin re-procesar páginas previas.
        $freezeCursor = ($chunkState->chunkIndex > 1 && $chunkState->cursor !== null) ? $chunkState->cursor : null;
        $accepted = (int) ($summary['accepted'] ?? 0);

        // R-SQLTO: el lock no se puede renovar durante execute(); se renueva antes y después.
        $this->renewLockOrFail($jobId, $workerToken, $epoch, $lockTtl);
        $sqlStartNs = hrtime(true);
        $snapshot = $this->invoicesModel->getInvoicesForAuditBatch(
            $facNitSec,
            $dateFrom,
            $dateTo,
            max(1, min($limit, self::MAX_FREEZE_LIMIT) - $accepted),
            $freezeCursor,
            $jobId,
            AuditExecutionConfig::freezeQueryTimeoutSeconds()
        );
        $sqlMs = (int) round((hrtime(true) - $sqlStartNs) / 1_000_000);

        $logContext = [
            'job_id' => $jobId,
            'fac_nit_sec_masked' => self::maskNit($facNitSec),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'limit' => $limit,
            'candidates_count' => count($snapshot),
            'batch_generation_sql_ms' => $sqlMs,
        ];
        Logger::info('AuditBatchOrchestrator: snapshot SQL batch congelado', $logContext);
        if (count($snapshot) === self::MAX_FREEZE_LIMIT) {
            Logger::warning('batch_freeze_limit_reached', $logContext);
        }
        $this->renewLockOrFail($jobId, $workerToken, $epoch, $lockTtl);

        if ($snapshot === []) {
            if ($accepted === 0 && $chunkState->chunkIndex === 1) {
                if (!$this->jobStore->publishEmptyBatch($jobId, 0, 0, $epoch)) {
                    throw new RuntimeException('generation_fence_stale_on_empty_batch', 409);
                }

                return $this->responseFromSummary($this->requireSummary($jobId), $chunkState);
            }

            // Job v1 migrado (chunkIndex > 1): publishEmptyBatch sobrescribiría a 0 los skipped_* acumulados (R4-F2-M2).
            $offset = max($chunkState->candidateOffset, (int) ($summary['next_candidate_offset'] ?? 0));
            if (!$this->jobStore->sealJob($jobId, 0, 0, $epoch, $chunkState->chunkIndex, $offset)) {
                throw new RuntimeException('generation_fence_stale_on_seal', 409);
            }

            return $this->responseFromSummary($this->requireSummary($jobId), $chunkState);
        }

        $compact = array_map(static fn (array $row): array => [
            'NitSec' => $row['NitSec'] ?? null,
            'DisId' => $row['DisId'] ?? null,
            'Dispensa' => $row['Dispensa'] ?? null,
            'DisFecSol' => $row['DisFecSol'] ?? null,
        ], $snapshot);
        unset($snapshot);

        if (!$this->jobStore->storeFrozenCandidates($jobId, $compact, $epoch)) {
            throw new RuntimeException('generation_fence_stale_or_job_missing', 409);
        }

        return null;
    }
```

**Después (`app/Services/Audit/AuditBatchOrchestrator.php`):**
```php
    private function freezeCandidates(
        string $jobId,
        int $facNitSec,
        string $dateFrom,
        string $dateTo,
        int $limit,
        BatchChunkState $chunkState,
        string $workerToken,
        int $epoch,
        int $lockTtl,
        array $summary
    ): ?array {
        // Permite migrar y completar jobs v1 en curso sin re-procesar páginas previas.
        $freezeCursor = ($chunkState->chunkIndex > 1 && $chunkState->cursor !== null) ? $chunkState->cursor : null;
        $cursorDate = $this->resolveCursorDate($freezeCursor);
        $accepted = (int) ($summary['accepted'] ?? 0);
        $remainingLimit = max(1, min($limit, self::MAX_FREEZE_LIMIT) - $accepted);
        $windows = $this->buildMonthlyWindows($dateFrom, $dateTo);

        // R-SQLTO: el lock no se puede renovar durante execute(); se renueva antes y después de cada ventana SQL.
        $this->renewLockOrFail($jobId, $workerToken, $epoch, $lockTtl);

        $snapshot = [];
        $seenDispensas = [];
        $windowsScanned = 0;
        $totalSqlMs = 0;
        $maxWindowSqlMs = 0;
        $cursorPending = $freezeCursor;
        $timeoutSeconds = AuditExecutionConfig::freezeQueryTimeoutSeconds();

        foreach ($windows as [$windowFrom, $windowTo]) {
            if ($cursorDate !== null && $windowTo < $cursorDate) {
                continue;
            }
            $need = $remainingLimit - count($snapshot);
            if ($need < 1) {
                break;
            }

            $windowStartNs = hrtime(true);
            $rows = $this->invoicesModel->getInvoicesForAuditBatch(
                $facNitSec,
                $windowFrom,
                $windowTo,
                $need,
                $cursorPending,
                $jobId,
                $timeoutSeconds
            );
            $windowMs = (int) round((hrtime(true) - $windowStartNs) / 1_000_000);
            $cursorPending = null;
            $windowsScanned++;
            $totalSqlMs += $windowMs;
            $maxWindowSqlMs = max($maxWindowSqlMs, $windowMs);

            $this->renewLockOrFail($jobId, $workerToken, $epoch, $lockTtl);

            foreach ($rows as $row) {
                $dispensa = isset($row['Dispensa']) ? trim((string) $row['Dispensa']) : '';
                if ($dispensa !== '') {
                    if (isset($seenDispensas[$dispensa])) {
                        continue;
                    }
                    $seenDispensas[$dispensa] = true;
                }
                $snapshot[] = $row;
                if (count($snapshot) >= $remainingLimit) {
                    break 2;
                }
            }
        }

        $logContext = [
            'job_id' => $jobId,
            'fac_nit_sec_masked' => self::maskNit($facNitSec),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'limit' => $limit,
            'candidates_count' => count($snapshot),
            'batch_generation_sql_ms' => $totalSqlMs,
            'windows_total' => count($windows),
            'windows_scanned' => $windowsScanned,
            'max_window_sql_ms' => $maxWindowSqlMs,
        ];
        Logger::info('AuditBatchOrchestrator: snapshot SQL batch congelado', $logContext);
        if (count($snapshot) === self::MAX_FREEZE_LIMIT) {
            Logger::warning('batch_freeze_limit_reached', $logContext);
        }

        if ($snapshot === []) {
            if ($accepted === 0 && $chunkState->chunkIndex === 1) {
                if (!$this->jobStore->publishEmptyBatch($jobId, 0, 0, $epoch)) {
                    throw new RuntimeException('generation_fence_stale_on_empty_batch', 409);
                }

                return $this->responseFromSummary($this->requireSummary($jobId), $chunkState);
            }

            // Job v1 migrado (chunkIndex > 1): publishEmptyBatch sobrescribiría a 0 los skipped_* acumulados (R4-F2-M2).
            $offset = max($chunkState->candidateOffset, (int) ($summary['next_candidate_offset'] ?? 0));
            if (!$this->jobStore->sealJob($jobId, 0, 0, $epoch, $chunkState->chunkIndex, $offset)) {
                throw new RuntimeException('generation_fence_stale_on_seal', 409);
            }

            return $this->responseFromSummary($this->requireSummary($jobId), $chunkState);
        }

        $compact = array_map(static fn (array $row): array => [
            'NitSec' => $row['NitSec'] ?? null,
            'DisId' => $row['DisId'] ?? null,
            'Dispensa' => $row['Dispensa'] ?? null,
            'DisFecSol' => $row['DisFecSol'] ?? null,
        ], $snapshot);
        unset($snapshot, $seenDispensas);

        if (!$this->jobStore->storeFrozenCandidates($jobId, $compact, $epoch)) {
            throw new RuntimeException('generation_fence_stale_or_job_missing', 409);
        }

        return null;
    }

    /**
     * Divide un rango `[dateFrom, dateTo]` en ventanas mensuales calendario contiguas.
     *
     * @return list<array{0:string,1:string}>
     */
    private function buildMonthlyWindows(string $dateFrom, string $dateTo): array
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateTo);
        if ($start === false || $end === false || $start > $end) {
            return [[$dateFrom, $dateTo]];
        }

        $windows = [];
        $cursor = $start;
        while ($cursor <= $end) {
            $monthEnd = $cursor->modify('last day of this month');
            $windowEnd = $monthEnd < $end ? $monthEnd : $end;
            $windows[] = [$cursor->format('Y-m-d'), $windowEnd->format('Y-m-d')];
            $cursor = $windowEnd->modify('+1 day');
        }

        return $windows;
    }

    /**
     * Extrae la fecha `YYYY-MM-DD` del cursor heredado v1 para omitir meses previos ya escaneados.
     *
     * @param array<string,mixed>|null $cursor
     */
    private function resolveCursorDate(?array $cursor): ?string
    {
        if ($cursor === null || !isset($cursor['date'])) {
            return null;
        }
        $candidate = substr(trim((string) $cursor['date']), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidate) === 1 ? $candidate : null;
    }
```

#### 13.2 `[MODIFY]` `tests/Support/FakeBatchInvoicesModel.php`

- **Clase afectada:** `Tests\Support\FakeBatchInvoicesModel`
- **Método afectado:** `FakeBatchInvoicesModel::getInvoicesForAuditBatch()` (líneas observadas: `32-65`).

**Antes (`tests/Support/FakeBatchInvoicesModel.php`, líneas `32-65`):**
```php
    public function getInvoicesForAuditBatch(
        int $facNitSec,
        string $dateFrom,
        string $dateTo,
        int $limit = 100,
        ?array $cursor = null,
        ?string $jobId = null,
        ?int $queryTimeoutSeconds = null
    ): array {
        $this->calls[] = [
            'facNitSec' => $facNitSec,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'limit' => $limit,
            'cursor' => $cursor,
            'jobId' => $jobId,
            'queryTimeoutSeconds' => $queryTimeoutSeconds,
        ];
        if ($this->onQuery !== null) {
            ($this->onQuery)();
        }

        $startIndex = 0;
        if ($cursor !== null) {
            foreach ($this->invoices as $idx => $invoice) {
                if (($invoice['DisId'] ?? '') === ($cursor['disId'] ?? null) && ($invoice['Dispensa'] ?? '') === ($cursor['dispensa'] ?? null)) {
                    $startIndex = $idx + 1;
                    break;
                }
            }
        }

        return array_slice($this->invoices, $startIndex, $limit);
    }
```

**Después (`tests/Support/FakeBatchInvoicesModel.php`):**
```php
    public function getInvoicesForAuditBatch(
        int $facNitSec,
        string $dateFrom,
        string $dateTo,
        int $limit = 100,
        ?array $cursor = null,
        ?string $jobId = null,
        ?int $queryTimeoutSeconds = null
    ): array {
        $this->calls[] = [
            'facNitSec' => $facNitSec,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'limit' => $limit,
            'cursor' => $cursor,
            'jobId' => $jobId,
            'queryTimeoutSeconds' => $queryTimeoutSeconds,
        ];
        if ($this->onQuery !== null) {
            ($this->onQuery)();
        }

        $filtered = array_values(array_filter(
            $this->invoices,
            static function (array $invoice) use ($dateFrom, $dateTo): bool {
                $rowDate = substr(trim((string) ($invoice['DisFecSol'] ?? '')), 0, 10);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rowDate) !== 1) {
                    return true;
                }

                return $rowDate >= $dateFrom && $rowDate <= $dateTo;
            }
        ));

        $startIndex = 0;
        if ($cursor !== null) {
            foreach ($filtered as $idx => $invoice) {
                if (($invoice['DisId'] ?? '') === ($cursor['disId'] ?? null) && ($invoice['Dispensa'] ?? '') === ($cursor['dispensa'] ?? null)) {
                    $startIndex = $idx + 1;
                    break;
                }
            }
        }

        return array_slice($filtered, $startIndex, $limit);
    }
```

#### 13.3 `[MODIFY]` `tests/Services/Audit/AuditBatchOrchestratorTest.php`

- **Clase afectada:** `Tests\Services\Audit\AuditBatchOrchestratorTest`
- **Métodos afectados:** Nuevos métodos deterministas anexados al final de la clase (antes de la llave de cierre `}` en línea `1170`) para validar los requisitos `REQ-MW-01`..`REQ-MW-08` descritos en la Sección 16.

---

### 14. Plan de Migración

#### Prerrequisitos
- Ninguna migración SQL ni migración de esquema Redis requerida (`[CONFIRMADO]` Sección 9).

#### Ejecución
1. Aprobar la presente especificación (`SDD-BATCH-MONTHLY-WINDOWS-001`).
2. Implementar los cambios exactos de la Sección 13 en `staging` con TDD (pruebas primero en rojo, luego implementación).
3. Ejecutar validación completa local y abrir PR `staging` hacia `main`.
4. Tras aprobarse `CI - AudFact` (`PHP Lint & Validation` y `Durable execution & Redis integration`) y `Frontend CI - AudFact`, ejecutar squash-merge a `main` para disparar `Publish Images - AudFact` y `Deploy Production - AudFact` sobre `nodo1`.

#### Validaciones Previas
- `php scripts/lint-php.php` -> `0` errores de sintaxis.
- `php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml` -> `0` fallos.
- `node scripts/validate-docs-mdx.mjs` -> código `0`.

#### Validaciones Posteriores
- `GET http://172.16.0.3:8080/health` -> `HTTP 200` con `status: "healthy"`, `database: "ok"`, `database_read: "ok"`, `redis: "ok"`.
- `GET http://172.16.0.3:8080/metrics/async` -> `HTTP 200`, `executionVersion: 2`, `executionMaintenance.heartbeatAgeMs <= 10000`.
- En la siguiente corrida cron (o vía `POST /audit/async` con rango `2026-01-01..hoy` sobre `2426` y `1165`): verificar `status != "failed"` en `GET /audit/jobs/{jobId}` y confirmar en logs de `worker-batch` el evento `snapshot SQL batch congelado` con `windows_total >= 12` y `windows_scanned >= 1`.

#### Rollback
- Ejecutar manualmente el workflow `Deploy Production - AudFact` en modo `rollback` indicando en `image_tag` el SHA del commit previo en `main` (vía GitHub Actions `workflow_dispatch`), o ejecutar `git revert` sobre el squash commit de `main`.
- No requiere migración inversa de SQL ni de Redis porque no se altera ningún esquema ni clave persistida.

---

### 15. Casos Límite

| Condición | Comportamiento Esperado | Resultado Verificable |
| --- | --- | --- |
| Rango de 1 solo día (`2026-06-12..2026-06-12`) | Si está en el mismo mes, genera 1 única ventana `[['2026-06-12', '2026-06-12']]` | `getCalls() === 1`; secuencia `['renew', 'sql', 'renew']` |
| Rango multi-mes parcial (`2026-01-15..2026-03-10`) | Si cruza meses parcialmente, genera `['2026-01-15','2026-01-31']`, `['2026-02-01','2026-02-28']`, `['2026-03-01','2026-03-10']` | Exactamente 3 llamadas SQL con fechas sin huecos ni solapes |
| Año bisiesto (`2028-02-10..2028-03-05`) | Si el año es bisiesto, febrero cierra en `2028-02-29` | Ventana 1 termina en `2028-02-29` y ventana 2 inicia en `2028-03-01` |
| Cruce de año (`2025-11-20..2026-02-05`) | Si cruza diciembre a enero, cierra `2025-12-31` y continúa en `2026-01-01` | 4 ventanas contiguas exactas |
| Fechas inválidas o invertidas (`dateFrom > dateTo`) | Si el parseo falla o `start > end`, cae al rango único `[[dateFrom, dateTo]]` sin romper | 1 llamada SQL con `[dateFrom, dateTo]` |
| Todos los meses vacíos en chunk 1 | Si todas las ventanas retornan `[]`, invoca `publishEmptyBatch()` y cierra en `completed` (`total: 0`) | `countCalls('publishEmptyBatch') === 1` y `countCalls('storeFrozenCandidates') === 0` |
| Se alcanza `$limit` en un mes intermedio | Si `count($snapshot) === $remainingLimit` en febrero de un rango ene..dic, detiene el bucle inmediatamente | `windows_scanned < windows_total`; no consulta marzo..diciembre |
| Se alcanza `MAX_FREEZE_LIMIT` (`50000`) entre meses | Si una ventana completa los `50000`, emite warning `batch_freeze_limit_reached` y detiene nuevas consultas | `candidates_count === 50000`; `batch_freeze_limit_reached` registrado |
| `Dispensa` duplicada en dos meses | Si el ERP devuelve la misma `Dispensa` en dos ventanas, se conserva la primera ocurrencia y se omite la segunda | `candidates_count` sin duplicados; 1 sola auditoría registrada |
| `Dispensa` vacía / `DisId` vacío | Si una fila inválida tiene `Dispensa === ''`, se preserva en `$snapshot` sin deduplicar por vacío para que `resolveInvoiceIdentity()` registre el warning sin PII | Comportamiento idéntico a `testInvalidCandidateRowIsSkippedWithoutLoggingTheRowOrTheRawNit` |
| Job v1 migrado con `$freezeCursor` en junio sobre rango `2026-01..2026-12` | Si `cursorDate = 2026-06-12`, omite `2026-01..2026-05`, pasa `$freezeCursor` solo en `2026-06` y pasa `null` en `2026-07..2026-12` | `calls[0]['dateFrom'] === '2026-06-01'` con `$cursor`, `calls[1]['cursor'] === null` |
| Pérdida de lock (`renewJobGenerationLock` retorna `false`) entre ventanas | Si falla el lock tras una ventana, lanza `RuntimeException('generation_fence_lost', 409)` envuelto con `epoch` sin llamar a `storeFrozenCandidates()` ni borrar el job | `countCalls('storeFrozenCandidates') === 0` y `countCalls('deleteJob') === 0` |
| Error SQL `HYT00` (`SqlServerOperationException`) en ventana intermedia | Si la ventana 3 de 12 lanza `SqlServerOperationException`, aborta sin congelar parcialmente y propaga `JobGenerationFailedException` con `epoch` | Job pasa a `failed` vía DLQ (`nonRetryable`); sin candidatos ni reservas huérfanas |

---

### 16. Testing

#### Nuevos Tests (`tests/Services/Audit/AuditBatchOrchestratorTest.php`)
1. `testMultiMonthFreezeSplitsRangeIntoExactCalendarWindowsIncludingLeapAndYearCross`:
   - **Objetivo:** Verificar `REQ-MW-01` (`buildMonthlyWindows`).
   - **Pasos:** Ejecutar `enqueueBatch` con rango `2027-12-15..2028-03-05` (cruza año y febrero bisiesto `2028-02-29`).
   - **Esperado:** 4 llamadas exactas: `['2027-12-15','2027-12-31']`, `['2028-01-01','2028-01-31']`, `['2028-02-01','2028-02-29']`, `['2028-03-01','2028-03-05']`.
2. `testMultiMonthFreezeConsolidatesIntoSingleFrozenJobAndSingleSqlPerMonth`:
   - **Objetivo:** Verificar `REQ-MW-02` y `REQ-MW-08`.
   - **Pasos:** Configurar filas en `2026-01`, `2026-03` y `2026-04` (febrero vacío) sobre rango `2026-01-01..2026-04-30`, ejecutar `drain()`.
   - **Esperado:** `4` llamadas SQL, `1` sola llamada a `storeFrozenCandidates()`, `1` único job `sealed = true` con todas las auditorías, log `snapshot SQL batch congelado` con `windows_total === 4`, `windows_scanned === 4`, `max_window_sql_ms >= 0` y sin NIT crudo en el JSON de logs.
3. `testMultiMonthEmptyRangesCloseWithPublishEmptyBatch`:
   - **Objetivo:** Verificar `R-EMPTY` en rangos multi-mes sin candidatas.
   - **Pasos:** `enqueueBatch(2426, '2026-01-01', '2026-03-31', 100)` con repositorio vacío.
   - **Esperado:** `3` llamadas SQL, `status === 'completed'`, `total === 0`, `publishEmptyBatch` llamado `1` vez, `storeFrozenCandidates` llamado `0` veces.
4. `testMultiMonthFreezeStopsEarlyWhenLimitIsReached`:
   - **Objetivo:** Verificar `REQ-MW-04`.
   - **Pasos:** Poblar 3 filas en `2026-01`, 3 en `2026-02` y 3 en `2026-03`, ejecutar con `limit = 4`.
   - **Esperado:** `getCalls() === 2` (solo `2026-01` y `2026-02`, con límites pedidos `4` y `1`), `candidates_count === 4`, `windows_total === 3`, `windows_scanned === 2`.
5. `testMultiMonthFreezeRenewsLockAroundEachWindowAndMaintainsFencing`:
   - **Objetivo:** Verificar `REQ-MW-03` y `R-EPOCH`.
   - **Pasos:** Interceptar `onQuery` y `renewJobGenerationLock` sobre 3 meses (`2026-01..2026-03`).
   - **Esperado:** Secuencia exacta `['renew', 'sql', 'renew', 'sql', 'renew', 'sql', 'renew']` (`W + 1 = 4` renovaciones durante congelación).
6. `testMultiMonthFreezeDeduplicatesDispensaAcrossWindows`:
   - **Objetivo:** Verificar `REQ-MW-05`.
   - **Pasos:** Simular dos ventanas devolviendo la misma `Dispensa = 'D-DUP'` y una distinta `'D-OK'`.
   - **Esperado:** `candidates_count === 2` (`'D-DUP'` una sola vez) y `1` auditoría por cada `Dispensa`.
7. `testMultiMonthFreezeWithV1CursorSkipsPriorWindowsAndAppliesCursorOnce`:
   - **Objetivo:** Verificar `REQ-MW-06`.
   - **Pasos:** Sembrar job migrado v1 (`chunkIndex = 2`, `accepted = 2`, `limit = 10`, `$cursor['date'] = '2026-03-10'`) sobre rango `2026-01-01..2026-04-30`.
   - **Esperado:** Omite `2026-01` y `2026-02`; consulta `2026-03` con `$cursor` y `2026-04` con `$cursor === null`.
8. `testMultiMonthFreezePropagatesSqlTimeoutWithEpochWhenMiddleWindowFails`:
   - **Objetivo:** Verificar `REQ-MW-07`.
   - **Pasos:** Lanzar `SqlServerOperationException` en la 2.ª llamada de `onQuery` sobre rango `2026-01..2026-03`.
   - **Esperado:** Lanza `JobGenerationFailedException` con `epoch = 1` y causa `SqlServerOperationException`; `storeFrozenCandidates` no se ejecuta (`0` veces).

#### Tests Modificados
- `tests/Support/FakeBatchInvoicesModel.php`: filtrado por `[dateFrom, dateTo]` en `DisFecSol` (todos los tests existentes de 1 mes siguen pasando sin alteraciones).

#### Tests Eliminados
- Ninguno (`[CONFIRMADO]` cero pruebas removidas ni debilitadas).

#### Verificaciones Manuales
- Tras desplegar en producción (`nodo1`), ejecutar o esperar la corrida cron anual `2026-01-01..hoy` y verificar en `GET /audit/jobs` que `2426` y `1165` no caen en `status: "failed"` con `elapsed_ms: 301000`.

---

### 17. Riesgos

| Riesgo | Tipo | Severidad | Mitigación |
| --- | --- | --- | --- |
| Un cliente nuevo o un mes pico supera `300 s` dentro de una sola ventana mensual | rendimiento | Media | `AUDIT_BATCH_FREEZE_QUERY_TIMEOUT_SECONDS` acota cada ventana individual a `300 s`; el fallo queda aislado en ese job vía DLQ sin bloquear las demás réplicas, y `max_window_sql_ms` identifica exactamente el mes conflictivo. |
| La suma acumulada de consultas de todas las ventanas excede `1800 s` | operativo | Baja | Renovación del lock `renewLockOrFail()` en cada ventana impide takeover concurrente; corte temprano por `limit` evita escanear meses innecesarios. |
| Presión acumulada de `22 * 12 = 264` consultas cortas por corrida cron sobre `db2` | rendimiento | Media | Concurrencia acotada a 4 réplicas `worker-batch` (`docker-compose.yml:157`) y consultas de lectura con `WITH (NOLOCK)`. |
| Falla en ventana intermedia descarta las filas acumuladas en memoria de las ventanas previas | consistencia de datos | Baja | Garantiza atomicidad del snapshot (`candidates_frozen` todo o nada), sin reservas ni auditorías parciales huérfanas; el siguiente cron reintenta limpio. |

---

### 18. Criterios de Aceptación

1. `php scripts/lint-php.php` finaliza con código `0` y `0` errores de sintaxis.
2. `php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml` finaliza con código `0`, `0` fallos e incluye las 8 pruebas nuevas descritas en la Sección 16.
3. En la suite `tests/Integration` bajo Redis 7 (`RUN_REDIS_INTEGRATION=1`), `BatchGenerationRecoveryRedisTest` finaliza con código `0`.
4. `node scripts/validate-docs-mdx.mjs` finaliza con código `0`.
5. En producción, una ejecución anual (`2026-01-01` hasta hoy) para `2426` (`POSITIVA`) y `1165` (`SANITAS`) completa la fase de congelación (`status != "failed"` por `HYT00` a los `301 000 ms`) y emite en logs `snapshot SQL batch congelado` con `windows_total >= 12` y `windows_scanned >= 1`.
6. Señal medible de rollback: si en 2 corridas consecutivas tras el despliegue cualquier cliente activo registra `status: "failed"` en `~301 000 ms` por causa distinta a un mes individual `> 300 s`, o `services.database_read.latency_ms >= 3000 ms` sostenido por `>= 5 min` durante olas batch en `GET /health`, se ejecuta rollback inmediato.

---

### 19. Observabilidad

| Señal | Tipo | Antes (baseline) | Después (esperado) | Fuente | Umbral / Condición | Acción |
| --- | --- | --- | --- | --- | --- | --- |
| `snapshot SQL batch congelado` (`windows_total`, `windows_scanned`, `max_window_sql_ms`, `batch_generation_sql_ms`) | Log JSON | 7 campos; `301 000 ms` y aborto en `2426`/`1165` | 10 campos; `max_window_sql_ms < 180 000` y `batch_generation_sql_ms < 600 000` | Logs contenedor `worker-batch` | `max_window_sql_ms >= 180 000` o `batch_generation_sql_ms >= 600 000` | Investigar |
| Estado de jobs `2426` y `1165` (`status`, `elapsed_ms`) | Métrica HTTP | `failed` en `301 000 ms` en 3 olas consecutivas (`2026-12-07..08`) | `completed` / `completed_with_errors` (o `0` fallos `HYT00` de job) | `GET /audit/jobs` | `status == "failed"` con `total == 0` y `elapsed_ms >= 300 000` | Investigar / Rollback si es regresión introducida por el cambio |
| Cola `batchInbox` y `deadLetterDepth` | Métrica HTTP | `batchInbox.lag = 0`, `deadLetterDepth = 345` (`2026-12-08T19:29Z`) | `batchInbox.lag` regresa a `0` tras cada ola sin incremento por `HYT00` de `batch_requested` | `GET /metrics/async` | Incremento de `deadLetterDepth` atribuido a `batch_requested` | Investigar DLQ (`GET /audit/dlq`) |
| Latencia de lectura SQL `db2` | Métrica HTTP | `database_read.latency_ms = 261–280 ms` (`2026-12-07..08`) | `< 1000 ms` fuera de picos; `< 3000 ms` durante olas cron | `GET /health` | `services.database_read.latency_ms >= 3000` sostenido `>= 5 min` | Investigar / Rollback |

---

### 20. Estrategia de Rollout

| Dimensión | Valor |
| --- | --- |
| Estrategia de despliegue | Directo vía pipeline CI/CD (`main` -> `Publish Images - AudFact` -> `Deploy Production - AudFact`) |
| Orden entre productores y consumidores | N/A (`[CONFIRMADO]` no cambia el formato de `batch_requested`, `job:{id}:state` ni `job:{id}:candidates`) |
| Coexistencia entre versiones | Sí (durante el recreado de las 4 réplicas `worker-batch`, ambas versiones leen/escriben el mismo esquema Redis v2) |
| Compatibilidad requerida durante rollout | Ambas |
| Condición para avanzar rollout | `CI - AudFact` y `Frontend CI - AudFact` en `success`; `/health` en `healthy` post-deploy |
| Condición para detener rollout | Fallo en `CI - AudFact` o `Deploy Production - AudFact` (`Preflight SQL` o arranque de `worker-batch`) |
| Condición de rollback | Regresión funcional en generación de jobs (`status == "failed"` en clientes que antes pasaban como `2624`/`1163`/`1181`/`33527`, o `services.database_read.latency_ms >= 3000 ms` sostenido `>= 5 min`) |
| Acción de rollback | Ejecutar `Deploy Production - AudFact` (`workflow_dispatch`, `operation: rollback`, `image_tag: <SHA previo en main>`) |
| Tiempo máximo para iniciar rollback | `<= 15 minutos` desde la detección |
| Responsable de decisión | Responsable de operaciones AudFact (`pendiente de confirmación`) |

---

## FASE 2 — Auditoría de Consistencia

| Verificación | Estado | Evidencia |
| --- | --- | --- |
| Todas las entidades persistentes mencionadas por la especificación están definidas | PASS | Sección 9 declara explícitamente `Sin impacto en persistencia`; `job:{id}:state`, `job:{id}:candidates` y tablas temporales de `InvoicesModel` referenciadas con rutas reales |
| Todas las columnas mencionadas existen | PASS | `NitSec`, `DisId`, `Dispensa`, `DisFecSol` verificadas en `app/Models/InvoicesModel.php:284-287` y `app/Services/Audit/AuditBatchOrchestrator.php:479-482` |
| Todos los contratos documentados con clasificación | PASS | Sección 10 clasifica llamadas internas y log estructurado con Antes/Después |
| Todos los requisitos tienen trazabilidad | PASS | Sección 11 mapea `REQ-MW-01`..`REQ-MW-08` 1:1 con implementación y pruebas de Sección 16 |
| Todos los consumidores analizados | PASS | Sección 0.2 cubre consumidores en `app/`, `bin/`, `tests/` y confirma ausencia de externos |
| Todas las migraciones tienen rollback | PASS | Sección 9 confirma ausencia de migración (`N/A`); Sección 14/20 documentan rollback completo de código/imagen |
| Todas las referencias a archivos, clases, funciones, métodos, variables, comandos, endpoints, eventos y configuraciones están definidas | PASS | Verificados en `0.1`, `0.2`, `0.4`, `13` y `16` |
| Toda compatibilidad tiene evidencia | PASS | `0.3` y `0.4` prueban compatibilidad con `BatchJobStore`, `BatchRequestedWorker`, `AuditController` y `$freezeCursor` |
| Todos los criterios son verificables | PASS | Sección 18 usa exclusivamente comandos con exit code, contadores y umbrales numéricos |
| Observabilidad documentada (si aplica por triage) | PASS | Sección 19 documenta las 4 señales con baseline, esperado, fuente, umbral y acción |
| Rollout documentado (si aplica por triage) | PASS | Sección 20 completa |

---

## FASE 3 — Auditoría Arquitectónica

| Pregunta | Resultado | Evidencia |
| --- | --- | --- |
| ¿Existe alguna decisión arquitectónica implícita? | No | Todas las decisiones (`DEC-MW-01`..`DEC-MW-06`) constan explícitamente en la Sección 6 |
| ¿Existe algún contrato sin documentar? | No | Contratos internos, persistentes y de log cubiertos en la Sección 10 |
| ¿Existe algún consumidor no analizado? | No | Grafo `0.2` y Criterio de Cierre en `0.1` cubren todo `app/`, `bin/`, `tests/` y workflows |
| ¿Existe alguna migración sin rollback? | No | Sin migraciones de esquema (Sección 9); rollback de despliegue definido en 14 y 20 |
| ¿Existe algún dato persistido sin migración? | No | `job:{id}:state` y `job:{id}:candidates` no cambian de campos ni formato (Sección 9) |
| ¿Existe alguna afirmación sobre el proyecto sin clasificar, o clasificada con un nivel de certeza superior a su evidencia? | No | Afirmaciones clasificadas explícitamente como `[CONFIRMADO]` o `[INFERIDO]` en `0.6`, `0.10`, `7.1`, `9` y `Triage` |
| ¿Existen referencias huérfanas? | No | Toda ruta, método, línea y requisito tiene correspondencia directa en el repositorio |
| ¿Queda alguna decisión de implementación sin registrar en la sección 6, o algún cambio de la sección 13 que admita más de una interpretación? | No | Sección 13 provee el código exacto de reemplazo para los métodos modificados |

### Auditoría Adversarial Anti-Regresión

| # | Pregunta Adversarial | Regresión que Previene | Resultado | Evidencia |
| --- | --- | --- | --- | --- |
| 1 | ¿Existe algún script de arranque, entrypoint, bootstrap, migración o proceso de inicialización que invoque un binario, comando, clase, función o archivo que este cambio elimina, mueve o renombra? | Runtime | NO | No se elimina, mueve ni renombra ningún archivo, clase o método público (`0.1`, `bin/audit-worker.php:123-156`) |
| 2 | ¿Existe algún paso posterior en la cadena de build, instalación de dependencias o generación de artefactos que dependa de un paquete, binario, archivo o estado generado en un paso anterior que este cambio elimina o modifica? | Build | NO | No modifica `composer.json`, `docker/Dockerfile` ni dependencias (`0.1`, `0.5`) |
| 3 | ¿Existe algún pipeline, workflow o validación automatizada que construya, ejecute o valide el artefacto modificado con un flujo, configuración o conjunto de datos distinto al que fue evaluado en esta especificación? | Pipeline | NO | Verificados `.github/workflows/ci.yml:32-165` y `deploy-production.yml:455-525`: no agrega variables fuera de `.env.example` y mantiene compatibilidad con `tests/Integration` |
| 4 | ¿El cambio asume un comportamiento de parser, evaluador, framework, ORM, router, gestor de paquetes u otra herramienta sin verificar su documentación oficial o comportamiento empírico observable? | Semántica de Herramienta | NO | Verificados `DateTimeImmutable`, `PDO::SQLSRV_ATTR_QUERY_TIMEOUT`, `STORE_FROZEN_CANDIDATES_LUA` y `PHPUnit` en `0.4` |
| 5 | ¿El cambio está optimizado o validado para un solo entorno (producción, desarrollo, CI) pero no fue evaluado en los demás entornos donde el artefacto se ejecuta? | Paridad de Entornos | NO | Matriz `0.5` verifica desarrollo local, CI (`ci.yml`), `staging`, producción y testing aislado |
| 6 | ¿Existe algún mecanismo de override en runtime (variable de entorno, volumen montado, configuración inyectada, feature flag, carga dinámica) que pueda ocultar, reemplazar o anular un archivo, clase, configuración o comportamiento que este cambio da por presente o fijo? | Runtime por Override | NO | `AUDIT_BATCH_FREEZE_QUERY_TIMEOUT_SECONDS` y `AUDIT_BATCH_LOCK_TTL_SECONDS` siguen leyéndose dinámicamente desde `AuditExecutionConfig` (`BatchRequestedWorker.php:65-84`) |
| 7 | ¿Se aplicó algún patrón de "best practice" de la industria, convención de framework o recomendación genérica sin verificar si el proyecto local tiene una implementación, convención o contrato existente que lo contradice? | Dogmatismo Técnico | NO | Se descartó reemplazar `$cursor` o agregar otra máquina Lua tras leer `InvoicesModel.php:273-305` y `BatchJobStore.php:1582-1609` |
| 8 | ¿El cambio modifica, elimina o altera el comportamiento de alguna interfaz pública (endpoint, evento, schema, firma de función, contrato de respuesta) que sea consumida por otros componentes, servicios o clientes externos sin documentar la estrategia de compatibilidad? | Contract | NO | Endpoints REST, eventos y firma pública `enqueueBatch()` permanecen intactos (`10`) |
| 9 | ¿El cambio afecta datos persistidos (esquema, columnas, índices, formatos de serialización, claves de caché) sin incluir migración, rollback y validación de integridad? | Data | NO | Sin impacto en persistencia (`9`); deduplicación y corte temprano protegen `job:{id}:candidates` (`0.3`) |
| 10 | ¿El cambio introduce código muerto, dependencias obsoletas, compatibilidad especulativa sin consumidor demostrado, adaptadores o capas de compatibilidad sin excepción registrada en 6.1, o alcance más allá del MVP requerido? | Clean Architecture | NO | Sin variables nuevas, sin adaptadores temporales (`6.1`: `Excepciones: Ninguna`), alcance acotado a `freezeCandidates()` y sus pruebas (`2`, `3`) |
| 11 | ¿El cambio reemplaza un mapeo estático (constante, lista fija, switch/case, tabla de lookup) por una abstracción dinámica sin haber verificado empíricamente que cada elemento del mapeo original es cubierto sin colisiones con elementos de otras categorías? | Abstracción Incorrecta | NO | No reemplaza ningún mapeo estático (`Triage`: `Requiere 0.3.1 = No`) |

---

## FASE 4 — Resultado Final

### Nivel de Completitud
- **`Nivel A — Implementable`**
- **Justificación:** Cumple el 100 % de las condiciones de la tabla «Determinación del Nivel» para `Nivel A`: perímetro cerrado con `Verificado por Lectura = Sí` en todos los archivos, `0` datos faltantes en `0.7`–`0.8`, `0` supuestos `S3`/`S4`, todos los supuestos `S2` en estado `Mitigado` conforme a `0.10`, todas las filas de FASE 2 en `PASS`, todas las preguntas de FASE 3 en `No` y todas las preguntas adversariales en `NO`.

### Decisiones pendientes de un responsable externo (completitud organizacional)
1. **Prioridad de orden cronológico cuando un cliente supere `limit`:** Confirmar si se mantiene el orden **FIFO (`enero -> hoy`, `ORDER BY s.fecha ASC`)** especificado en `DEC-MW-03`, o si negocio exige priorizar primero el mes en curso (`LIFO`).
2. **Responsable de rollback en producción (Sección 20):** Confirmar el rol o persona designada para autorizar el rollback operativo en `nodo1` si se cumple la condición de detención/rollback.
