#!/usr/bin/env bash
# jdy2：客户中心定时任务。由 /etc/cron.d/jdy2-custops 以 nginx 身份每分钟拉起；由 32-custops-service.sh 生成，别手改。
exec 9>>/opt/jdy2/run/custops-schedule.lock || exit 1
flock -n 9 || exit 0
cd /opt/jdy2/custops-service || exit 1
exec timeout -k 30 3600 /usr/bin/php -d memory_limit=512M artisan schedule:run --no-interaction >> /opt/jdy2/logs/custops-cron.log 2>&1 </dev/null
