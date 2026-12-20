<?php

namespace App\Http\Controllers;

use App\Domain\Auth\AuthConstants;
use App\Domain\Auth\WechatBindService;
use App\Domain\Auth\WechatLoginService;
use App\Domain\Auth\WechatMemberBindService;
use App\Domain\Auth\WechatOaLoginService;
use App\Domain\Auth\WechatOfficialAccountAuthService;
use App\Domain\Auth\WechatOpenidExchangeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

class WechatAuthController extends Controller
{
    public function __construct(
        private readonly WechatOfficialAccountAuthService $wechatAuth,
        private readonly WechatBindService $wechatBind,
        private readonly WechatLoginService $wechatLogin,
        private readonly WechatMemberBindService $wechatMemberBind,
        private readonly WechatOaLoginService $wechatOaLogin,
    ) {}

    /**
     * 生成公众号网页授权 URL（按 company_id 从 company-service 读取微信配置）。
     *
     * POST /api/v1/auth/wechat/authorize-url
     * { "company_id": int, "redirect_uri": string, "state"?: string, "scope"?: "snsapi_base"|"snsapi_userinfo" }
     */
    public function authorizeUrl(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'redirect_uri' => 'required|string|url|max:2048',
            'state' => 'sometimes|nullable|string|max:128',
            'scope' => 'sometimes|nullable|string|in:snsapi_base,snsapi_userinfo',
        ]);

        try {
            return response()->json(
                $this->wechatAuth->buildOAuthAuthorizeUrl(
                    (int) $data['company_id'],
                    (string) $data['redirect_uri'],
                    isset($data['state']) ? (string) $data['state'] : null,
                    isset($data['scope']) ? (string) $data['scope'] : null,
                ),
            );
        } catch (WechatOpenidExchangeException $e) {
            return $this->wechatErrorResponse($e);
        }
    }

    /**
     * 公众号网页授权：用 OAuth code 换取 openid。
     *
     * POST /api/v1/auth/wechat/openid  { "company_id": int, "code": string }
     */
    public function openid(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'code' => 'required|string|max:512',
        ]);

        try {
            return response()->json(
                $this->wechatAuth->openidByOAuthCode((int) $data['company_id'], $data['code']),
            );
        } catch (WechatOpenidExchangeException $e) {
            return $this->wechatErrorResponse($e);
        }
    }

    /**
     * Bind WeChat for the authenticated user (openid/unionid onto users table).
     *
     * POST /api/v1/auth/wechat/bind
     * { "code": string, "channel"?: "oa"|"open_platform", "company_id"?: int }
     * Default channel is open_platform; oa requires company_id.
     */
    public function bind(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:512',
            'channel' => 'sometimes|string|in:oa,open_platform',
            'company_id' => 'nullable|integer|min:1',
        ]);

        $channel = isset($data['channel'])
            ? (string) $data['channel']
            : WechatBindService::CHANNEL_OPEN_PLATFORM;

        if ($channel === WechatBindService::CHANNEL_OA && empty($data['company_id'])) {
            ApiError::field('WECHAT_COMPANY_ID_REQUIRED', 'company_id', 'auth.wechat_company_id_required');
        }

        /** @var \App\Models\User $user */
        $user = $request->user();

        try {
            $result = $this->wechatBind->bindForUser(
                $user,
                (string) $data['code'],
                $channel,
                isset($data['company_id']) ? (int) $data['company_id'] : null,
            );
        } catch (WechatOpenidExchangeException $e) {
            return $this->wechatErrorResponse($e);
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e);
        }

        return response()->json($result);
    }

    /**
     * 已登录用户解绑微信。
     *
     * POST /api/v1/auth/wechat/unbind
     */
    public function unbind(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        try {
            $result = $this->wechatBind->unbindForUser($user);
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e);
        }

        return response()->json($result);
    }

    /**
     * 微信扫码登录第一步：OAuth code 换取可登录公司列表与短期 ticket。
     *
     * POST /api/v1/auth/wechat/companies  { "code": string, "channel"?: "oa"|"open_platform" }
     */
    public function loginCompanies(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:512',
            'channel' => 'sometimes|string|in:oa,open_platform',
        ]);

        $channel = isset($data['channel'])
            ? (string) $data['channel']
            : WechatBindService::CHANNEL_OPEN_PLATFORM;

        try {
            return response()->json(
                $this->wechatLogin->companiesForCode((string) $data['code'], $channel),
            );
        } catch (WechatOpenidExchangeException $e) {
            return $this->wechatErrorResponse($e);
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e);
        }
    }

    /**
     * 微信扫码登录第二步：ticket + company_id 签发 Token。
     *
     * POST /api/v1/auth/wechat/login  { "wechat_login_ticket": string, "company_id": int, "client"?: "pc"|"h5" }
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'wechat_login_ticket' => 'required|string|max:128',
            'company_id' => 'required|integer|min:1',
            'client' => 'sometimes|nullable|string|in:'.implode(',', AuthConstants::passwordAuthClients()),
        ]);

        try {
            $client = $data['client'] ?? AuthConstants::AUTH_CLIENT_PC;
            if (! AuthConstants::isValidPasswordAuthClient((string) $client)) {
                $client = AuthConstants::AUTH_CLIENT_PC;
            }

            return response()->json(
                $this->wechatLogin->loginWithTicket(
                    (string) $data['wechat_login_ticket'],
                    (int) $data['company_id'],
                    (string) $client,
                ),
            );
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e);
        }
    }

    /**
     * 查询当前用户微信绑定与开放平台配置状态。
     *
     * GET /api/v1/auth/wechat/bind/status
     */
    public function bindStatus(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $appId = (string) config('wechat.open_platform.app_id', '');
        $secret = (string) config('wechat.open_platform.secret', '');

        return response()->json([
            'wechat_bound' => $this->wechatBind->isWechatBound($user),
            'wechat_bound_at' => $user->wechat_bound_at?->toIso8601String(),
            'open_platform' => [
                'app_id_configured' => $appId !== '',
                'secret_configured' => $secret !== '',
                'app_id' => $appId !== '' ? $appId : null,
            ],
            'redirect_path' => '/user-center/wechat-bind-callback',
        ]);
    }

    /**
     * 管理员为成员创建微信代绑 ticket。
     *
     * POST /api/v1/auth/wechat/member-bind-ticket
     * { "target_user_id": int, "channel"?: "open_platform" }
     */
    public function memberBindTicket(Request $request): JsonResponse
    {
        $data = $request->validate([
            'target_user_id' => 'required|integer|min:1',
            'channel' => 'sometimes|string|in:open_platform',
        ]);

        $channel = isset($data['channel'])
            ? (string) $data['channel']
            : WechatBindService::CHANNEL_OPEN_PLATFORM;

        /** @var \App\Models\User $operator */
        $operator = $request->user();
        $companyId = $this->resolveTokenCompanyId($request);

        try {
            $result = $this->wechatMemberBind->createTicket(
                $operator,
                $companyId,
                (int) $data['target_user_id'],
                $channel,
            );
        } catch (WechatOpenidExchangeException $e) {
            return $this->wechatErrorResponse($e);
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json($result);
    }

    /**
     * 管理员确认成员微信代绑。
     *
     * POST /api/v1/auth/wechat/member-bind-confirm
     * { "bind_ticket": string, "code": string, "channel"?: "open_platform" }
     */
    public function memberBindConfirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bind_ticket' => 'required|string|max:128',
            'code' => 'required|string|max:512',
            'channel' => 'sometimes|string|in:open_platform',
        ]);

        $channel = isset($data['channel'])
            ? (string) $data['channel']
            : WechatBindService::CHANNEL_OPEN_PLATFORM;

        /** @var \App\Models\User $operator */
        $operator = $request->user();
        $companyId = $this->resolveTokenCompanyId($request);

        try {
            $result = $this->wechatMemberBind->confirmBind(
                $operator,
                $companyId,
                (string) $data['bind_ticket'],
                (string) $data['code'],
                $channel,
            );
        } catch (WechatOpenidExchangeException $e) {
            return $this->wechatErrorResponse($e);
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json($result);
    }

    /**
     * OA H5 silent login: exchange company OA OAuth code for a token or bind_ticket.
     *
     * POST /api/v1/auth/wechat/oa-login  { company_id: int, code: string }
     */
    public function oaLogin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'code' => 'required|string|max:512',
        ]);

        try {
            return response()->json(
                $this->wechatOaLogin->loginByOaCode(
                    (int) $data['company_id'],
                    (string) $data['code'],
                ),
            );
        } catch (WechatOpenidExchangeException $e) {
            return $this->wechatErrorResponse($e);
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e);
        }
    }

    /**
     * OA H5 bind + login: bind OA openid to user via mobile + password and issue a token.
     *
     * POST /api/v1/auth/wechat/oa-bindlogin
     * { company_id: int, bind_ticket: string, mobile: string, password: string }
     */
    public function oaBindLogin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'bind_ticket' => 'required|string|max:128',
            'mobile' => 'required|string|max:20',
            'password' => 'required|string|max:128',
        ]);

        try {
            return response()->json(
                $this->wechatOaLogin->bindAndLogin(
                    (int) $data['company_id'],
                    (string) $data['bind_ticket'],
                    (string) $data['mobile'],
                    (string) $data['password'],
                ),
            );
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e);
        }
    }

    private function resolveTokenCompanyId(Request $request): int
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();
        if ($token instanceof \App\Models\PersonalAccessToken && $token->company_id !== null) {
            return (int) $token->company_id;
        }

        return 0;
    }

    private function validationErrorResponse(ValidationException $e): JsonResponse
    {
        return ApiError::validationResponse($e);
    }

    private function wechatErrorResponse(WechatOpenidExchangeException $e): JsonResponse
    {
        $body = ['code' => 'WECHAT_OAUTH_FAILED', 'message' => $e->getMessage()];
        if ($e->wechatErrcode !== null) {
            $body['wechat_errcode'] = $e->wechatErrcode;
        }

        return response()->json($body, $e->httpStatus);
    }
}
