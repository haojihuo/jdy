#!/usr/bin/env bash
# jdy2 应用市场 installer 定时任务。由 /etc/cron.d/jdy2-market-installer 拉起；参数：events | lane-market | lane-review。
# 由 27-market-installer.sh 生成，别手改。每个任务一把 flock 锁，上一轮没完就跳过。
t="${1:-}"
case "$t" in
  events)      cmd=(installer:market-events); lim=600 ;;
  lane-market) cmd=(installer:work --lane=market); lim=7200 ;;
  lane-review) cmd=(installer:work --lane=review); lim=7200 ;;
  *) echo "未知任务：$t" >&2; exit 2 ;;
esac
exec 9>>/opt/jdy2/run/market-installer-$t.lock || exit 1
flock -n 9 || exit 0
cd /opt/jdy2/installer-service || exit 1
exec timeout -k 60 "$lim" /usr/bin/php -d memory_limit=1024M artisan "${cmd[@]}" --no-interaction >> /opt/jdy2/logs/market-installer.log 2>&1 </dev/null
