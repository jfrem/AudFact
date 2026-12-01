# Feature: Pipeline de Auditoría IA Event-Driven

## Descripción

Pipeline distribuido que audita dispensaciones farmacéuticas usando `DisId` como identidad canónica, documentos adjuntos como evidencia y Google Gemini API para extracción multimodal. El procesamiento pesado no corre en el request HTTP: se encola en Redis Streams y lo ejecutan workers independientes.

## Fuentes de Verdad

- Implementación 2026-12-01 (`clean-rebuild-policy`):
  - `SemanticBatchContract` unifica el schema JSON de `PRODUCT` y `PERSON` en `{pair_id, is_match, reasoning}`, reemplaza las constantes manuales de versión por `promptHash($purpose)` (SHA-256 automático de `systemInstruction`, aislando cada propósito en Redis sin acoplamiento) y evalúa `PRODUCT` por principio activo y concentración para medicamentos (prevaleciendo la concentración porcentual explícita ante descriptores de envase redundantes) o por tipo de producto y especificación técnica (capacidad, dimensiones, calibre o talla) para dispositivos e insumos médicos sin principio activo, ignorando empaque/forma/posología/vía así como la marca comercial o modelo del equipo cuando aparezca solo en uno de los lados (rechazando únicamente marcas o modelos distintos explícitos en ambos lados); `DocumentPolicyEngine` omite `document_context` en candidatos `PRODUCT` para compartir la caché Redis entre pacientes y lo conserva únicamente en `PERSON`.
  - `ExtractionPromptBuilder` añade directiva para no truncar combinaciones multi-activo en `items` e integrar en `NombreArticulo` especificaciones técnicas o principios activos/concentraciones ubicadas en columnas complementarias de la misma fila (`Observaciones`, `Indicaciones/Recomendaciones`) sin incluir posología, frecuencia ni cantidad total.
  - `FieldValueResolver::filterItemsMatchingSourceTruthCodes()` y `DocumentPolicyEngine` acotan la sumatoria de `quantity` (`CantidadEntregada`, `CantidadPrescrita`) a las filas cuyo campo `code` declarado en `fields_config` coincide con la FDV cuando el documento multi-ítem trae códigos coincidentes; `DocumentPolicyEngine::evaluateSubsetField()` compara códigos `CODE` conservando los CUM con guion como unidad indivisible vía `AuditFindingRules::indexCodeTokens()` (indexando en el documento el expediente base `>= 4` chars vía `extractHyphenatedCodeBases()` para FDVs sin consecutivo, evitando colisiones de sufijo y diagnósticos fragmentados); `DocumentPolicyEngine::evaluateField()` marca `OMITIDO` cuando un campo `MONEY` en FDV es `0` (`0.00`/`.00`) y el documento soporte no registra cobro (`null`); `IdentityDocNormalizer` depura `ALIASES` a las equivalencias reales (`PT` → `PPT`, `PEP` → `PE`); y `TextNormalization::articleRankingScore()` pondera cobertura sobre tokens de FDV (`0.6`) más Jaccard (`0.4`) para evitar desplazamientos de motivo en fórmulas multicomponente.

- Implementación 2026-11-23 ([SDD-TOL-001](../sdd-tolerancia-ortografica-semantica.md)):
  tolerancia ortográfica determinista en Capa 1 (`Damerau-Levenshtein = 1` sobre tokens
  alfabéticos `/^[A-Z]+$/`) para campos semánticos (`TipoCampo = 'S'`) seguros
  (`PERSON_NAME`, `INSTITUTION_NAME`, `TEXT`), excluyendo `ARTICLE_NAME` y campos `E`/`B`.
  Exige ancla `DocumentoPaciente` verificado para `NombrePaciente`, bloquea flexiones de
  género (`A`/`O` y sufijo `-A` con raíz `>= 4`), retira el atajo asimétrico `similarity()`/`substring`
  en `PERSON_NAME`, corrige `TextNormalization::normalizeText()` (`strtoupper(stripAccents())`)
  y versiona selectivamente la caché de personas (`semantic-batch-person-v2` y
  `audfact:semantic:match:v4:person`, preservando `semantic-batch-v1` y `v6:product`).

- Implementación 2026-10-16: control de prefetch y errores tipados de la
  [SDD de correcciones](../sdd-correccion-fallos-y-rendimiento-pipeline.md).
  Descargas nuevas se pausan al 90% de bytes o entradas y reanudan al 70% de
  ambos; la revisión cada 1000 ms poda reservas vencidas. La recuperación PEL
  y extracción continúan. `documentCache.counters` agrega `prefetch_pauses`
  y `prefetch_wait_ms` (suma de esperas por proceso, no duración de pared global).
  Respuestas Gemini bloqueadas, truncadas o con terminación insegura cierran
  como fallo técnico; candidato ausente conserva el retry existente. Ningún
  fallo tipado se transforma en evidencia negativa ni entra en caché semántica.
  Los namespaces unitarios pasan a producto v6/persona v3, TTL 30 días.
  En v2, respuestas permanentes permanecen en el artifact para evitar otro HTTP
  al reanudar un commit; los cargos se conservan. BLOB se libera tras commit
  confirmado o cierre DLQ; STALE/RETRY_PREPARE no autorizan liberación.


- [Confiabilidad para alto volumen](../ajustes-alto-volumen-2026-10-08.md):
  caché global acotada con recuperación verificada, retención segura de eventos,
  consumidores selectivos y recuperación DLQ independiente.
- [Ejecución justa v2](../sdd-homologacion-semantica-asincrona-ejecucion-justa.md):
  protocolo único activo de homologación asíncrona, cuotas, fencing y outbox (`AUDIT_PIPELINE_EXECUTION_VERSION=2`).

- Rutas: `app/Routes/web.php`
- Arquitectura técnica: `plans/architecture.md`
- Flujo secuencial: `plans/data-flows.md`
- Contrato de identidad: `plans/audit-identity-contract.md`
- Skill operativa: `.agent/skills/audfact-audit-gemini/SKILL.md`

## Endpoints

| Método | Ruta | Controlador | Descripción |
|---|---|---|---|
| `POST` | `/audit/single` | `AuditController::single` | Encola una auditoría individual por `disDetNro` (con `disId` opcional) |
| `POST` | `/audit/async` | `AuditController::async` | Encola un batch por cliente/rango y responde `202` |
| `GET` | `/audit/status/{auditId}` | `AuditController::status` | Estado Redis de una auditoría individual |
| `GET`  | `/audit/jobs` | `AuditController::jobsList` | Listado de jobs batch recientes |
| `GET`  | `/audit/jobs/{jobId}` | `AuditController::jobStatus` | Estado y progreso de un job batch |
| `GET`  | `/audit/results` | `AuditController::results` | Resumen paginado de auditorías persistidas |
| `GET`  | `/audit/results/{facNro}` | `AuditController::resultDetail` | Detalle persistido por `FacNro` |
| `GET`  | `/audit/stats` | `AuditController::stats` | Conteos agregados para dashboard |
| `GET`  | `/audit/stats/monthly` | `AuditController::monthlyPerformance` | Rendimiento mensual agregado por cliente |
| `GET`  | `/audit/documents-history` | `AuditController::documentsHistory` | Historial paginado de documentos auditados |
| `GET`  | `/audit/{facNro}/timings` | `AuditController::timings` | Timings persistidos por factura/dispensa |
| `GET`  | `/audit/{auditId}/flow-stream` | `AuditFlowController::stream` | Telemetría SSE en vivo por auditoría o job |
| `GET` | `/audit/dlq` | `AuditDlqController::index` | Eventos fallidos definitivos |
| `POST` | `/audit/dlq/reprocess` | `AuditDlqController::reprocess` | Reproceso administrativo de un evento DLQ |

## Componentes Principales

| Componente | Responsabilidad |
|---|---|
| `AuditController` | Valida solicitudes, resuelve identidad en `single`, registra jobs y publica eventos iniciales |
| `BatchRequestedWorker` | Consume `batch_requested`, consulta SQL Server, reserva `DisId` y publica `audit_created` |
| `DocumentAuditOrchestrator` | Resuelve FDV/config/adjuntos, reconcilia documentos lógicos con adjuntos físicos y publica registros o rechazos controlados |
| `DocumentAttachmentMatcher` | Aplica una reconciliación global 1:1 por nombre exacto, ID corroborado y alias único, sin I/O ni heurística de primer candidato |
| `DocumentExtractionContractBuilder` | Construye function declarations Gemini dinámicas desde `audit-config` |
| `AttachmentDownloadWorker` | Descarga adjuntos, valida transferencia completa, admite caché global si cabe y publica referencias/hash; propaga fallos técnicos |
| `AuditDocumentCache` / `AuditDocumentInput` | Caché global acotada, recuperación desde origen durante extracción y verificación del mismo SHA256 de base64 |
| `DocumentExtractionWorker` | Consume `document_downloaded`, valida integridad, alinea cache Redis por `:maxp:{maxPages}` / `page_count` (`canReplayStoredExtraction()`), invoca Gemini (con política de recuperación en 3 fases) y produce exclusivamente rechazos de contenido |
| `DocumentIntegrityValidator` | Rechaza documentos vacíos, corruptos, con MIME inconsistente o no soportados antes de Gemini |
| `DocumentPdfRasterizer` | Pre-rasteriza PDFs a imágenes JPEG (200 DPI) con Ghostscript y fallback Poppler; aplica doble capa por `PDF_MAX_PAGES` (default `10`, rango `1-100`) mediante sonda rápida `pdfinfo` (`3s`) y rasterización acotada `maxPages + 1`, emitiendo rechazo documental tipado `DOCUMENT_EXCEEDS_PAGE_LIMIT` además de PDF sin páginas/corrupto, mientras los fallos operativos siguen siendo técnicos |
| `ExtractionPromptBuilder` | Construye prompts estructurados y deterministas para Gemini |
| `DocumentNormalizer` | Normaliza evidencia extraída de forma determinística |
| `FieldValueResolver` / `ResolvedAuditValue` | Resuelve FDV y documento con un contrato comun de valores escalares, sets, sumatorias y ambiguedad |
| `DocumentPolicyEngine` | Compara valores resueltos por `TipoCampo`/`TipoDato` y emite hallazgos canonicos |
| `RulesEvaluationWorker` | Evalúa reglas y convierte contratos cerrados de contenido (`DocumentRejectionReason::describeForAuditor()`) o `DOCUMENT_MAPPING`; mapping produce código `MAP`, severidad alta y resultado `RECHAZADO` |
| `AuditPersistenceQueue` | Deduplica `rules_evaluated`, fija slots por job y mantiene un turno activo por slot |
| `AuditPersistenceWorker` | Consume `audit.persistence.priority` y `audit.persistence.batch`, valida, persiste en SQL, cierra Redis, libera el turno y publica eventos terminales |
| `AuditStateStore` | Estado Redis por auditoría: contadores, timings, documentos y outcome |
| `BatchJobStore` | Estado Redis por job, idempotencia/reservas y contadores atómicos `queued/running/completed/failed` basados en transiciones del job |
| `AuditResultPersistenceModel` | Escritura transaccional en `Discolnet.dbo.AudDispEst`, `AdjuntosDispensacion` y `DispensacionDetalleServicio` con emparejamiento determinista por `attachment_id` |
| `AuditStatusModel` | Lectura de resultados y timings persistidos |

## Flujo de Eventos

La homologación remota corre desacoplada de policy (protocolo único v2): normalized →
plan PHP → semantic_requested → ondas Gemini → semantic_resolved → evaluación
PHP → rules_evaluated conserva todos los candidatos necesarios sin top-k.
Los resultados provisionales nunca son hallazgos finales. Un error remoto no
se convierte en un rechazo clínico; agotamiento produce fallo técnico/DLQ.
Policy mantiene status documental normalized mientras espera y evalúa una vez
cuando el plan está ready. El job no termina por sealed ni por ready solamente.

Mantenimiento admite en Lua y ACK después de guardar la tarea. Los workers
programados reclaman turnos por job, preparan efectos y confirman con fence;
outbox publica una vez por efecto local. Las respuestas válidas se guardan
antes del commit para reutilizarse en reentregas. La API continúa 202 y conserva
IDs/contadores; pausa o backpressure retorna 503 antes de reservar identidad.

La recuperación desde fuente conserva locator y SHA256; la caché de BLOB es
acotada, recuperable y puede caducar. Raíces, snapshots y continuaciones v2
activas no tienen TTL, y `AuditExecutionMaintenance::gc()` recolecta estados terminales y reservas huérfanas tras la ventana de retención.

```text
batch_requested
  -> audit_created
  -> document_registered | document_rejected (mapping)
  -> document_downloaded
  -> document_extracted | document_rejected (contenido)
  -> document_normalized
  -> rules_evaluated
  -> audit_completed | audit_failed | batch_completed | batch_completed_with_errors
```

`document_rejected` salta descarga/extracción/normalización según su origen y
entra directamente a policy. El orquestador solo puede emitir categoría
`DOCUMENT_MAPPING` con `logical_doc_id`, candidatos y una razón de la allowlist
de mapping; el extractor solo puede emitir clase `document_content`. Fallos de
PDO, SQL Server, Drive o transferencia BLOB son técnicos: terminan en DLQ y
nunca se convierten en un hallazgo funcional.

### Continuidad del carril de auditoría

`AuditEvent::followUp()` crea eventos de la misma auditoría conservando `audit_id`,
`job_id` y la correlación `parent_event_id`. Copia exclusivamente `source` e
`is_priority` del payload padre sobre el nuevo payload funcional; los resultados
normalizados, agregados o recuperados de Redis no pueden sobreescribirlos. El
documento es un argumento obligatorio: se pasa el ID para una etapa documental
o `documentId: null` para una etapa consolidada, como `rules_evaluated` o
`audit_completed`. Así, olvidar el alcance falla en la llamada en lugar de
producir silenciosamente un evento sin documento.

La factory separa la identidad/correlación de `inheritRoutingMetadata()`, cuyo
único cometido es aplicar la lista cerrada `ROUTING_PAYLOAD_KEYS`. Esa lista
describe claves del transporte activo; no agrega reglas de negocio ni cambia
el clasificador de prioridad. Las pruebas separan identidad, serialización y
enrutamiento; enqueue, reprocess y advance tienen casos explícitos por contrato.

Orquestación, descarga, extracción (incluyendo cache y rechazo), normalización, evaluación,
persistencia y la terminalización técnica de `AuditEventConsumer` usan esta
factory. El orquestador deriva tanto `document_registered` como los rechazos por
mapping del mismo `audit_created`, con IDs documentales distintos y el mismo
padre. `buildDocumentState()` conserva solo el contexto funcional; el transporte
se añade al evento mediante `followUp()`. `AuditEventPublisher::isPriorityEvent()` sigue siendo
el único clasificador: `source === 'single'` o `is_priority === true` seleccionan
prioridad. Un origen `cron` prioritario conserva `cron`; no se infiere `single`
desde prioridad ni desde la ausencia de `job_id`. Metadatos ausentes permanecen
ausentes y no promueven eventos batch.

Cada señal basta por sí sola aunque falte la otra. Un evento publicado directamente
sin `followUp()` también respeta esta regla: `job_id=null` no demuestra origen
interactivo, y valores como `"true"` o `1` no equivalen al booleano `true`.

La serialización JSON, tipos de evento, nombres de streams y contratos HTTP no
cambian. Los metadatos permanecen en el payload por ser un contrato activo de
los consumidores. `rules_evaluated` continúa pasando exclusivamente por
`AuditPersistenceQueue`, incluidos los reprocesos; el transporte se aplica
después de recuperar el outcome canónico de Redis en un reintento.

### Concurrencia de Persistencia

`RulesEvaluationWorker` guarda el outcome idempotente y lo entrega a `AuditPersistenceQueue`. Redis fija `AUDIT_PERSISTENCE_JOB_SLOTS` al primer uso del job (default 2, rango 1..16). Cada slot admite un `rules_evaluated` activo y un ZSET FIFO; el hash del auditId determina su slot. Enqueue, reproceso y avance recuperan el valor fijado aunque cambie la configuración. Un job con claves legacy mantiene un turno. Las réplicas de `worker-persistence` limitan la concurrencia global. Sin job, el turno se delimita por auditId. `audit.persistence:{queue}:*` contiene claves de scheduling, no un stream. El índice de scopes expone pendientes internos y activos. La actualización SQL final de timings permanece.

El turno avanza únicamente después del cierre exitoso o después de la terminalización DLQ. Ante fallo terminal, la cola retira atómicamente el turno fallido y promueve el siguiente sin liberar el turno de otra auditoría. La publicación DLQ crea un recibo idempotente junto al evento; el consumidor conserva el mensaje original pendiente si falla el avance y una redelivery reanuda el cierre sin repetir el procesamiento ni publicar otra DLQ. El ACK terminal consume el recibo y limpia los reintentos atómicamente. Una redelivery posterior a `advance` es idempotente. Las dos persistencias exigidas por dominio permanecen dentro de la misma transacción SQL.

### Despliegue, diagnóstico y recuperación del desvío a batch

El ajuste del 2026-09-23 es una refactorización incremental aprobada sin
excepciones de compatibilidad. No requiere migración SQL, nuevos secretos ni
variables de entorno. Publicar una imagen PHP inmutable y recrear los servicios
PHP/workers con el mismo SHA; la corrección completa requiere que normalizador,
policy y persistencia hayan adoptado la versión. El rollback consiste en
redeplegar el SHA anterior, conservando Redis y SQL; devuelve también el defecto
de enrutamiento. No borrar grupos, streams, estados ni reservas al desplegar.

Los mensajes ya publicados sin metadatos no se reparan ni se mueven al desplegar.
Para una auditoría afectada:

1. Correlacionar `audit_id`, `event_id`, `parent_event_id` y `stream_id` en los logs
   de publicación; comprobar el SHA real de los workers. Localizar sus eventos
   `document_normalized` y el grupo `policy` en ambos streams documentales.
2. Consultar `XINFO GROUPS` (consumidores, último ID entregado y `lag`, cuando
   esté disponible) y `XPENDING` del grupo `policy`. PEL cuenta entregados sin
   ACK; no mide los mensajes todavía sin entregar. `/metrics/async` suma PEL de
   varios grupos documentales y no permite atribuir todo el valor a policy.
3. Si el evento sigue sin entregar, mantener consumidores batch activos y
   verificar que el grupo avance hasta su ID. Si fue entregado, revisar su
   consumidor, idle, reintentos y logs; un evento abandonado se recupera por el
   mecanismo existente de reclaim. No reclamar uno que aún está ejecutándose.
4. Si terminó en DLQ, corregir primero el fallo técnico y usar el reproceso
   administrativo sobre su entrada DLQ. Se crea una auditoría independiente,
   idempotente por auditoría original; consultar su nuevo audit_id. El job histórico
   conserva sus contadores. El carril explícito se conserva;
   un evento antiguo sin metadatos seguirá en batch. Si el evento no
   existe, detener el reproceso automático y reconstruir su trazabilidad antes
   de cualquier intervención. No fabricar resultados ni duplicar publicaciones
   para adelantar la cola.
5. Verificar el cierre en Redis, resultado SQL y eventos terminales. Para el
   flujo nuevo, comprobar que una auditoría single bajo carga batch conserve
   `.priority` en documentos, persistencia y resultados.

`docs_done` se actualiza antes de publicar `document_normalized` y
`docs_evaluated` después de guardar una evaluación. Estos contadores aislados
no prueban publicación exitosa ni ausencia de trabajo en curso. SQL y el cierre
Redis preceden a `audit_completed`; su carril terminal no determina el estado
que devuelve el polling. Los workers registran al iniciar identidad, grupo,
carril, streams, bloqueo de lectura, máximo de reintentos e intervalos de reclaim,
sin volcar payloads o configuración sensible. El enrutamiento preservado no
garantiza latencia máxima: policy y persistencia comparten capacidad entre carriles.

Pruebas de regresión: continuidad tras serialización, prioridad con origen
distinto de single, batch y metadatos ausentes, resultados con metadatos
contradictorios, normalización repetida, rechazo documental, outcome canónico en
reintento, enqueue/reprocess/advance de persistencia, éxito SQL y fallo técnico
con evento original conservado en DLQ. Ejecutar `php vendor/bin/phpunit --no-coverage`.

### Resiliencia SQL/PDO

Cada callback de modelo recibe un PDO fresco. Las lecturas y la persistencia
dual idempotente admiten hasta cuatro aperturas, separadas por 1, 5 y 30
segundos, ante desconexiones de conexión. `HYT00` se reintenta solo si ocurre al
abrir; un timeout de statement, deadlock o escritura no reproducible no se
repite automáticamente.

Al agotar la política, `AuditEventConsumer` finaliza el estado, publica DLQ junto
con un recibo idempotente y ejecuta los hooks terminales antes del ACK. Si un
hook falla, el mensaje queda pendiente; la redelivery detecta el recibo y
reanuda el cierre sin ejecutar de nuevo el handler ni duplicar la DLQ.
`AuditPersistenceWorker` aplica una barrera independiente antes de SQL y
rechaza cualquier resultado que contenga `DOWNLOAD_ERROR` o un contrato de
rechazo inválido.

## Evaluacion Multi-Item

La policy no compara un item aislado contra toda la factura. Antes de evaluar, `FieldValueResolver` transforma ambos lados en `ResolvedAuditValue`:

- `TipoCampo=B` + `TipoDato=quantity`: suma cantidades de todos los items de FDV y del documento.
- `TipoDato=trace_token`: compara sets completos de trazabilidad (`Lote`, seriales) y persiste `valoresFuenteVerdad` / `valoresDocumento`.
- `TipoDato=article_name`: aplica emparejamiento suryectivo en 2 niveles (match léxico estricto tras `normalizeArticleName()`: igualdad exacta, `sameTokenSet()` o subcadena no residual —sin atajos difusos `Jaccard`/`similarity()` para evitar colisiones clínicas `ISS-01`—, y resolución semántica asíncrona v2 vía `SemanticMatchResolver` → `SemanticEvaluationWorker` + `SemanticBatchContract` agrupando candidatos desde Ola 2, ordenando con `TextNormalization::articleRankingScore()` y reportando el motivo del candidato de mayor puntaje léxico) reportando artículos faltantes en entregas multi-ítem ($N \ge 2$).
- Campos escalares de cabecera no sumables ni set-based con múltiples valores distintos quedan `NO_CONCLUYENTE` por ambigüedad.

Caso de regresion cubierto: `D13260500540` con dos items debe producir `Lote={5D03364,5G00989}`, `CantidadEntregada=7` y `CantidadPrescrita=30` como `COINCIDE`.

## Extracción Parcial de Líneas y Reconciliación de Ítems (Item Segmentation & Aggregation)

1. **Agregación Declarativa previa en FDV (`FdvItemAggregator`):** Antes de la extracción, la FDV consolida los ítems de bodega según los campos de ítem requeridos por el documento. Todo campo de ítem no acumulable (`isQuantitySummable() = false`, e.g. `CodigoProducto`, `Lote`, `CUM`) actúa como llave discriminante de agrupación (independientemente de si su `tipoCampo` es `B`, `E` o `S`), mientras que las cantidades se totalizan. Esto alinea `$expectedItemsCount` con documentos consolidados (ej. autorizaciones médicas que unifican entregas multilote).
2. **Advertencia de Segmentación (`ITEM_SEGMENTATION_INCOMPLETE`):** Cuando la cantidad de ítems extraídos del documento físico es menor a los ítems esperados, el extractor agrega un warning `ITEM_SEGMENTATION_INCOMPLETE` al payload del evento.
3. **Resiliencia de Balance en Policy Engine:** Antes de degradar a `NO_CONCLUYENTE`, el motor de políticas evalúa la comparación directa. Si la sumatoria cuantitativa y los códigos de producto coinciden al 100% con la FDV (`COINCIDE`), el hallazgo se resuelve como `COINCIDE` preservando la telemetría de segmentación en `extraction_meta`. Si el balance cuantitativo o identificador no se satisface (faltante real), se preserva el resultado `NO_CONCLUYENTE` para proteger contra extracciones parciales.
4. Los campos de cabecera continúan siendo evaluados con normalidad.

## Contrato de Hallazgos

Los hallazgos persistidos en `AudDispEst.Hallazgos` conservan el contrato JSON v1. Cuando un hallazgo configurable falla (`VALOR_DISTINTO`, `NO_ENCONTRADO`, `NO_CONCLUYENTE` o `RECHAZADO` con codigo disponible), el `detalle` inicia con el prefijo textual `-<codigoCampo>- ` tomado de `AudDispCampo.CodigoCampo`, seguido por el detalle funcional del hallazgo. Los hallazgos `COINCIDE` no reciben prefijo.

## Contrato de Identidad

| Campo | Rol |
|---|---|
| `DisId` / `dis_id` | Identidad canónica de auditoría, idempotencia y persistencia (`AudDispEst.FacSec` — columna legacy) |
| `DisDetNro` / `dis_det_nro` | Llave operativa para adjuntos y `FacNro` persistido; `FacNro` es la PK operativa de `AudDispEst` |
| `facNitSec` / `fac_nit_sec` | Cliente/NIT usado para configuración, filtros y métricas |

## Configuración Runtime

| Variable | Default | Uso |
|---|---|---|
| `AUDIT_WORKER_BATCH_REPLICAS` | `2` | Workers que procesan batches |
| `AUDIT_WORKER_ORCHESTRATOR_REPLICAS` | `3` | Workers que resuelven FDV/config/adjuntos |
| `AUDIT_WORKER_DOWNLOADER_VIP_REPLICAS` | `4` | Workers que descargan adjuntos del carril VIP (`worker-downloader-vip`) |
| `AUDIT_WORKER_DOWNLOADER_REPLICAS` | `16` | Workers que descargan adjuntos del carril batch (`worker-downloader-batch`) |
| `AUDIT_DOCUMENT_CACHE_PRIORITY_SHARE_PERCENT` | `25` | Porcentaje (1..99) de la caché documental para el carril VIP |
| `AUDIT_PRIORITY_ADMISSION_MAX_WAIT_MS` | `1200000` | Espera VIP desde la cual `POST /audit/single` responde `429` + `Retry-After: 60` (mínimo `1000`) |
| `AUDIT_DOCUMENT_STREAM_READ_COUNT` | `5` | Mensajes por lectura del descargador (1..50) |
| `AUDIT_WORKER_EXTRACTION_BATCH_REPLICAS` | `12` | Workers que consumen Gemini batch |
| `AUDIT_WORKER_EXTRACTION_VIP_REPLICAS` | `6` | Workers que consumen Gemini VIP |
| `AUDIT_WORKER_NORMALIZER_REPLICAS` | `4` | Workers que normalizan documentos |
| `AUDIT_WORKER_POLICY_REPLICAS` | `8` | Workers de evaluación de reglas |
| `AUDIT_WORKER_PERSISTENCE_REPLICAS` | `6` | Workers SQL globales; la cola limita a uno por job |
| `AUDIT_PERSISTENCE_QUEUE_TTL` | `604800` | Retención de turnos, pendientes y deduplicación |
| `AUDIT_PERSISTENCE_JOB_SLOTS` | `2` | Slots 1..16 fijados por job; cambiar la variable afecta jobs nuevos |

Cutover y rollback de slots: [SDD de persistencia](../sdd-optimizacion-cuello-botella-persistencia.md). Drenar antes del primer despliegue y antes de volver a imágenes que desconocen slots. Reducir réplicas conserva los turnos en vuelo. TTL no recupera eventos pendientes.

Si desaparece la metadata de slots, el scheduler recupera el contador guardado
en los scopes antes de aplicar configuración nueva. Los turnos particionados
anteriores sin contador recuperable pueden drenarse por su identidad original;
el scheduler rechaza auditorías nuevas de ese job hasta disponer de metadata
consistente. No borrar scopes ni repartir esos pendientes como un job nuevo.
Las métricas reconcilian legacy antes de certificar el índice y responden 503
ante fallos parciales de Redis o reconciliación incompleta.
| `AUDIT_IDEMPOTENCY_KEY_TTL` | `300` | TTL de `X-Idempotency-Key` para `/audit/async` |
| `AUDIT_PENDING_RECLAIM_IDLE_MS` | `600000` | Idle mínimo antes de reclamar mensajes pending |
| `AUDIT_EVENT_MAX_RETRIES` | `3` | Reintentos antes de enviar a DLQ |

## Ejemplos

Auditoría individual:

```powershell
curl.exe -X POST http://localhost:8080/audit/single `
  -H "Content-Type: application/json" `
  -d "{\"disDetNro\":\"D03260400856\"}"
```

Batch async:

```powershell
curl.exe -X POST http://localhost:8080/audit/async `
  -H "Content-Type: application/json" `
  -H "X-Idempotency-Key: demo-20260601-001" `
  -d "{\"facNitSec\":1165,\"date\":\"2025-07-01\",\"dateTo\":\"2025-07-31\",\"limit\":20}"
```

Consultar estado:

```powershell
curl.exe http://localhost:8080/audit/jobs/{jobId}
curl.exe http://localhost:8080/audit/status/{auditId}
```

## Vigencia de entrega configurable

El orquestador copia `auditConfig.diasVigencia` a `dias_vigencia` en Redis,
conservando null. La evaluación prioriza evidencia visual completa, plazo del
cliente y fallback de 60 días, en ese orden. `DeliveryValiditySource` distingue
el origen en el detalle del hallazgo sin añadir campos al contrato persistido.
La ausencia de fechas FDV sigue produciendo `NO_CONCLUYENTE`. El worker de
reglas no necesita consultar SQL nuevamente.

El editor conserva null al guardar otros ajustes; seleccionar un plazo lo
vuelve explícito para el cliente. Ver contrato, validación y rollout en
[la especificación de vigencia archivada en Git](https://github.com/jfrem/AudFact/blob/7ee649f7f06551d52962a4b6f8836fd5d571e690/plans/sdd-vigencia-entrega-dinamica.md).

## Importación desde CSV o XLSX

`bin/audit-import.php` es un cliente CLI de `POST /audit/single`; cada fila entra
por el carril individual. Requiere PHP 8.2 y cURL para enviar; XLSX además requiere
ZIP y SimpleXML. No necesita cargar `.env` ni conectarse directamente a SQL o Redis.

```bash
php bin/audit-import.php dispensaciones.csv --dry-run --column=DisDetNro
php bin/audit-import.php dispensaciones.csv --endpoint=http://localhost:8080/audit/single --output=logs/importacion.csv
php bin/audit-import.php dispensaciones.csv --endpoint=http://localhost:8080/audit/single --output=logs/importacion.csv --resume
```

El encabezado `DisDetNro` y la columna opcional `DisId` se detectan por nombre.
`--column` acepta nombre, letra Excel o índice desde cero. Una sola columna sin
encabezado se interpreta como números de dispensa; archivos ambiguos requieren
selección explícita. XLSX lee `sheet1.xml` o, si no existe, la primera hoja física
del ZIP; no recalcula fórmulas ni aplica formatos de celdas. Los identificadores
deben guardarse como texto para conservar ceros iniciales.

Se usa una pausa de 650 ms por defecto, configurable con `--delay-ms`. Solo se
reintentan HTTP 429/503 (hasta tres intentos); un error de red no se reintenta
automáticamente porque el servidor pudo aceptar el envío. `--resume` omite las
aceptaciones de la bitácora; no verifica que la auditoría haya terminado.
Si el proceso se interrumpe después de la aceptación y antes de escribir la
bitácora, hay que conciliar esa dispensa antes de reanudar: no hay garantía de
exactamente una auditoría por fila. `--dry-run` no verifica existencia en SQL.
