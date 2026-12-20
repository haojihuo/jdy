#!/usr/bin/env bash
# jdy2 单据生成 worker。由 /etc/cron.d/jdy2-docgen-worker 每分钟拉起；参数是实例号，每个实例一把 flock 锁。
# 由 21-docgen-service.sh 生成，别手改。
n="${1:-1}"
[[ "$n" =~ ^[1-2]$ ]] || exit 2
exec flock -n /opt/jdy2/run/docgen-worker-$n.lock \
  /usr/bin/php -d memory_limit=256M /opt/jdy2/docgen-service/artisan docgen:work --seconds=55 \
  >> /opt/jdy2/logs/docgen-worker.log 2>&1
