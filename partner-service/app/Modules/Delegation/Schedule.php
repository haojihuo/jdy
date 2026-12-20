<?php

namespace App\Modules\Delegation;

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;

/** 契约 §4：A 在 routes/console.php 自动发现并调用 register() */
final class Schedule
{
    public static function register(LaravelSchedule $s): void
    {
        $s->command('delegation:tick')->everyMinute()->withoutOverlapping(10);
        $s->command('delegation:tick --daily')->dailyAt('03:30')->timezone('Asia/Shanghai')->withoutOverlapping(120);
    }
}
