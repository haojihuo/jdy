#!/usr/bin/env bash
# jdy2 写死系统（hardsys）队列 worker。由 /etc/cron.d/jdy2-hs-worker 每分钟拉起；参数是 worker 编号，flock 保证每个编号单实例。
# 由 /opt/jdy2/bin/10-hardsys.sh 生成，别手改。
export HOME=/home/jdy2-hs XDG_RUNTIME_DIR=/run/user/1000 DBUS_SESSION_BUS_ADDRESS=unix:path=/run/user/1000/bus
n=${1:-1}; [[ "$n" =~ ^[1-4]$ ]] || exit 1
cd /opt/jdy2/hardsys/console || exit 1
exec flock -n /opt/jdy2/hardsys/console/storage/framework/hs-worker-$n.lock \
  /usr/bin/php -d memory_limit=1024M /opt/jdy2/hardsys/console/artisan queue:work database --queue=hardsys --sleep=3 --tries=1 --timeout=7200 --max-jobs=20 --max-time=3500 \
  >> /opt/jdy2/logs/hs-worker.log 2>&1
