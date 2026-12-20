<?php

namespace App\Hs\Middleware;

use App\Hs\Hs;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 幂等提交（ai-locked）：写接口加 `hs.idempotent`，前端在新增/提交时带 `Idempotency-Key`（uuid）。
 * 同一用户 + 同一 key：第一次正常执行并记下响应；重复提交（双击、重试）原样回放，不会重复建单。
 * 同一 key 但请求体不同 → 422。没带 key 的请求不拦。
 */
final class Idempotent
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if ($key === '' || strlen($key) > 80) {
            return $next($request);
        }
        $user = Hs::user()->userId;
        $hash = hash('sha256', $request->method().' '.$request->path().' '.$request->getContent());

        $existing = DB::table('hs_idempotency_keys')->where('user_id', $user)->where('key', $key)->first();
        if ($existing !== null) {
            if ($existing->request_hash !== $hash) {
                return response()->json(['code' => 'HS_IDEMPOTENCY_MISMATCH', 'message' => '相同的幂等键对应了不同的请求内容'], 422);
            }
            if ($existing->response_code === null) {
                return response()->json(['code' => 'HS_IN_PROGRESS', 'message' => '上一次提交还在处理中，请稍候'], 409);
            }

            return response((string) $existing->response_body, (int) $existing->response_code)
                ->header('Content-Type', 'application/json')
                ->header('Idempotent-Replayed', 'true');
        }

        try {
            DB::table('hs_idempotency_keys')->insert([
                'user_id' => $user, 'key' => $key, 'request_hash' => $hash, 'created_at' => now(),
            ]);
        } catch (Throwable) {
            // 并发撞上唯一键：让另一个请求去做
            return response()->json(['code' => 'HS_IN_PROGRESS', 'message' => '上一次提交还在处理中，请稍候'], 409);
        }

        $response = $next($request);
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 500) {
            DB::table('hs_idempotency_keys')->where('user_id', $user)->where('key', $key)->update([
                'response_code' => $status,
                'response_body' => $response->getContent(),
            ]);
        } else {
            DB::table('hs_idempotency_keys')->where('user_id', $user)->where('key', $key)->delete();
        }

        return $response;
    }
}
