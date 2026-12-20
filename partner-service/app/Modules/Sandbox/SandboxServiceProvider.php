<?php

namespace App\Modules\Sandbox;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\DualReview;
use App\Modules\Sandbox\Contracts\SandboxGateway;
use App\Modules\Sandbox\Listeners\ExitObligationListener;
use App\Modules\Sandbox\Services\ResidualService;
use App\Modules\Sandbox\Services\SandboxService;
use App\Modules\Sandbox\Services\Upstreams;
use Illuminate\Support\ServiceProvider;

/**
 * G 包（沙箱）模块注册：配置、契约 §7 SandboxGateway 绑定、退出义务监听、平台双人审核执行器。
 * A 的 AppServiceProvider 自动注册本类；命令（Console/）与 Schedule.php 也由 A 自动发现。
 */
class SandboxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'sandbox');
        $this->app->scoped(Upstreams::class);
        $this->app->scoped(SandboxService::class);
        $this->app->scoped(ResidualService::class);
        // F 经 SandboxBridge::gateway() 解析这个接口（只在 PARTNER_SANDBOX_ENABLED=true 时）
        $this->app->scoped(SandboxGateway::class, fn ($app) => $app->make(SandboxService::class));
    }

    public function boot(): void
    {
        PartnerEvents::on('membership.exit_requested', [ExitObligationListener::class, 'handle']);
        // 平台提前销毁沙箱（删租户库）：两位平台管理员
        DualReview::executor('SANDBOX_DESTROY', static function (array $payload): array {
            app(SandboxService::class)->destroy((int) ($payload['delegation_id'] ?? 0));

            return ['destroyed' => true];
        });
        // W1：残留清理队列「重试 / 标记已处理」：两位平台管理员
        DualReview::executor(ResidualService::ACTION, static fn (array $payload, object $req): array => app(ResidualService::class)->execute($payload, $req));
    }
}
