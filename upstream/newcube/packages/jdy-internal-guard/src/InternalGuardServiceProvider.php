<?php

declare(strict_types=1);

namespace Jdy2\InternalGuard;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\ServiceProvider;

final class InternalGuardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/internal_guard.php', 'internal_guard');
    }

    public function boot(): void
    {
        // 放在最前面：没有口令的请求不进任何业务代码，也拿得到真实的对端地址（还没被 X-Forwarded-For 改写）
        // 不在这里主动 make(Kernel)：命令行和测试里 Kernel 还没建，提前建会把别的 Provider 先挂到中间件组上的检查冲掉或留下，
        // 和不装本包时不一样。线上 HTTP 请求里 Kernel 早就建好了，这里会立刻执行
        $this->callAfterResolving(Kernel::class, static function (Kernel $kernel): void {
            $kernel->prependMiddleware(InternalGuard::class);
        });
        if ($this->app->runningInConsole()) {
            $this->commands([StatusCommand::class]);
        }
    }
}
