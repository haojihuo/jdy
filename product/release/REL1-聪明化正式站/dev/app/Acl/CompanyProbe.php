<?php

namespace App\Acl;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 向 company-service 问三件事（只读，带缓存）：
 *  - 某成员在本企业的管理员等级（super_admin / admin / employee）
 *  - 本企业是不是平台公司（内置专家只有平台公司的超管能改）
 *  - 成员名单（给权限设置页选人）
 *
 * 全部是上游既有接口，只带 X-Company-Id / X-User-Id。出错一律当作「不是 / 没有」。
 */
final class CompanyProbe
{
    private const TTL = 60;

    public function permissionLevel(int $companyId, int $userId): string
    {
        if ($companyId <= 0 || $userId <= 0) {
            return '';
        }

        return Cache::remember("ai_acl:level:{$companyId}:{$userId}", self::TTL, function () use ($companyId, $userId): string {
            $body = $this->get($companyId, $userId, '/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
            $level = $body['permission_level'] ?? '';

            return is_string($level) ? $level : '';
        });
    }

    /**
     * 「管理员权限配置」里给这个人勾了哪些权限项（只有 admin 等级才有；超管和普通员工都回空）。
     * 和 permissionLevel 同一个上游接口（internal/admin-perm/effective），单独缓存。问不到回空 = 没有。
     *
     * @return list<string>
     */
    public function permKeys(int $companyId, int $userId): array
    {
        if ($companyId <= 0 || $userId <= 0) {
            return [];
        }

        $keys = Cache::remember("ai_acl:keys:{$companyId}:{$userId}", self::TTL, function () use ($companyId, $userId): array {
            $body = $this->get($companyId, $userId, '/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
            $keys = is_array($body) && is_array($body['perm_keys'] ?? null) ? $body['perm_keys'] : [];

            return array_values(array_filter($keys, 'is_string'));
        });

        return is_array($keys) ? $keys : [];
    }

    /**
     * 这个成员在平台上是否本来就能搭建系统：企业超管，或被授予了 formDesignerMaintain 的管理员
     * （与 company-service 的 FormDesignerMaintainAccessService 同一口径）。发布器直写原子服务前用它把关（审计 Z-048）。
     * 查不到一律当作「不能」。
     */
    public function canBuildSystems(int $companyId, int $userId): bool
    {
        if ($companyId <= 0 || $userId <= 0) {
            return false;
        }

        return (bool) Cache::remember("ai_acl:build:{$companyId}:{$userId}", self::TTL, function () use ($companyId, $userId): int {
            $body = $this->get($companyId, $userId, '/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
            $level = is_array($body) ? ($body['permission_level'] ?? '') : '';
            if ($level === 'super_admin') {
                return 1;
            }
            $keys = is_array($body) && is_array($body['perm_keys'] ?? null) ? $body['perm_keys'] : [];

            return $level === 'admin' && in_array('formDesignerMaintain', $keys, true) ? 1 : 0;
        });
    }

    public function isPlatformCompany(int $companyId, int $userId): bool
    {
        if ($companyId <= 0) {
            return false;
        }

        return (bool) Cache::remember("ai_acl:platform:{$companyId}", self::TTL, function () use ($companyId, $userId): int {
            $body = $this->get($companyId, $userId, '/api/v1/companies/me/subscription');

            return ! empty($body['is_platform']) ? 1 : 0;
        });
    }

    /** 企业名称（报告封面用）。拿不到返回空串。 */
    public function companyName(int $companyId, int $userId): string
    {
        if ($companyId <= 0) {
            return '';
        }

        return Cache::remember("ai_acl:company_name:{$companyId}", 600, function () use ($companyId, $userId): string {
            // 上游 2026-10-29 9a87983b 起 GET /companies/{id} 要用户 Bearer（服务间没有），改走 internal summary + 共享口令；
            // 没配口令时退回老接口（老版本上游仍可用）。
            $token = (string) config('atomic.internal_service_token', '');
            $body = $token !== ''
                ? $this->get($companyId, $userId, '/api/v1/internal/companies/'.$companyId.'/summary', [], ['X-Internal-Service-Token' => $token])
                : $this->get($companyId, $userId, '/api/v1/companies/'.$companyId);
            $name = $body['name'] ?? ($body['data']['name'] ?? '');

            return is_string($name) ? trim($name) : '';
        });
    }

    /**
     * 企业成员（最多 500 人，权限设置页选人用）。
     *
     * @return list<array{id:int,user_id:int,display_name:?string,permission_level:?string,mobile:?string,primary_department_name:?string}>
     */
    public function members(int $companyId, int $userId, ?string $keyword = null): array
    {
        $query = ['page' => 1, 'page_size' => 100];
        if ($keyword !== null && $keyword !== '') {
            $query['keyword'] = $keyword;
        }

        $items = [];
        for ($page = 1; $page <= 5; $page++) {
            $query['page'] = $page;
            $body = $this->get($companyId, $userId, '/api/v1/org/members', $query);
            $chunk = is_array($body['items'] ?? null) ? $body['items'] : [];

            foreach ($chunk as $m) {
                if (! is_array($m)) {
                    continue;
                }
                $items[] = [
                    'id' => (int) ($m['id'] ?? 0),
                    'user_id' => (int) ($m['user_id'] ?? 0),
                    'display_name' => $m['display_name'] ?? null,
                    'permission_level' => $m['permission_level'] ?? null,
                    'mobile' => $m['mobile'] ?? null,
                    'primary_department_name' => $m['primary_department_name'] ?? null,
                ];
            }

            if (count($chunk) < 100) {
                break;
            }
        }

        return $items;
    }

    /**
     * 原样转发一次对 company-service 的请求（access-members 等），返回 [status, body]。
     *
     * @param  array<string, mixed>  $payload
     * @return array{0:int,1:mixed}
     */
    public function forward(int $companyId, int $userId, string $method, string $path, array $payload = []): array
    {
        $base = rtrim((string) config('atomic.company_url'), '/');

        try {
            $client = Http::timeout(15)->acceptJson()->withHeaders($this->headers($companyId, $userId));
            $response = match (strtoupper($method)) {
                'GET' => $client->get($base.$path, $payload),
                'PUT' => $client->asJson()->put($base.$path, $payload),
                'POST' => $client->asJson()->post($base.$path, $payload),
                'DELETE' => $client->delete($base.$path, $payload),
                default => $client->send(strtoupper($method), $base.$path, ['json' => $payload]),
            };

            return [$response->status(), $response->json() ?? ['message' => $response->body()]];
        } catch (Throwable $e) {
            Log::warning('ai_acl.forward_failed', ['path' => $path, 'error' => $e->getMessage()]);

            return [502, ['code' => 'COMPANY_SERVICE_UNREACHABLE', 'message' => 'company-service 不可达']];
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $extraHeaders
     * @return array<string, mixed>|null
     */
    private function get(int $companyId, int $userId, string $path, array $query = [], array $extraHeaders = []): ?array
    {
        $base = rtrim((string) config('atomic.company_url'), '/');
        if ($base === '') {
            return null;
        }

        try {
            $response = Http::timeout(8)
                ->acceptJson()
                ->withHeaders($this->headers($companyId, $userId) + $extraHeaders)
                ->get($base.$path, $query);

            $body = $response->successful() ? $response->json() : null;

            return is_array($body) ? $body : null;
        } catch (Throwable $e) {
            Log::warning('ai_acl.probe_failed', ['company_id' => $companyId, 'path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** @return array<string, string> */
    private function headers(int $companyId, int $userId): array
    {
        $headers = ['X-Company-Id' => (string) $companyId];
        if ($userId > 0) {
            $headers['X-User-Id'] = (string) $userId;
        }

        // company-service 的 internal/* 修复后要校验服务间口令（审计 Z-036 / Z-044）
        return $headers + \App\Support\ServiceAuth::token();
    }
}
