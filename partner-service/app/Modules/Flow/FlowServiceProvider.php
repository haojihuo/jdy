<?php

namespace App\Modules\Flow;

use App\Modules\Eligibility\Services\EligibilityGate;
use App\Modules\Flow\Listeners\FlowEventListener;
use App\Modules\Flow\Ports\BillingClient;
use App\Modules\Flow\Ports\CoreAdapter;
use App\Modules\Flow\Ports\CorePort;
use App\Modules\Flow\Ports\ScoreAdapter;
use App\Modules\Flow\Ports\ScorePort;
use App\Modules\Flow\Runtime\Engine;
use App\Modules\Flow\Runtime\Outbox;
use App\Modules\Flow\Runtime\PaymentService;
use App\Modules\Flow\Runtime\Timers;
use Illuminate\Support\ServiceProvider;

/**
 * B 包（流程 Flow + 门槛 Eligibility）模块注册：端口绑定、A 的申请闸实现、事件订阅、命令。
 * A 的 AppServiceProvider 自动发现 app/Modules/<M>/<M>ServiceProvider.php 并注册（Core 先于 Flow，Core 用 bindIf 绑空闸，这里 bind 覆盖）；
 * routes/modules/flow.php 与 Schedule.php 仍调 ensureRegistered() 兜底（幂等）。
 */
final class FlowServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 测试里用 instance() 换成假实现，所以只在未绑定时绑定
        if (! $this->app->bound(CorePort::class)) {
            $this->app->bind(CorePort::class, CoreAdapter::class);
        }
        if (! $this->app->bound(ScorePort::class)) {
            $this->app->bind(ScorePort::class, ScoreAdapter::class);
        }
        // 一次请求 / 命令里共用一个引擎（tx 嵌套计数、提交后回调、外发箱 id 都挂在实例上）
        $this->app->scoped(Engine::class);
        $this->app->scoped(Outbox::class);
        $this->app->scoped(Timers::class);
        $this->app->scoped(PaymentService::class);
        $this->app->scoped(BillingClient::class);
        $gate = 'App\\Modules\\Core\\Contracts\\ApplicationGate';
        if (interface_exists($gate)) {
            $this->app->bind($gate, EligibilityGate::class);
        }
    }

    public function boot(): void
    {
        $events = 'App\\Modules\\Core\\Events\\PartnerEvents';
        if (class_exists($events)) {
            foreach (['membership.applied', 'membership.upgrade_requested', 'membership.exit_applied', 'membership.renewal_due',
                'membership.withdrawn', 'membership.rejected', 'billing.order_paid'] as $type) {
                $events::on($type, [FlowEventListener::class, 'handle']);
            }
        }
        // 命令（Flow/Console、Eligibility/Console）由 A 的 AppServiceProvider 自动注册
    }

    public static function ensureRegistered(): void
    {
        $app = app();
        if (! $app->getProvider(self::class)) {
            $app->register(self::class);
        }
    }
}
