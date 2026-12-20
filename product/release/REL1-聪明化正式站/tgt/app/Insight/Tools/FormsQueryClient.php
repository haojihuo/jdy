<?php

namespace App\Insight\Tools;

use App\Insight\Access\FormAccess;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * forms-service 的几个只读查询接口。
 *
 * - internal/dashboard-query/*：不套 data_scope，只给「能看全部数据」的提问者用；
 * - forms/instances/query：套 X-Form-* 头，给范围受限的提问者拉可见行。
 *
 * 这里只做 HTTP 与错误翻译，不碰业务；所有方法都是只读 POST（查询条件太长放不进 query string）。
 */
class FormsQueryClient
{
    public const TIMEOUT = 15;

    public function __construct(
        private readonly int $companyId,
        private readonly int $userId,
        private readonly int $systemAppId,
    ) {}

    /** @return array<string, mixed> {categories, periods, series, totals, comparison} */
    public function aggregate(int $definitionId, array $payload): array
    {
        return $this->post('/api/v1/internal/forms/dashboard-query/aggregate', ['definition_id' => $definitionId] + $payload);
    }

    /** @return array<string, mixed> {items, page, per_page, total, has_more, summary} */
    public function table(int $definitionId, array $payload): array
    {
        return $this->post('/api/v1/internal/forms/dashboard-query/table', ['definition_id' => $definitionId] + $payload);
    }

    /** @return list<array<string, string>> rows */
    public function distinct(int $definitionId, array $payload): array
    {
        $result = $this->post('/api/v1/internal/forms/dashboard-query/field-distinct', ['definition_id' => $definitionId] + $payload);

        return is_array($result['rows'] ?? null) ? $result['rows'] : [];
    }

    /**
     * 按提问者数据范围拉实例（公共接口 + X-Form-* 头）。
     *
     * @return array<string, mixed> {items, pagination}
     */
    public function scopedQuery(int $definitionId, FormAccess $access, array $payload): array
    {
        return $this->post(
            '/api/v1/forms/instances/query',
            ['definition_id' => $definitionId] + $this->scopeParams($definitionId) + $payload,
            $access->toFormHeaders(),
        );
    }

    /** @var array<int, int> definition_id → column_id（本次请求内缓存，0 = 查不到） */
    private array $columnByDefinition = [];

    /**
     * 带权限头（X-Form-Access-Enforce）直连 forms-service 时，要把 definition 真正所属的应用和栏目一并带上：
     * forms-service 的栏目核对（Jdy2FormAccessColumnGuard）会拿这两个参数和 definition 的真实归属比对，
     * 网关转发时由网关补，本服务是直连，以前不带，于是问数的明细 / 计数全部 403（复核 R3-01）。
     * 栏目号取自语义卡（与算权限头用的是同一张卡）；查不到卡就两个都不带，不传半截。
     *
     * @return array<string, int>
     */
    private function scopeParams(int $definitionId): array
    {
        if (! array_key_exists($definitionId, $this->columnByDefinition)) {
            $this->columnByDefinition[$definitionId] = (int) (\App\Models\AiFormSemantic::query()
                ->where('company_id', $this->companyId)
                ->where('system_app_id', $this->systemAppId)
                ->where('definition_id', $definitionId)
                ->value('column_id') ?? 0);
        }
        $columnId = $this->columnByDefinition[$definitionId];

        return $columnId > 0 ? ['system_id' => $this->systemAppId, 'column_id' => $columnId] : [];
    }

    /**
     * 把可见行一页页拉完（上限 $maxRows），给本地聚合用。
     *
     * @return array{items: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public function scopedAll(int $definitionId, FormAccess $access, array $payload, int $maxRows): array
    {
        $items = [];
        $page = 1;
        $total = 0;
        $perPage = 200;

        do {
            $result = $this->scopedQuery($definitionId, $access, $payload + ['page' => $page, 'per_page' => $perPage]);
            $chunk = is_array($result['items'] ?? null) ? $result['items'] : [];
            $total = (int) ($result['pagination']['total'] ?? count($chunk));

            foreach ($chunk as $item) {
                $items[] = $item;
            }

            $page++;
        } while ($chunk !== [] && count($items) < min($total, $maxRows) && $page <= 50);

        if (count($items) > $maxRows) {
            $items = array_slice($items, 0, $maxRows);
        }

        return ['items' => $items, 'total' => $total, 'truncated' => $total > count($items)];
    }

    /**
     * @param  array<string, string>  $extraHeaders
     * @return array<string, mixed>
     *
     * @throws ToolException
     */
    private function post(string $path, array $payload, array $extraHeaders = []): array
    {
        try {
            $response = $this->client()->withHeaders($extraHeaders)->post(
                rtrim((string) config('atomic.forms_url'), '/').$path,
                $payload,
            );
        } catch (ConnectionException $e) {
            throw new ToolException('表单服务暂时不可达，请稍后再试。', 'forms_unreachable', $e->getMessage());
        }

        return $this->decode($response, $path);
    }

    private function client(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT)
            ->acceptJson()
            ->withHeaders([
                'X-Company-Id' => (string) $this->companyId,
                'X-User-Id' => (string) $this->userId,
                'X-System-Id' => (string) $this->systemAppId,
            ] + \App\Support\ServiceAuth::token());
    }

    /** @return array<string, mixed> */
    private function decode(Response $response, string $path): array
    {
        if ($response->status() === 422 && ($response->json('code') === 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED')) {
            throw new ToolException('分组太多（超过服务端上限），请加筛选条件或改用更粗的粒度 / TopN。', 'too_many_groups');
        }

        if ($response->status() === 422) {
            throw new ToolException('查询参数不被接受：'.$this->errorText($response), 'invalid_query');
        }

        if ($response->status() === 404) {
            throw new ToolException('表单定义不存在或已删除。', 'not_found');
        }

        if ($response->status() === 403) {
            throw new ToolException('没有权限查看这张表单的数据。', 'forbidden');
        }

        if ($response->failed()) {
            throw new ToolException('表单服务返回错误（HTTP '.$response->status().'）：'.$this->errorText($response), 'upstream_error');
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function errorText(Response $response): string
    {
        $json = $response->json();
        if (is_array($json)) {
            $parts = [];
            foreach (['message', 'error'] as $k) {
                if (isset($json[$k]) && is_string($json[$k])) {
                    $parts[] = $json[$k];
                }
            }
            if (is_array($json['errors'] ?? null)) {
                foreach ($json['errors'] as $field => $msgs) {
                    $parts[] = $field.': '.implode('; ', (array) $msgs);
                }
            }
            if ($parts !== []) {
                return mb_substr(implode(' | ', $parts), 0, 300);
            }
        }

        return mb_substr((string) $response->body(), 0, 300);
    }
}
