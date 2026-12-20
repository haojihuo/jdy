#!/usr/bin/env bash
# jdy2 安装器 worker（installer:work）。由 /etc/cron.d/jdy2-installer 每分钟拉起；一把 flock 锁 = 全机只有一个 worker。
# 由 25-installer-service.sh 生成，别手改。
exec 9>>/opt/jdy2/run/installer-work.lock || exit 1
flock -n 9 || exit 0
exec timeout -k 60 7200 /usr/bin/php -d memory_limit=1024M /opt/jdy2/installer-service/artisan installer:work --no-interaction \
  >> /opt/jdy2/logs/installer-worker.log 2>&1 </dev/null
