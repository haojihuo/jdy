#!/usr/bin/env bash
# 客户整包导出（契约 product/67 §18）。只在 .9（开发服就是本机）由 /etc/cron.d/jdy2-release-export 用 nginx 身份调，每 5 分钟一次；
# 上一轮没做完时，程序自己会安静退出。优先级最低，不和线上抢。
[[ "$(id -un)" == root ]] && { echo "不能用 root 跑" >&2; exit 2; }
exec /usr/bin/nice -n 19 /usr/bin/ionice -c 3 /usr/bin/timeout -k 60 8400 /usr/bin/php -d memory_limit=1024M /opt/jdy2/billing-service/artisan release:export-run --no-interaction \
  >> /opt/jdy2/logs/release-export.log 2>&1 </dev/null
