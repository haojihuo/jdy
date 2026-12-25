<?php

use Illuminate\Support\Facades\Schedule;

// 员工映射文件兜底重写（员工变动时已即时重写；这里防文件被删 / 首次部署）
Schedule::command('ops:write-staff-map')->everyFiveMinutes()->withoutOverlapping(10)->timezone('Asia/Shanghai');
