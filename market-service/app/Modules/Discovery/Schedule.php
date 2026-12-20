<?php

namespace App\Modules\Discovery;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        // 先打分后校对索引：打分只读索引外的表，互不依赖；错开避免同时吃 IO
        $s->command('market:rank')->dailyAt('02:30')->withoutOverlapping(120)->runInBackground();
        $s->command('market:reindex')->dailyAt('03:00')->withoutOverlapping(120)->runInBackground();
        $s->command('market:discovery-sweep')->everyThirtyMinutes()->withoutOverlapping(20)->runInBackground();
    }
}
