<?php

namespace App\Modules\Trade;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:trade-sweep')->everyMinute()->withoutOverlapping(10)->runInBackground();
    }
}
