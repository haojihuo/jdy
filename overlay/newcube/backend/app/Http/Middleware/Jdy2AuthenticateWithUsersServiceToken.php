<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\AuthMeCache;
use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 鉴权中间件的 overlay 版本（新增文件，审计 Z-034 / Z-067 / Z-128 / Z-016 的网关部分）。
 *
 * 做法：继承上游类、整体重写 handle()，再由 Jdy2GatewayGuardServiceProvider 把别名 users.service.token.auth 指到本类。
 * 不去上游文件里打一串锚点，是因为要改的是 handle() 的主干（缓存读、缓存写、错误归一、写 attributes），
 * 锚点会有五六处且互相挨着；继承之后上游文件一个字不动，Router 的 middlewarePriority 按父类也能认出本类。
 * 代价是上游以后给 handle() 加了新逻辑这里不会自动跟上，所以 patches.d/10-gateway.mjs 在上游文件的
 * 「写 attributes」那一段放了一个只加注释的锚点当绊线：上游改了那一段，打补丁就会失败，提醒人来对一遍。
 *
 * 和上游相比的行为差异：
 *   1. /auth/me 结果放共享缓存（AuthMeCache），TTL 默认 15 秒；无效 token 有 10 秒负缓存；
 *   2. 请求 users-service 时带 Accept: application/json，过期 token 得到的是 401 而不是 500；
 *   3. users-service 5xx / 连不上时统一回 503 + AUTH_SERVICE_UNAVAILABLE，不透传下游的报错内容；
 *   4. 登出、改密成功后清掉本 token 的缓存；业务接口回 401 时也清（下游已经不认这个 token 了）；
 *   5. 暂停 / 恢复企业、组织成员写操作成功后，把该企业的缓存整体作废（成员被移除、冻结后不用等 TTL）；
 *   6. 多写几个 attributes 给后面的守卫用：jdy2_auth_done、jdy2_must_change_password、jdy2_me（/auth/me 原文）、
 *      jdy2_me_fresh（仅当本次请求现取时才有，供 /auth/me 控制器复用）。
 */
class Jdy2AuthenticateWithUsersServiceToken extends AuthenticateWithUsersServiceToken
{
    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  'required'|'optional_company'  $companyContext
     */
    public function handle(Request $request, Closure $next, string $companyContext = 'required'): Response
    {
        if (config('atomic.mode') !== 'remote') {
            return parent::handle($request, $next, $companyContext);
        }

        $authorization = (string) $request->header('Authorization', '');
        if ($authorization === '' || ! str_starts_with($authorization, 'Bearer ')) {
            return response()->json(['message' => '缺少或无效的登录凭证'], 401);
        }

        $body = null;
        $cached = AuthMeCache::get($authorization);
        if ($cached !== null) {
            if ($cached['ok'] === false) {
                return response()->json(['message' => '未登录'], (int) ($cached['status'] ?? 401));
            }
            $body = $cached['body'] ?? null;
        }

        $fresh = false;
        if (! is_array($body)) {
            $resolved = $this->fetchMe($authorization);
            if ($resolved instanceof Response) {
                return $resolved;
            }
            $body = $resolved;
            $fresh = true;
        }

        $userId = (int) ($body['user_id'] ?? 0);
        $companyId = isset($body['company_id']) ? (int) $body['company_id'] : 0;

        if ($userId <= 0) {
            return response()->json(['message' => '登录会话无效（缺少用户信息）'], 401);
        }
        if ($companyContext === 'required' && $companyId <= 0) {
            return response()->json(['message' => '登录会话无效（缺少企业信息）'], 401);
        }

        // 与上游写入的四项保持一致（上游改了这一段时 10-gateway.mjs 的绊线会报错）
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $request->attributes->set('company_status', isset($body['company_status']) ? (string) $body['company_status'] : 'active');
        $username = isset($body['username']) ? trim((string) $body['username']) : '';
        if ($username !== '') {
            $request->attributes->set('username', $username);
        }
        // 给 overlay 守卫用的附加项
        $request->attributes->set(GatewayIdentity::ATTR_AUTH_DONE, true);
        $request->attributes->set(GatewayIdentity::ATTR_MUST_CHANGE_PASSWORD, ! empty($body['must_change_password']));
        $request->attributes->set('jdy2_me', $body);
        if ($fresh) {
            // 本次请求刚从 users-service 取到的：/auth/me 控制器可以直接用（10-gateway.mjs 的 Z-067 锚点），不必再取一次
            $request->attributes->set('jdy2_me_fresh', $body);
        }

        $response = $next($request);

        $this->afterResponse($request, $response, $authorization, $userId, $companyId);

        return $response;
    }

    /**
     * @return array<string, mixed>|Response 成功返回 /auth/me 的 body；失败返回要直接回给客户端的响应
     */
    private function fetchMe(string $authorization): array|Response
    {
        $usersUrl = rtrim((string) config('atomic.users_url'), '/');
        $askedAt = microtime(true);
        try {
            $r = Http::timeout((int) config('jdy2_guard.me_timeout', 10))
                ->acceptJson()
                ->withHeaders(['Authorization' => $authorization])
                ->get($usersUrl.'/api/v1/auth/me');
        } catch (Throwable $e) {
            Log::warning('jdy2_auth.users_unreachable', ['error' => $e->getMessage()]);

            return $this->unavailable();
        }

        $status = $r->status();
        if ($status === 200) {
            $json = $r->json();
            if (! is_array($json)) {
                return response()->json(['message' => '认证信息返回异常'], 502);
            }
            AuthMeCache::putOk($authorization, $json, (int) config('jdy2_guard.me_cache_ttl', 15), $askedAt);

            return $json;
        }

        if ($status === 401 || $status === 403) {
            // 只对「明确无效」做负缓存；403（账号冻结、企业暂停被踢等）照原样把下游的提示带回去
            if ($status === 401) {
                AuthMeCache::putInvalid($authorization, 401, (int) config('jdy2_guard.me_negative_ttl', 10));
            } else {
                AuthMeCache::forget($authorization);
            }
            $json = $r->json();

            return response()->json(is_array($json) && isset($json['message']) ? $json : ['message' => '未登录'], $status);
        }

        if ($status >= 500) {
            // 不把下游的报错（可能带堆栈）透给客户端，也不让前端把它当成「未登录」
            Log::warning('jdy2_auth.users_5xx', ['status' => $status]);

            return $this->unavailable();
        }

        AuthMeCache::forget($authorization);
        $json = $r->json();

        return response()->json(is_array($json) ? $json : ['message' => '未登录'], $status);
    }

    private function unavailable(): Response
    {
        return response()->json([
            'code' => 'AUTH_SERVICE_UNAVAILABLE',
            'message' => '登录状态校验服务暂时不可用，请稍后重试',
        ], 503)->header('Retry-After', '3');
    }

    private function afterResponse(Request $request, mixed $response, string $authorization, int $userId, int $companyId): void
    {
        try {
            $status = $response instanceof Response ? $response->getStatusCode() : 0;
            $path = GatewayIdentity::apiPath($request) ?? '';
            $method = strtoupper($request->method());
            $isWrite = ! in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

            if ($path === 'auth/logout') {
                AuthMeCache::forget($authorization);

                return;
            }
            if ($status === 401) {
                AuthMeCache::forget($authorization);

                return;
            }
            if (! $isWrite || $status < 200 || $status >= 300) {
                return;
            }

            if ($path === 'auth/change-password') {
                // 改密后 users-service 会吊销该用户的其它 token，连同 must_change_password 标记一起刷新
                AuthMeCache::revokeUser($userId);

                return;
            }
            if ($path === 'auth/create-enterprise' || str_starts_with($path, 'auth/wechat/')) {
                AuthMeCache::forget($authorization);

                return;
            }
            // 平台管理员改 / 删某个账号（仅 JDY2_GW_USERS_API=platform 时这条路才通）：该账号的缓存作废
            if (preg_match('#^users/(\d+)$#', $path, $m) === 1) {
                AuthMeCache::revokeUser((int) $m[1]);

                return;
            }
            // 平台暂停 / 恢复某企业：目标企业的缓存整体作废
            if (preg_match('#^platform/customers/(\d+)/(suspend|restore)$#', $path, $m) === 1) {
                AuthMeCache::revokeCompany((int) $m[1]);

                return;
            }
            // 组织成员增删改（含冻结、移除、调权限级别）：本企业缓存整体作废，被动到的人下一次请求就会重新校验
            if (preg_match('#^org/members(/|$)#', $path) === 1) {
                AuthMeCache::revokeCompany($companyId);
            }
        } catch (Throwable $e) {
            Log::warning('jdy2_auth.after_response_failed', ['error' => $e->getMessage()]);
        }
    }
}
