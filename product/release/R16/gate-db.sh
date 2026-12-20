#!/usr/bin/env bash
# 生成在数据库机上跑的只读核查（r16.sh gate 用）。SQL 原文来自 M2 和 G1 交接目录，逐行看过，只有 SELECT；这里再套一层只读事务，并只留段落、数量、企业编号。
P="$(cd "$(dirname "$0")/../.." && pwd)"
for f in "$P/fix-handoff/M2-已付款未开通核查.sql" "$P/weixin-handoff/G1-正式站核查.sh"; do
  [[ -f "$f" ]] || { echo "echo 缺核查文件; exit 1"; exit; }
done
grep -iE '^[[:space:]]*(insert|update|delete|replace|alter|drop|create|truncate|grant|call|load)\b' "$P"/fix-handoff/M2-*.sql >/dev/null && { echo "echo 核查文件里出现了写语句; exit 1"; exit; }
cat <<'E1'
set -euo pipefail
out=$(mysql --batch --init-command='SET SESSION TRANSACTION READ ONLY' <<'SQL'
E1
cat "$P"/fix-handoff/M2-*.sql
cat <<'E2'
SQL
)
awk -F'\t' '
function put() { if (s != "") { printf "第%s段 %d 条  企业：%s\n", s, n, (c == "" ? "无" : c); t += n } }
/^section$/ { getline; put(); s = $0; sub(/ .*/, "", s); n = 0; c = ""; hdr = 1; split("", seen); next }
hdr { col = 0; for (i = 1; i <= NF; i++) if ($i == "company_id") col = i; hdr = 0; next }
{ n++; if (col && !($col in seen)) { seen[$col] = 1; c = c " " $col } }
END { put(); print "合计 " t+0 }' <<< "$out"
q() { echo "$1：$(mysql -N --batch --init-command='SET SESSION TRANSACTION READ ONLY' -e "$2" </dev/null | tr '\t\n' ' ;')"; }
q "计费订单（类型 状态 数量）" "SELECT type,status,COUNT(*) FROM jdy2_billing.orders GROUP BY 1,2"
q "充值单（渠道 状态 数量）" "SELECT channel,status,COUNT(*) FROM jdy2_billing.recharges GROUP BY 1,2"
q "在线付款单（渠道 状态 数量）" "SELECT channel,status,COUNT(*) FROM jdy2_billing.payments GROUP BY 1,2"
q "市场订单（状态 数量）" "SELECT status,COUNT(*) FROM jdy2_market.mkt_orders GROUP BY 1"
q "上线后会被自动补做上架的审核单（审核单号 商品号 状态），应为空，不空先报总控" "SELECT id,product_id,status FROM jdy2_market.mkl_reviews WHERE stage='SIGNING'"
q "伙伴缴费单 / 流程缴费单" "SELECT (SELECT COUNT(*) FROM jdy2_partner.pt_billing_orders),(SELECT COUNT(*) FROM jdy2_partner.pf_payments)"
E2
cat "$P"/weixin-handoff/G1-*.sh
echo; echo 'echo 核查跑完'
