<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TenantProvisionClient
{
    /**
     * 调用 company-service 的租户库准备接口。
     *
     * 说明：
     * - backend 只负责“触发/检测”库状态，不在本进程执行建库 SQL。
     * - 这里统一封装 HTTP 超时、异常捕获、返回结构标准化，避免在中间件散落重复代码。
     *
     * 约定下游接口（后续由 company-service 实现）：
     * POST /api/v1/companies/{companyId}/provision-db
     *
     * 约定下游响应字段：
     * {
     *   "company_id": 1001,
     *   "database": "company_1001",
     *   "status": "ready|creating|failed",
     *   "message": "..."
     * }
     *
     * @return array{
     *   ok: bool,
     *   http_status: int,
     *   status: string|null,
     *   payload: array<string, mixed>|null,
     *   error: string|null
     * }
     */
    public function provisionOrCheck(int $companyId): array
    {
        $baseUrl = rtrim((string) config('atomic.company_url'), '/');
        $timeout = max(1, (int) config('tenant.provision_timeout', 5));
        $url = "{$baseUrl}/api/v1/companies/{$companyId}/provision-db";

        try {
            $resp = Http::timeout($timeout)
                ->acceptJson()
                ->post($url);

            $body = $resp->json();
            $status = is_array($body) ? ($body['status'] ?? null) : null;
            $knownStatus = is_string($status) && in_array($status, ['ready', 'creating', 'failed'], true);

            // 说明：
            // - 2xx 且带状态：正常业务响应
            // - 409 且 status=failed：属于“业务失败语义”，不是网络故障
            // - 404：公司不存在，应由上层按业务错误处理
            $isBusinessResponse = $knownStatus && in_array($resp->status(), [200, 202, 409, 404], true);

            return [
                'ok' => $resp->successful() || $isBusinessResponse,
                'http_status' => $resp->status(),
                'status' => is_string($status) ? $status : null,
                'payload' => is_array($body) ? $body : null,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            // 网络故障、下游超时、DNS 不可达等统一记录 warning，交给上层映射为 503。
            Log::warning('tenant.provision.call_failed', [
                'company_id' => $companyId,
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'http_status' => 0,
                'status' => null,
                'payload' => null,
                'error' => $e->getMessage(),
            ];
        }
    }
}

