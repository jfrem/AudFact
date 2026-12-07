<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\AuditConfigModel;
use Core\Response;

/**
 * API REST para leer y reemplazar la configuración de auditoría por cliente.
 */
class AuditConfigController extends Controller
{
    /** Campos técnicos internos que la UI nunca debe permitir configurar */
    private const EXCLUDED_FIELDS = ['FacSec', 'NitSec'];

    /** Severidades válidas para campos auditables */
    private const VALID_SEVERITIES = ['ALTA', 'MEDIA', 'BAJA'];

    /** Límite de caracteres por campo de regla semántica configurable por cliente */
    private const MAX_SEMANTIC_RULE_LENGTH = 4000;

    public function __construct()
    {
        $this->model = new AuditConfigModel();
    }

    // -------------------------------------------------------------------------
    // GET /audit/field-catalog
    // -------------------------------------------------------------------------

    public function catalog(): void
    {
        $rows = $this->model->getCatalog();
        $catalog = array_map(fn(array $row) => [
            'campoNombre' => $row['CampoNombre'],
            'codigoCampo' => $row['CodigoCampo'],
            'tipoCampo'   => $row['TipoCampo'],
            'tipoDato'    => $row['TipoDato'] !== null ? strtolower(trim($row['TipoDato'])) : null,
            'descripcion' => $row['Descripcion'],
            'severidad'   => $row['Severidad'],
            'esVisual'    => (bool) $row['EsVisual'],
        ], $rows);
        Response::success($catalog, 'Catálogo de campos auditables');
    }

    // -------------------------------------------------------------------------
    // GET /clients/{clientId}/audit-config
    // -------------------------------------------------------------------------

    /**
     * Retorna la configuración de auditoría del cliente.
     * Si el cliente no tiene configuración guardada aún, retorna 404.
     */
    public function show(string $clientId): void
    {
        $this->validateArray(['clientId' => $clientId], [
            'clientId' => 'required|integer|min_value:1',
        ]);

        $config = $this->model->getConfig($clientId);

        if ($config === null) {
            Response::error(
                'Este cliente no tiene configuración de auditoría. '
                    . 'Usa POST con una factura de muestra para inicializarlo.',
                404
            );
        }

        Response::success($config, 'Configuración de auditoría recuperada');
    }

    // -------------------------------------------------------------------------
    // POST /clients/{clientId}/audit-config
    // -------------------------------------------------------------------------

    /**
     * Guarda (o reemplaza completamente) la configuración de un cliente.
     *
     * La UI envía SOLO los campos en ON (toggles activos).
     * Esta operación hace DELETE + INSERT — es un reemplazo total, no un merge parcial.
     */
    public function save(string $clientId): void
    {
        $this->validateArray(['clientId' => $clientId], [
            'clientId' => 'required|integer|min_value:1',
        ]);

        $body = $this->getBody();

        if (!isset($body['fields']) || !is_array($body['fields'])) {
            Response::error(
                'El campo "fields" es requerido y debe ser un array.',
                422
            );
        }

        if (!array_key_exists('systemPrompt', $body)) {
            Response::error(
                'El campo "systemPrompt" es requerido. Envíe null o un string vacío si desea eliminar el prompt existente.',
                422
            );
        }

        if ($body['systemPrompt'] !== null && !is_string($body['systemPrompt'])) {
            Response::error(
                'El campo "systemPrompt" debe ser null o un string.',
                422
            );
        }

        $systemPrompt = null;
        if (is_string($body['systemPrompt'])) {
            $trimmed = trim($body['systemPrompt']);
            $systemPrompt = $trimmed !== '' ? $trimmed : null;
        }

        $factorConv = (bool) ($body['factorConv'] ?? false);

        $diasVigencia = $body['diasVigencia'] ?? null;
        if ($diasVigencia !== null) {
            // No convertir booleanos o decimales JSON en días válidos.
            $validatedDays = is_int($diasVigencia) || is_string($diasVigencia)
                ? filter_var($diasVigencia, FILTER_VALIDATE_INT)
                : false;
            if ($validatedDays === false || $validatedDays < 1 || $validatedDays > 365) {
                Response::error(
                    'El campo "diasVigencia" debe ser un número entero entre 1 y 365 días.',
                    422
                );
            }
            $diasVigencia = $validatedDays;
        }

        $semanticRules = [];
        foreach (['semanticProductRules', 'semanticPersonRules'] as $key) {
            if (array_key_exists($key, $body)) {
                $semanticRules[$key] = $this->validateSemanticRule($body[$key], $key);
            }
        }

        $sanitizedFields = $this->sanitizeFields($body['fields']);

        if ($semanticRules !== []) {
            $this->model->saveConfig($clientId, $sanitizedFields, $systemPrompt, $factorConv, $diasVigencia, $semanticRules);
        } else {
            $this->model->saveConfig($clientId, $sanitizedFields, $systemPrompt, $factorConv, $diasVigencia);
        }

        Response::success(
            ['fieldCount' => count($sanitizedFields)],
            'Configuración de auditoría guardada correctamente'
        );
    }

    private function validateSemanticRule(mixed $raw, string $key): ?string
    {
        if ($raw !== null && !is_string($raw)) {
            Response::error("El campo \"{$key}\" debe ser null o un string.", 422);
        }

        $trimmed = is_string($raw) ? trim($raw) : '';
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_SEMANTIC_RULE_LENGTH) {
            Response::error(
                sprintf('El campo "%s" excede el máximo de %d caracteres.', $key, self::MAX_SEMANTIC_RULE_LENGTH),
                422
            );
        }

        return $trimmed;
    }

    // -------------------------------------------------------------------------
    // PRIVADOS
    // -------------------------------------------------------------------------

    /**
     * Valida y sanitiza el array de campos del payload.
     * - Rechaza campos excluidos (FacSec, NitSec).
     * - Valida contra el catálogo SQL.
     * - Acepta description y severity para todos los campos.
     * - Limita CampoNombre a 100 caracteres alfanuméricos+guiones.
     *
     * @param  array $rawFields Body['fields'] sin sanitizar
     * @return array            Campos válidos listos para insertar
     */
    private function sanitizeFields(array $rawFields): array
    {
        $sanitized = [];
        $errors    = [];

        foreach ($rawFields as $idx => $field) {
            $pos = $idx + 1;

            if (!is_array($field)) {
                $errors[] = "Campo #{$pos}: debe ser un objeto.";
                continue;
            }

            try {
                $docId          = $this->sanitizeDocId($field);
                $campoNombre    = $this->sanitizeCampoNombre($field);
                $aplicaServicio = $this->sanitizeAplicaServicio($field);
            } catch (\InvalidArgumentException $exception) {
                $errors[] = "Campo #{$pos}: {$exception->getMessage()}";
                continue;
            }

            $description = isset($field['description']) && is_string($field['description'])
                ? trim($field['description'])
                : null;
            if ($description === '') {
                $description = null;
            }

            $sanitized[] = [
                'docId'          => $docId,
                'campoNombre'    => $campoNombre,
                'orden'          => (int) ($field['orden'] ?? 0),
                'description'    => $description,
                'severity'       => $this->sanitizeSeverity($field),
                'aplicaServicio' => $aplicaServicio,
                'esMultiItem'    => (bool) ($field['esMultiItem'] ?? false),
            ];
        }

        if (!empty($errors)) {
            Response::error('Errores en los campos enviados', 422, $errors);
        }

        return $sanitized;
    }

    private function sanitizeDocId(array $field): int
    {
        if (!isset($field['docId']) || !is_numeric($field['docId'])) {
            throw new \InvalidArgumentException("'docId' requerido y numérico.");
        }

        return (int) $field['docId'];
    }

    private function sanitizeCampoNombre(array $field): string
    {
        if (empty($field['campoNombre']) || !is_string($field['campoNombre'])) {
            throw new \InvalidArgumentException("'campoNombre' requerido.");
        }

        $campoNombre = trim($field['campoNombre']);

        if (in_array($campoNombre, self::EXCLUDED_FIELDS, true)) {
            throw new \InvalidArgumentException("'{$campoNombre}' no es auditable.");
        }

        if (!preg_match('/^[A-Za-z0-9_.\-]{1,100}$/', $campoNombre)) {
            throw new \InvalidArgumentException("'{$campoNombre}' contiene caracteres inválidos.");
        }

        if (!$this->model->catalogFieldExists($campoNombre)) {
            throw new \InvalidArgumentException("'campoNombre' no existe en el catálogo de campos.");
        }

        return $campoNombre;
    }

    private function sanitizeSeverity(array $field): string
    {
        $severity = isset($field['severity']) && is_string($field['severity'])
            ? strtoupper(trim($field['severity']))
            : 'ALTA';

        if (!in_array($severity, self::VALID_SEVERITIES, true)) {
            $severity = 'ALTA';
        }

        return strtolower($severity);
    }

    private function sanitizeAplicaServicio(array $field): string
    {
        $aplica = isset($field['aplicaServicio']) && is_string($field['aplicaServicio'])
            ? strtoupper(trim($field['aplicaServicio']))
            : 'TODOS';

        if ($aplica === '') {
            $aplica = 'TODOS';
        }

        if (!preg_match('/^[A-Za-z0-9_\-]{1,20}$/', $aplica)) {
            throw new \InvalidArgumentException("'aplicaServicio' contiene caracteres inválidos.");
        }

        return $aplica;
    }
}
