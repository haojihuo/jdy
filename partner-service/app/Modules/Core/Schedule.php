<?php

namespace App\Modules\Core;

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;

/** 契约 §4：routes/console.php 自动发现。时间按北京时间 */
final class Schedule
{
    public static function register(LaravelSchedule $s): void
    {
        $tz = 'Asia/Shanghai';
        $s->command('partner:lifecycle')->dailyAt('00:20')->timezone($tz)->withoutOverlapping(120);
        $s->command('partner:notify-dispatch')->everyMinute()->withoutOverlapping(10);
        $s->command('partner:outbox')->everyMinute()->withoutOverlapping(10);
        $s->command('partner:orders-poll')->everyFiveMinutes()->withoutOverlapping(10);
        // V2 合作等级（product/20 §1.2）：每天晋级 + 到期的降级（推广的有效客户判定在 03:20，之后跑）；每月 1 日全量复核（发起降级通知，宽限 30 天）
        $s->command('partner:tier-review', ['--mode' => 'daily'])->dailyAt('04:10')->timezone($tz)->withoutOverlapping(60);
        $s->command('partner:tier-review', ['--mode' => 'monthly'])->monthlyOn(1, '04:40')->timezone($tz)->withoutOverlapping(120);
    }
}
