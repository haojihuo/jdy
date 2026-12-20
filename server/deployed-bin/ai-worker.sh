#!/usr/bin/env bash
# jdy2 AI 队列 worker。由 /etc/cron.d/jdy2-ai-worker 每分钟拉起；参数是实例号，每个实例一把 flock 锁；
# --max-time 到点自退，下一分钟再起（顺带吃到新代码）。不带参数 = 实例 1（兼容旧 cron 与 18 脚本的调用）。
# 实例 chat 只处理对话（队列 ai-chat），1～4 先处理对话再处理长任务：长任务占满时用户说话也有人接（契约 product/37）。
n="${1:-1}"
[[ "$n" =~ ^([1-4]|chat)$ ]] || exit 2
lock=/opt/jdy2/run/ai-worker.lock
[[ "$n" == 1 ]] || lock=/opt/jdy2/run/ai-worker-$n.lock
queue=ai-chat,default
[[ "$n" == chat ]] && queue=ai-chat
exec flock -n "$lock" \
  /usr/bin/php -d memory_limit=768M /opt/jdy2/ai-service/artisan queue:work database --sleep=2 --queue=$queue --tries=1 --timeout=1800 --max-jobs=50 --max-time=3500 \
  >> /opt/jdy2/logs/ai-worker.log 2>&1
