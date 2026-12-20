#!/usr/bin/env bash
# 23：计费微服务（套餐、钱包、支付、计量；独立部署，不在上游 git 树里。契约见 product/10-套餐钱包研发契约.md）
#     —— /opt/jdy2/billing-service、库 jdy2_billing（单独的数据库账号 jdy2_billing，只对这一个库有权限）、
#        池 jdy2-billing、127.0.0.1:9225、定时任务 /etc/cron.d/jdy2-billing。幂等，可反复跑。
#     用法：bash 23-billing-service.sh            整套（下面的全部）
#           bash 23-billing-service.sh selftest   只做第 7 节的健康检查和自检（不改任何东西）
#     前置：本地 .\push-dir.ps1 -Local billing-service -Remote /opt/jdy2/billing-service -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,.phpunit.result.cache,tests
#           （或者 git 拉到 /opt/jdy2/src 以后 bash sync-src.sh billing-service）
#     口令（都在 jdy2.conf，只生成一次，不打印）：
#       · JDY2_BILLING_GATEWAY_TOKEN  网关 → billing（X-Billing-Gateway-Token）。只有网关和本服务两处有；网关那边由 apply-overlay.sh backend 写。
#       · JDY2_BILLING_INTERNAL_TOKEN 各服务 → billing（X-Billing-Internal-Token）。上游服务由 apply-overlay.sh backend 写；
#         自研服务（ai / page / docgen / survey / weboffice）由本脚本第 6 节写进它们的 .env（它们的 .env.example 里有 BILLING_ 键才写）。
#       · JDY2_BILLING_PARTNER_TOKEN  partner-service → billing 专用口令（X1 复核修复 R1 P1-4）。伙伴资金 / 权益接口（罚款、类型化钱包、
#         赠送、沙箱登记、代付、伙伴订单等 H1–H10）只认这一把；公共口令 JDY2_BILLING_INTERNAL_TOKEN 被 12 个服务共用，任何一个被攻破
#         都不能再动伙伴的钱。24 也会生成并写进 partner 的 BILLING_INTERNAL_TOKEN（两个脚本谁先跑都行）。
#       · JDY2_BILLING_DB_PASS        本服务的库账号。
#     总开关 JDY2_BILLING_ENFORCE（默认 true）：false 时各计量项一律只记不拦（回退用）。改完重跑本脚本。
#     收款账户、微信支付、支付宝：在平台管理端「系统设置 → 上线准备」填写（加密存库，填好测试通过即对所有机器生效，不用重跑本脚本）。
#     jdy2.conf 的 JDY2_BILLING_BANK_* 仍认，只在页面上没填过时用。
#     跑完本脚本后要跑 apply-overlay.sh backend：网关 /api/v1/billing/* 的转发、功能开关中间件、上游各服务的计量接入都在 overlay 里。
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-billing.conf、/etc/nginx/conf.d/jdy2-billing.conf、/etc/cron.d/jdy2-billing；不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=${1:-all}
[[ "$MODE" == all || "$MODE" == selftest ]] || die "用法：$0 [selftest]"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

BL_ROOT=$JDY2_ROOT/billing-service
BL_PORT=${JDY2_BILLING_PORT:-9225}
BL_DB=${DB_PREFIX}billing
BL_DB_USER=jdy2_billing
BL_NAME=billing
BL_TASKS=(settle lifecycle reconcile pay-timeout pay-sync commission-run commission-statements)    # 契约 §1 的四个定时命令（billing:<名字>）+ 推广佣金两个（billing:commission run|statements）
guard_path "$BL_ROOT"; guard_db "$BL_DB"
[[ -f "$BL_ROOT/artisan" ]] || die "缺 $BL_ROOT（先 push-dir 或 sync-src.sh billing-service）"
[[ "$BL_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_BILLING_PORT 只能用 92xx，现在是 $BL_PORT"

# artisan 里有没有这个命令（A 包的命令还没写完时，相应步骤跳过而不是失败）
has_cmd() {   # has_cmd <app_root> <命令名>
  (cd "$1" && php artisan list --raw --no-interaction </dev/null 2>/dev/null) | awk '{print $1}' | grep -xF -- "$2" >/dev/null
}

# ---- 7. 健康 + 自检（selftest 模式只跑这一节；放在前面定义，整套跑完时最后调用）--------------------
# 内部口令走临时文件（600，/run 是 tmpfs），curl -H @文件 读，不上命令行。
selftest() {
  local rc=0 hdr code cid=${JDY2_PLATFORM_COMPANY_ID:-1} up
  [[ "$cid" =~ ^[0-9]+$ ]] || cid=1
  up=$(http_code "http://127.0.0.1:$BL_PORT/up")
  log "健康：/up=$up /health=$(http_code "http://127.0.0.1:$BL_PORT/health")"
  [[ "$up" == 200 ]] || { warn "/up 不是 200"; rc=1; }
  # 用平台企业问：平台企业不计费、直接放行，问一次不会给它开任何订阅（契约 D4）
  hdr=$(umask 077 && mktemp /run/jdy2-billing-hdr.XXXXXX) || return 1
  printf 'X-Billing-Internal-Token: %s\nX-Company-Id: %s\nX-User-Id: 0\nX-Service-Name: deploy-selftest\nAccept: application/json\n' "$JDY2_BILLING_INTERNAL_TOKEN" "$cid" > "$hdr"
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H @"$hdr" "http://127.0.0.1:$BL_PORT/api/v1/internal/billing/entitlements/$cid" || true)
  rm -f "$hdr"
  log "自检：带内部口令问平台企业（$cid）的权益（应为 200）：$code"
  [[ "$code" == 200 ]] || { warn "带口令的内部接口不是 200"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H "X-Company-Id: $cid" "http://127.0.0.1:$BL_PORT/api/v1/internal/billing/entitlements/$cid" || true)
  log "自检：不带内部口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带口令的内部接口不是 403"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H "X-Company-Id: $cid" -H 'X-User-Id: 1' -H 'X-Company-Role: super_admin' "http://127.0.0.1:$BL_PORT/api/v1/billing/overview" || true)
  log "自检：企业端接口不带网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带网关口令的企业端接口不是 403"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H 'X-Platform-Admin: 1' "http://127.0.0.1:$BL_PORT/api/v1/billing/admin/editions" || true)
  log "自检：平台端接口不带网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带网关口令的平台端接口不是 403"; rc=1; }
  log "对外端口上不应该有 $BL_PORT：$(ss -ltn 2>/dev/null | grep -E ":$BL_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
  if [[ -f /etc/cron.d/jdy2-billing ]]; then
    log "定时任务：$(grep -cE '^[^#].* (billing-task|billing-stock-report)\.sh' /etc/cron.d/jdy2-billing) 条；cron 服务=$(cron_service || echo 未运行)"
  else
    warn "没有 /etc/cron.d/jdy2-billing（结算、到期、对账都不会跑）"; rc=1
  fi
  return $rc
}
if [[ "$MODE" == selftest ]]; then
  [[ -n "${JDY2_BILLING_INTERNAL_TOKEN:-}" ]] || die "jdy2.conf 里没有 JDY2_BILLING_INTERNAL_TOKEN（先整套跑一遍）"
  if selftest; then echo JDY2_23_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi

# ---- 0. jdy2.conf：端口、口令、数据库账号的口令（都只生成一次，不打印）、总开关 ----------------
grep -qE '^JDY2_BILLING_PORT=' "$JDY2_CONF" || printf 'JDY2_BILLING_PORT=%s\n' "$BL_PORT" >> "$JDY2_CONF"
# 两把口令分开：服务 → billing 的那把落在七八个服务的 .env 里，任何一处泄露都不该能冒充网关（冒充网关就能自称超管、平台管理员）
ensure_conf_secret JDY2_BILLING_INTERNAL_TOKEN 32
ensure_conf_secret JDY2_BILLING_GATEWAY_TOKEN 32
ensure_conf_secret JDY2_BILLING_PARTNER_TOKEN 32
ensure_conf_secret JDY2_BILLING_DB_PASS 24
ensure_conf_default JDY2_BILLING_ENFORCE true
chmod 600 "$JDY2_CONF"
load_conf
case "$JDY2_BILLING_ENFORCE" in true|false) ;; *) die "JDY2_BILLING_ENFORCE 只能是 true 或 false" ;; esac
case "${JDY2_BILLING_UPGRADE_QUOTA_MODE:-full}" in full|prorated) ;; *) die "JDY2_BILLING_UPGRADE_QUOTA_MODE 只能是 full 或 prorated" ;; esac
case "${JDY2_BILLING_GRACE_NEW_MODE:-from_now}" in from_now|from_expiry) ;; *) die "JDY2_BILLING_GRACE_NEW_MODE 只能是 from_now 或 from_expiry" ;; esac
[[ "$JDY2_BILLING_INTERNAL_TOKEN" != "$JDY2_BILLING_GATEWAY_TOKEN" ]] || die "JDY2_BILLING_INTERNAL_TOKEN 和 JDY2_BILLING_GATEWAY_TOKEN 不能相同"
# partner 专用口令必须和公共口令 / 网关口令都不同，否则「按调用方分口令」等于没分
[[ "$JDY2_BILLING_PARTNER_TOKEN" != "$JDY2_BILLING_INTERNAL_TOKEN" && "$JDY2_BILLING_PARTNER_TOKEN" != "$JDY2_BILLING_GATEWAY_TOKEN" ]] \
  || die "JDY2_BILLING_PARTNER_TOKEN 不能和 JDY2_BILLING_INTERNAL_TOKEN / JDY2_BILLING_GATEWAY_TOKEN 相同"

# ---- 1. 数据库 + 单独的账号 -----------------------------------------------------------
# 账号只对 jdy2_billing 有权限：钱包和订单在这个库里，别的服务的代码出了漏洞也碰不到它；它也碰不到平台别的库。
# 口令是十六进制串，SQL 经标准输入交给 mysql。
mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$BL_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$BL_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_BILLING_DB_PASS';
CREATE USER IF NOT EXISTS '$BL_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_BILLING_DB_PASS';
ALTER USER '$BL_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_BILLING_DB_PASS';
ALTER USER '$BL_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_BILLING_DB_PASS';
GRANT ALL ON \`$BL_DB\`.* TO '$BL_DB_USER'@'localhost';
GRANT ALL ON \`$BL_DB\`.* TO '$BL_DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
# jdy2-multihost: 多机时给内网来源补同样的账号和授权（单机什么都不做）
db_grant_extra_hosts "$BL_DB_USER" "$JDY2_BILLING_DB_PASS" "GRANT ALL ON \`$BL_DB\`.* TO '$BL_DB_USER'@'@HOST@'" || die "给内网来源建 $BL_DB_USER 账号失败"
others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$BL_DB_USER''@%' AND table_schema <> '$BL_DB'" || echo '?')
globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee LIKE '''$BL_DB_USER''@%' AND privilege_type <> 'USAGE'" || echo '?')
[[ "$others" == 0 && "$globals" == 0 ]] || die "账号 $BL_DB_USER 在别的库上有权限（库级 $others 项、全局 $globals 项），先查清楚"
log "库 $BL_DB、账号 $BL_DB_USER 就绪（账号只对这一个库有权限）"

# ---- 2. .env ----------------------------------------------------------------------
f="$BL_ROOT/.env"
if [[ ! -f "$f" ]]; then
  if [[ -f "$BL_ROOT/.env.example" ]]; then cp "$BL_ROOT/.env.example" "$f"; else warn "没有 .env.example，从空文件开始"; : > "$f"; fi
fi
chmod 640 "$f"; chown root:$RUN_GROUP "$f"     # 先收紧再写口令
port_of() { local line; for line in "${APPS[@]}"; do set -- $line; [[ "$1" == "$name" ]] && echo "$2"; done; true; }
name=company; company_port=$(port_of); name=rules; rules_port=$(port_of); name=users; users_port=$(port_of)
# .env 的值里有空格、# 或引号时（开户行名称这一类）要加双引号，否则 Laravel 读出来会被截断
env_quote() {   # env_quote <值>：需要时加双引号并转义
  local v="$1" re='[[:space:]#"'"'"'\\$]'
  if [[ "$v" =~ $re ]]; then v=${v//\\/\\\\}; v=${v//\"/\\\"}; v=${v//\$/\\\$}; printf '"%s"' "$v"; else printf '%s' "$v"; fi
}
set_env "$f" APP_NAME jdy2-billing
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$BL_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST "$(db_host)"
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$BL_DB"
set_env "$f" DB_USERNAME "$BL_DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_BILLING_DB_PASS"
set_env "$f" CACHE_STORE file
cache_env "$f" billing   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
set_env "$f" SESSION_DRIVER array
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" BILLING_GATEWAY_TOKEN "$JDY2_BILLING_GATEWAY_TOKEN"
set_env "$f" BILLING_INTERNAL_TOKEN "$JDY2_BILLING_INTERNAL_TOKEN"
# X3 / 契约 23 E4：customer-stats 独立统计口令（只有 custops 与各源服务持有，网关不持有；apply-overlay.sh 也会写）
ensure_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32
set_env "$f" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
# jdy2-admin: FD5（Y2）：custops 客户运维内部接口的专用口令（X-Custops-Ops-Token；32 / apply-overlay.sh 也会生成，幂等，同一把；网关不持有）
ensure_conf_secret JDY2_CUSTOPS_OPS_TOKEN 32
set_env "$f" JDY2_CUSTOPS_OPS_TOKEN "$JDY2_CUSTOPS_OPS_TOKEN"
set_env "$f" BILLING_PARTNER_CALLER_TOKEN "$JDY2_BILLING_PARTNER_TOKEN"
# 和 24 写给 partner-service 的 PARTNER_SYSTEM_OPERATOR_ID 同一个值：改了要两个脚本都重跑
set_env "$f" BILLING_PARTNER_SYSTEM_OPERATOR_ID "${JDY2_PARTNER_SYSTEM_OPERATOR_ID:-1}"
set_env "$f" BILLING_ENFORCE "$JDY2_BILLING_ENFORCE"
# S13-3 / S13-6 定价口径：默认保持原做法，见 jdy2.conf.example
set_env "$f" BILLING_UPGRADE_QUOTA_MODE "${JDY2_BILLING_UPGRADE_QUOTA_MODE:-full}"
set_env "$f" BILLING_GRACE_NEW_MODE "${JDY2_BILLING_GRACE_NEW_MODE:-from_now}"
# 订阅变化后写回上游（契约 §6）：company-service 改 companies.plan_id，rules-service 建 / 改同 code 的 plan
set_env "$f" COMPANY_SERVICE_URL "$(svc_url company "${company_port:-9207}")"
set_env "$f" RULES_SERVICE_URL "$(svc_url rules "${rules_port:-9204}")"
set_env "$f" USERS_SERVICE_URL "$(svc_url users "${users_port:-9206}")"
set_env "$f" PLATFORM_COMPANY_ID "${JDY2_PLATFORM_COMPANY_ID:-1}"
# 平台服务之间的公共内部口令：这里只读不生成（由 03-backend.sh / 08-ai-service.sh 生成，另生成一把会和别的服务对不上）
if [[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]]; then
  set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
else
  warn "jdy2.conf 里没有 JDY2_INTERNAL_SERVICE_TOKEN：写回上游时不带公共内部口令（对方打开强制开关之前不影响）"
fi
# 上线准备（product/32 C1）：在线付款的通知网址；切换收款资料时逐台核对的应用机地址（单机不写 = 只查自己）
set_env "$f" BILLING_PUBLIC_BASE_URL "$PUBLIC_BASE"
bl_peers=""
if ! is_single_host; then for h in $(app_hosts); do bl_peers="${bl_peers:+$bl_peers,}http://$h:$BL_PORT"; done; fi
set_env "$f" BILLING_LAUNCH_PEERS "$bl_peers"
[[ "$PUBLIC_BASE" == https://* ]] || warn "对外网址不是 https：微信支付、支付宝的付款通知要求 https 网址，上线准备页里测试可能不通过"
[[ -z "$(compgen -v JDY2_WECHAT_PAY_ || true)$(compgen -v JDY2_ALIPAY_ || true)" ]] || warn "jdy2.conf 里的 JDY2_WECHAT_PAY_* / JDY2_ALIPAY_* 已经不用了：请在平台管理端「系统设置 → 上线准备」填写（密钥加密存库），然后把这几行从 jdy2.conf 删掉"
# 对公收款账户：jdy2.conf 里有值的才写（键名去掉 JDY2_ 前缀）；在「上线准备」页填过以后以页面为准。
n_pass=0
for k in $(compgen -v JDY2_BILLING_BANK_ || true); do
  [[ "$k" =~ ^JDY2_[A-Z0-9_]+$ && -n "${!k}" ]] || continue
  set_env "$f" "${k#JDY2_}" "$(env_quote "${!k}")"; n_pass=$((n_pass+1))
done
log ".env 已写（对公收款账户 $n_pass 项；只报个数不打印值）"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate / seed / 存量迁移 -----------------------------------
mkdir -p "$BL_ROOT/storage/logs" "$BL_ROOT/storage/app/private" "$BL_ROOT/storage/framework/"{cache/data,sessions,views} "$BL_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$BL_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$BL_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$BL_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
chown -R $RUN_USER:$RUN_GROUP "$BL_ROOT/storage" "$BL_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$BL_ROOT/storage" "$BL_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$BL_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$BL_ROOT" optimize:clear >/dev/null
artisan "$BL_ROOT" migrate --force > "$JDY2_LOG/migrate-billing.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-billing.log"; die "billing migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-billing.log" || true) 个已执行"
# 种子（计量项目录、版本、价格、资源包）：每次部署都跑，靠 A 包的 seeder 只补缺、不覆盖平台改过的价格和配额
artisan "$BL_ROOT" db:seed --force > "$JDY2_LOG/seed-billing.log" 2>&1 || { tail -20 "$JDY2_LOG/seed-billing.log"; die "billing db:seed 失败"; }
log "db:seed 完成（日志 $JDY2_LOG/seed-billing.log）"
# 先在 rules-service 建好和各版本同 code 的 plan，存量迁移写回 companies.plan_id 时才有得指（契约 §6）
if has_cmd "$BL_ROOT" billing:sync-upstream-plans; then
  artisan "$BL_ROOT" billing:sync-upstream-plans --strict > "$JDY2_LOG/billing-sync-upstream-plans.log" 2>&1 \
    || { tail -20 "$JDY2_LOG/billing-sync-upstream-plans.log"; die "billing:sync-upstream-plans 失败（rules-service 没起来？）；修好后重跑本脚本（幂等）"; }
  log "billing:sync-upstream-plans 完成：$(tail -1 "$JDY2_LOG/billing-sync-upstream-plans.log")"
else
  warn "没有 billing:sync-upstream-plans 命令，跳过（上游 rules-service 里不会有各版本的 plan）"
fi
# 存量企业：UNLIMITED → INTERNAL、平台企业免计费（契约 D4）。必须在种子之后（要有 INTERNAL 版本）。
# JDY2_BILLING_MIGRATE_EXISTING=0 可以跳过（比如要先在测试机上看结果）。命令本身要幂等：已迁过的企业不再动。
if [[ "${JDY2_BILLING_MIGRATE_EXISTING:-1}" == 0 ]]; then
  warn "jdy2.conf 的 JDY2_BILLING_MIGRATE_EXISTING=0：本次不跑存量企业迁移"
elif has_cmd "$BL_ROOT" billing:migrate-existing; then
  artisan "$BL_ROOT" billing:migrate-existing > "$JDY2_LOG/billing-migrate-existing.log" 2>&1 \
    || { tail -20 "$JDY2_LOG/billing-migrate-existing.log"; die "billing:migrate-existing 失败；修好后重跑本脚本（幂等）"; }
  log "billing:migrate-existing 完成：$(tail -1 "$JDY2_LOG/billing-migrate-existing.log")"
else
  warn "没有 billing:migrate-existing 命令，跳过（存量 UNLIMITED 企业没有迁到 INTERNAL，enforce 打开时会被当成免费版拦）"
fi
# 配置缓存：.env 改了要重跑本脚本才生效（这正是想要的：口令、开关都以 jdy2.conf 为准）
artisan "$BL_ROOT" config:cache >/dev/null || die "config:cache 失败"
chown -R $RUN_USER:$RUN_GROUP "$BL_ROOT/storage" "$BL_ROOT/bootstrap/cache"
fix_runtime_perms "$BL_ROOT"    # bootstrap/cache/config.php 里有库口令和两把口令：属组 nginx、去掉 other 位
# 代码目录不让运行用户写（storage、bootstrap/cache 除外）
chown -R root:root "$BL_ROOT/app" "$BL_ROOT/config" "$BL_ROOT/routes" "$BL_ROOT/database" "$BL_ROOT/public" "$BL_ROOT/bootstrap/app.php" "$BL_ROOT/bootstrap/providers.php" 2>/dev/null || true
chmod -R go-w "$BL_ROOT/app" "$BL_ROOT/config" "$BL_ROOT/routes" "$BL_ROOT/database" "$BL_ROOT/public" 2>/dev/null || true

# ---- 4. php-fpm 池 + nginx 站点（只听 127.0.0.1）-------------------------------------
# 写法照 21：改之前先存一份，php-fpm -t / nginx -t 不过或者中途退出，都原样放回去（复核 R4 S-4）。
CONF_SNAP=$(mktemp -d /tmp/jdy2-23-snap.XXXXXX)
CONF_FILES=("/etc/php-fpm.d/jdy2-$BL_NAME.conf" "/etc/nginx/conf.d/jdy2-$BL_NAME.conf")
for _cf in "${CONF_FILES[@]}"; do [[ -f "$_cf" ]] && cp -a "$_cf" "$CONF_SNAP/$(basename "$(dirname "$_cf")")-$(basename "$_cf")"; done
CONF_DONE=0; FPM_RELOADED=0
conf_restore_on_exit() {
  local rc=$? cf bak
  (( CONF_DONE )) && return 0
  trap - EXIT
  warn "23 没有走完配置这一步（退出码 $rc）：还原本服务的 php-fpm 池文件和 nginx 站点文件"
  for cf in "${CONF_FILES[@]}"; do
    bak="$CONF_SNAP/$(basename "$(dirname "$cf")")-$(basename "$cf")"
    if [[ -f "$bak" ]]; then cp -a "$bak" "$cf"; else rm -f "$cf"; fi
  done
  if (( FPM_RELOADED )) && php-fpm -t >/dev/null 2>&1; then systemctl reload php-fpm || true; warn "php-fpm 已按还原后的配置 reload"; fi
  warn "快照留在 $CONF_SNAP 备查"
  exit "$rc"
}
trap conf_restore_on_exit EXIT

# 每个服务的每次计量都要问它（权益快照各服务缓存 60 秒，但 reserve / commit 不缓存），进程数给到 16
pool="/etc/php-fpm.d/jdy2-$BL_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$BL_NAME  （第二套实例的计费微服务，/opt/jdy2/billing-service）
; 由 /opt/jdy2/bin/23-billing-service.sh 生成，别手改。
[jdy2-$BL_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$BL_NAME.sock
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
slowlog = /var/log/php-fpm/jdy2-$BL_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$BL_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 60
php_admin_value[post_max_size] = 2M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm; FPM_RELOADED=1
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$BL_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$BL_NAME.sock ]] || die "池 jdy2-$BL_NAME socket 没起来"

sec_php_inc=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then
  sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
else
  warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先按新版跑 04-fpm-nginx.sh，再重跑本脚本），本次站点配置未带上传目录防护"
fi
site="/etc/nginx/conf.d/jdy2-$BL_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$BL_NAME → php-fpm 池 jdy2-$BL_NAME（第二套实例的计费微服务，仅本机可达）
# 企业端、平台端、支付回调只由网关 8081 转发（带网关口令）；内部接口由各服务直连（带内部口令）。没有公开入口。
# 由 /opt/jdy2/bin/23-billing-service.sh 生成，别手改。
upstream jdy2_${BL_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$BL_NAME.sock;
}
server {
$(jdy2_listen "$BL_PORT")
    server_name _;
    root $BL_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$BL_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$BL_NAME.error.log warn;
    client_max_body_size 2m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${BL_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${BL_NAME}_fpm; }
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
        fastcgi_pass jdy2_${BL_NAME}_fpm;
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
CONF_DONE=1; trap - EXIT     # 两边都校验通过并 reload 了，之后的步骤失败不再还原配置
rm -rf "$CONF_SNAP"

# ---- 5. 定时任务（契约 §1，北京时间）--------------------------------------------------
# 每个命令一把 flock 锁：上一轮没跑完（比如对账很慢）下一轮直接跳过，不会两个结算同时扣同一个钱包。
# timeout 兜底：卡死的进程不会永远占着锁。
runner="$JDY2_BIN/billing-task.sh"; guard_path "$runner"
cat > "$runner" <<EOF
#!/usr/bin/env bash
# jdy2 计费定时任务。由 /etc/cron.d/jdy2-billing 拉起；参数是任务名（只认下面六个），每个任务一把 flock 锁。
# 由 23-billing-service.sh 生成，别手改。
t="\${1:-}"
case "\$t" in
  settle|pay-timeout|pay-sync) lim=600 ;;     # 每分钟 / 每 5 分钟 / 每 2 分钟：按量结算、关超时支付单、在线付款补查和原路退款
  lifecycle|reconcile) lim=3600 ;;   # 每天：到期 / 宽限 / 回落免费、对账
  commission-run) lim=600 ;;         # 每 5 分钟：推广佣金计提 / 冷静期满转可结算
  commission-statements) lim=3600 ;; # 每月 1 号：出上月佣金账单
  *) echo "billing-task.sh：不认识的任务 \$t" >&2; exit 2 ;;
esac
case "\$t" in
  commission-*) cmd=(billing:commission "\${t#commission-}") ;;
  *) cmd=("billing:\$t") ;;
esac
# 锁文件由 23 预先建好（$JDY2_ROOT/run 归 root，运行用户建不了新文件）；拿不到锁 = 上一轮还在跑，安静退出，日志里不留东西
exec 9>>$JDY2_ROOT/run/billing-\$t.lock || exit 1
flock -n 9 || exit 0
echo "===== \$(date '+%F %T') billing:\$t" >> $JDY2_LOG/billing-cron.log
exec timeout -k 30 "\$lim" /usr/bin/php -d memory_limit=256M $BL_ROOT/artisan "\${cmd[@]}" --no-interaction \\
  >> $JDY2_LOG/billing-cron.log 2>&1 </dev/null
EOF
chown root:root "$runner"; chmod 755 "$runner"
for t in "${BL_TASKS[@]}"; do
  ensure_run_lock "billing-$t.lock"
  c="billing:$t"; [[ $t == commission-* ]] && c="billing:commission"
  has_cmd "$BL_ROOT" "$c" || warn "billing-service 里还没有 $c 命令：定时任务照装，跑起来会在 $JDY2_LOG/billing-cron.log 里报找不到命令"
done
touch "$JDY2_LOG/billing-cron.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/billing-cron.log"

# 各服务的计费辅助命令（命令名来自 B / C 包交接单 product/billing-handoff/B.md、C.md）：
#   stock：每晚存量上报（存储 MB、记录数 → POST /stock-report，契约 §5.2）
#   flush：补交 billing 不可用期间放行、记在本地待补账表里的用量
# 运行时逐个看：服务目录在、并且 php artisan list 里真有这个命令，才跑；没有的跳过（只在日志里记一行）。
write_svc_runner() {  # $1=脚本路径 $2=锁名 $3=标题 其余="服务目录  命令"
  local path=$1 lock=$2 title=$3; shift 3
  guard_path "$path"
  {
    echo '#!/usr/bin/env bash'
    echo "# jdy2：$title。由 /etc/cron.d/jdy2-billing 拉起（root 跑，逐个以 $RUN_USER 身份调各服务的命令）。"
    echo '# 由 23-billing-service.sh 生成，别手改；清单改 23 脚本第 5 节。'
    echo "exec 7>/run/$lock.lock; flock -n 7 || exit 0"
    echo 'CMDS=('
    local l; for l in "$@"; do printf '  "%s"\n' "$l"; done
    echo ')'
    echo "echo \"===== \$(date '+%F %T') $title\""
    cat <<EOS
for line in "\${CMDS[@]}"; do
  read -r dir cmd <<<"\$line"
  [[ -f "\$dir/artisan" ]] || { echo "跳过（没有服务）：\$dir"; continue; }
  if ! (cd "\$dir" && runuser -u $RUN_USER -- /usr/bin/php artisan list --raw --no-interaction </dev/null 2>/dev/null) | awk '{print \$1}' | grep -xF -- "\$cmd" >/dev/null; then
    echo "跳过（没有命令 \$cmd）：\$dir"; continue
  fi
  echo "--- \$dir \$cmd"
  (cd "\$dir" && timeout -k 30 3600 runuser -u $RUN_USER -- /usr/bin/php artisan "\$cmd" --no-interaction </dev/null) || echo "失败：\$dir \$cmd"
done
EOS
  } > "$path"
  chown root:root "$path"; chmod 755 "$path"
}
stock="$JDY2_BIN/billing-stock-report.sh"
write_svc_runner "$stock" jdy2-billing-stock-report "各服务向计费服务上报存量" \
  "$JDY2_ROOT/page-service billing:stock-report" \
  "$JDY2_ROOT/survey-service billing:stock-report" \
  "$JDY2_ROOT/weboffice-service billing:stock-report" \
  "$JDY2_BE/services/oss-service jdy2:billing-stock-report" \
  "$JDY2_BE/services/forms-service jdy2:billing-stock-report"
touch "$JDY2_LOG/billing-stock-report.log"
flush="$JDY2_BIN/billing-flush.sh"
write_svc_runner "$flush" jdy2-billing-flush "各服务补交待补账的用量" \
  "$JDY2_ROOT/ai-service billing:flush-pending" \
  "$JDY2_ROOT/page-service billing:flush-pending" \
  "$JDY2_ROOT/docgen-service billing:flush-pending" \
  "$JDY2_ROOT/survey-service billing:flush-pending" \
  "$JDY2_ROOT/weboffice-service billing:flush-pending" \
  "$JDY2_BE/services/company-service jdy2:billing-flush" \
  "$JDY2_BE/services/forms-service jdy2:billing-flush" \
  "$JDY2_BE/services/oss-service jdy2:billing-flush" \
  "$JDY2_BE/services/datafactory-service jdy2:billing-flush" \
  "$JDY2_BE/services/users-service jdy2:billing-flush"
touch "$JDY2_LOG/billing-flush.log"

cron="/etc/cron.d/jdy2-billing"; guard_path "$cron"
{
  echo "# jdy2（5174）计费定时任务。由 /opt/jdy2/bin/23-billing-service.sh 生成，别手改。时间都是北京时间。"
  echo "SHELL=/bin/bash"
  echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
  echo "CRON_TZ=Asia/Shanghai"
  echo "# 按量结算、释放过期预留：每分钟"
  echo "* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh billing-settle -- $runner settle"
  echo "# 关超时支付单：每 5 分钟"
  echo "*/5 * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh billing-pay-timeout -- $runner pay-timeout"
  echo "# 在线付款补查（通知丢了也能入账）、原路退款推进：每 2 分钟（product/32 C1；没开微信 / 支付宝时什么都不做）"
  echo "*/2 * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh billing-pay-sync -- $runner pay-sync"
  echo "# 到期、宽限、回落免费、到期提醒：每天 0:10"
  echo "10 0 * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh billing-lifecycle -- $runner lifecycle"
  echo "# 各服务上报存量：每天 1:00（在对账之前）"
  echo "0 1 * * * root $JDY2_BIN/jdy2-cronwrap.sh billing-stock-report -- $stock >> $JDY2_LOG/billing-stock-report.log 2>&1"
  echo "# 补交 billing 不可用期间放行的用量：每 5 分钟"
  echo "*/5 * * * * root $JDY2_BIN/jdy2-cronwrap.sh billing-flush -- $flush >> $JDY2_LOG/billing-flush.log 2>&1"
  echo "# 对账：每天 1:30"
  echo "30 1 * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh billing-reconcile -- $runner reconcile"
  echo "# 推广佣金计提、冷静期满转可结算：每 5 分钟"
  echo "*/5 * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh billing-commission-run -- $runner commission-run"
  echo "# 推广佣金月度账单（上月）：每月 1 号 3:00"
  echo "0 3 1 * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh billing-commission-statements -- $runner commission-statements"
} | cron_filter > "$cron"
chmod 644 "$cron"
ensure_cron_running || true
log "定时任务：$cron（$(grep -cE '^[^#A-Z]' "$cron") 条）"

# ---- 6. 自研服务的 .env：billing 的地址和内部口令 ------------------------------------------
# 上游服务（company / forms / oss / datafactory / users）和网关由 apply-overlay.sh backend 写；
# 自研服务没有统一的叠加脚本，各自的安装脚本也还不认识 billing，所以在这里写：
# 只写它的 .env.example 里出现的 BILLING_ 键；写完跑一次 migrate（B 包加了待补账表等）。
for s in ai-service page-service docgen-service survey-service weboffice-service; do
  sroot="$JDY2_ROOT/$s"; se="$sroot/.env"
  [[ -f "$se" && -f "$sroot/.env.example" ]] || continue
  # jdy2-multihost: 只在别的机器上跑的服务（page / docgen 在任务机）这台只有代码和 .env、没装依赖，跳过
  [[ -f "$sroot/vendor/autoload.php" ]] || { log "  $s：本机没装依赖（在别的机器上跑），跳过"; continue; }
  keys=$(grep -oE '^BILLING_[A-Z0-9_]+=' "$sroot/.env.example" | tr -d '=' | sort -u || true)
  [[ -n "$keys" ]] || continue
  wrote=""; skipped=""
  for k in $keys; do
    case "$k" in
      BILLING_SERVICE_URL|BILLING_URL|BILLING_BASE_URL) set_env "$se" "$k" "$(svc_url billing "$BL_PORT")"; wrote="$wrote $k" ;;
      BILLING_INTERNAL_TOKEN) set_env "$se" "$k" "$JDY2_BILLING_INTERNAL_TOKEN"; wrote="$wrote $k" ;;
      BILLING_ENABLED) set_env "$se" "$k" "${JDY2_BILLING_SERVICES_ENABLED:-true}"; wrote="$wrote $k" ;;
      *) skipped="$skipped $k" ;;
    esac
  done
  chmod 640 "$se"; chown root:$RUN_GROUP "$se"
  artisan "$sroot" migrate --force >/dev/null || die "  $s migrate 失败"
  # 配置缓存过的要重新缓存，否则新键不生效；队列 worker 要请退一次（下一分钟 cron 拉起新的，读新 .env）
  [[ -f "$sroot/bootstrap/cache/config.php" ]] && { artisan "$sroot" config:cache >/dev/null || warn "  $s config:cache 失败"; fix_runtime_perms "$sroot"; }
  [[ "$s" == ai-service ]] && runuser -u $RUN_USER -- /usr/bin/php "$sroot/artisan" queue:restart --no-interaction </dev/null >/dev/null 2>&1 || true
  log "  $s/.env：已写$wrote${skipped:+；没认出来、没写：$skipped}"
done

# ---- 7. 健康 + 自检 ------------------------------------------------------------------
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
if selftest; then
  log "下一步：bash $JDY2_BIN/apply-overlay.sh backend（网关转发 + 功能开关 + 上游各服务的计量接入和口令），再 bash $JDY2_BIN/05-frontend.sh"
  echo JDY2_23_DONE
else
  die "装好了，但自检没过（见上）。看 $BL_ROOT/storage/logs、/var/log/nginx/jdy2-$BL_NAME.error.log；修好后 bash $0 selftest"
fi
