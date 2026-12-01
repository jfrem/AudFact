<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Services\Audit\Pipeline\AuditExecutionConfig;

/**
 * Ejecutor de homologación semántica agrupada sobre GeminiGateway.
 *
 * Única ruta productiva activa (ejecución durable v2): delega la construcción y
 * validación del contrato cerrado a SemanticBatchContract.
 */
final class SemanticMatchJudge
{
    private GeminiGateway $gateway;
    private SemanticBatchContract $contract;

    public function __construct(
        GeminiGateway $gateway,
        ?SemanticBatchContract $contract = null
    ) {
        $this->gateway = $gateway;
        $this->contract = $contract ?? new SemanticBatchContract();
    }

    /**
     * @param  array<int,array<string,mixed>> $pairs
     * @param  array<string,mixed>            $requestContext
     * @return array{results: array<string,array<string,mixed>>, request_metric: array<string,mixed>}
     */
    public function evaluateBatch(array $pairs, array $requestContext): array
    {
        $body = $this->contract->body($this->gateway, $pairs);
        if (strlen(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > AuditExecutionConfig::MAX_REQUEST_BYTES) {
            throw new \DomainException('semantic_input_too_large');
        }
        $response = $this->gateway->sendPrebuiltBody($body, $requestContext + ['task_type' => GeminiGateway::TASK_SEMANTIC_MATCH]);
        try {
            $results = $this->contract->validate($response, $pairs);
        } catch (GeminiOperationException|GeminiResponseException $error) {
            $this->gateway->invalidateTaskResponses(!($error instanceof GeminiResponseException && !$error->retryable()));
            throw $error;
        }
        return ['results' => $results, 'request_metric' => $response['X-Audit-Metrics'] ?? []];
    }
}
