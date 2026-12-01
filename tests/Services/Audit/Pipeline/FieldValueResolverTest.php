<?php

declare(strict_types=1);

namespace Tests\Services\Audit\Pipeline;

use App\Services\Audit\AuditFieldValueType;
use App\Services\Audit\Pipeline\ExtractedEvidence;
use App\Services\Audit\Pipeline\FieldValueResolver;
use App\Services\Audit\Pipeline\ResolvedAuditValue;
use PHPUnit\Framework\TestCase;

final class FieldValueResolverTest extends TestCase
{
    public function testMergeDocumentArticleNamesCombinesAndDeduplicates(): void
    {
        $base = new ResolvedAuditValue(
            source: ResolvedAuditValue::SOURCE_DOCUMENT,
            displayValue: 'QUETIAPINA 100MG',
            values: ['QUETIAPINA 100MG'],
            normalizedValues: ['QUETIAPINA 100MG'],
            ambiguous: false,
            evidenceMeta: ['field' => 'NombreArticulo']
        );

        $merged = FieldValueResolver::mergeDocumentArticleNames(
            $base,
            ['FLUOXETINA 20MG CÁPSULAS', 'QUETIAPINA 100MG'],
            AuditFieldValueType::ARTICLE_NAME
        );

        $this->assertFalse($merged->ambiguous);
        $this->assertCount(2, $merged->values);
        $this->assertContains('FLUOXETINA 20MG CÁPSULAS', $merged->values);
        $this->assertContains('QUETIAPINA 100MG', $merged->values);
        $this->assertSame(['FLUOXETINA 20MG CÁPSULAS', 'QUETIAPINA 100MG'], $merged->evidenceMeta['unmatched_articles']);
    }

    public function testMergeDocumentArticleNamesReturnsBaseWhenNotArticleNameOrEmptyOrAmbiguous(): void
    {
        $base = new ResolvedAuditValue(
            source: ResolvedAuditValue::SOURCE_DOCUMENT,
            displayValue: 'MED001',
            values: ['MED001'],
            normalizedValues: ['MED001'],
            ambiguous: false,
            evidenceMeta: []
        );

        // Caso 1: tipo no es ARTICLE_NAME
        $res1 = FieldValueResolver::mergeDocumentArticleNames(
            $base,
            ['OTRO_MEDICAMENTO'],
            AuditFieldValueType::CODE
        );
        $this->assertSame($base, $res1);

        // Caso 2: lista vacía
        $res2 = FieldValueResolver::mergeDocumentArticleNames(
            $base,
            [],
            AuditFieldValueType::ARTICLE_NAME
        );
        $this->assertSame($base, $res2);

        // Caso 3: base ambigua
        $ambiguousBase = new ResolvedAuditValue(
            source: ResolvedAuditValue::SOURCE_DOCUMENT,
            displayValue: 'A, B',
            values: ['A', 'B'],
            normalizedValues: ['A', 'B'],
            ambiguous: true,
            evidenceMeta: []
        );
        $res3 = FieldValueResolver::mergeDocumentArticleNames(
            $ambiguousBase,
            ['C'],
            AuditFieldValueType::ARTICLE_NAME
        );
        $this->assertSame($ambiguousBase, $res3);
    }

    public function testFilterItemsMatchingSourceTruthCodesExcludesUnrelatedAuthorizedProducts(): void
    {
        $sourceTruth = [
            'items' => [
                ['CodigoProducto' => '20020743-9', 'CantidadEntregada' => '30'],
            ],
        ];
        $docItems = [
            ['CodigoProducto' => ExtractedEvidence::fromArray(['valor' => '20020743-9', 'presente' => true]), 'CantidadEntregada' => 30],
            ['CodigoProducto' => ExtractedEvidence::fromArray(['valor' => '20067183-1', 'presente' => true]), 'CantidadEntregada' => 30],
        ];

        $filtered = FieldValueResolver::filterItemsMatchingSourceTruthCodes($docItems, $sourceTruth, ['CodigoProducto']);

        $this->assertCount(1, $filtered);
        $this->assertSame(30, $filtered[0]['CantidadEntregada']);

        // Respeta cualquier nombre de campo código definido en el contrato (p. ej. CUM) y no filtra si $codeFields está vacío.
        $customContractTruth = ['items' => [['CUM' => '19979434-1', 'CantidadEntregada' => '10']]];
        $customDocItems = [
            ['CUM' => ExtractedEvidence::fromArray(['valor' => '19979434-1', 'presente' => true]), 'CantidadEntregada' => 10],
            ['CUM' => ExtractedEvidence::fromArray(['valor' => '20067183-1', 'presente' => true]), 'CantidadEntregada' => 20],
        ];
        $this->assertCount(1, FieldValueResolver::filterItemsMatchingSourceTruthCodes($customDocItems, $customContractTruth, ['CUM']));
        $this->assertCount(2, FieldValueResolver::filterItemsMatchingSourceTruthCodes($customDocItems, $customContractTruth, []));

        // Fallback seguro: si ningún código del documento coincide, conserva todas las filas para reportar la discrepancia.
        $mismatchDoc = [
            ['CodigoProducto' => ExtractedEvidence::fromArray(['valor' => '99999999-1', 'presente' => true]), 'CantidadEntregada' => 15],
        ];
        $this->assertSame($mismatchDoc, FieldValueResolver::filterItemsMatchingSourceTruthCodes($mismatchDoc, $sourceTruth, ['CodigoProducto']));
    }
}
