<?php

namespace App\Modules\Reports;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:reports-aggregate')->dailyAt('01:20')->withoutOverlapping(60)->runInBackground();
    }
}
