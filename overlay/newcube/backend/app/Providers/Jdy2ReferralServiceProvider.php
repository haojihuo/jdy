<?php

namespace App\Providers;

use App\Console\Commands\Jdy2ReferralSpoolFlush;
use App\Http\Middleware\Jdy2ReferralCapture;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 服务商推广：注册 → 建企业链路（overlay 新增文件，PR2 包；方案 18 §2.2，契约 19 D3 / D7）。
 * bootstrap/providers.php 的一行注册由 overlay/patches.d/83-referral-capture-fe.mjs 打上。
 *
 *  1. Jdy2ReferralCapture 挂 api 组：注册 / 建企业请求进门剥 ref_ticket，成功后通知 partner-service（attach-user / bind）；
 *  2. 命令 jdy2:referral-spool-flush：通知失败的重投（cron 每分钟，见交接单）。
 * 注册放不放行（JDY2_REGISTER_MODE）在 Jdy2PublicAuthFlowGuard；票据的取法两边共用 Jdy2ReferralTicket，与中间件先后顺序无关。
 */
class Jdy2ReferralServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_referral'))) {
            $this->app['config']->set('jdy2_referral', []);
        }
    }

    public function boot(): void
    {
        Route::pushMiddlewareToGroup('api', Jdy2ReferralCapture::class);

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2ReferralSpoolFlush::class]);
        }
    }
}
