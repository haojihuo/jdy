<?php

namespace App\Http\Controllers\CustomerStats;

use App\Billing\CustomerStats\BillingCustomerStats;
use App\Billing\Support\Api;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * W3 客户统计（C0 §1、§3.8）：custops-service 调的只读内部接口，口令 X-Billing-Internal-Token（billing.internal，口令没配一律 403）。
 *
 *  GET /api/v1/internal/billing/customer-stats?company_ids=1,2     批量（≤200）
 *  GET /api/v1/internal/billing/customer-stats/{cid}/inventory      本月计量 / 近 6 个月趋势 / 有效资源包
 */
class CustomerStatsController extends Controller
{
    public function __construct(private readonly BillingCustomerStats $stats) {}

    public function batch(Request $request): JsonResponse
    {
        $ids = self::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        try {
            $rows = $this->stats->batch($ids);
        } catch (Throwable $e) {
            report($e);

            return Api::fail('STATS_UNAVAILABLE', '计费数据暂时取不到', 503);
        }
        $companies = [];
        foreach ($ids as $cid) {
            $companies[(string) $cid] = $rows[$cid];
        }

        return Api::ok(self::envelope() + ['companies' => (object) $companies, 'errors' => (object) []]);
    }

    public function inventory(int $cid): JsonResponse
    {
        try {
            $summary = $this->stats->batch([$cid])[$cid];
            $inv = $this->stats->inventory($cid);
        } catch (Throwable $e) {
            report($e);

            return Api::fail('STATS_UNAVAILABLE', '计费数据暂时取不到', 503);
        }

        return Api::ok(self::envelope() + ['company_id' => $cid, 'summary' => $summary] + $inv + ['truncated' => count($inv['packs']) >= 100]);
    }

    /** @return array{service:string, schema_version:int, generated_at:string} */
    private static function envelope(): array
    {
        return ['service' => 'billing', 'schema_version' => 1, 'generated_at' => Carbon::now()->setTimezone(BillingCustomerStats::TZ)->toIso8601String()];
    }

    /**
     * company_ids=1,2,3（数组形式 company_ids[]=1 也认）：十进制正整数、去重、保持顺序；空 / 非法 → 422 VALIDATION_FAILED；>200 → 422 TOO_MANY_IDS。
     *
     * @return list<int>|JsonResponse
     */
    public static function companyIds(Request $request): array|JsonResponse
    {
        $raw = $request->query('company_ids');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($parts as $p) {
            $p = is_scalar($p) ? trim((string) $p) : null;
            if ($p === null || ($p === '' && count($parts) > 1) || ($p !== '' && (! ctype_digit($p) || strlen($p) > 18 || (int) $p <= 0))) {
                return Api::fail('VALIDATION_FAILED', 'company_ids 只能是逗号分隔的正整数', 422);
            }
            if ($p !== '') {
                $ids[(int) $p] = true;
            }
        }
        if ($ids === []) {
            return Api::fail('VALIDATION_FAILED', 'company_ids 必填', 422);
        }
        if (count($ids) > 200) {
            return Api::fail('TOO_MANY_IDS', 'company_ids 最多 200 个', 422);
        }

        return array_keys($ids);
    }
}
