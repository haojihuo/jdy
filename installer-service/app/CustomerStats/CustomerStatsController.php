<?php

namespace App\CustomerStats;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;

/**
 * W3 客户中心统计（installer 侧，字段契约 C0 §1、§3.11）：批量 data.companies + data.errors；清单 data.summary + 列表 + truncated（只读）。
 * 参数：空 / 非正整数 → 422 VALIDATION_FAILED；去重后超过 200 → 422 TOO_MANY_IDS。信封 {code, message, data}。
 */
class CustomerStatsController extends Controller
{
    public const SCHEMA_VERSION = 1;

    public const MAX_IDS = 200;

    public function __construct(private readonly InstallerCustomerStats $stats) {}

    public function batch(Request $request): JsonResponse
    {
        $raw = $request->query('company_ids');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($parts as $p) {
            if (is_array($p)) {
                return $this->fail('VALIDATION_FAILED', 'company_ids 只能是正整数');
            }
            $p = trim((string) $p);
            if ($p === '') {
                continue;
            }
            if (! ctype_digit($p) || strlen($p) > 18 || (int) $p <= 0) {
                return $this->fail('VALIDATION_FAILED', 'company_ids 只能是正整数');
            }
            $ids[(int) $p] = true;
        }
        if ($ids === []) {
            return $this->fail('VALIDATION_FAILED', 'company_ids 必填');
        }
        if (count($ids) > self::MAX_IDS) {
            return $this->fail('TOO_MANY_IDS', 'company_ids 最多 '.self::MAX_IDS.' 个');
        }

        $res = $this->stats->batch(array_keys($ids));

        return $this->ok(['companies' => (object) $res['companies'], 'errors' => (object) $res['errors']]);
    }

    public function inventory(int $cid): JsonResponse
    {
        return $this->ok(['company_id' => $cid] + $this->stats->inventory($cid));
    }

    /** @param array<string, mixed> $data */
    private function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['service' => 'installer', 'schema_version' => self::SCHEMA_VERSION,
            'generated_at' => Carbon::now()->toIso8601String()] + $data], 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function fail(string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], 422, [], JSON_UNESCAPED_UNICODE);
    }
}
