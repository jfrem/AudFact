<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Audit\Pipeline;

use App\Models\AttachmentsModel;
use App\Services\Audit\Pipeline\AttachmentDownloadException;
use App\Services\Audit\Pipeline\AttachmentDownloadService;
use App\Services\GoogleDriveAuthService;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class AttachmentDownloadServiceTest extends TestCase
{
    public function testClassifiesGoogleDrive404AsSourceNotFound(): void
    {
        $driveAuth = $this->createMock(GoogleDriveAuthService::class);
        $driveAuth->expects(self::once())
            ->method('downloadFileToTemp')
            ->willThrowException(new ClientException(
                'File not found',
                new Request('GET', 'files/101'),
                new Response(404)
            ));

        $model = $this->createMock(AttachmentsModel::class);

        $service = new AttachmentDownloadService(
            model: $model,
            driveAuth: $driveAuth
        );

        $metadata = [
            'AdjDisId' => 101,
            'AdjDisNom' => 'formula.pdf',
            'AdjDisDocUrl' => 'drive-id-101',
            'TipoAlmacenamiento' => 'URL',
        ];

        try {
            $service->download('101', 'T38250701547', $metadata);
            self::fail('Se esperaba AttachmentDownloadException');
        } catch (AttachmentDownloadException $e) {
            self::assertSame(AttachmentDownloadException::SOURCE_NOT_FOUND, $e->reasonCode());
            self::assertFalse($e->retryable(), 'El error 404 no debe ser reintentable');
        }
    }

    public function testClassifiesGoogleDrive403AsRetryableExternalTransfer(): void
    {
        $driveAuth = $this->createMock(GoogleDriveAuthService::class);
        $driveAuth->expects(self::once())
            ->method('downloadFileToTemp')
            ->willThrowException(new ClientException(
                'User Rate Limit Exceeded',
                new Request('GET', 'files/102'),
                new Response(403)
            ));

        $model = $this->createMock(AttachmentsModel::class);

        $service = new AttachmentDownloadService(
            model: $model,
            driveAuth: $driveAuth
        );

        $metadata = [
            'AdjDisId' => 102,
            'AdjDisNom' => 'formula.pdf',
            'AdjDisDocUrl' => 'drive-id-102',
            'TipoAlmacenamiento' => 'URL',
        ];

        try {
            $service->download('102', 'T38250701547', $metadata);
            self::fail('Se esperaba AttachmentDownloadException');
        } catch (AttachmentDownloadException $e) {
            self::assertSame(AttachmentDownloadException::EXTERNAL_TRANSFER_FAILED, $e->reasonCode());
            self::assertTrue($e->retryable(), 'El error 403 por cuota debe ser reintentable con backoff');
        }
    }

    public function testPurgesTokenOnGoogleDrive401AndClassifiesRetryable(): void
    {
        $driveAuth = $this->createMock(GoogleDriveAuthService::class);
        $driveAuth->expects(self::once())
            ->method('clearCachedToken');
        $driveAuth->expects(self::once())
            ->method('downloadFileToTemp')
            ->willThrowException(new ClientException(
                'Unauthorized token',
                new Request('GET', 'files/103'),
                new Response(401)
            ));

        $model = $this->createMock(AttachmentsModel::class);

        $service = new AttachmentDownloadService(
            model: $model,
            driveAuth: $driveAuth
        );

        $metadata = [
            'AdjDisId' => 103,
            'AdjDisNom' => 'formula.pdf',
            'AdjDisDocUrl' => 'drive-id-103',
            'TipoAlmacenamiento' => 'URL',
        ];

        try {
            $service->download('103', 'T38250701547', $metadata);
            self::fail('Se esperaba AttachmentDownloadException');
        } catch (AttachmentDownloadException $e) {
            self::assertSame(AttachmentDownloadException::EXTERNAL_TRANSFER_FAILED, $e->reasonCode());
            self::assertTrue($e->retryable(), 'El error 401 debe invalidar token y reintentar');
        }
    }

    public function testNonHttpExceptionWithCode404ClassifiedAsExternalTransferFailed(): void
    {
        $driveAuth = $this->createMock(GoogleDriveAuthService::class);
        $driveAuth->expects(self::once())
            ->method('downloadFileToTemp')
            ->willThrowException(new \RuntimeException('Non-HTTP exception with 404 code', 404));

        $model = $this->createMock(AttachmentsModel::class);

        $service = new AttachmentDownloadService(
            model: $model,
            driveAuth: $driveAuth
        );

        $metadata = [
            'AdjDisId' => 105,
            'AdjDisNom' => 'formula.pdf',
            'AdjDisDocUrl' => 'drive-id-105',
            'TipoAlmacenamiento' => 'URL',
        ];

        try {
            $service->download('105', 'T38250701547', $metadata);
            self::fail('Se esperaba AttachmentDownloadException');
        } catch (AttachmentDownloadException $e) {
            // Demuestra que el fallback a getCode() fue retirado y no se clasifica erróneamente como SOURCE_NOT_FOUND
            self::assertSame(AttachmentDownloadException::EXTERNAL_TRANSFER_FAILED, $e->reasonCode());
            self::assertTrue($e->retryable());
        }
    }

    public function testNonHttpExceptionWithCode401DoesNotPurgeToken(): void
    {
        $driveAuth = $this->createMock(GoogleDriveAuthService::class);
        $driveAuth->expects(self::never())
            ->method('clearCachedToken');
        $driveAuth->expects(self::once())
            ->method('downloadFileToTemp')
            ->willThrowException(new \RuntimeException('Non-HTTP exception with 401 code', 401));

        $model = $this->createMock(AttachmentsModel::class);

        $service = new AttachmentDownloadService(
            model: $model,
            driveAuth: $driveAuth
        );

        $metadata = [
            'AdjDisId' => 106,
            'AdjDisNom' => 'formula.pdf',
            'AdjDisDocUrl' => 'drive-id-106',
            'TipoAlmacenamiento' => 'URL',
        ];

        try {
            $service->download('106', 'T38250701547', $metadata);
            self::fail('Se esperaba AttachmentDownloadException');
        } catch (AttachmentDownloadException $e) {
            self::assertSame(AttachmentDownloadException::EXTERNAL_TRANSFER_FAILED, $e->reasonCode());
        }
    }

    public function testThrowsSourceEmptyWhenStorageTypeIsSinDocumentos(): void
    {
        $model = $this->createMock(AttachmentsModel::class);
        $service = new AttachmentDownloadService(model: $model);

        $metadata = [
            'AdjDisId' => 107,
            'AdjDisNom' => 'sin_doc.pdf',
            'AdjDisDocUrl' => null,
            'TipoAlmacenamiento' => 'SIN_DOCUMENTOS',
        ];

        try {
            $service->download('107', 'T38250701547', $metadata);
            self::fail('Se esperaba AttachmentDownloadException');
        } catch (AttachmentDownloadException $e) {
            self::assertSame(AttachmentDownloadException::SOURCE_EMPTY, $e->reasonCode());
            self::assertStringContainsString("TipoAlmacenamiento='SIN_DOCUMENTOS'", $e->getMessage());
        }
    }

    public function testShortCircuitsModelQueryWhenPrecalculatedMetadataProvided(): void
    {
        $model = $this->createMock(AttachmentsModel::class);
        $model->expects(self::never())
            ->method('getPhysicalAttachmentsByDisDetNro');
        $model->expects(self::once())
            ->method('getAttachmentBlobBytesByIdForDisDetNro')
            ->with('104', 'T38250701547')
            ->willReturn(['bytes' => '%PDF-sample', 'expected_size' => 11]);

        $service = new AttachmentDownloadService(model: $model);

        $metadata = [
            'AdjDisId' => 104,
            'AdjDisNom' => 'formula.pdf',
            'AdjDisDocUrl' => null,
            'TipoAlmacenamiento' => 'BLOB',
            'BlobSize' => 11,
        ];

        $doc = $service->download('104', 'T38250701547', $metadata);
        self::assertSame('application/pdf', $doc['mime']);
        self::assertSame('%PDF-sample', base64_decode($doc['data'], true));
    }

    public function testRecoversViaFreshSqlLookupWhenBlobHintMigratedToDriveUrl(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'audfact_test_pdf_');
        self::assertIsString($tmpFile);
        file_put_contents($tmpFile, "%PDF-1.4\nmigrated-to-drive");

        try {
            $model = $this->createMock(AttachmentsModel::class);
            $model->expects(self::once())
                ->method('getAttachmentBlobBytesByIdForDisDetNro')
                ->with('3', 'D74261100479')
                ->willReturn(['bytes' => '', 'expected_size' => 0]);
            $model->expects(self::once())
                ->method('getPhysicalAttachmentsByDisDetNro')
                ->with('D74261100479', null, '3')
                ->willReturn([[
                    'AdjDisId' => '3',
                    'AdjDisNom' => 'VALIDADOR DE DERECHOS',
                    'AdjDisDocUrl' => 'drive-migrated-123',
                    'TipoAlmacenamiento' => 'URL',
                ]]);

            $driveAuth = $this->createMock(GoogleDriveAuthService::class);
            $driveAuth->expects(self::once())
                ->method('downloadFileToTemp')
                ->with('drive-migrated-123', 'adj_')
                ->willReturn(['path' => $tmpFile]);

            $service = new AttachmentDownloadService(model: $model, driveAuth: $driveAuth);

            $staleMetadata = [
                'TipoAlmacenamiento' => 'BLOB',
                'AdjDisDocUrl' => null,
                'AdjDisNom' => 'VALIDADOR DE DERECHOS',
            ];

            $doc = $service->download('3', 'D74261100479', $staleMetadata);

            self::assertSame("%PDF-1.4\nmigrated-to-drive", base64_decode($doc['data'], true));
            self::assertFileDoesNotExist($tmpFile);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    public function testDoesNotRetryBlobDownloadWhenFreshSqlLookupStillReportsBlob(): void
    {
        $model = $this->createMock(AttachmentsModel::class);
        $model->expects(self::once())
            ->method('getAttachmentBlobBytesByIdForDisDetNro')
            ->with('3', 'D74261100479')
            ->willReturn(['bytes' => '', 'expected_size' => 0]);
        $model->expects(self::once())
            ->method('getPhysicalAttachmentsByDisDetNro')
            ->with('D74261100479', null, '3')
            ->willReturn([[
                'AdjDisId' => '3',
                'AdjDisNom' => 'VALIDADOR DE DERECHOS',
                'AdjDisDocUrl' => null,
                'TipoAlmacenamiento' => 'BLOB',
            ]]);

        $service = new AttachmentDownloadService(model: $model);

        $staleMetadata = [
            'TipoAlmacenamiento' => 'BLOB',
            'AdjDisDocUrl' => null,
            'AdjDisNom' => 'VALIDADOR DE DERECHOS',
        ];

        try {
            $service->download('3', 'D74261100479', $staleMetadata);
            self::fail('Se esperaba AttachmentDownloadException::SOURCE_EMPTY');
        } catch (AttachmentDownloadException $e) {
            self::assertSame(AttachmentDownloadException::SOURCE_EMPTY, $e->reasonCode());
        }
    }

    public function testRecoversViaFreshSqlLookupWhenUrlHintReturns404AndSqlHasNewDriveId(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'audfact_test_pdf_');
        self::assertIsString($tmpFile);
        file_put_contents($tmpFile, "%PDF-1.4\nupdated-drive-id");

        try {
            $model = $this->createMock(AttachmentsModel::class);
            $model->expects(self::once())
                ->method('getPhysicalAttachmentsByDisDetNro')
                ->with('D74261100479', null, '2')
                ->willReturn([[
                    'AdjDisId' => '2',
                    'AdjDisNom' => 'FORMULA MEDICA',
                    'AdjDisDocUrl' => 'new-drive-id',
                    'TipoAlmacenamiento' => 'URL',
                ]]);

            $driveAuth = $this->createMock(GoogleDriveAuthService::class);
            $driveAuth->expects(self::exactly(2))
                ->method('downloadFileToTemp')
                ->willReturnCallback(static function (string $fileId) use ($tmpFile): array {
                    if ($fileId === 'old-drive-id') {
                        throw new ClientException('File not found', new Request('GET', 'files/old'), new Response(404));
                    }
                    self::assertSame('new-drive-id', $fileId);
                    return ['path' => $tmpFile];
                });

            $service = new AttachmentDownloadService(model: $model, driveAuth: $driveAuth);

            $staleMetadata = [
                'TipoAlmacenamiento' => 'URL',
                'AdjDisDocUrl' => 'old-drive-id',
                'AdjDisNom' => 'FORMULA MEDICA',
            ];

            $doc = $service->download('2', 'D74261100479', $staleMetadata);

            self::assertSame("%PDF-1.4\nupdated-drive-id", base64_decode($doc['data'], true));
            self::assertFileDoesNotExist($tmpFile);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    public function testDoesNotRequerySqlOnIncompleteTransferError(): void
    {
        $model = $this->createMock(AttachmentsModel::class);
        $model->expects(self::never())
            ->method('getPhysicalAttachmentsByDisDetNro');
        $model->expects(self::once())
            ->method('getAttachmentBlobBytesByIdForDisDetNro')
            ->willReturn(['bytes' => 'abc', 'expected_size' => 4]);

        $service = new AttachmentDownloadService(model: $model);

        try {
            $service->download('4', 'D74261100479', ['TipoAlmacenamiento' => 'BLOB', 'AdjDisNom' => 'acta.pdf']);
            self::fail('Se esperaba INCOMPLETE_TRANSFER');
        } catch (AttachmentDownloadException $e) {
            self::assertSame(AttachmentDownloadException::INCOMPLETE_TRANSFER, $e->reasonCode());
        }
    }

    public function testDoesNotRequerySqlTwiceWhenCalledWithoutMetadata(): void
    {
        $model = $this->createMock(AttachmentsModel::class);
        $model->expects(self::once())
            ->method('getPhysicalAttachmentsByDisDetNro')
            ->with('D74261100479', null, '3')
            ->willReturn([[
                'AdjDisId' => '3',
                'AdjDisNom' => 'VALIDADOR',
                'AdjDisDocUrl' => null,
                'TipoAlmacenamiento' => 'BLOB',
            ]]);
        $model->expects(self::once())
            ->method('getAttachmentBlobBytesByIdForDisDetNro')
            ->willReturn(['bytes' => '', 'expected_size' => 0]);

        $service = new AttachmentDownloadService(model: $model);

        try {
            $service->download('3', 'D74261100479');
            self::fail('Se esperaba SOURCE_EMPTY');
        } catch (AttachmentDownloadException $e) {
            self::assertSame(AttachmentDownloadException::SOURCE_EMPTY, $e->reasonCode());
        }
    }
}
