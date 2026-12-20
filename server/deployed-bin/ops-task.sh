#!/usr/bin/env bash
# jdy2：平台员工与权限定时任务（每 5 分钟重写员工映射）。由 /etc/cron.d/jdy2-ops 以 nginx 身份每分钟拉起；由 36-ops-service.sh 生成，别手改。
exec 9>>/opt/jdy2/run/ops-schedule.lock || exit 1
flock -n 9 || exit 0
cd /opt/jdy2/ops-service || exit 1
exec timeout -k 30 600 /usr/bin/php artisan schedule:run --no-interaction >> /opt/jdy2/logs/ops-cron.log 2>&1 </dev/null
