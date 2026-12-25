<?php

namespace App\Site\Content;

use App\Site\Support\SiteException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 调平台 company-service / forms-service，只用现有接口（契约 §2：不改 forms-service）：
 *   company  GET /api/v1/internal/admin-perm/effective?user_id=       成员等级（super_admin / admin / employee）
 *            GET /api/v1/system-apps/{sys}/columns/{col}/publish        栏目现在发布的表单定义（要有设计权限的人的身份）
 *            GET /api/v1/system-apps/{sys}/columns/{col}/publish/effective-access、/api/v1/form-designer/maintain-access   某个人的数据 / 维护权限（XK）
 *            GET /api/v1/internal/companies/{id}/summary                企业状态（停用 → 官网维护页）
 *   forms    POST /api/v1/forms/instances/query                         读记录（同 page-service FormsClient 的约定：只带 X-Company-Id / X-System-Id）
 *            POST /api/v1/forms/instances                               留言写进企业指定的表单
 * 企业号一律由调用方显式传（站点的 company_id），不从请求里取；每个请求都带 X-Internal-Service-Token（INTERNAL_SERVICE_TOKEN）。
 */
class PlatformClient
{
    public function permissionLevel(int $companyId, int $userId): string
    {
        if ($companyId <= 0 || $userId <= 0) {
            return 'employee';
        }
        $ttl = (int) config('site.level_cache_seconds', 60);
        $fetch = function () use ($companyId, $userId): string {
            try {
                $resp = $this->company($companyId, $userId)->get($this->companyUrl('/api/v1/internal/admin-perm/effective'), ['user_id' => $userId]);
                $level = $resp->successful() ? (string) ($resp->json('permission_level') ?? '') : '';

                return in_array($level, ['super_admin', 'admin', 'employee'], true) ? $level : 'employee';
            } catch (Throwable $e) {
                Log::warning('site.company.level_failed', ['company_id' => $companyId, 'error' => class_basename($e)]);

                return 'employee';
            }
        };

        return $ttl > 0 ? Cache::remember("site:level:{$companyId}:{$userId}", $ttl, $fetch) : $fetch();
    }

    /** 栏目发布的表单定义号；没发布 / 没权限 / 问不到 → null */
    public function publishedDefinitionId(int $companyId, int $userId, int $systemId, int $columnId, ?float $seconds = null): ?int
    {
        if ($companyId <= 0 || $userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return null;
        }

        return Cache::remember("site:def:{$companyId}:{$userId}:{$systemId}:{$columnId}", 60, function () use ($companyId, $userId, $systemId, $columnId, $seconds): ?int {
            try {
                $resp = $this->company($companyId, $userId)->timeout($seconds ?? (int) config('site.http_timeout', 10))->get($this->companyUrl("/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish"));
                if (! $resp->successful()) {
                    return null;
                }
                $id = (int) ($resp->json('definition_id') ?? 0);
                if ($id > 0) {
                    return $id;
                }
                // FD7：上游发布弹窗与 ai-service / 官网内容开通都不传 definition_id（运行态按 {system_id, column_id} 取最新定义），
                // 发布记录里 definition_id 为空。只要有发布记录，就按栏目取最新定义。
                if ((int) ($resp->json('id') ?? 0) <= 0) {
                    return null;
                }
                $def = $this->forms($companyId, $systemId)->timeout($seconds ?? (int) config('site.http_timeout', 10))->get($this->formsUrl('/api/v1/forms/designer/definitions'), [
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                ]);
                $id = $def->successful() ? (int) ($def->json('definition.id') ?? $def->json('id') ?? 0) : 0;

                return $id > 0 ? $id : null;
            } catch (Throwable $e) {
                Log::warning('site.company.publish_failed', ['company_id' => $companyId, 'error' => class_basename($e)]);

                return null;
            }
        }) ?: null;
    }

    /**
     * 以这个人的身份看一张表单的发布信息。design = 他能不能搭建这张表单所在的系统（上游 FormPublishController::show 没有就回 403）。
     * 问不到抛 503：不能让「查不到」看起来像「没权限」，也不能放行。
     *
     * @return array{design: bool, definition_id: ?int}
     */
    public function publishInfo(int $companyId, int $userId, int $systemId, int $columnId): array
    {
        $none = ['design' => false, 'definition_id' => null];
        if ($companyId <= 0 || $userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return $none;
        }
        $resp = $this->ask($companyId, $userId, "/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish");
        if (in_array($resp->status(), [403, 404, 422], true)) {
            return $none;
        }
        $published = (int) ($resp->json('id') ?? 0) > 0 || (int) ($resp->json('definition_id') ?? 0) > 0;

        return ['design' => true, 'definition_id' => $published ? $this->publishedDefinitionId($companyId, $userId, $systemId, $columnId) : null];
    }

    /** 这个人有没有「表单设计器维护 / 发布」权限（超级管理员天然有） */
    public function canMaintain(int $companyId, int $userId): bool
    {
        if ($companyId <= 0 || $userId <= 0) {
            return false;
        }
        $resp = $this->ask($companyId, $userId, '/api/v1/form-designer/maintain-access');

        return $resp->successful() && $resp->json('access') === 'edit';
    }

    /**
     * 这个人对一张表单的数据权限，和数据列表、看板、自定义页面同一个来源（effective-access）。
     * headers 是查记录时带给表单服务的；不限的人是空的（按整个栏目给）。
     *
     * @return array{can_read: bool, headers: array<string, string>}
     */
    public function formAccess(int $companyId, int $userId, int $systemId, int $columnId): array
    {
        $none = ['can_read' => false, 'headers' => []];
        if ($companyId <= 0 || $userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return $none;
        }
        $resp = $this->ask($companyId, $userId, "/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish/effective-access");
        if (in_array($resp->status(), [403, 404, 422], true) || ($resp->json('is_super_admin') !== true && $resp->json('can_read') !== true)) {
            return $none;
        }
        if ($resp->json('is_super_admin') === true) {
            return ['can_read' => true, 'headers' => []];
        }
        $scope = is_string($resp->json('data_scope')) ? $resp->json('data_scope') : '';
        $ids = $resp->json('created_by_user_ids');
        if ($scope === 'manage_all' && $ids === null) {
            return ['can_read' => true, 'headers' => []];
        }

        return ['can_read' => true, 'headers' => [
            'X-User-Id' => (string) $userId,
            'X-Form-Access-Enforce' => '1',
            'X-Form-Data-Scope' => $scope,
            'X-Form-Created-By-In' => implode(',', array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : []), static fn (int $id): bool => $id > 0))),
            'X-Form-Can-Create' => '0',
            'X-Form-Can-Read' => '1',
            'X-Form-Can-Mutate' => '0',
            'X-Form-Is-Super-Admin' => '0',
        ]];
    }

    /** 栏目最新的表单定义号；没有就是 null */
    public function latestDefinitionId(int $companyId, int $systemId, int $columnId): ?int
    {
        try {
            $resp = $this->forms($companyId, $systemId)->get($this->formsUrl('/api/v1/forms/designer/definitions'), ['system_id' => $systemId, 'column_id' => $columnId]);
        } catch (ConnectionException) {
            throw self::unknown();
        }
        $id = $resp->successful() ? (int) ($resp->json('definition.id') ?? $resp->json('id') ?? 0) : 0;

        return $id > 0 ? $id : null;
    }

    /**
     * 表单定义的字段清单（平铺、带 parentId）。一个定义号的内容不会变，可以缓存。取不到返回 null。
     *
     * @return list<array<string, mixed>>|null
     */
    public function fieldSchema(int $companyId, int $systemId, int $definitionId): ?array
    {
        $key = "site:schema:{$companyId}:{$systemId}:{$definitionId}";
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $resp = $this->forms($companyId, $systemId)->get($this->formsUrl('/api/v1/forms/designer/definitions'), ['definition_id' => $definitionId]);
        } catch (ConnectionException) {
            return null;
        }
        $fields = $resp->successful() ? $resp->json('schema.fieldSchema') : null;
        if (! is_array($fields)) {
            return null;
        }
        $fields = array_values(array_filter($fields, 'is_array'));
        Cache::put($key, $fields, 600);

        return $fields;
    }

    /** 问 company；连不上、5xx、401 抛 503 */
    private function ask(int $companyId, int $userId, string $path): Response
    {
        try {
            $resp = $this->company($companyId, $userId)->get($this->companyUrl($path));
        } catch (ConnectionException) {
            throw self::unknown();
        }
        if (! $resp->successful() && ! in_array($resp->status(), [403, 404, 422], true)) {
            Log::warning('site.company.access_failed', ['company_id' => $companyId, 'status' => $resp->status()]);
            throw self::unknown();
        }

        return $resp;
    }

    private static function unknown(): SiteException
    {
        return new SiteException(503, 'SITE_SOURCE_UNAVAILABLE', '现在核对不了表单权限，请稍后再试');
    }

    /** 企业状态：active / suspended / …；问不到 null（不据此进维护） */
    public function companyStatus(int $companyId): ?string
    {
        return $this->companySummary($companyId)['status'] ?? null;
    }

    /** @return ?array{status: string, name: string} 没有这家企业 = status missing；问不到 = null */
    public function companySummary(int $companyId): ?array
    {
        try {
            $resp = Http::timeout((int) config('site.http_timeout', 10))->acceptJson()
                ->withHeaders(['X-Internal-Service-Token' => (string) config('jdy2_internal.internal_service_token', '')])
                ->get($this->companyUrl("/api/v1/internal/companies/{$companyId}/summary"));
            if ($resp->status() === 404) {
                return ['status' => 'missing', 'name' => ''];
            }
            if (! $resp->successful()) {
                return null;
            }
            $s = $resp->json('status');

            $n = $resp->json('name');

            return ['status' => is_string($s) && $s !== '' ? strtolower($s) : 'active', 'name' => is_string($n) ? trim($n) : ''];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 查记录（FormInstancesController::query 认的键）。
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $access  按某个人的权限取数时的权限头（formAccess）；空的就是整个栏目的数据
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function query(int $companyId, int $systemId, array $body, array $access = []): array
    {
        try {
            $resp = $this->forms($companyId, $systemId)->withHeaders($access)->asJson()->post($this->formsUrl('/api/v1/forms/instances/query'), $body);
        } catch (Throwable) {
            throw new SiteException(503, 'SITE_SOURCE_UNAVAILABLE', '表单数据现在读不到，请稍后再试');
        }
        if (in_array($resp->status(), [404, 422], true)) {
            throw new SiteException(422, 'SITE_SOURCE_STALE', '数据来源对应的表单已经变了，请重新选择字段');
        }
        if (! $resp->successful() || ! is_array($resp->json('items'))) {
            throw new SiteException(503, 'SITE_SOURCE_UNAVAILABLE', '表单数据现在读不到，请稍后再试');
        }

        return [
            'items' => array_values(array_filter((array) $resp->json('items'), 'is_array')),
            'total' => (int) ($resp->json('pagination.total') ?? 0),
        ];
    }

    /**
     * 新建一条记录（留言）。成功返回记录号（mongo id / index id）；表单拒收（4xx）抛 422，连不上 / 5xx 抛 503（调用方暂存重试）。
     *
     * $onceKey：表单服务的防重复键（Idempotency-Key）。同一个键只会建出一条，超时后重投不会写成两条。
     *
     * @param  array<string, mixed>  $values
     */
    public function createInstance(int $companyId, int $userId, int $systemId, int $definitionId, array $values, string $onceKey = '', ?float $seconds = null): string
    {
        try {
            $resp = $this->forms($companyId, $systemId)->timeout($seconds ?? (int) config('site.http_timeout', 10))
                ->withHeaders(['X-User-Id' => (string) $userId] + ($onceKey !== '' ? ['Idempotency-Key' => $onceKey] : []))->asJson()
                ->post($this->formsUrl('/api/v1/forms/instances'), [
                    'definition_id' => $definitionId,
                    'submit_mode' => 'submit',
                    'root_values' => (object) $values,
                ]);
        } catch (Throwable) {
            throw new SiteException(503, 'SITE_LEAD_UNAVAILABLE', '留言暂时提交不了');
        }
        if ($resp->status() >= 500) {
            throw new SiteException(503, 'SITE_LEAD_UNAVAILABLE', '留言暂时提交不了');
        }
        if ($resp->status() === 409 && str_starts_with((string) $resp->json('code'), 'IDEMPOTENCY_')) {
            // 同一条还在写 / 刚撤掉占位：稍后重投。上一次中途断了、说不清写没写进去：不自动重写，交给管理员核对
            throw $resp->json('code') === 'IDEMPOTENCY_UNCERTAIN'
                ? new SiteException(422, 'SITE_LEAD_UNCERTAIN', '上一次写表单中途断了，不确定有没有写进去')
                : new SiteException(503, 'SITE_LEAD_UNAVAILABLE', '留言暂时提交不了');
        }
        if (! $resp->successful()) {
            // G4：把表单服务点名的字段 id 带出来（Z2 规则 {data:{errors:[{field}]}}、或 {errors:{<字段>:[…]}}），
            // 留言里留空的非必填项被表单要求必填时，LeadService 用占位文字补上再投一次
            throw new SiteException(422, 'SITE_LEAD_REJECTED', '留言表单不接收这条数据（字段对不上）', ['fields' => self::rejectedFields($resp->json())]);
        }
        $id = $resp->json('mongo_instance_id') ?? $resp->json('instance.mongo_instance_id') ?? $resp->json('id') ?? $resp->json('index_id') ?? '';

        return mb_substr((string) (is_scalar($id) ? $id : ''), 0, 64);
    }

    /** 表单服务 4xx 回包里点名的字段 id（认不出就空数组） @return list<string> */
    private static function rejectedFields(mixed $body): array
    {
        if (! is_array($body)) {
            return [];
        }
        $out = [];
        foreach ([$body['data']['errors'] ?? null, $body['errors'] ?? null] as $errors) {
            if (! is_array($errors)) {
                continue;
            }
            foreach ($errors as $k => $e) {
                $f = is_array($e) ? ($e['field'] ?? $e['field_id'] ?? $e['path'] ?? null) : (is_string($k) ? $k : null);
                if (is_string($f) && preg_match('/^(?:root_values\.|values\.)?([A-Za-z0-9_]{1,64})$/', $f, $m) === 1) {
                    $out[] = $m[1];
                }
            }
        }

        return array_values(array_unique(array_slice($out, 0, 50)));
    }

    private function company(int $companyId, int $userId): PendingRequest
    {
        return Http::timeout((int) config('site.http_timeout', 10))->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Internal-Service-Token' => (string) config('jdy2_internal.internal_service_token', ''),
        ]);
    }

    private function forms(int $companyId, int $systemId): PendingRequest
    {
        if ($companyId <= 0 || $systemId <= 0) {
            throw new SiteException(422, 'SITE_SOURCE_INVALID', '数据来源不完整');
        }

        return Http::timeout((int) config('site.http_timeout', 10))->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $companyId,
            'X-System-Id' => (string) $systemId,
            'X-Internal-Service-Token' => (string) config('jdy2_internal.internal_service_token', ''),
        ]);
    }

    private function companyUrl(string $path): string
    {
        return rtrim((string) config('site.company_url'), '/').$path;
    }

    private function formsUrl(string $path): string
    {
        return rtrim((string) config('site.forms_url'), '/').$path;
    }
}
