<?php

namespace App\Modules\Promotion;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:promotion-sweep')->everyMinute()->withoutOverlapping(5)->runInBackground();
    }
}
