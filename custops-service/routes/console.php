<?php

use Illuminate\Console\Scheduling\Schedule;

/*
 * 定时任务（/etc/cron.d/jdy2-custops 每分钟以 nginx 跑 schedule:run；时区 Asia/Shanghai）：
 *   custops:snapshot      每天 02:10（错开 billing 02:00 前后的结算、partner 的夜间任务）
 *   custops:audit-flush   每分钟（本地审计 outbox 里没交出去的行补交 jdy-log-client）
 *   jdy-log:flush         每分钟（jdy-log-client 的服务提供者自己登记：jdy_log_outbox → log-service）
 */
$schedule = app(Schedule::class);
$schedule->command('custops:snapshot')->dailyAt('02:10')->timezone('Asia/Shanghai')->withoutOverlapping(180);
$schedule->command('custops:audit-flush')->everyMinute()->withoutOverlapping(10);

// Y2：客户运维动作执行后的站内信通知，失败的每分钟按退避补发（app/Ops/OpsRequestService::dispatchNotifications）
\Illuminate\Support\Facades\Artisan::command('custops:ops-notify', function (): void {
    $s = app(\App\Ops\OpsRequestService::class)->dispatchNotifications();
    $this->info('sent='.$s['sent'].' failed='.$s['failed'].' skipped='.$s['skipped']);
})->purpose('补发客户运维动作的站内信通知');
$schedule->command('custops:ops-notify')->everyMinute()->withoutOverlapping(10);
