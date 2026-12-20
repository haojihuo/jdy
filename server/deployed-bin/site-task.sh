#!/usr/bin/env bash
# jdy2：企业官网定时任务（每 5 分钟内容源重渲 / 维护检查 / 留言补写）。由 /etc/cron.d/jdy2-site 以 nginx 身份每分钟拉起；由 40-site-service.sh 生成，别手改。
exec 9>>/opt/jdy2/run/site-schedule.lock || exit 1
flock -n 9 || exit 0
cd /opt/jdy2/site-service || exit 1
exec timeout -k 30 900 /usr/bin/php artisan schedule:run --no-interaction >> /opt/jdy2/logs/site-cron.log 2>&1 </dev/null
