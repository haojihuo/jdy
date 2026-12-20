<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * 微信小程序能力桥（overlay 新增文件）。见 MpBridgeServiceProvider 的路由说明。
 *
 * 状态只放网关 cache（file 驱动，单机）：
 *   mp:token                       access_token（微信 7200s，这里存 6900s）
 *   mp:openid:{cid}:{uid}          该用户的 openid（90 天，重新 /mp/session 会刷新）
 *   mp:grant:{cid}:{uid}:{tmpl}    用户对某模板的一次性订阅授权次数（30 天）
 */
class MpBridgeController extends Controller
{
    private const WX_API = 'https://api.weixin.qq.com';
    private const TIMEOUT = 15;
    private const PAGE_RE = '/^pages\/[a-z0-9_\-]+(\/[a-z0-9_\-]+){1,3}$/';
    private const MAX_GRANTS = 10;

    // ---------- 公共 ----------

    public function config(Request $request): JsonResponse
    {
        [$cid, $uid] = $this->who($request);
        $templates = (array) config('atomic.mp_subscribe_templates', []);
        $grants = [];
        foreach ($templates as $key => $tmpl) {
            $grants[$key] = (int) Cache::get($this->grantKey($cid, $uid, $tmpl), 0);
        }

        return response()->json([
            'code' => 200,
            'data' => [
                'configured' => $this->configured(),
                'appid' => (string) config('atomic.mp_appid', ''),
                'env_version' => (string) config('atomic.mp_env_version', 'release'),
                'templates' => (object) $templates,
                'grants' => (object) $grants,
                'bound' => $uid > 0 && Cache::has($this->openidKey($cid, $uid)),
            ],
        ]);
    }

    /** wx.login 的 code → openid，绑到当前用户。不把 openid 回给前端。 */
    public function session(Request $request): JsonResponse
    {
        if (! $this->configured()) {
            return $this->notConfigured();
        }
        [$cid, $uid] = $this->who($request);
        if ($uid <= 0) {
            return response()->json(['code' => 'MP_NO_USER', 'message' => '缺少用户上下文。'], 422);
        }
        $code = trim((string) $request->input('code', ''));
        if ($code === '' || strlen($code) > 128) {
            return response()->json(['code' => 'MP_CODE_REQUIRED', 'message' => '缺少 code。'], 422);
        }

        try {
            $res = Http::timeout(self::TIMEOUT)->get(self::WX_API.'/sns/jscode2session', [
                'appid' => config('atomic.mp_appid'),
                'secret' => config('atomic.mp_appsecret'),
                'js_code' => $code,
                'grant_type' => 'authorization_code',
            ]);
        } catch (ConnectionException) {
            return $this->wxUnreachable();
        }
        $body = $res->json();
        $openid = is_array($body) ? (string) ($body['openid'] ?? '') : '';
        if ($openid === '') {
            return $this->wxError($body, 'jscode2session');
        }
        Cache::put($this->openidKey($cid, $uid), $openid, now()->addDays(90));

        return response()->json(['code' => 200, 'data' => ['bound' => true]]);
    }

    /** getwxacodeunlimit：scene ≤ 32 字节，page 不带 / 前缀；直接回 PNG。 */
    public function wxacode(Request $request): Response|JsonResponse
    {
        if (! $this->configured()) {
            return $this->notConfigured();
        }
        // 每人每分钟 30 次。放在这里而不是路由的 throttle：网关的路由限流跑在登录校验前面，只认得出 IP，同一个办公室会互相挤占
        $who = (int) $request->attributes->get('company_id', 0).':'.(int) $request->attributes->get('user_id', 0);
        if (! RateLimiter::attempt('jdy2-mp-wxacode:'.$who, 30, static fn (): bool => true, 60)) {
            return response()->json(['code' => 'MP_TOO_MANY', 'message' => '生成小程序码太频繁，请稍后再试。'], 429);
        }
        $page = trim((string) $request->query('page', 'pages/home/index'), '/');
        $scene = (string) $request->query('scene', '');
        $width = max(280, min(1280, (int) $request->query('width', 430)));
        if (! preg_match(self::PAGE_RE, $page)) {
            return response()->json(['code' => 'MP_BAD_PAGE', 'message' => 'page 不合法。'], 422);
        }
        if ($scene === '' || strlen($scene) > 32 || ! preg_match('/^[A-Za-z0-9!#$&\'()*+,\/:;=?@\-._~]+$/', $scene)) {
            return response()->json(['code' => 'MP_BAD_SCENE', 'message' => 'scene 须为 1~32 字节的可见 ASCII。'], 422);
        }
        $env = (string) config('atomic.mp_env_version', 'release');
        $cacheKey = 'mp:wxacode:'.md5("$env|$page|$scene|$width");
        $png = Cache::get($cacheKey);
        if (! is_string($png) || $png === '') {
            $token = $this->accessToken();
            if ($token instanceof JsonResponse) {
                return $token;
            }
            try {
                $res = Http::timeout(self::TIMEOUT)->withBody(json_encode([
                    'scene' => $scene,
                    'page' => $page,
                    'check_path' => $env === 'release',
                    'env_version' => $env,
                    'width' => $width,
                    'auto_color' => false,
                    'line_color' => ['r' => 24, 'g' => 102, 'b' => 255],
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json')
                    ->post(self::WX_API.'/wxa/getwxacodeunlimit?access_token='.$token);
            } catch (ConnectionException) {
                return $this->wxUnreachable();
            }
            $ct = (string) $res->header('Content-Type');
            if (str_contains($ct, 'json') || str_contains($ct, 'text')) {
                $body = $res->json();
                if (is_array($body) && (int) ($body['errcode'] ?? 0) === 40001) {
                    Cache::forget('mp:token');     // token 失效：清掉，下次重取
                }

                return $this->wxError($body, 'getwxacodeunlimit');
            }
            $png = $res->body();
            Cache::put($cacheKey, $png, now()->addDays(7));
        }

        return response($png, 200)
            ->header('Content-Type', 'image/png')
            ->header('Cache-Control', 'private, max-age=86400')
            ->header('Content-Disposition', 'inline; filename="wxacode.png"');
    }

    /** 记录 requestSubscribeMessage 里用户点「允许」的模板；一次授权 = 一次下发机会。 */
    public function subscribe(Request $request): JsonResponse
    {
        [$cid, $uid] = $this->who($request);
        if ($uid <= 0) {
            return response()->json(['code' => 'MP_NO_USER', 'message' => '缺少用户上下文。'], 422);
        }
        $known = array_values((array) config('atomic.mp_subscribe_templates', []));
        $ids = $request->input('template_ids', []);
        $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('strval', $ids)))) : [];
        $accepted = [];
        foreach ($ids as $tmpl) {
            if (! in_array($tmpl, $known, true)) {
                continue;
            }
            // 一次 requestSubscribeMessage 只会有一次授权；封顶 10 次，防止客户端刷接口把计数打上天
            $key = $this->grantKey($cid, $uid, $tmpl);
            $n = min(self::MAX_GRANTS, (int) Cache::get($key, 0) + 1);
            Cache::put($key, $n, now()->addDays(30));
            $accepted[$tmpl] = $n;
        }

        return response()->json(['code' => 200, 'data' => ['accepted' => (object) $accepted]]);
    }

    /** 内部：给某用户发一条订阅消息（消耗一次授权）。 */
    public function notify(Request $request): JsonResponse
    {
        $expected = (string) config('atomic.ai_internal_token', '');
        if ($expected === '' || ! hash_equals($expected, (string) $request->header('X-Internal-Token', ''))) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => '内部接口。'], 403);
        }
        if (! $this->configured()) {
            return $this->notConfigured();
        }
        $cid = (int) $request->input('company_id', 0);
        $uid = (int) $request->input('user_id', 0);
        $templateKey = trim((string) $request->input('template_key', ''));
        $data = $request->input('data', []);
        $page = trim((string) $request->input('page', ''), '/');
        $templates = (array) config('atomic.mp_subscribe_templates', []);
        $tmpl = (string) ($templates[$templateKey] ?? '');
        if ($cid <= 0 || $uid <= 0 || $tmpl === '' || ! is_array($data)) {
            return response()->json(['code' => 'MP_BAD_REQUEST', 'message' => 'company_id / user_id / template_key / data 必填。'], 422);
        }
        $openid = (string) Cache::get($this->openidKey($cid, $uid), '');
        if ($openid === '') {
            return response()->json(['code' => 200, 'data' => ['sent' => false, 'reason' => 'not_bound']]);
        }
        $grantKey = $this->grantKey($cid, $uid, $tmpl);
        $grants = (int) Cache::get($grantKey, 0);
        if ($grants <= 0) {
            return response()->json(['code' => 200, 'data' => ['sent' => false, 'reason' => 'no_grant']]);
        }
        $token = $this->accessToken();
        if ($token instanceof JsonResponse) {
            return $token;
        }
        $payload = [
            'touser' => $openid,
            'template_id' => $tmpl,
            'data' => $this->normalizeTemplateData($data),
            'miniprogram_state' => match ((string) config('atomic.mp_env_version')) {
                'develop' => 'developer', 'trial' => 'trial', default => 'formal',
            },
            'lang' => 'zh_CN',
        ];
        if ($page !== '' && preg_match('/^pages\/[a-z0-9_\-\/]+(\?[\x21-\x7e]{0,200})?$/', $page)) {
            $payload['page'] = $page;
        }
        try {
            $res = Http::timeout(self::TIMEOUT)->asJson()->post(self::WX_API.'/cgi-bin/message/subscribe/send?access_token='.$token, $payload);
        } catch (ConnectionException) {
            return $this->wxUnreachable();
        }
        $body = $res->json();
        $errcode = is_array($body) ? (int) ($body['errcode'] ?? -1) : -1;
        if ($errcode === 0) {
            $grants > 1 ? Cache::put($grantKey, $grants - 1, now()->addDays(30)) : Cache::forget($grantKey);

            return response()->json(['code' => 200, 'data' => ['sent' => true]]);
        }
        if ($errcode === 43101) {       // 用户拒收 / 授权用完
            Cache::forget($grantKey);

            return response()->json(['code' => 200, 'data' => ['sent' => false, 'reason' => 'refused']]);
        }
        if ($errcode === 40001) {
            Cache::forget('mp:token');
        }
        Log::warning('[mp] subscribe send failed', ['cid' => $cid, 'uid' => $uid, 'tmpl' => $templateKey, 'body' => $body]);

        return response()->json(['code' => 200, 'data' => ['sent' => false, 'reason' => 'wx_error', 'errcode' => $errcode, 'errmsg' => $body['errmsg'] ?? '']]);
    }

    // ---------- 内部 ----------

    private function configured(): bool
    {
        return (string) config('atomic.mp_appid', '') !== '' && (string) config('atomic.mp_appsecret', '') !== '';
    }

    /** @return array{0:int,1:int} */
    private function who(Request $request): array
    {
        return [(int) $request->attributes->get('company_id', 0), (int) $request->attributes->get('user_id', 0)];
    }

    private function openidKey(int $cid, int $uid): string
    {
        return "mp:openid:$cid:$uid";
    }

    private function grantKey(int $cid, int $uid, string $tmpl): string
    {
        return 'mp:grant:'.$cid.':'.$uid.':'.md5($tmpl);
    }

    /** 微信 access_token（缓存 6900s）。失败回 JsonResponse。 */
    private function accessToken(): string|JsonResponse
    {
        $cached = Cache::get('mp:token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $lock = Cache::lock('mp:token:lock', 10);
        try {
            $lock->block(5);
            $cached = Cache::get('mp:token');
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
            $res = Http::timeout(self::TIMEOUT)->get(self::WX_API.'/cgi-bin/token', [
                'grant_type' => 'client_credential',
                'appid' => config('atomic.mp_appid'),
                'secret' => config('atomic.mp_appsecret'),
            ]);
            $body = $res->json();
            $token = is_array($body) ? (string) ($body['access_token'] ?? '') : '';
            if ($token === '') {
                return $this->wxError($body, 'token');
            }
            $ttl = max(60, min(6900, (int) ($body['expires_in'] ?? 7200) - 300));
            Cache::put('mp:token', $token, $ttl);

            return $token;
        } catch (ConnectionException) {
            return $this->wxUnreachable();
        } catch (\Throwable $e) {
            Log::warning('[mp] token lock/fetch failed', ['e' => $e->getMessage()]);

            return response()->json(['code' => 'MP_TOKEN_FAILED', 'message' => '获取微信凭证失败。'], 502);
        } finally {
            optional($lock)->release();
        }
    }

    /** 订阅消息 data 既接受 {key:{value}} 也接受 {key:"value"}；值做长度裁剪（thing 20 字 / 其它 32）。 */
    private function normalizeTemplateData(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $k = (string) $k;
            if (! preg_match('/^[a-z_]+\d+$/', $k)) {
                continue;
            }
            $val = is_array($v) ? ($v['value'] ?? '') : $v;
            $val = is_scalar($val) ? (string) $val : '';
            $limit = str_starts_with($k, 'thing') ? 20 : (str_starts_with($k, 'name') ? 10 : 32);
            if (mb_strlen($val) > $limit) {
                $val = mb_substr($val, 0, $limit - 1).'…';
            }
            $out[$k] = ['value' => $val === '' ? '-' : $val];
        }

        return $out;
    }

    private function notConfigured(): JsonResponse
    {
        return response()->json([
            'code' => 'MP_NOT_CONFIGURED',
            'message' => '小程序 AppSecret 未配置（/opt/jdy2/jdy2.conf 的 JDY2_MP_APPSECRET）。',
        ], 503);
    }

    private function wxUnreachable(): JsonResponse
    {
        return response()->json(['code' => 'MP_WX_UNREACHABLE', 'message' => '微信接口不可达。'], 502);
    }

    private function wxError(mixed $body, string $api): JsonResponse
    {
        $errcode = is_array($body) ? (int) ($body['errcode'] ?? -1) : -1;
        $errmsg = is_array($body) ? (string) ($body['errmsg'] ?? '') : '';
        Log::warning("[mp] $api failed", ['errcode' => $errcode, 'errmsg' => $errmsg]);

        return response()->json([
            'code' => 'MP_WX_ERROR',
            'message' => "微信接口返回错误（{$errcode}）：{$errmsg}",
            'errcode' => $errcode,
        ], 502);
    }
}
