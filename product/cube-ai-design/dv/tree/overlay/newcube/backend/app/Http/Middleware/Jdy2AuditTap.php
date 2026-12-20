<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2LogSpool;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 平台后台 W1（overlay 新增文件）：网关统一审计采集（A3 LG2 / LG3；契约 product/22 D2、D4、D5）。
 * 由 Jdy2AuditTapServiceProvider 推到 api 组最前面。
 *
 * handle（请求进来时）：签发 request_id（ULID，**不信客户端带来的 X-Request-Id**，一律覆盖），写进请求头（下游服务、
 *   Jdy2AuditTapServiceProvider 的出站中间件会带给 127.0.0.1 上的服务）和响应头 X-Request-Id（nginx jdy2_main 日志记 rid=）。
 * terminate（响应已经发出去之后，不占用户的等待时间）：按规则决定记不记、记什么，追加一行到 spool（Jdy2LogSpool）：
 *   - 登录类路由（config jdy2_log.login_routes）→ login：成功 / 失败、方式、账号掩码 + HMAC、IP、UA、失败原因；
 *     **只读请求体里的 username / account / mobile / phone 四个键，口令类字段一个都不碰**；令牌（响应里的 token）不记；
 *   - 写请求（POST / PUT / PATCH / DELETE）和配置里的敏感读 → audit：module / action 按 route_map，没配到的记 http.<方法>；
 *   - 403 PLATFORM_ONLY（平台路由越权）→ 另记一条 security：platform_route_denied；
 *   - 委托请求（Jdy2DelegationGuard 写了 jdy2_delegate）不记：委托审计已经逐条记了（契约「委托请求不重复记」）；
 *   - 回调、内部口、匿名公开口、查询型 POST、未登录被 401 拒的请求不记。
 * fail-open：任何异常、spool 写不进去都只记 error 日志（每分钟最多一条），请求照常。
 */
class Jdy2AuditTap
{
    public const ATTR_REQUEST_ID = 'jdy2_request_id';

    public const HEADER = 'X-Request-Id';

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function handle(Request $request, Closure $next): Response
    {
        $rid = strtolower((string) Str::ulid());
        $request->attributes->set(self::ATTR_REQUEST_ID, $rid);
        $request->attributes->set('jdy2_t0', microtime(true));
        $request->headers->set(self::HEADER, $rid);

        $response = $next($request);
        try {
            $response->headers->set(self::HEADER, $rid);
        } catch (Throwable) {
            // 个别响应对象不让改头：不影响请求
        }

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            if (! (bool) config('jdy2_log.enabled', true)) {
                return;
            }
            $this->capture($request, $response);
        } catch (Throwable $e) {
            try {
                if (Cache::add('jdy2_log:tap_failed', 1, 60)) {
                    Log::error('jdy2_log.tap_failed', ['error' => (new \ReflectionClass($e))->getShortName(), 'message' => mb_substr($e->getMessage(), 0, 200)]);
                }
            } catch (Throwable) {
            }
        }
    }

    private function capture(Request $request, Response $response): void
    {
        $path = GatewayIdentity::apiPath($request);
        $method = strtoupper($request->getMethod());
        if ($path === null || $method === 'OPTIONS' || $method === 'HEAD') {
            return;
        }
        if (self::matchAny($path, (array) config('jdy2_log.skip_paths', []))) {
            return;
        }
        $rid = (string) $request->attributes->get(self::ATTR_REQUEST_ID, '');
        $status = $response->getStatusCode();

        $login = ((array) config('jdy2_log.login_routes', []))[$path] ?? null;
        if (is_array($login)) {
            if ($method === 'POST') {
                $this->login($request, $response, $login, $rid);
            }

            return;
        }
        if (str_starts_with($path, 'auth/') && $path !== 'auth/create-enterprise') {
            return; // 发验证码、微信授权地址之类：不是登录结果，也不是业务写
        }
        if (is_array($request->attributes->get('jdy2_delegate'))) {
            return; // 委托审计已记
        }
        $isWrite = in_array($method, self::WRITE_METHODS, true);
        if ($isWrite && self::matchAny($path, (array) config('jdy2_log.read_like_writes', []))) {
            return;
        }
        if (! $isWrite && ! self::matchAny($path, (array) config('jdy2_log.sensitive_reads', []))) {
            return;
        }
        $uid = GatewayIdentity::userId($request);
        if ($uid <= 0 && in_array($status, [401, 419], true)) {
            return; // 没登录被挡：噪声（爆破看登录日志）
        }
        $cid = GatewayIdentity::companyId($request);
        $json = self::json($response);
        $code = $status >= 400 ? self::errorCode($json) : null;
        [$module, $action, $ttype, $tid, $level] = self::map($method, $path);
        $platform = self::isPlatformPath($path);
        $t0 = $request->attributes->get('jdy2_t0');
        // 契约 37：凭证核对通过的 AI 代操作。操作人仍是本人，另外标明是哪一步；前端自己报的标记不算
        $cube = $request->attributes->get(Jdy2CubeActorGuard::ATTR);
        $started = defined('LARAVEL_START') ? (float) LARAVEL_START : (is_float($t0) ? $t0 : null);

        Jdy2LogSpool::append(array_filter([
            'kind' => 'audit',
            'source_id' => Jdy2LogSpool::newId(),
            'at' => Jdy2LogSpool::now(),
            'request_id' => $rid,
            'side' => $platform ? 'platform' : 'tenant',
            'company_id' => $cid > 0 ? $cid : null,
            'actor_user_id' => $uid > 0 ? $uid : null,
            'actor_company_id' => $cid > 0 ? $cid : null,
            'module' => $module,
            'action' => $action,
            'target_type' => $ttype,
            'target_id' => $tid,
            'method' => $method,
            'route' => mb_substr('/api/v1/'.$path, 0, 255),
            'status' => $status,
            'result' => $status < 400 ? 'success' : (in_array($status, [401, 403], true) ? 'denied' : 'fail'),
            'error_code' => $code,
            'level' => $level,
            'ip' => $request->ip(),
            'ua' => mb_substr((string) $request->userAgent(), 0, 255),
            'acting_as' => is_array($cube) ? 'ai:cube' : null,
            'approval_id' => is_array($cube) ? mb_substr((string) ($cube['step_id'] ?? ''), 0, 64) : null,
            'duration_ms' => $started !== null ? max(0, (int) round((microtime(true) - $started) * 1000)) : null,
        ], static fn ($v) => $v !== null && $v !== ''));

        if ($status === 403 && $code === Jdy2PlatformRouteGuard::CODE_PLATFORM_ONLY) {
            Jdy2LogSpool::append(array_filter([
                'kind' => 'security',
                'source_id' => Jdy2LogSpool::newId(),
                'at' => Jdy2LogSpool::now(),
                'request_id' => $rid,
                'type' => 'platform_route_denied',
                'severity' => 'medium',
                'company_id' => $cid > 0 ? $cid : null,
                'user_id' => $uid > 0 ? $uid : null,
                'ip' => $request->ip(),
                'detail' => ['method' => $method, 'path' => mb_substr($path, 0, 200)],
            ], static fn ($v) => $v !== null));
        }
    }

    /** @param array{0: string, 1: string, 2?: bool} $conf */
    private function login(Request $request, Response $response, array $conf, string $rid): void
    {
        [$event, $method] = $conf;
        $failOnly = (bool) ($conf[2] ?? false);
        $status = $response->getStatusCode();
        $ok = $status >= 200 && $status < 300;
        if ($failOnly && $ok) {
            return;
        }
        $json = self::json($response);
        $userId = self::intFrom($json, ['user_id', 'data.user_id', 'user.id', 'data.user.id']) ?? (GatewayIdentity::userId($request) ?: null);
        $companyId = self::intFrom($json, ['company_id', 'data.company_id']) ?? (GatewayIdentity::companyId($request) ?: null);

        $account = null;
        foreach ((array) config('jdy2_log.account_keys', ['username', 'account', 'mobile', 'phone']) as $k) {
            $v = $request->input($k);
            if (is_scalar($v) && trim((string) $v) !== '') {
                $account = mb_substr(trim((string) $v), 0, 128);
                break;
            }
        }
        $hashKey = (string) config('jdy2_log.hash_key', '');
        $client = $request->input('client');

        Jdy2LogSpool::append(array_filter([
            'kind' => 'login',
            'source_id' => Jdy2LogSpool::newId(),
            'at' => Jdy2LogSpool::now(),
            'request_id' => $rid,
            'event' => $event,
            'method' => $method,
            'result' => $ok ? 'success' : 'fail',
            'fail_reason' => $ok ? null : self::failReason($status, $json),
            'user_id' => $userId,
            'company_id' => $companyId,
            'account_masked' => $account !== null ? self::maskAccount($account) : null,
            'account_hash' => ($account !== null && $hashKey !== '') ? hash_hmac('sha256', self::canonicalAccount($account), $hashKey) : null,
            'client' => is_string($client) && preg_match('/^[a-z0-9_-]{1,16}$/', $client) ? $client : null,
            'ip' => $request->ip(),
            'ua' => mb_substr((string) $request->userAgent(), 0, 255),
        ], static fn ($v) => $v !== null && $v !== ''));
    }

    // ---------------- 规则 ----------------

    /** @return array{0: string, 1: string, 2: ?string, 3: ?string, 4: int} module, action, target_type, target_id, level */
    public static function map(string $method, string $path): array
    {
        $isWrite = in_array($method, self::WRITE_METHODS, true);
        foreach ((array) config('jdy2_log.route_map', []) as $m) {
            if (! is_array($m) || count($m) < 7) {
                continue;
            }
            [$mm, $pattern, $module, $action, $ttype, $param, $level] = $m;
            if (! ($mm === $method || ($mm === '*' && $isWrite))) {
                continue;
            }
            $vars = self::matchPattern((string) $pattern, $path);
            if ($vars === null) {
                continue;
            }
            $tid = $param !== null && isset($vars[$param]) ? mb_substr(rawurldecode($vars[$param]), 0, 64) : null;

            return [(string) $module, (string) $action, $ttype !== null ? (string) $ttype : null, $tid, (int) $level];
        }
        $first = explode('/', $path, 2)[0];
        $module = preg_match('/^[a-z0-9_-]{1,48}$/', $first) ? $first : 'http';

        return [$module, 'http.'.strtolower($method), null, null, self::isPlatformPath($path) ? ($isWrite ? 3 : 2) : ($isWrite ? 1 : 2)];
    }

    /** @return array<string, string>|null 匹配上返回命名段 */
    public static function matchPattern(string $pattern, string $path): ?array
    {
        $re = '';
        foreach (preg_split('/(\{[a-z_]+\}|\*)/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if ($part === '*') {
                $re .= '.*';
            } elseif (preg_match('/^\{([a-z_]+)\}$/', $part, $mm)) {
                $re .= '(?P<'.$mm[1].'>[^/]+)';
            } else {
                $re .= preg_quote($part, '#');
            }
        }
        if (! preg_match('#^'.$re.'$#', $path, $m)) {
            return null;
        }

        return array_filter($m, static fn ($k) => is_string($k), ARRAY_FILTER_USE_KEY);
    }

    public static function isPlatformPath(string $path): bool
    {
        foreach ((array) config('jdy2_log.platform_paths', []) as $re) {
            if (is_string($re) && @preg_match($re, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function matchAny(string $path, array $patterns): bool
    {
        foreach ($patterns as $p) {
            if (is_string($p) && fnmatch($p, $path)) {
                return true;
            }
        }

        return false;
    }

    /** 只解析 JSON 且不太大的响应（流式响应、文件下载拿不到正文，返回 null） */
    private static function json(Response $response): ?array
    {
        if ($response instanceof \Symfony\Component\HttpFoundation\StreamedResponse || $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            return null;
        }
        if (! str_contains(strtolower((string) $response->headers->get('Content-Type', '')), 'json')) {
            return null;
        }
        $body = $response->getContent();
        if (! is_string($body) || $body === '' || strlen($body) > 65536) {
            return null;
        }
        $d = json_decode($body, true);

        return is_array($d) ? $d : null;
    }

    private static function errorCode(?array $json): ?string
    {
        foreach (['code', 'error_code'] as $k) {
            $v = $json[$k] ?? null;
            if (is_string($v) && preg_match('/^[A-Z][A-Z0-9_]{2,63}$/', $v)) {
                return $v;
            }
        }

        return null;
    }

    private static function failReason(int $status, ?array $json): string
    {
        $code = self::errorCode($json);
        if ($code !== null) {
            return strtolower(mb_substr($code, 0, 48));
        }

        return match (true) {
            $status === 401, $status === 422 => 'bad_credentials',
            $status === 403 => 'forbidden',
            $status === 404 => 'not_found',
            $status === 423 => 'locked',
            $status === 429 => 'throttled',
            $status >= 500 => 'server_error',
            default => 'http_'.$status,
        };
    }

    private static function intFrom(?array $json, array $paths): ?int
    {
        if ($json === null) {
            return null;
        }
        foreach ($paths as $p) {
            $v = data_get($json, $p);
            if (is_numeric($v) && (int) $v > 0) {
                return (int) $v;
            }
        }

        return null;
    }

    /** 与 log-service App\Log\Sanitizer::canonicalAccount 同规则（改一边要两边一起改） */
    public static function canonicalAccount(string $raw): string
    {
        $s = strtolower(trim($raw));
        $compact = preg_replace('/[\s-]+/', '', $s) ?? $s;
        if (preg_match('/^(?:\+?86)?(1[3-9]\d{9})$/', $compact, $m)) {
            $s = $m[1]; // 手机号：去空格 / 连字符 / +86 前缀
        }

        return $s;
    }

    /** 与 log-service App\Log\Sanitizer::maskAccount 同规则 */
    public static function maskAccount(string $raw): string
    {
        $s = trim($raw);
        $compact = preg_replace('/[\s-]+/', '', $s) ?? $s;
        if (preg_match('/^\+?(86)?(1[3-9]\d)\d{4}(\d{4})$/', $compact, $m)) {
            return $m[2].'****'.$m[3];
        }
        if (str_contains($s, '@')) {
            [$local, $domain] = explode('@', $s, 2);

            return mb_substr($local, 0, 1).'***@'.mb_substr($domain, 0, 64);
        }
        if (mb_strlen($s) <= 2) {
            return '***';
        }

        return mb_substr($s, 0, 1).'***'.mb_substr($s, -1);
    }
}
