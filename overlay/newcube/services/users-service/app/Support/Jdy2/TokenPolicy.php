<?php

namespace App\Support\Jdy2;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-016 / Z-077）：Sanctum 鉴权成功之后追加的复查。
 * 由 Jdy2IdentityServiceProvider 用 Sanctum::authenticateAccessTokensUsing 挂上，对所有 auth:sanctum 路由生效
 * （包括 /auth/me —— 网关每个请求都靠它判断登录态，所以这里一拒绝，全站立即掉线）。
 *
 * 上游只看 token 是否过期，不看：
 *  - 账号是否被平台冻结 / 待激活（users.status）；
 *  - 这枚 token 对应的企业里，成员是否已被冻结或移除（user_companies）；
 *  - token 多久没用过（空闲超时）；建企前会话是否早该失效。
 * 多出来的开销：带企业的 token 多一次按 (user_id, company_id) 的主键级查询。
 */
final class TokenPolicy
{
    /** 身份桥（SSO）签出的令牌带这个能力标记：只在申请的那家企业里有效，不能做账号级操作 */
    public const SSO_SCOPED_ABILITY = 'jdy2:sso-company-scoped';

    /** SSO 令牌不许调的账号级接口（都会影响这家企业之外） */
    private const SSO_DENIED_PATHS = [
        'api/v1/auth/wechat/bind',
        'api/v1/auth/wechat/unbind',
        'api/v1/auth/wechat/member-bind-ticket',
        'api/v1/auth/wechat/member-bind-confirm',
        'api/v1/auth/create-enterprise',
        'api/v1/auth/logout-all',
    ];

    public static function isSsoScoped(mixed $accessToken): bool
    {
        $abilities = $accessToken->abilities ?? null;

        return is_array($abilities) && in_array(self::SSO_SCOPED_ABILITY, $abilities, true);
    }

    public static function check(mixed $accessToken, bool $isValid): bool
    {
        if (! $isValid) {
            return false;
        }

        // SSO 令牌碰账号级接口：明确回 403（不是 401 —— 令牌本身没失效，不该把人登出）
        if (self::isSsoScoped($accessToken) && app()->bound('request') && request()->is(...self::SSO_DENIED_PATHS)) {
            throw new AccessDeniedHttpException(OaLogin::isOaToken($accessToken)
                ? '这是微信自动登录，不能做这个操作。请用手机号和密码登录后再试'
                : '单点登录的会话只能在当前企业内使用，该操作请用账号密码登录后进行');
        }
        // XG：微信自动登录也不能改密；还是初始密码的例外，他得先改掉（要输当前密码）
        $mustChange = (bool) ($accessToken->tokenable->must_change_password ?? false);
        if (app()->bound('request') && OaLogin::isOaToken($accessToken) && ! $mustChange && request()->is('api/v1/auth/change-password')) {
            throw new AccessDeniedHttpException('这是微信自动登录，不能修改密码。请用手机号和密码登录后再试');
        }
        // XG：还是初始密码（人人都知道）时不能给账号绑微信，否则本人改了密码，绑上去的人仍能扫码进来
        if (app()->bound('request') && $mustChange && request()->is('api/v1/auth/wechat/bind')) {
            throw new AccessDeniedHttpException('请先修改初始密码，再绑定微信');
        }

        try {
            return self::passes($accessToken);
        } catch (Throwable $e) {
            // 复查本身出错（比如库抖了一下）时不放行，但也不能说「未登录」（第二轮 R1-09）：
            // 回 401 的话网关会把这枚其实有效的 token 负缓存十秒，前端按未登录把人登出。
            // 回 503：网关对 503 不缓存，前端提示稍后重试，用户的登录态还在。
            Log::warning('jdy2.token_policy.check_failed', ['error' => $e->getMessage()]);

            throw new ServiceUnavailableHttpException(2, '登录状态校验暂时不可用，请稍后重试');
        }
    }

    private static function passes(mixed $accessToken): bool
    {
        $user = $accessToken->tokenable ?? null;
        if (! $user instanceof User) {
            return false;
        }

        $now = now();
        $companyId = $accessToken->company_id !== null ? (int) $accessToken->company_id : 0;

        // XG：公众号自动登录的令牌必须限定在本企业；没有这个标记的是修复以前发出去的，不再认
        if (OaLogin::isOaToken($accessToken) && ! self::isSsoScoped($accessToken)) {
            return false;
        }

        // 建企前会话只用来「登录后选 / 建企业」，不该和正式会话活一样久
        // SSO 令牌必须绑着企业；没有企业的（被改过的行）一律不认
        if ($companyId <= 0 && self::isSsoScoped($accessToken)) {
            return false;
        }
        if ($companyId <= 0) {
            $preloginTtl = (int) config('jdy2.prelogin_token_ttl_minutes', 30);
            if ($preloginTtl > 0 && $accessToken->created_at !== null
                && $accessToken->created_at->lt($now->copy()->subMinutes($preloginTtl))) {
                return false;
            }
        }

        // 空闲超时：last_used_at 是降频写的，所以把降频间隔一并让出来，避免提前判超时
        $idleMinutes = (int) config('jdy2.token_idle_minutes', 0);
        if ($idleMinutes > 0) {
            $lastSeen = $accessToken->last_used_at ?? $accessToken->created_at;
            $grace = (int) config('jdy2.token_touch_seconds', 300);
            if ($lastSeen !== null && $lastSeen->lt($now->copy()->subMinutes($idleMinutes)->subSeconds($grace))) {
                return false;
            }
        }

        if (! (bool) config('jdy2.member_recheck', true)) {
            return true;
        }

        $status = (int) ($user->status ?? AuthConstants::USER_ACCOUNT_NORMAL);
        if ($status === AuthConstants::USER_ACCOUNT_PLATFORM_FROZEN
            || $status === AuthConstants::USER_ACCOUNT_PENDING_ACTIVATION) {
            return false;
        }

        if ($companyId > 0) {
            $memberStatus = UserCompany::query()
                ->where('user_id', (int) $user->id)
                ->where('company_id', $companyId)
                ->value('member_status');
            // 没有成员关系（已被移出企业）和非 active（冻结 / 停用 / 尚未接受邀请）都不算登录态
            if ($memberStatus === null || (string) $memberStatus !== AuthConstants::MEMBERSHIP_ACTIVE) {
                return false;
            }
        }

        return true;
    }
}
