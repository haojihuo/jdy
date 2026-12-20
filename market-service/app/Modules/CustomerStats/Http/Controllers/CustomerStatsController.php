<?php

namespace App\Modules\CustomerStats\Http\Controllers;

use App\Modules\CustomerStats\Services\CompanyIds;
use App\Modules\CustomerStats\Services\MarketCustomerStats;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;

/** W3 客户中心统计（字段契约 C0 §1、§3.10）：批量 data.companies + data.errors；清单 data.summary + 列表 + truncated（只读）。 */
class CustomerStatsController extends Controller
{
    public const SCHEMA_VERSION = 1;

    public function __construct(private readonly MarketCustomerStats $stats) {}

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

    /** @param array<string, mixed> $data */
    private function envelope(array $data): array
    {
        return ['service' => 'market', 'schema_version' => self::SCHEMA_VERSION, 'generated_at' => Carbon::now()->toIso8601String()] + $data;
    }
}
