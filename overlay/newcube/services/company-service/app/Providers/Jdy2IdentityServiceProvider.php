<?php

namespace App\Providers;

use App\Console\Commands\Jdy2RetryProvision;
use App\Http\Controllers\Jdy2MemberDisplayNameController;
use App\Http\Controllers\Jdy2MemberPasswordController;
use App\Http\Middleware\Jdy2InternalServiceToken;
use App\Http\Middleware\Jdy2InternalWriteGuard;
use App\Http\Middleware\Jdy2OrgGuard;
use App\Support\Jdy2\StaleGrants;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;

/**
 * jdy2 overlay 新增文件（审计修复 B 包）：company-service 的身份加固统一从这里挂上。
 * providers.php 里的一行注册由 overlay/patches.d/20-identity.mjs 打上。
 *
 * 挂了什么（每一项的原因写在各自的类里）：
 *  - 全局中间件 Jdy2InternalServiceToken（Z-036 / Z-142）、Jdy2OrgGuard（Z-015 / Z-032 / Z-142 / Z-016 / Z-118）
 *  - 调 users / rules / 网关时自动带服务间口令（Z-036 / Z-140）
 *  - 开通锁的最短时长（Z-121）、开通重试命令
 */
class Jdy2IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Z-121：上游开通锁默认 60 秒，建库 + 迁移跑得慢时锁先过期，重试的请求会并发进入同一家企业的建库流程，
        // 谁后写状态谁算。这里只把过短的值抬到下限，.env 里配得更长的不动。
        $minLock = (int) config('jdy2.provision_lock_min_seconds', 300);
        if ((int) config('tenant.lock_ttl', 60) < $minLock) {
            config(['tenant.lock_ttl' => $minLock]);
        }

        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'prependMiddleware')) {
            // prepend 是往最前面插，所以后插的先执行：先验服务间口令，再做调用者检查
            $kernel->prependMiddleware(Jdy2OrgGuard::class);
            $kernel->prependMiddleware(Jdy2InternalServiceToken::class);
            $kernel->prependMiddleware(Jdy2InternalWriteGuard::class);
        }
        StaleGrants::register();

        $this->attachInternalTokenToOutgoingCalls();

        // FD8 F2（G3 2026-12-19 补上开发服）：管理员把成员密码重置为初始密码；本人改自己在企业里的姓名。网关 /api/v1/org/* 透传
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::post('/org/members/{iamUserId}/reset-password', [Jdy2MemberPasswordController::class, 'reset'])->whereNumber('iamUserId');
            Route::patch('/org/me/display-name', [Jdy2MemberDisplayNameController::class, 'update']);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2RetryProvision::class]);
        }
    }

    /**
     * 上游的 UsersServiceClient、RulesPlanClient、PlatformMenuTemplateClient 调别的服务时都不带口令。
     * 不去逐个改上游 client，在 HTTP 客户端层统一加：只对发往 users-service、rules-service、网关的请求加头，
     * 发往微信等外部地址的请求不会带上口令。
     */
    private function attachInternalTokenToOutgoingCalls(): void
    {
        Http::globalRequestMiddleware(function (RequestInterface $request): RequestInterface {
            $token = (string) config('services.internal.token', '');
            if ($token === '' || $request->hasHeader('X-Internal-Service-Token')) {
                return $request;
            }
            $targets = [
                (string) config('services.users.base_url', ''),
                (string) config('services.rules.url', ''),
                (string) config('services.platform.url', ''),
            ];
            foreach ($targets as $base) {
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
