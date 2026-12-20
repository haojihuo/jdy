<?php

namespace App\Modules\License;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('license:sweep')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
    }
}
