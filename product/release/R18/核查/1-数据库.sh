# 【只读】在数据库机上跑。只有 SELECT，会话设成只读事务。只输出企业编号、类别和数量；不输出客户端 IP、账号、单据内容。
set -uo pipefail
m() { mysql -N --batch --init-command='SET SESSION TRANSACTION READ ONLY' -e "$1" </dev/null 2>&1; }
p() { echo; echo "## $1"; m "$2" | sed 's/^/  /'; }
p "历史已批准的按订单退款（企业 笔数 分）" "SELECT company_id,COUNT(*),SUM(amount_cents) FROM jdy2_billing.refunds WHERE order_no IS NOT NULL AND order_no<>'' AND status='APPROVED' GROUP BY 1"
p "待审的按订单退款（企业 状态 笔数），上线前要清到 0" "SELECT company_id,status,COUNT(*) FROM jdy2_billing.refunds WHERE order_no IS NOT NULL AND order_no<>'' AND status IN ('PENDING','PROCESSING') GROUP BY 1,2"
p "全部退款单按状态（有无订单号 状态 笔数）" "SELECT IF(order_no IS NULL OR order_no='','无','有'),status,COUNT(*) FROM jdy2_billing.refunds GROUP BY 1,2"
p "有回单地址但没有文件编号的充值单（企业 笔数），不为空要先补编号再搬回单" "SELECT company_id,COUNT(*) FROM jdy2_billing.recharges WHERE receipt_url LIKE '%/billing-receipt/%' AND receipt_file_id IS NULL GROUP BY 1"
echo; echo "## 登录日志里的来源 IP（近 7 天，只给数量）"
m "SELECT CONCAT('  登录记录 ',COUNT(*),'  账号 ',COUNT(DISTINCT account_hash),'  企业 ',COUNT(DISTINCT company_id),'  不同 IP ',COUNT(DISTINCT ip),'  空 IP ',SUM(ip IS NULL OR ip='')) FROM jdy2_log.login_logs WHERE at>NOW()-INTERVAL 7 DAY"
m "SELECT CONCAT('  内网或本机 IP 的记录 ',COALESCE(SUM(ip REGEXP '^(10|127)\\\\.|^192\\\\.168\\\\.|^172\\\\.(1[6-9]|2[0-9]|3[01])\\\\.|^::1$'),0)) FROM jdy2_log.login_logs WHERE at>NOW()-INTERVAL 7 DAY"
echo "  用得最多的 5 个 IP（只给序号：记录数 账号数 企业数）。如果第一名占了大半、账号和企业又多，说明没还原真实 IP，撞库限流会误伤，先别发 XG"
m "SELECT COUNT(*) n,COUNT(DISTINCT account_hash),COUNT(DISTINCT company_id) FROM jdy2_log.login_logs WHERE at>NOW()-INTERVAL 7 DAY AND ip<>'' GROUP BY ip ORDER BY n DESC LIMIT 5" | nl -w4
# 富文本里要处理的三类内容。MySQL 里存的富文本：公众号文章和自动回复（各企业库）、商品介绍、服务商简介
w() { echo "SUM($1 LIKE '%<iframe%'),SUM($1 LIKE '%<svg%'),SUM($1 LIKE '%weixin://%'),COUNT(*)"; }
p "商品介绍（iframe svg weixin:// 总数）" "SELECT $(w description) FROM jdy2_market.mkt_products"
p "服务商简介（iframe svg weixin:// 总数）" "SELECT $(w intro) FROM jdy2_partner.pd_profile_versions"
echo; echo "## 公众号文章、自动回复（企业库 表 iframe svg weixin:// 总数），只列不为 0 的"
m "SELECT table_schema,table_name FROM information_schema.columns WHERE table_schema REGEXP '^company_[0-9]+' AND table_name IN ('weixin_article','weixin_auto_reply') AND column_name='content'" | while read -r d t; do
  [[ "$d$t" =~ ^[A-Za-z0-9_]+$ ]] || continue
  m "SELECT '$d','$t',$(w content) FROM \`$d\`.\`$t\`" | awk '$3+$4+$5>0 || /ERROR/ {print "  "$0}'
done
echo "数据库部分结束"
