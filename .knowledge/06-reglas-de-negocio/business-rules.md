# 06 — Reglas de Negocio (`AudFact`)

> **Fecha de levantamiento:** 2026-12-01  
> **Fuentes verificadas:** `BUSINESS.md`, `app/Models/{DispensationModel,AuditResultPersistenceModel}.php`, `app/Services/Audit/{AuditComparisonType,AuditFieldValueType,AuditFindingResult,AuditFindingRules,AuditSeverity,DeliveryValidityEvaluator,DocumentDuplicationEvaluator,SemanticBatchContract,TextNormalization}.php`, `app/Services/Audit/Pipeline/{DocumentAuditOrchestrator,DocumentAttachmentMatcher,DocumentMappingRejectionReason,DocumentIntegrityValidator,DocumentRejectionReason,DocumentPdfRasterizer,DocumentPolicyEngine,ExtractionPromptBuilder,FieldValueResolver,SemanticEvaluationStore,VisualCheckEvaluator,InternalIntegrityEvaluator,RulesEvaluationWorker,AuditStateStore}.php`, `plans/sdd-optimizacion-semantica-tres-palancas.md`, `plans/sdd-identidad-molecular-cobertura-articulos.md`

---

## 1. Guía y Control de la Etapa 06

### Objetivo
Documentar con precisión las **reglas de negocio, criterios de auditoría documental y decisiones clínicas/normativas** que determinan cuándo un soporte es conforme, cuándo se rechaza antes de llegar a la IA, cómo se reconcilian los adjuntos contra la Fuente de Verdad (FDV), cómo se evalúan campos deterministas y semánticos (incluyendo POS vs MIPRES, vigencia de entregas, sumatorias de cantidades y duplicados) y cómo se consolida el veredicto final de la dispensación.

### Actividades Realizadas
- [x] **Contrastar `BUSINESS.md` contra el código real del pipeline:** Identificadas las diferencias entre la documentación conceptual y el motor vigente (6 estrategias `TipoCampo` vs 4 documentadas; 13 `TipoDato` vs 11; distinción `manual_review` vs `error` según severidad).
- [x] **Inspeccionar reconciliación de documentos, POS vs MIPRES y regla `Autorizacion`:** Verificados `DispensationModel`, `DocumentAuditOrchestrator` (`resolveServiceType`, `aplicaServicio`, `filterDocumentsByAutorizacion`, `applyMissingAuthorizationRule`) y `DocumentAttachmentMatcher`.
- [x] **Inspeccionar filtros pre-Gemini y rasterización PDF:** Verificados `DocumentIntegrityValidator`, `DocumentPdfRasterizer`, `DocumentMappingRejectionReason` (4 causales) y `DocumentRejectionReason` (14 causales con mensajes accionables para el auditor).
- [x] **Analizar la taxonomía `TipoCampo` + `TipoDato` y `DocumentPolicyEngine`:** Verificadas evaluaciones 1:1 y multi-ítem N:1 (Fases 1, 1.5, 2 y 3), tolerancia ortográfica con ancla de identidad, cantidades con `FactorConv`, `VisualCheckEvaluator` e `InternalIntegrityEvaluator`.
- [x] **Analizar reglas transversales y consolidación ERP:** Verificados `DeliveryValidityEvaluator`, `DocumentDuplicationEvaluator`, `RulesEvaluationWorker::resolveFinalStatus`, `AuditFindingRules` y `AuditResultPersistenceModel::persist`.
- [x] **Documentar brechas de dominio y SDD en curso:** Verificado el contrato simplificado de `SemanticBatchContract.php` en `staging` (regla estricta principio activo + concentración y `promptHash()` automático), además de los borradores `SDD-SEMANTIC-THREE-LEVERS-001` (palancas 2 y 3) y `SDD-ARTICLE-MOLECULE-001`.

### Herramientas Utilizadas
- Inspección directa de código fuente PHP en `app/Models/` y `app/Services/Audit/`, `BUSINESS.md` y especificaciones SDD en `plans/`.

### Criterio de Finalización Cumplido
- Todas las reglas documentadas con constantes, umbrales, cascadas, códigos y estados verificados línea a línea en el código vigente.
- Las 6 preguntas clave respondidas diferenciando explícitamente lo activo en producción de las propuestas SDD abiertas.

---

## 2. Modalidades `POS` vs `MIPRES` y Reglas de Cabecera / Autorización (Pregunta 1)

### 2.1 Diferencia conceptual y documental (`BUSINESS.md`)

| Dimensión | `POS` (Plan Obligatorio de Salud) | `MIPRES` (No POS — Ministerio de Salud) |
| --- | --- | --- |
| **Criterio de dominio** | Campo `Mipres` vacío o `"0"` en FDV | Número de prescripción `Mipres` de 20 dígitos en FDV y autorización |
| **Alias documentales típicos** | Fórmula (`ORD`), Autorización (`AUT`), Dispensa (`ANE`) | Fórmula (`OPF`), Autorización (`PDE`), Acta de Entrega (`CRC`) |
| **Soportes adicionales frecuentes** | — | Validador de Derechos (`VDD`), Testigo a Ruego (`FDE`) |
| **Código `CUM`** | Siempre presente | Puede estar vacío (dispositivos o insumos médicos) |
| **IDs de trazabilidad Mipres** | Todos en `"0"` | Poblados (`IdPrincipal`, `IdDirec`, `IdProg`, `IdEntr`, `IdRepEnt`, `IdFact`) |

### 2.2 Resolución operativa en runtime (`DispensationModel` + `DocumentAuditOrchestrator`)

1. **Filtrado dinámico por servicio (`aplicaServicio`):**
   - `DocumentAuditOrchestrator::resolveServiceType()` lee la columna `Tipo` (`vw_discolnet_dispensas.Tipo_servicio`) del primer ítem no vacío de la FDV (fallback `'TODOS'`).
   - Al construir el contrato de cada documento configurado en `audit-config`, tanto `fields` como `visualChecks` se filtran con `isServiceApplicable($aplicaServicio, $serviceType)`: se incluyen solo si `aplicaServicio` es `'TODOS'`, si `serviceType === 'TODOS'` o si coinciden exactamente (`POS` o `MIPRES`).
2. **Regla E2E de `Autorizacion` (`DispensationModel` L221-229 + `DocumentAuditOrchestrator`):**
   SQL Server deriva el indicador `Autorizacion` cruzando `vw_discolnet_dispensas.Autorizacion` contra `ContratosDispensacionReferenci.ConDisRefSinAut`:
   - **`'N'` (`AUTHORIZATION_MODE_EXCLUDED`):** Cuando no hay número de autorización (o es igual a `Dispensa`) y el contrato permite dispensar sin autorización (`ConDisRefSinAut = 'S'`). `filterDocumentsByAutorizacion()` **excluye por completo el documento `AUTORIZACION`** (no se envía a Gemini) y elimina los campos `FechaAutorizacion` y `NumeroAutorizacion` del resto de documentos reconstruyendo su `extraction_contract`.
   - **`'R'` (`AUTHORIZATION_MODE_REQUIRED`):** Cuando falta autorización con `ConDisRefSinAut = 'N'`, o existe número de autorización real con `ConDisRefSinAut = 'S'`. Se conserva `AUTORIZACION` para reconciliación normal, y si el resultado del matcher es `DOCUMENT_ATTACHMENT_MISSING` o `DOCUMENT_ATTACHMENT_NO_CONTENT`, `applyMissingAuthorizationRule()` convierte la ausencia en un **rechazo sintético** sin llamar a Gemini: `Codigo = 'AUT'`, `Descripcion = 'Autorización requerida por el cliente pero no adjuntada.'`, `approved = false`. (Ambigüedad o reutilización se mantienen como rechazos de mapping).
   - **`'S'` (`AUTHORIZATION_MODE_DEFAULT`):** Flujo normal estándar.
3. **Valores derivados y reglas específicas por cliente en `DispensationModel`:**
   - **Constantes de negocio proyectadas en FDV:** `EstadoPaciente = 'Activo'`, `NITDiscolmets = '828002423'`, `FirmaActaEntrega = 'Obligatorio'`.
   - **Régimen:** `SUB` → `Subsidiado`, `CON` → `Contributivo`, cualquier otro → `ARL`.
   - **Excepciones contractuales por `NitSec`:**
     - `CodigoProducto`: para `NitSec = '2426'` conserva el `Codigo_aut` íntegro; para el resto toma el prefijo antes del primer `'-'`.
     - `CUM`: para `NitSec IN ('3080', '2426', '1163', '33527', '1181')` proyecta `Codigo_aut` en lugar de `Cum`.

---

## 3. Reconciliación 1:1 de Adjuntos y Filtros de Rechazo Pre-Gemini / Integridad (Pregunta 2)

### 3.1 Reconciliación determinista global 1:1 (`DocumentAttachmentMatcher::matchAll`)
Antes de descargar binarios, el orquestador agrupa las filas físicas por `attachment_id` (detectando si existen firmas de identidad incompatibles dentro de un mismo `attachment_id`) y asocia cada documento lógico del `audit-config` con un único adjunto físico mediante una cascada estricta de 3 pasos:

1. **`exact_name`**: coincidencia unívoca entre el nombre normalizado del documento configurado y un único adjunto físico sin conflicto de identidad.
2. **`validated_id`**: coincidencia unívoca por `doc_id` validado contra el catálogo físico.
3. **`unique_alias`**: coincidencia unívoca por código alterno (`NitMedDocCodAlt`) del catálogo de la EPS.

Si un documento lógico no queda asociado 1:1, se publica `document_rejected` (categoría `DOCUMENT_MAPPING`, `campo = 'ASOCIACION_DOCUMENTAL'`, `codigoCampo = 'MAP'`, `resultado = 'RECHAZADO'`, `severidad = 'alta'`) con una de las 4 causales de `DocumentMappingRejectionReason`:
- `DOCUMENT_ATTACHMENT_MISSING`: no existe ningún adjunto candidato *(en reauditoría selectiva con `attachmentId`, `filterSelectiveReaudit()` descarta esta causal para no rechazar documentos ajenos al soporte reauditado)*.
- `DOCUMENT_ATTACHMENT_AMBIGUOUS`: múltiples adjuntos candidatos o conflicto de identidad documental en el mismo `attachment_id`.
- `DOCUMENT_ATTACHMENT_REUSED`: el único candidato ya fue asignado a otro documento lógico.
- `DOCUMENT_ATTACHMENT_NO_CONTENT`: el adjunto existe en metadatos pero carece de contenido descargable.

### 3.2 Validación estructural pre-Gemini y límite de páginas PDF
Tras la descarga y **antes de consumir tokens de Gemini**, cada archivo atraviesa dos compuertas:

1. **`DocumentIntegrityValidator::validate()`:**
   - Tamaño mínimo `MIN_VALID_SIZE = 4` bytes tras decodificar base64 (`EMPTY_DOCUMENT`, `DOCUMENT_TOO_SMALL`).
   - Lista blanca de 6 MIME soportados: `application/pdf`, `image/jpeg`, `image/png`, `image/webp`, `image/tiff`, `image/gif` (`UNSUPPORTED_MIME`).
   - Verificación contra *magic bytes* reales (`%PDF`, JPEG `\xFF\xD8\xFF`, PNG `\x89PNG`, GIF `GIF87a`/`GIF89a`, TIFF, RIFF+WEBP): rechaza con `UNKNOWN_FILE_SIGNATURE` o `MIME_MISMATCH`.
   - Comprobaciones específicas para PDF: rechaza si contiene `/Encrypt` (`ENCRYPTED_DOCUMENT`), si no contiene `/Type /Page` ni `/ObjStm` (`EMPTY_PDF_NO_PAGES`), o si carece de `%%EOF` en los últimos `1,024` bytes (`CORRUPTED_DOCUMENT`).
2. **`DocumentPdfRasterizer` (sonda + pre-rasterización a JPEG `200 DPI`):**
   - Sonda rápida `pdfinfo` valida el conteo total de páginas contra `PDF_MAX_PAGES` (default **`10`**, acotado al rango **`[1..100]`**). Si lo supera, rechaza preventivamente con `DOCUMENT_EXCEEDS_PAGE_LIMIT` (protege contra anexos indebidos como historias clínicas o epicrisis completas).
   - Rasteriza mediante **Ghostscript** (`gs`/`gswin64c`) como motor primario —que repara PDFs malformados de iText 8 y fuentes `Identity-H` no incrustadas— con fallback a `pdftoppm`. Fallos producen `RASTERIZATION_FAILURE`.

### 3.3 Catálogo completo de rechazos de contenido (`DocumentRejectionReason`)
Todos los rechazos de contenido (`rejection_class = 'document_content'`, origen `DocumentExtractionWorker`) generan `campo = 'INTEGRIDAD_DOCUMENTO'`, `codigo = 'INTEGRIDAD'`, `resultado = 'RECHAZADO'`, `severidad = 'alta'` y un mensaje en español accionable para el auditor (`describeForAuditor`):

| Etapa | Causales permitidas (`DocumentRejectionReason`) |
| --- | --- |
| **Pre-Gemini (integridad binaria)** | `EMPTY_DOCUMENT`, `DOCUMENT_TOO_SMALL`, `UNSUPPORTED_MIME`, `UNKNOWN_FILE_SIGNATURE`, `MIME_MISMATCH`, `ENCRYPTED_DOCUMENT`, `EMPTY_PDF_NO_PAGES`, `CORRUPTED_DOCUMENT` |
| **Pre-Gemini (rasterización PDF)** | `DOCUMENT_EXCEEDS_PAGE_LIMIT`, `RASTERIZATION_FAILURE` |
| **Post-Gemini (respuesta inválida/bloqueada)** | `GEMINI_DECODE_FAILURE`, `GEMINI_PROVIDER_BLOCKED`, `GEMINI_OUTPUT_TRUNCATED`, `GEMINI_UNSAFE_FINISH` |

### 3.4 Cortocircuito por tipología documental (`document_conformity`)
Al iniciar `DocumentPolicyEngine::evaluate()`, si Gemini reporta `document_conformity.matches_expected_type === false` (ej. se cargó una fórmula en el espacio de la autorización), el motor **corta inmediatamente** el análisis de campos y emite un único hallazgo: `campo = 'TipoDocumento'`, `codigoCampo = 'TIP'`, `resultado = 'NO_CONCLUYENTE'`, `severidad = 'alta'`, marcando el documento como no aprobado.

---

## 4. Taxonomía `TipoCampo` + `TipoDato` y Motor Híbrido `DocumentPolicyEngine` (Pregunta 3)

> **Nota de precisión frente a `BUSINESS.md`:** Mientras `BUSINESS.md` resume 4 estrategias de comparación y 11 tipos de dato, el código productivo (`AuditComparisonType` y `AuditFieldValueType`) implementa **6 estrategias `TipoCampo`** y **13 `TipoDato`**.

### 4.1 Estrategias de comparación (`AuditComparisonType` — columna `AudDispCampo.TipoCampo`)

| Código | Enum | Comportamiento verificado en código |
| --- | --- | --- |
| **`E`** | `EXACT` | Igualdad exacta tras `AuditFindingRules::normalizeForComparison($valueType, $val)`. Default si no coincide otro código. |
| **`S`** | `SEMANTIC` | Cascada léxica (token-set, tolerancia ortográfica controlada, substring permitido salvo `person_name`/`unmatched_articles`, similitud local umbral **`0.82`** frente a **`0.90`** default) + arbitraje IA desacoplado v2 (`SemanticMatchResolver`, solo para `article_name` y `person_name`). |
| **`B`** | `BUSINESS` | Reglas numéricas de negocio en PHP para `quantity` (sumatoria de ítems, techo documental y opcionalmente banda `FactorConv`). Para tipos no sumables delega a `EXACT`. |
| **`V`** | `VISUAL` | Evaluado fuera del bucle de datos: checks binarios (`FirmaActaEntrega`, `FirmaPrescriptor`) en `VisualCheckEvaluator` (`PRESENTE` → `COINCIDE`, `AUSENTE` → `VALOR_DISTINTO`), y el check calculado `VigenciaEntrega` en `DeliveryValidityEvaluator`. |
| **`I`** | `INTERNAL` | Consistencia interna entre columnas de la propia FDV vía `InternalIntegrityEvaluator` (regla registrada hoy: `NEntrega` vs `MipresNoEntrega` de `DatosMipresDetalle` por cada ítem). |
| **`P`** | `PRESENCE` | Presencia obligatoria bilateral (`evaluatePresenceField`): verifica que el dato no sea nulo en ambos extremos sin exigir igualdad (ambos presentes → `COINCIDE`; falta en documento o en ambos → `NO_ENCONTRADO`; falta en FDV → `VALOR_DISTINTO`). Nunca se omite por vacío. |

### 4.2 Los 13 tipos de dato (`AuditFieldValueType` — columna `TipoDato`)

| `TipoDato` | Schema / Normalización | Reglas especiales en `DocumentPolicyEngine` |
| --- | --- | --- |
| `text` | Texto normalizado (intenta normalización numérica para evitar falsos positivos `"0"` vs `".00"`) | Acepta tolerancia ortográfica DL=1 bajo `TipoCampo = 'S'`. |
| `date` | Normalizado a ISO `YYYY-MM-DD` | Comparación exacta de fecha. |
| `quantity` | Numérico (`number` en schema Gemini) | Único tipo sumable (`isQuantitySummable`); `0` es valor válido en FDV; gobierna `BUSINESS`. |
| `money` | Numérico (`number` en schema Gemini) | `0` es valor válido en FDV (resuelve `OMITIDO` si falta en soporte; falla `VALOR_DISTINTO` si el soporte cobra > 0); **no** sumable automáticamente por lógica multi-ítem. |
| `identity_doc_type` | `IdentityDocNormalizer::normalizeDocType` | Normaliza códigos y mapea equivalencias reales entre sistemas (`PT` → `PPT`, `PEP` → `PE`); activa instrucciones de separación de identidad en extracción. |
| `identity_doc_number` | `IdentityDocNormalizer::normalizeDocNumber` | Actúa como **ancla de identidad** para tolerancia ortográfica en `NombrePaciente`. |
| `code` | Multi-valor documental tokenizado | **Subconjunto (`FDV ⊆ Doc`):** ej. si FDV trae `S202` y el documento lista `S202, S273, S224` → `COINCIDE`. |
| `trace_token` | Multi-valor en conjuntos (`Lote`, seriales) | **Teoría de conjuntos (`evaluateTraceSetField`):** `FDV = Doc` → `COINCIDE`; `Doc ⊂ FDV` (evidencia parcial) → `NO_CONCLUYENTE`; token extra en `Doc` (`Doc ⊄ FDV`) → `VALOR_DISTINTO`. |
| `person_name` | Token-sort alfabético (`samePersonNameTokenSet`) | Resuelve inversiones `"GARCIA ABSALON"` = `"ABSALON GARCIA"` como `exact` sin LLM; **no** usa substring ni `similarity()` sin orden; permite tolerancia DL=1 (con ancla de cédula para paciente) y fallback Gemini `PERSON`. |
| `institution_name` | Semántico local | Permite tolerancia DL=1 bajo `S`; **nunca** escala a Gemini (`allowsSemanticGeminiFallback = false`). |
| `article_name` | Multi-valor con `normalizeArticleName()` | Cobertura suryectiva N:1 (`evaluateArticleSetField`) cuando hay ≥ 2 artículos en FDV o doc; **prohibida** tolerancia DL=1; fallback Gemini `PRODUCT`. |
| `nit` | `normalizeNit()` | Quita espacios, puntos y dígito de verificación (`-X`): `"828.002.423-5"` → `"828002423"`. |
| `auth_number` | `normalizeAuthNumber()` | Quita prefijos previos a `'-'` y separadores: `"0746-365230818"` → `"365230818"`. |

### 4.3 Reglas transversales de protección y arquitectura semántica v2
- **Filtro de ceros legacy en FDV (`AuditFindingRules::isMeaningfulFdvValue`):** Valores `"0"`, `"00"`, `".00"`, `"0.00"` en la FDV se tratan como ausencia de dato para campos no numéricos (evita exigir datos inexistentes del ERP), pero se conservan intactos para `quantity` y `money`.
- **Calidad de imagen (`document_quality !== 'legible'`):** Cuando la imagen no es legible y un valor documental viene `null` (o en cualquier `VisualCheckEvaluator`), el resultado se degrada a `NO_CONCLUYENTE` en lugar de `NO_ENCONTRADO` / `VALOR_DISTINTO`.
- **Segmentación incompleta de ítems (`ITEM_SEGMENTATION_INCOMPLETE`):** Para campos provenientes de ítems (que no sean evaluados por conjunto `trace_token` ni `article_name`), si la extracción advirtió menos líneas de las esperadas y el resultado no es `COINCIDE`, se degrada a `NO_CONCLUYENTE`.
- **Arbitraje semántico desacoplado v2 (`RulesEvaluationWorker` + `SemanticEvaluationStore` + `SemanticEvaluationWorker`):**
  1. `DocumentPolicyEngine::plan()` ejecuta el motor en memoria con `SemanticCandidateCollector` sin bloquear en red.
  2. Si no hay candidatos, el veredicto provisional es definitivo.
  3. Si requiere arbitraje, `RulesEvaluationWorker` congela una instantánea liviana del documento en Redis (`SemanticEvaluationStore::buildPlan`), despacha olas al `SemanticEvaluationWorker` (aprovechando caché `semantic:match:v6:...` y deduplicación en vuelo `SemanticFlightStore`) y, al recibir `semantic_resolved`, re-ejecuta `evaluateResolved()` de forma 100% determinista.

---

## 5. Reglas Críticas sobre Datos de Dominio (Pregunta 4)

### 5.1 Tolerancia ortográfica menor con Ancla de Identidad (`evaluateMinorAlphabeticTypoMatch`)
- Habilitada **exclusivamente** cuando `TipoCampo = 'S'` y `TipoDato ∈ {person_name, institution_name, text}` (nunca en `article_name` por riesgo farmacológico LASA ni en códigos, fechas, montos, cédulas o lotes).
- Admite diferencia de **1 carácter (Damerau-Levenshtein = 1)** sobre tokens alfabéticos.
- **Ancla de cédula obligatoria para el titular:** Si el campo `person_name` corresponde al paciente/titular (`codigoCampo = 'PAC'` o nombre coincidente con `/paciente|usuario|titular|afiliado/i`, excluyendo `MED`), la tolerancia **solo se activa si el campo `identity_doc_number` del documento está presente sin ambigüedad y coincide exactamente con la FDV**.

### 5.2 Cobertura suryectiva N:1 de artículos y contrato semántico unificado (`evaluateArticleSetField` + `SemanticBatchContract`)
Cuando FDV o el documento contienen ≥ 2 artículos, cada artículo dispensado en FDV debe quedar cubierto por al menos una línea del soporte (N presentaciones/lotes de bodega pueden cubrirse en 1 línea prescrita):

1. **Nivel 1 — Match léxico estricto (`evaluateArticleSetField` y escalar `ARTICLE_NAME`):** Igualdad exacta tras `TextNormalization::normalizeArticleName()`, `sameTokenSet()` o contención de subcadena *(estas dos últimas deshabilitadas para `unmatched_articles`)*. Por simplicidad y seguridad clínica (`ISS-01`), se retiraron los atajos difusos (`tokenSortedJaccard >= 0.5` en Fase 1.5 y `similarity >= 0.82` en Fase 2 / escalar): toda diferencia léxica no idéntica escala al juez semántico Gemini cuya caché Redis (`semantic:match:v6:*`) absorbe la recurrencia.
2. **Nivel 2 — Arbitraje semántico IA en 2 olas (`SemanticBatchContract`):** Ordena candidatos en 2 tiers deterministas (`Tier 1`: primarios no asignados; `Tier 2`: primarios asignados antes del arbitraje y `unmatched_articles` ordenados conjuntamente mediante `TextNormalization::articleRankingScore()`, que pondera `0.6 * cobertura(FDV) + 0.4 * Jaccard`, compacta `<número><unidad>` incluido `CC`, limpia conteos de caja `C*<n>` y normaliza plural `-S` para conservar `60 GR` vs `60GR`, `50 CC` vs `50CC`, envases y fórmulas multicomponente largas). `SemanticEvaluationStore::waves()` envía el candidato #1 en Ola 1 y agrupa todos los restantes en Ola 2 (`MAX_PAIRS = 16`). Si tras las 2 etapas algún artículo FDV queda sin cobertura, resulta **`NO_CONCLUYENTE`** reportando los artículos huérfanos y el motivo del candidato con **mayor puntaje léxico**.
3. **Contrato semántico unificado en `SemanticBatchContract` (`PRODUCT` y `PERSON`):** Ambos propósitos comparten el schema JSON cerrado `{results: [{pair_id, is_match, reasoning}]}` (`reasoning` guiado por `CONCISE_REASONING_DIRECTIVE` a `< 250` chars y acotado en PHP a `MAX_REASONING_LENGTH = 512`; no existen booleanos secundarios ni degradación posterior en PHP). Para **`PRODUCT`**: en medicamentos exige principio activo y concentración (aceptando conversiones equivalentes como `1% = 10mg/g` o `0.5g = 500mg` e haciendo prevalecer la concentración porcentual explícita cuando va acompañada de peso/volumen redundante de envase como `2%` y `2 G / 30 Ml-tubo`), ignorando presentación, forma farmacéutica, posología, vía de administración, empaque y marca; para dispositivos médicos o insumos sin principio activo (tiras de glucometría, lancetas, jeringas, etc.) exige coincidencia de tipo de producto y especificación técnica (capacidad, dimensiones, calibre o talla), ignorando marca comercial o modelo del equipo cuando aparezca solo en uno de los lados (rechazando únicamente si ambos especifican marcas o modelos distintos), y `DocumentPolicyEngine` omite `document_context` en estos pares para compartir caché Redis entre pacientes. Para **`PERSON`**, compara identidad nominal considerando inversiones, iniciales, apellidos parciales, títulos y errores tipográficos menores cuando el resto del nombre y `document_context` (preservado solo en `PERSON`) confirman la misma persona. `SemanticEvaluationStore::buildPlan()` incorpora `SemanticBatchContract::promptHash($purpose)` (SHA-256 de `systemInstruction`) y el hash del schema en la caché `semantic:match:v6:*`, eliminando el versionado manual por constantes.

### 5.3 Cantidades entregadas vs techo documental (`evaluateBusinessField`), códigos CUM (`CODE`) y montos `0`
- Los ítems `quantity` se consolidan por sumatoria numérica (`isQuantitySummable`). Cuando el documento soporte contiene múltiples líneas con códigos distintos, `FieldValueResolver::filterItemsMatchingSourceTruthCodes()` toma dinámicamente los campos `tipoDato = 'code'` de `fields_config` y acota las filas al código (o variante sin sufijo `-X`) presente en `FDV.items` siempre que exista al menos una coincidencia, evitando sumar cantidades de otros medicamentos sin acoplarse a nombres fijos de columna.
- **Comparación de subconjunto `CODE` (`DocumentPolicyEngine::evaluateSubsetField`):** Preserva los códigos compuestos con guion como unidad indivisible mediante `AuditFindingRules::indexCodeTokens()` (p. ej. CUM `19982562-8` frente a `19982562-6` evita falsas coincidencias si otro ítem termina en `-8` y reporta el código completo en el mensaje), e indexa además en el documento soporte el expediente base (`extractHyphenatedCodeBases()`) para cubrir FDVs sin sufijo consecutivo (`NitSec != '2426'`, p. ej. `20175802` frente a `20175802-4`).
- **Modo estándar (`factorConv = false`):** Aprueba si `docNumber >= fdvNumber` (la cantidad autorizada/prescrita/registrada en soporte cubre lo entregado; entrega total o parcial válida; exceso sobre el soporte = `VALOR_DISTINTO`).
- **Modo con Factor de Conversión (`factorConv = true` en `audit-config`):** Suma `FactorConv` de los ítems de la FDV (`min 1.0`) y aplica la banda simétrica estricta `|docNumber - fdvNumber| < FactorConv` (rechaza tanto excesos grandes como parciales grandes fuera de la unidad de empaque).
- **Montos `MONEY` en `0` ausentes (`VlrCobrado`):** Si la FDV reporta `0` (`"0"`, `".00"`, `"0.00"`) y el documento soporte no registra el campo (`null`), se resuelve como **`OMITIDO`** (neutro); si el documento sí imprime un monto distinto de `0`, sigue fallando como `VALOR_DISTINTO`.

### 5.4 Vigencia de entrega (`DeliveryValidityEvaluator`)
Se evalúa a nivel de auditoría completa cuando algún documento tiene configurado el check visual `VigenciaEntrega`:
1. **Cascada de resolución del plazo y fecha base:**
   - **Prioridad 1 (`VISUAL`):** Evidencia extraída del documento por Gemini (`presente = true`, `valor` entero `>= 1`, `unidad = 'dias'` y `fecha_base` no vacía).
   - **Prioridad 2 (`CLIENT_CONFIG`):** `audit-config.diasVigencia` de la EPS sobre `FechaAutorizacion`.
   - **Prioridad 3 (`SYSTEM_DEFAULT`):** **`60` días** calendario sobre `FechaAutorizacion`.
2. **Regla de cálculo:** Toma `FechaEntrega` y `fecha_base` directamente desde `FDV.header`. Si falta alguna fecha → `NO_CONCLUYENTE`. Si `FechaEntrega <= FechaBase + dias` → `COINCIDE`; si la supera → `VALOR_DISTINTO`.

### 5.5 Detección de duplicados binarios intra-dispensación (`DocumentDuplicationEvaluator`)
Agrupa todos los documentos de la auditoría por `document_hash` (SHA-256) y `attachment_id`. Si el **mismo hash aparece en 2 o más `attachment_id` distintos** dentro de la misma dispensación (ej. se cargó el mismo PDF como Fórmula y como Autorización), emite un hallazgo por cada documento implicado: `campo = 'INTEGRIDAD_BINARIA'`, `codigoCampo = 'DUP'`, `resultado = 'RECHAZADO'`, `severidad = 'alta'`.

---

## 6. Veredicto Documental, Estado Final, Scoring y Efecto en SQL Server (Pregunta 5)

### 6.1 Resultados de hallazgo, severidades y `risk_score`
- **6 resultados posibles (`AuditFindingResult`):**
  - No fallidos: `COINCIDE` (éxito), `OMITIDO` (neutro).
  - **4 resultados fallidos (`isFailure() === true`):** `VALOR_DISTINTO`, `NO_ENCONTRADO`, `NO_CONCLUYENTE`, `RECHAZADO`.
- **3 severidades normalizadas (`AuditSeverity`) y pesos (`AuditFindingRules`):**

| Severidad normalizada | Entradas aceptadas desde BD | Peso `risk_score` por fallo | Prioridad base (`findingPriority`) |
| --- | --- | --- | --- |
| **`alta`** | `CRITICO`, `CRÍTICO`, `ALTA`, `HIGH` | **`+10`** | `30` (`+10` si `isFailure`) |
| **`media`** *(default)* | `MEDIA`, `MEDIUM` o cualquier otro | **`+5`** | `15` (`+10` si `isFailure`) |
| **`baja`** | `BAJA`, `LOW` | **`+1`** | `0` (`+10` si `isFailure`) |

### 6.2 Veredicto por documento y estado final de la auditoría
- **Por documento (`DocumentPolicyEngine::buildDocumentDecision` + `RulesEvaluationWorker::mergeCalculatedFindingsIntoDecisions`):**
  - `approved = true` únicamente cuando **0 hallazgos** del documento (incluidos `VigenciaEntrega` y `DUP`) tienen `isFailure() === true`.
  - Si `approved = false`, genera el payload JSON deduplicado `{state: false, Dispensa, fechaAuditoria, hallazgos: [{Codigo, Descripcion}]}`.
- **Estado global de la auditoría (`RulesEvaluationWorker::resolveFinalStatus` — precisión clave respecto a `BUSINESS.md`):**

| Estado final (`EstadoDetallado`) | Condición exacta en código | `EstAud` | `RequiereRevisionHumana` | Significado operativo |
| --- | --- | --- | --- | --- |
| **`completed`** | `0` hallazgos fallidos | `1` | `0` | Todos los soportes conformes; lista para radicación |
| **`manual_review`** | ≥ 1 hallazgo fallido con severidad **`alta`** | `0` | `1` | Hallazgo crítico; requiere intervención del auditor humano |
| **`error`** | ≥ 1 hallazgo fallido, pero **todos** de severidad **`media` o `baja`** | `0` | `0` | Discrepancias documentales no críticas para análisis posterior |
| **`failed`** | Fallo técnico irrecuperable del pipeline | `0` | `1` | Auditoría no completada (timeout, caída externa, excepción fatal) |

### 6.3 Consecuencia transaccional en el ERP SQL Server (`AuditResultPersistenceModel::persist`)
Al concluir `rules_evaluated`, la persistencia ejecuta una única transacción atómica sobre `default` (`DB_*`):

1. **`Discolnet.dbo.AudDispEst`:** Upsert serializable (`UPDLOCK, SERIALIZABLE`) por `FacNro` guardando `EstAud`, `EstadoDetallado`, `RequiereRevisionHumana`, `Severidad` (máxima), `Hallazgos` (JSON completo con `items`, `document_decisions`, `metrics`, `timings`) y `DocumentoFallido` (documento con mayor `findingPriority`).
2. **`AdjuntosDispensacion`:** Actualización set-based por `attachment_id` (con fallback por nombre normalizado y fallback final al adjunto `'DISPENSA'` o al primero disponible para rechazos huérfanos/sintéticos como `AUT` faltante):
   - **Documento aprobado (`approved = true`):** `AdjDisEstSop = 'C'` (Conforme), `AdjDisRec = 'N'`, `AdjDisObsRec = NULL`, `RecConSopCod = NULL`, `AdjDisUsuAudi = 'Z-IA'`, `AdJDisFecAudi = GETDATE()`, `AdjDisUsuRec = NULL`, `AdjDisFecRec = NULL`.
   - **Documento rechazado (`approved = false`):** `AdjDisEstSop = 'R'` (Rechazado), `AdjDisRec = 'S'`, `RecConSopCod = 30`, `AdjDisObsRec = <JSON hallazgos>`, `AdjDisUsuAudi = 'Z-IA'`, `AdjDisUsuRec = 'Z-IA'`, `AdjDisFecRec = GETDATE()`.
   - **Efecto operativo:** Al cambiar `AdjDisEstSop` de `'P'` (Pendiente) a `'C'` o `'R'`, la dispensación sale automáticamente de la bandeja de pendientes consultada por `GET /invoices`.
3. **`DispensacionDetalleServicio`:** Sella trazabilidad de cabecera con `DisDetUsuAud = 'Z-IA'` y `DisDetFecAud = GETDATE()`.
4. **`Discolnet.dbo.AudDispCosto`:** Inserta registro inmutable del intento consecutivo con tokens consumidos, tasa de caché y TRM aplicada en USD y COP.

---

## 7. Brechas Identificadas y Evolución en Curso del Dominio (Pregunta 6)

| Área | Estado actual | Brecha / Riesgo detectado | Propuesta / Dirección documentada |
| --- | --- | --- | --- |
| **Olas semánticas, ranking de Fase 3 y prevención `ISS-01`** | **Implementado en `staging`** (`DocumentPolicyEngine`, `SemanticEvaluationStore`, `TextNormalization`) | Se agrupó la Ola 2 en `SemanticEvaluationStore::waves()`, se extrajo `TextNormalization::articleRankingScore()` y ranking unificado en Tier 2, se reporta el motivo del candidato de mayor score y se retiraron los atajos difusos para `article_name` (`ISS-01`), escalando toda diferencia léxica no estricta a Gemini/caché Redis. | Pendiente únicamente definir en negocio el manejo de sales (`NAPROXENO SODICO` vs `NAPROXENO`), completar concentraciones faltantes en maestro FDV y evaluar si se requiere catálogo `CUM` en SQL Server (`SDD-ARTICLE-MOLECULE-001`). |
| **Temporalidad cruzada y vigencia de fórmula** | Declarado como invariante en `BUSINESS.md` (§9), sin evaluador transversal dedicado | Hoy solo se auditan fechas individualmente contra la FDV y el plazo `VigenciaEntrega`. No existe todavía un evaluador transversal que verifique `FechaFormula <= FechaAutorizacion <= FechaEntrega` ni la vigencia independiente de la fórmula médica. | Candidato a nuevos evaluadores calculados en PHP análogos a `DeliveryValidityEvaluator`. |
| **Roles `INFORMATIVO` y condiciones `omitirSi`** | Documentado como limitación activa en `BUSINESS.md` (§7.3) | Todo campo activo en `AudDispCampo` impacta el veredicto documental; no existe una bandera runtime para extraer un campo solo con fines informativos ni reglas condicionales `omitirSi`. | Mantener configuración curada por EPS en `audit-config` hasta definir evolución del esquema `AudDispCampo`. |
