<?php

use Illuminate\Console\Scheduling\Schedule;

/*
 * 契约 §4：定时任务自动发现。每个模块一个 app/Modules/<M>/Schedule.php，提供 public static function register(Schedule $s): void；
 * 这里按模块目录名排序依次调用。/etc/cron.d/jdy2-partner 每分钟跑一次 schedule:run（部署脚本 I 包写）。
 * 命令类放 app/Console/Commands 或 app/Modules/<M>/Console（后者由 AppServiceProvider 自动注册）。
 */

$schedule = app(Schedule::class);
$dirs = glob(app_path('Modules/*'), GLOB_ONLYDIR) ?: [];
sort($dirs, SORT_STRING);
foreach ($dirs as $dir) {
    $class = 'App\\Modules\\'.basename($dir).'\\Schedule';
    if (is_file($dir.'/Schedule.php') && class_exists($class) && method_exists($class, 'register')) {
        $class::register($schedule);
    }
}
