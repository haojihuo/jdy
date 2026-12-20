#!/usr/bin/env bash
# 调试用：不重起进程，只把 market / billing / installer / partner 临时库清空重迁、租户库重建（用例之间互不干扰时不需要）。
set -euo pipefail
WORK=${1:?work dir}
[[ "$WORK" =~ ^/tmp/jdy2-mkt-(MD|ME)/ ]] || { echo "工作目录必须在 /tmp/jdy2-mkt-MD/ 或 /tmp/jdy2-mkt-ME/ 下" >&2; exit 2; }
TAG=$(tr 'A-Z' 'a-z' <<<"${BASH_REMATCH[1]}"); PFX=jdy2_tmp_mkt_${TAG}_e2e; DBU=${TAG}e2e   # 库前缀 / 临时账号按工作目录区分（ME 起自己的一套，互不干扰）
HERE=$(cd "$(dirname "$0")" && pwd); SRC=$WORK/src
for s in market billing partner installer; do (cd "$SRC/$s-service" && php artisan migrate:fresh --force --no-interaction >/dev/null && { [[ $s == installer ]] || php artisan db:seed --force --no-interaction >/dev/null; }); done
(cd "$SRC/partner-service" && php artisan partner:market-score-event-types --no-interaction >/dev/null)
mysql -e "DELETE FROM \`${PFX}_c_company\`.companies; DELETE FROM \`${PFX}_c_company\`.jdy2_sandbox_companies" 2>/dev/null || true
for d in $(mysql -N -e "SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE '${PFX//_/\\_}\\_t%'"); do mysql -e "DROP DATABASE \`$d\`"; done
rm -rf "$WORK/pkg"/*; : > "$WORK/logs/stub-calls.jsonl"
php "$HERE/seed_tenants.php" "$SRC/installer-service" "$SRC/packages/jdy-tenant-kit" "${PFX}_t_" "${PFX}_c_company" > "$WORK/logs/seed-tenants.log" 2>&1
echo RESET_OK
