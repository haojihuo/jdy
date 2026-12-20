<?php

namespace App\Http\Controllers;

use App\Log\Ingestor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/internal/log/ingest（契约 D2；字段与回包见 product/admin-handoff/W1-ingest接口.md）
 *   头：X-Log-Internal-Token、X-Service-Name（= 本批记录的 source）
 *   体：{records: [{kind: login|audit|event|security, source_id, at, ...}]}，1–500 条
 *   回：200 {code: OK, data: {accepted, duplicates, rejected: [{index, reason}]}}
 *       422 整批格式不对（不是数组 / 空 / 超过 500）；413 请求体太大；403 口令不对
 */
class IngestController extends Controller
{
    public function ingest(Request $request, Ingestor $ingestor): JsonResponse
    {
        $max = (int) config('logcenter.max_batch', 500);
        if (strlen((string) $request->getContent()) > (int) config('logcenter.max_body_bytes', 2097152)) {
            return $this->fail('LOG_BATCH_TOO_LARGE', '请求体太大', 413);
        }
        $records = $request->json('records');
        if (! is_array($records) || ! array_is_list($records) || $records === []) {
            return $this->fail('LOG_BATCH_INVALID', 'records 必须是非空数组', 422);
        }
        if (count($records) > $max) {
            return $this->fail('LOG_BATCH_TOO_LARGE', "单批最多 {$max} 条", 422);
        }
        $result = $ingestor->ingest((string) $request->attributes->get('log_service'), $records);

        return response()->json(['code' => 'OK', 'message' => '', 'data' => $result], 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function fail(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
