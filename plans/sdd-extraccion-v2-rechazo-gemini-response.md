# SDD — Manejo de `GeminiResponseException` en Extracción v2 y Retiro de `handle()` Legacy (`SDD-EXTRACTION-V2-GEMINI-REJECTION-001`)

- **Identificador:** `SDD-EXTRACTION-V2-GEMINI-REJECTION-001`
- **Fecha:** `2026-12-09`
- **Perfil:** Estándar (Riesgo Medio — corrige regresión v1→v2 en `DocumentExtractionWorker::prepareTask()`, retira camino muerto `handle()` bajo `clean-rebuild-policy` y migra `DocumentExtractionWorkerTest` a ejecución v2)
- **Estado:** Aprobado para implementación (`Nivel A — Implementable`)
- **Política aplicada:** `clean-rebuild-policy` (Corrección de regresión v2 + retiro de código muerto en `DocumentExtractionWorker`)

---

## Clasificación del Cambio (Triage)

| Dimensión | Valor |
| --- | --- |
| Tipo | Bugfix + Clean Rebuild |
| Riesgo | Medio (`[CONFIRMADO]` afecta el camino productivo `AUDIT_PIPELINE_EXECUTION_VERSION=2` de `DocumentExtractionWorker::prepareTask()`, sin tocar SQL Server, Redis schemas, `GeminiGateway` ni contratos de eventos) |
| Persistencia afectada | No (`[CONFIRMADO]` utiliza los estados y razones ya existentes: `document_rejected`, `manual_review`, `DocumentRejectionReason::GEMINI_*`, `AudDispEst`) |
| Contrato externo afectado | No (`[CONFIRMADO]` `document_downloaded`, `document_rejected`, `document_extracted`, `AuditTaskEffects` y endpoints REST mantienen sus esquemas exactos) |
| Cambio arquitectónico | No (`[CONFIRMADO]` cierra la paridad v2 que ya existía en v1 y retira el camino muerto v1 dentro de `DocumentExtractionWorker`) |
| Producción afectada | Sí (`[CONFIRMADO]` workers de extracción `priority` y `batch` en `nodo1` LAN) |

---

## FASE 0 — Descubrimiento Empírico y RCA Verificado

### 0.1 Contexto y Causa Raíz

1. **Disparador externo:** `gemini-3.8-flash` con `thinkingLevel: "low"` responde ocasionalmente `finishReason: "SAFETY"` (observado en `U63261200045` y `19` dispensaciones repetidas de `NUEVA EPS SA` en el job `79bbd9fc-4ff5-448e-86f5-25058c5782fb`, así como `2` de `SANITAS`). `GeminiResponseGuard::assertUsable()` lanza `GeminiResponseException(UNSAFE_FINISH_REASON)` con `retryable() === false`.
2. **Regresión v1 → v2 (`DocumentExtractionWorker.php`):**
   - En v2 (`AUDIT_PIPELINE_EXECUTION_VERSION=2`), `AuditEventConsumer::run()` ejecuta `AuditTaskRunner` → `DocumentExtractionWorker::prepareTask()` (`L161-L264`), nunca `handle()`.
   - En `prepareTask()` (`L211-L239`), el `try/catch` alrededor de `$this->resolveExtraction(...)` solo capturaba `RasterizationFailureException` y `GeminiOperationException`, omitiendo `GeminiResponseException`.
   - Como resultado, `GeminiResponseException` no-retryable escapaba hacia `AuditTaskRunner` (`L65-L105`), marcaba `status: "failed"` en `audit.dlq` y no persistía en `AudDispEst`/`AdjuntosDispensacion`, generando un bucle infinito de re-selección `estSop = 'P'` en cada corrida batch.
3. **Punto ciego de pruebas (`DocumentExtractionWorkerTest.php`):**
   - Los 28 tests de `DocumentExtractionWorkerTest` invocaban `$worker->processEvent(...)` → `handle()` (código muerto en v2), por lo que validaban el `catch (GeminiResponseException)` de `handle()` (`L433-L456`) sin detectar su ausencia en `prepareTask()`.

### 0.2 Perímetro de Impacto

| Archivo | Ruta | Categoría | Propósito |
| --- | --- | --- | --- |
| `DocumentExtractionWorker.php` | `app/Services/Audit/Pipeline/DocumentExtractionWorker.php` | `MODIFIED` | Capturar `GeminiResponseException` en `prepareTask()`, propagar `$start` y telemetría/log a `prepareRejection()`, reemplazar `handle()` por `\LogicException('extraction_worker_requires_execution_v2')` y retirar helpers privados muertos de v1. |
| `DocumentExtractionWorkerTest.php` | `tests/Services/Audit/Events/DocumentExtractionWorkerTest.php` | `MODIFIED` | Migrar toda la suite de `processEvent()` a `prepareTask()` validando `AuditTaskEffects::validate()`, adaptar stubs `withTask()` y tests de errores HTTP 400/500 a `GeminiOperationException`, y verificar que `processEvent()` lanza `\LogicException`. |
| `plans/changelog.md` | `plans/changelog.md` | `MODIFIED` | Registrar la corrección y limpieza en el changelog del proyecto. |
| `DocumentRejectionReason.php` | `app/Services/Audit/Pipeline/DocumentRejectionReason.php` | `INSPECTED` | Ya define `GEMINI_PROVIDER_BLOCKED`, `GEMINI_OUTPUT_TRUNCATED` y `GEMINI_UNSAFE_FINISH` con mensajes al auditor. Sin cambios. |
| `AuditTaskRunner.php` | `app/Services/Audit/Pipeline/AuditTaskRunner.php` | `INSPECTED` | Invoca `prepareTask()` y `afterTaskCommitted()` en v2. Sin cambios. |
| `DocumentAuditOrchestrator.php`, `RulesEvaluationWorker.php` | `app/Services/Audit/Pipeline/*.php` | `DEFERRED` | Retiro de sus métodos `handle()` legacy queda registrado explícitamente como seguimiento futuro fuera de este alcance. |

---

## FASE 1 — Contrato Técnico de `DocumentExtractionWorker`

1. **`prepareTask(AuditTask $task): array` ante `GeminiResponseException`:**
   - Si `$error->retryable()` es `true` (`MISSING_CANDIDATE`), la excepción se re-lanza sin capturar para que `AuditTaskRunner` aplique reintentos normales.
   - Si `$error->retryable()` es `false` (`PROVIDER_BLOCKED`, `OUTPUT_TRUNCATED`, `UNSAFE_FINISH_REASON`), `prepareTask()` invoca `prepareRejection()` con:
     - `reason`: `mapGeminiResponseToRejectionReason($error)` (`GEMINI_PROVIDER_BLOCKED`, `GEMINI_OUTPUT_TRUNCATED`, `GEMINI_UNSAFE_FINISH`).
     - `declared_mime`: `$document['mime']`.
     - `size_bytes`: tamaño decodificado de `$document['data']`.
     - `$start`: tiempo inicial de `prepareTask()` (también propagado en `RasterizationFailureException` y `GeminiOperationException`).
     - `$extraTelemetryMeta`: `['gemini_reason' => $error->reasonCode()]`.
   - Efectos resultantes (`AuditTaskEffects`):
     - `state_transitions[0].op === 'mark_rejected'` con `rejection_class === 'document_content'` y `rejection_origin === DocumentExtractionWorker::class`.
     - `outbox[0].event.event_type === AuditEvent::TYPE_DOCUMENT_REJECTED` con `rejection_reason` mapeado.
     - Log operativo `Logger::info('Document rejected during extraction', ...)` sin PII ni payload clínico.
2. **Retiro del camino muerto v1 (`clean-rebuild-policy`):**
   - `handle(AuditEvent $event): void` lanza `\LogicException('extraction_worker_requires_execution_v2')` (alineado con `SemanticEvaluationWorker::handle()`).
   - Se eliminan los métodos privados/protegidos huérfanos exclusivos de v1: `afterTerminalFailure()`, `publishDocumentExtracted()`, `logDocumentExtracted()`, `handleRejectedDocument()`, `isGeminiDocumentContentError()`, `classifyGeminiContentError()`.
   - `afterTaskCommitted()` continúa liberando el BLOB en éxito y en rechazo/commit.

---

## FASE 2 — Matriz de Trazabilidad

| Criterio | Archivo / Símbolo | Verificación |
| --- | --- | --- |
| `UNSAFE_FINISH_REASON`, `PROVIDER_BLOCKED`, `OUTPUT_TRUNCATED` en `prepareTask()` producen `mark_rejected` + `document_rejected` sin caer a DLQ | `DocumentExtractionWorker::prepareTask()` | `DocumentExtractionWorkerTest::testUnsafeFinishReasonProducesDocumentRejectedNotException`, `testProviderBlockedProducesDocumentRejectedNotException`, `testOutputTruncatedProducesDocumentRejectedNotException` |
| `MISSING_CANDIDATE` se re-lanza en `prepareTask()` | `DocumentExtractionWorker::prepareTask()` | `DocumentExtractionWorkerTest::testMissingCandidateIsRetryableAndRethrows` |
| Errores HTTP 400/500 vía `GeminiOperationException` respetan rechazo tipado vs re-lanzamiento | `DocumentExtractionWorker::prepareTask()` | `DocumentExtractionWorkerTest::testGemini400*`, `testGemini500ErrorThrowsRuntimeException` |
| Estado documental faltante lanza `document_state_missing` antes de Gemini | `DocumentExtractionWorker::prepareTask()` | `DocumentExtractionWorkerTest::testPrepareTaskThrowsWhenDocumentStateIsMissing` |
| Camino legacy `processEvent()`/`handle()` retirado explícitamente | `DocumentExtractionWorker::handle()` | `DocumentExtractionWorkerTest::testLegacyProcessEventThrowsLogicExceptionBecauseExtractionRequiresV2` |
| Contratos `AuditTaskEffects::validate()` válidos en toda la suite | `DocumentExtractionWorkerTest::runPrepareTask()` | Todos los tests de `DocumentExtractionWorkerTest` |

---

## FASE 3 — Plan de Rollback

- Cambio contenido en PHP sin migraciones de esquema SQL ni cambios en formatos de claves Redis.
- Rollback inmediato: `git revert <commit_sha>` y redespliegue estándar vía CI/CD.
