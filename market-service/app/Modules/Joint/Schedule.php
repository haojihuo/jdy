<?php

namespace App\Modules\Joint;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:joint-sweep')->hourly()->withoutOverlapping(30)->runInBackground();
    }
}
