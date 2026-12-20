<?php

namespace App\Modules\Trial;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:trial-sweep')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
    }
}
