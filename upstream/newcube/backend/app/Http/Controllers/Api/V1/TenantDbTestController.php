<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Tenant\TenantProvisionClient;
use Illuminate\Http\JsonResponse;

/**
 * 线上联调用租户分库测试控制器。
 *
 * 说明：
 * - 该控制器仅用于“无真实登录态”场景下的联调验证。
 * - 固定测试身份：user_id=6, company_id=1。
 * - 只触发 company-service 的建库/查状态接口，不在 backend 内执行建库 SQL。
 */
class TenantDbTestController extends Controller
{
    public function __construct(
        private readonly TenantProvisionClient $provisionClient
    ) {}

    /**
     * 固定假用户触发租户库准备流程。
     *
     * 返回字段中显式包含固定 user/company，便于线上日志快速对齐。
     */
    public function provisionFixed(): JsonResponse
    {
        $fixedUserId = 6;
        $fixedCompanyId = 1;

        $result = $this->provisionClient->provisionOrCheck($fixedCompanyId);

        return response()->json([
            'scenario' => 'fixed-tenant-provision',
            'user_id' => $fixedUserId,
            'company_id' => $fixedCompanyId,
            'company_service' => [
                'ok' => (bool) ($result['ok'] ?? false),
                'http_status' => (int) ($result['http_status'] ?? 0),
                'status' => $result['status'] ?? null,
                'payload' => $result['payload'] ?? null,
                'error' => $result['error'] ?? null,
            ],
        ], (int) ($result['http_status'] ?: 200));
    }
}

