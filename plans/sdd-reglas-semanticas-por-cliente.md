# SDD — Reglas Semánticas Configurables por Cliente (Juez Semántico y Extracción de Ítems)

- **Identificador**: `SDD-SEMANTIC-CLIENT-RULES-001`
- **Fecha**: `2026-12-07`
- **Perfil**: Completo (Riesgo Alto — incluye migración SQL Server, evolución de contratos API REST/internos, pipeline asíncrono Redis/Gemini y UI Next.js)
- **Estado**: Aprobado para implementación tras descubrimiento empírico

---

## Clasificación del Cambio (Triage)

| Dimensión | Valor |
| --- | --- |
| Tipo | Feature / Refactor / Migración / Contrato |
| Riesgo | Alto |
| Persistencia afectada | Sí (`Discolnet.dbo.AudDisp`, estado/caché Redis v2) |
| Contrato externo afectado | Sí (`GET/POST /clients/{clientId}/audit-config`, esquema consumido por `frontend`) |
| Cambio arquitectónico | Sí (desacopla reglas semánticas de constantes PHP hacia configuración por cliente en BD) |
| Producción afectada | Sí (`node1` LAN vía Docker Compose + SQL Server `Discolnet`) |
| Requiere 0.3.1 (cobertura de abstracciones) | No (se preservan las constantes base globales `PRODUCT_PROMPT` / `PERSON_PROMPT` como fallback y capa de seguridad, agregando extensión aditiva por cliente en lugar de reemplazar una tabla fija por detección dinámica) |

---

## FASE 0 — Descubrimiento Empírico Obligatorio

### 0.1 Perímetro de Impacto

| Archivo | Ruta | Categoría | Propósito | Líneas Afectadas | Verificado por Lectura |
| --- | --- | --- | --- | --- | --- |
| `006_add_semantic_rules_to_AudDisp.sql` | `database/migrations/006_add_semantic_rules_to_AudDisp.sql` | `MODIFIED` (`[NEW]`) | DDL idempotente que agrega `SemanticProductRules` y `SemanticPersonRules` (`NVARCHAR(MAX) NULL`) a `Discolnet.dbo.AudDisp` | Completo (archivo nuevo) | Sí (`database/migrations/004_add_DiasVigencia_to_AudDisp.sql` leído 1–35) |
| `AuditConfigModel.php` | `app/Models/AuditConfigModel.php` | `MODIFIED` | Lee/escribe `SemanticProductRules` y `SemanticPersonRules` en `AudDisp` sin romper actualización parcial | `28-142`, `164-267` | Sí (`1-379`) |
| `AuditConfigController.php` | `app/Controllers/AuditConfigController.php` | `MODIFIED` | Valida campos opcionales `semanticProductRules` y `semanticPersonRules` en `POST /clients/{clientId}/audit-config` | `82-142`, helpers privados | Sí (`1-266`) |
| `DocumentAuditOrchestrator.php` | `app/Services/Audit/Pipeline/DocumentAuditOrchestrator.php` | `MODIFIED` | Propaga `semantic_product_rules` y `semantic_person_rules` al estado documental y evento `document_registered` | `575-612` | Sí (`90-240`, `370-425`, `575-630`, `755-946`) |
| `ExtractionPromptBuilder.php` | `app/Services/Audit/Pipeline/ExtractionPromptBuilder.php` | `MODIFIED` | Inyecta `semantic_product_rules` en `buildUserPrompt()` cuando existen candidatos de artículo (`items`) | `123-137` | Sí (`1-160`, `360-461`) |
| `DocumentPolicyEngine.php` | `app/Services/Audit/Pipeline/DocumentPolicyEngine.php` | `MODIFIED` | Expone reglas semánticas del cliente en `buildEvaluationContext()` y las envía en llamadas `PRODUCT` / `PERSON` | `188-200`, `850-859`, `1080-1096` | Sí (`1-520`, `785-860`, `975-1165`, `1400-1515`) |
| `SemanticCandidateCollector.php` | `app/Services/Audit/SemanticCandidateCollector.php` | `MODIFIED` | Incluye `semantic_rules` en `identity()` (`pair_id`) y whitelist de `context` | `12-32` | Sí (`1-38`) |
| `SemanticBatchContract.php` | `app/Services/Audit/SemanticBatchContract.php` | `MODIFIED` | Compone `systemInstruction($purpose, $clientRules)` y `promptHash($purpose, $clientRules)` + valida homogeneidad de reglas en lote | `21-59`, `108-131` | Sí (`1-184`) |
| `SemanticEvaluationStore.php` | `app/Services/Audit/Pipeline/SemanticEvaluationStore.php` | `MODIFIED` | Usa `promptHash($purpose, $clientRules)` en `cacheHash` y aísla `waves()` por hash de `semantic_rules` | `81-94`, `172-180` | Sí (`1-266`) |
| `domain.ts` | `frontend/lib/schemas/domain.ts` | `MODIFIED` | Agrega `semanticProductRules` y `semanticPersonRules` opcionales al `AuditConfigSchema` | `166-174` | Sí (`155-200`) |
| `audfact.ts` | `frontend/lib/api/audfact.ts` | `MODIFIED` | Agrega `semanticProductRules` y `semanticPersonRules` opcionales al tipo `AuditConfigPayload` | `200-214` | Sí (`190-240`) |
| `audit-config-editor.tsx` | `frontend/components/audit/audit-config-editor.tsx` | `MODIFIED` | Unifica la sección UI de Directivas IA por Cliente (System Prompt + reglas semánticas de producto y persona) | `555-610`, `800-1015` | Sí (`515-1030`) |
| `SemanticMatchJudge.php` | `app/Services/Audit/SemanticMatchJudge.php` | `INSPECTED` | Delega en `$this->contract->body($this->gateway, $pairs)`; ya preserva `pairs[*]['context']` sin cambio necesario | N/A | Sí (`1-48`) |
| `SemanticEvaluationWorker.php` | `app/Services/Audit/Pipeline/SemanticEvaluationWorker.php` | `INSPECTED` | Carga `$plan['pairs']` con `context` completo y llama `SemanticMatchJudge::evaluateBatch()` | N/A | Sí (`1-166`) |
| `RulesEvaluationWorker.php` | `app/Services/Audit/Pipeline/RulesEvaluationWorker.php` | `INSPECTED` | Excluye únicamente keys pesadas (`SEMANTIC_SNAPSHOT_EXCLUDED_DOCUMENT_KEYS`: líneas `25-30`); conserva `semantic_product_rules` y `semantic_person_rules` en `snapshot['document_state']` | N/A | Sí (`1-260`, `880-1006`) |
| `ResolvedSemanticResolver.php` | `app/Services/Audit/ResolvedSemanticResolver.php` | `INSPECTED` | Calcula `pair_id` vía `SemanticCandidateCollector::identity($expected, $actual, $context)` con el mismo `$context` | N/A | Sí (`1-98`) |
| `DocumentExtractionWorker.php` | `app/Services/Audit/Pipeline/DocumentExtractionWorker.php` | `INSPECTED` | Calcula `promptContextHash($user, $system)` e incluye `$promptHash` en clave de caché `ExtractionCacheManager::computeCacheKey` | N/A | Sí (`160-230`, `535-610`) |
| `AuditTaskCommitter.php` | `app/Services/Audit/Pipeline/AuditTaskCommitter.php` | `INSPECTED` | Compacta únicamente `extraction_contract`, `fields_config`, `system_prompt` en estado terminal (`AuditMemoryCompactionAndGcTest` valida cadena exacta) | N/A | Sí (`Select-String` + verificación `AuditMemoryCompactionAndGcTest`) |
| `create-config-dialog.tsx` | `frontend/components/audit/create-config-dialog.tsx` | `INSPECTED` | Inicializa clientes con `{ systemPrompt: null, fields: [] }` sin enviar nuevas keys opcionales | N/A | Sí (`1-90`) |
| `page.tsx` y `audit-config-page-client.tsx` | `frontend/app/(dashboard)/clients/audit-config/page.tsx` | `INSPECTED` | Consumen `AuditConfigSchema` y montan `<AuditConfigEditor>` | N/A | Sí (`1-120`) |

#### Criterio de Cierre del Perímetro

| Método de Búsqueda | Patrón | Resultado | Evidencia |
| --- | --- | --- | --- |
| Búsqueda por símbolo | `SemanticBatchContract\|promptHash\|evaluateBatch\|SemanticFlightStore` | 4 archivos core + 1 test de integración + tests unitarios | `app/Services/Audit/**` recorrido completo vía `Get-ChildItem -Recurse` |
| Búsqueda textual (backend) | `auditConfig\|systemPrompt\|system_prompt\|factorConv\|diasVigencia` | Todos los propagadores de `AudDisp` identificados (`AuditConfigModel`, `AuditConfigController`, `AuditDataService`, `DocumentAuditOrchestrator`, `ExtractionPromptBuilder`, `DocumentExtractionWorker`, `DocumentPolicyEngine`, `RulesEvaluationWorker`) | `app/**` recorrido completo vía `Select-String` |
| Búsqueda textual (frontend) | `audit-config\|systemPrompt\|factorConv\|diasVigencia` | `audit-config-editor.tsx`, `create-config-dialog.tsx`, `audfact.ts`, `domain.ts`, `page.tsx` | `frontend/src`, `frontend/app`, `frontend/components`, `frontend/lib` |
| Búsqueda en tests | `Semantic\|AuditConfig\|ExtractionPrompt\|DocumentPolicy\|factor_conv\|system_prompt` | 8 suites de test identificadas en `tests/` | `tests/**` recorrido completo vía `Get-ChildItem -Recurse` |
| Inspección DDL directa | `INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = 'AudDisp'` | 8 columnas confirmadas en SQL Server (`FacNitSec`, `SystemPrompt`, `Activo`, `FecCre`, `FecMod`, `UsuMod`, `FactorConv`, `DiasVigencia`) | Consulta MCP `sqlserver` ejecutada en sesión |

### 0.2 Grafo de Dependencias Acopladas

| Archivo Afectado | Dependencia | Ruta Dependencia | Línea(s) | Relación | Mecanismo | Tipo de Consumidor |
| --- | --- | --- | --- | --- | --- | --- |
| `AuditConfigModel` | `AuditConfigController` | `app/Controllers/AuditConfigController.php` | `23, 59, 136` | Directa | Estática | Repositorio local |
| `AuditConfigModel` | `AuditDataService` | `app/Services/Audit/Pipeline/AuditDataService.php` | `35, 77` | Directa | Estática | Repositorio local |
| `AuditDataService` | `DocumentAuditOrchestrator` | `app/Services/Audit/Pipeline/DocumentAuditOrchestrator.php` | `381` | Directa | Estática | Repositorio local |
| `ExtractionPromptBuilder` | `DocumentExtractionWorker` | `app/Services/Audit/Pipeline/DocumentExtractionWorker.php` | `170-172` | Directa | Estática | Repositorio local |
| `SemanticBatchContract` | `SemanticMatchJudge` | `app/Services/Audit/SemanticMatchJudge.php` | `25, 35, 41` | Directa | Estática | Repositorio local |
| `SemanticBatchContract` | `SemanticEvaluationStore` | `app/Services/Audit/Pipeline/SemanticEvaluationStore.php` | `83, 90` | Directa | Estática | Repositorio local |
| `SemanticBatchContract` | `SemanticFlightStore` | `app/Services/Audit/Pipeline/SemanticFlightStore.php` | `89` | Directa | Estática (`MAX_REASONING_LENGTH`) | Repositorio local |
| `SemanticCandidateCollector` | `DocumentPolicyEngine` | `app/Services/Audit/Pipeline/DocumentPolicyEngine.php` | `35-38` | Directa | Estática | Repositorio local |
| `SemanticCandidateCollector` | `ResolvedSemanticResolver` | `app/Services/Audit/ResolvedSemanticResolver.php` | `31` | Directa | Estática | Repositorio local |
| `AuditConfigController` (REST) | `audfact.ts` / `domain.ts` | `frontend/lib/api/audfact.ts`, `frontend/lib/schemas/domain.ts` | `196-229`, `166-173` | Directa | Contractual HTTP JSON | Repositorio local (Frontend Next.js) |
| `AuditConfigController` (REST) | `CreateConfigDialog` | `frontend/components/audit/create-config-dialog.tsx` | `65` | Transitiva | Contractual HTTP JSON | Repositorio local |
| `AuditConfigController` (REST) | Consumidores externos desconocidos | N/A | N/A | Potencial | Contractual HTTP JSON | `[DESCONOCIDO]` si scripts/operación externa llaman `POST /clients/{id}/audit-config` |

### 0.3 Análisis de Impacto Inverso (Regresiones)

| Cambio Propuesto | Componente Afectado | Ruta:Línea | Tipo de Regresión | Corrección |
| --- | --- | --- | --- | --- |
| Ampliar `AuditConfigModel::saveConfig()` para guardar `SemanticProductRules` y `SemanticPersonRules` | `AuditConfigControllerTest` (`->with(5 args)`) | `tests/Controllers/AuditConfigControllerTest.php:26-39`, `80-89` | `Test` | Mantener firma compatible con parámetros opcionales con valor por defecto y pasar los nuevos parámetros únicamente cuando las claves vengan en el payload (y añadir tests nuevos de controller/model), preservando la invocación de 5 argumentos cuando se omiten. |
| Agregar columnas nuevas a `MERGE Discolnet.dbo.AudDisp` | Callers existentes (`CreateConfigDialog`, scripts SQL/API) que omiten `semanticProductRules` / `semanticPersonRules` | `frontend/components/audit/create-config-dialog.tsx:65`, `app/Models/AuditConfigModel.php:227-239` | `Data` / `Contract` | Usar banderas explícitas `:updProdU` / `:updPersU` en el `MERGE`: solo sobrescribe si el campo estuvo presente en el body (`array_key_exists`), conservando el valor previo en BD cuando se omite y limpiándolo a `NULL` cuando se envía `null` o vacío. |
| Desplegar nuevo código PHP antes de ejecutar migración SQL `006` | `AuditConfigModel::getHeader()` y `upsertHeader()` | `app/Models/AuditConfigModel.php:127, 228` | `Runtime` | Aplicar migración `006_add_semantic_rules_to_AudDisp.sql` **antes** del rollout del código PHP (patrón `004_add_DiasVigencia_to_AudDisp.sql`), y documentar verificación preflight SQL en la Sección 14. |
| Incluir `semantic_rules` en `SemanticCandidateCollector::identity()` sin actualizar `waves()` / `cacheHash` | `SemanticEvaluationStore` / `SemanticEvaluationWorker` / `SemanticBatchContract` | `app/Services/Audit/Pipeline/SemanticEvaluationStore.php:84-92, 177`, `app/Services/Audit/SemanticBatchContract.php:41-55` | `Runtime` / `Data` | Propagar `semantic_rules` en `context` del candidato, incorporarlo en `SemanticBatchContract::promptHash($purpose, $rules)` dentro de `cacheHash`, segmentar `waves()` por hash de `semantic_rules`, y validar homogeneidad en `SemanticBatchContract::normalizeInputPairs()`. |
| Añadir nuevas llaves a `$document` en `DocumentAuditOrchestrator::buildDocumentState()` | `AuditMemoryCompactionAndGcTest` | `tests/Services/Audit/Pipeline/AuditMemoryCompactionAndGcTest.php:57`, `app/Services/Audit/Pipeline/AuditTaskCommitter.php:142` | `Test` | No modificar el string Lua de compactación en `AuditTaskCommitter.php`; el estado expira por `auditTtlSeconds()` y los campos están acotados a máx. 4000 caracteres por tipo. |
| Inyectar `semantic_product_rules` en `ExtractionPromptBuilder` aunque no haya ítems | Docs sin `items` (`VALIDADOR DE DERECHOS`) | `app/Services/Audit/Pipeline/ExtractionPromptBuilder.php:123-137` | `Pipeline` (pérdida de cache hits) | Inyectar `Criterio de homologación configurado para este cliente` **únicamente** dentro del bloque `if ($itemCandidates !== [])`, sin alterar `promptContextHash` ni caché de documentos que no evalúan artículos. |

### 0.4 Verificación de Semántica de Herramientas

| Herramienta | Regla Relevante | Tipo de Evidencia | Evidencia | Cambio Compatible |
| --- | --- | --- | --- | --- |
| PHPUnit `10.5.63` | Ejecuta suite completa vía `php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml` | `Empírica` | Ejecución en sesión (`Tests: 1535, Assertions: 9072, Skipped: 162, exit 0`) | Sí |
| TypeScript (`tsc --noEmit`) | Valida tipos estrictos Zod + Next.js vía `npm run typecheck` en `frontend/` | `Empírica` | Ejecución en sesión (`tsc --noEmit`, exit 0) | Sí |
| SQL Server (`sqlsrv` PDO) | `NVARCHAR(MAX)` y `ISNULL`/`CASE` con `PDO::PARAM_NULL` / `PDO::PARAM_STR`; `AudDisp` sin triggers conflictivos | `Estática` + `Empírica` | Lectura `AuditConfigModel.php:220-267` + consulta `INFORMATION_SCHEMA.COLUMNS` de `AudDisp` | Sí |
| Redis / Lua (`AuditTaskCommitter` + `SemanticEvaluationStore`) | `cjson.encode/decode` preserva strings UTF-8 opcionales y compara `source_fingerprint` canónico | `Estática` | Lectura `SemanticEvaluationStore.php:31-109` y `AuditStateStore.php:249-260` | Sí |
| GitHub Actions CI (`ci.yml`, `frontend-ci.yml`, `deploy-production.yml`) | `ci.yml` valida sintaxis PHP, PHPUnit y que todo `getenv`/`Env::get` esté en `.env.example`; `frontend-ci.yml` ejecuta `npm run typecheck` y `npm run build` | `Estática` | Lectura `.github/workflows/ci.yml:33-120` y `frontend-ci.yml:34-49` | Sí (sin nuevas variables de entorno) |

### 0.5 Matriz de Entornos de Ejecución

| Entorno | Flujo | Invocación Típica | Compatible | Evidencia |
| --- | --- | --- | --- | --- |
| Desarrollo local (Windows + PHP 8.2 / Node) | Pruebas unitarias PHP + typecheck Next.js | `php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml` y `npm run typecheck` en `frontend/` | Sí | Ejecuciones exitosas verificadas en sesión |
| CI automatizado (GitHub Actions) | Lint PHP + PHPUnit + `frontend-ci` (`typecheck` + `build`) | `.github/workflows/ci.yml` y `.github/workflows/frontend-ci.yml` | Sí | Lectura directa de ambos workflows |
| Staging / Preproducción | `N/A` | No existe workflow ni entorno separado de staging en `.github/workflows/` | `N/A` | `.github/workflows/` contiene solo `ci.yml`, `frontend-ci.yml`, `publish-images.yml`, `deploy-production.yml` |
| Producción (`nodo1` LAN) | Despliegue Docker vía `deploy-production.yml` + BD SQL Server `Discolnet` | `docker compose up -d` con imágenes GHCR | Sí (requiere DDL `006` previo al cutover) | Lectura `deploy-production.yml:1-120` + consulta MCP `sqlserver` |
| Testing aislado (Redis) | Integración semántica Redis | `RUN_REDIS_INTEGRATION=1` en `SemanticExecutionRedisTest` | Sí | Lectura `tests/Integration/SemanticExecutionRedisTest.php:38` |

### 0.6 Inventario de Información

| Elemento | Estado | Evidencia (ruta:línea) |
| --- | --- | --- |
| Esquema actual de `Discolnet.dbo.AudDisp` (8 columnas sin reglas semánticas) | `[CONFIRMADO]` | Consulta `sqlserver` MCP `INFORMATION_SCHEMA.COLUMNS` |
| Patrón de migración SQL Server idempotente en `AudDisp` | `[CONFIRMADO]` | `database/migrations/004_add_DiasVigencia_to_AudDisp.sql:1-35` |
| Constantes `PERSON_PROMPT` y `PRODUCT_PROMPT` hardcodeadas en `SemanticBatchContract` | `[CONFIRMADO]` | `app/Services/Audit/SemanticBatchContract.php:21-28` |
| Cálculo de clave de caché semántica y agrupación de olas en Redis | `[CONFIRMADO]` | `app/Services/Audit/Pipeline/SemanticEvaluationStore.php:81-93, 172-180` |
| Contrato actual `GET/POST /clients/{clientId}/audit-config` y sus tests | `[CONFIRMADO]` | `app/Controllers/AuditConfigController.php:53-142`, `tests/Controllers/AuditConfigControllerTest.php:23-140` |
| Editor UI y schemas Zod/TS de configuración por cliente | `[CONFIRMADO]` | `frontend/components/audit/audit-config-editor.tsx:165-265, 415-452, 856-880`, `frontend/lib/schemas/domain.ts:166-173`, `frontend/lib/api/audfact.ts:200-214` |
| Causa del fallo en `V13260601209` (`Tena` vs `Content` rechazado en extracción + juez semántico) | `[CONFIRMADO]` | `logs/responseIA/V13260601209_success_20261207_144949259334_5aab88dc.json:239`, `ExtractionPromptBuilder.php:129-135`, `SemanticBatchContract.php:22` |
| Existencia de otros clientes/scripts externos llamando `POST /clients/{id}/audit-config` fuera del repo | `[DESCONOCIDO]` | Fuera del repositorio local; mitigado por compatibilidad backward estricta |

### 0.7 Información Faltante Crítica

Ninguna. Todas las entidades persistentes, rutas, workers, caché Redis y componentes frontend fueron inspeccionados directamente.

### 0.8 Información Faltante Importante

Ninguna. El usuario definió explícitamente el modelo (base global + reglas/overrides por cliente separado por producto y persona), la sincronización con extracción de `items` y el alcance full-stack.

### 0.9 Información Faltante Opcional

| Dato | Motivo | Impacto |
| --- | --- | --- |
| Clientes o integraciones externas fuera del repositorio que invoquen `POST /clients/{id}/audit-config` | No hay inventario de consumidores externos | Ninguno si envían o no los campos nuevos: se mantiene compatibilidad backward estricta cuando las claves se omiten |

### 0.10 Supuestos Declarados

| ID | Supuesto | Base | Consecuencia si es Falso | Severidad | Estado | Mitigación y Detección | Condición de Cierre |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `SUP-01` | Ningún cliente externo fuera del frontend envía claves llamadas exactamente `semanticProductRules` o `semanticPersonRules` con tipos distintos a `string\|null` | `[INFERIDO]` por búsqueda en el repositorio local (`audfact.ts` es el único consumidor local) | Una petición externa con tipo inválido recibiría HTTP 422 | `S1` | `Abierto` | Validación explícita con mensaje claro en `AuditConfigController` (Sec. 10) | Confirmar ausencia de consumidores externos con nombres reservados |
| `SUP-02` | El límite de 4000 caracteres por campo semántico (`semanticProductRules` / `semanticPersonRules`) cubre las reglas operativas por cliente sin saturar los presupuestos `MAX_REQUEST_BYTES` ni `maxOutputTokens` / TPM de Gemini | `[INFERIDO]` por comparación contra `AuditExecutionConfig::MAX_REQUEST_BYTES` y `GeminiConfig` (las reglas actuales como `FechaAutorizacion` en `1163` miden ~1949 bytes) | Si una EPS requiriera reglas >4000 chars, la API retornaría HTTP 422 hasta ampliar el límite | `S2` | `Mitigado` | Validación temprana HTTP 422 (Sec. 10), monitoreo de errores 422 / tokens `gemini_semantic` (Sec. 19) y ajuste sin migración DDL (`NVARCHAR(MAX)` en Sec. 9) | Confirmar tamaño máximo real usado por operaciones tras configurar las primeras EPS |

### 0.11 Clasificación de Completitud Inicial

**Nivel A — Implementable**. Todo el perímetro fue leído y verificado; existe evidencia empírica de `AudDisp` en SQL Server y baseline PHPUnit/TypeScript verde; los supuestos son únicamente `S1` y `S2` mitigado.

---

## FASE 1 — Especificación

### 1. Objetivo

- **Problema actual**: Las instrucciones del juez semántico (`PRODUCT_PROMPT` y `PERSON_PROMPT`) están hardcodeadas como constantes privadas en `SemanticBatchContract.php`, por lo que no pueden parametrizarse por cliente (`FacNitSec`) desde base de datos ni desde la UI. Adicionalmente, en extracción (`ExtractionPromptBuilder.php`), la regla genérica de coincidencia de `items` tampoco conoce excepciones configuradas por el cliente.
- **Causa raíz**: En `V13260601209` (cliente `1163`), `SemanticBatchContract::PRODUCT_PROMPT` ordena rechazar insumos cuando ambos lados especifican marcas distintas (`Tena` vs `Content` en pañales talla `L`), y `ExtractionPromptBuilder` envía el ítem a `unmatched_articles` provocando dos fallos (`NombreArticulo` y `CantidadEntregada` por `ITEM_SEGMENTATION_INCOMPLETE`).
- **Impacto actual**: Cada excepción de negocio por aseguradora requiere modificar PHP, hacer deploy de contenedores y afecta globalmente a todos los clientes sin posibilidad de aislamiento.
- **Resultado esperado**: Base global inmutable en `SemanticBatchContract` combinada con reglas adicionales/overrides configurables por cliente en `Discolnet.dbo.AudDisp` (`SemanticProductRules` y `SemanticPersonRules`), expuestas por `GET/POST /clients/{clientId}/audit-config`, editables desde Next.js en una sección unificada de Directivas IA, sincronizadas con `ExtractionPromptBuilder` para `items` y aisladas por hash en caché Redis y agrupación de lotes semánticos.
- **Por qué existe este cambio**: Solicitud directa del usuario para desacoplar las reglas del juez semántico hacia configuración por cliente en BD, UI y extracción.

### 2. Alcance

#### Incluido

1. Migración SQL Server idempotente `006_add_semantic_rules_to_AudDisp.sql` agregando `SemanticProductRules` y `SemanticPersonRules` (`NVARCHAR(MAX) NULL`).
2. Soporte en `AuditConfigModel` y `AuditConfigController` para leer, validar y guardar opcionalmente `semanticProductRules` y `semanticPersonRules` con compatibilidad backward.
3. Propagación en `DocumentAuditOrchestrator` → estado Redis / `AuditEvent::TYPE_DOCUMENT_REGISTERED` → `ExtractionPromptBuilder` (cuando existen candidatos de artículo) y `DocumentPolicyEngine` → `SemanticCandidateCollector` → `SemanticEvaluationStore` → `SemanticBatchContract`.
4. Aislamiento estricto de caché semántica Redis (`promptHash` + `cacheHash`) y agrupación de lotes (`waves()` + `normalizeInputPairs()`).
5. Interfaz de edición en `frontend` (`AuditConfigEditor`, `domain.ts`, `audfact.ts`) bajo la sección unificada de Directivas IA por Cliente (Producto y Persona) y documentación sincronizada (`plans/*`, `.agent/skills/*`).

#### Excluido

- Edición libre o sobrescritura destructiva del prompt base de seguridad/formato (`ANTI-INJECTION`, `pair_id`, `CONCISE_REASONING_DIRECTIVE`, `responseSchema`) desde BD.
- Reglas granulares por código CUM individual o por SKU en tabla hija separada.
- Cambios en `AuditTaskCommitter.php` sobre la compactación terminal de documentos.
- Ejecución automática de migraciones en `deploy-production.yml` (sigue siendo prerequisito operativo SQL previo al rollout, igual que `001`–`005`).

### 3. Non Goals

- No se crea un editor de `SemanticProductRules` / `SemanticPersonRules` por documento dentro de `AudDispCampo`; la granularidad de esta entrega es por cliente (`FacNitSec` en `AudDisp`), separada por propósito (`PRODUCT` vs `PERSON`).
- No se introducen variables de entorno nuevas en `.env.example` ni en GitHub Actions.

### 4. Estado Actual

- `[CONFIRMADO]` `AudDisp` tiene columnas `FacNitSec`, `SystemPrompt`, `Activo`, `FecCre`, `FecMod`, `UsuMod`, `FactorConv`, `DiasVigencia` (`INFORMATION_SCHEMA.COLUMNS`).
- `[CONFIRMADO]` `AuditConfigModel::getConfig()` retorna `{ nitSec, activo, systemPrompt, factorConv, diasVigencia, documents }` (`AuditConfigModel.php:111-118`).
- `[CONFIRMADO]` `SemanticBatchContract` expone `systemInstruction(SemanticMatchPurpose $purpose)` y `promptHash(SemanticMatchPurpose $purpose)` sin parámetros de cliente (`SemanticBatchContract.php:24-33`).
- `[CONFIRMADO]` `SemanticEvaluationStore::buildPlan()` calcula `cacheHash` con `SemanticBatchContract::promptHash($purpose)` y `waves()` agrupa por `purpose + sha256(document_context)` (`SemanticEvaluationStore.php:84-92, 177`).
- `[CONFIRMADO]` `DocumentPolicyEngine` no pasa reglas del cliente en `buildEvaluationContext()` ni en `evaluateSemanticField()` / `evaluateArticleSetField()` (`DocumentPolicyEngine.php:188-200, 851-858, 1089-1095`).
- `[CONFIRMADO]` `ExtractionPromptBuilder::buildUserPrompt()` construye candidatos de artículo sin criterio de homologación específico del cliente (`ExtractionPromptBuilder.php:123-132`).

### 5. Estado Objetivo

- **Arquitectura objetivo**:
  1. **Persistencia (`AudDisp`)**: almacena `SemanticProductRules` y `SemanticPersonRules` por cliente (`NULL` = comportamiento actual 100% preservado).
  2. **API Config (`/clients/{clientId}/audit-config`)**: `GET` entrega ambos campos (`string|null`). `POST` acepta ambos campos opcionalmente: si se omiten, preserva el valor en BD; si se envían (`string|null`), recorta espacios y persiste `NULL` si queda vacío o texto válido si `<= 4000` caracteres (`422` si excede o no es `string|null`).
  3. **Extracción (`ExtractionPromptBuilder`)**: si el documento evalúa candidatos de artículo (`$itemCandidates !== []`) y el cliente tiene `semantic_product_rules`, añade el criterio configurado inmediatamente después de la instrucción de coincidencia homóloga en `items`, cambiando automáticamente `promptContextHash` y aislando caché por cliente.
  4. **Comparación Semántica (`DocumentPolicyEngine` → `SemanticBatchContract`)**:
     - `DocumentPolicyEngine` inyecta `semantic_rules` correspondiente al propósito (`semantic_product_rules` para `PRODUCT`, `semantic_person_rules` para `PERSON`) dentro del `context` del par enviado a `SemanticMatchResolver`.
     - `SemanticCandidateCollector` incorpora `semantic_rules` en `pair_id` y lo conserva en `candidate['context']['semantic_rules']`.
     - `SemanticEvaluationStore` incluye `SemanticBatchContract::promptHash($purpose, $clientRules)` en `cacheHash` y agrupa `waves()` por `purpose + sha256(document_context) + sha256(semantic_rules)`.
     - `SemanticBatchContract` anexa el bloque de reglas específicas del cliente con precedencia explícita sobre restricciones contrarias de la base global, manteniendo intacto `responseSchema` y `CONCISE_REASONING_DIRECTIVE`, y rechaza con `InvalidArgumentException('semantic_batch_rules_mixed')` si un lote combina reglas distintas.
  5. **Frontend (`AuditConfigEditor`)**: sección unificada *"Directivas IA por Cliente"* (`System Prompt` + dos `Textarea` independientes y agnósticos para `Producto / Insumo` y `Identidad de Personas`).

### 6. Decisiones Arquitectónicas

| ID | Decisión | Alternativas Rechazadas | Justificación |
| --- | --- | --- | --- |
| `DEC-01` | Agregar `SemanticProductRules` y `SemanticPersonRules` en `Discolnet.dbo.AudDisp` (`NVARCHAR(MAX) NULL`) | Crear tabla nueva `AudDispSemanticRule` 1:N | Es configuración 1:1 por cliente igual que `SystemPrompt`, `FactorConv` y `DiasVigencia`; evita JOINs adicionales y simplifica el `MERGE` atómico en `AuditConfigModel`. |
| `DEC-02` | Modelo aditivo con precedencia explícita (`Base Global + Reglas del Cliente + CONCISE_REASONING_DIRECTIVE`) | Reemplazo total del prompt semántico por cliente | Evita que un error humano en UI elimine las defensas anti-inyección, las reglas químicas de medicamentos o el contrato JSON estricto `pair_id`/`is_match`/`reasoning`. |
| `DEC-03` | Propagar `semantic_product_rules` también a `ExtractionPromptBuilder` cuando `$itemCandidates !== []` | Aplicarlo solo en `SemanticBatchContract` | En `V13260601209`, sin alinear extracción, el artículo cayó en `unmatched_articles` causando además `ITEM_SEGMENTATION_INCOMPLETE` en `CantidadEntregada`. |
| `DEC-04` | Preservar valor existente en BD cuando `POST` omite `semanticProductRules` / `semanticPersonRules`, y actualizar explícitamente (incluso a `NULL`) cuando la clave existe | Exigir obligatoriamente ambas claves en `POST` | Evita romper `CreateConfigDialog`, integraciones previas y mocks existentes en `AuditConfigControllerTest`. |
| `DEC-05` | Limitar longitud máxima de cada regla semántica en `AuditConfigController` a `4000` caracteres (`mb_strlen`) | Sin límite de longitud | Previene payloads gigantes que afecten `MAX_REQUEST_BYTES`, caché Redis o consumo TPM/RPM de Gemini (`SUP-02`). |

#### 6.1 Estrategia de Cambio y Excepciones

| Dimensión | Valor |
| --- | --- |
| Estrategia | Refactorización incremental |
| Fila de la compuerta aplicada | Componente productivo con API, datos persistidos (`AudDisp`, caché Redis v2) y consumidores activos (`frontend`, workers) |
| Candidatas descartadas y desempate | Clean rebuild descartado por conservar tablas legacy `AudDisp`, claves `semantic:match:v6` y endpoints `/clients/{id}/audit-config` |
| Fuente del alcance MVP | Respuestas del usuario en conversación (`A1`, `A2`, `A3` de `2026-12-07`) |

Excepciones: `Ninguna`.

### 7. Dependencias

| Dependencia | Tipo | Versión | Impacto |
| --- | --- | --- | --- |
| SQL Server (`Discolnet`) | Base de datos | N/A (`pdo_sqlsrv`) | Requiere ejecutar migración `006` antes del código PHP |
| Redis | Caché / Streams | Existente en `docker-compose.yml` | Aislamiento automático de nuevas claves por cambio de `cacheHash` / `promptHash` |
| Google Gemini API | Servicio IA | `gemini-3.8-flash` | Recibe prompt compuesto; esquema cerrado sin cambios |
| Next.js / React / Zod | Frontend | `next ^15.2.0`, `zod ^3.24.1` | Actualización de schema y componente `AuditConfigEditor` |

#### 7.1 Fuentes de Verdad

| Artefacto | Fuente de Verdad | Evidencia | ¿Conflicto Detectado? |
| --- | --- | --- | --- |
| Reglas semánticas base (`PRODUCT_PROMPT`, `PERSON_PROMPT`) | Código (`SemanticBatchContract.php`) | `SemanticBatchContract.php:21-22` | `[CONFIRMADO]` Sin conflictos detectados |
| Overrides semánticos por cliente | BD (`Discolnet.dbo.AudDisp.SemanticProductRules`, `SemanticPersonRules`) | Migración `006` + `AuditConfigModel.php` | `[CONFIRMADO]` Sin conflictos detectados |
| Contrato REST `/clients/{clientId}/audit-config` | `AuditConfigController.php` + `AuditConfigSchema` (`domain.ts`) | `AuditConfigController.php`, `frontend/lib/schemas/domain.ts:166-173` | `[CONFIRMADO]` Sin conflictos detectados |

### 8. Invariantes

| Invariante | Enforcement | Validación |
| --- | --- | --- |
| Un cliente sin reglas (`NULL`) produce exactamente el mismo `systemInstruction` y `promptHash` actual | Condicional `if ($normalizedRules !== null)` en `SemanticBatchContract::systemInstruction()` y `ExtractionPromptBuilder` | Test PHPUnit verificando igualdad exacta de `promptHash($purpose)` |
| Pares con reglas semánticas distintas nunca comparten batch ni entrada de caché Redis | `SemanticCandidateCollector::identity()` + `SemanticEvaluationStore::waves()` + `SemanticBatchContract::normalizeInputPairs()` | Tests unitarios en `SemanticBatchContractTest` y `SemanticEvaluationStoreTest` |
| `ResolvedSemanticResolver` y `SemanticCandidateCollector` generan el mismo `pair_id` | Ambos invocan `SemanticCandidateCollector::identity()` con `context['semantic_rules']` | Test `plan()` + `evaluateResolved()` en `DocumentPolicyEngineTest` |
| El `responseSchema` del juez semántico (`pair_id`, `is_match`, `reasoning`) y el de extracción no admiten propiedades inyectadas desde reglas de cliente | Solo se modifica texto de instrucciones, nunca `schema()` | Test de schema en `SemanticBatchContractTest` |

### 9. Modelo de Datos

- **Tabla modificada**: `Discolnet.dbo.AudDisp`
- **Columnas agregadas**:
  - `SemanticProductRules NVARCHAR(MAX) NULL`
  - `SemanticPersonRules NVARCHAR(MAX) NULL`
- **Impacto Redis**:
  - Document state en `audit:{auditId}`: agrega claves `semantic_product_rules (?string)` y `semantic_person_rules (?string)`.
  - Clave de caché `semantic:match:v6:...`: cambia automáticamente el segmento `cache_hash` únicamente cuando `semantic_rules` es no vacío, sin colisión con entradas existentes.
  - Clave de caché extracción `ExtractionCacheManager`: cambia automáticamente `promptHash` únicamente para clientes que tengan `semantic_product_rules` configurado y en documentos con candidatos de artículo.

#### Script de Cambio

```sql
-- =============================================================
-- Migración: 006_add_semantic_rules_to_AudDisp.sql
-- Tabla: Discolnet.dbo.AudDisp
--
-- Propósito:
--   Desacoplar las reglas adicionales/overrides del juez semántico
--   por cliente, separadas para productos (SemanticProductRules) y
--   personas (SemanticPersonRules).
--
-- Idempotencia:
--   Verifica COL_LENGTH antes de alterar la tabla.
--   NULL indica usar únicamente la regla base global del sistema.
-- =============================================================

IF COL_LENGTH('Discolnet.dbo.AudDisp', 'SemanticProductRules') IS NULL
BEGIN
    ALTER TABLE Discolnet.dbo.AudDisp
    ADD SemanticProductRules NVARCHAR(MAX) NULL;

    PRINT 'Columna SemanticProductRules agregada exitosamente a Discolnet.dbo.AudDisp.';
END
ELSE
BEGIN
    PRINT 'La columna SemanticProductRules ya existe en Discolnet.dbo.AudDisp. Sin cambios.';
END
GO

IF COL_LENGTH('Discolnet.dbo.AudDisp', 'SemanticPersonRules') IS NULL
BEGIN
    ALTER TABLE Discolnet.dbo.AudDisp
    ADD SemanticPersonRules NVARCHAR(MAX) NULL;

    PRINT 'Columna SemanticPersonRules agregada exitosamente a Discolnet.dbo.AudDisp.';
END
ELSE
BEGIN
    PRINT 'La columna SemanticPersonRules ya existe en Discolnet.dbo.AudDisp. Sin cambios.';
END
GO
```

#### Orden de Ejecución

1. Ejecutar `database/migrations/006_add_semantic_rules_to_AudDisp.sql` en SQL Server `Discolnet`.
2. Verificar columnas con `COL_LENGTH`.
3. Desplegar aplicación Backend (PHP) y Frontend (Next.js).

#### Migración de Datos

| Origen | Transformación | Destino | Validación |
| --- | --- | --- | --- |
| Filas existentes en `Discolnet.dbo.AudDisp` | Valor inicial `NULL` automático por DDL nullable | `AudDisp.SemanticProductRules`, `AudDisp.SemanticPersonRules` | `SELECT COUNT(*) FROM Discolnet.dbo.AudDisp WHERE SemanticProductRules IS NOT NULL` = `0` tras DDL |

#### Rollback

```sql
-- Rollback de aplicación: volver a la imagen Docker previa conservando las columnas NULL.
-- Solo si se requiere revertir el esquema explícitamente (destruye reglas guardadas):
IF COL_LENGTH('Discolnet.dbo.AudDisp', 'SemanticPersonRules') IS NOT NULL
BEGIN
    ALTER TABLE Discolnet.dbo.AudDisp DROP COLUMN SemanticPersonRules;
END
GO

IF COL_LENGTH('Discolnet.dbo.AudDisp', 'SemanticProductRules') IS NOT NULL
BEGIN
    ALTER TABLE Discolnet.dbo.AudDisp DROP COLUMN SemanticProductRules;
END
GO
```

### 10. Contratos

#### Clasificación del Contrato

| Dimensión | Valor |
| --- | --- |
| Tipo | API REST (`GET/POST /clients/{clientId}/audit-config`) + Eventos internos (`document_registered`, `semantic_requested`) |
| Visibilidad | Público interno (consumido por Frontend Next.js) + Interno Redis |
| Productor | `AuditConfigController`, `DocumentAuditOrchestrator`, `DocumentPolicyEngine` |
| Consumidores | `frontend/lib/api/audfact.ts`, `DocumentExtractionWorker`, `SemanticEvaluationWorker` |
| Versionado | N/A (extensión backward-compatible) |
| Compatibilidad requerida | Ambas (backward y forward para clientes existentes que omiten las nuevas claves) |
| Enforcement | Validación en `AuditConfigController::save()` + `AuditConfigSchema` (`zod`) + tests PHPUnit / `tsc` |

#### Antes

- `GET /clients/{clientId}/audit-config` -> `data`: `{ nitSec, activo, systemPrompt, factorConv, diasVigencia, documents }`
- `POST /clients/{clientId}/audit-config` -> body: `{ systemPrompt, factorConv?, diasVigencia?, fields }`

#### Después

- `GET /clients/{clientId}/audit-config` -> `data` agrega:
  - `semanticProductRules`: `string | null`
  - `semanticPersonRules`: `string | null`
- `POST /clients/{clientId}/audit-config` -> body agrega opcionales:
  - `semanticProductRules?: string | null` (máx. 4000 caracteres tras `trim`; vacío se normaliza a `null`; si se omite la clave, se preserva el valor actual en BD).
  - `semanticPersonRules?: string | null` (mismas reglas de validación y preservación).
- Rechazo HTTP `422`:
  - Si `semanticProductRules` / `semanticPersonRules` se envía y no es `string|null`.
  - Si su longitud recortada supera `4000` caracteres (`mb_strlen($trimmed, 'UTF-8') > 4000`).

### 11. Trazabilidad de Requisitos

| ID | Requisito | Implementación | Validación |
| --- | --- | --- | --- |
| `REQ-01` | Desacoplar reglas del juez semántico hacia BD por cliente, separado por producto y persona | `006_add_semantic_rules_to_AudDisp.sql`, `AuditConfigModel.php`, `AuditConfigController.php` | `AuditConfigModelTest`, `AuditConfigControllerTest` |
| `REQ-02` | Combinar base global + overrides del cliente con precedencia explícita sin romper caché ni lotes | `SemanticBatchContract.php`, `SemanticCandidateCollector.php`, `SemanticEvaluationStore.php`, `DocumentPolicyEngine.php` | `SemanticBatchContractTest`, `SemanticEvaluationStoreTest`, `DocumentPolicyEngineTest` |
| `REQ-03` | Sincronizar la regla de producto con extracción (`items` vs `unmatched_articles`) para evitar `ITEM_SEGMENTATION_INCOMPLETE` en `CantidadEntregada` | `DocumentAuditOrchestrator.php`, `ExtractionPromptBuilder.php` | `DocumentAuditOrchestratorTest`, `ExtractionPromptBuilderTest` |
| `REQ-04` | Editar ambas reglas desde la UI Next.js de forma genérica por cliente | `frontend/lib/schemas/domain.ts`, `frontend/lib/api/audfact.ts`, `frontend/components/audit/audit-config-editor.tsx` | `npm run typecheck` + `npm run build` |

### 12. Impact Analysis

| Componente | Dependencia | Impacto | Cambio Requerido | Evidencia |
| --- | --- | --- | --- | --- |
| `AuditConfigModel` | `Discolnet.dbo.AudDisp` | Lee/escribe 2 columnas nuevas | Actualizar `getHeader()`, `getConfig()`, `saveConfig()`, `upsertHeader()` | `app/Models/AuditConfigModel.php:111-267` |
| `AuditConfigController` | `AuditConfigModel` | Valida 2 campos opcionales | Normalizar/validar en `save()` | `app/Controllers/AuditConfigController.php:82-142` |
| `DocumentAuditOrchestrator` | `AuditDataService` | Propaga reglas a documento | Añadir keys en `buildDocumentState()` | `app/Services/Audit/Pipeline/DocumentAuditOrchestrator.php:577-611` |
| `ExtractionPromptBuilder` | `DocumentExtractionWorker` | Modifica prompt usuario cuando hay candidatos | Anexar `semantic_product_rules` | `app/Services/Audit/Pipeline/ExtractionPromptBuilder.php:123-132` |
| `DocumentPolicyEngine` | `SemanticMatchResolver` | Envía regla en contexto semántico | Pasar `semantic_rules` en `PRODUCT` y `PERSON` | `app/Services/Audit/Pipeline/DocumentPolicyEngine.php:188-200, 851-858, 1089-1095` |
| `SemanticBatchContract` / `SemanticEvaluationStore` | `SemanticMatchJudge` / Redis | Prompt dinámico + aislamiento caché/olas | Aceptar `?string $clientRules`, hashear y agrupar | `SemanticBatchContract.php:24-58`, `SemanticEvaluationStore.php:81-93, 177` |
| Frontend config UI | REST API | Render y envío de reglas | Actualizar schema, payload y componente editor | `domain.ts:166-173`, `audfact.ts:200-214`, `audit-config-editor.tsx:173-452` |

### 13. Cambios por Archivo

- **`[NEW]` `database/migrations/006_add_semantic_rules_to_AudDisp.sql`**: DDL completo listado en Sección 9.
- **`[MODIFY]` `app/Models/AuditConfigModel.php`** (`getConfig()`, `getHeader()`, `saveConfig()`, `upsertHeader()`, líneas observadas: `111-267`):
  - Antes: lee y actualiza `FacNitSec, SystemPrompt, Activo, FecCre, FecMod, FactorConv, DiasVigencia`.
  - Después: agrega `SemanticProductRules` y `SemanticPersonRules`, los mapea usando `SemanticBatchContract::normalizeClientRules()`, y recibe `array $semanticRules = []` en `saveConfig()`/`upsertHeader()` con actualización condicional (`CASE WHEN :updProdU = 1 THEN :semProdU ELSE target.SemanticProductRules END`) según las claves presentes.
- **`[MODIFY]` `app/Controllers/AuditConfigController.php`** (`save()`, líneas observadas: `82-142`):
  - Antes: valida `fields`, `systemPrompt`, `factorConv`, `diasVigencia`.
  - Después: añade `validateSemanticRule(mixed $raw, string $key): ?string` (acepta `null|string`, recorta espacios, vacío -> `null`, rechaza `mb_strlen > 4000` con HTTP `422`) y pasa el mapa `$semanticRules` a `saveConfig()` únicamente cuando viene al menos una clave en `$body`.
- **`[MODIFY]` `app/Services/Audit/Pipeline/DocumentAuditOrchestrator.php`** (`buildDocumentState()`, líneas observadas: `577-611`):
  - Antes: retorna `'system_prompt'` y `'factor_conv'` desde `$context['auditConfig']`.
  - Después: agrega `'semantic_product_rules' => $context['auditConfig']['semanticProductRules'] ?? null` y `'semantic_person_rules' => $context['auditConfig']['semanticPersonRules'] ?? null`.
- **`[MODIFY]` `app/Services/Audit/Pipeline/ExtractionPromptBuilder.php`** (`buildUserPrompt()`, líneas observadas: `123-133`):
  - Antes: tras los candidatos de artículo agrega únicamente `'En items, extrae solo articulos visibles que coincidan de forma exacta u homologa con esos candidatos.'`.
  - Después: si `trim((string) ($payload['semantic_product_rules'] ?? '')) !== ''`, agrega inmediatamente `'Criterio de homologación configurado para este cliente (incluye en items si cumple este criterio): ' . $semanticProductRules`.
- **`[MODIFY]` `app/Services/Audit/Pipeline/DocumentPolicyEngine.php`** (`buildEvaluationContext()`, `evaluateArticleSetField()`, `evaluateSemanticField()`, líneas observadas: `188-200`, `851-858`, `1089-1095`):
  - Antes: `$context` no incluye `semantic_product_rules` / `semantic_person_rules` y `evaluate()` no envía `semantic_rules`.
  - Después: `buildEvaluationContext()` incluye `semantic_product_rules` y `semantic_person_rules` normalizados (`?string`); ambos puntos de invocación a `$this->semanticJudge->evaluate()` añaden `'semantic_rules' => ...` acorde al `call_purpose`.
- **`[MODIFY]` `app/Services/Audit/SemanticCandidateCollector.php`** (`identity()`, `evaluate()`, líneas observadas: `12-32`):
  - Antes: `$pair` hashea `[$purpose->value, $field, $expected, $actual, $document_context]` y `context` copia 6 claves.
  - Después: `$pair` agrega `(string) ($context['semantic_rules'] ?? '')` al final (solo cuando viene no vacío o normalizado como `''`; esperar igualdad exacta preservando hash cuando `semantic_rules === ''`: aplicar `array_merge` o solo incluirlo en el hash cuando `$semanticRules !== ''`, de modo que clientes sin regla mantengan el mismo `pair_id` previo!) y agrega `'semantic_rules'` a la lista blanca si no está vacío.
- **`[MODIFY]` `app/Services/Audit/SemanticBatchContract.php`** (`systemInstruction()`, `promptHash()`, `body()`, `normalizeInputPairs()`, líneas observadas: `24-58`, `108-131`):
  - Antes: `systemInstruction(SemanticMatchPurpose $purpose)` y `promptHash(SemanticMatchPurpose $purpose)` ignoran reglas de cliente; `body()` no valida `semantic_rules`.
  - Después: acepta `?string $clientRules = null`; cuando `$clientRules` trimado es no vacío, concatena el bloque de precedencia antes de `CONCISE_REASONING_DIRECTIVE`; `normalizeInputPairs()` verifica homogeneidad de `semantic_rules` en el lote (`semantic_batch_rules_mixed`).
- **`[MODIFY]` `app/Services/Audit/Pipeline/SemanticEvaluationStore.php`** (`buildPlan()`, `waves()`, líneas observadas: `81-93`, `172-180`):
  - Antes: `promptHash($purpose)` sin reglas de cliente; `waves()` agrupa por `purpose:hash(document_context)`.
  - Después: extrae `$clientRules` de `$candidate['context']['semantic_rules'] ?? null`, llama `SemanticBatchContract::promptHash($purpose, $clientRules)` y en `waves()` agrupa por `purpose:hash(document_context):hash(semantic_rules)` (conservando `purpose:hash(document_context)` o hash unificado).
- **`[MODIFY]` `frontend/lib/schemas/domain.ts`**, **`frontend/lib/api/audfact.ts`**, **`frontend/components/audit/audit-config-editor.tsx`**:
  - Actualiza contrato Zod/TS y agrega campos editables de reglas semánticas (Producto/Persona) en `AuditConfigEditor`.

### 14. Plan de Migración

#### Prerequisitos
- Backup de `Discolnet.dbo.AudDisp`.
- Verificar ventana operativa para ejecutar DDL en `Discolnet`.

#### Ejecución
1. Ejecutar `database/migrations/006_add_semantic_rules_to_AudDisp.sql`.
2. Validar existencia de columnas (`COL_LENGTH('Discolnet.dbo.AudDisp', 'SemanticProductRules') IS NOT NULL` y `SemanticPersonRules`).
3. Desplegar imágenes Backend PHP + Frontend Next.js en producción (`deploy-production.yml`).
4. Desde la UI o SQL, configurar para el cliente `1163` (`FAMISANAR EPS`) la regla de pañales en `SemanticProductRules`.

#### Validaciones Previas
- Suite PHPUnit completa sin errores y `npm run typecheck` + `npm run build` limpios.

#### Validaciones Posteriores
- `GET /clients/1163/audit-config` retorna `200` con `semanticProductRules` y `semanticPersonRules`.
- Re-auditoría de `V13260601209` tras configurar pañales en `1163` evalúa `NombreArticulo` y `CantidadEntregada` correctamente.

#### Rollback
- Revertir imágenes Docker al tag anterior en GitHub Actions (`deploy-production.yml` modo `rollback`); las columnas `NULL` en `AudDisp` son inofensivas para versiones previas.

### 15. Casos Límite

| Condición | Comportamiento Esperado | Resultado Verificable |
| --- | --- | --- |
| Cliente con `SemanticProductRules = NULL` y `SemanticPersonRules = NULL` | Comportamiento 100% idéntico al actual (mismo prompt, mismo `promptHash`) | `assertSame` contra hash previo |
| `POST /clients/{id}/audit-config` omite `semanticProductRules` / `semanticPersonRules` | Preserva los valores previos almacenados en `AudDisp` sin borrarlos | Query/mock verifica `:updProdU = 0` |
| `POST /clients/{id}/audit-config` envía `semanticProductRules: ""` o `null` | Limpia `SemanticProductRules` a `NULL` | Mock verifica `:updProdU = 1` y `PDO::PARAM_NULL` |
| `POST` envía string `> 4000` caracteres o valor no string (ej. array/int) | Rechaza antes de persistir | Respuesta HTTP `422` |
| Lote semántico con dos pares del mismo `purpose` pero distinto `semantic_rules` | `SemanticEvaluationStore::waves()` los separa en olas/batches distintos; `SemanticBatchContract::normalizeInputPairs()` rechaza lotes mezclados | `assertCount(2, $waves)` y `InvalidArgumentException('semantic_batch_rules_mixed')` |
| Mismo par (`PAÑAL TENA ...` vs `PAÑAL ... CONTENT ...`) evaluado para dos clientes (uno con regla de pañales y otro `NULL`) | Caché Redis genera claves `cache_hash` distintas; no hay contaminación cruzada de veredictos | `assertNotSame(cacheKeyA, cacheKeyB)` |

### 16. Testing

#### Nuevos Tests
- `SemanticBatchContractTest`:
  - `systemInstruction` y `promptHash` sin regla de cliente preservan exactitud previa.
  - `systemInstruction` con `clientRules` incluye bloque de precedencia antes de `CONCISE_REASONING_DIRECTIVE` y produce distinto `promptHash`.
  - `body()` / `normalizeInputPairs()` rechaza pares con `semantic_rules` mezclados en un mismo lote.
- `SemanticEvaluationStoreTest`:
  - Pares idénticos con distinto `semantic_rules` producen `pair_id`/`cacheKey` distintos y `waves()` separados.
- `ExtractionPromptBuilderTest`:
  - `buildUserPrompt()` incluye `Criterio de homologación configurado para este cliente` cuando hay candidatos de artículo y `semantic_product_rules`, y lo omite si no hay candidatos de artículo.
- `DocumentPolicyEngineTest`:
  - `evaluate()` y `plan()` + `evaluateResolved()` propagan `semantic_product_rules` para `ARTICLE_NAME` y `semantic_person_rules` para `PERSON_NAME`.
- `DocumentAuditOrchestratorTest`:
  - Propaga `semantic_product_rules` y `semantic_person_rules` en estado documental / payload emitido.
- `AuditConfigModelTest` y `AuditConfigControllerTest`:
  - Lectura/guardado de `semanticProductRules` y `semanticPersonRules`, preservación al omitir clave, borrado explícito con `null`/vacío, rechazo HTTP `422` por tipo inválido o `> 4000` caracteres.

#### Tests Modificados
- Ninguno destructivo; únicamente ampliación aditiva de suites existentes.

#### Tests Eliminados
- Ninguno.

#### Verificaciones Manuales
- En UI (`/clients/audit-config?clientId=1163`): ingresar la regla de homologación en "Reglas semánticas: productos / artículos", guardar y confirmar que recargar la página persiste el texto.

### 17. Riesgos

| Riesgo | Tipo | Severidad | Mitigación |
| --- | --- | --- | --- |
| Regla redactada por usuario contradice formato JSON o intenta inyección | Seguridad / técnico | Media | `SemanticBatchContract::schema()` permanece cerrado y la directiva final de formato (`CONCISE_REASONING_DIRECTIVE`) se adjunta después de las reglas de cliente; límite de 4000 chars |
| Despliegue de PHP antes de ejecutar migración SQL `006` | Migración / operativo | Alta | Orden documentado en Sec. 14; validación SQL antes de deploy |
| Pérdida parcial de batching cuando muchos pares tienen distinta configuración | Rendimiento | Baja | La granularidad es por cliente (normalmente un job/lote evalúa facturas del mismo `NitSec`) |

### 18. Criterios de Aceptación

1. Migración SQL `database/migrations/006_add_semantic_rules_to_AudDisp.sql` es idempotente al ejecutarse 2 veces seguidas.
2. `GET /clients/{id}/audit-config` devuelve `semanticProductRules` y `semanticPersonRules` (`string|null`).
3. `POST /clients/{id}/audit-config` persiste valores válidos, preserva existentes si se omiten, limpia a `NULL` si se envía `null`/`""` y responde `422` si supera `4000` chars o tipo inválido.
4. `SemanticBatchContract`, `SemanticEvaluationStore` y `ExtractionPromptBuilder` aplican reglas diferenciadas para producto/persona sin colisión de caché Redis ni mezcla en lotes.
5. Suite PHPUnit completa (`php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml`) en verde sin fallos ni regresiones.
6. Frontend Next.js pasa `npm run typecheck` y `npm run build` sin errores.

### 19. Observabilidad

| Señal | Tipo | Antes (baseline) | Después (esperado) | Fuente | Umbral / Condición | Acción |
| --- | --- | --- | --- | --- | --- | --- |
| Tasa de rechazo HTTP `422` en `POST /clients/{id}/audit-config` | Log / HTTP | `0` errores por longitud de regla semántica | `0` en uso normal; `422` determinista si `> 4000` chars | Nginx / PHP `logs/` | Aumento sostenido de `422` en UI | Revisar si operaciones requiere ampliar límite `4000` en `AuditConfigController` |
| Fallos de lote semántico `semantic_batch_rules_mixed` | Log de worker | No existe | `0` ocurrencias | `logs/` (`SemanticEvaluationWorker`) | `>= 1` ocurrencia | Revisar aislamiento por `semantic_rules` en `SemanticEvaluationStore::waves()` |
| Tokens y `semantic_cache_hits` | Métrica (`/audit/results/{facNro}` → `timings`) | Caché global por `purpose` | Caché aislada por cliente+regla; `semantic_request_failures = 0` | `timings.gemini_semantic` | `semantic_request_failures > 0` tras configurar regla | Inspeccionar longitud/claridad de regla del cliente y rollback limpiando columna a `NULL` |

### 20. Estrategia de Rollout

| Dimensión | Valor |
| --- | --- |
| Estrategia de despliegue | Directo controlado (DDL expand primero → cutover de contenedores) |
| Orden entre productores y consumidores | BD (`006`) primero → Backend PHP + Frontend Next.js simultáneo vía `deploy-production.yml` |
| Coexistencia entre versiones | Sí (columnas `NULL` son ignoradas por código anterior) |
| Compatibilidad requerida durante rollout | Backward (`omitir` claves nuevas conserva estado en BD) |
| Condición para avanzar rollout | `006` aplicada sin errores + CI (`phpunit`, `typecheck`, `build`) en verde |
| Condición para detener rollout | Errores SQL en `AudDisp` o incremento de `500` en `/clients/*/audit-config` / workers semánticos |
| Condición de rollback | Cualquier fallo en `AuditConfigModel` o `SemanticEvaluationWorker` en producción |
| Acción de rollback | Si es regla puntual: limpiar `SemanticProductRules = NULL` en UI/BD; si es regresión de código: rollback GHCR en `deploy-production.yml` |
| Tiempo máximo para iniciar rollback | `< 10` minutos tras detectar el incidente |
| Responsable de decisión | Líder técnico / operador de despliegue |

---

## FASE 2 — Auditoría de Consistencia

| Verificación | Estado | Evidencia |
| --- | --- | --- |
| Todas las entidades persistentes mencionadas por la especificación están definidas | `PASS` | `Discolnet.dbo.AudDisp` verificado con `INFORMATION_SCHEMA.COLUMNS` |
| Todas las columnas mencionadas existen | `PASS` | 8 existentes confirmadas + 2 nuevas especificadas en DDL `006` |
| Todos los contratos documentados con clasificación | `PASS` | Sección 10 cubre REST `/clients/{id}/audit-config` y eventos internos |
| Todos los requisitos tienen trazabilidad | `PASS` | `REQ-01` a `REQ-04` en Sección 11 |
| Todos los consumidores analizados | `PASS` | Consumidores internos verificados en 0.2; externos marcados explícitamente `[DESCONOCIDO]` con compatibilidad backward |
| Todas las migraciones tienen rollback | `PASS` | Sección 9 y Sección 14 |
| Todas las referencias a archivos, clases, funciones, métodos, variables, comandos, endpoints, eventos y configuraciones están definidas | `PASS` | Todos leídos en FASE 0 y listados en 0.1 y 13 |
| Toda compatibilidad tiene evidencia | `PASS` | Búsquedas en `app/`, `frontend/` y `tests/` |
| Todos los criterios son verificables | `PASS` | Sección 18 con códigos HTTP, comandos y estados verificables |
| Observabilidad documentada | `PASS` | Sección 19 completa (Riesgo Alto) |
| Rollout documentado | `PASS` | Sección 20 completa (Riesgo Alto) |

---

## FASE 3 — Auditoría Arquitectónica

| Pregunta | Resultado | Evidencia |
| --- | --- | --- |
| ¿Existe alguna decisión arquitectónica implícita? | `No` | `DEC-01` a `DEC-05` documentan esquema, precedencia, sincronización extracción, compatibilidad backward y límite de tamaño |
| ¿Existe algún contrato sin documentar? | `No` | REST y payloads internos documentados en Sec. 10 |
| ¿Existe algún consumidor no analizado? | `No` | Consumidores locales en 0.2; externos cubiertos por backward compatibility |
| ¿Existe alguna migración sin rollback? | `No` | Rollback completo en Sec. 9 |
| ¿Existe algún dato persistido sin migración? | `No` | DDL completo en `006_add_semantic_rules_to_AudDisp.sql` |
| ¿Existe alguna afirmación sobre el proyecto sin clasificar, o clasificada con un nivel de certeza superior a su evidencia? | `No` | Inventario y afirmaciones clasificadas explícitamente |
| ¿Existen referencias huérfanas? | `No` | Toda ruta y símbolo proviene de lecturas de FASE 0 |
| ¿Queda alguna decisión de implementación sin registrar en la sección 6, o algún cambio de la sección 13 que admita más de una interpretación? | `No` | Sec. 6 y Sec. 13 especifican firmas, banderas `MERGE`, hashes y componentes |

### Auditoría Adversarial Anti-Regresión

| # | Pregunta Adversarial | Regresión que Previene | Resultado | Evidencia |
| --- | --- | --- | --- | --- |
| 1 | ¿Alguno de los entrypoints, bootstraps o workers invoca un archivo/símbolo eliminado o movido? | `Runtime` | `NO` | No se eliminan ni renombran archivos ni símbolos públicos existentes |
| 2 | ¿Algún paso de build/bundle depende de artefacto eliminado? | `Build` | `NO` | Sin nuevas dependencias ni variables de entorno (`ci.yml`, `frontend-ci.yml`) |
| 3 | ¿Algún workflow valida con flujo distinto al evaluado? | `Pipeline` | `NO` | Se verificaron `ci.yml` (`phpunit`, env contract) y `frontend-ci.yml` (`typecheck`, `build`, grep localhost) |
| 4 | ¿Asume comportamiento de herramienta sin evidencia? | `Semántica de Herramienta` | `NO` | Verificado en 0.4 (`phpunit`, `tsc`, `sqlsrv`, Redis Lua) |
| 5 | ¿Optimizado para un solo entorno sin evaluar los demás? | `Paridad de Entornos` | `NO` | Verificado en 0.5 (Windows local, GitHub Actions CI, Docker producción `nodo1`) |
| 6 | ¿Existe mecanismo de override en runtime que oculte el cambio? | `Runtime por Override` | `SÍ-CORREGIDO` | `RulesEvaluationWorker::SEMANTIC_SNAPSHOT_EXCLUDED_DOCUMENT_KEYS` excluye `system_prompt` (`RulesEvaluationWorker.php:25-30`); verificado que las nuevas llaves NO están en esa lista y llegan íntegras al snapshot |
| 7 | ¿Patrón genérico aplicado en contra de convención local? | `Dogmatismo Técnico` | `NO` | Sigue patrón exacto de `004_add_DiasVigencia_to_AudDisp.sql`, `AuditConfigModel` y `AuditConfigEditor` |
| 8 | ¿Altera interfaz pública consumida por otros sin compatibilidad? | `Contract` | `SÍ-CORREGIDO` | `AuditConfigController::save()` y `AuditConfigModel::saveConfig()` preservan compatibilidad cuando se omiten los nuevos campos (`DEC-04`, `CreateConfigDialog`) |
| 9 | ¿Afecta datos persistidos sin migración/rollback/integridad de caché? | `Data` | `SÍ-CORREGIDO` | Incluye DDL idempotente + rollback (Sec. 9) y aislamiento estricto de `cacheHash`/`pair_id`/`waves()` |
| 10 | ¿Introduce código muerto o alcance especulativo? | `Clean Architecture` | `NO` | Solo implementa almacenamiento separado Producto/Persona, propagación extracción/semántica y UI |
| 11 | ¿Reemplaza mapeo estático por abstracción dinámica sin cobertura? | `Abstracción Incorrecta` | `NO` | Mantiene constantes base globales como base fija e inmutable |

---

## FASE 4 — Resultado Final

### Nivel de Completitud

**`Nivel A — Implementable`**: Todas las verificaciones de FASE 2 están en `PASS`, todas las preguntas arquitectónicas de FASE 3 en `No`, todas las adversariales en `NO` o `SÍ-CORREGIDO` con evidencia verificable, perímetro cerrado por lectura directa, y supuestos únicamente `S1` y `S2` en estado `Mitigado`.
