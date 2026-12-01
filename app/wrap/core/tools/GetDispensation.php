<?php

namespace App\wrap\core\tools;

use App\wrap\core\ApiClient;

class GetDispensation
{
    public function __construct(private readonly ?ApiClient $client = null)
    {
    }

    public function execute(array $params): array
    {
        $disDetNro = trim((string) ($params['DisDetNro'] ?? ''));
        if ($disDetNro === '') {
            return ['success' => false, 'status' => 400, 'error' => 'DisDetNro es requerido'];
        }

        $payload = ['DisDetNro' => $disDetNro];
        $disId = trim((string) ($params['DisId'] ?? ''));
        if ($disId !== '') {
            $payload['DisId'] = $disId;
        }

        return ($this->client ?? new ApiClient())->post('/dispensation', $payload);
    }
}
