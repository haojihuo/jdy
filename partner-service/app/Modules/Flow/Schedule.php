<?php

namespace App\Modules\Flow;

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;

/** 契约 §4：A 在 routes/console.php 自动发现并调用 register() */
final class Schedule
{
    public static function register(LaravelSchedule $s): void
    {
        FlowServiceProvider::ensureRegistered();
        $s->command('partner:flow tick')->everyMinute()->withoutOverlapping(10);
        $s->command('partner:flow outbox')->everyMinute()->withoutOverlapping(10);
        $s->command('partner:flow pay-sync')->everyFiveMinutes()->withoutOverlapping(30);
    }
}
