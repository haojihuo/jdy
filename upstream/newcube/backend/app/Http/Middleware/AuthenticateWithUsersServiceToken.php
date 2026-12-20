<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * 使用 Bearer Token 调用 users-service /auth/me，解析 user_id 与 company_id 写入 request attributes。
 *
 * 用于在本网关未接入 Sanctum 进程内校验时，仍能绑定登录会话与公司上下文。
 *
 * 路由参数 companyContext：
 * - required（默认）：user_id 与 company_id 均须 > 0（租户业务、平台管理接口）
 * - optional_company：仅要求 user_id > 0，允许 prelogin-session 的 company_id=null（建企前 IAM）
 */
class AuthenticateWithUsersServiceToken
{
    /** @var array<string, array{at: int, body: array<string, mixed>}> Bearer hash → 短缓存，减轻打印详情等连打时的 /auth/me 往返 */
    private static array $meCache = [];

    private const ME_CACHE_TTL_SEC = 45;

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  'required'|'optional_company'  $companyContext
     */
    public function handle(Request $request, Closure $next, string $companyContext = 'required'): Response
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => "\u{8ba4}\u{8bc1}\u{8def}\u{7531}\u{4ec5}\u{5728}\u{8fdc}\u{7a0b}\u{6a21}\u{5f0f}\u{4e0b}\u{53ef}\u{7528}\uff0c\u{9700}\u{8981} users-service\u{3002}",
            ], 501);
        }

        $authorization = $request->header('Authorization', '');
        if ($authorization === '' || ! str_starts_with($authorization, 'Bearer ')) {
            return response()->json(['message' => "\u{7f3a}\u{5c11}\u{6216}\u{65e0}\u{6548}\u{7684}\u{767b}\u{5f55}\u{51ed}\u{8bc1}"], 401);
        }

        $cacheKey = hash('sha256', $authorization);
        $now = time();
        $body = null;
        $cached = self::$meCache[$cacheKey] ?? null;
        if (is_array($cached) && ($now - (int) $cached['at']) < self::ME_CACHE_TTL_SEC) {
            $body = $cached['body'];
        }

        if (! is_array($body)) {
            $usersUrl = rtrim((string) config('atomic.users_url'), '/');
            $r = Http::timeout(15)
                ->withHeaders(['Authorization' => $authorization])
                ->get($usersUrl.'/api/v1/auth/me');
            // jdy2-audit: Z-034 tripwire fetch —— 线上实际执行的是 overlay 子类 Jdy2AuthenticateWithUsersServiceToken::handle()；上游改了这一段要同步过去

            if ($r->status() !== 200) {
                unset(self::$meCache[$cacheKey]);

                return response()->json($r->json() ?? ['message' => "\u{672a}\u{767b}\u{5f55}"], $r->status());
            }

            /** @var array<string, mixed>|null $json */
            $json = $r->json();
            if (! is_array($json)) {
                return response()->json(['message' => "\u{8ba4}\u{8bc1}\u{4fe1}\u{606f}\u{8fd4}\u{56de}\u{5f02}\u{5e38}"], 502);
            }
            $body = $json;
            self::$meCache[$cacheKey] = ['at' => $now, 'body' => $body];
            // 防止进程内缓存无限增长（本地长跑）
            if (count(self::$meCache) > 200) {
                self::$meCache = array_slice(self::$meCache, -100, null, true);
            }
        }

        $userId = (int) ($body['user_id'] ?? 0);
        $companyId = isset($body['company_id']) ? (int) $body['company_id'] : 0;

        if ($userId <= 0) {
            return response()->json(['message' => "\u{767b}\u{5f55}\u{4f1a}\u{8bdd}\u{65e0}\u{6548}\uff08\u{7f3a}\u{5c11}\u{7528}\u{6237}\u{4fe1}\u{606f}\uff09"], 401);
        }

        if ($companyContext === 'required' && $companyId <= 0) {
            return response()->json(['message' => "\u{767b}\u{5f55}\u{4f1a}\u{8bdd}\u{65e0}\u{6548}\uff08\u{7f3a}\u{5c11}\u{4f01}\u{4e1a}\u{4fe1}\u{606f}\uff09"], 401);
        }

        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $request->attributes->set('company_status', isset($body['company_status']) ? (string) $body['company_status'] : 'active');
        $username = isset($body['username']) ? trim((string) $body['username']) : '';
        if ($username !== '') {
            $request->attributes->set('username', $username);
        }
        // jdy2-audit: Z-034 tripwire attributes —— 同上：这里写入的 attributes 在 overlay 子类里有一份一样的，增减要同步

        return $next($request);
    }
}
