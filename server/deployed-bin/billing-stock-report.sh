#!/usr/bin/env bash
# jdy2：各服务向计费服务上报存量。由 /etc/cron.d/jdy2-billing 拉起（root 跑，逐个以 nginx 身份调各服务的命令）。
# 由 23-billing-service.sh 生成，别手改；清单改 23 脚本第 5 节。
exec 7>/run/jdy2-billing-stock-report.lock; flock -n 7 || exit 0
CMDS=(
  "/opt/jdy2/page-service billing:stock-report"
  "/opt/jdy2/survey-service billing:stock-report"
  "/opt/jdy2/weboffice-service billing:stock-report"
  "/opt/jdy2/newcube/services/oss-service jdy2:billing-stock-report"
  "/opt/jdy2/newcube/services/forms-service jdy2:billing-stock-report"
)
echo "===== $(date '+%F %T') 各服务向计费服务上报存量"
for line in "${CMDS[@]}"; do
  read -r dir cmd <<<"$line"
  [[ -f "$dir/artisan" ]] || { echo "跳过（没有服务）：$dir"; continue; }
  if ! (cd "$dir" && runuser -u nginx -- /usr/bin/php artisan list --raw --no-interaction </dev/null 2>/dev/null) | awk '{print $1}' | grep -xF -- "$cmd" >/dev/null; then
    echo "跳过（没有命令 $cmd）：$dir"; continue
  fi
  echo "--- $dir $cmd"
  (cd "$dir" && timeout -k 30 3600 runuser -u nginx -- /usr/bin/php artisan "$cmd" --no-interaction </dev/null) || echo "失败：$dir $cmd"
done
