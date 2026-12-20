#!/usr/bin/env bash
# 成本核算器定时任务（product/billing-handoff/CC-成本核算器.md）。由 /etc/cron.d/jdy2-billing-cost 拉起，只认 sync / monthly-report。
t="${1:-}"
case "$t" in
  sync) lim=540 ;;
  monthly-report) lim=1800 ;;
  *) echo "billing-cost-task.sh：不认识的任务 $t" >&2; exit 2 ;;
esac
exec 9>>/opt/jdy2/run/billing-cost-$t.lock || exit 1
flock -n 9 || exit 0
echo "===== $(date '+%F %T') billing:cost $t" >> /opt/jdy2/logs/billing-cost.log
exec timeout -k 30 "$lim" /usr/bin/php -d memory_limit=512M /opt/jdy2/billing-service/artisan billing:cost "$t" --no-interaction >> /opt/jdy2/logs/billing-cost.log 2>&1 </dev/null
