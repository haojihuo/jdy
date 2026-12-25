<?php

namespace App\Http\Middleware;

use App\Domain\Auth\AuthConstants;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Jdy2\DelegateBindGuard;
use App\Support\Jdy2\GatewayAuthCache;
use App\Support\Jdy2\LoginGuard;
use App\Support\Jdy2\MeContextCache;
use App\Support\Jdy2\OaLogin;
use App\Support\Jdy2\PasswordPolicy;
use App\Support\Jdy2\TokenPolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 B 包）：users-service 的全局中间件，只做几件「在请求进出口就能办」的事，
 * 上游的控制器和路由都不动。
 *
 *  1. Z-128：一律按 JSON 接口对待。网关调过来不带 Accept: application/json，token 无效时框架想重定向到
 *     不存在的 login 路由，结果抛 RouteNotFoundException → 500，前端收不到 401、不会走统一的登出逻辑。
 *  2. Z-033：输错密码的限制，按「账号 + 来源」数，账号总量另有较高的上限（LoginGuard）。
 *  3. Z-016：成员被冻结后，立刻删掉他在这家企业的 token（TokenPolicy 已经会拒绝，这里是把废 token 清掉）。
 *     凡是吊销 token 的地方（冻结、踢企业会话、登出、改密 / 重置密码），都顺手通知网关清它的鉴权缓存（GatewayAuthCache）。
 *  4. Z-067：成员级别 / 状态变了、企业会话被清空时，丢掉 /auth/me 用的短缓存。
 *  5. 修复时新发现（与 Z-031 同一类）：企业管理员改成员手机号，改的是「平台账号」的登录手机号。
 *     而把任意已注册手机号加为本企业成员不需要对方同意 —— 加进来、把手机号改成自己的、再走短信找回密码，
 *     就接管了对方在所有企业的身份。这里和代绑微信用同一条限制：只有本企业代开、本人还没登录过的账号才能被管理员改号，
 *     其余账号的手机号只能本人改。开关 MEMBER_MOBILE_GUARD（默认开）。
 *  6. FD8 F2：改密拒绝弱口令（PasswordPolicy）；建企业名称上限 128（与租户库根部门名一致，超长会开通失败）。
 */
class Jdy2IdentityGuard
{
    private const LOGIN_PATHS = ['api/v1/auth/login', 'api/v1/auth/companies', 'api/v1/auth/prelogin-session', self::OA_BIND_PATH];

    /** 公众号首次进入时用手机号 + 密码确认本人（契约 product/31 必修漏洞 3）：和密码登录共用同一个失败计数，换入口猜不出更多次 */
    private const OA_BIND_PATH = 'api/v1/auth/wechat/oa-bindlogin';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/*')) {
            return $next($request);
        }

        $request->headers->set('Accept', 'application/json');

        $login = $this->loginGuard($request);
        $blocked = $login?->enter();
        if ($blocked !== null) {
            return $blocked;
        }

        $denied = $this->denyMemberMobileChange($request);
        if ($denied !== null) {
            return $denied;
        }

        $closed = $this->denyLegacySmsFlow($request);
        if ($closed !== null) {
            return $closed;
        }

        $response = $next($request);

        try {
            $login?->leave($response);
            if ($request->isMethod('POST') && $request->is('api/v1/auth/sms/companies', 'api/v1/auth/sms/reset-password')) {
                LoginGuard::trustAfterSms($request, $response);
            }
            $this->afterInternalWrite($request, $response);
        } catch (Throwable $e) {
            // 收尾动作失败不能把已经成功的请求变成 500
            Log::warning('jdy2.identity_guard.after_failed', ['path' => $request->decodedPath(), 'error' => $e->getMessage()]);
        }

        return $response;
    }

    private function denyMemberMobileChange(Request $request): ?Response
    {
        if (! (bool) config('jdy2.member_mobile_guard', true)
            || ! $request->isMethod('PATCH')
            || preg_match('#^api/v1/users/(\d+)/mobile$#', $request->decodedPath(), $m) !== 1) {
            return null;
        }

        /** @var User|null $user */
        $user = User::query()->find((int) $m[1]);
        $mobile = trim((string) $request->input('mobile', ''));
        // 账号不存在、手机号没变：交给上游照常处理（成员编辑表单每次都会把原手机号带上来）
        if ($user === null || $mobile === '' || (string) ($user->mobile ?? '') === $mobile) {
            return null;
        }
        if (DelegateBindGuard::isProvisionedHereAndNeverLoggedIn($user, (int) $request->input('company_id', 0))) {
            return null;
        }

        $message = '该成员已启用自己的平台账号，手机号只能由本人修改。';
        Log::warning('jdy2.member_mobile_change_denied', [
            'user_id' => (int) $user->id,
            'company_id' => (int) $request->input('company_id', 0),
            'operator_user_id' => (int) $request->input('operator_user_id', 0),
        ]);

        return response()->json([
            'code' => 'USER_MOBILE_CHANGE_FORBIDDEN',
            'message' => $message,
            'errors' => ['mobile' => [$message]],
        ], 422);
    }

    /**
     * FD8 F2（E01 P2-1 / E10 P1-5）：强制改密 / 主动改密拒绝弱口令（123456 之类），规则见 PasswordPolicy，前端同一套。
     * 只管 change-password；短信找回密码、短信注册在 SmsAuthService 里查，由 WEAK_PASSWORD_GUARD 控制，缺省关（XC）。
     */
    private function denyWeakPassword(Request $request): ?Response
    {
        if (! $request->isMethod('POST') || ! $request->is('api/v1/auth/change-password') || ! $request->has('password')) {
            return null;
        }
        $reason = PasswordPolicy::check($request->input('password'));
        if ($reason === null) {
            return null;
        }

        return response()->json([
            'code' => 'AUTH_PASSWORD_WEAK',
            'message' => $reason,
            'errors' => ['password' => [$reason]],
        ], 422);
    }

    /** FD8 F2（E01 P1-3）：企业名称上限与租户库根部门名（org_dept.name varchar(128)）一致，前端 COMPANY_NAME_MAX_LENGTH 同值 */
    public const COMPANY_NAME_MAX = 128;

    private function denyLongCompanyName(Request $request): ?Response
    {
        if (! $request->isMethod('POST') || ! $request->is('api/v1/auth/create-enterprise')) {
            return null;
        }
        $name = $request->input('name');
        if (! is_string($name) || mb_strlen(trim($name)) <= self::COMPANY_NAME_MAX) {
            return null;
        }
        $message = '企业名称最多 '.self::COMPANY_NAME_MAX.' 个字，请改短一点'; // 和页面、company-service 的提示同一句

        return response()->json(['code' => 'VALIDATION_FAILED', 'message' => $message, 'errors' => ['name' => [$message]]], 422);
    }

    /**
     * XC（S02 低-2）：上游老的短信注册、短信找回密码直接关掉。它们对没注册的手机号有不同提示（能试出谁注册过），
     * 还会读固定验证码 SMS_FIXED_CODE。电脑端和手机端都已换成 /auth/sms/code 那一套；修改密码页的发码（change_password）照旧。
     */
    private function denyLegacySmsFlow(Request $request): ?Response
    {
        if ((bool) config('jdy2.legacy_sms_flows', false) || ! $request->isMethod('POST')) {
            return null;
        }
        $scene = $request->input('scene');
        if (! $request->is('api/v1/auth/register', 'api/v1/auth/reset-password')
            && ! ($request->is('api/v1/auth/sms/send') && (! is_string($scene) || trim($scene) !== 'change_password'))) {
            return null;
        }

        return response()->json(['code' => 'PUBLIC_SMS_FLOW_CLOSED', 'message' => '这个入口已停用，请在登录页使用短信验证码'], 410);
    }

    private function loginGuard(Request $request): ?LoginGuard
    {
        return $request->isMethod('POST') && $request->is(...self::LOGIN_PATHS)
            ? LoginGuard::for($request, $request->is(self::OA_BIND_PATH) ? 'mobile' : 'username')
            : null;
    }

    private function afterInternalWrite(Request $request, Response $response): void
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            return;
        }

        // XG：告诉网关这是公众号自动登录的会话（网关据此拒绝再出绑定二维码），业务字段不变
        if ($request->isMethod('GET') && $request->is('api/v1/auth/me')) {
            $body = OaLogin::isOaToken($request->user('sanctum')?->currentAccessToken()) ? json_decode((string) $response->getContent(), true) : null;
            if (is_array($body)) {
                $response->setContent((string) json_encode($body + ['session_scope' => 'wechat_oa'], JSON_UNESCAPED_UNICODE));
            }

            return;
        }
        // XG：自动登录进来的人完成首次改密，确认记录跟着更新
        if ($request->isMethod('POST') && $request->is('api/v1/auth/change-password')) {
            $user = $request->user('sanctum');
            $token = $user?->currentAccessToken();
            // 开关没开也更新：打开那天他不用再输一次
            if ($user instanceof User && (string) ($token->name ?? '') === OaLogin::tokenName()) {
                OaLogin::renew((int) $token->company_id, $user);
            }
        }

        // 收尾（R2-04 遗留）：SSO 令牌看「我的企业」时只给申请的那一家，不暴露他在别的企业的成员关系
        if ($request->isMethod('GET') && $request->is('api/v1/auth/memberships')) {
            $token = $request->user('sanctum')?->currentAccessToken();
            if ($token !== null && TokenPolicy::isSsoScoped($token)) {
                $body = json_decode((string) $response->getContent(), true);
                if (is_array($body) && isset($body['memberships']) && is_array($body['memberships'])) {
                    $own = (int) ($token->company_id ?? 0);
                    $body['memberships'] = array_values(array_filter(
                        $body['memberships'],
                        static fn ($row): bool => is_array($row) && (int) ($row['company_id'] ?? 0) === $own
                    ));
                    $response->setContent((string) json_encode($body, JSON_UNESCAPED_UNICODE));
                }
            }

            return;
        }

        if ($request->isMethod('PATCH') && $request->is('api/v1/user-companies/member-status')) {
            $userId = (int) $request->input('user_id', 0);
            $companyId = (int) $request->input('company_id', 0);
            MeContextCache::forgetProfile($companyId, $userId);
            if ($userId > 0 && $companyId > 0
                && (string) $request->input('member_status') === AuthConstants::MEMBERSHIP_FROZEN) {
                $revoked = PersonalAccessToken::query()
                    ->where('tokenable_id', $userId)
                    ->where('company_id', $companyId)
                    ->delete();
                GatewayAuthCache::revokeUser($userId);
                Log::info('jdy2.member_frozen.tokens_revoked', [
                    'user_id' => $userId, 'company_id' => $companyId, 'revoked' => $revoked,
                ]);
            }

            return;
        }

        if ($request->isMethod('PATCH') && $request->is('api/v1/user-companies/permission-level')) {
            MeContextCache::forgetProfile((int) $request->input('company_id', 0), (int) $request->input('user_id', 0));

            return;
        }

        if ($request->isMethod('DELETE') && $request->is('api/v1/internal/company-sessions/*')) {
            MeContextCache::forgetCompany((int) $request->segment(5));
            GatewayAuthCache::revokeCompany((int) $request->segment(5));

            return;
        }

        // 登出、改密：上游已经删了相应的 token，这里只补「通知网关」
        if ($request->isMethod('POST') && $request->is('api/v1/auth/logout', 'api/v1/auth/change-password')) {
            GatewayAuthCache::revokeUser((int) ($request->user('sanctum')?->id ?? 0));

            return;
        }
        if ($request->isMethod('POST') && $request->is('api/v1/auth/reset-password')) {
            $mobile = trim((string) $request->input('mobile', ''));
            if ($mobile !== '') {
                GatewayAuthCache::revokeUser((int) (User::query()->where('mobile', $mobile)->value('id') ?? 0));
            }
        }
    }
}
