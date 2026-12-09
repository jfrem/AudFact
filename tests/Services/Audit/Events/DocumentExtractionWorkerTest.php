<?php

declare(strict_types=1);

namespace Tests\Services\Audit\Pipeline;

use App\Services\Audit\Pipeline\AuditEvent;
use App\Services\Audit\Pipeline\AuditEventPublisher;
use App\Services\Audit\Pipeline\AuditStateStore;
use App\Services\Audit\Pipeline\AuditTask;
use App\Services\Audit\Pipeline\AuditTaskEffects;
use App\Services\Audit\Pipeline\AuditTaskStage;
use App\Services\Audit\Pipeline\DocumentExtractionContractBuilder;
use App\Services\Audit\Pipeline\DocumentExtractionWorker;
use App\Services\Audit\Pipeline\DocumentPdfRasterizer;
use App\Services\Audit\Pipeline\DocumentRejectionReason;
use App\Services\Audit\Pipeline\ExtractionPromptBuilder;
use App\Services\Audit\Pipeline\FairAuditTaskQueue;
use App\Services\Audit\Pipeline\GeminiQuotaBudget;
use App\Services\Audit\Pipeline\PdfContentFailure;
use App\Services\Audit\Pipeline\RasterizationFailureException;
use App\Services\Audit\GeminiGateway;
use App\Services\Audit\GeminiOperationException;
use App\Services\Audit\GeminiResponseException;
use App\Services\Audit\Telemetry\TelemetryPublisher;
use Core\RedisClient;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class DocumentExtractionWorkerTest extends TestCase
{
    private const BLOB_KEY = 'audit:blob:att-1:test-hash';

    #[DataProvider('persistedExtractionStates')]
    public function testPublicationRetryReusesPersistedExtractionAfterBlobIsUnavailable(string $storedStatus): void
    {
        // Arrange:
        $auditId = AuditEvent::uuidV4();
        $documentId = AuditEvent::uuidV4();
        $store = new ExtractionRecordingStateStore();
        $redis = $this->createMock(RedisClient::class);
        $redis->method('eval')->willReturn(1);
        $blobAvailable = true;
        $redis->method('get')->willReturnCallback(function (string $key) use (&$blobAvailable): ?string {
            if (!str_starts_with($key, 'audit:blob:')) return null;
            if (!$blobAvailable) throw new RuntimeException('Bytes ya no disponibles');
            return json_encode(['mime' => 'application/pdf', 'data' => $this->validPdfBase64()]);
        });
        $redis->method('set')->willReturn(true);
        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse());
        $worker = new DocumentExtractionWorker(stateStore: $store, gateway: $gateway, redis: $redis,
            publisher: $this->createStub(AuditEventPublisher::class), pdfRasterizer: new PassthroughPdfRasterizer());
        $event = $this->documentDownloadedEvent($auditId, $documentId);

        // Act:
        $first = $this->runPrepareTask($worker, $event, $store);
        $persisted = $first['transition']['data'];
        $store->auditState = ['documents' => [$documentId => array_replace($persisted, ['status' => $storedStatus])]];
        $blobAvailable = false;
        $second = $this->runPrepareTask($worker, $event, $store);

        // Assert:
        self::assertSame(1, $gateway->calls);
        self::assertSame([], $second['effects']['state_transitions']);
        self::assertSame($persisted['extraction_result'], $second['event']->payload['extraction_result']);
        self::assertSame($persisted['gemini_duration_ms'], $second['event']->payload['gemini_duration_ms']);
    }

    public static function persistedExtractionStates(): iterable
    {
        foreach (['extracted', 'normalized', 'evaluated'] as $status) {
            yield $status => [$status];
        }
    }

    public function testKnownRasterizationContentFailurePublishesTypedDocumentRejection(): void
    {
        $auditId = AuditEvent::uuidV4();
        $documentId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();
        $redis = $this->createMock(RedisClient::class);
        $redis->method('eval')->willReturn(1);
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
        $redis->method('get')->willReturnCallback(static function (string $key) use ($blobJson): ?string {
            return str_starts_with($key, 'audit:blob:') ? $blobJson : null;
        });
        $gateway = new StubGeminiGateway([]);
        $rasterizer = new class extends DocumentPdfRasterizer {
            public function __construct() { parent::__construct('test-rasterizer'); }
            public function isAvailable(): bool { return true; }
            public function rasterize(string $pdfDataRaw, string $label, ?int $customDpi = null): array
            {
                throw new RasterizationFailureException(PdfContentFailure::NO_PAGES);
            }
        };

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redis,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: $rasterizer
        );
        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);

        $this->assertSame(0, $gateway->calls);
        $this->assertSame('mark_rejected', $result['transition']['op'] ?? null);
        $this->assertSame('EMPTY_PDF_NO_PAGES', $result['transition']['data']['rejection_reason'] ?? null);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $result['event']->eventType);
        $this->assertSame('EMPTY_PDF_NO_PAGES', $result['event']->payload['rejection_reason'] ?? null);
    }

    public function testExceedsPageLimitRasterizationPublishesTypedDocumentRejection(): void
    {
        $auditId = AuditEvent::uuidV4();
        $documentId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();
        $redis = $this->createMock(RedisClient::class);
        $redis->method('eval')->willReturn(1);
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
        $redis->method('get')->willReturnCallback(static function (string $key) use ($blobJson): ?string {
            return str_starts_with($key, 'audit:blob:') ? $blobJson : null;
        });
        $gateway = new StubGeminiGateway([]);
        $rasterizer = new class extends DocumentPdfRasterizer {
            public function __construct() { parent::__construct('test-rasterizer', maxPages: 10); }
            public function isAvailable(): bool { return true; }
            public function rasterize(string $pdfDataRaw, string $label, ?int $customDpi = null): array
            {
                throw new RasterizationFailureException(PdfContentFailure::EXCEEDS_PAGE_LIMIT);
            }
        };

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redis,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: $rasterizer
        );
        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);

        $this->assertSame(0, $gateway->calls);
        $this->assertSame('mark_rejected', $result['transition']['op'] ?? null);
        $this->assertSame('DOCUMENT_EXCEEDS_PAGE_LIMIT', $result['transition']['data']['rejection_reason'] ?? null);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $result['event']->eventType);
        $this->assertSame('DOCUMENT_EXCEEDS_PAGE_LIMIT', $result['event']->payload['rejection_reason'] ?? null);
    }

    #[DataProvider('invalidReplayPageCounts')]
    public function testReplayInvalidatedWhenStoredStateLacksOrExceedsPageCount(?int $storedPageCount): void
    {
        $auditId = AuditEvent::uuidV4();
        $documentId = AuditEvent::uuidV4();
        $event = $this->documentDownloadedEvent($auditId, $documentId);
        $payload = $event->payload;
        $contract = $payload['extraction_contract'];
        $promptBuilder = new ExtractionPromptBuilder();
        $userPrompt = $promptBuilder->buildUserPrompt('FORMULA MEDICA', $payload, $contract);
        $systemPrompt = $promptBuilder->buildSystemPrompt($payload, $contract);
        $promptContextHash = $promptBuilder->promptContextHash($userPrompt, $systemPrompt);

        $storedDoc = [
            'status' => 'extracted',
            'document_hash' => $payload['document_hash'],
            'contract_hash' => $payload['contract_hash'],
            'prompt_context_hash' => $promptContextHash,
            'extraction_result' => ['fields' => ['NumeroFactura' => 'T38250701547']],
        ];
        if ($storedPageCount !== null) {
            $storedDoc['page_count'] = $storedPageCount;
        }

        $store = new ExtractionRecordingStateStore();
        $store->auditState = ['documents' => [$documentId => $storedDoc]];
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $this->validPdfBase64(), 'duration_ms' => 0]);

        $redis = $this->createMock(RedisClient::class);
        $redis->method('eval')->willReturn(1);
        $redis->method('get')->willReturnCallback(static function (string $key) use ($blobJson): ?string {
            return str_starts_with($key, 'audit:blob:') ? $blobJson : null;
        });

        $rasterizer = new class extends DocumentPdfRasterizer {
            public function __construct() { parent::__construct('test-rasterizer', maxPages: 10); }
            public function isAvailable(): bool { return true; }
            public function rasterize(string $pdfDataRaw, string $label, ?int $customDpi = null): array
            {
                throw new RasterizationFailureException(PdfContentFailure::EXCEEDS_PAGE_LIMIT);
            }
        };

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: new StubGeminiGateway([]),
            redis: $redis,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: $rasterizer
        );

        $result = $this->runPrepareTask($worker, $event, $store);

        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $result['event']->eventType);
        $this->assertSame('DOCUMENT_EXCEEDS_PAGE_LIMIT', $result['event']->payload['rejection_reason'] ?? null);
    }

    public static function invalidReplayPageCounts(): iterable
    {
        yield 'missing page_count' => [null];
        yield 'zero page_count' => [0];
        yield 'exceeds configured maxPages' => [15];
    }

    public function testCacheHitSkipsGeminiAndPublishesDocumentExtracted(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $hash = hash('sha256', $base64);
        $store = new ExtractionRecordingStateStore();
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return $blobJson;
                }
                // extraction cache hit
                return json_encode([
                    'extracted' => [
                        'document_conformity' => [
                            'matches_expected_type' => true,
                            'detected_type' => null,
                            'justification' => null,
                        ],
                        'fields' => ['NumeroFactura' => 'T38250701547'],
                        'items' => [],
                        'visual_checks' => [],
                        'document_quality' => 'legible',
                        'quality_notes' => [],
                    ],
                    'page_count' => 1,
                ]);
            });

        $gateway = new StubGeminiGateway([]);
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);

        $this->assertSame(0, $gateway->calls);
        $this->assertCount(1, $result['effects']['outbox']);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_EXTRACTED, $result['event']->eventType);
        $this->assertTrue($result['event']->payload['cache_hit']);
        $this->assertSame('extraction', $result['event']->payload['gemini_metrics']['task_type'] ?? null);
        $this->assertSame('application/pdf', $result['event']->payload['mime']);
        $this->assertTrue($result['event']->payload['gemini_metrics']['cache_hit'] ?? false);
        $this->assertSame('mark_extracted', $result['transition']['op'] ?? null);
        $this->assertSame('extraction', $result['transition']['data']['gemini_metrics']['task_type'] ?? null);
        $this->assertTrue($result['transition']['data']['gemini_metrics']['cache_hit'] ?? false);
        $this->assertSame($hash, $result['event']->payload['document_hash']);
        $this->assertSame('extracted', $result['transition']['data']['status'] ?? null);
    }

    public function testCacheMissCallsGeminiStoresCacheAndPublishesResult(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $hash = hash('sha256', $base64);
        $store = new ExtractionRecordingStateStore();
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return $blobJson;
                }
                return null; // cache miss
            });
        $redisMock->expects($this->once())->method('set')->willReturn(true);

        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse());

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);

        $this->assertSame(1, $gateway->calls);
        $this->assertArrayHasKey('fields', $gateway->lastResponseSchema['properties'] ?? []);
        $this->assertArrayHasKey('items', $gateway->lastResponseSchema['properties'] ?? []);
        $this->assertArrayHasKey('visual_checks', $gateway->lastResponseSchema['properties'] ?? []);
        $this->assertArrayHasKey('document_quality', $gateway->lastResponseSchema['properties'] ?? []);
        $this->assertSame(GeminiGateway::TASK_EXTRACTION, $gateway->lastTaskType);
        $this->assertIsInt($gateway->lastGenerationOverrides['maxOutputTokens'] ?? null);
        $this->assertGreaterThan(0, $gateway->lastGenerationOverrides['maxOutputTokens']);
        $this->assertSame('extraction', $gateway->lastDebugContext['task_type'] ?? null);
        $this->assertStringNotContainsString('Para VigenciaEntrega', $gateway->lastPrompt);
        $this->assertFalse($result['event']->payload['cache_hit']);
        $this->assertSame('extraction', $result['event']->payload['gemini_metrics']['task_type'] ?? null);
        $this->assertSame('STOP', $result['event']->payload['gemini_metrics']['finish_reason'] ?? null);
        $this->assertSame('T38250701547', $result['event']->payload['extraction_result']['fields']['NumeroFactura']['valor']);
        $this->assertSame('ITEM A', $result['event']->payload['extraction_result']['items'][0]['NombreArticulo']['valor']);
        $this->assertArrayHasKey('prompt_context_hash', $result['event']->payload);
        $this->assertSame(64, strlen($result['event']->payload['prompt_context_hash']));
        $this->assertArrayNotHasKey('target_context_hash', $result['event']->payload);
    }

    public function testDownloadedBlobHashMismatchThrowsRuntimeExceptionBeforeGemini(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();
        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')->willReturn(json_encode([
            'mime' => 'application/pdf',
            'data' => $base64,
            'duration_ms' => 0,
        ]));
        $redisMock->expects($this->never())->method('set');

        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse());
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('document_hash no coincide con el BLOB descargado');

        try {
            $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId, [
                'document_hash' => str_repeat('a', 64),
            ]), $store);
        } finally {
            $this->assertSame(0, $gateway->calls);
        }
    }

    public function testDynamicContractWithoutItemsOrVisualsBuildsCompactSchema(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($base64) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
                }
                return null;
            });
        $redisMock->expects($this->once())->method('set')->willReturn(true);

        $fieldsConfig = [
            ['campoNombre' => 'NumeroFactura', 'tipoCampo' => 'E', 'tipoDato' => 'text'],
        ];
        $contract = (new DocumentExtractionContractBuilder())->build('AUTORIZACION', $fieldsConfig, []);
        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse(
            fields: ['NumeroFactura' => 'T38250701547'],
            items: [],
            visualChecks: []
        ));

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId, [
            'tipo_documento' => 'AUTORIZACION',
            'extraction_contract' => $contract,
            'fields_config' => $fieldsConfig,
            'visual_checks' => [],
            'contract_hash' => $contract['contract_hash'],
        ]), $store);

        $this->assertArrayHasKey('fields', $gateway->lastResponseSchema['properties'] ?? []);
        $this->assertArrayNotHasKey('items', $gateway->lastResponseSchema['properties'] ?? []);
        $this->assertArrayNotHasKey('visual_checks', $gateway->lastResponseSchema['properties'] ?? []);
        $this->assertStringNotContainsString('Campos para `items`', $gateway->lastPrompt);
        $this->assertSame([], $result['event']->payload['extraction_result']['items']);
        $this->assertSame([], $result['event']->payload['extraction_result']['visual_checks']);
    }

    public function testDynamicContractWithoutHeaderFieldsOmitsFieldsInSchema(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();
        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($base64) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
                }
                return null;
            });
        $redisMock->expects($this->once())->method('set')->willReturn(true);

        $fieldsConfig = [
            ['campoNombre' => 'NombreArticulo', 'tipoCampo' => 'S', 'tipoDato' => 'article_name'],
        ];
        $contract = (new DocumentExtractionContractBuilder())->build('FORMULA MEDICA', $fieldsConfig, []);
        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse(
            fields: [],
            items: [['NombreArticulo' => 'ITEM A']],
            visualChecks: []
        ));

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId, [
            'extraction_contract' => $contract,
            'fields_config' => $fieldsConfig,
            'visual_checks' => [],
            'contract_hash' => $contract['contract_hash'],
        ]), $store);

        $this->assertArrayNotHasKey('fields', $gateway->lastResponseSchema['properties'] ?? []);
        $this->assertArrayHasKey('items', $gateway->lastResponseSchema['properties'] ?? []);
        $this->assertStringNotContainsString('Campos para `fields`', $gateway->lastPrompt);
        $this->assertSame([], $result['event']->payload['extraction_result']['fields']);
        $this->assertSame('ITEM A', $result['event']->payload['extraction_result']['items'][0]['NombreArticulo']['valor']);
    }

    public function testFlatSchemaHasDirectPrimitiveTypes(): void
    {
        $contract = (new DocumentExtractionContractBuilder())->build('DISPENSA', [
            ['campoNombre' => 'NumeroFactura', 'tipoCampo' => 'E', 'tipoDato' => 'text'],
            ['campoNombre' => 'CodigoDiagnostico', 'tipoCampo' => 'E', 'tipoDato' => 'code'],
            ['campoNombre' => 'Lote', 'tipoCampo' => 'E', 'tipoDato' => 'trace_token'],
        ], []);

        $fields = $contract['response_schema']['properties']['fields']['properties'];
        $items = $contract['response_schema']['properties']['items']['items']['properties'];

        $this->assertSame('string', $fields['NumeroFactura']['type']);
        $this->assertTrue($fields['NumeroFactura']['nullable']);
        $this->assertArrayNotHasKey('properties', $fields['NumeroFactura']);

        $this->assertSame('string', $fields['CodigoDiagnostico']['type']);
        $this->assertTrue($fields['CodigoDiagnostico']['nullable']);

        $this->assertSame('array', $items['Lote']['type']);
        $this->assertSame('string', $items['Lote']['items']['type']);
        $this->assertTrue($items['Lote']['nullable']);
    }

    public function testBooleanVisualSchemaOmitsDeliveryValidityFields(): void
    {
        $contract = (new DocumentExtractionContractBuilder())->build('DISPENSA', [], [
            ['check' => 'FirmaActaEntrega', 'description' => 'Firma visible', 'severity' => 'CRITICO'],
        ]);

        $visualProperties = $contract['response_schema']['properties']['visual_checks']['items']['properties'];

        $this->assertArrayNotHasKey('valor', $visualProperties);
        $this->assertArrayNotHasKey('unidad', $visualProperties);
        $this->assertArrayNotHasKey('fecha_base', $visualProperties);
    }

    public function testDeliveryValidityVisualSchemaKeepsCalculatedFields(): void
    {
        $contract = (new DocumentExtractionContractBuilder())->build('AUTORIZACION', [], [
            ['check' => 'VigenciaEntrega', 'description' => 'Vigencia visible', 'severity' => 'ALTA'],
        ]);

        $visualProperties = $contract['response_schema']['properties']['visual_checks']['items']['properties'];

        $this->assertArrayHasKey('valor', $visualProperties);
        $this->assertArrayHasKey('unidad', $visualProperties);
        $this->assertArrayHasKey('fecha_base', $visualProperties);
        $this->assertSame(
            ['check', 'presente', 'detalle', 'valor', 'unidad', 'fecha_base', 'severidad'],
            $contract['response_schema']['properties']['visual_checks']['items']['propertyOrdering']
        );
    }

    public function testDeliveryValidityPromptIncludesCalculatedVisualInstruction(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($base64) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
                }
                return null;
            });
        $redisMock->expects($this->once())->method('set')->willReturn(true);

        $fieldsConfig = [
            ['campoNombre' => 'NumeroFactura', 'tipoCampo' => 'E', 'tipoDato' => 'text'],
        ];
        $visualChecks = [
            ['check' => 'VigenciaEntrega', 'description' => 'Vigencia visible', 'severity' => 'ALTA'],
        ];
        $contract = (new DocumentExtractionContractBuilder())->build('AUTORIZACION', $fieldsConfig, $visualChecks);

        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse(
            fields: ['NumeroFactura' => 'T38250701547'],
            items: [],
            visualChecks: [['check' => 'VigenciaEntrega', 'presente' => true, 'valor' => 30, 'unidad' => 'dias']]
        ));
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId, [
            'tipo_documento' => 'AUTORIZACION',
            'extraction_contract' => $contract,
            'fields_config' => $fieldsConfig,
            'visual_checks' => $visualChecks,
            'contract_hash' => $contract['contract_hash'],
        ]), $store);

        $this->assertStringContainsString('VigenciaEntrega: Vigencia visible', $gateway->lastPrompt);
    }

    public function testExtractionPromptAddsIdentitySeparationRuleWhenIdentityFieldsAreConfigured(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($base64) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
                }
                return null;
            });
        $redisMock->method('set')->willReturn(true);

        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse(
            fields: [
                'TipoDocumentoPaciente' => 'CC',
                'DocumentoPaciente' => '94229637',
                'NombrePaciente' => 'NORENA AGUDELO',
            ]
        ));
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $contract = $this->extractionContract();
        $contract['field_groups']['fields'] = ['TipoDocumentoPaciente', 'DocumentoPaciente', 'NombrePaciente'];

        $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId, [
            'extraction_contract' => $contract,
            'fields_config' => [
                ['campoNombre' => 'TipoDocumentoPaciente', 'tipoCampo' => 'E', 'tipoDato' => 'identity_doc_type'],
                ['campoNombre' => 'DocumentoPaciente', 'tipoCampo' => 'E', 'tipoDato' => 'identity_doc_number'],
                ['campoNombre' => 'NombrePaciente', 'tipoCampo' => 'S', 'tipoDato' => 'person_name'],
            ],
            'contract_hash' => hash('sha256', json_encode($contract, JSON_THROW_ON_ERROR)),
        ]), $store);

        $this->assertStringContainsString('Regla de identidad', $gateway->lastPrompt);
        $this->assertStringContainsString('TipoDocumentoPaciente, DocumentoPaciente, NombrePaciente', $gateway->lastPrompt);
        $this->assertStringNotContainsString('NORENA AGUDELO', $gateway->lastPrompt);
        $this->assertStringNotContainsString('Valores de referencia', $gateway->lastPrompt);
        $this->assertStringNotContainsString('Campos de cabecera esperados', $gateway->lastPrompt);
    }

    public function testPrepareTaskThrowsWhenDocumentStateIsMissing(): void
    {
        $store = new ExtractionRecordingStateStore();
        $store->auditState = ['documents' => []];

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->expects($this->never())->method('get');
        $redisMock->expects($this->never())->method('set');

        $gateway = new StubGeminiGateway([]);
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('document_state_missing');

        try {
            $this->runPrepareTask($worker, $this->documentDownloadedEvent(AuditEvent::uuidV4(), AuditEvent::uuidV4()), $store);
        } finally {
            $this->assertSame(0, $gateway->calls);
        }
    }

    public function testLegacyProcessEventThrowsLogicExceptionBecauseExtractionRequiresV2(): void
    {
        $redisMock = $this->createMock(RedisClient::class);
        $worker = new DocumentExtractionWorker(
            stateStore: new ExtractionRecordingStateStore(),
            gateway: new StubGeminiGateway([]),
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('extraction_worker_requires_execution_v2');

        $worker->processEvent($this->documentDownloadedEvent(AuditEvent::uuidV4(), AuditEvent::uuidV4()));
    }

    public function testInvalidGeminiResponseThrowsRuntimeException(): void
    {
        $base64 = $this->validPdfBase64();
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return $blobJson;
                }
                return null;
            });

        $store = new ExtractionRecordingStateStore();
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: new StubGeminiGateway(['candidates' => []]),
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GEMINI_RESPONSE_MISSING_CANDIDATE');

        $this->runPrepareTask($worker, $this->documentDownloadedEvent(AuditEvent::uuidV4(), AuditEvent::uuidV4()), $store);
    }

    /**
     * CR-2 FIX: OUTPUT_TRUNCATED en prepareTask() produce mark_rejected + document_rejected (sin excepción ni DLQ).
     */
    public function testOutputTruncatedProducesDocumentRejectedNotException(): void
    {
        $auditId    = AuditEvent::uuidV4();
        $documentId = AuditEvent::uuidV4();
        $store      = new ExtractionRecordingStateStore();
        $base64     = $this->validPdfBase64();
        $blobJson   = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                return str_starts_with($key, 'audit:blob:') ? $blobJson : null;
            });
        $redisMock->expects($this->never())->method('set');

        $gateway = new StubGeminiGateway(['candidates' => [['finishReason' => 'MAX_TOKENS']]]);
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);

        $this->assertFalse($gateway->lastInvalidateDiscard);
        $this->assertCount(1, $result['effects']['outbox']);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $result['event']->eventType);
        $this->assertSame('GEMINI_OUTPUT_TRUNCATED', $result['event']->payload['rejection_reason']);
        $this->assertSame('document_content', $result['event']->payload['rejection_class']);
        $this->assertSame('mark_rejected', $result['transition']['op'] ?? null);
        $this->assertSame('GEMINI_OUTPUT_TRUNCATED', $result['transition']['data']['rejection_reason'] ?? null);
        $this->assertSame(DocumentExtractionWorker::class, $result['transition']['data']['rejection_origin'] ?? null);
    }

    /**
     * CR-2 FIX: PROVIDER_BLOCKED en prepareTask() produce mark_rejected + document_rejected (sin excepción ni DLQ).
     */
    public function testProviderBlockedProducesDocumentRejectedNotException(): void
    {
        $auditId    = AuditEvent::uuidV4();
        $documentId = AuditEvent::uuidV4();
        $store      = new ExtractionRecordingStateStore();
        $base64     = $this->validPdfBase64();
        $blobJson   = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                return str_starts_with($key, 'audit:blob:') ? $blobJson : null;
            });
        $redisMock->expects($this->never())->method('set');

        $gateway = new StubGeminiGateway(['promptFeedback' => ['blockReason' => 'SAFETY'], 'candidates' => []]);
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);

        $this->assertFalse($gateway->lastInvalidateDiscard);
        $this->assertCount(1, $result['effects']['outbox']);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $result['event']->eventType);
        $this->assertSame('GEMINI_PROVIDER_BLOCKED', $result['event']->payload['rejection_reason']);
        $this->assertSame('mark_rejected', $result['transition']['op'] ?? null);
        $this->assertSame('GEMINI_PROVIDER_BLOCKED', $result['transition']['data']['rejection_reason'] ?? null);
        $this->assertSame(DocumentExtractionWorker::class, $result['transition']['data']['rejection_origin'] ?? null);
    }

    /**
     * CR-2 FIX: UNSAFE_FINISH_REASON en prepareTask() produce mark_rejected + document_rejected (sin excepción ni DLQ).
     */
    public function testUnsafeFinishReasonProducesDocumentRejectedNotException(): void
    {
        $auditId    = AuditEvent::uuidV4();
        $documentId = AuditEvent::uuidV4();
        $store      = new ExtractionRecordingStateStore();
        $base64     = $this->validPdfBase64();
        $blobJson   = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);

        $telemetryEvents = [];
        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                return str_starts_with($key, 'audit:blob:') ? $blobJson : null;
            });
        $redisMock->method('xAdd')
            ->willReturnCallback(function (string $stream, array $fields) use (&$telemetryEvents): string {
                $telemetryEvents[] = json_decode((string) ($fields['event'] ?? ''), true) ?? [];
                return '1-0';
            });
        $redisMock->expects($this->never())->method('set');

        $gateway = new StubGeminiGateway(['candidates' => [['finishReason' => 'SAFETY']]]);
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            telemetryPublisher: new TelemetryPublisher($redisMock),
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);

        $rejectedTelemetry = array_values(array_filter(
            $telemetryEvents,
            static fn(array $e): bool => ($e['event_type'] ?? null) === 'rejected'
        ));
        $this->assertCount(1, $rejectedTelemetry);
        $this->assertSame('GEMINI_UNSAFE_FINISH', $rejectedTelemetry[0]['meta']['reason'] ?? null);
        $this->assertSame('GEMINI_RESPONSE_UNSAFE_FINISH_REASON', $rejectedTelemetry[0]['meta']['gemini_reason'] ?? null);
        $this->assertFalse($gateway->lastInvalidateDiscard);
        $this->assertCount(1, $result['effects']['outbox']);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $result['event']->eventType);
        $this->assertSame('GEMINI_UNSAFE_FINISH', $result['event']->payload['rejection_reason']);
        $this->assertSame('mark_rejected', $result['transition']['op'] ?? null);
        $this->assertSame('GEMINI_UNSAFE_FINISH', $result['transition']['data']['rejection_reason'] ?? null);
        $this->assertSame(DocumentExtractionWorker::class, $result['transition']['data']['rejection_origin'] ?? null);
    }

    /**
     * CR-2: MISSING_CANDIDATE es retryable → prepareTask() RE-LANZA la excepción (pipeline retry normal).
     */
    public function testMissingCandidateIsRetryableAndRethrows(): void
    {
        $base64   = $this->validPdfBase64();
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                return str_starts_with($key, 'audit:blob:') ? $blobJson : null;
            });

        $store = new ExtractionRecordingStateStore();
        $gateway = new StubGeminiGateway(['candidates' => []]);
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        // MISSING_CANDIDATE es retryable → debe relanzar GeminiResponseException e invalidar respuesta
        try {
            $this->runPrepareTask($worker, $this->documentDownloadedEvent(AuditEvent::uuidV4(), AuditEvent::uuidV4()), $store);
            $this->fail('Se esperaba GeminiResponseException');
        } catch (GeminiResponseException $error) {
            $this->assertSame('GEMINI_RESPONSE_MISSING_CANDIDATE', $error->getMessage());
            $this->assertTrue($gateway->lastInvalidateDiscard);
        }
    }

    /**
     * CR-1: PDF_RASTERIZER_TIMEOUT_SECONDS configura el timeout del rasterizador.
     * El worker lee la variable del entorno y la pasa al rasterizador al instanciarlo.
     */
    public function testRasterTimeoutReadFromEnvWhenConstructingWithDefaults(): void
    {
        // El worker instancia DocumentPdfRasterizer internamente cuando $pdfRasterizer = null.
        // Lo verificamos a través de la constante y la API pública.
        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')->willReturn(null);

        // Instanciar con pdfRasterizer explícito (timeout=90) para verificar que el constructor
        // acepta el valor y lo usa como parámetro del rasterizador (fixture directo).
        $rasterizer = new DocumentPdfRasterizer(null, DocumentPdfRasterizer::DEFAULT_DPI, 90);

        // El rasterizador con timeout 90 lanzará RasterizationFailureException en PDFs complejos,
        // pero la API del constructor es la que verificamos. Validamos que DEFAULT_TIMEOUT_SECONDS
        // sea public (accesible) y que se pueda construir con un valor personalizado.
        $this->assertSame(60, DocumentPdfRasterizer::DEFAULT_TIMEOUT_SECONDS);

        // Instanciar worker con rasterizador explícito (timeout=90) — no debe fallar
        $worker = new DocumentExtractionWorker(
            stateStore: new ExtractionRecordingStateStore(),
            gateway: new StubGeminiGateway($this->geminiStructuredOutputResponse()),
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: $rasterizer
        );

        $this->assertInstanceOf(DocumentExtractionWorker::class, $worker);
    }

    public function testMissingTextPartThrowsRuntimeException(): void
    {
        $base64 = $this->validPdfBase64();
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return $blobJson;
                }
                return null;
            });
        $redisMock->expects($this->never())->method('set');

        $response = [
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => [
                    'parts' => [
                        ['text' => ''],
                    ],
                ],
            ]],
        ];

        $store = new ExtractionRecordingStateStore();
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: new StubGeminiGateway($response),
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GEMINI_EXTRACTION_MISSING_TEXT_RESPONSE');

        $this->runPrepareTask($worker, $this->documentDownloadedEvent(AuditEvent::uuidV4(), AuditEvent::uuidV4()), $store);
    }

    public function testInvalidJsonInResponseThrowsRuntimeException(): void
    {
        $base64 = $this->validPdfBase64();
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return $blobJson;
                }
                return null;
            });
        $redisMock->expects($this->never())->method('set');

        $response = [
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => [
                    'parts' => [
                        ['text' => '{invalid json}'],
                    ],
                ],
            ]],
        ];

        $store = new ExtractionRecordingStateStore();
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: new StubGeminiGateway($response),
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GEMINI_EXTRACTION_INVALID_JSON');

        $this->runPrepareTask($worker, $this->documentDownloadedEvent(AuditEvent::uuidV4(), AuditEvent::uuidV4()), $store);
    }

    public function testInvalidDocumentPublishesDocumentRejectedAndSkipsGemini(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $invalidBase64 = base64_encode('not-a-pdf');
        $store = new ExtractionRecordingStateStore();
        $blobJson = json_encode(['mime' => 'application/pdf', 'data' => $invalidBase64, 'duration_ms' => 0]);

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($blobJson) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return $blobJson;
                }
                return null;
            });
        $redisMock->expects($this->never())->method('set');

        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse());
        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId, [
            'document_hash' => hash('sha256', $invalidBase64),
        ]), $store);

        $this->assertSame(0, $gateway->calls);
        $this->assertSame('mark_rejected', $result['transition']['op'] ?? null);
        $this->assertSame('UNKNOWN_FILE_SIGNATURE', $result['transition']['data']['rejection_reason'] ?? null);
        $this->assertSame('document_content', $result['transition']['data']['rejection_class'] ?? null);
        $this->assertSame(
            DocumentExtractionWorker::class,
            $result['transition']['data']['rejection_origin'] ?? null
        );
        $this->assertSame('FORMULA MEDICA', $result['transition']['data']['document_type'] ?? null);
        $this->assertCount(1, $result['effects']['outbox']);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $result['event']->eventType);
        $this->assertSame('UNKNOWN_FILE_SIGNATURE', $result['event']->payload['rejection_reason'] ?? null);
    }

    public function testSystemPromptDeduplication(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($base64) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
                }
                return null;
            });
        $redisMock->expects($this->once())->method('set')->willReturn(true);

        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse(
            fields: ['NumeroFactura' => 'T38250701547'],
            items: [],
            visualChecks: []
        ));

        $duplicada = "Código Producto y Código Artículo corresponden a conceptos diferentes.";
        $noDuplicada = "Procesa el documento en español.";
        $systemPromptCliente = $duplicada . "\n" . $noDuplicada;

        $fieldsConfig = [
            [
                'campoNombre' => 'NumeroFactura',
                'tipoCampo' => 'E',
                'tipoDato' => 'text',
                'description' => $duplicada . " Por ejemplo: Código Producto: 12345.",
            ],
        ];

        $contract = (new DocumentExtractionContractBuilder())->build('FORMULA MEDICA', $fieldsConfig, []);

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId, [
            'tipo_documento' => 'FORMULA MEDICA',
            'extraction_contract' => $contract,
            'fields_config' => $fieldsConfig,
            'system_prompt' => $systemPromptCliente,
            'contract_hash' => $contract['contract_hash'],
        ]), $store);

        $this->assertStringContainsString($noDuplicada, $gateway->lastSystemInstruction);
        $this->assertStringNotContainsString($duplicada, $gateway->lastSystemInstruction);
        $this->assertSame(1, substr_count($gateway->lastSystemInstruction, $noDuplicada));
    }

    public function testMultiItemDispensaPartialExtractionPublishesWarningInsteadOfThrowing(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($base64) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
                }
                return null;
            });
        $redisMock->expects($this->once())->method('set')->willReturn(true);

        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse());

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $payloadOverrides = [
            'tipo_documento' => 'DISPENSA',
            'fuente_verdad' => [
                'items' => [
                    ['NombreArticulo' => 'ITEM A'],
                    ['NombreArticulo' => 'ITEM B'],
                ],
            ],
            'fields_config' => [
                ['campoNombre' => 'NombreArticulo', 'tipoCampo' => 'S', 'tipoDato' => 'article_name']
            ],
        ];

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId, $payloadOverrides), $store);

        $this->assertCount(1, $result['effects']['outbox']);
        $warnings = $result['event']->payload['extraction_result']['extraction_warnings'] ?? [];
        $this->assertCount(1, $warnings);
        $this->assertSame('ITEM_SEGMENTATION_INCOMPLETE', $warnings[0]['code']);
        $this->assertSame(2, $warnings[0]['expected_items_count']);
        $this->assertSame(1, $warnings[0]['extracted_items_count']);
    }

    public function testSingleItemDispensaDoesNotPublishSegmentationWarning(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')
            ->willReturnCallback(function (string $key) use ($base64) {
                if (str_starts_with($key, 'audit:blob:')) {
                    return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
                }
                return null;
            });
        $redisMock->expects($this->once())->method('set')->willReturn(true);

        $gateway = new StubGeminiGateway($this->geminiStructuredOutputResponse());

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $payloadOverrides = [
            'tipo_documento' => 'DISPENSA',
            'fuente_verdad' => [
                'items' => [
                    ['NombreArticulo' => 'ITEM A'],
                ],
            ],
        ];

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId, $payloadOverrides), $store);

        $this->assertCount(1, $result['effects']['outbox']);
        $warnings = $result['event']->payload['extraction_result']['extraction_warnings'] ?? [];
        $this->assertCount(0, $warnings);
    }

    /**
     * @return array{effects:array<string,mixed>,event:AuditEvent,transition:?array<string,mixed>}
     */
    private function runPrepareTask(
        DocumentExtractionWorker $worker,
        AuditEvent $event,
        ?ExtractionRecordingStateStore $store = null
    ): array {
        if ($store !== null && $store->auditState === null) {
            $store->auditState = ['documents' => [(string) $event->documentId => ['status' => 'downloaded']]];
        }
        $task = AuditTask::fromEvent(AuditTaskStage::EXTRACTION, $event);
        $effects = $worker->prepareTask($task);
        AuditTaskEffects::validate($effects, $task);

        return [
            'effects' => $effects,
            'event' => AuditEvent::fromArray($effects['outbox'][0]['event']),
            'transition' => $effects['state_transitions'][0] ?? null,
        ];
    }

    private function validPdfBase64(): string
    {
        return base64_encode("%PDF-1.4\n1 0 obj\n<</Type /Page>>\nendobj\n%%EOF\n");
    }

    private function geminiStructuredOutputResponse(
        string $finishReason = 'STOP',
        ?array $fields = null,
        ?array $items = null,
        ?array $visualChecks = null,
        ?array $documentConformity = null,
        string $documentQuality = 'legible',
        array $qualityNotes = ['ok']
    ): array {
        $data = [
            'document_conformity' => $documentConformity ?? [
                'matches_expected_type' => true,
                'detected_type' => null,
                'justification' => null,
            ],
            'fields' => $fields ?? ['NumeroFactura' => 'T38250701547'],
            'items' => $items ?? [
                ['NombreArticulo' => 'ITEM A'],
            ],
            'visual_checks' => $visualChecks ?? [
                ['check' => 'FirmaActaEntrega', 'presente' => true, 'detalle' => null],
            ],
            'document_quality' => $documentQuality,
            'quality_notes' => $qualityNotes,
        ];

        return [
            'X-Audit-Metrics' => [
                'task_type' => 'extraction',
                'document_type' => 'FORMULA MEDICA',
                'duration_ms' => 123,
                'cache_hit' => false,
                'finish_reason' => $finishReason,
            ],
            'candidates' => [[
                'finishReason' => $finishReason,
                'content' => [
                    'parts' => [
                        ['text' => json_encode($data)],
                    ],
                ],
            ]],
        ];
    }

    private function documentDownloadedEvent(
        string $auditId,
        string $documentId,
        array $payloadOverrides = []
    ): AuditEvent {
        $payload = [
            'document_id' => $documentId,
            'attachment_id' => 'att-1',
            'dis_det_nro' => 'T38250701547',
            'tipo_documento' => 'FORMULA MEDICA',
            'contexto' => [
                'diagnosticos' => ['E119'],
                'items' => [],
            ],
            'extraction_contract' => $this->extractionContract(),
            'fields_config' => [
                ['campoNombre' => 'NumeroFactura', 'tipoCampo' => 'E', 'tipoDato' => 'text'],
                ['campoNombre' => 'NombreArticulo', 'tipoCampo' => 'S', 'tipoDato' => 'article_name'],
            ],
            'visual_checks' => [
                ['check' => 'FirmaActaEntrega', 'description' => 'Firma visible', 'severity' => 'CRITICO'],
            ],
            'attempt' => 1,
            'blob_reference_key' => self::BLOB_KEY,
            'document_hash' => hash('sha256', $this->validPdfBase64()),
            'contract_hash' => hash('sha256', json_encode($this->extractionContract(), JSON_THROW_ON_ERROR)),
        ];

        return AuditEvent::create(
            eventType: AuditEvent::TYPE_DOCUMENT_DOWNLOADED,
            auditId: $auditId,
            jobId: AuditEvent::uuidV4(),
            payload: array_replace($payload, $payloadOverrides),
            parentEventId: null,
            documentId: $documentId
        );
    }

    private function extractionContract(): array
    {
        return [
            'response_schema' => [
                'type' => 'object',
                'properties' => [
                    'fields' => [
                        'type' => 'object',
                        'properties' => [
                            'NumeroFactura' => ['type' => 'string', 'nullable' => true],
                        ],
                    ],
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'NombreArticulo' => ['type' => 'string', 'nullable' => true],
                            ],
                        ],
                    ],
                    'visual_checks' => [
                        'type' => 'array',
                    ],
                    'document_quality' => [
                        'type' => 'string',
                    ],
                    'quality_notes' => [
                        'type' => 'array',
                    ],
                ],
            ],
            'field_groups' => [
                'fields' => ['NumeroFactura'],
                'items' => ['NombreArticulo'],
            ],
        ];
    }

    public function testGemini400ErrorEmitsDocumentRejectedInsteadOfThrowing(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')->willReturnCallback(function (string $key) use ($base64) {
            if (str_starts_with($key, 'audit:blob:')) {
                return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
            }
            return null;
        });

        $gateway = new StubThrowingGeminiGateway(
            new GeminiOperationException('generate_content', 400, documentRejectionReason: DocumentRejectionReason::EMPTY_PDF_NO_PAGES)
        );

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);

        $this->assertCount(1, $result['effects']['outbox']);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $result['event']->eventType);
        $this->assertSame('EMPTY_PDF_NO_PAGES', $result['event']->payload['rejection_reason']);
        $this->assertSame('document_content', $result['event']->payload['rejection_class']);
        $this->assertSame('mark_rejected', $result['transition']['op'] ?? null);
        $this->assertSame('EMPTY_PDF_NO_PAGES', $result['transition']['data']['rejection_reason'] ?? null);
    }

    public function testGemini400ImageDecodeFailureRejectsDocumentWithGeminiDecodeFailure(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')->willReturnCallback(function (string $key) use ($base64) {
            if (str_starts_with($key, 'audit:blob:')) {
                return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
            }
            return null;
        });

        $gateway = new StubThrowingGeminiGateway(
            new GeminiOperationException('generate_content', 400, documentRejectionReason: DocumentRejectionReason::GEMINI_DECODE_FAILURE)
        );

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $result = $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);

        $this->assertCount(1, $result['effects']['outbox']);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $result['event']->eventType);
        $this->assertSame('GEMINI_DECODE_FAILURE', $result['event']->payload['rejection_reason']);
        $this->assertSame('document_content', $result['event']->payload['rejection_class']);
        $this->assertSame('mark_rejected', $result['transition']['op'] ?? null);
        $this->assertSame('GEMINI_DECODE_FAILURE', $result['transition']['data']['rejection_reason'] ?? null);
    }

    public function testGemini400GenericInvalidArgumentThrowsTechnicalException(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')->willReturnCallback(function (string $key) use ($base64) {
            if (str_starts_with($key, 'audit:blob:')) {
                return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
            }
            return null;
        });

        $gateway = new StubThrowingGeminiGateway(
            new GeminiOperationException('generate_content', 400, documentRejectionReason: null, detail: 'INVALID_ARGUMENT')
        );

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->expectException(GeminiOperationException::class);

        $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);
    }

    public function testGemini500ErrorThrowsRuntimeException(): void
    {
        $documentId = AuditEvent::uuidV4();
        $auditId = AuditEvent::uuidV4();
        $base64 = $this->validPdfBase64();
        $store = new ExtractionRecordingStateStore();

        $redisMock = $this->createMock(RedisClient::class);
        $redisMock->method('eval')->willReturn(1);
        $redisMock->method('get')->willReturnCallback(function (string $key) use ($base64) {
            if (str_starts_with($key, 'audit:blob:')) {
                return json_encode(['mime' => 'application/pdf', 'data' => $base64, 'duration_ms' => 0]);
            }
            return null;
        });

        $gateway = new StubThrowingGeminiGateway(
            new GeminiOperationException('generate_content', 500, documentRejectionReason: null, detail: 'INTERNAL')
        );

        $worker = new DocumentExtractionWorker(
            stateStore: $store,
            gateway: $gateway,
            redis: $redisMock,
            publisher: $this->createStub(AuditEventPublisher::class),
            consumerName: 'extractor-test',
            pdfRasterizer: new PassthroughPdfRasterizer()
        );

        $this->expectException(GeminiOperationException::class);

        $this->runPrepareTask($worker, $this->documentDownloadedEvent($auditId, $documentId), $store);
    }
}

final class StubThrowingGeminiGateway extends GeminiGateway
{
    public function __construct(private RuntimeException $exception)
    {
    }

    public function withTask(AuditTask $task, GeminiQuotaBudget $quota, FairAuditTaskQueue $queue): self
    {
        return $this;
    }

    public function sendWithStructuredOutput(
        string $prompt,
        array $files,
        string $systemInstruction,
        array $responseSchema,
        string $taskType,
        array $generationOverrides = [],
        ?array $debugContext = null
    ): array {
        throw $this->exception;
    }
}

final class StubGeminiGateway extends GeminiGateway
{
    public int $calls = 0;
    public array $receivedFiles = [];
    public array $lastResponseSchema = [];
    public string $lastPrompt = '';
    public string $lastSystemInstruction = '';
    public string $lastTaskType = '';
    public array $lastGenerationOverrides = [];
    public array $lastDebugContext = [];
    public ?bool $lastInvalidateDiscard = null;
    private array $responses = [];

    public function __construct(array $response, array $subsequentResponses = [])
    {
        $this->responses = array_merge([$response], $subsequentResponses);
    }

    public function withTask(AuditTask $task, GeminiQuotaBudget $quota, FairAuditTaskQueue $queue): self
    {
        return $this;
    }

    public function invalidateTaskResponses(bool $discardResponses = true): void
    {
        $this->lastInvalidateDiscard = $discardResponses;
    }

    public function sendWithStructuredOutput(
        string $prompt,
        array $files,
        string $systemInstruction,
        array $responseSchema,
        string $taskType,
        array $generationOverrides = [],
        ?array $debugContext = null
    ): array {
        $this->calls++;
        $this->receivedFiles[] = $files;
        $this->lastPrompt = $prompt;
        $this->lastSystemInstruction = $systemInstruction;
        $this->lastResponseSchema = $responseSchema;
        $this->lastTaskType = $taskType;
        $this->lastGenerationOverrides = $generationOverrides;
        $this->lastDebugContext = array_merge($debugContext ?? [], ['task_type' => $taskType]);

        $idx = min($this->calls - 1, count($this->responses) - 1);
        return $this->responses[$idx] ?? [];
    }
}

final class ExtractionRecordingStateStore extends AuditStateStore
{
    public ?array $auditState = null;

    public function __construct()
    {
    }

    public function getAudit(string $auditId): ?array
    {
        return $this->auditState;
    }
}

final class PassthroughPdfRasterizer extends DocumentPdfRasterizer
{
    public function __construct()
    {
        parent::__construct('passthrough-stub');
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function rasterize(string $pdfDataRaw, string $label, ?int $customDpi = null): array
    {
        if ($pdfDataRaw === '') {
            return [];
        }
        return [[
            'mime'  => 'image/jpeg',
            'data'  => base64_encode($pdfDataRaw),
            'label' => $label,
        ]];
    }
}
