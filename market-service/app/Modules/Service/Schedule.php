<?php

namespace App\Modules\Service;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:service-sweep')->everyMinute()->withoutOverlapping(5)->runInBackground();
    }
}
