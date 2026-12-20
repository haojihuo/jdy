#!/usr/bin/env bash
# 健康快照：jdy2 各端口 + 现网只读回归。纯只读，不改任何东西（原先开头有一条 chmod，已去掉）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root（要读 600 的 jdy2.conf、要用 sudo -u 检查权限）"
h() { printf '   %-12s :%-5s /up=%s /health=%s fpm-ping=%s\n' "$1" "$2" "$(http_code "http://127.0.0.1:$2/up")" "$(http_code "http://127.0.0.1:$2/health")" "$(curl -s -m 5 "http://127.0.0.1:$2/fpm-ping" | head -c 12 | tr -d '\n' || echo none)"; }

# ---- jdy2-multihost: 多机 ---------------------------------------------------------------------------
# 每台机器各跑各的 health.sh；cluster.sh health 依次到每台上跑、把结果拼在一起。单机不走这一段，输出和原来一样。

# mh_listen <端口>：这个端口现在听在哪些地址上（逗号分隔；没在听输出「没在听」）。
mh_listen() { local v; v=$(ss -ltnH "sport = :$1" 2>/dev/null | awk '{print $4}' | sort -u | paste -sd, || true); printf '%s' "${v:-没在听}"; }

# mh_head：这台机器在集群里是谁、别的机器在哪。
mh_head() {
  printf '这台：角色 %s  内网地址 %s  %s\n' "$JDY2_ROLES" "$JDY2_BIND_ADDR" "$(is_master && echo '（任务机 = 主机）' || true)"
  printf '   集群：应用机 %s  任务机 %s  数据库机 %s  入口机 %s  共享盘 %s  共用缓存 %s\n' "${JDY2_APP_HOSTS:-未写}" "${JDY2_WORKER_HOST:-未写}" \
    "${JDY2_DB_HOST:-未写}" "${JDY2_EDGE_HOST:-未写}" "${JDY2_SHARED_DIR:-没有（带本地文件的服务只在任务机上）}" "$(cache_shared && echo "Redis $(redis_host)" || echo 各机文件缓存)"
}

# mh_tail [brief]：每台机器都看的几样——防火墙、对所有地址开着的端口、密钥包、权限、每晚备份。
# 带 brief 时只看前三样（放代码的机器上，权限和备份原来那一段已经看过）。
mh_tail() {
  local open brief="${1:-}"
  printf '   %-12s %s\n' "firewall" "$(command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | head -1 || echo '没有 ufw！（跑 harden.sh）')"
  open=$(ss -ltnH 2>/dev/null | awk '{print $4}' | grep -E '^(0\.0\.0\.0|\*|\[::\]):' | sed -E 's/.*:([0-9]+)$/\1/' | sort -un | paste -sd, || true)
  printf '   %-12s %s\n' "听所有地址" "${open:-无}（这些端口靠防火墙挡；入口机上应只有 80、443 和 SSH）"
  if code_host && ! is_master; then
    printf '   %-12s %s\n' "密钥包" "$([[ -f "$JDY2_SECRETS_MARK" ]] && echo "已导入（$(date -r "$JDY2_SECRETS_MARK" '+%F %T')）" || echo '没导入！（cluster-secrets.sh import）')"
  fi
  if [[ "$brief" == brief ]]; then return 0; fi
  if [[ -f "$JDY2_BIN/harden.sh" ]]; then bash "$JDY2_BIN/harden.sh" --check 2>&1 | sed 's/^/   /' || true; fi
  if [[ -f /etc/cron.d/jdy2-backup ]]; then
    printf '   %-12s 最近一份=%s  异地=%s\n' "backup" "$(ls -1 "$JDY2_ROOT/backup-daily" 2>/dev/null | sort | tail -1 || true)" \
      "$(v=$(_mh_conf JDY2_BACKUP_REMOTE); [[ -n "$v" ]] && echo "${v%%:*}（rclone）" || echo '没配（JDY2_BACKUP_REMOTE）')"
  else
    echo "   ！没有装每晚备份（/etc/cron.d/jdy2-backup 不存在）：跑 07-cron.sh 或 backup.sh --install"
  fi
}

# mh_db：数据库机——三种库和 Redis 活没活着、听在哪（应是 127.0.0.1 + 内网地址，不该有 0.0.0.0）。
mh_db() {
  local u
  echo "数据库机:"
  for u in mysql mongod postgresql redis-server; do printf '   %-12s %s\n' "$u" "$(systemctl is-active "$u" 2>/dev/null || true)"; done
  printf '   %-12s 3306=%s  27017=%s  5432=%s  6379=%s\n' "监听" "$(mh_listen 3306)" "$(mh_listen 27017)" "$(mh_listen 5432)" "$(mh_listen "${JDY2_REDIS_PORT:-6379}")"
  printf '   %-12s jdy2_ 开头的库 %s 个  管理账号 %s\n' "mysql" "$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name LIKE 'jdy2\\_%'" 2>/dev/null || echo '?')" \
    "$(mysql_root -N -e "SELECT GROUP_CONCAT(host) FROM mysql.user WHERE user='${JDY2_DB_ADMIN_USER:-jdy2_admin}'" 2>/dev/null || echo '?')"
  if command -v redis-cli >/dev/null 2>&1; then
    printf '   %-12s ping=%s  没口令 ping=%s（应是 NOAUTH）\n' "redis" \
      "$(REDISCLI_AUTH="${JDY2_REDIS_PASS:-}" redis-cli -h 127.0.0.1 -p "${JDY2_REDIS_PORT:-6379}" ping 2>/dev/null | head -1 || true)" \
      "$(redis-cli -h 127.0.0.1 -p "${JDY2_REDIS_PORT:-6379}" ping 2>&1 | head -1 | cut -c1-6 || true)"
  fi
  printf '   %-12s %s\n' "磁盘" "$(df -h --output=avail,pcent /var/lib 2>/dev/null | tail -1 | xargs || true)"
}

# mh_edge：入口机——nginx、到每台应用机通不通、公网入口、两张证书。
mh_edge() {
  local a
  echo "入口机:"
  printf '   %-12s nginx=%s  80=%s  443=%s\n' "nginx" "$(systemctl is-active nginx 2>/dev/null || true)" "$(mh_listen 80)" "$(mh_listen 443)"
  [[ -n "$PUBLIC_DOMAIN" ]] || { echo "   ！jdy2.conf 里没有 JDY2_DOMAIN"; return 0; }
  for a in $(app_hosts); do
    printf '   %-12s %s:%s /up=%s\n' "应用机" "$a" "$JDY2_INNER_PORT" \
      "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:$JDY2_INNER_PORT:$a" "https://$PUBLIC_DOMAIN:$JDY2_INNER_PORT/up" || true)"
  done
  hd() { curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:443:127.0.0.1" "https://$PUBLIC_DOMAIN$1" || true; }
  printf '   %-12s https://%s  index=%s  /up=%s  http→%s  禁止访问的路径=%s(404 即正常)\n' domain "$PUBLIC_DOMAIN" "$(hd /)" "$(hd /up)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:80:127.0.0.1" "http://$PUBLIC_DOMAIN/" || true)" "$(hd /crontab/web/Api.getcrontablist)"
  printf '   %-12s 公网证书到期=%s  内网证书到期=%s\n' "证书" \
    "$(echo | openssl s_client -connect 127.0.0.1:443 -servername "$PUBLIC_DOMAIN" 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)" \
    "$(openssl x509 -in "$JDY2_INNER_CERT" -noout -enddate 2>/dev/null | cut -d= -f2 || echo 没有！)"
}

# mh_satellite：卫星机（单拆出去的帧印）——两个进程、健康、听在哪。
mh_satellite() {
  local port
  echo "卫星机:"
  port=$(_mh_conf JDY2_ZHENYIN_PORT); port=${port:-9240}
  if [[ -f /etc/systemd/system/jdy2-zhenyin-api.service ]]; then
    printf '   %-12s :%s /health=%s  api=%s worker=%s  监听=%s\n' zhenyin "$port" "$(http_code "http://127.0.0.1:$port/health")" \
      "$(systemctl is-active jdy2-zhenyin-api)" "$(systemctl is-active jdy2-zhenyin-worker)" "$(mh_listen "$port")"
  else
    echo "   这台还没装指给它的服务（35-jianji.sh）"
  fi
}

if ! is_single_host; then
  mh_head
  if ! code_host; then
    if has_role db; then mh_db; fi
    if has_role edge; then mh_edge; fi
    if is_satellite; then mh_satellite; fi
    mh_tail
    exit 0
  fi
fi
echo "jdy2:"; each_app h
if [[ -f "$JDY2_ROOT/ai-service/artisan" ]]; then
  AI_PORT=$(grep -E '^JDY2_AI_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); AI_PORT=${AI_PORT:-9213}
  h ai "$AI_PORT"
  printf '   %-12s gateway→ai meta=%s   worker 进程=%s   队列积压=%s\n' "ai-bridge" "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/ai-generator/meta")" \
    "$(pgrep -f "$JDY2_ROOT/ai-service/artisan queue:work" | wc -l)" "$(mysql_jdy2 -N -e "SELECT COUNT(*) FROM ${DB_PREFIX}newcube_ai.jobs" 2>/dev/null || echo '?')"
fi
if [[ -f "$JDY2_ROOT/survey-service/artisan" ]]; then
  SV_PORT=$(grep -E '^JDY2_SURVEY_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); SV_PORT=${SV_PORT:-9215}
  h survey "$SV_PORT"
  printf '   %-12s gateway /survey/me=%s(401 即正常)  公开 /survey-public/x=%s(404 即正常)  H5 /s/=%s\n' "survey-bridge" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/survey/me")" "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/survey-public/zzzz")" "$(http_code "http://127.0.0.1:$FRONT_PORT/s/")"
fi
if [[ -f "$JDY2_ROOT/bridge-service/artisan" ]]; then
  BR_PORT=$(grep -E '^JDY2_BRIDGE_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); BR_PORT=${BR_PORT:-9216}
  h bridge "$BR_PORT"
  printf '   %-12s 5174 /bridge-api/health=%s  无签名 ping=%s(401 即正常；503=对接密钥未填)  无票 landing=%s(400 即正常)  配置=%s\n' "bridge-api" \
    "$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/health")" "$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/bridge/v1/ping")" \
    "$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/sso/landing")" "$(curl -s -m 5 "http://127.0.0.1:$BR_PORT/health" | tr -d '\n' | sed -E 's/.*"configured":(\{[^}]*\}).*/configured=\1/')"
fi
if [[ -f "$JDY2_ROOT/billing-service/artisan" ]]; then
  # 计费（23-billing-service.sh）：活着、没口令直连一律 403、网关能转发、定时结算在跑（日志一分钟写一次）
  BL_PORT=$(grep -E '^JDY2_BILLING_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); BL_PORT=${BL_PORT:-9225}
  h billing "$BL_PORT"
  bl_age="?"; [[ -f "$JDY2_LOG/billing-cron.log" ]] && bl_age=$(( ($(date +%s) - $(stat -c %Y "$JDY2_LOG/billing-cron.log")) / 60 ))
  printf '   %-12s 无口令 internal=%s overview=%s(都应 403)  gateway /billing/overview=%s(401 即正常)  定时任务=%s  结算日志 %s 分钟前更新\n' "billing-chk" \
    "$(http_code "http://127.0.0.1:$BL_PORT/api/v1/internal/billing/entitlements/1")" "$(http_code "http://127.0.0.1:$BL_PORT/api/v1/billing/overview")" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/billing/overview")" "$([[ -f /etc/cron.d/jdy2-billing ]] && echo 已装 || echo 没装！)" "$bl_age"
  [[ "$bl_age" == "?" || "$bl_age" -le 5 ]] || ! is_worker_host || echo "   ！计费的每分钟结算 $bl_age 分钟没动了：看 /etc/cron.d/jdy2-billing、$JDY2_LOG/billing-cron.log"
fi
if [[ -f "$JDY2_ROOT/partner-service/artisan" ]]; then
  # 合作伙伴（24-partner-service.sh）：活着、没口令直连 403、网关转发（不登录 401）、菜单上下文接口要口令、定时任务在
  PT_PORT=$(grep -E '^JDY2_PARTNER_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); PT_PORT=${PT_PORT:-9229}
  h partner "$PT_PORT"
  printf '   %-12s 无口令 menu-context=%s 企业端=%s(都应 403)  gateway /partner/me=%s(401 即正常)  定时任务=%s  代运营开关=%s\n' "partner-chk" \
    "$(http_code "http://127.0.0.1:$PT_PORT/api/v1/internal/partner/menu-context?company_id=1&user_id=1")" "$(http_code "http://127.0.0.1:$PT_PORT/api/v1/partner/me")" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/partner/me")" "$([[ -f /etc/cron.d/jdy2-partner ]] && echo 已装 || echo 没装！)" \
    "$(grep -E '^PARTNER_DELEGATION_ENABLED=' "$JDY2_ROOT/partner-service/.env" 2>/dev/null | cut -d= -f2)"
fi
if [[ -f "$JDY2_ROOT/installer-service/artisan" ]]; then
  # 安装器（25-installer-service.sh）：活着、没口令 403、worker 定时任务和沙箱授权助手在
  IN_PORT=$(grep -E '^JDY2_INSTALLER_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); IN_PORT=${IN_PORT:-9227}
  h installer "$IN_PORT"
  printf '   %-12s 无口令 internal=%s(应 403)  worker 定时任务=%s  授权助手=%s  sudoers=%s\n' "installer-chk" \
    "$(http_code "http://127.0.0.1:$IN_PORT/api/v1/internal/installer/tasks/0")" "$([[ -f /etc/cron.d/jdy2-installer ]] && echo 已装 || echo 没装！)" \
    "$([[ -x "$JDY2_BIN/jdy2-sandbox-grant" ]] && stat -c '%U:%a' "$JDY2_BIN/jdy2-sandbox-grant" || echo 没有！)" \
    "$([[ -f /etc/sudoers.d/jdy2-installer ]] && stat -c '%U:%a' /etc/sudoers.d/jdy2-installer || echo 没有！)"
fi
if [[ -f "$JDY2_ROOT/market-service/artisan" ]]; then
  # jdy2-market: MD —— 应用市场（26 / 27）：活着、没口令直连 403、网关转发（不登录 401）、两份定时任务、开关、公网屏蔽
  MK_PORT=$(grep -E '^JDY2_MARKET_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); MK_PORT=${MK_PORT:-9226}
  h market "$MK_PORT"
  mk_age="?"; [[ -f "$JDY2_LOG/market-cron.log" ]] && mk_age=$(( ($(date +%s) - $(stat -c %Y "$JDY2_LOG/market-cron.log")) / 60 ))
  printf '   %-12s 无口令 menu-context=%s 企业端=%s(都应 403)  gateway /market/platform-info=%s(401 即正常)  定时任务=%s/%s  市场开关=%s 闸门=%s  公网 /qr/internal/=%s(404 即正常)\n' "market-chk" \
    "$(http_code "http://127.0.0.1:$MK_PORT/api/v1/internal/market/menu-context?company_id=1&user_id=1")" "$(http_code "http://127.0.0.1:$MK_PORT/api/v1/market/home")" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/market/platform-info")" "$([[ -f /etc/cron.d/jdy2-market ]] && echo 已装 || echo 没装！)" \
    "$([[ -f /etc/cron.d/jdy2-market-installer ]] && echo 已装 || echo 没装！)" \
    "$(grep -E '^MARKET_ENABLED=' "$JDY2_ROOT/market-service/.env" 2>/dev/null | cut -d= -f2)" "$(grep -E '^MARKET_LICENSE_ENFORCE=' "$JDY2_BE/backend/.env" 2>/dev/null | cut -d= -f2)" \
    "$(http_code "http://127.0.0.1:$FRONT_PORT/qr/internal/market/ping")"
  [[ "$mk_age" == "?" || "$mk_age" -le 5 ]] || ! is_worker_host || echo "   ！市场的每分钟定时任务 $mk_age 分钟没动了：看 /etc/cron.d/jdy2-market、$JDY2_LOG/market-cron.log"
  if [[ -d "$JDY2_ROOT/qrstudio/backend" && -f "$JDY2_BIN/market-patches/qrstudio/apply.sh" ]]; then
    _qrc=0; bash "$JDY2_BIN/market-patches/qrstudio/apply.sh" "$JDY2_ROOT/qrstudio" --check >/dev/null 2>&1 || _qrc=$?
    [[ "$_qrc" == 0 ]] || echo "   ！qrstudio 市场补丁没装好（--check 退出 $_qrc；16 --update 之后要重跑 27-market-installer.sh + 16 --rebuild）"
  fi
fi
if [[ -f "$JDY2_ROOT/log-service/artisan" ]]; then
  # jdy2-admin: FD3 —— 日志中心（31-log-service.sh）：活着、写入口 / 查询口没口令 403、定时任务在、网关 spool 没有积压和隔离文件
  LG_PORT=$(grep -E '^JDY2_LOG_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); LG_PORT=${LG_PORT:-9231}
  h log "$LG_PORT"
  lg_spool="$JDY2_BE/backend/storage/app/jdy2-log-spool"; lg_old=0; lg_bad=0
  if [[ -d "$lg_spool" ]]; then
    lg_old=$(find "$lg_spool" -maxdepth 1 -name 'log-*.jsonl' -mmin +5 2>/dev/null | wc -l); lg_bad=$(find "$lg_spool" -maxdepth 1 -name 'bad-*.jsonl' 2>/dev/null | wc -l)
  fi
  printf '   %-12s 无口令 ingest=%s 查询=%s(都应 403)  定时任务=%s  网关 spool 积压(>5 分钟)=%s 隔离=%s\n' "log-chk" \
    "$(curl -s -o /dev/null -m 5 -w '%{http_code}' -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'X-Service-Name: health' --data-binary '{"records":[]}' "http://127.0.0.1:$LG_PORT/api/v1/internal/log/ingest" || true)" \
    "$(http_code "http://127.0.0.1:$LG_PORT/api/v1/log/admin/audit")" "$([[ -f /etc/cron.d/jdy2-log ]] && echo 已装 || echo 没装！)" "$lg_old" "$lg_bad"
  (( lg_old == 0 && lg_bad == 0 )) || echo "   ！网关审计 spool 有积压或被隔离的文件：看 $JDY2_LOG/log-flush.log（$lg_spool）"
  # jdy2-admin: FD4 —— 第二波：root 系统日志摘要（34）、ai / page / survey 审计投递 cron、网关日志中心查询口令（只看有没有）
  printf '   %-12s 摘要 cron=%s log-digest.php=%s  投递 cron ai/page/survey=%s/%s/%s  网关 LOG_GATEWAY_TOKEN=%s\n' "log-w2" \
    "$([[ -f /etc/cron.d/jdy2-log-digest ]] && echo 已装 || echo 没装！)" "$(stat -c '%U %a' "$JDY2_BIN/log-digest.php" 2>/dev/null || echo 没有！)" \
    "$([[ -f /etc/cron.d/jdy2-ai-log-flush ]] && echo 有 || echo 无)" "$([[ -f /etc/cron.d/jdy2-page-log-flush ]] && echo 有 || echo 无)" "$([[ -f /etc/cron.d/jdy2-survey-log-flush ]] && echo 有 || echo 无)" \
    "$(grep -qE '^LOG_GATEWAY_TOKEN=.+' "$JDY2_BE/backend/.env" 2>/dev/null && echo 已配 || echo 没配！)"
  # jdy2-admin: FD5 —— 第三波 Y5：日志哈希链库外锚点目录（属主 / 权限）、最近锚点
  lc_dir="$JDY2_ROOT/log-chain"
  printf '   %-12s 锚点目录=%s  最近锚点=%s\n' "log-chain" \
    "$( [[ -d "$lc_dir" && ! -L "$lc_dir" ]] && stat -c '%U %a' "$lc_dir" || echo 没有！)" \
    "$(find "$lc_dir/anchors" -name 'anchor-*.json' -type f -printf '%f\n' 2>/dev/null | sort | tail -1 | grep . || echo 无)"
fi
if [[ -f "$JDY2_ROOT/custops-service/artisan" ]]; then
  # jdy2-admin: FD3 —— 客户中心（32-custops-service.sh）：活着、没口令直连 403、网关转发（不登录 401）、定时任务在
  CS_PORT=$(grep -E '^JDY2_CUSTOPS_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); CS_PORT=${CS_PORT:-9232}
  h custops "$CS_PORT"
  printf '   %-12s 无口令 sources=%s(应 403)  gateway /platform/customer-center/stats=%s(401 即正常)  定时任务=%s\n' "custops-chk" \
    "$(curl -s -o /dev/null -m 5 -w '%{http_code}' -H 'Accept: application/json' -H 'X-Platform-Admin: 1' -H 'X-User-Id: 1' "http://127.0.0.1:$CS_PORT/api/v1/platform/customer-center/sources" || true)" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/platform/customer-center/stats")" "$([[ -f /etc/cron.d/jdy2-custops ]] && echo 已装 || echo 没装！)"
  # jdy2-admin: FD5 —— 第三波 Y2 / Y3：客户运维口令（只看有没有）、代查看开关（custops / 网关，F7 应为 false）、网关运维单与代查看转发不登录 401
  printf '   %-12s CS_OPS_TOKEN=%s 代查看 custops/网关=%s/%s  gateway ops-requests/actions=%s support/grants=%s(401 即正常)\n' "custops-w3" \
    "$(grep -qE '^CS_OPS_TOKEN=.+' "$JDY2_ROOT/custops-service/.env" 2>/dev/null && echo 已配 || echo 没配！)" \
    "$(grep -E '^CUSTOMER_SUPPORT_VIEW_ENABLED=' "$JDY2_ROOT/custops-service/.env" 2>/dev/null | cut -d= -f2 | tr -cd 'a-z' | grep . || echo 缺省)" \
    "$(grep -E '^CUSTOMER_SUPPORT_VIEW_ENABLED=' "$JDY2_BE/backend/.env" 2>/dev/null | cut -d= -f2 | tr -cd 'a-z' | grep . || echo 缺省)" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/platform/customer-center/ops-requests/actions")" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/platform/customer-center/support/grants")"
fi
if [[ -f "$JDY2_ROOT/ops-service/artisan" ]]; then
  # jdy2-admin: FD5 —— 平台员工与权限（36-ops-service.sh）：活着、没口令直连 403、网关不登录 401、定时任务与员工映射、档位（非密钥）、配置变更执行器
  OP_PORT=$(grep -E '^JDY2_OPS_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); OP_PORT=${OP_PORT:-9222}
  h ops "$OP_PORT"
  printf '   %-12s 无口令 /ops/me=%s(应 403)  gateway /ops/me=%s config-changes=%s(401 即正常)  定时任务=%s 员工映射=%s\n' "ops-chk" \
    "$(curl -s -o /dev/null -m 5 -w '%{http_code}' -H 'Accept: application/json' -H 'X-User-Id: 1' -H 'X-Company-Id: 1' "http://127.0.0.1:$OP_PORT/api/v1/ops/me" || true)" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/ops/me")" "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/ops/config-changes/catalog")" \
    "$([[ -f /etc/cron.d/jdy2-ops ]] && echo 已装 || echo 没装！)" \
    "$( [[ -f "$JDY2_ROOT/run/ops/staff-map.json" ]] && echo "$(( ($(date +%s) - $(stat -c %Y "$JDY2_ROOT/run/ops/staff-map.json")) / 60 )) 分钟前" || echo 没有！)"
  printf '   %-12s 网关 RBAC=%s STEPUP=%s OPS_VERIFY_SECRET=%s  执行器 cron=%s 开关=%s\n' "ops-mode" \
    "$(grep -E '^JDY2_OPS_RBAC_ENFORCE=' "$JDY2_BE/backend/.env" 2>/dev/null | cut -d= -f2 | tr -cd 'a-z' | grep . || echo 缺省)" \
    "$(grep -E '^JDY2_OPS_STEPUP_ENFORCE=' "$JDY2_BE/backend/.env" 2>/dev/null | cut -d= -f2 | tr -cd 'a-z' | grep . || echo 缺省)" \
    "$(grep -qE '^OPS_VERIFY_SECRET=.+' "$JDY2_BE/backend/.env" 2>/dev/null && echo 已配 || echo 没配！)" \
    "$([[ -f /etc/cron.d/jdy2-config-executor ]] && echo 已装 || echo 没装)" \
    "$(grep -E '^OPS_CONFIG_EXECUTOR_ENABLED=' "$JDY2_BE/backend/.env" 2>/dev/null | cut -d= -f2 | tr -cd 'a-z' | grep . || echo 缺省)"
fi
if [[ -f "$JDY2_ROOT/site-service/artisan" && -f /etc/php-fpm.d/jdy2-site.conf ]]; then
  # jdy2-site: S1 —— 企业官网（40-site-service.sh）：活着、没口令直连 403、网关不登录 401、公开兜底 404、定时任务、公网入口 include 行
  ST_PORT=$(grep -E '^JDY2_SITE_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); ST_PORT=${ST_PORT:-9233}
  h site "$ST_PORT"
  printf '   %-12s 无口令 /website/site=%s(应 403)  gateway /website/site=%s(401 即正常)  兜底=%s(应 404)  定时任务=%s  维护中=%s 个\n' "site-chk" \
    "$(curl -s -o /dev/null -m 5 -w '%{http_code}' -H 'Accept: application/json' -H 'X-User-Id: 1' -H 'X-Company-Id: 1' "http://127.0.0.1:$ST_PORT/api/v1/website/site" || true)" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/website/site")" "$(http_code "http://127.0.0.1:$ST_PORT/site-api/v1/fallback?slug=no-such-site-x")" \
    "$([[ -f /etc/cron.d/jdy2-site ]] && echo 已装 || echo 没装！)" \
    "$(mysql_root -N -e "SELECT COUNT(*) FROM \`${DB_PREFIX}site\`.sites WHERE maintenance=1" 2>/dev/null || echo '?')"
  grep -qsF 'jdy2-site-front.inc' /etc/nginx/conf.d/jdy2-domain.conf /etc/nginx/conf.d/jdy2-front.conf || echo "   ！企业官网的 nginx 入口 include 行丢了（重跑过 04 / 13？）：bash $JDY2_BIN/40-site-service.sh"
fi
if [[ -f /etc/systemd/system/jdy2-zhenyin-api.service ]]; then
  # jdy2-promo: J1 —— 帧印（35-jianji.sh）：api / worker / PostgreSQL 在跑、只听本机、/health、公网前缀入口、没 Key 401
  ZY_PORT=$(grep -E '^JDY2_ZHENYIN_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); ZY_PORT=${ZY_PORT:-9240}
  ZY_PATH=$(grep -E '^JDY2_ZHENYIN_PATH=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); ZY_PATH=${ZY_PATH:-/zhenyin}
  zy_pub=$(if [[ -n "$PUBLIC_DOMAIN" ]]; then curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:443:127.0.0.1" "https://$PUBLIC_DOMAIN$ZY_PATH/health" || true; else http_code "http://127.0.0.1:$FRONT_PORT$ZY_PATH/health"; fi)
  printf '   %-12s :%-5s /health=%s 公网%s/health=%s 无Key /v1/templates=%s(401 即正常)  api=%s worker=%s postgresql=%s 监听=%s pg监听=%s\n' zhenyin "$ZY_PORT" \
    "$(http_code "http://127.0.0.1:$ZY_PORT/health")" "$ZY_PATH" "$zy_pub" "$(http_code "http://127.0.0.1:$ZY_PORT/v1/templates")" \
    "$(systemctl is-active jdy2-zhenyin-api)" "$(systemctl is-active jdy2-zhenyin-worker)" "$(systemctl is-active postgresql)" \
    "$(ss -ltnH "sport = :$ZY_PORT" 2>/dev/null | awk '{print $4}' | sort -u | paste -sd,)" "$(ss -ltnH 'sport = :5432' 2>/dev/null | awk '{print $4}' | sort -u | paste -sd,)"
  grep -qsF 'jdy2-zhenyin-front.inc' /etc/nginx/conf.d/jdy2-domain.conf /etc/nginx/conf.d/jdy2-front.conf || echo "   ！帧印的 nginx 入口 include 行丢了（重跑过 04 / 13？）：bash $JDY2_BIN/35-jianji.sh nginx"
fi
if [[ -f /etc/cron.d/jdy2-config-status ]]; then
  # jdy2-admin: FD3 —— 功能配置总览（33-config-status.sh）：快照不超过 15 分钟（网关超过 15 分钟就显示「状态未知」）
  cs_f="$JDY2_ROOT/run/config-status.json"; cs_age="?"
  [[ -f "$cs_f" ]] && cs_age=$(( ($(date +%s) - $(stat -c %Y "$cs_f")) / 60 ))
  printf '   %-12s 快照 %s 分钟前更新  属主/权限=%s  自检=%s\n' "config-stat" "$cs_age" "$([[ -f "$cs_f" ]] && stat -c '%U:%G %a' "$cs_f" || echo 没有！)" \
    "$(grep -qs '"error": *"secret_scan_failed"' "$cs_f" && echo 回扫命中！ || echo ok)"
  [[ "$cs_age" != "?" && "$cs_age" -le 15 ]] || echo "   ！功能配置总览的快照过期或不存在：看 /etc/cron.d/jdy2-config-status、$JDY2_LOG/config-status.log"
fi
printf '   %-12s :%-5s index=%s  /up(via proxy)=%s\n' front "$FRONT_PORT" "$(http_code "http://127.0.0.1:$FRONT_PORT/")" "$(http_code "http://127.0.0.1:$FRONT_PORT/up")"
if [[ -n "$PUBLIC_DOMAIN" && -f /etc/nginx/conf.d/jdy2-domain.conf ]]; then
  hd() { curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:443:127.0.0.1" "https://$PUBLIC_DOMAIN$1" || true; }
  printf '   %-12s https://%s  index=%s  /up=%s  /bridge-api/health=%s  http→%s  证书到期=%s\n' domain "$PUBLIC_DOMAIN" "$(hd /)" "$(hd /up)" "$(hd /bridge-api/health)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:80:127.0.0.1" "http://$PUBLIC_DOMAIN/" || true)" \
    "$(echo | openssl s_client -connect 127.0.0.1:443 -servername "$PUBLIC_DOMAIN" 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)"
fi
if [[ -d /opt/jdy ]]; then
  # 只有老机器上有另一套（现网 5173）：顺手看一眼它没受影响。新机器上没有 /opt/jdy，不显示这一段。
  echo "现网（只读）:"
  printf '   gateway 8080 /up=%s   front 5173=%s   forms 9102=%s   company 9107=%s   users 9106=%s   ai 9113=%s\n' \
    "$(http_code http://127.0.0.1:8080/up)" "$(http_code http://127.0.0.1:5173/)" "$(http_code http://127.0.0.1:9102/health)" "$(http_code http://127.0.0.1:9107/health)" "$(http_code http://127.0.0.1:9106/health)" "$(http_code http://127.0.0.1:9113/up)"
  printf '   jdy-ai-worker=%s jdy-gateway-worker=%s php-fpm=%s nginx=%s\n' "$(systemctl is-active jdy-ai-worker)" "$(systemctl is-active jdy-gateway-worker)" "$(systemctl is-active php-fpm)" "$(systemctl is-active nginx)"
elif ! has_role db; then
  # jdy2-multihost: 这台没有库，改看连不连得上数据库机
  printf '   php-fpm=%s nginx=%s cron=%s  数据库机 %s：mysql=%s mongo=%s%s\n' "$(systemctl is-active php-fpm)" "$(systemctl is-active nginx)" "$(cron_service || echo 未运行)" "$(db_host)" \
    "$(mysql_jdy2 -N -e 'SELECT 1' 2>/dev/null | grep -q 1 && echo 通 || echo 不通！)" \
    "$(timeout 5 bash -c "exec 3<>/dev/tcp/$(mongo_host)/27017" 2>/dev/null && echo 通 || echo 不通！)" \
    "$(cache_shared && { timeout 5 bash -c "exec 3<>/dev/tcp/$(redis_host)/${JDY2_REDIS_PORT:-6379}" 2>/dev/null && echo ' redis=通' || echo ' redis=不通！'; } || true)"
else
  printf '   php-fpm=%s nginx=%s mysqld=%s mongod=%s cron=%s\n' "$(systemctl is-active php-fpm)" "$(systemctl is-active nginx)" "$(systemctl is-active mysqld)" "$(systemctl is-active mongod)" "$(cron_service || echo 未运行)"
fi
if ! is_single_host; then mh_tail brief; fi
# 消息中心的定时任务以 jdy2cron 身份跑，靠 ACL 读配置、写运行目录；迁机时 ACL 丢过一次，结果所有定时消息到点就失败而且没有任何告警
if [[ -d "$JDY2_ROOT/crontab" ]] && id jdy2cron >/dev/null 2>&1 && [[ "$(id -u)" == 0 ]]; then
  acl_bad=""
  for p in configs/db.php mqtt/config.php; do sudo -u jdy2cron test -r "$JDY2_ROOT/crontab/$p" || acl_bad="$acl_bad $p(读不了)"; done
  for p in runtime upload crontab; do sudo -u jdy2cron test -w "$JDY2_ROOT/crontab/$p" || acl_bad="$acl_bad $p(写不了)"; done
  printf '   %-12s jdy2cron 的权限=%s\n' "crontab-acl" "${acl_bad:-正常}"
  [[ -z "$acl_bad" ]] || echo "   ！消息中心的定时任务现在跑不了：ACL 丢了（修法见 14-crontab.sh 的 setfacl 两行，或上线脚本第 9 步）"
fi
# 权限检查（只读）：bin / run / 代码目录 / 备份 / 密钥文件
if [[ "$(id -u)" == 0 && -f "$JDY2_BIN/harden.sh" ]]; then bash "$JDY2_BIN/harden.sh" --check 2>&1 | sed 's/^/   /' || true; fi
# 每晚备份：装没装、最近一份是哪天
if [[ -f /etc/cron.d/jdy2-backup ]]; then
  printf '   %-12s 最近一份=%s\n' "backup" "$(ls -1 "$JDY2_ROOT/backup-daily" 2>/dev/null | sort | tail -1 || true)"
else
  echo "   ！没有装每晚备份（/etc/cron.d/jdy2-backup 不存在）：跑 07-cron.sh 或 backup.sh --install"
fi
if [[ "${1:-}" == "-v" ]]; then
  echo "--- gateway 8081 /up 响应头:"; curl -s -I -m 10 http://127.0.0.1:8081/up | head -5
  echo "--- nginx jdy2-gateway error log 尾:"; tail -5 /var/log/nginx/jdy2-gateway.error.log 2>/dev/null
  echo "--- laravel gateway log 尾:"; ls -t "$JDY2_BE"/backend/storage/logs/*.log 2>/dev/null | head -1 | xargs -r tail -5
fi
