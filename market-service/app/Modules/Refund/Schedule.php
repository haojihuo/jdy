<?php

namespace App\Modules\Refund;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:refund-prep')->everyMinute()->withoutOverlapping(10)->runInBackground();
    }
}
