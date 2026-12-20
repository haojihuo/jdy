<?php

use Illuminate\Support\Facades\Schedule;

// 定时由 /etc/cron.d/jdy2-log 每分钟调 schedule:run（server/31-log-service.sh 写）。时间按 UTC 写（本服务 APP_TIMEZONE=UTC）。

// LG4 汇聚器：每分钟一轮（单轮有时长预算，跑不完下一轮接着来）
Schedule::command('log:sync')->everyMinute()->withoutOverlapping(10);

// 月分区：X1（E4）起运行账号没有 ALTER，补分区改由 root 的 34-log-digest.sh maint 每天做（DDL 走 root）。
// 只有显式打开 LOG_PARTITIONS_IN_APP（没收回 ALTER 的老部署）才由本服务自己补。
if (config('logcenter.partitions_in_app', false)) {
    // 每天 19:10 UTC（北京时间 03:10）
    Schedule::command('log:partitions')->dailyAt('19:10')->withoutOverlapping(30);
}

// Y5 / F6：日志哈希链。每天 16:20 UTC（北京时间 00:20）给前一天（UTC）写锚点 + 归档，再增量校验；每周日 17:00 UTC 全量校验
Schedule::command('log:chain anchor')->dailyAt('16:20')->withoutOverlapping(60);
Schedule::command('log:chain verify --incremental')->dailyAt('16:30')->withoutOverlapping(120);
Schedule::command('log:chain verify')->weeklyOn(0, '17:00')->withoutOverlapping(240);
