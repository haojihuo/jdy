#!/usr/bin/env bash
# MD 端到端收尾：停 up.sh 起的进程，删 jdy2_tmp_mkt_md_e2e* 的 MySQL / Mongo 库和临时账号 mde2e。
#   bash down.sh <工作目录> [--db-only]
set -uo pipefail
WORK=${1:?work dir}
[[ "$WORK" =~ ^/tmp/jdy2-mkt-(MD|ME)/ ]] || { echo "工作目录必须在 /tmp/jdy2-mkt-MD/ 或 /tmp/jdy2-mkt-ME/ 下" >&2; exit 2; }
TAG=$(tr 'A-Z' 'a-z' <<<"${BASH_REMATCH[1]}"); PFX=jdy2_tmp_mkt_${TAG}_e2e; DBU=${TAG}e2e   # 库前缀 / 临时账号按工作目录区分（ME 起自己的一套，互不干扰）
if [[ "${2:-}" != --db-only && -f "$WORK/run/pids" ]]; then
  while read -r p; do [[ -n "$p" ]] && kill "$p" 2>/dev/null; done < "$WORK/run/pids"
  sleep 1
  pkill -f "php -S 127.0.0.1:194(0[2-9]|1[0-9]|2[5-9]|99)" 2>/dev/null
  : > "$WORK/run/pids"
fi
for d in $(mysql -N -e "SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE '${PFX//_/\\_}%'"); do
  [[ "$d" =~ ^${PFX}[a-z0-9_]*$ ]] && mysql -e "DROP DATABASE \`$d\`"
done
for d in $(mongosh --quiet --eval 'db.adminCommand({listDatabases:1,nameOnly:true}).databases.map(x=>x.name).join("\n")' 2>/dev/null | grep -E "^${PFX}[a-z0-9_]*\$"); do
  mongosh --quiet "$d" --eval 'db.dropDatabase()' >/dev/null 2>&1
done
mysql -e "DROP USER IF EXISTS '$DBU'@'localhost'; DROP USER IF EXISTS '$DBU'@'127.0.0.1';" 2>/dev/null
echo "E2E_STACK_DOWN 剩余 MySQL 库 $(mysql -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name LIKE '${PFX//_/\\_}%'")"
