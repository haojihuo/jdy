# 发布后总核对，只读。final.sh <code|edge|db>：每台机一份，r16.sh final 汇总比较
set -uo pipefail; export LC_ALL=C; J=/opt/jdy2; B=/root/r16-20261216; bad=0; no() { echo "  不对：$*"; bad=1; }
echo "== $(hostname -I | cut -d' ' -f1)（$1）"
front() { for t in "vueweb dist" "mobile-h5 h5dist"; do read -r n k <<< "$t"; [[ -s $B/o/$k.md5 ]] || { no "没有 $k 产物清单"; continue; }; (cd $J/$n/dist && md5sum -c --quiet $B/o/$k.md5 >/dev/null 2>&1) || no "$n 前端文件和构建产物不一致"; echo "版本 $n $(md5sum < $B/o/$k.md5 | cut -c1-12)"; done
  grep -qF "$(cat $B/o/index)" $J/vueweb/dist/index.html || no "电脑端首页不是新版"; }
act() { for s in "$@"; do [[ "$(systemctl is-active $s)" == active ]] || no "$s 没在运行"; done; }
case $1 in
  edge) front; act nginx; nginx -t 2>/dev/null || no nginx配置;;
  db) act mysql; ro() { mysql -N --batch --init-command='SET SESSION TRANSACTION READ ONLY' -e "$1" </dev/null; }
    for m in jdy2_billing:2026_12_26_000002_widen_commission_refund_mode jdy2_billing:2026_12_26_000001_create_launch_configs jdy2_market:2026_12_16_400001_create_market_auto_renew_tables jdy2_partner:2026_12_26_100001_create_launch_configs jdy2_newcube_ai:2026_12_26_100001_create_ai_guide_config_tables jdy2_newcube_company:2026_12_16_100001_create_jdy2_weixin_bind_table; do [[ "$(ro "SELECT COUNT(*) FROM ${m%%:*}.migrations WHERE migration='${m#*:}'")" == 1 ]] || no "迁移没记录 $m"; done; echo "版本 迁移 6 个核对完"
    f=$(ro "SELECT job,COUNT(*) FROM jdy2_log.job_runs WHERE fails>0 AND ended_at>UTC_TIMESTAMP()-INTERVAL 15 MINUTE GROUP BY 1"); [[ -z $f ]] && echo "近 15 分钟定时任务没有失败" || echo "  近 15 分钟失败的定时任务（和发布前比）：$f"; [[ -s $(ls -d $B/db-* | tail -1)/jdy2_billing.sql.gz ]] || no 库备份不在;;
  code) bash $B/x/check.sh after || bad=1; front; act php8.3-fpm nginx; php-fpm8.3 -t >/dev/null 2>&1 || no php配置
    d=$(diff -rq $J/packages/jdy-tenant-kit $J/installer-service/vendor/jdy2/tenant-kit -x vendor -x tests | wc -l); [[ $d == 0 ]] || no "共用包两份拷贝不同 $d 处"
    for d in billing-service market-service partner-service installer-service ops-service custops-service log-service ai-service newcube packages; do [[ -d $J/$d ]] || { echo "版本 $d 没有"; continue; }; echo "版本 $d $(cd $J; find $d -type f -name '*.php' -not -path '*/vendor/*' -not -path '*/storage/*' -not -path '*/bootstrap/cache/*' -not -path '*/tests/*' -exec md5sum {} + 2>/dev/null | sort -k2 | md5sum | cut -c1-12)"; done
    grep -hE '^(AI_GUIDE_CONFIG_ENABLED|MARKET_(CART|COUPON|QUOTE|AUTO_RENEW|PARTNER_LISTING)_ENABLED|PARTNER_(DELEGATION|SANDBOX)_ENABLED|WEIXIN_EGRESS_IPS)=' $J/{ai,market,partner}-service/.env $J/newcube/services/company-service/.env | sort | sed 's/^/开关 /'
    (cd $J; for f in $(find . -path '*/storage/logs/*.log' -mmin -10 -not -path './src/*' 2>/dev/null); do c=$(awk -v t="$(TZ=Asia/Shanghai date -d '-10 min' '+[%F %T')" 'substr($0,1,20)>=t' "$f" | grep -cE '\.(ERROR|CRITICAL|EMERGENCY):'); [[ $c == 0 ]] || echo "  $f 近 10 分钟错误 $c 条"; done); echo "错误日志看完"
    if ! grep -q '^JDY2_ROLES=' $J/jdy2.conf || grep -qE '^JDY2_ROLES=.*worker' $J/jdy2.conf; then [[ $(grep -c 'billing-task.sh pay-sync' /etc/cron.d/jdy2-billing) == 1 ]] || no 在线付款补查定时任务; grep -q '^#R16暂停' /etc/cron.d/jdy2-partner && no "合作伙伴定时任务还停着"; else grep -q 'billing-task.sh pay-sync' /etc/cron.d/jdy2-billing && no "应用机多了定时任务"; fi;;
esac
[[ $bad == 0 ]] && echo "本机核对通过" || { echo "本机核对没过"; exit 1; }
