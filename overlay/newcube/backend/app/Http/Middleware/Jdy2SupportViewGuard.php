<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\AuthMeCache;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2SupportViewAudit;
use App\Support\Jdy2\Jdy2SupportViewClient;
use App\Support\Jdy2\Jdy2SupportViewRoutes;
use App\Support\Jdy2\Jdy2SupportViewScrubber;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Y3 只读代查看·网关 support 模式（overlay 新增文件；契约 product/24 Y3；交接单 product/admin-handoff/Y3.md）。
 * 由 Jdy2SupportViewServiceProvider 放在 api 组 Jdy2AuditTap 之后、其余一切之前（= 在鉴权中间件之前）。
 *
 * 只管带只读 token 的请求（Authorization: Bearer jdy2sv_…）；其他请求原样放行、零开销。对只读 token：
 *   1. 开关关 → 401 SUPPORT_VIEW_DISABLED；token 格式不对 → 401；
 *   2. 审计写不了（spool 目录不可写 / 磁盘不够）→ 503 SUPPORT_AUDIT_UNAVAILABLE（留不下痕迹就不让看，fail-closed）；
 *   3. custops 逐请求校验（Jdy2SupportViewClient::introspect，只发 sha256，缓存 ≤ 10 秒、撤销即作废）；问不到 → 503；
 *      会话已结束 / 撤销 / 到期 → 401 SUPPORT_SESSION_ENDED（data.reason）；到期时间每个请求本地再比一次；
 *   4. 自己回答：GET auth/me（合成的身份：被授权的企业超管、只读标记）、GET support-view/session（横幅用）、
 *      POST support-view/exit 与 auth/logout（结束会话）；
 *   5. Jdy2SupportViewRoutes::decide：只放 GET 白名单，写 / 导出 / 附件 / 平台接口一律 403；
 *   6. 放行：把合成身份写进鉴权缓存（AuthMeCache，TTL ≤ introspect_ttl 且不超过会话剩余），之后鉴权中间件与所有守卫照常工作，
 *      下游拿到的是网关按身份重写的 X-Company-Id / X-User-Id；只读 token 永远不出网关（Provider 的出站中间件剥掉）；
 *   7. 响应：文件流 / 附件 / 非 JSON → 403 SUPPORT_EXPORT_FORBIDDEN；JSON 过 Jdy2SupportViewScrubber 脱敏；
 *      加 X-Jdy2-Support-Session / X-Jdy2-Support-Expires-At / X-Jdy2-Support-Watermark（rawurlencode）头与 Cache-Control: no-store；
 *   8. 不打活跃点：清掉 Jdy2ActivityPing 在响应阶段做的标记（它在本中间件里层）；
 *   9. 每个请求（含被拒的）写一条 side=support 审计（Jdy2SupportViewAudit）。
 */
class Jdy2SupportViewGuard
{
    public const ATTR = 'jdy2_support';

    public const TOKEN_PREFIX = 'jdy2sv_';

    private const ACTIVITY_ATTR = 'jdy2_activity_ping';

    public function handle(Request $request, Closure $next): Response
    {
        $auth = (string) $request->headers->get('Authorization', '');
        if (! str_starts_with($auth, 'Bearer '.self::TOKEN_PREFIX)) {
            return $next($request);
        }
        $path = GatewayIdentity::apiPath($request);
        if ($path === null) {
            return $next($request);
        }
        $started = microtime(true);
        $token = substr($auth, 7);
        if (! (bool) config('jdy2_support_view.enabled', false)) {
            return self::fail(401, 'SUPPORT_VIEW_DISABLED', '代查看功能未开启');
        }
        if (preg_match('/^jdy2sv_[A-Za-z0-9_-]{32,64}$/', $token) !== 1) {
            return self::fail(401, 'SUPPORT_SESSION_ENDED', '代查看会话无效', ['reason' => 'malformed']);
        }
        if (! Jdy2SupportViewAudit::writable()) {
            return self::fail(503, 'SUPPORT_AUDIT_UNAVAILABLE', '审计暂时写不了，为保证每次访问都有记录，代查看暂停服务');
        }
        $hash = hash('sha256', $token);
        $s = Jdy2SupportViewClient::introspect($hash);
        if (! is_array($s)) {
            Jdy2SupportViewAudit::record($request, null, $path, 503, 'SUPPORT_UNAVAILABLE', $started, 'support.denied');

            return self::fail(503, 'SUPPORT_UNAVAILABLE', '代查看会话校验服务暂时不可用，请稍后再试');
        }
        $expires = isset($s['expires_at']) ? strtotime((string) $s['expires_at']) : false;
        if (($s['valid'] ?? false) !== true || $expires === false || $expires <= time()) {
            $reason = ($s['valid'] ?? false) === true ? 'expired' : (string) ($s['reason'] ?? 'ended');
            Jdy2SupportViewAudit::record($request, ($s['session_id'] ?? null) ? $s : null, $path, 401, 'SUPPORT_SESSION_ENDED', $started, 'support.denied');
            if ($reason === 'expired') {
                Jdy2SupportViewClient::bump();
            }

            return self::fail(401, 'SUPPORT_SESSION_ENDED', '代查看会话已结束（到期、被客户撤销或已退出）', ['reason' => $reason]);
        }
        $method = strtoupper($request->getRealMethod());

        // ---- 自己回答的几个接口
        if ($path === 'support-view/exit' || $path === 'auth/logout') {
            if ($method !== 'POST') {
                return self::finish($request, $s, $path, self::fail(405, 'HTTP_405', '不支持的请求方式'), $started);
            }
            Jdy2SupportViewClient::exit($hash);
            AuthMeCache::forget($auth);

            return self::finish($request, $s, $path, response()->json(['code' => 'OK', 'message' => '已结束代查看', 'data' => ['ended' => true]]), $started, 'support.exit');
        }
        if ($path === 'support-view/session' || $path === 'auth/me') {
            if ($method !== 'GET') {
                return self::finish($request, $s, $path, self::fail(403, Jdy2SupportViewRoutes::READ_ONLY, '代查看是只读的'), $started);
            }
            $body = $path === 'auth/me' ? self::me($s) : ['code' => 'OK', 'message' => 'ok', 'data' => self::publicSession($s)];

            return self::finish($request, $s, $path, response()->json($body), $started);
        }

        $d = Jdy2SupportViewRoutes::decide($method, $path);
        if (! $d['allow']) {
            return self::finish($request, $s, $path, self::fail((int) $d['status'], (string) $d['code'], (string) $d['message']), $started, 'support.denied');
        }

        // ---- 放行：合成身份进鉴权缓存（之后鉴权中间件命中缓存，不会拿只读 token 去问 users-service）
        $ttl = max(1, min((int) config('jdy2_support_view.introspect_ttl', 5), $expires - time()));
        AuthMeCache::putOk($auth, self::me($s), $ttl);
        $request->attributes->set(self::ATTR, self::publicSession($s) + ['acting_user_id' => (int) ($s['acting_user_id'] ?? 0)]);

        try {
            $response = $next($request);
        } finally {
            // 不打活跃点：Jdy2ActivityPing 已在里层做了标记（并占了当天的去重键）——标记删掉、去重键还回去，被代查看的那位超管自己当天的活跃照常记
            $p = $request->attributes->get(self::ACTIVITY_ATTR);
            if (is_array($p) && isset($p['key'])) {
                try {
                    Cache::forget((string) $p['key']);
                } catch (Throwable) {
                }
            }
            $request->attributes->remove(self::ACTIVITY_ATTR);
        }

        return self::finish($request, $s, $path, self::filter($response), $started);
    }

    /** 响应过滤：只让 JSON 出去（脱敏），文件 / 附件 / 其他类型一律换成 403 */
    public static function filter(Response $response): Response
    {
        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return self::fail(403, Jdy2SupportViewRoutes::EXPORT_FORBIDDEN, '代查看不能导出数据或下载附件原件');
        }
        $cd = strtolower((string) $response->headers->get('Content-Disposition', ''));
        if (str_contains($cd, 'attachment') || str_contains($cd, 'filename')) {
            return self::fail(403, Jdy2SupportViewRoutes::EXPORT_FORBIDDEN, '代查看不能导出数据或下载附件原件');
        }
        try {
            if ($response instanceof JsonResponse) {
                $response->setData(Jdy2SupportViewScrubber::scrub($response->getData(true)));

                return $response;
            }
            $content = (string) $response->getContent();
            if ($content === '' || in_array($response->getStatusCode(), [204, 304], true)) {
                return $response;
            }
            $ct = strtolower((string) $response->headers->get('Content-Type', ''));
            if (! str_contains($ct, 'json')) {
                return self::fail(403, Jdy2SupportViewRoutes::EXPORT_FORBIDDEN, '代查看只能查看页面数据，不能获取文件');
            }
            $data = json_decode($content, true);
            if (! is_array($data)) {
                return self::fail(502, 'SUPPORT_BAD_RESPONSE', '下游返回格式异常');
            }
            $response->setContent((string) json_encode(Jdy2SupportViewScrubber::scrub($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
            return self::fail(502, 'SUPPORT_BAD_RESPONSE', '下游返回格式异常');
        }

        return $response;
    }

    /**
     * 合成的 /auth/me：以授权的企业超管身份只读（users-service buildMePayload 同形，多一个 jdy2_support 块）。
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    public static function me(array $s): array
    {
        $staff = trim((string) ($s['staff_name'] ?? ''));

        return [
            'user_id' => (int) ($s['acting_user_id'] ?? 0),
            'company_id' => (int) ($s['company_id'] ?? 0),
            'username' => 'support-view',
            'display_name' => '平台协助（只读）'.($staff !== '' ? ' · '.mb_substr($staff, 0, 32) : ''),
            'mobile' => null,
            'company_name' => $s['company_name'] ?? null,
            'company_status' => 'active',
            'identity' => '企业超级管理员',
            'is_owner' => false,
            'must_change_password' => false,
            'wechat_bound' => false,
            'wechat_bound_at' => null,
            'avatar_file_id' => null,
            'jdy2_support' => self::publicSession($s),
        ];
    }

    /**
     * 给前端横幅 / 水印的会话信息（不含任何 token / 哈希）。
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    public static function publicSession(array $s): array
    {
        $expires = isset($s['expires_at']) ? strtotime((string) $s['expires_at']) : false;

        return [
            'session_id' => (int) ($s['session_id'] ?? 0),
            'session_no' => (string) ($s['session_no'] ?? ''),
            'request_id' => (int) ($s['request_id'] ?? 0),
            'company_id' => (int) ($s['company_id'] ?? 0),
            'company_name' => $s['company_name'] ?? null,
            'staff_user_id' => (int) ($s['staff_user_id'] ?? 0),
            'staff_name' => $s['staff_name'] ?? null,
            'scope' => 'readonly',
            'issued_at' => $s['issued_at'] ?? null,
            'expires_at' => $s['expires_at'] ?? null,
            'remaining_seconds' => $expires === false ? 0 : max(0, $expires - time()),
            'watermark' => self::watermark($s),
        ];
    }

    /** @param array<string, mixed> $s */
    public static function watermark(array $s): string
    {
        $staff = trim((string) ($s['staff_name'] ?? ''));

        return mb_substr('平台协助 '.($staff !== '' ? $staff : ('员工 '.(int) ($s['staff_user_id'] ?? 0))).' · '.(string) ($s['session_no'] ?? '').' · 只读', 0, 96);
    }

    /** @param array<string, mixed> $s */
    private static function finish(Request $request, array $s, string $path, Response $response, float $started, string $action = 'support.view'): Response
    {
        try {
            $response->headers->set('X-Jdy2-Support-Session', (string) ($s['session_no'] ?? ''));
            $response->headers->set('X-Jdy2-Support-Expires-At', (string) ($s['expires_at'] ?? ''));
            $response->headers->set('X-Jdy2-Support-Watermark', rawurlencode(self::watermark($s)));
            $response->headers->set('Cache-Control', 'no-store, private');
        } catch (Throwable) {
        }
        $data = $response instanceof JsonResponse ? $response->getData(true) : null;
        $code = is_array($data) && isset($data['code']) && is_string($data['code']) && $response->getStatusCode() >= 400 ? $data['code'] : null;
        Jdy2SupportViewAudit::record($request, $s, $path, $response->getStatusCode(), $code, $started, $action);

        return $response;
    }

    /** @param array<string, mixed>|null $data */
    private static function fail(int $status, string $code, string $message, ?array $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status)
            ->header('Cache-Control', 'no-store, private');
    }
}
