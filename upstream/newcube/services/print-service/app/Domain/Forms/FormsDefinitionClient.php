<?php

namespace App\Domain\Forms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 读取表单定义字段，供后续服务端打印渲染使用。
 */
class FormsDefinitionClient
{
    /**
     * @return list<array<string, mixed>>
     */
    public function fieldSchema(
        int $companyId,
        int $systemId,
        int $columnId,
        ?string $authorization = null,
    ): array {
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return [];
        }

        try {
            $response = Http::withHeaders($this->headers($companyId, $systemId, $authorization))
                ->timeout(15)
                ->get($this->baseUrl().'/api/v1/forms/designer/definitions', [
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                ]);
        } catch (\Throwable $exception) {
            Log::warning('print-service failed to read form definition', [
                'company_id' => $companyId,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'error' => $exception->getMessage(),
            ]);

            return [];
        }

        if (! $response->ok()) {
            Log::warning('print-service form definition request failed', [
                'company_id' => $companyId,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'status' => $response->status(),
            ]);

            return [];
        }

        $fieldSchema = $response->json('schema.fieldSchema');

        return is_array($fieldSchema)
            ? array_values(array_filter($fieldSchema, 'is_array'))
            : [];
    }

    /**
     * @return array<string, string>
     */
    private function headers(int $companyId, int $systemId, ?string $authorization): array
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Company-Id' => (string) $companyId,
            'X-System-Id' => (string) $systemId,
        ];

        if (is_string($authorization) && trim($authorization) !== '') {
            $headers['Authorization'] = $authorization;
        }

        return $headers;
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.forms.url', 'http://forms-nginx'), '/');
    }
}
