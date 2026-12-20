<?php

namespace App\Modules\CustomerStats\Services;

use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * company_ids：逗号串（company_ids=1,2）或数组（company_ids[]=1）都认；正整数、去重、保持请求顺序。
 * 按 C0 §1：空 / 非数字 / 0 / 负数 → 422 VALIDATION_FAILED；去重后超过 200 → 422 TOO_MANY_IDS。
 */
final class CompanyIds
{
    public const MAX = 200;

    /** @return list<int>|JsonResponse */
    public static function parse(Request $request): array|JsonResponse
    {
        $raw = $request->query('company_ids');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($parts as $p) {
            if (is_array($p)) {
                return Api::fail('VALIDATION_FAILED', 'company_ids 只能是正整数', 422);
            }
            $p = trim((string) $p);
            if ($p === '') {
                continue;
            }
            if (! ctype_digit($p) || strlen($p) > 18 || (int) $p <= 0) {
                return Api::fail('VALIDATION_FAILED', 'company_ids 只能是正整数', 422);
            }
            $ids[(int) $p] = true;
        }
        if ($ids === []) {
            return Api::fail('VALIDATION_FAILED', 'company_ids 必填', 422);
        }
        if (count($ids) > self::MAX) {
            return Api::fail('TOO_MANY_IDS', 'company_ids 最多 '.self::MAX.' 个', 422);
        }

        return array_keys($ids);
    }
}
