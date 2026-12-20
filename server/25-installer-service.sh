#!/usr/bin/env bash
# 25：安装器微服务 installer-service（本期只做沙箱需要的 4 种任务：sandbox_clone / delegation_snapshot / delegation_publish /
#     delegation_rollback；市场以后复用。契约见 product/13 §1、§7，设计 product/partner-design/P5）
#     —— /opt/jdy2/installer-service、库 jdy2_installer（账号 jdy2_installer，只对本库）、
#        租户库账号 jdy2_installer_rw（对 jdy2_company_% 只有 SELECT；**沙箱企业**的租户库由授权助手按需加写权限）、
#        池 jdy2-installer、127.0.0.1:9227、定时任务 /etc/cron.d/jdy2-installer（每分钟 installer:work，单 worker、文件锁）。幂等，可反复跑。
#     用法：bash 25-installer-service.sh            整套
#           bash 25-installer-service.sh selftest   只做第 8 节的健康检查和自检（不改任何东西）
#     前置：代码已同步（sync-src.sh installer-service；它依赖的共享包 packages/jdy-tenant-kit 由 sync-src.sh packages 同步到 /opt/jdy2/packages）。
#     口令（jdy2.conf，只生成一次，不打印）：JDY2_INSTALLER_INTERNAL_TOKEN（partner → installer，24 也会生成，同一把）、
#           JDY2_INSTALLER_UNDO_TOKEN（XB2：installer → company / forms / print 沙箱撤销口专用）、JDY2_INSTALLER_DB_PASS、JDY2_INSTALLER_RW_DB_PASS。
#
#     沙箱租户库授权（最小权限的设计，见 I 包交接单第 4 节）：
#       /opt/jdy2/bin/jdy2-sandbox-grant {grant|revoke} <company_id>   root 所有、755；本脚本生成。
#         · 只接受十进制正整数；grant 前查企业中心库 jdy2_sandbox_companies（G 包 company-service overlay 建的表）里
#           这家企业是未销毁的沙箱，且租户库 jdy2_company_<id> 存在，才对 jdy2_installer_rw 授该库的读写（不含 GRANT OPTION）；
#         · revoke 不查沙箱标记（销毁之后也要能收回）；每次操作记 /opt/jdy2/logs/sandbox-grant.log。
#       /etc/sudoers.d/jdy2-installer：只允许运行用户（$RUN_USER）免密以 root 跑上面这一个命令的这两种写法，visudo -c 校验过才落地。
#       installer 里这样调：sudo -n /opt/jdy2/bin/jdy2-sandbox-grant grant 123（.env 的 SANDBOX_GRANT_COMMAND）。
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-installer.conf、/etc/nginx/conf.d/jdy2-installer.conf、/etc/cron.d/jdy2-installer、
#     /etc/sudoers.d/jdy2-installer；不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=${1:-all}
[[ "$MODE" == all || "$MODE" == selftest ]] || die "用法：$0 [selftest]"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

IN_ROOT=$JDY2_ROOT/installer-service
IN_PORT=${JDY2_INSTALLER_PORT:-9227}
IN_DB=${DB_PREFIX}installer
IN_DB_USER=jdy2_installer
IN_RW_USER=jdy2_installer_rw
IN_NAME=installer
CENTER_DB=${DB_PREFIX}newcube_company
GRANT_BIN=$JDY2_BIN/jdy2-sandbox-grant
SUDOERS=/etc/sudoers.d/jdy2-installer
guard_path "$IN_ROOT"; guard_db "$IN_DB"; guard_db "$CENTER_DB"
[[ -f "$IN_ROOT/artisan" ]] || die "缺 $IN_ROOT（先 sync-src.sh installer-service）"
[[ "$IN_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_INSTALLER_PORT 只能用 92xx，现在是 $IN_PORT"
TENANT_LIKE="$(printf '%s' "$TENANT_PREFIX" | sed 's/_/\\_/g')%"

has_cmd() {   # has_cmd <app_root> <命令名>
  (cd "$1" && php artisan list --raw --no-interaction </dev/null 2>/dev/null) | awk '{print $1}' | grep -xF -- "$2" >/dev/null
}

# ---- 8. 健康 + 自检 -----------------------------------------------------------------------------
selftest() {
  local rc=0 code up hdr
  up=$(http_code "http://127.0.0.1:$IN_PORT/up")
  log "健康：/up=$up"
  [[ "$up" == 200 ]] || { warn "/up 不是 200"; rc=1; }
  hdr=$(umask 077 && mktemp /run/jdy2-installer-hdr.XXXXXX) || return 1
  printf 'X-Installer-Internal-Token: %s\nAccept: application/json\n' "$JDY2_INSTALLER_INTERNAL_TOKEN" > "$hdr"
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H @"$hdr" "http://127.0.0.1:$IN_PORT/api/v1/internal/installer/tasks/0" || true)
  rm -f "$hdr"
  log "自检：带内部口令查一个不存在的任务（应为 404）：$code"
  [[ "$code" == 404 ]] || { warn "带口令的内部接口不是 404（口令对不上？）"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' "http://127.0.0.1:$IN_PORT/api/v1/internal/installer/tasks/0" || true)
  log "自检：不带口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带口令的内部接口不是 403"; rc=1; }
  log "对外端口上不应该有 $IN_PORT：$(ss -ltn 2>/dev/null | grep -E ":$IN_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
  # 授权助手：参数不合法必须拒绝；以运行用户身份经 sudo 能调到（-n：要密码就失败，不会卡住）
  if [[ -x "$GRANT_BIN" ]]; then
    if "$GRANT_BIN" grant 'abc' >/dev/null 2>&1 || "$GRANT_BIN" grant '1;DROP' >/dev/null 2>&1 || "$GRANT_BIN" grant 0 >/dev/null 2>&1; then
      warn "授权助手接受了不合法的企业号"; rc=1
    else
      log "自检：授权助手拒绝不合法参数，OK"
    fi
    code=$(runuser -u "$RUN_USER" -- sudo -n "$GRANT_BIN" check 2>/dev/null || true)
    log "自检：$RUN_USER 经 sudo 调授权助手（应为 OK）：${code:-失败}"
    [[ "$code" == OK ]] || { warn "运行用户调不到授权助手（看 $SUDOERS）"; rc=1; }
  else
    warn "没有 $GRANT_BIN"; rc=1
  fi
  if [[ -f /etc/cron.d/jdy2-installer ]]; then
    log "定时任务：已装；cron 服务=$(cron_service || echo 未运行)"
  else
    warn "没有 /etc/cron.d/jdy2-installer（沙箱任务不会执行）"; rc=1
  fi
  return $rc
}
if [[ "$MODE" == selftest ]]; then
  [[ -n "${JDY2_INSTALLER_INTERNAL_TOKEN:-}" ]] || die "jdy2.conf 里没有 JDY2_INSTALLER_INTERNAL_TOKEN（先整套跑一遍）"
  if selftest; then echo JDY2_25_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi

# ---- 0. jdy2.conf ---------------------------------------------------------------------------
grep -qE '^JDY2_INSTALLER_PORT=' "$JDY2_CONF" || printf 'JDY2_INSTALLER_PORT=%s\n' "$IN_PORT" >> "$JDY2_CONF"
ensure_conf_secret JDY2_INSTALLER_INTERNAL_TOKEN 32
# XB2（RB2 P1-2）：company / forms / print 沙箱撤销口专用口令（installer 是唯一调用方）；apply-overlay 写进三个服务并自检四方一致
ensure_conf_secret JDY2_INSTALLER_UNDO_TOKEN 32
ensure_conf_secret JDY2_INSTALLER_DB_PASS 24
ensure_conf_secret JDY2_INSTALLER_RW_DB_PASS 24
chmod 600 "$JDY2_CONF"
load_conf

# ---- 1. 数据库 + 两个账号 ----------------------------------------------------------------------
# jdy2_installer：只对 jdy2_installer（任务表、快照元数据）。
# jdy2_installer_rw：对全部租户库只有 SELECT（克隆时读客户生产库）；沙箱租户库的写权限由授权助手逐个加，这里不给。
mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$IN_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$IN_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_INSTALLER_DB_PASS';
CREATE USER IF NOT EXISTS '$IN_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_INSTALLER_DB_PASS';
ALTER USER '$IN_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_INSTALLER_DB_PASS';
ALTER USER '$IN_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_INSTALLER_DB_PASS';
GRANT ALL ON \`$IN_DB\`.* TO '$IN_DB_USER'@'localhost';
GRANT ALL ON \`$IN_DB\`.* TO '$IN_DB_USER'@'127.0.0.1';
CREATE USER IF NOT EXISTS '$IN_RW_USER'@'localhost' IDENTIFIED BY '$JDY2_INSTALLER_RW_DB_PASS';
CREATE USER IF NOT EXISTS '$IN_RW_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_INSTALLER_RW_DB_PASS';
ALTER USER '$IN_RW_USER'@'localhost' IDENTIFIED BY '$JDY2_INSTALLER_RW_DB_PASS';
ALTER USER '$IN_RW_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_INSTALLER_RW_DB_PASS';
GRANT SELECT ON \`$TENANT_LIKE\`.* TO '$IN_RW_USER'@'localhost';
GRANT SELECT ON \`$TENANT_LIKE\`.* TO '$IN_RW_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
# jdy2-multihost: 多机时给内网来源补同样的两个账号（单机什么都不做）
db_grant_extra_hosts "$IN_DB_USER" "$JDY2_INSTALLER_DB_PASS" "GRANT ALL ON \`$IN_DB\`.* TO '$IN_DB_USER'@'@HOST@'" || die "给内网来源建 $IN_DB_USER 账号失败"
db_grant_extra_hosts "$IN_RW_USER" "$JDY2_INSTALLER_RW_DB_PASS" "GRANT SELECT ON \`$TENANT_LIKE\`.* TO '$IN_RW_USER'@'@HOST@'" || die "给内网来源建 $IN_RW_USER 账号失败"
others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$IN_DB_USER''@%' AND table_schema <> '$IN_DB'" || echo '?')
globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee IN ('''$IN_DB_USER''@''localhost''','''$IN_DB_USER''@''127.0.0.1''','''$IN_RW_USER''@''localhost''','''$IN_RW_USER''@''127.0.0.1''') AND privilege_type <> 'USAGE'" || echo '?')
# rw 账号：通配的那一行只能是 SELECT；逐库授权的只能落在 jdy2\_company\_<数字> 上
rw_bad=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$IN_RW_USER''@%' AND ((table_schema = '$(printf '%s' "$TENANT_LIKE" | sed 's/\\/\\\\/g')' AND privilege_type <> 'SELECT') OR (table_schema <> '$(printf '%s' "$TENANT_LIKE" | sed 's/\\/\\\\/g')' AND table_schema NOT REGEXP '^jdy2\\\\\\\\_company\\\\\\\\_[0-9]+\$'))" || echo '?')
[[ "$others" == 0 && "$globals" == 0 && "$rw_bad" == 0 ]] || die "账号权限超出预期（$IN_DB_USER 别的库 $others 项、全局 $globals 项、$IN_RW_USER 异常 $rw_bad 项），先查清楚"
log "库 $IN_DB、账号 $IN_DB_USER、租户库账号 $IN_RW_USER（${TENANT_PREFIX}% 只读 + 沙箱逐库授权）就绪"

# ---- 2. 沙箱授权助手 + sudoers ----------------------------------------------------------------------
guard_path "$GRANT_BIN"
# jdy2-multihost: 授权助手逐库授权时用的来源名单，生成时写死进助手。单机 = 「localhost 127.0.0.1」，助手和原来逐字相同
GRANT_HOSTS=$(db_account_hosts | tr '\n' ' ' | sed 's/ *$//')
cat > "$GRANT_BIN" <<EOF
#!/usr/bin/env bash
# jdy2：沙箱企业租户库授权助手。由 /opt/jdy2/bin/25-installer-service.sh 生成，别手改。root 所有，经 sudo 由 $RUN_USER 调用。
#   jdy2-sandbox-grant grant  <company_id>   查 $CENTER_DB.jdy2_sandbox_companies 确认是未销毁的沙箱、租户库存在，再给 $IN_RW_USER 授该库读写
#   jdy2-sandbox-grant revoke <company_id>   收回该库的逐库授权（不查沙箱标记：销毁后也要能收回）
#   jdy2-sandbox-grant check                 自检用，打印 OK
# 安全：sudo 会清掉调用方的环境；参数只认十进制正整数（最多 10 位）；不接受多余参数；库名由这里拼，不来自调用方。
set -euo pipefail
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
LOG=$JDY2_LOG/sandbox-grant.log
CNF=$JDY2_MYSQL_ROOT_CNF
if [[ -f "\$CNF" ]]; then MY=(mysql "--defaults-extra-file=\$CNF"); else MY=(mysql -uroot); fi
say() { printf '%s %s uid=%s sudo_user=%s\n' "\$(date '+%F %T')" "\$*" "\$(id -u)" "\${SUDO_USER:-}" >> "\$LOG" 2>/dev/null || true; }
[[ \$# -ge 1 ]] || { echo "用法：jdy2-sandbox-grant {grant|revoke} <company_id> | check" >&2; exit 2; }
op=\$1
if [[ "\$op" == check && \$# -eq 1 ]]; then echo OK; exit 0; fi
[[ \$# -eq 2 ]] || { echo "参数个数不对" >&2; exit 2; }
id=\$2
[[ "\$id" =~ ^[1-9][0-9]{0,9}\$ ]] || { say "REJECT op=\$op id=(非法)"; echo "企业号必须是正整数" >&2; exit 2; }
db="${TENANT_PREFIX}\$id"
db_esc="\${db//_/\\\\_}"
case "\$op" in
  grant)
    n=\$("\${MY[@]}" -N -e "SELECT COUNT(*) FROM \\\`$CENTER_DB\\\`.jdy2_sandbox_companies WHERE company_id=\$id AND destroyed_at IS NULL" 2>/dev/null || echo ERR)
    [[ "\$n" =~ ^[1-9][0-9]*\$ ]] || { say "DENY grant \$id（不是未销毁的沙箱：\$n）"; echo "企业 \$id 不是未销毁的沙箱企业" >&2; exit 3; }
    e=\$("\${MY[@]}" -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='\$db'" 2>/dev/null || echo 0)
    [[ "\$e" == 1 ]] || { say "DENY grant \$id（租户库不存在）"; echo "租户库 \$db 不存在" >&2; exit 3; }
    for h in $GRANT_HOSTS; do
      "\${MY[@]}" -e "GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, CREATE TEMPORARY TABLES, LOCK TABLES, REFERENCES ON \\\`\$db_esc\\\`.* TO '$IN_RW_USER'@'\$h'"
    done
    say "GRANT \$id"; echo OK ;;
  revoke)
    for h in $GRANT_HOSTS; do
      "\${MY[@]}" -e "REVOKE ALL PRIVILEGES ON \\\`\$db_esc\\\`.* FROM '$IN_RW_USER'@'\$h'" 2>/dev/null || true
    done
    say "REVOKE \$id"; echo OK ;;
  *) echo "未知操作 \$op" >&2; exit 2 ;;
esac
EOF
chown root:root "$GRANT_BIN"; chmod 755 "$GRANT_BIN"
bash -n "$GRANT_BIN" || die "$GRANT_BIN 语法错误"
touch "$JDY2_LOG/sandbox-grant.log"; chown root:root "$JDY2_LOG/sandbox-grant.log"; chmod 640 "$JDY2_LOG/sandbox-grant.log"
command -v sudo >/dev/null 2>&1 || die "没有 sudo（dnf / apt install sudo）"
guard_path "$SUDOERS"
sud_tmp=$(mktemp /tmp/jdy2-sudoers.XXXXXX)
cat > "$sud_tmp" <<EOF
# jdy2：installer-service（以 $RUN_USER 运行）给沙箱企业的租户库开 / 收写权限。由 /opt/jdy2/bin/25-installer-service.sh 生成，别手改。
# 只放行这一个 root 所有的脚本的这三种写法；参数由脚本自己严格校验（只认正整数、查沙箱标记）。
Defaults!$GRANT_BIN !requiretty, env_reset
$RUN_USER ALL=(root) NOPASSWD: $GRANT_BIN grant *, $GRANT_BIN revoke *, $GRANT_BIN check
EOF
if visudo -cf "$sud_tmp" >/dev/null 2>&1; then
  install -o root -g root -m 0440 "$sud_tmp" "$SUDOERS"; rm -f "$sud_tmp"
  visudo -c >/dev/null 2>&1 || { rm -f "$SUDOERS"; die "装上 $SUDOERS 后 sudoers 整体校验失败，已删掉"; }
else
  visudo -cf "$sud_tmp" || true; rm -f "$sud_tmp"; die "sudoers 片段校验没过，没有安装"
fi
log "授权助手 $GRANT_BIN、$SUDOERS 就绪"

# ---- 3. .env -------------------------------------------------------------------------------------
f="$IN_ROOT/.env"
if [[ ! -f "$f" ]]; then
  if [[ -f "$IN_ROOT/.env.example" ]]; then cp "$IN_ROOT/.env.example" "$f"; else warn "没有 .env.example，从空文件开始"; : > "$f"; fi
fi
chmod 640 "$f"; chown root:$RUN_GROUP "$f"
port_of() { local line; for line in "${APPS[@]}"; do set -- $line; [[ "$1" == "$name" ]] && echo "$2"; done; true; }
name=company; company_port=$(port_of); name=forms; forms_port=$(port_of); name=workflow; workflow_port=$(port_of)
name=print; print_port=$(port_of); name=datafactory; df_port=$(port_of)
set_env "$f" APP_NAME jdy2-installer
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$IN_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST "$(db_host)"
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$IN_DB"
set_env "$f" DB_USERNAME "$IN_DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_INSTALLER_DB_PASS"
# 租户库连接（库名运行时拼：TENANT_DB_PREFIX + company_id）；沙箱库要先调授权助手才写得进去
set_env "$f" DB_TENANT_HOST "$(db_host)"
set_env "$f" DB_TENANT_PORT 3306
set_env "$f" DB_TENANT_USERNAME "$IN_RW_USER"
set_env "$f" DB_TENANT_PASSWORD "$JDY2_INSTALLER_RW_DB_PASS"
set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
set_env "$f" CENTER_COMPANY_DB "$CENTER_DB"
set_env "$f" SANDBOX_GRANT_COMMAND "\"sudo -n $GRANT_BIN\""
# 表单 / 打印库的 Mongo（与 03-backend 的 forms / print 服务同一实例；分库方式要与它们一致：表单不分应用、打印按应用）
set_env "$f" MONGODB_URI "${JDY2_MONGODB_URI:-mongodb://$(mongo_host):27017}"
set_env "$f" TENANT_FORMS_PER_APP "${JDY2_TENANT_FORMS_PER_APP:-false}"
set_env "$f" TENANT_PRINT_PER_APP "${JDY2_TENANT_PRINT_PER_APP:-true}"
set_env "$f" CACHE_STORE file
cache_env "$f" installer   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
set_env "$f" SESSION_DRIVER array
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" INSTALLER_INTERNAL_TOKEN "$JDY2_INSTALLER_INTERNAL_TOKEN"
# X3 / 契约 23 E4：customer-stats 独立统计口令（只有 custops 与各源服务持有，网关不持有；apply-overlay.sh 也会写）
ensure_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32
set_env "$f" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
set_env "$f" INSTALLER_UNDO_TOKEN "$JDY2_INSTALLER_UNDO_TOKEN"
set_env "$f" PARTNER_URL "$(svc_url partner "${JDY2_PARTNER_PORT:-9229}")"
[[ -n "${JDY2_PARTNER_INTERNAL_TOKEN:-}" ]] && set_env "$f" PARTNER_INTERNAL_TOKEN "$JDY2_PARTNER_INTERNAL_TOKEN"
set_env "$f" COMPANY_SERVICE_URL "$(svc_url company "${company_port:-9207}")"
set_env "$f" FORMS_SERVICE_URL "$(svc_url forms "${forms_port:-9202}")"
set_env "$f" WORKFLOW_SERVICE_URL "$(svc_url workflow "${workflow_port:-9203}")"
set_env "$f" PRINT_SERVICE_URL "$(svc_url print "${print_port:-9212}")"
set_env "$f" DATAFACTORY_SERVICE_URL "$(svc_url datafactory "${df_port:-9210}")"
set_env "$f" BILLING_URL "$(svc_url billing "${JDY2_BILLING_PORT:-9225}")"
[[ -n "${JDY2_BILLING_INTERNAL_TOKEN:-}" ]] && set_env "$f" BILLING_INTERNAL_TOKEN "$JDY2_BILLING_INTERNAL_TOKEN"
if [[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]]; then
  set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
else
  warn "jdy2.conf 里没有 JDY2_INTERNAL_SERVICE_TOKEN：调上游内部接口时不带公共口令"
fi
chmod 640 "$f"; chown root:$RUN_GROUP "$f"
log ".env 已写"

# ---- 4. composer / key / migrate ----------------------------------------------------------------------
mkdir -p "$IN_ROOT/storage/logs" "$IN_ROOT/storage/app/private" "$IN_ROOT/storage/framework/"{cache/data,sessions,views} "$IN_ROOT/bootstrap/cache"
if grep -q 'jdy-tenant-kit' "$IN_ROOT/composer.json" 2>/dev/null; then
  [[ -f "$JDY2_ROOT/packages/jdy-tenant-kit/composer.json" ]] || die "composer.json 引用了 packages/jdy-tenant-kit，但 $JDY2_ROOT/packages 下没有（先 sync-src.sh packages）"
fi
log "composer install"
if ! (cd "$IN_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$IN_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
# 共享包 jdy-tenant-kit 是 path 仓库（symlink:false，拷贝进 vendor）：lock 里的 reference 只随它的 composer.json 变，
# kit 改了代码而 composer.json 没变时 composer install 认为「没变」，vendor 里留的是旧 kit（委托第二批 W1 的 UndoCapableWriter
# 就会找不到，发布 / 回滚全部 Error）。所以每次都按 packages/ 重新放一份，再核对 vendor 里的源码和 packages/ 一致（集成 WK）。
# XB2（RB2 P2-10）：不再 composer reinstall 原地改 vendor（中途失败会留下半截的 kit）——先完整复制到 vendor/jdy2 下的临时目录、
# 核对一致，再两次 rename 切换（同一文件系统，原子）；切换后 dump-autoload 或加载自检失败就把旧 kit 换回来、重建 autoload 再停。
kit_switch() {
  local src="$JDY2_ROOT/packages/jdy-tenant-kit" dst="$IN_ROOT/vendor/jdy2/tenant-kit" new old
  install -d "$IN_ROOT/vendor/jdy2"
  rm -rf "$IN_ROOT/vendor/jdy2/".tenant-kit-new.* "$IN_ROOT/vendor/jdy2/".tenant-kit-old.* 2>/dev/null || true   # 上次中断留下的
  new=$(mktemp -d "$IN_ROOT/vendor/jdy2/.tenant-kit-new.XXXXXX") || die "建 kit 临时目录失败（vendor 没动）"
  old="$IN_ROOT/vendor/jdy2/.tenant-kit-old.$$"
  kit_fail() {
    local why="$1"
    rm -rf "$new"
    if [[ -d "$old" ]]; then
      rm -rf "$dst"; mv "$old" "$dst"
      (cd "$IN_ROOT" && composer dump-autoload -o --no-dev --quiet 2>&1 | tail -3) || true
      why="$why；vendor 里的 kit 已换回切换前的版本"
    else
      why="$why；vendor 里的 kit 没动"
    fi
    die "$why。注意 app/ 已是新代码、kit 是旧的，发布 / 回滚可能报 Error：排查后重跑本脚本；或用部署前备份（/root/jdy2-pre*-*/installer-service）整目录恢复 $IN_ROOT"
  }
  { cp -a "$src/." "$new/" && rm -rf "$new/vendor" && chmod 755 "$new"; } || kit_fail "复制 packages/jdy-tenant-kit 到临时目录失败"
  [[ -d "$dst" ]] && chown --reference="$dst" "$new" 2>/dev/null
  diff -rq "$src/src" "$new/src" >/dev/null || kit_fail "临时目录里的 kit 和 packages/ 不一致"
  if [[ -d "$dst" ]] && diff -rq "$new/src" "$dst/src" >/dev/null 2>&1 && cmp -s "$new/composer.json" "$dst/composer.json"; then
    rm -rf "$new"
    log "jdy-tenant-kit：vendor 里已是 packages/ 的版本，不用切换"
    return 0
  fi
  if [[ -d "$dst" ]]; then mv "$dst" "$old" || kit_fail "挪开旧 kit 失败"; fi
  mv "$new" "$dst" || kit_fail "新 kit 换入失败"
  (cd "$IN_ROOT" && composer dump-autoload -o --no-dev --quiet 2>&1 | tail -3) || kit_fail "composer dump-autoload 失败"
  (cd "$IN_ROOT" && php -r 'require "vendor/autoload.php"; exit(interface_exists(Jdy2\TenantKit\Merge\UndoCapableWriter::class) && class_exists(Jdy2\TenantKit\Snapshot\Rollbacker::class) ? 0 : 1);') \
    || kit_fail "换入后加载 kit 的类失败"
  rm -rf "$old"
  log "jdy-tenant-kit：已按 packages/ 换入 vendor（临时目录 + rename），源码一致"
}
if grep -q 'jdy-tenant-kit' "$IN_ROOT/composer.json" 2>/dev/null; then
  kit_switch
fi
(cd "$IN_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
chown -R $RUN_USER:$RUN_GROUP "$IN_ROOT/storage" "$IN_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$IN_ROOT/storage" "$IN_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$IN_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$IN_ROOT" optimize:clear >/dev/null
artisan "$IN_ROOT" migrate --force > "$JDY2_LOG/migrate-installer.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-installer.log"; die "installer migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-installer.log" || true) 个已执行"
artisan "$IN_ROOT" config:cache >/dev/null || die "config:cache 失败"
chown -R $RUN_USER:$RUN_GROUP "$IN_ROOT/storage" "$IN_ROOT/bootstrap/cache"
fix_runtime_perms "$IN_ROOT"
chown -R root:root "$IN_ROOT/app" "$IN_ROOT/config" "$IN_ROOT/routes" "$IN_ROOT/database" "$IN_ROOT/public" "$IN_ROOT/bootstrap/app.php" "$IN_ROOT/bootstrap/providers.php" 2>/dev/null || true
chmod -R go-w "$IN_ROOT/app" "$IN_ROOT/config" "$IN_ROOT/routes" "$IN_ROOT/database" "$IN_ROOT/public" 2>/dev/null || true

# ---- 5. php-fpm 池 + nginx 站点（只听 127.0.0.1）；失败原样放回 ---------------------------------------
CONF_SNAP=$(mktemp -d /tmp/jdy2-25-snap.XXXXXX)
CONF_FILES=("/etc/php-fpm.d/jdy2-$IN_NAME.conf" "/etc/nginx/conf.d/jdy2-$IN_NAME.conf")
for _cf in "${CONF_FILES[@]}"; do [[ -f "$_cf" ]] && cp -a "$_cf" "$CONF_SNAP/$(basename "$(dirname "$_cf")")-$(basename "$_cf")"; done
CONF_DONE=0; FPM_RELOADED=0
conf_restore_on_exit() {
  local rc=$? cf bak
  (( CONF_DONE )) && return 0
  trap - EXIT
  warn "25 没有走完配置这一步（退出码 $rc）：还原本服务的 php-fpm 池文件和 nginx 站点文件"
  for cf in "${CONF_FILES[@]}"; do
    bak="$CONF_SNAP/$(basename "$(dirname "$cf")")-$(basename "$cf")"
    if [[ -f "$bak" ]]; then cp -a "$bak" "$cf"; else rm -f "$cf"; fi
  done
  if (( FPM_RELOADED )) && php-fpm -t >/dev/null 2>&1; then systemctl reload php-fpm || true; warn "php-fpm 已按还原后的配置 reload"; fi
  warn "快照留在 $CONF_SNAP 备查"
  exit "$rc"
}
trap conf_restore_on_exit EXIT

# HTTP 只有「建任务 / 查进度」，真正的活在 cron 的 worker 里，进程数给 4
pool="/etc/php-fpm.d/jdy2-$IN_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$IN_NAME  （第二套实例的安装器微服务，/opt/jdy2/installer-service）
; 由 /opt/jdy2/bin/25-installer-service.sh 生成，别手改。
[jdy2-$IN_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$IN_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 4
pm.start_servers = 1
pm.min_spare_servers = 1
pm.max_spare_servers = 2
pm.max_requests = 500
request_terminate_timeout = 60s
request_slowlog_timeout = 5s
slowlog = /var/log/php-fpm/jdy2-$IN_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$IN_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 60
php_admin_value[post_max_size] = 8M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm; FPM_RELOADED=1
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$IN_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$IN_NAME.sock ]] || die "池 jdy2-$IN_NAME socket 没起来"

sec_php_inc=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"; else warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先按新版跑 04-fpm-nginx.sh）"; fi
site="/etc/nginx/conf.d/jdy2-$IN_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$IN_NAME → php-fpm 池 jdy2-$IN_NAME（第二套实例的安装器微服务，仅本机可达；只有 partner-service 带内部口令调）
# 由 /opt/jdy2/bin/25-installer-service.sh 生成，别手改。
upstream jdy2_${IN_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$IN_NAME.sock;
}
server {
$(jdy2_listen "$IN_PORT")
    server_name _;
    root $IN_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$IN_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$IN_NAME.error.log warn;
    client_max_body_size 8m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${IN_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${IN_NAME}_fpm; }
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
        fastcgi_pass jdy2_${IN_NAME}_fpm;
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

# ---- 6. 定时任务：每分钟 installer:work（单 worker、文件锁；克隆大企业可能跑很久，上一轮没完就跳过）-------------------
runner="$JDY2_BIN/installer-task.sh"; guard_path "$runner"
cat > "$runner" <<EOF
#!/usr/bin/env bash
# jdy2 安装器 worker（installer:work）。由 /etc/cron.d/jdy2-installer 每分钟拉起；一把 flock 锁 = 全机只有一个 worker。
# 由 25-installer-service.sh 生成，别手改。
exec 9>>$JDY2_ROOT/run/installer-work.lock || exit 1
flock -n 9 || exit 0
exec timeout -k 60 7200 /usr/bin/php -d memory_limit=1024M $IN_ROOT/artisan installer:work --no-interaction \\
  >> $JDY2_LOG/installer-worker.log 2>&1 </dev/null
EOF
chown root:root "$runner"; chmod 755 "$runner"
ensure_run_lock installer-work.lock
has_cmd "$IN_ROOT" installer:work || warn "installer-service 里还没有 installer:work 命令：定时任务照装，跑起来会在 $JDY2_LOG/installer-worker.log 里报找不到命令"
touch "$JDY2_LOG/installer-worker.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/installer-worker.log"
cron="/etc/cron.d/jdy2-installer"; guard_path "$cron"
{
  echo "# jdy2（5174）安装器 worker。由 /opt/jdy2/bin/25-installer-service.sh 生成，别手改。"
  echo "SHELL=/bin/bash"
  echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
  echo "CRON_TZ=Asia/Shanghai"
  echo "* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh installer-work -- $runner"
} | cron_filter > "$cron"
chmod 644 "$cron"
ensure_cron_running || true
log "定时任务：$cron"

# ---- 7. partner-service 的 .env 里要 installer 的地址和口令（装了才写；24 会做同样的事）-------------------
if [[ -f "$JDY2_ROOT/partner-service/.env" ]]; then
  set_env "$JDY2_ROOT/partner-service/.env" INSTALLER_URL "$(svc_url installer "$IN_PORT")"
  set_env "$JDY2_ROOT/partner-service/.env" INSTALLER_INTERNAL_TOKEN "$JDY2_INSTALLER_INTERNAL_TOKEN"
  [[ -f "$JDY2_ROOT/partner-service/bootstrap/cache/config.php" ]] && { artisan "$JDY2_ROOT/partner-service" config:cache >/dev/null || warn "partner config:cache 失败"; fix_runtime_perms "$JDY2_ROOT/partner-service"; }
fi

# ---- 8. 健康 + 自检 ------------------------------------------------------------------------------
if selftest; then
  echo JDY2_25_DONE
else
  die "装好了，但自检没过（见上）。看 $IN_ROOT/storage/logs、/var/log/nginx/jdy2-$IN_NAME.error.log；修好后 bash $0 selftest"
fi
