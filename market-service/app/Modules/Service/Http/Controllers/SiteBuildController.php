<?php

namespace App\Modules\Service\Http\Controllers;

use App\Modules\Service\SiteBuild\SiteBuild;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 官网建设（Q3）：
 *   GET /api/v1/market/service/site-build/milestone-template     卖家上架「官网建设」服务时预填里程碑（Q1 商品编辑页用）
 *   GET /api/v1/internal/market/site-build/work-orders?company_id= site-service 授权候选（只给内部口令）
 */
final class SiteBuildController
{
    public function template(): JsonResponse
    {
        return Api::ok(['service_kind' => SiteBuild::SERVICE_KIND, 'milestones' => SiteBuild::MILESTONES]);
    }

    public function workOrders(Request $request): JsonResponse
    {
        $cid = (int) $request->query('company_id', 0);
        if ($cid <= 0) {
            throw MarketException::validation(['company_id' => ['company_id 必填']]);
        }

        return Api::ok(['items' => SiteBuild::workOrdersOf($cid)]);
    }
}
