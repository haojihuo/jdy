<?php

namespace App\Modules\Coop;

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;

/** 契约 §4：A 在 routes/console.php 自动发现并调用 register()。时间按北京时间 */
final class Schedule
{
    public static function register(LaravelSchedule $s): void
    {
        // 命令行进程里确保本模块已注册（命令、端口绑定）
        CoopServiceProvider::ensureRegistered();
        $tz = 'Asia/Shanghai';
        $s->command('coop:run sla')->everyMinute()->withoutOverlapping(10)->runInBackground();
        $s->command('coop:run nc-scan')->everyTenMinutes()->withoutOverlapping(30);
        $s->command('coop:run offline-notify')->everyTenMinutes()->withoutOverlapping(30);
        $s->command('coop:run daily')->dailyAt('02:00')->timezone($tz)->withoutOverlapping(120);
        $s->command('coop:run retention')->dailyAt('03:00')->timezone($tz)->withoutOverlapping(120);
    }
}
