<?php

declare(strict_types=1);

namespace Tests\Services\Audit;

use App\Services\Audit\GeminiGateway;
use App\Services\Audit\GeminiOperationException;
use App\Services\Audit\GeminiResponseException;
use App\Services\Audit\Pipeline\AuditExecutionConfig;
use App\Services\Audit\SemanticMatchJudge;
use App\Services\Audit\SemanticMatchPurpose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SemanticMatchJudgeTest extends TestCase
{
    public function testEvaluateBatchDelegatesToContractAndReturnsResultsAndMetrics(): void
    {
        // Arrange:
        $pairId = hash('sha256', 'product-pair-1');
        $pairs = [[
            'pair_id' => $pairId,
            'expected' => 'ACETAMINOFEN 500MG TABLETA',
            'actual' => 'PARACETAMOL 500MG TABLETA',
            'purpose' => SemanticMatchPurpose::PRODUCT->value,
            'context' => ['document_context' => ''],
        ]];
        $expectedMetric = ['task_type' => GeminiGateway::TASK_SEMANTIC_MATCH, 'total_tokens' => 320];

        $gateway = $this->createMock(GeminiGateway::class);
        $gateway->expects(self::once())
            ->method('requestBody')
            ->willReturn(['contents' => [['parts' => [['text' => 'payload']]]]]);
        $gateway->expects(self::once())
            ->method('sendPrebuiltBody')
            ->with(
                ['contents' => [['parts' => [['text' => 'payload']]]]],
                self::callback(static fn(array $ctx): bool => ($ctx['task_type'] ?? null) === GeminiGateway::TASK_SEMANTIC_MATCH
                    && ($ctx['audit_id'] ?? null) === 'audit-1')
            )
            ->willReturn([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'results' => [[
                                    'pair_id' => $pairId,
                                    'is_match' => true,
                                    'reasoning' => 'Principio activo y concentración equivalentes.',
                                ]],
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
                'X-Audit-Metrics' => $expectedMetric,
            ]);
        $gateway->expects(self::never())->method('invalidateTaskResponses');

        $judge = new SemanticMatchJudge($gateway);

        // Act:
        $result = $judge->evaluateBatch($pairs, ['audit_id' => 'audit-1']);

        // Assert:
        self::assertSame([
            'is_match' => true,
            'reasoning' => 'Principio activo y concentración equivalentes.',
            'source' => 'remote',
        ], $result['results'][$pairId]);
        self::assertSame($expectedMetric, $result['request_metric']);
    }

    #[DataProvider('permanentProviderFailures')]
    public function testEvaluateBatchInvalidatesTaskResponsesWithoutRetryOnPermanentFailure(
        array $response,
        string $expectedReason
    ): void {
        // Arrange:
        $pairs = self::singleProductPair();
        $gateway = $this->createMock(GeminiGateway::class);
        $gateway->method('requestBody')->willReturn(['contents' => []]);
        $gateway->expects(self::once())->method('sendPrebuiltBody')->willReturn($response);
        $gateway->expects(self::once())->method('invalidateTaskResponses')->with(false);

        $judge = new SemanticMatchJudge($gateway);

        // Assert:
        self::expectException(GeminiResponseException::class);
        self::expectExceptionMessage($expectedReason);

        // Act:
        $judge->evaluateBatch($pairs, ['audit_id' => 'audit-perm']);
    }

    public static function permanentProviderFailures(): iterable
    {
        yield 'truncated output' => [
            ['candidates' => [['finishReason' => 'MAX_TOKENS']]],
            'GEMINI_RESPONSE_OUTPUT_TRUNCATED',
        ];
        yield 'provider blocked' => [
            ['promptFeedback' => ['blockReason' => 'OTHER']],
            'GEMINI_RESPONSE_PROVIDER_BLOCKED',
        ];
    }

    public function testEvaluateBatchInvalidatesTaskResponsesWithRetryOnRetryableResponseFailure(): void
    {
        // Arrange:
        $pairs = self::singleProductPair();
        $gateway = $this->createMock(GeminiGateway::class);
        $gateway->method('requestBody')->willReturn(['contents' => []]);
        $gateway->expects(self::once())->method('sendPrebuiltBody')->willReturn([]);
        $gateway->expects(self::once())->method('invalidateTaskResponses')->with(true);

        $judge = new SemanticMatchJudge($gateway);

        // Assert:
        self::expectException(GeminiResponseException::class);
        self::expectExceptionMessage('GEMINI_RESPONSE_MISSING_CANDIDATE');

        // Act:
        $judge->evaluateBatch($pairs, ['audit_id' => 'audit-retry']);
    }

    public function testEvaluateBatchInvalidatesTaskResponsesWithRetryOnMalformedContractResponse(): void
    {
        // Arrange:
        $pairs = self::singleProductPair();
        $gateway = $this->createMock(GeminiGateway::class);
        $gateway->method('requestBody')->willReturn(['contents' => []]);
        $gateway->expects(self::once())->method('sendPrebuiltBody')->willReturn([
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [['text' => '{invalid-json']]],
            ]],
        ]);
        $gateway->expects(self::once())->method('invalidateTaskResponses')->with(true);

        $judge = new SemanticMatchJudge($gateway);

        // Assert:
        self::expectException(GeminiOperationException::class);
        self::expectExceptionMessage('gemini_operation_failed');

        // Act:
        $judge->evaluateBatch($pairs, ['audit_id' => 'audit-malformed']);
    }

    public function testEvaluateBatchRejectsOversizedRequestBeforeCallingGateway(): void
    {
        // Arrange:
        $pairs = self::singleProductPair();
        $oversizedBody = ['payload' => str_repeat('A', AuditExecutionConfig::MAX_REQUEST_BYTES + 1)];
        $gateway = $this->createMock(GeminiGateway::class);
        $gateway->method('requestBody')->willReturn($oversizedBody);
        $gateway->expects(self::never())->method('sendPrebuiltBody');
        $gateway->expects(self::never())->method('invalidateTaskResponses');

        $judge = new SemanticMatchJudge($gateway);

        // Assert:
        self::expectException(\DomainException::class);
        self::expectExceptionMessage('semantic_input_too_large');

        // Act:
        $judge->evaluateBatch($pairs, ['audit_id' => 'audit-large']);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function singleProductPair(): array
    {
        return [[
            'pair_id' => hash('sha256', 'synthetic-pair'),
            'expected' => 'PRODUCTO A',
            'actual' => 'PRODUCTO B',
            'purpose' => SemanticMatchPurpose::PRODUCT->value,
            'context' => ['document_context' => ''],
        ]];
    }
}
