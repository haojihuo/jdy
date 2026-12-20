<?php

namespace App\Providers;

use App\Console\Commands\Jdy2FlowNotifyCommand;
use App\Http\Middleware\Jdy2FlowNotifyTap;
use App\Jdy2\FlowNotifier;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * jdy2 overlay 新增文件（G7 2026-12-19，缺口第 10 项「不发通知」）。在 bootstrap/providers.php 注册。
 *
 *   - 审批运行时的写接口（POST approval-runtime/*、approval-flows/stuck/{id}/resolve）追加 Jdy2FlowNotifyTap：请求结束后发站内信；
 *   - jdy2:flow-deadlines（超时提醒 / 自动确认 / 升级，cron 每 5 分钟）跑完以后，把它这段时间产生的提醒和新待办发出去；
 *   - 命令 jdy2:flow-notify：手工补发最近 N 分钟的通知（同一件事不会重复发）。
 */
class Jdy2FlowNotifyServiceProvider extends ServiceProvider
{
    private static ?string $deadlinesSince = null;

    public function register(): void
    {
        $this->app->singleton(FlowNotifier::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2FlowNotifyCommand::class]);
            Event::listen(CommandStarting::class, function (CommandStarting $e): void {
                if ($e->command === 'jdy2:flow-deadlines') {
                    self::$deadlinesSince = now()->subSeconds(1)->format('Y-m-d H:i:s');
                }
            });
            Event::listen(CommandFinished::class, function (CommandFinished $e): void {
                if ($e->command !== 'jdy2:flow-deadlines' || self::$deadlinesSince === null || $e->input->getOption('dry')) {
                    return;
                }
                try {
                    $notifier = $this->app->make(FlowNotifier::class);
                    $ids = array_values(array_filter(array_map('intval', (array) $e->input->getOption('company'))));
                    foreach ($ids !== [] ? $ids : Jdy2FlowNotifyCommand::companyIds() as $cid) {
                        $notifier->notifyCompanySince($cid, self::$deadlinesSince);
                    }
                } catch (Throwable $ex) {
                    report($ex);
                }
            });
        }

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $this->app->booted(function () use ($router): void {
            foreach ($router->getRoutes() as $route) {
                /** @var RoutingRoute $route */
                if (! in_array('POST', $route->methods(), true)) {
                    continue;
                }
                $uri = trim($route->uri(), '/');
                if (str_starts_with($uri, 'api/v1/approval-runtime/') || str_starts_with($uri, 'api/v1/approval-flows/stuck/')) {
                    $route->middleware(Jdy2FlowNotifyTap::class);
                }
            }
        });
    }
}
