#!/usr/bin/env bash
# 32：客户中心微服务 custops-service（平台后台第一波 W2；契约 product/22 D1、字段契约 product/admin-handoff/C0-customer-stats契约.md）
#     —— /opt/jdy2/custops-service、库 jdy2_custops（账号 jdy2_custops，只对本库）、池 jdy2-custops、127.0.0.1:9232、
#        定时任务 /etc/cron.d/jdy2-custops（每分钟 schedule:run：02:10 夜间快照、每分钟审计 outbox 补投）。幂等，可反复跑。
#     用法：bash 32-custops-service.sh             整套
#           bash 32-custops-service.sh --dry-run   什么都不写，只列出会做什么（口令只报有没有，不打印值；生成的文件渲染到 /tmp 比差异）
#           bash 32-custops-service.sh selftest    只做第 7 节的健康检查和自检（不改任何东西）
#     前置：代码已同步（push-dir / sync-src.sh custops-service）；各数据源服务的 customer-stats 接口由 W3 交付（没交付时对应区块显示「暂不可用」，不影响部署）。
#     口令（jdy2.conf，只生成一次，不打印）：
#       · JDY2_CUSTOPS_GATEWAY_TOKEN  网关 → custops（X-Custops-Gateway-Token）。只在网关和本服务两处；网关那份由本脚本第 6 节写。
#       · JDY2_CUSTOPS_DB_PASS        本服务的库账号。
#       · JDY2_CUSTOMER_STATS_TOKEN   X3 / 契约 23 E4：16 个源服务 customer-stats 的**独立统计口令**（X-Customer-Stats-Token）。
#         custops 一份（CS_CUSTOMER_STATS_TOKEN），各源服务一份（JDY2_CUSTOMER_STATS_TOKEN，apply-overlay.sh 与 08…26 各脚本写）；网关**绝不持有**。
#       · JDY2_CUSTOPS_OPS_TOKEN      FD5 / Y2：custops → billing / company / partner 客户运维内部接口（X-Custops-Ops-Token）。custops 一份（CS_OPS_TOKEN），
#         billing（23）、partner（24）、company-service（apply-overlay.sh）各一份（JDY2_CUSTOPS_OPS_TOKEN）；网关**不持有**。
#     开关 JDY2_CUSTOMER_SUPPORT_VIEW_ENABLED（缺省 false，契约 F7）→ custops 与网关的 CUSTOMER_SUPPORT_VIEW_ENABLED。
#     原来借用的各服务内部口令（C0 §2）不再用于授权：只给 7 个上游服务（company / users / forms / workflow / print / datafactory / oss）
#     带 X-Internal-Service-Token、给 ai 带 X-Ai-Internal-Token，用来通过它们原有的全局 / 分组内部口令守卫；其余源的 CS_SRC_*_TOKEN 置空。
#     缺统计口令或该带的内部口令，对应源就是「未接入」。
#     审计 → log-service（W1，127.0.0.1:${JDY2_LOG_PORT:-9231}，口令 JDY2_LOG_INTERNAL_TOKEN）：jdy2.conf 里没有口令时只写本地 outbox，以后重跑本脚本补上即可。
#     开关 JDY2_CUSTOMER_CENTER_ENABLED（默认 true，契约 D8）→ 网关 CUSTOMER_CENTER_ENABLED：false 时菜单不下发、转发 404。
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-custops.conf、/etc/nginx/conf.d/jdy2-custops.conf、/etc/cron.d/jdy2-custops；不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=all
for a in "$@"; do
  case "$a" in
    --dry-run) MKT_DRY=1 ;;
    selftest) MODE=selftest ;;
    *) die "用法：$0 [--dry-run | selftest]" ;;
  esac
done
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

CS_ROOT=$JDY2_ROOT/custops-service
CS_PORT=${JDY2_CUSTOPS_PORT:-9232}
CS_DB=${DB_PREFIX}custops
CS_DB_USER=jdy2_custops
CS_NAME=custops
GW_ENV=$JDY2_BE/backend/.env
guard_path "$CS_ROOT"; guard_db "$CS_DB"
[[ "$CS_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_CUSTOPS_PORT 只能用 92xx，现在是 $CS_PORT"
if [[ ! -f "$CS_ROOT/artisan" ]]; then
  if (( MKT_DRY )); then warn "[dry-run] 缺 $CS_ROOT（真跑前先同步代码）；下面按「全新部署」列计划"
  else die "缺 $CS_ROOT（先 push-dir 或 sync-src.sh custops-service）"; fi
fi

curl_tok() {   # curl_tok <头名> <口令> <其余 curl 参数...>：输出状态码；口令只进 600 临时文件
  local name=$1 tok=$2 hdr code; shift 2
  hdr=$(umask 077 && mktemp /run/jdy2-custops-hdr.XXXXXX) || { echo 000; return 0; }
  printf '%s: %s\nX-Service-Name: deploy-selftest\nAccept: application/json\n' "$name" "$tok" > "$hdr"
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H @"$hdr" "$@" || true)
  rm -f "$hdr"; echo "${code:-000}"
}

# ---- 7. 健康 + 自检（selftest 只跑这一节）--------------------------------------------------------------
selftest() {
  local rc=0 code up line n p cid=${JDY2_PLATFORM_COMPANY_ID:-1}
  [[ "$cid" =~ ^[0-9]+$ ]] || cid=1
  up=$(http_code "http://127.0.0.1:$CS_PORT/up")
  log "健康：/up=$up /health=$(http_code "http://127.0.0.1:$CS_PORT/health")"
  [[ "$up" == 200 ]] || { warn "/up 不是 200"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H "X-Company-Id: $cid" -H 'X-User-Id: 1' -H 'X-Platform-Admin: 1' \
    "http://127.0.0.1:$CS_PORT/api/v1/platform/customer-center/sources" || true)
  log "自检：不带网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带网关口令不是 403"; rc=1; }
  code=$(curl_tok X-Custops-Gateway-Token "$JDY2_CUSTOPS_GATEWAY_TOKEN" -H "X-Company-Id: $cid" -H 'X-User-Id: 1' -H 'X-Platform-Admin: 0' \
    "http://127.0.0.1:$CS_PORT/api/v1/platform/customer-center/sources")
  log "自检：带网关口令但 X-Platform-Admin: 0（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "非平台管理员能进客户中心"; rc=1; }
  code=$(curl_tok X-Custops-Gateway-Token "$JDY2_CUSTOPS_GATEWAY_TOKEN" -H "X-Company-Id: $cid" -H 'X-User-Id: 1' -H 'X-Platform-Admin: 1' \
    "http://127.0.0.1:$CS_PORT/api/v1/platform/customer-center/sources")
  log "自检：带网关口令的平台管理员取数据源状态（应为 200）：$code"
  [[ "$code" == 200 ]] || { warn "数据源状态接口不是 200"; rc=1; }
  if [[ -f "$GW_ENV" ]]; then
    if env_pair_same "$CS_ROOT/.env" CUSTOPS_GATEWAY_TOKEN "$GW_ENV" CUSTOPS_GATEWAY_TOKEN; then log "自检：网关与 custops 的 CUSTOPS_GATEWAY_TOKEN 一致，OK"
    else warn "自检：网关与 custops 的 CUSTOPS_GATEWAY_TOKEN 不一致或为空（网关转发会 403）"; rc=1; fi
  fi
  # X3 / E4：统计口令——custops 与 users-service 同一把；网关不持有；源服务不带口令一律 403、只带网关会附带的内部口令也是 403
  if [[ -f "$JDY2_BE/services/users-service/.env" ]]; then
    if env_pair_same "$CS_ROOT/.env" CS_CUSTOMER_STATS_TOKEN "$JDY2_BE/services/users-service/.env" JDY2_CUSTOMER_STATS_TOKEN; then log "自检：custops 与 users-service 的统计口令一致，OK"
    else warn "自检：custops 的 CS_CUSTOMER_STATS_TOKEN 与 users-service 的 JDY2_CUSTOMER_STATS_TOKEN 不一致或为空（跑 apply-overlay.sh backend）"; fi
  fi
  if [[ -f "$GW_ENV" ]] && grep -qE '^#?[[:space:]]*[A-Z0-9_]*CUSTOMER_STATS_TOKEN=' "$GW_ENV"; then warn "自检：网关 .env 里有 *CUSTOMER_STATS_TOKEN 键（网关不能持有统计口令）"; rc=1; fi
  # FD5：客户运维口令 custops 与 billing / partner / company 一致；网关不持有
  for p in "$JDY2_ROOT/billing-service/.env" "$JDY2_ROOT/partner-service/.env" "$JDY2_BE/services/company-service/.env"; do
    [[ -f "$p" ]] || continue
    env_pair_same "$CS_ROOT/.env" CS_OPS_TOKEN "$p" JDY2_CUSTOPS_OPS_TOKEN && log "自检：客户运维口令与 $(basename "$(dirname "$p")") 一致，OK" \
      || warn "自检：custops 的 CS_OPS_TOKEN 与 $(basename "$(dirname "$p")") 的 JDY2_CUSTOPS_OPS_TOKEN 不一致或为空（重跑 23 / 24 / apply-overlay.sh backend）"
  done
  if [[ -f "$GW_ENV" ]] && grep -qE '^#?[[:space:]]*[A-Z0-9_]*CUSTOPS_OPS_TOKEN=' "$GW_ENV"; then warn "自检：网关 .env 里有 *CUSTOPS_OPS_TOKEN 键（网关不能持有客户运维口令）"; rc=1; fi
  # 下面三项依赖 apply-overlay.sh backend 已把新代码和口令下发到上游（本脚本可能先跑）：只告警，不让自检失败
  up=9206; for line in "${APPS[@]}"; do read -r n p _ <<<"$line"; [[ "$n" == users && "$p" =~ ^[0-9]+$ ]] && up=$p; done
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' "http://127.0.0.1:$up/api/v1/internal/customer-stats?company_ids=$cid" || true)
  log "自检：users-service customer-stats 不带统计口令（应为 403）：$code"
  [[ "$code" == 403 || "$code" == 401 ]] || warn "users-service customer-stats 不带统计口令竟然不是 401/403"
  if [[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]]; then
    code=$(curl_tok X-Internal-Service-Token "$JDY2_INTERNAL_SERVICE_TOKEN" "http://127.0.0.1:$up/api/v1/internal/customer-stats?company_ids=$cid")
    log "自检：只带服务间口令（网关会附带的那把，应为 403）：$code"
    [[ "$code" == 403 ]] || warn "users-service customer-stats 只凭服务间口令就能读（统计口令没生效？先跑 apply-overlay.sh backend）"
  fi
  log "对外端口上不应该有 $CS_PORT：$(ss -ltn 2>/dev/null | grep -E ":$CS_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
  if [[ -f /etc/cron.d/jdy2-custops ]]; then log "定时任务：已装；cron 服务=$(cron_service || echo 未运行)"
  else warn "没有 /etc/cron.d/jdy2-custops（夜间快照、审计补投都不会跑）"; rc=1; fi
  return $rc
}
# env_pair_same <文件1> <键1> <文件2> <键2>：两个文件里各自键的值非空且相同（bash 内比较，不打印、不进子进程参数）
env_pair_same() {
  local a="" b="" line
  [[ -f "$1" && -f "$3" ]] || return 1
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$2="* ]] && a=${line#*=}; done < "$1"
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$4="* ]] && b=${line#*=}; done < "$3"
  a=${a%\"}; a=${a#\"}; b=${b%\"}; b=${b#\"}
  [[ -n "$a" && "$a" == "$b" ]]
}
if [[ "$MODE" == selftest ]]; then
  [[ -n "${JDY2_CUSTOPS_GATEWAY_TOKEN:-}" ]] || die "jdy2.conf 里没有 JDY2_CUSTOPS_GATEWAY_TOKEN（先整套跑一遍）"
  if selftest; then echo JDY2_32_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi
mkt_dry_init 32

# ---- 0. jdy2.conf：端口、口令、库口令、开关 -------------------------------------------------------------
if ! grep -qE '^JDY2_CUSTOPS_PORT=' "$JDY2_CONF"; then
  if (( MKT_DRY )); then log "[dry-run] jdy2.conf：会追加 JDY2_CUSTOPS_PORT=$CS_PORT"; else printf 'JDY2_CUSTOPS_PORT=%s\n' "$CS_PORT" >> "$JDY2_CONF"; fi
fi
mkt_conf_secret JDY2_CUSTOPS_GATEWAY_TOKEN 32
mkt_conf_secret JDY2_CUSTOPS_DB_PASS 24
mkt_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32   # X3 / E4（apply-overlay.sh 与 08…26 也会生成，幂等，同一把）
mkt_conf_default JDY2_CUSTOMER_CENTER_ENABLED true
# jdy2-admin: FD5（Y2 客户运维 / Y3 代查看）：custops → billing / company / partner 客户运维内部接口的专用口令（X-Custops-Ops-Token，网关不持有）；
#   billing（23）、partner（24）、company-service（apply-overlay.sh customer_ops_write_env）各自写自己那份，同一把。代查看总开关缺省 false（契约 F7）。
mkt_conf_secret JDY2_CUSTOPS_OPS_TOKEN 32
mkt_conf_default JDY2_CUSTOMER_SUPPORT_VIEW_ENABLED false
(( MKT_DRY )) || { chmod 600 "$JDY2_CONF"; load_conf; }
case "$JDY2_CUSTOMER_CENTER_ENABLED" in true|false) ;; *) die "JDY2_CUSTOMER_CENTER_ENABLED 只能是 true 或 false" ;; esac
case "$JDY2_CUSTOMER_SUPPORT_VIEW_ENABLED" in true|false) ;; *) die "JDY2_CUSTOMER_SUPPORT_VIEW_ENABLED 只能是 true 或 false" ;; esac
(( MKT_DRY )) || [[ ${#JDY2_CUSTOPS_OPS_TOKEN} -ge 32 ]] || die "jdy2.conf 的 JDY2_CUSTOPS_OPS_TOKEN 太短（至少 32 位）"
# 网关口令不能和任何别的口令相同（否则别处泄露就能冒充网关）
for o in JDY2_INTERNAL_SERVICE_TOKEN JDY2_BILLING_INTERNAL_TOKEN JDY2_PARTNER_INTERNAL_TOKEN JDY2_MARKET_INTERNAL_TOKEN JDY2_INSTALLER_INTERNAL_TOKEN \
         JDY2_AI_INTERNAL_TOKEN JDY2_DOCGEN_INTERNAL_TOKEN JDY2_GATEWAY_INTERNAL_TOKEN JDY2_LOG_INTERNAL_TOKEN; do
  [[ -z "${!o:-}" || "$JDY2_CUSTOPS_GATEWAY_TOKEN" != "${!o}" ]] || die "JDY2_CUSTOPS_GATEWAY_TOKEN 不能和 $o 相同"
done
# 统计口令同理：和网关持有的任何口令相同，就等于网关也持有它（FD3 P0 要防的正是这个）
if [[ -n "${JDY2_CUSTOMER_STATS_TOKEN:-}" ]]; then
  for o in JDY2_INTERNAL_SERVICE_TOKEN JDY2_BILLING_INTERNAL_TOKEN JDY2_PARTNER_INTERNAL_TOKEN JDY2_MARKET_INTERNAL_TOKEN JDY2_INSTALLER_INTERNAL_TOKEN \
           JDY2_AI_INTERNAL_TOKEN JDY2_DOCGEN_INTERNAL_TOKEN JDY2_GATEWAY_INTERNAL_TOKEN JDY2_LOG_INTERNAL_TOKEN JDY2_CUSTOPS_GATEWAY_TOKEN \
           JDY2_BILLING_GATEWAY_TOKEN JDY2_PARTNER_GATEWAY_TOKEN JDY2_MARKET_GATEWAY_TOKEN JDY2_DOCGEN_GATEWAY_TOKEN JDY2_OSS_RAW_TOKEN; do
    [[ -z "${!o:-}" || "$JDY2_CUSTOMER_STATS_TOKEN" != "${!o}" ]] || die "JDY2_CUSTOMER_STATS_TOKEN 不能和 $o 相同"
  done
fi
# FD5：客户运维口令同理（网关持有的口令一律不能与它相同）
if (( ! MKT_DRY )) && [[ -n "${JDY2_CUSTOPS_OPS_TOKEN:-}" ]]; then
  for o in JDY2_INTERNAL_SERVICE_TOKEN JDY2_BILLING_INTERNAL_TOKEN JDY2_PARTNER_INTERNAL_TOKEN JDY2_MARKET_INTERNAL_TOKEN JDY2_INSTALLER_INTERNAL_TOKEN \
           JDY2_AI_INTERNAL_TOKEN JDY2_DOCGEN_INTERNAL_TOKEN JDY2_GATEWAY_INTERNAL_TOKEN JDY2_LOG_INTERNAL_TOKEN JDY2_CUSTOPS_GATEWAY_TOKEN \
           JDY2_BILLING_GATEWAY_TOKEN JDY2_PARTNER_GATEWAY_TOKEN JDY2_MARKET_GATEWAY_TOKEN JDY2_DOCGEN_GATEWAY_TOKEN JDY2_OSS_RAW_TOKEN \
           JDY2_CUSTOMER_STATS_TOKEN JDY2_OPS_GATEWAY_TOKEN JDY2_OPS_INTERNAL_TOKEN JDY2_OPS_VERIFY_SECRET JDY2_PARTNER_NOTIFY_TOKEN; do
    [[ -z "${!o:-}" || "$JDY2_CUSTOPS_OPS_TOKEN" != "${!o}" ]] || die "JDY2_CUSTOPS_OPS_TOKEN 不能和 $o 相同"
  done
fi

# ---- 1. 数据库 + 单独的账号（只对 jdy2_custops）---------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 库 $CS_DB：$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$CS_DB'" | sed 's/^1$/已有/;s/^0$/没有 → 会建/')"
  log "[dry-run] 账号 $CS_DB_USER：$(mysql_root -N -e "SELECT IFNULL(GROUP_CONCAT(CONCAT(user,'@',host)),'没有') FROM mysql.user WHERE user='$CS_DB_USER'" || echo '?')（会 CREATE IF NOT EXISTS + ALTER 口令 + GRANT）"
else
  mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$CS_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$CS_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_CUSTOPS_DB_PASS';
CREATE USER IF NOT EXISTS '$CS_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_CUSTOPS_DB_PASS';
ALTER USER '$CS_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_CUSTOPS_DB_PASS';
ALTER USER '$CS_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_CUSTOPS_DB_PASS';
GRANT ALL ON \`$CS_DB\`.* TO '$CS_DB_USER'@'localhost';
GRANT ALL ON \`$CS_DB\`.* TO '$CS_DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
  # jdy2-multihost: 多机时给内网来源补同一个账号（单机什么都不做）
  db_grant_extra_hosts "$CS_DB_USER" "$JDY2_CUSTOPS_DB_PASS" "GRANT ALL ON \`$CS_DB\`.* TO '$CS_DB_USER'@'@HOST@'" || die "给内网来源建 $CS_DB_USER 账号失败"
  others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$CS_DB_USER''@%' AND table_schema <> '$CS_DB'" || echo '?')
  globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee LIKE '''$CS_DB_USER''@%' AND privilege_type <> 'USAGE'" || echo '?')
  [[ "$others" == 0 && "$globals" == 0 ]] || die "账号 $CS_DB_USER 在别的库上有权限（库级 $others 项、全局 $globals 项），先查清楚"
  log "库 $CS_DB、账号 $CS_DB_USER 就绪（只对本库有权限；custops 不直连任何别的库，数据都经各服务 internal 接口取）"
fi

# ---- 2. custops .env ----------------------------------------------------------------------------
f="$CS_ROOT/.env"
if [[ ! -f "$f" ]] && (( ! MKT_DRY )); then
  if [[ -f "$CS_ROOT/.env.example" ]]; then cp "$CS_ROOT/.env.example" "$f"; else warn "没有 .env.example，从空文件开始"; : > "$f"; fi
fi
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }     # 先收紧再写口令
port_of() { local line; for line in "${APPS[@]}"; do set -- $line; [[ "$1" == "$PORT_NAME" ]] && echo "$2"; done; true; }
up_port() { PORT_NAME=$1; local p; p=$(port_of); echo "${p:-$2}"; }
mkt_env "$f" APP_NAME jdy2-custops
mkt_env "$f" APP_ENV production
mkt_env "$f" APP_DEBUG false
mkt_env "$f" APP_TIMEZONE Asia/Shanghai
mkt_env "$f" APP_URL "http://127.0.0.1:$CS_PORT"
mkt_env "$f" LOG_CHANNEL daily
mkt_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
mkt_env "$f" LOG_LEVEL info
mkt_env "$f" DB_CONNECTION mysql
mkt_env "$f" DB_HOST "$(db_host)"
mkt_env "$f" DB_PORT 3306
mkt_env "$f" DB_DATABASE "$CS_DB"
mkt_env "$f" DB_USERNAME "$CS_DB_USER"
mkt_env "$f" DB_PASSWORD "$JDY2_CUSTOPS_DB_PASS"
mkt_env "$f" CACHE_STORE file
cache_env "$f" custops   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
mkt_env "$f" SESSION_DRIVER array
mkt_env "$f" QUEUE_CONNECTION sync
mkt_env "$f" FILESYSTEM_DISK local
mkt_env "$f" CUSTOPS_GATEWAY_TOKEN "$JDY2_CUSTOPS_GATEWAY_TOKEN"
mkt_env "$f" CS_PLATFORM_COMPANY_IDS "${JDY2_PLATFORM_COMPANY_ID:-1}"
mkt_env "$f" CS_CUSTOMER_STATS_TOKEN "${JDY2_CUSTOMER_STATS_TOKEN:-}"   # X3 / E4：所有源统一用它授权（X-Customer-Stats-Token）
# 数据源：<名字> <端口> <额外要带的内部口令（jdy2.conf 键；- = 不带）>——授权只看统计口令，额外口令只为过源服务原有的内部口令守卫
CS_SOURCES=(
  "COMPANY     $(up_port company 9207)     JDY2_INTERNAL_SERVICE_TOKEN"
  "USERS       $(up_port users 9206)       JDY2_INTERNAL_SERVICE_TOKEN"
  "FORMS       $(up_port forms 9202)       JDY2_INTERNAL_SERVICE_TOKEN"
  "WORKFLOW    $(up_port workflow 9203)    JDY2_INTERNAL_SERVICE_TOKEN"
  "PRINT       $(up_port print 9212)       JDY2_INTERNAL_SERVICE_TOKEN"
  "DATAFACTORY $(up_port datafactory 9210) JDY2_INTERNAL_SERVICE_TOKEN"
  "OSS         $(up_port oss 9209)         JDY2_INTERNAL_SERVICE_TOKEN"
  "PAGE        ${JDY2_PAGE_PORT:-9224}      -"
  "SURVEY      ${JDY2_SURVEY_PORT:-9215}    -"
  "BILLING     ${JDY2_BILLING_PORT:-9225}   -"
  "PARTNER     ${JDY2_PARTNER_PORT:-9229}   -"
  "MARKET      ${JDY2_MARKET_PORT:-9226}    -"
  "INSTALLER   ${JDY2_INSTALLER_PORT:-9227} -"
  "AI          ${JDY2_AI_PORT:-9213}        JDY2_AI_INTERNAL_TOKEN"
  "DOCGEN      ${JDY2_DOCGEN_PORT:-9223}    -"
  "WEBOFFICE   ${JDY2_WEBOFFICE_PORT:-9214} -"
)
n_on=0; missing=""
for line in "${CS_SOURCES[@]}"; do
  read -r name port key <<<"$line"
  [[ "$port" =~ ^92[0-9][0-9]$ ]] || { warn "数据源 $name 端口不合法（$port），按未接入处理"; port=""; }
  tok=""; [[ "$key" == - ]] || tok="${!key:-}"
  src_url=""; if [[ -n "$port" ]]; then src_url=$(svc_url "$(printf '%s' "$name" | tr 'A-Z' 'a-z')" "$port") || die "数据源 $name 的地址算不出来"; fi   # jdy2-multihost: 单机 = http://127.0.0.1:<端口>
  mkt_env "$f" "CS_SRC_${name}_URL" "$src_url"
  mkt_env "$f" "CS_SRC_${name}_TOKEN" "$tok"
  if [[ -n "$port" && -n "${JDY2_CUSTOMER_STATS_TOKEN:-}" && ( "$key" == - || -n "$tok" ) ]]; then n_on=$((n_on+1)); else missing+=" $name"; fi
done
log "数据源：已接入 $n_on 个$([[ -n "$missing" ]] && echo "；未接入（jdy2.conf 缺统计口令或内部口令）：$missing")"
mkt_env "$f" LOG_SERVICE_URL "$(svc_url log "${JDY2_LOG_PORT:-9231}")"
# jdy2-admin: FD4（X1 遗留 / 契约 23 E4）：优先用 custops 专属日志口令 JDY2_LOG_TOKEN_CUSTOPS（31-log-service.sh issue-token custops 发），没发时退回共享口令（compat 期）
mkt_env "$f" LOG_INTERNAL_TOKEN "${JDY2_LOG_TOKEN_CUSTOPS:-${JDY2_LOG_INTERNAL_TOKEN:-}}"
[[ -n "${JDY2_LOG_TOKEN_CUSTOPS:-}" || -z "${JDY2_LOG_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 没有 JDY2_LOG_TOKEN_CUSTOPS：审计暂用共享口令（JDY2_LOG_SHARED_TOKEN_MODE=off 后会投不进去）——先 bash $JDY2_BIN/31-log-service.sh issue-token custops 再重跑本脚本"
[[ -n "${JDY2_LOG_TOKEN_CUSTOPS:-}${JDY2_LOG_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 里没有 JDY2_LOG_INTERNAL_TOKEN（log-service 还没部署？）：审计只进 custops 本地 outbox，部署 log-service 后重跑本脚本即自动补投"
# jdy2-admin: FD5（Y2 客户运维单 / Y3 代查看）。CS_OPS_SERVICE_URL / CS_OPS_SERVICE_TOKEN 归 36-ops-service.sh 写，这里不写（避免两处不同值）。
mkt_env "$f" CS_OPS_TOKEN "${JDY2_CUSTOPS_OPS_TOKEN:-}"
mkt_env "$f" CS_OPS_BILLING_URL "$(svc_url billing "${JDY2_BILLING_PORT:-9225}")"
mkt_env "$f" CS_OPS_COMPANY_URL "$(svc_url company "$(up_port company 9207)")"
mkt_env "$f" CS_OPS_PARTNER_URL "$(svc_url partner "${JDY2_PARTNER_PORT:-9229}")"
# 通知客户：crontab 单人站内信（同 market / partner，认平台公共内部口令）；没有公共口令时留空 = 不发（notify_status=skipped）
if [[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]]; then
  mkt_env "$f" CS_NOTIFY_INBOX_URL "$(svc_url crontab "${JDY2_CRONTAB_PORT:-9217}")/web/jdy2_partner_notify.php"
  mkt_env "$f" CS_NOTIFY_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
else
  mkt_env "$f" CS_NOTIFY_INBOX_URL ""; mkt_env "$f" CS_NOTIFY_TOKEN ""
  warn "jdy2.conf 没有 JDY2_INTERNAL_SERVICE_TOKEN：客户运维动作不发站内信"
fi
mkt_env "$f" CUSTOMER_SUPPORT_VIEW_ENABLED "$JDY2_CUSTOMER_SUPPORT_VIEW_ENABLED"
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }

# ---- 3. composer / key / migrate --------------------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会执行：composer install --no-dev；APP_KEY 没有就 key:generate；optimize:clear；migrate --force；config:cache"
else
  mkdir -p "$CS_ROOT/storage/logs" "$CS_ROOT/storage/app/private" "$CS_ROOT/storage/framework/"{cache/data,sessions,views} "$CS_ROOT/bootstrap/cache"
  log "composer install"
  if ! (cd "$CS_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
    composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
    (cd "$CS_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
  fi
  (cd "$CS_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
  chown -R $RUN_USER:$RUN_GROUP "$CS_ROOT/storage" "$CS_ROOT/bootstrap/cache"
  chmod -R u+rwX,g+rwX "$CS_ROOT/storage" "$CS_ROOT/bootstrap/cache"
  if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$CS_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
  artisan "$CS_ROOT" optimize:clear >/dev/null
  artisan "$CS_ROOT" migrate --force > "$JDY2_LOG/migrate-custops.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-custops.log"; die "custops migrate 失败"; }
  log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-custops.log" || true) 个已执行"
  artisan "$CS_ROOT" config:cache >/dev/null || die "config:cache 失败"
  chown -R $RUN_USER:$RUN_GROUP "$CS_ROOT/storage" "$CS_ROOT/bootstrap/cache"
  fix_runtime_perms "$CS_ROOT"    # bootstrap/cache/config.php 里有库口令和十几把源口令：属组 nginx、去掉 other 位
  chown -R root:root "$CS_ROOT/app" "$CS_ROOT/config" "$CS_ROOT/routes" "$CS_ROOT/database" "$CS_ROOT/public" "$CS_ROOT/bootstrap/app.php" "$CS_ROOT/bootstrap/providers.php" 2>/dev/null || true
  chmod -R go-w "$CS_ROOT/app" "$CS_ROOT/config" "$CS_ROOT/routes" "$CS_ROOT/database" "$CS_ROOT/public" 2>/dev/null || true
fi

# ---- 4. php-fpm 池 + nginx 站点（只听 127.0.0.1；失败还原）--------------------------------------------
CONF_FILES=("/etc/php-fpm.d/jdy2-$CS_NAME.conf" "/etc/nginx/conf.d/jdy2-$CS_NAME.conf")
if (( ! MKT_DRY )); then
  CONF_SNAP=$(mktemp -d /tmp/jdy2-32-snap.XXXXXX)
  for _cf in "${CONF_FILES[@]}"; do [[ -f "$_cf" ]] && cp -a "$_cf" "$CONF_SNAP/$(basename "$(dirname "$_cf")")-$(basename "$_cf")"; done
  CONF_DONE=0; FPM_RELOADED=0
  conf_restore_on_exit() {
    local rc=$? cf bak
    (( CONF_DONE )) && return 0
    trap - EXIT
    warn "32 没有走完配置这一步（退出码 $rc）：还原本服务的 php-fpm 池文件和 nginx 站点文件"
    for cf in "${CONF_FILES[@]}"; do
      bak="$CONF_SNAP/$(basename "$(dirname "$cf")")-$(basename "$cf")"
      if [[ -f "$bak" ]]; then cp -a "$bak" "$cf"; else rm -f "$cf"; fi
    done
    if (( FPM_RELOADED )) && php-fpm -t >/dev/null 2>&1; then systemctl reload php-fpm || true; warn "php-fpm 已按还原后的配置 reload"; fi
    warn "快照留在 $CONF_SNAP 备查"
    exit "$rc"
  }
  trap conf_restore_on_exit EXIT
fi

# 详情页签每次扇出十几个并发 HTTP（单源 2s），请求本身很快；夜间快照走 cron 不占池
mkt_put "/etc/php-fpm.d/jdy2-$CS_NAME.conf" 644 root:root <<EOF
; php-fpm 池：jdy2-$CS_NAME  （第二套实例的客户中心微服务，/opt/jdy2/custops-service）
; 由 /opt/jdy2/bin/32-custops-service.sh 生成，别手改。
[jdy2-$CS_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$CS_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 30s
request_slowlog_timeout = 5s
slowlog = /var/log/php-fpm/jdy2-$CS_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$CS_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 30
php_admin_value[post_max_size] = 1M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
pool_changed=$MKT_PUT_CHANGED
if (( ! MKT_DRY )); then
  php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
  if (( pool_changed )) || [[ ! -S /run/php-fpm/jdy2-$CS_NAME.sock ]]; then systemctl reload php-fpm; FPM_RELOADED=1; fi
  for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$CS_NAME.sock ]] && break; sleep 0.5; done
  [[ -S /run/php-fpm/jdy2-$CS_NAME.sock ]] || die "池 jdy2-$CS_NAME socket 没起来"
fi

sec_php_inc=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
else warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先按新版跑 04-fpm-nginx.sh，再重跑本脚本），本次站点配置未带上传目录防护"; fi
mkt_put "/etc/nginx/conf.d/jdy2-$CS_NAME.conf" 644 root:root <<EOF
upstream jdy2_${CS_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$CS_NAME.sock;
}
server {
$(jdy2_listen "$CS_PORT")
    server_name _;
    root $CS_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$CS_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$CS_NAME.error.log warn;
    client_max_body_size 1m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${CS_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${CS_NAME}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    $sec_php_inc
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${CS_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    30s;
        fastcgi_read_timeout    30s;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
site_changed=$MKT_PUT_CHANGED
if (( ! MKT_DRY )); then
  nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
  (( site_changed )) && { systemctl reload nginx; sleep 1; }
  CONF_DONE=1; trap - EXIT
  rm -rf "$CONF_SNAP"
fi

# ---- 5. 定时任务：每分钟 schedule:run（02:10 夜间快照、每分钟审计补投；时区在 routes/console.php 里写死 Asia/Shanghai）-----
runner="$JDY2_BIN/custops-task.sh"
mkt_put "$runner" 755 root:root <<EOF
#!/usr/bin/env bash
# jdy2：客户中心定时任务。由 /etc/cron.d/jdy2-custops 以 $RUN_USER 身份每分钟拉起；由 32-custops-service.sh 生成，别手改。
exec 9>>$JDY2_ROOT/run/custops-schedule.lock || exit 1
flock -n 9 || exit 0
cd $CS_ROOT || exit 1
exec timeout -k 30 3600 /usr/bin/php -d memory_limit=512M artisan schedule:run --no-interaction >> $JDY2_LOG/custops-cron.log 2>&1 </dev/null
EOF
if (( ! MKT_DRY )); then
  ensure_run_lock custops-schedule.lock
  touch "$JDY2_LOG/custops-cron.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/custops-cron.log"
fi
mkt_put /etc/cron.d/jdy2-custops 644 root:root <<EOF
# jdy2 客户中心（custops-service）定时任务。由 /opt/jdy2/bin/32-custops-service.sh 生成，别手改。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh custops-schedule -- $runner
EOF
(( MKT_DRY )) || ensure_cron_running || true
log "定时任务：/etc/cron.d/jdy2-custops（schedule:run：custops:snapshot 每天 02:10，custops:audit-flush 每分钟）"

# ---- 6. 网关 .env：转发地址、口令、开关（网关不开 config:cache，改完下一个请求就生效）------------------------
if [[ -f "$GW_ENV" ]]; then
  mkt_env "$GW_ENV" ATOMIC_CUSTOPS_URL "$(svc_url custops "$CS_PORT")"
  mkt_env "$GW_ENV" CUSTOPS_GATEWAY_TOKEN "$JDY2_CUSTOPS_GATEWAY_TOKEN"
  mkt_env "$GW_ENV" CUSTOMER_CENTER_ENABLED "$JDY2_CUSTOMER_CENTER_ENABLED"
  mkt_env "$GW_ENV" CUSTOMER_SUPPORT_VIEW_ENABLED "$JDY2_CUSTOMER_SUPPORT_VIEW_ENABLED"   # FD5（Y3，F7 缺省 false）
  (( MKT_DRY )) || { chmod 640 "$GW_ENV"; chown root:$RUN_GROUP "$GW_ENV"; }
  # X3 / E4：网关绝不持有统计口令（apply-overlay.sh 的 customer_stats_write_env 会删；这里只查）
  grep -qE '^#?[[:space:]]*[A-Z0-9_]*CUSTOMER_STATS_TOKEN=' "$GW_ENV" && die "网关 .env 里有 *CUSTOMER_STATS_TOKEN 键：网关不能持有统计口令（跑 apply-overlay.sh backend 会删掉）"
  [[ -f "$JDY2_BE/backend/bootstrap/cache/config.php" ]] && warn "网关有配置缓存（bootstrap/cache/config.php）：这套部署不该开 config:cache，执行 php artisan config:clear"
  log "网关 .env：ATOMIC_CUSTOPS_URL / CUSTOPS_GATEWAY_TOKEN / CUSTOMER_CENTER_ENABLED=$JDY2_CUSTOMER_CENTER_ENABLED $( (( MKT_DRY )) && echo 已核对 || echo 已写)"
else
  warn "没有 $GW_ENV：网关转发 /api/v1/platform/customer-center/* 会 503（先跑 03 / apply-overlay.sh backend）"
fi

if (( MKT_DRY )); then
  log "[dry-run] 会执行第 7 节自检；没有写任何东西。渲染结果在 $MKT_DRY_DIR"
  echo JDY2_32_DRYRUN_DONE
  exit 0
fi
if selftest; then
  log "下一步：bash $JDY2_BIN/apply-overlay.sh backend（网关 CustopsBridgeServiceProvider、菜单注入）→ 05-frontend.sh（W5 页面）；"
  log "        首次可手工跑一次快照：cd $CS_ROOT && runuser -u $RUN_USER -- php artisan custops:snapshot"
  echo JDY2_32_DONE
else
  die "装好了，但自检没过（见上）。看 $CS_ROOT/storage/logs、/var/log/nginx/jdy2-$CS_NAME.error.log；修好后 bash $0 selftest"
fi
