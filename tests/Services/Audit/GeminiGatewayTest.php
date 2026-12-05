<?php

declare(strict_types=1);

namespace Tests\Services\Audit;

use App\Services\Audit\GeminiConfig;
use App\Services\Audit\GeminiGateway;
use App\Services\Audit\GeminiOperationException;
use App\Services\Audit\ResponseIADiskStore;
use Core\RedisClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GeminiGatewayTest extends TestCase
{
    public function testSendWithStructuredOutputPayloadAndHeaders(): void
    {
        $container = [];
        $history = Middleware::history($container);

        $mock = new MockHandler([
            new Response(200, ['content-type' => 'application/json'], (string) json_encode([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [['text' => '{"fields":{"NombrePaciente":"JUAN"}}']],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 100,
                    'candidatesTokenCount' => 50,
                    'totalTokenCount' => 150,
                ],
            ])),
        ]);

        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push($history);
        $client = new Client(['handler' => $handlerStack]);

        $gateway = new GeminiGateway(
            $client,
            'secret-test-api-key',
            new GeminiConfig(model: 'gemini-3.8-flash', mediaResolution: 'MEDIA_RESOLUTION_MEDIUM')
        );

        $schema = [
            'type' => 'object',
            'properties' => [
                'fields' => [
                    'type' => 'object',
                    'properties' => [
                        'NombrePaciente' => ['type' => 'string', 'nullable' => true],
                    ],
                    'required' => ['NombrePaciente'],
                ],
            ],
            'required' => ['fields'],
        ];

        $response = $gateway->sendWithStructuredOutput(
            prompt: 'Extrae los datos',
            files: [['mime' => 'image/png', 'data' => base64_encode('fake-png'), 'label' => 'DOC1']],
            systemInstruction: 'Eres un extractor',
            responseSchema: $schema,
            taskType: GeminiGateway::TASK_EXTRACTION
        );

        $this->assertArrayHasKey('candidates', $response);
        $this->assertArrayHasKey('X-Audit-Metrics', $response);
        $this->assertSame(1, count($container));

        /** @var Request $request */
        $request = $container[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent', (string) $request->getUri());
        $this->assertSame('secret-test-api-key', $request->getHeaderLine('x-goog-api-key'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));

        $body = json_decode((string) $request->getBody(), true);
        $this->assertArrayNotHasKey('tools', $body);
        $this->assertArrayNotHasKey('toolConfig', $body);
        $this->assertSame('application/json', $body['generationConfig']['responseMimeType']);
        $this->assertSame($schema, $body['generationConfig']['responseSchema']);
        $this->assertSame('MEDIA_RESOLUTION_MEDIUM', $body['generationConfig']['mediaResolution']);
    }

    public function testSendWithStructuredOutputHttp400ThrowsRuntimeException(): void
    {
        $mock = new MockHandler([
            new Response(400, ['content-type' => 'application/json'], (string) json_encode([
                'error' => [
                    'code' => 400,
                    'message' => 'Invalid generationConfig.responseSchema property',
                    'status' => 'INVALID_ARGUMENT',
                ],
            ])),
        ]);

        $handlerStack = HandlerStack::create($mock);
        $client = new Client(['handler' => $handlerStack]);

        $gateway = new GeminiGateway(
            $client,
            'secret-test-api-key',
            new GeminiConfig(model: 'gemini-3.8-flash')
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('Invalid generationConfig.responseSchema property');

        $gateway->sendWithStructuredOutput(
            prompt: 'Extrae',
            files: [['mime' => 'application/pdf', 'data' => base64_encode('fake-pdf'), 'label' => 'DOC']],
            systemInstruction: 'Sys',
            responseSchema: ['type' => 'object'],
            taskType: GeminiGateway::TASK_EXTRACTION
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Core\Env::clearCache();
    }

    protected function tearDown(): void
    {
        \Core\Env::clearCache();
        parent::tearDown();
    }

    public function testCircuitBreakerKeySegregationByLane(): void
    {
        \Core\Env::set('CB_GEMINI_THRESHOLD', '1');

        try {
            $redisState = [];
            $redis = $this->createMock(\Core\RedisClient::class);
            $redis->method('isAvailable')->willReturn(true);
            $redis->method('get')->willReturnCallback(function (string $key) use (&$redisState) {
                return $redisState[$key] ?? null;
            });
            $redis->method('set')->willReturnCallback(function (string $key, mixed $val) use (&$redisState) {
                $redisState[$key] = $val;
                return true;
            });
            $redis->method('incr')->willReturnCallback(function (string $key) use (&$redisState) {
                $redisState[$key] = ($redisState[$key] ?? 0) + 1;
                return $redisState[$key];
            });
            $redis->method('ttl')->willReturn(60);

            // Mock Guzzle que falla con 403 (no retryable para evitar usleeps en tests)
            $mockFailures = new MockHandler([
                new Response(403, [], 'Forbidden'),
            ]);
            $clientFailures = new Client(['handler' => HandlerStack::create($mockFailures)]);

            $batchGateway = new GeminiGateway(
                $clientFailures,
                'batch-key',
                new GeminiConfig(model: 'gemini-3.8-flash'),
                cbRedis: $redis,
                lane: 'batch'
            );

            $this->assertSame('batch', $batchGateway->getLane());

            // Intentar llamada que fallará inmediatamente y abrirá el CB con threshold=1
            try {
                $batchGateway->sendWithStructuredOutput(
                    prompt: 'test',
                    files: [['mime' => 'application/pdf', 'data' => base64_encode('pdf'), 'label' => 'D']],
                    systemInstruction: 'sys',
                    responseSchema: ['type' => 'object'],
                    taskType: GeminiGateway::TASK_EXTRACTION
                );
            } catch (\Throwable) {
                // Se esperaba el fallo
            }

            // El Circuit Breaker de BATCH debe estar abierto
            $this->assertSame('open', $redisState['cb:gemini:batch:state'] ?? null);
            // El Circuit Breaker de PRIORITY NO debe estar abierto
            $this->assertArrayNotHasKey('cb:gemini:priority:state', $redisState);

            // Ahora intentamos con una llamada VIP (priority) con un mock exitoso
            $mockSuccess = new MockHandler([
                new Response(200, ['content-type' => 'application/json'], (string) json_encode([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [['text' => '{"fields":{}}']]],
                    ]],
                ])),
            ]);
            $priorityGateway = new GeminiGateway(
                new Client(['handler' => HandlerStack::create($mockSuccess)]),
                'priority-key',
                new GeminiConfig(model: 'gemini-3.8-flash'),
                cbRedis: $redis,
                lane: 'priority'
            );

            $this->assertSame('priority', $priorityGateway->getLane());

            // La llamada de priority NO es bloqueada por el CB de batch y se completa con éxito
            $response = $priorityGateway->sendWithStructuredOutput(
                prompt: 'test priority',
                files: [['mime' => 'application/pdf', 'data' => base64_encode('pdf'), 'label' => 'D']],
                systemInstruction: 'sys',
                responseSchema: ['type' => 'object'],
                taskType: GeminiGateway::TASK_EXTRACTION
            );

            $this->assertArrayHasKey('candidates', $response);

            // Por el contrario, una nueva llamada con el batchGateway debe fallar INMEDIATAMENTE por CB abierto (503)
            $this->expectException(RuntimeException::class);
            $this->expectExceptionCode(503);
            $this->expectExceptionMessageMatches('/Circuit Breaker abierto \[carril: batch\]/');

            $batchGateway->sendWithStructuredOutput(
                prompt: 'test after cb open',
                files: [['mime' => 'application/pdf', 'data' => base64_encode('pdf'), 'label' => 'D']],
                systemInstruction: 'sys',
                responseSchema: ['type' => 'object'],
                taskType: GeminiGateway::TASK_EXTRACTION
            );
        } finally {
            \Core\Env::set('CB_GEMINI_THRESHOLD', null);
        }
    }

    public function testSendSingleAttemptPersistsSnapshotInDevelopment(): void
    {
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gemini-gateway-test-' . bin2hex(random_bytes(4));
        \Core\Env::set('APP_ENV', 'development');
        \Core\Env::set('AUDIT_RESPONSE_IA_ENABLED', '1');

        try {
            $mockHandler = new MockHandler([
                new Response(200, ['content-type' => 'application/json'], (string) json_encode([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [['text' => '{"ok":true}']]],
                    ]],
                ])),
            ]);
            $client = new Client(['handler' => HandlerStack::create($mockHandler)]);

            $gateway = new GeminiGateway(
                $client,
                'test-key',
                new GeminiConfig(model: 'gemini-3.8-flash'),
                diskStore: new ResponseIADiskStore($tempDir)
            );

            $now = (int) floor(microtime(true) * 1000);
            $hash = 'fake-body-hash';
            $result = $gateway->sendSingleAttempt(
                ['contents' => []],
                [
                    'audit_id' => 'AUD-TEST-SNAPSHOT',
                    'operation' => 'generate_content',
                    'deadline_ms' => $now + 5000,
                    'body_hash' => $hash,
                    'grant' => [
                        'status' => 'GRANTED',
                        'request_id' => 'req-1',
                        'attempt_id' => 'att-1',
                        'body_hash' => $hash,
                        'expires_at_ms' => $now + 5000,
                    ],
                ]
            );

            $this->assertArrayHasKey('candidates', $result);

            $files = glob($tempDir . DIRECTORY_SEPARATOR . '*.json');
            $this->assertNotEmpty($files);
            $content = json_decode((string) file_get_contents($files[0]), true);
            $this->assertSame('AUD-TEST-SNAPSHOT', $content['meta']['dis_det_nro']);
            $this->assertSame('success', $content['meta']['status']);
        } finally {
            \Core\Env::set('APP_ENV', null);
            \Core\Env::set('AUDIT_RESPONSE_IA_ENABLED', null);
            if (is_dir($tempDir)) {
                array_map('unlink', glob($tempDir . DIRECTORY_SEPARATOR . '*') ?: []);
                @rmdir($tempDir);
            }
        }
    }

    #[DataProvider('singleOperations')]
    public function testOpenCircuitDoesNotBlockSingleOperationInV2DurableRoute(string $method, string $operation): void
    {
        // Arrange:
        $redis = $this->createMock(RedisClient::class);
        $redis->method('isAvailable')->willReturn(true);
        // La ruta durable v2 no debe consultar el estado del Circuit Breaker ni mutar fallos en Redis:
        $redis->expects($this->never())->method('get');
        $redis->expects($this->never())->method('incr');

        $bodyResponse = '{"candidates":[{"content":{"parts":[{"text":"{}"}]}}],"totalTokens":10}';
        $handler = new MockHandler([new Response(200, [], $bodyResponse)]);
        $gateway = $this->singleOperationGateway($handler, $redis);

        // Act:
        $result = $gateway->$method(['contents' => []], $this->singleOperationContext($operation));

        // Assert:
        self::assertIsArray($result);
        self::assertCount(0, $handler);
    }

    #[DataProvider('singleOperationHttpErrors')]
    public function testSingleOperationPropagatesHttpErrorsWithoutTouchingCircuitBreaker(
        string $method,
        string $operation,
        int $httpCode
    ): void {
        // Arrange:
        $redis = $this->createMock(RedisClient::class);
        $redis->method('isAvailable')->willReturn(true);
        // La ruta durable v2 no debe consultar ni incrementar contadores de Circuit Breaker ante fallos del proveedor:
        $redis->expects($this->never())->method('get');
        $redis->expects($this->never())->method('incr');
        $handler = new MockHandler([new Response($httpCode, ['Retry-After' => '1'], '{"error":{"status":"UNAVAILABLE","message":"test"}}')]);
        $gateway = $this->singleOperationGateway($handler, $redis);

        // Act:
        try {
            $gateway->$method(['contents' => []], $this->singleOperationContext($operation));
            self::fail('La respuesta HTTP fallida debe propagarse');
        } catch (GeminiOperationException $error) {
            // Assert:
            self::assertSame($httpCode, $error->httpCode);
            self::assertSame($operation, $error->operation);
            self::assertSame(1000, $error->retryAfterMs);
            self::assertFalse($error->unknownResult);
            self::assertSame('UNAVAILABLE', $error->detail);
            $ctx = $error->context();
            self::assertSame($operation, $ctx['operation']);
            self::assertSame($httpCode, $ctx['http_status']);
            self::assertFalse($ctx['unknown_result']);
            self::assertSame('UNAVAILABLE', $ctx['detail']);
            self::assertSame(1000, $ctx['retry_after_ms']);
            self::assertArrayHasKey('duration_ms', $ctx);
            self::assertArrayNotHasKey('message', $ctx);
            self::assertCount(0, $handler);
        }
    }

    #[DataProvider('singleOperations')]
    public function testSingleOperationPropagatesNetworkFailureWithoutTouchingCircuitBreaker(string $method, string $operation): void
    {
        // Arrange:
        $redis = $this->createMock(RedisClient::class);
        $redis->method('isAvailable')->willReturn(true);
        // La ruta durable v2 no debe consultar ni incrementar contadores de Circuit Breaker ante fallos de red:
        $redis->expects($this->never())->method('get');
        $redis->expects($this->never())->method('incr');
        $handler = new MockHandler([new ConnectException(
            'cURL error 28: Operation timed out after 10000 ms for https://generativelanguage.googleapis.com/secret',
            new Request('POST', 'https://example.test')
        )]);
        $gateway = $this->singleOperationGateway($handler, $redis);

        // Act:
        try {
            $gateway->$method(['contents' => []], $this->singleOperationContext($operation));
            self::fail('El error de red debe propagarse');
        } catch (GeminiOperationException $error) {
            // Assert:
            self::assertSame(0, $error->httpCode);
            self::assertSame($operation, $error->operation);
            self::assertTrue($error->unknownResult);
            self::assertSame('curl_28', $error->detail);
            $ctx = $error->context();
            self::assertSame(0, $ctx['http_status']);
            self::assertTrue($ctx['unknown_result']);
            self::assertSame('curl_28', $ctx['detail']);
            self::assertStringNotContainsString('https://', (string) json_encode($ctx));
            self::assertCount(0, $handler);
        }
    }

    public function testSingleOperationDiscardsUnsafeDetailAndClassifiesInvalidResponses(): void
    {
        $redis = $this->createMock(RedisClient::class);
        $redis->method('isAvailable')->willReturn(true);

        $cases = [
            [new Response(500, [], '{"error":{"status":"unsafe free text with PII 123","message":"secret"}}'), null],
            [new Response(200, [], 'not-json'), 'invalid_json_response'],
            [new Response(200, [], '"scalar"'), 'response_not_array'],
        ];

        foreach ($cases as [$response, $expectedDetail]) {
            try {
                $this->singleOperationGateway(new MockHandler([$response]), $redis)
                    ->sendSingleAttempt(['contents' => []], $this->singleOperationContext('generate_content'));
                self::fail('Debe propagar GeminiOperationException');
            } catch (GeminiOperationException $error) {
                self::assertSame($expectedDetail, $error->context()['detail'] ?? null);
            }
        }
    }

    public function testCountInputTokensCapsTimeoutAtSixtySecondsWithinDeadline(): void
    {
        $redis = $this->createMock(RedisClient::class);
        $redis->method('isAvailable')->willReturn(true);

        $container = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"totalTokens":10}')]));
        $stack->push(Middleware::history($container));
        $gateway = new GeminiGateway(new Client(['handler' => $stack]), 'test-key', new GeminiConfig(model: 'test-model'), cbRedis: $redis);

        $gateway->countInputTokens(['contents' => []], $this->singleOperationContext('count_tokens'));

        self::assertSame(60, $container[0]['options']['timeout'] ?? null);
    }

    public static function singleOperations(): iterable
    {
        yield 'generación' => ['sendSingleAttempt', 'generate_content'];
        yield 'conteo' => ['countInputTokens', 'count_tokens'];
    }

    public static function singleOperationHttpErrors(): iterable
    {
        foreach (self::singleOperations() as $name => [$method, $operation]) {
            foreach ([400, 429, 503] as $code) {
                yield "{$name}: HTTP {$code}" => [$method, $operation, $code];
            }
        }
    }

    private function singleOperationGateway(MockHandler $handler, RedisClient $redis): GeminiGateway
    {
        return new GeminiGateway(
            new Client(['handler' => HandlerStack::create($handler)]),
            'test-key',
            new GeminiConfig(model: 'test-model'),
            cbRedis: $redis,
            lane: 'priority'
        );
    }

    /** Contexto sin identidad de auditoría: estas pruebas no deben crear snapshots. */
    private function singleOperationContext(string $operation): array
    {
        return [
            'operation' => $operation,
            'deadline_ms' => PHP_INT_MAX,
            'body_hash' => 'body-hash',
            'grant' => [
                'status' => 'GRANTED',
                'request_id' => 'request-id',
                'attempt_id' => 'attempt-id',
                'body_hash' => 'body-hash',
                'expires_at_ms' => PHP_INT_MAX,
            ],
        ];
    }

    public function testFactoryResolvesDedicatedApiKeyAndLane(): void
    {
        \Core\Env::set('GEMINI_API_KEY', 'key-common');
        \Core\Env::set('GEMINI_API_KEY_PRIORITY', 'key-vip');
        \Core\Env::set('GEMINI_API_KEY_BATCH', 'key-batch');

        try {
            $priority = GeminiGateway::create('priority');
            $this->assertSame('priority', $priority->getLane());

            $batch = GeminiGateway::create('batch');
            $this->assertSame('batch', $batch->getLane());

            $all = GeminiGateway::create('all');
            $this->assertSame('all', $all->getLane());
        } finally {
            \Core\Env::set('GEMINI_API_KEY', null);
            \Core\Env::set('GEMINI_API_KEY_PRIORITY', null);
            \Core\Env::set('GEMINI_API_KEY_BATCH', null);
        }
    }
}
