# SDD — Identidad molecular en la cobertura de artículos (descubrimiento)

- **ID:** SDD-ARTICLE-MOLECULE-001
- **Versión:** 1 (2026-11-24)
- **Origen:** separada de SDD-SEMANTIC-RESOLVE-001 tras la evaluación independiente `r3x-15-evalspec` (hallazgo ESP-01, P1).
- **Estado:** especificación de descubrimiento. No es implementable.
- **Nivel de completitud:** Nivel D — Descubrimiento Requerido (FASE 4). Condición: información crítica faltante abierta (0.7).

## Triage

| Dimensión | Valor |
| --- | --- |
| Tipo | Bug de regla de negocio (cobertura clínica de artículos) |
| Riesgo | Crítico — un falso positivo da por cubierto un medicamento distinto al dispensado `[INFERIDO]` |
| Persistencia afectada | Desconocido |
| Contrato externo afectado | Desconocido |
| Cambio arquitectónico | Desconocido (depende de la fuente de datos del principio activo) |
| Producción afectada | Sí |
| Requiere 0.3.1 | Sí — se reemplazaría un criterio léxico (contención, Jaccard, similitud) por identidad molecular; hace falta enumerar los casos actuales y sus colisiones |

## FASE 0 — Descubrimiento

### 0.1 Regla de negocio (confirmada)

`[CONFIRMADO]` por el usuario el 2026-11-24: un documento puede cubrir varios artículos de la dispensación solo si son la misma molécula (cambia la presentación). Moléculas distintas con nombre casi idéntico no comparten cobertura. Ejemplo mencionado por el usuario: `INSULINA GLARGINA 100UI/ML 3ML C*5 LAPICERO` frente a `INSULINA GLULISINA 100UI/ML C*5 LAPICERO`, tomado de una dispensación real de producción. Esa dispensación no se copia a tests ni a documentos.

### 0.2 Evidencia del defecto (medida con el código de `staging`, ff41b74)

Cálculo con `TextNormalization::tokenSortedJaccard`, `similarity` y `containsNormalizedSubstring` sobre nombres reales de medicamentos, sin datos de paciente:

| Artículo de la dispensación | Línea del documento | Jaccard | Similitud | Contención |
| --- | --- | --- | --- | --- |
| `INSULINA GLARGINA 100UI/ML 3ML C*5 LAPICERO` | `INSULINA GLULISINA 100UI/ML C*5 LAPICERO` | 0,571 | 0,853 | No |
| `INSULINA GLARGINA 100UI/ML 3ML C*5 LAPICERO` | `INSULINA GLARGINA 100 UI/ML LAPICERO` | 0,500 | 0,933 | No |
| `INSULINA GLULISINA 100UI/ML C*5 LAPICERO` | `INSULINA GLARGINA 100 UI/ML LAPICERO` | 0,375 | 0,889 | No |
| `INSULINA GLARGINA 100UI/ML 3ML C*5 LAPICERO` | `INSULINA 100UI/ML LAPICERO` | 0,667 | 0,800 | No |

Umbrales vigentes: Jaccard ≥ 0,5 en la Fase 1.5; similitud ≥ umbral semántico del tipo de campo `S` = 0,82 en la Fase 2 (`AuditComparisonType.php:46-51`); igualdad normalizada y contención en la Fase 1 (`DocumentPolicyEngine.php:805-849`).

Consecuencia `[CONFIRMADO]` por cálculo: la primera fila supera ambos umbrales léxicos. Una línea de documento con glulisina puede cubrir un artículo de glargina sin que el juez semántico se consulte. La evaluación independiente `r3x-15` observó el mismo efecto con nombres sintéticos (Jaccard 0,857 y 0,714 en la Fase 1.5).

Este comportamiento existe en `staging` antes de SDD-SEMANTIC-RESOLVE-001 y no lo introduce ese cambio.

### 0.3 Caminos que conceden cobertura (a cerrar con la regla)

| Camino | Condición actual | Ubicación | Consulta al juez |
| --- | --- | --- | --- |
| Fase 1 | Igualdad normalizada o contención de subcadena (esta última solo para documentos no residuales) | `DocumentPolicyEngine.php:805-820` | No |
| Fase 1.5 | Jaccard por tokens ordenados ≥ 0,5 | `DocumentPolicyEngine.php:822-834` | No |
| Fase 2 | Similitud ≥ 0,82 | `DocumentPolicyEngine.php:836-850` | No |
| Fase 3 | Veredicto `is_match` del juez | `DocumentPolicyEngine.php:853-925` | Sí |

El contrato previo de homologación (`plans/sdd-optimizacion-homologacion-semantica-evidencia.md`, INV-2 e INV-5) exige veredicto clínico estricto y que lo «léxicamente idéntico tras normalización estándar» se resuelva en la capa 1. La nueva regla debe conciliarse con esos dos invariantes.

### 0.4 Fuentes de identidad molecular

| Fuente candidata | Estado | Evidencia |
| --- | --- | --- |
| Campo de principio activo en el código de la aplicación | `[CONFIRMADO]` no existe | `git grep -n -i "principio_activo\|principioactivo\|active_ingredient"` en `app`: 0 resultados |
| Datos de la dispensación (`CodigoArticulo`, `CodigoProducto`, `CUM`) | `[CONFIRMADO]` existen en la respuesta del endpoint de dispensación | Consulta del usuario del 2026-11-24 |
| Tabla o catálogo SQL que mapee `CUM` o código de producto a molécula | `[DESCONOCIDO]` | No se inspeccionó el esquema de SQL Server con ese fin |
| Texto del documento extraído por IA | `[CONFIRMADO]` solo nombre del artículo; sin CUM garantizado | Contrato de extracción en `ResolvedAuditValue` y `FieldValueResolver` |
| Respuesta del juez semántico (`article_homologation`) | `[DESCONOCIDO]` para insulinas | Sin respuestas observadas sobre `GLARGINA`/`GLULISINA` |

### 0.5 Información faltante crítica

| Dato | Motivo | Impacto |
| --- | --- | --- |
| Fuente autorizada de la molécula (o combinación de moléculas) del artículo de la dispensación y del artículo del documento | No existe en el código; el catálogo SQL no se inspeccionó | Define el diseño completo |
| Regla ante evidencia insuficiente (¿`NO_CONCLUYENTE` y revisión manual?) | Decisión del usuario | Define el resultado de las Fases 1, 1.5 y 2 |
| Alcance de moléculas | ¿Solo insulinas y medicamentos con nombres casi idénticos, o todo el catálogo? | Define el costo y la cobertura de pruebas |

### 0.6 Información faltante importante

| Dato | Motivo | Impacto |
| --- | --- | --- |
| Frecuencia de falsos positivos léxicos en producción | Sin muestra | Define la prioridad |
| Efecto sobre el costo Gemini si se eliminan las Fases 1.5 y 2 para ciertos nombres | Sin medición | Define el diseño de la decisión de 0.7 |

### 0.7 Opciones a evaluar (no decididas)

| Opción | Descripción | Costo | Límite |
| --- | --- | --- | --- |
| O-1 | Catálogo molecular por `CUM`/código de producto desde SQL Server; comparar moléculas antes de aplicar cobertura | Alto; requiere datos y mantenimiento | Solo cubre artículos con código; el documento extraído puede no traer `CUM` |
| O-2 | Extraer la molécula del nombre con reglas por convención (primer token tras la clase, tokens de principio activo conocidos) | Medio | Frágil con nombres comerciales y combinaciones |
| O-3 | Enviar siempre al juez los pares cuyo nombre contenga una clase compartida (por ejemplo `INSULINA`) y diferencias en el token distintivo | Bajo | Más llamadas a Gemini; sin garantía de que el juez separe moléculas |
| O-4 | Exigir en las Fases 1.5 y 2 que los tokens distintivos coincidan además del umbral | Bajo | Define «distintivo» con reglas propias; riesgo de falsos negativos |
| O-5 | Revisión manual (`NO_CONCLUYENTE`) cuando dos artículos distintos comparten documento y no hay evidencia molecular | Bajo | Aumenta `manual_review` |

### 0.8 Supuestos

| ID | Supuesto | Base | Consecuencia si es Falso | Severidad | Estado | Condición de Cierre |
| --- | --- | --- | --- | --- | --- | --- |
| SUP-M1 | El juez semántico separa `GLARGINA` de `GLULISINA` cuando se le consulta | `[DESCONOCIDO]` | Cambia la opción elegida (O-3 deja de ser válida) | S3 | Abierto | Verificación con el juez real y autorización del coste |
| SUP-M2 | El `CUM` del artículo dispensado identifica la molécula en una fuente disponible | `[INFERIDO]` | Descarta O-1 | S3 | Abierto | Inspección del esquema SQL |

### 0.9 Precondición heredada de SDD-SEMANTIC-RESOLVE-001

Cualquier cambio de la Fase 3 o de `rankUnmatchedCandidates` que derive de esta spec debe ejecutar la matriz T4 de SDD-SEMANTIC-RESOLVE-001 (guardia de paridad entre planificación y reproducción) y mantenerla en verde. Sin esa guardia, un ranking que dependa de estado mutable reabre el fallo `semantic_result_missing`.

## FASE 4 — Resultado Final

### Nivel de Completitud

**Nivel D — Descubrimiento Requerido.** Condición: información crítica faltante abierta (0.5) y supuestos S3 abiertos (SUP-M1, SUP-M2). La sección «FASE 1» no se redacta hasta cerrar el descubrimiento; hacerlo ahora obligaría a inventar la fuente de la molécula.

### Preguntas que cierran el descubrimiento

- **Q-M1.** ¿Existe en SQL Server (o en otra fuente que tengas) un catálogo que relacione `CUM` o `CodigoProducto` con el principio activo? Si existe, indícame tabla o fuente; yo inspecciono el esquema en modo de solo lectura.
- **Q-M2.** Cuando dos artículos distintos de la dispensación coincidan con la misma línea del documento y no haya evidencia molecular, ¿qué resultado esperas: `NO_CONCLUYENTE` con revisión manual, o consultar siempre al juez?
- **Q-M3.** ¿El alcance es solo medicamentos con nombres casi idénticos (insulinas y similares) o todo el catálogo?
- **Q-M4.** ¿Autorizas el coste de una verificación controlada con el juez real sobre `GLARGINA` frente a `GLULISINA` (SUP-M1)?

### Qué puede hacer el orquestador sin decisiones adicionales

- Inspeccionar el esquema SQL de solo lectura buscando un mapeo a molécula (SUP-M2).
- Calcular, sobre los resultados persistidos de un job, cuántas filas de artículos fueron cubiertas por las Fases 1, 1.5 y 2 sin pasar por el juez, como estimación de la exposición.
