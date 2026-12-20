#!/usr/bin/env bash
# jdy2：表单对账（清理写到一半的单据、补状态）。由 /etc/cron.d/jdy2-maintenance 每天拉起。由 07-cron.sh 生成，别手改。
source "/opt/jdy2/bin/lib.sh"
RECONCILE_APPLY=0
forms="/opt/jdy2/newcube/services/forms-service"
[[ -f "$forms/artisan" ]] || exit 0
exec 7>/run/jdy2-forms-reconcile.lock; flock -n 7 || exit 0
args=(); (( RECONCILE_APPLY )) && args+=(--apply)
echo "===== $(date '+%F %T') 表单对账（$( (( RECONCILE_APPLY )) && echo 实际处理 || echo 只报告 )）"
while IFS= read -r id; do
  [[ "$id" =~ ^[0-9]+$ ]] || continue
  echo "--- 企业 $id"
  (cd "$forms" && runuser -u nginx -- /usr/bin/php artisan jdy2:forms-reconcile "$id" "${args[@]}" --no-interaction </dev/null) || echo "企业 $id 对账失败"
done < <(mysql_root -N -e "SELECT id FROM \`jdy2_newcube_company\`.companies WHERE provision_status='ready' ORDER BY id" || true)
