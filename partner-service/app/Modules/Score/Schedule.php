<?php

namespace App\Modules\Score;

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;

/** 契约 §4：A 在 routes/console.php 自动发现并调用 register()。时间按北京时间 */
final class Schedule
{
    public static function register(LaravelSchedule $s): void
    {
        $tz = 'Asia/Shanghai';
        // 02:30：D 的名录 02:00 全量重算会读评分，评分晚半小时算，名录第二天读到的是前一天快照（可接受，D 另在 partner.score.changed 时单个重算）
        $s->command('score:run daily')->dailyAt('02:30')->timezone($tz)->withoutOverlapping(180);
        $s->command('score:run sla')->everyFifteenMinutes()->withoutOverlapping(30);
    }
}
