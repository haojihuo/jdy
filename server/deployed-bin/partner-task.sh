#!/usr/bin/env bash
# jdy2 合作伙伴定时任务（schedule:run）。由 /etc/cron.d/jdy2-partner 每分钟拉起。由 24-partner-service.sh 生成，别手改。
exec 9>>/opt/jdy2/run/partner-schedule.lock || exit 1
flock -n 9 || exit 0
exec timeout -k 30 900 /usr/bin/php -d memory_limit=256M /opt/jdy2/partner-service/artisan schedule:run --no-interaction \
  >> /opt/jdy2/logs/partner-cron.log 2>&1 </dev/null
