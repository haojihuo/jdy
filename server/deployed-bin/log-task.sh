#!/usr/bin/env bash
# jdy2 日志中心定时任务。由 /etc/cron.d/jdy2-log 拉起；参数是任务名（只认下面两个），每个任务一把 flock 锁。
# 由 31-log-service.sh 生成，别手改。
t="${1:-}"
case "$t" in
  schedule) dir=/opt/jdy2/log-service; cmd=(schedule:run); lim=900; out=/opt/jdy2/logs/log-cron.log ;;
  flush)    dir=/opt/jdy2/newcube/backend; cmd=(jdy2:log-flush); lim=300; out=/opt/jdy2/logs/log-flush.log ;;
  *) echo "未知任务：$t" >&2; exit 2 ;;
esac
exec 9>>/opt/jdy2/run/log-$t.lock || exit 1
flock -n 9 || exit 0
cd "$dir" || exit 1
exec timeout -k 30 "$lim" /usr/bin/php -d memory_limit=512M artisan "${cmd[@]}" --no-interaction >> "$out" 2>&1 </dev/null
