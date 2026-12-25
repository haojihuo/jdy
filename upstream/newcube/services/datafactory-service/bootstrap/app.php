<?php

use App\Http\Middleware\ConfigureTenantDataPlane;
use App\Http\Middleware\EnsureDefaultCompanyIdHeader;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

// jdy2-xh: internal guard —— 内部口令检查的共用包（XH）。放在这里而不是 providers.php：开了配置缓存时那个文件不执行。包不在就跳过，服务照常启动
if (is_file($guard = dirname(__DIR__, 4).'/packages/jdy-internal-guard/load.php')) {
    require_once $guard;
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        if ((bool) config('datafactory.cron.sync_enabled', false)) {
            return;
        }
        /** Scan due df_flow_schedules when dedicated cron sync is off */
        $schedule->command('data-factory:run-schedules')->everyMinute()->withoutOverlapping(120);
    })
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(\Newcube\Nacos\Http\Middleware\SetLocaleFromAcceptLanguage::class);
        $middleware->alias([
            'ensure.default.company.id.header' => EnsureDefaultCompanyIdHeader::class,
            'configure.tenant.data.plane' => ConfigureTenantDataPlane::class,
            'cron.callback.secret' => \App\Http\Middleware\VerifyCronCallbackSecret::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
