<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\AuthMeCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 内部接口：让网关的 /auth/me 缓存立即作废（overlay 新增文件，审计 Z-016 / Z-034 的网关部分）。
 *
 *   POST /api/v1/internal/jdy2/auth-cache/revoke
 *   头  X-Internal-Service-Token: <INTERNAL_SERVICE_TOKEN>
 *   体  { "user_id": 123 }  和 / 或  { "company_id": 45 }
 *
 * 给 users-service / company-service 在「冻结账号、移除成员、踢会话」之后调用；不调也行，只是要等缓存 TTL（默认 15 秒）。
 * 这个接口只认口令，不看强制开关：口令没配置就当接口不存在（404），不会退化成谁都能清缓存。
 *
 * 另有一个面向用户的入口（需登录，Bearer）：
 *   POST /api/v1/auth/logout-all   → users-service 同名接口（B 包新增）：吊销本人名下全部 token（退出所有设备）。
 *   转发成功后把该用户在网关的鉴权缓存整体作废，其它设备上的旧 token 下一次请求就会被重新校验并拒绝，不用等缓存 TTL。
 */
class Jdy2AuthCacheController extends Controller
{
    public function revoke(Request $request): JsonResponse
    {
        $expected = (string) config('jdy2_guard.internal_service_token', '');
        $given = (string) $request->header('X-Internal-Service-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        $userId = (int) $request->input('user_id', 0);
        $companyId = (int) $request->input('company_id', 0);
        if ($userId <= 0 && $companyId <= 0) {
            return response()->json(['message' => 'user_id 或 company_id 至少给一个'], 422);
        }
        if ($userId > 0) {
            AuthMeCache::revokeUser($userId);
        }
        if ($companyId > 0) {
            AuthMeCache::revokeCompany($companyId);
        }

        return response()->json(['ok' => true]);
    }

    public function logoutAll(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json(['code' => 'REMOTE_MODE_REQUIRED', 'message' => __('api.remote_mode_required')], 501);
        }

        try {
            // 与上游 AuthEngineController::logout 同样的转发方式：只带 Authorization，由 users-service 认人
            $pending = Http::acceptJson()->timeout(15);
            $acceptLanguage = $request->header('Accept-Language');
            if (is_string($acceptLanguage) && $acceptLanguage !== '') {
                $pending = $pending->withHeaders(['Accept-Language' => $acceptLanguage]);
            }
            $r = $pending
                ->withHeaders(['Authorization' => (string) $request->header('Authorization', '')])
                ->post(rtrim((string) config('atomic.users_url'), '/').'/api/v1/auth/logout-all');
        } catch (Throwable $e) {
            Log::warning('jdy2_auth.logout_all_unreachable', ['error' => $e->getMessage()]);

            return response()->json(['code' => 'AUTH_SERVICE_UNAVAILABLE', 'message' => '登录服务暂时不可用，请稍后重试'], 503);
        }

        if ($r->successful()) {
            // 该用户所有 token 的缓存一起作废（包括当前这一个）
            AuthMeCache::revokeUser((int) $request->attributes->get('user_id', 0));
            AuthMeCache::forget((string) $request->header('Authorization', ''));
        }

        $json = $r->json();

        return response()->json(is_array($json) ? $json : ['ok' => $r->successful()], $r->status());
    }
}
