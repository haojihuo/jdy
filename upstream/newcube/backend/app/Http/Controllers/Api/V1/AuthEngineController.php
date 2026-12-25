<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\ExternalAuth\ExternalAuthService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 认证引擎网关控制器。
 * remote 模式：HTTP 转发到 users-service auth 接口。
 * local 模式：users-service 的 Sanctum + user_companies 均在独立库（newcube_users），
 *            无法在进程内复用，统一返回 501 提示切换 remote 模式使用。
 */
class AuthEngineController extends Controller
{
    private const MOBILE_REGEX = '/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/';

    /** @return list<string> */
    private function mobileRules(): array
    {
        return ['required', 'string', 'regex:'.self::MOBILE_REGEX];
    }

    /** @return list<string> */
    private function passwordRules(): array
    {
        return ['required', 'string', 'regex:/^\w{6,18}$/'];
    }

    private function usersHttp(int $timeout = 15): \Illuminate\Http\Client\PendingRequest
    {
        $pending = Http::acceptJson()->timeout($timeout)->withHeaders(\App\Support\Jdy2\LoginSource::headers(request())); // jdy2-xg: login source
        $acceptLanguage = request()->header('Accept-Language');
        if (is_string($acceptLanguage) && $acceptLanguage !== '') {
            $pending = $pending->withHeaders(['Accept-Language' => $acceptLanguage]);
        }

        return $pending;
    }
    /**
     * 用户注册：用户名 + 手机号 + 验证码 + 密码。
     * POST /api/v1/auth/register  { username, mobile, code, password }
     * → { user_id, username, mobile }
     */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => 'required|string|max:128',
            'mobile' => $this->mobileRules(),
            'code' => 'required|string|regex:/^\d{6}$/',
            'password' => $this->passwordRules(),
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/register',
                $data
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 发送短信验证码（注册 / 找回密码 / 修改密码）。
     * POST /api/v1/auth/sms/send  { mobile, scene }
     */
    public function sendSms(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => $this->mobileRules(),
            'scene' => 'required|string|in:register,reset_password,change_password',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->post(
                    config('atomic.users_url').'/api/v1/auth/sms/send',
                    $data
                );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 找回密码（未登录）。
     * POST /api/v1/auth/reset-password  { mobile, code, password }
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => $this->mobileRules(),
            'code' => 'required|string|regex:/^\d{6}$/',
            'password' => $this->passwordRules(),
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/reset-password',
                $data
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 建企前会话：签发 company_id=null 的 Bearer Token（无公司新用户或已有公司用户再建企）。
     * POST /api/v1/auth/prelogin-session  { username, password, client? }
     */
    public function preloginSession(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => 'required|string|max:128',
            'password' => 'required|string|max:255',
            'client' => 'sometimes|nullable|string|in:pc,h5,miniprogram',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/prelogin-session',
                $data
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 第一步：验证用户名/密码，返回该用户可登录的公司列表。
     * POST /api/v1/auth/companies  { username, password }
     * → { user_id, companies: [{ company_id }] }
     */
    public function companies(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => 'required|string|max:128',
            'password' => 'required|string|max:255',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/companies',
                $data
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 第二步：用户选定公司后提交登录，返回 token。
     * POST /api/v1/auth/login  { username, password, company_id, client? }
     * → { user_id, company_id, token, token_type }
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => 'required|string|max:128',
            'password' => 'required|string|max:255',
            'company_id' => 'required|integer|min:1',
            'client' => 'sometimes|nullable|string|in:pc,h5,miniprogram',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/login',
                $data
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 登出：吊销当前 Bearer token（需携带 Authorization 头透传）。
     * POST /api/v1/auth/logout
     */
    public function logout(Request $request): JsonResponse
    {
        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->post(config('atomic.users_url').'/api/v1/auth/logout');

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 当前登录信息：user_id、username、Token 绑定的 company_id。
     * GET /api/v1/auth/me
     */
    public function me(Request $request): JsonResponse
    {
        // jdy2-audit: Z-067 reuse me —— 鉴权中间件本次请求刚取到的 /auth/me 结果，原样返回，不再重复请求 users-service
        $jdy2FreshMe = $request->attributes->get('jdy2_me_fresh');
        if (is_array($jdy2FreshMe)) {
            return response()->json($jdy2FreshMe);
        }

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->get(config('atomic.users_url').'/api/v1/auth/me');

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 返回外部系统使用的登录上下文。
     *
     * 该接口只复用当前津点云 Bearer Token，不执行登录、不生成新 Token，
     * 并根据 app_code 校验当前用户是否拥有对应的系统入口权限。
     * POST /api/v1/external-auth/context { app_code }
     */
    public function externalAuthContext(Request $request, ExternalAuthService $externalAuthService): JsonResponse
    {
        $data = $request->validate([
            'app_code' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/'],
        ]);

        $session = $externalAuthService->authenticate($request->header('Authorization'));
        if (! ($session['ok'] ?? false)) {
            return response()->json($session['body'], (int) $session['status']);
        }

        $appCode = (string) $data['app_code'];
        $companyId = (int) $session['company_id'];
        $userId = (int) $session['user_id'];
        $context = $externalAuthService->resolve($appCode, $companyId, $userId);

        if ($context === null) {
            return response()->json([
                'code' => 'EXTERNAL_APP_NOT_REGISTERED',
                'message' => __('api.external_app_not_registered'),
            ], 403);
        }

        if (! $context['allowed']) {
            return response()->json([
                'code' => 'EXTERNAL_APP_FORBIDDEN',
                'message' => __('api.external_app_forbidden'),
                'app_code' => $appCode,
            ], 403);
        }

        return response()->json([
            'app_code' => $context['app_code'],
            'allowed' => true,
            'user_id' => $userId,
            'company_id' => $companyId,
            'username' => (string) $session['username'],
            'company_name' => (string) $session['company_name'],
            'company_status' => (string) $session['company_status'],
            'route_key' => $context['route_key'],
            'permissions' => $context['permission_key'] === '' ? [] : [$context['permission_key']],
        ]);
    }

    /**
     * 修改密码（已登录）。
     * POST /api/v1/auth/change-password
     * - 短信改密：{ mobile, code, password }
     * - 首次改密：{ current_password, password }
     */
    public function changePassword(Request $request): JsonResponse
    {
        if ($request->filled('current_password')) {
            $data = $request->validate([
                'current_password' => 'required|string|max:255',
                'password' => $this->passwordRules(),
            ]);
        } else {
            $data = $request->validate([
                'mobile' => $this->mobileRules(),
                'code' => 'required|string|regex:/^\d{6}$/',
                'password' => $this->passwordRules(),
            ]);
        }

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->post(config('atomic.users_url').'/api/v1/auth/change-password', $data);

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 生成公众号网页授权 URL（按 company_id 从 company-service 读取微信配置）。
     * POST /api/v1/auth/wechat/authorize-url  { company_id, redirect_uri, state?, scope? }
     */
    public function wechatAuthorizeUrl(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'redirect_uri' => 'required|string|url|max:2048',
            'test_ticket' => 'sometimes|nullable|string|max:200', // jdy2-wxbind: test ticket
            'state' => 'sometimes|nullable|string|max:128',
            'scope' => 'sometimes|nullable|string|in:snsapi_base,snsapi_userinfo',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/wechat/authorize-url',
                $data
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 公众号网页授权：code 换取 openid（不落库）。
     * POST /api/v1/auth/wechat/openid  { company_id, code }
     */
    public function wechatOpenid(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'code' => 'required|string|max:512',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/wechat/openid',
                $data
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 微信扫码登录：code 换取可登录公司列表与短期 ticket。
     * POST /api/v1/auth/wechat/companies  { code, channel?: oa|open_platform }
     */
    public function wechatLoginCompanies(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:512',
            'channel' => 'sometimes|string|in:oa,open_platform',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/wechat/companies',
                $data,
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 微信扫码登录：ticket + company_id 签发 Token。
     * POST /api/v1/auth/wechat/login  { wechat_login_ticket, company_id, client? }
     */
    public function wechatLogin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'wechat_login_ticket' => 'required|string|max:128',
            'company_id' => 'required|integer|min:1',
            'client' => 'sometimes|nullable|string|in:pc,h5,miniprogram',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/wechat/login',
                $data,
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * OA H5 静默登录：company_id + OA OAuth code → Token 或 bind_ticket。
     * POST /api/v1/auth/wechat/oa-login  { company_id, code }
     */
    public function wechatOaLogin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'code' => 'required|string|max:512',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/wechat/oa-login',
                $data,
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * OA H5 绑定登录：bind_ticket + 手机号密码 → 绑定 openid + 签发 Token。
     * POST /api/v1/auth/wechat/oa-bindlogin  { company_id, bind_ticket, mobile, password }
     */
    public function wechatOaBindLogin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'bind_ticket' => 'required|string|max:128',
            'mobile' => $this->mobileRules(),
            'password' => $this->passwordRules(),
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()->post(
                config('atomic.users_url').'/api/v1/auth/wechat/oa-bindlogin',
                $data,
            );

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 已登录用户绑定微信。
     * POST /api/v1/auth/wechat/bind  { code, channel?: oa|open_platform, company_id?: int }
     */
    public function wechatBind(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:512',
            'channel' => 'sometimes|string|in:oa,open_platform',
            'company_id' => 'nullable|integer|min:1',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->post(config('atomic.users_url').'/api/v1/auth/wechat/bind', $data);

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 已登录用户解绑微信。
     * POST /api/v1/auth/wechat/unbind
     */
    public function wechatUnbind(Request $request): JsonResponse
    {
        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->post(config('atomic.users_url').'/api/v1/auth/wechat/unbind');

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 已登录用户查询微信绑定与开放平台配置状态。
     * GET /api/v1/auth/wechat/bind/status
     */
    public function wechatBindStatus(Request $request): JsonResponse
    {
        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->get(config('atomic.users_url').'/api/v1/auth/wechat/bind/status');

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 管理员为成员创建微信代绑 ticket。
     * POST /api/v1/auth/wechat/member-bind-ticket  { target_user_id, channel?: open_platform }
     */
    public function wechatMemberBindTicket(Request $request): JsonResponse
    {
        $data = $request->validate([
            'target_user_id' => 'required|integer|min:1',
            'channel' => 'sometimes|string|in:open_platform',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->post(config('atomic.users_url').'/api/v1/auth/wechat/member-bind-ticket', $data);

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 管理员确认成员微信代绑。
     * POST /api/v1/auth/wechat/member-bind-confirm  { bind_ticket, code, channel?: open_platform }
     */
    public function wechatMemberBindConfirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bind_ticket' => 'required|string|max:128',
            'code' => 'required|string|max:512',
            'channel' => 'sometimes|string|in:open_platform',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp()
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->post(config('atomic.users_url').'/api/v1/auth/wechat/member-bind-confirm', $data);

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }

    /**
     * 创建企业（已登录 Bearer）。
     * POST /api/v1/auth/create-enterprise
     */
    public function createEnterprise(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:64',
            'contact' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string|max:512',
            'identity_type' => 'sometimes|nullable|string|max:32',
            'plan_id' => 'sometimes|nullable|integer|min:1',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = $this->usersHttp((int) config('jdy2_guard.create_enterprise_timeout', 90)) /* jdy2-audit: Z-121 */
                ->withHeaders(['Authorization' => $request->header('Authorization', '')])
                ->post(config('atomic.users_url').'/api/v1/auth/create-enterprise', $data);

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'code' => 'REMOTE_MODE_REQUIRED',
            'message' => __('api.remote_mode_required'),
        ], 501);
    }
}
