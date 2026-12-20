<?php

namespace App\Modules\Core;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:outbox')->everyMinute()->withoutOverlapping(5)->runInBackground();
        $s->command('market:notify-dispatch')->everyMinute()->withoutOverlapping(5)->runInBackground();
    }
}
