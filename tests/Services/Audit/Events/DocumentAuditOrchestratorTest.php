<?php

declare(strict_types=1);

namespace Tests\Services\Audit\Pipeline;

use App\Services\Audit\Pipeline\AuditDataService;
use App\Services\Audit\Pipeline\AuditEvent;
use App\Services\Audit\Pipeline\AuditEventPublisher;
use App\Services\Audit\Pipeline\AuditStateStore;
use App\Services\Audit\Pipeline\DocumentAuditOrchestrator;
use App\Services\Audit\Pipeline\DocumentExtractionContractBuilder;
use App\Services\Audit\Pipeline\DocumentMappingRejectionReason;
use Core\RedisClient;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DocumentAuditOrchestratorTest extends TestCase
{
    #[DataProvider('validityConfigurations')]
    public function testOrchestratorPatchesDiasVigencia(array $configuration, ?int $expectedDays): void
    {
        // Arrange:
        $store = new RecordingStateStore();
        $orchestrator = $this->makeOrchestrator(
            $this->makeSingleDocumentDataService(configOverrides: $configuration),
            $store,
        );
        $event = AuditEvent::fromArray([
            'event_id' => '11111111-1111-4111-8111-111111111111',
            'audit_id' => '22222222-2222-4222-8222-222222222222',
            'event_type' => AuditEvent::TYPE_AUDIT_CREATED,
            'timestamp' => '2026-09-24T12:00:00Z',
            'payload' => ['dis_det_nro' => 'T38250701547', 'dis_id' => '87723098'],
        ]);

        // Act:
        $orchestrator->processEvent($event);

        // Assert:
        $this->assertCount(1, $store->patches);
        $this->assertArrayHasKey('dias_vigencia', $store->patches[0]);
        $this->assertSame($expectedDays, $store->patches[0]['dias_vigencia']);
    }

    public static function validityConfigurations(): iterable
    {
        yield 'custom days' => [['diasVigencia' => 30], 30];
        yield 'explicit 60' => [['diasVigencia' => 60], 60];
        yield 'null' => [['diasVigencia' => null], null];
        yield 'absent' => [[], null];
    }

    #[DataProvider('routingCases')]
    public function testFanOutPreservesRoutingAndCausalityForMatchesAndRejections(array $routing, ?string $jobId, bool $priority): void
    {
        // Arrange:
        $store = new RecordingStateStore();
        $publisher = new InMemoryPublisher();
        $dataService = new StubAuditDataService(
            dispensation: [
                'header' => ['NitSec' => '2426', 'DisId' => '87723098', 'NumeroFactura' => 'T38250701547'],
                'items' => [],
            ],
            clientDocuments: [
                ['NitMedDocId' => 1, 'NitMedDocNom' => 'DISPENSA'],
                ['NitMedDocId' => 2, 'NitMedDocNom' => 'AUTORIZACION'],
                ['NitMedDocId' => 3, 'NitMedDocNom' => 'FORMULA MEDICA'],
            ],
            auditConfig: [
                'activo' => true,
                'documents' => [
                    'DISPENSA' => ['docId' => 1, 'fields' => [], 'visualChecks' => []],
                    'AUTORIZACION' => ['docId' => 2, 'fields' => [], 'visualChecks' => []],
                    'FORMULA MEDICA' => ['docId' => 3, 'fields' => [], 'visualChecks' => []],
                ],
            ],
            attachments: [
                ['attachment_id' => '1', 'physical_document_name' => 'DISPENSA', 'storage_type' => 'BLOB'],
                ['attachment_id' => '2', 'physical_document_name' => 'AUTORIZACION', 'storage_type' => 'BLOB'],
            ],
        );
        $orchestrator = $this->makeOrchestrator($dataService, $store, $publisher);
        $event = AuditEvent::fromArray([
            'event_id' => '11111111-1111-4111-8111-111111111111',
            'audit_id' => '22222222-2222-4222-8222-222222222222',
            'job_id' => $jobId,
            'event_type' => AuditEvent::TYPE_AUDIT_CREATED,
            'timestamp' => '2026-09-23T12:00:00Z',
            'payload' => $routing + ['dis_det_nro' => 'T38250701547', 'dis_id' => '87723098'],
        ]);

        // Act:
        $orchestrator->processEvent($event);

        // Assert:
        $this->assertSame([
            AuditEvent::TYPE_DOCUMENT_REGISTERED,
            AuditEvent::TYPE_DOCUMENT_REGISTERED,
            AuditEvent::TYPE_DOCUMENT_REJECTED,
        ], array_column($publisher->published, 'eventType'));
        $this->assertCount(3, array_unique(array_column($publisher->published, 'documentId')));
        $this->assertCount(3, array_unique(array_column($publisher->published, 'eventId')));
        foreach ($publisher->published as $index => $child) {
            $this->assertSame($event->eventId, $child->parentEventId);
            $this->assertSame($event->auditId, $child->auditId);
            $this->assertSame($jobId, $child->jobId);
            $this->assertSame($store->registeredDocuments[$index]['documentId'], $child->documentId);
            $this->assertSame($routing, array_intersect_key($child->payload, ['source' => true, 'is_priority' => true]));
            $this->assertSame($priority, AuditEventPublisher::isPriorityEvent($child));
        }
    }

    public static function routingCases(): iterable
    {
        foreach ([null, '33333333-3333-4333-8333-333333333333'] as $jobId) {
            $scope = $jobId === null ? 'without job' : 'with job';
            yield "single $scope" => [['source' => 'single'], $jobId, true];
            yield "priority only $scope" => [['is_priority' => true], $jobId, true];
            yield "cron $scope" => [['source' => 'cron', 'is_priority' => true], $jobId, true];
            yield "batch $scope" => [['source' => 'batch', 'is_priority' => false], $jobId, false];
            yield "absent $scope" => [[], $jobId, false];
            yield "null $scope" => [['source' => null, 'is_priority' => null], $jobId, false];
        }
    }

    public function testAuditCreatedFor2426PublishesThreeDocumentRegisteredEventsWithContractPayload(): void
    {
        // Arrange:
        $publisher  = new InMemoryPublisher();
        $store      = new RecordingStateStore();
        $redis      = $this->createMock(RedisClient::class);
        $dataService = new StubAuditDataService(
            dispensation: [
                'header' => [
                    'NitSec'        => '2426',
                    'DisId'        => '87723098',
                    'NumeroFactura' => 'T38250701547',
                ],
                'items' => [
                    ['NombreArticulo' => 'ITEM A'],
                ],
            ],
            clientDocuments: [
                ['NitMedDocId' => 1, 'NitMedDocCodAlt' => 'ANE',  'NitMedDocNom' => 'DISPENSA'],
                ['NitMedDocId' => 2, 'NitMedDocCodAlt' => 'AUT',  'NitMedDocNom' => 'AUTORIZACION'],
                ['NitMedDocId' => 3, 'NitMedDocCodAlt' => 'FORM', 'NitMedDocNom' => 'FORMULA MEDICA'],
            ],
            auditConfig: [
                'nitSec'       => '2426',
                'activo'       => true,
                'systemPrompt' => null,
                'documents'    => [
                    'DISPENSA' => [
                        'docId'        => 1,
                        'fields'       => [
                            ['campoNombre' => 'DocumentoPaciente', 'tipoCampo' => 'E', 'tipoDato' => 'identity_doc_number'],
                            ['campoNombre' => 'NombreArticulo', 'tipoCampo' => 'S', 'tipoDato' => 'article_name'],
                            ['campoNombre' => 'CantidadEntregada', 'tipoCampo' => 'B', 'tipoDato' => 'quantity'],
                        ],
                        'visualChecks' => [[
                            'check' => 'FirmaActaEntrega',
                            'description' => 'Firma',
                            'severity' => 'CRITICO',
                            'codigoCampo' => 'FIR',
                        ]],
                    ],
                    'AUTORIZACION' => [
                        'docId'        => 2,
                        'fields'       => [
                            ['campoNombre' => 'NumeroAutorizacion', 'tipoCampo' => 'E', 'tipoDato' => 'code'],
                        ],
                        'visualChecks' => [],
                    ],
                    'FORMULA MEDICA' => [
                        'docId'        => 3,
                        'fields'       => [
                            ['campoNombre' => 'NombreArticulo', 'tipoCampo' => 'S', 'tipoDato' => 'article_name'],
                        ],
                        'visualChecks' => [['check' => 'FirmaPrescriptor', 'description' => 'Firma médico', 'severity' => 'CRITICO']],
                    ],
                ],
            ],
            attachments: [
                ['attachment_id' => '1', 'physical_catalog_id' => '1', 'physical_document_name' => 'DISPENSA',       'physical_catalog_alias' => 'ANE',  'storage_type' => 'URL'],
                ['attachment_id' => '2', 'physical_catalog_id' => '2', 'physical_document_name' => 'AUTORIZACION',   'physical_catalog_alias' => 'AUT',  'storage_type' => 'URL'],
                ['attachment_id' => '3', 'physical_catalog_id' => '3', 'physical_document_name' => 'FORMULA MEDICA', 'physical_catalog_alias' => 'FORM', 'storage_type' => 'URL'],
            ],
        );

        $orchestrator = new DocumentAuditOrchestrator(
            stateStore:   $store,
            dataService:  $dataService,

            redis:        $redis,
            publisher:    $publisher,
            consumerName: 'test-orchestrator'
        );

        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId:   AuditEvent::uuidV4(),
            payload:   [
                'dis_det_nro' => 'T38250701547',
                'fac_nit_sec' => '2426',
                'dis_id' => '87723098',
                'source' => 'batch',
            ]
        );

        // Act:
        $orchestrator->processEvent($event);

        // Assert:
        $this->assertSame(['87723098'], $dataService->requestedDisIds);

        // Comportamiento esperado: 3 documentos registrados y publicados
        $this->assertSame(3, $store->docsTotal);
        $this->assertCount(3, $store->registeredDocuments);
        $this->assertCount(3, $publisher->published);

        // Contrato del payload del primer evento (DISPENSA)
        $payload = $publisher->published[0]->payload;
        $this->assertSame('DISPENSA', $payload['tipo_documento']);
        $this->assertSame('ANE', $payload['nombre_alternativo']);
        $this->assertSame('/dispensation/T38250701547/attachments/download/1', $payload['download_url']);
        $this->assertSame('URL', $payload['tipo_almacenamiento']);
        $this->assertSame('1', $payload['doc_id']);
        $this->assertSame('1', $payload['attachment_id']);
        $this->assertSame('1', $payload['physical_catalog_id']);
        $this->assertSame('DISPENSA', $payload['physical_document_name']);
        $this->assertSame('exact_name', $payload['attachment_match_strategy']);
        $this->assertSame(['1'], $payload['attachment_match_candidates']);
        $this->assertArrayNotHasKey('extraction_schema', $payload);
        $this->assertIsArray($payload['extraction_contract']);
        $this->assertArrayHasKey('response_schema', $payload['extraction_contract']);
        $this->assertContractSchemaSections($payload['extraction_contract'], [
            'document_conformity',
            'fields',
            'items',
            'unmatched_articles',
            'visual_checks',
            'document_quality',
            'quality_notes',
        ]);
        $this->assertSame(
            ['DocumentoPaciente'],
            $payload['extraction_contract']['field_groups']['fields']
        );
        $this->assertSame(
            ['NombreArticulo', 'CantidadEntregada'],
            $payload['extraction_contract']['field_groups']['items']
        );
        // Schema plano: DocumentoPaciente es tipo string nullable
        $docPacSchema = $payload['extraction_contract']['response_schema']['properties']['fields']['properties']['DocumentoPaciente'];
        $this->assertSame('string', $docPacSchema['type']);
        $this->assertTrue($docPacSchema['nullable']);
        $this->assertStringContainsString('Solo numero del documento', $docPacSchema['description']);
        // Schema plano: CantidadEntregada es tipo number nullable
        $cantSchema = $payload['extraction_contract']['response_schema']['properties']['items']['items']['properties']['CantidadEntregada'];
        $this->assertSame('number', $cantSchema['type']);
        $this->assertTrue($cantSchema['nullable']);
        $this->assertArrayNotHasKey('description', $cantSchema);
        $this->assertSame(
            ['legible', 'parcialmente_legible', 'ilegible'],
            $payload['extraction_contract']['response_schema']['properties']['document_quality']['enum']
        );
        $this->assertSame(
            ['check', 'presente', 'detalle'],
            $payload['extraction_contract']['response_schema']['properties']['visual_checks']['items']['required']
        );
        $visualProperties = $payload['extraction_contract']['response_schema']['properties']['visual_checks']['items']['properties'];
        $this->assertArrayNotHasKey('valor', $visualProperties);
        $this->assertArrayNotHasKey('unidad', $visualProperties);
        $this->assertArrayNotHasKey('fecha_base', $visualProperties);
        $this->assertArrayNotHasKey(
            'additionalProperties',
            $payload['extraction_contract']['response_schema']['properties']['fields']
        );
        $this->assertIsArray($payload['visual_checks']);
        $this->assertSame('FIR', $payload['visual_checks'][0]['codigoCampo']);
        $this->assertArrayHasKey('header', $payload['fuente_verdad']);
        $this->assertNull($payload['system_prompt']);
        $this->assertSame('T38250701547', $payload['dis_det_nro']);
        $this->assertSame('T38250701547', $payload['numero_factura']);
        $this->assertSame('87723098', $payload['dis_id']);
        $this->assertSame('2426', $payload['fac_nit_sec']);
        $this->assertSame('87723098', $store->patches[0]['dis_id'] ?? null);
        $this->assertSame('T38250701547', $store->patches[0]['numero_factura'] ?? null);
        $this->assertArrayNotHasKey('dis_det_nro', $store->patches[0] ?? []);
        $this->assertSame(
            ['FirmaActaEntrega'],
            array_column($payload['extraction_contract']['response_schema']['properties']['visual_checks']['items']['properties']['check']['enum'], null)
        );

        // T07: contract_hash propagado; FDV no se convierte en contexto de Gemini
        $this->assertArrayHasKey('contract_hash', $payload);
        $this->assertNotEmpty($payload['contract_hash']);
        $this->assertSame(64, strlen($payload['contract_hash']));
        $this->assertArrayNotHasKey('target_context', $payload);
        $this->assertArrayNotHasKey('target_context_hash', $payload);

        $authorizationPayload = $publisher->published[1]->payload;
        $this->assertSame('AUTORIZACION', $authorizationPayload['tipo_documento']);
        $this->assertContractSchemaSections($authorizationPayload['extraction_contract'], [
            'document_conformity',
            'fields',
            'document_quality',
            'quality_notes',
        ]);

        $formulaPayload = $publisher->published[2]->payload;
        $this->assertSame('FORMULA MEDICA', $formulaPayload['tipo_documento']);
        $this->assertContractSchemaSections($formulaPayload['extraction_contract'], [
            'document_conformity',
            'items',
            'unmatched_articles',
            'visual_checks',
            'document_quality',
            'quality_notes',
        ]);
        $this->assertSame([], $formulaPayload['extraction_contract']['field_groups']['fields']);
        $this->assertSame(['NombreArticulo'], $formulaPayload['extraction_contract']['field_groups']['items']);
    }

    public function testFallbackMatchesAttachmentByNormalizedName(): void
    {
        // Arrange:
        $publisher   = new InMemoryPublisher();
        $store       = new RecordingStateStore();
        $redis       = $this->createMock(RedisClient::class);
        $dataService = new StubAuditDataService(
            dispensation: [
                'header' => [
                    'NitSec'        => '1165',
                    'DisId'        => '87723098',
                    'NumeroFactura' => 'T38250701547',
                ],
                'items' => [],
            ],
            clientDocuments: [
                ['NitMedDocId' => 3, 'NitMedDocCodAlt' => 'FORM', 'NitMedDocNom' => 'FORMULA MEDICA'],
            ],
            auditConfig: [
                'nitSec'               => '1165',
                'activo'               => true,
                'systemPrompt'         => 'prompt-fixture',
                'semanticProductRules' => 'Regla productos cliente 1165',
                'semanticPersonRules'  => 'Regla personas cliente 1165',
                'documents'            => [
                    'FORMULA_MEDICA' => [
                        'docId'        => 3,
                        'fields'       => [
                            ['campoNombre' => 'FirmaActaEntrega', 'tipoCampo' => 'E', 'tipoDato' => 'text'],
                        ],
                        'visualChecks' => [],
                    ],
                ],
            ],
            attachments: [
                ['attachment_id' => '99', 'physical_catalog_id' => '99', 'physical_document_name' => 'FORMULA MEDICA', 'physical_catalog_alias' => 'FORM', 'storage_type' => 'BLOB'],
            ],
        );

        $orchestrator = new DocumentAuditOrchestrator(
            stateStore:    $store,
            dataService:   $dataService,

            redis:         $redis,
            publisher:     $publisher,
            consumerName:  'test-orchestrator'
        );

        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId:   AuditEvent::uuidV4(),
            payload:   [
                'dis_det_nro' => 'T38250701547',
                'dis_id' => '87723098',
            ]
        );

        // Act:
        $orchestrator->processEvent($event);

        // Assert:
        $this->assertCount(1, $publisher->published);
        $this->assertSame('FORMULA_MEDICA', $publisher->published[0]->payload['tipo_documento']);
        $this->assertSame('99', $publisher->published[0]->payload['attachment_id']);
        $this->assertSame('prompt-fixture', $publisher->published[0]->payload['system_prompt']);
        $this->assertSame('Regla productos cliente 1165', $publisher->published[0]->payload['semantic_product_rules']);
        $this->assertSame('Regla personas cliente 1165', $publisher->published[0]->payload['semantic_person_rules']);
        $this->assertArrayHasKey('physical_attachment', $publisher->published[0]->payload);
        $physical = $publisher->published[0]->payload['physical_attachment'];
        $this->assertIsArray($physical);
        $this->assertEqualsCanonicalizing(['TipoAlmacenamiento', 'AdjDisDocUrl', 'AdjDisNom'], array_keys($physical));
    }

    public function testMissingRequiredAttachmentPublishesControlledMappingRejection(): void
    {
        // Arrange:
        $store = new RecordingStateStore();
        $publisher = new InMemoryPublisher();
        $redis       = $this->createMock(RedisClient::class);
        $dataService = new StubAuditDataService(
            dispensation: [
                'header' => [
                    'NitSec'        => '2426',
                    'DisId'        => '87723098',
                    'NumeroFactura' => 'T38250701547',
                ],
                'items' => [],
            ],
            clientDocuments: [
                ['NitMedDocId' => 1, 'NitMedDocCodAlt' => 'ANE', 'NitMedDocNom' => 'DISPENSA'],
            ],
            auditConfig: [
                'nitSec'       => '2426',
                'activo'       => true,
                'systemPrompt' => null,
                'documents'    => [
                    'DISPENSA' => [
                        'docId'        => 1,
                        'fields'       => [
                            ['campoNombre' => 'DocumentoPaciente', 'tipoCampo' => 'E', 'tipoDato' => 'identity_doc_number'],
                        ],
                        'visualChecks' => [],
                    ],
                ],
            ],
            attachments: [],
        );

        $orchestrator = new DocumentAuditOrchestrator(
            stateStore:    $store,
            dataService:   $dataService,

            redis:         $redis,
            publisher:     $publisher,
            consumerName:  'test-orchestrator'
        );

        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId:   AuditEvent::uuidV4(),
            payload:   [
                'dis_det_nro' => 'T38250701547',
                'dis_id' => '87723098',
            ]
        );

        // Act:
        $orchestrator->processEvent($event);

        // Assert:
        $this->assertSame(1, $store->docsTotal);
        $this->assertCount(1, $store->registeredDocuments);
        $this->assertCount(1, $store->rejectedDocuments);
        $this->assertCount(1, $publisher->published);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REJECTED, $publisher->published[0]->eventType);
        $this->assertSame(
            DocumentMappingRejectionReason::DOCUMENT_ATTACHMENT_MISSING,
            $publisher->published[0]->payload['rejection_reason']
        );
        $this->assertSame(
            DocumentMappingRejectionReason::CATEGORY,
            $publisher->published[0]->payload['rejection_category']
        );
        $this->assertSame('DISPENSA', $publisher->published[0]->payload['document_type']);
        $this->assertSame('1', $publisher->published[0]->payload['logical_doc_id']);
        $this->assertSame([], $publisher->published[0]->payload['candidate_attachment_ids']);
        $this->assertNotEmpty($publisher->published[0]->payload['rejected_at']);
        $this->assertSame('registered', $store->registeredDocuments[0]['state']['status']);
        $this->assertSame('', $store->registeredDocuments[0]['state']['attachment_id']);
        $this->assertNull($store->registeredDocuments[0]['state']['attachment_match_strategy']);
        $this->assertSame(
            DocumentMappingRejectionReason::CATEGORY,
            $store->rejectedDocuments[0]['patch']['rejection_category']
        );
    }

    public function test2624OrchestrationPublishesFourDistinctPhysicalMappings(): void
    {
        // Arrange:
        $store = new RecordingStateStore();
        $publisher = new InMemoryPublisher();
        $documents = [
            'DISPENSA' => ['docId' => 1, 'fields' => [], 'visualChecks' => []],
            'AUTORIZACION' => ['docId' => 2, 'fields' => [], 'visualChecks' => []],
            'FORMULA MEDICA' => ['docId' => 3, 'fields' => [], 'visualChecks' => []],
            'VALIDADOR DE DERECHOS' => ['docId' => 4, 'fields' => [], 'visualChecks' => []],
        ];
        $dataService = new StubAuditDataService(
            dispensation: [
                'header' => [
                    'NitSec' => '2624',
                    'DisId' => '87723098',
                    'NumeroFactura' => 'T38250701547',
                    'Autorizacion' => 'S',
                ],
                'items' => [],
            ],
            clientDocuments: [
                ['NitMedDocId' => 1, 'NitMedDocCodAlt' => 'ANE', 'NitMedDocNom' => 'DISPENSA'],
                ['NitMedDocId' => 2, 'NitMedDocCodAlt' => 'PDE', 'NitMedDocNom' => 'AUTORIZACION'],
                ['NitMedDocId' => 3, 'NitMedDocCodAlt' => 'OPF', 'NitMedDocNom' => 'FORMULA MEDICA'],
                ['NitMedDocId' => 4, 'NitMedDocCodAlt' => 'PDE', 'NitMedDocNom' => 'VALIDADOR DE DERECHOS'],
            ],
            auditConfig: ['nitSec' => '2624', 'activo' => true, 'documents' => $documents],
            attachments: [
                ['attachment_id' => '1', 'physical_catalog_id' => '1', 'physical_document_name' => 'DISPENSA', 'physical_catalog_alias' => 'ANE', 'storage_type' => 'BLOB'],
                ['attachment_id' => '6', 'physical_catalog_id' => '6', 'physical_document_name' => 'AUTORIZACION', 'physical_catalog_alias' => 'PDE', 'storage_type' => 'BLOB'],
                ['attachment_id' => '3', 'physical_catalog_id' => '3', 'physical_document_name' => 'FORMULA MEDICA', 'physical_catalog_alias' => 'OPF', 'storage_type' => 'BLOB'],
                ['attachment_id' => '4', 'physical_catalog_id' => '4', 'physical_document_name' => 'VALIDADOR DE DERECHOS', 'physical_catalog_alias' => 'PDE', 'storage_type' => 'BLOB'],
            ],
        );
        $orchestrator = $this->makeOrchestrator($dataService, $store, $publisher);
        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId: AuditEvent::uuidV4(),
            payload: ['dis_det_nro' => 'T38250701547', 'dis_id' => '87723098']
        );

        // Act:
        $orchestrator->processEvent($event);

        // Assert:
        $this->assertSame(4, $store->docsTotal);
        $this->assertSame([], $store->rejectedDocuments);
        $this->assertCount(4, $publisher->published);
        $this->assertSame(
            [
                AuditEvent::TYPE_DOCUMENT_REGISTERED,
                AuditEvent::TYPE_DOCUMENT_REGISTERED,
                AuditEvent::TYPE_DOCUMENT_REGISTERED,
                AuditEvent::TYPE_DOCUMENT_REGISTERED,
            ],
            array_column($publisher->published, 'eventType')
        );
        $this->assertSame(['1', '6', '3', '4'], array_column(
            array_column($store->registeredDocuments, 'state'),
            'attachment_id'
        ));
        $this->assertSame(['exact_name', 'exact_name', 'exact_name', 'exact_name'], array_column(
            array_column($store->registeredDocuments, 'state'),
            'attachment_match_strategy'
        ));
        $this->assertCount(4, array_unique(array_column(
            array_column($store->registeredDocuments, 'state'),
            'attachment_id'
        )));
    }

    public function testSelectiveReauditWithAttachmentIdAuditsOnlyTargetAttachment(): void
    {
        // Arrange
        $store = new RecordingStateStore();
        $publisher = new InMemoryPublisher();
        $documents = [
            'DISPENSA' => ['docId' => 1, 'fields' => [], 'visualChecks' => []],
            'AUTORIZACION' => ['docId' => 6, 'fields' => [], 'visualChecks' => []],
            'FORMULA MEDICA' => ['docId' => 3, 'fields' => [], 'visualChecks' => []],
        ];
        $dataService = new StubAuditDataService(
            dispensation: ['header' => ['NitSec' => '2624', 'DisId' => '87723098', 'NumeroFactura' => 'T38250701547']],
            clientDocuments: [
                ['NitMedDocId' => 1, 'NitMedDocCodAlt' => 'ANE', 'NitMedDocNom' => 'DISPENSA'],
                ['NitMedDocId' => 6, 'NitMedDocCodAlt' => 'AUT', 'NitMedDocNom' => 'AUTORIZACION'],
                ['NitMedDocId' => 3, 'NitMedDocCodAlt' => 'OPF', 'NitMedDocNom' => 'FORMULA MEDICA'],
            ],
            auditConfig: ['nitSec' => '2624', 'activo' => true, 'documents' => $documents],
            attachments: [
                ['attachment_id' => '1', 'physical_catalog_id' => '1', 'physical_document_name' => 'DISPENSA', 'storage_type' => 'BLOB'],
                ['attachment_id' => '6', 'physical_catalog_id' => '6', 'physical_document_name' => 'AUTORIZACION', 'storage_type' => 'BLOB'],
                ['attachment_id' => '3', 'physical_catalog_id' => '3', 'physical_document_name' => 'FORMULA MEDICA', 'storage_type' => 'BLOB'],
            ],
        );
        $orchestrator = $this->makeOrchestrator($dataService, $store, $publisher);
        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId: AuditEvent::uuidV4(),
            payload: [
                'dis_det_nro'   => 'T38250701547',
                'dis_id'        => '87723098',
                'attachment_id' => '6',
            ]
        );

        // Act
        $orchestrator->processEvent($event);

        // Assert: solo se procesa el documento objetivo y no se rechazan los otros como faltantes
        $this->assertSame(1, $store->docsTotal);
        $this->assertSame([], $store->rejectedDocuments);
        $this->assertCount(1, $publisher->published);
        $this->assertSame(AuditEvent::TYPE_DOCUMENT_REGISTERED, $publisher->published[0]->eventType);
        $this->assertSame('6', $store->registeredDocuments[0]['state']['attachment_id']);
    }

    public function testMissingDisIdThrowsRuntimeException(): void
    {
        $orchestrator = $this->makeOrchestrator($this->makeSingleDocumentDataService());

        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId:   AuditEvent::uuidV4(),
            payload:   ['dis_det_nro' => 'T38250701547']
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('audit_created sin dis_id');
        $orchestrator->processEvent($event);
    }

    public function testPatchAuditFailureStopsBeforePublishingDocuments(): void
    {
        $store = new RecordingStateStore();
        $store->patchAuditResult = false;
        $publisher = new InMemoryPublisher();
        $orchestrator = $this->makeOrchestrator($this->makeSingleDocumentDataService(), $store, $publisher);

        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId:   AuditEvent::uuidV4(),
            payload:   [
                'dis_det_nro' => 'T38250701547',
                'fac_nit_sec' => '2426',
                'dis_id' => '87723098',
                'source' => 'batch',
            ]
        );

        try {
            $orchestrator->processEvent($event);
            $this->fail('Se esperaba RuntimeException por fallo de patchAudit.');
        } catch (RuntimeException $error) {
            $this->assertSame('No se pudo actualizar el contexto de auditoría en Redis', $error->getMessage());
        }

        $this->assertSame([], $store->registeredDocuments);
        $this->assertSame([], $publisher->published);
    }

    public function testDocumentsTotalFailureStopsBeforePublishingDocuments(): void
    {
        $store = new RecordingStateStore();
        $store->setAuditDocumentsTotalResult = false;
        $publisher = new InMemoryPublisher();
        $orchestrator = $this->makeOrchestrator($this->makeSingleDocumentDataService(), $store, $publisher);

        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId:   AuditEvent::uuidV4(),
            payload:   [
                'dis_det_nro' => 'T38250701547',
                'fac_nit_sec' => '2426',
                'dis_id' => '87723098',
                'source' => 'batch',
            ]
        );

        try {
            $orchestrator->processEvent($event);
            $this->fail('Se esperaba RuntimeException por fallo de setAuditDocumentsTotal.');
        } catch (RuntimeException $error) {
            $this->assertSame('No se pudo registrar el total de documentos de la auditoría', $error->getMessage());
        }

        $this->assertSame([], $store->registeredDocuments);
        $this->assertSame([], $publisher->published);
    }

    public function testRegisterDocumentFailureDoesNotPublishDocumentRegistered(): void
    {
        $store = new RecordingStateStore();
        $store->registerDocumentResult = false;
        $publisher = new InMemoryPublisher();
        $orchestrator = $this->makeOrchestrator($this->makeSingleDocumentDataService(), $store, $publisher);

        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId:   AuditEvent::uuidV4(),
            payload:   [
                'dis_det_nro' => 'T38250701547',
                'fac_nit_sec' => '2426',
                'dis_id' => '87723098',
                'source' => 'batch',
            ]
        );

        try {
            $orchestrator->processEvent($event);
            $this->fail('Se esperaba RuntimeException por fallo de registerDocument.');
        } catch (RuntimeException $error) {
            $this->assertSame('No se pudo registrar el documento en Redis', $error->getMessage());
        }

        $this->assertSame([], $store->registeredDocuments);
        $this->assertSame([], $publisher->published);
    }

    public function testBatchDisIdMismatchThrowsIdentityMismatch(): void
    {
        $orchestrator = $this->makeOrchestrator($this->makeSingleDocumentDataService());

        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId:   AuditEvent::uuidV4(),
            payload:   [
                'dis_det_nro' => 'T38250701547',
                'fac_nit_sec' => '2426',
                'dis_id' => 'LEGACY-FACSEC',
                'source' => 'batch',
            ]
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('AUDIT_IDENTITY_MISMATCH: payload.dis_id');
        $orchestrator->processEvent($event);
    }

    public function testDisDetNroMismatchThrowsIdentityMismatch(): void
    {
        $orchestrator = $this->makeOrchestrator($this->makeSingleDocumentDataService([
            'NumeroFactura' => 'OTHER-DISPENSA',
        ]));

        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId:   AuditEvent::uuidV4(),
            payload:   [
                'dis_det_nro' => 'T38250701547',
                'fac_nit_sec' => '2426',
                'dis_id' => '87723098',
                'source' => 'batch',
            ]
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('AUDIT_IDENTITY_MISMATCH: payload.dis_det_nro');
        $orchestrator->processEvent($event);
    }

    /**
     * @param array<string,string> $headerOverrides
     */
    private function makeSingleDocumentDataService(array $headerOverrides = [], array $configOverrides = []): StubAuditDataService
    {
        return new StubAuditDataService(
            dispensation: [
                'header' => array_merge([
                    'NitSec'        => '2426',
                    'DisId'        => '87723098',
                    'NumeroFactura' => 'T38250701547',
                ], $headerOverrides),
                'items' => [],
            ],
            clientDocuments: [
                ['NitMedDocId' => 1, 'NitMedDocCodAlt' => 'ANE', 'NitMedDocNom' => 'DISPENSA'],
            ],
            auditConfig: $configOverrides + [
                'nitSec'    => '2426',
                'activo'    => true,
                'documents' => [
                    'DISPENSA' => [
                        'docId'        => 1,
                        'fields'       => [
                            ['campoNombre' => 'DocumentoPaciente', 'tipoCampo' => 'E', 'tipoDato' => 'identity_doc_number'],
                        ],
                        'visualChecks' => [],
                    ],
                ],
            ],
            attachments: [
                ['attachment_id' => '1', 'physical_catalog_id' => '1', 'physical_document_name' => 'DISPENSA', 'physical_catalog_alias' => 'ANE', 'storage_type' => 'URL'],
            ],
        );
    }

    private function makeOrchestrator(
        StubAuditDataService $dataService,
        ?RecordingStateStore $stateStore = null,
        ?InMemoryPublisher $publisher = null
    ): DocumentAuditOrchestrator
    {
        return new DocumentAuditOrchestrator(
            stateStore:   $stateStore ?? new RecordingStateStore(),
            dataService:  $dataService,
            redis:        $this->createMock(RedisClient::class),
            publisher:    $publisher ?? new InMemoryPublisher(),
            consumerName: 'test-orchestrator'
        );
    }

    /**
     * @param array<string,mixed> $contract
     * @param array<int,string> $expected
     */
    private function assertContractSchemaSections(array $contract, array $expected): void
    {
        $this->assertArrayHasKey('response_schema', $contract);
        $properties = array_keys($contract['response_schema']['properties'] ?? []);
        $this->assertSame($expected, $properties);
    }

    public function testAutorizacionNRebuildsExtractionContractSchemaWithoutExcludedFields(): void
    {
        $store = new RecordingStateStore();
        $publisher = new InMemoryPublisher();
        $dataService = new StubAuditDataService(
            dispensation: [
                'header' => [
                    'NitSec' => '2426',
                    'DisId' => '87723098',
                    'NumeroFactura' => 'T38250701547',
                    'Autorizacion' => 'N',
                ],
                'items' => [],
            ],
            clientDocuments: [
                ['NitMedDocId' => 3, 'NitMedDocCodAlt' => 'OPF', 'NitMedDocNom' => 'FORMULA MEDICA'],
            ],
            auditConfig: [
                'nitSec' => '2426',
                'activo' => true,
                'documents' => [
                    'FORMULA MEDICA' => [
                        'docId' => 3,
                        'fields' => [
                            ['campoNombre' => 'DocumentoPaciente', 'tipoCampo' => 'E', 'tipoDato' => 'identity_doc_number'],
                            ['campoNombre' => 'NumeroAutorizacion', 'tipoCampo' => 'E', 'tipoDato' => 'code'],
                            ['campoNombre' => 'FechaAutorizacion', 'tipoCampo' => 'E', 'tipoDato' => 'date'],
                        ],
                        'visualChecks' => [],
                    ],
                ],
            ],
            attachments: [
                ['attachment_id' => '3', 'physical_catalog_id' => '3', 'physical_document_name' => 'FORMULA MEDICA', 'storage_type' => 'URL'],
            ],
        );
        $orchestrator = $this->makeOrchestrator($dataService, $store, $publisher);
        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId: AuditEvent::uuidV4(),
            payload: ['dis_det_nro' => 'T38250701547', 'dis_id' => '87723098']
        );

        $orchestrator->processEvent($event);

        $this->assertCount(1, $store->registeredDocuments);
        $state = $store->registeredDocuments[0]['state'];
        $fieldNames = array_column($state['fields_config'], 'campoNombre');
        $this->assertSame(['DocumentoPaciente'], $fieldNames);

        $contract = $state['extraction_contract'];
        $schemaFields = array_keys($contract['response_schema']['properties']['fields']['properties'] ?? []);
        $this->assertSame(['DocumentoPaciente'], $contract['field_groups']['fields']);
        $this->assertSame(['DocumentoPaciente'], $schemaFields);
    }

    public function testAutorizacionRWithNoContentGeneratesSyntheticAutFinding(): void
    {
        $store = new RecordingStateStore();
        $publisher = new InMemoryPublisher();
        $dataService = new StubAuditDataService(
            dispensation: [
                'header' => [
                    'NitSec' => '2426',
                    'DisId' => '87723098',
                    'NumeroFactura' => 'T38250701547',
                    'Autorizacion' => 'R',
                ],
                'items' => [],
            ],
            clientDocuments: [
                ['NitMedDocId' => 2, 'NitMedDocCodAlt' => 'PDE', 'NitMedDocNom' => 'AUTORIZACION'],
            ],
            auditConfig: [
                'nitSec' => '2426',
                'activo' => true,
                'documents' => [
                    'AUTORIZACION' => [
                        'docId' => 2,
                        'fields' => [
                            ['campoNombre' => 'NumeroAutorizacion', 'tipoCampo' => 'E', 'tipoDato' => 'code'],
                        ],
                        'visualChecks' => [],
                    ],
                ],
            ],
            attachments: [
                ['attachment_id' => '2', 'physical_catalog_id' => '2', 'physical_document_name' => 'AUTORIZACION', 'storage_type' => 'SIN_DOCUMENTOS'],
            ],
        );
        $orchestrator = $this->makeOrchestrator($dataService, $store, $publisher);
        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId: AuditEvent::uuidV4(),
            payload: ['dis_det_nro' => 'T38250701547', 'dis_id' => '87723098']
        );

        $orchestrator->processEvent($event);

        $this->assertSame([], $store->rejectedDocuments);
        $this->assertCount(1, $store->patches);
        $this->assertArrayHasKey('synthetic_rejections', $store->patches[0]);
        $synthetics = $store->patches[0]['synthetic_rejections'];
        $this->assertCount(1, $synthetics);
        $this->assertSame('AUT', $synthetics[0]['payload']['hallazgos'][0]['Codigo']);
    }

    public function testAutorizacionSanitizationHandlesWhitespaceAndLowercase(): void
    {
        $store = new RecordingStateStore();
        $publisher = new InMemoryPublisher();
        $dataService = new StubAuditDataService(
            dispensation: [
                'header' => [
                    'NitSec' => '2426',
                    'DisId' => '87723098',
                    'NumeroFactura' => 'T38250701547',
                    'Autorizacion' => '  n  ',
                ],
                'items' => [],
            ],
            clientDocuments: [
                ['NitMedDocId' => 3, 'NitMedDocCodAlt' => 'OPF', 'NitMedDocNom' => 'FORMULA MEDICA'],
            ],
            auditConfig: [
                'nitSec' => '2426',
                'activo' => true,
                'documents' => [
                    'FORMULA MEDICA' => [
                        'docId' => 3,
                        'fields' => [
                            ['campoNombre' => 'DocumentoPaciente', 'tipoCampo' => 'E', 'tipoDato' => 'identity_doc_number'],
                            ['campoNombre' => 'NumeroAutorizacion', 'tipoCampo' => 'E', 'tipoDato' => 'code'],
                        ],
                        'visualChecks' => [],
                    ],
                ],
            ],
            attachments: [
                ['attachment_id' => '3', 'physical_catalog_id' => '3', 'physical_document_name' => 'FORMULA MEDICA', 'storage_type' => 'URL'],
            ],
        );
        $orchestrator = $this->makeOrchestrator($dataService, $store, $publisher);
        $event = AuditEvent::create(
            eventType: AuditEvent::TYPE_AUDIT_CREATED,
            auditId: AuditEvent::uuidV4(),
            payload: ['dis_det_nro' => 'T38250701547', 'dis_id' => '87723098']
        );

        $orchestrator->processEvent($event);

        $this->assertCount(1, $store->registeredDocuments);
        $state = $store->registeredDocuments[0]['state'];
        $fieldNames = array_column($state['fields_config'], 'campoNombre');
        $this->assertSame(['DocumentoPaciente'], $fieldNames);
    }
}

// ─── Stubs ────────────────────────────────────────────────────────────────────

final class StubAuditDataService extends AuditDataService
{
    /** @var array<int,string> */
    public array $requestedDisIds = [];

    /**
     * @param array<string,mixed>            $dispensation
     * @param array<int,array<string,mixed>> $clientDocuments
     * @param array<string,mixed>            $auditConfig
     * @param array<int,array<string,mixed>> $attachments
     */
    public function __construct(
        private array $dispensation,
        private array $clientDocuments,
        private array $auditConfig,
        private array $attachments,
    ) {
    }

    public function getDispensation(array $filters): array
    {
        if (isset($filters['dis_id'])) {
            $this->requestedDisIds[] = $filters['dis_id'];
        }
        return $this->dispensation;
    }

    public function getAuditConfig(string $nitSec): array
    {
        return $this->auditConfig;
    }

    public function getClientDocuments(string $nitSec): array
    {
        return $this->clientDocuments;
    }

    public function getAttachments(string $disDetNro, string $nitSec, ?string $attachmentId = null): array
    {
        if ($attachmentId !== null) {
            return array_values(array_filter(
                $this->attachments,
                static fn(array $a): bool => (string) ($a['attachment_id'] ?? '') === (string) $attachmentId
            ));
        }
        return $this->attachments;
    }
}

final class RecordingStateStore extends AuditStateStore
{
    public int $docsTotal = 0;
    public bool $patchAuditResult = true;
    public bool $setAuditDocumentsTotalResult = true;
    public bool $registerDocumentResult = true;
    /** @var array<int,array{auditId:string,documentId:string,state:array<string,mixed>}> */
    public array $registeredDocuments = [];
    /** @var array<int,array<string,mixed>> */
    public array $patches = [];
    /** @var array<int,array{auditId:string,documentId:string,patch:array<string,mixed>}> */
    public array $rejectedDocuments = [];

    public function __construct()
    {
    }

    public function patchAudit(string $auditId, array $patch): bool
    {
        if (!$this->patchAuditResult) {
            return false;
        }

        $this->patches[] = $patch;
        return true;
    }

    public function markAuditStarted(string $auditId): bool
    {
        return true;
    }

    public function setAuditDocumentsTotal(string $auditId, int $total): bool
    {
        if (!$this->setAuditDocumentsTotalResult) {
            return false;
        }

        $this->docsTotal = $total;
        return true;
    }

    public function registerDocument(string $auditId, string $documentId, array $documentState): bool
    {
        if (!$this->registerDocumentResult) {
            return false;
        }

        $this->registeredDocuments[] = [
            'auditId'    => $auditId,
            'documentId' => $documentId,
            'state'      => $documentState,
        ];
        return true;
    }

    public function markDocumentRejected(string $auditId, string $documentId, array $patch = []): bool
    {
        $this->rejectedDocuments[] = [
            'auditId' => $auditId,
            'documentId' => $documentId,
            'patch' => $patch,
        ];
        return true;
    }
}

final class InMemoryPublisher extends AuditEventPublisher
{
    /** @var array<int,AuditEvent> */
    public array $published = [];

    public function __construct()
    {
    }

    public function publish(AuditEvent $event): string
    {
        $this->published[] = $event;
        return 'stream-' . count($this->published);
    }

    public function publishDeadLetter(AuditEvent $event): string
    {
        $this->published[] = $event;
        return 'dlq-' . count($this->published);
    }
}
