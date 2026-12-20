<?php

use Illuminate\Support\Facades\Schedule;

// 清过期 jti / ticket / 旧事件；桥本身是事件驱动的，没有别的定时任务。
Schedule::command('bridge:purge')->hourly();
