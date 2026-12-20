#!/usr/bin/env bash
# 26：应用市场微服务 market-service（契约 product/15 §1、MZ5、§0.2；MD 包）
#     —— /opt/jdy2/market-service、库 jdy2_market（账号 jdy2_market，只对本库）、
#        只读账号 jdy2_market_ro（只对企业中心库 jdy2_newcube_company 有 SELECT：企业名称、行业、地区、套餐版本；**不碰租户库**）、
#        池 jdy2-market、127.0.0.1:9226、定时任务 /etc/cron.d/jdy2-market。幂等，可反复跑。
#     用法：bash 26-market-service.sh             整套
#           bash 26-market-service.sh --dry-run   什么都不写，只列出会做什么（口令只报有没有，不打印值；生成的文件渲染到 /tmp 比差异）
#           bash 26-market-service.sh selftest    只做第 9 节的健康检查和自检（不改任何东西）
#     前置：23（billing）、24（partner）、25（installer）已跑；代码已同步（sync-src.sh market-service）。
#     之后：apply-overlay.sh backend（网关 market 键 + datafactory / forms 的市场文件）→ 27-market-installer.sh → 05-frontend.sh。
#
#     口令（jdy2.conf，只生成一次，不打印；各服务两边同值，配对关系见 product/market-handoff/MD.md §1）：
#       · JDY2_MARKET_GATEWAY_TOKEN          网关 → market（X-Market-Gateway-Token）。网关那份由 apply-overlay.sh backend 写。
#       · JDY2_MARKET_INTERNAL_TOKEN         各服务 → market（X-Market-Internal-Token）：网关读菜单 / 快照、installer 事件、partner、ai。
#                                            billing 的 BILLING_MARKET_INTERNAL_TOKEN 也是这一把（MA 交接单 §4 MD）。
#       · JDY2_MARKET_BILLING_CALLBACK_TOKEN billing → market 支付 / 退款回调、套餐赠品投递专用（market MARKET_BILLING_CALLBACK_TOKEN
#                                            = billing BILLING_MARKET_CALLBACK_TOKEN）。公共内部口令进不了回调（照 partner X1）。
#       · JDY2_BILLING_MARKET_CALLER_TOKEN   market → billing 市场资金接口专用（两边的 BILLING_MARKET_CALLER_TOKEN 同值）。
#       · JDY2_INSTALLER_MARKET_TOKEN        market → installer 市场口专用（27 也会生成，同一把）。
#       · JDY2_MARKET_DB_PASS / JDY2_MARKET_RO_DB_PASS
#     开关：契约 §0.2 全部 JDY2_MARKET_*（默认全 false，JDY2_MARKET_LICENSE_ENFORCE=off）；billing 侧 JDY2_BILLING_MARKETPLACE_ENABLED=false、
#           JDY2_BILLING_SETTLEMENT_CYCLE_MODE=MONTHLY_ONLY。改完重跑本脚本（网关的开关再跑 apply-overlay.sh backend）。
#     顺带做的联动（都只写 .env / 跑迁移，不改别的服务的代码）：
#       · billing：BILLING_MARKET_*、BILLING_SETTLEMENT_*、BILLING_MARKETPLACE_ENABLED → migrate → config:cache；
#         cron（本脚本的 /etc/cron.d/jdy2-market 里）：billing:market-outbox 每分钟、billing:settlement 每天 02:20。
#       · partner：MARKET_URL、MARKET_INTERNAL_TOKEN → migrate + db:seed（MarketListing / MarketFulfil）→
#         php artisan partner:market-score-event-types（给已部署的评分模型补 MARKET_* 事件类型，幂等）→ config:cache。
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-market.conf、/etc/nginx/conf.d/jdy2-market.conf、/etc/cron.d/jdy2-market；不碰现网。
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

MK_ROOT=$JDY2_ROOT/market-service
MK_PORT=${JDY2_MARKET_PORT:-9226}
MK_DB=${DB_PREFIX}market
MK_DB_USER=jdy2_market
MK_RO_USER=jdy2_market_ro
MK_NAME=market
CENTER_DB=${DB_PREFIX}newcube_company
BL_ROOT=$JDY2_ROOT/billing-service
PT_ROOT=$JDY2_ROOT/partner-service
guard_path "$MK_ROOT"; guard_db "$MK_DB"; guard_db "$CENTER_DB"
[[ "$MK_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_MARKET_PORT 只能用 92xx，现在是 $MK_PORT"
if [[ ! -f "$MK_ROOT/artisan" ]]; then
  if (( MKT_DRY )); then warn "[dry-run] 缺 $MK_ROOT（真跑前先 sync-src.sh market-service）；下面按「全新部署」列计划"
  else die "缺 $MK_ROOT（先 sync-src.sh market-service）"; fi
fi

# 契约 §0.2 的功能开关（jdy2.conf 的 JDY2_<同名> → market .env 的 <同名>），默认全关。DEMO_TRIAL 是总控补充的试装（MS2 Trial）
MK_FLAGS=(MARKET_ENABLED MARKET_PARTNER_LISTING_ENABLED MARKET_SUBSCRIPTION_ENABLED MARKET_UPGRADE_MERGE_ENABLED MARKET_AUTO_RENEW_ENABLED
  MARKET_SERVICE_PRODUCTS_ENABLED MARKET_SERVICE_STANDALONE_ENABLED MARKET_SOLUTION_BUNDLE_ENABLED MARKET_JOINT_BUNDLE_ENABLED
  MARKET_ADDON_BUNDLE_ENABLED MARKET_CURATED_SUBSIDY_ENABLED MARKET_CART_ENABLED MARKET_FLASH_SALE_ENABLED MARKET_PAID_PROMOTION_ENABLED
  MARKET_SELF_APPLY_ENABLED MARKET_QA_ENABLED MARKET_OBJECTS_BATCH2_ENABLED MARKET_COUPON_ENABLED MARKET_QUOTE_ENABLED
  MARKET_REGIONAL_PRICING_ENABLED MARKET_MARKETPLACE_ENABLED MARKET_EDITION_GIFT_PARTNER_ENABLED MARKET_REVIEW_ENTER_SANDBOX
  MARKET_DEMO_TRIAL_ENABLED)

has_cmd() {   # has_cmd <app_root> <命令名>
  (cd "$1" && php artisan list --raw --no-interaction </dev/null 2>/dev/null) | awk '{print $1}' | grep -xF -- "$2" >/dev/null
}
curl_tok() {   # curl_tok <头名> <口令> <其余 curl 参数...>：输出状态码；口令只进 600 临时文件
  local name=$1 tok=$2 hdr code; shift 2
  hdr=$(umask 077 && mktemp /run/jdy2-market-hdr.XXXXXX) || { echo 000; return 0; }
  printf '%s: %s\nX-Service-Name: deploy-selftest\nAccept: application/json\n' "$name" "$tok" > "$hdr"
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H @"$hdr" "$@" || true)
  rm -f "$hdr"; echo "${code:-000}"
}
ngram_check() {   # Discovery 的全文索引用 ngram 分词（MB）：ngram_token_size 不是 2 时中文二字词搜不到
  local v; v=$(mysql_root -N -e "SELECT @@ngram_token_size" 2>/dev/null || echo '?')
  if [[ "$v" == 2 ]]; then log "MySQL ngram_token_size=2，OK"
  else warn "MySQL ngram_token_size=$v（应为 2；不是 2 时市场搜索的中文二字词命中率差。改 my.cnf 后要重启 MySQL 并重建 mks_ 全文索引，本脚本不做）"; fi
}

# ---- 9. 健康 + 自检（selftest 只跑这一节）-------------------------------------------------------------
selftest() {
  local rc=0 code up cid=${JDY2_PLATFORM_COMPANY_ID:-1}
  [[ "$cid" =~ ^[0-9]+$ ]] || cid=1
  up=$(http_code "http://127.0.0.1:$MK_PORT/up")
  log "健康：/up=$up"
  [[ "$up" == 200 ]] || { warn "/up 不是 200"; rc=1; }
  code=$(curl_tok X-Market-Internal-Token "$JDY2_MARKET_INTERNAL_TOKEN" "http://127.0.0.1:$MK_PORT/api/v1/internal/market/menu-context?company_id=$cid&user_id=1")
  log "自检：带内部口令取菜单上下文（应为 200）：$code"
  [[ "$code" == 200 ]] || { warn "menu-context 带口令不是 200（网关不会下发市场菜单）"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' "http://127.0.0.1:$MK_PORT/api/v1/internal/market/menu-context?company_id=$cid&user_id=1" || true)
  log "自检：内部接口不带口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带口令的内部接口不是 403"; rc=1; }
  code=$(curl_tok X-Market-Internal-Token "$JDY2_MARKET_INTERNAL_TOKEN" -X POST -H 'Content-Type: application/json' --data-binary '{}' "http://127.0.0.1:$MK_PORT/api/v1/internal/market/billing-callback")
  log "自检：支付回调口用公共内部口令（应为 403：只认 billing 回调专用口令）：$code"
  [[ "$code" == 403 ]] || { warn "公共内部口令能进支付回调口"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H "X-Company-Id: $cid" -H 'X-User-Id: 1' "http://127.0.0.1:$MK_PORT/api/v1/market/home" || true)
  log "自检：企业端接口不带网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带网关口令的企业端接口不是 403"; rc=1; }
  code=$(curl_tok X-Market-Gateway-Token "$JDY2_MARKET_GATEWAY_TOKEN" -H "X-Company-Id: $cid" -H 'X-User-Id: 1' -H 'X-Company-Role: member' -H 'X-Platform-Admin: 0' \
    "http://127.0.0.1:$MK_PORT/api/v1/market/admin/orders")
  log "自检：平台端接口带网关口令但 X-Platform-Admin: 0（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "非平台管理员能进平台端接口"; rc=1; }
  # 口令配对（只比较、不打印值）：两边不一致 = 支付回调 / 资金接口 / 安装口全部 403
  local pair a b
  for pair in "MARKET_BILLING_CALLBACK_TOKEN:$BL_ROOT/.env:BILLING_MARKET_CALLBACK_TOKEN" "MARKET_INTERNAL_TOKEN:$BL_ROOT/.env:BILLING_MARKET_INTERNAL_TOKEN" \
              "BILLING_MARKET_CALLER_TOKEN:$BL_ROOT/.env:BILLING_MARKET_CALLER_TOKEN" "MARKET_INTERNAL_TOKEN:$PT_ROOT/.env:MARKET_INTERNAL_TOKEN"; do
    a=${pair%%:*}; b=${pair##*:}
    local of=${pair#*:}; of=${of%:*}
    [[ -f "$of" ]] || { warn "自检：没有 $of，跳过 $a↔$b 的配对检查"; continue; }
    if env_pair_same "$MK_ROOT/.env" "$a" "$of" "$b"; then log "自检：market $a = $(basename "$(dirname "$of")") $b，OK"
    else warn "自检：market $a 与 $(basename "$(dirname "$of")") 的 $b 不一致或为空"; rc=1; fi
  done
  if [[ -f "$JDY2_ROOT/installer-service/.env" ]]; then
    env_pair_same "$MK_ROOT/.env" INSTALLER_MARKET_TOKEN "$JDY2_ROOT/installer-service/.env" INSTALLER_MARKET_TOKEN \
      && log "自检：market ↔ installer 的 INSTALLER_MARKET_TOKEN 一致，OK" || warn "自检：market ↔ installer 的 INSTALLER_MARKET_TOKEN 不一致或为空（还没跑 27？）"
  fi
  log "对外端口上不应该有 $MK_PORT：$(ss -ltn 2>/dev/null | grep -E ":$MK_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
  if [[ -f /etc/cron.d/jdy2-market ]]; then log "定时任务：已装（$(grep -cE '^[^#A-Z]' /etc/cron.d/jdy2-market) 条）；cron 服务=$(cron_service || echo 未运行)"
  else warn "没有 /etc/cron.d/jdy2-market（授权到期、超时关单、兜底查单、结算都不会跑）"; rc=1; fi
  ngram_check
  log "开关：MARKET_ENABLED=$(grep -E '^MARKET_ENABLED=' "$MK_ROOT/.env" 2>/dev/null | cut -d= -f2)  LICENSE_ENFORCE=$(grep -E '^MARKET_LICENSE_ENFORCE=' "$MK_ROOT/.env" 2>/dev/null | cut -d= -f2)  billing 撮合=$(grep -E '^BILLING_MARKETPLACE_ENABLED=' "$BL_ROOT/.env" 2>/dev/null | cut -d= -f2)"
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
  [[ -n "${JDY2_MARKET_INTERNAL_TOKEN:-}" && -n "${JDY2_MARKET_GATEWAY_TOKEN:-}" ]] || die "jdy2.conf 里没有 market 的口令（先整套跑一遍）"
  if selftest; then echo JDY2_26_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi
mkt_dry_init 26

# ---- 0. jdy2.conf：端口、口令、库口令、开关 -------------------------------------------------------------
if ! grep -qE '^JDY2_MARKET_PORT=' "$JDY2_CONF"; then
  if (( MKT_DRY )); then log "[dry-run] jdy2.conf：会追加 JDY2_MARKET_PORT=$MK_PORT"; else printf 'JDY2_MARKET_PORT=%s\n' "$MK_PORT" >> "$JDY2_CONF"; fi
fi
mkt_conf_secret JDY2_MARKET_GATEWAY_TOKEN 32
mkt_conf_secret JDY2_MARKET_INTERNAL_TOKEN 32
mkt_conf_secret JDY2_MARKET_BILLING_CALLBACK_TOKEN 32
mkt_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32   # X3 / 契约 23 E4：customer-stats 独立统计口令
mkt_conf_secret JDY2_BILLING_MARKET_CALLER_TOKEN 32
mkt_conf_secret JDY2_INSTALLER_MARKET_TOKEN 32
mkt_conf_secret JDY2_MARKET_DB_PASS 24
mkt_conf_secret JDY2_MARKET_RO_DB_PASS 24
for k in "${MK_FLAGS[@]}"; do mkt_conf_default "JDY2_$k" false; done
mkt_conf_default JDY2_MARKET_LICENSE_ENFORCE off
mkt_conf_default JDY2_BILLING_MARKETPLACE_ENABLED false
mkt_conf_default JDY2_BILLING_SETTLEMENT_CYCLE_MODE MONTHLY_ONLY
(( MKT_DRY )) || { chmod 600 "$JDY2_CONF"; load_conf; }
for k in "${MK_FLAGS[@]}" BILLING_MARKETPLACE_ENABLED; do
  v="JDY2_$k"; case "${!v}" in true|false) ;; *) die "$v 只能是 true 或 false（现在是 ${!v}）" ;; esac
done
case "$JDY2_MARKET_LICENSE_ENFORCE" in off|shadow|on) ;; *) die "JDY2_MARKET_LICENSE_ENFORCE 只能是 off / shadow / on" ;; esac
case "$JDY2_BILLING_SETTLEMENT_CYCLE_MODE" in MONTHLY_ONLY|BY_ENTITLEMENT) ;; *) die "JDY2_BILLING_SETTLEMENT_CYCLE_MODE 只能是 MONTHLY_ONLY / BY_ENTITLEMENT" ;; esac
# 撮合制要两个开关都开才生效（契约 §0.2、MZ3）；只开一边多半是填错了
[[ "$JDY2_MARKET_MARKETPLACE_ENABLED" == "$JDY2_BILLING_MARKETPLACE_ENABLED" ]] || warn "JDY2_MARKET_MARKETPLACE_ENABLED 与 JDY2_BILLING_MARKETPLACE_ENABLED 不一致：撮合制只在两边都 true 时生效"
# 五把口令各管一个方向，任何两把相同都意味着一处泄露能冒充另一个方向（dry-run 下新生成的是占位串，同样参与比较）
_toks=(JDY2_MARKET_GATEWAY_TOKEN JDY2_MARKET_INTERNAL_TOKEN JDY2_MARKET_BILLING_CALLBACK_TOKEN JDY2_BILLING_MARKET_CALLER_TOKEN JDY2_INSTALLER_MARKET_TOKEN)
for i in "${!_toks[@]}"; do
  for j in "${!_toks[@]}"; do
    (( j > i )) || continue
    [[ "${!_toks[$i]}" != "${!_toks[$j]}" ]] || die "${_toks[$i]} 和 ${_toks[$j]} 不能相同"
  done
  for o in JDY2_BILLING_INTERNAL_TOKEN JDY2_PARTNER_INTERNAL_TOKEN JDY2_INSTALLER_INTERNAL_TOKEN JDY2_INTERNAL_SERVICE_TOKEN; do
    [[ -z "${!o:-}" || "${!_toks[$i]}" != "${!o}" ]] || die "${_toks[$i]} 不能和 $o 相同"
  done
done
unset _toks
[[ -n "${JDY2_BILLING_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 里没有 JDY2_BILLING_INTERNAL_TOKEN（还没跑 23？）：市场订单建不了"
[[ -n "${JDY2_PARTNER_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 里没有 JDY2_PARTNER_INTERNAL_TOKEN（还没跑 24？）：卖家上下文、评分事件、义务登记都调不通"
[[ "$JDY2_MARKET_ENABLED" == true ]] && warn "JDY2_MARKET_ENABLED=true：企业端菜单与交易会对外打开（首次部署应保持 false，平台端先备货，契约 MZ2）"
ngram_check

# ---- 1. 数据库 + 两个账号 ----------------------------------------------------------------------------
# jdy2_market：只对 jdy2_market。jdy2_market_ro：只对企业中心库 SELECT（不给 users 库、不给租户库）。
if (( MKT_DRY )); then
  log "[dry-run] 库 $MK_DB：$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$MK_DB'" | sed 's/^1$/已有/;s/^0$/没有 → 会建/')"
  log "[dry-run] 账号 $MK_DB_USER / $MK_RO_USER：$(mysql_root -N -e "SELECT GROUP_CONCAT(CONCAT(user,'@',host)) FROM mysql.user WHERE user IN ('$MK_DB_USER','$MK_RO_USER')" || echo '?')（会 CREATE IF NOT EXISTS + ALTER 口令 + GRANT）"
else
  mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$MK_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$MK_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_MARKET_DB_PASS';
CREATE USER IF NOT EXISTS '$MK_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_MARKET_DB_PASS';
ALTER USER '$MK_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_MARKET_DB_PASS';
ALTER USER '$MK_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_MARKET_DB_PASS';
GRANT ALL ON \`$MK_DB\`.* TO '$MK_DB_USER'@'localhost';
GRANT ALL ON \`$MK_DB\`.* TO '$MK_DB_USER'@'127.0.0.1';
CREATE USER IF NOT EXISTS '$MK_RO_USER'@'localhost' IDENTIFIED BY '$JDY2_MARKET_RO_DB_PASS';
CREATE USER IF NOT EXISTS '$MK_RO_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_MARKET_RO_DB_PASS';
ALTER USER '$MK_RO_USER'@'localhost' IDENTIFIED BY '$JDY2_MARKET_RO_DB_PASS';
ALTER USER '$MK_RO_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_MARKET_RO_DB_PASS';
GRANT SELECT ON \`$CENTER_DB\`.* TO '$MK_RO_USER'@'localhost';
GRANT SELECT ON \`$CENTER_DB\`.* TO '$MK_RO_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
  # jdy2-multihost: 多机时给内网来源补同样的两个账号（单机什么都不做）
  db_grant_extra_hosts "$MK_DB_USER" "$JDY2_MARKET_DB_PASS" "GRANT ALL ON \`$MK_DB\`.* TO '$MK_DB_USER'@'@HOST@'" || die "给内网来源建 $MK_DB_USER 账号失败"
  db_grant_extra_hosts "$MK_RO_USER" "$JDY2_MARKET_RO_DB_PASS" "GRANT SELECT ON \`$CENTER_DB\`.* TO '$MK_RO_USER'@'@HOST@'" || die "给内网来源建 $MK_RO_USER 账号失败"
  others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$MK_DB_USER''@%' AND table_schema <> '$MK_DB'" || echo '?')
  globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee IN ('''$MK_DB_USER''@''localhost''','''$MK_DB_USER''@''127.0.0.1''','''$MK_RO_USER''@''localhost''','''$MK_RO_USER''@''127.0.0.1''') AND privilege_type <> 'USAGE'" || echo '?')
  ro_bad=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$MK_RO_USER''@%' AND (privilege_type <> 'SELECT' OR table_schema <> '$CENTER_DB')" || echo '?')
  ro_tbl=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.table_privileges WHERE grantee LIKE '''$MK_RO_USER''@%'" || echo '?')
  [[ "$others" == 0 && "$globals" == 0 && "$ro_bad" == 0 && "$ro_tbl" == 0 ]] \
    || die "账号权限超出预期（$MK_DB_USER 别的库 $others 项、全局 $globals 项、$MK_RO_USER 越界 $ro_bad 项 / 表级 $ro_tbl 项），先查清楚"
  log "库 $MK_DB、账号 $MK_DB_USER（只对本库）、只读账号 $MK_RO_USER（只 $CENTER_DB SELECT）就绪"
fi

# ---- 2. market .env -----------------------------------------------------------------------------
f="$MK_ROOT/.env"
if [[ ! -f "$f" ]] && (( ! MKT_DRY )); then
  if [[ -f "$MK_ROOT/.env.example" ]]; then cp "$MK_ROOT/.env.example" "$f"; else warn "没有 .env.example，从空文件开始"; : > "$f"; fi
fi
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }     # 先收紧再写口令
mkt_env "$f" APP_NAME jdy2-market
mkt_env "$f" APP_ENV production
mkt_env "$f" APP_DEBUG false
mkt_env "$f" APP_TIMEZONE Asia/Shanghai
mkt_env "$f" APP_URL "http://127.0.0.1:$MK_PORT"
mkt_env "$f" LOG_CHANNEL daily
mkt_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
mkt_env "$f" LOG_LEVEL info
mkt_env "$f" DB_CONNECTION mysql
mkt_env "$f" DB_HOST "$(db_host)"
mkt_env "$f" DB_PORT 3306
mkt_env "$f" DB_DATABASE "$MK_DB"
mkt_env "$f" DB_USERNAME "$MK_DB_USER"
mkt_env "$f" DB_PASSWORD "$JDY2_MARKET_DB_PASS"
mkt_env "$f" MARKET_RO_DB_HOST "$(db_host)"
mkt_env "$f" MARKET_RO_DB_PORT 3306
mkt_env "$f" MARKET_RO_DB_USERNAME "$MK_RO_USER"
mkt_env "$f" MARKET_RO_DB_PASSWORD "$JDY2_MARKET_RO_DB_PASS"
mkt_env "$f" MARKET_CENTRAL_DB "$CENTER_DB"
mkt_env "$f" CACHE_STORE file
cache_env "$f" market   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
mkt_env "$f" SESSION_DRIVER array
mkt_env "$f" QUEUE_CONNECTION sync
mkt_env "$f" FILESYSTEM_DISK local
mkt_env "$f" MARKET_GATEWAY_TOKEN "$JDY2_MARKET_GATEWAY_TOKEN"
mkt_env "$f" MARKET_INTERNAL_TOKEN "$JDY2_MARKET_INTERNAL_TOKEN"
# X3 / 契约 23 E4：customer-stats 独立统计口令（只有 custops 与各源服务持有，网关不持有；apply-overlay.sh 也会写）
mkt_env "$f" JDY2_CUSTOMER_STATS_TOKEN "${JDY2_CUSTOMER_STATS_TOKEN:-}"
mkt_env "$f" MARKET_BILLING_CALLBACK_TOKEN "$JDY2_MARKET_BILLING_CALLBACK_TOKEN"
mkt_env "$f" BILLING_MARKET_CALLER_TOKEN "$JDY2_BILLING_MARKET_CALLER_TOKEN"
mkt_env "$f" INSTALLER_MARKET_TOKEN "$JDY2_INSTALLER_MARKET_TOKEN"
[[ -n "${JDY2_PARTNER_INTERNAL_TOKEN:-}" ]] && mkt_env "$f" PARTNER_INTERNAL_TOKEN "$JDY2_PARTNER_INTERNAL_TOKEN"
if [[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]]; then mkt_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
else warn "jdy2.conf 里没有 JDY2_INTERNAL_SERVICE_TOKEN：市场站内信只落库待办，不外发"; fi
mkt_env "$f" PLATFORM_COMPANY_ID "${JDY2_PLATFORM_COMPANY_ID:-1}"
mkt_env "$f" MARKET_PLATFORM_COMPANY_IDS "${JDY2_MARKET_PLATFORM_COMPANY_IDS:-${JDY2_PLATFORM_COMPANY_ID:-1}}"
mkt_env "$f" MARKET_SYSTEM_OPERATOR_ID "${JDY2_MARKET_SYSTEM_OPERATOR_ID:-${JDY2_PARTNER_SYSTEM_OPERATOR_ID:-1}}"
# 对公转账保留天数（billing 同名键在第 5 步写，两边必须一样）、安装看门狗；jdy2.conf 写了才写，不写用代码默认值
for k in BILLING_TRANSFER_TTL_DAYS MARKET_INSTALL_WATCH_MINUTES MARKET_INSTALL_WATCH_DAYS; do
  v="JDY2_$k"; [[ -n "${!v:-}" ]] && mkt_env "$f" "$k" "${!v}"
done
mkt_env "$f" BILLING_URL "$(svc_url billing "${JDY2_BILLING_PORT:-9225}")"
mkt_env "$f" PARTNER_URL "$(svc_url partner "${JDY2_PARTNER_PORT:-9229}")"
mkt_env "$f" INSTALLER_URL "$(svc_url installer "${JDY2_INSTALLER_PORT:-9227}")"
# 网关 cache-bust 必须直连 8081（经 nginx 带反代头会被 404）
mkt_env "$f" MARKET_GATEWAY_INTERNAL_URL "$(svc_url gateway "$GW_PORT")"
# 单人站内信：同 partner 的 crontab 内部接口（认平台公共内部口令）；没有公共口令时留空 = 只落库
if [[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]]; then mkt_env "$f" MARKET_NOTIFY_INBOX_URL "$(svc_url crontab "${JDY2_CRONTAB_PORT:-9217}")/web/jdy2_partner_notify.php"
else mkt_env "$f" MARKET_NOTIFY_INBOX_URL ""; fi
mkt_env "$f" MARKET_LICENSE_ENFORCE "$JDY2_MARKET_LICENSE_ENFORCE"
[[ -n "${JDY2_MARKET_BUNDLE_DISCOUNT_MAX_PCT:-}" ]] && mkt_env "$f" MARKET_BUNDLE_DISCOUNT_MAX_PCT "$JDY2_MARKET_BUNDLE_DISCOUNT_MAX_PCT"
for k in "${MK_FLAGS[@]}"; do v="JDY2_$k"; mkt_env "$f" "$k" "${!v}"; done
# jdy2-site: FD7 —— Q4 分销链接的公网前缀。没写时 market 用 APP_URL（= 上面的内网地址），生成的链接没法分享；
# 优先 JDY2_MARKET_DISTRIBUTION_LINK_BASE，没有就用 JDY2_PUBLIC_BASE（13-domain 写的对外地址）
_dist_base=${JDY2_MARKET_DISTRIBUTION_LINK_BASE:-${JDY2_PUBLIC_BASE:-}}
[[ -n "$_dist_base" ]] && mkt_env "$f" MARKET_DISTRIBUTION_LINK_BASE "${_dist_base%/}"
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }
log ".env $( (( MKT_DRY )) && echo 已核对 || echo 已写)（MARKET_ENABLED=$JDY2_MARKET_ENABLED，闸门=$JDY2_MARKET_LICENSE_ENFORCE，其余开关见 jdy2.conf 的 JDY2_MARKET_*）"

# ---- 3. composer / key / migrate / seed -----------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会执行：composer install --no-dev；APP_KEY 没有就 key:generate；optimize:clear；migrate --force；db:seed --force（Core → … → FirstBatch，只插不覆盖）；config:cache"
  if [[ -f "$f" && -d "$MK_ROOT/vendor" ]]; then
    pend=$(artisan "$MK_ROOT" migrate:status 2>/dev/null | grep -c 'Pending' || true)
    log "[dry-run] 待执行迁移：${pend:-?} 个（按现有 .env 查；库还没建时查不到）"
  fi
else
  mkdir -p "$MK_ROOT/storage/logs" "$MK_ROOT/storage/app/private" "$MK_ROOT/storage/framework/"{cache/data,sessions,views} "$MK_ROOT/bootstrap/cache"
  log "composer install"
  if ! (cd "$MK_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
    composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
    (cd "$MK_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
  fi
  (cd "$MK_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
  chown -R $RUN_USER:$RUN_GROUP "$MK_ROOT/storage" "$MK_ROOT/bootstrap/cache"
  chmod -R u+rwX,g+rwX "$MK_ROOT/storage" "$MK_ROOT/bootstrap/cache"
  if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$MK_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
  artisan "$MK_ROOT" optimize:clear >/dev/null
  artisan "$MK_ROOT" migrate --force > "$JDY2_LOG/migrate-market.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-market.log"; die "market migrate 失败"; }
  log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-market.log" || true) 个已执行"
  # 种子（类目、定价规则 L0 / L2 / L4 / LC、字段注册表、同义词、推广位、首批自营商品草稿）：每次都跑，各 seeder 只插不存在的
  artisan "$MK_ROOT" db:seed --force > "$JDY2_LOG/seed-market.log" 2>&1 || { tail -20 "$JDY2_LOG/seed-market.log"; die "market db:seed 失败"; }
  log "db:seed 完成（日志 $JDY2_LOG/seed-market.log）"
  artisan "$MK_ROOT" config:cache >/dev/null || die "config:cache 失败"
  chown -R $RUN_USER:$RUN_GROUP "$MK_ROOT/storage" "$MK_ROOT/bootstrap/cache"
  fix_runtime_perms "$MK_ROOT"    # bootstrap/cache/config.php 里有两个库口令和五把口令：属组 nginx、去掉 other 位
  chown -R root:root "$MK_ROOT/app" "$MK_ROOT/config" "$MK_ROOT/routes" "$MK_ROOT/database" "$MK_ROOT/public" "$MK_ROOT/bootstrap/app.php" "$MK_ROOT/bootstrap/providers.php" 2>/dev/null || true
  chmod -R go-w "$MK_ROOT/app" "$MK_ROOT/config" "$MK_ROOT/routes" "$MK_ROOT/database" "$MK_ROOT/public" 2>/dev/null || true
fi

# ---- 4. php-fpm 池 + nginx 站点（只听 127.0.0.1）；失败原样放回（写法照 24 / 25）------------------------
CONF_FILES=("/etc/php-fpm.d/jdy2-$MK_NAME.conf" "/etc/nginx/conf.d/jdy2-$MK_NAME.conf")
if (( ! MKT_DRY )); then
  CONF_SNAP=$(mktemp -d /tmp/jdy2-26-snap.XXXXXX)
  for _cf in "${CONF_FILES[@]}"; do [[ -f "$_cf" ]] && cp -a "$_cf" "$CONF_SNAP/$(basename "$(dirname "$_cf")")-$(basename "$_cf")"; done
  CONF_DONE=0; FPM_RELOADED=0
  conf_restore_on_exit() {
    local rc=$? cf bak
    (( CONF_DONE )) && return 0
    trap - EXIT
    warn "26 没有走完配置这一步（退出码 $rc）：还原本服务的 php-fpm 池文件和 nginx 站点文件"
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

# 每个登录用户拉菜单都要问 menu-context（网关缓存 60 秒）、浏览市场页面也走这里：进程数给 16
mkt_put "/etc/php-fpm.d/jdy2-$MK_NAME.conf" 644 root:root <<EOF
; php-fpm 池：jdy2-$MK_NAME  （第二套实例的应用市场微服务，/opt/jdy2/market-service）
; 由 /opt/jdy2/bin/26-market-service.sh 生成，别手改。
[jdy2-$MK_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$MK_NAME.sock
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
slowlog = /var/log/php-fpm/jdy2-$MK_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$MK_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 60
; 商品图标、详情素材、评价图片经网关转发上来
php_admin_value[upload_max_filesize] = 10M
php_admin_value[post_max_size] = 12M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
pool_changed=$MKT_PUT_CHANGED
if (( ! MKT_DRY )); then
  php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
  if (( pool_changed )) || [[ ! -S /run/php-fpm/jdy2-$MK_NAME.sock ]]; then systemctl reload php-fpm; FPM_RELOADED=1; fi
  for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$MK_NAME.sock ]] && break; sleep 0.5; done
  [[ -S /run/php-fpm/jdy2-$MK_NAME.sock ]] || die "池 jdy2-$MK_NAME socket 没起来"
fi

sec_php_inc=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
else warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先按新版跑 04-fpm-nginx.sh，再重跑本脚本），本次站点配置未带上传目录防护"; fi
mkt_put "/etc/nginx/conf.d/jdy2-$MK_NAME.conf" 644 root:root <<EOF
# nginx 站点：jdy2-$MK_NAME → php-fpm 池 jdy2-$MK_NAME（第二套实例的应用市场微服务，仅本机可达）
# 企业端、伙伴端、平台端只由网关 8081 转发（带网关口令）；内部接口由网关、billing、installer、partner、ai 直连（带各自口令）。没有公开入口。
# 由 /opt/jdy2/bin/26-market-service.sh 生成，别手改。
upstream jdy2_${MK_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$MK_NAME.sock;
}
server {
$(jdy2_listen "$MK_PORT")
    server_name _;
    root $MK_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$MK_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$MK_NAME.error.log warn;
    client_max_body_size 12m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${MK_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${MK_NAME}_fpm; }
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
        fastcgi_pass jdy2_${MK_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    60s;
        fastcgi_read_timeout    60s;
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

# ---- 5. billing 联动：市场资金接口、回调、结算参数 → migrate → config:cache -----------------------------------
# MH 交接单 §4-3：BILLING_MARKET_*、BILLING_MARKETPLACE_ENABLED=false、BILLING_SETTLEMENT_*；口令配对见文件头。
if [[ -f "$BL_ROOT/.env" ]]; then
  be="$BL_ROOT/.env"
  mkt_env "$be" BILLING_MARKET_CALLER_TOKEN "$JDY2_BILLING_MARKET_CALLER_TOKEN"
  mkt_env "$be" BILLING_MARKET_CALLBACK_URL "$(svc_url market "$MK_PORT")/api/v1/internal/market/billing-callback"
  mkt_env "$be" BILLING_MARKET_CALLBACK_TOKEN "$JDY2_MARKET_BILLING_CALLBACK_TOKEN"
  mkt_env "$be" BILLING_MARKET_INTERNAL_TOKEN "$JDY2_MARKET_INTERNAL_TOKEN"
  mkt_env "$be" BILLING_MARKET_SERVICE_URL "$(svc_url market "$MK_PORT")"
  mkt_env "$be" BILLING_MARKETPLACE_ENABLED "$JDY2_BILLING_MARKETPLACE_ENABLED"
  mkt_env "$be" BILLING_SETTLEMENT_CYCLE_MODE "$JDY2_BILLING_SETTLEMENT_CYCLE_MODE"
  # 其余结算参数（起付额、确认期、欠款抵扣期数等）jdy2.conf 写了才写，不写用 billing 代码默认值（MH §1 config/billing.php）
  for k in BILLING_MARKET_TIMEOUT BILLING_MARKET_ORDER_TTL_MINUTES BILLING_TRANSFER_TTL_DAYS BILLING_SETTLEMENT_MIN_PAYOUT_CENTS BILLING_SETTLEMENT_CONFIRM_WORKDAYS \
           BILLING_SETTLEMENT_DEBT_NETTING_CYCLES BILLING_SETTLEMENT_DEBT_DEPOSIT_AFTER_DAYS BILLING_SETTLEMENT_RECEIVABLE_GRACE_DAYS \
           BILLING_SETTLEMENT_DEPOSIT_WALLET BILLING_SETTLEMENT_OFFSET_WALLETS; do
    v="JDY2_$k"; [[ -n "${!v:-}" ]] && mkt_env "$be" "$k" "${!v}"
  done
  if (( ! MKT_DRY )); then
    chmod 640 "$be"; chown root:$RUN_GROUP "$be"
    artisan "$BL_ROOT" migrate --force > "$JDY2_LOG/migrate-billing-market.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-billing-market.log"; die "billing migrate 失败（市场增量表）"; }
    artisan "$BL_ROOT" config:cache >/dev/null || die "billing config:cache 失败（市场口令没生效）"
    fix_runtime_perms "$BL_ROOT"
    has_cmd "$BL_ROOT" billing:market-outbox || warn "billing 里还没有 billing:market-outbox（billing 代码没同步到含 MH 的版本？）"
    log "billing：市场口令 / 回调地址 / 结算参数已写，migrate 已跑（$JDY2_LOG/migrate-billing-market.log），配置缓存已刷新"
  else
    log "[dry-run] 会执行：billing migrate --force（市场增量表）、config:cache"
  fi
else
  warn "没有 $BL_ROOT/.env（还没跑 23？）：市场订单建不了、回调不会来"
fi

# ---- 6. partner 联动：market 地址和口令 → migrate + db:seed → 评分事件类型补齐 → config:cache ---------------------
if [[ -f "$PT_ROOT/.env" ]]; then
  pe="$PT_ROOT/.env"
  mkt_env "$pe" MARKET_URL "$(svc_url market "$MK_PORT")"
  mkt_env "$pe" MARKET_INTERNAL_TOKEN "$JDY2_MARKET_INTERNAL_TOKEN"
  if (( ! MKT_DRY )); then
    chmod 640 "$pe"; chown root:$RUN_GROUP "$pe"
    artisan "$PT_ROOT" migrate --force > "$JDY2_LOG/migrate-partner-market.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-partner-market.log"; die "partner migrate 失败（MarketListing / MarketFulfil 表）"; }
    artisan "$PT_ROOT" db:seed --force > "$JDY2_LOG/seed-partner-market.log" 2>&1 || { tail -20 "$JDY2_LOG/seed-partner-market.log"; die "partner db:seed 失败"; }
    # MKI §1.4：已部署的评分模型在 seed 时复制过事件类型，新增的 MARKET_* 要用专用命令补（只补缺的、不改已有行、重跑 inserted=0）
    if has_cmd "$PT_ROOT" partner:market-score-event-types; then
      artisan "$PT_ROOT" partner:market-score-event-types > "$JDY2_LOG/partner-market-score.log" 2>&1 || { tail -10 "$JDY2_LOG/partner-market-score.log"; die "partner:market-score-event-types 失败"; }
      log "partner：评分模型 MARKET_* 事件类型已补齐（$(tail -1 "$JDY2_LOG/partner-market-score.log")）"
    else
      warn "partner 里没有 partner:market-score-event-types 命令（partner 代码没同步到含 MKI 的版本？）"
    fi
    artisan "$PT_ROOT" config:cache >/dev/null || die "partner config:cache 失败"
    fix_runtime_perms "$PT_ROOT"
  else
    log "[dry-run] 会执行：partner migrate --force、db:seed --force、partner:market-score-event-types、config:cache"
  fi
else
  warn "没有 $PT_ROOT/.env（还没跑 24？）：伙伴上架、卖家上下文、评分事件都不通"
fi

# ---- 7. 定时任务 -----------------------------------------------------------------------------------
# market：每分钟 schedule:run（license:sweep 5 分钟、兜底查单 5 分钟、超时关单 / 行自动完成 / 里程碑自动验收每分钟、
#          market:rank 02:30、market:reindex 03:00、结算明细推送 10 分钟……都在各模块的 Schedule.php 里）。
# billing：billing:market-outbox 每分钟（回调 / 赠品投递 / 明细推送的外发箱）、billing:settlement 每天 02:20（MH §4-3）。
#   这两条放在本文件而不是 /etc/cron.d/jdy2-billing（23 会整份重写那个文件）。每个任务一把 flock 锁，上一轮没完就跳过。
runner="$JDY2_BIN/market-task.sh"
mkt_put "$runner" 755 root:root <<EOF
#!/usr/bin/env bash
# jdy2 应用市场定时任务。由 /etc/cron.d/jdy2-market 拉起；参数是任务名（只认下面三个），每个任务一把 flock 锁。
# 由 26-market-service.sh 生成，别手改。
t="\${1:-}"
case "\$t" in
  schedule)           dir=$MK_ROOT; cmd=(schedule:run); lim=900 ;;
  billing-outbox)     dir=$BL_ROOT; cmd=(billing:market-outbox); lim=300 ;;
  billing-settlement) dir=$BL_ROOT; cmd=(billing:settlement); lim=3600 ;;
  *) echo "未知任务：\$t" >&2; exit 2 ;;
esac
exec 9>>$JDY2_ROOT/run/market-\$t.lock || exit 1
flock -n 9 || exit 0
cd "\$dir" || exit 1
exec timeout -k 30 "\$lim" /usr/bin/php -d memory_limit=512M artisan "\${cmd[@]}" --no-interaction >> $JDY2_LOG/market-cron.log 2>&1 </dev/null
EOF
if (( ! MKT_DRY )); then
  for t in schedule billing-outbox billing-settlement; do ensure_run_lock "market-$t.lock"; done
  touch "$JDY2_LOG/market-cron.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/market-cron.log"
fi
mkt_put /etc/cron.d/jdy2-market 644 root:root <<EOF
# jdy2（5174）应用市场定时任务。由 /opt/jdy2/bin/26-market-service.sh 生成，别手改。时间都是北京时间。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
# market schedule:run：授权到期扫描、超时关单、兜底查单、自动确认、排名 / 索引、结算明细推送……
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh market-schedule -- $runner schedule
# billing 市场外发箱（支付 / 退款回调、套餐赠品投递、结算明细）
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh market-billing-outbox -- $runner billing-outbox
# billing 伙伴结算（按 JDY2_BILLING_SETTLEMENT_CYCLE_MODE 生成结算单）
20 2 * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh market-billing-settlement -- $runner billing-settlement
EOF
(( MKT_DRY )) || ensure_cron_running || true
log "定时任务：/etc/cron.d/jdy2-market（market schedule:run、billing:market-outbox、billing:settlement）"

# ---- 8. 收尾 ------------------------------------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会执行第 9 节自检；没有写任何东西。渲染结果在 $MKT_DRY_DIR"
  echo JDY2_26_DRYRUN_DONE
  exit 0
fi
if selftest; then
  log "下一步：bash $JDY2_BIN/apply-overlay.sh backend（网关 market 转发、菜单、闸门；datafactory / forms 的市场文件），"
  log "        bash $JDY2_BIN/27-market-installer.sh（installer 市场键、签名密钥、各服务市场口令、crontab / qrstudio 补丁），再 bash $JDY2_BIN/05-frontend.sh"
  echo JDY2_26_DONE
else
  die "装好了，但自检没过（见上）。看 $MK_ROOT/storage/logs、/var/log/nginx/jdy2-$MK_NAME.error.log；修好后 bash $0 selftest"
fi
