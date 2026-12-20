<?php

// 命令写成类放在 app/Console/Commands（自动发现）。定时：/etc/cron.d/jdy2-installer 每分钟跑 $JDY2_BIN/installer-task.sh
// → flock 单实例 → php artisan installer:work（25-installer-service.sh 生成）。
