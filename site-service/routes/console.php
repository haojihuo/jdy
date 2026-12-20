<?php

use Illuminate\Support\Facades\Schedule;

// 每 5 分钟：内容源增量重渲 + 企业停用 / 欠费维护检查 + 留言补写 + 计费补记（H8）
Schedule::command('site:tick')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
// 每天：清理过期构建目录、旧版本文件
Schedule::command('site:tick --gc')->dailyAt('03:40')->withoutOverlapping(30);
