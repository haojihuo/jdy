<?php

namespace App\Modules\Promo;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:promo-sweep')->everyMinute()->withoutOverlapping(5)->runInBackground();
    }
}
