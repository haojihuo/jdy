<?php

namespace App\Modules\Listing;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:listing-sweep')->everyFiveMinutes()->withoutOverlapping(20)->runInBackground();
    }
}
