<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\AuthMeCache;
use App\Support\Jdy2\LoginSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（SL 包）：短信验证码登录 / 短信找回密码的网关转发（公开接口，不鉴权）。
 * 路由由 Jdy2SmsAuthServiceProvider 注册；业务、频控、审计都在 users-service（Jdy2SmsAuthController / SmsAuthService）。
 *
 * 网关这边只做三件事：
 *  1. 只转发白名单字段（不把客户端任意字段带下去）；
 *  2. 把真实来源 IP（$request->ip()，trustProxies 补丁之后是 nginx 前的客户端地址）放进 X-Jdy2-Client-Ip，
 *     客户端自己带的同名头一律丢掉 —— users-service 按它做「同 IP 每小时上限」和审计；
 *  3. 重置密码成功后立即作废该用户在网关的 /auth/me 缓存，并把内部字段 revoked_user_id 从响应里去掉。
 * users-service 连不上时回 503 AUTH_SERVICE_UNAVAILABLE（同 A 包 logout-all 的写法）。
 * 外层的 nginx jdy2_sms 限速区按前缀 /api/v1/auth/sms/ 生效，这几条都在里面。
 */
class Jdy2SmsAuthController extends Controller
{
    public function options(Request $request): JsonResponse
    {
        $response = $this->forward($request, 'GET', 'options', []);
        // PR2 包：注册模式以网关为准（守卫按它放行）；users-service 的 sms_register 是第二道开关，两边都开才算开
        $data = $response->getData(true);
        if (is_array($data) && $response->getStatusCode() === 200) {
            $mode = \App\Http\Middleware\Jdy2PublicAuthFlowGuard::registerMode();
            $data['register_mode'] = $mode;
            $data['sms_register'] = $mode !== 'closed' && (bool) ($data['sms_register'] ?? false);
            $response->setData($data);
        }

        return $response;
    }

    public function code(Request $request): JsonResponse
    {
        return $this->forward($request, 'POST', 'code', ['mobile', 'scene']);
    }

    public function companies(Request $request): JsonResponse
    {
        return $this->forward($request, 'POST', 'companies', ['mobile', 'code']);
    }

    public function login(Request $request): JsonResponse
    {
        return $this->forward($request, 'POST', 'login', ['sms_login_ticket', 'company_id', 'client']);
    }

    /** PR2 包：短信注册（scene=register 的码）。放不放行由守卫按 JDY2_REGISTER_MODE 判，票据由 Jdy2ReferralCapture 处理 */
    public function register(Request $request): JsonResponse
    {
        return $this->forward($request, 'POST', 'register', ['mobile', 'code', 'password', 'username']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $response = $this->forward($request, 'POST', 'reset-password', ['mobile', 'code', 'password']);
        $data = $response->getData(true);
        if (is_array($data) && array_key_exists('revoked_user_id', $data)) {
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                AuthMeCache::revokeUser((int) $data['revoked_user_id']);
            }
            unset($data['revoked_user_id']);
            $response->setData($data);
        }

        return $response;
    }

    /**
     * @param  list<string>  $fields
     */
    private function forward(Request $request, string $method, string $action, array $fields): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json(['code' => 'REMOTE_MODE_REQUIRED', 'message' => __('api.remote_mode_required')], 501);
        }

        $body = [];
        foreach ($fields as $f) {
            $v = $request->input($f);
            if (is_scalar($v)) {
                $body[$f] = is_string($v) ? trim($v) : $v;
            }
        }
        if (isset($body['password']) && is_string($request->input('password'))) {
            $body['password'] = (string) $request->input('password'); // 密码不 trim
        }

        $headers = ['X-Jdy2-Client-Ip' => (string) $request->ip()] + LoginSource::headers($request);
        foreach (['Accept-Language', 'User-Agent'] as $h) {
            $v = $request->header($h);
            if (is_string($v) && $v !== '') {
                $headers[$h] = mb_substr($v, 0, 255);
            }
        }

        $url = rtrim((string) config('atomic.users_url'), '/').'/api/v1/auth/sms/'.$action;
        try {
            $pending = Http::acceptJson()->timeout(15)->withHeaders($headers);
            $r = $method === 'GET' ? $pending->get($url) : $pending->asJson()->post($url, $body);
        } catch (Throwable $e) {
            // 只记异常类名：连接异常的文案里带完整的内部请求地址（XS / RS P1-1）
            Log::warning('jdy2_sms_auth.users_unreachable', ['action' => $action, 'error' => (new \ReflectionClass($e))->getShortName()]);

            return response()->json(['code' => 'AUTH_SERVICE_UNAVAILABLE', 'message' => '登录服务暂时不可用，请稍后重试'], 503);
        }

        $json = $r->json();
        if (! is_array($json)) {
            Log::warning('jdy2_sms_auth.users_bad_response', ['action' => $action, 'status' => $r->status()]);

            return response()->json(['code' => 'AUTH_SERVICE_UNAVAILABLE', 'message' => '登录服务暂时不可用，请稍后重试'], 503);
        }

        $response = response()->json($json, $r->status());
        $retry = $r->header('Retry-After');
        if ($retry !== '') {
            $response->header('Retry-After', $retry);
        }

        return $response;
    }
}
