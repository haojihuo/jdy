<?php

namespace App\Site\Content;

use App\Site\Support\SiteException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 调平台 company-service / forms-service，只用现有接口（契约 §2：不改 forms-service）：
 *   company  GET /api/v1/internal/admin-perm/effective?user_id=       成员等级（super_admin / admin / employee）
 *            GET /api/v1/system-apps/{sys}/columns/{col}/publish        栏目现在发布的表单定义（要有设计权限的人的身份）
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
    public function publishedDefinitionId(int $companyId, int $userId, int $systemId, int $columnId): ?int
    {
        if ($companyId <= 0 || $userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return null;
        }

        return Cache::remember("site:def:{$companyId}:{$systemId}:{$columnId}", 60, function () use ($companyId, $userId, $systemId, $columnId): ?int {
            try {
                $resp = $this->company($companyId, $userId)->get($this->companyUrl("/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish"));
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
                $def = $this->forms($companyId, $systemId)->get($this->formsUrl('/api/v1/forms/designer/definitions'), [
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

    /** 企业状态：active / suspended / …；问不到 null（不据此进维护） */
    public function companyStatus(int $companyId): ?string
    {
        try {
            $resp = Http::timeout((int) config('site.http_timeout', 10))->acceptJson()
                ->withHeaders(['X-Internal-Service-Token' => (string) config('jdy2_internal.internal_service_token', '')])
                ->get($this->companyUrl("/api/v1/internal/companies/{$companyId}/summary"));
            if ($resp->status() === 404) {
                return 'missing';
            }
            if (! $resp->successful()) {
                return null;
            }
            $s = $resp->json('status');

            return is_string($s) && $s !== '' ? strtolower($s) : 'active';
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 查记录（FormInstancesController::query 认的键）。
     *
     * @param  array<string, mixed>  $body
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function query(int $companyId, int $systemId, array $body): array
    {
        try {
            $resp = $this->forms($companyId, $systemId)->asJson()->post($this->formsUrl('/api/v1/forms/instances/query'), $body);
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
     * @param  array<string, mixed>  $values
     */
    public function createInstance(int $companyId, int $userId, int $systemId, int $definitionId, array $values): string
    {
        try {
            $resp = $this->forms($companyId, $systemId)->withHeaders(['X-User-Id' => (string) $userId])->asJson()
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
