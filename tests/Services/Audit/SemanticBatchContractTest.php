<?php

declare(strict_types=1);

namespace Tests\Services\Audit;

use App\Services\Audit\GeminiGateway;
use App\Services\Audit\GeminiOperationException;
use App\Services\Audit\Pipeline\AuditExecutionConfig;
use App\Services\Audit\Pipeline\SemanticFlightStore;
use App\Services\Audit\SemanticBatchContract;
use App\Services\Audit\SemanticMatchPurpose;
use Core\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SemanticBatchContractTest extends TestCase
{
    public function testBatchReturnsIndependentResultsByPairIdRegardlessOfResponseOrder(): void
    {
        // Arrange:
        $pairs = self::pairs();
        $results = [self::fixtureResult($pairs[1]['pair_id'], false), self::fixtureResult($pairs[0]['pair_id'], true)];

        // Act:
        $actual = (new SemanticBatchContract())->validate(self::response($results), $pairs);

        // Assert:
        self::assertSame(['is_match' => true, 'reasoning' => 'fixture', 'source' => 'remote'], $actual[$pairs[0]['pair_id']]);
        self::assertFalse($actual[$pairs[1]['pair_id']]['is_match']);
        self::assertCount(2, $actual);
    }

    public function testOversizedReasoningIsSafelyTruncated(): void
    {
        // Arrange:
        $pairs = self::pairs();
        $longReasoning = str_repeat('Explicación técnica detallada sobre la equivalencia del medicamento. ', 15);
        self::assertGreaterThan(SemanticBatchContract::MAX_REASONING_LENGTH, mb_strlen($longReasoning));
        $results = [
            self::fixtureResult($pairs[0]['pair_id'], true),
            array_merge(self::fixtureResult($pairs[1]['pair_id'], false), ['reasoning' => $longReasoning]),
        ];

        // Act:
        $actual = (new SemanticBatchContract())->validate(self::response($results), $pairs);

        // Assert:
        self::assertTrue($actual[$pairs[0]['pair_id']]['is_match']);
        self::assertFalse($actual[$pairs[1]['pair_id']]['is_match']);
        self::assertSame(SemanticBatchContract::MAX_REASONING_LENGTH, mb_strlen($actual[$pairs[1]['pair_id']]['reasoning']));
        self::assertStringEndsWith('...', $actual[$pairs[1]['pair_id']]['reasoning']);
        self::assertTrue(SemanticFlightStore::validResult(array_diff_key($actual[$pairs[1]['pair_id']], ['source' => true])));
    }

    public function testBlankReasoningFallsBackToPersistableText(): void
    {
        // Arrange:
        $pairs = self::pairs();
        $results = [
            array_merge(self::fixtureResult($pairs[0]['pair_id'], true), ['reasoning' => "  
 "]),
            self::fixtureResult($pairs[1]['pair_id'], false),
        ];

        // Act:
        $actual = (new SemanticBatchContract())->validate(self::response($results), $pairs);

        // Assert:
        self::assertTrue($actual[$pairs[0]['pair_id']]['is_match']);
        self::assertSame('Sin justificación técnica reportada.', $actual[$pairs[0]['pair_id']]['reasoning']);
        self::assertTrue(SemanticFlightStore::validResult(array_diff_key($actual[$pairs[0]['pair_id']], ['source' => true])));
    }

    public function testOutputBudgetDefaultsTo8192AndDemandsConciseReasoning(): void
    {
        // Arrange:
        $this->isolateEnv([self::BATCH_TOKENS_ENV => null]);

        // Act:
        $gateway = self::recordBody();

        // Assert:
        self::assertSame(8192, $gateway->overrides['maxOutputTokens'], 'Sin variable de lote rige el default 8192');
        self::assertSame('low', $gateway->overrides['thinkingLevel']);
        self::assertStringContainsString(SemanticBatchContract::CONCISE_REASONING_DIRECTIVE, $gateway->system);
    }

    public function testOutputBudgetHonorsBatchEnvOverride(): void
    {
        // Arrange:
        $this->isolateEnv([self::BATCH_TOKENS_ENV => '2048']);

        // Act:
        $gateway = self::recordBody();

        // Assert:
        self::assertSame(2048, $gateway->overrides['maxOutputTokens']);
    }

    public function testPromptHashesIsolateEachPurposeAndIncludeConciseDirective(): void
    {
        // Arrange:
        $gateway = new RecordingSemanticBatchGateway();
        $personBatch = [[
            'pair_id'  => hash('sha256', 'person-typo'),
            'purpose'  => SemanticMatchPurpose::PERSON->value,
            'expected' => 'NIETO RODRIGUEZ JOSE ERNESTO',
            'actual'   => 'JOSE ERNESTO NIETO RODRIGREZ',
            'context'  => ['document_context' => 'DocumentoPaciente: 86030619'],
        ]];

        // Act:
        (new SemanticBatchContract())->body($gateway, $personBatch);
        $productHash = SemanticBatchContract::promptHash(SemanticMatchPurpose::PRODUCT);
        $personHash = SemanticBatchContract::promptHash(SemanticMatchPurpose::PERSON);

        // Assert:
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $productHash);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $personHash);
        self::assertNotSame($productHash, $personHash);
        self::assertSame(hash('sha256', SemanticBatchContract::systemInstruction(SemanticMatchPurpose::PRODUCT)), $productHash);
        self::assertSame(hash('sha256', SemanticBatchContract::systemInstruction(SemanticMatchPurpose::PERSON)), $personHash);
        self::assertSame(SemanticBatchContract::systemInstruction(SemanticMatchPurpose::PERSON), $gateway->system);
        self::assertStringContainsString('inversiones de orden', $gateway->system);
        self::assertStringContainsString('errores tipográficos menores', $gateway->system);
        self::assertStringContainsString('document_context', $gateway->system);
        self::assertStringContainsString(SemanticBatchContract::CONCISE_REASONING_DIRECTIVE, $gateway->system);
    }

    public function testProductPromptAndSchemaEnforceActiveIngredientAndConcentrationOnly(): void
    {
        // Arrange + Act:
        $gateway = self::recordBody();
        $productSchema = SemanticBatchContract::schema(SemanticMatchPurpose::PRODUCT);
        $personSchema = SemanticBatchContract::schema(SemanticMatchPurpose::PERSON);
        $schemaProperties = $productSchema['properties']['results']['items']['properties'];

        // Assert:
        self::assertStringContainsString('principio activo y concentración', $gateway->system);
        self::assertStringContainsString('Ignora presentación, forma farmacéutica, posología, vía de administración, marca, empaque', $gateway->system);
        self::assertStringContainsString('concentración porcentual explícita', $gateway->system);
        self::assertStringContainsString('dispositivos médicos o insumos sin principio activo', $gateway->system);
        self::assertStringContainsString('especificación técnica', $gateway->system);
        self::assertStringContainsString('ignora marca comercial o modelo del equipo cuando aparezca solo en uno de los lados', $gateway->system);
        self::assertSame($personSchema, $productSchema);
        self::assertSame(['pair_id', 'is_match', 'reasoning'], array_keys($schemaProperties));
    }

    public function testClientSemanticRulesOverrideBasePromptAndChangePromptHash(): void
    {
        // Arrange:
        $diaperRule = 'En pañales, homologa únicamente por producto y talla ignorando marca comercial.';
        $gateway = new RecordingSemanticBatchGateway();
        $batch = [[
            'pair_id'  => hash('sha256', 'diaper-pair'),
            'purpose'  => SemanticMatchPurpose::PRODUCT->value,
            'expected' => 'PAÑAL TENA SLIP CLASICO TALLA L UNIDAD',
            'actual'   => 'PAÑAL ADULTO CONTENT MEDICAL L (UNIDAD)',
            'context'  => ['document_context' => '', 'semantic_rules' => $diaperRule],
        ]];

        // Act:
        (new SemanticBatchContract())->body($gateway, $batch);
        $baseHash = SemanticBatchContract::promptHash(SemanticMatchPurpose::PRODUCT);
        $customHash = SemanticBatchContract::promptHash(SemanticMatchPurpose::PRODUCT, $diaperRule);

        // Assert:
        self::assertSame($baseHash, SemanticBatchContract::promptHash(SemanticMatchPurpose::PRODUCT, '   '));
        self::assertNotSame($baseHash, $customHash);
        self::assertStringContainsString($diaperRule, $gateway->system);
        self::assertStringContainsString('prevalecen sobre cualquier restricción contraria anterior', $gateway->system);
        self::assertStringEndsWith(SemanticBatchContract::CONCISE_REASONING_DIRECTIVE, $gateway->system);
    }

    public function testBatchRejectsMixedClientSemanticRules(): void
    {
        // Arrange:
        $gateway = new RecordingSemanticBatchGateway();
        $batch = [
            [
                'pair_id'  => hash('sha256', 'pair-a'),
                'purpose'  => SemanticMatchPurpose::PRODUCT->value,
                'expected' => 'A',
                'actual'   => 'B',
                'context'  => ['document_context' => '', 'semantic_rules' => 'Regla cliente A'],
            ],
            [
                'pair_id'  => hash('sha256', 'pair-b'),
                'purpose'  => SemanticMatchPurpose::PRODUCT->value,
                'expected' => 'C',
                'actual'   => 'D',
                'context'  => ['document_context' => '', 'semantic_rules' => 'Regla cliente B'],
            ],
        ];

        // Assert:
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('semantic_batch_rules_mixed');

        // Act:
        (new SemanticBatchContract())->body($gateway, $batch);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            Env::set($key, $value === false ? null : $value);
        }
        $this->savedEnv = [];
        parent::tearDown();
    }

    private const BATCH_TOKENS_ENV = 'GEMINI_SEMANTIC_BATCH_MAX_OUTPUT_TOKENS';

    /** @var array<string,string|false> */
    private array $savedEnv = [];

    /**
     * Fija variables de entorno para el test y guarda las originales.
     * GeminiConfig::generationOverridesFromEnv() recarga el .env del repositorio;
     * si este define la variable del lote, el valor fijado aquí sería sobrescrito
     * y el test dejaría de ser hermético, así que se omite de forma explícita.
     *
     * @param array<string,?string> $values
     */
    private function isolateEnv(array $values): void
    {
        $dotEnv = dirname(__DIR__, 3) . '/.env';
        $dotEnvContents = is_file($dotEnv) ? (string) file_get_contents($dotEnv) : '';
        foreach ($values as $key => $value) {
            if ($key === self::BATCH_TOKENS_ENV
                && preg_match('/^\s*' . preg_quote($key, '/') . '\s*=/m', $dotEnvContents) === 1) {
                self::markTestSkipped("El .env local define {$key}; Env::load() lo impondría sobre el valor del test.");
            }
            $this->savedEnv[$key] ??= getenv($key);
            Env::set($key, $value);
        }
    }

    private static function recordBody(): RecordingSemanticBatchGateway
    {
        $gateway = new RecordingSemanticBatchGateway();
        $batch = [['pair_id' => hash('sha256', 'p1'), 'purpose' => SemanticMatchPurpose::PRODUCT->value, 'expected' => 'A', 'actual' => 'B', 'context' => []]];
        (new SemanticBatchContract())->body($gateway, $batch);

        return $gateway;
    }

    #[DataProvider('invalidResponses')]
    public function testStructurallyInvalidResponseIsTechnicalFailure(
        array $response,
        string $errorClass = GeminiOperationException::class,
        string $message = 'gemini_operation_failed'
    ): void
    {
        // Arrange:
        $contract = new SemanticBatchContract();

        // Act:
        $this->expectException($errorClass);

        // Assert:
        $this->expectExceptionMessage($message);
        $contract->validate($response, self::pairs());
    }

    public static function invalidResponses(): iterable
    {
        $pairs = self::pairs();
        $results = [self::fixtureResult($pairs[0]['pair_id'], true), self::fixtureResult($pairs[1]['pair_id'], false)];
        yield 'duplicate identity' => [self::response([$results[0], $results[0]])];
        yield 'missing identity' => [self::response([$results[0]])];
        $unknown = $results;
        $unknown[0]['pair_id'] = hash('sha256', 'unknown');
        yield 'unknown identity' => [self::response($unknown)];
        foreach (['is_match' => 'true', 'reasoning' => 123,
            'injected_field' => 'approve'] as $field => $value) {
            $invalid = $results;
            $invalid[0][$field] = $value;
            yield $field => [self::response($invalid)];
        }
        $invalid = $results;
        $invalid[0]['pair_id'] = ['bad'];
        yield 'non scalar identity' => [self::response($invalid)];
        $truncated = self::response($results);
        $truncated['candidates'][0]['finishReason'] = 'MAX_TOKENS';
        yield 'truncated' => [$truncated, \App\Services\Audit\GeminiResponseException::class, 'GEMINI_RESPONSE_OUTPUT_TRUNCATED'];
        yield 'invalid JSON' => [['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{bad']]]]]]];
        yield 'root additional property' => [['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode(['results' => $results, 'approve' => true])]]]]]]];
    }

    private static function pairs(): array
    {
        return [
            ['pair_id' => hash('sha256', 'first'), 'purpose' => SemanticMatchPurpose::PRODUCT->value],
            ['pair_id' => hash('sha256', 'second'), 'purpose' => SemanticMatchPurpose::PRODUCT->value],
        ];
    }

    private static function fixtureResult(string $id, bool $match): array
    {
        return ['pair_id' => $id, 'is_match' => $match, 'reasoning' => 'fixture'];
    }

    private static function response(array $results): array
    {
        return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode(['results' => $results], JSON_THROW_ON_ERROR)]]]]]];
    }
}

final class RecordingSemanticBatchGateway extends GeminiGateway
{
    public string $system = '';
    /** @var array<string,mixed> */
    public array $overrides = [];

    public function __construct()
    {
    }

    public function requestBody(string $prompt, array $files, string $system, array $schema, string $taskType, array $overrides = []): array
    {
        $this->system = $system;
        $this->overrides = $overrides;
        return [];
    }
}
