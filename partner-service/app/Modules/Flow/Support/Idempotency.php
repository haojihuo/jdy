<?php

namespace App\Modules\Flow\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * 写接口幂等（P2 §4.10）：同一个 Idempotency-Key 重复请求直接返回首次结果。
 * 先占位（唯一索引），业务失败时删掉占位，允许用同一个键重试。
 */
final class Idempotency
{
    /** @param callable(): JsonResponse $fn */
    public static function run(?string $key, string $scope, int $companyId, callable $fn): JsonResponse
    {
        if ($key === null) {
            return $fn();
        }
        $full = $scope.':'.$companyId.':'.$key;
        $hit = DB::table('pf_idempotency')->where('idem_key', $full)->first();
        if ($hit !== null) {
            if ($hit->response === null) {
                throw FlowException::duplicate('同一个请求正在处理中，请稍后刷新');
            }

            return response()->json(json_decode($hit->response, true), (int) $hit->http_status, [], JSON_UNESCAPED_UNICODE);
        }
        try {
            DB::table('pf_idempotency')->insert(['idem_key' => $full, 'company_id' => $companyId, 'created_at' => now()]);
        } catch (QueryException) {
            throw FlowException::duplicate('同一个请求正在处理中，请稍后刷新');
        }
        try {
            $resp = $fn();
        } catch (\Throwable $e) {
            DB::table('pf_idempotency')->where('idem_key', $full)->delete();
            throw $e;
        }
        DB::table('pf_idempotency')->where('idem_key', $full)->update([
            'http_status' => $resp->getStatusCode(),
            'response' => $resp->getContent(),
        ]);

        return $resp;
    }
}
