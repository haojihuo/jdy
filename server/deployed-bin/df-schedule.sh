#!/usr/bin/env bash
# jdy2 数据工厂定时：跑一次 Laravel 调度器（里面是 data-factory:run-schedules）。由 /etc/cron.d/jdy2-df-schedule 每分钟拉起。
# 由 20-df-schedule.sh 生成，别手改。
logf="/opt/jdy2/logs/df-schedule.log"
[[ -f "$logf" && $(stat -c %s "$logf") -gt 5242880 ]] && : > "$logf"     # 每分钟都有几行，过 5 MB 就清空重记
exec flock -n /opt/jdy2/run/df-schedule.lock \
  timeout 1500 /usr/bin/php -d memory_limit=512M /opt/jdy2/newcube/services/datafactory-service/artisan schedule:run --no-interaction >> "$logf" 2>&1
