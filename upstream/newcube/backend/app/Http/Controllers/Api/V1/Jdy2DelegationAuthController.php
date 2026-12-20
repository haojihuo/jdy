<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2DelegationGuard;
use App\Support\Jdy2\AuthMeCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：委托身份的进出（转发 users-service）。路由由 Jdy2DelegationServiceProvider 注册：
 *   POST /api/v1/auth/delegate/exchange  {code}   伙伴本人的普通 token + 一次性 enter_code → 委托 token
 *   POST /api/v1/auth/delegate/exit               委托 token 自己退出（删 token）
 * 两条都挂 users.service.token.auth:optional_company：先在网关验过 Bearer 有效，才往 users-service 送。
 * exchange 不接受委托 token（不能用委托身份再换委托身份）；exit 只接受委托 token。users-service 那边各自还会再验一遍。
 */
class Jdy2DelegationAuthController extends Controller
{
    public function exchange(Request $request): JsonResponse
    {
        if ($request->attributes->has(Jdy2DelegationGuard::ATTR) || $this->isDelegate($request)) {
            return response()->json(['code' => 'DELEGATION_ROUTE_FORBIDDEN', 'message' => '请在伙伴自己的登录会话里进入委托'], 403);
        }
        $code = $request->input('code');
        if (! is_string($code) || preg_match('/^[A-Za-z0-9_\-]{16,128}$/', $code) !== 1) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '进入码无效', 'data' => ['errors' => ['code' => ['进入码无效']]]], 422);
        }

        return $this->forward($request, '/api/v1/auth/delegate/exchange', ['code' => $code]);
    }

    public function exit(Request $request): JsonResponse
    {
        if (! $this->isDelegate($request)) {
            return response()->json(['code' => 'NOT_DELEGATE_SESSION', 'message' => '当前不是委托会话'], 409);
        }
        $response = $this->forward($request, '/api/v1/auth/delegate/exit', []);
        if ($response->getStatusCode() < 300) {
            AuthMeCache::forget((string) $request->header('Authorization', ''));
        }

        return $response;
    }

    private function isDelegate(Request $request): bool
    {
        $me = $request->attributes->get('jdy2_me');

        return is_array($me) && is_array($me['delegate'] ?? null);
    }

    private function forward(Request $request, string $path, array $body): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json(['code' => 'REMOTE_MODE_REQUIRED', 'message' => 'remote mode required'], 501);
        }
        try {
            $r = Http::acceptJson()->timeout(15)
                ->withHeaders([
                    'Authorization' => (string) $request->header('Authorization', ''),
                    // users-service 记会话用（真实来源 IP 由网关可信代理解析）
                    'X-Forwarded-For' => (string) $request->ip(),
                    'User-Agent' => mb_substr((string) $request->userAgent(), 0, 255),
                ])
                ->post(rtrim((string) config('atomic.users_url'), '/').$path, $body);
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.auth_forward_failed', ['path' => $path, 'error' => $e->getMessage()]);

            return response()->json(['code' => 'AUTH_SERVICE_UNAVAILABLE', 'message' => '登录服务暂时不可用，请稍后重试'], 503);
        }
        $json = $r->json();
        $status = $r->status() >= 500 ? 503 : $r->status();

        return response()->json(is_array($json) ? $json : ['code' => $r->successful() ? 'OK' : 'UPSTREAM_ERROR'], $status);
    }
}
