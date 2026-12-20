<?php

namespace App\Modules\CustomerStats\Http\Controllers;

use App\Modules\CustomerStats\Services\CompanyIds;
use App\Modules\CustomerStats\Services\PartnerCustomerStats;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;

/**
 * W3 客户中心统计（字段契约 product/admin-handoff/C0-customer-stats契约.md §1、§3.9）：
 * 批量指标 data.companies{"<cid>":{…}} + data.errors；单企业清单 data.summary + 各列表 + truncated；平台端伙伴摘要（只读）。
 */
class CustomerStatsController extends Controller
{
    public const SCHEMA_VERSION = 1;

    public function __construct(private readonly PartnerCustomerStats $stats) {}

    public function batch(Request $request): JsonResponse
    {
        $ids = CompanyIds::parse($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        $res = $this->stats->batch($ids);

        return Api::ok($this->envelope(['companies' => (object) $res['companies'], 'errors' => (object) $res['errors']]));
    }

    public function inventory(int $cid): JsonResponse
    {
        return Api::ok($this->envelope(['company_id' => $cid] + $this->stats->inventory($cid)));
    }

    /** 平台端（网关 → partner.admin）：A2 §3.2「服务商与合作」页签用，内容同 inventory */
    public function summary(int $cid): JsonResponse
    {
        return Api::ok($this->envelope(['company_id' => $cid] + $this->stats->inventory($cid)));
    }

    /** @param array<string, mixed> $data */
    private function envelope(array $data): array
    {
        return ['service' => 'partner', 'schema_version' => self::SCHEMA_VERSION, 'generated_at' => Carbon::now()->toIso8601String()] + $data;
    }
}
