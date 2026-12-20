<?php

namespace App\Modules\Promo;

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;

/**
 * PV 定时任务（routes/console.php 自动发现；/etc/cron.d/jdy2-partner 每分钟 schedule:run）。北京时间。
 * 开关关着时命令本身空转（PromoRun 里判断），这里不判断，免得 config:cache 后改开关要重新部署。
 */
final class Schedule
{
    public static function register(LaravelSchedule $s): void
    {
        $tz = 'Asia/Shanghai';
        // 回调兜底：查在途任务、拉回成片
        $s->command('promo:run poll')->everyMinute()->withoutOverlapping(10)->runInBackground();
        // 过期清理（90 天）
        $s->command('promo:run cleanup')->dailyAt('03:30')->timezone($tz)->withoutOverlapping(60);
        // 上架时勾选的「为全部服务商预生成」：夜里分批提交，每次最多 PROMO_BATCH_PER_RUN 条
        $s->command('promo:run batch')->hourly()->between('0:30', '6:00')->timezone($tz)->withoutOverlapping(60);
    }
}
