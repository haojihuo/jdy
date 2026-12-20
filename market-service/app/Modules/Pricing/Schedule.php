<?php

namespace App\Modules\Pricing;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:pricing-sweep')->everyTenMinutes()->withoutOverlapping(30)->runInBackground();
    }
}
