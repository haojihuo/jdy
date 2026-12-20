#!/usr/bin/env bash
# jdy2 计费定时任务。由 /etc/cron.d/jdy2-billing 拉起；参数是任务名（只认下面六个），每个任务一把 flock 锁。
# 由 23-billing-service.sh 生成，别手改。
t="${1:-}"
case "$t" in
  settle|pay-timeout|pay-sync) lim=600 ;;     # 每分钟 / 每 5 分钟：按量结算、关超时支付单
  lifecycle|reconcile) lim=3600 ;;   # 每天：到期 / 宽限 / 回落免费、对账
  commission-run) lim=600 ;;         # 每 5 分钟：推广佣金计提 / 冷静期满转可结算
  commission-statements) lim=3600 ;; # 每月 1 号：出上月佣金账单
  *) echo "billing-task.sh：不认识的任务 $t" >&2; exit 2 ;;
esac
case "$t" in
  commission-*) cmd=(billing:commission "${t#commission-}") ;;
  *) cmd=("billing:$t") ;;
esac
# 锁文件由 23 预先建好（/opt/jdy2/run 归 root，运行用户建不了新文件）；拿不到锁 = 上一轮还在跑，安静退出，日志里不留东西
exec 9>>/opt/jdy2/run/billing-$t.lock || exit 1
flock -n 9 || exit 0
echo "===== $(date '+%F %T') billing:$t" >> /opt/jdy2/logs/billing-cron.log
exec timeout -k 30 "$lim" /usr/bin/php -d memory_limit=256M /opt/jdy2/billing-service/artisan "${cmd[@]}" --no-interaction \
  >> /opt/jdy2/logs/billing-cron.log 2>&1 </dev/null
