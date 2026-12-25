<?php

namespace App\Http\Controllers;

use App\Jdy2Billing\ExternalSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** jdy2 overlay 新增文件：GET /connections/access → {allowed, message}，数据源选择窗口据此提示「基础版起可用」 */
class Jdy2ExternalSourceController
{
    public function __invoke(Request $request): JsonResponse
    {
        $ok = ExternalSource::allowed((int) $request->headers->get('X-Company-Id', 0));

        return response()->json(['ok' => true, 'message' => 'ok', 'data' => ['allowed' => $ok, 'message' => $ok ? '' : ExternalSource::MESSAGE]]);
    }
}
