#!/usr/bin/env bash
# jdy2 AI 小工具（工作流方式）队列 worker：只吃队列 ai-tools。由 /etc/cron.d/jdy2-ai-tool-worker 每分钟拉起；
# 参数是实例号，每个实例一把 flock 锁；--max-time 到点自退，下一分钟再起（顺带吃到新代码）。
n="${1:-1}"
[[ "$n" =~ ^[1-4]$ ]] || exit 2
exec flock -n /opt/jdy2/run/ai-tool-worker-$n.lock \
  /usr/bin/php -d memory_limit=512M /opt/jdy2/ai-service/artisan queue:work database --queue=ai-tools --sleep=1 --tries=1 --timeout=330 --max-jobs=200 --max-time=3500 \
  >> /opt/jdy2/logs/ai-tool-worker.log 2>&1
