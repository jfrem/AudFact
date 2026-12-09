# Changelog AudFact

## [2026-12-09] — fix(audit): captura de `GeminiResponseException` en `DocumentExtractionWorker::prepareTask()` y retiro de `handle()` legacy (`SDD-EXTRACTION-V2-GEMINI-REJECTION-001`)

- **Problema resuelto**: En producción v2 (`AUDIT_PIPELINE_EXECUTION_VERSION=2`), `DocumentExtractionWorker::prepareTask()` omitía el `catch (GeminiResponseException $error)` que solo existía en el método muerto `handle()` (v1). Cuando `gemini-3.8-flash` devolvía `finishReason: "SAFETY"` (observado en `U63261200045` y `19` dispensaciones repetidas de `NUEVA EPS SA` bajo `thinkingLevel: "low"`), `UNSAFE_FINISH_REASON` escapaba hacia `AuditTaskRunner` como fallo terminal en `audit.dlq` sin persistir en `AudDispEst`, provocando re-selección infinita en cada batch. Adicionalmente, `DocumentExtractionWorkerTest` ejercitaba únicamente `processEvent()` → `handle()`, ocultando la regresión en `prepareTask()`.
- **Cambios**:
  - `app/Services/Audit/Pipeline/DocumentExtractionWorker.php`: añadido `catch (GeminiResponseException $error)` en `prepareTask()` delegando los casos no retryables (`PROVIDER_BLOCKED`, `OUTPUT_TRUNCATED`, `UNSAFE_FINISH_REASON`) a `prepareRejection()` (`GEMINI_PROVIDER_BLOCKED`, `GEMINI_OUTPUT_TRUNCATED`, `GEMINI_UNSAFE_FINISH`) con propagación de `$start`, `gemini_reason` en telemetría y log estructurado sin PII, mientras `MISSING_CANDIDATE` se re-lanza para reintento normal. Bajo `clean-rebuild-policy`, reemplazado `handle()` por `\LogicException('extraction_worker_requires_execution_v2')` y eliminados los helpers huérfanos exclusivos de v1 (`afterTerminalFailure()`, `publishDocumentExtracted()`, `logDocumentExtracted()`, `handleRejectedDocument()`, `isGeminiDocumentContentError()`, `classifyGeminiContentError()`).
  - `tests/Services/Audit/Events/DocumentExtractionWorkerTest.php`: migrados todos los casos de `processEvent()` a `prepareTask()` validando contratos `AuditTaskEffects::validate()`, actualizados los stubs `withTask()` y errores HTTP 400/500 a `GeminiOperationException`, y agregados tests para `document_state_missing` y `\LogicException` en `processEvent()`.
- **Documentación sincronizada**: `plans/sdd-extraccion-v2-rechazo-gemini-response.md` (`SDD-EXTRACTION-V2-GEMINI-REJECTION-001`, Nivel A) y `plans/changelog.md`.

## [2026-12-09] — refactor(audit): congelación batch incremental por ventanas mensuales en `AuditBatchOrchestrator` (`SDD-BATCH-MONTHLY-WINDOWS-001`)

- **Problema resuelto**: Los jobs batch anuales (`YYYY-01-01` hasta hoy) de clientes de alto volumen (`2426` POSITIVA y `1165` SANITAS) fallaban sistemáticamente con `status: "failed"`, `total: 0` y `elapsed_ms: 301000` debido a que `AuditBatchOrchestrator::freezeCandidates()` ejecutaba una única consulta SQL anual sobre `#DISP/#CRUZE/#ADJ/#Sopo` superando los `300 s` de `AUDIT_BATCH_FREEZE_QUERY_TIMEOUT_SECONDS` (`HYT00` -> `audit.dlq`).
- **Cambios**:
  - `app/Services/Audit/AuditBatchOrchestrator.php`: refactorizado `freezeCandidates()` (más helpers estáticos `buildMonthlyWindows()` y `extractIsoDate()`) para particionar `[dateFrom, dateTo]` en ventanas mensuales calendario contiguas en orden cronológico FIFO (`enero -> hoy`, `ORDER BY s.fecha ASC`), renovar `batch:claim:{jobId}` antes y después de cada consulta SQL (`W + 1` renovaciones), compactar y deduplicar por `Dispensa` en una sola pasada, aplicar corte temprano al alcanzar `min($limit, MAX_FREEZE_LIMIT) - $accepted`, preservar compatibilidad con cursores heredados v1 y registrar `windows_total`, `windows_scanned` y `max_window_sql_ms` en `AuditBatchOrchestrator: snapshot SQL batch congelado` sin exponer PII.
  - `tests/Support/FakeBatchInvoicesModel.php`: actualizado `getInvoicesForAuditBatch()` para filtrar `$this->invoices` por `[dateFrom, dateTo]` sobre `DisFecSol` antes de aplicar `$cursor` y `array_slice(..., $limit)`.
  - `tests/Services/Audit/AuditBatchOrchestratorTest.php`: añadidas 8 pruebas unitarias deterministas cubriendo partición multi-mes/bisiesto/cruce de año, consolidación única en `storeFrozenCandidates()`, rangos vacíos (`publishEmptyBatch`), corte temprano por `limit`, cadencia `W + 1` del lock, deduplicación por `Dispensa`, salto de meses previos con cursor v1 y propagación de `SqlServerOperationException` (`HYT00`) con `epoch`.
- **Documentación sincronizada**: `plans/sdd-congelacion-batch-ventanas-mensuales.md` (`SDD-BATCH-MONTHLY-WINDOWS-001`, Nivel A) y `plans/changelog.md`.

## [2026-12-07] — feat(audit): reglas semánticas configurables por cliente en BD, extracción y UI Next.js (`SDD-SEMANTIC-CLIENT-RULES-001`)

- **Problema resuelto**: Las instrucciones del juez semántico (`SemanticBatchContract::PRODUCT_PROMPT` y `PERSON_PROMPT`) estaban fijas como constantes PHP, impidiendo configurar excepciones por cliente (p. ej. homologar pañales únicamente por talla sin rechazar por marca comercial como en `V13260601209`, donde además `ExtractionPromptBuilder` enviaba el artículo a `unmatched_articles` provocando `ITEM_SEGMENTATION_INCOMPLETE` en `CantidadEntregada`).
- **Cambios**:
  - **Spec SDD y BD**: creada `plans/sdd-reglas-semanticas-por-cliente.md` y migración idempotente `database/migrations/006_add_semantic_rules_to_AudDisp.sql` agregando `SemanticProductRules` y `SemanticPersonRules` (`NVARCHAR(MAX) NULL`) en `Discolnet.dbo.AudDisp`.
  - **Modelo y API REST**: actualizados `AuditConfigModel` y `AuditConfigController` para exponer ambos campos en `GET /clients/{clientId}/audit-config` y aceptarlos opcionalmente en `POST` (`string|null`, máx. `4000` caracteres, preservación en BD cuando la clave se omite y borrado explícito con `null`/vacío).
  - **Pipeline IA + aislamiento Redis**: actualizados `DocumentAuditOrchestrator`, `ExtractionPromptBuilder` (sincronización de `semantic_product_rules` cuando hay candidatos de artículo), `DocumentPolicyEngine`, `SemanticCandidateCollector`, `SemanticBatchContract` (`systemInstruction($purpose, $clientRules)`, `promptHash($purpose, $clientRules)` y rechazo `semantic_batch_rules_mixed`) y `SemanticEvaluationStore` (caché Redis y agrupación de `waves()` aisladas por `semantic_rules`).
  - **Frontend Next.js**: actualizados `frontend/lib/schemas/domain.ts`, `frontend/lib/api/audfact.ts` y `frontend/components/audit/audit-config-editor.tsx` con la sección unificada **"Directivas IA por Cliente"** (`System Prompt` + reglas semánticas de Producto y Persona).
  - **Tests**: añadidas pruebas en `AuditConfigModelTest`, `AuditConfigControllerTest`, `SemanticBatchContractTest`, `SemanticEvaluationStoreTest`, `ExtractionPromptBuilderTest`, `DocumentPolicyEngineTest` y `DocumentAuditOrchestratorTest`.
- **Documentación y Skills sincronizadas**: `plans/sdd-reglas-semanticas-por-cliente.md`, `plans/database-schema.md`, `plans/api-endpoints.md`, `.agent/skills/audfact-audit-gemini/SKILL.md`, `.agent/skills/audfact-sqlsrv-models/SKILL.md`, `.agent/skills/audfact-api-rest/SKILL.md` y `plans/changelog.md`.

## [2026-12-03] — feat(audit): enriquecer observabilidad segura de `GeminiOperationException` en logs y DLQ

- **Problema resuelto**: Ante fallos transitorios o de red en `GeminiGateway::executeSingleOperation()` (`gemini_operation_failed`), `AuditTaskRunner` y `dead_letter` registraban `provider_context: null`, impidiendo distinguir desde los logs o `audit.dlq` si el origen fue HTTP `429`/`503`/`500` de Gemini (`UNAVAILABLE`, `RESOURCE_EXHAUSTED`), JSON inválido o un timeout/corte cURL (`curl_28`, etc.).
- **Cambios**:
  - `app/Services/Audit/GeminiOperationException.php`: añadido parámetro opcional `?string $detail = null` y método `context()` que expone `operation`, `http_status`, `unknown_result`, `duration_ms` y (cuando aplican) `retry_after_ms`, `detail` (validado con `/^[A-Za-z0-9_]{1,64}$/D`) y `document_rejection_reason`, sin URLs, cuerpos crudos ni PII.
  - `app/Services/Audit/GeminiGateway.php`: propagado `detail` desde `executeSingleOperation()` para errores cURL (`curl_<errno>` / `transport_error`), `error.status` en HTTP no-2xx, `invalid_json_response` y `response_not_array`; ampliado además el tope de timeout de `countTokens` de `20 s` a `60 s` para evitar cortes `curl_28` al subir adjuntos base64 en paralelo.
  - `app/Services/Audit/Pipeline/AuditTaskRunner.php`: propagado `$error->context()` de `GeminiOperationException` en `provider_context` de `Logger::warning` y del payload `dead_letter`.
  - `tests/Services/Audit/GeminiGatewayTest.php`: añadidas aserciones para HTTP 400/429/503 con `detail`, timeout cURL (`curl_28`), descarte de `error.status` inseguro, JSON inválido/no-array y tope de `60 s` en `countInputTokens()`.
- **Documentación y Skills sincronizadas**: `.agent/skills/audfact-audit-gemini/SKILL.md` y `plans/changelog.md`.

## [2026-12-02] — fix(audit): re-resolución fresca en SQL ante metadato físico obsoleto (`BLOB → Drive`) en `AttachmentDownloadService` (`clean-rebuild-policy`)

- **Problema resuelto**: En lotes masivos con varias horas entre orquestación (`document_registered`) y descarga (`AttachmentDownloadWorker`), el ERP migraba adjuntos de `BLOB` a Google Drive (`AdjDisDocUrl` activa + `DATALENGTH(AdjDisDoc) = NULL`), haciendo que `AttachmentDownloadService::download()` fallara con `SOURCE_EMPTY` (`"BLOB vacío para adjunto"`) al confiar únicamente en `physical_attachment` del evento (`29` de `42` auditorías en `audit.dlq`).
- **Cambios**:
  - `app/Services/Audit/Pipeline/AttachmentDownloadService.php`: refactorizado `download()` manteniendo intacto el contrato público para usar `$metadata` como hint optimista y, solo ante `AttachmentDownloadException::SOURCE_EMPTY` o `SOURCE_NOT_FOUND`, consultar una única vez la fila fresca en SQL (`retryWithFreshRow`) y reintentar la descarga únicamente si cambió la llave de origen (`storageKey`: `AttachmentStorageType` o `AdjDisDocUrl`), registrando `Logger::info` estructurado; simplificados además `downloadFromDrive()`, detección MIME (`resolveMime`) y helpers internos.
  - `tests/Unit/Services/Audit/Pipeline/AttachmentDownloadServiceTest.php`: añadidas 5 pruebas unitarias para migración `BLOB → URL`, no-reintento si SQL sigue en `BLOB`, recuperación de `URL` 404 con nueva `AdjDisDocUrl`, exclusión de `INCOMPLETE_TRANSFER` y no-doble-consulta sin `$metadata`.
- **Documentación y Skills sincronizadas**: `.agent/skills/audfact-audit-gemini/SKILL.md`, `.knowledge/07-flujos-e2e/end-to-end-flows.md` y `plans/changelog.md`.

## [2026-12-02] — perf(audit): elevar `AuditExecutionConfig::MAX_JOB_SLOTS` de `32` a `96` para escalar paralelismo por job

- **Problema resuelto**: En lotes anuales masivos (`10,000` auditorías / `> 40,000` documentos), `AuditExecutionConfig::MAX_JOB_SLOTS = 32` acotaba `AUDIT_EXTRACTION_JOB_SLOTS` a `32` extracciones simultáneas por job (~`1.87 docs/s`), subutilizando la cuota de `GEMINI_QUOTA_MAX_INFLIGHT=128` (`20,000 RPM`) y los recursos del servidor (`16` vCPUs, ~`16 %` CPU) mientras mantenía cerrada la compuerta de caché documental por antigüedad (`> 30 min`).
- **Cambios**:
  - `app/Services/Audit/Pipeline/AuditExecutionConfig.php`: elevado `MAX_JOB_SLOTS` de `32` a `96` para habilitar hasta `96` turnos simultáneos por job y etapa (`AUDIT_ORCHESTRATION_JOB_SLOTS`, `AUDIT_EXTRACTION_JOB_SLOTS`, `AUDIT_POLICY_JOB_SLOTS`, `AUDIT_SEMANTIC_JOB_SLOTS`), validado con `AuditExecutionConfigTest` y `AuditExecutionInspectorTest` (`32 tests, 70 assertions`).
- **Documentación y Skills sincronizadas**: `AGENTS.md`, `README.md`, `website/docs/README.md`, `plans/deployment-and-ci.md`, `website/docs/deployment-and-ci.md`, `plans/docker-operations.md`, `website/docs/docker-operations.md`, `.knowledge/07-flujos-e2e/end-to-end-flows.md`, `.agent/skills/audfact-audit-gemini/SKILL.md`, `.agent/skills/audfact-runtime-docker/SKILL.md` y `plans/changelog.md`.

## [2026-12-02] — fix(sqlsrv): añadir `WITH (NOLOCK)` a `vw_discolnet_dispensas` en `DispensationModel`

- **Problema resuelto**: Con `db2` apuntando al nodo primario (`169.46.6.53`, `RCSI = OFF`, aislamiento `ReadCommitted`), `DispensationModel::getDispensationRows()` aplicaba `WITH (NOLOCK)` en los `LEFT JOIN` auxiliares (`ContratosDispensacionReferenci`, `DatosMipresDetalle`) pero lo omitía en la vista principal `vw_discolnet_dispensas v`, pudiendo adquirir bloqueos compartidos (`S`/`IS`) contra tablas transaccionales del ERP bajo concurrencia.
- **Cambios**:
  - `app/Models/DispensationModel.php`: añadido `WITH (NOLOCK)` a `FROM vw_discolnet_dispensas v WITH (NOLOCK)` en `getDispensationRows()`.
  - `tests/Models/DispensationModelTest.php`: añadida aserción explícita verificando `FROM vw_discolnet_dispensas v WITH (NOLOCK)` en `testCombinedFiltersGenerateCorrectSQL()`.
- **Documentación sincronizada**: `.knowledge/04-base-de-datos/database-model.md` y `plans/changelog.md`.

## [2026-12-02] — perf(sqlsrv): ejecución directa `PDO::SQLSRV_ATTR_DIRECT_QUERY` y bind `PDO::PARAM_STR` de `:facNitSec` en `InvoicesModel`

- **Problema resuelto**: En `InvoicesModel` (`searchInvoices`, `countInvoices` y `getInvoicesForAuditBatch`), preparar el script procedimental multi-sentencia con tablas temporales (`#DISP`, `#CRUZE`, `#ADJ`, `#Sopo`) sin `PDO::SQLSRV_ATTR_DIRECT_QUERY => true` lo envolvía en `sp_prepexec` (añadiendo ~13.3 s de sobrecarga en barridos anuales de 10,000 filas sobre el nodo primario: `44.2 s` vs `30.9 s`). Además, enlazar `:facNitSec` con `PDO::PARAM_INT` contra `Dispensacion.DisNitSec NVARCHAR(20)` forzaba `CONVERT_IMPLICIT(int, d.DisNitSec)` por precedencia de tipos en SQL Server.
- **Cambios**:
  - `app/Models/InvoicesModel.php`: activado `[PDO::SQLSRV_ATTR_DIRECT_QUERY => true]` en `searchInvoices()`, `countInvoices()` y `getInvoicesForAuditBatch()` (combinado con `PDO::SQLSRV_ATTR_QUERY_TIMEOUT` cuando aplique), y cambiado el enlace de `:facNitSec` a `(string)` con `PDO::PARAM_STR` en `bindInvoiceFilters()` y `getInvoicesForAuditBatch()` (junto a `PDO::PARAM_STR` explícito en fechas y cursores).
  - `tests/Models/InvoicesModelTest.php`: ampliado `FakePdoStatement` para registrar tipos PDO (`$boundTypes`) y actualizadas las aserciones de `searchInvoices`, `countInvoices` y `getInvoicesForAuditBatch` para verificar `PDO::SQLSRV_ATTR_DIRECT_QUERY => true` y `:facNitSec` como `'2426'` (`PDO::PARAM_STR`).
- **Documentación y Skills sincronizadas**: `.agent/skills/audfact-sqlsrv-models/SKILL.md`, `plans/database-schema.md`, `website/docs/database-schema.md`, `.knowledge/04-base-de-datos/database-model.md` y `plans/changelog.md`.

## [2026-12-01] — fix(audit): preservar códigos CUM compuestos con guion en `evaluateSubsetField()` (`clean-rebuild-policy`)

- **Problema resuelto**: En `DocumentPolicyEngine::evaluateSubsetField()`, invocar `TextNormalization::normalizeText()` antes de `AuditFindingRules::tokenizeCodeField()` reemplazaba `-` por espacio, partiendo códigos CUM compuestos como `19982562-8` en `['19982562', '8']`. Esto producía mensajes rotos (`"El código '8'..."` / `"El código '20228828, 1'..."`) y riesgo de falso `COINCIDE` si otro ítem del documento compartía el sufijo `-8`.
- **Cambios**:
  - `app/Services/Audit/AuditFindingRules.php`: extraídos `indexCodeTokens()` (preservando el segmento original para diagnóstico, reutilizado por `tokenizeCodeField()`) y `extractHyphenatedCodeBases()` (indexa el expediente base `>= 4` caracteres antes del `-` en documentos soporte).
  - `app/Services/Audit/Pipeline/DocumentPolicyEngine.php`: `evaluateSubsetField()` evalúa códigos FDV indivisibles con `indexCodeTokens()` contra `tokenizeCodeField($docValue)` + `extractHyphenatedCodeBases($docValue)`, manteniendo coincidencia para FDVs sin sufijo (`20175802` vs `20175802-4`) sin fragmentar FDVs con consecutivo (`19982562-8`).
  - `tests/Services/Audit/Events/DocumentPolicyEngineTest.php` y `tests/Services/Audit/AuditFindingRulesNormalizationTest.php`: añadidas `testCAT3HyphenatedCumCodeDoesNotSplitOrCollideOnSuffix` y `testCodeTokenizationPreservesHyphenatedUnitsAndExtractsDocumentBasePrefixes`.
- **Documentación sincronizada**: `plans/changelog.md`, `plans/features/audit-workflow.md`, `website/docs/features/audit-workflow.md` y `.knowledge/06-reglas-de-negocio/business-rules.md`.

## [2026-12-01] — fix(audit): mapear `PT` → `PPT` y depurar `IdentityDocNormalizer::ALIASES` (`clean-rebuild-policy`)

- **Problema resuelto**: En `X07261100270`, la FDV (`DocumentosNit.DocMed = 'PT'` para `DocCod = 0 / 48` `PERMISO TEMPORAL` / `PERMISO POR PROTECCION TEMPORTAL PPT`) fallaba frente a `PPT` del validador porque `IdentityDocNormalizer` mapeaba erróneamente `'PT' => 'PA'` (Pasaporte) y omitía `PT` en `docTypePattern()`. Además, `ALIASES` mantenía 11 entradas espejo sin efecto y 23 textos largos especulativos sin ocurrencias reales en `2,838` extracciones medidas en `logs/responseIA`.
- **Cambios**:
  - `app/Services/Audit/IdentityDocNormalizer.php`: reducida `ALIASES` a las 2 equivalencias verificadas entre sistemas (`'PT' => 'PPT'`, `'PEP' => 'PE'`) e incluido `PT` en `docTypePattern()`.
  - `tests/Services/Audit/AuditFindingRulesNormalizationTest.php`: alineado `identityDocTypeProvider()` y `testNormalizeForComparisonRoutesIdentityDocTypeCorrectly()` a los códigos reales observados + cobertura de `normalizeDocNumber('PT 12345678')`.
- **Documentación sincronizada**: `.knowledge/{00-START-HERE,06-reglas-de-negocio/business-rules,10-apropiacion-tecnica/known-issues,10-apropiacion-tecnica/technical-handover}.md`, `plans/changelog.md`, `plans/features/audit-workflow.md` y `website/docs/features/audit-workflow.md`.

## [2026-12-01] — fix(audit): extracción en columnas complementarias de fila, cantidades por código de producto, `VlrCobrado = 0` ausente y ranking de `articleRankingScore()`

- **Problemas resueltos** *(derivados de auditoría sobre los 62 `manual_review` de NUEVA EPS y POSITIVA)*:
  1. Fórmulas MIPRES y órdenes Positiva (`D01261109074` + 17 casos de `PAÑALES`; `D92261100563` `DOLEX FORTE`) mostraban la especificación técnica (`TALLA M`) o la concentración completa (`Acetaminofen 500 + Cafeina 65 mg`) en la columna complementaria de la misma fila (`Indicaciones/Recomendaciones` u `Observaciones`), pero el extractor leía solo la columna principal.
  2. `D12261101971`: en `AUTORIZACION` con múltiples ítems de códigos distintos (`20020743-9` y `20067183-1`), `FieldValueResolver` sumaba todas las `CantidadEntregada` (`30 + 30 = 60`), reprobando frente a FDV `30`.
  3. `D20261101821`: cuando FDV tenía `VlrCobrado = ".00"` (`0`) y la `AUTORIZACION` omitía imprimir el campo (`null`), se emitía falso `NO_ENCONTRADO`.
  4. `V05261103751`: `articleRankingScore()` basado solo en Jaccard simétrico penalizaba el denominador de `TIAMINA ... (COMPLEJO B) CAPSULAS` frente a `ROSUVASTATINA TABLETAS 20 MG`, reportando motivo contra el fármaco incorrecto.
- **Cambios**:
  - `app/Services/Audit/Pipeline/ExtractionPromptBuilder.php`: instruido el prompt `items` para integrar talla, capacidad, calibre, dimensiones o activos/concentraciones completas presentes en columnas complementarias de la misma fila (`Observaciones`, `Indicaciones/Recomendaciones`) sin posología ni cantidad total.
  - `app/Services/Audit/Pipeline/FieldValueResolver.php` y `app/Services/Audit/Pipeline/DocumentPolicyEngine.php`: añadido `filterItemsMatchingSourceTruthCodes($docItems, $sourceTruth, $codeFields)` guiado dinámicamente por los campos `tipoDato = 'code'` del contrato (`fields_config`) para acotar filas sumables (`quantity`) sin acoplarse a nombres fijos (con fallback seguro si no coincide ninguno); y omisión (`OMITIDO`) en `evaluateField()` cuando `MONEY` tiene valor `0` en FDV y el documento no registra cobro (`null`).
  - `app/Services/Audit/TextNormalization.php`: actualizado `articleRankingScore()` a `0.6 * cobertura(left) + 0.4 * jaccard + (sim / 10000)`.
  - Pruebas añadidas en `ExtractionPromptBuilderTest`, `TextNormalizationTest`, `FieldValueResolverTest` y `DocumentPolicyEngineTest`.
  - **Validación empírica en vivo (`POST /audit/single`, 23 casos secuenciales)**: `20/23` casos pasaron a `completed` (`0` hallazgos fallidos: `17/17` pañales con talla extraída desde `Indicaciones/Recomendaciones`, `D92261100563` desde `Observaciones`, `D12261101971` cantidad acotada a `30`, `D20261101821` `VlrCobrado = .00` → `OMITIDO`); y los `3/23` restantes (`D20261101846`, `D64261101608`, `V05261103751`) permanecieron en `manual_review` legítimo con las anomalías originales ya corregidas (`tiras` aprobadas en `D64261101608`, `pañal` aprobado en `D20261101846`, y motivo correcto de `COMPLEJO B` en `V05261103751`).
- **Documentación y Skills sincronizadas**: `plans/features/audit-workflow.md`, `website/docs/features/audit-workflow.md`, `plans/changelog.md`, `README.md`, `.knowledge/{00-START-HERE,03-arquitectura/architecture-decisions,06-reglas-de-negocio/business-rules,10-apropiacion-tecnica/known-issues,10-apropiacion-tecnica/technical-handover}.md` y `.agent/skills/audfact-audit-gemini/SKILL.md`.

## [2026-12-01] — fix(audit): regla explícita de marca/modelo unilateral en `PRODUCT_PROMPT` y caché `PRODUCT` compartida entre pacientes

- **Problema resuelto**: Pares idénticos de insumos sin principio activo (p. ej. `TIRAS DE GLUCOMETRO GLUCOQUICK GD50A DIAMOND C*50 UNIDAD` vs `TIRAS PARA GLUCOMETRIA` en `X25261100589` vs `D64261101608`) recibían decisiones opuestas (`completed` vs `manual_review`) por dos causas: (1) `PRODUCT_PROMPT` no explicitaba ignorar la marca comercial o modelo del equipo cuando aparecía solo en uno de los lados (permitiendo al modelo rechazar por "compatibilidad no confirmada"), y (2) `DocumentPolicyEngine` enviaba `document_context` (`DocumentoPaciente | FechaFormula | Medico`) en candidatos `PRODUCT`, rompiendo la reutilización de la caché Redis `semantic:match:v6:*` entre pacientes distintos.
- **Cambios**:
  - `app/Services/Audit/SemanticBatchContract.php`: ajustado `PRODUCT_PROMPT` para precisar en dispositivos médicos e insumos (tiras de glucometría, lancetas, jeringas, etc.) que se ignora la marca comercial o modelo del equipo cuando aparezca solo en uno de los lados, rechazando únicamente si ambos especifican marcas o modelos distintos o si difieren especificaciones técnicas verificables (calibre, dimensiones, capacidad, talla).
  - `app/Services/Audit/Pipeline/DocumentPolicyEngine.php`: omitido `document_context` (`''`) al emitir candidatos `PRODUCT` en `evaluateArticleSetField()` y `evaluateSemanticField()`, conservándolo exclusivamente en `PERSON`.
  - Pruebas actualizadas en `tests/Services/Audit/SemanticBatchContractTest.php` y `tests/Services/Audit/Events/DocumentPolicyEngineTest.php` (recalculados hashes `T3` y añadida `testProductPairsOmitDocumentContextSoCacheIsSharedAcrossPatientsWhilePersonKeepsIt`).
- **Documentación y Skills sincronizadas**: `plans/features/audit-workflow.md`, `website/docs/features/audit-workflow.md`, `plans/changelog.md`, `.knowledge/{06-reglas-de-negocio/business-rules,10-apropiacion-tecnica/known-issues}.md` y `.agent/skills/audfact-audit-gemini/SKILL.md`.

## [2026-11-30] — refactor(audit,mcp): simplificación Clean Code ISS-01, agrupación Ola 2, ranking/motivo Fase 3 y `GetDispensation` (`POST /dispensation`)

- **Problemas resueltos**:
  1. `ISS-01`: Los atajos difusos para `article_name` (`tokenSortedJaccard >= 0.5` en Fase 1.5 y `similarity >= 0.82` en Fase 2 / ruta escalar) podían auto-aprobar colisiones entre moléculas o concentraciones distintas (`INSULINA GLARGINA` vs `INSULINA GLULISINA`, `SERTRALINA 50MG` vs `100MG`) sin escalar a Gemini. Bajo `clean-rebuild-policy`, en lugar de mantener un diccionario manual de stopwords y filtros heurísticos, se retiraron las heurísticas difusas para `article_name` aprovechando la caché semántica Redis.
  2. Fase 3 enviaba `1` par por fila por ola (`SemanticEvaluationStore::waves()`), `normalizeArticleName()` eliminaba envases antes del ranking (`FRASCO 60 GR` vs `POTE*60 GR` en `U90261100137`) y `$lastReasoningByFdv ??=` reportaba el motivo del candidato #1 en lugar del candidato más cercano.
  3. `ISS-03`: La tool MCP `GetDispensation` invocaba `GET /dispensation/{DisDetNro}` (ruta inexistente → `404`).
- **Cambios**:
  - `app/Services/Audit/SemanticBatchContract.php`: ampliado `PRODUCT_PROMPT` con criterio para dispositivos médicos e insumos sin principio activo (tipo de producto y especificación técnica: capacidad, dimensiones, calibre o talla), prevalencia de concentración porcentual explícita frente a descriptores redundantes de empaque (`2%` + `2 G / 30 Ml-tubo`) e invalidación automática en Redis vía `promptHash()`.
  - `app/Services/Audit/Pipeline/ExtractionPromptBuilder.php`: agregada directiva anti-truncado para artículos combinados con múltiples principios activos o concentraciones en `items`.
  - `app/Services/Audit/TextNormalization.php`: agregado `articleRankingScore()` (ranking unificado con compactación `<número><unidad>` incluido `CC`, limpieza de conteos `C*<n>` y plural `-S`) y helper compartido `jaccardSimilarity()`; retirado código heurístico sin diccionario (`ARTICLE_NON_CLINICAL_WORDS` / `articlesShareClinicalIdentity()`).
  - `app/Services/Audit/Pipeline/DocumentPolicyEngine.php`: simplificado `evaluateArticleSetField()` y la ruta escalar `article_name` mediante el helper compartido `matchesNormalizedArticleLexically()` (Fase 1 léxica estricta tras `normalizeArticleName()` + escalado directo al juez semántico / caché Redis); unificado Tier 2 en `rankUnmatchedCandidates()` mediante `articleRankingScore()` y selección de motivo por mayor puntaje léxico.
  - `app/Services/Audit/Pipeline/SemanticEvaluationStore.php`: `waves()` agrupa en Ola 2 (`cursor >= 1`) todos los candidatos restantes no cacheados (respetando `MAX_PAIRS = 16`).
  - `app/wrap/core/tools/GetDispensation.php` y `app/wrap/capabilities.php`: migración a `POST /dispensation` (`DisDetNro` obligatorio, `DisId` opcional) e inyección opcional de `ApiClient`.
  - Pruebas agregadas/actualizadas en `TextNormalizationTest`, `SemanticBatchContractTest`, `ExtractionPromptBuilderTest`, `SemanticEvaluationStoreTest`, `DocumentPolicyEngineTest` y `GetDispensationTest`.
- **Documentación y Skills sincronizadas**: `plans/features/audit-workflow.md`, `website/docs/features/audit-workflow.md`, `plans/features/mcp-integration.md`, `.agent/skills/audfact-audit-gemini/SKILL.md`, `.agent/skills/audfact-mcp-wrap/SKILL.md` y `.knowledge/{00-START-HERE,06-reglas-de-negocio/business-rules,08-integraciones/integrations,10-apropiacion-tecnica/known-issues}.md`.

## [2026-11-30] — refactor(audit): simplificación de SemanticBatchContract y hash automático de prompt (`clean-rebuild-policy`)

- **Problema**: Bajo la regla de negocio vigente (*equivalencia = mismo principio activo + misma concentración; todo lo demás se ignora*), `SemanticBatchContract` mantenía subcriterios legacy (`PRODUCT_CRITERIA`, `unresolved_differences`, `criteriaSupportMatch()`, `INCONSISTENT_CRITERIA_PREFIX`, `Logger::warning('semantic_clinical_contradiction_degraded')`), constantes manuales de versión (`VERSION`, `PERSON_PROMPT_VERSION`, `promptVersionFor()`) que acoplaban `PERSON` con `PRODUCT` vía `$snapshot['versions']['prompt']`, ambigüedad en `"dosis"` dentro del prompt `PRODUCT` y omisión de `document_context` en `PERSON`.
- **Cambios**:
  - `app/Services/Audit/SemanticBatchContract.php`: retiradas las constantes manuales `VERSION`, `PERSON_PROMPT_VERSION` y `promptVersionFor()`; introducidos `systemInstruction(SemanticMatchPurpose)` y `promptHash(SemanticMatchPurpose)` (SHA-256 automático del prompt); unificado el schema de `PRODUCT` y `PERSON` en `{pair_id, is_match, reasoning}` retirando `PRODUCT_CRITERIA`, `unresolved_differences`, `criteriaSupportMatch()`, `INCONSISTENT_CRITERIA_PREFIX` y dependencia de `Logger`; extraídos helpers cohesivos (`normalizeInputPairs()`, `decodeResults()`, `assertValidResultItem()`); refinado el prompt `PRODUCT` (`posología` en lugar de `dosis`, conversiones equivalentes de unidades y `document_context`); y restaurado el prompt canónico `PERSON`.
  - `app/Services/Audit/Pipeline/SemanticEvaluationStore.php` y `app/Services/Audit/Pipeline/RulesEvaluationWorker.php`: `buildPlan()` consume `SemanticBatchContract::promptHash($purpose)` por cada par y `buildSemanticSnapshot()` retira la clave acoplada `versions['prompt']`.
  - Pruebas actualizadas: `tests/Services/Audit/SemanticBatchContractTest.php` (`testPromptHashesIsolateEachPurposeAndIncludeConciseDirective`, `testProductPromptAndSchemaEnforceActiveIngredientAndConcentrationOnly`), `tests/Services/Audit/SemanticMatchJudgeTest.php` y hashes deterministas de `T3` en `tests/Services/Audit/Events/DocumentPolicyEngineTest.php`.
- **Documentación y Skills sincronizadas**: `plans/features/audit-workflow.md`, `website/docs/features/audit-workflow.md`, `plans/changelog.md` y `.agent/skills/audfact-audit-gemini/SKILL.md`.

## [2026-11-27] — refactor(audit): erradicación de comparador semántico individual legacy v1 (`clean-rebuild-policy`)

- **Problema**: Tras la consolidación de ejecución durable v2 (`SemanticEvaluationWorker` + `SemanticBatchContract`), seguía viva en el repositorio la ruta semántica individual legacy v1 (`SemanticMatchPromptBuilder`, `SemanticMatchJudge::evaluate()`, caché `audfact:semantic:match:*`, constantes `PURPOSE_*`, fallback muerto `DocumentPolicyEngine::tryBatchSemanticMatch()` y variables `GEMINI_SEMANTIC_{MAX_OUTPUT_TOKENS,THINKING_LEVEL,THINKING_BUDGET}`). Mantener dos definiciones de prompts sin fuente única de verdad provocaba divergencia de reglas y confusión operativa.
- **Eliminaciones y cambios**:
  - Eliminados `app/Services/Audit/SemanticMatchPromptBuilder.php` y `tests/Services/Audit/SemanticMatchPromptBuilderTest.php` (0 consumidores productivos).
  - Refactorizado `app/Services/Audit/SemanticMatchJudge.php`: deja de implementar `SemanticMatchResolver` y retira `evaluate()`, caché v1 en Redis, `SemanticMatchPromptBuilder` y constantes `PURPOSE_*`; conserva únicamente `evaluateBatch()` delegando en `SemanticBatchContract`.
  - Actualizado `app/Services/Audit/Pipeline/SemanticEvaluationWorker.php`: `new SemanticMatchJudge($gateway)` sin dependencia muerta de `RedisClient`.
  - Limpiado `app/Services/Audit/Pipeline/DocumentPolicyEngine.php`: eliminado `tryBatchSemanticMatch()` y la rama batch muerta de `evaluateArticleSetField()`; sustituidas las constantes string duplicadas por el enum cerrado `SemanticMatchPurpose`.
  - Retiradas las variables obsoletas `GEMINI_SEMANTIC_MAX_OUTPUT_TOKENS`, `GEMINI_SEMANTIC_THINKING_LEVEL` y `GEMINI_SEMANTIC_THINKING_BUDGET` de `.env.example`, `.github/workflows/deploy-production.yml` y `AGENTS.md`.
  - Reescrito `tests/Services/Audit/SemanticMatchJudgeTest.php` sobre el contrato activo `evaluateBatch()`, retirado el test legacy de `DocumentPolicyEngineTest` y limpiada `INDIVIDUAL_TOKENS_ENV` en `SemanticBatchContractTest`.
- **Documentación y Skills sincronizadas**: `AGENTS.md`, `README.md`, `plans/architecture.md`, `plans/features/audit-workflow.md`, `website/docs/features/audit-workflow.md`, `.agent/skills/audfact-audit-gemini/SKILL.md`, `.agent/skills/audfact-project-overview/SKILL.md`, `.agent/skills/audfact-runtime-docker/SKILL.md`, `.agent/skills/phpunit-test-architect/references/audfact-project-conventions.md`.

## [2026-11-25] — fix: orden determinista de candidatos en la resolución semántica (`SDD-SEMANTIC-RESOLVE-001`)

- **Problema**: `DomainException: semantic_result_missing` en la etapa `policy` para auditorías con varias filas huérfanas (muestra local: 5 de unas 100 auditorías de un job del cliente 2624). El plan se construye con `SemanticCandidateCollector`, que nunca devuelve positivos; `evaluateResolved()` agregaba cada positivo de la Fase 3 a `$matchedFdv` y el ranking de las filas siguientes cambiaba, de modo que pedía un par que `SemanticEvaluationStore::advance()` había dejado sin veredicto al cortar la fila en su primer positivo.
- **Cambio**: `DocumentPolicyEngine::evaluateArticleSetField()` copia `$matchedFdv` al entrar en la Fase 3 (`$assignedBeforeSemantic`) y la pasa a las dos llamadas a `rankUnmatchedCandidates()` (pares huérfanos del batch y bucle individual). La condición `isset($matchedFdv[$fi])` conserva el estado vivo. Sin cambios en `ResolvedSemanticResolver`, `SemanticCandidateCollector`, `SemanticEvaluationStore` ni `RulesEvaluationWorker`.
- **Invariantes**: el orden de pares por fila en la reproducción es el prefijo resuelto del orden planificado (INV-1); el plan v2 no cambia (INV-2); el nivel 2 de INV-3 de `plans/sdd-optimizacion-homologacion-semantica-evidencia.md` queda enmendado como «asignados antes de iniciar la Fase 3»; el resultado por campo no cambia ante veredictos fijos (INV-4).
- **Contrato**: el `detalle` de una fila agotada puede cambiar cuando un positivo previo alteraba su orden: ahora publica el primer razonamiento no nulo en el orden planificado (D-5, aprobada el 2026-11-25).
- **Pruebas**: `DocumentPolicyEngineTest` T1-T6 (84 tests). T4 es una guardia permanente: matriz de 784 máscaras de veredictos sobre seis fixtures sintéticos; ejecutarla con cada cambio de la Fase 3 o de `rankUnmatchedCandidates()`.
- **Despliegue y rollback**: reconstruir `worker-policy` con `operation=deploy`; revertir con `operation=deploy` e `image_tag=<SHA anterior>` (validación `git merge-base --is-ancestor 45fd44b <SHA anterior>`), nunca con `operation=rollback`.
- **Spec**: SDD-SEMANTIC-RESOLVE-001 v3 (pendiente Q-1 antes de integrar y desplegar).

## [2026-11-24] — fix: predicado de fecha SARGable compatible con SQL Server (hotfix `SDD-BATCH-001`)

- **Problema**: `InvoicesModel::buildOptimizedBatchSql()` usaba `CONVERT(datetime, :dateFromD, 23)` y `DATEADD(day, 1, CONVERT(datetime, :dateToD, 23))`. Medido contra SQL Server 16.0.4225 (compatibilidad 160, conexión `db2`): SQLSTATE 22007 «Conversion failed», incluso con el literal `'2026-01-01'`. Toda congelación de batch fallaba.
- **Cambio**: `d.DisFecSol >= CAST(:dateFromD AS date) AND d.DisFecSol < DATEADD(day, 1, CAST(:dateToD AS date))`. La semántica (inicio inclusivo, fin inclusivo por día completo) no cambia y no depende del idioma de sesión.
- **Pruebas**: `tests/Models/InvoicesModelTest.php` espera el predicado nuevo y añade un test que impide volver a `, 23)` o `CONVERT(datetime, :dateFromD`.

## [2026-11-24] — Admisión VIP, despliegue y documentación de aislamiento de carriles (`SDD-BATCH-002`, parte B)

- **Motivación**: la ráfaga de `POST /audit/single` (`P-F3-01..03`) saturó la cola VIP y detuvo a los descargadores; el límite por IP de Nginx no la habría frenado (`P-F3-02`).
- **Componentes**:
  - `AuditExecutionConfig::priorityAdmissionMaxWaitMs()` (`AUDIT_PRIORITY_ADMISSION_MAX_WAIT_MS`, defecto `1200000`, mínimo `1000`).
  - `AuditAdmissionGuard::priorityLaneAtCapacity()`: `true` si `oldest_wait_ms` del carril `priority` alcanza el límite en cualquier etapa.
  - `AuditController::assertPriorityAdmission()` invocada en `single()` tras `assertAuditAdmission()`: `429` + `Retry-After: 60` si saturado; `503` + `Retry-After: 5` si las métricas fallan. `async()` queda fuera (`INV-F3-05`).
  - `deploy-production.yml`: cuatro variables nuevas (`env:` y `write_env_var`), defectos `AUDIT_WORKER_EXTRACTION_VIP_REPLICAS=6` y `AUDIT_WORKER_SEMANTIC_VIP_REPLICAS=3`, y `worker-downloader` sustituido por `worker-downloader-vip worker-downloader-batch` en la verificación de salud y en los logs.
  - Documentación: `.env.example`, `AGENTS.md`, `README.md`, `plans/docker-operations.md`, `plans/high-availability.md`, `plans/features/audit-workflow.md`, `website/docs/features/audit-workflow.md`, `.agent/skills/audfact-runtime-docker/SKILL.md`.
- **Pruebas**: `AuditAdmissionGuardTest`, `AuditControllerTest` y `AuditExecutionConfigTest` ampliados.
- **Pendiente de integración**: sustituir `worker-downloader` en `v2_services` y en el `docker compose stop` del paso de cutover/rollback que añade `SDD-BATCH-001` (no existen en este árbol); ejecutar `gh variable set --env production` de las variables nuevas antes del deploy.
- **Spec**: `plans/sdd-aislamiento-carriles-y-descarga.md` (v1.3).

## [2026-11-24] — Estabilización batch: migración, mantenimiento y despliegue (`SDD-BATCH-001` parte C)

- **Problema y motivación**: el esquema v2 de jobs batch (estado compacto, hashes `audits`/`by_dispensa`, reserva por `DisDetNro`, fencing) necesita una migración controlada de los datos v1, un rollback seguro, un cierre automático de jobs atascados (`R-STALE`) y un `gc()` que recolecte las claves v2 sin cargar jobs enteros en memoria.
- **Cambios**:
  - `BatchJobStore`: `migrateBatchV2(bool $clearClaims)`, `repairJobStates()`, `reconcileJobTelemetryMetrics()` y `rollbackBatchV2()` con los Lua de la Sección 9 (`MIGRATE_JOB_KEY_LUA`, `MIGRATE_RESERVATION_KEY_LUA`, `MIGRATE_CLAIM_LOCK_LUA`, `ROLLBACK_*`). Desviación defensiva: los Lua normalizan `cjson.null` a cadena vacía antes de usarlo como identidad.
  - `AuditExecutionMaintenance::gc()`: reaper (`reapStaleJob`) con presupuesto, pausa y `resumed_at_ms`; reanudación pre-bucle de `reap_job_id`; HSCAN reanudable con `hscan_sha1`; reservas huérfanas de jobs terminales (`X-F2-B1`); pasada legada `disid:*` persistida entre ticks (`X-F2-B3`); guarda `enteredPatternLoop` en `finally` (`R5-F2-B2`, `R5-F2-I1`); `jobs_reaped` en `heartbeat:meta` reiniciado por tick. Un job con `STRLEN >= 2048` (v1 residual) se omite con `Logger::critical('gc_v1_job_state_after_migration')`.
  - `AuditExecutionInspector`: `snapshot()` usa `HLEN job:{id}:audits`; nuevos `reapStaleJobs()` y `repairCorruptedJobs()`.
  - `AuditBatchMaintenanceCommands` (nuevo) + `bin/audit-execution-maintenance.php`: `migrate-batch-v2 [--clear-claims]`, `rollback-batch-v2`, `repair-jobs [--force-stale[=jobId]]`; `resume` escribe `audit:execution:resumed_at_ms`; log de arranque con `job_stale_after_seconds` y `freeze_query_timeout_seconds`.
  - `deploy-production.yml`: input `operation`, `env.OPERATION`, rollback de datos antes de `Prepare deployment directory`, barrera pausa/stop/migración antes de `Upgrade extractors`, `resume` tras heartbeat; listas de servicios filtradas contra el compose desplegado (`worker-downloader` o `worker-downloader-vip`/`worker-downloader-batch`).
  - `.env.example`, `AGENTS.md`, `plans/audit-identity-contract.md`.
- **Pendiente de despliegue**: `gh variable set` de `AUDIT_BATCH_LOCK_TTL_SECONDS`, `AUDIT_BATCH_FREEZE_QUERY_TIMEOUT_SECONDS` y `AUDIT_JOB_STALE_AFTER_SECONDS` en `production`; ejecución de la suite de integración con `RUN_REDIS_INTEGRATION=1`.

## [2026-11-23] — Optimización de homologación semántica, priorización de candidatos y completitud de evidencia (`SDD-OPTIM-SEMANTIC-EVIDENCE-2026-11`)

- **Problema y Motivación**:
  - En auditorías reales de producción (`D03261002256`, `D63261106501`, `U77261101396`, `V14261105835`), se detectaron pérdidas de razonamiento clínico en `evaluateArticleSetField()` (emitía mensaje estático descartando el motivo del LLM), colas desordenadas de candidatos en `rankUnmatchedCandidates()` donde artículos no coincidentes (`unmatched_articles`) saltaban delante de ítems primarios generando hasta 3 olas HTTP, fugas de fármacos idénticos de Capa 1 a Fase 3 por falta de separación `<número><unidad>` y abreviaturas farmacéuticas (`TAB`/`CAP`), truncamiento de `extraction_meta.valores` a la fila 0, y ambigüedad direccional de roles en `SemanticBatchContract`.
- **Componentes modificados**:
  - `app/Services/Audit/Pipeline/FieldValueResolver.php`: corregido `extractPresentItemValues()` para preservar la lista completa de valores extraídos en `evidenceMeta['valores']` (`uniquePreservingOrder()`), y corregido `mergeDocumentArticleNames()` para mantener el orden natural de aparición evitando que `unmatched_articles` adelanten a los ítems primarios. Refactorizado con `SORT_STRING` explícito para determinismo.
  - `app/Services/Audit/Pipeline/DocumentPolicyEngine.php`: implementada la priorización estricta de 3 niveles en `rankUnmatchedCandidates()` con nombres de intención claros (`$unassignedPrimary`, `$assignedPrimary`, `$unmatchedArticles`), fórmula de desempate léxico documentada; extracción del helper privado `formatInconclusiveArticleReasoning()` para desacoplar la generación del motivo clínico (`Motivo: ...`) en hallazgos `NO_CONCLUYENTE`; inicialización estricta y null-safe de `$lastReasoningByFdv`.
  - `app/Services/Audit/SemanticBatchContract.php`: agregada definición explícita de roles direccionales en los prompts (`expected` = dispensado/fuente de verdad, `actual` = documento soporte) y directriz compacta agnóstica de desambiguación de forma física principal vs empaque secundario tras guiones o corchetes para evitar falsos positivos de presentación.
  - `app/Services/Audit/Pipeline/SemanticEvaluationWorker.php`: propagados `dis_det_nro` y `document_type` en el contexto de `evaluateBatch()` para correcta nomenclatura en `logs/responseIA`.
  - `app/Services/Audit/Pipeline/ExtractionPromptBuilder.php`: incorporada regla de identidad y correlación visual en prescripciones tabulares para evitar intercambio de `NombrePaciente` y `Medico`.
  - `scripts/eval-dispensations-empirical.php`: suite CLI reproducible con las 4 dispensas reales que certifica el 100% (13/13) de los invariantes.
- **Refactorización Clean Code (clean-rebuild-policy)**:
  - Eliminación de acoplamiento rígido (hardcode): retirada de constantes de clase `FIELD_PATIENT_NAME` y `FIELD_PATIENT_DOC_NUMBER` en `DocumentPolicyEngine`. Sustituido por descubrimiento dinámico agnóstico de ancla de identidad (`resolveIdentityDocFieldName()`, `isIdentityAnchoredPerson()` y `hasVerifiedIdentityAnchor()`) a través de `fields_config`, `AuditFieldValueType::IDENTITY_DOC_NUMBER` y `CodigoCampo` (`PAC`/`MED`), garantizando extensibilidad ante cualquier catálogo de clientes.
  - Higiene del código y modelado de dominio: eliminación de duplicación en manipulación de arrays en `FieldValueResolver` (`SORT_STRING`), variables auto-explicativas en la ordenación por niveles de `DocumentPolicyEngine`, desacoplamiento de responsabilidades de formato vs evaluación y preservación estricta de todos los contratos públicos.
- **Pruebas y Verificación**:
  - Suite de evaluación empírica CLI (`php scripts/eval-dispensations-empirical.php`): **13 de 13 invariantes cumplidos (100.0%)**.
  - Suite PHPUnit (`Unit`): 1,188 tests, 6,059 aserciones, 0 fallos, 0 errores (0 regresiones).

## [2026-11-23] — Tolerancia ortográfica controlada en campos semánticos seguros (`SDD-TOL-001`)

- **Problema y Motivación**:
  - En auditorías reales como `X49260801520` (`FORMULA MEDICA`, Nueva EPS), errores tipográficos de 1 carácter impresos en el soporte físico (`JOSE ERNESTO NIETO RODRIGREZ` vs FDV `NIETO RODRIGUEZ JOSE ERNESTO`) generaban `NO_CONCLUYENTE` y rechazo documental (`EstAud = 0`, `AdjDisEstSop = 'R'`, `RecConSopCod = 30`) pese a coincidir exactamente `DocumentoPaciente = 86030619` y los otros `37/38` campos.
  - Además, el atajo `similarity() >= 0.82` sin ordenar tokens sobre `PERSON_NAME` introducía asimetría por orden y falsos positivos de género/apellido (`MARIA`/`MARIO`, `RUIZ`/`CRUZ`), mientras `TextNormalization::normalizeText()` y `normalizePersonNameForTokenSet()` mutilaban tildes/`ñ` en minúscula al llamar `strtoupper()` antes de `stripAccents()` (`E1-TOL-B1`, detectado empíricamente sobre `251` auditorías reales de `AudDispEst`).
- **Componentes modificados**:
  - `app/Services/Audit/AuditFieldValueType.php`: agregado `allowsAlphabeticTypoTolerance(string $tipoCampo): bool` habilitado exclusivamente para `PERSON_NAME`, `INSTITUTION_NAME` y `TEXT` bajo `TipoCampo = 'S'` (excluyendo `ARTICLE_NAME` y todo campo `E`/`B`).
  - `app/Services/Audit/TextNormalization.php`: corregido orden `strtoupper(self::stripAccents(...))` en `normalizeText()` y `normalizePersonNameForTokenSet()` (`E1-TOL-B1`); agregados `matchTokenSetWithMinorAlphabeticTypo()`, `damerauLevenshteinDistance1()`, `isFinalGenderInflectionDiff()` (intercambio `A`/`O` y sufijo `-A` con raíz `>= 4`) e `isEligibleAlphabeticTypoPair()` (validación `/^[A-Z]+$/`, guarda de cardinalidad `<= 1` fuera de `PERSON_NAME`, rechazo ante ambigüedad).
  - `app/Services/Audit/Pipeline/DocumentPolicyEngine.php`: retirado chequeo duplicado `samePersonNameTokenSet()` (`:640-644`), aplicada Capa 1 determinista en `evaluateSemanticField()` con ancla obligatoria `hasVerifiedPatientIdentityAnchor()` (`DocumentoPaciente`) para `NombrePaciente`, retirado atajo asimétrico `similarity()`/`substring` en `PERSON_NAME`, y emitida traza estándar `'<doc_token>' ≈ '<fdv_token>'` en `detalle` sin alterar `valorDocumento`.
  - `app/Services/Audit/SemanticBatchContract.php` y `app/Services/Audit/Pipeline/SemanticEvaluationStore.php`: agregados `PERSON_PROMPT_VERSION = 'semantic-batch-person-v2'` y `promptVersionFor(SemanticMatchPurpose)` para invalidar selectivamente caché de `PERSON` preservando `100 %` de la caché `PRODUCT` (`semantic-batch-v1`), y alineado el system prompt batch de `PERSON`.
  - `app/Services/Audit/SemanticMatchPromptBuilder.php` y `app/Services/Audit/SemanticMatchJudge.php`: alineado `buildPersonNameContract()` e incrementado `CACHE_NAMESPACE_PERSON` de `v3` a `v4` (`v6:product` intacto).
  - Pruebas unitarias actualizadas/añadidas en `tests/Services/Audit/AuditFieldValueTypeTest.php`, `tests/Services/Audit/TextNormalizationTest.php`, `tests/Services/Audit/Events/DocumentPolicyEngineTest.php`, `tests/Services/Audit/SemanticBatchContractTest.php`, `tests/Services/Audit/SemanticMatchPromptBuilderTest.php` y `tests/Services/Audit/SemanticMatchJudgeTest.php`.
- **Documentación y Skills sincronizadas**:
  - `plans/sdd-tolerancia-ortografica-semantica.md` (`SDD-TOL-001`, aprobada en revisión independiente `agy` y validada empíricamente sobre `251` auditorías reales).
  - `plans/features/audit-workflow.md`: documentada la política `SDD-TOL-001` y el versionado selectivo de caché de personas.
  - `.agent/skills/audfact-audit-gemini/SKILL.md`: actualizados `AuditFieldValueType::allowsAlphabeticTypoTolerance()`, regla 5 de tolerancia ortográfica controlada y namespaces `v4:person` / `semantic-batch-person-v2`. Validado con `node .agent/skills/_shared/scripts/validate-skills.mjs` (`PASS`).
- **Pruebas y Verificación**:
  - Suite completa PHPUnit (`Unit`): **1,188 tests, 6,059 aserciones, 78 skipped, 0 fallos, 0 errores**.
  - Compilación Docusaurus (`npm --prefix website run build`): **SUCCESS**.
  - `0` variables de entorno nuevas (sin cambios requeridos en `.env.example` ni GitHub Environment `production`).

## [2026-11-22] — Verificación cruzada y depuración de las specs `SDD-BATCH-000/001/002` (revisión 1.1)

- **Motivación**:
  - Depurar las tres especificaciones pendientes de implementar antes de codificar, siguiendo `system.md` (CP3 especificación, CP4 planificación, 17.1 control de deriva). Se verificaron 18 afirmaciones contra el código en `HEAD` (`2d1a467`) con evidencia `archivo:línea` por dos verificadores independientes (grep del orquestador y un agente Sonnet sin contexto previo).
- **Componentes modificados** (solo documentación; no se tocó código):
  - `plans/sdd-aislamiento-carriles-y-descarga.md` (`SDD-BATCH-002`): baseline de caché `3 GiB`, réplicas `semantic-batch 12` / `extraction-batch 36`, `DEC-F3-08` sin degradar semantic-batch (`+7 GiB`), dependencia técnica explícita de `SDD-BATCH-001`, renombrado de `worker-downloader` también en `v2_services`, Mapa de Endpoints de `AGENTS.md` y `CA-F3-09` ampliado.
  - `plans/sdd-estabilizacion-batch-y-mantenimiento.md` (`SDD-BATCH-001`): `SUP-04` reconciliado con `DEC-F3-08`, caché y compuerta marcadas «sin cambios en esta fase», `claimIdempotencyKey()` como heredado de `SDD-BATCH-000`, guarda `$argc` reescrita, criterios con ID `CA-F2-01..16` y matriz REQ→CA.
  - `plans/sdd-hotfix-mantenimiento-ejecucion.md` (`SDD-BATCH-000`): perímetro añade `plans/changelog.md` y `AGENTS.md`.
  - Las tres specs pasan a versión `1.1` con `Registro de revisión ASEO (2026-11-22)` (estado `PENDING_APPROVAL`).
- **Revisión 1.2 (decisiones del usuario, mismo día; verificada por un agente independiente, 2 inconsistencias menores corregidas)**: las tres specs suben a **Nivel A** (implementables; despliegue condicionado).
  - `000`: Nivel B → A (baseline = `HEAD`, producción es copia fiel de local; `SUP-F1-03`/`04` mitigados; `docker-compose.yml:60,73` verificado).
  - `001`: se mantiene Nivel A condicionado a `SUP-03`; se añade `CA-F2-17` para `REQ-07` (cifras de `DEC-06`).
  - `002`: Nivel C → A. `AUDIT_DOCUMENT_STREAM_READ_COUNT` por defecto `5` (el cliente de Drive tiene timeout `60 s`: con `10` se incumplía la regla `readCount × timeout < 600 s`); `429` aceptado para todos los clientes; umbral VIP `20 min` y `+7 GiB` de memoria aprobados.
- **Pendientes**:
  - Orden de implementación obligatorio: `000` → `001` → `002`, con despliegues separados.
  - Despliegue de `001` condicionado a `000` estable `24 h` (`SUP-03`); de `002`, a `000` y `001` estables `24 h` y al `gh variable set` previo.

## [2026-11-22] — Hotfix de mantenimiento de ejecución (`SDD-BATCH-000`)

- **Problema y motivación**: el proceso `worker-execution-maintenance` agotaba `memory_limit` (512M) dentro de `gc()` cada 19–42 s (`H11`, `E20`) y nunca escribía el heartbeat; con el heartbeat ausente la admisión respondía 503. En producción, `P-F1-03` registró 406,3 MiB / 512 MiB con 42 h de ejecución. Además, la pausa `audit:admission:paused` sin TTL dejó la intake de `worker-batch` cerrada sin aviso (`P-F1-01`).
- **Cambios**:
  - `AuditExecutionMaintenance`: `tick()` con deadline de 2.500 ms; outbox en ráfaga; intake `COUNT 200` con `.priority` antes que `.batch`; GC con presupuesto (500 ítems / 500 ms / 256 MiB) y estado persistido en `audit:execution:gc:cursors`; heartbeat y meta en un único `eval`; `expireLegacyIdempotency()`.
  - `AuditStateStore`: `getAuditStatus()` y `readAuditRetentionMetadata()` (lectores compactos vía Lua); `RECOVER_FAILED_AUDIT_LUA` recibe el umbral de heartbeat como `ARGV[7]`.
  - `AuditExecutionConfig`: `HEARTBEAT_TTL_SECONDS = 30` y `HEARTBEAT_MAX_AGE_MS = 30000` (fuente única).
  - `AuditAdmissionGuard`: umbral de heartbeat desde `HEARTBEAT_MAX_AGE_MS` (antes 10.000 ms).
  - `BatchJobStore::claimIdempotencyKey()`: `SET NX EX max($ttl, AUDIT_JOB_TTL)` en un único eval; `$ttl <= 0` lanza `InvalidArgumentException`.
  - `AuditController::async()`: captura `InvalidArgumentException` y responde 500 controlado.
  - `bin/audit-execution-maintenance.php`: comando `idem-expire-legacy`; aviso por `stderr` en `pause`/`observe`; contexto de arranque ampliado.
- **Pruebas**: `AuditMemoryCompactionAndGcTest` (T-U1, T-U5, T-U6), `AuditAdmissionGuardTest` (T-U2), `RedisTtlConfigTest` (T-U3), `AuditControllerTest` (T-U4), `AuditDlqRecoveryRedisTest` (T-I6) y `AuditExecutionMaintenanceTickRedisTest` (T-I2..T-I15, requiere Redis).
- **Certificación**: suite PHPUnit local 1.165 pruebas, 5.889 aserciones, 95 omitidas (incluye las de integración Redis), 0 fallos.
- **Pendiente de despliegue** (ver spec, secciones 14 y 20): verificar `redis_version >= 7.0`, `appendonly yes` y `appendfsync always`; después `idem-expire-legacy` hasta `expired = 0`; `resume` si `audit:admission:paused` quedó activo.

## [2026-11-20] — Sintonización de concurrencia y ampliación de caché documental (`SDD-SCALE-001`)

- **Problema y Motivación**:
  - Tras el análisis forense del job masivo `685ebaf6-cc23-404e-92d1-ddf950712929` (2,100 facturas de NUEVA EPS), se determinó que el 98.2% del tiempo total de procesamiento correspondió a espera pasiva en cola (10.2 min en extraction stream, 8.6 min en semantic stream) y saturación de la compuerta de prefetch (5,565 pausas por límite de 1.5 GB en memoria).
  - El servidor de producción dispone de 15.55 GB de RAM con solo 2.5 GB utilizados (< 20% de utilización de memoria).
- **Componentes modificados y calibrados**:
  - `app/Services/Audit/Pipeline/AuditDocumentCache.php`: actualizado el valor por defecto de `$maxBytes` a `3221225472` (3.0 GB).
  - `docker-compose.yml`:
    - `worker-extraction-batch.deploy.replicas`: calibrado a `${AUDIT_WORKER_EXTRACTION_BATCH_REPLICAS:-36}` (aumento de 24 a 36 réplicas para desatascar la extracción multimodal con Gemini).
    - `worker-semantic-batch.deploy.replicas`: calibrado a `${AUDIT_WORKER_SEMANTIC_BATCH_REPLICAS:-12}` (aumento de 6 a 12 réplicas para eliminar la latencia acumulada en inferencia semántica).
  - `.env.example` y `.env`: actualizados `AUDIT_WORKER_EXTRACTION_BATCH_REPLICAS=36`, `AUDIT_WORKER_SEMANTIC_BATCH_REPLICAS=12` y `AUDIT_DOCUMENT_CACHE_MAX_BYTES=3221225472` (3 GB / 4096 entradas).
  - GitHub Environment `production`: sincronizadas remotamente mediante `gh variable set` las 3 variables de entorno (`AUDIT_WORKER_EXTRACTION_BATCH_REPLICAS`, `AUDIT_WORKER_SEMANTIC_BATCH_REPLICAS` y `AUDIT_DOCUMENT_CACHE_MAX_BYTES`).
- **Especificaciones y Trazabilidad**:
  - Spec SDD creada: `plans/sdd-sintonizacion-concurrencia-y-cache.md` (SDD-SCALE-001).
  - GitHub Issue asociado al desperdicio de tokens y política de degradación parcial: `#46` (`https://github.com/jfrem/AudFact/issues/46`).
- **Pruebas y Verificación**:
  - Suite completa PHPUnit (`Unit`): **1,134 tests, 5,851 aserciones, 78 skipped, 0 errores, 0 fallos**.
  - Validación de paridad de variables en GitHub Actions Environment `production` certificada vía `gh variable list --env production`.


## [2026-11-19] — Nueva skill de diagnóstico causa raíz en 5 capas (`audfact-incident-diagnosis`)

- **Motivación**:
  - Formalizar en una metodología determinista y reutilizable el proceso forense aplicado durante el incidente de producción del 2026-11-19 (bloqueo simultáneo por *Head-of-Line* SQL Server `08S01` en `worker-batch` y compuerta `audit:admission:paused = 1` en Redis, más distinción de jobs huérfanos históricos y falsos positivos).
- **Componentes creados y sincronizados**:
  - `.agent/skills/audfact-incident-diagnosis/SKILL.md`: protocolo estructurado en Paso 0 (triaje HTTP con `/health`, `/metrics/async`, `/audit/jobs`) + 5 Capas de Aislamiento (Host/Hardware → Docker/Runtime → Redis durable v2 → Dependencias Externas → Dominio), mecánica segura PowerShell/Base64/SSH, compuerta de remediación quirúrgica bajo aprobación y formato obligatorio de reporte RCA.
  - `.agent/skills/audfact-incident-diagnosis/agents/openai.yaml`: interfaz de activación compatible con el validador del repositorio.
  - `.agent/skills/audfact-incident-diagnosis/references/diagnostic-commands.md`: batería de comandos de solo lectura para las 5 capas y comandos de remediación condicionados a aprobación.
  - `.agent/skills/audfact-incident-diagnosis/references/symptom-playbooks.md`: playbooks por síntoma (jobs en `pending`, HTTP `503 audit_capacity_unavailable`, atasco en etapas intermedias, acumulación en `audit.dlq`, `/health` degradado/`502`/`504`) y guía de falsos positivos comunes (`total: 0` completado, `PEL > 0`, prefijo `audfact:`, strings JSON vs hashes).
  - Registros y documentación sincronizados: `.agent/skills/catalog.json`, `.agent/skills/aliases.json`, `.agent/skills/bundles.json` (bundle `audfact-ops`), `.agent/skills/validation-baseline.json`, `.agent/skills/CATALOG.md` y `AGENTS.md`.
- **Verificación**:
  - Validación de skills (`node .agent/skills/_shared/scripts/validate-skills.mjs`): `PASS (25 skills, 9 bundles)`.
- **Optimización posterior (revisión contra el código)**:
  - Correcciones factuales: `resume` exige heartbeat ≤ 10000 ms y ausencia de `atCapacity` (si no, `maintenance_unhealthy`); `durability-check` también exige `aof_rewrite_in_progress=0`; orden real de `assertAccepting()` (protocolo primero); `/metrics/async` responde 503 si el protocolo v2 está roto; la Capa 5 dejaba de consultar `/audit/results/{facNro}` con un `dis_det_nro` y ahora usa `?facNitSec=&dateFrom=`; añadido el servicio `docs` y réplicas reales.
  - Seguridad: `redis-cli` toma `REDIS_PASSWORD` dentro del contenedor vía `REDISCLI_AUTH` (sin leer `.env` del host ni exponerla en `argv`).
  - Operabilidad: tabla señal → capa → playbook con enlaces, semántica de `jobs.pending/queued/running`, regla de doble lectura ≥ 60 s, catálogo de comandos de mantenimiento (`pause`, `observe`, `resume`, `protocol`, `reconcile`, `outbox`, `gc`) con precondiciones, preámbulo Redis único, modo local sin SSH y nuevos falsos positivos (`prefetch_pauses`, `maintenance_unhealthy`).

## [2026-11-17] — Mensajes claros y accionables para el auditor humano en rechazos de integridad documental (`SDD-DOC-REJECTION-MESSAGES-001`)

- **Problema y Motivación**:
  - Al consultar el resultado de auditorías rechazadas preventivamente como `X07261005323`, `findings[].detalle` mostraba `"Documento rechazado por validación de integridad: DOCUMENT_EXCEEDS_PAGE_LIMIT"` y `documentDecisions[].payload.hallazgos[0].Descripcion` mostraba `"Documento no procesable: DOCUMENT_EXCEEDS_PAGE_LIMIT"`, obligando al auditor humano a descifrar códigos internos en inglés.
- **Componentes modificados**:
  - `app/Services/Audit/Pipeline/DocumentRejectionReason.php`: unificada la fuente de verdad en `AUDITOR_MESSAGES` (eliminando duplicación entre `ALLOWED` y `match` y evitando APIs públicas solo-test) junto con `describeForAuditor(string $reason, string $documentName, ?int $maxPages = null): string` usando `strtr()` seguro para las 14 razones con explicaciones claras y accionables en español (incluyendo el límite vigente `PDF_MAX_PAGES` para `DOCUMENT_EXCEEDS_PAGE_LIMIT`), más fallback legible ante códigos desconocidos.
  - `app/Services/Audit/Pipeline/RulesEvaluationWorker.php`: `buildContentRejectedPolicyResult()` resuelve un único `$detail` mediante `DocumentRejectionReason::describeForAuditor()` (pasando `DocumentPdfRasterizer::resolveMaxPagesFromEnv()` cuando aplica `DOCUMENT_EXCEEDS_PAGE_LIMIT`) y lo asigna consistentemente a `finding['detalle']` y `document_decision['payload']['hallazgos'][0]['Descripcion']`, preservando el código técnico en `document_decision['rejection_reason']`.
  - Documentación y skills (`audfact-docs-sync`): actualizados `plans/architecture.md`, `plans/features/audit-workflow.md`, `website/docs/features/audit-workflow.md` y `.agent/skills/audfact-audit-gemini/SKILL.md`.
- **Pruebas y Verificación**:
  - `tests/Services/Audit/Pipeline/DocumentRejectionReasonTest.php`: validación por reflexión (`ReflectionClassConstant::IS_PUBLIC`) sobre las 14 constantes declaradas, límite configurado/`null`, `%` literal en nombre de documento y fallback.
  - `tests/Services/Audit/Events/RulesEvaluationWorkerTest.php`: verificada coherencia `detalle === Descripcion`, propagación dinámica de `PDF_MAX_PAGES` vía `Env::set()` con restauración en `finally` y mensaje claro en `UNKNOWN_FILE_SIGNATURE` y `DOCUMENT_EXCEEDS_PAGE_LIMIT` (`23 tests, 238 aserciones`, OK).
  - Suite completa PHPUnit (`Unit`): **1,134 tests, 5,851 aserciones, 78 skipped, 0 errores, 0 fallos**.
  - Validación de skills (`validate-skills.mjs`): `PASS (24 skills, 9 bundles)`.

## [2026-11-17] — Retiro de `AUDIT_RESPONSE_IA_DIR` y aislamiento solo-desarrollo de `AUDIT_RESPONSE_IA_ENABLED` (`SDD-RESPONSE-IA-ENV-CLEANUP-001`)

- **Política aplicada (`/clean-rebuild-policy`)**:
  - **Eliminación de `AUDIT_RESPONSE_IA_DIR`**: variable de entorno obsoleta sin consumidores productivos (`ResponseIADiskStore` aplica hard-deny cuando `APP_ENV !== 'development'` y ya resuelve `/var/www/html/logs/responseIA` en Docker o `logs/responseIA` en Windows local). En GitHub Environment `production` había quedado incluso almacenada con un path corrupto de MSYS.
  - **Aislamiento solo-desarrollo de `AUDIT_RESPONSE_IA_ENABLED`**: se conserva como interruptor local en desarrollo (`APP_ENV=development`), pero se excluye del flujo de despliegue productivo.
- **Componentes modificados**:
  - `app/Services/Audit/ResponseIADiskStore.php`: eliminadas `ENV_DIR`, `DEFAULT_BASE_DIR`, la bifurcación por `/var/www/html` y la lectura `Env::get('AUDIT_RESPONSE_IA_DIR')`; `resolveDefaultBaseDir()` resuelve siempre `dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'responseIA'` (equivalente a `Core\Logger`), manteniendo `construct(?string $baseDir = null)` y el hard-deny en `APP_ENV !== 'development'`.
  - `.env.example` y `.env`: eliminada `AUDIT_RESPONSE_IA_DIR` y documentado que `AUDIT_RESPONSE_IA_ENABLED` aplica únicamente con `APP_ENV=development`.
  - `.github/workflows/deploy-production.yml`: retiradas `AUDIT_RESPONSE_IA_ENABLED` y `AUDIT_RESPONSE_IA_DIR` de `env:` y de `write_env_var`.
  - `scripts/sync-github-production-env.sh`: agregada lista `DEV_ONLY_KEYS=(AUDIT_RESPONSE_IA_ENABLED)` para omitirla automáticamente en sincronizaciones y generación de `.env.production` sin romper la paridad `.env` ↔ `.env.example`.
  - `AGENTS.md`, `README.md`, `CHANGELOG.md`, `plans/architecture.md`, `plans/architecture-executive-report.md`, `plans/docker-operations.md`, `plans/deployment-and-ci.md`, `plans/features/audit-workflow.md`, `website/docs/features/audit-workflow.md`, `.agent/skills/audfact-audit-gemini/SKILL.md` y `.agent/skills/audfact-runtime-docker/SKILL.md`: sincronizados sin `AUDIT_RESPONSE_IA_DIR` y con el contrato actualizado de `PDF_MAX_PAGES` (`DOCUMENT_EXCEEDS_PAGE_LIMIT`, sonda `pdfinfo` y partición Redis `:maxp:{maxPages}`).
  - GitHub Environment `production`: verificado el retiro remoto de `AUDIT_RESPONSE_IA_DIR` y `AUDIT_RESPONSE_IA_ENABLED`.
- **Pruebas y Verificación**:
  - `tests/Services/Audit/ResponseIADiskStoreTest.php` y `tests/Services/Audit/GeminiGatewayTest.php`: migrados a inyección directa por constructor (`new ResponseIADiskStore($dir)`), sin mutar variables globales de ruta; añadida prueba `testProductionNeverPersistsWhenConstructedWithDefaults()`.
  - Suite completa PHPUnit (`Unit`): **1,130 tests, 5,756 aserciones, 78 skipped, 0 errores, 0 fallos**.
  - Validación de skills (`validate-skills.mjs`): `PASS (24 skills, 9 bundles)`.
  - Verificación de contrato de entorno (`Env::get`/`getenv` vs `.env.example`): `0` variables faltantes.
  - Compilación del portal de documentación Docusaurus (`cd website && npm run build`): ejecutada y verificada en verde tras la sincronización documental.

## [2026-11-17] — Rechazo preventivo por límite de páginas en adjuntos PDF y blindaje de rasterización (SDD-PAGE-LIMIT-REJECTION-001)

- **Problema y Causa Raíz (Dispensas X07261005323, X07261007282, U98261100047, X07260907393, X07261100143)**:
  - En el lote batch `dd5de84b-6d7f-46b6-8310-40c62bd871fc` en producción, se presentaron fórmulas médicas anómalas de 40 a 80+ páginas (historias clínicas y epicrisis anexas indebidamente como soporte).
  - El límite duro interno anterior `DocumentPdfRasterizer::MAX_PAGES = 50` lanzaba una `RuntimeException` no tipada al superar 50 páginas.
  - Al no estar capturada como no conformidad documental en `DocumentExtractionWorker`, agotaba los 3 reintentos del stream Redis, precipitaba la auditoría a la Dead Letter Queue (`audit.dlq`) y la marcaba con `status: failed`, interrumpiendo el flujo operativo en vez de clasificarla para revisión humana con no conformidad.
- **Arquitectura de Doble Capa y Prevención Anti-DoS**:
  - `DocumentPdfRasterizer.php`:
    - Retirada la constante obsoleta `MAX_PAGES = 50` (sin consumidores verificables) y reemplazados los literales mágicos por constantes explícitas: `DEFAULT_MAX_PAGES = 10`, `MIN_ALLOWED_PAGES = 1`, `MAX_ALLOWED_PAGES = 100`, `DEFAULT_PROBE_TIMEOUT_SECONDS = 3` y `PROBE_POLL_INTERVAL_US = 5000`.
    - Métodos `resolveMaxPagesFromEnv()` (vía `Core\Env::get()` sin bug falsy con `"0"`, y regex estricta `/^[0-9]+$/D`) y `normalizeMaxPages()` compartido para clamping determinista `[1, 100]` (negativos → default `10`).
    - **Capa 1 (Sonda Rápida Poppler)**: `probePageCountWithPdfinfo()` ejecuta `pdfinfo` mediante `executePdfinfoProcess()` con timeout multiplataforma de 3 segundos, `bypass_shell` en Windows (`DIRECTORY_SEPARATOR === '\\'`), retención del código de salida y liberación única garantizada por `try/finally`. Si detecta `Pages: > maxPages`, lanza inmediatamente `RasterizationFailureException(PdfContentFailure::EXCEEDS_PAGE_LIMIT)` en 5-10 ms sin tocar disco ni rasterizar. Si `pdfinfo` no está instalado, falla o se agota el timeout, degrada silenciosamente a `null`.
    - **Capa 2 (Rasterización Acotada)**: Invocación de `pdftoppm` con `-f 1 -l (maxPages + 1)` o Ghostscript con `-dFirstPage=1 -dLastPage=(maxPages + 1)`. Si la cantidad de imágenes generadas supera `maxPages`, limpia de inmediato los archivos temporales y lanza `RasterizationFailureException(PdfContentFailure::EXCEEDS_PAGE_LIMIT)`, previniendo la rasterización de decenas de páginas irrelevantes. Eliminado bloque `catch` redundante en `rasterize()`.
  - `PdfContentFailure.php`: caso enum `EXCEEDS_PAGE_LIMIT = 'DOCUMENT_EXCEEDS_PAGE_LIMIT'`.
  - `DocumentRejectionReason.php`: nueva constante `DOCUMENT_EXCEEDS_PAGE_LIMIT = 'DOCUMENT_EXCEEDS_PAGE_LIMIT'`, registrada en `ALLOWED`.
  - `RasterizationProcessResult.php`: getter público `output(): string`.
  - `ExtractionCacheManager.php`: clave de caché Redis `:maxp:{$maxPages}`, normalización compartida de `maxPages` vía `DocumentPdfRasterizer::normalizeMaxPages()` en constructor y envelope obligatorio `['extracted' => ..., 'page_count' => int]`. Invalida automáticamente entradas legacy sin `page_count` o que excedan el límite configurado.
  - `DocumentExtractionWorker.php`: alinea `$cacheManager` con `$this->pdfRasterizer->getMaxPages()` en constructor, extrae la guarda única `canReplayStoredExtraction()` (reutilizada en `prepareTask()` y `processEvent()` evitando duplicación) y captura `RasterizationFailureException` emitiendo `AuditEvent::TYPE_DOCUMENT_REJECTED` con motivo `DOCUMENT_EXCEEDS_PAGE_LIMIT`.
  - Flujo downstream: `RulesEvaluationWorker` procesa el rechazo con severidad `alta`, culminando en `dbo.AudDispEst` con `EstadoDetallado = manual_review`, `EstAud = 0`, `RequiereRevisionHumana = 1` y hallazgo descriptivo de no conformidad, sin arrojar excepción no controlada ni enviar a DLQ.
- **Configuración y Despliegue**:
  - `.env.example` y `.env`: documentada variable `PDF_MAX_PAGES=10`.
  - `AGENTS.md`: registrada variable en el Catálogo de Variables de Entorno.
  - `.github/workflows/deploy-production.yml`: mapeada `PDF_MAX_PAGES: ${{ vars.PDF_MAX_PAGES }}` con fallback determinista `${PDF_MAX_PAGES:-10}`.
- **Pruebas y Verificación (TDD)**:
  - Nuevas suites unitarias: `tests/Services/Audit/Pipeline/DocumentRejectionReasonTest.php` y `tests/Services/Audit/Pipeline/ExtractionCacheManagerTest.php` (incluyendo clamping de constructor).
  - Actualización exhaustiva de `tests/Services/Audit/Pipeline/DocumentPdfRasterizerTest.php` (aislamiento de dobles, pruebas de clamping, `Core\Env` con `"0"` falsy, timeout de 3s en sonda y detección acotada).
  - Migración de fixtures de caché y nuevas pruebas en `tests/Services/Audit/Events/DocumentExtractionWorkerTest.php` (`testExceedsPageLimitRasterizationPublishesTypedDocumentRejection` y `testReplayInvalidatedWhenStoredStateLacksOrExceedsPageCount`).
  - Certificación de suite completa PHPUnit: 1,129 tests, 5,755 aserciones, 0 fallos, 0 errores, 78 skipped.

## [2026-11-13] — Captura y Evaluación de Artículos No Coincidentes en Extracción IA (SDD-UNMATCHED-ARTICLES)

- **Problema y Causa Raíz (Caso D66261005571)**:
  - En FORMULA MEDICA con prescripción de `FLUOXETINA 20MG CÁPSULAS` y entrega en FDV de `QUETIAPINA 100MG C 30 TABLETA`, Gemini devolvía `items: []` debido a la instrucción del prompt de extraer únicamente artículos que coincidieran con los candidatos de la FDV para acotar consumo de tokens.
  - Al no poblarse `items`, el motor de reglas caía en `NO_ENCONTRADO` en vez de registrar la discrepancia clínica como `NO_CONCLUYENTE` (o `COINCIDE` si existiese homologación semántica comercial).
- **Componentes y Contratos Implementados**:
  - `DocumentExtractionContractBuilder.php`: constante pública `UNMATCHED_ARTICLES_MAX = 10`. En contratos cuyo grupo `items` declara al menos un campo `article_name`, inyecta la propiedad `unmatched_articles` (`type: array`, `items: {type: string}`, `maxItems: 10`) en `properties` (ordenada inmediatamente tras `items`) y en `required`. Expone el método estático `contractDeclaresUnmatchedArticles(array $contract): bool`.
  - `ExtractionPromptBuilder.php`: instruye a Gemini a listar en `unmatched_articles` los nombres (tal como aparecen) de los artículos visibles que no coincidan con los candidatos (máximo 10, o `[]` si todos coinciden o no hay candidatos).
  - `GeminiResponseParser.php`: método `sanitizeUnmatchedArticles(array $decoded): array` que filtra valores vacíos/no-string, deduplica conservando la primera aparición (`mb_strtoupper`) y trunca deterministamente a 10. Si Gemini omite la clave, registra un warning de logging y devuelve `[]` sin romper el flujo.
  - `DocumentNormalizer.php`: método `normalizeUnmatchedArticles()` que aplica `normalizeEvidenceScalar` bajo tipo `ARTICLE_NAME` a cada elemento y propaga la lista en `normalized_result` y en el payload del evento Redis Streams `document_normalized`.
  - `FieldValueResolver.php`: método estático `mergeDocumentArticleNames(ResolvedAuditValue $base, array $unmatchedNames, AuditFieldValueType $valueType): ResolvedAuditValue` que combina ordenadamente los nombres sin alterar resoluciones ambiguas y preserva metadatos de evidencia.
  - `DocumentPolicyEngine.php`:
    - Incorpora `$unmatchedArticles` al contexto de evaluación y aplica el merge sobre los campos `article_name`.
    - **Blindaje Anti-Falso Positivo (D-11)**: los artículos residuales quedan expresamente excluidos de atajos de coincidencia difusa (substring match y similitud léxica en `evaluateSemanticField`; Jaccard en Fase 1.5 y similitud léxica en Fase 2 en `evaluateArticleSetField`). Toda discrepancia entre artículos residuales y FDV avanza obligatoriamente a la Fase 3 (`SemanticMatchJudge`) para arbitraje clínico por LLM, impidiendo falsos `COINCIDE` entre moléculas distintas que comparten dosis o presentación (`QUETIAPINA 100MG TABLETA` vs `FLUOXETINA 100MG TABLETA`).
    - Enriquecimiento del detalle en fallas de cobertura de sets de artículos, citando los artículos visibles en el documento soporte.
- **Preservación Inmutable de Modelos**:
  - Ratificado y preservado el diff en `app/Models/InvoicesModel.php` (`f.FacNitSec` → `d.DisNitSec`, join con `Clientes` para consulta de facturas).
- **Pruebas y Verificación (TDD)**:
  - Pruebas contractuales T-01 y T-01b en `DocumentExtractionContractBuilderTest.php` (6 tests, 58 assertions: OK).
  - Pruebas T-02 y T-03 en `ExtractionPromptBuilderTest.php` (11 tests, 40 assertions: OK).
  - Pruebas T-04, T-05, T-06, T-06b en `GeminiResponseParserTest.php` (19 tests, 63 assertions: OK).
  - Pruebas T-07, T-07b, T-07c en `DocumentNormalizerTest.php` (14 tests, 126 assertions: OK).
  - Pruebas T-08 y T-08b en `FieldValueResolverTest.php` (2 tests, 8 assertions: OK).
  - Pruebas T-08 a T-15 en `DocumentPolicyEngineTest.php` (72 tests, 235 assertions: OK).
  - Sincronización contractual de secciones de schema en `DocumentAuditOrchestratorTest.php` (30 tests, 382 assertions: OK).
  - Certificación de suite completa PHPUnit: 1,109 tests, 5,701 aserciones, 0 fallos, 0 errores, 78 skipped. Código de salida 0.

## [2026-11-12] — Determinismo de decisiones IA: `GEMINI_SEED` obligatoria (documentación)

- **Causa raíz de decisiones no reproducibles**: con request byte-idéntico y caché limpia, la homologación semántica de `NombreArticulo` en la factura `T59260903000` alternó entre `is_match=true` y `false` (9 llamadas: 4 `true` / 5 `false`), y la factura osciló entre `completed` y `manual_review`. El `.env` local tenía `GEMINI_SEED` vacío.
- **Documentación oficial de Google AI Studio** (`gemini-3.8-flash`): `temperature`, `topP` y `topK` están deprecados e ignorados desde Gemini 3.6; `thinkingLevel` admite `low`/`medium`/`high` y `minimal` devuelve error; `thinkingBudget` no aplica a Gemini 3; sin `seed` cada request usa una semilla aleatoria.
- **Validación**: con `GEMINI_SEED=20261112` y con `GEMINI_SEED=42`, 5/5 ejecuciones cada una devolvieron respuestas byte-idénticas (`is_match=false`, inconsistencia de concentración). La variable de repositorio ya era `GEMINI_SEED=42` (desde 2026-11-06), por lo que producción ya operaba con semilla fija; no se modificó GitHub.
- **Cambios documentales**:
  - `AGENTS.md`: `GEMINI_SEED` pasa a obligatoria operativa (`42`); `GEMINI_TEMPERATURE`/`TOP_P`/`TOP_K` marcadas como ignoradas; defaults corregidos según el código (`GEMINI_THINKING_LEVEL`, `GEMINI_EXTRACTION_*` = 8192/`low`, `GEMINI_SEMANTIC_*` = 4096/`low`, `GEMINI_MEDIA_RESOLUTION`); nueva sección «Determinismo de decisiones IA» con evidencia y procedimiento de purga de caché.
  - `.env.example`: `GEMINI_SEED=42` (alineado con el repositorio) y comentarios sobre parámetros ignorados y purga de caché.
  - `plans/architecture.md`, `plans/architecture-diagrams.md`: modelo `gemini-3.8-flash` (corrige drift `gemini-3.7-flash`) y nota de reproducibilidad.
  - Skills: `audfact-audit-gemini` (modelo, `GEMINI_SEED` obligatoria, parámetros ignorados) y `audfact-runtime-docker` (modelo, `GEMINI_SEED`, defaults de extracción y semántica).
  - Especificaciones DDF (`opt/`, v0.3.1-review):
    - `DOC-03-SPEC-AI-PROVIDER-SPI.md`: nueva regla R-19 (semilla obligatoria para reproducibilidad), descripciones del schema `AIProviderConfig` (`temperature`/`top_p`/`top_k` ignorados por Gemini ≥ 3.6; `thinking_level` sin `minimal` en 3.8; ejemplo de modelo `gemini-3.8-flash`) y fila de trazabilidad R-19 marcada como parcial.
    - `DOC-04-SPEC-PORTS-AND-ADAPTERS.md`: `model_manifest` del `AuditExecutionEnvelope` incorpora `seed` y `thinking_level`.
    - `DOC-06-PROFILE-HEALTH-DISPENSATION.md`: adaptador Gemini con modelo `gemini-3.8-flash`; se elimina «temperature 0.0 = determinismo máximo» y se documentan seed `42`, sampling ignorado y thinking `low`.
    - `SPEC-SAAS-MASTER.md`: el `model_manifest` (DEC-T-019) incluye la semilla y el nivel de razonamiento.
- **Pendiente (requiere SDD, no implementado)**: retirar `temperature`/`topP`/`topK` del payload (futuro `400`), incluir la semilla en las claves de caché semántica/extracción y comparador determinista de concentraciones antes del LLM.

## [2026-11-11] — Resiliencia Semántica y Límites de Verbosidad en Contratos IA (`SDD-SEMANTIC-RESILIENCE-VERBOSITY-LIMITS`)

- **Límites de Verbosidad en Origen para LLM (`SemanticBatchContract.php`, `SemanticMatchPromptBuilder.php`)**:
  - Directiva única `SemanticBatchContract::CONCISE_REASONING_DIRECTIVE` (máximo 2 oraciones, menos de 250 caracteres en `reasoning`), reutilizada por el system prompt del lote y por `SemanticMatchPromptBuilder` (`buildProductContract()`, `buildPersonNameContract()`) para evitar deriva entre contratos.
  - Presupuesto de salida desacoplado para lotes semánticos: configuración dedicada bajo el prefijo `GEMINI_SEMANTIC_BATCH` con default seguro de 8,192 tokens (`maxOutputTokens`) y `thinkingLevel: low`, evitando truncados prematuros (`finishReason: MAX_TOKENS` → `GEMINI_RESPONSE_OUTPUT_TRUNCATED`) provocados por consumo de tokens de razonamiento en lotes de hasta 16 pares, sin verse restringido por el límite individual de salida (`GEMINI_SEMANTIC_MAX_OUTPUT_TOKENS`).
  - Enriquecimiento declarativo en `responseSchema`: descripción del campo `reasoning` actualizada con la restricción `'Justificación técnica ultra-concisa de máximo 250 caracteres.'`.
- **Sanitización y Truncamiento Defensivo Postel (`SemanticBatchContract.php`)**:
  - Implementación de resiliencia según el principio de robustez en `validate()`: si `reasoning` excede `SemanticBatchContract::MAX_REASONING_LENGTH` (512), se trunca de forma segura (UTF-8) con sufijo `...` en lugar de fallar con excepción fatal. El truncamiento se aplica una sola vez, después de cualquier prefijo de degradación.
  - Fallback para strings vacíos o compuestos únicamente de espacios: `'Sin justificación técnica reportada.'`.
  - `SemanticFlightStore::validResult()` consume la misma constante `MAX_REASONING_LENGTH`: el límite de truncamiento y el de persistencia en caché ya no pueden divergir.
- **Degradación Conservadora de Contradicciones Clínicas con Telemetría (`SemanticBatchContract.php`)**:
  - Manejo resiliente de inconsistencias lógicas internas del modelo: en propósito `EQUIVALENCIA_PRODUCTO`, si el modelo dictamina `is_match: true` pero subcriterios clínicos indican disparidad (`same_dimensions_or_dose: false` o `unresolved_differences: true`), el validador degrada de forma médicamente segura forzando `$isMatch = false`, anteponiendo `'Inconsistencia en subcriterios de equivalencia: '` al razonamiento y registrando una advertencia operativa con `Logger::warning('semantic_clinical_contradiction_degraded', ...)` sin exponer texto clínico sensible.
  - Erradicación de excepciones fatales en bucles de reintento que enviaban documentos válidos al Dead Letter Queue (DLQ) por discrepancias semánticas menores.
- **Pruebas y Verificación (TDD)**:
  - Nueva cobertura en `tests/Services/Audit/SemanticBatchContractTest.php`:
    - `testOversizedReasoningIsSafelyTruncated`: verifica el truncamiento defensivo a 512 caracteres con sufijo elíptico.
    - `testClinicalContradictionResolvesConservativelyToNoMatch`: verifica la resolución conservadora hacia `is_match = false` sin lanzar excepción ante contradicciones clínicas.
    - `testBlankReasoningFallsBackToPersistableText`, `testDowngradedOversizedReasoningStillFitsPersistenceLimit`, `testPersonContradictionFieldsDoNotApplyAndMatchIsPreserved`: fallback, prefijo + truncamiento y propósito PERSON.
    - `testOutputBudgetUsesDefaultAndDemandsConciseReasoning`: verifica el techo predeterminado de 8,192 tokens desacoplado del límite individual, su presencia de directiva concisa y el respeto a overrides de entorno (`GEMINI_SEMANTIC_BATCH_MAX_OUTPUT_TOKENS`).
    - `testInvalidOrClinicallyContradictoryResponseIsTechnicalFailure` renombrado a `testStructurallyInvalidResponseIsTechnicalFailure`; DataProvider limitado a errores de estructura real.
    - `tests/Integration/SemanticExecutionRedisTest.php`: verificado que certifica la expectativa de 8,192 tokens para llamadas en lote.
  - Certificación de suite completa: 1,086 tests, 5,622 aserciones, 0 fallos, 0 errores, 78 skipped (integración Redis omitida localmente). Código de salida 0.

## [2026-11-10] — Refactorización Clean Code en Pipeline de Descarga y Orquestación (`SDD-CLEAN-CODE-DOWNLOAD-RESILIENCE`)

- **Enum Tipado para Almacenamiento de Adjuntos (`AttachmentStorageType.php`)**:
  - Creado enum backed `AttachmentStorageType: string` (`Url = 'URL'`, `Blob = 'BLOB'`) con método de resolución semántica unificada `fromTransport(?string $value): ?self`.
  - Reemplazo de cadenas mágicas y validaciones dispersas `in_array($type, ['URL', 'BLOB'])` en `DocumentAttachmentMatcher.php`, `AttachmentDownloadService.php` y `AttachmentDownloadWorker.php`.
- **Descomposición y Modularización de OAuth2 Google Drive (`GoogleDriveAuthService.php`)**:
  - Reemplazados números mágicos por constantes descriptivas de clase (`REDIS_KEY_TOKEN`, `REDIS_KEY_LOCK`, `DEFAULT_EXPIRY_SECONDS`, `PRE_EXPIRY_MARGIN_SECONDS`, `LOCK_TTL_SECONDS`, `AWAIT_RETRY_INTERVAL_US`, `MAX_AWAIT_RETRIES`, `LUA_RELEASE_LOCK`).
  - Descompuesto el método monolítico `getAccessToken()` en 9 funciones auxiliares privadas con responsabilidad única: `hasValidMemoryToken()`, `sharedCacheAvailable()`, `fetchSharedToken()`, `readSharedToken()`, `awaitConcurrentRefresh()`, `requestNewToken()`, `storeSharedToken()`, `releaseRefreshLock()` y `resolveDefaultRedis()`.
- **Limpieza de Contratos y Eliminación de Código Muerto (`DocumentAuditOrchestrator.php`)**:
  - Introducidas constantes tipadas de clase `AUTHORIZATION_REQUIRED = 'R'`, `AUTHORIZATION_NONE = 'N'` y método auxiliar `authorizationMode()`.
  - Simplificados `applyMissingAuthorizationRule()` y `filterDocumentsByAutorizacion()` eliminando duplicación de comprobaciones condicionales.
  - Eliminado el campo no consumido `'BlobSize'` del schema de payload en `buildDocumentState()`, desacoplando la firma del evento sin impacto en downstream.
- **Simplificación y Eliminación de Fallbacks Muertos (`AttachmentDownloadService.php`)**:
  - Eliminada llamada redundante `unset($raw)` y el fallback muerto `?? $row['physical_document_name'] ?? null` que jamás existía en la consulta SQL.
  - Extraídos métodos privados `resolveAttachmentRow()` y `driveAuth()`.
  - Reemplazada la extracción ambigua de código HTTP (`extractHttpStatusCode()`) para inspeccionar exclusivamente `RequestException::getResponse()->getStatusCode()` sin recurrir a `$e->getCode()` que enmascaraba excepciones genéricas.
- **Canonicidad Limpia de Filas en Matcher (`DocumentAttachmentMatcher.php`)**:
  - Extraído `selectCanonicalRow()` aislando la lógica de desambiguación y priorización de filas con contenido real sobre marcadores `SIN_DOCUMENTOS`.
  - Delegado `rowHasContent()` en `AttachmentStorageType::fromTransport()`.
- **Simplificación de Guard en Worker (`AttachmentDownloadWorker.php`)**:
  - Simplificada la validación de payload `physical_attachment` a `is_array($payload['physical_attachment'] ?? null)`.
- **Pruebas y Verificación (TDD)**:
  - Nueva suite unitaria: `tests/Unit/Services/Audit/Pipeline/AttachmentStorageTypeTest.php` (2 tests, 12 aserciones).
  - Actualización de `AttachmentDownloadServiceTest.php` con mocks PSR-7 reales (`ClientException`) para HTTP 404, 401 y verificación de comportamiento ante excepciones no HTTP y registros vacíos.
  - Suite unitaria completa certificada: 1,086 tests, 5,616 aserciones, 0 fallos, 0 errores, 78 skipped. Código de salida 0.

## [2026-11-10] — Resiliencia del Pipeline de Descarga y Orquestación Documental (`SDD-DOWNLOAD-PIPELINE-RESILIENCE`)

- **Centralización, Caché y Ciclo de Vida de Tokens OAuth2 en Redis (`GoogleDriveAuthService.php`, `AttachmentDownloadService.php`, `AttachmentDownloadWorker.php`)**:
  - Incorporada gestión centralizada de access tokens de Google Drive en Redis bajo la clave `audit:oauth:google_drive_token` con TTL dinámico basado en `expires_in` de Google (`max(60, expires_in - 300)` = 3,300 s para tokens de 1 h) y margen de renovación anticipada de 30 segundos en memoria y Redis.
  - Implementado mutex distribuido atómico con `SETNX` bajo `audit:oauth:google_drive_lock` (timeout 10s) con identificador único de proceso (`random_bytes(16)`) y liberación segura garantizada mediante script Lua de atomic compare-and-delete en bloque `finally`.
  - Incorporado método `clearCachedToken()` para invalidación inmediata de tokens en memoria y Redis ante errores HTTP 401 en descargas concurrentes.
  - Inyección desacoplada y resolución perezosa (*lazy*) de `GoogleDriveAuthService` en `AttachmentDownloadService` y `AttachmentDownloadWorker`, erradicando fallos de arranque en entornos sin credenciales de Drive configuradas.
- **Clasificación de Excepciones y Prevención de DLQ Prematuro (`AttachmentDownloadException.php`, `AuditEventConsumer.php`, `AttachmentDownloadService.php`)**:
  - Implementado método de clasificación `retryable(): bool` en `AttachmentDownloadException` mediante lista cerrada (`INCOMPLETE_TRANSFER`, `EXTERNAL_TRANSFER_FAILED`), diferenciando fallos reintentables de fallos permanentes (`SOURCE_NOT_FOUND` por HTTP 404, `SOURCE_EMPTY`).
  - En `AttachmentDownloadService`, los fallos HTTP 404 de Google Drive se clasifican como `SOURCE_NOT_FOUND` no reintentables, mientras que errores 403 (cuotas o límites de Drive) y 5xx se clasifican como `EXTERNAL_TRANSFER_FAILED` reintentables.
  - Modificado el handler de errores en `AuditEventConsumer` para que las excepciones reintentables no aborten prematuramente a Dead Letter Queue en el primer intento, respetando el ciclo completo de reintentos configurado (`MAX_ATTEMPTS`).
- **Reconstrucción Dinámica de Esquema Gemini Structured Outputs (`DocumentAuditOrchestrator.php`)**:
  - Ante clientes o reglas con `Autorizacion = 'N'`, el orquestador reconstruye dinámicamente el `extraction_contract` invocando `DocumentExtractionContractBuilder::build()`, eliminando los campos de autorización del esquema JSON devuelto por Gemini. Esto erradica alucinaciones del modelo y fallos de validación estructural por campos omitidos.
- **Resolución de Limbo Operativo en Autorización Requerida sin Contenido (`DocumentAuditOrchestrator.php`)**:
  - Cuando un documento tiene `Autorizacion = 'R'` pero el registro físico indica `SIN_DOCUMENTOS` (`DOCUMENT_ATTACHMENT_NO_CONTENT`), el orquestador genera inmediatamente un hallazgo sintético tipado `'AUT'` con estado `NO_ENCONTRADO` y severidad correspondiente, evitando que la factura quede bloqueada indefinidamente o pase a DLQ sin dictamen.
- **Normalización Estricta de Cabeceras de Autorización (`DocumentAuditOrchestrator.php`)**:
  - Sanitización exhaustiva de los valores de cabecera con `strtoupper(trim(...))`, previniendo discrepancias por minúsculas o espacios en blanco (`'r'`, `'n'`, `' r '`).
- **Reconciliación Canónica Inteligente de Adjuntos (`DocumentAttachmentMatcher.php`)**:
  - Actualizada la agrupación de adjuntos físicos duplicados implementando `documentIdentitySignature()` para desacoplar la firma de negocio de la presencia física.
  - Priorización canónica de filas enriquecidas que cuentan con contenido descargable real (`storage_type` en `['URL', 'BLOB']`) sobre registros históricos vacíos (`SIN_DOCUMENTOS`), eliminando falsos rechazos por ambigüedad (`DOCUMENT_ATTACHMENT_AMBIGUOUS`).
- **Contratos de Prueba (TDD) y Certificación**:
  - Nuevas suites unitarias creadas: `tests/Unit/Services/Audit/Pipeline/AttachmentDownloadExceptionTest.php`, `tests/Unit/Services/Audit/Pipeline/AttachmentDownloadServiceTest.php` y `tests/Unit/Services/GoogleDriveAuthServiceTest.php`.
  - Pruebas unitarias de regresión ampliadas en `AuditEventConsumerTest`, `DocumentAttachmentMatcherTest`, `DocumentAuditOrchestratorTest` y `AttachmentDownloadWorkerTest`.
  - Suite unitaria completa certificada: 1,081 tests, 5,597 aserciones, 0 fallos, 0 errores, 78 skipped. Código de salida 0.

## [2026-11-09] — Alineación de TipCod en Facturas (`InvoicesModel`) y Análisis SPI IA

- **Ajuste en InvoicesModel**: Corrección en el JOIN de `Tipos t` en `InvoicesModel::getInvoicesForAuditBatch()`, referenciando `f.FacTipCod` en lugar de `d.DisTipCod` para alineación consistente con la cabecera de facturación.
- **Análisis de Arquitectura**: Elaboración del informe de impacto arquitectónico y hoja de ruta agnóstica para sustitución o adición de proveedores de IA multimodal (referencia `opt/DOC-03-SPEC-AI-PROVIDER-SPI.md`).
- **Verificación**: Ejecución de suite unitaria de regresión y generación de artefacto técnico en brain.

## [2026-11-09] — Retiro del Circuit Breaker en la Ruta Durable v2 (`SDD-RETIRE-CB-V2-001`)

- **Motivación y Causa Raíz**: El Circuit Breaker intercalado en `GeminiGateway::executeSingleOperation()` generaba un modo de fallo crítico en producción: ante 3 errores 503 transitorios de Gemini, el CB abría su estado durante 60 segundos y lanzaba `RuntimeException(503)` local. En `AuditTaskRunner`, estas excepciones consumían los 3 reintentos en ~6 segundos y provocaban el descarte prematuro e injustificado de auditorías sanas hacia la Dead Letter Queue (`audfact:audit.dlq`).
- **Ablación Quirúrgica**: Retiro de las 3 llamadas al Circuit Breaker en `GeminiGateway::executeSingleOperation()`:
  - Eliminado `$this->cbCheck();` al inicio de la operación.
  - Eliminado `$this->cbRecordFailure(0);` en el catch de `GuzzleException`.
  - Eliminado `if ($code !== 400) { $this->cbRecordFailure($code); }` en la validación del código HTTP.
- **Preservación Arquitectónica**:
  - La gobernanza de flujo, concurrencia máxima (*inflight*) y límites RPM/TPM/RPD permanece plenamente administrada por `GeminiQuotaBudget` (Lua scripts en Redis).
  - La política de reintentos con backoff y respeto estricto del header HTTP `Retry-After` continúa a cargo de `AuditTaskRunner`.
  - La ruta directa síncrona sin tarea (`executePost()`, `sendWithStructuredOutput()`) conserva intacto su Circuit Breaker para consumidores directos o scripts fuera del pipeline de tareas.
  - La rasterización de PDFs en bloques de 25 páginas (`DocumentPdfRasterizer.php`) permanece 100% activa.
- **Contratos de Prueba (TDD)**:
  - En `tests/Services/Audit/GeminiGatewayTest.php`, 3 pruebas refactorizadas certifican que la ruta durable v2 nunca consulta (`never()->method('get')`) ni muta (`never()->method('incr')`) las claves del CB en Redis:
    - `testOpenCircuitDoesNotBlockSingleOperationInV2DurableRoute`: despacha 200 OK con Redis en estado `open`.
    - `testSingleOperationPropagatesHttpErrorsWithoutTouchingCircuitBreaker`: propaga `GeminiOperationException` sin tocar contadores.
    - `testSingleOperationPropagatesNetworkFailureWithoutTouchingCircuitBreaker`: propaga excepción de red con `unknownResult: true` sin mutar el CB.
- **Verificación**: Suite unitaria completa certificada: 1060 tests, 5524 aserciones, 78 skipped, 0 fallos, 0 errores. OK (Código 0).
- **Revisión Independiente (Paso 5)**: Dictamen `APROBADO` emitido por revisor independiente CLI Gemini (`SDD-RETIRE-CB-V2-001`).

## [2026-11-09] — Dictamen de relevancia del Circuit Breaker en ejecución durable v2

- Informe: `plans/reports/dictamen-relevancia-circuit-breaker-v2-2026-11-09.md`. Recomendación B: retirar la intervención del Circuit Breaker en v2 mediante cambio incremental acotado; no reconstruirlo como requisito del arreglo.
- Distingue cuota, reintentos y detección de salud; documenta que el retiro no evita agotar intentos reales ante una caída prolongada. Incluye pausa operativa existente, riesgos residuales, costo-beneficio, contratos de aceptación, despliegue/rollback y recuperación DLQ.
- Reevaluación estratégica de la recomendación anterior de hardening, conservando sus hallazgos. Las cifras históricas y el incidente productivo permanecen como antecedentes no verificados en esta revisión.
- Validación focalizada: 41 casos, 140 aserciones, 9 omitidos por requerir Redis real; 32 ejecutados satisfactoriamente, salida 0. Solo documentación: sin cambios de código, configuración, skills ni acciones en producción.
- Validación documental: informe compilado como MDX, JSON válido, 28 referencias completas comprobadas y build del portal exitoso; hook documental sin bloqueo.

## [2026-11-09] — Auditoría independiente del incremento de DLQ tras activar Circuit Breaker v2

- Informe: `plans/reports/auditoria-independiente-circuit-breaker-dlq-2026-11-09.md`. Dictamen: diagnóstico parcialmente justificado con omisiones críticas.
- Verificados el consumo de reintentos por rechazos locales, los cargos de cuota sin HTTP, la ausencia de registro de éxitos en el circuito durable y los límites de su recuperación. Se documentan la solución propuesta y sus pruebas de aceptación, sin modificar código ni configuración de producción.
- Validación focalizada: 41 casos PHPUnit, 140 aserciones, 9 omitidos por requerir Redis real; salida 0. Reproducción con HTTP simulado: tres fallos intercalados con éxitos abren el circuito. No se inspeccionó producción ni se certificó la suite completa en esta auditoría.

## [2026-11-09] — Clean code del diff PHP (`SDD-CB-RASTER-002`)

- **Rasterización completa**: bloques de hasta 25 páginas con una página compartida (1–25, 25–49, 49–51). La salida mantiene orden y cardinalidad; sondear la página 51 permite rechazar PDFs de más de 50 páginas sin truncarlos.
- **Errores visibles**: timeout, proceso fallido y salida vacía sin diagnóstico se propagan. Ya no se convierten en fin de documento ni en éxito parcial. El fallback conserva la entrada y las páginas anteriores y descarta los archivos parciales del bloque fallido.
- **Mantenibilidad**: limpieza única en `finally`; eliminadas tupla con motor sin uso, compatibilidad privada string/array y recorridos duplicados. `CHUNK_SIZE` es privado; firmas públicas preservadas.
- **Pruebas**: BOM corregido; dobles finitos para ambas numeraciones de motor, providers para límites y CB en generación/conteo, excepciones verificadas y ninguna mutación global en pruebas nuevas.
- **Verificación**: 1060 pruebas, 5525 aserciones, 79 omitidas; suite afectada también en orden aleatorio: 53 pruebas, 1993 aserciones, 1 omitida por ausencia de motor PDF. HEAD aislado: 1027 pruebas, 3604 aserciones, 79 omitidas.
- **Documentación**: revisión de la SDD, descripción de `audfact-audit-gemini` sincronizada y [reporte de implementación](reports/clean-code-php-diff-2026-11-09.md). No se ejecutó commit, push ni deploy.

## [2026-11-09] — Propuesta inicial de CB v2 y chunks, corregida por la revisión anterior

- **Falla A (CB inerte en path v2): `GeminiGateway.php` — `executeSingleOperation()`**:
  - `cbCheck()` y `cbRecordFailure()` existían únicamente en `executePost()` (path v1 legacy). En producción, el pipeline v2 siempre usa `executeTaskRequest → executeSingleOperation()` cuando `task !== null`, por lo que el Circuit Breaker era completamente inerte.
  - Agregado `$this->cbCheck()` como **primera línea** de `executeSingleOperation()` — el CB verifica el estado antes de cualquier llamada HTTP.
  - Agregado `$this->cbRecordFailure(0)` en `catch (GuzzleException)` — errores de red (timeout, conexión rechazada) ahora acumulan fallos en el CB.
  - Agregado `if ($code !== 400) { $this->cbRecordFailure($code); }` antes del `throw` en respuestas HTTP >= 300 — errores transitorios (429, 500, 503) abren el CB; errores de documento (400) no lo contaminan.

- **Falla B (rasterización monolítica): `DocumentPdfRasterizer.php` — `rasterize()`**:
  - Un único `proc_open` procesaba hasta 51 páginas en un solo comando. Timeout de 60s aplicaba al documento completo — PDFs densos con muchas páginas excedían el límite sistemáticamente.
  - Reescrito `rasterize()` con loop de chunks de `CHUNK_SIZE = 25` páginas. Cada chunk tiene timeout independiente.
  - Nuevo `private function rasterizeChunk()`: captura `RuntimeException` (chunk vacío = fin de documento) y retorna array vacío para `break` limpio; propaga `RasterizationFailureException` (contenido inválido explícito).
  - Loop hasta `MAX_PAGES + 1 = 51` para detectar PDFs que exceden el límite.
  - `buildCommand()`: nuevo parámetro `int $firstPage = 1` (compatible por default).
  - `executeRasterization()`: nuevo parámetro `int $firstPage = 1`.
  - `collectAndValidateImages()`: firma cambiada a `array|string` — acepta rutas pre-acumuladas (modo chunks) o prefijo glob (modo legacy).
  - Cleanup de chunks DESPUÉS de `buildMultimodalParts()` — evita leer archivos eliminados.

- **Tests TDD nuevos**:
  - `GeminiGatewayTest.php`: +4 tests — `testCbCheckCalledBeforeHttpInV2Path`, `testCbRecordsFailureInV2PathOn429`, `testCbRecordFailureNotCalledFor400`, `testCbRecordsFailureOnNetworkError`.
  - `DocumentPdfRasterizerTest.php`: +4 tests — `testChunkedRasterizationFor50PagePdf`, `testChunkedRasterizationPreservesPageOrder`, `testEmptySecondChunkStopsIteration`, `testBuildCommandUsesCorrectFirstPageAndLastPage`.

- **SDD aprobada**: `plans/sdd-cb-v2-rasterizer-chunks.md` — 3 iteraciones de revisión codex (aprobado en iteración 3).

---

## [2026-11-08] — Resiliencia DLQ: Timeout Rasterizador Configurable + GeminiResponseException Terminal (`SDD-DLQ-RESILIENCE-001`)

- **CR-1: `DocumentPdfRasterizer` — Timeout configurable vía `PDF_RASTERIZER_TIMEOUT_SECONDS` (`DocumentExtractionWorker.php`)**:
  - `DEFAULT_TIMEOUT_SECONDS = 60` era hardcodeado y no configurable vía env. PDFs médicos complejos (muchas páginas, fuentes no incrustadas) excedían sistemáticamente el límite, generando 11 entradas en la DLQ con `"Timeout de rasterización (60s) excedido"`.
  - `DocumentExtractionWorker::__construct()` ahora lee `PDF_RASTERIZER_TIMEOUT_SECONDS` del entorno antes de instanciar `DocumentPdfRasterizer`, pasando el valor configurado como tercer argumento del constructor.
  - Valor por defecto: `120s` en producción (configurable sin rebuild).
  - Agregado a `.env.example` con documentación inline.
  - `DEFAULT_TIMEOUT_SECONDS` ya era `public const` — sin cambios en `DocumentPdfRasterizer.php`.

- **CR-2: `GeminiResponseException` no-retryable → `document_rejected` (no DLQ) (`DocumentExtractionWorker.php`)**:
  - `OUTPUT_TRUNCATED`, `PROVIDER_BLOCKED` y `UNSAFE_FINISH_REASON` eran lanzados por `GeminiResponseGuard::assertUsable()` como `GeminiResponseException` con código HTTP = 0. El clasificador `isGeminiDocumentContentError()` filtra por `code === 400`, por lo que estas excepciones escapaban, causaban 3 reintentos de pipeline y terminaban en DLQ (4 entradas).
  - Agregado `catch (GeminiResponseException $geminiResponse)` **antes** del `catch (RuntimeException)` existente. Excepciones con `retryable() = false` → `handleRejectedDocument()` → `document_rejected` (sin DLQ). `MISSING_CANDIDATE` (único caso `retryable() = true`) se relanza para pipeline retry normal.
  - Nuevo método `mapGeminiResponseToRejectionReason()`: mapea `PROVIDER_BLOCKED → GEMINI_PROVIDER_BLOCKED`, `OUTPUT_TRUNCATED → GEMINI_OUTPUT_TRUNCATED`, `UNSAFE_FINISH_REASON → GEMINI_UNSAFE_FINISH`.
  - Agregados `use GeminiResponseException` y `use GeminiResponseFailureReason` al worker.

- **`DocumentRejectionReason.php` — 3 nuevas constantes**:
  - `GEMINI_PROVIDER_BLOCKED = 'GEMINI_PROVIDER_BLOCKED'`
  - `GEMINI_OUTPUT_TRUNCATED = 'GEMINI_OUTPUT_TRUNCATED'`
  - `GEMINI_UNSAFE_FINISH = 'GEMINI_UNSAFE_FINISH'`
  - Agregadas al array `ALLOWED` para pasar validación `isAllowed()`.

- **Tests unitarios nuevos en `DocumentExtractionWorkerTest.php`**:
  - `testOutputTruncatedProducesDocumentRejectedNotException` — cubre CR-2 `OUTPUT_TRUNCATED`.
  - `testProviderBlockedProducesDocumentRejectedNotException` — cubre CR-2 `PROVIDER_BLOCKED`.
  - `testUnsafeFinishReasonProducesDocumentRejectedNotException` — cubre CR-2 `UNSAFE_FINISH_REASON`.
  - `testMissingCandidateIsRetryableAndRethrows` — verifica que `MISSING_CANDIDATE` se relanza (retryable).
  - `testRasterTimeoutReadFromEnvWhenConstructingWithDefaults` — verifica CR-1 (API del constructor).
  - Nuevo stub `StubThrowingGeminiResponseException` para inyectar `GeminiResponseException` tipada en tests.
  - Test anterior `testMaxTokensFinishReasonDoesNotCacheOrPublishExtraction` reemplazado por `testOutputTruncatedProducesDocumentRejectedNotException` para reflejar el nuevo contrato.

- **SDD spec**: `plans/sdd-dlq-resilience-rasterizer-gemini-response.md`

- **GitHub Variable producción**: `PDF_RASTERIZER_TIMEOUT_SECONDS=120` (`gh variable set --env production`)

---

## [2026-11-08] — Corrección Bug N:1 Semántico y Purga `batch_completed` Zombie (`SDD-SEMANTIC-MATCH-001`)

- **Bug 1 (`semantic_result_missing`) — Corregir semántica N:1 en `DocumentPolicyEngine` (`app/Services/Audit/Pipeline/DocumentPolicyEngine.php`)**:
  - Eliminadas las exclusiones `if (in_array($di, $matchedFdv, true)) { continue; }` en Fase 1.5 (Token-Sorted Jaccard) y Fase 2 (similitud léxica) de `evaluateArticleSetField()`.
  - Eliminada la misma exclusión en `rankUnmatchedCandidates()` y el parámetro `$matchedFdv` ahora inutilizado removido de su firma.
  - El motor ahora permite que múltiples artículos FDV compartan la misma línea documental (semántica N:1 surjective), consistente con el contrato del docstring (líneas 763–773). La restricción 1:1 que se aplicaba anteriormente causaba `DomainException: semantic_result_missing` cuando 2+ FDV con plan evaluado como `semantic_match` sobre el mismo `docIdx` llegaban a la fase de resolución.

- **Bug 2 (`event_type sin stream asignado: batch_completed`) — Eliminar publicación zombie en `AuditBatchOrchestrator` (`app/Services/Audit/AuditBatchOrchestrator.php`)**:
  - Eliminada la llamada `$this->publisher->publish(AuditEvent::create(TYPE_BATCH_COMPLETED, ...))` de `publishEmptyBatch()`. El stream consumidor de este evento fue retirado en `SDD-OPS-025` pero la llamada quedó activa, lanzando `InvalidArgumentException` y enviando lotes vacíos a la DLQ.
  - El job vacío ya quedaba correctamente sellado por `patchJob()` antes de la llamada fallida; el bloque eliminado era completamente redundante.

- **Limpieza de constantes huérfanas (`app/Services/Audit/Pipeline/AuditEvent.php`)**:
  - Eliminadas `TYPE_BATCH_COMPLETED = 'batch_completed'` y `TYPE_BATCH_COMPLETED_ERR = 'batch_completed_with_errors'`. Ningún consumidor en el repositorio las referenciaba (verificado con `git grep`).

- **Documentación sincronizada**:
  - `plans/data-flows.md`: eliminadas filas `batch_completed` y `batch_completed_with_errors` de la tabla de eventos.
  - `opt/DOC-05-SPEC-PIPELINE-STATE-MACHINE.md`: eliminadas filas de la tabla de tipos de eventos, actualizado enum JSON del schema `EventTypeCatalog`, reemplazado pseudocódigo `BatchCompletion` y actualizado TC-10.

- **Certificación de Pruebas Unitarias**:
  - Suite PHPUnit post-fix: **1023 pruebas, 3591 aserciones, 0 fallos/errores (100% verde)** (baseline: 1022/3590).
  - Nuevo test `testEvaluateArticleSetAllowsMultipleFdvToShareOneDocLine` en `DocumentPolicyEngineTest.php` cubre el escenario N:1 que antes causaba excepción.
  - Test `testEnqueueBatchPublishesCompletedEventWhenNoCandidates` corregido: ahora verifica `assertCount(0, $publisher->published)`.

---

## [2026-11-08] - Remediación Post-Despliegue: Nivel de Pensamiento `gemini-3.8-flash`, Desbloqueo de GC de Huérfanos Pre-Deploy y Reconciliación de Persistencia (`SDD-OPS-026`)

- **Corrección, Homologación y Extensión del Protocolo en Hooks PreInvocation (`.agent/scripts/inject-sdd-reminder.*`)**:
  - Se corrigieron y homologaron las rutas relativas hacia los archivos `.md` de especificaciones y políticas en ambos archivos (`inject-sdd-reminder.mjs` e `inject-sdd-reminder.ps1`).
  - **Paso 2 (SDD)**: Enlace relativo `[../skills/write-sdd-spec/SKILL.md](../skills/write-sdd-spec/SKILL.md)` preservando `/write-sdd-spec`.
  - **Paso 5 (Clean Rebuild)**: Enlace relativo `[../skills/clean-rebuild-policy/SKILL.md](../skills/clean-rebuild-policy/SKILL.md)` preservando `/clean-rebuild-policy`.
  - **Paso 7 (Docs Sync)**: Enlace relativo `[../skills/audfact-docs-sync/SKILL.md](../skills/audfact-docs-sync/SKILL.md)` preservando `(audfact-docs-sync)`.
  - **Corrección crítica — Protocolo SDD no ejecutado por agentes (Causa Raíz + Remediación)**:
  - **Causa Raíz 1 — `hooks.json` inválido**: El archivo `hooks.json` tenía texto del protocolo incrustado fuera del objeto JSON válido, lo que invalidaba la carga de los hooks `ensure-tests-baseline` y `enforce-docs-sync` en bloque.
  - **Causa Raíz 2 — `ephemeralMessage` sin persistencia**: El tipo `ephemeralMessage` se descarta tras el turno actual. Si el agente no ejecuta todos los pasos en ese turno, la directiva desaparece del contexto y los pasos siguientes quedan sin instrucción.
  - **Remediación**:
    1. `hooks.json` restaurado a JSON válido sin contenido extra.
    2. Ambos scripts (`inject-sdd-reminder.mjs` e `inject-sdd-reminder.ps1`) migrados de `ephemeralMessage` a `systemMessage` (persiste en el trajectory de la conversación entre turnos).
    3. Lenguaje de la directiva reforzado: de advisory ("debes cumplir") a imperativo ("OBLIGATORIO Y NO NEGOCIABLE"), con marcadores `⛔ BLOQUEANTE` en los 6 pasos que tienen enforcement real (1, 2, 5, 8, 9, 10) y mención explícita al hook que los ejecuta.
- **Refinamiento semántico del Paso 4 — Validación Empírica**: Se precisó la definición del paso para orientarlo a la instanciación y ejecución de las clases, métodos y componentes definidos en la spec, en lugar de sondeos de infraestructura genéricos. El objetivo explícito ahora es verificar que la implementación cumple los objetivos de la spec, detectar regresiones sobre funcionalidades existentes y anticipar degradaciones de rendimiento o estabilidad antes de consolidar el código. Aplicado en `inject-sdd-reminder.mjs` e `inject-sdd-reminder.ps1`.

- **Estandarización de `gemini-3.8-flash` (`thinkingLevel=low`) y Desbloqueo Definitivo de `AuditExecutionMaintenance::gc()` y `/metrics/async` (`SDD-OPS-026`)**:
  - **Causa Raíz 1 — Rechazo de `thinkingLevel=minimal` en `gemini-3.8-flash` (`GeminiConfig.php`, `.github/workflows/deploy-production.yml`, GitHub Variables)**:
    - Las auditorías post-despliegue en producción fallaban con `InvalidArgumentException: gemini_3_7_thinking_level_invalid` en la etapa `extraction` porque las variables de repositorio en GitHub conservaban `GEMINI_THINKING_LEVEL=minimal`, `GEMINI_EXTRACTION_THINKING_LEVEL=minimal` y `GEMINI_SEMANTIC_THINKING_LEVEL=minimal`, mientras que `gemini-3.8-flash` únicamente soporta `low`, `medium` y `high` según la documentación oficial de Google Gemini API (`ai.google.dev/gemini-api/docs/models/gemini-3.8-flash.md`).
    - Bajo `/clean-rebuild-policy`, se actualizaron las variables de repositorio (`GEMINI_THINKING_LEVEL=low`, `GEMINI_EXTRACTION_THINKING_LEVEL=low`, `GEMINI_SEMANTIC_THINKING_LEVEL=low`, eliminando las variables obsoletas `GEMINI_*_THINKING_BUDGET`) y los defaults de `.github/workflows/deploy-production.yml` (`low` y `AUDIT_VERSION_EXTRACTOR=gemini-3.8-flash`).
    - En `app/Services/Audit/GeminiConfig.php`, se depuró la condición duplicada `in_array($this->model, ['gemini-3.8-flash', 'gemini-3.8-flash'], true)` a `$this->model === 'gemini-3.8-flash'`, actualizando el código de excepción a `gemini_3_8_thinking_level_invalid`, y se eliminaron las referencias residuales a `gemini-3.7-flash` y `gemini-3.5-flash` en `migration_AudDispCosto.sql` y la suite de pruebas (`GeminiConfigTest`, `GeminiGatewayTest`, `GeminiQuotaBudgetTest`, `GeminiCallMetricsTest`, `AuditCostModelTest`, `GeminiTaskExecutionRedisTest`, `exercise-aof-recovery.php`).
  - **Causa Raíz 2 — Desbloqueo de `AuditExecutionMaintenance::gc()` ante Referencias Huérfanas `plan:*` Pre-Deploy (`AuditExecutionMaintenance.php`)**:
    - En producción, `GC_DELETE_TASK_LUA` exigía `SCARD(KEYS[4]) == 0` (`audit:execution:refs:{auditId}`), impidiendo recolectar `300,951` tareas terminales (`1.07 GiB`) porque miles de auditorías previas a `SDD-OPS-025` conservaron miembros `plan:{planId}` huérfanos en `audit:execution:refs:{auditId}`.
    - Se eliminó la condición `or redis.call('SCARD', KEYS[4]) > 0` de `GC_DELETE_TASK_LUA` (la elegibilidad ya está garantizada por tarea `completed|failed` + auditoría raíz terminal) y se añadió `redis.call('SREM', KEYS[4], 'task:' .. r.task_id)` antes de `DEL KEYS[1]`.
    - En `GC_DELETE_AUDIT_STATE_LUA` y `GC_DELETE_JOB_STATE_LUA`, tras vencer la retención de 24 horas (`86400s`), se ignoran miembros residuales con prefijo `plan:` al verificar si `audit:execution:refs:{auditId}` bloquea el retiro del estado raíz o del job.
  - **Causa Raíz 3 — Escalado de `RECONCILE_PAGE_LUA` para Keyspaces Grandes (`AuditPersistenceQueue.php`)**:
    - Se elevó `COUNT` de `200` a `2000` en `AuditPersistenceQueue::RECONCILE_PAGE_LUA`, permitiendo recorrer hasta `2,000,000` de slots en `MAX_RECONCILIATION_PAGES = 1000` y restableciendo `GET /metrics/async` (`HTTP 200`).
  - **Certificación de Pruebas Unitarias**:
    - Suite unitaria PHPUnit certificada con **1022 pruebas, 3590 aserciones, 0 fallos (100% verde)**.

## [2026-11-06] - Erradicación Estructural y Definitiva del Bloqueo por Umbral de Memoria Redis (80%) (SDD-OPS-025)

- **Reingeniería en 5 Pilares y Depuración Integral de Almacenamiento Redundante en Redis (`SDD-OPS-025`)**:
  - **Pilar 1 — Eliminación Total de `audit:commit:v2:*`, `AuditTaskCommitter::PENDING`, `repair()` y `AuditTaskState::COMMITTING`, más `DEL` Inmediato de Planes Semánticos Consumidos (`AuditTaskCommitter.php`, `AuditTaskRunner.php`, `AuditExecutionInspector.php`, `AuditTaskState.php`, `AuditTaskEffects.php`, `FairAuditTaskQueue.php`, `ObservabilityController.php`)**:
    - Dado que `AuditTaskCommitter::COMMIT` ejecuta un único script Lua atómico tras simular todas las transiciones en seco, se eliminaron por completo `AuditTaskCommitter::PENDING` (`audit:commits:v2:pending`), el round-trip previo `GET audit:commit:v2:*` en cada commit, `repair()`, `receiptEffects()`, `AuditExecutionInspector::reconcileCommitReceipts()`, `AuditTaskState::COMMITTING` y la operación muerta `'protect_active_ttl'`.
    - Cuando un cambio semántico alcanza `plan.state = 'consumed'`, `COMMIT` elimina de inmediato `KEYS[change.key_index]` (`DEL`), lo retira de `SemanticEvaluationStore::PLANS` y de `audit:execution:refs:{auditId}` (`SREM`), y decrementa `previous.state` en `audit:semantic:v2:counts`.
  - **Pilar 2 — Eliminación Inmediata (`DEL`) de Efectos de Outbox al Publicar o Confirmar y Supresión del Campo `'state'` (`AuditTaskOutbox.php`)**:
    - En `PUBLISH` y `CONFIRM`, una vez publicado el evento en el stream (`XADD`) o confirmado en la cola de persistencia/DLQ, el script elimina atómicamente `KEYS[1]` (`DEL audit:outbox:v2:{effectId}`) junto con `ZREM` y `SREM`, suprimiendo por completo la retención de hashes `sent`, el campo `'state'` en `audit:outbox:v2:*` y el namespace redundante `audit:outbox:v2:sent:*`.
  - **Pilar 3 — Retiro en Un Solo Paso del Andamiaje `v2` de Auditorías Terminales, Caché Local de `getAudit()`, Escaneo Multi-Paso (`scanPattern`) y Auto-Curación (`AuditExecutionMaintenance.php`)**:
    - En `gc()`, las llaves auxiliares internas (`audit:task:v2:*`, `audit:semantic:v2:*`, `gemini:attempt:v2:*`) se eliminan en un solo paso en cuanto su auditoría padre (`audit:{id}:state`, cacheada por ciclo en memoria) está en estado terminal y `SCARD(audit:execution:refs:{auditId}) == 0`, sin retenerlas durante 24h ni escanear patrones redundantes (`audit:commit:v2:*` / `audit:outbox:v2:*`).
    - Se introdujo `scanPattern(string $pattern, string $cursorKey): array` (`GC_PAGE_SIZE = 1000`, `GC_SCAN_STEPS = 10`) y el disparo inmediato de `gc()` + `trimWorkStreams()` en `tick()` cuando `AuditAdmissionGuard::orchestrationAtCapacity()` es `true`.
  - **Pilar 4 — Unificación de Retención de Estado Consultable (`audit:*:state` / `job:*:state` / Caché Semántica) a 24 Horas (`86400s`), Compactación Post-Persistencia y Purga de Llaves Huérfanas (`AuditStateStore.php`, `AuditFailureFinalizer.php`, `AuditPersistenceQueue.php`, `BatchJobStore.php`, `SemanticFlightStore.php`, `SemanticMatchJudge.php`)**:
    - Se recalibraron coordinadamente `AUDIT_STATE_TTL=86400`, `AUDIT_JOB_TTL=86400` y `AUDIT_PERSISTENCE_QUEUE_TTL=86400` (incluyendo las constantes `DEFAULT_*_TTL_SECONDS = 86400` en `AuditStateStore`, `BatchJobStore` y `AuditPersistenceQueue`, y el TTL de caché semántica de 30 días a `86400s` en `SemanticFlightStore` y `SemanticMatchJudge`).
    - En `AuditStateStore::COMPLETE_AUDIT_LUA` y `AuditFailureFinalizer::finalize()`, al cerrar una auditoría en estado terminal se compacta `audit:{id}:state` eliminando (`nil`) `documents`, `rules_evaluated_result`, `audit_result`, `operation_receipts`, `event_timings`, `synthetic_rejections` y `reservation_token` (conservando solo el resumen consultable por `/audit/status/{auditId}` y la identidad para reproceso DLQ).
    - En `AuditPersistenceQueue::ADVANCE_LUA`, cuando el scope de una auditoría individual (`slots == 0`) queda vacío, se eliminan inmediatamente `KEYS[4]` (`:seen`) y `KEYS[6]` (`:slots`).
    - En `BatchJobStore`, se compactó `job['audits'][auditId]` conservando únicamente `dis_det_nro`, `status` y `failed_stage` (retirando `dis_id`, `reservation_token`, `completed_at` y `duration_ms` por entrada).
  - **Pilar 5 — Purga de Streams Terminales Huérfanos (`audit.results.*`), Compactación de Payloads en Transición y Depuración de Código sin Valor (`AuditEventPublisher.php`, `AuditPersistenceWorker.php`, `AuditFailureFinalizer.php`, `AuditEventConsumer.php`, `DocumentExtractionWorker.php`, `RulesEvaluationWorker.php`, `SemanticEvaluationStore.php`, `AuditTaskCommitter.php`, `ObservabilityController.php`, `GeminiGateway.php`, `DocumentAuditOrchestrator.php`, `InvoicesModel.php`)**:
    - Se eliminaron los streams terminales huérfanos sin consumidor `STREAM_RESULTS_PRIORITY` (`audit.results.priority`) y `STREAM_RESULTS_BATCH` (`audit.results.batch`), `publishTerminalOnce()`, `publishBatchTerminalEventIfNeeded()`, `claimBatchTerminalEvent()` y el namespace `audit:terminal:v2:sent:*`.
    - Se erradicó la duplicación en bola de nieve de `fuente_verdad`, `extraction_contract`, `fields_config`, `visual_checks` y `system_prompt` en `document_extracted`/`document_rejected` (`DocumentExtractionWorker`), en snapshots `audit:semantic:v2:*` (`RulesEvaluationWorker` y `SemanticEvaluationStore`) y al marcar un documento como `evaluated` o completar una tarea (`stage_artifact = null`, `original_event.payload = {}`) en `AuditTaskCommitter::COMMIT`.
    - Se redujo `DEFAULT_STREAM_MAXLEN` de 10,000 a `3000` y se amplió el límite de poda atómica en `WORK_STREAM_LUA` a `LIMIT 5000`.
    - Se eliminaron `$artifact['attempt_ids']` sin lector en `GeminiGateway.php`, la llamada duplicada `telemetryPublisher->started()` y chequeo redundante en `DocumentAuditOrchestrator.php`, y los `DROP TABLE #FACT` / `#FACT1` inexistentes (reemplazados por `DROP TABLE #ADJ`) en `InvoicesModel.php`.
    - Se aplicó refactorización Clean Code sobre el diff `.php` pensando en la mantenibilidad futura: extracción de constantes Lua legibles (`FINALIZE_FAILED_AUDIT_LUA` en `AuditFailureFinalizer`, `GC_DELETE_*_LUA` en `AuditExecutionMaintenance`), deduplicación de claves transitorias mediante constantes y métodos helper (`TRANSIENT_EXTRACTION_PAYLOAD_KEYS`, `TRANSIENT_REJECTION_PAYLOAD_KEYS`, `compactExtractedPayload()`, `compactRejectedPayload()` en `DocumentExtractionWorker`; `SEMANTIC_SNAPSHOT_EXCLUDED_DOCUMENT_KEYS` y `buildSemanticSnapshot()` en `RulesEvaluationWorker`; `SOURCE_EVENT_ROUTING_KEYS` en `SemanticEvaluationStore`; `CACHE_TTL_SECONDS = 86400` en `SemanticFlightStore`) y alineación del TTL de recibos DLQ a `86400s` en `AuditEventConsumer::TERMINAL_ACK_LUA`.
  - **Validación Empírica en Producción (`172.16.0.3`) y Pruebas Unitarias**:
    - En producción, la eliminación de `220,136` recibos `audit:commit:v2:*`, `444,010` llaves `audit:outbox:v2:*`/`sent:*` y artefactos redundantes redujo `used_memory` desde **`19.31 GiB (80.47%)`** hasta **`8.22 GiB (34.24%)`** (**11.09 GiB liberados** y `dbsize` reducido de `1,387,623` a `686,277` llaves) y drenó a **`0`** las `553` auditorías que estaban bloqueadas en `orchestration.batch.queued`.
    - Suite unitaria PHPUnit certificada con `tests/Services/Audit/Pipeline/AuditMemoryCompactionAndGcTest.php`: **1021 pruebas, 0 fallos (100% verde)**.

## [2026-11-06] - Auditoría, Depuración y Normalización Integral de Variables de Entorno y Secretos (SDD-CFG-001 / PLAN-CFG-001)

- **Eliminación del Muro de Secretos y Establecimiento de Única Fuente de Verdad (SSOT)**:
  - **Diagnóstico y Causa Raíz**:
    - Se identificaron 72 secretos en GitHub Environment `production` originados el 20 de mayo de 2026. Al migrar posteriormente las configuraciones operativas a variables (`vars.*`), los secretos nunca fueron purgados, creando una redundancia de 64 secretos no sensibles y huérfanos.
    - Se constató que GitHub Environment tiene un límite estricto de **100 variables por entorno**. Al intentar superar este tope en el pasado, se habían desviado parámetros no confidenciales hacia secretos.
  - **Depuración y Purga Remota en GitHub (`gh secret delete` / `gh variable delete`)**:
    - **64 secretos eliminados de GitHub Secrets**: 48 duplicados que ya existían como variables, 14 que fueron debidamente migrados como variables de repositorio, y 2 secretos huérfanos sin consumidor alguno en el código (`AUDIT_CACHE_TTL`, `AUDIT_PERSISTENCE_QUEUE_INDEX_PAGE_SIZE`).
    - **Preservación Estricta de 8 Secretos Genuinos**: El almacén de secretos de producción quedó reducido exclusivamente a credenciales verdaderas: `DB_PASS`, `DB_USER`, `DB2_PASS`, `DB2_USER`, `GEMINI_API_KEY`, `GOOGLE_DRIVE_PRIVATE_KEY`, `MCP_WEBHOOK_SECRET`, `REDIS_PASSWORD`.
    - **2 Variables Obsoletas Retiradas del Proyecto**: `WEBHOOK_URL` y `CAPABILITIES_URL` fueron dadas de baja en `.env.example`, `.github/workflows/deploy-production.yml`, `AGENTS.md`, `plans/` y eliminadas de GitHub Variables, dado que el runtime interno utiliza `WRAP_API_BASE` e `INTERNAL_API_URL` (confirmando el hallazgo histórico F07 de `auditoria-env-2026-10-22.md`).
  - **Migración a Variables de Repositorio (Límite 500)**:
    - Se registraron 13 configuraciones de runtime como variables globales de repositorio (`gh variable set`): `AUDIT_STREAM_BLOCK_MS`, `DB_TYPE`, `GEMINI_EXTRACTION_THINKING_BUDGET`, `GEMINI_EXTRACTION_THINKING_LEVEL`, `GEMINI_SEED`, `GEMINI_SEMANTIC_THINKING_BUDGET`, `GEMINI_SEMANTIC_THINKING_LEVEL`, `GEMINI_THINKING_BUDGET`, `GEMINI_THINKING_LEVEL`, `REDIS_MODE`, `REDIS_PERSISTENT`, `WWWGROUP_ID`, `WWWUSER_ID`, desacoplándolas del límite de 100 del entorno e inyectándose transparentemente en GitHub Actions bajo el ámbito `${{ vars.* }}`.
  - **Normalización de Contratos y CI/CD**:
    - `.env.example`: Sincronizado exactamente con las 131 claves requeridas y activas del proyecto.
    - Validación de Contrato CI (`Validate env contract completeness`): 57 claves leídas en código PHP comprobadas contra `.env.example`, 0 faltantes, 100% de completitud.
    - `deploy-production.yml`: Limpiados los bloques de asignación y exportación de variables deprecadas.
  - **Certificación de Pruebas Unitarias y Estándares**:
    - PHPUnit: **1020 pruebas, 3579 aserciones, 80 omitidas, 0 fallos (100% verde)**.
    - DDF Specs (`node opt/tools/validate-ddf.cjs`): 0 errores, `passed: true`.
    - Skills (`validate-skills.mjs`): 22 skills, 9 bundles validados con éxito.
    - Formato y Whitespace: `git diff --check` ejecutado sin advertencias ni errores (exit code 0).


## [2026-11-05] - Remediación Integral de Hallazgos de Auditoría Diff (SDD-OPS-024)

- **Alineación de Seguridad Operativa, Configuración y Contratos DDF (`SDD-OPS-024`)**:
  - **Clarificación de Retención de Recibos y Estados (`QUAL-001`)**: Se formaliza en la documentación y contratos que la rutina automática `AuditExecutionMaintenance::gc()` aplica la retención efectiva según `max(AUDIT_STATE_TTL, AUDIT_JOB_TTL, AUDIT_PERSISTENCE_QUEUE_TTL)`. Con `AUDIT_JOB_TTL` y `AUDIT_PERSISTENCE_QUEUE_TTL` preservados en 7 días (para garantizar trazabilidad y recuperación ante contingencias de lotes), el ciclo general de mantenimiento conserva ese umbral; la descompresión inmediata de memoria en producción provino del barrido asistido de recibos huérfanos de auditorías terminales y de la poda determinista de streams.
  - **Corrección del Procedimiento de Rollback (`QUAL-002`)**: Se reformuló el plan de reversión en `plans/sdd-opt-a-alineacion-memoria-poda-streams.md` prohibiendo volver a 32 GiB en Redis mientras el contenedor permanezca en 28 GiB, y se ajustó el fallback de `docker-compose.yml:89` a `${REDIS_CONTAINER_MEMORY:-28G}`.
  - **Alineación de Defaults en Despliegue (`QUAL-003`)**: Se sincronizaron los fallbacks de `.github/workflows/deploy-production.yml` y las variables de repositorio con los valores calibrados vigentes (`AUDIT_STREAM_MAXLEN=10000`, slots `16/24/8/12`, réplicas `12/6`, `AUDIT_STATE_TTL=86400`).
  - **Ajuste de Honestidad Técnica en Validador DDF (`QUAL-004`)**: Se eliminaron las afirmaciones en `opt/DOC-01-SPEC-DOMAIN-METAMODEL.md` que atribuían barridos léxicos y comprobaciones semánticas automáticas no implementadas a `validate-doc-01.cjs`, explicitando que las reglas semánticas continúan en fase de desarrollo en `validate-ddf.cjs` (10 casos pendientes).
  - **Reconciliación de Invariantes de ACK y Transaccionalidad (`QUAL-005`)**: Se actualizaron INV-03 e INV-04 en `opt/DOC-05-SPEC-PIPELINE-STATE-MACHINE.md` para reflejar el commit durable atómico previo al ACK y el relay de outbox desacoplado de ALG-02/03.
  - **Mapeo Riguroso de AuditVerdict (`QUAL-006`)**: Se corrigió `opt/DICCIONARIO-DATOS-MAPEO.md` para mapear `EstAud` hacia `verdict.approved` y derivar `verdict.outcome` de la política, respetando la prohibición de propiedades extra en el schema de DOC-01.
  - **Evidencia y Matiz de Poda de Streams (`QUAL-007`)**: Se matizó el registro histórico aclarando que `pending=0` solo acredita ausencia de mensajes no confirmados en PEL pero no certifica ausencia de lag, justificando la frontera determinista `MINID` introducida en SDD-OPS-023.
  - **Normalización de Formato**: Eliminados saltos de línea CRLF y espacios residuales en archivos PHP para certificar `git diff --check` en verde.

## [2026-11-05] - Calibración Arquitectónica de Límites de Memoria y Poda Segura de Streams (Opción A - SDD-OPS-023)

- **Alineación de Memoria Redis vs Docker cgroups (`SDD-OPS-023`)**:
  - **Calibración de Límites**: Se reajustó `REDIS_MAXMEMORY` a **24 GiB** (`24gb`) dentro del contenedor con límite de cgroup de `REDIS_CONTAINER_MEMORY=28G` (`docker-compose.yml:89`). Esto mitiga sustancialmente el riesgo de `OOMKilled` al proveer un margen de 4 GiB para buffers y memoria RSS del proceso.
  - **Inclusión de Streams de Persistencia en Poda Segura**: Se integraron `STREAM_PERSISTENCE_PRIORITY` y `STREAM_PERSISTENCE_BATCH` en `AuditEventPublisher::WORK_GROUPS` (`app/Services/Audit/Pipeline/AuditEventPublisher.php`), asegurando que la rutina periódica `trimWorkStreams()` pode entradas consumidas mediante `XTRIM MINID` validando el progreso real del grupo consumidor (`GROUP_PERSISTENCE`).
  - **Calibración de Retención de Streams**: Se ajustó `DEFAULT_STREAM_MAXLEN` de 100,000 a **10,000** en `AuditEventPublisher.php`, `.env.example` y variables de repositorio.
  - **Alineación de TTL de Estado y Recibos**: Se configuró `AUDIT_STATE_TTL=86400` (24h) en variables de producción y `.env`. Se documenta formalmente que el recolector automático `AuditExecutionMaintenance::gc()` opera bajo `max(AUDIT_STATE_TTL, AUDIT_JOB_TTL, AUDIT_PERSISTENCE_QUEUE_TTL)` (manteniendo 7 días para preservar ventanas de recuperación mientras las otras dos variables permanezcan en 604,800s); la reducción efectiva de memoria en esta fase se consolidó mediante la ejecución asistida del barrido de tareas/recibos completados y la poda periódica mediante `XTRIM MINID`.
  - **Barrido y Recuperación de Memoria en Caliente**: Se ejecutó un ciclo asistido de recolección de basura sobre recibos de commit huérfanos y tareas completadas, reduciendo la ocupación de memoria por debajo del umbral del 80% (`AuditAdmissionGuard`).
  - **Sincronización Mandatoria en GitHub Remoto**: Se sincronizaron las 4 variables en GitHub Environment `production` (`REDIS_MAXMEMORY=24gb`, `REDIS_CONTAINER_MEMORY=28G`, `AUDIT_STREAM_MAXLEN=10000`, `AUDIT_STATE_TTL=86400`).
  - **Certificación de Pruebas Unitarias**: Suite completa ejecutada localmente con **1020 pruebas, 3579 aserciones, 0 fallos, 0 errores (100% verde)**.

## [2026-11-05] - Resolución Forense de Cuello de Botella por Límite de Memoria Redis en Producción

- **Diagnóstico Profundo y Remediación de Bloqueo en Pipeline Asíncrono (`INC-OPS-022`)**:
  - **Identificación de la Causa Raíz**:
    - Se constató que `AuditAdmissionGuard::memoryAtCapacity()` bloqueaba por diseño la orquestación (`orchestrationAtCapacity() = true`) al superar el 80% de `REDIS_MAXMEMORY` (`24gb`).
    - Redis alcanzó `19.23 GiB` (80.11% de uso) debido a más de 975,000 llaves acumuladas y streams de trabajo sin podar (`audit.documents.*`, `audit.persistence.*`, `audit.results.*`) que retenían entradas del stream con PEL vacía (`pending=0`, sin medición previa de lag de consumidores).
    - Adicionalmente, el flag `audit:admission:paused='1'` quedó activo tras abortos previos de mantenimiento debido al mismo bloqueo de capacidad.
  - **Remediación en Caliente en Producción**:
    - **Poda Inicial de Streams (`XTRIM ... MAXLEN 5000`)**: Se redujeron de inmediato los streams históricos en producción, liberando **4.93 GiB de memoria RAM** en Redis (`used_memory` descendió de 19.23 GiB a 14.30 GiB, ratio al 59.57%). Se precisa que `pending=0` únicamente certifica ausencia de mensajes pendientes de confirmación en PEL pero no mide lag de entrega, lo que requirió la posterior implementación de `XTRIM MINID` en SDD-OPS-023.
    - **Ampliación de Límite de Memoria**: Se reconfiguró `REDIS_MAXMEMORY=32gb` en caliente (`CONFIG SET maxmemory 34359738368`), aprovechando los 43 GiB de RAM física del host. El ratio de ocupación cayó al **44.68%** (15,351,094,544 bytes / 34,359,738,368 bytes), desactivando la compuerta de throttling.
    - **Reactivación de Mantenimiento**: Se ejecutó exitosamente `php bin/audit-execution-maintenance.php resume`, levantando las pausas de admisión y ejecución.
    - **Persistencia y Gobernanza**: Se actualizaron `REDIS_MAXMEMORY=32gb` y `AUDIT_STREAM_MAXLEN=10000` en `/home/admon/audfact-prod/.env`, `.env.example` y GitHub Variables `production` vía `gh variable set`.
  - **Aceleración Inmediata Confirmada**:
    - La cola de espera descendió de 2,065 a menos de 1,800 dispensas en minutos.
    - Los jobs de **POSITIVA** (>65%), **NUEVA EPS** (>11%) y **SANITAS** (>12%) reanudaron su procesamiento continuo a pleno rendimiento.

## [2026-11-05] - Escalado de Concurrencia de Slots por Job y Réplicas de Workers

- **Desbloqueo de Concurrencia y Aceleración de Lotes Masivos (`DEC-OPS-021`)**:
  - **Diagnóstico Forense de Rendimiento**: Se identificó un estrangulamiento en la admisión de dispensas debido al límite de 4 turnos simultáneos por job (`AUDIT_ORCHESTRATION_JOB_SLOTS=4`), manteniendo más de 1,900 dispensas represadas en la cola de orquestación mientras los workers de extracción tenían capacidad disponible.
  - **Ampliación de Slots por Job**:
    - `AUDIT_ORCHESTRATION_JOB_SLOTS`: elevado de `4` a `16` (multiplicando x4 la ingesta paralela de dispensas).
    - `AUDIT_EXTRACTION_JOB_SLOTS`: formalizado en `24` para saturar las réplicas de inferencia con cuota Tier 3.
    - `AUDIT_SEMANTIC_JOB_SLOTS`: elevado de `4` a `8`.
    - `AUDIT_PERSISTENCE_JOB_SLOTS`: elevado de `8` a `12`.
  - **Escalado de Réplicas en Compose y Producción**:
    - `worker-orchestrator`: escalado de 8 a 12 réplicas.
    - `worker-semantic-batch`: escalado de 2 a 6 réplicas.
  - **Aplicación en Caliente en Producción (`apps@172.16.0.3`)**:
    - Actualizado `/home/admon/audfact-prod/.env` y recreados los workers en caliente mediante Docker Compose sin interrupción de servicios de almacenamiento o red.
  - **Sincronización Mandatoria en GitHub Remoto**:
    - Sincronizadas las 6 variables en GitHub Environment `production` (`gh variable set`).
  - **Certificación de Suite**: 1019 pruebas unitarias certificadas en verde (0 fallos, 0 errores).

## [2026-11-04] - Corrección y validación de la documentación opt

- Reconciliados maestro, DOC-01..07, acta, diccionario, catálogo, matriz y nueve vistas del plan: estado REVIEW y dependencias pendientes explícitas; se conservan las decisiones aceptadas.
- Cuatro GET locales sustentan la caracterización: 4 documentos, 38 hallazgos (35 COINCIDE, 2 OMITIDO, 1 NO_CONCLUYENTE), fórmula BLOB, 44 campos configurados y 3 validaciones visuales. La configuración actual no identifica el snapshot histórico. Ejemplos con valores personales sintéticos.
- Corregidos QUANTITY_COVERAGE frente a TOLERANCE, vocabularios compartidos, tenant obligatorio, contexto autorizado, recibos durables/outbox antes de ACK, identidad de intentos de proveedor y borrador DDL.
- Regenerados 16 módulos (80 artefactos más índice) con referencias a schemas propietarios, HTTP 400/422 consistente, idempotencia de admisión 24 horas, firma X-SaaS-Signature y pruebas de runtime declaradas como it.todo.
- Restaurados comprobador DDF y aliases; sincronizados skill ddf-agnostic-spec y CATALOG.md. No se modificó runtime, infraestructura, variables ni datos operativos en esta corrección.
- Evidencia y límites en [reporte de reconciliación](reporte-reconciliacion-documentacion-opt.md). Las afirmaciones históricas de implementación, cobertura absoluta y modelos específicos en la entrada del 2026-11-03 quedan sustituidas por esta revisión; no constituyen certificaciones vigentes.

## [2026-11-03] - Despliegue de los 16 Submódulos Funcionales en opt/features/ (Enfoque X-Driven)

- **Segmentación Funcional Independiente (Opción A — `opt/features/`)**:
  - Se estructuraron las 16 funcionalidades canónicas del sistema original (`FN-01` a `FN-16`) en submódulos independientes bajo el enfoque **X-Driven Development**, garantizando trazabilidad absoluta y preservación funcional conforme al *Manifiesto de Modernización y Reescritura (v1.0)*:
    - **`FN-01`**: Ingesta y admisión unitaria 1:1 (`api-ingress`).
    - **`FN-02`**: Ingesta de lotes asíncronos con barrera de idempotencia (`X-Idempotency-Key`).
    - **`FN-03`**: Telemetría en vivo del DAG y streaming Server-Sent Events (`audit.telemetry`).
    - **`FN-04`**: Monitoreo y seguimiento agregado de jobs en lote con contadores atómicos Redis.
    - **`FN-05`**: Consulta de veredictos finales persistidos y matriz de 38 hallazgos canónicos con RLS.
    - **`FN-06`**: Ciclo de vida de revisión humana con leases optimistas temporales (TTL 900s).
    - **`FN-07`**: Conector RESTful de fuente de verdad del tenant (`GET /dispensation/...`).
    - **`FN-08`**: Conector de adjuntos híbrido (BLOB local / Google Drive / S3) y streaming con SHA-256.
    - **`FN-09`**: Configuración declarativa de reglas de auditoría por EPS/Cliente con SemVer.
    - **`FN-10`**: Extracción estructurada multimodal con IA (Gemini 2.5 Flash Tier 1) y Structured Outputs.
    - **`FN-11`**: Motor de reglas determinista con álgebra de veredictos y estado ámbar (`REVISIÓN`).
    - **`FN-12`**: Liquidación técnica y financiera de consumo IA con TRM oficial en USD y COP.
    - **`FN-13`**: Resiliencia y tolerancia a fallos con reintentos exponenciales y Dead Letter Queue (DLQ).
    - **`FN-14`**: Observabilidad operativa, health checks de dos niveles (`liveness`, `readiness`) y trazas W3C.
    - **`FN-15`**: Portal web Frontend Next.js App Router (Clean Rebuild diferido por compuerta Backend-First `DEC-P-020`).
    - **`FN-16`**: Sustitución formal de conexiones TCP directas a SQL Server por conectores RESTful JSON (`DEC-T-026`).
  - **Matriz de Artefactos por Funcionalidad (80 artefactos + Índice Maestro)**:
    - Cada una de las 16 carpetas contiene sus 5 artefactos canónicos:
      1. `01-SDD-spec.md` (Especificación determinista de requerimiento, precondiciones, postcondiciones e invariantes).
      2. `02-MDD-schema.json` (Contrato tipado JSON Schema draft-2020-12).
      3. `03-BDD-scenarios.feature` (Escenarios ejecutables en sintaxis estándar Gherkin).
      4. `04-TDD-tests.spec.ts` (Suite de pruebas unitarias en TypeScript con Vitest).
      5. `05-ATDD-acceptance.md` (Criterios de aceptación cuantificables y compuertas de calidad en CI/CD).
  - **Índice Maestro (`opt/features/README.md`) y Trazabilidad**:
    - Actualizada [`opt/MATRIZ-TRAZABILIDAD.md`](opt/MATRIZ-TRAZABILIDAD.md) enlazando cada identificador `FN-xx` con su respectiva especificación técnica en `opt/features/`.

## [2026-11-03] - Formalización Metodológica en opt/plan/ y Especificación E2E del DAG de Telemetría

- **Implementación del Marco de las 9 Metodologías (`opt/plan/`)**:
  - Se completaron formalmente las 9 carpetas metodológicas para gobernar la construcción del nuevo SaaS con cero ambigüedades y cero supuestos:
    - **`ADD` (Architecture-Driven Development)**: Arquitectura Hexagonal, puertos, adaptadores y topología de workers en Redis Streams.
    - **`ATDD` (Acceptance Test-Driven Development)**: Criterios ejecutables de aceptación para ingestión, seguridad RLS, contrapresión y SLAs.
    - **`BDD` (Behavior-Driven Development)**: Especificaciones Gherkin ejecutables modelando el procesamiento concurrente del DAG, aislamiento de tenant y flujo de revisión humana.
    - **`DDD` (Domain-Driven Design)**: Diseño estratégico de Bounded Contexts y diseño táctico de agregados (`AuditCase`), entidades (`DocumentNode`), eventos de dominio e invariantes de convergencia.
    - **`FDD` (Feature-Driven Development)**: Descomposición en 5 Feature Sets de las 16 funcionalidades canónicas (`FN-01` a `FN-16`) con compuerta estricta Backend-First para el Clean Rebuild del Frontend.
    - **`MDD` (Model-Driven Development)**: Esquemas canónicos JSON Schema draft-2020-12, generación determinista de tipos TypeScript, especificaciones OpenAPI 3.1 / AsyncAPI y mapeo de datos SQL Server a PostgreSQL 16 con RLS.
    - **`PDD` (Plan-Driven Development)**: Hoja de ruta en 6 hitos, estrategia de migración mediante ejecución en sombra (Strangler Fig Shadow Run) y matriz de mitigación de riesgos.
    - **`SDD` (Spec-Driven Development)**: Gobernanza del framework DDF, registro maestro de 47 ADRs (`DEC-P-001..020` y `DEC-T-001..027`) y primacía contractual formal.
    - **`TDD` (Test-Driven Development)**: Guía Red-Green-Refactor en TypeScript con Vitest, fixtures de caracterización del sistema original (incluyendo caso real `T62261002597` y caso dual de compras B2B).
  - **Índice Maestro (`opt/plan/README.md`)**: Creado índice navegable con la matriz de correspondencia metodológica y compromiso de cero regresiones.
- **Especificación Completa del Grafo DAG del Pipeline de Auditoría**:
  - Modeladas exhaustivamente todas las fases observables en el Lienzo de Telemetría: `Orquestación` $\to$ bifurcación en paralelo por soporte (`Descarga` $\to$ `Extracción` $\to$ `Normalización` $\to$ `Reglas`) $\to$ convergencia Fan-In en `Agregación`.
  - Formalizado el comportamiento del nodo ámbar (`REVISIÓN`) en el paso de reglas ante discrepancias no fatales (como la titulación de Semaglutida) y su streaming en tiempo real vía Server-Sent Events (`/audit/{auditId}/flow-stream`).

## [2026-11-03] - Reconexión de Persistencia de Snapshots IA y Clean Code en GeminiGateway

- **Reconexión de Snapshots IA en Pipeline v2 (`ResponseIADiskStore` / `GeminiGateway`)**:
  - **Detección de Bypass v2**: Se detectó que bajo la arquitectura de tareas event-driven v2 (`executeTaskRequest` -> `executeSingleOperation`), la persistencia de depuración de respuestas en disco (`saveDebugLog`) quedaba omitida al estar confinada únicamente al método síncrono v1 `executePost`.
  - **Conexión en `executeSingleOperation`**: Se instrumentó `executeSingleOperation` para invocar de forma determinista y segura `saveDebugLog` en operaciones `generateContent` (tanto en casos exitosos como en fallos HTTP, excepciones de Guzzle y errores de parseo JSON).
  - **Compatibilidad de Entorno y Tareas Semánticas**: `ResponseIADiskStore` ahora admite `audit_id` como identificador de respaldo cuando la tarea no posee `dis_det_nro` (ej. arbitraje semántico multicliente), y cuenta con fallback de resolución de ruta en Windows si la ruta configurada apunta a `/var/www/html/logs/responseIA`.
  - **Seguridad en Producción**: Se mantiene la política estricta de cero fuga de información: la persistencia sólo se activa si `APP_ENV === 'development'` y `AUDIT_RESPONSE_IA_ENABLED === '1'`. En entornos de staging/producción la compuerta se cierra completamente.
- **Clean Code y Gestión de Código Legado (`clean-rebuild-policy`)**:
  - **Documentación de Compatibilidad**: Se documentó formalmente `executePost` y el circuito de Circuit Breaker local en `GeminiGateway` como compuerta de compatibilidad limpia para pruebas unitarias directas e invocaciones sin `Task`.
  - **Validación Automatizada**: Agregadas pruebas unitarias completas en `ResponseIADiskStoreTest` y `GeminiGatewayTest` validando el ciclo de persistencia y el aislamiento de entorno.
  - **Certificación de Suite**: 1019 pruebas unitarias certificadas en verde (0 fallos, 0 errores, 3576 aserciones).

## [2026-11-03] - Homologación al Manifiesto de Modernización v1.0 y Secuenciación Backend-First

- **Secuenciación de Construcción y Clean Rebuild de Frontend (`DEC-P-020` / `DEC-T-027`)**:
  - **Estrategia Backend-First**: Se formaliza la directriz obligatoria de suspender y diferir la construcción del nuevo Frontend hasta que la implementación funcional del Backend y sus microservicios esté 100% terminada, probada y certificada.
  - **Clean Rebuild Estricto**: El nuevo Frontend se construirá completamente desde cero en Next.js (App Router), consumiendo exclusivamente los contratos OpenAPI 3.1 inmutables del Backend, con cero supuestos, cero ambigüedades y sin arrastrar código del frontend actual.
- **Entregables Normativos del Manifiesto de Modernización y Reescritura (v1.0)**:
  - **Fase 0 — Acta de Inicio y Protección (`opt/ACTA-INICIO-PROTECCION.md`)**: Identificación formal del commit base (`98d345f6e5d49e536f81022d82317dc3ce16664a`), garantía de no alteración y aislamiento del sistema original.
  - **Fase 4 — Matriz Maestra de Trazabilidad (`opt/MATRIZ-TRAZABILIDAD.md`)**: Inventario de 16 funcionalidades canónicas con las 10 columnas obligatorias y la taxonomía formal del Manifiesto (14 aprobadas, 1 diferida Clean Rebuild, 1 retirada por reemplazo RESTful).
  - **Fase 5 — Diccionario de Datos y DDL Canónico (`opt/DICCIONARIO-DATOS-MAPEO.md`)**: Mapeo campo a campo de 11 tablas/vistas de SQL Server hacia el contrato agnóstico `AuditCase`, y script DDL físico completo para PostgreSQL 16+ con políticas mandatorias de Row-Level Security (RLS).
  - **Fase 6 — Catálogo de Pruebas de Referencia (`opt/CATALOGO-PRUEBAS-REFERENCIA.md`)**: 4 escenarios canónicos de caracterización ejecutable (Golden Case real `T62261002597`, aprobación limpia, rechazo crítico y caso de Dominio Dual de compras B2B).
- **Decisiones Fundacionales del Nuevo SaaS**:
  - **Repositorio Independiente en GitHub (`DEC-P-019`)**: Desarrollo en un repositorio nuevo e independiente, con decomisionamiento programado del monolito PHP tras la migración.
  - **Conectores RESTful JSON de Tenant (`DEC-T-026`)**: Discolnets provee APIs RESTful JSON para dispensación y streaming de adjuntos; el core del SaaS queda 100% desacoplado de SQL Server.

- **Arquitectura de Repositorio y Transición a SaaS Desacoplado**:
  - **Repositorio Independiente en GitHub (`DEC-P-019`)**:
    - Se confirma formalmente que el nuevo SaaS multi-tenant se implementará en un repositorio Git independiente en GitHub (nombre por definir), separando su ciclo de vida y base de código del monolito PHP.
  - **Decomisionamiento Programado de AudFact PHP**:
    - El repositorio actual PHP 8.2 (`AudFact`) tiene carácter transitorio y será decomisionado una vez el nuevo SaaS entre en operación productiva y se valide la migración progresiva.
  - **Conectores RESTful JSON de Tenant (`DEC-T-026`)**:
    - AudFact (Discolnets como Tenant #1) asume la responsabilidad de proveer y mantener los conectores mediante APIs RESTful JSON para alimentar de información al nuevo SaaS.
    - Se formalizan los endpoints canónicos de integración: `GET /dispensation/{disId}/{disDetNro}` (fuente de verdad), `GET /dispensation/{disDetNro}/attachments/{clientId}` (catálogo documental), `GET /dispensation/{disDetNro}/attachments/download/{attachmentId}` (streaming binario) y `POST /webhook/audit-result` (recepción asíncrona de veredictos).
    - Se garantiza el desacoplamiento total: el núcleo SaaS jamás establecerá conexiones directas a SQL Server ni ejecutará scripts de base de datos del tenant.
- **Validación del Primer Golden Case Operativo (`T62261002597`)**:
  - Verificada en vivo la traza completa de la auditoría `T62261002597`: 38 campos auditados, 35 coincidencias, 2 omitidos, 1 no concluyente con arbitraje semántico clínico de Gemini (dosis de inicio vs mantenimiento de semaglutida) escalando a `manual_review` con `RequiereRevisionHumana: 1`.
  - Confirmado el soporte de transporte documental híbrido (BLOB local para Acta de Entrega y URLs de Google Drive para Fórmula Médica, Validador y Autorización).
- **Actualización Documental en `opt/`**:
  - Actualizados `opt/SPEC-SAAS-MASTER.md` (v0.3.0-draft con DEC-P-019, DEC-T-026 y §8.21) y `opt/DOC-06-PROFILE-HEALTH-DISPENSATION.md` (v0.3.0-draft con aislamiento perimétrico y decomisionamiento programado).

## [2026-10-30] - Calibración de Cuotas y Desbloqueo de Concurrencia Gemini Tier 3

- **Desbloqueo de Concurrencia y Cuota Máxima Oficial Google AI Studio (Tier 3)**:
  - **Calibración de Capacidad Gemini Tier 3**:
    - Reconocido y desbloqueado el tier corporativo de Google AI Studio (`Nivel 3`): 20,000 RPM, 20,000,000 TPM y RPD Ilimitado.
    - Actualizados los defaults de `GeminiQuotaBudget`: `GEMINI_QUOTA_RPM=20000`, `GEMINI_QUOTA_TPM=20000000` y `GEMINI_QUOTA_RPD=100000000`.
    - Eliminado el freno artificial de concurrencia en vuelo: elevado el límite superior de `GEMINI_QUOTA_MAX_INFLIGHT` de `32` a `128` (con nuevo valor por defecto `64`).
    - Actualizado el preflight de validación en `.github/workflows/deploy-production.yml` para autorizar `GEMINI_QUOTA_MAX_INFLIGHT` hasta `128`.
  - **Ampliación de Concurrencia de Extracción por Job**:
    - Elevado `AuditExecutionConfig::MAX_JOB_SLOTS` de `16` a `32`.
    - Configurado `AUDIT_EXTRACTION_JOB_SLOTS=24` en producción para permitir que las 24 réplicas de `worker-extraction-batch` procesen de manera continua y simultánea los lotes grandes (ej. 3,000 dispensas) sin quedar bloqueadas por cuota de job.
  - **Sincronización de Variables Remotas en Producción**:
    - Sincronizadas inmediatamente las 5 variables de entorno en el GitHub Environment `production` (`GEMINI_QUOTA_RPM`, `GEMINI_QUOTA_TPM`, `GEMINI_QUOTA_RPD`, `GEMINI_QUOTA_MAX_INFLIGHT`, `AUDIT_EXTRACTION_JOB_SLOTS`).
  - **Validación y Pruebas**:
    - Actualizados `GeminiQuotaBudgetTest` y `AuditExecutionConfigTest` certificando la suite completa (1017 tests en verde).

## [2026-10-30] - Rediseño Forense del Tab de Adjuntos (Mesa Forense Documental)

- **Priorización y Elevación de la Evidencia Documental (`impeccable`)**:
  - **Mesa Forense Split-View en `AuditResultDetailModal`**:
    - Reemplazado el apilamiento vertical anterior (lista horizontal sobre visor recortado) por una arquitectura Split-View de pantalla completa (`h-[calc(96vh-140px)] overflow-hidden p-0`).
    - **Riel lateral de expedientes** (`w-64 lg:w-72 xl:w-80`): despliega la lista vertical de documentos adjuntos con indicación de formato (BLOB, URL, PDF, Imagen), alias y selección activa de alto contraste sin robar altura de visualización.
    - **Stage principal de evidencia** (`flex-1 h-full`): maximiza el 100% del alto y ancho disponible para el lienzo del documento.
  - **Barra de Herramientas Forense en `AttachmentViewerPanel`**:
    - Controles de zoom interactivo (50% a 250% con botón de reset a 100%).
    - Control de rotación continua a 90° (`RotateCw`) para corregir fórmulas y actas escaneadas horizontalmente o invertidas.
    - Botón de maximizado / modo inmersivo a pantalla completa (`Maximize2` / `Minimize2`).
    - Acciones directas de descarga y apertura en pestaña independiente (`ExternalLink`, `Download`).
  - **Transformaciones Fluidas en `AttachmentIframeViewer`**:
    - Renderizado de imágenes sobre fondo de alto contraste con transformaciones CSS fluidas (`scale` y `rotate`).
    - Iframe al 100% para visualización nativa de archivos PDF sin scroll-jacking.

## [2026-10-30] - Refinamiento Impeccable del Modal de Rendimiento (Erradicación de Redundancias)

- **Optimización Forense de Interfaz bajo Guías de Diseño (`impeccable`)**:
  - **Eliminación de Elementos Redundantes**:
    - Suprimida la métrica duplicada de `Costo IA` en la barra superior de `frontend/components/audit/audit-timings-panel.tsx`.
    - Eliminada la métrica redundante `Documentos` en el panel superior (ya presente en el encabezado general del modal y en las columnas de las tablas de fase).
    - Removida la tarjeta de `Fase dominante` del bloque superior; ahora se resalta contextualmente con una insignia `Mayor tiempo` directamente sobre la fila correspondiente en la tabla "Fases del pipeline".
    - Unificada la duración en una única métrica forense `Ejecución`, integrando la espera en cola (`+ Xms en cola`) de forma no invasiva.
  - **Estructura Forense Cuádruple Simétrica**:
    - Reorganizada la cabecera en un grid equilibrado de 4 métricas esenciales: `Ejecución`, `Costo IA` (COP/USD), `Tokens Gemini` y `Caché`.
  - **Limpieza de Pie de Tabla en Consumo Gemini**:
    - Reemplazada la tarjeta de resumen financiero repetitivo por una línea sutil de metadatos técnicos (Modelo, TRM aplicada y Liquidación total) alineada con la doctrina *No-Nesting*.

## [2026-10-30] - Visualización de Costos en Pesos Colombianos (COP) en el Modal de Rendimiento

- **Visualización Financiera de Auditoría IA en la UI**:
  - Incorporado el esquema `AuditCostInvoiceSchema` y `AuditCostAttemptSchema` en `frontend/lib/schemas/domain.ts` mapeando el contrato de `GET /audit/costs/{facNro}`.
  - Añadido el endpoint y cliente `getAuditCostByInvoice` en `frontend/lib/api/endpoints.ts` y `frontend/lib/api/audfact.ts`.
  - Creado el formateador de moneda colombiana `formatCurrencyCop` en `frontend/lib/formatters/index.ts` con manejo de decimales adaptativos y formato con separadores de miles estándar.
  - Integrada la consulta automática de costos en `AuditResultDetailModal` y reflejada en `AuditTimingsPanel` con:
    1. Tarjeta métrica superior `Costo IA` en COP (destacada en verde esmeralda con icono `Coins`), desglose en USD y tooltip explicativo con TRM y tokens acumulados.
    2. Bloque de resumen financiero al pie de la tabla de "Consumo Gemini" con TRM aplicada del día y modelo utilizado.

## [2026-10-30] - Remediación de Hallazgos Consolidados de Auditoría (GOV-001, ARCH-001, QUAL-001)

- **Gobernanza de Propietarios de Código (`GOV-001`)**:
  - Incorporada la directiva comodín raíz `* @jfrem` en `.github/CODEOWNERS` junto con el mapeo explícito de `/app/Controllers/`, `/app/Routes/`, `/frontend/`, `/.env.example` y `/public/index.php`.
  - Garantiza que cualquier Pull Request sobre la capa HTTP, controladores, variables de entorno o interfaz de usuario requiera revisión obligatoria automática por parte del arquitecto líder (`@jfrem`).
- **Homologación de Excepción en CLI de Durabilidad (`ARCH-001`)**:
  - Modificado `bin/audit-execution-maintenance.php:77` para lanzar la excepción uniforme `execution_durability_required` en lugar de la variante obsoleta `migration_durability_required`, unificando el identificador con `AuditExecutionConfig::assertProtocol()`.
- **Armonización de Especificación SDD de Cuotas Gemini (`QUAL-001`)**:
  - Actualizado `plans/sdd-remediacion-hallazgos-auditoria-v2.md` para reconocer y formalizar los fallbacks controlados de desarrollo local y testing en `GeminiQuotaBudget` (`2000` RPM, `4000000` TPM, `1000000` RPD, `audfact-default`, `gemini-3.8-flash`) cuando `$limits === null`, mientras se mantiene la obligatoriedad estricta de variables en despliegues productivos (`deploy-production.yml`).

## [2026-10-30] - Sistema Integral de Gobernanza Agéntica por Lifecycle Hooks (PreInvocation, PreToolUse y Stop)

- **Arquitectura de 3 niveles de compuertas físicas (*Lifecycle Governance*) en `.agent/hooks.json`**:
  - `sdd-flow-reminder` (`PreInvocation`): Inyecta un mensaje efímero con el protocolo canónico de 8 fases (Tests iniciales -> Spec SDD -> Supuestos -> TDD -> Clean Rebuild -> Tests finales -> Documentación -> Reporte de implementación).
  - `ensure-tests-baseline` (`PreToolUse` en `edit_file|write_file`): Bloquea modificaciones a código de producción (`app/`, `core/`, `database/`, `frontend/`) si no se cuenta con: 1) Pruebas en verde y 2) Especificación técnica en `plans/sdd-*.md` o plan activo.
  - `enforce-docs-sync` (`Stop`): Inspecciona el cierre tras modificar código y cancela la finalización (`continue`) si falta alguna de las 3 evidencias: 1) Re-ejecución de pruebas unitarias posterior a la edición de código (`mtime` en `.phpunit.cache/test-results`), 2) Registro en `plans/changelog.md` y documentación, o 3) Artefacto de reporte final de implementación en la carpeta de artefactos.
- **Implementación de scripts de auditoría**:
  - Añadidos `.agent/scripts/inject-sdd-reminder.mjs` y `.ps1`.
  - Actualizados `.agent/scripts/check-tests-baseline.mjs` y `.ps1` con la compuerta SDD.
  - Actualizados `.agent/scripts/check-docs-updated.mjs` y `.ps1` con la verificación de pruebas finales y reporte de artefacto.

## [2026-10-30] - Implementación de Lifecycle Hook de Antigravity para Línea Base de Pruebas en Verde (`PreToolUse` Hook)

- **Creación de Hook de línea base previa de pruebas (`.agent/hooks.json`)**:
  - Implementado el hook `"ensure-tests-baseline"` bajo el evento `PreToolUse` con matcher `"edit_file|write_file"` ejecutando `node scripts/check-tests-baseline.mjs` con timeout de 15 segundos.
  - Puerta de calidad previa a la implementación: intercepta cualquier intento de modificar código de producción (`app/`, `core/`, `database/`, `frontend/src/`, `frontend/app/`).
  - Bloquea la modificación retornando `{"decision": "deny", "reason": "..."}` si la suite unitaria PHPUnit no ha sido ejecutada y certificada en verde (código 0) en la conversación actual (`transcriptPath`) o en los últimos 15 minutos en el caché de resultados (`.phpunit.cache/test-results`).
  - Exenciones y salvaguardas: permite libremente la creación y edición de pruebas (`tests/`), planes de documentación (`plans/`, `docs/`, `*.md`), skills (`.agent/`), configuraciones, o cuando el usuario especifica explícitamente `[skip-tests]`.
- **Scripts de verificación dual**:
  - Implementado `.agent/scripts/check-tests-baseline.mjs` (Node.js ESM cross-platform nativo).
  - Implementado `.agent/scripts/check-tests-baseline.ps1` (PowerShell nativo para entornos Windows locales).

## [2026-10-30] - Implementación de Lifecycle Hook de Antigravity para Sincronización Obligatoria de Documentación (`Stop` Hook)

- **Creación de Hook de ciclo de vida en Antigravity (`.agent/hooks.json`)**:
  - Implementado el hook `"enforce-docs-sync"` bajo el evento de terminación `Stop`, ejecutando `node scripts/check-docs-updated.mjs` con timeout de 15 segundos.
  - Actúa como candado de calidad (*hard gatekeeper*): cuando el agente de IA intenta finalizar la respuesta (`NO_TOOL_CALL`), inspecciona si existen cambios en código fuente (`app/`, `core/`, `frontend/`, `docker/`, `database/`, `bin/`, `.github/`).
  - Si detecta cambios en código sin la respectiva actualización en `plans/changelog.md` o en la documentación de `plans/` / `.agent/skills/`, cancela la terminación retornando `{"decision": "continue", "reason": "..."}` forzando al modelo a documentar los cambios mediante el protocolo de `audfact-docs-sync`.
  - Salvaguardas integradas: no bloquea si la conversación no usó herramientas de modificación de archivos (`transcriptPath`), evita bucles infinitos cortando al superar `executionNum >= 3`, y permite la parada inmediata si el agente fue cancelado o finalizó por error.
- **Scripts de verificación dual**:
  - Implementado `.agent/scripts/check-docs-updated.mjs` (Node.js ESM cross-platform nativo).
  - Implementado `.agent/scripts/check-docs-updated.ps1` (PowerShell nativo para entornos Windows locales).

## [2026-10-30] - Consolidación en Nodo Único (nodo1) y Desmantelamiento de Matriz Multi-Nodo (nodo2)

- **Desmantelamiento de arquitectura multi-nodo y retiro de `nodo2`**:
  - Eliminada la estrategia matricial `matrix.node: [nodo1, nodo2]` en `.github/workflows/deploy-production.yml`, fijando el despliegue directo sobre el runner `[self-hosted, audfact-prod-lan, nodo1]` en `172.16.0.3`.
  - Eliminada la variable de despliegue `TARGET_NODE` y la bifurcación condicional de `NODE_HOST="172.16.10.50"`.
  - Simplificado el origen de CORS `ALL_ORIGINS` para remover la IP de la máquina secundaria `172.16.10.50`.
  - Deprecada formalmente la propuesta `plans/sdd-cluster-ha-redis-sentinel.md` al comprobarse empíricamente que la lentitud histórica se debía a cuellos de botella lógicos de software (caché de 256 MB, slots de 1 tarea y límite de 16 inflight) ya resueltos, y que un solo servidor físico cubre la carga con más de 13 GB de RAM disponibles.

## [2026-10-30] - Remediación de variables de entorno, alineación 1:1 (.env / .env.example) y eliminación de cuellos de botella

- **Alineación 1:1 simétrica y estricta entre `.env` y `.env.example`**:
  - Incorporadas 16 claves ausentes en `.env` que forzaban caídas a defaults en código: `AUDIT_DOCUMENT_CACHE_MAX_BYTES`, `AUDIT_DOCUMENT_CACHE_MAX_ENTRIES`, `GEMINI_QUOTA_SCOPE`, `GEMINI_QUOTA_RPM`, `GEMINI_QUOTA_TPM`, `GEMINI_QUOTA_RPD`, `GEMINI_QUOTA_MAX_INFLIGHT`, `AUDIT_WORKER_SEMANTIC_VIP_REPLICAS`, `AUDIT_WORKER_SEMANTIC_BATCH_REPLICAS`, `AUDIT_EXECUTION_MAX_QUEUED_PER_STAGE`, `AUDIT_INTERNAL_API_BASE`, `AUDIT_WORKER_LANE`, `GEMINI_API_KEY_PRIORITY`, `GEMINI_API_KEY_BATCH`, `REDIS_SENTINELS`, `REDIS_CLUSTER_NODES`.
  - Agregada `REDIS_MAXMEMORY_POLICY=noeviction` a `.env.example` y corregido en `.env` (donde estaba indebidamente en `volatile-lru`, violando la durabilidad v2).
  - Eliminada la clave zombi deprecada `AUDIT_RESERVATION_TTL=86400` tanto de `.env` como de GitHub Environment `production`.
  - Ambos archivos (`.env` y `.env.example`) cuentan exactamente con 133 variables ordenadas idénticamente.
- **Desbloqueo de cuellos de botella de throughput en pipeline asíncrono**:
  - `AUDIT_DOCUMENT_CACHE_MAX_BYTES` elevado a 1.5 GB (`1610612736`) y `AUDIT_DOCUMENT_CACHE_MAX_ENTRIES` a `4096` en código (`AuditDocumentCache`), `.env`, `.env.example` y GitHub `production`. Erradica las 82 pausas y más de 111 minutos acumulados de retención del `AuditDocumentPrefetchGate`.
  - `GEMINI_QUOTA_MAX_INFLIGHT` ajustado a `32` (límite máximo permitido), permitiendo saturar concurrentemente los 24 workers de extracción sin diferir solicitudes por cuota.
  - Turnos simultáneos (`FairAuditTaskQueue` slots) incrementados a valores óptimos: `AUDIT_EXTRACTION_JOB_SLOTS=16`, `AUDIT_POLICY_JOB_SLOTS=8`, `AUDIT_PERSISTENCE_JOB_SLOTS=8`, `AUDIT_ORCHESTRATION_JOB_SLOTS=4`, `AUDIT_SEMANTIC_JOB_SLOTS=4`.
  - Escalado y persistencia en Compose y Deploy Workflow: `AUDIT_WORKER_EXTRACTION_BATCH_REPLICAS=24`, `AUDIT_WORKER_DOWNLOADER_REPLICAS=16`, `AUDIT_WORKER_POLICY_REPLICAS=12`, `AUDIT_WORKER_PERSISTENCE_REPLICAS=16`.
  - Sincronización remota en GitHub (`gh variable set`) para las 12 variables modificadas/agregadas bajo el límite de 100 variables del entorno.

## [2026-10-30] - Determinismo en contexto semántico y observabilidad de errores en tareas

- **Determinismo en `DocumentPolicyEngine::buildDocumentContextSummary`**:
  - `buildDocumentContextSummary()` ordena alfabéticamente las claves de `$context['document_fields']` mediante `ksort($fields, SORT_STRING)` antes de construir el resumen de contexto textual.
  - Erradica el fallo `DomainException: semantic_result_missing` (16 de 17 incidencias en DLQ), que se originaba al diferir el orden de las claves JSON tras el roundtrip en Redis/Lua (`cjson.decode` → `cjson.encode`) entre la etapa de planificación (`plan()`) y la evaluación resuelta (`evaluateResolved()`), cambiando el hash del par (`$pair`).
- **Resiliencia defensiva en `ResolvedSemanticResolver` y `SemanticEvaluationStore::results`**:
  - `SemanticEvaluationStore::results()` adjunta metadatos canónicos (`expected`, `actual`, `purpose`, `field`) a los resultados resueltos.
  - `ResolvedSemanticResolver::evaluate()` incorpora búsqueda por signatura canónica si la coincidencia directa por hash de par no existe (p. ej. planes legados en vuelo), antes de lanzar `DomainException`.
- **Observabilidad de errores en `AuditTaskRunner`**:
  - `Logger::warning('Audit task operation failed')` ahora registra el mensaje de error saneado (`error_message`, hasta 240 caracteres) además de la clase de excepción.
  - El evento DLQ (`dead_letter`) guarda el mensaje de error real saneado en `last_error_message` (hasta 500 caracteres) en vez del valor estático `'audit_task_failed'`.
- **Pruebas unitarias**:
  - Añadidas a `DocumentPolicyEngineTest`: `testBuildDocumentContextSummaryIsDeterministicRegardlessOfKeyOrder`, `testResolvedSemanticResolverFallbackMatchesByCanonicalSignatureWhenPairIdDiffers` y `testResolvedSemanticResolverThrowsWhenCandidateNotFound`. Total de la suite: 1017 tests pasando con 0 errores y 0 fallos.

## [2026-10-29] - Turnos simultáneos por job y etapa (`FairAuditTaskQueue`)

- **Contexto**: con el contrato RR/cap1 solo una tarea por `job:<id>` podía estar activa por etapa. Con 12 workers de extracción y 3 jobs activos había 3 en uso (metrics: `extraction:batch:active = 3` con 593 en cola), y el throughput de un job quedaba limitado a un worker.
- **Cambio**: `AUDIT_ORCHESTRATION_JOB_SLOTS`, `AUDIT_EXTRACTION_JOB_SLOTS`, `AUDIT_POLICY_JOB_SLOTS` y `AUDIT_SEMANTIC_JOB_SLOTS` (1..16, default `1`) fijan cuántas tareas de un mismo job pueden estar activas a la vez en cada etapa. `AuditExecutionConfig::jobSlots()` las expone y `FairAuditTaskQueue::claim()` las aplica en Lua.
  - `:active` pasa de `scope → task_id` a `scope → número de turnos activos`. Un valor legado (`task_id`) cuenta como un turno y se normaliza al liberar, por lo que no requiere migración ni pausa.
  - `DEFER`, `MAINTAIN` (expiración de lease) y `COMMIT` liberan exactamente un turno; `reconcile()` reconstruye el contador.
  - `claim()` relee la cabeza del job una vez si otro worker la tomó entre la lectura y el claim, para no perder el turno por la carrera.
- **Se conserva**: rotación RR entre jobs (el scope pasa al final en cada claim), lease/fence, receipts, outbox, `evaluation_base_revision` y `RETRY_PREPARE` como protección de concurrencia sobre la misma auditoría. Con `1` el comportamiento es idéntico al anterior.
- **Compartido**: extracción y semántica siguen limitadas por `GEMINI_QUOTA_MAX_INFLIGHT`; el exceso se difiere por cuota, no falla.
- **Pruebas**: `AuditExecutionConfigTest` (9) y dos pruebas de integración Redis (`testJobSlotsAllowConcurrentTurnsUpToTheCapAndFreeThemOnCommit`, `testJobSlotsCountLegacyActiveEntryAsOneTurnAndReleaseIt`).
- **`metrics()` atómico**: contadores e índices `:waiting` se leen en una sola evaluación Lua (`FairAuditTaskQueue::METRICS`). La lectura en dos pasos podía ver un contador adelantado respecto del índice y lanzar `task_waiting_index_missing`; con más concurrencia eso dejó a 3 orquestadores en crash-loop (`AuditAdmissionGuard::orchestrationAtCapacity()` llama a `metrics()` en cada tick). La corrupción real del índice se sigue detectando.
- **Validación operativa** (job NUEVA EPS, 1.270 facturas, con `ORCHESTRATION=2`, `EXTRACTION=4`, `POLICY=2`, `SEMANTIC=2`): con cap `1` el job avanzaba a ~2,5 facturas/min (87 en 55 min); con los cupos, ~9,9 facturas/min (1.066 facturas en 108 min). `extraction:batch:active` pasó de 3 a 8 con 12 workers. No se observó aumento de `GeminiOperationException`/circuit breaker tras el cambio. Medición observacional sobre un job real, no un benchmark controlado.
- **Observado y no atribuible al cambio**: fallos de policy por `DomainException` (≈10 por job, con la misma cadencia antes y después) y una auditoría con fallo de extracción por `RuntimeException` sin mensaje en el log. Pendiente registrar el mensaje saneado en `Audit task operation failed`.

## [2026-10-29] - Activación exclusiva de Execution v2, erradicación de v1 y remediación de auditoría

- **Erradicación total de v1 y de la maquinaria de transición v1↔v2 (`ARCH-001`)**:
  - Eliminados `app/Services/Audit/Pipeline/AuditExecutionMigration.php` y `scripts/sync-execution-v2-github.ps1`, y retirados los subcomandos `migrate`, `rollback`, `verify` y `accept` de `bin/audit-execution-maintenance.php`.
  - Eliminados `importPending()`, `gcMigrations()` y las ramas `migration_disposition === 'rolled_back'` de `AuditExecutionMaintenance.php` y `AuditExecutionInspector.php`.
  - Ampliado `AuditExecutionMaintenance::gc()` para recolectar estados terminales (`audit:*:state`, `job:*:state` + `jobs:index`) sin importar la versión de protocolo histórica tras la ventana de retención, y liberar reservas `audit:reservation:disid:*` cuyo `audit_id` es terminal o inexistente.
- **Higiene de contratos en `BatchJobStore` (`QUAL-001`)**:
  - Eliminados `DEFAULT_RESERVATION_TTL_SECONDS`, `reservationTtlSeconds()` y el cuarto parámetro `?int $ttl = null` de `BatchJobStore::claimAuditReservation()`.
- **Cuotas Gemini explícitas, propagación de `REDIS_PREFIX` y despliegue CD (`ARCH-002`)**:
  - `GeminiQuotaBudget` rechaza variables ausentes, `UNCONFIGURED` o `<= 0` para `GEMINI_QUOTA_SCOPE`, `GEMINI_MODEL`, `GEMINI_QUOTA_RPM`, `GEMINI_QUOTA_TPM`, `GEMINI_QUOTA_RPD` y `GEMINI_QUOTA_MAX_INFLIGHT`.
  - `.github/workflows/deploy-production.yml` valida las cuotas como variables obligatorias en `Validate required secrets` sin defaults silenciosos, propaga `REDIS_PREFIX` al contenedor `redis` (junto con `docker-compose.yml`), retira `execution_phase`, `execution_run_id` y `execution_checks_passed`, e incluye `worker-semantic-vip`, `worker-semantic-batch` y `worker-execution-maintenance` en el diagnóstico de fallos sobre la matriz activa `[nodo1, nodo2]`.
- **Autenticación de endpoints administrativos DLQ y gobernanza (`SEC-002`, `GOV-001`)**:
  - Creado `core/AuthMiddleware.php` (`Core\AuthMiddleware::handle`) validando `X-API-KEY` o `Authorization: Bearer` contra `MCP_WEBHOOK_SECRET` en tiempo constante (`hash_equals`), y aplicado `->middleware('auth')` a `GET /audit/dlq` y `POST /audit/dlq/reprocess` con pruebas de despacho real en `Core\Router`.
  - Creado `.github/CODEOWNERS` y sincronizadas las skills y la documentación operativa.

## [2026-10-23] - Limpieza Clean Code, actualización a Gemini 3.8 Flash e higiene de contratos

- **Actualización de Modelo IA (`gemini-3.8-flash`)**:
  - Actualizado el modelo de Gemini por defecto de `gemini-3.7-flash` (deprecado y enrutado automáticamente por Google) a **`gemini-3.8-flash`** (estable, 1M contexto, inferencia rápida multimodal y razonamiento híbrido).
  - Sincronizado en `.env`, `.env.example`, `GeminiConfig.php`, `AuditCostModel.php`, `RulesEvaluationWorker.php`, `.github/workflows/deploy-production.yml` y catálogo `AGENTS.md`.
  - Ampliada la validación de `thinkingLevel` en `GeminiConfig` para admitir formalmente `gemini-3.8-flash` conservando compatibilidad retroactiva.
- **Higiene de Residuos y Código Muerto (Clean Decommission)**:
  - Eliminados de `core/Cache.php` los métodos obsoletos sin callers `storeDispensationHash()` y `hasDispensationChanged()`.
  - Depuradas de `.env` y `.env.example` las variables zombi identificadas en la auditoría sin consumidor: `AUDIT_CONSUMER_LEASE_TTL_SECONDS`, `AUDIT_BLOB_TTL_SECONDS`, `AUDIT_WORKER_EXTRACTION_REPLICAS` y `AUDIT_CACHE_TTL`.
  - Retirada la validación de arranque ficticia de `AUDIT_INTERNAL_API_BASE` en `bin/audit-worker.php`.
  - Retirada la escritura de réplicas legacy `AUDIT_WORKER_EXTRACTION_REPLICAS` en el workflow de despliegue.
- **Claridad de Contratos de Dominio**:
  - Corregida la especificación de tipos PHPDoc en `InvoicesModel::getInvoicesForAuditBatch` para reflejar el campo keyset real (`disId` en vez del anacrónico `facSec`).
  - Validación completa: 992 tests ejecutados con 0 errores y 0 fallos; 100% de variables PHP verificadas presentes en `.env.example`.

## [2026-10-22] - Normalización de fechas con milisegundos y sufijo AM/PM pegado

- **Normalizador de Fechas (`AuditFindingRules::normalizeDateToIso`)**:
  - Ampliada la expresión regular de eliminación de sufijos horarios en el paso 1b para admitir marcas de tiempo con fracciones/milisegundos delimitadas por espacio, dos puntos o punto (`2026/07/15 04:51:16 000PM`, `04:51:16:000PM`, `04:51:16.000PM`, `04:51:16 000 PM`) y sufijo AM/PM adjunto.
  - Agregados casos de prueba automatizados en `tests/Services/Audit/AuditFindingRulesNormalizationTest.php`.
  - Validación completa: 994 tests ejecutados con 0 errores y 0 fallos.

## [2026-10-22] - Auditoría de aplicación efectiva del .env local

- Reporte `plans/auditoria-env-2026-10-22.md`, matriz CSV y evidencia JSON sanitizada: cobertura de 134 líneas y 118 variables, con referencias de archivo/línea y 15 hallazgos sobre consumo, transporte y precedencia.
- Verificadas 27 comprobaciones locales sin HTTP, la carga de entorno del frontend y la configuración resuelta de Compose. No se modificaron variables, secretos ni comportamiento de aplicación.
- Corregido contexto preexistente en las skills `audfact-runtime-docker` y `audfact-project-overview`: PHP 8.2.35, defaults vigentes de réplicas y estado implementado de v2 bajo activación explícita.

## [2026-10-22] - Actualización de seguridad PHP 8.2.35 y mitigación PHP2Shell

- **Mitigación de vulnerabilidad crítica PHP2Shell (`CVE-2026-109618` y `CVE-2026-109619`, CVSS 9.2)**:
  - Actualizada la imagen base de PHP en `docker/Dockerfile` de `php:8.2.33-fpm-bookworm` a `php:8.2.35-fpm-bookworm`.
  - Agregado endurecimiento en `/usr/local/etc/php/conf.d/security.ini` con `session.upload_progress.enabled = Off` para cerrar el vector de inicialización incompleta de memoria durante subidas de archivos multipart.
  - Validación completa: suite de 990 pruebas unitarias con 3,483 aserciones y linter de 236 archivos superados con 0 errores y 0 fallos.

## [2026-10-19] - Alineación de arquitectura SaaS agnóstica al dominio y tracking de opt/

- **Desbloqueo de Git Tracking para `opt/`**: Removida la regla de exclusión `/opt/` en `.gitignore` (línea 14), resolviendo `RISK-06` y `AC-07` de `SPEC-SAAS-MASTER`. Los 8 documentos de especificación técnica ahora son versionados y auditables en el repositorio Git.
- **Decisión Arquitectónica `DEC-T-016` (`opt/SPEC-SAAS-MASTER.md` v0.1.13-draft)**: Formalizada la directriz de ingestión *API-First (Push)*. El núcleo del pipeline de auditoría SaaS opera de manera 100% ciega a los motores transaccionales de los clientes. Queda prohibido establecer conexiones directas (JDBC, PDO, ODBC, TCP) hacia bases de datos de tenants (SQL Server para dispensación, MongoDB para contratos legales, SAP/Oracle para ERPs). Los resultados se persisten en el almacenamiento interno de la plataforma SaaS y se retornan mediante Webhooks firmados (HMAC).
- **Puertos y Adaptadores Hexagonales (`opt/DOC-04-SPEC-PORTS-AND-ADAPTERS.md` v0.2.0-draft)**:
  - Eliminado el puerto heredado `DataRepository` que introducía una fuga de abstracción exponiendo SQL al dominio.
  - Creados `CaseIngestionPort` (contrato de entrada de casos `AuditCase` y lotes `AuditBatchRequest`), `AuditStoragePort` (persistencia interna del SaaS para cuentas, expedientes, veredictos y consumo) y `WebhookDeliveryPort` (despacho asíncrono con políticas de reintento).
  - Actualizados los diagramas de arquitectura hexagonal y la tabla de políticas de resiliencia.
- **Máquina de Estados de Ejecución (`opt/DOC-05-SPEC-PIPELINE-STATE-MACHINE.md` v0.2.0-draft)**:
  - Incorporado el worker `WebhookDispatcherWorker` (consumidor de los streams `results.priority` y `results.batch`) y el evento canónico `webhook_dispatched`.
  - Actualizada la respuesta adversarial `ADV-02` confirmando persistencia agnóstica mediante `AuditStoragePort`.
- **Perfil de Referencia de Salud (`opt/DOC-06-PROFILE-HEALTH-DISPENSATION.md` v0.2.0-draft)**:
  - Reclasificadas las consultas SQL Server (`vw_discolnet_dispensas`, `InvoicesModel`, `AudDispEst`) como un *Conector Periférico de Ingestión de Salud* y un consumidor de webhooks de referencia.
  - Actualizada la matriz de paridad e instanciación (§8.1) a 18/18 contratos agnósticos implementados.
- **Resolución de GAP-05: Identidad, Seguridad y Aislamiento (`DEC-P-012`, `DEC-T-017`, `opt/SPEC-SAAS-MASTER.md` v0.1.14-draft)**:
  - **Decisión de Producto `DEC-P-012`**: Autenticación e identidad central en el SaaS para el MVP (Argon2id, JWT con RS256/EdDSA y API Keys M2M para ingestión B2B). Se difiere el SSO federado empresarial por tenant (SAML 2.0 / OIDC) a la fase Enterprise Post-MVP.
  - **Designación de Discolnets como Tenant #1**: Discolnets (Discolnet S.A.S.), con su dominio y lógica de dispensación de salud, queda formalizado como el primer cliente multi-tenant de referencia.
  - **Reglas Normativas de Seguridad (`SEC-AUTH-01` a `SEC-AUTH-08`)**: Formalizado el `SecurityContext` inmutable, denegación por defecto, validación de pertenencia de tenant obligatoria y partición forzosa en almacenamiento.
  - **Resolución de GAP-06: Ingestión Push B2B, Transporte Documental y Revisión Humana (`DEC-T-018`, `opt/SPEC-SAAS-MASTER.md` v0.1.15-draft, `opt/DOC-04` v0.2.1-draft)**:
  - **Modelo Híbrido de Transporte de Documentos**: Admisión push mediante `CaseIngestionPort` con soporte dual: enlaces directos de streaming/descarga servidos por el conector del tenant (`REMOTE_URL`, validado con el endpoint de streaming de Discolnets `/dispensation/{disDetNro}/attachments/download/{attachmentId}`), y URLs prefirmadas PUT emitidas por el SaaS (`STORED_CONTENT` vía `createArtifactUploadUrl`).
  - **Ciclo de Revisión Humana Desacoplado (DEC-P-006)**: Bandeja filtrada por alcances de seguridad multidimensionales, adquisición de lease temporal de 15 min en Redis para evitar colisiones entre revisores (`POST /cases/{caseId}/review/claim`), y persistencia inmutable de `HumanResolution` separada del veredicto automático `AuditVerdict`.
  - **Reglas Normativas y Casos de Aceptación**: Formalizadas las reglas `ING-01` a `ING-07`, `REV-AUTH-01` a `REV-AUTH-04` y los criterios ejecutables `ING-TC-01` a `05` y `REV-TC-01` a `04`.
  - **Cierre de GAP-06**: Resuelto a nivel de contratos base e integrado en el maestro.
- **Resolución de GAP-07: Versionado, Eventos, Snapshots y Reproducibilidad (`DEC-T-019`, `opt/SPEC-SAAS-MASTER.md` v0.1.16-draft, `opt/DOC-04` v0.2.2-draft)**:
  - **Envelope Inmutable de Ejecución (`AuditExecutionEnvelope`)**: Toda auditoría sella `case_snapshot`, `policy_snapshot` (versión de política compilada), `artifacts_manifest` (hashes SHA-256) y `model_manifest` (parámetros de IA). Se prohíbe re-resolver versiones más recientes durante reintentos técnicos (`U-SAAS-01`).
  - **Publicación y Activación Atómica de Procesos**: Versionado semántico con verificación de revisión optimista (`expected_draft_revision`), garantizando que casos admitidos completen su ciclo con la versión congelada con la que ingresaron (`CFG-05`).
  - **Idempotencia y Deduplicación en Redis Streams**: Estandarizado el envelope de eventos con clave de deduplicación atómica `idemp:{tenant_id}:{event_id}` (TTL 48h) y ledger de consumo deduplicable por `(execution_id, attempt_number)` en `AuditStoragePort`.
  - **Reglas Normativas y Casos de Aceptación**: Formalizadas las reglas `VER-01` a `VER-08` y criterios de prueba `VER-TC-01` a `VER-TC-06`.
  - **Cierre de GAP-07**: Resuelto a nivel de contratos base e integrado en el maestro.
- **Resolución de GAP-08: IA Multimodal, Proveedores Agnósticos, Capacidades y Presupuestos (`DEC-P-013`, `DEC-T-020`, `opt/SPEC-SAAS-MASTER.md` v0.1.17-draft, `opt/DOC-03` v0.2.0-draft)**:
  - **Aprovisionamiento Centralizado de IA (`DEC-P-013`)**: El SaaS gestiona de manera centralizada las cuentas e infraestructura de IA en el MVP, midiendo el consumo de tokens y aplicando presupuestos mensuales por tenant (`monthly_budget_usd`). El modelo BYOK se difiere formalmente a Enterprise.
  - **Arquitectura 100% Agnóstica de Proveedor (`DEC-T-020`)**: Queda estrictamente prohibido que los componentes del núcleo invoquen directamente SDKs específicos de IA. Toda llamada opera sobre el SPI `AIGateway` (DOC-03). Google Gemini actúa como adaptador de referencia (Tier 1) mediante Structured Outputs (`responseSchema`), `gemini-2.5-flash` para extracción y `gemini-1.5-pro` para arbitraje semántico.
  - **Resiliencia, Caché y Fallos Tipados**: Circuit Breaker particionado por carril (`cb:gemini:{lane}:state`), invalidación determinista de caché por hash compuesto SHA-256 (ahorro de tokens en reauditorías) y clasificación universal de fallos (`AiFailureClassifier`).
  - **Reglas Normativas y Casos de Aceptación**: Formalizadas las reglas `AI-SPI-01` a `AI-SPI-05`, `AI-QUOTA-01` a `AI-QUOTA-02` y criterios de prueba `AI-TC-01` a `AI-TC-06`.
  - **Cierre de GAP-08**: Resuelto a nivel de contratos base e integrado en el maestro.
- **Resolución de GAP-09: Volumen, Servicio, Concurrencia y Contrapresión (`DEC-P-014`, `DEC-T-021`, `opt/SPEC-SAAS-MASTER.md` v0.1.18-draft, `opt/DOC-04` v0.2.3-draft)**:
  - **Línea Base de Lote y SLA (`DEC-P-014`)**: Lote máximo de 100 casos por llamada HTTP batch (`MAX_BATCH_SIZE = 100`). Carril prioritario 1:1 con latencia garantizada p95 ≤ 15s (p99 ≤ 25s) y tiempo de admisión asíncrona p99 ≤ 200ms.
  - **Arquitectura de Concurrencia y Contrapresión (`DEC-T-021`)**: Aislamiento total de carriles en Redis Streams (`priority` vs `batch`), planificación equitativa Fair-Share entre tenants para evitar monopolios de workers, compuerta de prefetch con histéresis 90/70 (`AuditDocumentPrefetchGate`) y límite de 10 jobs batch concurrentes por tenant.
  - **Reglas Normativas y Casos de Aceptación**: Formalizadas las reglas `CAP-01` a `CAP-07` y criterios de prueba `CAP-TC-01` a `CAP-TC-06`.
  - **Cierre de GAP-09 y Activación de GAP-10**: GAP-09 queda cerrado en contratos base; el foco de especificación avanza a `GAP-10` (*Alcance global, regiones, idiomas, residencia y retención de datos*).
- **Resolución de GAP-10: Alcance Global, Regiones, Idiomas, Residencia y Retención de Datos (`DEC-P-015`, `DEC-T-022`, `opt/SPEC-SAAS-MASTER.md` v0.1.19-draft)**:
  - **Despliegue en Región Américas y Localización (`DEC-P-015`)**: Despliegue primario en región Américas (`us-east4` / `us-central1` en GCP o `us-east-1` en AWS) optimizado para baja latencia (≤ 80 ms RTT a Colombia e Hispanoamérica). Idioma nativo español (`es-419` / `es-CO`) con soporte i18n extensible mediante cabecera HTTP estándar `Accept-Language` (fallback `en`).
  - **Inmutabilidad de Veredictos y Purga Rápida de Binarios (`DEC-P-015`)**: Los expedientes, reglas evaluadas, veredictos finales (`AuditVerdict`), resoluciones humanas (`HumanResolution`) y costos en el ledger son permanentes e inmutables en la base de datos interna del SaaS. Los archivos binarios temporales (`STORED_CONTENT`) se purgan automáticamente tras 48-72 horas (`ArtifactRetentionCleaner`).
  - **Preservación Criptográfica y Derecho al Olvido (`DEC-T-022`)**: El `AuditExecutionEnvelope` retiene permanentemente el hash SHA-256 (`content_hash_sha256`) y los metadatos de los archivos purgados, permitiendo verificación de autenticidad forense sin almacenar los binarios. Se implementa el endpoint administrativo de Habeas Data (`DELETE /api/v1/cases/{caseId}/data`) para anonimizar datos personales de pacientes/clientes en `truth_source` y extracciones, preservando el veredicto técnico y el soporte de cobro.
  - **Reglas Normativas y Casos de Aceptación**: Formalizadas las reglas `DATA-RET-01` a `DATA-RET-07` y criterios de prueba `DATA-TC-01` a `DATA-TC-06`.
  - **Cierre de GAP-10 y Activación de GAP-11**: GAP-10 queda cerrado en nivel de contratos base; el foco de especificación avanza a `GAP-11` (*Validación, benchmark y prueba de dominio dual*).
- **Resolución de GAP-11: Validación, Benchmark y Prueba de Dominio Dual (`DEC-P-016`, `DEC-T-023`, `opt/SPEC-SAAS-MASTER.md` v0.1.20-draft)**:
  - **Oráculo Curado de Verdad y Métricas Separadas (`DEC-P-016`)**: Ratificada la creación de un Golden Dataset curado por expertos de negocio (cerrando `RISK-04`), separando la métrica de corrección (concordancia con el oráculo ≥ 99.5%) de la métrica de paridad histórica frente al sistema legado de AudFact. Determinismo evaluado al 100% mediante repetición de ejecuciones.
  - **Certificación Obligatoria de Dominio Dual en CI/CD (`DEC-P-016`)**: Release Gate que exige pasar la suite automatizada sobre 2 perfiles canónicos disjuntos (`health-dispensation` para salud y `procurement-logistics` para compras/logística B2B) ejecutados sobre el mismo binario del núcleo, sin condicionales de negocio en el core.
  - **Framework de Replay y Hashing Canónico SHA-256 (`DEC-T-023`)**: Algoritmo `ALG-01` proyectando `{campo, resultado, valueType}` ordenado léxicamente y serializado a UTF-8 sin metadatos volátiles; validación estructural obligatoria de 8 claves en cada hallazgo (`CanonicalFinding`), cobertura completa de los 13 tipos de valor de `AuditFieldValueType` y verificación en 7 etapas de integridad física documental.
  - **Reglas Normativas y Casos de Aceptación**: Formalizadas las reglas `BENCH-01` a `BENCH-08` y criterios de prueba `BENCH-TC-01` a `BENCH-TC-06`.
  - **Cierre de GAP-11 y Activación de GAP-12**: GAP-11 queda cerrado en nivel de contratos base; el foco de especificación avanza a `GAP-12` (*Migración, coexistencia y recuperación*).
- **Resolución de GAP-12: Migración, Coexistencia y Recuperación (`DEC-P-017`, `DEC-T-024`, `opt/SPEC-SAAS-MASTER.md` v0.1.21-draft)**:
  - **Coexistencia Progresiva Strangler Fig (`DEC-P-017`)**: Prohibición de cortes masivos ("Big Bang"). Transición concurrente con modo sombra (shadow pipeline) y conmutación granular EPS por EPS con rollback bidireccional inmediato sin pérdida de datos.
  - **Mapeo Estructural y Cierre de RISK-01 (`DEC-P-017`)**: Discolnets formalizado como Tenant #1 y las EPS como clientes de negocio subordinados (`clients`), cerrando definitivamente el riesgo de confusión de fronteras de acceso.
  - **Conector Periférico y Archivo Histórico (`DEC-T-024`)**: Implementación de `DiscolnetConnector` como puente perimetral que consume `CaseIngestionPort` y sincroniza veredictos vía webhooks en `AudDispEst` para mantener retrocompatibilidad downstream. La herramienta `AuditConfigMigrator` compila reglas legacy a `PolicyProfile` inmutables y el histórico pasado se conserva en SQL Server en solo lectura.
  - **Reglas Normativas y Casos de Aceptación**: Formalizadas las reglas `MIG-01` a `MIG-08` y criterios de prueba `MIG-TC-01` a `MIG-TC-06`.
  - **Cierre de GAP-12 y Activación de GAP-13**: GAP-12 queda cerrado en nivel de contratos base; el foco de especificación avanza a `GAP-13` (*Stack y operación de referencia*).
- **Resolución de GAP-13: Stack y Operación de Referencia (`DEC-P-018`, `DEC-T-025`, `opt/SPEC-SAAS-MASTER.md` v0.2.0-draft)**:
  - **Stack Tecnológico Canónico Asíncrono (`DEC-P-018`)**: Runtime del core en TypeScript / Node.js (LTS), base de datos interna relacional en PostgreSQL 16+ con Row-Level Security (RLS) mandatario para aislamiento estricto por tenant, Redis 7.2+ Streams para orquestación de eventos con contrapresión, y frontend en Next.js (App Router).
  - **Microservicios Modulares y Observabilidad (`DEC-T-025`)**: Descomposición en contenedores inmutables (`api-ingress`, `extraction-pool`, `policy-engine-pool`, `webhook-dispatcher`, `retention-cleaner`), trazabilidad distribuida W3C (OpenTelemetry), métricas Prometheus y logs estructurados JSON con sanitización automática de datos sensibles.
  - **Reglas Normativas y Casos de Aceptación**: Formalizadas las reglas `OPS-01` a `OPS-08` y criterios de prueba `OPS-TC-01` a `OPS-TC-06`.
  - **Cierre del Inventario Inicial de Gaps (v0.2.0-draft)**: Con la resolución de GAP-13, los 13 gaps del roadmap inicial (GAP-01 a GAP-13) han quedado resueltos y verificados, alcanzando la especificación maestra el estado `DRAFT_COMPLETE` lista para la fase de implementación desacoplada.
- **Corrección de Lógica de Soporte en Consulta de Candidatas (`app/Models/InvoicesModel.php` L180)**: Corregida referencia de tabla en el cálculo de soportes obligatorios requeridos: se cambió `s.DisTip` (tabla de adjuntos físicos que evaluaba a NULL ante documentos faltantes) por `t.DisTip` (tabla de cruce `#CRUZE`). Esto corrigió el falso positivo de admisión para dispensaciones como `T8902548` a las que les falta soporte de autorización obligatoria. Pruebas unitarias actualizadas y aprobadas en `tests/Models/InvoicesModelTest.php`.
- **Corrección de Sintaxis e Índices en Conector SQL (`app/Models/InvoicesModel.php`)**: Corregido punto y coma faltante en `group by t.DisId,t.DisDetId;` y removida la sentencia duplicada `CREATE CLUSTERED INDEX IX_TMP_SOPO` que provocaba fallo de ejecución en SQL Server.
- **Validación**: Coherencia documental cruzada entre `SPEC-SAAS-MASTER`, `DOC-04`, `DOC-05`, `DOC-06`, `DOC-01`, `DOC-02` y `DOC-07`. PHPUnit tests en verde y catálogo de skills validado.

## [2026-10-16] - Control de prefetch y fallos tipados de Gemini

- Rama `fix/audit-backpressure-gemini-errors`: evolución incremental del pipeline existente.
- Añadidos `AuditDocumentPrefetchGate/Event`, consulta de capacidad con poda acotada y compuerta después de reclaim, antes de leer trabajo nuevo. Histéresis 90/70 y revisión cada 1000 ms; métricas `prefetch_pauses`/`prefetch_wait_ms` y startup estructurado.
- Añadidos `GeminiResponseFailureReason/Exception/Guard`, clasificación común en extracción y semántica unitaria/agrupada y propagación desde el fallback batch de policy. Bloqueo/truncamiento/non-STOP son terminales técnicos; candidato ausente conserva reintentos existentes.
- Namespace unitario producto v6/persona v3; respuestas permanentes v2 se conservan para reanudar commit sin repetir HTTP ni devolver cargos. Limpieza BLOB terminal v1 y cleanup v2 condicionado a COMMITTED/ALREADY_COMMITTED.
- Actualizados arquitectura, workflow, pruebas, README, changelog y skills de pipeline/contexto/testing, con registros en CATALOG. Sin variables nuevas ni activación v2; RR/cap1 sigue siendo contrato activo.
- El alcance implementa prefetch y clasificación/reintentos de la SDD de correcciones; SQL/pooling, perfiles candidatos y cambio de concurrencia requieren su propia validación. No se declara mejora operativa sin benchmark comparable.
- Validación: PHPUnit PHP8.2.12, 989 casos/3476 aserciones/87 omisiones (86 integraciones opt-in y Poppler local); integración PHP8.2.33 sobre Redis temporal dedicado AOF/fsync always/noeviction, 86 pruebas/24900 aserciones, todas pasan. Lint oficial236 archivos, Docusaurus y catálogo22skills/9bundles pasan. Diff comprobado respetando CRLF existente. Redis temporal retirado; entorno operativo sin recrear.

## [2026-10-14] - SDD de saturación, arbitraje y contabilidad de intentos LLM

- Creada `plans/sdd-correccion-saturacion-arbitraje-costos-llm.md` con la plantilla completa de `write-sdd-spec` y revisión `clean-rebuild-policy`; distingue código local, imagen v1 observada, propuestas y datos desconocidos.
- Congelada evidencia sanitaria en `plans/evidence/saturacion-llm-2026-10-14.json`: hashes de 28 archivos, métricas locales y cinco facturas, sin prompts, respuestas clínicas ni secretos.
- Especificados ranking conservador N:1, contexto/caché versionados, protección de dispatch/fence y respuestas tardías, journal durable y proyección SQL independiente, API aditiva, DDL/rollback y pruebas de fallos/concurrencia.
- Nivel C para aprobación integral: corpus funcional, inventario productivo/consumidores, cuotas, SQL físico y backup/restauración no se presentan como verificados. El checklist conserva los FAIL/Sí pendientes; no acredita implementación ni activación v2.
- Enlazada en README y portal. Entrega documental: sin cambios de aplicación, DDL ejecutado, variables o despliegue. Las skills de runtime no requieren actualización por una propuesta sin implementar.

## [2026-10-13] - Gestión de Costos IA y Conversión TRM Dinámica

- Implementada especificación SDD `plans/sdd-gestion-costos-auditoria-trm.md` aprobada bajo `clean-rebuild-policy`.
- Creada tabla `Discolnet.dbo.AudDispCosto` con monotonicidad por `[AudCostoId]` y restricción de unicidad compuesta `UNIQUE ([FacNro], [Intento])` con bloqueo serializado `UPDLOCK, HOLDLOCK`.
- Implementado `CurrencyExchangeService` con patrón Cache-Aside en Redis (`finance:trm:usd_cop`, TTL 24h), Datos Abiertos Colombia Socrata API (`32sa-8pi3` oficial Superfinanciera con app_token), DólarAPI como fallback secundario y contingencia estática (`3200.00 COP`). Timeouts estrictos de 2s conexión / 3s ejecución.
- Extendido `AuditResultPersistenceModel::persist` para registrar el costo atómicamente en la misma transacción PDO de auditoría.
- Creado `AuditCostModel` y `AuditCostController` con 4 endpoints REST (`GET /audit/costs`, `GET /audit/costs/clients`, `GET /audit/costs/trm`, `GET /audit/costs/{facNro}`) registrados con precedencia sobre rutas comodín.
- Cero consumo adicional de variables en GitHub Actions; configuración encapsulada en constantes canónicas de dominio en PHP.
- Pruebas unitarias: 876 pruebas y 3.210 aserciones en verde en PHPUnit (16 nuevos tests en `CurrencyExchangeServiceTest`, `AuditCostModelTest` y `AuditCostControllerTest`).

## [2026-10-09] - SDD de corrección de fallos y rendimiento del pipeline

- Creada `plans/sdd-correccion-fallos-y-rendimiento-pipeline.md` a partir del diagnóstico verificable, con la plantilla completa de `write-sdd-spec`, hechos/propuestas/pendientes clasificados, nueve requisitos y decisiones explícitas por contrato.
- Especificadas correcciones PDF/Poppler 99, clasificación tipada de respuestas Gemini y retries v1/v2, perfiles candidatos sujetos a corpus, lectura SQL de configuración en una conexión, pooling Linux con reset y validación, TTL de nombres en polling y backpressure de predescargas con poda de expirados.
- Incluidos archivos de implementación/pruebas, ejemplos completos, SQL de sesión/queries, invariantes, impacto, migración, rollback, pruebas de fallos y benchmark pareado. Se conserva RR/cap1 y la activación v2 exige los gates de su SDD existente.
- Nivel B de diseño con supuestos declarados; cuotas, corpus y compatibilidad/ganancia operativa requieren evidencia antes de adoptar configuración o activar v2. No se acredita rendimiento futuro con los datos históricos.
- Enlazada la SDD en README y navegación del portal. Entrega documental: no cambia aplicación, variables efectivas, GitHub ni producción; las skills de runtime conservan la distinción entre propuesta e implementación.
- Validación documental: 48 encabezados obligatorios en orden, diez ejemplos JSON válidos y 65 rutas de archivos previstas contrastadas; trazabilidad R/F/T/A y lenguaje clasificado pasan. Build Docusaurus y diff propio sin errores de espacios pasan. Validador global de skills conserva fallas preexistentes de catálogo/baseline y tres skills Docker ajenas; no se declara PASS global ni ejecución de las pruebas de implementación propuestas.

## [2026-10-09] - Diagnóstico verificable de rendimiento y fallos locales

- Creado `plans/diagnostico-performance-2026-10-09.md` con referencias archivo/línea, snapshots HTTP/Redis, hashes del código ejecutado, logs sanitizados y reproducción PDF sintética con motores reales.
- Confirmado defecto preexistente: Poppler devuelve 99 para PDF sin páginas; el clasificador lo descarta y el fallback pierde el rechazo tipado, provocando reintentos y DLQ. Ventana congelada: 189 fallos sobre 73 eventos; 58 de 67 eventos DLQ por rasterización y nueve por Gemini sin candidato.
- Confirmados espera FIFO de NUEVA EPS, costo de apertura SQL sin configuración de pooling ODBC Linux y respuestas Gemini bloqueadas/truncadas. Runtime local en executionVersion=1; no se afirma mejora neta v2 sin comparación equivalente.
- Corregido drift en skills overview y SQL: implementación v2 frente a protocolo activo, y requisitos Linux de pooling. Validador global sigue fallando por catálogo/baseline y tres skills ajenas preexistentes; evidencia conservada, sin declarar PASS global.
- Entrega de diagnóstico: sin corrección del código de aplicación, cambios de entorno/secretos, activación v2, escrituras de negocio ni despliegue. Plan de corrección y criterios de aceptación incluidos en el reporte.
- Validación: 27 referencias exactas y conteos/hash/JSON verificados; reproducción sintética confirma exit 99 sin rechazo tipado. Suite raster focalizada 14 pruebas/41 aserciones/un skip; lint de helpers PHP, revisión de espacios y build Docusaurus pasan.

## [2026-10-08] - Ejecución durable v2 y homologación semántica agrupada

- Implementados scheduler de orquestación/extracción/policy/semantic con RR por job y cap1, leases/fences, receipts reparables, artifacts de respuestas y outbox idempotente. Intake/repair/GC independientes del HTTP.
- Policy planifica/evalúa PHP sin HTTP en v2; snapshot y candidatos completos, ondas hasta 16 pares/32768 bytes/8192 input, schema/validación estrictos y caché contextual v6/single-flight. Resultado provisional nunca se publica; agotamiento remoto es técnico/DLQ.
- Cuota compartida por proyecto/modelo para countTokens/generateContent y retries, ventanas RPM/TPM y RPD Los Ángeles/DST, inflight, Retry-After y unknown sin devolver cargos. Ledger sanitario por intento y métricas deduplicadas por request, con pares/espera aparte.
- Estado/snapshots/tareas/outbox activos protegidos, caché de bytes recuperable. Migración/rollback bajo pausa reconstruye índices/receipts y continuaciones ACKed, preserva fuentes/checksums/document_id/terminales/contadores/slots SQL. Manifiestos y evidencia solo se retiran tras accept y horizonte terminal máximo.
- API y cron bloquean nueva admisión antes de reservas/jobs por pausa/capacidad/dependencias. Métricas incluyen backlog durable y semanticPlans como objeto aun vacío, compatible con frontend.
- Perfil Compose execution-v2 y workflow phases/run-id/attestation explícitos; corte drena PHP-FPM/consumidores con indisponibilidad HTTP breve, valida AOF/fsync always/noeviction y arranca en observe con POST cerrados. Rollback conserva durabilidad.
- Sincronizadas nueve variables nuevas con GitHub; reubicados nueve valores existentes al repo, sin modificarlos, por límite Environment=100. Execution=1 y UNCONFIGURED/0/0/0 mantienen v2 apagado. Documentación oficial Gemini 3.7: MINIMAL se rechaza; la cuota de la cuenta debe verificarse en AI Studio.
- Validación local: PHPUnit 860/3120 con 67 omisiones; Redis 66/24784 sin omisiones/fallos, carga 3000+3000+69 en cuatro etapas y reservas concurrentes. Ensayo dedicado SIGKILL/reinicio AOF conserva tareas/ACK/artifact/cargo/receipt/outbox, rechaza fence viejo y publica una vez. Lint 220 PHP y frontend tsc pasan. CI incorpora integración Redis.
- Cierre de verificación: portal Docusaurus compilado; YAML de ambos workflows/Compose y 20 bloques Bash válidos; los controles de CI para registro de ocho workers y contrato de entorno pasan. Cron ejecutado con `.env` sintético y Redis aislado pausado sale con código 1 antes de SQL/idempotencia/jobs y conserva únicamente sus dos claves de control. Retirados su contenedor y volumen de prueba tras verificar propiedad. Diff propio sin errores de espacios; preservada la edición SQL ajena.
- Skills registradas: validador oficial PASS (22 skills/9 bundles) en copia aislada del catálogo vigente. El validador global sigue fallando por tres skills preexistentes fuera del catálogo y sus metadatos `agents/openai.yaml`; no se modifica ese trabajo ajeno para certificar esta entrega.
- Sincronizadas SDD, alto volumen, API, arquitectura, flujos, operación/deploy, testing, README, AGENTS y portal; skills pipeline/API/runtime/overview/producción/seguridad y CATALOG. Corregido drift de rate-limit, componente eliminado y thinking del modelo.
- APROBAR CON EXCEPCIÓN E01 la implementación incremental local; v1 se retira con cero trabajo/consumidores y horizonte máximo verificable. Cuotas, corpus/replay clínico, backup/restore productivo y canary aún bloquean activación. El diff no se ha desplegado ni se atribuye mejora productiva a datos anteriores.

## [2026-10-08] - Confiabilidad de lotes de alto volumen

- Caché documental global acotada por bytes JSON y entradas, admisión/release Lua atómicos y recuperación desde origen con SHA256 verificado si faltan bytes. TTL ya no determina el éxito de extracción; liberar después de publicar extracción/rechazo.
- `eventTypes()` alineado en siete workers; ACK de etapas ajenas sin lecturas de recibos/estado ni telemetría de ejecución. Omitir trabajo terminal después de recuperar cierre DLQ; persistencia conserva liberación de slots.
- Retención de inbox/documents/batch respeta last-delivered-id y PEL de todos los grupos; poda MINID acotada. DLQ ya no pierde evidencia por MAXLEN automático.
- Reproceso DLQ idempotente por auditoría fallida: nueva raíz independiente, identidad nueva y referencias al original; conserva job histórico, compensa errores de publicación y devuelve conflictos 409 explícitos.
- Workflow actualiza/verifica extractores antes que downloaders y bloquea downgrade sin recuperación. Documentados rollout, límites y rollback por drenaje.
- Sincronizadas `AUDIT_DOCUMENT_CACHE_MAX_BYTES=268435456` y `AUDIT_DOCUMENT_CACHE_MAX_ENTRIES=1024` con `gh variable set --env production`; sustituidas dos claves sin consumidores para respetar el límite de 100 variables del entorno. Sin cambios de secretos ni deploy.
- Sincronizadas arquitectura, workflow, API, operación, testing, README, AGENTS, ambas SDD y portal. Actualizadas skills de pipeline/API/runtime/overview/producción y CATALOG. Corregido drift de defaults de réplicas, slots y modelo configurable.
- Reintento de publicación reutiliza extracción persistida con los mismos hashes aunque falten BLOB/fuente; evita llamadas y descargas adicionales, conservando métricas originales.
- Suite completa: 797 pruebas, 2993 aserciones, 35 omisiones. Redis real: 34 pruebas, 281 aserciones, todas pasan; incluye cuatro productores simultáneos, 3000 admisiones, retención/arranque de grupos y recuperación. Lint 182 archivos, contrato de entorno, YAML/Bash y Docusaurus pasan. Paquete registrado de 22 skills/9 bundles pasa en copia aislada; validación global del workspace falla por tres skills preexistentes no registradas, preservadas fuera de esta entrega. La homologación semántica asíncrona sigue pendiente; no se declara rendimiento productivo nuevo.

## [2026-10-07] - SDD de homologación semántica asíncrona y ejecución justa

- Creada `plans/sdd-homologacion-semantica-asincrona-ejecucion-justa.md` con la plantilla SDD completa, evidencia operativa fechada, decisiones, contratos Redis/Gemini/PHP, cambios por archivo, trazabilidad, pruebas y aceptación.
- Diseño propuesto: policy sin HTTP, requests semánticos agrupados, turnos por job, presupuesto común para extracción/semántica, retry programado, fencing, outbox, protección de estado y migración/rollback de jobs activos.
- Nivel B: cuotas/project mapping, corpus clínico desidentificado y recuperación Redis son requisitos explícitos antes del release; no se presentan como datos comprobados. Compuerta clean-rebuild: aprobar el diseño con excepción acotada para contratos v1 activos y retiro verificable.
- Enlazada la SDD en README y navegación Docusaurus. Corregido drift de conteos, defaults de réplicas, carriles de extracción, circuit breaker y logging en skills de overview/runtime, distinguiendo propuesta y código vigente.
- Validación documental: 47 encabezados obligatorios en orden, rutas de archivos NEW/MODIFY comprobadas, siete ejemplos JSON válidos, filas clasificadas y lenguaje sin placeholders ambiguos; skills PASS (22 skills, 9 bundles) y build Docusaurus PASS. La validación se limita a la entrega documental; las pruebas de implementación permanecen pendientes.
- Entrega documental: no se modificaron código de aplicación, variables efectivas ni producción. Conservada la modificación local preexistente de `app/Models/DispensationModel.php`.

## [2026-10-07] - Cierre de hallazgos de persistencia y métricas

- P1: recuperación del contador de slots desde scopes existentes, renovación atómica con el turno y drenaje de comandos anteriores sin reparticionar. Regresiones para cambios 2→1/4/16, duplicados, fallo terminal y pérdida entre resolución y enqueue.
- P2: pending/lag desde XINFO GROUPS; contadores por eval sin fallbacks a ceros. Fallos parciales y respuestas malformadas producen 503 registrado.
- Tercer hallazgo, prioridad P2: índice reconciliado por SCAN incremental con legacy antes de la primera lectura o tras su pérdida. Token de generación impide certificar un índice perdido durante la reconstrucción; límite de páginas falla explícitamente.
- Actualizados SDD, README, API, arquitectura, workflow, operación y skills de pipeline/API/runtime/overview. Sin nuevas variables, cambios SQL, despliegue ni push.
- Validación: 756 pruebas, 2920 aserciones, 20 omisiones; integraciones Redis por separado: 19 pruebas, 215 aserciones, todas pasan. Lint de 173 archivos, skills y Docusaurus pasan. Decisión local: APROBAR; excepciones nuevas: ninguna. Evidencia y matrices en el apartado 5.3 de la SDD.

## [2026-10-07] - Persistencia concurrente con slots estables

- Corregida la SDD con evidencia del job local: serialización por job, cola interna omitida y demoras independientes de preparación y rasterización.
- Refactorización incremental de AuditPersistenceQueue: slots fijados atómicamente por job (default 2, 1..16), preservación legacy, deduplicación, promoción terminal e índice de backlog.
- Conservada la actualización SQL final de timings. Métricas agregan lag y pendientes internos; errores Redis devuelven 503 registrado. Rendimiento de jobs usa tiempo de pared con cálculo compartido entre lista y detalle.
- Entorno y workflow incluyen AUDIT_PERSISTENCE_JOB_SLOTS; sincronización remota intentada y rechazada por GitHub con HTTP 403 por falta de permisos de administrador. Sin despliegue ni push.
- Actualizados README, arquitectura, workflow, API, operación, despliegue y skills de pipeline/API/runtime/overview. Pruebas de Redis usan prefijo aislado y limpian únicamente sus claves.
- Verificación final: suite 735 pruebas, 2903 aserciones, 6 omitidas; integración PHP 8.2.33: 5 pruebas, 130 aserciones, todas pasan. Lint (173 archivos), skills y build Docusaurus pasan. Registro completo en la SDD.

## [2026-10-06] - Especificación maestra SaaS y cierre progresivo de gaps

- Confirmada `DEC-P-011`: publicación directa de documentos/campos/reglas por administrador autorizado, validación automática, versiones inmutables y trazabilidad; edición y publicación mantienen permisos separados. Sin segunda aprobación obligatoria en el MVP.
- Resuelto GAP-04 en contratos base: DOC-01 v0.3.0-review y DOC-02 v0.2.0-draft comparten vocabularios y `Finding` por referencias; parámetros de operadores cerrados, registro 1.0.0, tipos/cardinalidad y modos numéricos separados. DOC-06 v0.1.1-draft traduce el enum/severidades legacy y declara la fuente del factor. `DEC-T-015` registra la decisión técnica.
- Creado `opt/tools/validate-ddf.cjs` y aliases DOC-01/02: 137 comprobaciones, cero fallos, con 11 schemas, 38 fixtures, 10 políticas, 18 casos numéricos, 20 compatibilidades, 27 casos de tipos, 8 casos de conjuntos y 5 controles del validador. Dependencias existentes fijadas por el lockfile; sin instalaciones ni cambios de runtime.
- Explicitada la orientación de SUBSET y su resultado ante cobertura parcial; no seleccionar comparaciones por nombres de tipos del primer negocio. El hallazgo compartido exige tipo en comparaciones textuales y permite tipo nulo para controles visuales/internos.
- Añadidos fixtures sintéticos de compras B2B. Corregidas dos mutaciones inválidas y la política del fixture comercial de salud para requerir revisión ante discrepancias, conforme a `DEC-P-006`. Los ejemplos comprueban contratos; la prueba dual del motor y la paridad legacy siguen pendientes de GAP-11/12.
- Sustituidos reportes históricos de PASS por evidencia actual y dependencias explícitas; DOC-01/02 conservan nivel C para el SaaS completo. GAP-05 queda activo con una única pregunta sobre SSO corporativo por empresa en el MVP; recomendación todavía pendiente de respuesta.
- Actualizados `ddf-agnostic-spec` y `CATALOG.md` para gobernar los comprobadores. `RISK-06` permanece: `/opt/` está ignorado y necesita ubicación versionada/gate CI antes de aprobar la guía canónica.
- Verificación de esta actualización: contratos DDF PASS, skills PASS (22 skills, 9 bundles) y build Docusaurus generado. La validación acredita contratos locales; publicación transaccional, seguridad, IA y ejecución dual del motor mantienen gates posteriores. Se preservan cambios preexistentes del workspace.

- Creado `opt/SPEC-SAAS-MASTER.md` en estado DRAFT, nivel D: objetivo B2B multitenant, autoridad documental, evidencia de línea base, decisiones técnicas iniciales y registro de gaps con una pregunta de producto activa por vez.
- Cerrado GAP-01 con respuesta explícita del usuario: cada tenant representa una empresa contratante con varios clientes y procesos. Registrada `DEC-P-001` y activada la pregunta de GAP-02 sobre pertenencia de usuarios a varios tenants.
- Confirmada `DEC-P-002`: un usuario puede pertenecer a varios tenants con permisos independientes. Especificadas identidad y membresías separadas, contexto de tenant por solicitud y casos de aceptación.
- Aceptada `DEC-P-003`: permisos por rol restringibles a clientes y procesos asignados. Registrada `DEC-T-006`, ocho reglas de autorización y casos negativos sobre combinación de asignaciones, acceso directo y reportes. Cerradas las decisiones de producto de GAP-02; los contratos ejecutables de seguridad permanecen en GAP-05.
- Confirmada `DEC-P-004`: el MVP incluye portal web + API B2B. Registrada `DEC-T-007`: ambos canales utilizan servicios y contratos de negocio comunes, con autorización en el backend; especificados criterios CHAN-01 a CHAN-03.
- Aceptada `DEC-P-005`: los administradores autorizados de cada empresa configuran procesos, documentos, campos y reglas desde plantillas, con validación y publicación de versiones. Registrada `DEC-T-008`: configuración declarativa, borradores y publicaciones inmutables; las auditorías fijan su versión al ser admitidas. Especificados criterios CFG-01 a CFG-06.
- Registrada BASE-05 desde la consulta de `D12260901883`: estado `manual_review`, revisión humana requerida y una discrepancia alta entre códigos de producto en el documento de autorización. El resumen excluye datos personales; quedan por verificar los catálogos de códigos y el circuito humano actual.
- Aceptada `DEC-P-006`: el MVP incluye revisión humana conservando el resultado automático y registrando una decisión humana separada. Registrada `DEC-T-009`, reglas REV-01 a REV-07 y casos REV-TC-01 a REV-TC-07 sobre permisos, atribución, concurrencia y reproceso. Sigue GAP-03 con una pregunta activa sobre ingreso por portal/API y modalidades individual/lote.
- Confirmada `DEC-P-007`: conservar el procesamiento actual individual y en lote, desde portal y API, con admisión asíncrona y consulta de avance. Registradas BASE-06/07 por lectura de controladores y consumidores del portal, `DEC-T-010`, reglas PROC-01 a PROC-05 y criterios PROC-TC-01 a PROC-TC-05. La carga manual de archivos no figura como capacidad aprobada. La pregunta activa de GAP-03 pasa a los perfiles del lanzamiento comercial.
- Confirmada `DEC-P-008`: AudFact es el primer perfil comercial y el núcleo se valida desde el inicio con otro dominio. Registradas `DEC-T-011`, reglas DOM-01 a DOM-06, casos DOM-TC-01 a DOM-TC-06 y RISK-08. Compras B2B es el segundo dominio técnico de prueba; no se incorpora como otro perfil comercial aprobado. La pregunta activa de GAP-03 pasa a la modalidad de alta de nuevas empresas.
- Confirmada `DEC-P-009`: alta asistida de nuevas empresas por un operador de plataforma, con gestión posterior de usuarios/procesos por administradores autorizados del tenant. Registradas `DEC-T-012`, reglas ONB-01 a ONB-08, flujo de aprovisionamiento, criterios ONB-TC-01 a ONB-TC-08 y RISK-09: idempotencia, activación con checklist vigente, recuperación y permisos del operador separados de datos de negocio. La pregunta activa de GAP-03 pasa a facturación y cobro del MVP.
- Confirmada `DEC-P-010`: facturación y cobro externos al producto, con registro de consumo y límites por tenant. Registradas `DEC-T-013`, reglas MTR-01 a MTR-06 y criterios MTR-TC-01 a MTR-TC-05. Cerradas las decisiones de producto de GAP-03 mediante inventario y límites explícitos; los contratos especializados permanecen pendientes.
- Iniciado GAP-04: registradas `DEC-T-014`, reglas PRO-01 a PRO-06, criterios PRO-TC-01 a PRO-TC-05 y bloqueos verificables. BASE-08/09/10 confirman vocabularios de severidad/operadores incompatibles entre DOC-01/02, ausencia local del validador citado por DOC-01 y dos modos numéricos que necesitan contratos distintos. La extracción de cuatro schemas de DOC-01 y seis de DOC-02 es una inspección JSON; no acredita validación semántica. La pregunta activa pasa a publicación por administrador frente a aprobación de otra persona.
- Revisadas las skills DDF/SDD, documentación y sus mapeos: esta aceptación requiere actualizar el maestro y este registro; las instrucciones y registros de skills permanecen vigentes y no necesitan cambios adicionales.
- Sincronizada la skill `ddf-agnostic-spec` con la distinción entre primer perfil comercial y validación dual sobre el mismo núcleo. Corregida su descripción de DOC-07: tamaños y umbrales del benchmark se justifican en GAP-11; quedan separadas paridad, corrección, extracción IA y reproducibilidad.
- Corregida la documentación del contrato actual de lote: `X-Idempotency-Key` obligatoria, TTL acotado, `date` requerida, `limit` 1..100 y códigos HTTP 202/409/400/422/503. Eliminadas las afirmaciones de clave autogenerada e idempotencia absoluta; aclarada la diferencia entre el máximo HTTP fijo y la configuración pública del frontend.
- Sincronizados `README.md` y las skills `audfact-api-rest`/`audfact-project-overview`: completadas las rutas `/audit/jobs` y `/audit/stats/monthly`, y actualizado el conteo a 31 rutas registradas. El webhook MCP es adicional a las rutas del router.
- Corregida en DOC-01 la equivalencia entre `FacNitSec` y tenant: la clave de configuración corresponde a cliente de negocio, documento y campo. La identidad del tenant futuro se separa de esas referencias; el mapeo histórico de migración permanece pendiente.
- Sincronizadas la skill `ddf-agnostic-spec` y el mapeo de `CATALOG.md` para consultar el documento maestro y distinguir perfiles de negocio de tenants.
- Esta fase registra decisiones y contratos futuros; no modifica runtime, endpoints, esquema SQL ni variables de entorno.
- Verificación documental: skills PASS (22 skills, 9 bundles), compilación Docusaurus exitosa y revisión de espacios del changelog sin errores. El portal no publica actualmente los documentos de `opt/`; estos siguen como especificaciones en descubrimiento/revisión.

## [2026-09-29] - Feat: Auditoría de Presencia Bilateral Desacoplada (TipoCampo 'P')

- **Estrategia de Presencia Bilateral (`AuditComparisonType::PRESENCE`)**:
  - Incorporado el caso `PRESENCE = 'presence'` con mapeo de base de datos `'P'` en `AuditComparisonType`.
  - Habilitada la compatibilidad de tipos de valor en `AuditFieldValueType::allowedTypesForTipoCampo('P')`.
- **Motor de Políticas Documentales (`DocumentPolicyEngine`)**:
  - Implementada evaluación agnóstica de presencia bilateral (`evaluatePresenceField`) cubriendo los cuatro cuadrantes de consistencia: presencia en ambas fuentes (`COINCIDE`), faltante en documento (`NO_EXISTE_EN_SOPORTE`), faltante en dispensación (`NO_COINCIDE`) o faltante en ambas fuentes (`NO_COINCIDE`).
  - Previene omisión de campos vacíos en `shouldSkipEmptyField()` para estrategia `PRESENCE`, garantizando que la obligatoriedad bilateral genere hallazgo si ambos están ausentes.
  - Flujo unificado a través de `resolveDataFinding` sin duplicación de lógica ni rutas paralelas de salida. Cero nombres de campo o documentos hardcodeados en el código PHP.
- **Configuración Dinámica y Esquema SQL (`AuditConfigModel` & `AudDispCampo`)**:
  - Migración DDL idempotente `database/migrations/005_add_TipoCampoOverride_to_AudDispCampo.sql` que añade la columna nullable `TipoCampoOverride CHAR(1)` a `Discolnet.dbo.AudDispCampo`.
  - Actualización de `AuditConfigModel::getConfig()` con `COALESCE(ac.TipoCampoOverride, cat.TipoCampo) AS TipoCampo`, permitiendo sobreescribir la estrategia de comparación por documento sin alterar el catálogo general.
  - Configuración aplicada en base de datos para el campo `Medico` en el documento `FORMULA MEDICA`.
- **Gobernanza, Especificación y Pruebas**:
  - Especificación formal en `plans/sdd-auditoria-presencia-bilateral.md`.
  - Pruebas unitarias añadidas en `tests/Services/Audit/Events/DocumentPolicyEngineTest.php` y `tests/Services/Audit/Pipeline/InternalIntegrityEvaluatorTest.php`.
  - Validación completa: suite PHPUnit (713 tests, 2850 assertions, 0 errores), validación de skills PASS (21 skills, 8 bundles) y build Docusaurus exitoso.

## [2026-09-28] - Recuperación terminal DLQ y clasificación de fallos PDF

- El cierre terminal del consumidor conserva el evento original en PEL si falla el avance de persistencia. Un recibo Redis idempotente enlaza publicación DLQ y ACK, permitiendo reanudar el cierre sin reejecutar el procesamiento ni duplicar el evento DLQ.
- `AuditPersistenceQueue` elimina de forma atómica el turno que falló, preserva cualquier dueño activo distinto y promueve el siguiente pendiente cuando el turno activo ya expiró.
- La rasterización ahora clasifica como rechazo documental solo diagnósticos conocidos de cero páginas o PDF corrupto. Fallos operativos (permisos, almacenamiento, memoria o salida no concluyente) continúan por la ruta técnica y el fallback valida salida utilizable.
- Sin cambios en contratos de evento, esquema SQL o variables de entorno. Validación: PHPUnit dirigido (68 pruebas; 1 skip por Poppler), PHPUnit completo (707 pruebas, 2828 assertions; 2 skips), validación de skills, sintaxis PHP y build de Docusaurus.

## [2026-09-25] - Exportación tabular de Rendimiento Mensual por EPS (CSV / Excel)

- **Funcionalidad de Exportación en UI (`MonthlyClientPerformance`)**:
  - Incorporación de botón accesible `Exportar` con menú desplegable (`Popover` de Radix UI) en la barra de acciones de la sección "Producción mensual por EPS".
  - Opciones de exportación en dos formatos sin dependencias pesadas:
    - **Excel (.xlsx)**: Libro Office Open XML con encabezados, totales resaltados, NIT como texto y porcentajes numéricos (`0.0%`). Generación nativa en el navegador, sin dependencias adicionales: `stored-zip.ts` empaqueta las seis partes del libro con CRC32 y directorio ZIP. Sustituye la salida XML introducida durante la refactorización.
    - **CSV (.csv)**: Comas, BOM UTF-8, escape de comillas y directiva `sep=,` para Excel. La directiva hace que no sea RFC 4180 estricto. Los textos que pueden interpretarse como fórmulas reciben un apóstrofo inicial.
  - Sincronización reactiva con filtros de búsqueda por texto (filtra por EPS, NIT o mes) y selección de año; cálculo completo de totales consolidados (`totalFacturas`, `totalConf`, `totalRech`, `totalDocConf`, `totalDocRech`, `totalDocs`, `rate`).
  - Cierre automático de menú contextual al cambiar el año o seleccionar formato de descarga.
- **Módulo Desacoplado (`frontend/lib/export/monthly-performance-export.ts`)**:
  - Meses y cálculo ponderado de totales compartidos en `frontend/lib/monthly-performance.ts`. El exportador deriva los totales de las filas recibidas y comparte orden de columnas entre formatos.
  - Generación en cliente sin carga adicional sobre backend ni base de datos SQL Server.
  - Serialización pura separada de la descarga; limpieza de recursos en `finally`, revocación diferida de URL y mensajes visibles ante errores. La opción Excel usa extensión `.xlsx` y MIME `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`; el CSV conserva su comportamiento.
  - Un fallo al cambiar de año conserva las etiquetas del conjunto recibido y bloquea la exportación hasta obtener el año solicitado.
- **Importador CLI (`bin/audit-import.php`)**:
  - Separación de lectura/validación, reanudación, envío HTTP y bitácora. Opciones desconocidas y columnas ambiguas fallan explícitamente; un nombre de encabezado tiene precedencia sobre letras Excel.
  - CSV/TXT y XLSX simple; deduplicación por `DisDetNro` con rechazo de `DisId` contradictorios. `--dry-run` valida estructura sin consultar API.
  - Destino predeterminado local (`http://localhost:8080/audit/single`), configurable con `--endpoint`; pausa de 650 ms. Retirada la variable nueva `AUDIT_ENDPOINT` que no tenía contrato ni consumidores previos.
  - `--resume` exige bitácora explícita y válida. Lock exclusivo, cierre de recursos y verificación de escritura; HTTP 202 con `success=true` y `audit_id` es la única aceptación. Los errores devuelven código de salida 1.
- **Revisión clean-rebuild-policy**:
  - Estrategia incremental en UI; limpieza de módulos nuevos sin adaptadores de compatibilidad. Se preservan los endpoints y schemas existentes. Sin migración SQL ni variables de entorno nuevas; rollback del frontend mediante la imagen del SHA anterior.
  - Retirada la afirmación de una SDD de exportación inexistente. Se conservan las 12 eliminaciones SDD preexistentes y se enlazan sus referencias históricas a la revisión Git que las contiene.
  - Catálogo ampliado para TypeScript, importador CLI y pruebas. Sin cambios requeridos en las convenciones frontend.
  - Validación: `npm.cmd run typecheck`, `npm.cmd run lint` y `npm.cmd run build` en `frontend` correctos; 8 pruebas con `node --test frontend/scripts/monthly-performance.test.cjs` y 7 con `node --test scripts/audit-import.test.mjs`. La suite frontend requiere Python 3 para verificar el XLSX con `zipfile` y `ElementTree` estándar (CRC32, XML, relaciones, tipos de celda y totales), sin instalar paquetes. El importador se probó con archivos sintéticos y un servidor HTTP local simulado, sin auditorías reales.
  - `php -l bin/audit-import.php`, `git diff --check` y `node .agent/skills/_shared/scripts/validate-skills.mjs` correctos (21 skills, 8 bundles). Build Docusaurus correcto con `npm.cmd --prefix website run build`; sincronizada la guía de importación del portal.
  - Apertura manual en Excel y prueba visual en navegador no ejecutadas. Los CSV de bitácora son archivos de reanudación, no el reporte del dashboard. Una interrupción después de aceptar HTTP y antes de persistir la bitácora exige conciliación manual; `/audit/single` no aporta idempotencia al importador.

## [2026-09-24] - Vigencia configurable: revisión de mantenibilidad

- **Refinamiento UI de Selector de Cliente (`ClientSelector` & `AuditConfigPageClient`)**:
  - Traslado ergonómico del selector de EPS al slot `actions` de `PageHeader` (`w-full sm:w-80 md:w-96 min-w-0`), eliminando la duplicación en el banner inferior.
  - Corrección de desbordamiento en Flexbox (`min-w-0` en trigger y label) asegurando truncado elíptico con tooltip `title` nativo.
  - Altura estándar `h-11` y popover alineado a la derecha (`align="end"`, `min-w-[320px]`).

- **Decisión `APROBAR`**, evolución incremental, sin excepciones: se mantiene evidencia visual > plazo de cliente > 60 días. Enum interno `DeliveryValiditySource`, resolución total sin retorno nullable imposible y propagación del plazo vía Redis.
- `diasVigencia` conserva null desde SQL hasta el editor: mostrar el fallback no lo convierte en plazo configurado al guardar otros ajustes. POST conserva datos si el campo falta o es null y rechaza booleanos/floats antes de escribir. Se conservan los consumidores que omiten el quinto argumento y la firma pública del evaluador.
- UI: opciones de días declaradas una sola vez, nombres consistentes al editar checks, controles con nombre accesible, checks guardados visibles aunque falten del catálogo y errores de carga visibles con cliente seleccionado. Se mantienen los cambios visuales del diff y se recuperan finales de línea de bloques originales.
- Pruebas por API pública con providers para rango/tipos, nulabilidad y binds PDO, precedencia y límites temporales, y propagación desde el orquestador. No se usa Reflection ni SQL/Redis/Gemini reales.
- Sincronizados API, esquema, arquitectura, workflow y SDD; skills REST, SQL y auditoría, además del catálogo. La migración se documenta antes del despliegue; NULL explícito no activa DEFAULT SQL. No se afirma haber consultado ni migrado producción.
- Validación: `php vendor/bin/phpunit --no-coverage`: 702 pruebas, 2814 aserciones, cero fallos, dos omisiones (Redis opt-in y `pdftoppm` ausente). `php scripts/lint-php.php`: 168 archivos sin errores. Typecheck y lint frontend correctos; esquema Zod comprobado con 15 casos válidos/inválidos. `node .agent/skills/_shared/scripts/validate-skills.mjs`: PASS (21 skills, 8 bundles). `npm.cmd run build` en `website`: correcto. `git -c core.whitespace=cr-at-eol diff --check`: correcto.
- Build final de frontend (`npm.cmd run build`): correcto. Una ejecución intermedia falló por archivos generados de páginas ausentes durante recopilación; el reintento secuencial completó compilación, comprobación de tipos y generación de páginas sin cambios de código adicionales. No se verificó SQL Server real ni interacción en navegador.

## [2026-09-23] - Fix: Continuidad del carril prioritario de auditoría

- **Cierre del fan-out documental**: `DocumentAuditOrchestrator` deriva registros y rechazos de mapping mediante `followUp()`. Se elimina la inferencia `job_id=null -> source=single` y la copia manual de transporte en `buildDocumentState()`. El publisher mantiene sus señales explícitas independientes; nuevas pruebas cubren fan-out mixto, correlación, ausencia/null de metadata y publicación directa con/sin job, incluyendo tipos no booleanos. Sincronizadas arquitectura, workflow y skills de auditoría/overview.
- **Revisión de mantenibilidad**: `followUp()` exige alcance documental explícito (`documentId` o null), separa identidad de la herencia privada de transporte y nombra la lista cerrada de metadatos. Se actualizaron todos los consumidores de esta API interna aún no desplegada. Pruebas de identidad y transporte separadas; scheduling cubierto por tres contratos claros (enqueue, reprocess, advance) sin invocación dinámica ni aserciones condicionales entre operaciones. Se conserva el formato de eventos en Redis y no se añade compatibilidad especulativa.

- **Decisión `APROBAR` — refactorización incremental, sin excepciones**: se conserva el contrato JSON activo y se centraliza la derivación de eventos en `AuditEvent::followUp()`. No hay nuevas variables, secretos, endpoints ni migración SQL.
- Descarga, extracción (incluyendo cache y rechazo), normalización, reglas, persistencia y fallo terminal conservan `source` e `is_priority` del padre. El resultado funcional no puede reemplazar transporte; un cron prioritario mantiene su origen. La ausencia de metadata no promueve eventos batch.
- Policy conserva el carril incluso al recuperar el outcome canónico en un reintento; `rules_evaluated` mantiene su paso exclusivo por el scheduler y el turno por job/auditoría. Los fallos técnicos se corrigen en `AuditEventConsumer`, productor real de `audit_failed`.
- El log estructurado de inicio añade bloqueo de lectura, máximo de reintentos e intervalos de reclaim a la identidad y los streams existentes, sin secretos ni payloads.
- Documentados diagnóstico por grupo/evento, drenaje de eventos ya desviados, despliegue de imagen inmutable y rollback. PEL agregado no demuestra backlog ni bloqueo de policy; el despliegue no modifica mensajes históricos.
- Sincronizados `plans/architecture.md`, `plans/features/audit-workflow.md` y las skills `audfact-audit-gemini` / `audfact-project-overview`. No se crean ni eliminan archivos; el mapeo del catálogo permanece vigente.
- Validación tras la revisión de mantenibilidad: `php vendor/bin/phpunit --no-coverage` — 634 pruebas, 2360 aserciones y cero fallos; omitidas la integración Redis opt-in y la rasterización que requiere `pdftoppm`. Las aserciones de identidad se ejecutan en su propio caso en vez de repetirse por cada combinación de transporte. `php scripts/lint-php.php` — 167 archivos, cero errores. `node .agent/skills/_shared/scripts/validate-skills.mjs` — PASS (21 skills, 8 bundles). `npm.cmd run build` en `website` — build estático correcto. `git -c core.whitespace=cr-at-eol diff --check` — correcto, respetando CRLF existente. Verificado en ejecución de pruebas el log de inicio con límites de consumo y reclaim. No se ejecutó despliegue ni recuperación en producción.

## [2026-09-21] - Mejora del sidebar operativo

- **Corrección de scroll**: el contenedor externo del dashboard cambia de `overflow-x-hidden` a `overflow-x-clip`. El recorte horizontal deja de crear un ancestro desplazable y sidebar/topbar conservan su posición sticky durante el scroll vertical de páginas largas.
- **Verificación de scroll en Chrome**: configuración del cliente 2624, sidebar compacto y expandido, viewport de escritorio de 900px/600px de alto y móvil de 390px de ancho. Sidebar/topbar mantienen `top=0` tras desplazar la página, el control de colapso permanece visible y el menú tiene scroll independiente en ventanas bajas. Typecheck, lint y build documental correctos.

- Sidebar de 76px compacto y 280px expandido, filas de al menos 44px, secciones legibles y selección con fondo tonal, peso tipográfico y chevron. Se retira la numeración decorativa de los enlaces.
- Nombres accesibles en modo compacto, foco visible dentro del área de scroll y control de colapso con estado ARIA.
- Menú móvil con cierre integrado al encabezado, áreas seguras y primitivas Radix para restaurar el foco. Cierra al navegar y al cruzar el breakpoint de escritorio.
- Contrato visual actualizado en `DESIGN.md`. Revisión de las skills `impeccable` y `next-best-practices` sin cambios requeridos; se conservan rutas, variables de entorno y contratos REST.
- Validación inicial: typecheck, lint y build de Docusaurus correctos. El build del frontend generó todas las rutas en una copia aislada (el `.next` de trabajo tenía artefactos faltantes); Windows advirtió `EPERM` al enlazar dependencias del paquete standalone. La revisión posterior de scroll en Chrome se documenta arriba.

## [2026-09-15] - Refactor: Clean rebuild integral del frontend operativo

### Frontend / UI, accesibilidad y arquitectura
- **Decisión de rebuild con excepción contractual**: se reconstruyó la capa de presentación completa conservando rutas App Router, payloads REST, schemas Zod, query keys, polling, telemetría SSE e idempotencia de formularios.
- **Sistema visual “Mesa de evidencia”**: `app/globals.css` centraliza tokens OKLCH, tipografía, superficies, foco visible, estados semánticos y movimiento reducido. Se eliminaron glassmorphism, tarjetas métricas genéricas, sombras decorativas y acciones críticas visibles solo en hover.
- **Shell y primitivas**: se reconstruyeron sidebar responsivo, topbar, breadcrumbs, encabezados, paneles compartidos y primitivas de formularios/tablas/overlays para una jerarquía plana, densa y consistente.
- **Cobertura de producto**: se migraron dashboard, clientes, facturas, dispensación, auditoría individual y batch, configuración dinámica, jobs, resultados, adjuntos, trazabilidad y observabilidad.
- **Estados accesibles**: badges y nodos expresan estado mediante icono, texto y color; se corrigieron contratos ARIA de combobox y progreso, y el visor de imágenes usa `next/image` sin optimización para URLs `blob:`.
- **Lógica preservada**: se conservaron e integraron los cambios preexistentes del editor para directivas documentales `TipoDocumento` / `[TIP]`; no se modificaron backend, endpoints ni variables de entorno.
- **Validación**: `npm.cmd run typecheck`, `npm.cmd run lint` y `npm.cmd run build` completaron sin errores. Rollback: redeploy del SHA previo de la imagen GHCR del frontend.

## [2026-09-09] - Feat: Motor de Arbitraje Semántico Desacoplado y Reconstrucción Limpia (`SemanticMatchJudge`)

### Pipeline IA / Arbitraje Semántico
- **Desacoplamiento de Negocio de la Plataforma**: Se eliminó la clase monolítica `ArticleSemanticMatchJudge` y se reemplazó por el servicio agnóstico de plataforma `SemanticMatchJudge`. Se limpiaron los prompts de toda jerga gremial o geográfica local ("salud en Colombia", "tirillas", "insulina vs metformina", "los médicos prescriben"), convirtiendo el evaluador en un árbitro semántico de entidades universal.
- **Inyección de Contexto Documental**: `DocumentPolicyEngine` compila y pasa de forma agnóstica los campos extraídos del documento soporte (`document_context` con posología, concentración, forma farmacéutica o notas adyacentes) hacia el evaluador semántico.
- **Homologación DCI / Marca con Rigor Clínico**: Permite la homologación válida entre denominaciones genéricas/estándar y marcas comerciales/referencias de fabricante cuando no existe contradicción y la información se corrobora en el soporte (resolviendo el falso positivo `LEVOTIROXINA 200MCG C*50 TABLETA` vs `LEVOTIROXINA (EUTIROX)` de la dispensa `T58260400854`), manteniendo un rechazo estricto (`is_match = false`) ante discrepancias cuantitativas explícitas de dosis (ej. `50mcg` vs `200mcg`).
- **Fallback Defensivo en `AuditFieldValueType`**: Se dotó a `ARTICLE_NAME` de un `fieldDescriptionFallback()` por defecto para garantizar que cuando la descripción en base de datos venga vacía (`""`, como en Nueva EPS 2624), el extractor multimodal incluya concentración y forma farmacéutica.
- **Caché Versionada en Redis**: Se actualizaron los namespaces a `audfact:semantic:match:v5:product` y `audfact:semantic:match:v2:person`, invalidando limpiamente los falsos positivos anteriores.
- **Clean Rebuild**: Erradicación física de código muerto y de la suite obsoleta, reemplazada por `SemanticMatchJudgeTest` con 11 pruebas exhaustivas.
- **Unificación en Structured Output Nativo**: Se migró `SemanticMatchJudge` de Function Calling (`sendWithFunctionCalling()`) a Structured Output (`sendWithStructuredOutput()`), eliminando declaraciones de funciones y toolConfigs artificiales.
- **Erradicación de Function Calling en `GeminiGateway`**: Se retiró el método obsoleto `sendWithFunctionCalling()` y su constructor `buildPayload()`, unificando el gateway 100% sobre `sendWithStructuredOutput()` nativo.
- **Especificación SDD**: Documentada en [`plans/sdd-arbitraje-semantico-desacoplado.md`](https://github.com/jfrem/AudFact/blob/7ee649f7f06551d52962a4b6f8836fd5d571e690/plans/sdd-arbitraje-semantico-desacoplado.md) clasificada como Nivel A — Implementable.

## [2026-09-08] - Fix: Exclusión de Dispensaciones Facturadas con Múltiples Entregas en `InvoicesModel`

### Modelos / SQL Server
- **Diagnóstico de Fuga en `#CRUZE`**: En dispensaciones con entregas parciales/múltiples (`DisEntTot > 1`, caso `D31260200150`), existen múltiples registros en `Factura` con `FueCod = 'DISP'` (`...-1-1`, `...-1-2`). La factura institucional comercial (`FueCod = 'FACT'`) asocia la entrega facturada vía `FacturaKardex.FacSecRem`. Previamente, `#FACT1` almacenaba únicamente `k.FacSecRem` y `#CRUZE` realizaba `NOT EXISTS (SELECT 1 FROM #FACT1 WHERE f.FacSecRem = d.FacSec)`. Por consiguiente, los renglones de entregas posteriores no referenciados directamente en ese kardex sobrevivían a `#CRUZE` y provocaban que la dispensa se presentara como pendiente de auditar.
- **Ajuste en Sentencia SQL Batch**: Se modificó `#FACT1` para proyectar y agrupar por `(d.DisId, d.DisDetId, f.FacNro)` e indexar por `(DisId, DisDetId)`. En `#CRUZE`, la exclusión se actualizó a `NOT EXISTS (SELECT 1 FROM #FACT1 AS f WHERE f.DisId = d.DisId AND f.DisDetId = d.DisDetId)`.
- **Pruebas**: Se incorporó prueba contractual `testSearchInvoicesExcludesBilledDispensationsByDisIdAndDisDetId` en `tests/Models/InvoicesModelTest.php`.

## [2026-09-07] - Feat: Reconciliación y Agregación Agnóstica de Ítems Multilote (FdvItemAggregator & DocumentPolicyEngine)

### Pipeline IA / Auditoría de Ítems
- **Bipartición Declarativa Exhaustiva en `FdvItemAggregator`**: Se eliminó la restricción excluyente que limitaba las llaves de agrupación a tipos de comparación `EXACT` o `SEMANTIC`. Todo campo de ítem no acumulable (`!isQuantitySummable()`, tales como `CodigoProducto`, `Lote`, `CUM`, `NombreArticulo`) se clasifica automáticamente como dimensión discriminante de agrupación (`$groupingKeys`), sin importar si su `tipoCampo` está configurado como `B`, `E` o `S`.
- **Consolidación Automática de Entregas Multilote en FDV**: Entregas de almacén divididas en múltiples renglones por fechas de vencimiento o lotes diferentes se fusionan en un único ítem consolidado si el documento evaluado no audita trazabilidad de lotes (ej. autorizaciones médicas), totalizando cantidades y calculando con precisión `$expectedItemsCount`, eliminando los falsos positivos de `ITEM_SEGMENTATION_INCOMPLETE`.
- **Resiliencia de Balance Cuantitativo en `DocumentPolicyEngine`**: Si se presenta una advertencia de segmentación de ítems, el motor de políticas pre-evalúa si la comparación cuantitativa y de código resulta en `COINCIDE` (100% de la cantidad y código cubiertos por la evidencia física). Si coincide, resuelve el hallazgo como `COINCIDE` (anexando telemetría en `extraction_meta`), evitando degradar facturas válidas a `manual_review`. Si existe un faltante real, preserva `NO_CONCLUYENTE`.
- **Especificación SDD**: Documentada en [`plans/sdd-reconciliacion-agnostica-items.md`](https://github.com/jfrem/AudFact/blob/7ee649f7f06551d52962a4b6f8836fd5d571e690/plans/sdd-reconciliacion-agnostica-items.md) clasificada como Nivel A — Implementable.
- **Suites de Pruebas Unitarias**: Ampliada `FdvItemAggregatorTest` y `DocumentPolicyEngineTest`. 570 pruebas unitarias pasando al 100%.

## [2026-09-07] - Refactor: Política Táctica de Clean Rebuild y Calidad MVP

### Gobernanza / Skills
- Rediseñada `clean-rebuild-policy` para separar alcance funcional MVP de calidad estructural production-ready, sin exigir diseños definitivos ni abstracciones especulativas.
- Incorporada una compuerta explícita para decidir entre clean rebuild, refactorización incremental y parche excepcional según contratos activos, datos, consumidores, reversibilidad y riesgo operativo.
- Clasificados los contratos legacy activos, el código obsoleto, los adaptadores temporales y la compatibilidad especulativa para evitar eliminaciones destructivas por criterio estético.
- Añadidas compuertas tácticas y condicionales para modelado de dominio, contratos y jerarquías, pruebas y encapsulación, observabilidad de procesos persistentes e higiene del cambio.
- Definido un formato de salida auditable con decisión, alcance MVP, contratos activos, evidencia, excepciones, validación, migración y rollback.
- Sincronizados `AGENTS.md`, `CATALOG.md`, `catalog.json` y los metadatos de invocación de la skill; retirada su aplicación automática a todo cambio ordinario.
- Validación completada con el validador integral de skills de AudFact y el build de producción de Docusaurus.

## [2026-08-27] - Fix: Persistencia E2E de `EsMultiItem`, Blindaje de Conformidad Documental y Refinamiento Semántico (QUAL-004 / QUAL-005 / QUAL-007)

### Frontend / UI y Esquemas de Dominio
- **Integración E2E de `esMultiItem` en Editor de Configuración (QUAL-004)**:
  - Actualizado `AuditConfigFieldSchema` en `frontend/lib/schemas/domain.ts` con `esMultiItem` booleano opcional (default: `false`).
  - Añadido `esMultiItem` al tipo `FieldToggle`, a la hidratación del estado `dataFields` y a la serialización del payload en `buildPayload()` dentro de `frontend/components/audit/audit-config-editor.tsx`.
  - Tipado `esMultiItem?: boolean` en `AuditConfigPayload.fields` en `frontend/lib/api/audfact.ts`. Previene la degradación silenciosa de campos multi-ítem a false en el ciclo de edición y guardado del frontend.

### Backend / Modelos, Controladores y Pipeline IA
- **Persistencia e Integración de `EsMultiItem` (QUAL-004)**:
  - Agregada la columna `EsMultiItem` en la selección `getConfig()` de `AuditConfigModel` y propagada como booleano en la forma de configuración por campo.
  - Actualizado `AuditConfigController::sanitizeFields()` para admitir y propagar `esMultiItem` en las peticiones REST.
  - Corregido `replaceFields()` en `AuditConfigModel` para incluir `EsMultiItem` en la sentencia `INSERT INTO Discolnet.dbo.AudDispCampo`, evitando la pérdida del flag de ítem durante el ciclo de actualización de configuración.
  - Refactorizado `DocumentExtractionContractBuilder::isItemField()` para tomar `esMultiItem` como override canónico y simplificar la firma eliminando parámetros redundantes y branches obsoletas (`esItem`, `ubicacion`).
- **Blindaje ante Señales de Disconformidad Tipológica IA (QUAL-007)**:
  - Modificado el short-circuit de `DocumentPolicyEngine` cuando `document_conformity.matches_expected_type === false`: emite hallazgo `TIP` con resultado `NO_CONCLUYENTE` (en vez de `VALOR_DISTINTO`) y detalle explícito de derivación a revisión humana.
  - Garantiza el principio de gobernanza "IA sólo extrae": ningún booleano del modelo provoca rechazo automático sin corroboración determinista ni revisión manual.
  - Actualizada la suite `DocumentPolicyEngineTest` para verificar el contrato `NO_CONCLUYENTE`.
- **Homologación Semántica Farmacéutica Conservadora (QUAL-005)**:
  - Refinado el system prompt de `ArticleSemanticMatchJudge` para distinguir claramente entre omisión de marca comercial (compatible) y omisión de dosis/concentración (diferencia sin resolver / no homologable).
  - Creada suite de regresión en `ArticleSemanticMatchJudgeTest` que comprueba rechazo conservador cuando `same_dimensions_or_dose = false` o `unresolved_differences = true`, y valida la inyección de directivas en el prompt.
- **Endurecimiento Estricto de Contrato en `GeminiResponseParser` (QUAL-007 / SDD)**:
  - Implementada validación obligatoria en `assertContractCompleteness`: cuando el esquema Structured Outputs exige `document_conformity`, la ausencia de la sección o del campo `matches_expected_type` lanza `RuntimeException` de forma determinista para reintento o escalamiento a DLQ.
  - Erradicado el fallback silencioso/permisivo legacy en `validateAndRehydrate` (`matches_expected_type => true` eliminado; postura conservadora `false` ante contratos sin Structured Outputs).
  - Actualizada la suite `GeminiResponseParserTest` (`testMissingDocumentConformityThrowsExceptionWhenRequired`, `testMissingMatchesExpectedTypeThrowsExceptionWhenRequired`) y alineados los fixtures de integración en `DocumentExtractionWorkerTest`.
- **Sincronización Documental y Limpieza (QUAL-003 / QUAL-006)**:
  - Creada y optimizada especificación SDD (`plans/document-conformity-strict-contract-sdd.md`) bajo la política `clean-rebuild-policy`.
  - Actualizados los documentos de diseño SDD (`plans/domain-agnostic-extraction-engine-sdd.md`) y la skill `audfact-audit-gemini` para utilizar la convención canónica `esMultiItem` y clarificar `TRACE_TOKEN` vs `CODE`.
  - Normalización de terminaciones de línea (EOL) y suite PHPUnit al 100% verde (548 tests, 1837 assertions).

## [2026-08-26] - Fix: Desambiguación de Contratos de Dispensación y Eliminación de Duplicados en FDV

### Acceso a Datos / Modelos SQL Server
- **Desambiguación en `DispensationModel`**: Se corrigió el `LEFT JOIN` a `ContratosDispensacionReferenci` utilizando `cr.ConDisRefCod = v.Codigo` en vez de `k.KarConDisRefCod`. Esto resuelve el cruce difuso y producto cartesiano que generaba filas duplicadas con flags conflictivos de `Autorizacion` (`'S'` y `'R'`) para dispensaciones multi-ítem (ej. `U19260400245`).

## [2026-08-26] - Feat: Emparejamiento Biyectivo de Conjuntos de Artículos (`ARTICLE_NAME` Multi-Ítem)

### Backend / Pipeline IA y Motor de Políticas
- **Resolución Multi-Ítem para `ARTICLE_NAME`**: Se habilitó `allowsMultiValueDocument()` para `ARTICLE_NAME` y se incorporó el método `requiresArticleSetComparison()` en `AuditFieldValueType`.
- **Motor de Políticas (`DocumentPolicyEngine`)**: Se implementó `evaluateArticleSetField()` con asignación biyectiva greedy en 3 fases:
  1. Coincidencia léxica directa / contención de subcadena normalizada.
  2. Coeficiente de similitud léxica compuesta $\ge 0.82$.
  3. Desempate semántico mediante `ArticleSemanticMatchJudge` con caché de 30 días en Redis.
- **Resolución de Falsos Positivos**: Resuelve el bloqueo que clasificaba como `NO_CONCLUYENTE` inmediato dispensas válidas con $N \ge 2$ medicamentos (ej. D02260405642).
- **Testing & Skills**: Creados 7 tests unitarios en `DocumentPolicyEngineTest.php` cubriendo coincidencia 2:2, soporte con extras, detección de faltantes, texto extendido/INV, no-reuso de ítems y preservación del flujo mono-ítem. Sincronizada la skill `audfact-audit-gemini`.

## [2026-08-25] - Fix: Extracción Multimodal JPEG 200 DPI y Persistencia Determinista por Attachment ID

### Backend / Pipeline IA y Modelos
- **Pre-rasterización JPEG a 200 DPI**: Implementado `DocumentPdfRasterizer` utilizando `pdftoppm` (`poppler-utils`) con salida `image/jpeg` a 200 DPI nativos, reduciendo el payload ~3-5x frente a PNG y eliminando la degradación a baja resolución (~72 DPI) del backend multimodal.
- **Erradicación de Fallbacks Silenciosos**: Eliminados 4 fallbacks que degradaban a PDF crudo ante fallos de renderizado; anomalías lanzan `RuntimeException` hacia DLQ de forma determinista.
- **Persistencia Determinista por `attachment_id`**: Actualizado `AuditResultPersistenceModel` para asociar decisiones documentales prioritariamente por `attachment_id` estable en lugar de coincidencia exacta de nombres de archivo, eliminando falsas advertencias de adjuntos huérfanos.
- **Filtro de Facturas Activas**: Actualizado `DispensationModel` con `LEFT JOIN Factura f WITH (NOLOCK) ... AND f.FacEst = 'A'` para considerar exclusivamente facturas activas.
- **Métricas Operativas Corregidas**: Corregido el cálculo de `local_cpu_duration_ms` en `DocumentExtractionWorker` (`total_duration_ms - gemini_duration_ms`) sin restar tiempos de etapas previas independientes.
- **Simplificación del System Prompt**: Depurado `DEFAULT_SYSTEM_PROMPT` en `ExtractionPromptBuilder`, eliminando tablas de confusión de caracteres (`↔`) y sobre-verificaciones que inducían sobre-corrección.
- **Testing & Docker**: Agregado `poppler-utils` a `docker/Dockerfile`, creadas suites `DocumentPdfRasterizerTest` y pruebas de retry multimodal en `DocumentExtractionWorkerTest`.

## [2026-08-22] - Feat: Auditoría Dinámica por Tipo de Servicio (`AplicaServicio`)

### Backend / Modelos, Controladores y Pipeline IA
- **Soporte `AplicaServicio` en BD y Modelos**: Agregada la columna `AplicaServicio` en la consulta `getConfig()` y persistencia `replaceFields()` de `AuditConfigModel` contra `Discolnet.dbo.AudDispCampo` (default: `'TODOS'`).
- **Validación REST en Controlador**: Actualizado `AuditConfigController::sanitizeFields()` para sanitizar y validar `aplicaServicio` contra formato alfanumérico seguro.
- **Filtrado Determinista en Pipeline PHP**: `DocumentAuditOrchestrator::resolveServiceType()` resuelve dinámicamente el tipo de entrega desde la clave `'Tipo'` de `$fuenteVerdad['items']` (ej. `'MIPRES'`, `'POS'`) y filtra en memoria los `fields` y `visualChecks` según aplicabilidad antes de construir el contrato de Gemini (`DocumentExtractionContractBuilder`).
- **Eficiencia y Cero Falsos Rechazos**: Previene llamadas innecesarias a herramientas como `detect_visual_checks` (ej. `FirmaPrescriptor` exclusivo de POS en entregas MIPRES), ahorrando tokens y eliminando alucinaciones o rechazos erróneos.
- **Testing & Skills**: Creadas suites unitarias `DocumentAuditOrchestratorServiceTypeFilterTest`, `AuditConfigControllerTest` y `AuditConfigModelTest` (503 tests 100% OK). Sincronizadas las skills `audfact-api-rest`, `audfact-audit-gemini`, `audfact-sqlsrv-models` y documentación en `plans/`.

### Frontend / UI y Esquemas de Dominio
- **Esquemas Zod & API**: Actualizados `AuditConfigFieldSchema` y `AuditVisualCheckSchema` en `frontend/lib/schemas/domain.ts` con `aplicaServicio` (default: `'TODOS'`), y extendido `AuditConfigPayload['fields']` en `frontend/lib/api/audfact.ts`.
- **Editor de Configuración (`AuditConfigEditor`)**:
  - Implementado selector interactivo de modalidad `Servicio` (`Todos`, `POS`, `MIPRES`) mediante `ServiceSelect` en las tarjetas de campos de datos (`FieldRow`) y de verificaciones visuales (`VisualCheckRow`).
  - Agregado `ServiceBadge` en cabeceras de tarjeta para visibilidad instantánea de campos con modalidad exclusiva.
  - Normalización e inicialización con `'TODOS'` en `addFieldsFromDispensa()`, `toggleVisualCheckOption()` y serialización en `buildPayload()`.
- **Arquitectura Limpia & Craft**: Aplicados principios de `clean-rebuild-policy` e `impeccable` para micro-diseño, contrastes accesibles y erradicación de código muerto. Validado con `tsc --noEmit` (0 errores).

## [2026-08-19] - Fix: Exclusión de Adjuntos Opcionales en Cálculo de Pendientes en InvoicesModel

### Backend / Modelos SQL Server
- **Cálculo de `EstSop` en `#Sopo`**: Se ajustó `InvoicesModel::buildOptimizedBatchSql` para evaluar únicamente adjuntos obligatorios (`AdjDisOpc = 'N'`) al calcular el estado mínimo de soporte (`Min(case when a.AdjDisOpc='N' then (case a.AdjDisEstSop when 'P' then 0 when 'C' then 10 else 5 end) else 10 end) EstSop`).
- **Impacto**: Resuelve el bucle infinito de reauditoría en clientes como `2624` que cuentan con documentos opcionales configurados (ej. `TESTIGO A RUEGO` con `AdjDisOpc = 'S'`) que permanecían en `'P'`, permitiendo que los jobs asíncronos avancen hacia facturas no auditadas.

## [2026-08-19] - Feat: Alineación SDD con Gemini 3.7 Flash y Resolución Multimodal

### Backend / Pipeline Gemini y Configuración
- **Modelo por Defecto**: Actualizado en `GeminiConfig::fromEnv()` a `gemini-3.7-flash`.
- **Inyección de `mediaResolution`**: Habilitada en `GeminiConfig::toGenerationConfig()` con valores estándar Protobuf (`MEDIA_RESOLUTION_HIGH` / `MEDIA_RESOLUTION_MEDIUM`), aplicando selectivamente a perfiles de extracción multimodal (`includeMediaResolution = true`).
- **Descripciones en Schema JSON**: Enriquecidas en `AuditFieldValueType` para `AUTH_NUMBER` y `NIT` con directivas de examen individual posicional dígito a dígito ($8 \leftrightarrow 6 \leftrightarrow 5 \leftrightarrow 0 \leftrightarrow 9$).
- **Sincronización y Pruebas**: Actualizados `.env`, `.env.example`, `AGENTS.md`, `plans/gemini-alignment-sdd.md`, `AuditFieldValueTypeTest` y `GeminiConfigTest`.

## [2026-08-13] - Fix: Corrección de Mapeo de Columna MIPRES en DispensationModel

### Backend / Modelos SQL Server
- **Alias de Columna Corregido**: En `DispensationModel::getDispensationDetails`, se corrigió la consulta SQL reemplazando `mip.DatMipEntNoEntrega` por `mip.DatMipDirNoEnt AS MipresNoEntrega`.
- **Impacto**: Resuelve la resolución de la columna MIPRES en SQL Server para la evaluación de consistencia interna (`tipoCampo = 'I'`) sin errores de ejecución de query.

## [2026-08-13] - Fix: Precisión de Extracción IA en Documentos Soporte y Orientación (OCR Gemini)

### Backend / Pipeline de Extracción IA
- **Orientación y Sentido de Lectura**: Soporte explícito en `DEFAULT_SYSTEM_PROMPT` y `buildUserPrompt()` para documentos escaneados en orientaciones no canónicas (rotados a 180° o 90°), guiando la orientación mental y lectura de izquierda a derecha.
- **Desambiguación Numérica y Temporal**: Directrices obligatorias en `ExtractionPromptBuilder` para:
  - Transcripción posicional dígito a dígito de números de identificación (cédulas, IDs, autorizaciones) con conteo estricto de longitud (evita fusionar o duplicar dígitos como `5` vs `6` vs `8`).
  - Verificación de concordancia temporal de año en fechas (ej. `2026` vs `2024`) contrastando con múltiples marcas temporales visibles (datos de atención, fechas de fórmula, pie de imprenta, firmas).
  - Ampliación de la matriz de caracteres ambiguos con pares numéricos (`6 ↔ 8 ↔ 4 ↔ 0 ↔ 9`, `5 ↔ 8 ↔ 6`, `8 ↔ B ↔ 5 ↔ 3 ↔ 6 ↔ 0`).
- **Refuerzo de Descripciones de Esquema JSON**: En `DocumentExtractionContractBuilder`, se ajustaron las descripciones para `identityDocumentNumberDescription` instruyendo la verificación cuidadosa de secuencias de dígitos `8, 6, 5` sin omisiones ni duplicaciones.
- **Suite de Pruebas Unitarias**: Creado `tests/Services/Audit/Pipeline/ExtractionPromptBuilderTest.php` con cobertura para reglas de sistema, deduplicación de prompts personalizados y user prompts multimodales.
- **Validación E2E**: El caso real `D64260800214` extrae de forma 100% determinista `DocumentoPaciente: 1115860646` y `FechaFormula: 01/08/2026` con `gemini-3.6-flash`, aprobando el documento de soporte sin falsos positivos.

## [2026-08-13] - Feature: Normalización de Abreviaciones de Meses en Fechas (sept, set, mzo, etc.)

### Backend / Normalización de Auditoría
- **Abreviaciones de Meses en Español**: Se amplió el mapeo de nombres de meses en `AuditFindingRules::parseSpanishNarrativeDate` para soportar variantes como `sept`, `set`, `setiembre`, `mzo`, `agt`, `novb`, `dicb`.
- **Compatibilidad con formatos observados**: Permite normalizar automáticamente fechas como `29-sept-2025` a su formato ISO `2025-09-29`, permitiendo un match exacto frente a valores fuente de verdad (`AuditFieldValueType::DATE`).
- **Pruebas Unitarias**: Añadidos casos de prueba exhaustivos en `Tests\Services\Audit\AuditFindingRulesNormalizationTest`.

## [2026-08-13] - Refactor: Desacoplamiento e Integridad Interna Data-Driven (Clean Rebuild)

### Backend / Pipeline de Auditoría
- **Desacoplamiento de Integridad Interna**: Se extrajo la evaluación de consistencia interna de base de datos (`NEntrega` vs `MipresNoEntrega`) fuera de `DocumentPolicyEngine` hacia la nueva clase `InternalIntegrityEvaluator`.
- **Formalización de TipoCampo='I'**: Agregado `AuditComparisonType::INTERNAL` para campos con `tipoCampo = 'I'`. `DocumentPolicyEngine` ahora filtra genéricamente sin conocer nombres de campo hardcodeados.
- **Suite de Pruebas**: Creado `tests/Services/Audit/Pipeline/InternalIntegrityEvaluatorTest.php` con cobertura 100% de casos límite, contratos de 10 claves y normalización entera.
- **Impacto Arquitectónico**: Cero referencias a nombres de campos específicos en `DocumentPolicyEngine`; cumplimiento riguroso de Clean Rebuild y Single Responsibility Principle.

## [2026-08-12] - SDD: Métricas activas de jobs asíncronos sin drift

### Especificación / Gobernanza técnica
- **SDD Nivel A**: Creada `plans/async-job-metrics-sdd.md` con el diseño determinista para sustituir `jobs_queued` y `jobs_running` por índices ZSET autocurables, unificar el alta batch en Lua y preservar el contrato de `/metrics/async`.
- **Clean rebuild**: La especificación elimina las APIs internas legacy y prohíbe el despliegue mixto, los contadores sombra, los reconciliadores periódicos y los adapters de compatibilidad.
- **Migración verificable**: Documentados drenaje, corte no rolling, preservación de históricos, pruebas con Redis 7 real, validaciones productivas y rollback completo.

## [2026-08-11] - Fix: Corrección de Métricas Fantasma y Crecimiento de Streams (Clean Rebuild)

### Backend / Pipeline Asíncrono
- **Corrección de Queue Depth**: El endpoint `/metrics/async` (ObservabilityController) ahora calcula la profundidad real sumando `XPENDING` por cada *consumer group*, en lugar de usar `XLEN` (que reportaba el histórico total de eventos procesados y generaba una métrica falsa de ~19,000 pendientes).
- **Límite OOM en Redis**: Implementado `MAXLEN ~ 100000` en todos los flujos de publicación (`AuditEventPublisher`) para evitar que los streams crezcan indefinidamente. Variable configurable vía `AUDIT_STREAM_MAXLEN`.
- **Desacoplamiento Estricto (Clean Architecture)**: Refactorización total de la definición de *Consumer Groups*. Los nombres (ej. `orchestrator`, `downloaders`, etc.) fueron extraídos de 7 *workers* distintos (magic strings) y del Controlador, y centralizados como constantes `GROUP_*` en `AuditEventPublisher`, protegiendo al sistema ante futuros cambios y cumpliendo rigurosamente la directriz de arquitectura limpia de la política `/clean-rebuild-policy`.
- **Limpieza de Drifts (Jobs Running)**: Se eliminó código temporal y de un solo uso. La corrección del drift de métricas acumulativas en `telemetry:async_metrics` se documentó como un comando SSH de ejecución única en el entorno de producción (`HSET jobs_queued 0 jobs_running 0`).

## [2026-08-11] - Zero-Drift .env Automation y Clean Rebuild

### Infraestructura CI/CD
- **Sincronización de Entorno Producción (Zero-Drift)**:
  - `deploy-production.yml`: Eliminados más de 200 líneas de mapeo manual de variables de entorno (bloques de validación y `write_env_var` repetitivos).
  - El workflow de despliegue ahora itera dinámicamente sobre `.env.example` usando `jq` como fuente única de verdad, inyectando valores desde los contextos `secrets` y `vars` de GitHub Environment. Si no existe, aplica el default de `.env.example`.
  - Agregadas comprobaciones de invariantes de producción post-generación (ej. validación obligatoria de credenciales y `APP_ENV=production`).
  - Agregado soporte automatizado en la verificación de `ci.yml` para analizar estáticamente el código PHP, garantizando que todo llamado a variable de entorno esté declarado en `.env.example` previniendo drift de contratos.
  - Creado `scripts/install-hooks.sh` para interceptar modificaciones en `.env.example` en etapa `pre-push` y obligar la actualización remota de variables.

### Bugfixes
- **Pipeline CI/CD**: Añadido `AUDIT_BATCH_CRON_LIMIT` al workflow de despliegue para asegurar su inyección en el `.env` de producción (ahora manejado dinámicamente).
- **Sincronización Env**: Añadido `export MSYS_NO_PATHCONV=1` en `sync-github-production-env.sh` para prevenir la corrupción de rutas absolutas Unix (`/var/...`) al interactuar con binarios nativos de Windows (`gh.exe`) desde Git Bash.
### Infraestructura CI/CD
- **Limpieza Radical (Clean Rebuild)**: Eliminados triggers fantasma en `.github/workflows/` y removidas ramas remotas abandonadas.
- **Docusaurus**: Eliminados componentes boilerplate de Docusaurus (`blog/`, `intro.mdx`, `.svg`s sin uso, y scripts muertos en `package.json`).
- **Actualización Node.js**: Migrado el build de frontend y docs a Node 22 (LTS) en Dockerfiles y workflows.
- **Despliegue y Nginx**: Reestructurado `.dockerignore`, añadido health check específico para Docusaurus y agregado `AUDFACT_DOCS_IMAGE` a `.env` de despliegue.
- **Sincronización Nginx**: Replicados los bloques de telemetría (SSE `flow-stream`) y enrutamiento MCP desde `nginx.conf` a `nginx-ha.conf.template` asegurando paridad producción-desarrollo.
## [2026-08-08] - Auditoría de Resiliencia del Pipeline y Corrección Documental

### Verificación contra Código Fuente
- **Auditoría de afirmaciones**: Verificación exhaustiva de 7 claims sobre la resiliencia del pipeline de auditoría contra el código fuente real.
- **BUG identificado**: El CLI `bin/schedule-daily-batches.php` tiene un tope hardcodeado de `--limit` en 100 (`min(100, N)` en línea 44) que impide procesar más de 100 facturas por cliente por ejecución.
- **Hallazgo Redis**: Redis usa persistencia RDB (`--save 60 1000`), NO AOF como afirmaba la documentación previa. Existe una ventana teórica de pérdida de hasta 60 segundos.
- **Confirmados**: Pending reclaim (`xAutoClaim`), Circuit Breaker Gemini, Dead Letter Queue, Extraction Cache (triple hash key), PDO fresco por operación (`SqlServerConnectionExecutor` con backoff 1/5/30s), separación SQL/decisiones documentales.

### Corrección de BUG: Límite hardcodeado en CLI
- **BUG corregido**: Eliminado el tope hardcodeado de `min(100, N)` en `bin/schedule-daily-batches.php` línea 44. El límite ahora es configurable vía `AUDIT_BATCH_CRON_LIMIT` (default: 5000) sin restricción artificial.
- **Nueva variable de entorno**: `AUDIT_BATCH_CRON_LIMIT` — controla el límite por cliente para el CLI cron. Agregada a `.env.example`.

## [2026-08-06] - Fix: Resolución de producto cartesiano en adjuntos (Clean Code / UI)

### Backend & Frontend / UI
- **Resolución de llaves físicas vs lógicas**:
  - `AttachmentsModel.php`: Reemplazado el `LEFT JOIN` inconsistente (`NitMedDocId = AdjDisId`) por una llave compuesta robusta (`NitMedDocCod` + `AdjDisNom`) que evita el producto cartesiano cuando múltiples archivos físicos mapean al mismo documento lógico en Discolnet.
  - Se agregó la exposición explícita de `a.AdjDisId AS [id_adjunto_fisico]` para aislar la identidad física de la descarga.
- **Frontend / React Key Fix**:
  - Actualizado el esquema de dominio (`domain.ts`) para reconocer `id_adjunto_fisico`.
  - `attachment-list.tsx`: Resuelto el error de React `Encountered two children with the same key` usando el ID físico en lugar del ID de catálogo.
  - `audit-result-detail-modal.tsx`: Refactorizado para pasar el ID correcto al panel del visor y solicitar el preview preciso, alineando el contrato visual con el contrato interno del pipeline de auditoría.
- **Gobernanza**: Actualizada la matriz documental y la skill de SQL (`audfact-sqlsrv-models`).

## [2026-08-05] - Sincronización de Documentación y Refactorización SDD

### Backend & Pipeline IA
- **Clean Architecture en Extracción Documental**: Reestructuración de `DocumentExtractionWorker` en un orquestador delgado con responsabilidades segregadas.
- **Nuevos Servicios**: Implementación de `ExtractionCacheManager`, `ExtractionPromptBuilder` y `GeminiResponseParser`.
- **Fechas**: Soporte en `normalizeDateToIso` para formatos ISO 8601 con zona horaria (ej. `T08:51:04.000-05:00`), con 5 tests nuevos en `AuditFindingRulesNormalizationTest.php`.
- **Gobernanza documental**: Actualización de la skill `audfact-audit-gemini/SKILL.md` con las nuevas clases del pipeline según la Matriz de Impacto en Skills.
- **Merge y Despliegue**: Unificación de la rama dev con 525 archivos modificados.

## [2026-08-04] - SDD v3: Resiliencia en Extracción Documental

### Backend & Pipeline IA
- **Extracción de Documentos (SDD v3)**:
  - `DocumentExtractionWorker.php`: Implementada política de recuperación en 3 fases (`FUNCTION_RECOVERY_POLICY`) para mitigar la omisión de funciones en respuestas de Gemini (Fase 1: Happy Path, Fase 2: Retry Selectivo, Fase 3: Fallback Determinista Semántico).
  - Añadida telemetría Redis (`telemetry:async_metrics`) mediante `hIncrBy` para monitorear intentos de extracción, hits en Fase 2 y hits en Fase 3 por tipo de documento, proveyendo observabilidad sobre el comportamiento interno del LLM.

## [2026-08-03] - Issue #27: reconciliación documental física 1:1

### Backend & Pipeline IA
- `AuditDataService` usa una consulta física interna sin filtrar opcionalidad; el endpoint público de adjuntos conserva sus campos históricos y el frontend mantiene ese contrato.
- Se reconstruyó `DocumentAttachmentMatcher` como servicio puro con una única API `matchAll()`, tres pasadas deterministas (nombre exacto, ID corroborado, alias único) y asignación global uno-a-uno por `attachment_id`.
- `DocumentAttachmentMatchResult` es readonly y rechaza IDs lógicos o físicos duplicados. `DocumentMappingRejectionReason` separa las cuatro causas de mapping de la taxonomía de contenido.
- `DocumentAuditOrchestrator` registra matches con trazabilidad lógica/física. Missing, ambiguous, no content y reused se registran como rechazados y publican `document_rejected` de categoría `DOCUMENT_MAPPING` sin descarga ni Gemini.
- `RulesEvaluationWorker` transforma esos rechazos en hallazgos `MAP`, severidad alta, resultado `RECHAZADO` y tipo `integrity`; `AuditPersistenceWorker` valida nuevamente el contrato antes de SQL.
- `DocumentDuplicationEvaluator` solo genera `DUP` cuando un mismo hash pertenece a `attachment_id` físicos distintos; estados repetidos del mismo adjunto no inflan hallazgos.
- Cobertura añadida para el caso 2624, matcher/DTO, orquestación, Redis, policy, persistencia, modelo físico, API interna y deduplicación. Suite completa: 407 tests, 1431 aserciones, 1 integración opt-in omitida y 0 fallos. TypeScript `tsc --noEmit` también finaliza sin errores.

### Gobernanza y alineación de skills
- Reconciliados los 20 directorios reales de `.agent/skills` con `CATALOG.md`, `catalog.json`, aliases, bundles y `validation-baseline.json` v2. La entrada inexistente `ui-ux-pro-max` fue retirada del catálogo local y se incorporó `write-sdd-spec`.
- Añadido `.agent/skills/_shared/scripts/validate-skills.mjs`, validador Node sin dependencias externas para impedir drift entre directorios, catálogo, baseline, aliases, bundles, frontmatter, metadatos y referencias locales.
- Normalizados los 20 metadatos `agents/openai.yaml`: nodo `interface`, prompts con token `$skill-name` y descripciones de 25–64 caracteres. Se agregó el `name` faltante al frontmatter de `audfact-docs-sync`.
- Corregidas todas las rutas ejecutables de Impeccable desde `.gemini/skills/...` hacia la ubicación real `.agent/skills/...`; el loader fue ejecutado correctamente desde la ruta corregida.
- Sincronizados conteos y contratos verificables: 29 rutas, 12 controladores, 8 modelos, 47 servicios PHP (46 bajo `app/Services/Audit`) y 47 archivos PHP de prueba. El modelo Gemini por defecto documentado quedó alineado con `GeminiConfig` y `.env.example` en `gemini-3.5-flash`.
- Actualizados `AGENTS.md`, `README.md`, `plans/overview.md` y `plans/testing-strategy.md` para reflejar las skills, endpoints y conteos actuales.
- El contrato de `document_rejected` quedó segregado por categoría y productor: mapping en el orquestador, contenido en el extractor. La revisión de la tool MCP `GetDispensation` permanece fuera del alcance de Issue #27.

### Nueva skill PHPUnit Test Architect
- Creada `.agent/skills/phpunit-test-architect` con flujo operativo, contrato de diseño PHPUnit 10+, contrato estricto de salida y ocho casos de evaluación. La skill produce únicamente suites unitarias como especificación ejecutable y nunca código de producción.
- Registrada como la skill 21 en `CATALOG.md`, `catalog.json`, aliases y `validation-baseline.json` v3; añadido el bundle `audfact-testing` para combinar diseño de pruebas y sincronización documental.
- Sincronizados `AGENTS.md` y `plans/testing-strategy.md` con sus triggers, alcance, reglas AAA, dobles de prueba e integración con las skills funcionales del repositorio.

### Convenciones AudFact para PHPUnit Test Architect
- Añadida `references/audfact-project-conventions.md` con la estructura real de directorios, mapeo PSR-4, ausencia comprobada de una clase base propia de tests, clases base productivas, resolución manual de dependencias, contrato `HttpResponseException` y clasificación dominio/aplicación/infraestructura.
- Extendidos los casos de evaluación de 8 a 12 para cubrir controladores, modelos SQL Server, namespaces canónicos y dependencias concretas sin interfaces; actualizado `validation-baseline.json` a v4.
- Corregido drift en `audfact-project-overview` y `audfact-audit-gemini`: el runtime no declara `AuditDataServiceInterface` ni `AttachmentDownloadServiceInterface`; ambos servicios son clases concretas con inyección opcional y defaults de producción.

## [2026-07-31] - Refactor: Resolución Determinística de Adjuntos Físicos, Mapeo Lógico-Físico y Resiliencia en Extracción

### Backend & Pipeline IA
- **Resolución Determinística de Mapeo (Issue #27 / Clean Code)**:
  - `DocumentAttachmentMatcher.php`: Implementado servicio determinístico en 3 fases (`EXACT_NAME` -> `CORROBORATED_ID` -> `UNIQUE_ALIAS`), lanzando `DOCUMENT_ATTACHMENT_AMBIGUOUS` en caso de colisión.
  - `DocumentAuditOrchestrator.php`: Adaptado para usar `DocumentAttachmentMatcher` y pasar `doc_id` y `attachment_id` en rejections sintéticas y `documentState`.
  - `DocumentPolicyEngine.php` & `RulesEvaluationWorker.php`: Expuesta la tupla `(doc_id, attachment_id)` dentro de cada objeto `document_decision` en las respuestas REST y payloads guardados.
  - `AuditDataService.php`: Corregido llamado a `getPhysicalAttachmentsByDisDetNro()` resolviendo llamadas a métodos legacy no existentes en la consulta de adjuntos físicos.
  - `DocumentExtractionWorker.php`: Añadido fallback defensivo para `quality_notes` cuando Gemini 3.6 Flash devuelve una función `assess_document_quality` parcial o sin el parámetro opcional, evitando caídas inesperadas y retención de eventos en la cola.
- **Acceso a Datos**:
  - `AttachmentsModel.php` & `AttachmentsController.php`: Actualizados para utilizar la vista determinística física de SQL Server (`getPhysicalAttachmentsByDisDetNro`) eliminando emulaciones del modelo anterior.

### Frontend (Next.js)
- **Contrato de Datos**:
  - `domain.ts`: Actualizados esquemas Zod (`AttachmentSchema` y `AuditDocumentDecisionSchema`) para validar `attachment_id`, `physical_document_name`, `storage_type`, `physical_catalog_id`, `doc_id`, `rejection_class` y `rejection_reason`.
  - `attachment-list.tsx` & `attachment-viewer-panel.tsx`: Mapeados los nuevos nombres de propiedades manteniendo intacta la maquetación visual previa.

### DOCS-SYNC / Gobernanza Técnica
- Suite completa de pruebas unitarias (`phpunit.bat`) ejecutada al 100% (389/389 pasados).
- Verificación end-to-end operativa en lote (`POST /audit/async` - Job `9eefdd76-910e-4a4a-b3b5-7698b4fece98`) con 5/5 auditorías procesadas exitosamente.
- Reconstrucción de imágenes Docker verificada en container runtime.

## [2026-07-30] - Implementacion preventiva: Resiliencia SQL/PDO y falsos rechazos

- Se implemento en `staging` un ejecutor SQL por operacion con PDO fresco, modos `READ`, `IDEMPOTENT_WRITE` y `NON_REPLAYABLE_WRITE`, y reintentos acotados con pausas de 1/5/30 segundos. `HYT00` solo se reintenta durante apertura; errores de statement, deadlocks y escrituras no reproducibles no se repiten automaticamente.
- Los modelos dejaron de retener PDO de `db2` o `default`. La transaccion idempotente de persistencia dual puede reconstruirse completa tras una desconexion y conserva la excepcion primaria aunque falle el rollback.
- La descarga BLOB del pipeline materializa bytes y exige igualdad con `DATALENGTH`. Fallos SQL, Drive, adjunto ausente, vacio o transferencia parcial son tecnicos: no publican `document_rejected` ni generan hallazgos de integridad.
- `DocumentExtractionWorker` es el unico productor permitido de `document_rejected`; policy exige clase `document_content`, origen y razon de una allowlist cerrada. Persistencia aplica una segunda barrera que rechaza payloads contaminados con `DOWNLOAD_ERROR`.
- El agotamiento SQL termina el evento en DLQ y hace ACK en la misma entrega, liberando el turno del job sin esperar los 600 segundos de `XAUTOCLAIM`.
- Se preservaron la persistencia dual transaccional y `updateFinalTimings()` por contrato de dominio. El saneamiento historico permanece separado en `plans/sdd-sql-incident-remediation.md`.
- La prueba operativa detecto y corrigio un contador de observabilidad: `BatchJobStore` usaba el estado anterior de cada auditoria para transicionar metricas del job. Ahora usa `job.status`, evitando falsos `jobs_running` tras completar lotes multi-auditoria.
- Verificacion automatizada: 389 tests, 1332 assertions, 1 integracion opt-in omitida; lint correcto en 136 archivos. Se sincronizaron README, arquitectura, flujos, estrategia de pruebas y skills afectadas.
- Validacion operativa local en dos rondas de tres jobs simultaneos: 15/15 auditorias persistidas, cero fallos de job, cero DLQ y cero retries. `sql_persist_ms`: min 2283, promedio 2423, p50 2369 y p95/max 3045 ms. La inyeccion ODBC y la comparacion relativa contra baseline siguen siendo gates separados antes de produccion.

## [2026-07-29] - Refactor: Clean Code en Reglas de Auditoría y Tests

### Persistencia concurrente / Clean Rebuild

- **Eliminación del head-of-line blocking global**:
  - Se eliminó `AuditAggregationWorker` y el rol `aggregator`; no se conserva adaptador ni ruta legacy.
  - `AuditPersistenceQueue` implementa scheduling idempotente con Redis/Lua: mantiene una sola persistencia activa por job y permite que jobs distintos progresen en paralelo.
  - `worker-persistence` se configura con `AUDIT_WORKER_PERSISTENCE_REPLICAS=3`; `AUDIT_PERSISTENCE_QUEUE_TTL` controla la retención de turnos, pendientes y deduplicación.
- **Persistencia de dominio preservada y optimizada**:
  - `AuditResultPersistenceModel` mantiene las dos escrituras exigidas por negocio: reporte de hallazgos sobre adjuntos y trazabilidad completa de la auditoría.
  - El resumen en `AudDispEst`, los resultados documentales en `AdjuntosDispensacion` y la marca en `DispensacionDetalleServicio` se confirman dentro de una sola transacción.
  - El upsert usa `UPDATE WITH (UPDLOCK, SERIALIZABLE)` + `INSERT` condicional, elimina el read-before-write y sustituye los updates N+1 por una actualización set-based.
  - `AuditStatusModel` queda dedicado exclusivamente a lectura.
- **Resiliencia y observabilidad**:
  - Los fallos SQL se reintentan antes de DLQ y el turno se libera únicamente al completar o agotar definitivamente el evento.
  - `/metrics/async` incluye la profundidad del stream de persistencia y corrige el manejo de respuesta que ocultaba métricas reales con ceros.
  - La etiqueta de telemetría `aggregation` se conserva temporalmente solo como contrato del DAG frontend; el runtime se denomina `persistence`.
- **Cobertura y configuración**:
  - Se agregaron pruebas unitarias del scheduler, worker, modelo SQL y observabilidad, más una integración opt-in contra Redis real.
  - Se sincronizaron Compose, workflow de producción, `.env.example`, documentación, diagramas y skills. No se realizó despliegue a producción como parte de este cambio.

### Hotfix / OCR & Dispensation

- **Regresión en CodigoProducto (Autorización)**:
  - **DocumentExtractionWorker**: Restaurado el prompt estricto del motor OCR (`Extrae el texto **exactamente**...` y `Si un carácter sigue siendo ambiguo...`). Esto previene alucinaciones en modelos de menor tamaño (Gemini "Low") al lidiar con ambigüedades como la `D` interpretada como `0` en códigos alfanuméricos.
  - **DispensationModel**: Implementado truncado de sufijos en `Codigo_aut` (`LEFT(Codigo_aut, CHARINDEX('-', Codigo_aut + '-') - 1) AS CodigoProducto`). Esto alinea el código de producto del registro maestro con los códigos impresos en los soportes físicos al descartar sufijos condicionales en la base de datos (e.g., `MD015582-X` → `MD015582`).

### IA Pipeline / Clean Rebuild

- **Estandarización de reglas de auditoría y pruebas**:
  - Alineación de constantes (`NIT`, `AUTH_NUMBER`) en `AuditFieldValueType.php` para mejor legibilidad.
  - Refactorización de lógicas condicionales (ternarios) en `normalizeNit` dentro de `AuditFindingRules.php`.
  - Adición de comentarios de intención describiendo ramas lógicas de inferencia semántica (`MONEY`, `QUANTITY`) en `AuditFindingRules.php`.
  - Limpieza de espaciados vacíos superfluos en pipeline IA.
  - Implementación de separadores de sección en `AuditFindingRulesNormalizationTest.php` mejorando la estructuración de la suite de testing.
- **DOCS-SYNC / Gobernanza Técnica**:
  - **AGENTS.md**: Incorporada sección formal **Business Domain Gate (Global)** obligando la revisión del contexto de negocio antes de modificar el pipeline o modelos de dominio.
  - **BUSINESS.md**: Reforzada identificación del servicio MIPRES mediante el **número de prescripción de 20 dígitos** como criterio primario. Corregido alias de Validador de Derechos (`VDD`) y documentado Golden Case MIPRES (`Q30260100253`) para el cliente `2624`.

## [2026-07-28] - Feature: Orquestación inteligente de autorizaciones ('SinAutorizacion'), fallback de glosas y normalización numérica en campos texto (0 == .00)

### IA Pipeline / Clean Rebuild / SQL Server

- **Normalización numérica en campos de texto (0 == .00)**:
  - `AuditFindingRules::normalizeForComparison` normaliza automáticamente valores escalares puramente numéricos (`0`, `.00`, `0.00`, `1,500.00`) incluso cuando el campo en `audit-config` está configurado con `tipoDato: text` (`TEXT`), resolviendo falsos positivos en campos monetarios o saldos cobrados (`VlrCobrado`).
  - Verificado con test unitario en `AuditFindingRulesNormalizationTest`.

- **Exclusión determinística de IA**:
  - `DocumentAuditOrchestrator.php` ahora evalúa el campo calculado `Autorizacion` proveniente de la consulta enriquecida en `DispensationModel` con `vw_discolnet_dispensas`.
  - Si el contrato indica explícitamente `ConDisRefSinAut = 'S'` (estado `'N'`), el documento de autorización se elimina de la configuración _antes_ de la petición a Gemini, ahorrando el 100% de procesamiento y tokens (0 alucinaciones).
- **Inyección sintética de hallazgos**:
  - Si la dispensación requiere autorización pero la farmacia no la adjuntó (estado `'R'`), el orquestador inyecta una decisión sintética determinística de rechazo (código catálogo `AUT`) sin encolar un documento fantasma.
  - `RulesEvaluationWorker.php` adaptado mediante _clean merge_ para absorber estas decisiones sintéticas de forma nativa.
- **Mecanismo de Fallback para Decisiones Huérfanas**:
  - `AuditStatusModel.php`: Las glosas inyectadas de forma sintética (cuyo documento físico y `AdjDisId` no existen) ahora se asocian de forma automática y controlada al adjunto físico principal (`DISPENSA`).
  - Verificado de manera E2E en la tabla `AdjuntosDispensacion` mediante un query manual en SQL Server.
- **DOCS-SYNC**: Protocolo completado, changelog actualizado y skills revalidadas.

## [2026-07-25] - Docs: Optimización y actualización de README.md

### Documentación / Configuración

- **Limpieza de métricas frágiles**: Se eliminaron los conteos fijos (número de controladores, modelos, tests) del `README.md` que generan fricción de mantenimiento.
- **Documentación de Gemini 3.6**: Se actualizó la descripción del stack y del pipeline IA para reflejar el soporte nativo al _Thinking Mode_ de Gemini (`GEMINI_EXTRACTION_THINKING_LEVEL`), demostrando la madurez de la orquestación actual.
- Correcciones menores de ortografía y formato en la tabla de tecnologías.

## [2026-07-24] - Fix: Corrección de estado terminal (ámbar) en nodos del DAG y UI

### Frontend & Pipeline Telemetry

- **RulesEvaluationWorker**: Modificado para emitir eventos de telemetría de estado `rejected` en lugar de `completed` cuando un documento falla validaciones de reglas, permitiendo distinguir un éxito de un hallazgo funcional para la interfaz.
- **AuditAggregationWorker**: Refactorizado a `match` expression (PHP 8) para simplificar la delegación de estado de políticas en la agregación de resultados.
- **Frontend DAG Store (`use-audit-flow-store.ts`)**: Actualizado para procesar los eventos de telemetría `rejected`, agregando contadores granulares por nodo. Ajustada la precedencia visual del nodo (fallo crítico en rojo prevalece sobre rechazo funcional en ámbar, que prevalece sobre éxito).
- **DAG Builder**: Se corrigió el FQCN de `RulesEvaluationWorker` a `policy` en el mapa objetivo para mantener consistencia. Además, se normalizaron las etiquetas (labels) incluyendo tildes ("Orquestación", "Extracción", etc.).
- **Inspector UI (`node-inspector.tsx`)**: Estabilizado el grid de métricas con 4 columnas fijas (Éxitos, Fallos, Revisión, Total) para prevenir saltos visuales durante la renderización en vivo.
- **DOCS-SYNC**: Actualizado el changelog y revisada la conformidad con las skills.

## [2026-07-24] - Fix: Resiliencia de extracción ante PDFs vacíos (Clean Rebuild)

### IA Pipeline / Clean Rebuild / Arquitectura

- **Interceptación de HTTP 400 en Gemini**:
  - `GeminiGateway.php`: Excluye los errores 400 (como `The document has no pages`) del Circuit Breaker. Estos errores de contenido no indican una falla de infraestructura o indisponibilidad de la API, previniendo cierres espurios del circuito y bloqueos masivos.
  - `DocumentExtractionWorker.php`: Se envuelve la resolución de extracción para capturar `RuntimeException(400)`. Si corresponde a un error de contenido, se marca el documento explícitamente como `document_rejected` (motivo: `EMPTY_PDF_NO_PAGES` o `GEMINI_DECODE_FAILURE`) y se emite la telemetría correspondiente sin crashear el worker.
  - Esto desbloquea el flujo de auditoría permitiendo que los otros documentos del lote terminen normalmente e impidiendo que estos casos caigan infinitamente en Dead Letter Queue.
- **DOCS-SYNC**:
  - Validada la arquitectura bajo la `clean-rebuild-policy`.
  - Agregadas y corridas nuevas pruebas unitarias en `DocumentExtractionWorkerTest` mockeando el Gateway y confirmando el rechazo suave y el manejo 500.

## [2026-07-24] - Feature: Configuración de FactorConv por cliente y refactor de clean code

### IA Pipeline / Arquitectura / Clean Rebuild

- **Configuración de cliente dinámica**:
  - `AuditConfigModel.php`: Agregado soporte para persistir el flag `FactorConv` en la tabla `AudDisp` usando una instrucción `MERGE` limpia y agregando el campo al payload de `getConfig`.
  - `AuditConfigController.php`: Ahora expone y recibe `factorConv` en el JSON para el guardado.
- **Tolerancia por factor de empaque (`DocumentPolicyEngine.php`)**:
  - La lógica de tolerancia (banda simétrica) ahora se activa dinámicamente mediante el flag `usa_factor_conv` inyectado por el `DocumentAuditOrchestrator` desde la configuración.
  - El modo estricto (`Auth >= Fact`) permanece como default (OFF).
- **Clean Rebuild Policy**:
  - Refactorizado el engine `evaluateBusinessField` separando la fórmula compleja en un método semántico `isQuantityWithinTolerance` e integrando un ternario limpio, mejorando la legibilidad e intención del código.
- **DOCS-SYNC**:
  - Actualizado el payload en `plans/api-endpoints.md`.
  - Verificada la trazabilidad 1:1 en el plan de implementación.

## [2026-07-23] - Feature: Observabilidad E2E, Validaciones Preventivas y Soporte Next 15

### IA Pipeline / Observability / Frontend / Clean Rebuild

- **Métricas y Telemetría Async**:
  - `ObservabilityController::asyncMetrics` ahora desglosa la profundidad de las 4 colas del pipeline de Redis (`audit.inbox`, `audit.documents`, `audit.results`, `audit.batch.inbox`) en el nuevo campo `streamDepths`.
  - Fix: Corregido el paso de la key de telemetría a Lua scripts en `BatchJobStore` (`keys[2]`), eliminando la creación de hash sin prefijo `audfact:`.
- **Health Checks & Resiliencia**:
  - `HealthController` refactorizado. Nuevo validador ping explícito de DB2 (`database_read`) y Redis (`RedisClient::isAvailable()`), determinando caída granular del sistema.
  - Reemplazado `uptime_seconds` engañoso por `request_duration_ms`.
  - Actualizado proxy frontend `/api/health` para validar contra el endpoint interno de nginx (`INTERNAL_API_URL`).
- **Estados Semánticos Terminales**:
  - Identidad de estado `completed_with_errors` añadida a lo largo del stack completo (Zustand store, schemas, React UI), previniendo el ocultamiento de problemas parciales en procesamiento de lotes.
- **Validación de Corrupción Temprana**:
  - `DocumentIntegrityValidator` ahora evalúa firmas corruptas en runtime mediante heurística regex `EMPTY_PDF_NO_PAGES`. Previene timeouts e invocaciones a Gemini cuando los PDFs llegan corruptos por el legacy system.
- **Frontend Ops**:
  - Migración a ESLint Flat Config (`eslint.config.mjs`) estandarizando validaciones bajo Next.js 15.
- **DOCS-SYNC**: Validada la arquitectura bajo la `clean-rebuild-policy` y completada revisión de drift (0% de desvío de schemas).

## [2026-07-23] - Refactor: Universalización de Tolerancia de Empaque (Clean Rebuild)

### IA Pipeline / Arquitectura / Clean Rebuild

- **Factor de Conversión Universal**:
  - `DocumentPolicyEngine.php`: Eliminado el hardcode (acoplamiento a cliente `2426`) en el método `evaluateBusinessField`. La tolerancia por tamaño de empaque comercial (`FactorConv`) es ahora una regla universal y agnóstica para todo el ecosistema de dispensación.
  - Se modificó la regla matemática del motor de políticas a `$docNumber > ($fdvNumber - $factorConv) && $docNumber <= $fdvNumber`.
  - Esta fórmula estricta obliga a la farmacia a entregar siempre el tratamiento completo (permitiendo redondear hacia arriba exacto según el empaque indivisible) y penaliza/glosa explícitamente las entregas parciales o cantidades injustificadas.
- **Modelos**:
  - `DispensationModel.php`: Añadido el campo `FactorConv` al query base (`ITEM_FIELDS`) para proveer el tamaño del empaque a la evaluación.
- **DOCS-SYNC**: Refactorizado bajo la política estricta de `clean-rebuild-policy`, eliminando deuda técnica y aplicando el Principio Abierto/Cerrado (OCP) sin añadir dependencias en la base de datos (Zero-DB schema drift).

## [2026-07-14] - Ops: DB2_HOST de produccion actualizado

### Produccion / GitHub Actions

- **Cambio operativo DB2**:
  - Actualizada la documentacion operativa de `audfact-production-ops` para reflejar que `DB2_HOST` de produccion cambio de `<PROD_DB2_HOST_OLD>` a `<PROD_DB2_HOST_NEW>`.
  - El fallo observado en los runners de GitHub Actions (`SQL preflight db2 failed ... HYT00`) se asocia al host anterior de lectura.
  - Recuperacion temporal aplicada por SSH en `/home/admon/audfact-prod/.env` y stack productivo levantado con `docker compose --profile frontend up -d --no-build --remove-orphans`.
  - Correccion permanente aplicada con GitHub CLI: `DB2_HOST=<PROD_DB2_HOST_NEW>` y `DB_HOST=<PROD_DB_HOST>` quedaron como GitHub Variables limpias del Environment `production`.
  - Verificados por nombre los GitHub Secrets productivos requeridos (`DB_USER`, `DB_PASS`, `DB2_USER`, `DB2_PASS`, `GEMINI_API_KEY`, `MCP_WEBHOOK_SECRET`) sin exponer valores.

## [2026-07-08] - Fix: Clean Rebuild Pipeline y Compose Unico

### IA Pipeline / Runtime / Docs

- **Fail-fast Redis en orquestacion documental**:
  - `DocumentAuditOrchestrator` ahora valida los booleanos de `patchAudit`, `setAuditDocumentsTotal` y `registerDocument`; si Redis rechaza una escritura, no publica eventos descendentes.
  - Eventos `audit_created` estructuralmente invalidos usan `InvalidArgumentException`; validaciones insalvables de datos (`FDV` vacia, audit-config ausente/inactiva) usan `DomainException`.
- **Rollback batch no destructivo tras publicacion**:
  - `AuditBatchOrchestrator` conserva estado/reservas si ya publico al menos un evento del batch, evitando borrar auditorias que ya entraron al pipeline.
  - `sealJob` ahora se valida explicitamente antes de publicar `batch_created`.
- **responseIA controlado por entorno**:
  - `ResponseIADiskStore` se mantiene para desarrollo, configurable por `AUDIT_RESPONSE_IA_ENABLED` y `AUDIT_RESPONSE_IA_DIR`.
  - Produccion tiene hard-deny por `APP_ENV=production`; `docker-compose.yml` ya no monta `./responseIA`.
- **Automatización de Entornos (GitOps/DevOps)**:
  - `.env.example` promovido como único _Single Source of Truth_ para el esquema de configuración.
  - Refactorizado `scripts/sync-github-production-env.sh` incorporando generador determinista (`--generate-env [development|production]`).
  - Inyección automática de invariantes arquitectónicos (`APP_ENV=production`, `INTERNAL_API_URL=http://nginx`) y copias de seguridad de `.env`.
  - Actualizado `.gitignore` para omitir variables productivas derivadas (`.env.production`, `*.bak`).
- **Compose unico y guardrails**:
  - `docker-compose.yml` queda como fuente unica de runtime local/produccion con `worker-downloader` incluido.
  - CI falla si reaparece `docker-compose.prod.yml` o si los servicios `worker-*` no coinciden con `bin/audit-worker.php`.
  - Deploy productivo escribe explicitamente `AUDIT_WORKER_DOWNLOADER_REPLICAS` y `AUDIT_RESPONSE_IA_*`.
- **Validacion**: Agregadas pruebas unitarias para fallos Redis en orquestacion, rollback batch post-publicacion, errores de dominio y persistencia `responseIA` por entorno.

## [2026-07-07] - Fix: Detalles de Telemetría en DAG de Lotes

### Frontend / Observability

- **Zustand `useAuditFlowStore`**:
  - Corregida la acumulación de `details` en modo lote (`mode === "job"`), donde eventos de documentos distintos podían mezclar `gemini_duration_ms`, `reason` y `error_class` en el mismo nodo agregado.
  - En modo lote, `details` ahora representa el snapshot de metadata del último evento recibido para el nodo; el merge acumulativo se conserva únicamente para auditoría individual.
- **Validación**: `npm.cmd run typecheck` ejecutado correctamente. `npm.cmd run lint` queda bloqueado por el asistente interactivo de configuración de ESLint del proyecto.

## [2026-07-07] - Refactor: Desacoplamiento de Descarga de Adjuntos (Clean Rebuild)

### IA Pipeline / Clean Rebuild / Architecture

- **Nuevo Worker `AttachmentDownloadWorker`**:
  - Extraída la responsabilidad de descarga de blobs desde Google Drive / Base de Datos que anteriormente residía en `DocumentExtractionWorker`.
  - El nuevo worker consume el evento `document_registered`, descarga el adjunto y lo guarda temporalmente en Redis (blob binario).
  - Publica el evento `document_downloaded` con `blob_reference_key` y `document_hash`; la key lógica del BLOB temporal usa `audit:blob:*` y `RedisClient` aplica `REDIS_PREFIX`.
- **Refactor `DocumentExtractionWorker`**:
  - Ya no depende de `AttachmentDownloadService` ni maneja accesos directos al modelo de datos para descargar.
  - Ahora consume `document_downloaded`, carga el binario desde Redis usando `blob_reference_key` y lo envía a Gemini.
  - Los tests unitarios prueban este comportamiento mockeando las llamadas a Redis (`blob_reference_key`).
- **Pipeline Event-Driven Actualizado**:
  - `audit_created` -> `document_registered` -> `document_downloaded` -> `document_extracted` -> `document_normalized` -> `rules_evaluated` -> `audit_completed`
- **Operaciones Docker**:
  - Añadido `worker-downloader` a la topología local de `docker-compose.yml` con 8 réplicas por defecto (`AUDIT_WORKER_DOWNLOADER_REPLICAS`).
  - Sincronizada la documentación (`README.md`, `AGENTS.md`, `architecture.md`, `docker-operations.md`).

## [2026-07-06] - Fix: Re-auditoría e Idempotencia Estricta de Lotes (Clean Rebuild)

### IA Pipeline / Clean Rebuild / API

- **Re-auditoría de documentos corregidos**:
  - Eliminada la validación redundante `isAuditAlreadyPersisted` de `AuditBatchOrchestrator`, desvinculando la tabla de resultados (`AudDispEst`) de la cola de procesamiento. El orquestador ahora confía en la consulta SQL pura (`where s.EstSop = 0`), permitiendo que adjuntos devueltos manualmente al estado 'Pendiente' sean re-auditados.
  - Se removió la dependencia estructural de `AuditStatusModel` en el orquestador asíncrono, avanzando en la política de cero acoplamiento innecesario.
- **Idempotencia Estricta Fail-Fast**:
  - `AuditController::async()` ya no autogenera un UUID si la cabecera `X-Idempotency-Key` está ausente. En su lugar, lanza un error HTTP 400.
  - Previene que doble clicks en la UI provoquen la generación en cascada de lotes paralelos.
- **Implementación Frontend**:
  - `audit-batch-console.tsx` y `audfact.ts` actualizados para inyectar `X-Idempotency-Key` generado mediante la librería `uuid`.
  - El UUID se enlaza al estado `pendingValues`, garantizando que acciones de reintento utilicen exactamente el mismo key.
  - Refactorización **Clean-Rebuild** en el frontend:
    - Extracción de tipo `BatchPayload` en `audit-batch-console.tsx` eliminando redundancia inline.
    - Separación de responsabilidad en `audit-batch-console.tsx` moviendo el transporte del header (`idempotencyKey`) a un `useRef` dedicado, limpiando el payload de dominio.
    - Eliminación del código muerto y redundante en `job-detail-client.tsx` (div wrapper innecesario) y `node-inspector.tsx`.
    - Eliminación de firma opcional permisiva en `audfact.ts`, forzando en compilación la inclusión de la cabecera `idempotencyKey` para alinearse estrictamente al backend (HTTP 400).
- **DOCS-SYNC**: Generada la especificación SDD Nivel A (`implementation_plan.md`) y documentado en el changelog.

## [2026-06-25] - Refactor: Limpieza clean code del diff activo

### Clean Rebuild / Backend / Frontend

- Eliminado drift documental en `audfact-audit-gemini` removiendo el bloque duplicado de frontmatter/contenido.
- Endurecido `RedisClient::xAdd()` con soporte opcional de `MAXLEN` para telemetría SSE acotada.
- Limpiada integración de duplicados documentales en `RulesEvaluationWorker` y `DocumentDuplicationEvaluator`, manteniendo payloads de rechazo persistibles.
- Pulidos componentes del DAG de auditoría para retirar side-stripes, glass/blur decorativo, `console.error`, whitespace y copy inconsistente.
- Validación: `git diff --check`, `php -l` en PHP tocado, `npm.cmd run typecheck` y `php vendor/bin/phpunit tests/Services/Audit/Events/AuditEventConsumerTest.php --no-coverage`.

## [2026-06-25] - Feature: Detección de Documentos Duplicados por SHA256 (Clean Rebuild)

### IA Pipeline / Integrity / Clean Rebuild

- **Extracción modular de Evaluador de Duplicados**:
  - `DocumentDuplicationEvaluator.php`: Creado servicio que agrupa los documentos extraídos por `document_hash` para identificar colisiones binarias. Si detecta hashes idénticos en la misma dispensación, emite un hallazgo `DUP` de severidad alta con resultado `RECHAZADO` y tipo `integrity`.
- **Integración en Orquestación**:
  - `RulesEvaluationWorker.php`: Invocación transversal en `aggregateRulesEvaluation()` para inyectar fallos por duplicación directamente sobre las decisiones de los documentos sin alterar reglas de negocio externas.
- **DOCS-SYNC**: Validada la arquitectura bajo la `clean-rebuild-policy` según el documento SDD.

## [2026-06-23] - Feature: Integración de Grafo DAG en Auditoría Individual (Clean Rebuild)

### Frontend & Observability

- **Trazabilidad en tiempo real (`/audit/single`)**:
  - `LiveAuditFlow`: Creado un componente modular y desacoplado (`live-audit-flow.tsx`) que inicializa la conexión `useAuditTelemetry` por `auditId` y renderiza internamente el DAG `AuditFlowGraph`.
  - `AuditSingleConsole`: Modificada la vista para inyectar `<LiveAuditFlow>` de manera no intrusiva dentro de una `SectionCard` durante la ejecución activa del pipeline (`isPolling`) o al finalizar.
  - Esto proporciona una trazabilidad y observabilidad de nivel granular sin acoplar la lógica de telemetría a la lógica del negocio.
- **DOCS-SYNC**: Validado bajo la política estricta de `clean-rebuild-policy` y `write-sdd-spec`. Se crearon los artefactos de diseño e implementación según las directivas.

## [2026-06-22] - Fix: Acumulación Idempotente de Telemetría (Clean Rebuild)

### Frontend & Observability

- **Diccionario Idempotente en Zustand**:
  - `useAuditFlowStore.ts`: Se refactorizó la lógica de telemetría de jobs (`mode === "job"`) para abandonar incrementos aritméticos ciegos (`total++`). Ahora se mantiene un estado derivado de un mapa (`taskStates: Record<string, string>`) indexado por `document_id ?? audit_id`. Esto previene la duplicación visual provocada por reconexiones de SSE o re-renderizados múltiples.
- **DOCS-SYNC**: Validado bajo la política estricta de `clean-rebuild-policy` según el documento SDD.

## [2026-06-22] - Feature: Telemetría Agregada para Lotes (DAG)

### Backend & Frontend / Observability

- **Telemetría con JobId**:
  - `TelemetryPublisher` y todos los pipeline workers (`DocumentAuditOrchestrator`, `DocumentExtractionWorker`, `DocumentNormalizer`, `RulesEvaluationWorker`, `AuditAggregationWorker`) propagan opcionalmente `$event->jobId` en el payload de telemetría hacia Redis Streams (`audit.telemetry`).
- **Dual Routing en SSE**:
  - `AuditFlowController::flowStream` actualizado para soportar tanto `auditId` como `jobId` (`GET /audit/{id}/flow-stream`). Se consulta Redis para inferir el tipo de identidad (`audit:{id}:state` o `job:{id}:state`) y filtrar la telemetría en consecuencia.
- **DAG Agregado en Frontend**:
  - Sustituida la interfaz redundante por una topología ReactFlow de tamaño fijo $O(1)$ (`buildAggregatedJobDag`) en `job-detail-client.tsx` que permite procesar lotes de +100 documentos.
  - `useAuditFlowStore` procesa métricas agregadas (`completed`, `failed`, `total`) para `mode="job"`, permitiendo el renderizado inline de progreso visual de cada fase en los nodos (`custom-nodes.tsx`).
- **Sincronización (DOCS-SYNC)**:
  - Actualizados `plans/api-endpoints.md`, `CHANGELOG.md` y revisada la skill `audfact-audit-gemini` con el soporte a `$jobId` en telemetría.

## [2026-06-19] - Feature: Ampliacion Redis y TTL de auditorias

### Runtime Docker / Redis

- `docker-compose.yml` y `docker-compose.prod.yml` parametrizan Redis con `REDIS_MAXMEMORY=4gb`, `REDIS_MAXMEMORY_POLICY=volatile-lru` y `REDIS_CONTAINER_MEMORY=5G`.
- `BatchJobStore` resuelve `AUDIT_JOB_TTL` con default de 7 dias y separa reservas por `DisId` mediante `AUDIT_RESERVATION_TTL=86400`.
- `AuditStateStore` resuelve `AUDIT_STATE_TTL` con default de 7 dias.
- `.env.example`, documentacion operativa y skills fueron sincronizadas con los nuevos contratos Redis/TTL.
- Se agrego cobertura focalizada en `RedisTtlConfigTest` para defaults, overrides y fallback ante TTL invalido.

## [2026-06-19] - Feature: Item Segmentation Warning para cantidad no concluyente

### IA Pipeline / Clean Rebuild

- **Evaluación de Segmentación Parcial**:
  - `DocumentExtractionWorker.php` ya no falla con excepción cuando la cantidad de items extraídos no coincide con los items de la fuente de verdad. En su lugar, agrega una advertencia `ITEM_SEGMENTATION_INCOMPLETE` en el payload de los resultados de extracción.
  - `DocumentNormalizer.php` se actualizó para propagar `extraction_warnings` a través del proceso de normalización hacia la cola de eventos.
  - `DocumentPolicyEngine.php` evalúa los `extraction_warnings`. Si detecta `ITEM_SEGMENTATION_INCOMPLETE`, fuerza un resultado `NO_CONCLUYENTE` para todas las evaluaciones del tipo `TipoCampo = 'B'` (Cantidades a nivel de línea/ítem), indicando que la extracción fue parcial. Los campos de cabecera (`TipoCampo != 'B'`) continúan evaluándose normalmente.
- **DOCS-SYNC**: Validada la arquitectura bajo la `clean-rebuild-policy`.

## [2026-06-19] - Feature: Marcado de auditoría en dispensación de detalle

### Backend & Persistencia

- **AuditStatusModel.php**:
  - Añadida llamada a `markDispensationAsAudited` luego de procesar los adjuntos para actualizar estado directamente en dispensación.
  - Implementado `markDispensationAsAudited` para hacer `UPDATE` en `DispensacionDetalleServicio` asignando `DisDetUsuAud='Z-IA'` y `DisDetFecAud=GETDATE()`.
  - **Clean Rebuild**: Eliminado el método muerto `resolveDispensationIdentity` por falta de uso, reduciendo deuda técnica y alineando el modelo con la política estricta de cero código obsoleto.

## [2026-06-12] - Refactor: Métricas Asíncronas Atómicas (Clean Rebuild)

### Backend & Redis

- **Refactorización de Observabilidad**:
  - `ObservabilityController::asyncMetrics`: Se eliminó el bucle `SCAN` bloqueante para contar jobs. Ahora consulta `telemetry:async_metrics` atómicamente mediante `HGETALL` en `O(1)`.
- **Inyección de Contadores (Pipeline)**:
  - `BatchJobStore`: Se implementaron llamadas atómicas `HINCRBY` directamente desde `MARK_AUDIT_COMPLETED_IN_JOB_LUA` y `initJob` para actualizar las transiciones `jobs_queued`, `jobs_running`, `jobs_completed` y `jobs_failed` en tiempo real, garantizando consistencia y cero impacto de rendimiento.
  - `AuditEventConsumer`: Se interceptaron los flujos de reintentos (`incrementAttempts`) y fallos (`sendToDeadLetter`) para incrementar `retries` y `terminal_failures` en el hash global, resolviendo el mock previo (`$retries = 0`).
- **DOCS-SYNC**: Validada la arquitectura bajo la `clean-rebuild-policy`. Se consolidó la especificación técnica en `implementation_plan.md` siguiendo el estándar SDD Nivel A.

## [2026-06-12] - Fix: Actualización de FechaActualizacion en re-auditorías (AuditStatusModel)

### Backend & Persistencia

- **AuditStatusModel.php**:
  - Se modificó la instrucción `MERGE` (`upsertAuditResultInConnection`) para incluir explícitamente `target.[FechaActualizacion] = GETDATE()` dentro de la cláusula `WHEN MATCHED THEN UPDATE SET`. Esto corrige el problema donde las re-auditorías sobrescribían el registro completo pero dejaban la fecha huérfana.
  - Se modificó el método `updateAuditTimings` para incluir `[FechaActualizacion] = GETDATE()` al finalizar la persistencia asíncrona de los timings, asegurando trazabilidad de tiempo en la última modificación.
- **DOCS-SYNC**: Validada la documentación. No hubo cambios de contratos o arquitectura, solo un bugfix de persistencia.

## [2026-06-12] - Fix follow-up: Alineación limpia de resultados por FacNro

### Backend, Tests y Documentación

- **Pipeline batch**:
  - `AuditBatchOrchestrator` ahora consulta auditorías ya persistidas por `FacNro` (`DisDetNro`) mediante `getAuditDetailByFacNro`, sin restaurar compatibilidad legacy por `DisId`.
  - Se conserva la reserva Redis por `DisId` para idempotencia global del batch.
- **Tests**:
  - `AuditControllerTest` valida `GET /audit/results/{facNro}` con `T38250701547`.
  - `AuditAggregationWorkerTest` verifica que los timings finales se actualizan por `FacNro`.
  - Se agregó cobertura de `AuditBatchOrchestrator` para `skipped_existing` por auditoría persistida en `FacNro`.
- **SQL Server y docs-sync**:
  - `migration_AudDispEst_updated.sql` se alineó con el esquema productivo: `FacNro` como PK clustered, `FacSec` como `nvarchar(320)` legacy para `DisId` y columna `JobId`.
  - Se sincronizaron `README.md`, `AGENTS.md`, `plans/api-endpoints.md`, `plans/audit-identity-contract.md`, `plans/database-schema.md`, `plans/features/audit-workflow.md` y las skills `audfact-api-rest`, `audfact-audit-gemini`, `audfact-sqlsrv-models`, `audfact-project-overview`.

## [2026-06-12] - Fix: Resolución de Colisión de Identidad de Auditoría (FacNro vs DisId)

### Backend & Frontend

- **Modelos y SQL Server**:
  - `AuditStatusModel.php`: Modificado el `MERGE` de inserción/actualización para cruzar los registros estrictamente por `target.[FacNro] = source.[FacNro]` en lugar de `target.[FacSec] = source.[FacSec]`, alineando la lógica PHP con la llave primaria de la base de datos `AudDispEst`.
  - Se actualizaron los métodos internos (`getAuditDetailByFacNro`, `updateAuditTimings`) para buscar de forma inequívoca usando `$facNro`.
- **Pipeline & Controladores**:
  - `AuditAggregationWorker.php`: Adaptado para extraer y guardar los tiempos agregados de auditoría basados en `FacNro`.
  - `AuditController.php` & `app/Routes/web.php`: Actualizada la ruta REST `GET /audit/results/{disId}` a `GET /audit/results/{facNro}` para que la UI pida el detalle exacto por dispensación, sin sobrescrituras compartidas en memoria.
- **Frontend**:
  - `endpoints.ts` y `audfact.ts`: API ajustada para consumir `facNro` en las peticiones.
  - `AuditResultDetailModal`: Reestructurado para requerir `facNro` como parámetro independiente, garantizando que dispensaciones hijas del mismo `DisId` exhiban sus auditorías individualmente.
- **Sincronización Documental (DOCS-SYNC)**:
  - `AGENTS.md`: Actualizado el Mapa de Endpoints REST para reflejar la modificación del endpoint `/audit/results/{facNro}`.

## [2026-06-11] - Refactor: Resolución Dinámica de Llave DisId desde DisDetNro

### Backend & Frontend

- **API y Modelos**:
  - `DispensationController.php` y `AuditController.php`: Flexibilizada la validación de `POST /dispensation` y `POST /audit/single` permitiendo que la llave canónica interna `DisId` sea opcional para el cliente (frontend).
  - `DispensationModel.php`: Añadido método de resolución dinámica `resolveIdentityByDisDetNro` que cruza la tabla indexada `DispensacionDetalleServicio` permitiendo recuperar en milisegundos el `DisId` usando solo el `DisDetNro` (Número de factura en la UI), previniendo timeouts.
- **Sincronización Documental (DOCS-SYNC)**:
  - `plans/api-endpoints.md`: Contrato de `POST /dispensation` actualizado.
  - `plans/database-schema.md`: Dependencia de `DispensationModel` en `DispensacionDetalleServicio` añadida.
  - Test unitario introducido: `DispensationControllerTest` que verifica la intercepción y resolución limpia de identidad.

## [2026-06-11] - Refactor: Llave Compuesta Obligatoria para Dispensación

### Backend & Frontend

- **Modelos y Controladores**:
  - `DispensationModel.php`: Implementada validación en `getDispensationData` para lanzar excepción si falta la combinación obligatoria de `facsec` (`DisId`) y `Dispensa` (`DisDetNro`).
  - `DispensationController.php` y `AuditController.php`: Actualizados `show`, `lookup` y `single` para recibir y exigir la llave compuesta.
  - `app/Routes/web.php`: Rutas actualizadas (`GET /dispensation/{DisId}/{DisDetNro}`).
- **Frontend**:
  - `endpoints.ts` y `audfact.ts`: API clients actualizados para emitir `disId` y `disDetNro` a lo largo de las peticiones.
  - `invoices-table.tsx`: Push de botones "Auditar" y "Detalle" apuntando a la tupla completa.
  - Ruta de la aplicación movida de `[disDetNro]` hacia la nueva ruta anidada `[disId]/[disDetNro]`.
- **Sincronización Documental (DOCS-SYNC)**:
  - `AGENTS.md`: Mapa de Endpoints REST actualizado con los nuevos contratos de `GET/POST /dispensation` y `POST /audit/single`.
  - `plans/api-endpoints.md`: Documentadas las nuevas firmas de la API.
  - Test suite ejecutado 100% exitoso (324 tests).

## [2026-06-11] - Feature: Payload Estructurado JSON en AdjDisObsRec

### Backend & Persistencia

- **Refactorización de Persistencia de Hallazgos**:
  - `AuditStatusModel.php`: Modificado `normalizeDocumentDecision` para transformar el array `payload` del rechazo en un string JSON (`json_encode($payload, JSON_UNESCAPED_UNICODE)`) en lugar de almacenar texto plano.
- **Flujo de Evaluacion (Domain)**:
  - `DocumentPolicyEngine.php`: El engine ahora inyecta dinámicamente `codigoCampo` en los resultados y agrupa los rechazos en la llave `payload` (`state`, `Dispensa`, `fechaAuditoria`, `hallazgos`).
  - `RulesEvaluationWorker.php`: Extrae tempranamente `$facNro` del store en Redis y lo propaga a toda la cadena de evaluación (`policyEngine->evaluate()`).
  - `VisualCheckEvaluator.php` / `DeliveryValidityEvaluator.php`: Propagan el `codigoCampo` configurado hacia el hallazgo resultante.
- **Sincronización Documental (DOCS-SYNC)**:
  - Tests ajustados y validados (`RulesEvaluationWorkerTest`) para confirmar aserciones sobre `payload.hallazgos[0].Descripcion` en lugar del campo legacy `observation`.

## [2026-06-11] - Fix: Consistencia de contrato DisId y limpieza documental

### Backend & Documentación

- **Limpieza del Modelo**:
  - `AttachmentsModel.php`: Actualizado `INNER JOIN vw_discolnet_dispensas` para cruzar explícitamente por `DisId` en lugar de la columna heredada `FacSec` en `countAuditHistory` y `getAuditHistory` (QUAL-001).
  - `DispensationModel.php`: Removidas constantes muertas (`WHERE_DIS_DET_NRO`, `WHERE_FAC_SEC`) y actualizados comentarios del contrato de identidad (QUAL-002).
- **Sincronización Documental (DOCS-SYNC)**:
  - `plans/api-endpoints.md`: Reflejado el cambio de payload JSON de `FacSec` a `DisId`.
  - `plans/architecture.md`: Actualizadas referencias arquitectónicas en descripciones de modelos y workers (QUAL-003).
  - `.agent/skills/audfact-sqlsrv-models/references/examples.md`: Reflejado el uso de `DisId` en los ejemplos de código SQL (QUAL-003).

### Bugfixes & Ajustes de Contrato

- **System Prompt E2E**:
  - `AuditConfigController.php`: El campo `systemPrompt` ahora es estrictamente requerido en el payload (puede ser `string` o `null`) para evitar borrados accidentales si el cliente lo omite.
  - `AuditConfigModel.php`: Removido el uso de `COALESCE` en el `MERGE` de `upsertHeader` y forzado el uso de `PDO::PARAM_NULL` para permitir el borrado explícito del prompt del sistema en la base de datos.
  - `audit-config-editor.tsx` (Frontend): Forzada la sincronización del estado local con el remoto vía `setSystemPrompt(config.systemPrompt ?? "")` en el `useEffect` para eliminar la ilusión de guardado.

## [2026-06-10] - Feature: Migración de identidad E2E de FacSec a DisId

### Backend & Frontend

- **Contrato de Identidad Actualizado**:
  - Refactorizado el sistema para usar DisId como llave principal en lugar de FacSec, preservando DisId para búsquedas canónicas e interacciones en UI.
  - Actualizados AuditController, AuditDataService y endpoints HTTP para recibir disId en lugar de FacSec.
  - Refactorizado rontend/lib/schemas/domain.ts, clientes API y componentes del Dashboard (tablas, modales, estado) para manejar la propiedad disId.
  - Actualizado DispensationModel para exponer DisId AS DisId en lugar de acsec AS FacSec.
- **Pruebas (PHPUnit)**:
  - Todas las pruebas actualizadas (AuditControllerTest, DispensationModelTest, DocumentAuditOrchestratorTest, RulesEvaluationWorkerTest, etc.) para verificar la estructura de datos que utiliza DisId de principio a fin.
- **Documentación Pendiente**: Se recomienda al equipo la actualización de la documentación técnica (AGENTS.md, plans/api-endpoints.md, plans/architecture.md, plans/features/audit-workflow.md, plans/audit-identity-contract.md) para sincronizar completamente estas áreas con el nuevo contrato de identidad de DisId.

## [2026-06-09] - Fix: Precision de extraccion documental y limpieza clean rebuild

### IA Pipeline / Audit Config / Clean Rebuild

- **Descripciones configurables en contrato Gemini**:
  - `DocumentExtractionContractBuilder` prioriza la descripcion configurada desde base de datos/catalogo para `valor.description` y conserva la descripcion local solo como fallback.
  - Esto permite que alias operativos del cliente, como `NumeroFactura` tambien visible como acta de entrega, lleguen al schema sin duplicar reglas hardcodeadas.
- **Prompt de extraccion mas compacto**:
  - `DocumentExtractionWorker` elimina del system prompt personalizado las frases ya cubiertas por las descripciones del contrato antes de calcular `prompt_context_hash`.
  - La deduplicacion reconstruye el prompt con frases conservadas, evitando reemplazos parciales sobre el texto original.
  - La regla de identidad se mantiene como bloque Markdown corto y solo exige separar datos visibles.
- **Schema compacto para reduccion de tokens**:
  - `DocumentExtractionContractBuilder` declara `valores` solo para campos multi-valor (`code` y `trace_token`), dejando que `DocumentNormalizer` reconstruya arrays para escalares desde `valor`.
  - `detect_visual_checks` incluye `valor`, `unidad` y `fecha_base` solo cuando el check activo es `VigenciaEntrega`; checks booleanos como `FirmaActaEntrega` usan schema reducido.
  - `DocumentExtractionWorker` emite la instruccion de vigencia solo cuando el payload contiene `VigenciaEntrega`.
- **Fix de regresion en evidencia tipo lista**:
  - `FieldValueResolver` ahora usa `valores` como evidencia auditable cuando `valor` llega nulo y el estado es `FOUND_IN_LIST`, evitando falsos `NO_ENCONTRADO` en `CodigoDiagnostico`.
  - `CODE` y `TRACE_TOKEN` preservan comparacion multi-valor; los escalares con un solo candidato en `valores` se usan como valor simple.
  - Escalares o cantidades con multiples candidatos en una misma evidencia quedan como `NO_CONCLUYENTE`, no se suman como lineas ni se descartan.
- **Tests y documentacion**:
  - `DocumentExtractionWorkerTest` valida que el system prompt conserve instrucciones no duplicadas y retire las cubiertas por el contrato.
  - `DocumentPolicyEngineTest` cubre `valor=null` + `valores=[...]` para `CODE`, escalares con candidato unico y listas ambiguas.
  - Sincronizada la skill `audfact-audit-gemini` con el contrato de descripciones configurables y deduplicacion de prompt.
  - Changelog normalizado para remover NULs y ruido de encoding del diff.

## [2026-06-08] - Docs: Alineacion de contrato `-CODIGO- detalle`

### Documentacion / Skills / Clean Rebuild

- Alineada la documentacion para declarar el contrato como prefijo textual `-CODIGO- detalle` en hallazgos configurables fallidos.
- Corregidas referencias ambiguas a "sufijo" en `plans/features/audit-workflow.md`, `audfact-audit-gemini` y `audfact-api-rest`.
- Se mantiene la decision MVP de no agregar una propiedad publica separada para `codigoCampo` en hallazgos.
- Limpieza tecnica en `AuditConfigModel::replaceFields()`: reemplazado `bindParam()` dentro del loop por `bindValue()` por iteracion, preservando tipos PDO explicitos y evitando referencias mutables.

## [2026-06-03] - Fix: Codigo de Campo en Justificaciones Fallidas y Alineacion de Tests

### IA Pipeline / Audit Config / Clean Rebuild

- **Hallazgos con codigo funcional (Prefijo)**:
  - Los hallazgos configurables fallidos (`VALOR_DISTINTO`, `NO_ENCONTRADO`, `NO_CONCLUYENTE` y fallos visuales/calculados con codigo disponible) anteponen el prefijo corto `-CODIGO- ` al `detalle`.
  - Los hallazgos `COINCIDE` conservan el comportamiento actual y no reciben cÃ³digo.
  - La idempotencia se garantiza al validar que el detalle no inicie con el formato de prefijo esperado mediante `str_starts_with`.

- **Propagacion de metadata**:
  - `codigoCampo` se conserva desde `audit-config` en campos de datos y visual checks.
  - `POST /clients/{clientId}/audit-config` preserva `codigoCampo` al reemplazar configuraciones, evitando perdida de trazabilidad.

- **Tests y documentacion**:
  - Agregadas pruebas enfocadas para datos, visual checks, orquestacion y `VigenciaEntrega`.
  - Corregidos los tests unitarios `DocumentPolicyEngineTest.php` y `RulesEvaluationWorkerTest.php` para buscar el formato de prefijo `-CODE- `.
  - Sincronizados `plans/api-endpoints.md`, `plans/features/audit-workflow.md`, `plans/database-schema.md`, `audfact-audit-gemini`, `audfact-api-rest` y `audfact-sqlsrv-models`.

## [2026-06-02] - Fix: Resolucion Multi-Item con Contrato de Valores

### IA Pipeline / Clean Rebuild / Audit Results

- **Contrato comun FDV/documento**:
  - Agregado `ResolvedAuditValue` para comparar fuente de verdad y evidencia documental con el mismo shape (`displayValue`, `values`, `normalizedValues`, `ambiguous`, `evidenceMeta`).
  - `FieldValueResolver` ahora resuelve cantidades agregadas, sets `TRACE_TOKEN` y ambiguedad tanto para FDV como para documento.

- **Correccion de reglas multi-item**:
  - `DocumentPolicyEngine` compara `Lote` como set completo y cantidades `TipoCampo=B` como sumatoria de items.
  - Caso real `D13260500540` queda cubierto: `Lote={5D03364,5G00989}`, `CantidadEntregada=7`, `CantidadPrescrita=30` deben evaluar `COINCIDE`.
  - Hallazgos `CODE`/`TRACE_TOKEN` pueden persistir `valoresFuenteVerdad` y `valoresDocumento`.

- **Resultados persistidos**:
  - `AuditStatusModel` deriva `auditExecuted` desde estados terminales con payload persistido, evitando mostrar como no ejecutadas auditorias en `manual_review` ya evaluadas.

- **Documentacion y skills**:
  - Sincronizados `plans/features/audit-workflow.md`, `audfact-audit-gemini` y `audfact-sqlsrv-models`.

## [2026-06-02] - Refactor: Clean Code sobre Contrato Gemini Dinamico v2

### IA Pipeline / Clean Rebuild / Maintainability

- **Builder de contrato**:
  - `DocumentExtractionContractBuilder` separa la seleccion de function declarations dinamicas y normaliza checks visuales activos antes de construir el schema.
  - Se mantiene intacto el contrato generado para payloads validos y el `contract_hash` sigue incluyendo declarations + required names.

- **Worker de extraccion**:
  - `DocumentExtractionWorker` centraliza la lectura de function calls opcionales/requeridos y usa un helper explicito para saber si una funcion esta declarada.
  - El prompt de checks visuales queda alineado al contrato efectivo, sin reintroducir valores FDV ni funciones omitidas.

- **Tests**:
  - Pruebas del extractor y orquestador compactan asserts repetidos sobre `required_function_names` / `allowedFunctionNames`.
  - Se conserva la cobertura de contrato dinamico, defaults canonicos y ausencia de `target_context_hash`.

## [2026-06-02] - Refactor: Contrato Gemini Dinamico Compacto v2

### IA Pipeline / Clean Rebuild / Cost Optimization

- **Function declarations dinamicas**:
  - `DocumentExtractionContractBuilder` ahora declara `extract_fields`, `extract_items` y `detect_visual_checks` solo cuando el documento tiene campos/checks activos para esas funciones.
  - `assess_document_quality` se mantiene siempre para trazabilidad de legibilidad.
  - `DocumentExtractionWorker` valida solo las funciones requeridas y rellena defaults canonicos (`fields={}`, `items=[]`, `visual_checks=[]`) para funciones omitidas.

- **Schema de evidencia mas compacto**:
  - Se conserva el shape v1 `{valor, valores, presente, estadoExtraccion}`.
  - Se eliminaron descripciones repetitivas del schema para campos genericos y se conservaron instrucciones criticas de identidad.
  - El cambio invalida cache por `contract_hash` / `prompt_context_hash`, evitando mezclar extracciones del contrato anterior.

- **Documentacion y skills**:
  - Sincronizados `plans/changelog.md`, `plans/domain-glossary.md`, `plans/features/audit-workflow.md`, `plans/architecture-executive-report.md` y `audfact-audit-gemini`.

## [2026-06-02] - Refactor: Prompt Compacto de Extraccion Gemini

### IA Pipeline / Clean Rebuild / Cost Optimization

- **Extraccion sin valores FDV en prompt**:
  - `DocumentExtractionWorker` ya no inyecta bloques de valores esperados de la fuente de verdad (`Campos de cabecera esperados` / `Campos de linea esperados`) en el prompt de Gemini.
  - Gemini queda limitado a extraer evidencia visible; la comparacion contra FDV sigue viviendo en PHP mediante normalizacion y `DocumentPolicyEngine`.
  - Las pistas de articulo para documentos prescriptivos se conservan solo cuando `NombreArticulo` se extrae realmente en `items`, evitando instrucciones contradictorias.

- **Cache alineado al prompt real**:
  - Se elimina `target_context` / `target_context_hash` del evento `document_registered`.
  - El cache de extraccion ahora usa `prompt_context_hash`, calculado desde el prompt de usuario y system prompt reales, junto con `document_hash`, `contract_hash` y version del extractor.

- **Contrato Gemini compactado**:
  - `DocumentExtractionContractBuilder` mantiene el shape v1 (`valor`, `valores`, `presente`, `estadoExtraccion`) pero reduce descripciones repetidas en schemas para bajar tokens de entrada.
  - Sin modo legacy ni feature flags, siguiendo `clean-rebuild-policy`.

- **Documentacion y skills**:
  - Sincronizados `plans/changelog.md` y `audfact-audit-gemini` con el nuevo contrato interno.

## [2026-06-02] - Docs: AlineaciÃ³n del Modelo Gemini Real del Pipeline

### ðŸ“š Documentation / IA Pipeline / Gemini

- **VerificaciÃ³n de uso real de modelos**:
  - Confirmado en `GeminiGateway` que todas las llamadas usan `GeminiConfig::model` en una Ãºnica URL `models/{GEMINI_MODEL}:generateContent`.
  - Confirmado que `DocumentExtractionWorker` y `ArticleSemanticMatchJudge` usan perfiles de generaciÃ³n (`GEMINI_EXTRACTION_*`, `GEMINI_SEMANTIC_*`) sin cambiar de modelo.
  - Corregido el reporte ejecutivo para eliminar afirmaciones de fallback o redirecciÃ³n a `gemini-3.1-pro-preview`, que no existen en el runtime actual.

- **DocumentaciÃ³n y skills**:
  - Sincronizados `README.md`, `plans/architecture-executive-report.md`, `CHANGELOG.md` y `audfact-audit-gemini`.

## [2026-06-02] - Fix: Worker Batch Productivo para AuditorÃ­a Async

### ðŸŸ¢ Runtime / ProducciÃ³n LAN / Async Jobs

- **CorrecciÃ³n estructural de topologÃ­a productiva**:
  - Agregado `worker-batch` a `docker-compose.prod.yml` usando la misma imagen PHP GHCR y el launcher canÃ³nico `php bin/audit-worker.php batch`.
  - El workflow `.github/workflows/deploy-production.yml` ahora escribe las rÃ©plicas de workers en `.env` y agrega `worker-batch` a los logs de diagnÃ³stico de health check.
  - ProducciÃ³n y runtime base quedan alineados: ambos levantan los 6 servicios del pipeline (`batch`, `orchestrator`, `extraction`, `normalizer`, `policy`, `aggregator`).

- **Contexto operativo resuelto**:
  - Hallazgo PROD-BATCH-001: `/audit/async` publicaba `batch_requested` en `audit.batch.inbox`, pero producciÃ³n no tenÃ­a consumer `batch-workers`, dejando jobs en `pending`, `sealed=false`, `total=0`.
  - Hallazgo PROD-GEMINI-001: se documenta que `GEMINI_API_KEY` expirada provoca errores `400 API key expired` en `worker-extraction`; debe renovarse en GitHub Environment `production` antes de validar extracciÃ³n real.

- **DocumentaciÃ³n y skills**:
  - Sincronizados `README.md`, `AGENTS.md`, `CLAUDE.md`, `plans/architecture.md`, `plans/docker-operations.md`, `plans/high-availability.md`, `plans/deployment-github-actions-lan.md` y skills operativas para reflejar la topologÃ­a productiva corregida.

## [2026-06-02] - Fix: AlineaciÃ³n de Variables `.env`

### ðŸŸ¢ ConfiguraciÃ³n / Seguridad / Runtime

- **Contrato Ãºnico de configuraciÃ³n**:
  - `.env.example` queda alineado con `.env` en 92 variables activas, sin duplicados y sin valores con forma de secreto.
  - `.env` fue reestructurado desde `.env.example` preservando valores reales existentes y agregando defaults seguros para variables faltantes.
  - Se integraron variables de imÃ¡genes GHCR, publicaciÃ³n frontend, configuraciÃ³n pÃºblica Next.js, `DB2_POOLING`, rÃ©plicas async, TTL de idempotencia y recuperaciÃ³n de eventos `pending`.

- **Higiene de secretos**:
  - Eliminada una referencia comentada con forma de API key en `.env`.
  - Eliminado el bloque PEM de ejemplo en `GOOGLE_DRIVE_PRIVATE_KEY` de `.env.example`.

- **DocumentaciÃ³n y skills**:
  - Sincronizados `README.md`, `AGENTS.md`, `CLAUDE.md`, `plans/docker-operations.md`, `plans/deployment-and-ci.md` y `audfact-runtime-docker` para reflejar el contrato actualizado.

## [2026-06-02] - Fix: SincronizaciÃ³n GitHub Environment Production

### ðŸŸ¢ CI/CD / Seguridad / ProducciÃ³n LAN

- **Script estructural para Secrets/Variables**:
  - Creado `scripts/sync-github-production-env.sh` para sincronizar un `.env` productivo local hacia GitHub Environment `production` usando `gh secret set` y `gh variable set`.
  - El script valida que `.env` y `.env.example` tengan el mismo set de claves activas, detecta duplicados, no usa `source`, aborta con `bash -x`, y no imprime valores.
  - Se reemplaza el enfoque de copiar `.env` al host por una fuente persistente en GitHub; el runner regenera `/home/admon/audfact-prod/.env` en cada deploy.

- **Workflow productivo alineado**:
  - `.github/workflows/deploy-production.yml` ahora separa secretos reales (`DB_PASS`, `GEMINI_API_KEY`, `MCP_WEBHOOK_SECRET`, etc.) de variables no sensibles (`DB_HOST`, `DB_PORT`, `AUDFACT_*`, `NEXT_PUBLIC_*`, `AUDIT_*`).
  - El `.env` productivo generado conserva el contrato completo de 92 variables y elimina `GEMINI_RESPONSE_MIME`, que no pertenece a `.env.example`.
  - Se agregan variables faltantes al archivo generado: `DB2_POOLING`, `AUDIT_IDEMPOTENCY_KEY_TTL`, `AUDIT_PENDING_RECLAIM_*` y `NEXT_PUBLIC_*`.

- **DocumentaciÃ³n y skills**:
  - Sincronizados `README.md`, `AGENTS.md`, `CLAUDE.md`, `plans/deployment-and-ci.md`, `plans/deployment-github-actions-lan.md`, `plans/docker-operations.md`, `CATALOG.md`, `catalog.json`, `audfact-runtime-docker` y `audfact-production-ops`.

## [2026-06-01] - Docs: SincronizaciÃ³n documental con cÃ³digo actual

### ðŸ“š Documentation / API / Pipeline / Skills

- **AlineaciÃ³n de endpoints y contratos REST**:
  - Sincronizadas las tablas de rutas con `app/Routes/web.php` (27 rutas), incluyendo `/metrics/async`, `/clients/{clientId}/documents`, audit-config, `/audit/stats`, `/audit/status/{auditId}`, `/audit/results/{facSec}` y `/audit/{facNro}/timings`.
  - Actualizado el contrato de `/invoices`: bÃºsqueda interactiva paginada con `page` y `pageSize`; `limit` queda restringido al batch interno de auditorÃ­a.
  - Ajustada la documentaciÃ³n de `/audit/async` al comportamiento real de idempotencia: `X-Idempotency-Key` opcional, autogeneraciÃ³n UUID y `409` con `success=true` cuando la llave ya existe.

- **AlineaciÃ³n de arquitectura y pipeline IA**:
  - Reescrito `plans/features/audit-workflow.md` para eliminar referencias al pipeline monolÃ­tico obsoleto y documentar el flujo event-driven actual.
  - Reescritos `plans/architecture-diagrams.md` y `plans/high-availability.md` para reflejar la topologÃ­a actual con Redis Streams, workers CLI y Compose vigente, eliminando referencias a `docker-compose.dev.yml`, `docker-compose.ha.yml` y clases legacy.
  - Incorporado `document_rejected` y `DocumentIntegrityValidator` en el flujo documental: rechazo pre-Gemini, hallazgo `RECHAZADO` y `tipo_auditoria=integrity`.
  - Actualizados conteos y runtime: Next.js 15.5.15, 27 rutas, 31 archivos PHP de test, workers base `batch=2`, `orchestrator=3`, `extraction=8`, `policy=2`; se documentÃ³ que `docker-compose.prod.yml` no define `worker-batch` en su estado actual.

- **SincronizaciÃ³n de skills y catÃ¡logo**:
  - Agregada `audfact-docs-sync` al catÃ¡logo humano y JSON de skills, aliases y bundles.
  - Actualizadas referencias MCP y SQL Server para remover ejemplos legacy con `limit` en bÃºsqueda interactiva y aclarar que `GetInvoices` recibe `date` y lo traduce a `dateFrom`.
  - Sincronizadas skills `audfact-runtime-docker`, `audfact-project-overview`, `audfact-audit-gemini`, `audfact-mcp-wrap` y `audfact-docs-sync` con los contratos actuales.

## [2026-05-31] - Feature: ValidaciÃ³n Preventiva de Integridad Documental y Rechazo Temprano (Clean Rebuild)

### ðŸ”´ Resiliencia / IA Pipeline / Integrity / Clean Rebuild

- **IntroducciÃ³n de `DocumentIntegrityValidator`**:
  - ImplementaciÃ³n del nuevo servicio de integridad preventiva `DocumentIntegrityValidator` en `app/Services/Audit/Pipeline/DocumentIntegrityValidator.php`.
  - DiseÃ±ado bajo la **Clean Rebuild Policy** para interceptar adjuntos antes de su envÃ­o a Gemini. Detecta de forma proactiva archivos vacÃ­os (0 bytes) y firmas de archivos corruptos.
  - Genera una bifurcaciÃ³n de flujo limpia en `DocumentExtractionWorker`. Al detectar un adjunto corrupto/vacÃ­o, no se consume API de Gemini ni se emiten datos de extracciÃ³n sintÃ©ticos. En su lugar, el estado documental se marca como `rejected` en `AuditStateStore`, se incrementa `docs_rejected` y se publica el evento explÃ­cito `document_rejected`.

- **AdaptaciÃ³n y ConsolidaciÃ³n del Pipeline**:
  - **`AuditStateStore`**: Soportado el registro explÃ­cito e idempotente del estado documental `rejected`, evitando inyectar lÃ³gica de negocio o placeholders en componentes intermedios.
  - **`DocumentExtractionWorker`**: Integrado el validador de integridad justo despuÃ©s de descargar el adjunto. Si la validaciÃ³n falla, se evita el consumo de Gemini y se publica `document_rejected`.
  - **`RulesEvaluationWorker`**: Consume `document_rejected` como entrada de policy, genera un `policy_result` canÃ³nico con hallazgo de severidad `alta`, resultado `RECHAZADO` y `tipo_auditoria=integrity`, y usa `docs_done + docs_rejected` para el readiness de agregaciÃ³n.
  - **`AuditFindingResult`**: Registrado el resultado `"RECHAZADO"` en la lista de resultados de auditorÃ­a vÃ¡lidos para cumplir de forma determinista con el contrato runtime de auditorÃ­a.

- **FormalizaciÃ³n de DocumentaciÃ³n y Skills**:
  - **`plans/architecture.md`**: Actualizado para reflejar la introducciÃ³n de `DocumentIntegrityValidator` y el flujo de bifurcaciÃ³n de eventos del pipeline.
  - **`audfact-audit-gemini`**: Sincronizada la skill del agente para incluir la validaciÃ³n preventiva de integridad, la bifurcaciÃ³n de flujo `REJECTED` y el nuevo validador documental en la tabla de servicios clave.

## [2026-05-30] - Docs: ExpansiÃ³n ArquitectÃ³nica Forense, AlineaciÃ³n E2E, Matiz de MÃ©tricas (ROI) y AuditorÃ­a de TTL en Redis

### ðŸ“š Documentation / Architecture / Resiliencia / Redis TTL / ROI Refinement

- **ApÃ©ndice TÃ©cnico de Persistencia en Redis (TTL)**:
  - Se realizÃ³ una auditorÃ­a forense completa de los Time-To-Live (TTL) y polÃ­ticas de expiraciÃ³n en la capa de datos en caliente de Redis.
  - Se documentaron formalmente todos los tiempos de expiraciÃ³n reales en el ApÃ©ndice TÃ©cnico (secciÃ³n 7) de [architecture-executive-report.md](file:///c:/Users/USER/Desktop/AudFact/plans/architecture-executive-report.md), detallando: CachÃ© de ExtracciÃ³n Documental (24h), HomologaciÃ³n SemÃ¡ntica (30d), Estado Transitorio de AuditorÃ­as (24h), Estado de Batch Jobs (24h), CachÃ© de Hash de DispensaciÃ³n (24h), Barrera de Idempotencia HTTP (5min), CachÃ© de Consultas PÃºblicas (60s) y Distributed Locks (10s).
  - Esta formalizaciÃ³n erradica las "cajas negras" y provee total transparencia operativa para el dimensionamiento del consumo de memoria y optimizaciÃ³n de rendimiento bajo alta concurrencia.

- **Refinamiento de MÃ©tricas de ROI e Impacto de Negocio**:
  - Se sustituyeron las afirmaciones absolutas y categÃ³ricas ("Cero Glosas", "ReducciÃ³n del 98%", "Incremento de velocidad del 400%") por aserciones estadÃ­sticas y rigurosas basadas en mitigaciÃ³n activa de riesgos bajo validaciÃ³n continua y revisiÃ³n manual de casos complejos.
  - Se incorporÃ³ la mÃ©trica operativa real del auditor de **3 minutos por dispensa (hora-hombre)** como lÃ­nea de base manual de comparaciÃ³n de tiempos, proyectando una optimizaciÃ³n potencial de hasta el 83% gracias al pipeline asÃ­ncrono distribuidor de workers.
  - Se proyectÃ³ un ahorro potencial de costos de tokens en APIs multimodales de hasta el 85% a travÃ©s del SHA256 Extraction Cache, basado en la tasa de redundancia del portafolio del cliente.

- **FormalizaciÃ³n de los 6 Pilares de Alta Eficiencia y Resiliencia**:
  - **Redis Streams & Idempotencia (Pilar 1)**: DocumentaciÃ³n en profundidad de la topologÃ­a event-driven utilizando Redis Streams, la adquisiciÃ³n de bloqueos concurrentes atÃ³micos, la re-reclamaciÃ³n defensiva de eventos huÃ©rfanos vÃ­a `XAUTOCLAIM` (idle > 10 min) y la polÃ­tica fail-closed con envÃ­o a Dead Letter Queue (`audit.dlq`).
  - **Gemini Parallel Function Calling (Pilar 2)**: Detalle del flujo de invocaciÃ³n de herramientas, Structured Outputs y mitigaciÃ³n estricta de errores HTTP `400 Bad Request` mediante el mÃ©todo recursivo de sanitizaciÃ³n de esquemas JSON `normalizeSchemaProperties()` en `GeminiGateway`.
  - **Patrones de Resiliencia Industrial (Pilar 3)**: DocumentaciÃ³n de la mÃ¡quina de estados distribuida en Redis (`cb:gemini:*`) para implementar el Circuit Breaker y estrategias de Backoff Exponencial con Jitter.
  - **Modelo HÃ­brido de AuditorÃ­a (Pilar 4)**: JustificaciÃ³n del desacoplamiento entre el motor cognitivo de IA (comprensiÃ³n y traducciÃ³n semÃ¡ntica de adjuntos) y el motor determinista local en PHP (`DocumentPolicyEngine` para validaciones de leyes y normativas colombianas sin alucinaciones).
  - **Lazy Downloading en Memoria (Pilar 5)**: Detalle del consumo de adjuntos binarios mediante streams de memoria en PHP a partir de Google Drive API, evitando la I/O a almacenamiento fÃ­sico en disco.
  - **TelemetrÃ­a y MÃ©tricas en Cola (Pilar 6)**: ExplicaciÃ³n de los timings acumulados del pipeline asÃ­ncrono y los metadatos almacenados de ejecuciÃ³n.

- **Paridad y SincronizaciÃ³n Dual (Protocolo `audfact-docs-sync`)**:
  - SincronizaciÃ³n absoluta del reporte ejecutivo del repositorio (`plans/architecture-executive-report.md`) con el reporte del brain tÃ©cnico del agente (`technical_architecture_report.md`).
  - ConfiguraciÃ³n minuciosa de enrutamientos de diagramas: rutas relativas para el repositorio local y rutas absolutas compatibles con el visor de la IA en el reporte del brain.
  - ActualizaciÃ³n de las directrices y repositorios de conocimiento en las skills `audfact-audit-gemini` y `audfact-project-overview` para reflejar la topologÃ­a exacta del cÃ³digo.
  - Registro formal del walkthrough en el artefacto final `walkthrough.md`.

## [2026-05-29] - Fix: Incompatibilidad de placeholders nombrados en CTEs con pdo_sqlsrv

### ðŸŸ¢ Bugfix / SQL / Async Jobs Stability

- **ResoluciÃ³n de Error `SQLSTATE[07002]`**:
  - **Incompatibilidad del Driver SQLSRV**: Corregido el fallo crÃ­tico en `InvoicesModel::getInvoicesForAuditBatch` donde el parser de parÃ¡metros de `pdo_sqlsrv` fallaba al procesar placeholders nombrados dentro de una ExpresiÃ³n de Tabla ComÃºn (CTE `WITH candidates AS ...`), lanzando `SQLSTATE[07002]: COUNT field incorrect or syntax error`.
  - **RefactorizaciÃ³n a Subquery Derivada**: Reemplazada la estructura de consulta con CTE por una subquery derivada estÃ¡ndar (`FROM (SELECT ...) candidates`). Esto preserva el rendimiento de ejecuciÃ³n de la paginaciÃ³n keyset y la lÃ³gica semÃ¡ntica pero asegura compatibilidad nativa absoluta con el driver PDO de SQL Server.
  - **EstabilizaciÃ³n de Jobs en Redis**: Al eliminar las excepciones de base de datos durante la orquestaciÃ³n, se previene que `AuditBatchOrchestrator` ejecute el flujo destructivo de limpieza de estado de Redis (eliminando el `jobId`), resolviendo de forma definitiva los molestos errores `404` al consultar el progreso del job.
  - **ActualizaciÃ³n de Tests**: Sincronizada la clase `InvoicesModelTest` para validar los assertions contra la nueva sintaxis de subquery derivada. La suite completa de PHPUnit se encuentra en estado verde con paso exitoso de todas las aserciones.

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizados `plans/changelog.md`, la skill principal de base de datos `.agent/skills/audfact-sqlsrv-models/SKILL.md` para aÃ±adir el guardrail de CTEs, y actualizados los artefactos de progreso.

## [2026-05-29] - Refactor: Pipeline de AuditorÃ­a Async Real e Idempotencia Absoluta

### ðŸ”µ Architecture / High Concurrency / Idempotency

- **ErradicaciÃ³n del Falso AsÃ­ncrono en `POST /audit/async`**:
  - **Desacoplamiento HTTP**: El endpoint en `AuditController::async()` ya no ejecuta la costosa consulta SQL de facturas ni la orquestaciÃ³n en el hilo del request web. Ahora valida parÃ¡metros, obtiene/calcula la llave de idempotencia, registra el Job en estado `pending` en `BatchJobStore` y publica el evento `batch_requested` al nuevo stream `audit.batch.inbox` en Redis, respondiendo `202 Accepted` de inmediato en menos de 100 ms.
  - **Idempotencia Absoluta por Job/Batch**: ImplementaciÃ³n de polÃ­ticas rigurosas en `BatchJobStore`. Si llega una peticiÃ³n idÃ©ntica con el mismo hash o `X-Idempotency-Key`, se reutiliza atÃ³micamente el job existente. Si llega con el mismo hash pero con diferentes parÃ¡metros, se aborta con `409 Conflict`, evitando colisiones y duplicaciÃ³n de carga bajo alta concurrencia.
  - **Procesamiento en Segundo Plano**: El nuevo worker `BatchRequestedWorker` (lanzado con `php bin/audit-worker.php batch`) consume de `audit.batch.inbox`, ejecuta la consulta pesada a SQL Server para obtener las facturas correspondientes, adquiere la reserva de idempotencia por `FacSec` en Redis y publica secuencialmente los eventos `audit_created` a `audit.inbox`.
  - **Robusted de Tests**: Removida la palabra clave `final` de la clase de prueba auxiliar `StubBatchJobStore` en `tests/Controllers/AuditControllerTest.php` para posibilitar el mockeo robusto de PHPUnit y Mockery. Las aserciones fueron actualizadas para validar el contrato asÃ­ncrono real y los payloads/streams correctos.
  - **Resultados**: Cero regresiones y paso exitoso de todas las pruebas automatizadas (100% verde).

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizados `plans/api-endpoints.md`, `plans/data-flows.md`, `plans/architecture.md`, `CHANGELOG.md` y la skill principal `.agent/skills/audfact-audit-gemini/SKILL.md` para reflejar la topologÃ­a de 6 servicios y el flujo asÃ­ncrono real.

## [2026-05-25] - Refactor: Observabilidad final y escalado controlado del pipeline async

### ðŸ”µ Architecture / Performance / Observability

- **TelemetrÃ­a por evento**: `AuditEventConsumer` registra por auditorÃ­a el stream, consumer, evento, espera en cola, tiempo de ejecuciÃ³n del handler, tiempo de ack y estado final del evento.
  - **RecuperaciÃ³n de pending**: el consumer reclama periÃ³dicamente mensajes Redis Streams abandonados con `AUDIT_PENDING_RECLAIM_IDLE_MS` alto para no duplicar llamadas largas a Gemini.
  - **Estado Redis**: `AuditStateStore` agrega `event_timings` y `aggregation_timings` como parte del estado de auditorÃ­a.
  - **Timings finales**: `AuditAggregationWorker` mide construcciÃ³n de agregado, persistencia SQL y cierre Redis; despuÃ©s de `completeAudit()` recalcula los timings con `completed_at` real y actualiza `AudDispEst` por `FacSec`.
  - **Reporte**: `AuditTimingSummarizer` conserva las mÃ©tricas existentes y agrega bloques `pipeline`, `event_telemetry` y `aggregation`.
  - **Nginx runtime**: la plantilla usa resolver Docker (`127.0.0.11`) y `fastcgi_pass` por variable para no conservar IPs PHP-FPM obsoletas despuÃ©s de recrear rÃ©plicas.
  - **Runtime**: `docker-compose.yml` y `docker-compose.prod.yml` parametrizan rÃ©plicas iniciales: orquestadores `3`, extractores `8`, policy `2`; `.env.example` documenta reclaim idle/interval.
  - **VerificaciÃ³n**: tests focales verdes para consumer, state store, summarizer y aggregator.

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizados `CHANGELOG.md`, `README.md`, `AGENTS.md`, `CLAUDE.md`, `plans/architecture.md`, `plans/docker-operations.md`, `.agent/skills/CATALOG.md`, `.agent/skills/audfact-audit-gemini/SKILL.md` y `.agent/skills/audfact-runtime-docker/SKILL.md`.

## [2026-05-25] - Fix: Identidad canÃ³nica de FDV por FacSec

### ðŸŸ¢ Bugfix / API / Pipeline

- **FacSec como selector canÃ³nico E2E**: `POST /audit/single` ahora recibe `FacSec`; `DocumentAuditOrchestrator` resuelve la FDV por `facsecF` y valida `DisDetNro` Ãºnicamente como llave operativa para adjuntos y `FacNro`.
  - **Modelos**: `DispensationModel` agrega consulta explÃ­cita por `facsecF = :FacSec`, reutilizando el SELECT FDV sin duplicaciÃ³n.
  - **Pipeline**: `AuditDataService` expone `getDispensationByFacSec()` y el orquestador exige `payload.fac_sec` en `audit_created`.
  - **Frontend**: la auditorÃ­a individual y el deep-link desde facturas envÃ­an `FacSec`.
  - **VerificaciÃ³n**: PHPUnit completo verde (276 tests, 815 assertions, 10 skipped), typecheck frontend verde, dos lotes concurrentes del cliente `2426` completaron 20/20 sin nuevos DLQ.

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizados `README.md`, `AGENTS.md`, `plans/api-endpoints.md`, `plans/audit-identity-contract.md`, `plans/data-flows.md`, `CHANGELOG.md`, `.agent/skills/audfact-audit-gemini/SKILL.md` y `.agent/skills/audfact-sqlsrv-models/SKILL.md`.

## [2026-05-21] - Bugfix: NormalizaciÃ³n de Fechas NumÃ©ricas con Espacios

### ðŸŸ¢ Bugfix / Refactor

- **NormalizaciÃ³n de Fechas NumÃ©ricas**: Mejoras en `AuditFindingRules::normalizeDateToIso` para admitir formatos numÃ©ricos con separador de espacios (ej. `'25 3 2026'`) y descartar horas o minutos sufijos (incluyendo formatos AM/PM de 12 horas).
  - **AuditFindingRules**: Se implementÃ³ una limpieza robusta mediante expresiones regulares para remover horas de 12 o 24 horas y normalizar los espacios como guiones.
  - **Tests Unitarios**: AdiciÃ³n de mÃºltiples casos de prueba a la suite `AuditFindingRulesNormalizationTest` cubriendo ambigÃ¼edades numÃ©ricas con espacios, aÃ±os de dos dÃ­gitos y horas con formatos narrativos.
  - **VerificaciÃ³n**: EjecuciÃ³n exitosa de la suite completa de pruebas unitarias locales (267 tests pasados, 0 regresiones).

## [2026-05-20] - Refactor: EstandarizaciÃ³n de Contratos de Fechas (AudFact)

### ðŸ”µ Architecture / Bugfix

- **RefactorizaciÃ³n de Contratos de Fechas**: Se eliminÃ³ la complejidad dinÃ¡mica en el manejo de fechas en `InvoicesModel` para garantizar que el contrato `dateTo` sea obligatorio en toda la cadena de ejecuciÃ³n, previniendo errores de comparaciÃ³n `NULL` en SQL Server.
  - **Modelos (`InvoicesModel`)**: Se eliminÃ³ el cÃ³digo muerto relacionado con la lÃ³gica de fechas dinÃ¡mica y se actualizÃ³ la firma de `getInvoices` para requerir `string $dateTo`.
  - **Controladores (`InvoicesController`, `AuditController`)**: ImplementaciÃ³n de autocompletado para `dateTo` cuando el parÃ¡metro viene vacÃ­o, usando `dateFrom`.
  - **Servicios (`AuditBatchOrchestrator`, `BatchJobStore`)**: ActualizaciÃ³n de firmas para eliminar nulabilidad de `$dateTo` y requerir tipos estrictos en todo momento.
  - **Tests**: Reescritura completa de los tests en `InvoicesModelTest`, `InvoicesControllerTest`, y `AuditControllerTest` para validar los nuevos contratos. Se corrigiÃ³ una regresiÃ³n que causaba que `testResultDetailReturnsPersistedAuditDetail` fallara al no encontrar el mÃ©todo `resultDetail` en el controlador (se agregÃ³ nuevamente el mÃ©todo faltante).

## [2026-05-20] - Hotfix: Conectividad Frontend-to-Backend en ProducciÃ³n y server-only

### ðŸŸ¢ Infrastructure / Bugfix

- **INFRA-002**: SoluciÃ³n definitiva a la conectividad entre el frontend Next.js y el backend PHP-FPM/Nginx en producciÃ³n.
  - **EvitaciÃ³n del Bucle Local de Red**: Configurado enrutamiento directo contenedor-a-contenedor a travÃ©s de la red interna de Docker (`http://nginx`) para llamadas SSR y componentes de servidor (RSC/SSR) en el frontend.
  - **ResoluciÃ³n de Error de CompilaciÃ³n**: Se corrigiÃ³ el error estÃ¡tico de compilaciÃ³n `You're importing a component that needs "server-only" which is not supported in the pages/ directory` en `frontend/lib/api/client.ts`. Se eliminÃ³ la importaciÃ³n estÃ¡tica de `@/lib/api/server-config` en favor de la lectura dinÃ¡mica inline de `process.env.INTERNAL_API_URL`.
  - **Pipeline de Secrets robustecido**: Integrado pipeline automÃ¡tico de GitHub Actions para inyectar `INTERNAL_API_URL=http://nginx` en el workflow de despliegue productivo y sincronizaciÃ³n de secretos de producciÃ³n locales.
  - **Archivos Modificados**: `frontend/lib/api/client.ts`, `.github/workflows/deploy-production.yml`.
  - **VerificaciÃ³n**: ConfirmaciÃ³n E2E en producciÃ³n vÃ­a SSH en `172.16.0.3` con respuestas exitosas (200 OK) en `/api/backend/health` y `/api/backend/clients` a travÃ©s del puerto `3100`.

## [2026-05-20] - Clean Rebuild: Service Oriented Pipeline Phase 5

### ðŸ”µ Architecture / Refactor

- **AUDIT-026**: CulminaciÃ³n de la refactorizaciÃ³n arquitectÃ³nica del pipeline de auditorÃ­a orientada a servicios (Fase 5).
  - **ExtracciÃ³n de LÃ³gica**: LÃ³gica legacy extraÃ­da de `AuditFindingRules` hacia los nuevos servicios `VisualCheckEvaluator` y `FieldValueResolver`.
  - **MÃ©tricas Independientes**: CreaciÃ³n de `AuditTimingSummarizer` para calcular latencias en el ciclo de agregaciÃ³n.
  - **Limpieza de Delegados**: Eliminados mÃ©todos estÃ¡ticos obsoletos `isFailureResult` y `isDiscrepancyResult` en favor del enum tipado `AuditFindingResult::tryFrom()->isFailure()`.
  - **EncapsulaciÃ³n Final**: SimplificaciÃ³n de `AuditAggregationWorker` delegando la validaciÃ³n del schema, normalizaciÃ³n, severidad y latencias.
  - **Persistencia Aislada**: SimplificaciÃ³n de `ResponseIADiskStore`.
  - **ValidaciÃ³n E2E**: EjecuciÃ³n exitosa de la suite completa (244 tests), asegurando 0 regresiones.
  - **Archivos Modificados**: `AuditFindingRules.php`, `RulesEvaluationWorker.php`, `AuditAggregationWorker.php`, `ResponseIADiskStore.php`.
  - **Archivos Creados**: `VisualCheckEvaluator.php`, `FieldValueResolver.php`, `AuditTimingSummarizer.php`.

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizada `plans/architecture.md` con los nuevos servicios del orquestador. Skills y tareas actualizadas.

## [2026-05-15] - Clean Rebuild: Hardening de Pipeline y ErradicaciÃ³n de Legacy

### ðŸ§¹ Cleanup / Refactor

- **PIPELINE-CLEAN-REBUILD**: EjecuciÃ³n estricta de `clean-rebuild-policy` en el pipeline de auditorÃ­a.
  - **EliminaciÃ³n de CÃ³digo Muerto**: Se removiÃ³ el campo obsoleto `confidence` del schema JSON de `ArticleSemanticMatchJudge` y la lÃ³gica hÃ­brida dependiente (`isConservativeMatch()`). Se eliminÃ³ `responseMimeType` de `GeminiConfig` al estar desfasado con Gemini 3.1. Se erradicÃ³ el estado legacy `AMBIGUOUS` de `ExtractionState`.
  - **Estabilidad de Hallazgos**: Se eliminÃ³ la keyword 'confianza' de `AuditFindingRules::observationRequiresManualReview` para evitar falsos positivos de revisiÃ³n manual.
  - **EstandarizaciÃ³n SemÃ¡ntica**: Se renombrÃ³ el array interno `_evidencia` a `extraction_meta` en `DocumentPolicyEngine`. Se documentÃ³ claramente la diferencia entre `error` y `failed` en `AuditStateStore`.
  - **ResoluciÃ³n de Error TÃ©cnico**: Se corrigiÃ³ un fatal error en CLI PHP 8.1 causado por una constante en `JsonRedisStoreTrait`, migrÃ¡ndola a `protected static string`.
  - **SincronizaciÃ³n de Versiones**: Las versiones por defecto de los extractores en `DocumentExtractionWorker` y `AuditEvent` se sincronizaron con `v1` (eliminando cualquier dependencia futura a `v2-identity-split`).
  - **ValidaciÃ³n E2E**: 236 tests ejecutados, todos pasando (10 skipped), confirmando 0 regresiones.
  - **Archivos Modificados**: `GeminiConfig.php`, `ExtractionState.php`, `ArticleSemanticMatchJudge.php`, `AuditFindingRules.php`, `DocumentPolicyEngine.php`, `DocumentExtractionContractBuilder.php`, `AuditStateStore.php`, `AuditEvent.php`, `AuditDataService.php`, `DocumentExtractionWorker.php`, `JsonRedisStoreTrait.php`, `BatchJobStore.php`, `GeminiConfigTest.php`, `DocumentAuditOrchestratorTest.php`.

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizada la documentaciÃ³n de `AGENTS.md` y `.env` removiendo referencias a `GEMINI_RESPONSE_MIME`. Evaluada `audfact-audit-gemini`, que se mantiene vigente con el esquema limpio de la v1.

## [2026-05-13] - EliminaciÃ³n de Artefactos IA en ProducciÃ³n

### ðŸ”’ Security / Infrastructure

- **INFRA-001**: EliminaciÃ³n de volÃºmenes `responseIA/` del compose productivo.
  - **Problema**: `docker-compose.prod.yml` montaba `./responseIA:/var/www/html/responseIA` en los servicios `php`, `worker-extraction` y `worker-policy`. Aunque el cÃ³digo PHP (`ResponseIADiskStore`, lÃ­nea 46) ya impedÃ­a la escritura en `APP_ENV !== 'development'`, Docker creaba el directorio vacÃ­o en el host al levantar los contenedores.
  - **CorrecciÃ³n**: Eliminados 3 mounts de volumen del compose productivo. Solo `./logs:/var/www/html/logs` persiste como mount en producciÃ³n.
  - **DocumentaciÃ³n sincronizada**: `plans/docker-operations.md` (secciÃ³n Precauciones), `README.md` (secciÃ³n ProducciÃ³n) actualizados para reflejar que `responseIA/` es exclusivo de desarrollo.
  - **Archivos modificados**: `docker-compose.prod.yml`, `plans/docker-operations.md`, `README.md`
  - **ValidaciÃ³n**: Verificado que `responseIA/` sigue presente en `docker-compose.yml` (desarrollo), `.dockerignore` (excluido del build context) y `.gitignore`.

## [2026-05-11] - Infraestructura & DocumentaciÃ³n Visual

### Docs / Diagrams

- **ARCH-DIAGRAMS**: ActualizaciÃ³n completa de `plans/architecture-diagrams.md` para reflejar la arquitectura **Event-Driven** actual (C4 Model Nivel 1, 2 y 3).
- **Architecture Walkthrough**: CreaciÃ³n de un walkthrough interactivo con diagramas PNG generados vÃ­a `mmdc` (Mermaid CLI) para facilitar la inducciÃ³n tÃ©cnica.
- **Secrets Sync**: SincronizaciÃ³n de secretos de producciÃ³n desde el entorno local `.env` hacia GitHub Secrets para habilitar el despliegue automÃ¡tico.

## [2026-05-11] - Skill de Operaciones de Produccion

### Docs / Ops

- **PROD-OPS-SKILL**: Creada la skill `audfact-production-ops` para que agentes accedan por SSH al servidor LAN `admon@172.16.0.3`, ejecuten diagnosticos seguros y sigan runbooks de deploy/rollback con GitHub Actions self-hosted runner.
  - **Guardrails**: La skill prohibe persistir passwords o imprimir secrets y exige aprobacion explicita para acciones con impacto.
  - **Automatizacion**: Agregado `Invoke-AudFactProdSsh.ps1`, wrapper PowerShell con OpenSSH explicito y `SSH_ASKPASS` temporal.
  - **Catalogo**: Sincronizados `CATALOG.md`, `catalog.json`, `aliases.json`, `bundles.json`, `validation-baseline.json`, `AGENTS.md` y `CLAUDE.md`.

## [2026-05-08] â€” OptimizaciÃ³n: ReducciÃ³n de Payload de ExtracciÃ³n (Gemini v1)

### âš¡ Performance / Cleanup

- **AUDIT-023**: EliminaciÃ³n de metadata redundante en el motor de extracciÃ³n Gemini.
  - **Poda de Schema**: Se eliminaron los campos `confianza`, `evidencia` y `ubicacion` del JSON schema generado por `DocumentExtractionContractBuilder`. Esto reduce el tamaÃ±o de la respuesta y el consumo de tokens.
  - **SimplificaciÃ³n DTO**: Refactorizado `ExtractedEvidence` para remover los atributos `confidence`, `justification` y `location`. El DTO ahora transporta exclusivamente la informaciÃ³n decisional y es retrocompatible ignorando claves legacy.
  - **Limpieza de NormalizaciÃ³n**: Removida lÃ³gica obsoleta en `DocumentNormalizer` que procesaba los campos descartados.
  - **ActualizaciÃ³n de CÃ³digo Base**: Modificados los comentarios y docblocks en `DocumentPolicyEngine` para reflejar la nueva estructura simplificada.
  - **ValidaciÃ³n**: `DocumentNormalizerTest` actualizado para validar la ausencia de los campos eliminados (191 tests exitosos).
  - **Archivos modificados**: `DocumentExtractionContractBuilder.php`, `ExtractedEvidence.php`, `DocumentNormalizer.php`, `DocumentPolicyEngine.php`, `tests/.../DocumentNormalizerTest.php`

## [2026-05-05] â€” Hardening de NormalizaciÃ³n: Cierre de Brechas Anti-Glosa (NORM-001)

### ðŸ”’ Hardening / Bugfix

- **NORM-001**: Cierre de 3 brechas de normalizaciÃ³n que podÃ­an generar falsos `VALOR_DISTINTO` y consecuentes glosas injustificadas.

  **Componente 1 â€” Tabla completa de aliases `IDENTITY_DOC_TYPE`** (`AuditFindingRules`):
  - Cobertura ampliada de ~30% a ~100% de los tipos de documento RIPS/BDUA colombianos.
  - Se cubren ahora los 11 tipos oficiales: CC, TI, CE, RC, PA, PE/PEP, PPT, MS, AS, NUIP, SC.
  - Antes: solo CC y variantes de "CÃ©dula de CiudadanÃ­a". Ahora: "Tarjeta de Identidad" â†’ TI, "CÃ©dula de ExtranjerÃ­a" â†’ CE, "Pasaporte" â†’ PA, "PEP" â†’ PE, etc.
  - Implementado como `private const IDENTITY_DOC_ALIASES` en vez de `match` â€” O(1) lookup, extensible sin tocar lÃ³gica.

  **Componente 2 â€” `stripAccents()` determinÃ­stico**:
  - Antes: dependÃ­a exclusivamente de `iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE')` â€” frÃ¡gil en contenedores Alpine sin locale configurada.
  - Ahora: `strtr()` con tabla explÃ­cita de 40+ caracteres como estrategia primaria. `iconv` como fallback solo para caracteres Unicode exÃ³ticos fuera de la tabla.
  - Elimina la posibilidad de que acentos persistan como diferencias en la comparaciÃ³n textual.

  **Componente 3 â€” Parser de fechas narrativas en espaÃ±ol** (`normalizeDateToIso`):
  - Nuevo mÃ©todo privado `parseSpanishNarrativeDate()` como fallback tras parseo numÃ©rico.
  - Soporta: "4 de mayo de 2026", "Mayo 4, 2026", "4-mayo-2026", "4 may 2026", abreviaciones estÃ¡ndar.
  - `checkdate()` valida que la fecha sea real (ej: "30 de febrero" â†’ `null`).

  **Tests aÃ±adidos** (64 unitarios NORM-001 + 3 integraciÃ³n):
  - `tests/Services/Audit/AuditFindingRulesNormalizationTest.php` â€” 64 tests con DataProviders.
  - `tests/Services/Audit/Events/DocumentPolicyEngineTest.php` â€” 3 tests end-to-end NORM-001.
  - Resultado: 94/94 âœ…, cero regresiones en tests preexistentes.

  **Archivos modificados**: `AuditFindingRules.php`.
  **Archivos creados**: `tests/Services/Audit/AuditFindingRulesNormalizationTest.php`.

## [2026-05-04] â€” DepuraciÃ³n: CÃ³digo Muerto y Drift Documental (ARCH-002)

### ðŸ§¹ Cleanup

- **ARCH-002**: EliminaciÃ³n de cÃ³digo muerto y correcciÃ³n de drift documental en `plans/architecture.md`.
  - **Archivo eliminado**: `ClientConfigurationService.php` â€” fachada hueca sin consumidores (0 imports en todo el proyecto). Era un pass-through 1:1 sobre `AuditConfigModel`, creado en AUDIT-022 pero nunca integrado en el pipeline ni en controllers.
  - **Drift corregido en `architecture.md`**: Eliminada referencia fantasma a `GeminiCircuitBreaker.php` (circuit breaker fue inlineado en `GeminiGateway` en AUDIT-013). Agregada referencia faltante a `GeminiCallMetrics.php`. Corregida ruta `Debug/ResponseIADiskStore.php` â†’ `ResponseIADiskStore.php` (el subdirectorio `Debug/` nunca existiÃ³).
  - **Archivos eliminados**: `app/Services/Audit/ClientConfigurationService.php`
  - **Archivos modificados**: `plans/architecture.md`

## [2026-05-03] â€” Clean Controller: DelegaciÃ³n de OrquestaciÃ³n y ConfiguraciÃ³n (AUDIT-022)

### ðŸ”µ Architecture / Refactor

- **AUDIT-022**: RefactorizaciÃ³n de `AuditController` hacia el patrÃ³n _Thin Controller_, delegando la lÃ³gica de negocio a servicios especializados.
  - **`AuditBatchOrchestrator`**: Creado para encapsular el encolamiento asÃ­ncrono, la reserva de slots concurrentes en Redis (`BatchJobStore`), la inicializaciÃ³n del estado (`AuditStateStore`) y el rollback transaccional en caso de fallos de persistencia.
  - **`ClientConfigurationService`**: Creado para abstraer la consolidaciÃ³n dinÃ¡mica de la configuraciÃ³n de auditorÃ­a (mezcla de campos hardcodeados y visuales de la DB) y su persistencia.
  - **Resultado**: El controlador `AuditController` redujo su tamaÃ±o y complejidad drÃ¡sticamente (de 614 a 427 lÃ­neas). Las responsabilidades transaccionales ahora residen en clases testeables e independientes.
  - **Fix adicional**: Corregido bug en `InvoicesModelTest` donde las pruebas fallaban al depender de lÃ³gica condicional obsoleta (`$dateConditionD`).
  - **ValidaciÃ³n**: 100% verde (174/174 tests, 568 assertions).
  - **Archivos creados**: `AuditBatchOrchestrator.php`, `ClientConfigurationService.php`.
  - **Archivos modificados**: `AuditController.php`, `AuditControllerTest.php`, `InvoicesModel.php`, `InvoicesModelTest.php`.

## [2026-05-03] â€” Clean Rebuild: ErradicaciÃ³n de Legacy en Pipeline (AUDIT-021)

### ðŸ§¹ Cleanup / Refactor

- **AUDIT-021**: EliminaciÃ³n completa de compatibilidad retroactiva legacy en la capa de normalizaciÃ³n y polÃ­ticas, asumiendo un flujo estrictamente "shape v1" determinista.
  - **`DocumentNormalizer`**: Eliminado el comportamiento hÃ­brido en `normalizeFieldWithLog` y borrado de la lÃ³gica y logs de `legacy_scalar_wrapped_v1`. Se simplificÃ³ `isEmptyRow` asumiendo arrays `['valor']`.
  - **`DocumentPolicyEngine`**: Eliminado el mÃ©todo `unwrapV1()` hÃ­brido, haciendo acceso directo a los arrays v1 inyectados en la extracciÃ³n.
  - **Resultado**: CÃ³digo mÃ¡s limpio, directo y libre de capas de traducciÃ³n ("por si acasos"), ciÃ±Ã©ndose al MVP. Se eliminÃ³ la capacidad de procesar payloads antiguos, lo cual es correcto dado que el contrato actual de Gemini siempre devuelve v1.
  - **ValidaciÃ³n**: Los tests `GoldenSetReplayTest` (asÃ­ como unitarios de `DocumentNormalizer` y `DocumentPolicyEngine`) fueron adecuados y pasaron exitosamente.
  - **Archivos modificados**: `DocumentNormalizer.php`, `DocumentPolicyEngine.php`, `DocumentNormalizerTest.php`, `DocumentPolicyEngineTest.php`, `golden_D65260408592.json`.

## [2026-05-02] â€” Clean Code Pipeline: Enums Centralizadores (AUDIT-020)

### ðŸ”µ Architecture / Refactor

- **AUDIT-020**: EliminaciÃ³n de constantes duplicadas y mÃ©todos redundantes en el pipeline de auditorÃ­a. Sin cambios en API pÃºblica, contratos de eventos ni respuestas REST.
  - **Nuevo enum** `DocumentQuality` (`legible/parcialmente_legible/ilegible`) reemplaza la constante privada `DOCUMENT_QUALITY_ENUM` que existÃ­a duplicada en `DocumentExtractionWorker`, `DocumentNormalizer` y `DocumentPolicyEngine`. Incluye `fromString()` (con validaciÃ³n), `tryFromString()`, `isLegible()` y `preventsConclusion()`.
  - **Nuevo enum** `AuditFindingResult` (`COINCIDE/VALOR_DISTINTO/NO_ENCONTRADO/OMITIDO/NO_CONCLUYENTE`) reemplaza las constantes privadas `RESULT_*` que existÃ­an duplicadas en `DocumentPolicyEngine` (5), `RulesEvaluationWorker` (3) y `AuditFindingRules` (3). Incluye `isFailure()`, `isDiscrepancy()`, `isInconclusive()`, `isSkipped()`.
  - **`AuditFindingRules`**: eliminadas constantes `RESULT_*` y listas `FAILURE_RESULTS`/`DISCREPANCY_RESULTS` â†’ delegaciÃ³n a `AuditFindingResult`. Agregados helpers estÃ¡ticos compartidos: `normalizeNullableString()` y `normalizeToken()`.
  - **`DocumentPolicyEngine`**: eliminadas 5 constantes `RESULT_*`, `DOCUMENT_QUALITY_ENUM`, `normalizeNullableString()` privado, `normalizeIdentityDocumentTypeToken()` privado (duplicado de `normalizeToken()` de `DocumentNormalizer`), y parÃ¡metro muerto `$documentType` de `evaluateField()`.
  - **`DocumentNormalizer`**: eliminadas `DOCUMENT_QUALITY_ENUM`, `normalizeNullableString()` privado, `normalizeToken()` privado â†’ delegan a `AuditFindingRules`.
  - **`DocumentExtractionWorker`**: eliminada `DOCUMENT_QUALITY_ENUM` â†’ `DocumentQuality::fromString()`.
  - **`RulesEvaluationWorker`**: eliminadas 3 constantes `RESULT_*` â†’ `AuditFindingResult::*->value`.
  - **Resultado**: 15 definiciones duplicadas eliminadas (5 constantes Ã— 3 clases). Todos los valores de string son idÃ©nticos al contrato anterior â€” backward compatibility total.
  - **ValidaciÃ³n**: 88/88 tests, 330 assertions, 0 regresiones, sin modificaciÃ³n de tests.
  - **Archivos creados**: `app/Services/Audit/DocumentQuality.php`, `app/Services/Audit/AuditFindingResult.php`
  - **Archivos modificados**: `AuditFindingRules.php`, `DocumentPolicyEngine.php`, `DocumentNormalizer.php`, `DocumentExtractionWorker.php`, `RulesEvaluationWorker.php`

## [2026-05-02] â€” FormalizaciÃ³n de Tipos de Valor Auditables (AuditFieldValueType)

### ðŸ”µ Architecture / Refactor

- **AUDIT-019**: SeparaciÃ³n formal de "tipo de comparaciÃ³n" (`AuditComparisonType`: E/S/B/V) y "tipo de dato" (`AuditFieldValueType`: text/date/quantity/money/identity_doc_type).
  - **Nuevo enum** `AuditFieldValueType` con factory `fromFieldName()` que consolida 4 heurÃ­sticas dispersas (`str_starts_with('Fecha')`, `str_starts_with('Cantidad')`, `str_starts_with('Vlr')`, `in_array(['TipoDocumentoPaciente', 'TipoDocumentoMedico'])`) en un Ãºnico punto de decisiÃ³n.
  - **MÃ©todos auxiliares**: `isNumericForSchema()` (reemplaza `isNumberField()`), `isQuantitySummable()` (reemplaza `isQuantityField()` en resoluciÃ³n de valores).
  - **DocumentPolicyEngine**: `normalizeForComparison()` refactorizado de cascada if/else a `match` expression. MÃ©todo privado `isIdentityDocumentTypeField()` eliminado. `resolveDocumentValue()`, `resolveSourceTruthValue()` y `evaluateBusinessField()` usan `AuditFieldValueType` directamente.
  - **DocumentExtractionContractBuilder**: `schemaTypeForField()` delega a `isNumericForSchema()`.
  - **AuditComparisonType**: `isDateField()`, `isQuantityField()`, `isNumberField()` marcados `@deprecated` como puentes que delegan a `AuditFieldValueType` â€” backward compatibility total para `DocumentNormalizer`.
  - **Resultado**: Refactoring puramente interno. API pÃºblica, contratos de eventos, respuestas REST y hallazgos persistidos no cambian.
  - **ValidaciÃ³n**: 88/88 tests, 330 assertions, 0 regresiones, sin modificaciÃ³n de tests.
  - **Archivos creados**: `app/Services/Audit/AuditFieldValueType.php`
  - **Archivos modificados**: `AuditComparisonType.php`, `DocumentPolicyEngine.php`, `DocumentExtractionContractBuilder.php`

### ðŸ“š Documentation / Skills

- **DOCS-SYNC**: Skill `audfact-audit-gemini` actualizada con `AuditFieldValueType` en tabla de archivos clave, regla 2 y referencias.

## [2026-05-01] â€” Limpieza Dead Code y Wrappers Redundantes (Pipeline)

### ðŸ§¹ Cleanup / Refactor

- **QUAL-001**: Eliminado `TYPE_EXTRACTION_FAILED` â€” constante declarada y ruteada sin productor ni consumer en todo el codebase.
  - Archivos modificados: `AuditEvent.php`, `AuditEventPublisher.php`
- **QUAL-002**: Limpieza de referencias fantasma a clases eliminadas en refactors AUDIT-013/014.
  - `FieldClassifier` eliminado de `AuditSeverity.php` (docblock) y SKILL.md (tabla de archivos)
  - `DocumentNormalizationWorker` â†’ `DocumentNormalizer` en AGENTS.md y SKILL.md
  - `AuditResultAggregator` â†’ `AuditAggregationWorker` en AGENTS.md
  - `InternalAuditApiClient` â†’ `AuditDataService` + `AttachmentDownloadService` en `plans/architecture.md` y SKILL.md
  - `extraction_failed` eliminado de tabla de streams en SKILL.md
  - `FieldClassifier` agregado al banner de obsolescencia de `audit-workflow.md`
- **Wrappers eliminados en `DocumentPolicyEngine`**:
  - `shouldSkipByCondition()` â€” wrapper de 1 lÃ­nea que delegaba a `AuditFindingRules::shouldSkipByCondition()`. Docblock migrado al mÃ©todo fuente de verdad.
  - `normalizeVisualSeverity()` â€” duplicaba `AuditSeverity::fromInput()->value`. Reemplazado por llamada directa al enum.
  - Archivos modificados: `DocumentPolicyEngine.php`, `AuditFindingRules.php`
- **Deuda documentada (fuera de scope)**: `normalizeDocumentType()` en PolicyEngine (semÃ¡ntica `iconv` vs `strtr` requiere tests), parÃ¡metro muerto `$documentType` en `evaluateField()`.

## [2026-04-28] â€” Docs Sync: Pipeline event-driven & TipoCampo

### ðŸ“š Documentation / Skills

- **DOCS-SYNC-002**: SincronizaciÃ³n tras detectar drift acumulado contra refactors AUDIT-013/014/015/016 y validaciÃ³n contra el caso golden `T38250701547` (NitSec 2426).
  - **Skill `audfact-audit-gemini`**: bootstrap unificado a `bin/audit-worker.php <rol>` (era lista de 5 binarios consolidados en AUDIT-015), eliminadas filas de archivos fusionados (`DocumentNormalizationWorker`, `AuditResultAggregator`, `ExtractionCache`, `SchemaBuilder` â€” AUDIT-014), corregido naming TipoCampo (el enum `AuditComparisonType::fromTipoCampo()` mapea `E` como default â†’ `EXACT`; el cÃ³digo `D` no existe), eliminada regla "factor de empaque NitSec=2426 â‰¤ 5 unidades / `ACEPTADO_POR_EMPAQUE`" (no implementada en cÃ³digo), agregadas secciones para mecanismo `omitirSi` (`fdv_has`/`fdv_missing`/`doc_quality`), agregaciÃ³n de items en reglas `B` (sumatoria pre-comparaciÃ³n) y contrato real de hallazgo, nota tÃ©cnica sobre thinking tokens en Gemini 3.x, removida referencia al `PLANNING_AudFact_AuditPipelineCleanRebuild_v1.0.md` eliminado en AUDIT-016.
  - **Skill `audfact-project-overview`**: reemplazado el flujo monolÃ­tico (`AuditOrchestrator.auditInvoice` + `EmbeddingGateway` + `RuleEngine` + `AuditPersistenceService`) por el flujo event-driven actual (orchestrator â†’ extraction â†’ normalizer â†’ policy â†’ aggregator); conteos actualizados (8â†’11 controllers, 6â†’7 models, 11â†’22 archivos en `Services/Audit`); endpoints 17â†’22 con `audit-config`, DLQ y timings; patrones actualizados (Template Method, Lua scripts, Builder dinÃ¡mico).
  - **`CATALOG.md`**: eliminada fila `app/Services/Audit/AuditOrchestrator.php` (no existe), agregada `Pipeline/DocumentAuditOrchestrator.php` y wildcard `Pipeline/*.php`; descripciÃ³n y triggers de `audfact-audit-gemini` actualizados.
  - **`AGENTS.md`**: corregido namespace `Events/ â†’ Pipeline/` en archivos crÃ­ticos del pipeline; reemplazada referencia a `AuditPromptBuilder.php` (eliminado) por construcciÃ³n dinÃ¡mica del schema/prompts en `DocumentAuditOrchestrator` y `DocumentExtractionWorker`.
  - **TODO de negocio**: la regla "factor de empaque â‰¤ 5 unidades para NitSec=2426 con warning `ACEPTADO_POR_EMPAQUE`" se eliminÃ³ de la skill por no estar implementada (0 hits en cÃ³digo). Si el negocio aÃºn la requiere, debe registrarse como nuevo ticket de implementaciÃ³n (puede vivir en `DocumentPolicyEngine` o como `omitirSi` en el `audit-config` de 2426).
  - **Drift residual fuera de alcance**: la carpeta `tests/Services/Audit/Events/` no fue renombrada a `Pipeline/` cuando el cÃ³digo de producciÃ³n se renombrÃ³ (AUDIT-013). Pendiente como tarea separada de testing.

## [2026-04-28] â€” Docs Sync: Perfiles Gemini y Fallback SemÃ¡ntico

### ðŸ“š Documentation / Skills

- **DOCS-SYNC**: SincronizaciÃ³n documental posterior a la correcciÃ³n del pipeline Gemini.
  - **Skills actualizadas**: `audfact-audit-gemini` documenta `GeminiConfig`, `SemanticMatchJudge`, mÃ©tricas Gemini por tarea, perfiles `GEMINI_EXTRACTION_*` / `GEMINI_SEMANTIC_*`, fallback limpio y no-cache de fallos transitorios.
  - **Runtime actualizado**: `audfact-runtime-docker` documenta que PHP/workers usan cÃ³digo baked en imagen y requieren rebuild/recreate tras cambios de backend.
  - **DocumentaciÃ³n humana verificada**: `AGENTS.md` ya contiene el catÃ¡logo de variables Gemini por tarea; `CHANGELOG.md` ya registra el cambio user-facing.
  - **ValidaciÃ³n base**: Golden Case `T38250701547` mantiene `manual_review`, 34 coincidencias, 1 discrepancia y 1 no concluyente; la respuesta ya no persiste errores tÃ©cnicos de Gemini.

## [2026-04-28] â€” OptimizaciÃ³n de Performance: Pro-Parallel (82s â†’ 34s)

### âš¡ Performance / Infrastructure

- **AUDIT-018**: OptimizaciÃ³n masiva de latencia en el pipeline de auditorÃ­a sin pÃ©rdida de calidad.
  - **Paralelismo**: Escalado de `worker-extraction` de 1 a **5 rÃ©plicas** en `docker-compose.yml`. Esto permite que los adjuntos de una factura (promedio 3) se procesen simultÃ¡neamente en lugar de secuencialmente.
  - **ConfiguraciÃ³n Pro-Optimized**: Uso de `gemini-3.1-pro-preview` con `GEMINI_MEDIA_RESOLUTION=medium`. La reducciÃ³n de resoluciÃ³n acelera el procesamiento de la API de Gemini sin degradar la precisiÃ³n en campos crÃ­ticos (CIE-10, firmas).
  - **Resultado**: ReducciÃ³n del tiempo total de auditorÃ­a de **82 segundos a 34 segundos** (mejora del 58%) para una factura estÃ¡ndar de 3 documentos escaneados.
  - **Archivos modificados**: `docker-compose.yml`, `.env`, `.env.example`, `app/Services/Audit/GeminiConfig.php`.

## [2026-04-27] â€” Limpieza de artefactos muertos del repositorio

### ðŸ§¹ Cleanup

- **AUDIT-016**: EliminaciÃ³n de documentaciÃ³n obsoleta, variables fantasma y archivos dead del repositorio.
  - **Archivos raÃ­z eliminados**: `ASSESSMENT_AudFact_AuditPipeline_v1.0.md` (66KB), `PLANNING_AudFact_AuditPipelineCleanRebuild_v1.0.md` (67KB), `REPRODUCIBILITY_FRAMEWORK.md` (7KB), `CHANGELOG.md` (duplicado de `plans/changelog.md`), `.env.dev` (sin consumidor).
  - **Directorio eliminado**: `tmp/` (3 JPGs de prueba manual), `app/Services/prompts/` (5 archivos de prompts legacy: v1-v4 + philosophy).
  - **Variables fantasma eliminadas**: `GEMINI_THINKING_LEVEL` (sin consumidor PHP), `GEMINI_EMBEDDING_MODEL` (nunca implementado), `SEMANTIC_THRESHOLD_DEFAULT` (hardcoded en `AuditComparisonType`), `AUDIT_FDV_TTL` (sin consumidor).
  - **Variables sincronizadas**: `AUDIT_VERSION_EXTRACTOR`, `AUDIT_VERSION_NORMALIZER`, `AUDIT_VERSION_RULES` agregadas a `.env` (faltaban, son consumidas por `AuditEvent.php`).
  - **Resultado neto**: âˆ’8 archivos raÃ­z, âˆ’8 archivos en subdirectorios, âˆ’4 variables fantasma, +3 variables sincronizadas.

## [2026-04-27] â€” ConsolidaciÃ³n de Bootstrap Scripts (`bin/`)

### ðŸ”µ Architecture / Refactor

- **AUDIT-017**: ImplementaciÃ³n de extracciÃ³n selectiva para documentos prescriptivos (FORMULA MEDICA, RECETA, etc.). El `DocumentExtractionWorker` ahora inyecta en el prompt de Gemini la lista de artÃ­culos efectivamente dispensados (segÃºn la FDV), limitando la extracciÃ³n a Ã­tems relevantes y reduciendo el ruido/consumo de tokens en >90% (ej. 2 Ã­tems extraÃ­dos en lugar de 21).
- **AUDIT-015**: ConsolidaciÃ³n de los scripts ejecutables de los workers en un Ãºnico launcher.
  - **FusiÃ³n `bin/audit-*-worker.php` â†’ `bin/audit-worker.php`**: Se eliminaron 5 scripts de bootstrap casi idÃ©nticos y se reemplazaron por un Ãºnico launcher que usa un registry de configuraciÃ³n.
  - El nuevo launcher recibe el nombre del worker como primer argumento CLI (ej: `php bin/audit-worker.php orchestrator`).
  - **Resultado neto**: âˆ’4 archivos (5â†’1). CentralizaciÃ³n de carga de variables de entorno y manejo de seÃ±ales POSIX.
  - **Archivos eliminados**: `bin/audit-orchestrator-worker.php`, `bin/audit-extraction-worker.php`, `bin/audit-normalizer-worker.php`, `bin/audit-policy-worker.php`, `bin/audit-aggregator-worker.php`
  - **Archivos aÃ±adidos**: `bin/audit-worker.php`
  - **Archivos modificados**: `docker-compose.yml` (actualizaciÃ³n de los `command:` de cada servicio).
  - **ValidaciÃ³n E2E**: `T38250701547` procesado correctamente con score idÃ©ntico (15) tras reconstrucciÃ³n de contenedores.

## [2026-04-27] â€” ConsolidaciÃ³n Pipeline: 17 â†’ 13 archivos

### ðŸ”µ Architecture / Refactor

- **AUDIT-014**: ConsolidaciÃ³n del Ã¡rbol `app/Services/Audit/Pipeline/` mediante fusiÃ³n de clases con relaciÃ³n 1:1 exclusiva:
  - **F1: `DocumentNormalizationWorker` â†’ `DocumentNormalizer`**: El thin wrapper (88 lÃ­neas) se eliminÃ³. `DocumentNormalizer` ahora extiende `AuditEventConsumer` directamente, actuando como worker autocontenido.
  - **F2: `AuditResultAggregator` â†’ `AuditAggregationWorker`**: Los mÃ©todos de agregaciÃ³n (normalizaciÃ³n de hallazgos, resoluciÃ³n de status final, severidad) se absorbieron como mÃ©todos privados del worker. Ãšnico consumidor.
  - **F4: `ExtractionCache` â†’ `DocumentExtractionWorker`**: Los mÃ©todos de cache Redis por `document_hash` se absorbieron como mÃ©todos privados del worker. Ãšnico consumidor.
  - **F5: `SchemaBuilder` â†’ `DocumentAuditOrchestrator`**: La construcciÃ³n del function declaration Gemini se absorbiÃ³ en el orchestrator. `normalizeName()` se mantiene pÃºblico estÃ¡tico.
  - **Descartada**: FusiÃ³n de `AuditFindingRules` â€” utilidad compartida por 3+ clases (PolicyEngine, RulesEvaluationWorker, AggregationWorker).
  - **Resultado neto**: âˆ’4 archivos (17â†’13), âˆ’24% de archivos, sin pÃ©rdida funcional.
  - **Archivos eliminados**: `DocumentNormalizationWorker.php`, `AuditResultAggregator.php`, `ExtractionCache.php`, `SchemaBuilder.php`
  - **Archivos modificados**: `DocumentNormalizer.php`, `AuditAggregationWorker.php`, `DocumentExtractionWorker.php`, `DocumentAuditOrchestrator.php`, `bin/audit-normalizer-worker.php`
  - **ValidaciÃ³n E2E**: `T38250701547` â†’ `risk_score:15`, `coincidencias:34`, `discrepancias:1` (idÃ©ntico a pre-refactorizaciÃ³n)

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Actualizado `plans/architecture.md` con la estructura consolidada de 13 archivos. Actualizado `plans/changelog.md`.

## [2026-04-27] â€” ReestructuraciÃ³n Deep: app/Services/Audit

### ðŸ”µ Architecture / Refactor

- **AUDIT-013**: ReestructuraciÃ³n profunda del Ã¡rbol `app/Services/Audit`:
  - **Rename `Events/` â†’ `Pipeline/`**: El namespace genÃ©rico `Events` se renombrÃ³ a `Pipeline` para reflejar con precisiÃ³n su responsabilidad (pipeline event-driven de auditorÃ­a).
  - **FusiÃ³n `FieldStructure` â†’ `AuditComparisonType`**: Los 6 mÃ©todos estÃ¡ticos de detecciÃ³n de tipo por convenciÃ³n (fechas, cantidades, umbrales semÃ¡nticos) se integraron directamente en el enum `AuditComparisonType`. âˆ’1 archivo.
  - **FusiÃ³n `GeminiGatewayFactory` â†’ `GeminiConfig::fromEnv()` + `GeminiGateway::create()`**: La factory separada se absorbiÃ³ como mÃ©todo estÃ¡tico en las clases que configuran e instancian el gateway. âˆ’1 archivo.
  - **`AuditFindingRules` â†’ mÃ©todos estÃ¡ticos**: Eliminadas 3 instanciaciones innecesarias (`new AuditFindingRules()`) en `DocumentPolicyEngine`, `RulesEvaluationWorker` y `AuditResultAggregator`.
  - **Resultado neto**: De 26 archivos dispersos a 22 archivos organizados en 2 subcarpetas (`Pipeline/`, `Debug/`).

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Reconstruido `plans/architecture.md` con la nueva estructura. Actualizado `plans/changelog.md`. Skills `audfact-audit-gemini` y `CATALOG.md` pendientes de actualizaciÃ³n por el rename de namespace.
  - Archivos actualizados: `plans/architecture.md`, `plans/changelog.md`

## [2026-04-27] â€” RefactorizaciÃ³n ArquitectÃ³nica: GeminiGateway

### ðŸŸ¢ Calidad de CÃ³digo / Refactor

- **AUDIT-012**: RediseÃ±o completo de la capa de comunicaciÃ³n con IA (`GeminiGateway`).
  - **ExtracciÃ³n de responsabilidades (SRP)**: SeparaciÃ³n de la configuraciÃ³n en un Value Object inmutable (`GeminiConfig`) y extracciÃ³n de la resiliencia en un componente aislado y testeable (`GeminiCircuitBreaker`).
  - **EliminaciÃ³n de cÃ³digo muerto**: Removidas funciones inutilizadas y simplificado el constructor de 12 a 4 parÃ¡metros.
  - **Desacoplamiento de contexto**: El contexto de trazabilidad (`X-Audit-Context-*`) se desacoplÃ³ del array de `generationOverrides`, inyectÃ¡ndose explÃ­citamente como un parÃ¡metro dedicado (`$debugContext`), eliminando el antipatrÃ³n de "bolsa mÃ¡gica".

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizada la documentaciÃ³n de arquitectura y el changelog. Validada la cobertura implÃ­cita del catÃ¡logo de skills.
  - Archivos actualizados: `plans/changelog.md`, `plans/architecture.md`

## [2026-04-27] â€” AuditorÃ­a DinÃ¡mica y ConfiguraciÃ³n Universal

### ðŸ”µ Features / Architecture

- **AUDIT-009**: ImplementaciÃ³n de **ConfiguraciÃ³n de AuditorÃ­a DinÃ¡mica**. El sistema ahora permite definir metadatos por campo (Exacto, SemÃ¡ntico, Negocio) y severidades (ALTA, MEDIA, BAJA) persistidos en base de datos.
- **AUDIT-010**: RediseÃ±o de la UI de configuraciÃ³n (`AuditConfigEditor`) para soportar la ediciÃ³n de nuevos tipos de campos y severidades dinÃ¡micas.
- **AUDIT-011**: Soporte para tipos de campo "S" (SemÃ¡ntico) y "B" (Negocio) en el pipeline de auditorÃ­a, permitiendo validaciones contextuales avanzadas vÃ­a Gemini.

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizada la documentaciÃ³n de endpoints y las skills de API y AuditorÃ­a Gemini para reflejar el nuevo modelo de datos dinÃ¡mico.
  - Archivos actualizados: `plans/changelog.md`, `plans/api-endpoints.md`, `.agent/skills/audfact-api-rest/SKILL.md`, `.agent/skills/audfact-audit-gemini/SKILL.md`

## [2026-03-24] â€” CorrecciÃ³n Interfaz MCP (GetInvoices)

### ðŸ”´ Critical Fixes

- **AUDIT-008**: Se solucionÃ³ un desajuste de parÃ¡metros en la tool `GetInvoices` (`app/wrap/core/tools/GetInvoices.php`). La interfaz MCP recibe el parÃ¡metro `date`, pero el cliente HTTP local no lo parseaba a `dateFrom` como lo espera `InvoicesController::index()`, resultando en validaciones HTTP 422 permanentes (bloqueando a los agentes IA de obtener facturas).

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Validada la skill `audfact-mcp-wrap`. No requiere cambios ya que el contrato externo MCP se mantuvo estricto, sÃ³lo cambiÃ³ el mapeo interno.
  - Archivos actualizados: `plans/changelog.md`

## [2026-03-24] â€” ExclusiÃ³n de RegimenPaciente en Fuente de Verdad (AuditorÃ­a IA)

### ðŸŸ¢ Quality of Life / Business Logic

- **AUDIT-007**: Se modificÃ³ la consulta en `DispensationModel` para excluir el campo `RegimenPaciente` y forzar su valor a `NULL` para clientes especÃ­ficos que no lo reportan consistentemente (NitSec `1045` Positiva, `80455` Suramericana, `2426` Colsanitas).
  - Esto activa la "Regla Absoluta de RÃ©gimen" del `AuditPromptBuilder` (fallback a `N/D`), eliminando falsos positivos en discrepancias donde el rÃ©gimen de los documentos no coincide con la BD.

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizada la skill `audfact-audit-gemini` para documentar la regla explÃ­cita de exclusiÃ³n para clientes particulares en conjunto con la regla de fallback del prompt.
  - Archivos actualizados: `plans/changelog.md`, `.agent/skills/audfact-audit-gemini/SKILL.md`

## [2026-03-24] â€” ImplementaciÃ³n de Regla de Entregas Parciales (Audit Prompt)

### ðŸŸ¢ Quality of Life / Business Logic

- **AUDIT-006**: Implementada la regla de **entregas parciales** en `AuditPromptBuilder`. Gemini ahora permite que la cantidad en la Fuente de Verdad sea menor o igual a lo prescrito/autorizado sin reportar discrepancias. Solo se marca como `VALOR_DISTINTO` si el entregado excede el autorizado.
  - Modificado Â§03 para excluir cantidades de comparaciÃ³n exacta.
  - Agregada sub-regla en Â§05 con lÃ³gica de validaciÃ³n dirigida.
  - Actualizado Â§08 (Auto-auditorÃ­a) para forzar verificaciÃ³n de parciales.

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Sincronizada la documentaciÃ³n en `plans/features/audit-workflow.md` y la skill `audfact-audit-gemini` para reflejar la nueva capacidad de auditorÃ­a cuantitativa.
  - Archivos actualizados: `plans/changelog.md`, `plans/features/audit-workflow.md`, `.agent/skills/audfact-audit-gemini/SKILL.md`

## [2026-03-20] â€” Robustecimiento de Transacciones, Parseo JSON y Resiliencia Redis (Pipeline Audit)

### ðŸ”´ Critical Fixes

- **AUDIT-005 / C-01**: Inconsistencia transaccional en `AuditPersistenceService` â†’ Ahora envuelve `upsertAuditResult` y actualizaciÃ³n de adjuntos en una transacciÃ³n PDO; si falla, revierte todo para mantener integridad y pospone la actualizaciÃ³n en la cachÃ© de Redis (`lrem`).
- **AUDIT-005 / C-02**: Respuestas JSON de Gemini truncadas, malformadas o con llaves sin cerrar â†’ Integrado `JsonRepairHelper` como fallback en `JsonResponseParser` para reparar comas sueltas, strings incompletos y corchetes desbalanceados antes de fallar.

### ðŸŸ  High Priority Fixes

- **AUDIT-005 / H-01**: PÃ©rdida silenciosa de scripts Lua (`NOSCRIPT`) por reinicios de servidor Redis en Workers â†’ Agregado try/catch en `AuditQueueService::updateJob()` para atrapar el error `NOSCRIPT` y reintentar instantÃ¡neamente recargando y ejecutando el script en crudo con `EVAL`.

### Refactor (Testing)

- **TEST-001**: 100% de la suite de pruebas unitarias sincronizada con los cambios operacionales. El servicio de persistencia implementa ahora Mocks de PDO con ReflexiÃ³n para verificar commits/rollbacks sin necesitar DB viva.
- **TEST-002**: SoluciÃ³n de colisiones de namespace (`FakeInvoicesModel`) entre Tests.

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Actualizada skill `audfact-audit-gemini` (incorporando la secciÃ³n Resiliencia vs Errores Formato y el uso del Helper).
  - Archivos actualizados: `plans/changelog.md`, `.agent/skills/audfact-audit-gemini/SKILL.md`

### Archivos modificados

`app/Services/Audit/AuditPersistenceService.php`, `app/Services/Audit/AuditQueueService.php`, `app/Services/Audit/JsonResponseParser.php`, `app/Services/Audit/JsonRepairHelper.php` (nuevo), `tests/Services/Audit/*`, `tests/Controllers/InvoicesControllerTest.php`, `tests/Models/InvoicesModelTest.php`

## [2026-03-19] â€” Correcciones Persistencia e Idempotencia (Audit)

- **AUDIT-004 / C-01**: CorrupciÃ³n de datos por truncado en CachÃ© â†’ `AuditPersistenceService` guarda `severity`, `_errorOrigin` y metadata completa.
- **AUDIT-004 / C-02**: Mapeo invÃ¡lido de PK al re-persistir desde CachÃ© â†’ `AuditController::run` reconstruido para forzar `FacNro` genuino.
- **AUDIT-004 / Idempotencia**: Controlador usaba prefijo quemado (`audit:result:`) â†’ sincronizado con `REDIS_PREFIX` de Env.

### ðŸŸ  High Priority Fixes

- **AUDIT-004 / H-01**: DB Fallback sin validaciÃ³n estricta â†’ `AuditStatusModel` devuelve int/false; el caching se aborta ante falla.

### ðŸŸ¡ Medium / Low Priority

- **AUDIT-004 / M-02 / L-02**: Pre-validaciones abortaban sin array pre-formateado â†’ inyecciÃ³n de `$items` de fallos documentales y MIPRES a `fail()`.

### Archivos modificados

`app/Services/Audit/AuditPersistenceService.php`, `app/Controllers/AuditController.php`, `app/Services/Audit/AuditPreValidator.php`, `app/Models/AuditStatusModel.php`

## [2026-03-18] â€” Correcciones AuditorÃ­a Independiente (19 hallazgos)

### ðŸ”´ Critical Fixes

- **AUDIT-003 / C-01**: SQL Injection en `$limit` de `InvoicesModel` â†’ cast `(int)` defensivo
- **AUDIT-003 / C-03**: `Response::success()`/`error()` lanzaban excepciones sin documentar â†’ `#[NoReturn]` + `@return never`
- **AUDIT-003 / C-04**: ComparaciÃ³n de fechas con operadores string â†’ `DateTime` objects (4 sitios en InvoicesController + AuditController)
- **AUDIT-003 / C-05**: Fecha asimÃ©trica en subquery de `InvoicesModel` â†’ condiciÃ³n simÃ©trica con igualdad
- **AUDIT-003 / C-06**: `set_time_limit(120)` en `AuditOrchestrator` anulaba timeout del controller â†’ eliminado

### ðŸŸ  High Priority Fixes

- **AUDIT-003 / H-01**: Regla `optional` en `Validator` funcionaba por accidente â†’ implementaciÃ³n explÃ­cita
- **AUDIT-003 / H-02**: Regla `min_length:` ignorada silenciosamente â†’ implementada en `Validator`
- **AUDIT-003 / H-03**: Cache key en `AuditController::results()` no invalidable â†’ prefijo `facNitSec`
- **AUDIT-003 / H-04**: `count($attempts)` como cÃ³digo de excepciÃ³n (daba 2) â†’ HTTP 500 con attempts en mensaje
- **AUDIT-003 / H-05**: Sin sanitizaciÃ³n post-validaciÃ³n en `Controller` â†’ `sanitizeData()` con `trim()` + `strip_tags()`

### ðŸŸ¡ Medium Priority Fixes

- **AUDIT-003 / M-01**: `GROUP BY` 20+ columnas sin agregaciÃ³n en `DispensationModel` â†’ `SELECT DISTINCT`
- **AUDIT-003 / M-03**: Rate limiting con `REMOTE_ADDR` (IP del proxy Docker) â†’ `RateLimit::getClientIp()` proxy-aware
- **AUDIT-003 / M-04**: Uso dual de `DisDetNro` en `AuditController::single()` â†’ documentado con comentario
- **AUDIT-003 / M-05**: PK hardcodeada `id` en `Model` base â†’ `$primaryKey` configurable

### ðŸ”µ Low Priority Fixes

- **AUDIT-003 / L-01**: Fuga de `facNitSec` en logs de `InvoicesModel` â†’ enmascaramiento `***` + Ãºltimos 3 dÃ­gitos
- **AUDIT-003 / L-02**: SQL completo en logs de error de `Database` â†’ `[REDACTED]`
- **AUDIT-003 / L-03**: Regex de `Router` no aceptaba puntos en parÃ¡metros â†’ `[\w.\-]+`
- **AUDIT-003 / L-04**: `declare(strict_types=1)` aÃ±adido en `Database`, `Validator`, `RateLimit`

### Descartado

- **C-02 (AutenticaciÃ³n API)**: Postergado a sprint futuro por decisiÃ³n del usuario

### Archivos modificados (13)

`app/Models/InvoicesModel.php`, `app/Models/DispensationModel.php`, `app/Models/Model.php`, `core/Database.php`, `core/Validator.php`, `app/Controllers/Controller.php`, `app/Controllers/InvoicesController.php`, `app/Controllers/AuditController.php`, `app/Services/Audit/AuditOrchestrator.php`, `core/Response.php`, `core/Router.php`, `core/RateLimit.php`, `public/index.php`

## [2026-03-18] â€” Fix InyecciÃ³n Exhaustiva de Medicamentos (AuditorÃ­a IA)

### Fix (Prompt)

- **IteraciÃ³n Multi-Medicamento**: `AuditPromptBuilder` itera sobre todos los Ã­tems de `$dispensationData` generando nodos `<medication item="N">` XML individuales, asegurando que la IA valide todos los medicamentos de una dispensaciÃ³n multi-lÃ­nea.
- **Entregas Parciales (v3.2)**: El sistema permite que la Fuente de Verdad registre cantidades menores o iguales a las prescritas/autorizadas, clasificÃ¡ndolas como `COINCIDE` para evitar falsos positivos en dispensaciones fragmentadas.
  - Archivos modificados: `app/Services/Audit/AuditPromptBuilder.php`
  - Prompt v3.2: 4 capas con axiomas deterministas, motor de 6 dimensiones, protocolo de reconfirmaciÃ³n anti-alucinaciÃ³n, e **iteraciÃ³n multi-medicamento**. Incluye regla de **entregas parciales** (FdV â‰¤ Doc OK).

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Actualizada skill `audfact-audit-gemini` (v3.0â†’v3.1 con iteraciÃ³n multi-medicamento). Corregido drift significativo acumulado en `plans/features/audit-workflow.md`: tabla de archivos obsoleta (`GeminiAuditService` â†’ `AuditOrchestrator`), endpoints faltantes (async, jobStatus, results, documents-history), parÃ¡metro `FacNro`â†’`DisDetNro`, versiÃ³n de prompt (v6.0â†’v3.1), secciÃ³n multi-lÃ­neaâ†’multi-medicamento con XML iterado, y notas tÃ©cnicas sobre filtrado de adjuntos.
  - Archivos actualizados: `.agent/skills/audfact-audit-gemini/SKILL.md`, `plans/features/audit-workflow.md`

### Refactor (Post-Audit Quality)

- **AUDIT-002**: Correcciones robustas post-auditorÃ­a independiente (6 hallazgos):
  - **H-01**: Â§08.7 restaurado con guard rail concreto (`{$totalLineas}` Ã­tems + verificaciÃ³n individual)
  - **M-01**: Supuesto de metadatos comunes (`$ref = $dispensationData[0]`) documentado
  - **M-02**: `FirmaActaEntrega` hardcodeada como 'Obligatorio' documentada como decisiÃ³n de negocio
  - **M-03**: Nodos `<medication>` envueltos en tag contenedor `<medications total="N">`
  - **L-01**: Helper `isMultiItem()` extraÃ­do (DRY, 4 instancias reemplazadas)
  - **L-02**: DocBlock actualizado `@version 2.1` â†’ `@version 3.1`
  - Archivos modificados: `app/Services/Audit/AuditPromptBuilder.php`, `app/Models/DispensationModel.php`

## [2026-03-18] â€” Correcciones CI/CD Pipeline (14 hallazgos)

### ðŸ”´ Critical Fixes

- **CICD-001**: Deploy separado build de restart â€” build failure ya no causa downtime
  - `docker compose build` (containers siguen corriendo) â†’ `docker compose up -d --force-recreate`
  - Archivos: `.github/workflows/ci.yml`
- **CICD-002**: Composer installer reemplazado por `COPY --from=composer:2` (supply chain safe)
  - Archivos: `docker/Dockerfile`
- **CICD-003**: Agregado `permissions: contents: read` a ambos workflows (least privilege)
  - Archivos: `ci.yml`, `deploy-frontend.yml`

### ðŸŸ  High Priority Fixes

- **CICD-004**: `timeout-minutes` agregado a 4 jobs (15min lint, 30min deploy)
- **CICD-005**: Eliminado `echo` de `NEXT_PUBLIC_API_URL` en logs del workflow
- **CICD-006**: `.env` en contenedor cambiado de `chmod 644` a `chmod 640`
  - Archivos: `docker/docker-entrypoint.sh`
- **CICD-007**: Redis `--requirepass` agregado con contraseña configurable vía `REDIS_PASSWORD`
  - Archivos: `docker-compose.yml`, `ci.yml` (.env generation)

### ðŸŸ¡ Medium Priority Fixes

- **CICD-008**: TODO comment para pin de `shivammathur/setup-php` a SHA
- **CICD-010**: Secret scan cambiado de `::warning::` a `exit 1` (blocking)

### ðŸ”µ Low Priority

- **CICD-013**: Warning comment en `docker-compose.ha.yml` sobre source mount
- **CICD-014**: Zero-source purge agregado a `deploy-frontend.yml`

### No aplica

- **CICD-011**: LimitaciÃ³n intencional de Next.js (API URL baked at build)
- **CICD-012**: Falso positivo â€” YAML `|` strip indentation correctamente

## [2026-03-18] â€” Correcciones AuditorÃ­a Independiente (5 hallazgos)

### Breaking Change

- **ARCH-001**: `POST /audit/single` â€” ParÃ¡metro renombrado de `FacNro` a `DisDetNro` para reflejar semÃ¡ntica real
  - Archivos modificados: `app/Controllers/AuditController.php`, `AGENTS.md`

### Fix

- **QUAL-001**: Test `AuditPersistenceServiceTest` usaba campo `hallazgo` (inexistente en schema Gemini) en vez de `detalle`
  - Archivos modificados: `tests/Services/Audit/AuditPersistenceServiceTest.php`
- **SEC-004**: `Logger::write()` sanitizaba contexto ANTES de serializar excepciones, dejando `trace` sin redactar
  - Archivos modificados: `core/Logger.php`
- **QUAL-002**: `saveToDatabase()` silenciaba errores de persistencia (void). Ahora retorna `bool`, Orchestrator loguea fallos
  - Archivos modificados: `app/Services/Audit/AuditPersistenceService.php`, `app/Services/Audit/AuditOrchestrator.php`
- **DOC-001**: README.md decÃ­a "Rate limiting por IP (archivo)" en vez de "(APCu con fallback a archivo)"
  - Archivos modificados: `README.md`

### Diferido

- SEC-001, SEC-002, SEC-003: Diferidos a sprint futuro por decisiÃ³n del usuario
- GOV-001: Cobertura de tests â€” registrado como TODO

## [2026-03-17] â€” AuditorÃ­a Independiente Fase 3 (Correcciones)

### Fix (Async Queue â€” 3 CrÃ­ticos + 4 Altos/Medios)

- **C01**: `POST /audit/async` retornaba HTTP 200 en vez de 202. `Response::success()` ahora recibe `code=202`
  - Archivos modificados: `app/Controllers/AuditController.php`
- **C02**: Redis `allkeys-lru` podÃ­a evictar metadata de jobs activos. Cambiado a `volatile-lru`
  - Archivos modificados: `docker-compose.yml`
- **C03**: `read_write_timeout=2s` < `brpop timeout=5s` causaba crash del worker en cada iteraciÃ³n
  - Archivos modificados: `core/RedisClient.php`
- **A01**: Worker no verificaba idempotencia antes de re-auditar facturas. Agregado `getIdempotentResult()`
  - Archivos modificados: `bin/audit-worker.php`
- **A02**: Shutdown parcial marcaba job como COMPLETED. Agregado estado `STATUS_INTERRUPTED`
  - Archivos modificados: `bin/audit-worker.php`, `app/Services/Audit/AuditQueueService.php`
- **M03**: Eliminados `return` muertos despuÃ©s de `Response::error()`
  - Archivos modificados: `app/Controllers/AuditController.php`
- **M04**: `buildOrchestrator()` se reconstruÃ­a por cada job. Ahora usa lazy-init reutilizable
  - Archivos modificados: `bin/audit-worker.php`
- **A03**: `buildOrchestrator()` duplicada entre controller y worker. Creada `AuditOrchestratorFactory`
  - Archivos creados: `app/Services/Audit/AuditOrchestratorFactory.php`
  - Archivos modificados: `app/Controllers/AuditController.php`, `bin/audit-worker.php`
- **M01**: `updateJob()` no era atÃ³mico (GET+SET). Ahora usa script Lua Redis con fallback
  - Archivos modificados: `app/Services/Audit/AuditQueueService.php`, `core/RedisClient.php`
- **M02**: Ãndice SQL referenciaba tabla inexistente `AdjuntosDispensacionDetalle`. Corregido a `AdjuntosDispensacion`
  - Archivos modificados: `database/migrations/optimize_audit_indexes.sql`
- **B01**: ValidaciÃ³n `jobId` hardcodeada a 32 chars. Ahora regex flexible `[a-f0-9]{32,64}`
  - Archivos modificados: `app/Controllers/AuditController.php`
- **B02**: Log de `$data` en `async()` exponÃ­a `facNitSec`. Sanitizado a `***` + 3 Ãºltimos dÃ­gitos
  - Archivos modificados: `app/Controllers/AuditController.php`
- **C-NEW-02**: El worker tambiÃ©n logueaba `params` exponiendo `facNitSec` en cleartext. Sanitizado con enmascaramiento.
  - Archivos modificados: `bin/audit-worker.php`

### Fix (AuditorÃ­a v2 â€” 2 Medios + 2 Bajos)

- **M-NEW-01**: `run()` y `single()` logueaban `json_encode($data)` y `facNitSec` en cleartext. Sanitizado con enmascaramiento `***`+3 Ãºltimos dÃ­gitos, alineado con `async()`
  - Archivos modificados: `app/Controllers/AuditController.php`
- **M-NEW-02**: `queueDepth()` retornaba `0` por error Redis (indistinguible de "cola vacÃ­a"). Ahora retorna `null` si Redis no disponible
  - Archivos modificados: `app/Services/Audit/AuditQueueService.php`
- **B-NEW-01**: `AuditOrchestratorFactory` no validaba formato de `GEMINI_MODEL`. Agregada validaciÃ³n que verifica `gemini` + segmentos con guiÃ³n
  - Archivos modificados: `app/Services/Audit/AuditOrchestratorFactory.php`
- **B-NEW-02**: Worker `$auditor` no se reseteaba tras `Throwable` irrecuperable. Agregado `$auditor = null` en catch para forzar re-creaciÃ³n limpia
  - Archivos modificados: `bin/audit-worker.php`

### Docs Sync (Post-ImplementaciÃ³n)

- **DOCS-SYNC**: Actualizado `AGENTS.md` con 3 endpoints faltantes (`/audit/async`, `/audit/jobs/{jobId}`, `/audit/documents-history`), secciones Redis y AuditorÃ­a Async en catÃ¡logo de env vars, variable `GEMINI_SEED`, y nota expandida de sanitizaciÃ³n de logs
  - Archivos modificados: `AGENTS.md`
  - Verificado: `CATALOG.md`, `architecture.md`, `api-endpoints.md`, `README.md`, skills `audfact-audit-gemini` y `audfact-security-guardrails` â€” ya al dÃ­a

## [2026-03-17]

### Feature (Escalabilidad Async)

- **Ãmbito**: Sistema asÃ­ncrono de colas para auditorÃ­a IA (Fase 3)
  - Archivos modificados: `core/RedisClient.php`, `app/Services/Audit/AuditQueueService.php`, `bin/audit-worker.php`, `app/Controllers/AuditController.php`, `app/Routes/web.php`, `database/migrations/optimize_audit_indexes.sql`
  - Detalles: Se implementaron colas utilizando listas de Redis (`lpush`, `brpop`, `llen`). El nuevo modelo permite encolar la auditorÃ­a desde un backend y procesar hasta de forma concurrente desde el Worker CLI de PHP evitando el time-out HTTP al orquestar con Gemini.
  - Hito: SincronizaciÃ³n de skills P3 (Colas y Rate Limiting)

### Feature (Pipeline IA)

- **Ãmbito**: ImplementaciÃ³n de Schema DinÃ¡mico para Gemini
  - Archivos modificados: `AuditResponseSchema.php`, `GeminiGateway.php`, `AuditOrchestrator.php`, `AuditPromptBuilder.php`
  - Detalles: El pipeline de auditorÃ­a ahora extrae dinÃ¡micamente los nombres de los documentos (ej. `DISPENSA`, `FORMULA MEDICA`) directamente de la base de datos `AdjuntosDispensacion` y los inyecta en el JSON Schema de Gemini. Esto fuerza a la IA a responder con nomenclatura 100% idÃ©ntica a la BD, eliminando los fallos de conciliaciÃ³n en el modelo `AuditStatusModel` por el uso de nomenclatura SNAKE_CASE impuesta previamente.
  - Hito: SincronizaciÃ³n de skills P2.5 (Schema DinÃ¡mico).

## [2026-03-10]

### RediseÃ±o Visual Premium (Dashboard)

- **UI/UX HolÃ­stica**: Se implementÃ³ un rediseÃ±o visual completo basado en referentes de alta gama (Falcon, Label, Corona).
- **Tema Deep Navy**: Paleta de colores profesional (`oklch 0.11`) para reducir fatiga visual y mejorar contraste.
- **Micro-interacciones**: Se agregaron efectos de "glow border", elevaciÃ³n de tarjetas en hover y animaciones de entrada (`scale-in`, `shimmer`).
- **Nuevos Componentes**: KPI Cards rediseÃ±adas con gradientes duales, Dashboard Header con badges de status, y Charts con tooltips de alta fidelidad.
- **TipografÃ­a**: ImplementaciÃ³n de Inter (Display) y Outfit para una estÃ©tica moderna.

### Optimizaciones Docker & Infra

- **Fix Standalone Build**: Se habilitÃ³ `output: 'standalone'` en `next.config.ts` para permitir la creaciÃ³n correcta de imÃ¡genes Docker optimizadas.
- **Workflow de Rebuild**: Documentado el proceso de reconstrucciÃ³n para el frontend desacoplado.

### Fixes & Bug Fixes

- **KPI Alertas (Dashboard)**: Se corrigiÃ³ la lÃ³gica de `EstAud` en backend para que marque registros procesados con errores o advertencias. Se robusteciÃ³ el mapeo de estados en frontend.
- **React Hydration Mismatch (#418)**: Se eliminÃ³ el error diferiendo la renderizaciÃ³n de fechas (`new Date()`) en `DashboardHeader` hasta la etapa del cliente mediante `useEffect`.
- **NavegaciÃ³n 404 (/settings)**: Se agregÃ³ la pÃ¡gina "ConfiguraciÃ³n (En ConstrucciÃ³n)" para resolver rutas inexistentes de los menÃºs laterales y superior.
- Agregado filtro "tb3.FacEst='A'" en InvoicesModel::invoiceCandidatesSql y getInvoicesForAuditBatch para evitar encolar múltiples auditorías de una misma dispensa por tener versiones anuladas activas, resolviendo registros duplicados en el pipeline y la base de datos AudDispEst. (Skill actualizada: audfact-sqlsrv-models/SKILL.md no requirió cambios, pero fue revisada).

## 2026-08-03

- **Bugfix (Auditoría v2)**: Se mejoró la lógica de normalización numérica `parseNumber` en `AuditFindingRules` para identificar correctamente los separadores de miles y decimales en el contexto colombiano (AudFact), resolviendo el problema de falsos positivos `VALOR_DISTINTO` en los montos (como `VlrCobrado`) causados por los formatos reportados por la IA (`20.100` ahora se normaliza como `20100` en lugar de `20.1`).

## [2026-03-07]

### MigraciÃ³n Frontend a Next.js

- **MigraciÃ³n a SPA**: Se migrÃ³ la interfaz originalmente servida como HTML renderizados estÃ¡ticamente desde PHP a una **Arquitectura Desacoplada** con Next.js (App Router).
- **Stack Frontend**: React 19, TypeScript, Tailwind CSS v4, shadcn/ui, eCharts, Lucide Icons, Zustand y React Query (TanStack).
- **Consumo de APIs**: Se creÃ³ un cliente `api.ts` estÃ¡ndar y seguro para interactuar con la API PHP existente, unificando los tipos e interfaces.

### OptimizaciÃ³n de EstÃ¡ndares (Skills)

- **AlineaciÃ³n de Endpoints**: Se formalizÃ³ el "PatrÃ³n de Endpoint EstÃ¡ndar" en la skill `audfact-api-rest`. Ahora todos los controladores deben usar `validateQuery` para capturar filtros y devolver respuestas con metadatos de paginaciÃ³n y el objeto `filters` (echo).
- **Consumo de Datos en Modelos**: Se formalizÃ³ el "PatrÃ³n de Consumo de Datos y Filtrado" en la skill `audfact-sqlsrv-models`. Los modelos ahora deben aceptar un array `$filters` inyectado desde el controlador para construir clÃ¡usulas `WHERE` dinÃ¡micas de manera consistente.
- **Workflow de GeneraciÃ³n**: Se creÃ³ el archivo `.agent/workflows/generate-endpoint.md` para guiar a los agentes en la creaciÃ³n de nuevos endpoints siguiendo estos estÃ¡ndares.
- **Impacto**: ReducciÃ³n de la deuda tÃ©cnica y garantÃ­a de una API predecible y uniforme para el frontend.

## 2026-03-09

- Fix: Implementado deep-linking en tablas de auditorÃ­a (Dashboard) inyectando estado inicial vÃ­a `useSearchParams` hacia las pÃ¡ginas `audit/history` y `audit/single`. Se eliminÃ³ la dependencia exclusiva de hooks de efecto para hidratar variables del URL.

## 2026-03-08

- Fix: Corregido el mapeo de parÃ¡metros (FacSec a NumeroFactura) en la AuditorÃ­a 1:1.
- Fix: Resuelto el renderizado vacÃ­o del modal de resultados de AuditorÃ­a 1:1 en la UI gestionando correctamente la envoltura data.data del backend y el estado de error de la IA.

## 2026-06-08

- **AudFact Core**: Normalización estructural del catálogo AudDispCampo.

- **Frontend**: Refactorización profunda de AuditConfigEditor, reemplazando constantes y selects dinámicos obsoletos por validaciones de solo lectura delegadas al backend (Catálogo de campos).

- **Backend**: Implementado endpoint GET /audit/field-catalog y optimizada la lógica en AuditConfigModel (Clean Rebuild).

- **Docs**: Actualizado plans/api-endpoints.md con nueva ruta de catálogo y reducción del payload en POST.

- **Frontend**: Reforzada la función 'Descubrir campos' (AddFieldFromDispensaDialog) para validar en tiempo real contra el Catálogo de Campos, previniendo la creación de campos huérfanos e infiriendo automáticamente sus tipos.

## 2026-06-10

- Agregado filtro "tb3.FacEst='A'" en InvoicesModel::invoiceCandidatesSql y getInvoicesForAuditBatch para evitar encolar múltiples auditorías de una misma dispensa por tener versiones anuladas activas, resolviendo registros duplicados en el pipeline y la base de datos AudDispEst. (Skill actualizada: audfact-sqlsrv-models/SKILL.md no requirió cambios, pero fue revisada).

## 2026-08-08

- **Pipeline Event-Driven**: Creado CLI `bin/schedule-daily-batches.php` como orquestador cron para la auditoría en lote (batches) de clientes. El script reemplaza la necesidad de orquestación externa HTTP iterando clientes configurados, filtrando activamente aquellos sin campos requeridos y emitiendo `batch_requested` de manera segura (idempotencia y dry-run integrados). (Actualizado `plans/architecture.md` y revisado skill `audfact-audit-gemini`).
