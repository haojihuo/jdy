<?php

namespace App\Support\Jdy2;

use App\Domain\Menus\MenuAssemblyService;
use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 网关守卫共用的身份判断（overlay 新增文件，审计修复 A 包）。
 *
 * 所有守卫中间件都挂在 api 组、靠 Router::$middlewarePriority 排到 users.service.token.auth 之后。
 * 顺序一旦排错，守卫会在鉴权之前执行、拿不到身份；所以这里提供 orderBroken() 给每个守卫做断言：
 * 「这条路由要求鉴权，但我进来时还没有身份」只可能是顺序错了，要大声记日志，而不是把所有人当未登录拒掉。
 */
final class GatewayIdentity
{
    public const API_PREFIX = 'api/v1/';

    /** 鉴权中间件跑完的标记（由 Jdy2AuthenticateWithUsersServiceToken 写入；上游原版只写 user_id） */
    public const ATTR_AUTH_DONE = 'jdy2_auth_done';

    public const ATTR_MUST_CHANGE_PASSWORD = 'jdy2_must_change_password';

    /** @var array<string, bool|null> 同一请求内的小备忘，避免几个守卫各问一遍 company-service */
    private static array $memo = [];

    /**
     * 相对 api/v1/ 的路径（已按路由匹配同样的规则解码一次）；不是 api/v1 下的请求返回 null。
     */
    public static function apiPath(Request $request): ?string
    {
        // jdy2-admin: FD4 安全修复：连续斜杠归一（路由与转发控制器都会把 // 当成 /，守卫若按原样比对，`ai-generator//platform-content` 能绕过前缀规则）
        $path = ltrim((string) preg_replace('#/{2,}#', '/', $request->decodedPath()), '/');
        if ($path === 'api/v1') {
            return '';
        }
        if (! str_starts_with($path, self::API_PREFIX)) {
            return null;
        }

        return trim(substr($path, strlen(self::API_PREFIX)), '/');
    }

    public static function userId(Request $request): int
    {
        return (int) $request->attributes->get('user_id', 0);
    }

    public static function companyId(Request $request): int
    {
        return (int) $request->attributes->get('company_id', 0);
    }

    public static function authenticated(Request $request): bool
    {
        return self::userId($request) > 0;
    }

    /** 当前命中的路由是否挂了鉴权中间件 */
    public static function routeRequiresAuth(Request $request): bool
    {
        $route = $request->route();
        if (! is_object($route) || ! method_exists($route, 'gatherMiddleware')) {
            return false;
        }
        foreach ((array) $route->gatherMiddleware() as $mw) {
            if (! is_string($mw)) {
                continue;
            }
            $name = explode(':', $mw, 2)[0];
            if ($name === 'users.service.token.auth' || is_a($name, AuthenticateWithUsersServiceToken::class, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 断言：守卫是在鉴权之后执行的。返回 true 表示顺序错了（路由要鉴权，但身份还没写进来）。
     * 鉴权失败时鉴权中间件自己就返回了，根本到不了守卫，所以这里不会把「没登录」误判成顺序错。
     */
    public static function orderBroken(Request $request, string $guard): bool
    {
        if (self::authenticated($request) || ! self::routeRequiresAuth($request)) {
            return false;
        }
        // 每分钟最多记一条，免得顺序真错了的时候把日志写爆
        try {
            $first = Cache::add('jdy2:guard:order_broken:'.$guard, 1, 60);
        } catch (Throwable) {
            $first = true;
        }
        if ($first) {
            Log::critical('jdy2_guard.middleware_order_broken', [
                'guard' => $guard,
                'path' => $request->path(),
                'hint' => '守卫在 users.service.token.auth 之前执行了，检查 Router::$middlewarePriority（Jdy2GatewayGuardServiceProvider）',
            ]);
        }

        return true;
    }

    /**
     * 是否平台企业。true / false 明确；null = 问不到（调用方按各自的策略处理，平台专属接口一律按拒绝）。
     * 与上游订阅写守卫、RestrictPlatformPlanWrites 共用同一个缓存键，订阅变化时上游会一起清。
     */
    public static function isPlatformCompany(int $companyId, int $userId = 0): ?bool
    {
        if ($companyId <= 0) {
            return false;
        }
        $memoKey = 'p:'.$companyId;
        if (array_key_exists($memoKey, self::$memo)) {
            return self::$memo[$memoKey];
        }

        $cacheKey = 'company_subscription_snapshot:'.$companyId;
        try {
            $cached = Cache::get($cacheKey);
        } catch (Throwable) {
            $cached = null;
        }
        if (is_array($cached)) {
            return self::$memo[$memoKey] = (($cached['is_platform'] ?? false) === true);
        }

        $base = rtrim((string) config('atomic.company_url'), '/');
        if ($base === '') {
            return self::$memo[$memoKey] = null;
        }
        try {
            $headers = ['Accept' => 'application/json', 'X-Company-Id' => (string) $companyId];
            if ($userId > 0) {
                $headers['X-User-Id'] = (string) $userId;
            }
            $r = Http::timeout(5)->withHeaders($headers)->get($base.'/api/v1/companies/me/subscription');
            $body = $r->json();
            if (! $r->successful() || ! is_array($body)) {
                Log::warning('jdy2_guard.snapshot_failed', ['company_id' => $companyId, 'status' => $r->status()]);

                return self::$memo[$memoKey] = null;
            }
            try {
                Cache::put($cacheKey, $body, 60);
            } catch (Throwable) {
            }

            return self::$memo[$memoKey] = (($body['is_platform'] ?? false) === true);
        } catch (Throwable $e) {
            Log::warning('jdy2_guard.snapshot_exception', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return self::$memo[$memoKey] = null;
        }
    }

    /** 是否当前企业的超级管理员（与上游菜单、admin-perm 同一个身份来源；问不到按「不是」） */
    public static function isSuperAdmin(int $companyId, int $userId): bool
    {
        if ($companyId <= 0 || $userId <= 0) {
            return false;
        }
        $memoKey = 's:'.$companyId.':'.$userId;
        if (array_key_exists($memoKey, self::$memo)) {
            return (bool) self::$memo[$memoKey];
        }
        try {
            $ok = app(MenuAssemblyService::class)->isCurrentCompanySuperAdmin($companyId, $userId);
        } catch (Throwable $e) {
            Log::warning('jdy2_guard.super_admin_check_exception', ['company_id' => $companyId, 'error' => $e->getMessage()]);
            $ok = false;
        }

        return self::$memo[$memoKey] = $ok;
    }

    /**
     * 当前登录人是不是本企业的管理员或超级管理员。
     * 用鉴权中间件已经拿到的 /auth/me 快照里的 identity 判断，不额外请求下游（最多滞后一个鉴权缓存 TTL，
     * 成员权限变更时网关会把本企业的缓存作废）。没有快照（鉴权别名被还原成上游类等）时按「不是」。
     */
    public static function isCompanyAdmin(Request $request): bool
    {
        $me = $request->attributes->get('jdy2_me');
        if (! is_array($me) || self::companyId($request) <= 0) {
            return false;
        }
        $identity = isset($me['identity']) && is_string($me['identity']) ? trim($me['identity']) : '';

        return $identity !== '' && in_array($identity, (array) config('jdy2_guard.admin_identity_labels', ['企业超级管理员', '管理员']), true);
    }

    /** 路径是否落在给定前缀名单里（前缀以 / 结尾表示目录，否则要求整段相等或后面紧跟 /） */
    public static function pathIn(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            $prefix = ltrim((string) $prefix, '/');
            if ($prefix === '') {
                continue;
            }
            if (str_ends_with($prefix, '/')) {
                if (str_starts_with($path.'/', $prefix)) {
                    return true;
                }
            } elseif ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    /** 请求结束后清空备忘（常驻进程 / 测试里同一进程会处理多个请求） */
    public static function flushMemo(): void
    {
        self::$memo = [];
    }
}
