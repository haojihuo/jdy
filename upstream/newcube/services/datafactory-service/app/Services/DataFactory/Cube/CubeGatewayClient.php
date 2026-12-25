<?php

namespace App\Services\DataFactory\Cube;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * datafactory-service HTTP client for company-service / forms-service (CUBE).
 * Does not forward CUBE ACL headers; company isolation is X-Company-Id only.
 */
final class CubeGatewayClient
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listApps(int $companyId): array
    {
        $payload = $this->getJson(
            $this->companyUrl().'/api/v1/system-apps',
            $companyId,
            [],
            (int) config('datafactory.company_timeout', 5),
            'cube.list_apps',
        );

        return $this->asList($payload);
    }

    /**
     * jdy2-close: states —— 这个系统不能再当来源时返回原因；能用返回 null。company-service 还没有这个接口时当作能用。
     */
    public function shutReason(int $companyId, int $systemId): ?string
    {
        try {
            $s = $this->getJson($this->companyUrl().'/api/v1/internal/jdy2/system-apps/states', $companyId, [], (int) config('datafactory.company_timeout', 5), 'cube.states');
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), '404')) {
                return null;
            }
            throw $e;
        }
        $name = (string) ($s['names'][$systemId] ?? '');
        $name = $name === '' ? "#{$systemId}" : "「{$name}」";

        return match (true) {
            in_array($systemId, (array) ($s['gone'] ?? []), true) => "来源系统{$name}已删除，这次没有更新，仍保留上一次的结果",
            in_array($systemId, (array) ($s['closed'] ?? []), true) => "来源系统{$name}已关闭，这次没有更新，仍保留上一次的结果",
            default => null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getApp(int $companyId, int $systemId): ?array
    {
        try {
            $payload = $this->getJson(
                $this->companyUrl().'/api/v1/system-apps/'.$systemId,
                $companyId,
                [],
                (int) config('datafactory.company_timeout', 5),
                'cube.get_app',
            );
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), '404')) {
                return null;
            }
            throw $e;
        }

        return is_array($payload) && ! array_is_list($payload) ? $payload : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listColumnTree(int $companyId, int $systemId): array
    {
        $payload = $this->getJson(
            $this->companyUrl().'/api/v1/system-apps/'.$systemId.'/columns/tree',
            $companyId,
            [],
            (int) config('datafactory.company_timeout', 5),
            'cube.list_column_tree',
        );

        return $this->asList($payload);
    }

    /**
     * Latest form designer definition + schema for a CUBE column.
     *
     * @return array{definition: array<string, mixed>, schema: array<string, mixed>}
     */
    public function getDesignerDefinition(int $companyId, int $systemId, int $columnId): array
    {
        $payload = $this->getJson(
            $this->formsUrl().'/api/v1/forms/designer/definitions',
            $companyId,
            ['system_id' => $systemId, 'column_id' => $columnId],
            (int) config('datafactory.forms_timeout', 15),
            'cube.get_definition',
            $systemId,
        );

        if (! is_array($payload)) {
            throw new RuntimeException('CUBE definition payload invalid');
        }
        $definition = is_array($payload['definition'] ?? null) ? $payload['definition'] : [];
        $schema = is_array($payload['schema'] ?? null) ? $payload['schema'] : [];

        return ['definition' => $definition, 'schema' => $schema];
    }

    /**
     * Form instances page. No X-Form-Access-Enforce: full company data.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function listInstances(
        int $companyId,
        int $definitionId,
        int $systemId,
        int $page,
        int $perPage,
        bool $includeSubformValues = false,
    ): array {
        $query = [
            'definition_id' => $definitionId,
            'page' => $page,
            'per_page' => $perPage,
        ];
        if ($includeSubformValues) {
            $query['include_subform_values'] = 1;
        }
        $payload = $this->getJson(
            $this->formsUrl().'/api/v1/forms/instances',
            $companyId,
            $query,
            (int) config('datafactory.forms_timeout', 15),
            'cube.list_instances',
            $systemId,
        );

        $items = $this->asList(is_array($payload) ? ($payload['items'] ?? []) : []);
        $pagination = is_array($payload) && is_array($payload['pagination'] ?? null)
            ? $payload['pagination']
            : [];

        return ['items' => $items, 'pagination' => $pagination];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|list<mixed>
     */
    private function getJson(
        string $url,
        int $companyId,
        array $query,
        int $timeout,
        string $logKey,
        int $systemId = 0,
    ): array {
        if ($companyId <= 0) {
            throw new RuntimeException('company_id is required');
        }

        $headers = [
            'X-Company-Id' => (string) $companyId,
        ];
        if ($systemId > 0) {
            $headers['X-System-Id'] = (string) $systemId;
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders($headers)
                ->get($url, $query);
        } catch (\Throwable $e) {
            Log::warning($logKey.'.exception', [
                'company_id' => $companyId,
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
            throw new RuntimeException('CUBE upstream unavailable: '.$e->getMessage(), 0, $e);
        }

        if ($response->status() === 404) {
            throw new RuntimeException('CUBE resource not found (404)');
        }

        if (! $response->successful()) {
            Log::warning($logKey.'.failed', [
                'company_id' => $companyId,
                'url' => $url,
                'status' => $response->status(),
                'body' => $this->clipBody($response),
            ]);
            throw new RuntimeException('CUBE upstream failed HTTP '.$response->status());
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new RuntimeException('CUBE upstream returned invalid JSON');
        }

        return $payload;
    }

    /**
     * @param  mixed  $payload
     * @return list<array<string, mixed>>
     */
    private function asList(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }
        $out = [];
        foreach ($payload as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    private function clipBody(Response $response): string
    {
        return mb_substr($response->body(), 0, 500);
    }

    private function companyUrl(): string
    {
        return rtrim((string) config('datafactory.company_url', ''), '/');
    }

    private function formsUrl(): string
    {
        return rtrim((string) config('datafactory.forms_url', ''), '/');
    }
}
