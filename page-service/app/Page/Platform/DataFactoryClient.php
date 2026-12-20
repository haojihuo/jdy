<?php

namespace App\Page\Platform;

use App\Page\Tenancy\CompanyContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * 调平台 datafactory-service，只读：数据流的输出表。
 *
 * 走的是仪表盘现在用的内部查询入口（DashboardOutputInternalController），带的头和网关一样
 * （DashboardRuntimeQueryController::dataFactoryClient：X-Company-Id、X-System-Id，请求体里 app_id = 系统号）。
 * datafactory 那边按「企业 + 系统」找数据流，别的企业、别的系统的数据流号找不到；数据流要启用、已发布、跑成功过才有输出表。
 */
class DataFactoryClient
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly string $baseUrl,
        private readonly int $timeout,
    ) {}

    /**
     * 输出表有哪些字段：[['code' => , 'label' => , 'type' => ], ...]。数据流不在、没发布、还没有输出表都返回 null。
     *
     * source_forms 是它用到了哪些表单（null = 数据工厂还是旧版，见 DataScope::flowIsOpen）；all_grouped = 结果全是汇总过的。
     *
     * @return array{name: string, fields: list<array{code: string, label: string, type: string}>, source_forms: list<array{system_id: int, column_id: int}>|null, all_grouped: bool}|null
     */
    public function fields(int $systemId, int $flowId): ?array
    {
        $companyId = $this->context->id();
        if ($systemId <= 0 || $flowId <= 0) {
            return null;
        }
        $key = "page:flow2:{$companyId}:{$systemId}:{$flowId}";
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $resp = $this->base($systemId)->get(
                $this->baseUrl."/api/v1/internal/data-factory/dashboard-query/flows/{$flowId}/fields",
                ['app_id' => $systemId]
            );
        } catch (ConnectionException) {
            return null;
        }
        if (! $resp->successful() || ! is_array($resp->json('fields'))) {
            return null;
        }
        $fields = [];
        foreach ($resp->json('fields') as $f) {
            if (is_array($f) && is_string($f['field_code'] ?? null) && $f['field_code'] !== '') {
                $fields[] = [
                    'code' => $f['field_code'],
                    'label' => (string) ($f['field_name'] ?? $f['field_code']),
                    'type' => (string) ($f['field_type'] ?? 'text'),
                ];
            }
        }
        $out = [
            'name' => (string) ($resp->json('flow_name') ?? ''),
            'fields' => $fields,
            'source_forms' => is_array($resp->json('source_forms')) ? $resp->json('source_forms') : null,
            'all_grouped' => $resp->json('all_grouped') === true,
        ];
        // 字段跟着数据流的设计变，只记一小会儿；旧版数据工厂的回答不记，它一更新就能用
        if ($out['source_forms'] !== null) {
            Cache::put($key, $out, 30);
        }

        return $out;
    }

    /**
     * 这个系统里现在能读的数据流（启用着、已发布、跑出过结果的）。给页面助手「看系统里有什么」用。
     * 走的是仪表盘选数据流时用的那个内部入口（DashboardOutputInternalController::flows）。读不到返回 null。
     *
     * @return list<array{flow_id: int, name: string, dataset: string, field_count: int, updated_at: string|null}>|null
     */
    public function flows(int $systemId): ?array
    {
        if ($systemId <= 0) {
            return null;
        }
        try {
            $resp = $this->base($systemId)->get(
                $this->baseUrl.'/api/v1/internal/data-factory/dashboard-query/flows',
                ['app_id' => $systemId, 'limit' => 100]
            );
        } catch (ConnectionException) {
            return null;
        }
        if (! $resp->successful() || ! is_array($resp->json('items'))) {
            return null;
        }
        $out = [];
        foreach ($resp->json('items') as $f) {
            if (is_array($f) && (int) ($f['flow_id'] ?? 0) > 0) {
                $out[] = [
                    'flow_id' => (int) $f['flow_id'],
                    'name' => (string) ($f['flow_name'] ?? ''),
                    'dataset' => (string) ($f['dataset_name'] ?? ''),
                    'field_count' => (int) ($f['field_count'] ?? 0),
                    'updated_at' => is_string($f['last_update_time'] ?? null) ? $f['last_update_time'] : null,
                ];
            }
        }

        return $out;
    }

    /**
     * 查输出表的行。$body 是 DashboardOutputInternalController::rows 认的那些键
     * （field_codes、filters、sort_field、sort_order、page、per_page）。
     *
     * @param  array<string, mixed>  $body
     * @return array{items: list<array<string, mixed>>, total: int, updated_at: string|null}
     */
    public function rows(int $systemId, int $flowId, array $body): array
    {
        try {
            $resp = $this->base($systemId)->asJson()->post(
                $this->baseUrl.'/api/v1/internal/data-factory/dashboard-query/rows',
                ['app_id' => $systemId, 'flow_id' => $flowId] + $body
            );
        } catch (ConnectionException) {
            throw new PlatformUnavailable('数据流的结果现在读不到，请稍后再试');
        }
        if (in_array($resp->status(), [404, 409, 422], true)) {
            // 数据流删了、停了、还没跑出结果，或者字段对不上
            throw new PlatformUnavailable('数据流现在没有可用的结果（没发布、还没跑过，或者字段变了）', 'stale');
        }
        if (! $resp->successful() || ! is_array($resp->json('items'))) {
            throw new PlatformUnavailable('数据流的结果现在读不到，请稍后再试');
        }

        return [
            'items' => array_values(array_filter($resp->json('items'), 'is_array')),
            'total' => (int) ($resp->json('total') ?? 0),
            'updated_at' => is_string($resp->json('last_update_time')) ? $resp->json('last_update_time') : null,
        ];
    }

    private function base(int $systemId): PendingRequest
    {
        if ($systemId <= 0) {
            throw new InvalidArgumentException('id must be positive');
        }

        return Http::timeout($this->timeout)->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $this->context->id(),
            'X-System-Id' => (string) $systemId,
        ]);
    }
}
