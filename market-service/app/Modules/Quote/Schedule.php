<?php

namespace App\Modules\Quote;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:quote-sweep')->everyTenMinutes()->withoutOverlapping(10)->runInBackground();
    }
}
