<?php

namespace App\Modules\Referral;

use App\Modules\Referral\Binding\Ports\CentralPort;
use App\Modules\Referral\Binding\Ports\RoCentralPort;
use App\Modules\Referral\Codes\CodeService;
use App\Modules\Referral\Contracts\ReferralLinks;
use App\Modules\Referral\Contracts\ReferralStats;
use App\Modules\Referral\Listeners\MembershipListener;
use App\Modules\Referral\Stats\ReferralStatsService;
use Illuminate\Support\ServiceProvider;

/**
 * PR 模块注册（A 的 AppServiceProvider 按目录自动注册；命令在 Console/ 下自动注册；定时任务见 Schedule.php）。
 *   - 契约接口：ReferralLinks → CodeService，ReferralStats → ReferralStatsService（PV 进程内调用）；
 *   - 中心只读端口 CentralPort → RoCentralPort（测试里 instance() 换成假实现）；
 *   - 订阅 membership.*：服务商失效停码，退出 / 清退转孤儿。
 * 配置在 config/referral.php（Laravel 自动加载）。
 */
final class ReferralServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([ReferralLinks::class => CodeService::class, ReferralStats::class => ReferralStatsService::class, CentralPort::class => RoCentralPort::class] as $abs => $impl) {
            if (! $this->app->bound($abs)) {
                $this->app->bind($abs, $impl);
            }
        }
    }

    public function boot(): void
    {
        $bus = 'App\\Modules\\Core\\Events\\PartnerEvents';
        if (class_exists($bus) && method_exists($bus, 'on')) {
            $bus::on('membership.*', [MembershipListener::class, 'handle']);
        }
    }
}
