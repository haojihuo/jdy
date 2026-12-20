<?php

namespace App\Http\Controllers;

use App\Services\Tenant\TenantSelfCrudProbeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 本服务租户库 CRUD 自检（联调/验收用）。
 *
 * 请求头：`X-Company-Id: {company_id}`。响应体见 {@see TenantSelfCrudProbeService::run}，HTTP 状态码与 JSON 内 `http_status` 一致。
 */
class TenantSelfCrudProbeController extends Controller
{
    /**
     * @param TenantSelfCrudProbeService $probe 租户 MySQL/Mongo 最小写路径探针
     */
    public function __construct(
        private readonly TenantSelfCrudProbeService $probe
    ) {}

    /**
     * `POST /api/v1/tenant/self-crud-probe`：从请求头读取 `X-Company-Id` 并返回探针 JSON。
     */
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $result = $this->probe->run($companyId);

        return response()->json($result, (int) ($result['http_status'] ?? 500));
    }
}
