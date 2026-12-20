#!/usr/bin/env bash
# 24：合作伙伴微服务（角色、套餐、身份、流程、名录、合作、评分、委托；独立部署，不在上游 git 树里。契约见 product/13-合作伙伴研发契约.md）
#     —— /opt/jdy2/partner-service、库 jdy2_partner（单独账号 jdy2_partner，只对这一个库有权限）、
#        跨租户只读账号 jdy2_partner_ro（企业中心库 + jdy2_company_% 只有 SELECT：门槛指标、新客线索扫描用）、
#        池 jdy2-partner、127.0.0.1:9229、定时任务 /etc/cron.d/jdy2-partner（每分钟 schedule:run）。幂等，可反复跑。
#     用法：bash 24-partner-service.sh            整套（下面的全部）
#           bash 24-partner-service.sh selftest   只做第 8 节的健康检查和自检（不改任何东西）
#     前置：23-billing-service.sh 已跑过（伙伴年费、保证金、罚款都在 billing）；代码已同步（sync-src.sh partner-service）。
#     口令（都在 jdy2.conf，只生成一次，不打印）：
#       · JDY2_PARTNER_GATEWAY_TOKEN   网关 → partner（X-Partner-Gateway-Token）。只有网关和本服务两处有；网关那边由 apply-overlay.sh backend 写。
#       · JDY2_PARTNER_INTERNAL_TOKEN  各服务 → partner（X-Partner-Internal-Token）：网关读菜单 / 打点。
#       · JDY2_PARTNER_BILLING_CALLBACK_TOKEN  billing → partner 支付回调专用（X1 复核修复 R1 P1-5）：回调接口只认这一把，
#         公共的 JDY2_PARTNER_INTERNAL_TOKEN 不能再伪造「已支付」。
#       · JDY2_BILLING_PARTNER_TOKEN  partner → billing 专用口令（23 也会生成）；写进 partner 的 BILLING_INTERNAL_TOKEN 和 billing 的 BILLING_PARTNER_CALLER_TOKEN。
#       · JDY2_PARTNER_NOTIFY_TOKEN    partner → 通知通道：crontab 单人站内信（X-Jdy2-Notify-Token）、users-service 通知短信（X-Notify-Token）。
#                                       两头分别由 14-crontab.sh、apply-overlay.sh backend 写。
#       · JDY2_PARTNER_DB_PASS / JDY2_PARTNER_RO_DB_PASS  两个库账号。
#       · JDY2_INSTALLER_INTERNAL_TOKEN partner → installer（25 也会生成，谁先跑谁生成，同一把）。
#     开关：JDY2_PARTNER_DELEGATION_ENABLED（默认 false；审计强制项没开时本脚本强制写 false，见 lib.sh 的 partner_delegation_effective）、
#           JDY2_PARTNER_SANDBOX_ENABLED（默认 false；第一批上线不开，契约 Z11）。改完重跑本脚本 + apply-overlay.sh backend。
#     邮件：jdy2.conf 的 JDY2_SMTP_HOST/PORT/USER/PASS/FROM，没填 = 邮件只记日志（契约 Z16）。
#     跑完本脚本后：apply-overlay.sh backend（网关转发、菜单、users-service 通知短信口令）、14-crontab.sh（站内信口令）、05-frontend.sh。
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-partner.conf、/etc/nginx/conf.d/jdy2-partner.conf、/etc/cron.d/jdy2-partner；不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=${1:-all}
[[ "$MODE" == all || "$MODE" == selftest ]] || die "用法：$0 [selftest]"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

PT_ROOT=$JDY2_ROOT/partner-service
PT_PORT=${JDY2_PARTNER_PORT:-9229}
PT_DB=${DB_PREFIX}partner
PT_DB_USER=jdy2_partner
PT_RO_USER=jdy2_partner_ro
PT_NAME=partner
CENTER_DB=${DB_PREFIX}newcube_company          # 企业中心库（companies、成员）；新客线索扫描、门槛指标读它
BL_ROOT=$JDY2_ROOT/billing-service
guard_path "$PT_ROOT"; guard_db "$PT_DB"; guard_db "$CENTER_DB"
[[ -f "$PT_ROOT/artisan" ]] || die "缺 $PT_ROOT（先 sync-src.sh partner-service）"
[[ "$PT_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_PARTNER_PORT 只能用 92xx，现在是 $PT_PORT"

has_cmd() {   # has_cmd <app_root> <命令名>
  (cd "$1" && php artisan list --raw --no-interaction </dev/null 2>/dev/null) | awk '{print $1}' | grep -xF -- "$2" >/dev/null
}
# 口令走临时文件（600，/run 是 tmpfs），curl -H @文件 读，不上命令行
curl_tok() {   # curl_tok <头名> <口令> <其余 curl 参数...>：输出 HTTP 状态码。标准输入原样交给 curl（--data-binary @- 用）
  local name=$1 tok=$2 hdr code; shift 2
  hdr=$(umask 077 && mktemp /run/jdy2-partner-hdr.XXXXXX) || { echo 000; return 0; }
  printf '%s: %s\nX-Service-Name: deploy-selftest\nAccept: application/json\n' "$name" "$tok" > "$hdr"
  # users / company 打开服务间口令强制后，打它们的内部接口还要带公共口令
  [[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]] && printf 'X-Internal-Service-Token: %s\n' "$JDY2_INTERNAL_SERVICE_TOKEN" >> "$hdr"
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H @"$hdr" "$@" || true)
  rm -f "$hdr"; echo "${code:-000}"
}

# ---- 8. 健康 + 自检（selftest 模式只跑这一节）--------------------------------------------------------
selftest() {
  local rc=0 code up cid=${JDY2_PLATFORM_COMPANY_ID:-1} ctp=${JDY2_CRONTAB_PORT:-9217} name=users users_port line
  [[ "$cid" =~ ^[0-9]+$ ]] || cid=1
  for line in "${APPS[@]}"; do set -- $line; [[ "$1" == users ]] && users_port=$2; done
  up=$(http_code "http://127.0.0.1:$PT_PORT/up")
  log "健康：/up=$up"
  [[ "$up" == 200 ]] || { warn "/up 不是 200"; rc=1; }
  code=$(curl_tok X-Partner-Internal-Token "$JDY2_PARTNER_INTERNAL_TOKEN" -H "X-Company-Id: $cid" -H 'X-User-Id: 1' \
    "http://127.0.0.1:$PT_PORT/api/v1/internal/partner/menu-context?company_id=$cid&user_id=1")
  log "自检：带内部口令取菜单上下文（应为 200）：$code"
  [[ "$code" == 200 ]] || { warn "menu-context 带口令不是 200（网关菜单会降级成只有名录）"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' "http://127.0.0.1:$PT_PORT/api/v1/internal/partner/menu-context?company_id=$cid&user_id=1" || true)
  log "自检：内部接口不带口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带口令的内部接口不是 403"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H "X-Company-Id: $cid" -H 'X-User-Id: 1' -H 'X-Company-Role: super_admin' "http://127.0.0.1:$PT_PORT/api/v1/partner/me" || true)
  log "自检：企业端接口不带网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带网关口令的企业端接口不是 403"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H 'X-Platform-Admin: 1' "http://127.0.0.1:$PT_PORT/api/v1/partner/admin/role-types" || true)
  log "自检：平台端接口不带网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带网关口令的平台端接口不是 403"; rc=1; }
  code=$(curl_tok X-Partner-Gateway-Token "$JDY2_PARTNER_GATEWAY_TOKEN" -H "X-Company-Id: $cid" -H 'X-User-Id: 1' -H 'X-Company-Role: member' -H 'X-Platform-Admin: 0' \
    "http://127.0.0.1:$PT_PORT/api/v1/partner/admin/role-types")
  log "自检：平台端接口带网关口令但 X-Platform-Admin: 0（应为 403 PLATFORM_ONLY）：$code"
  [[ "$code" == 403 ]] || { warn "非平台管理员能进平台端接口"; rc=1; }
  # 通知通道（不真发）：crontab 单人站内信 ping、users-service 通知短信 dry_run
  code=$(curl_tok X-Jdy2-Notify-Token "$JDY2_PARTNER_NOTIFY_TOKEN" "http://127.0.0.1:$ctp/web/jdy2_partner_notify.php?ping=1")
  log "自检：crontab 站内信接口 ping（应为 200；403 = 还没重跑 14-crontab.sh，404 = 接口没装）：$code"
  [[ "$code" == 200 ]] || warn "站内信通道还没通：重跑 14-crontab.sh（通知会留在 partner 的外发箱里重试）"
  code=$(printf '{"template":"ping","dry_run":true}' | curl_tok X-Notify-Token "$JDY2_PARTNER_NOTIFY_TOKEN" -X POST -H 'Content-Type: application/json' \
    --data-binary @- "http://127.0.0.1:${users_port:-9206}/api/v1/internal/jdy2/notify-sms")
  log "自检：users-service 通知短信 dry_run（应为 200；403 = 还没跑 apply-overlay.sh backend，404 = overlay 没叠）：$code"
  [[ "$code" == 200 ]] || warn "短信通道接口还没通：跑 apply-overlay.sh backend"
  log "对外端口上不应该有 $PT_PORT：$(ss -ltn 2>/dev/null | grep -E ":$PT_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
  if [[ -f /etc/cron.d/jdy2-partner ]]; then
    log "定时任务：已装；cron 服务=$(cron_service || echo 未运行)"
  else
    warn "没有 /etc/cron.d/jdy2-partner（续费提醒、超时、通知外发都不会跑）"; rc=1
  fi
  log "委托开关：jdy2.conf=${JDY2_PARTNER_DELEGATION_ENABLED:-false}，生效=$(partner_delegation_effective 2>/dev/null)；沙箱开关=${JDY2_PARTNER_SANDBOX_ENABLED:-false}"
  return $rc
}
if [[ "$MODE" == selftest ]]; then
  [[ -n "${JDY2_PARTNER_INTERNAL_TOKEN:-}" && -n "${JDY2_PARTNER_GATEWAY_TOKEN:-}" ]] || die "jdy2.conf 里没有 partner 的口令（先整套跑一遍）"
  if selftest; then echo JDY2_24_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi

# ---- 0. jdy2.conf：端口、口令、库口令（都只生成一次，不打印）、开关 --------------------------------
grep -qE '^JDY2_PARTNER_PORT=' "$JDY2_CONF" || printf 'JDY2_PARTNER_PORT=%s\n' "$PT_PORT" >> "$JDY2_CONF"
ensure_conf_secret JDY2_PARTNER_INTERNAL_TOKEN 32
ensure_conf_secret JDY2_PARTNER_GATEWAY_TOKEN 32
ensure_conf_secret JDY2_PARTNER_NOTIFY_TOKEN 32
ensure_conf_secret JDY2_PARTNER_BILLING_CALLBACK_TOKEN 32
ensure_conf_secret JDY2_BILLING_PARTNER_TOKEN 32
ensure_conf_default JDY2_PARTNER_DUAL_REVIEW_POST PARTNER_REVIEW
ensure_conf_secret JDY2_PARTNER_DB_PASS 24
ensure_conf_secret JDY2_PARTNER_RO_DB_PASS 24
ensure_conf_secret JDY2_INSTALLER_INTERNAL_TOKEN 32
# 关联识别信号的盐（K 包）：网关打点的 ip_hash / ua_hash 与 partner 夜间算的手机号 / 法人 / 信用代码哈希都用它（apply-overlay 写网关）
ensure_conf_secret JDY2_PARTNER_SIGNAL_SALT 32
ensure_conf_default JDY2_PARTNER_DELEGATION_ENABLED false
ensure_conf_default JDY2_PARTNER_SANDBOX_ENABLED false
# 平台「系统操作人」user id：billing 的 typed-wallet 操作要求 operator_id ≥ 1（A 退出结算 / 保证金退回用）。默认 1，请改成平台企业里真实的系统账号
ensure_conf_default JDY2_PARTNER_SYSTEM_OPERATOR_ID 1
# 平台管理员能否读任意企业文件（总控：E/D 证据已登记进 pt_files，上线就关）
ensure_conf_default JDY2_PARTNER_FILES_ADMIN_ANY false
chmod 600 "$JDY2_CONF"
load_conf
for k in JDY2_PARTNER_DELEGATION_ENABLED JDY2_PARTNER_SANDBOX_ENABLED JDY2_PARTNER_FILES_ADMIN_ANY; do
  case "${!k}" in true|false) ;; *) die "$k 只能是 true 或 false" ;; esac
done
[[ "$JDY2_PARTNER_SYSTEM_OPERATOR_ID" =~ ^[1-9][0-9]*$ ]] || die "JDY2_PARTNER_SYSTEM_OPERATOR_ID 要是 ≥1 的用户 id"
[[ "$JDY2_PARTNER_SYSTEM_OPERATOR_ID" != 1 ]] || warn "JDY2_PARTNER_SYSTEM_OPERATOR_ID 还是默认值 1：请确认 1 号用户是平台企业的系统账号（billing 钱包流水的操作人会记成它）"
for k in JDY2_SANDBOX_COMPANY_TIMEOUT JDY2_SANDBOX_INSTALLER_TIMEOUT JDY2_SANDBOX_SNAPSHOT_TIMEOUT; do
  [[ -z "${!k:-}" || "${!k}" =~ ^[0-9]+$ ]] || die "$k 要是整数（秒）"
done
# 三把口令各管一段，任何两把相同都意味着一处泄露能冒充另一个方向
[[ "$JDY2_PARTNER_INTERNAL_TOKEN" != "$JDY2_PARTNER_GATEWAY_TOKEN" && "$JDY2_PARTNER_NOTIFY_TOKEN" != "$JDY2_PARTNER_GATEWAY_TOKEN" \
   && "$JDY2_PARTNER_NOTIFY_TOKEN" != "$JDY2_PARTNER_INTERNAL_TOKEN" ]] || die "JDY2_PARTNER_*_TOKEN 三把口令不能有相同的"
[[ "$JDY2_PARTNER_BILLING_CALLBACK_TOKEN" != "$JDY2_PARTNER_INTERNAL_TOKEN" && "$JDY2_PARTNER_BILLING_CALLBACK_TOKEN" != "$JDY2_PARTNER_GATEWAY_TOKEN" ]] \
  || die "JDY2_PARTNER_BILLING_CALLBACK_TOKEN 不能和其他 partner 口令相同"
[[ "$JDY2_BILLING_PARTNER_TOKEN" != "${JDY2_BILLING_INTERNAL_TOKEN:-}" ]] || die "JDY2_BILLING_PARTNER_TOKEN 不能和 JDY2_BILLING_INTERNAL_TOKEN 相同"
# 委托开关（契约 Z11）：审计强制项没开时，jdy2.conf 写了 true 也按 false 写进 .env，并大声提示
DLG_EFFECTIVE=$(partner_delegation_effective 2>/dev/null)
dlg_why=$(partner_delegation_effective 2>&1 >/dev/null || true)
[[ -z "$dlg_why" ]] || warn "$dlg_why"
if [[ "$JDY2_PARTNER_DELEGATION_ENABLED" == true && "$DLG_EFFECTIVE" != true ]]; then
  warn "jdy2.conf 写了 JDY2_PARTNER_DELEGATION_ENABLED=true，但审计强制开关（Z-016 / Z-018 / Z-021）还没开：本次按 false 部署（委托接口返回 FEATURE_DISABLED、菜单不下发委托页）"
fi
if [[ "$JDY2_PARTNER_SANDBOX_ENABLED" == true && "$DLG_EFFECTIVE" != true ]]; then
  warn "沙箱开关开了但委托没生效：搭建类委托同样发起不了"
fi
[[ -n "${JDY2_BILLING_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 里没有 JDY2_BILLING_INTERNAL_TOKEN（还没跑 23？）：伙伴缴费、钱包、罚款都会失败"

# ---- 1. 数据库 + 两个账号 --------------------------------------------------------------------
# jdy2_partner：只对 jdy2_partner 有权限。
# jdy2_partner_ro：只读，企业中心库 + 全部租户库（jdy2\_company\_%）只有 SELECT；不给 users 库（里面有口令哈希和 token）。
#   要多读别的中心库（比如以后门槛条件要读 AI 用量库）：jdy2.conf 写 JDY2_PARTNER_RO_EXTRA_DBS="jdy2_xxx jdy2_yyy"（空格分隔）。
ro_grants=""
TENANT_LIKE="$(printf '%s' "$TENANT_PREFIX" | sed 's/_/\\_/g')%"   # jdy2\_company\_%：GRANT 里 _ 是通配符，要转义
for db in "$CENTER_DB" ${JDY2_PARTNER_RO_EXTRA_DBS:-}; do
  guard_db "$db"
  [[ "$db" != "${DB_PREFIX}newcube_users" ]] || die "JDY2_PARTNER_RO_EXTRA_DBS 不能包含 ${DB_PREFIX}newcube_users（口令哈希、token）"
  ro_grants="$ro_grants
GRANT SELECT ON \`$db\`.* TO '$PT_RO_USER'@'localhost';
GRANT SELECT ON \`$db\`.* TO '$PT_RO_USER'@'127.0.0.1';"
done
mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$PT_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$PT_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_PARTNER_DB_PASS';
CREATE USER IF NOT EXISTS '$PT_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_PARTNER_DB_PASS';
ALTER USER '$PT_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_PARTNER_DB_PASS';
ALTER USER '$PT_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_PARTNER_DB_PASS';
GRANT ALL ON \`$PT_DB\`.* TO '$PT_DB_USER'@'localhost';
GRANT ALL ON \`$PT_DB\`.* TO '$PT_DB_USER'@'127.0.0.1';
CREATE USER IF NOT EXISTS '$PT_RO_USER'@'localhost' IDENTIFIED BY '$JDY2_PARTNER_RO_DB_PASS';
CREATE USER IF NOT EXISTS '$PT_RO_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_PARTNER_RO_DB_PASS';
ALTER USER '$PT_RO_USER'@'localhost' IDENTIFIED BY '$JDY2_PARTNER_RO_DB_PASS';
ALTER USER '$PT_RO_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_PARTNER_RO_DB_PASS';
GRANT SELECT ON \`$TENANT_LIKE\`.* TO '$PT_RO_USER'@'localhost';
GRANT SELECT ON \`$TENANT_LIKE\`.* TO '$PT_RO_USER'@'127.0.0.1';$ro_grants
FLUSH PRIVILEGES;
SQL
# jdy2-multihost: 多机时给内网来源补同样的两个账号（单机什么都不做）。只读账号的授权和上面一样：租户库 + 中心库（+ 额外登记的库）只有 SELECT
db_grant_extra_hosts "$PT_DB_USER" "$JDY2_PARTNER_DB_PASS" "GRANT ALL ON \`$PT_DB\`.* TO '$PT_DB_USER'@'@HOST@'" || die "给内网来源建 $PT_DB_USER 账号失败"
mh_ro_tpl=("GRANT SELECT ON \`$TENANT_LIKE\`.* TO '$PT_RO_USER'@'@HOST@'")
for db in "$CENTER_DB" ${JDY2_PARTNER_RO_EXTRA_DBS:-}; do mh_ro_tpl+=("GRANT SELECT ON \`$db\`.* TO '$PT_RO_USER'@'@HOST@'"); done
db_grant_extra_hosts "$PT_RO_USER" "$JDY2_PARTNER_RO_DB_PASS" "${mh_ro_tpl[@]}" || die "给内网来源建 $PT_RO_USER 账号失败"
others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$PT_DB_USER''@%' AND table_schema <> '$PT_DB'" || echo '?')
globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee IN ('''$PT_DB_USER''@''localhost''','''$PT_DB_USER''@''127.0.0.1''','''$PT_RO_USER''@''localhost''','''$PT_RO_USER''@''127.0.0.1''') AND privilege_type <> 'USAGE'" || echo '?')
ro_write=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$PT_RO_USER''@%' AND privilege_type <> 'SELECT'" || echo '?')
[[ "$others" == 0 && "$globals" == 0 && "$ro_write" == 0 ]] || die "账号权限超出预期（$PT_DB_USER 别的库 $others 项、两个账号全局 $globals 项、$PT_RO_USER 非 SELECT $ro_write 项），先查清楚"
# D 的新客线索 / E 的关联识别要读中心库 companies、company_cert_profiles：确认只读账号对中心库确实有 SELECT（库级授权覆盖这两张表）
ro_center=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee IN ('''$PT_RO_USER''@''localhost''','''$PT_RO_USER''@''127.0.0.1''') AND table_schema = '$CENTER_DB' AND privilege_type = 'SELECT'" || echo '?')
[[ "$ro_center" == 2 ]] || die "只读账号 $PT_RO_USER 对 $CENTER_DB 的 SELECT 不全（$ro_center/2）：新客线索扫描、关联识别读不到 companies"
log "库 $PT_DB、账号 $PT_DB_USER（只对本库）、只读账号 $PT_RO_USER（$CENTER_DB${JDY2_PARTNER_RO_EXTRA_DBS:+ $JDY2_PARTNER_RO_EXTRA_DBS} + ${TENANT_PREFIX}% 只读；中心库 companies SELECT 已核对）就绪"

# ---- 2. .env ----------------------------------------------------------------------------------
# 键名约定见 product/partner-handoff/I.md 第 4 节（A 包的 config/*.php 按这些名字读）。
f="$PT_ROOT/.env"
if [[ ! -f "$f" ]]; then
  if [[ -f "$PT_ROOT/.env.example" ]]; then cp "$PT_ROOT/.env.example" "$f"; else warn "没有 .env.example，从空文件开始"; : > "$f"; fi
fi
chmod 640 "$f"; chown root:$RUN_GROUP "$f"     # 先收紧再写口令
port_of() { local line; for line in "${APPS[@]}"; do set -- $line; [[ "$1" == "$name" ]] && echo "$2"; done; true; }
name=company; company_port=$(port_of); name=users; users_port=$(port_of); name=forms; forms_port=$(port_of)
env_quote() {   # 值里有空格、# 或引号时加双引号（发件人名称这一类）
  local v="$1" re='[[:space:]#"'"'"'\\$]'
  if [[ "$v" =~ $re ]]; then v=${v//\\/\\\\}; v=${v//\"/\\\"}; v=${v//\$/\\\$}; printf '"%s"' "$v"; else printf '%s' "$v"; fi
}
set_env "$f" APP_NAME jdy2-partner
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$PT_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST "$(db_host)"
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$PT_DB"
set_env "$f" DB_USERNAME "$PT_DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_PARTNER_DB_PASS"
# 跨租户只读连接（键名照 partner-service 的 config/database.php、config/partner.php；库名运行时拼：中心库 / 租户前缀 + company_id）
set_env "$f" PARTNER_RO_DB_HOST "$(db_host)"
set_env "$f" PARTNER_RO_DB_PORT 3306
set_env "$f" PARTNER_RO_DB_USERNAME "$PT_RO_USER"
set_env "$f" PARTNER_RO_DB_PASSWORD "$JDY2_PARTNER_RO_DB_PASS"
set_env "$f" PARTNER_CENTRAL_DB "$CENTER_DB"
set_env "$f" PARTNER_TENANT_DB_PREFIX "$TENANT_PREFIX"
# D 取注册人手机要读 users 库，但只读账号按设计不给 users 库（口令哈希、token）：留空 = 不读，线索里不带手机号（D.md）
set_env "$f" PARTNER_RO_USERS_DB ""
set_env "$f" CACHE_STORE file
cache_env "$f" partner   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
set_env "$f" SESSION_DRIVER array
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" PARTNER_GATEWAY_TOKEN "$JDY2_PARTNER_GATEWAY_TOKEN"
set_env "$f" PARTNER_INTERNAL_TOKEN "$JDY2_PARTNER_INTERNAL_TOKEN"
# X3 / 契约 23 E4：customer-stats 独立统计口令（只有 custops 与各源服务持有，网关不持有；apply-overlay.sh 也会写）
ensure_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32
set_env "$f" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
# jdy2-admin: FD5（Y2）：custops 客户运维内部接口的专用口令（X-Custops-Ops-Token；32 / apply-overlay.sh 也会生成，幂等，同一把；网关不持有）
ensure_conf_secret JDY2_CUSTOPS_OPS_TOKEN 32
set_env "$f" JDY2_CUSTOPS_OPS_TOKEN "$JDY2_CUSTOPS_OPS_TOKEN"
set_env "$f" PARTNER_DELEGATION_ENABLED "$DLG_EFFECTIVE"
set_env "$f" PARTNER_SANDBOX_ENABLED "$( [[ "$DLG_EFFECTIVE" == true ]] && echo "$JDY2_PARTNER_SANDBOX_ENABLED" || echo false )"
set_env "$f" PLATFORM_COMPANY_ID "${JDY2_PLATFORM_COMPANY_ID:-1}"
set_env "$f" PARTNER_SYSTEM_OPERATOR_ID "$JDY2_PARTNER_SYSTEM_OPERATOR_ID"
set_env "$f" PARTNER_FILES_ADMIN_ANY "$JDY2_PARTNER_FILES_ADMIN_ANY"
set_env "$f" PARTNER_SIGNAL_SALT "$JDY2_PARTNER_SIGNAL_SALT"
set_env "$f" PUBLIC_BASE_URL "$PUBLIC_BASE"
# 下游：billing（建单、钱包、罚款、加成）、installer（沙箱任务）、上游 users / company / forms、网关（清鉴权缓存）
set_env "$f" BILLING_URL "$(svc_url billing "${JDY2_BILLING_PORT:-9225}")"
# X1（R1 P1-4）：partner 调 billing 用 partner 专用口令，不再用 12 个服务共用的公共口令（billing 的伙伴接口只认专用口令）
set_env "$f" BILLING_INTERNAL_TOKEN "$JDY2_BILLING_PARTNER_TOKEN"
set_env "$f" PARTNER_BILLING_CALLBACK_TOKEN "$JDY2_PARTNER_BILLING_CALLBACK_TOKEN"
# 资金类双人审核的审核岗（pf_review_posts.code）；两位审核人都必须在这个岗里，岗里要先配好成员
set_env "$f" PARTNER_DUAL_REVIEW_POST "$JDY2_PARTNER_DUAL_REVIEW_POST"
set_env "$f" INSTALLER_URL "$(svc_url installer "${JDY2_INSTALLER_PORT:-9227}")"
set_env "$f" INSTALLER_INTERNAL_TOKEN "$JDY2_INSTALLER_INTERNAL_TOKEN"
set_env "$f" USERS_SERVICE_URL "$(svc_url users "${users_port:-9206}")"
set_env "$f" COMPANY_SERVICE_URL "$(svc_url company "${company_port:-9207}")"
set_env "$f" FORMS_SERVICE_URL "$(svc_url forms "${forms_port:-9202}")"
# F（委托）、G（沙箱）读的是 JDY2_*_URL 这组键名（app/Modules/{Delegation,Sandbox}/config.php）
set_env "$f" JDY2_USERS_URL "$(svc_url users "${users_port:-9206}")"
set_env "$f" JDY2_COMPANY_URL "$(svc_url company "${company_port:-9207}")"
set_env "$f" JDY2_FORMS_URL "$(svc_url forms "${forms_port:-9202}")"
# G 的可选超时（秒）：jdy2.conf 写了才写，不写用代码默认值（120 / 15 / 90）
for k in COMPANY INSTALLER SNAPSHOT; do
  v="JDY2_SANDBOX_${k}_TIMEOUT"
  [[ -n "${!v:-}" ]] && set_env "$f" "SANDBOX_${k}_TIMEOUT" "${!v}"
done
set_env "$f" GATEWAY_INTERNAL_URL "$(svc_url gateway "$GW_PORT")"
# 通知通道（契约 Z16）：站内信 → crontab 内部接口；短信 → users-service 内部接口。
# 两个接口认专用口令（PARTNER_NOTIFY_TOKEN）或平台公共内部口令（INTERNAL_SERVICE_TOKEN，partner 现在带的是这一把）
set_env "$f" PARTNER_NOTIFY_INBOX_URL "$(svc_url crontab "${JDY2_CRONTAB_PORT:-9217}")/web/jdy2_partner_notify.php"
set_env "$f" PARTNER_NOTIFY_SMS_URL "$(svc_url users "${users_port:-9206}")/api/v1/internal/jdy2/notify-sms"
set_env "$f" PARTNER_NOTIFY_TOKEN "$JDY2_PARTNER_NOTIFY_TOKEN"
# 平台服务之间的公共内部口令：只读不生成（03 生成）。users / company 打开强制开关后，调它们的内部接口必须带
if [[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]]; then
  set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
else
  warn "jdy2.conf 里没有 JDY2_INTERNAL_SERVICE_TOKEN：调 users / company / forms 内部接口时不带公共口令（委托 / 沙箱要求必填；对方打开强制开关之前不影响）"
fi
# 邮件（契约 Z16）：没填 = 只记日志
if [[ -n "${JDY2_SMTP_HOST:-}" ]]; then
  set_env "$f" MAIL_MAILER smtp
  set_env "$f" MAIL_HOST "$JDY2_SMTP_HOST"
  set_env "$f" MAIL_PORT "${JDY2_SMTP_PORT:-465}"
  set_env "$f" MAIL_USERNAME "$(env_quote "${JDY2_SMTP_USER:-}")"
  set_env "$f" MAIL_PASSWORD "$(env_quote "${JDY2_SMTP_PASS:-}")"
  set_env "$f" MAIL_FROM_ADDRESS "$(env_quote "${JDY2_SMTP_FROM:-${JDY2_SMTP_USER:-}}")"
  set_env "$f" MAIL_ENCRYPTION "$( [[ "${JDY2_SMTP_PORT:-465}" == 465 ]] && echo ssl || echo tls )"
else
  set_env "$f" MAIL_MAILER log
fi
log ".env 已写（委托=$DLG_EFFECTIVE，沙箱=$(grep -E '^PARTNER_SANDBOX_ENABLED=' "$f" | cut -d= -f2)，平台读任意文件=$JDY2_PARTNER_FILES_ADMIN_ANY，系统操作人=$JDY2_PARTNER_SYSTEM_OPERATOR_ID，邮件=$( [[ -n "${JDY2_SMTP_HOST:-}" ]] && echo smtp || echo 只记日志 )）"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate / seed ---------------------------------------------------------
mkdir -p "$PT_ROOT/storage/logs" "$PT_ROOT/storage/app/private" "$PT_ROOT/storage/framework/"{cache/data,sessions,views} "$PT_ROOT/bootstrap/cache"
# composer path 仓库 ../packages/jdy-tenant-kit（G 包）要在 /opt/jdy2/packages 下：sync-src.sh 会同步过来
if grep -q 'jdy-tenant-kit' "$PT_ROOT/composer.json" 2>/dev/null; then
  [[ -f "$JDY2_ROOT/packages/jdy-tenant-kit/composer.json" ]] || die "composer.json 引用了 packages/jdy-tenant-kit，但 $JDY2_ROOT/packages 下没有（先 sync-src.sh packages）"
fi
log "composer install"
if ! (cd "$PT_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$PT_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$PT_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
chown -R $RUN_USER:$RUN_GROUP "$PT_ROOT/storage" "$PT_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$PT_ROOT/storage" "$PT_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$PT_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$PT_ROOT" optimize:clear >/dev/null
artisan "$PT_ROOT" migrate --force > "$JDY2_LOG/migrate-partner.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-partner.log"; die "partner migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-partner.log" || true) 个已执行"
# 种子（12 §8 的角色、套餐、权益、流程、评分规则……）：每次部署都跑；各模块 seeder 只插不存在的，不覆盖平台改过的配置（A 包契约 §4）
artisan "$PT_ROOT" db:seed --force > "$JDY2_LOG/seed-partner.log" 2>&1 || { tail -20 "$JDY2_LOG/seed-partner.log"; die "partner db:seed 失败"; }
log "db:seed 完成（日志 $JDY2_LOG/seed-partner.log）"
artisan "$PT_ROOT" config:cache >/dev/null || die "config:cache 失败"
chown -R $RUN_USER:$RUN_GROUP "$PT_ROOT/storage" "$PT_ROOT/bootstrap/cache"
fix_runtime_perms "$PT_ROOT"    # bootstrap/cache/config.php 里有两个库口令和四把口令：属组 nginx、去掉 other 位
chown -R root:root "$PT_ROOT/app" "$PT_ROOT/config" "$PT_ROOT/routes" "$PT_ROOT/database" "$PT_ROOT/public" "$PT_ROOT/bootstrap/app.php" "$PT_ROOT/bootstrap/providers.php" 2>/dev/null || true
chmod -R go-w "$PT_ROOT/app" "$PT_ROOT/config" "$PT_ROOT/routes" "$PT_ROOT/database" "$PT_ROOT/public" 2>/dev/null || true

# ---- 4. php-fpm 池 + nginx 站点（只听 127.0.0.1）；失败原样放回（写法照 23）-------------------------
CONF_SNAP=$(mktemp -d /tmp/jdy2-24-snap.XXXXXX)
CONF_FILES=("/etc/php-fpm.d/jdy2-$PT_NAME.conf" "/etc/nginx/conf.d/jdy2-$PT_NAME.conf")
for _cf in "${CONF_FILES[@]}"; do [[ -f "$_cf" ]] && cp -a "$_cf" "$CONF_SNAP/$(basename "$(dirname "$_cf")")-$(basename "$_cf")"; done
CONF_DONE=0; FPM_RELOADED=0
conf_restore_on_exit() {
  local rc=$? cf bak
  (( CONF_DONE )) && return 0
  trap - EXIT
  warn "24 没有走完配置这一步（退出码 $rc）：还原本服务的 php-fpm 池文件和 nginx 站点文件"
  for cf in "${CONF_FILES[@]}"; do
    bak="$CONF_SNAP/$(basename "$(dirname "$cf")")-$(basename "$cf")"
    if [[ -f "$bak" ]]; then cp -a "$bak" "$cf"; else rm -f "$cf"; fi
  done
  if (( FPM_RELOADED )) && php-fpm -t >/dev/null 2>&1; then systemctl reload php-fpm || true; warn "php-fpm 已按还原后的配置 reload"; fi
  warn "快照留在 $CONF_SNAP 备查"
  exit "$rc"
}
trap conf_restore_on_exit EXIT

# 每个登录用户每次拉菜单都要问一次 menu-context（网关缓存 60 秒），进程数给到 16
pool="/etc/php-fpm.d/jdy2-$PT_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$PT_NAME  （第二套实例的合作伙伴微服务，/opt/jdy2/partner-service）
; 由 /opt/jdy2/bin/24-partner-service.sh 生成，别手改。
[jdy2-$PT_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$PT_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 16
pm.start_servers = 2
pm.min_spare_servers = 2
pm.max_spare_servers = 6
pm.max_requests = 500
request_terminate_timeout = 60s
request_slowlog_timeout = 5s
slowlog = /var/log/php-fpm/jdy2-$PT_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$PT_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 60
; 资质、案例附件经网关转发上来（文件代理加水印也在这里）
php_admin_value[upload_max_filesize] = 20M
php_admin_value[post_max_size] = 22M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm; FPM_RELOADED=1
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$PT_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$PT_NAME.sock ]] || die "池 jdy2-$PT_NAME socket 没起来"

sec_php_inc=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then
  sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
else
  warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先按新版跑 04-fpm-nginx.sh，再重跑本脚本），本次站点配置未带上传目录防护"
fi
site="/etc/nginx/conf.d/jdy2-$PT_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$PT_NAME → php-fpm 池 jdy2-$PT_NAME（第二套实例的合作伙伴微服务，仅本机可达）
# 企业端、伙伴端、平台端只由网关 8081 转发（带网关口令）；内部接口由网关、billing、各服务直连（带内部口令）。没有公开入口。
# 由 /opt/jdy2/bin/24-partner-service.sh 生成，别手改。
upstream jdy2_${PT_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$PT_NAME.sock;
}
server {
$(jdy2_listen "$PT_PORT")
    server_name _;
    root $PT_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$PT_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$PT_NAME.error.log warn;
    client_max_body_size 22m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${PT_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${PT_NAME}_fpm; }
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
        fastcgi_pass jdy2_${PT_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    60s;
        fastcgi_read_timeout    60s;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx; sleep 1
CONF_DONE=1; trap - EXIT
rm -rf "$CONF_SNAP"

# ---- 5. 定时任务：每分钟 schedule:run（各模块在自己的 Schedule 类里注册，契约 §1、§4）-------------------
# 一把 flock 锁：上一轮没跑完（通知外发、线索扫描慢）下一轮直接跳过；timeout 兜底。
runner="$JDY2_BIN/partner-task.sh"; guard_path "$runner"
cat > "$runner" <<EOF
#!/usr/bin/env bash
# jdy2 合作伙伴定时任务（schedule:run）。由 /etc/cron.d/jdy2-partner 每分钟拉起。由 24-partner-service.sh 生成，别手改。
exec 9>>$JDY2_ROOT/run/partner-schedule.lock || exit 1
flock -n 9 || exit 0
exec timeout -k 30 900 /usr/bin/php -d memory_limit=256M $PT_ROOT/artisan schedule:run --no-interaction \\
  >> $JDY2_LOG/partner-cron.log 2>&1 </dev/null
EOF
chown root:root "$runner"; chmod 755 "$runner"
ensure_run_lock partner-schedule.lock
touch "$JDY2_LOG/partner-cron.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/partner-cron.log"
cron="/etc/cron.d/jdy2-partner"; guard_path "$cron"
{
  echo "# jdy2（5174）合作伙伴定时任务。由 /opt/jdy2/bin/24-partner-service.sh 生成，别手改。时间都是北京时间。"
  echo "SHELL=/bin/bash"
  echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
  echo "CRON_TZ=Asia/Shanghai"
  echo "# 续费提醒、宽限 / 暂停、流程超时、线索分配与回收、评分衰减、通知外发（partner:notify-dispatch）……都在 schedule:run 里"
  echo "* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh partner-schedule -- $runner"
} | cron_filter > "$cron"
chmod 644 "$cron"
ensure_cron_running || true
log "定时任务：$cron"

# ---- 6. billing 的支付回调地址和口令（契约 §5 H2）---------------------------------------------------
# billing 支付成功后 POST 到 partner 的 billing-callback，带 X-Partner-Internal-Token。billing 用了 config:cache，改完重新缓存才生效。
# 顺序：写 .env → migrate（H 包的伙伴增量表；23 也会跑，这里再跑一次，23 早于 H 代码部署时也能补齐）→ config:cache
if [[ -f "$BL_ROOT/.env" ]]; then
  set_env "$BL_ROOT/.env" BILLING_PARTNER_CALLBACK_URL "$(svc_url partner "$PT_PORT")/api/v1/internal/partner/billing-callback"
  set_env "$BL_ROOT/.env" BILLING_PARTNER_INTERNAL_TOKEN "$JDY2_PARTNER_INTERNAL_TOKEN"
  # X1：回调专用口令（partner 回调接口只认它）+ partner 调 billing 的专用口令（23 也写，这里再写一次，谁先跑都对）
  set_env "$BL_ROOT/.env" BILLING_PARTNER_CALLBACK_TOKEN "$JDY2_PARTNER_BILLING_CALLBACK_TOKEN"
  set_env "$BL_ROOT/.env" BILLING_PARTNER_CALLER_TOKEN "$JDY2_BILLING_PARTNER_TOKEN"
  chmod 640 "$BL_ROOT/.env"; chown root:$RUN_GROUP "$BL_ROOT/.env"
  artisan "$BL_ROOT" migrate --force > "$JDY2_LOG/migrate-billing-partner.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-billing-partner.log"; die "billing migrate 失败（伙伴增量表）"; }
  artisan "$BL_ROOT" config:cache >/dev/null || die "billing config:cache 失败（回调地址没生效）"
  fix_runtime_perms "$BL_ROOT"
  log "billing：回调地址和 partner 内部口令已写，migrate 已跑（$JDY2_LOG/migrate-billing-partner.log），配置缓存已刷新"
else
  warn "没有 $BL_ROOT/.env（还没跑 23？）：billing 不知道往哪回调，伙伴缴费后状态不会自动推进（partner 每 5 分钟兜底查单）"
fi

# ---- 7. installer 的 .env 里也要 partner 的地址（装了才写；25 会做同样的事）-----------------------------
if [[ -f "$JDY2_ROOT/installer-service/.env" ]]; then
  set_env "$JDY2_ROOT/installer-service/.env" PARTNER_URL "$(svc_url partner "$PT_PORT")"
  set_env "$JDY2_ROOT/installer-service/.env" PARTNER_INTERNAL_TOKEN "$JDY2_PARTNER_INTERNAL_TOKEN"
  [[ -f "$JDY2_ROOT/installer-service/bootstrap/cache/config.php" ]] && { artisan "$JDY2_ROOT/installer-service" config:cache >/dev/null || warn "installer config:cache 失败"; fix_runtime_perms "$JDY2_ROOT/installer-service"; }
fi

# ---- 8. 健康 + 自检 ---------------------------------------------------------------------------
if selftest; then
  log "下一步：bash $JDY2_BIN/apply-overlay.sh backend（网关转发 + 菜单 + 活跃打点 + users-service 通知短信口令），bash $JDY2_BIN/14-crontab.sh（站内信口令），再 bash $JDY2_BIN/05-frontend.sh"
  echo JDY2_24_DONE
else
  die "装好了，但自检没过（见上）。看 $PT_ROOT/storage/logs、/var/log/nginx/jdy2-$PT_NAME.error.log；修好后 bash $0 selftest"
fi
