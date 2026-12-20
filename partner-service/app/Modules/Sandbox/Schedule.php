<?php

namespace App\Modules\Sandbox;

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;

final class Schedule
{
    public static function register(LaravelSchedule $s): void
    {
        $s->command('sandbox:tick')->everyMinute()->withoutOverlapping(10)->runInBackground();
    }
}
