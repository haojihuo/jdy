#!/usr/bin/env bash
# jdy2 应用市场定时任务。由 /etc/cron.d/jdy2-market 拉起；参数是任务名（只认下面三个），每个任务一把 flock 锁。
# 由 26-market-service.sh 生成，别手改。
t="${1:-}"
case "$t" in
  schedule)           dir=/opt/jdy2/market-service; cmd=(schedule:run); lim=900 ;;
  billing-outbox)     dir=/opt/jdy2/billing-service; cmd=(billing:market-outbox); lim=300 ;;
  billing-settlement) dir=/opt/jdy2/billing-service; cmd=(billing:settlement); lim=3600 ;;
  *) echo "未知任务：$t" >&2; exit 2 ;;
esac
exec 9>>/opt/jdy2/run/market-$t.lock || exit 1
flock -n 9 || exit 0
cd "$dir" || exit 1
exec timeout -k 30 "$lim" /usr/bin/php -d memory_limit=512M artisan "${cmd[@]}" --no-interaction >> /opt/jdy2/logs/market-cron.log 2>&1 </dev/null
