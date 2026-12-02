<?php

declare(strict_types=1);

namespace App\Services\Audit\Pipeline;

use App\Models\AttachmentsModel;
use App\Services\GoogleDriveAuthService;
use Core\Logger;
use Core\RedisClient;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/**
 * Servicio de descarga de adjuntos de dispensación para el pipeline de auditoría.
 *
 * Resuelve adjuntos BLOB/URL desde el modelo y entrega el contenido binario
 * en base64 al worker de descarga del pipeline.
 *
 * Contrato de retorno: array{mime:string, data:string (base64), duration_ms:int}
 */
class AttachmentDownloadService
{
    private const MIME_BY_EXTENSION = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        'zip' => 'application/zip',
    ];

    private AttachmentsModel $model;

    public function __construct(
        ?AttachmentsModel $model = null,
        private ?GoogleDriveAuthService $driveAuth = null,
        private readonly ?RedisClient $redis = null
    ) {
        $this->model = $model ?? new AttachmentsModel();
    }

    /**
     * @param string $attachmentId Identificador de adjunto
     * @param string $disDetNro Número de dispensación/factura
     * @param array<string,mixed>|null $metadata Metadatos físicos precalculados (opcional para evitar query redundante)
     * @return array{mime:string,data:string,duration_ms:int}
     * @throws AttachmentDownloadException
     */
    public function download(string $attachmentId, string $disDetNro, ?array $metadata = null): array
    {
        $start = microtime(true);
        $usedHint = is_array($metadata) && !empty($metadata['TipoAlmacenamiento']);
        $attachment = $usedHint ? $metadata : $this->findAttachmentRow($attachmentId, $disDetNro);

        if (!$attachment) {
            throw new AttachmentDownloadException(
                AttachmentDownloadException::SOURCE_NOT_FOUND,
                "Adjunto '{$attachmentId}' no encontrado para dispensación '{$disDetNro}'"
            );
        }

        try {
            return $this->fetchFromStorage($attachmentId, $disDetNro, $attachment, $start);
        } catch (AttachmentDownloadException $error) {
            if (
                !$usedHint
                || !in_array($error->reasonCode(), [
                    AttachmentDownloadException::SOURCE_EMPTY,
                    AttachmentDownloadException::SOURCE_NOT_FOUND,
                ], true)
            ) {
                throw $error;
            }

            return $this->retryWithFreshRow($attachmentId, $disDetNro, $attachment, $error, $start);
        }
    }

    /**
     * @param array<string,mixed> $attachment
     * @return array{mime:string,data:string,duration_ms:int}
     */
    private function fetchFromStorage(
        string $attachmentId,
        string $disDetNro,
        array $attachment,
        float $start
    ): array {
        $rawStorage = $attachment['TipoAlmacenamiento'] ?? '';

        return match (AttachmentStorageType::fromTransport($rawStorage)) {
            AttachmentStorageType::Url => $this->downloadFromDrive($attachment, $start),
            AttachmentStorageType::Blob => $this->downloadFromBlob($attachmentId, $disDetNro, $attachment, $start),
            null => throw new AttachmentDownloadException(
                AttachmentDownloadException::SOURCE_EMPTY,
                "Adjunto '{$attachmentId}' sin contenido (TipoAlmacenamiento='" . strtoupper(trim((string) $rawStorage)) . "')"
            ),
        };
    }

    /**
     * Reintenta una única vez con metadata fresca de SQL cuando el origen cambió entre orquestación y descarga.
     *
     * @param array<string,mixed> $staleRow
     * @return array{mime:string,data:string,duration_ms:int}
     */
    private function retryWithFreshRow(
        string $attachmentId,
        string $disDetNro,
        array $staleRow,
        AttachmentDownloadException $originalError,
        float $start
    ): array {
        $freshRow = $this->findAttachmentRow($attachmentId, $disDetNro);
        $freshKey = $freshRow !== null ? $this->storageKey($freshRow) : null;

        if ($freshKey === null || $freshKey === $this->storageKey($staleRow)) {
            throw $originalError;
        }

        Logger::info('AttachmentDownloadService: re-resolviendo adjunto por metadato obsoleto', [
            'attachment_id' => $attachmentId,
            'dis_det_nro' => $disDetNro,
            'previous_storage' => AttachmentStorageType::fromTransport($staleRow['TipoAlmacenamiento'] ?? '')?->value ?? 'UNKNOWN',
            'resolved_storage' => AttachmentStorageType::fromTransport($freshRow['TipoAlmacenamiento'] ?? '')?->value ?? 'UNKNOWN',
            'trigger_reason' => $originalError->reasonCode(),
        ]);

        return $this->fetchFromStorage($attachmentId, $disDetNro, $freshRow, $start);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function findAttachmentRow(string $attachmentId, string $disDetNro): ?array
    {
        $attachments = $this->model->getPhysicalAttachmentsByDisDetNro($disDetNro, attachmentId: $attachmentId);
        return $attachments[0] ?? null;
    }

    /**
     * @param array<string,mixed> $row
     */
    private function storageKey(array $row): ?string
    {
        return match (AttachmentStorageType::fromTransport($row['TipoAlmacenamiento'] ?? '')) {
            AttachmentStorageType::Blob => 'BLOB',
            AttachmentStorageType::Url => ($url = trim((string) ($row['AdjDisDocUrl'] ?? ''))) !== '' ? 'URL:' . $url : null,
            null => null,
        };
    }

    /**
     * @param array<string,mixed> $attachment
     * @return array{mime:string,data:string,duration_ms:int}
     */
    private function downloadFromDrive(array $attachment, float $start): array
    {
        $fileId = trim((string) ($attachment['AdjDisDocUrl'] ?? ''));
        if ($fileId === '') {
            throw new AttachmentDownloadException(
                AttachmentDownloadException::SOURCE_NOT_FOUND,
                'Adjunto URL sin identificador de Google Drive'
            );
        }

        $tmpPath = null;
        try {
            $this->driveAuth ??= new GoogleDriveAuthService(redis: $this->redis);
            $tmp = $this->driveAuth->downloadFileToTemp($fileId, 'adj_');
            $tmpPath = $tmp['path'] ?? null;

            $mime = mime_content_type($tmpPath) ?: 'application/octet-stream';
            $raw = file_get_contents($tmpPath);
            if ($raw === false) {
                throw new AttachmentDownloadException(
                    AttachmentDownloadException::EXTERNAL_TRANSFER_FAILED,
                    'No se pudo leer el archivo temporal de Google Drive'
                );
            }
            if ($raw === '') {
                throw new AttachmentDownloadException(
                    AttachmentDownloadException::SOURCE_EMPTY,
                    'Google Drive entregó un adjunto vacío'
                );
            }
            $data = base64_encode($raw);
        } catch (AttachmentDownloadException $error) {
            throw $error;
        } catch (Throwable $error) {
            $statusCode = $error instanceof RequestException ? $error->getResponse()?->getStatusCode() : null;
            if ($statusCode === 401) {
                $this->driveAuth?->clearCachedToken();
            }
            if ($statusCode === 404) {
                throw new AttachmentDownloadException(
                    AttachmentDownloadException::SOURCE_NOT_FOUND,
                    'El archivo no existe o no se tiene acceso en Google Drive: ' . $error->getMessage(),
                    $error
                );
            }

            throw new AttachmentDownloadException(
                AttachmentDownloadException::EXTERNAL_TRANSFER_FAILED,
                'Falló la transferencia del adjunto desde Google Drive',
                $error
            );
        } finally {
            try {
                if (is_string($tmpPath) && is_file($tmpPath)) {
                    unlink($tmpPath);
                }
            } catch (Throwable $cleanupError) {
                Logger::warning('No se pudo limpiar el temporal de Google Drive', [
                    'error_class' => $cleanupError::class,
                ]);
            }
        }

        $durationMs = $this->elapsedMs($start);
        Logger::info('AttachmentDownloadService: downloaded from Drive', [
            'file_id' => $fileId,
            'mime' => $mime,
            'duration_ms' => $durationMs,
        ]);

        return ['mime' => $mime, 'data' => $data, 'duration_ms' => $durationMs];
    }

    /**
     * @param array<string,mixed> $attachment Metadata row (para detectar MIME por nombre)
     * @return array{mime:string,data:string,duration_ms:int}
     */
    private function downloadFromBlob(
        string $attachmentId,
        string $disDetNro,
        array $attachment,
        float $start
    ): array {
        $blob = $this->model->getAttachmentBlobBytesByIdForDisDetNro($attachmentId, $disDetNro);
        if ($blob === null) {
            throw new AttachmentDownloadException(
                AttachmentDownloadException::SOURCE_NOT_FOUND,
                "BLOB no encontrado para adjunto '{$attachmentId}'"
            );
        }

        $raw = $blob['bytes'];
        $expectedSize = $blob['expected_size'];
        if ($expectedSize <= 0 || $raw === '') {
            throw new AttachmentDownloadException(
                AttachmentDownloadException::SOURCE_EMPTY,
                "BLOB vacío para adjunto '{$attachmentId}'"
            );
        }

        if (strlen($raw) !== $expectedSize) {
            throw new AttachmentDownloadException(
                AttachmentDownloadException::INCOMPLETE_TRANSFER,
                "Transferencia BLOB incompleta para adjunto '{$attachmentId}'"
            );
        }

        $mime = $this->resolveMime((string) ($attachment['AdjDisNom'] ?? ''), $raw);
        $durationMs = $this->elapsedMs($start);

        Logger::info('AttachmentDownloadService: downloaded from BLOB', [
            'attachment_id' => $attachmentId,
            'mime' => $mime,
            'size_bytes' => strlen($raw),
            'duration_ms' => $durationMs,
        ]);

        return ['mime' => $mime, 'data' => base64_encode($raw), 'duration_ms' => $durationMs];
    }

    private function resolveMime(string $fileName, string $bytes): string
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (isset(self::MIME_BY_EXTENSION[$ext])) {
            return self::MIME_BY_EXTENSION[$ext];
        }

        if (strlen($bytes) < 4) {
            return 'application/octet-stream';
        }

        $header = substr($bytes, 0, 16);
        return match (true) {
            str_starts_with($header, '%PDF') => 'application/pdf',
            str_starts_with($header, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($header, "\x89PNG") => 'image/png',
            str_starts_with($header, 'GIF87a'), str_starts_with($header, 'GIF89a') => 'image/gif',
            str_starts_with($header, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($header, "\x49\x49\x2A\x00"), str_starts_with($header, "\x4D\x4D\x00\x2A") => 'image/tiff',
            str_starts_with($header, 'PK') => 'application/zip',
            default => 'application/octet-stream',
        };
    }

    private function elapsedMs(float $start): int
    {
        return (int) ((microtime(true) - $start) * 1000);
    }
}
