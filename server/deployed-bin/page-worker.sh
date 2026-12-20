#!/usr/bin/env bash
# jdy2 自定义页面助手的后台进程。由 /etc/cron.d/jdy2-page-worker 每分钟拉起；参数是实例号，每个实例一把 flock 锁。
# 由 22-page-service.sh 生成，别手改。
n="${1:-1}"
[[ "$n" =~ ^[1-6]$ ]] || exit 2
cd /opt/jdy2/page-service || exit 1
exec flock -n /opt/jdy2/run/page-worker-$n.lock \
  /usr/bin/php -d memory_limit=384M /opt/jdy2/page-service/artisan page:assist-work --seconds=55 \
  >> /opt/jdy2/logs/page-worker.log 2>&1
