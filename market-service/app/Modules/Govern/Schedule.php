<?php

namespace App\Modules\Govern;

use Illuminate\Console\Scheduling\Schedule as S;

final class Schedule
{
    public static function register(S $s): void
    {
        // 故意不带 --execute-deletes：到期的删除只列清单、通知平台，由人点「执行删除」（契约 61 §9）
        $s->command('market:govern-sweep')->everyMinute()->withoutOverlapping(10)->runInBackground();
    }
}
