<?php

declare(strict_types=1);

namespace App\Services\Audit\Pipeline;

use App\Services\Audit\AuditComparisonType;
use App\Services\Audit\AuditFieldValueType;
use App\Services\Audit\AuditFindingResult;
use App\Services\Audit\AuditFindingRules;
use App\Services\Audit\AuditSeverity;
use App\Services\Audit\DocumentQuality;
use App\Services\Audit\SemanticBatchContract;
use App\Services\Audit\SemanticMatchResolver;
use App\Services\Audit\SemanticCandidateCollector;
use App\Services\Audit\ResolvedSemanticResolver;
use App\Services\Audit\TextNormalization;
use App\Services\Audit\SemanticMatchPurpose;
use RuntimeException;

class DocumentPolicyEngine
{
    private ?SemanticMatchResolver $semanticJudge;
    /** @var array<int,array<string,mixed>> */
    private array $semanticMetrics = [];
    private int $semanticCacheHits = 0;

    public function __construct(
        ?SemanticMatchResolver $semanticJudge = null
    ) {
        $this->semanticJudge = $semanticJudge;
    }

    public function plan(array $documentState, array $normalizedPayload, string $facNro = ''): array
    {
        $collector = new SemanticCandidateCollector();
        $result = (new self($collector))->evaluate($documentState, $normalizedPayload, $facNro);
        $candidates = $collector->candidates();
        return ['requires_semantics' => $candidates !== [], 'candidates' => $candidates, 'provisional_result' => $result];
    }

    public function evaluateResolved(array $snapshot, array $resolvedResults): array
    {
        return (new self(new ResolvedSemanticResolver($resolvedResults)))->evaluate(
            $snapshot['document_state'], $snapshot['normalized_payload'], (string) ($snapshot['fac_nro'] ?? '')
        );
    }

    /**
     * @param  array<string,mixed> $documentState
     * @param  array<string,mixed> $normalizedPayload
     * @return array<string,mixed>
     */
    public function evaluate(array $documentState, array $normalizedPayload, string $facNro = ''): array
    {
        $this->resetSemanticMetrics();

        $documentType = $this->resolveDocumentType($documentState, $normalizedPayload);

        // Short-circuit: Si el documento no corresponde a la tipología esperada, cortar inmediatamente la auditoría.
        $conformity = $normalizedPayload['document_conformity'] ?? null;
        if (is_array($conformity) && ($conformity['matches_expected_type'] ?? true) === false) {
            $detected = !empty($conformity['detected_type']) ? (string) $conformity['detected_type'] : 'Desconocido';
            $justification = !empty($conformity['justification']) ? (string) $conformity['justification'] : 'El documento físico no corresponde a la tipología requerida.';

            $finding = [
                'campo'             => 'TipoDocumento',
                'valorFuenteVerdad' => $documentType,
                'valorDocumento'    => $detected,
                'resultado'         => AuditFindingResult::INCONCLUSIVE->value,
                'severidad'         => AuditSeverity::HIGH->value,
                'documento'         => $documentType,
                'detalle'           => sprintf(
                    "El documento soporte no corresponde a un(a) '%s'. Se identificó: '%s'. Justificación: %s (Requiere revisión manual: la IA no pudo confirmar la tipología documental).",
                    $documentType,
                    $detected,
                    $justification
                ),
                'tipo_auditoria'    => 'exact',
                'valueType'         => AuditFieldValueType::TEXT->value,
                'codigoCampo'       => 'TIP',
            ];

            $findings = [$finding];
            $metrics = AuditFindingRules::summarizeMetrics($findings);

            return [
                'document_name'     => $documentType,
                'hallazgos'         => ['items' => $findings, 'metrics' => $metrics],
                'document_decision' => $this->buildDocumentDecision(
                    $documentType,
                    $findings,
                    $facNro,
                    $documentState['doc_id'] ?? null,
                    $documentState['attachment_id'] ?? null
                ),
                'gemini_semantic_metrics' => [
                    'semantic'            => [],
                    'semantic_calls'      => 0,
                    'semantic_cache_hits' => 0,
                ],
            ];
        }

        $context = $this->buildEvaluationContext($documentState, $documentType);
        $sourceTruth = $this->resolveSourceTruth($documentState);

        $fields        = FieldValueResolver::normalizeAssociative($normalizedPayload['fields_normalized'] ?? []);
        $items         = FieldValueResolver::normalizeRows($normalizedPayload['items_normalized'] ?? []);
        $visualChecks  = VisualCheckEvaluator::normalizeVisualCheckResults($normalizedPayload['visual_checks_resultado'] ?? []);
        $documentQuality = $this->resolveDocumentQuality($normalizedPayload);

        $context['document_fields'] = $fields;
        $context['document_items'] = $items;
        $unmatchedArticles = array_values(array_filter((array) ($normalizedPayload['unmatched_articles'] ?? []), 'is_string'));
        $context['unmatched_articles'] = $unmatchedArticles;
        if (!empty($normalizedPayload['quality_notes'])) {
            $context['quality_notes'] = is_array($normalizedPayload['quality_notes'])
                ? implode('; ', $normalizedPayload['quality_notes'])
                : (string) $normalizedPayload['quality_notes'];
        }

        $indexedFields = $this->indexFieldsByCanonicalName($documentState['fields_config'] ?? []);
        $context['fields_config']  = $documentState['fields_config'] ?? [];
        $context['indexed_fields'] = $indexedFields;

        $extractionWarnings = $normalizedPayload['extraction_warnings'] ?? [];

        $findings = array_merge(
            $this->evaluateDataFields($indexedFields, $fields, $items, $sourceTruth, $documentType, $documentQuality, $context, $extractionWarnings, $unmatchedArticles),
            VisualCheckEvaluator::evaluate($documentType, $documentState['visual_checks'] ?? [], $visualChecks, $documentQuality)
        );

        $internalFields = array_filter(
            $indexedFields,
            static fn(array $cfg): bool => strtoupper(trim((string) ($cfg['tipoCampo'] ?? ''))) === 'I'
        );
        if ($internalFields !== []) {
            $findings = array_merge(
                $findings,
                InternalIntegrityEvaluator::evaluate($sourceTruth, $documentType, $internalFields)
            );
        }

        $metrics = AuditFindingRules::summarizeMetrics($findings);

        return [
            'document_name'     => $documentType,
            'hallazgos'         => ['items' => $findings, 'metrics' => $metrics],
            'document_decision' => $this->buildDocumentDecision(
                $documentType,
                $findings,
                $facNro,
                $documentState['doc_id'] ?? null,
                $documentState['attachment_id'] ?? null
            ),
            'gemini_semantic_metrics' => [
                'semantic' => $this->semanticMetrics,
                'semantic_calls' => count($this->semanticMetrics),
                'semantic_cache_hits' => $this->semanticCacheHits,
            ],
        ];
    }

    private function resetSemanticMetrics(): void
    {
        $this->semanticMetrics = [];
        $this->semanticCacheHits = 0;
    }

    /**
     * @param  array<string,mixed> $documentState
     * @param  array<string,mixed> $normalizedPayload
     */
    private function resolveDocumentType(array $documentState, array $normalizedPayload): string
    {
        $documentType = trim((string) ($documentState['tipo_documento'] ?? $normalizedPayload['tipo_documento'] ?? ''));
        if ($documentType === '') {
            throw new RuntimeException('document_normalized sin tipo_documento');
        }

        return $documentType;
    }

    /**
     * @param  array<string,mixed> $documentState
     * @return array<string,mixed>
     */
    private function buildEvaluationContext(array $documentState, string $documentType): array
    {
        return [
            'audit_id'        => $documentState['audit_id'] ?? null,
            'document_id'     => $documentState['document_id'] ?? null,
            'dis_det_nro'     => $documentState['dis_det_nro'] ?? null,
            'document_type'   => $documentType,
            'fac_nit_sec'     => $documentState['fac_nit_sec'] ?? null,
            'fuente_verdad'   => $documentState['fuente_verdad'] ?? null,
            'usa_factor_conv'        => (bool) ($documentState['factor_conv'] ?? false),
            'fields_config'          => $documentState['fields_config'] ?? [],
            'semantic_product_rules' => SemanticBatchContract::normalizeClientRules($documentState['semantic_product_rules'] ?? null),
            'semantic_person_rules'  => SemanticBatchContract::normalizeClientRules($documentState['semantic_person_rules'] ?? null),
        ];
    }

    /**
     * @param  array<string,mixed> $documentState
     * @return array<string,mixed>
     */
    private function resolveSourceTruth(array $documentState): array
    {
        return FieldValueResolver::resolveSourceTruth($documentState);
    }

    /**
     * @param  array<string,mixed> $normalizedPayload
     */
    private function resolveDocumentQuality(array $normalizedPayload): string
    {
        return DocumentQuality::fromString((string) ($normalizedPayload['document_quality'] ?? ''))->value;
    }

    private function indexFieldsByCanonicalName(array $fieldsConfig): array
    {
        $indexed = [];
        foreach ($fieldsConfig as $fieldConfig) {
            $indexed[$fieldConfig['campoNombre']] = $fieldConfig;
        }
        return $indexed;
    }

    private function evaluateDataFields(
        array $indexedFields,
        array $fields,
        array $items,
        array $sourceTruth,
        string $documentType,
        string $documentQuality,
        array $context,
        array $extractionWarnings = [],
        array $unmatchedArticles = []
    ): array {
        $findings = [];
        $itemSegmentationWarning = $this->findItemSegmentationWarning($extractionWarnings);

        foreach ($indexedFields as $canonicalField => $fieldConfig) {
            $finding = $this->evaluateSingleDataField(
                $canonicalField,
                $fieldConfig,
                $fields,
                $items,
                $sourceTruth,
                $documentType,
                $documentQuality,
                $context,
                $itemSegmentationWarning,
                $unmatchedArticles
            );

            if ($finding !== null) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    private function evaluateSingleDataField(
        string $canonicalField,
        array $fieldConfig,
        array $fields,
        array $items,
        array $sourceTruth,
        string $documentType,
        string $documentQuality,
        array $context,
        ?array $itemSegmentationWarning,
        array $unmatchedArticles = []
    ): ?array {
        $tipoCampo = strtoupper(trim((string) ($fieldConfig['tipoCampo'] ?? 'E')));
        if ($tipoCampo === '' || $this->isVisualOrInformationalField($tipoCampo)) {
            return null;
        }

        $valueType = $this->fieldValueTypeFromConfig($fieldConfig);
        $effectiveItems = $items;
        if ($valueType->isQuantitySummable()) {
            $codeFields = array_keys(array_filter(
                (array) ($context['indexed_fields'] ?? []),
                static fn(array $cfg): bool => strtolower(trim((string) ($cfg['tipoDato'] ?? ''))) === AuditFieldValueType::CODE->value
            ));
            $effectiveItems = FieldValueResolver::filterItemsMatchingSourceTruthCodes($items, $sourceTruth, $codeFields);
        }
        $docResolution = FieldValueResolver::resolveDocumentValue($canonicalField, $valueType, $fields, $effectiveItems);
        if ($valueType === AuditFieldValueType::ARTICLE_NAME && $unmatchedArticles !== []) {
            $docResolution = FieldValueResolver::mergeDocumentArticleNames($docResolution, $unmatchedArticles, $valueType);
        }
        $fdvResolution = FieldValueResolver::resolveSourceTruthField($canonicalField, $valueType, $sourceTruth);

        $comparisonType = AuditComparisonType::fromTipoCampo($tipoCampo);

        if ($this->shouldSkipEmptyField($fdvResolution, $docResolution, $comparisonType)) {
            return null;
        }

        $internalType = $comparisonType->value;
        $isItemSourced = $this->isItemSourcedField($canonicalField, $sourceTruth);

        // --- Determinar $comparison según estrategia ---
        if ($comparisonType === AuditComparisonType::PRESENCE) {
            // PRESENCE verifica existencia bilateral, no identidad de valores.
            $docValue = $docResolution->displayValue;
            $fdvValue = $fdvResolution->displayValue;

            $comparison = ($documentQuality !== 'legible' && $docValue === null)
                ? [
                    'resultado' => AuditFindingResult::INCONCLUSIVE->value,
                    'detalle'   => sprintf(
                        "No fue posible verificar '%s' porque la calidad de la imagen del documento no permite leer el valor con certeza.",
                        TextNormalization::humanizeFieldName($canonicalField)
                    ),
                ]
                : $this->evaluatePresenceField($canonicalField, $fdvValue, $docValue, $documentType);
        } else {
            // Flujo normal: EXACT / SEMANTIC / BUSINESS
            $comparison = $this->evaluateDataFieldComparison(
                $canonicalField,
                $fdvResolution,
                $docResolution,
                $valueType,
                $documentQuality,
                $context,
                $internalType,
                $tipoCampo
            );
        }

        return $this->resolveDataFinding(
            $canonicalField,
            $fieldConfig,
            $comparison,
            $documentType,
            $fdvResolution,
            $docResolution,
            $internalType,
            $valueType,
            $isItemSourced,
            $itemSegmentationWarning
        );
    }

    private function isVisualOrInformationalField(string $tipoCampo): bool
    {
        return $tipoCampo === 'V' || $tipoCampo === 'I';
    }

    private function shouldSkipEmptyField(
        ResolvedAuditValue $fdvResolution,
        ResolvedAuditValue $docResolution,
        AuditComparisonType $comparisonType = AuditComparisonType::EXACT
    ): bool {
        if ($comparisonType === AuditComparisonType::PRESENCE) {
            return false;
        }

        return !$fdvResolution->hasValue()
            && !$docResolution->hasValue()
            && !$fdvResolution->ambiguous
            && !$docResolution->ambiguous;
    }

    private function resolveDataFinding(
        string $canonicalField,
        array $fieldConfig,
        array $comparison,
        string $documentType,
        ResolvedAuditValue $fdvResolution,
        ResolvedAuditValue $docResolution,
        string $internalType,
        AuditFieldValueType $valueType,
        bool $isItemSourced,
        ?array $itemSegmentationWarning
    ): array {
        $isSetEvaluated = $valueType->requiresTraceSetComparison()
            || $valueType->requiresArticleSetComparison();
        $hasSegmentationIssue = $isItemSourced
            && $itemSegmentationWarning !== null
            && !$isSetEvaluated;

        $effectiveComparison = ($hasSegmentationIssue && $comparison['resultado'] !== AuditFindingResult::MATCH->value)
            ? $this->buildItemSegmentationComparison($canonicalField, $itemSegmentationWarning)
            : $comparison;

        $finding = $this->buildDataFinding(
            $canonicalField,
            $fieldConfig,
            $effectiveComparison,
            $documentType,
            $fdvResolution,
            $docResolution,
            $internalType,
            $valueType
        );

        if ($hasSegmentationIssue) {
            $finding['extraction_meta'] = $finding['extraction_meta'] ?? [];
            $finding['extraction_meta']['item_segmentation'] = $itemSegmentationWarning;
        }

        return $finding;
    }

    /**
     * @param  array<string,mixed> $warning
     * @return array{resultado:string,detalle:string}
     */
    private function buildItemSegmentationComparison(string $canonicalField, array $warning): array
    {
        return [
            'resultado' => AuditFindingResult::INCONCLUSIVE->value,
            'detalle' => sprintf(
                "La extracción de líneas del documento fue incompleta: se extrajeron %d de %d items esperados. No se confirma el total de %s.",
                $warning['extracted_items_count'] ?? 0,
                $warning['expected_items_count'] ?? 0,
                TextNormalization::humanizeFieldName($canonicalField)
            ),
        ];
    }

    private function findItemSegmentationWarning(array $extractionWarnings): ?array
    {
        foreach ($extractionWarnings as $warning) {
            if (($warning['code'] ?? '') === 'ITEM_SEGMENTATION_INCOMPLETE') {
                return $warning;
            }
        }
        return null;
    }

    private function isItemSourcedField(string $field, array $sourceTruth): bool
    {
        $header = is_array($sourceTruth['header'] ?? null) ? $sourceTruth['header'] : [];
        if (array_key_exists($field, $header)) {
            return false;
        }

        $items = is_array($sourceTruth['items'] ?? null) ? $sourceTruth['items'] : [];
        foreach ($items as $item) {
            if (is_array($item) && array_key_exists($field, $item)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{resultado:string,tipo_auditoria?:string,detalle?:string}
     */
    private function evaluateDataFieldComparison(
        string $canonicalField,
        ResolvedAuditValue $fdvResolution,
        ResolvedAuditValue $docResolution,
        AuditFieldValueType $valueType,
        string $documentQuality,
        array $context,
        string $internalType,
        string $tipoCampo
    ): array {
        if ($this->canEvaluateTraceSet($valueType, $fdvResolution, $docResolution)) {
            return $this->evaluateTraceSetField(
                $canonicalField,
                $fdvResolution->values,
                $docResolution->values
            );
        }

        if ($this->canEvaluateArticleSet($valueType, $fdvResolution, $docResolution)) {
            return $this->evaluateArticleSetField(
                $canonicalField,
                $fdvResolution->values,
                $docResolution->values,
                $context,
                $tipoCampo,
                $docResolution->evidenceMeta['unmatched_articles'] ?? []
            );
        }

        if ($fdvResolution->ambiguous || $docResolution->ambiguous) {
            return $this->evaluateAmbiguousField($canonicalField, $fdvResolution, $docResolution);
        }

        return $this->evaluateField(
            $canonicalField,
            $fdvResolution->displayValue,
            $docResolution->displayValue,
            $documentQuality,
            $context,
            $internalType,
            $tipoCampo,
            $valueType
        );
    }

    private function canEvaluateTraceSet(
        AuditFieldValueType $valueType,
        ResolvedAuditValue $fdvResolution,
        ResolvedAuditValue $docResolution
    ): bool {
        return $valueType->requiresTraceSetComparison()
            && $fdvResolution->hasValue()
            && $docResolution->hasValue()
            && !$fdvResolution->ambiguous
            && !$docResolution->ambiguous;
    }

    private function canEvaluateArticleSet(
        AuditFieldValueType $valueType,
        ResolvedAuditValue $fdvResolution,
        ResolvedAuditValue $docResolution
    ): bool {
        return $valueType->requiresArticleSetComparison()
            && $fdvResolution->hasValue()
            && $docResolution->hasValue()
            && !$fdvResolution->ambiguous
            && !$docResolution->ambiguous
            && (count($fdvResolution->values) >= 2 || count($docResolution->values) >= 2);
    }

    private function buildDataFinding(
        string $canonicalField,
        array $fieldConfig,
        array $comparison,
        string $documentType,
        ResolvedAuditValue $fdvResolution,
        ResolvedAuditValue $docResolution,
        string $internalType,
        AuditFieldValueType $valueType
    ): array {
        $valoresFuenteVerdad = FieldValueResolver::resolveFindingValues($valueType, $fdvResolution);
        $valoresDocumento = FieldValueResolver::resolveFindingValues($valueType, $docResolution);

        $finding = [
            'campo'              => $canonicalField,
            'valorFuenteVerdad'  => $fdvResolution->displayValue,
            'valorDocumento'     => $docResolution->displayValue,
            'resultado'          => $comparison['resultado'],
            'severidad'          => AuditSeverity::fromInput($fieldConfig['severity'] ?? 'media')->value,
            'documento'          => $documentType,
            'detalle'            => $comparison['detalle'] ?? null,
            'tipo_auditoria'     => $comparison['tipo_auditoria'] ?? $internalType,
            'valueType'          => $valueType->value,
            'codigoCampo'        => $fieldConfig['codigoCampo'] ?? null,
        ];

        if ($valoresFuenteVerdad !== null) {
            $finding['valoresFuenteVerdad'] = $valoresFuenteVerdad;
        }

        if ($valoresDocumento !== null) {
            $finding['valoresDocumento'] = $valoresDocumento;
        }

        if ($docResolution->evidenceMeta !== []) {
            $finding['extraction_meta'] = array_filter($docResolution->evidenceMeta, fn($v) => $v !== null);
        }

        return $finding;
    }

    /**
     * @return array{resultado:string,detalle:string}
     */
    private function evaluateAmbiguousField(
        string $field,
        ResolvedAuditValue $fdvResolution,
        ResolvedAuditValue $docResolution
    ): array {
        $humanField = TextNormalization::humanizeFieldName($field);
        $values = $docResolution->ambiguous ? $docResolution->values : $fdvResolution->values;

        return [
            'resultado' => AuditFindingResult::INCONCLUSIVE->value,
            'detalle'   => sprintf(
                "Se encontraron multiples valores distintos para '%s' (%s), lo que impide determinar cual es el correcto.",
                $humanField,
                implode(', ', $values)
            ),
        ];
    }

    /**
     * @param array<string,mixed> $fieldConfig
     */
    private function fieldValueTypeFromConfig(array $fieldConfig): AuditFieldValueType
    {
        $field = trim((string) ($fieldConfig['campoNombre'] ?? ''));
        $tipoDato = trim((string) ($fieldConfig['tipoDato'] ?? ''));
        if ($tipoDato === '') {
            throw new RuntimeException("Campo '{$field}' sin tipoDato — verificar audit-config en BD");
        }

        return AuditFieldValueType::fromInput($tipoDato);
    }

    /**
     * @return array{resultado:string,detalle?:string}
     */
    private function evaluateField(
        string $field,
        ?string $fdvValue,
        ?string $docValue,
        string $documentQuality,
        array $context = [],
        ?string $forcedType = null,
        string $tipoCampo = 'E',
        ?AuditFieldValueType $valueType = null
    ): array {
        $humanField = TextNormalization::humanizeFieldName($field);

        if ($documentQuality !== 'legible' && $docValue === null) {
            return [
                'resultado' => AuditFindingResult::INCONCLUSIVE->value,
                'detalle'   => "No fue posible verificar '{$humanField}' porque la calidad de la imagen del documento no permite leer el valor con certeza.",
            ];
        }

        if ($fdvValue === null && $docValue === null) {
            return ['resultado' => AuditFindingResult::SKIPPED->value];
        }

        if ($docValue === null) {
            if ($valueType === AuditFieldValueType::MONEY && AuditFindingRules::parseNumber($fdvValue) === 0.0) {
                return [
                    'resultado' => AuditFindingResult::SKIPPED->value,
                    'detalle'   => "El registro de dispensación reporta valor 0 para '{$humanField}' y el documento soporte no registra cobro.",
                ];
            }

            return [
                'resultado' => AuditFindingResult::NOT_FOUND->value,
                'detalle'   => "No se encontró '{$humanField}' en el documento soporte. Según el registro de dispensación debería figurar: '{$fdvValue}'."
            ];
        }

        if ($fdvValue === null) {
            return ['resultado' => AuditFindingResult::SKIPPED->value, 'detalle' => "El registro de dispensación no contiene un valor de referencia para '{$humanField}', por lo que no se evaluó."];
        }

        if ($forcedType === null) {
            throw new RuntimeException("Campo '{$field}' sin tipo de comparación — verificar audit-config en BD");
        }

        if ($valueType === null) {
            throw new RuntimeException("Campo '{$field}' sin tipoDato — verificar audit-config en BD");
        }

        if ($valueType->requiresSubsetComparison()) {
            return $this->evaluateSubsetField($field, $fdvValue, $docValue);
        }

        return match ($forcedType) {
            AuditComparisonType::SEMANTIC->value => $this->evaluateSemanticField($field, $fdvValue, $docValue, $context, $tipoCampo, $valueType),
            AuditComparisonType::BUSINESS->value => $this->evaluateBusinessField($field, $fdvValue, $docValue, $valueType, $context),
            default                              => $this->evaluateExactField($field, $fdvValue, $docValue, $valueType),
        };
    }

    /**
     * Compara FDV contra un set documental potencialmente multi-código.
     *
     * Conserva los códigos compuestos con guion como unidad indivisible (p. ej. CUM `19982562-8`)
     * para evitar falsas coincidencias por colisión de sufijos y emitir mensajes exactos.
     * Si el documento incluye CUM con guion, indexa además su expediente base (>=4 caracteres)
     * para cubrir FDVs que omiten el consecutivo.
     *
     * @return array{resultado:string,tipo_auditoria:string,detalle?:string}
     */
    private function evaluateSubsetField(string $field, string $fdvValue, string $docValue): array
    {
        $fdvEntries = AuditFindingRules::indexCodeTokens($fdvValue);
        $docTokens  = array_merge(
            AuditFindingRules::tokenizeCodeField($docValue),
            AuditFindingRules::extractHyphenatedCodeBases($docValue)
        );
        $docSet     = array_flip($docTokens); // O(1) lookup

        $missing = [];
        foreach ($fdvEntries as $token => $display) {
            if (!isset($docSet[$token])) {
                $missing[] = $display;
            }
        }

        if ($missing === []) {
            return ['resultado' => AuditFindingResult::MATCH->value, 'tipo_auditoria' => 'exact'];
        }

        return [
            'resultado'      => AuditFindingResult::MISMATCH->value,
            'tipo_auditoria' => 'exact',
            'detalle'        => sprintf(
                "El código '%s' del registro de dispensación no aparece en el documento soporte, donde solo se encontró: '%s'.",
                implode(', ', $missing),
                $docValue
            ),
        ];
    }

    /**
     * Compara sets de tokens de trazabilidad (Lote, seriales).
     *
     * Reglas:
     *   FDV = Doc       → COINCIDE
     *   Doc ⊂ FDV       → NO_CONCLUYENTE (evidencia parcial)
     *   Doc ⊄ FDV       → VALOR_DISTINTO (token desconocido en documento)
     *   FDV ⊂ Doc       → VALOR_DISTINTO (documento trae extra no registrado)
     *
     * @param  array<int,string> $fdvTokens  Valores individuales de la FDV
     * @param  array<int,string> $docTokens  Valores individuales extraídos por Gemini
     * @return array{resultado:string,tipo_auditoria:string,detalle?:string}
     */
    private function evaluateTraceSetField(string $field, array $fdvTokens, array $docTokens): array
    {
        $fdvNorm = $this->normalizeTraceTokenSet($fdvTokens);
        $docNorm = $this->normalizeTraceTokenSet($docTokens);

        if ($fdvNorm === $docNorm) {
            return ['resultado' => AuditFindingResult::MATCH->value, 'tipo_auditoria' => 'exact'];
        }

        $extraInDoc = $this->tokensMissingFromSet($docNorm, $fdvNorm);
        if ($extraInDoc !== []) {
            return [
                'resultado'      => AuditFindingResult::MISMATCH->value,
                'tipo_auditoria' => 'exact',
                'detalle'        => sprintf(
                    "El documento soporte contiene %s '%s' que no figura en el registro de dispensación.",
                    TextNormalization::humanizeFieldName($field),
                    implode(', ', $extraInDoc)
                ),
            ];
        }

        $missingInDoc = $this->tokensMissingFromSet($fdvNorm, $docNorm);

        return [
            'resultado'      => AuditFindingResult::INCONCLUSIVE->value,
            'tipo_auditoria' => 'exact',
            'detalle'        => sprintf(
                "El documento soporte solo muestra parte de la información: falta %s '%s' que sí aparece en el registro de dispensación.",
                TextNormalization::humanizeFieldName($field),
                implode(', ', $missingInDoc)
            ),
        ];
    }

    /**
     * @param  array<int,string> $tokens
     * @return array<int,string>
     */
    private function normalizeTraceTokenSet(array $tokens): array
    {
        $normalized = array_values(array_unique(array_map(
            fn(string $token): string => TextNormalization::normalizeText($token),
            $tokens
        )));
        sort($normalized, SORT_STRING);

        return $normalized;
    }

    /**
     * @param  array<int,string> $candidates
     * @param  array<int,string> $allowed
     * @return array<int,string>
     */
    private function tokensMissingFromSet(array $candidates, array $allowed): array
    {
        $allowedSet = array_flip($allowed);
        $missing = [];

        foreach ($candidates as $token) {
            if (!isset($allowedSet[$token])) {
                $missing[] = $token;
            }
        }

        return $missing;
    }

    /**
     * Emparejamiento suryectivo (N:1) de artículos FDV vs documento.
     *
     * Cascada de 2 niveles por par (f_i, d_j):
     *   1. Match léxico estricto (igualdad tras `normalizeArticleName()`, mismo set de tokens o subcadena no residual).
     *   2. SemanticMatchResolver (recolección/resolución v2 vía SemanticEvaluationWorker + SemanticBatchContract).
     *
     * No se aplican atajos difusos (`Jaccard >= 0.5` ni `similarity() >= umbral`) para evitar colisiones
     * clínicas (ej. insulinas o concentraciones distintas); la caché semántica Redis absorbe la recurrencia.
     *
     * Cobertura suryectiva: cada artículo entregado en FDV debe estar respaldado
     * por alguna línea del documento de prescripción/soporte (N filas de bodega
     * pueden respaldarse en la misma prescripción clínica de un producto).
     *
     * @param  array<int,string> $fdvArticles  Artículos de la FDV
     * @param  array<int,string> $docArticles  Artículos extraídos del documento
     * @param  array<string,mixed> $context
     * @return array{resultado:string,tipo_auditoria?:string,detalle?:string}
     */
    private function evaluateArticleSetField(
        string $field,
        array $fdvArticles,
        array $docArticles,
        array $context,
        string $tipoCampo,
        array $unmatchedArticles = []
    ): array {
        $unmatchedSet = array_flip($unmatchedArticles);
        $fdvNorm = array_map(TextNormalization::normalizeArticleName(...), $fdvArticles);
        $docNorm = array_map(TextNormalization::normalizeArticleName(...), $docArticles);

        /** @var array<int,int> Mapa fdvIdx => docIdx emparejado */
        $matchedFdv = [];
        /** @var array<int,string|null> Mapa fdvIdx => razonamiento clínico LLM */
        $lastReasoningByFdv = [];

        // Fase 1: Match léxico estricto (igualdad, mismo set de tokens o contención de subcadena no residual)
        foreach ($fdvNorm as $fi => $fNorm) {
            if (isset($matchedFdv[$fi])) {
                continue;
            }
            foreach ($docNorm as $di => $dNorm) {
                $isUnmatchedDoc = isset($unmatchedSet[$docArticles[$di]]);
                if ($this->matchesNormalizedArticleLexically($fNorm, $dNorm, $isUnmatchedDoc, true)) {
                    $matchedFdv[$fi] = $di;
                    break;
                }
            }
        }

        // Fase 3: Resolución semántica para los no emparejados (planificación v2 / veredictos resueltos)
        // El orden de candidatos de cada fila depende solo del estado previo a la Fase 3 (INV-1).
        if ($this->semanticJudge !== null) {
            $lastReasoningByFdv = [];
            $bestReasonScoreByFdv = [];
            $assignedBeforeSemantic = $matchedFdv;

            foreach ($fdvArticles as $fi => $fdvOriginal) {
                if (isset($matchedFdv[$fi])) {
                    continue;
                }
                $candidates = $this->rankUnmatchedCandidates($fdvOriginal, $docArticles, $unmatchedSet, $assignedBeforeSemantic);

                foreach ($candidates as $di => $candidateScore) {
                    $judgeResult = $this->semanticJudge->evaluate($fdvOriginal, $docArticles[$di], array_merge($context, [
                        'semantic_row_index' => $fi,
                        'field' => $field,
                        'tipoCampo' => $tipoCampo,
                        'tipoDato' => AuditFieldValueType::ARTICLE_NAME->value,
                        'call_purpose' => SemanticMatchPurpose::PRODUCT->value,
                        'document_context' => '',
                        'semantic_rules' => $this->resolveSemanticRulesForPurpose($context, SemanticMatchPurpose::PRODUCT->value),
                    ]));
                    if (is_array($judgeResult['gemini_metrics'] ?? null)) {
                        $this->semanticMetrics[] = $judgeResult['gemini_metrics'];
                    }
                    if (($judgeResult['cache_hit'] ?? false) === true) {
                        $this->semanticCacheHits++;
                    }
                    if ($judgeResult['is_match']) {
                        $matchedFdv[$fi] = $di;
                        break;
                    }
                    $reasoning = trim((string) ($judgeResult['reasoning'] ?? ''));
                    if ($reasoning !== '' && (!isset($bestReasonScoreByFdv[$fi]) || $candidateScore > $bestReasonScoreByFdv[$fi])) {
                        $bestReasonScoreByFdv[$fi] = $candidateScore;
                        $lastReasoningByFdv[$fi] = $reasoning;
                    }
                }
            }
        }

        // Resultado: evaluar cobertura de la FDV
        if (count($matchedFdv) === count($fdvArticles)) {
            return ['resultado' => AuditFindingResult::MATCH->value, 'tipo_auditoria' => 'semantic'];
        }

        // Artículos FDV no emparejados
        $unmatchedNames = [];
        foreach ($fdvArticles as $fi => $name) {
            if (!isset($matchedFdv[$fi])) {
                $unmatchedNames[] = $name;
            }
        }

        $humanField = TextNormalization::humanizeFieldName($field);

        $reasoningDetail = $this->formatInconclusiveArticleReasoning($unmatchedNames, $fdvArticles, $lastReasoningByFdv);

        return [
            'resultado' => AuditFindingResult::INCONCLUSIVE->value,
            'tipo_auditoria' => 'semantic',
            'detalle' => sprintf(
                "En '%s', el documento soporte no contiene evidencia para %d de %d artículos de la dispensación: '%s'. Artículos visibles en el documento: '%s'.%s",
                $humanField,
                count($unmatchedNames),
                count($fdvArticles),
                implode(', ', $unmatchedNames),
                implode(', ', $docArticles),
                $reasoningDetail
            ),
        ];
    }

    /**
     * Formatea el razonamiento clínico explicativo de artículos no emparejados.
     *
     * @param  array<int,string>           $unmatchedNames     Nombres de artículos huérfanos de la dispensación.
     * @param  array<int,string>           $fdvArticles        Colección completa de artículos de la dispensación.
     * @param  array<int,string|null>|null $lastReasoningByFdv Razonamiento clínico indexado por posición FDV.
     * @return string                                          Detalle de motivos formateado o cadena vacía.
     */
    private function formatInconclusiveArticleReasoning(
        array $unmatchedNames,
        array $fdvArticles,
        ?array $lastReasoningByFdv = []
    ): string {
        $lastReasoningByFdv ??= [];
        $reasoningParts = [];
        foreach ($unmatchedNames as $name) {
            $fi = array_search($name, $fdvArticles, true);
            if ($fi !== false && !empty($lastReasoningByFdv[$fi])) {
                $reasoningParts[] = "Para '{$name}': " . trim((string) $lastReasoningByFdv[$fi]);
            }
        }

        return $reasoningParts !== [] ? ' Motivo: ' . implode(' | ', $reasoningParts) : '';
    }

    /**
     * Prioriza y ordena candidatos documentales para resolución semántica:
     * - Tier 1: Ítems primarios extraídos no asignados (prioridad máxima para minimizar reasignaciones redundantes).
     * - Tier 2: Ítems primarios ya asignados antes de Fase 3 y artículos residuales ($unmatchedSet)
     *   ordenados conjuntamente por puntaje léxico descendente (con desempate a favor de primarios).
     *
     * El puntaje delega en TextNormalization::articleRankingScore() para conservar
     * envases/gramajes (ej. "POTE*60 GR" vs "FRASCO 60 GR") sin ruido de conteos C*n.
     *
     * @param  string               $fdvOriginal  Artículo FDV a emparejar.
     * @param  array<int,string>    $docArticles  Todos los artículos del documento.
     * @param  array<string,bool>   $unmatchedSet Conjunto de artículos catalogados como unmatched_articles.
     * @param  array<int,int>       $matchedFdv   Mapa fdvIdx→docIdx asignado antes de la Fase 3 (estado congelado, INV-1; no el vivo).
     * @return array<int,float>     docIdx→score, ordenado desc por prioridad y similitud.
     */
    private function rankUnmatchedCandidates(
        string $fdvOriginal,
        array $docArticles,
        array $unmatchedSet = [],
        array $matchedFdv = []
    ): array {
        $assignedDocs = array_flip($matchedFdv);
        $entries      = [];

        foreach ($docArticles as $di => $docOriginal) {
            $isUnmatched = isset($unmatchedSet[$docOriginal]);
            $isAssigned  = isset($assignedDocs[$di]);
            $tier        = (!$isUnmatched && !$isAssigned) ? 1 : 2;

            $entries[] = [
                'di'          => $di,
                'tier'        => $tier,
                'score'       => TextNormalization::articleRankingScore($fdvOriginal, $docOriginal),
                'isUnmatched' => $isUnmatched ? 1 : 0,
            ];
        }

        usort($entries, static function (array $a, array $b): int {
            return ($a['tier'] <=> $b['tier'])
                ?: ($b['score'] <=> $a['score'])
                ?: ($a['isUnmatched'] <=> $b['isUnmatched'])
                ?: ($a['di'] <=> $b['di']);
        });

        $result = [];
        foreach ($entries as $entry) {
            $result[$entry['di']] = $entry['score'];
        }

        return $result;
    }
    /**
     * Evalúa coincidencia léxica estricta para nombres de artículo normalizados.
     */
    private function matchesNormalizedArticleLexically(
        string $fdvNormalized,
        string $docNormalized,
        bool $isUnmatchedDoc,
        bool $allowSubstring
    ): bool {
        if ($fdvNormalized === $docNormalized) {
            return true;
        }
        if ($isUnmatchedDoc) {
            return false;
        }

        return TextNormalization::sameTokenSet($fdvNormalized, $docNormalized)
            || ($allowSubstring && TextNormalization::containsNormalizedSubstring($fdvNormalized, $docNormalized));
    }

    /**
     * @return array{resultado:string,detalle?:string}
     */
    private function evaluateExactField(
        string $field,
        string $fdvValue,
        string $docValue,
        AuditFieldValueType $valueType
    ): array {
        if (
            AuditFindingRules::normalizeForComparison($valueType, $fdvValue)
            === AuditFindingRules::normalizeForComparison($valueType, $docValue)
        ) {
            return ['resultado' => AuditFindingResult::MATCH->value];
        }

        return [
            'resultado' => AuditFindingResult::MISMATCH->value,
            'detalle'   => "El valor en el documento soporte ('{$docValue}') no coincide con el registro de dispensación ('{$fdvValue}').",
        ];
    }

    /**
     * @return array{resultado:string,detalle?:string}
     */
    private function evaluateSemanticField(
        string $field,
        string $fdvValue,
        string $docValue,
        array $context,
        string $tipoCampo,
        AuditFieldValueType $valueType
    ): array {
        $normalizedFdv = TextNormalization::normalizeText($fdvValue);
        $normalizedDoc = TextNormalization::normalizeText($docValue);

        if ($valueType->requiresTokenSortComparison() && TextNormalization::samePersonNameTokenSet($fdvValue, $docValue)) {
            return ['resultado' => AuditFindingResult::MATCH->value, 'tipo_auditoria' => 'exact'];
        }

        if (TextNormalization::sameTokenSet($normalizedFdv, $normalizedDoc)) {
            return ['resultado' => AuditFindingResult::MATCH->value];
        }

        $typoMatch = $this->evaluateMinorAlphabeticTypoMatch($field, $fdvValue, $docValue, $context, $tipoCampo, $valueType);
        if ($typoMatch !== null) {
            return $typoMatch;
        }

        // PERSON_NAME y ARTICLE_NAME no usan el atajo asimétrico similarity() (PERSON exige token-sort/cédula;
        // ARTICLE_NAME escala diferencias léxicas al juez semántico para evitar colisiones moleculares ISS-01).
        if ($valueType === AuditFieldValueType::ARTICLE_NAME) {
            $isUnmatchedArticle = in_array($docValue, (array) ($context['unmatched_articles'] ?? []), true);
            if ($this->matchesNormalizedArticleLexically(
                TextNormalization::normalizeArticleName($fdvValue),
                TextNormalization::normalizeArticleName($docValue),
                $isUnmatchedArticle,
                AuditComparisonType::isSubstringMatchAllowed($tipoCampo)
            )) {
                return ['resultado' => AuditFindingResult::MATCH->value];
            }
        } elseif ($valueType !== AuditFieldValueType::PERSON_NAME) {
            if (AuditComparisonType::isSubstringMatchAllowed($tipoCampo) && TextNormalization::containsNormalizedSubstring($normalizedFdv, $normalizedDoc)) {
                return ['resultado' => AuditFindingResult::MATCH->value];
            }

            $score     = TextNormalization::similarity($normalizedFdv, $normalizedDoc);
            $threshold = AuditComparisonType::getSemanticThreshold($tipoCampo);

            if ($score >= $threshold) {
                return ['resultado' => AuditFindingResult::MATCH->value];
            }
        }

        if ($this->semanticJudge !== null && $valueType->allowsSemanticGeminiFallback()) {
            $callPurpose = match ($valueType) {
                AuditFieldValueType::PERSON_NAME  => SemanticMatchPurpose::PERSON->value,
                AuditFieldValueType::ARTICLE_NAME => SemanticMatchPurpose::PRODUCT->value,
                default                           => SemanticMatchPurpose::PRODUCT->value,
            };
            $docContextStr = $callPurpose === SemanticMatchPurpose::PERSON->value
                ? $this->buildDocumentContextSummary($context, $field)
                : '';
            $judgeResult = $this->semanticJudge->evaluate($fdvValue, $docValue, array_merge($context, [
                'field' => $field,
                'tipoCampo' => $tipoCampo,
                'tipoDato' => $valueType->value,
                'call_purpose' => $callPurpose,
                'document_context' => $docContextStr,
                'semantic_rules' => $this->resolveSemanticRulesForPurpose($context, $callPurpose),
            ]));
            if (is_array($judgeResult['gemini_metrics'] ?? null)) {
                $this->semanticMetrics[] = $judgeResult['gemini_metrics'];
            }
            if (($judgeResult['cache_hit'] ?? false) === true) {
                $this->semanticCacheHits++;
            }
            if ($judgeResult['is_match']) {
                return ['resultado' => AuditFindingResult::MATCH->value,        'detalle' => $judgeResult['reasoning']];
            }
            return ['resultado'     => AuditFindingResult::INCONCLUSIVE->value, 'detalle' => $judgeResult['reasoning']];
        }

        return [
            'resultado' => AuditFindingResult::INCONCLUSIVE->value,
            'detalle'   => sprintf(
                'En el campo %s, el documento soporte indica "%s" mientras que el registro de dispensación tiene "%s". '
                    . 'La diferencia requiere verificación por parte del auditor.',
                TextNormalization::humanizeFieldName($field),
                mb_substr($docValue, 0, 120),
                mb_substr($fdvValue, 0, 120)
            ),
        ];
    }

    /**
     * Evalúa coincidencia textual con tolerancia ortográfica de 1 carácter (Damerau-Levenshtein = 1)
     * cuando el tipo de dato/campo lo habilita y, para NombrePaciente, la cédula coincide.
     *
     * @param array<string,mixed> $context
     * @return array{resultado:string,tipo_auditoria:string,detalle:string}|null
     */
    /**
     * Evalúa coincidencia textual con tolerancia ortográfica de 1 carácter (Damerau-Levenshtein = 1)
     * cuando el tipo de dato/campo lo habilita y, si es persona titular, su documento de identidad coincide.
     *
     * @param array<string,mixed> $context
     * @return array{resultado:string,tipo_auditoria:string,detalle:string}|null
     */
    private function evaluateMinorAlphabeticTypoMatch(
        string $field,
        string $fdvValue,
        string $docValue,
        array $context,
        string $tipoCampo,
        AuditFieldValueType $valueType
    ): ?array {
        if (!$valueType->allowsAlphabeticTypoTolerance($tipoCampo)) {
            return null;
        }

        $fieldConfig = (array) (($context['indexed_fields'][$field] ?? null) ?? []);
        $identityFieldName = $this->resolveIdentityDocFieldName($context);
        $requiresIdentityAnchor = $valueType === AuditFieldValueType::PERSON_NAME
            && $this->isIdentityAnchoredPerson($field, $fieldConfig);

        if ($requiresIdentityAnchor) {
            if ($identityFieldName === null || !$this->hasVerifiedIdentityAnchor($context, $identityFieldName)) {
                return null;
            }
        }

        $typoMatch = TextNormalization::matchTokenSetWithMinorAlphabeticTypo(
            $fdvValue,
            $docValue,
            $valueType === AuditFieldValueType::PERSON_NAME
        );
        if ($typoMatch === null) {
            return null;
        }

        $detail = ($requiresIdentityAnchor && $identityFieldName !== null)
            ? sprintf(
                "Coincidencia nominal con tolerancia ortográfica menor ('%s' ≈ '%s'), respaldada por coincidencia exacta de %s.",
                $typoMatch['doc_token'],
                $typoMatch['fdv_token'],
                $identityFieldName
            )
            : sprintf(
                "Coincidencia textual con tolerancia ortográfica menor ('%s' ≈ '%s').",
                $typoMatch['doc_token'],
                $typoMatch['fdv_token']
            );

        return [
            'resultado'      => AuditFindingResult::MATCH->value,
            'tipo_auditoria' => AuditComparisonType::SEMANTIC->value,
            'detalle'        => $detail,
        ];
    }

    /**
     * Determina si un campo PERSON_NAME corresponde al titular / paciente respaldado
     * por documento de identidad.
     *
     * @param array<string,mixed> $fieldConfig
     */
    private function isIdentityAnchoredPerson(string $field, array $fieldConfig): bool
    {
        $codigo = strtoupper(trim((string) ($fieldConfig['codigoCampo'] ?? '')));
        if ($codigo === 'PAC') {
            return true;
        }
        if ($codigo === 'MED') {
            return false;
        }

        return (bool) preg_match('/(paciente|usuario|titular|afiliado)/i', $field);
    }

    /**
     * Resuelve dinámicamente el nombre del campo de documento de identidad en el contexto documental.
     *
     * @param  array<string,mixed> $context
     * @return string|null
     */
    private function resolveIdentityDocFieldName(array $context): ?string
    {
        $fieldsConfig = (array) ($context['fields_config'] ?? []);
        foreach ($fieldsConfig as $fieldConfig) {
            $tipoDato = trim((string) ($fieldConfig['tipoDato'] ?? ''));
            if ($tipoDato !== '' && AuditFieldValueType::tryFrom(strtolower($tipoDato)) === AuditFieldValueType::IDENTITY_DOC_NUMBER) {
                return (string) ($fieldConfig['campoNombre'] ?? '');
            }
        }

        // Fallback dinámico sobre fuente_verdad o document_fields si fields_config no está disponible
        $header = is_array($context['fuente_verdad']['header'] ?? null) ? $context['fuente_verdad']['header'] : [];
        foreach (array_keys($header) as $k) {
            if (preg_match('/(documento|cedula|identificacion)/i', (string) $k)) {
                return (string) $k;
            }
        }

        $docFields = is_array($context['document_fields'] ?? null) ? $context['document_fields'] : [];
        foreach (array_keys($docFields) as $docField) {
            if (preg_match('/(documento|cedula|identificacion)/i', (string) $docField)) {
                return (string) $docField;
            }
        }

        return null;
    }

    /**
     * Verifica si el campo de documento de identidad está presente tanto en la FDV
     * como en el documento evaluado y coincide exactamente tras normalización canónica.
     *
     * @param array<string,mixed> $context
     */
    private function hasVerifiedIdentityAnchor(array $context, string $identityFieldName): bool
    {
        $sourceTruth = is_array($context['fuente_verdad'] ?? null) ? $context['fuente_verdad'] : null;
        if ($sourceTruth === null) {
            return false;
        }

        $docFields = is_array($context['document_fields'] ?? null) ? $context['document_fields'] : [];
        $docItems  = is_array($context['document_items'] ?? null) ? $context['document_items'] : [];

        $fdvDoc = FieldValueResolver::resolveSourceTruthField(
            $identityFieldName,
            AuditFieldValueType::IDENTITY_DOC_NUMBER,
            $sourceTruth
        );
        $docDoc = FieldValueResolver::resolveDocumentValue(
            $identityFieldName,
            AuditFieldValueType::IDENTITY_DOC_NUMBER,
            $docFields,
            $docItems
        );

        if ($fdvDoc->ambiguous || $docDoc->ambiguous || !$fdvDoc->hasValue() || !$docDoc->hasValue()) {
            return false;
        }

        $normFdv = AuditFindingRules::normalizeForComparison(
            AuditFieldValueType::IDENTITY_DOC_NUMBER,
            (string) $fdvDoc->displayValue
        );
        $normDoc = AuditFindingRules::normalizeForComparison(
            AuditFieldValueType::IDENTITY_DOC_NUMBER,
            (string) $docDoc->displayValue
        );

        return $normFdv !== '' && $normDoc !== '' && $normFdv === $normDoc;
    }

    /**
     * Construye un resumen determinista del contexto documental para comparación semántica.
     *
     * Ordena las claves alfabéticamente (ksort) para asegurar identidad canónica invariable
     * ante serialización/deserialización en almacenes distribuidos (Redis/Lua).
     *
     * @param array<string,mixed> $context
     */
    private function buildDocumentContextSummary(array $context, string $excludeField = ''): string
    {
        $parts = [];
        if (!empty($context['document_fields']) && is_array($context['document_fields'])) {
            $fields = $context['document_fields'];
            ksort($fields, SORT_STRING);
            foreach ($fields as $k => $v) {
                if ($k === $excludeField) {
                    continue;
                }
                $val = match (true) {
                    $v instanceof ExtractedEvidence => $v->valor,
                    is_array($v) && array_key_exists('valor', $v) => $v['valor'],
                    default => $v,
                };
                if (is_scalar($val) && trim((string) $val) !== '') {
                    $parts[] = "{$k}: " . trim((string) $val);
                }
            }
        }
        if (!empty($context['quality_notes'])) {
            $parts[] = 'Notas: ' . trim((string) $context['quality_notes']);
        }

        return implode(' | ', $parts);
    }

    /**
     * @return array{resultado:string,detalle?:string}
     */
    private function evaluateBusinessField(
        string $field,
        string $fdvValue,
        string $docValue,
        AuditFieldValueType $valueType,
        array $context
    ): array {
        if (!$valueType->isQuantitySummable()) {
            return $this->evaluateExactField($field, $fdvValue, $docValue, $valueType);
        }

        $fdvNumber = AuditFindingRules::parseNumber($fdvValue);
        $docNumber = AuditFindingRules::parseNumber($docValue);

        if ($fdvNumber === null || $docNumber === null) {
            $humanField = TextNormalization::humanizeFieldName($field);
            return [
                'resultado' => AuditFindingResult::INCONCLUSIVE->value,
                'detalle'   => "No fue posible comparar '{$humanField}' porque uno de los valores no es numérico. Registro de dispensación: '{$fdvValue}', documento soporte: '{$docValue}'.",
            ];
        }

        $factorConv = 0.0;
        $items = $context['fuente_verdad']['items'] ?? [];
        foreach ($items as $item) {
            $factorConv += (float)($item['FactorConv'] ?? 0);
        }

        $factorConv = max(1.0, $factorConv);

        $isMatch = ($context['usa_factor_conv'] ?? false)
            ? $this->isQuantityWithinTolerance($docNumber, $fdvNumber, $factorConv)
            : $docNumber >= $fdvNumber;

        if ($isMatch) {
            return ['resultado' => AuditFindingResult::MATCH->value];
        }

        $usaFactorConv = (bool) ($context['usa_factor_conv'] ?? false);

        return [
            'resultado' => AuditFindingResult::MISMATCH->value,
            'detalle'   => $usaFactorConv
                ? sprintf(
                    'La cantidad en el documento soporte (%.2f) con Factor de Conversion (%.2f) no justifica la cantidad dispensada (%.2f).',
                    $docNumber,
                    $factorConv,
                    $fdvNumber
                )
                : sprintf(
                    'La cantidad en el documento soporte (%.2f) es menor a la cantidad dispensada (%.2f).',
                    $docNumber,
                    $fdvNumber
                ),
        ];
    }

    /**
     * Banda simétrica ±1 factor de conversión.
     *
     * Aprueba si |Autorizado − Facturado| < Factor, rechaza parciales
     * grandes y excesos grandes por igual.
     */
    private function isQuantityWithinTolerance(float $docNumber, float $fdvNumber, float $factorConv): bool
    {
        $lowerBound = $fdvNumber - $factorConv;
        $upperBound = $fdvNumber + $factorConv;

        return ($docNumber > $lowerBound && $docNumber <= $fdvNumber)
            || ($docNumber < $upperBound && $docNumber >= $fdvNumber);
    }

    /**
     * @param  array<int,array<string,mixed>> $findings
     * @return array{documentName:string,approved:bool,payload?:array<string,mixed>}
     */
    private function buildDocumentDecision(
        string $documentType,
        array $findings,
        string $facNro,
        mixed $docId = null,
        mixed $attachmentId = null
    ): array
    {
        $approved  = true;
        $hallazgos = [];

        foreach ($findings as $finding) {
            $resultCase = AuditFindingResult::tryFrom((string) ($finding['resultado'] ?? ''));
            if ($resultCase !== null && $resultCase->isFailure()) {
                $approved = false;
                $detail   = AuditFindingRules::normalizeNullableString($finding['detalle'] ?? null);
                if ($detail !== null) {
                    $codigo = trim((string) ($finding['codigoCampo'] ?? 'DATA'));
                    $hallazgos[] = [
                        'Codigo' => $codigo,
                        'Descripcion' => $detail,
                    ];
                }
            }
        }

        // Deduplicate hallazgos array by Description and Code
        $uniqueHallazgos = [];
        $seen = [];
        foreach ($hallazgos as $h) {
            $key = $h['Codigo'] . '|' . $h['Descripcion'];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $uniqueHallazgos[] = $h;
            }
        }

        $payload = null;
        if (!$approved) {
            $payload = AuditFindingRules::buildRejectionPayload($facNro, $uniqueHallazgos);
        }

        return [
            'documentName' => DocumentExtractionContractBuilder::normalizeDocumentName($documentType),
            'approved'     => $approved,
            'payload'      => $payload,
            'doc_id'       => is_scalar($docId) ? (string)$docId : null,
            'attachment_id'=> is_scalar($attachmentId) ? (string)$attachmentId : null,
        ];
    }

    /**
     * Evalúa la presencia obligatoria bilateral.
     *
     * No compara identidad de valores — solo verifica que ambas fuentes
     * (FdV y documento soporte) contengan un valor no nulo para el campo.
     *
     * @return array{resultado:string,tipo_auditoria:string,detalle?:string}
     */
    private function evaluatePresenceField(
        string $field,
        ?string $fdvValue,
        ?string $docValue,
        string $documentType
    ): array {
        $humanField = TextNormalization::humanizeFieldName($field);
        $tipoAuditoria = AuditComparisonType::PRESENCE->value;

        // Caso 1: Ambos presentes (no exige misma persona) -> COINCIDE
        if ($fdvValue !== null && $docValue !== null) {
            return [
                'resultado'      => AuditFindingResult::MATCH->value,
                'tipo_auditoria' => $tipoAuditoria,
                'detalle'        => sprintf(
                    "Presencia obligatoria verificada: figura %s en el registro de dispensación ('%s') y en el documento soporte ('%s').",
                    $humanField,
                    $fdvValue,
                    $docValue
                ),
            ];
        }

        // Caso 2: Falta en documento físico
        if ($docValue === null && $fdvValue !== null) {
            return [
                'resultado'      => AuditFindingResult::NOT_FOUND->value,
                'tipo_auditoria' => $tipoAuditoria,
                'detalle'        => sprintf(
                    "No se encontró '%s' en el documento soporte %s, siendo un requisito obligatorio.",
                    $humanField,
                    $documentType
                ),
            ];
        }

        // Caso 3: Falta en registro de dispensación (FdV)
        if ($fdvValue === null && $docValue !== null) {
            return [
                'resultado'      => AuditFindingResult::MISMATCH->value,
                'tipo_auditoria' => $tipoAuditoria,
                'detalle'        => sprintf(
                    "El registro de dispensación en base de datos carece de '%s', siendo un campo obligatorio según la política de auditoría.",
                    $humanField
                ),
            ];
        }

        // Caso 4: Ausente en ambos extremos
        return [
            'resultado'      => AuditFindingResult::NOT_FOUND->value,
            'tipo_auditoria' => $tipoAuditoria,
            'detalle'        => sprintf(
                "No se registró '%s' en la dispensación ni se encontró en el documento soporte %s.",
                $humanField,
                $documentType
            ),
        ];
    }

    private function resolveSemanticRulesForPurpose(array $context, string $callPurpose): ?string
    {
        $key = $callPurpose === SemanticMatchPurpose::PERSON->value
            ? 'semantic_person_rules'
            : 'semantic_product_rules';

        return SemanticBatchContract::normalizeClientRules($context[$key] ?? null);
    }
}
