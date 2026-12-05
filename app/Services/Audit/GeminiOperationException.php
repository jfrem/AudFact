<?php

declare(strict_types=1);

namespace App\Services\Audit;

final class GeminiOperationException extends \RuntimeException
{
    public function __construct(
        public readonly string $operation,
        public readonly int $httpCode = 0,
        public readonly int $retryAfterMs = 0,
        public readonly ?string $documentRejectionReason = null,
        public readonly int $durationMs = 0,
        public readonly bool $unknownResult = false,
        public readonly ?string $detail = null
    ) {
        parent::__construct('gemini_operation_failed', $httpCode);
    }

    /** Contexto diagnóstico seguro (sin URLs, cuerpos crudos ni datos clínicos). */
    public function context(): array
    {
        return array_filter([
            'operation' => $this->operation,
            'http_status' => $this->httpCode,
            'unknown_result' => $this->unknownResult,
            'duration_ms' => $this->durationMs,
            'retry_after_ms' => $this->retryAfterMs > 0 ? $this->retryAfterMs : null,
            'detail' => is_string($this->detail) && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $this->detail) === 1
                ? $this->detail
                : null,
            'document_rejection_reason' => $this->documentRejectionReason,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
