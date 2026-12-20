<?php

use Illuminate\Support\Facades\Schedule;

// 员工映射文件：每台机器各写自己的一份，双审认人全靠它（员工变动时只有处理请求的那台机器会立即重写）
Schedule::command('ops:write-staff-map')->everyMinute()->withoutOverlapping(10)->timezone('Asia/Shanghai');
