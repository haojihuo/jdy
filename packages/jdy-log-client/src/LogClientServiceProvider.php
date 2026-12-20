<?php

namespace Jdy2\LogClient;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Jdy2\LogClient\Console\FlushCommand;

/**
 * Laravel 自动发现（composer.json extra.laravel.providers）。做三件事：
 *   1. 合并配置 jdy_log（.env：LOG_SERVICE_URL、LOG_INTERNAL_TOKEN、LOG_SERVICE_NAME、LOG_CENTER_ENABLED）；
 *   2. 带上 outbox 表迁移（宿主 php artisan migrate 时一起建 jdy_log_outbox）；
 *   3. 命令 jdy-log:flush，并（LOG_CLIENT_SCHEDULE=true 时）登记进宿主 schedule 每分钟一次。
 */
class LogClientServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/jdy_log.php', 'jdy_log');
        $this->app->singleton(Sender::class);
        $this->app->singleton(Outbox::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        if ($this->app->runningInConsole()) {
            $this->commands([FlushCommand::class]);
            if ((bool) config('jdy_log.schedule', true)) {
                $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                    $schedule->command('jdy-log:flush')->everyMinute()->withoutOverlapping(10);
                });
            }
        }
    }
}
