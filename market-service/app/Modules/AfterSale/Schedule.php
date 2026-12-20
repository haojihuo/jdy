<?php

namespace App\Modules\AfterSale;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:aftersale-sweep')->everyTenMinutes()->withoutOverlapping(10)->runInBackground();
    }
}
