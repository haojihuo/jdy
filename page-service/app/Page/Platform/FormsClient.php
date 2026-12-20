<?php

namespace App\Page\Platform;

use App\Page\Tenancy\CompanyContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * 调平台 forms-service，只读。企业号只从 CompanyContext 取；系统号不大于 0 直接拒绝。
 *
 * 取记录走的是上游现成的 POST /api/v1/forms/instances/query（FormInstanceQueryService::queryPage：
 * 筛选、排序、翻页都在库里做，回总条数和记录号）。不带 X-Form-Access-Enforce 时表单服务按整个栏目的数据回
 * （FormInstancesController::parseAccessFromRequest 返回 null）；受限的人要带上 DataScope::form 给的权限头，只回他看得到的记录。
 * 「谁能看」不在这里定：页面能不能打开由 AccessGate 先查过，能看哪些记录和字段由 DataScope 定，能读哪张表单由数据清单定死。
 */
class FormsClient
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly string $baseUrl,
        private readonly int $timeout,
    ) {}

    /**
     * 表单定义的字段清单（设计器存的 fieldSchema，平铺、带 parentId）。
     * 一个定义号的内容不会变（每次保存都是新的定义号），可以缓存。取不到返回 null。
     *
     * @return list<array<string, mixed>>|null
     */
    public function fieldSchema(int $systemId, int $definitionId): ?array
    {
        $companyId = $this->context->id();
        if ($systemId <= 0 || $definitionId <= 0) {
            return null;
        }
        $key = "page:schema:{$companyId}:{$systemId}:{$definitionId}";
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $resp = $this->base($systemId)->get($this->baseUrl.'/api/v1/forms/designer/definitions', ['definition_id' => $definitionId]);
        } catch (ConnectionException) {
            return null;
        }
        if (! $resp->successful()) {
            return null;
        }
        $definition = $resp->json('definition');
        // 定义必须就是这个系统里的：别的系统的定义号不认
        if (is_array($definition) && isset($definition['system_id']) && (int) $definition['system_id'] !== $systemId) {
            return null;
        }
        $fields = $resp->json('schema.fieldSchema');
        if (! is_array($fields)) {
            return null;
        }
        $fields = array_values(array_filter($fields, 'is_array'));
        Cache::put($key, $fields, 600);

        return $fields;
    }

    /**
     * 这个栏目最新保存的那一版表单定义号（平台填单页用的就是它）。只认确实属于这个系统、这个栏目的定义；取不到返回 null。
     */
    public function latestDefinitionId(int $systemId, int $columnId): ?int
    {
        if ($systemId <= 0 || $columnId <= 0) {
            return null;
        }
        try {
            $resp = $this->base($systemId)->get($this->baseUrl.'/api/v1/forms/designer/definitions', ['system_id' => $systemId, 'column_id' => $columnId]);
        } catch (ConnectionException) {
            return null;
        }
        $definition = $resp->successful() ? $resp->json('definition') : null;
        if (! is_array($definition) || (int) ($definition['system_id'] ?? 0) !== $systemId || (int) ($definition['column_id'] ?? 0) !== $columnId) {
            return null;
        }
        $id = (int) ($definition['id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    /**
     * 定义属于哪个栏目：['system_id' => , 'column_id' => ]。取不到返回 null。
     *
     * @return array{system_id: int, column_id: int}|null
     */
    public function definitionScope(int $systemId, int $definitionId): ?array
    {
        if ($systemId <= 0 || $definitionId <= 0) {
            return null;
        }
        try {
            $resp = $this->base($systemId)->get($this->baseUrl.'/api/v1/forms/designer/definitions', ['definition_id' => $definitionId]);
        } catch (ConnectionException) {
            return null;
        }
        $definition = $resp->successful() ? $resp->json('definition') : null;
        if (! is_array($definition)) {
            return null;
        }

        return ['system_id' => (int) ($definition['system_id'] ?? 0), 'column_id' => (int) ($definition['column_id'] ?? 0)];
    }

    /**
     * 按字段查记录。$body 是 FormInstancesController::query 认的那些键
     * （definition_id、field_ids、filters、field_types、keyword、keyword_field_ids、sort_field、sort_order、page、per_page、status）。
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $access  按查看人取数时的权限头（DataScope::form）；空的就是整个栏目的数据，只能用来数条数或给不受限的人
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function query(int $systemId, array $body, array $access = []): array
    {
        try {
            $resp = $this->base($systemId)->withHeaders($access)->asJson()->post($this->baseUrl.'/api/v1/forms/instances/query', $body);
        } catch (ConnectionException) {
            throw new PlatformUnavailable('表单数据现在读不到，请稍后再试');
        }
        if (in_array($resp->status(), [404, 422], true)) {
            // 表单定义没了、字段对不上：是清单和表单现在的样子对不上，不是一时的故障
            throw new PlatformUnavailable('数据源对应的表单已经变了，需要重新保存页面', 'stale');
        }
        if (! $resp->successful() || ! is_array($resp->json('items'))) {
            throw new PlatformUnavailable('表单数据现在读不到，请稍后再试');
        }

        return [
            'items' => array_values(array_filter($resp->json('items'), 'is_array')),
            'total' => (int) ($resp->json('pagination.total') ?? 0),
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
