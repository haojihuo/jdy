<?php

namespace App\Modules\Referral;

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;

/** 契约 §4：routes/console.php 自动发现并调用 register()。时间按北京时间 */
final class Schedule
{
    public static function register(LaravelSchedule $s): void
    {
        $tz = 'Asia/Shanghai';
        // 对账补绑（开关关闭时命令里直接返回）
        $s->command('partner:referral reconcile')->everyTenMinutes()->withoutOverlapping(30);
        // 票据过期、点击汇总 + 清 90 天前明细、有效客户判定
        $s->command('partner:referral maintain')->dailyAt('03:20')->timezone($tz)->withoutOverlapping(120);
    }
}
