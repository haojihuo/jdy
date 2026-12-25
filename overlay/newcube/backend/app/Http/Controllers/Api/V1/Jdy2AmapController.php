<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\AmapProxy;
use App\Support\Jdy2\AmapSettings;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * 高德地图：配置、给网页用的公开部分、代发请求（overlay 新增文件）。
 *
 *   GET  /api/v1/amap/config                 登录：有没有配好、Key、转发地址；同时发一张通行 Cookie。绝不含安全密钥
 *   GET  /api/v1/amap/_AMapService/{path}    通行 Cookie：按名单代发给高德，服务端补 key 和安全密钥
 *   GET  /api/v1/ops/config/amap             平台管理员：填没填、后 4 位
 *   POST /api/v1/ops/config/amap             平台管理员：保存 {key?, security_code?}，留空 = 不改
 *   POST /api/v1/ops/config/amap/clear       平台管理员：清空
 *   POST /api/v1/ops/config/amap/test        平台管理员：用存着的配置真查一次地址
 */
class Jdy2AmapController extends Controller
{
    public function config(Request $request): JsonResponse
    {
        $company = GatewayIdentity::companyId($request);
        $user = GatewayIdentity::userId($request);
        if ($company <= 0 || $user <= 0) {
            return $this->fail(401, 'UNAUTHENTICATED', '请先登录并进入企业');
        }
        $pair = AmapSettings::pair();
        $res = $this->ok([
            'configured' => $pair !== null,
            'key' => $pair['key'] ?? '',
            'service_path' => AmapProxy::COOKIE_PATH.'/_AMapService',
            'ticket_ttl' => max(60, (int) config('jdy2_amap.ticket_ttl', 900)),
        ]);
        if ($pair !== null) {
            $res->headers->setCookie(AmapProxy::ticket($request, $company, $user));
        }

        return $res;
    }

    public function proxy(Request $request, string $path): Response|JsonResponse
    {
        $who = AmapProxy::identity($request);
        if ($who === null) {
            return $this->fail(401, 'AMAP_PASS_REQUIRED', '请刷新页面后再用地图');
        }
        if (! array_key_exists($path, (array) config('jdy2_amap.allow', []))) {
            return $this->fail(404, 'NOT_FOUND', 'Not Found');
        }
        $callback = $request->query('callback');
        if ($callback !== null && (! is_string($callback) || preg_match('/^[A-Za-z_$][\w$]{0,63}(\.[A-Za-z_$][\w$]{0,63}){0,3}$/D', $callback) !== 1)) {
            return $this->fail(400, 'BAD_CALLBACK', '请求不合法');
        }
        if (! $this->allowRate('u:'.$who['c'].':'.$who['u'], (int) config('jdy2_amap.per_user_minute', 60), 60)
            || ! $this->allowRate('c:'.$who['c'].':'.gmdate('Ymd'), (int) config('jdy2_amap.per_company_day', 3000), 86400)) {
            return $this->answer($callback, 429, ['status' => '0', 'info' => 'TOO_FREQUENT', 'infocode' => '10004']);
        }
        $pair = AmapSettings::pair();
        if ($pair === null) {
            return $this->answer($callback, 503, ['status' => '0', 'info' => 'NOT_CONFIGURED', 'infocode' => '10001']);
        }
        $json = AmapProxy::call($path, $request->query(), $pair, $request->getSchemeAndHttpHost());

        return $json === null
            ? $this->answer($callback, 502, ['status' => '0', 'info' => 'SERVER_IS_BUSY', 'infocode' => '10016'])
            : $this->answer($callback, 200, $json);
    }

    public function show(Request $request): JsonResponse
    {
        return $this->deny($request) ?? $this->ok(AmapSettings::view());
    }

    public function save(Request $request): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        $key = $request->input('key');
        $code = $request->input('security_code');
        $key = is_string($key) ? trim($key) : '';
        $code = is_string($code) ? trim($code) : '';
        $now = AmapSettings::pair();
        if ($key === '' && $code === '') {
            return $this->fail(422, 'NOTHING_TO_SAVE', '没有要改的内容');
        }
        foreach (['Key' => $key, '安全密钥' => $code] as $label => $v) {
            if ($v !== '' && preg_match('/^[A-Za-z0-9]{20,64}$/D', $v) !== 1) {
                return $this->fail(422, 'BAD_FORMAT', $label.'的格式不对，请从高德后台完整复制，不要带空格');
            }
        }
        // 两个是配套的：换了 Key，安全密钥也要一起换；第一次填必须两个都填
        if ($code === '' && ($now === null || $key !== $now['key'])) {
            return $this->fail(422, 'SECURITY_REQUIRED', 'Key 和安全密钥是一对，请把安全密钥也填上');
        }
        if ($key === '' && $now === null) {
            return $this->fail(422, 'KEY_REQUIRED', 'Key 和安全密钥是一对，请把 Key 也填上');
        }
        $newKey = $key !== '' ? $key : $now['key'];
        if (hash_equals($newKey, $code)) {
            return $this->fail(422, 'SAME_VALUE', 'Key 和安全密钥填成一样的了，请核对');
        }
        AmapSettings::save($newKey, $code !== '' ? $code : null, GatewayIdentity::userId($request));
        $this->note('saved', $request);

        return $this->ok(AmapSettings::view(), '已保存');
    }

    public function clear(Request $request): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        AmapSettings::clear(GatewayIdentity::userId($request));
        $this->note('cleared', $request);

        return $this->ok(AmapSettings::view(), '已清空');
    }

    public function test(Request $request): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        $pair = AmapSettings::pair();
        if ($pair === null) {
            return $this->fail(422, 'NOT_CONFIGURED', '请先填好 Key 和安全密钥并保存');
        }
        if (! $this->allowRate('t:'.GatewayIdentity::userId($request), (int) config('jdy2_amap.test_per_minute', 6), 60)) {
            return $this->fail(429, 'TOO_FREQUENT', '试得太频繁了，请过一分钟再试');
        }
        $json = AmapProxy::call('v3/geocode/geo', ['address' => '北京市朝阳区阜通东大街6号'], $pair, $request->getSchemeAndHttpHost());
        if ($json === null) {
            return $this->ok(['passed' => false, 'message' => '服务器连不上高德，请稍后再试']);
        }
        $passed = ($json['status'] ?? '') === '1' && ! empty($json['geocodes']);

        return $this->ok([
            'passed' => $passed,
            'message' => $passed ? 'Key 和安全密钥能用，地址能查到坐标' : AmapProxy::explain((string) ($json['infocode'] ?? '')),
        ]);
    }

    private function allowRate(string $name, int $max, int $seconds): bool
    {
        return RateLimiter::hit('jdy2_amap:'.$name, $seconds) <= max(1, $max);
    }

    /** 内容一律是我们重新编码的 JSON，不把高德返回的原文当脚本吐给网页 @param array<string, mixed> $json */
    private function answer(?string $callback, int $status, array $json): Response
    {
        $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
        // <script> 方式的请求遇到非 200 拿不到内容，会一直等；所以带 callback 时用 200 把错误说清楚
        $res = $callback === null
            ? new Response($body, $status, ['Content-Type' => 'application/json; charset=utf-8'])
            : new Response('/**/'.$callback.'('.$body.');', 200, ['Content-Type' => 'application/javascript; charset=utf-8']);
        $res->headers->set('Cache-Control', 'no-store, private');
        $res->headers->set('X-Content-Type-Options', 'nosniff');

        return $res;
    }

    private function deny(Request $request): ?JsonResponse
    {
        return BillingContext::isPlatformAdmin($request) ? null : $this->fail(403, 'PLATFORM_ONLY', '该功能仅平台管理员可用');
    }

    /** 只记谁、什么时候动过，不记内容 */
    private function note(string $what, Request $request): void
    {
        Log::info('jdy2_amap.settings_'.$what, ['user_id' => GatewayIdentity::userId($request), 'ip' => $request->ip()]);
    }

    /** @param array<string, mixed> $data */
    private function ok(array $data, string $message = 'ok'): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => $message, 'data' => $data])->header('Cache-Control', 'no-store, private');
    }

    private function fail(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status)->header('Cache-Control', 'no-store, private');
    }
}
