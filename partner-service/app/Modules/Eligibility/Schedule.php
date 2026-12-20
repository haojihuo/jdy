<?php

namespace App\Modules\Eligibility;

use App\Modules\Flow\FlowServiceProvider;
use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;

/** 契约 §4 自动发现。门槛 D 类指标每天 02:30（北京时间）预计算 */
final class Schedule
{
    public static function register(LaravelSchedule $s): void
    {
        FlowServiceProvider::ensureRegistered();
        $s->command('partner:eligibility-precompute')->dailyAt('02:30')->timezone('Asia/Shanghai')->withoutOverlapping(180);
    }
}
