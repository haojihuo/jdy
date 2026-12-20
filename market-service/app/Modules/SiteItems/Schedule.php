<?php

namespace App\Modules\SiteItems;

use Illuminate\Console\Scheduling\Schedule as S;

/** Q1：回写 Q2 失败的状态定时重试（routes/console.php 自动发现） */
final class Schedule
{
    public static function register(S $s): void
    {
        $s->command('market:site-items-kit-sync')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
    }
}
