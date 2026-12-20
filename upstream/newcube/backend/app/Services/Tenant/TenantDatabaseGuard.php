<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TenantDatabaseGuard
{
    public function __construct(
        private readonly TenantProvisionClient $provisionClient
    ) {}

    /**
     * 在进入业务控制器前，确保公司租户库已就绪。
     *
     * 设计目标：
     * 1) 对路由层暴露稳定结果结构（pass/code/http_status/message/data）。
     * 2) 通过缓存减少重复 provision 调用。
     * 3) 在 company-service 未就绪时保持可观测且失败语义明确。
     *
     * @return array{
     *   pass: bool,
     *   code: string,
     *   http_status: int,
     *   message: string,
     *   data?: array<string, mixed>
     * }
     */
    public function ensureReady(int $companyId): array
    {
        // 开关关闭时直接放行，便于灰度上线和快速回滚。
        if (! config('tenant.enabled')) {
            return [
                'pass' => true,
                'code' => 'TENANT_DB_CHECK_DISABLED',
                'http_status' => 200,
                'message' => 'tenant db guard disabled',
            ];
        }

        if ($companyId <= 0) {
            return [
                'pass' => false,
                'code' => 'TENANT_COMPANY_ID_MISSING',
                'http_status' => 403,
                'message' => 'company id is required',
            ];
        }

        $cacheKey = "tenant:db:status:{$companyId}";
        $cached = Cache::get($cacheKey);

        // 命中 ready 缓存：快速放行，避免每次都请求 company-service。
        if ($cached === 'ready') {
            return [
                'pass' => true,
                'code' => 'TENANT_DB_READY_CACHE',
                'http_status' => 200,
                'message' => 'tenant db ready (cache hit)',
                'data' => $this->buildTenantDatabaseNames($companyId),
            ];
        }

        if (! config('tenant.auto_provision')) {
            return [
                'pass' => false,
                'code' => 'TENANT_DB_NOT_READY',
                'http_status' => 409,
                'message' => 'tenant db not ready and auto provision disabled',
                'data' => $this->buildTenantDatabaseNames($companyId),
            ];
        }

        // 触发/检测 company-service 的建库状态。
        $result = $this->provisionClient->provisionOrCheck($companyId);
        $status = $result['status'];

        Log::info('tenant.db.ensure_result', [
            'company_id' => $companyId,
            'http_status' => $result['http_status'],
            'status' => $status,
            'ok' => $result['ok'],
        ]);

        if ($result['ok'] && $status === 'ready') {
            Cache::put($cacheKey, 'ready', max(1, (int) config('tenant.state_cache_ttl', 300)));

            return [
                'pass' => true,
                'code' => 'TENANT_DB_READY',
                'http_status' => 200,
                'message' => 'tenant db ready',
                'data' => array_merge(
                    $this->buildTenantDatabaseNames($companyId),
                    is_array($result['payload']) ? $result['payload'] : []
                ),
            ];
        }

        if ($result['ok'] && $status === 'creating') {
            // creating 状态只短暂缓存，避免前端长时间拿到旧状态。
            Cache::put($cacheKey, 'creating', 10);

            return [
                'pass' => false,
                'code' => 'TENANT_DB_CREATING',
                'http_status' => 202,
                'message' => 'tenant db is creating, retry later',
                'data' => array_merge(
                    $this->buildTenantDatabaseNames($companyId),
                    is_array($result['payload']) ? $result['payload'] : []
                ),
            ];
        }

        if ($result['ok'] && $status === 'failed') {
            Cache::put($cacheKey, 'failed', 30);

            return [
                'pass' => false,
                'code' => 'TENANT_DB_CREATE_FAILED',
                'http_status' => 409,
                'message' => 'tenant db creation failed',
                'data' => array_merge(
                    $this->buildTenantDatabaseNames($companyId),
                    is_array($result['payload']) ? $result['payload'] : []
                ),
            ];
        }

        // company-service 明确返回 404 时，提示公司不存在而不是笼统 503。
        if ((int) $result['http_status'] === 404) {
            return [
                'pass' => false,
                'code' => 'TENANT_COMPANY_NOT_FOUND',
                'http_status' => 404,
                'message' => 'company not found in company-service',
                'data' => $this->buildTenantDatabaseNames($companyId),
            ];
        }

        // 未知响应或调用失败统一视为下游不可用。
        return [
            'pass' => false,
            'code' => 'TENANT_PROVISION_UNAVAILABLE',
            'http_status' => 503,
            'message' => 'tenant provision service unavailable',
            'data' => $this->buildTenantDatabaseNames($companyId),
        ];
    }

    /**
     * 统一计算租户库命名，当前阶段仅用于返回与日志透传。
     * 真正建库动作由 company-service 负责。
     *
     * @return array<string, mixed>
     */
    private function buildTenantDatabaseNames(int $companyId): array
    {
        $prefix = (string) config('tenant.db_prefix', 'company_');
        $dbName = $prefix.$companyId;

        return [
            'tenant_database' => [
                'mysql' => $dbName,
                'mongodb' => $dbName,
            ],
        ];
    }
}

