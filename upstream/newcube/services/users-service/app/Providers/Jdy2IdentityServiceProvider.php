<?php

namespace App\Providers;

use App\Console\Commands\Jdy2LoginUnlock;
use App\Console\Commands\Jdy2PruneTokens;
use App\Http\Controllers\Jdy2IdentityController;
use App\Http\Controllers\Jdy2MemberPasswordController;
use App\Http\Middleware\Jdy2IdentityGuard;
use App\Http\Middleware\Jdy2InternalServiceToken;
use App\Http\Middleware\Jdy2InternalWriteGuard;
use App\Models\User;
use App\Models\Jdy2PersonalAccessToken;
use App\Support\Jdy2\TokenPolicy;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Psr\Http\Message\RequestInterface;

/**
 * jdy2 overlay 新增文件（审计修复 B 包）：users-service 的身份加固统一从这里挂上。
 * providers.php 里的一行注册由 overlay/patches.d/20-identity.mjs 打上；这个 Provider 排在上游 AppServiceProvider 之后，
 * 所以 boot() 里对 Sanctum 的设置会盖过上游的。
 *
 * 挂了什么（每一项的原因写在各自的类里）：
 *  - 全局中间件 Jdy2InternalServiceToken（Z-036）、Jdy2IdentityGuard（Z-128 / Z-033 / Z-016 / Z-067）
 *  - 全局中间件 Jdy2InternalWriteGuard：改成员关系、平台账号的内部写接口必须带口令，不看开关（XC）
 *  - Sanctum 鉴权后的复查 TokenPolicy（Z-016 / Z-077）、降频写 last_used_at 的 token 模型（Z-191）
 *  - 调 company-service 时自动带服务间口令（Z-036）
 *  - 生产环境忽略固定短信验证码（Z-001）
 *  - 两条新路由、一个清理命令；FD8 F2 加一条：管理员重置成员密码（member-password-reset，服务间口令）
 */
class Jdy2IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Z-001：SMS_FIXED_CODE 是联调用的。生产环境就算 .env 里忘了清，也不让它生效 ——
        // 否则任何人知道手机号就能用这个固定码重置别人的密码。
        // 第二轮 R1-07：线上目前是 APP_ENV=local，只看环境名等于没兜住。再加一条和环境名无关的：
        // 只要短信走的是真实通道（驱动不是 log），固定码就没有任何存在的理由，同样忽略。
        // 「驱动是 log 且环境不是 production」时固定码仍然有效 —— 这正是线上现状，必须由人清掉 .env 里的 SMS_FIXED_CODE
        //（或把公开注册 / 找回密码关掉），代码替不了这一步。
        if ($this->app->environment('production') || (string) config('sms.driver', 'log') !== 'log') {
            config(['sms.fixed_code' => null]);
        }

        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'prependMiddleware')) {
            // prepend 是往最前面插，所以后插的先执行：先验服务间口令，再做登录锁定等
            $kernel->prependMiddleware(Jdy2IdentityGuard::class);
            $kernel->prependMiddleware(Jdy2InternalServiceToken::class);
            $kernel->prependMiddleware(Jdy2InternalWriteGuard::class);
        }

        Sanctum::usePersonalAccessTokenModel(Jdy2PersonalAccessToken::class);
        Sanctum::authenticateAccessTokensUsing([TokenPolicy::class, 'check']);

        $this->attachInternalTokenToOutgoingCalls();

        // XG：账号还是初始密码时绑上去的开放平台微信（管理员代绑的，或者知道初始密码的人绑的），本人改掉密码时一起清掉，
        // 否则改了密码对方还能扫码进他所有的企业。首次改密、短信找回密码都走 User 模型，所以挂在这里。
        User::updating(static function (User $user): void {
            if ((bool) config('jdy2.oa_login_confirm', false) && $user->isDirty('must_change_password') && (bool) $user->getOriginal('must_change_password') && ! $user->must_change_password) {
                $user->forceFill(['wechat_openid' => null, 'wechat_unionid' => null, 'wechat_bound_at' => null]);
            }
        });

        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::post('/internal/jdy2/membership-removed', [Jdy2IdentityController::class, 'membershipRemoved']);
            Route::post('/internal/jdy2/me-cache/forget', [Jdy2IdentityController::class, 'forgetMeCache']);
            Route::post('/internal/jdy2/account-flags', [Jdy2IdentityController::class, 'accountFlags']);
            Route::post('/internal/jdy2/member-password-reset', [Jdy2MemberPasswordController::class, 'reset']); // FD8 F2：管理员重置成员密码
            Route::post('/internal/jdy2/oa-login/revoke', [Jdy2IdentityController::class, 'revokeOaLogin']); // XG
            Route::middleware('auth:sanctum')->post('/auth/logout-all', [Jdy2IdentityController::class, 'logoutAll']);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2PruneTokens::class, Jdy2LoginUnlock::class]);
        }
    }

    /**
     * 上游 CompanyServiceClient 只有「取企业摘要」一处带口令，其余调用（建企业、开通、成员档案、公众号凭证……）都不带。
     * 不去逐个改上游 client，在 HTTP 客户端层统一加：只对发往 company-service 和网关（清鉴权缓存的内部接口）的请求加头，
     * 发往微信、短信通道等外部地址的请求不会带上口令。
     */
    private function attachInternalTokenToOutgoingCalls(): void
    {
        Http::globalRequestMiddleware(function (RequestInterface $request): RequestInterface {
            $token = (string) config('services.internal.token', '');
            if ($token === '' || $request->hasHeader('X-Internal-Service-Token')) {
                return $request;
            }
            foreach ([(string) config('services.company.url', ''), ...\App\Support\Jdy2\GatewayAuthCache::bases()] as $base) {
                if ($base !== '' && self::sameOrigin($request, $base)) {
                    return $request->withHeader('X-Internal-Service-Token', $token);
                }
            }

            return $request;
        });
    }

    private static function sameOrigin(RequestInterface $request, string $baseUrl): bool
    {
        $parts = parse_url($baseUrl);
        if (! is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $uri = $request->getUri();
        $basePort = $parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80);
        $uriPort = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

        return strcasecmp($uri->getHost(), (string) $parts['host']) === 0 && (int) $uriPort === (int) $basePort;
    }
}
