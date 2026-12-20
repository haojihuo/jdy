<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2ReferralClient;
use App\Support\Jdy2\Jdy2ReferralTicket;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 公开认证入口守卫（overlay 新增文件，审计 Z-001、Z-013、Z-033）。只处理 api/v1/auth/* 下的 POST：
 *
 *  0. 注册入口只由 JDY2_REGISTER_MODE（closed | invite_only | open，默认 closed；PR2 包，契约 19 D7）决定：
 *       - 新入口 /auth/sms/register 和 /auth/sms/code（scene=register）：
 *           closed       → 403 REGISTER_CLOSED（「即将开放」）
 *           invite_only  → 必须带推广票据（请求体 ref_ticket 或头 X-Jdy2-Ref），且 partner-service ticket-check 回 valid=true；
 *                          没带 403 REGISTER_INVITE_ONLY，无效 / 过期 403 REGISTER_INVITE_INVALID，partner 问不到 503 REGISTER_INVITE_UNAVAILABLE（fail-closed）
 *           open         → 放行
 *         新入口的验证码走 users-service Jdy2SmsAuth（随机码、不读 SMS_FIXED_CODE、频控与审计齐全），users-service 自己也按同一个键关开。
 *       - 上游老入口 /auth/register 和 /auth/sms/send（scene=register）**一律 403**（PUBLIC_SMS_FLOW_CLOSED），不管哪个开关：
 *         它们用上游验证码（会读 SMS_FIXED_CODE，审计 Z-001），注册只走新入口。前端已由 83 补丁改到新入口。
 *  1. AUTH_PUBLIC_SMS_FLOWS=off：/auth/reset-password 以及 scene=reset_password 的 /auth/sms/send 直接 403。
 *     这个开关从 PR2 起**只管找回密码**（打开它不会放开注册）。短信通道没接好（只能用固定验证码）的时候，
 *     这个入口等于「知道手机号就能重置密码」，宁可先关。
 *  2. /auth/create-enterprise：丢弃请求体里的 plan_id。上游三层都只校验「是整数」就透传，任何人可以自己挑无限套餐。
 *     需要指定套餐的（部署脚本、身份桥）走 users-service 的内部接口，不经过这个公开入口。
 *  3. 限流（上游这些入口完全没有）：
 *       登录类（login / companies / prelogin-session / wechat/*）  按 IP 每分钟 N 次；按账号「连续失败」M 次后锁定一个窗口
 *       发码 sms/send                                              按 IP 每小时、按手机号每小时 + 每天
 *       register、sms/register / reset-password                    按 IP 每小时；重置另按手机号每小时
 *       create-enterprise                                          按用户每天、按 IP 每天（每建一家企业就是一个租户库）
 *       wechat/oa-bindlogin（公众号首次进入，验密码）              和登录共用按账号的失败锁，另按 IP 数失败次数
 *     按 IP 的维度依赖 bootstrap/app.php 的 trustProxies 补丁（否则所有人都是 127.0.0.1）。
 *     计数用框架 RateLimiter（默认缓存仓库）；缓存出错时放行并记日志，不能因为限流器坏了没人能登录。
 *
 * JDY2_GW_THROTTLE=log 时只记「本该拦截」的日志。
 */
class Jdy2PublicAuthFlowGuard
{
    private const LOGIN_PATHS = [
        'auth/login', 'auth/companies', 'auth/prelogin-session',
        'auth/wechat/authorize-url', 'auth/wechat/openid', 'auth/wechat/companies', 'auth/wechat/login',
        'auth/wechat/oa-login', 'auth/wechat/oa-bindlogin',
    ];

    /** 这三个入口会校验密码，按账号统计失败次数 */
    private const PASSWORD_PATHS = ['auth/login', 'auth/companies', 'auth/prelogin-session', self::OA_BIND_PATH];

    /** 公众号首次进入时用手机号 + 密码确认本人（契约 product/31 必修漏洞 3）。手机号和登录名是同一个东西，失败计数也共用一个桶 */
    private const OA_BIND_PATH = 'auth/wechat/oa-bindlogin';

    public function handle(Request $request, Closure $next): Response
    {
        $path = GatewayIdentity::apiPath($request);
        if ($path === null || ! str_starts_with($path, 'auth/') || strtoupper($request->method()) !== 'POST') {
            return $next($request);
        }

        // 0) 注册入口：只由 JDY2_REGISTER_MODE 决定（上游老入口常关）
        $register = $this->registerFlow($request, $path);
        if ($register === 'legacy') {
            Log::notice('jdy2_guard.legacy_register_closed', ['path' => $request->path(), 'ip' => $request->ip()]);

            return response()->json([
                'code' => 'PUBLIC_SMS_FLOW_CLOSED',
                'message' => '自助注册和找回密码暂未开放，请联系企业管理员或平台客服',
            ], 403);
        }
        if ($register === 'jdy2') {
            $blocked = $this->registerGate($request);
            if ($blocked !== null) {
                return $blocked;
            }
        }

        // 1) 找回密码（上游老入口）的总开关
        if (! (bool) config('jdy2_guard.public_sms_flows', false) && $this->isPublicSmsFlow($request, $path)) {
            Log::notice('jdy2_guard.public_sms_flow_closed', ['path' => $request->path(), 'ip' => $request->ip()]);

            return response()->json([
                'code' => 'PUBLIC_SMS_FLOW_CLOSED',
                'message' => '自助注册和找回密码暂未开放，请联系企业管理员或平台客服',
            ], 403);
        }

        // 2) 公开建企业：不接受调用方指定套餐
        if ($path === 'auth/create-enterprise' && (bool) config('jdy2_guard.strip_public_plan_id', true)) {
            if ($request->has('plan_id')) {
                Log::notice('jdy2_guard.public_plan_id_stripped', [
                    'user_id' => GatewayIdentity::userId($request),
                    'plan_id' => is_scalar($request->input('plan_id')) ? (string) $request->input('plan_id') : 'non-scalar',
                ]);
            }
            $request->request->remove('plan_id');
            $request->query->remove('plan_id');
            if ($request->isJson()) {
                $request->json()->remove('plan_id');
            }
        }

        // 3) 限流
        $mode = (string) config('jdy2_guard.throttle', 'enforce');
        if ($mode === 'off') {
            return $next($request);
        }
        $limits = (array) config('jdy2_guard.throttle_limits', []);
        $ip = (string) $request->ip();
        $isOaBind = $path === self::OA_BIND_PATH;
        $account = $this->accountKey($request, $isOaBind ? 'mobile' : 'username');

        /** @var list<array{key: string, max: int, decay: int}> $buckets 进门就计数的桶 */
        $buckets = [];
        if (in_array($path, self::LOGIN_PATHS, true)) {
            $buckets[] = ['key' => 'login:ip:'.$ip, 'max' => (int) ($limits['login_ip_per_min'] ?? 120), 'decay' => 60];
        } elseif ($path === 'auth/sms/send') {
            $buckets[] = ['key' => 'sms:ip:'.$ip, 'max' => (int) ($limits['sms_ip_per_hour'] ?? 30), 'decay' => 3600];
            $mobile = $this->mobileKey($request);
            if ($mobile !== '') {
                $buckets[] = ['key' => 'sms:m:h:'.$mobile, 'max' => (int) ($limits['sms_mobile_per_hour'] ?? 5), 'decay' => 3600];
                $buckets[] = ['key' => 'sms:m:d:'.$mobile, 'max' => (int) ($limits['sms_mobile_per_day'] ?? 10), 'decay' => 86400];
            }
        } elseif ($path === 'auth/register' || $path === 'auth/sms/register') {
            $buckets[] = ['key' => 'reg:ip:'.$ip, 'max' => (int) ($limits['register_ip_per_hour'] ?? 20), 'decay' => 3600];
        } elseif ($path === 'auth/reset-password') {
            $buckets[] = ['key' => 'reset:ip:'.$ip, 'max' => (int) ($limits['reset_ip_per_hour'] ?? 20), 'decay' => 3600];
            $mobile = $this->mobileKey($request);
            if ($mobile !== '') {
                $buckets[] = ['key' => 'reset:m:'.$mobile, 'max' => (int) ($limits['reset_mobile_per_hour'] ?? 5), 'decay' => 3600];
            }
        } elseif ($path === 'auth/create-enterprise') {
            $buckets[] = ['key' => 'ent:ip:'.$ip, 'max' => (int) ($limits['create_enterprise_ip_per_day'] ?? 30), 'decay' => 86400];
            $userId = GatewayIdentity::userId($request);
            if ($userId > 0) {
                $buckets[] = ['key' => 'ent:u:'.$userId, 'max' => (int) ($limits['create_enterprise_user_per_day'] ?? 5), 'decay' => 86400];
            }
        }

        // 只有「像样的一次尝试」才参与按账号的失败计数（R1-13）：账号、密码都给了，login 还要带企业号。
        // 缺字段的请求会被参数校验 422 掉，不能让人不试密码、光发残缺请求就把别人的账号锁住。
        $password = $request->input('password');
        $wellFormed = $account !== '' && is_string($password) && $password !== ''
            && ($path !== 'auth/login' || (int) $request->input('company_id', 0) > 0);
        $failKey = in_array($path, self::PASSWORD_PATHS, true) && $wellFormed ? 'login:fail:'.$account : null;
        $failMax = (int) ($limits['login_account_fails'] ?? 10);
        $failDecay = 60 * (int) ($limits['login_account_window_min'] ?? 10);
        // 公众号绑定入口再按 IP 数失败次数：防止一个来源拿很多手机号各试几次。同一办公室多人共用一个出口，所以比按账号的宽
        $ipFailKey = $isOaBind ? 'oabind:fail:ip:'.$ip : null;
        $ipFailMax = (int) ($limits['oa_bind_ip_fails'] ?? 30);

        try {
            if ($failKey !== null && RateLimiter::tooManyAttempts($this->k($failKey), $failMax)) {
                $blocked = $this->tooMany($request, $mode, $failKey, RateLimiter::availableIn($this->k($failKey)), '密码连续输错次数过多，请稍后再试');
                if ($blocked !== null) {
                    return $blocked;
                }
            }
            if ($ipFailKey !== null && RateLimiter::tooManyAttempts($this->k($ipFailKey), $ipFailMax)) {
                $blocked = $this->tooMany($request, $mode, $ipFailKey, RateLimiter::availableIn($this->k($ipFailKey)), '密码连续输错次数过多，请稍后再试');
                if ($blocked !== null) {
                    return $blocked;
                }
            }
            foreach ($buckets as $b) {
                if (RateLimiter::tooManyAttempts($this->k($b['key']), $b['max'])) {
                    $blocked = $this->tooMany($request, $mode, $b['key'], RateLimiter::availableIn($this->k($b['key'])), '操作过于频繁，请稍后再试');
                    if ($blocked !== null) {
                        return $blocked;
                    }
                }
            }
            foreach ($buckets as $b) {
                RateLimiter::hit($this->k($b['key']), $b['decay']);
            }
        } catch (Throwable $e) {
            Log::warning('jdy2_guard.throttle_unavailable', ['error' => $e->getMessage()]);

            return $next($request);
        }

        $response = $next($request);

        // 按账号只统计失败：成功一次就清零，正常用户偶尔输错不会被累计到锁定
        if ($failKey !== null) {
            try {
                $status = $response->getStatusCode();
                if ($status >= 200 && $status < 300) {
                    RateLimiter::clear($this->k($failKey));
                } elseif ($isOaBind) {
                    // 没打开自动登录、票据过期也是 403 / 422，但没试到密码，不能算在这个手机号头上
                    if ($status === 422 && str_contains((string) $response->getContent(), 'WECHAT_MOBILE_OR_PASSWORD_WRONG')) {
                        RateLimiter::hit($this->k($failKey), $failDecay);
                        RateLimiter::hit($this->k($ipFailKey), $failDecay);
                    }
                } elseif (in_array($status, [401, 403, 422], true)) {
                    RateLimiter::hit($this->k($failKey), $failDecay);
                }
            } catch (Throwable) {
            }
        }

        return $response;
    }

    private function isPublicSmsFlow(Request $request, string $path): bool
    {
        if ($path === 'auth/reset-password') {
            return true;
        }
        if ($path === 'auth/sms/send') {
            return self::scene($request) === 'reset_password';
        }

        return false;
    }

    /**
     * 场景名按转发时的同一规则规范化（Jdy2SmsAuthController::forward 会 trim）：
     * 否则 "register\0" 之类在这里不算注册、转发后又变回 register，绕过 invite_only（RP R-11）。
     */
    private static function scene(Request $request): string
    {
        $v = $request->input('scene', '');

        return is_string($v) ? trim($v) : '';
    }

    /** legacy = 上游老注册入口（常关）；jdy2 = 新注册入口（按 JDY2_REGISTER_MODE）；null = 不是注册 */
    private function registerFlow(Request $request, string $path): ?string
    {
        if ($path === 'auth/register') {
            return 'legacy';
        }
        if ($path === 'auth/sms/send' && self::scene($request) === 'register') {
            return 'legacy';
        }
        if ($path === 'auth/sms/register') {
            return 'jdy2';
        }
        if ($path === 'auth/sms/code' && self::scene($request) === 'register') {
            return 'jdy2';
        }

        return null;
    }

    /** 注册模式判定；放行返回 null */
    private function registerGate(Request $request): ?Response
    {
        $mode = self::registerMode();
        if ($mode === 'open') {
            return null;
        }
        if ($mode !== 'invite_only') {
            Log::notice('jdy2_guard.register_closed', ['path' => $request->path(), 'ip' => $request->ip()]);

            return response()->json(['code' => 'REGISTER_CLOSED', 'message' => '自助注册即将开放，敬请期待'], 403);
        }

        $ticket = Jdy2ReferralTicket::fromRequest($request);
        if ($ticket === null) {
            Log::notice('jdy2_guard.register_invite_missing', ['path' => $request->path(), 'ip' => $request->ip()]);

            return response()->json(['code' => 'REGISTER_INVITE_ONLY', 'message' => '目前仅支持通过服务商邀请链接注册'], 403);
        }
        $check = Jdy2ReferralClient::ticketCheck($ticket);
        if ($check === null) {
            Log::warning('jdy2_guard.register_invite_unavailable', ['path' => $request->path()]);

            return response()->json(['code' => 'REGISTER_INVITE_UNAVAILABLE', 'message' => '邀请校验暂时不可用，请稍后再试'], 503);
        }
        if (! $check['valid']) {
            Log::notice('jdy2_guard.register_invite_invalid', ['path' => $request->path(), 'ip' => $request->ip(), 'reason' => $check['reason'] ?? null]);

            return response()->json(['code' => 'REGISTER_INVITE_INVALID', 'message' => '邀请链接无效或已过期，请重新扫码或向服务商索取'], 403);
        }

        return null;
    }

    /** closed | invite_only | open；不认识的值一律 closed */
    public static function registerMode(): string
    {
        $v = strtolower(trim((string) config('jdy2_guard.register_mode', 'closed')));

        return in_array($v, ['invite_only', 'open'], true) ? $v : 'closed';
    }

    /** 账号维度的键：登录名规范化后取哈希，缓存键里不落手机号原文 */
    private function accountKey(Request $request, string $field = 'username'): string
    {
        $v = $request->input($field);
        if (! is_string($v) && ! is_numeric($v)) {
            return '';
        }
        $v = strtolower(trim((string) $v));

        return $v === '' ? '' : substr(hash('sha256', $v), 0, 32);
    }

    private function mobileKey(Request $request): string
    {
        $v = $request->input('mobile');
        if (! is_string($v) && ! is_numeric($v)) {
            return '';
        }
        $v = preg_replace('/\D+/', '', (string) $v) ?? '';

        return $v === '' ? '' : substr(hash('sha256', $v), 0, 32);
    }

    private function k(string $key): string
    {
        return 'jdy2:auth:'.$key;
    }

    private function tooMany(Request $request, string $mode, string $bucket, int $retryAfter, string $message): ?Response
    {
        // 桶名里的 IP 保留，账号 / 手机号已经是哈希
        Log::warning('jdy2_guard.auth_throttled', ['mode' => $mode, 'bucket' => $bucket, 'path' => $request->path(), 'ip' => $request->ip()]);
        if ($mode !== 'enforce') {
            return null;
        }
        $retryAfter = max(1, $retryAfter);

        return response()->json([
            'code' => 'TOO_MANY_ATTEMPTS',
            'message' => $message,
            'retry_after' => $retryAfter,
        ], 429)->header('Retry-After', (string) $retryAfter);
    }
}
