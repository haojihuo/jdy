#!/usr/bin/env bash
# 36：平台员工与权限 ops-service（平台后台第三波 Y1；契约 product/24 F1–F5，发布稿 product/admin-handoff/Y1-权限点.md，交接单 Y1.md）
#     —— /opt/jdy2/ops-service、库 jdy2_ops（账号 jdy2_ops，只对本库）、池 jdy2-ops、127.0.0.1:9222、
#        定时任务 /etc/cron.d/jdy2-ops（每分钟 schedule:run：每分钟重写员工映射 /opt/jdy2/run/ops/staff-map.json）。幂等，可反复跑。
#     用法：bash 36-ops-service.sh             整套
#           bash 36-ops-service.sh --dry-run   什么都不写，只列出会做什么（口令只报有没有，不打印值）
#           bash 36-ops-service.sh selftest    只做第 8 节的健康检查和自检（不改任何东西）
#     前置：代码已同步（push-dir / sync-src.sh ops-service 与 packages/jdy-ops-client、packages/jdy-log-client）。
#     口令（jdy2.conf，只生成一次，不打印）：
#       · JDY2_OPS_GATEWAY_TOKEN   网关 → ops（X-Ops-Gateway-Token；只有 staff/resolve 和 /api/v1/ops/* 认它）。网关那份由第 7 节写。
#       · JDY2_OPS_INTERNAL_TOKEN  业务服务 → ops（X-Ops-Internal-Token：staff/check、2fa/check、staff/map）。custops（CS_OPS_SERVICE_TOKEN）
#                                  与网关 Y3 代查看兜底（OPS_INTERNAL_TOKEN）各一份，第 7 节写。
#       · JDY2_OPS_VERIFY_SECRET   2FA 短期凭证（ovt1.*，≤ 300 秒）HMAC 密钥：ops-service 签发，网关 OpsStepUp / Y3 / Y5 本地验，同一把。
#       · JDY2_OPS_DB_PASS         本服务的库账号。
#     开关（jdy2.conf，默认见下；写进网关 .env，网关不开 config:cache，下一个请求就生效）：
#       · JDY2_OPS_RBAC_ENFORCE=shadow    off = 不判员工 / 权限点；shadow = 判了只记日志（jdy2_ops_perm.shadow_denied）；on = 403 / 503
#       · JDY2_OPS_STEPUP_ENFORCE=shadow  L3 点的 2FA：shadow 只记日志；on = 428。表里 stepup=always 的行任何模式都要凭证（off 是紧急关闭）
#     首次种子（F3 防锁死）：只读 SELECT 用户库 user_companies，把平台企业（JDY2_PLATFORM_COMPANY_ID）在职的 super_admin → 「超级管理员」、
#       admin → 「平台管理员」登记为员工（ops:seed-staff，已登记的不动）。另外平台超管首次访问时 ops-service 也会自动登记。
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-ops.conf、/etc/nginx/conf.d/jdy2-ops.conf、/etc/cron.d/jdy2-ops；不碰现网，不写用户库。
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

OPS_ROOT=$JDY2_ROOT/ops-service
OPS_PORT=${JDY2_OPS_PORT:-9222}
OPS_DB=${DB_PREFIX}ops
OPS_DB_USER=jdy2_ops
OPS_NAME=ops
OPS_RUN_DIR=$JDY2_ROOT/run/ops
OPS_MAP=$OPS_RUN_DIR/staff-map.json
USERS_DB=${DB_PREFIX}newcube_users
GW_ENV=$JDY2_BE/backend/.env
CS_ENV=$JDY2_ROOT/custops-service/.env
guard_path "$OPS_ROOT"; guard_db "$OPS_DB"
[[ "$OPS_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_OPS_PORT 只能用 92xx，现在是 $OPS_PORT"
if [[ ! -f "$OPS_ROOT/artisan" ]]; then
  if (( MKT_DRY )); then warn "[dry-run] 缺 $OPS_ROOT（真跑前先同步代码）；下面按「全新部署」列计划"
  else die "缺 $OPS_ROOT（先 push-dir 或 sync-src.sh ops-service）"; fi
fi
[[ -d "$JDY2_ROOT/packages/jdy-ops-client" ]] || warn "缺 $JDY2_ROOT/packages/jdy-ops-client（各服务认不出员工，双人审核会一律被拒）"

curl_tok() {   # curl_tok <头名> <口令> <其余 curl 参数...>：输出状态码；口令只进 600 临时文件
  local name=$1 tok=$2 hdr code; shift 2
  hdr=$(umask 077 && mktemp /run/jdy2-ops-hdr.XXXXXX) || { echo 000; return 0; }
  printf '%s: %s\nX-Service-Name: deploy-selftest\nAccept: application/json\n' "$name" "$tok" > "$hdr"
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H @"$hdr" "$@" || true)
  rm -f "$hdr"; echo "${code:-000}"
}
# env_pair_same <文件1> <键1> <文件2> <键2>：两个文件里各自键的值非空且相同（bash 内比较，不打印）
env_pair_same() {
  local a="" b="" line
  [[ -f "$1" && -f "$3" ]] || return 1
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$2="* ]] && a=${line#*=}; done < "$1"
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$4="* ]] && b=${line#*=}; done < "$3"
  a=${a%\"}; a=${a#\"}; b=${b%\"}; b=${b#\"}
  [[ -n "$a" && "$a" == "$b" ]]
}

# ---- 8. 健康 + 自检（selftest 只跑这一节）--------------------------------------------------------------
selftest() {
  local rc=0 code up cid=${JDY2_PLATFORM_COMPANY_ID:-1} n
  [[ "$cid" =~ ^[0-9]+$ ]] || cid=1
  up=$(http_code "http://127.0.0.1:$OPS_PORT/up")
  log "健康：/up=$up /health=$(http_code "http://127.0.0.1:$OPS_PORT/health")"
  [[ "$up" == 200 ]] || { warn "/up 不是 200"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H "X-Company-Id: $cid" -H 'X-User-Id: 1' "http://127.0.0.1:$OPS_PORT/api/v1/ops/me" || true)
  log "自检：/api/v1/ops/me 不带网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带网关口令不是 403"; rc=1; }
  code=$(curl_tok X-Ops-Gateway-Token "$JDY2_OPS_GATEWAY_TOKEN" -H 'X-Company-Id: 999999' -H 'X-User-Id: 1' "http://127.0.0.1:$OPS_PORT/api/v1/ops/me")
  log "自检：带网关口令但不是平台企业（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "非平台企业能进 ops"; rc=1; }
  code=$(curl_tok X-Ops-Internal-Token "$JDY2_OPS_INTERNAL_TOKEN" "http://127.0.0.1:$OPS_PORT/api/v1/internal/ops/staff/resolve?user_id=1&company_id=$cid")
  log "自检：业务口令调 resolve（只认网关口令，应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "resolve 认了业务口令"; rc=1; }
  code=$(curl_tok X-Ops-Internal-Token "$JDY2_OPS_INTERNAL_TOKEN" "http://127.0.0.1:$OPS_PORT/api/v1/internal/ops/staff/check?user_id=1&perm=ops:system:staff:view")
  log "自检：业务口令调 staff/check（应为 200）：$code"
  [[ "$code" == 200 ]] || { warn "staff/check 不是 200"; rc=1; }
  n=$(mysql_root -N -e "SELECT COUNT(*) FROM \`$OPS_DB\`.ops_staff s JOIN \`$OPS_DB\`.ops_staff_roles sr ON sr.staff_id=s.id JOIN \`$OPS_DB\`.ops_roles r ON r.id=sr.role_id WHERE r.code='super_admin' AND s.status='active'" || echo '?')
  log "在职超级管理员员工：$n 位"
  if ! [[ "$n" =~ ^[1-9][0-9]*$ ]]; then
    # 全新安装：账号库里一个用户都没有时，超管还没注册，不算没过（超管首次登录时 ops-service 会自动登记）
    nu=$(mysql_root -N -e "SELECT COUNT(*) FROM \`${DB_PREFIX}newcube_users\`.users" 2>/dev/null || echo '?')
    if [[ "$nu" == 0 ]]; then
      warn "还没有任何用户（全新安装）：超管注册并登录一次后自动登记为员工，届时再跑 bash ./36-ops-service.sh selftest"
    else
      warn "没有在职的超级管理员员工（先确认平台企业有 super_admin，再重跑本脚本；或让超管登录一次自动登记）"; rc=1
    fi
  fi
  if [[ -f "$OPS_MAP" ]]; then log "员工映射：$OPS_MAP（$(stat -c '%a %U' "$OPS_MAP" 2>/dev/null)）"
  else warn "没有 $OPS_MAP（各服务「同一员工不能自审」退回按 user_id 比较）"; rc=1; fi
  if [[ -f "$GW_ENV" ]]; then
    env_pair_same "$OPS_ROOT/.env" OPS_GATEWAY_TOKEN "$GW_ENV" OPS_GATEWAY_TOKEN && log "自检：网关与 ops 的 OPS_GATEWAY_TOKEN 一致，OK" \
      || { warn "网关与 ops 的 OPS_GATEWAY_TOKEN 不一致或为空（ops.perm 判不了，on 模式全 503）"; rc=1; }
    env_pair_same "$OPS_ROOT/.env" OPS_VERIFY_SECRET "$GW_ENV" OPS_VERIFY_SECRET && log "自检：网关与 ops 的 OPS_VERIFY_SECRET 一致，OK" \
      || { warn "网关与 ops 的 OPS_VERIFY_SECRET 不一致或为空（2FA 凭证网关验不过）"; rc=1; }
  fi
  if [[ -f "$CS_ENV" ]]; then
    env_pair_same "$OPS_ROOT/.env" OPS_INTERNAL_TOKEN "$CS_ENV" CS_OPS_SERVICE_TOKEN && log "自检：custops 的 CS_OPS_SERVICE_TOKEN 一致，OK" \
      || warn "custops 的 CS_OPS_SERVICE_TOKEN 与 ops 不一致或为空（客户运维单判不了员工）"
  fi
  log "对外端口上不应该有 $OPS_PORT：$(ss -ltn 2>/dev/null | grep -E ":$OPS_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
  if [[ -f /etc/cron.d/jdy2-ops ]]; then log "定时任务：已装；cron 服务=$(cron_service || echo 未运行)"
  else warn "没有 /etc/cron.d/jdy2-ops（员工映射不会刷新）"; rc=1; fi
  return $rc
}
if [[ "$MODE" == selftest ]]; then
  [[ -n "${JDY2_OPS_GATEWAY_TOKEN:-}" && -n "${JDY2_OPS_INTERNAL_TOKEN:-}" ]] || die "jdy2.conf 里没有 JDY2_OPS_GATEWAY_TOKEN / JDY2_OPS_INTERNAL_TOKEN（先整套跑一遍）"
  if selftest; then echo JDY2_36_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi
mkt_dry_init 36

# ---- 0. jdy2.conf：端口、口令、库口令、开关 -------------------------------------------------------------
if ! grep -qE '^JDY2_OPS_PORT=' "$JDY2_CONF"; then
  if (( MKT_DRY )); then log "[dry-run] jdy2.conf：会追加 JDY2_OPS_PORT=$OPS_PORT"; else printf 'JDY2_OPS_PORT=%s\n' "$OPS_PORT" >> "$JDY2_CONF"; fi
fi
mkt_conf_secret JDY2_OPS_GATEWAY_TOKEN 32
mkt_conf_secret JDY2_OPS_INTERNAL_TOKEN 32
mkt_conf_secret JDY2_OPS_VERIFY_SECRET 32
# R18 / S13-2：员工证件摘要密钥。只在 ops-service；多机同一把（任务机生成，密钥包带过去）。丢了或换了，所有员工要重新登记证件
mkt_conf_secret JDY2_OPS_IDENTITY_KEY 32
# R18 / S13-2：平台超管缺省不再自动登记成员工（全平台没有在职超管时例外）。要回到旧行为在 jdy2.conf 写 true
mkt_conf_default JDY2_OPS_AUTO_ENROLL_SUPER false
mkt_conf_secret JDY2_OPS_DB_PASS 24
mkt_conf_default JDY2_OPS_RBAC_ENFORCE shadow
mkt_conf_default JDY2_OPS_STEPUP_ENFORCE shadow
(( MKT_DRY )) || { chmod 600 "$JDY2_CONF"; load_conf; }
case "${JDY2_OPS_RBAC_ENFORCE:-shadow}" in off|shadow|on) ;; *) die "JDY2_OPS_RBAC_ENFORCE 只能是 off / shadow / on" ;; esac
case "${JDY2_OPS_STEPUP_ENFORCE:-shadow}" in off|shadow|on) ;; *) die "JDY2_OPS_STEPUP_ENFORCE 只能是 off / shadow / on" ;; esac
# 三把口令互不相同，也不能和别的服务口令相同（否则别处泄露就能冒充网关 / 伪造 2FA 凭证）
if (( ! MKT_DRY )); then
  for k in JDY2_OPS_GATEWAY_TOKEN JDY2_OPS_INTERNAL_TOKEN JDY2_OPS_VERIFY_SECRET JDY2_OPS_IDENTITY_KEY; do
    for o in JDY2_OPS_GATEWAY_TOKEN JDY2_OPS_INTERNAL_TOKEN JDY2_OPS_VERIFY_SECRET JDY2_OPS_IDENTITY_KEY JDY2_INTERNAL_SERVICE_TOKEN JDY2_BILLING_INTERNAL_TOKEN \
             JDY2_PARTNER_INTERNAL_TOKEN JDY2_MARKET_INTERNAL_TOKEN JDY2_AI_INTERNAL_TOKEN JDY2_GATEWAY_INTERNAL_TOKEN JDY2_LOG_INTERNAL_TOKEN \
             JDY2_CUSTOPS_GATEWAY_TOKEN JDY2_CUSTOMER_STATS_TOKEN; do
      [[ "$k" == "$o" || -z "${!o:-}" || "${!k}" != "${!o}" ]] || die "$k 不能和 $o 相同"
    done
  done
fi

# ---- 1. 数据库 + 单独的账号（只对 jdy2_ops）-------------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 库 $OPS_DB：$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$OPS_DB'" | sed 's/^1$/已有/;s/^0$/没有 → 会建/')"
  log "[dry-run] 账号 $OPS_DB_USER：$(mysql_root -N -e "SELECT IFNULL(GROUP_CONCAT(CONCAT(user,'@',host)),'没有') FROM mysql.user WHERE user='$OPS_DB_USER'" || echo '?')（会 CREATE IF NOT EXISTS + ALTER 口令 + GRANT）"
else
  mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$OPS_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$OPS_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_OPS_DB_PASS';
CREATE USER IF NOT EXISTS '$OPS_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_OPS_DB_PASS';
ALTER USER '$OPS_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_OPS_DB_PASS';
ALTER USER '$OPS_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_OPS_DB_PASS';
GRANT ALL ON \`$OPS_DB\`.* TO '$OPS_DB_USER'@'localhost';
GRANT ALL ON \`$OPS_DB\`.* TO '$OPS_DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
  # jdy2-multihost: 多机时给内网来源补同一个账号（单机什么都不做）
  db_grant_extra_hosts "$OPS_DB_USER" "$JDY2_OPS_DB_PASS" "GRANT ALL ON \`$OPS_DB\`.* TO '$OPS_DB_USER'@'@HOST@'" || die "给内网来源建 $OPS_DB_USER 账号失败"
  others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$OPS_DB_USER''@%' AND table_schema <> '$OPS_DB'" || echo '?')
  globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee LIKE '''$OPS_DB_USER''@%' AND privilege_type <> 'USAGE'" || echo '?')
  [[ "$others" == 0 && "$globals" == 0 ]] || die "账号 $OPS_DB_USER 在别的库上有权限（库级 $others 项、全局 $globals 项），先查清楚"
  log "库 $OPS_DB、账号 $OPS_DB_USER 就绪（只对本库有权限）"
fi

# ---- 2. ops .env ----------------------------------------------------------------------------------
f="$OPS_ROOT/.env"
if [[ ! -f "$f" ]] && (( ! MKT_DRY )); then
  if [[ -f "$OPS_ROOT/.env.example" ]]; then cp "$OPS_ROOT/.env.example" "$f"; else warn "没有 .env.example，从空文件开始"; : > "$f"; fi
fi
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }     # 先收紧再写口令
mkt_env "$f" APP_NAME jdy2-ops
mkt_env "$f" APP_ENV production
mkt_env "$f" APP_DEBUG false
mkt_env "$f" APP_TIMEZONE Asia/Shanghai
mkt_env "$f" APP_URL "http://127.0.0.1:$OPS_PORT"
mkt_env "$f" LOG_CHANNEL daily
mkt_env "$f" LOG_DAILY_DAYS 30
mkt_env "$f" LOG_LEVEL info
mkt_env "$f" DB_CONNECTION mysql
mkt_env "$f" DB_HOST "$(db_host)"
mkt_env "$f" DB_PORT 3306
mkt_env "$f" DB_DATABASE "$OPS_DB"
mkt_env "$f" DB_USERNAME "$OPS_DB_USER"
mkt_env "$f" DB_PASSWORD "$JDY2_OPS_DB_PASS"
mkt_env "$f" CACHE_STORE file
cache_env "$f" ops   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
mkt_env "$f" SESSION_DRIVER array
mkt_env "$f" QUEUE_CONNECTION sync
mkt_env "$f" FILESYSTEM_DISK local
mkt_env "$f" OPS_GATEWAY_TOKEN "$JDY2_OPS_GATEWAY_TOKEN"
mkt_env "$f" OPS_INTERNAL_TOKEN "$JDY2_OPS_INTERNAL_TOKEN"
mkt_env "$f" OPS_VERIFY_SECRET "$JDY2_OPS_VERIFY_SECRET"
mkt_env "$f" OPS_STEPUP_ENFORCE on          # ops-service 自己的 L3 接口（授角色、复核、重置 2FA）始终要凭证
mkt_env "$f" OPS_PLATFORM_COMPANY_IDS "${JDY2_PLATFORM_COMPANY_ID:-1}"
mkt_env "$f" OPS_AUTO_ENROLL_SUPER "${JDY2_OPS_AUTO_ENROLL_SUPER:-false}"
mkt_env "$f" OPS_IDENTITY_KEY "$JDY2_OPS_IDENTITY_KEY"
mkt_env "$f" OPS_STAFF_MAP_PATH "$OPS_MAP"
# FD8 F2：「添加员工」核对平台企业成员（users-service /api/v1/users/batch，服务间口令同 users 的 INTERNAL_SERVICE_TOKEN）
mkt_env "$f" OPS_USERS_URL "$(svc_url users 9206)"
mkt_env "$f" OPS_USERS_TOKEN "${JDY2_INTERNAL_SERVICE_TOKEN:-}"
[[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]] || warn "jdy2.conf 没有 JDY2_INTERNAL_SERVICE_TOKEN：「添加员工」会因核对不了平台企业成员而拒绝（先跑 03-backend.sh）"
mkt_env "$f" LOG_SERVICE_URL "$(svc_url log "${JDY2_LOG_PORT:-9231}")"
mkt_env "$f" LOG_INTERNAL_TOKEN "${JDY2_LOG_TOKEN_OPS:-${JDY2_LOG_INTERNAL_TOKEN:-}}"
[[ -n "${JDY2_LOG_TOKEN_OPS:-}" || -z "${JDY2_LOG_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 没有 JDY2_LOG_TOKEN_OPS：审计暂用共享口令——先 bash $JDY2_BIN/31-log-service.sh issue-token ops 再重跑本脚本"
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }

# ---- 3. composer / key / migrate / 权限点同步 ---------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会执行：composer install --no-dev；APP_KEY 没有就 key:generate；migrate --force；ops:sync-permissions；config:cache"
else
  mkdir -p "$OPS_ROOT/storage/logs" "$OPS_ROOT/storage/app/private" "$OPS_ROOT/storage/framework/"{cache/data,sessions,views} "$OPS_ROOT/bootstrap/cache"
  log "composer install"
  if ! (cd "$OPS_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
    composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
    (cd "$OPS_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
  fi
  (cd "$OPS_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
  chown -R $RUN_USER:$RUN_GROUP "$OPS_ROOT/storage" "$OPS_ROOT/bootstrap/cache"
  chmod -R u+rwX,g+rwX "$OPS_ROOT/storage" "$OPS_ROOT/bootstrap/cache"
  if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$OPS_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成（TOTP 密钥用它加密入库：别轮换）"; fi
  artisan "$OPS_ROOT" optimize:clear >/dev/null
  artisan "$OPS_ROOT" migrate --force > "$JDY2_LOG/migrate-ops.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-ops.log"; die "ops migrate 失败"; }
  log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-ops.log" || true) 个已执行"
  artisan "$OPS_ROOT" config:cache >/dev/null || die "config:cache 失败"
  log "$(artisan "$OPS_ROOT" ops:sync-permissions 2>&1 | tail -1)"
  chown -R $RUN_USER:$RUN_GROUP "$OPS_ROOT/storage" "$OPS_ROOT/bootstrap/cache"
  fix_runtime_perms "$OPS_ROOT"
  chown -R root:root "$OPS_ROOT/app" "$OPS_ROOT/config" "$OPS_ROOT/routes" "$OPS_ROOT/database" "$OPS_ROOT/public" "$OPS_ROOT/bootstrap/app.php" "$OPS_ROOT/bootstrap/providers.php" 2>/dev/null || true
  chmod -R go-w "$OPS_ROOT/app" "$OPS_ROOT/config" "$OPS_ROOT/routes" "$OPS_ROOT/database" "$OPS_ROOT/public" 2>/dev/null || true
fi

# ---- 4. 种子：平台企业现有超管 / 管理员 → 员工（只读 SELECT 用户库；已登记的不动）-------------------------
cid=${JDY2_PLATFORM_COMPANY_ID:-1}; [[ "$cid" =~ ^[0-9]+$ ]] || die "JDY2_PLATFORM_COMPANY_ID 不是数字"
seed_ids() {   # seed_ids <permission_level>：逗号分隔的 user_id（只读）
  mysql_root -N -e "SELECT IFNULL(GROUP_CONCAT(uc.user_id ORDER BY uc.user_id),'') FROM \`$USERS_DB\`.user_companies uc
    WHERE uc.company_id=$cid AND uc.member_status='active' AND uc.permission_level='$1'" 2>/dev/null | tr -cd '0-9,'
}
seed_super=$(seed_ids super_admin); seed_admin=$(seed_ids admin)
if (( MKT_DRY )); then
  log "[dry-run] 种子：平台企业 $cid 的超管 $(tr ',' '\n' <<<"$seed_super" | grep -c . ) 位、管理员 $(tr ',' '\n' <<<"$seed_admin" | grep -c . ) 位（会 ops:seed-staff，已登记的不动）"
else
  [[ -n "$seed_super" ]] || warn "平台企业 $cid 没有在职的 super_admin（F3 防锁死：超管首次访问时 ops-service 也会自动登记）"
  if [[ -n "$seed_super$seed_admin" ]]; then
    artisan "$OPS_ROOT" ops:seed-staff ${seed_super:+--super="$seed_super"} ${seed_admin:+--admin="$seed_admin"} 2>&1 | tail -3
  fi
fi

# ---- 5. 员工映射目录（各服务只读）---------------------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会建 $OPS_RUN_DIR（$RUN_USER，755）并写一次 $OPS_MAP（644）"
else
  install -d -m 755 -o $RUN_USER -g $RUN_GROUP "$OPS_RUN_DIR"
  runuser -u $RUN_USER -- php "$OPS_ROOT/artisan" ops:write-staff-map --no-interaction 2>&1 | tail -1
  # jdy2-admin: FD5 安全修复：目录归运行用户，里面的文件可能被换成软链——root 的 chmod 会跟着软链改别的文件（如 /etc/shadow），
  # 所以权限由运行用户自己改（write-staff-map 本身已原子写 0644，这里只是兜底）
  [[ -f "$OPS_MAP" && ! -L "$OPS_MAP" ]] && runuser -u $RUN_USER -- chmod 644 "$OPS_MAP"
fi

# ---- 6. php-fpm 池 + nginx 站点 + 定时任务（只听 127.0.0.1）-----------------------------------------------
mkt_put "/etc/php-fpm.d/jdy2-$OPS_NAME.conf" 644 root:root <<EOF
; php-fpm 池：jdy2-$OPS_NAME  （第二套实例的平台员工与权限微服务，/opt/jdy2/ops-service）
; 由 /opt/jdy2/bin/36-ops-service.sh 生成，别手改。
[jdy2-$OPS_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$OPS_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 15s
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$OPS_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 15
php_admin_value[post_max_size] = 1M
EOF
pool_changed=$MKT_PUT_CHANGED
if (( ! MKT_DRY )); then
  php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
  if (( pool_changed )) || [[ ! -S /run/php-fpm/jdy2-$OPS_NAME.sock ]]; then systemctl reload php-fpm; fi
  for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$OPS_NAME.sock ]] && break; sleep 0.5; done
  [[ -S /run/php-fpm/jdy2-$OPS_NAME.sock ]] || die "池 jdy2-$OPS_NAME socket 没起来"
fi
sec_php_inc=""
[[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]] && sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
mkt_put "/etc/nginx/conf.d/jdy2-$OPS_NAME.conf" 644 root:root <<EOF
upstream jdy2_${OPS_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$OPS_NAME.sock;
}
server {
$(jdy2_listen "$OPS_PORT")
    server_name _;
    root $OPS_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$OPS_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$OPS_NAME.error.log warn;
    client_max_body_size 1m;
    gzip off;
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
        fastcgi_pass jdy2_${OPS_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_read_timeout 15s;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
site_changed=$MKT_PUT_CHANGED
if (( ! MKT_DRY )); then
  nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
  (( site_changed )) && { systemctl reload nginx; sleep 1; }
fi
runner="$JDY2_BIN/ops-task.sh"
mkt_put "$runner" 755 root:root <<EOF
#!/usr/bin/env bash
# jdy2：平台员工与权限定时任务（每分钟重写员工映射，超过 30 分钟没更新各服务会拒绝双审）。由 /etc/cron.d/jdy2-ops 以 $RUN_USER 身份每分钟拉起；由 36-ops-service.sh 生成，别手改。
exec 9>>$JDY2_ROOT/run/ops-schedule.lock || exit 1
flock -n 9 || exit 0
cd $OPS_ROOT || exit 1
exec timeout -k 30 600 /usr/bin/php artisan schedule:run --no-interaction >> $JDY2_LOG/ops-cron.log 2>&1 </dev/null
EOF
if (( ! MKT_DRY )); then
  ensure_run_lock ops-schedule.lock
  touch "$JDY2_LOG/ops-cron.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/ops-cron.log"
fi
mkt_put /etc/cron.d/jdy2-ops 644 root:root <<EOF
# jdy2 平台员工与权限（ops-service）定时任务。由 /opt/jdy2/bin/36-ops-service.sh 生成，别手改。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh ops-schedule -- $runner
EOF
(( MKT_DRY )) || ensure_cron_running || true

# ---- 7. 网关 .env、custops .env（网关不开 config:cache，下一个请求就生效）-----------------------------------
if [[ -f "$GW_ENV" ]]; then
  mkt_env "$GW_ENV" ATOMIC_OPS_URL "$(svc_url ops "$OPS_PORT")"
  mkt_env "$GW_ENV" OPS_GATEWAY_TOKEN "$JDY2_OPS_GATEWAY_TOKEN"
  mkt_env "$GW_ENV" OPS_VERIFY_SECRET "$JDY2_OPS_VERIFY_SECRET"
  mkt_env "$GW_ENV" OPS_INTERNAL_TOKEN "$JDY2_OPS_INTERNAL_TOKEN"     # Y3 代查看 2FA 兜底（/internal/ops/2fa/check）
  mkt_env "$GW_ENV" JDY2_OPS_RBAC_ENFORCE "${JDY2_OPS_RBAC_ENFORCE:-shadow}"
  mkt_env "$GW_ENV" JDY2_OPS_STEPUP_ENFORCE "${JDY2_OPS_STEPUP_ENFORCE:-shadow}"
  mkt_env "$GW_ENV" JDY2_OPS_STAFF_MAP "$OPS_MAP"
  # R18：资金审核岗成员只能由能批退款的人维护（jdy2_ops_perm.php），岗位编码要和 partner 同值
  mkt_env "$GW_ENV" JDY2_PARTNER_DUAL_REVIEW_POST "${JDY2_PARTNER_DUAL_REVIEW_POST:-PARTNER_REVIEW}"
  (( MKT_DRY )) || { chmod 640 "$GW_ENV"; chown root:$RUN_GROUP "$GW_ENV"; }
  [[ -f "$JDY2_BE/backend/bootstrap/cache/config.php" ]] && warn "网关有配置缓存（bootstrap/cache/config.php）：这套部署不该开 config:cache，执行 php artisan config:clear"
  log "网关 .env：ATOMIC_OPS_URL / OPS_GATEWAY_TOKEN / OPS_VERIFY_SECRET / OPS_INTERNAL_TOKEN / JDY2_OPS_RBAC_ENFORCE=${JDY2_OPS_RBAC_ENFORCE:-shadow} / JDY2_OPS_STEPUP_ENFORCE=${JDY2_OPS_STEPUP_ENFORCE:-shadow}"
else
  warn "没有 $GW_ENV：网关 ops.perm 判不了员工（先跑 03 / apply-overlay.sh backend）"
fi
if [[ -f "$CS_ENV" ]]; then
  mkt_env "$CS_ENV" CS_OPS_SERVICE_URL "$(svc_url ops "$OPS_PORT")"
  mkt_env "$CS_ENV" CS_OPS_SERVICE_TOKEN "$JDY2_OPS_INTERNAL_TOKEN"
  if (( ! MKT_DRY )) && [[ -f "$JDY2_ROOT/custops-service/bootstrap/cache/config.php" ]]; then artisan "$JDY2_ROOT/custops-service" config:cache >/dev/null || warn "custops config:cache 失败"; fi
  log "custops .env：CS_OPS_SERVICE_URL / CS_OPS_SERVICE_TOKEN"
fi

if (( MKT_DRY )); then
  log "[dry-run] 会执行第 8 节自检；没有写任何东西。渲染结果在 $MKT_DRY_DIR"
  echo JDY2_36_DRYRUN_DONE
  exit 0
fi
if selftest; then
  log "下一步：bash $JDY2_BIN/apply-overlay.sh backend（网关 Jdy2OpsServiceProvider、ops.perm、菜单）→ 05-frontend.sh（员工与角色页）；"
  log "        平台员工各自在「员工与角色 → 我的二次验证」绑定 TOTP；观察 jdy2_ops_perm.shadow_denied 日志无误后再把 JDY2_OPS_RBAC_ENFORCE 改 on 重跑本脚本"
  echo JDY2_36_DONE
else
  die "装好了，但自检没过（见上）。看 $OPS_ROOT/storage/logs、/var/log/nginx/jdy2-$OPS_NAME.error.log；修好后 bash $0 selftest"
fi
