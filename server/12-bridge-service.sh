#!/usr/bin/env bash
# 12：身份桥微服务 bridge-service（普惠智巡 ↔ 津点云 5174：登录互通 + 组织单向推送；独立部署，不在上游 git 树里）
#     —— /opt/jdy2/bridge-service、库 jdy2_bridge、池 jdy2-bridge、127.0.0.1:9216；公网经 5174 前端站点 `location ^~ /bridge-api/` 去前缀反代。
#     幂等，可反复跑。
#     前置：本地 .\push-dir.ps1 -Local bridge-service -Remote /opt/jdy2/bridge-service -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,.phpunit.result.cache
#     密钥：/opt/jdy2/jdy2.conf 里的 JDY2_BRIDGE_INBOUND_SECRET（= 普惠智巡 Atlas 登记的 outbound B）、JDY2_BRIDGE_OUTBOUND_SECRET（= 它的 inbound A）
#           由人工生成填写（openssl rand -hex 32），本脚本只搬运到 .env，不生成、不打印；没填就先以“未配置”状态起服务（health 可看、landing/events 503）。
#           JDY2_BRIDGE_INTERNAL_TOKEN（bridge-service ↔ users-service 内部口令）没有则自动生成。
#     users-service 侧：overlay 的 BridgeTokenServiceProvider 提供 POST /api/v1/internal/bridge/issue-token（apply-overlay.sh 叠加 + 写 .env）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

BR_ROOT=$JDY2_ROOT/bridge-service
BR_PORT=${JDY2_BRIDGE_PORT:-9216}
BR_DB=${DB_PREFIX}bridge
BR_NAME=bridge
guard_path "$BR_ROOT"; guard_db "$BR_DB"
[[ -f "$BR_ROOT/artisan" ]] || die "缺 $BR_ROOT（先 push-dir）"

# ---- 0. jdy2.conf：端口 + 内部口令（两把对接密钥只读不生成） ------------------------------
grep -qE '^JDY2_BRIDGE_PORT=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_PORT=%s\n' "$BR_PORT" >> "$JDY2_CONF"
if ! grep -qE '^JDY2_BRIDGE_INTERNAL_TOKEN=.+' "$JDY2_CONF"; then
  printf 'JDY2_BRIDGE_INTERNAL_TOKEN=%s\n' "$(openssl rand -hex 24)" >> "$JDY2_CONF"; log "已生成 bridge ↔ users-service 内部口令（写入 jdy2.conf）"
fi
grep -qE '^JDY2_BRIDGE_INBOUND_SECRET=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_INBOUND_SECRET=\n' >> "$JDY2_CONF"
grep -qE '^JDY2_BRIDGE_OUTBOUND_SECRET=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_OUTBOUND_SECRET=\n' >> "$JDY2_CONF"
grep -qE '^JDY2_BRIDGE_PEER_BASE=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_PEER_BASE=https://snap1.diandianjfb.cn/api\n' >> "$JDY2_CONF"
grep -qE '^JDY2_BRIDGE_PEER_LANDING=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_PEER_LANDING=https://snap1.diandianjfb.cn/partner/sso/landing\n' >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
load_conf
in_len=${#JDY2_BRIDGE_INBOUND_SECRET}; out_len=${#JDY2_BRIDGE_OUTBOUND_SECRET}
(( in_len > 0 )) || warn "jdy2.conf 里 JDY2_BRIDGE_INBOUND_SECRET 为空：普惠智巡签的 assertion / webhook 暂时验不了（填好后重跑本脚本）"
(( out_len > 0 )) || warn "jdy2.conf 里 JDY2_BRIDGE_OUTBOUND_SECRET 为空：津点云 → 普惠智巡 出站登录暂时不可用（填好后重跑本脚本）"
[[ -n "$JDY2_BRIDGE_INBOUND_SECRET" && "$JDY2_BRIDGE_INBOUND_SECRET" == "$JDY2_BRIDGE_OUTBOUND_SECRET" ]] && warn "两把密钥相同！方案要求 A ≠ B"

# ---- 1. 数据库 --------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$BR_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$BR_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$BR_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $BR_DB 就绪"

# ---- 2. .env ----------------------------------------------------------------------
f="$BR_ROOT/.env"
[[ -f "$f" ]] || cp "$BR_ROOT/.env.example" "$f"
set_env "$f" APP_NAME jdy2-bridge
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$BR_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST "$(db_host)"
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$BR_DB"
set_env "$f" DB_USERNAME "$DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
set_env "$f" CACHE_STORE file
cache_env "$f" bridge   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
set_env "$f" SESSION_DRIVER array
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" BRIDGE_SELF_CODE "${JDY2_BRIDGE_SELF_CODE:-jdy2}"
set_env "$f" BRIDGE_PEER_CODE "${JDY2_BRIDGE_PEER_CODE:-yinhuan-bridge}"
set_env "$f" BRIDGE_PEER_BASE "$JDY2_BRIDGE_PEER_BASE"
set_env "$f" BRIDGE_PEER_LANDING "$JDY2_BRIDGE_PEER_LANDING"
set_env "$f" BRIDGE_INBOUND_SECRET "$JDY2_BRIDGE_INBOUND_SECRET"
set_env "$f" BRIDGE_OUTBOUND_SECRET "$JDY2_BRIDGE_OUTBOUND_SECRET"
set_env "$f" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
set_env "$f" BRIDGE_AUTO_PROVISION "${JDY2_BRIDGE_AUTO_PROVISION:-true}"
set_env "$f" BRIDGE_ALLOW_SUPER_ADMIN "${JDY2_BRIDGE_ALLOW_SUPER_ADMIN:-false}"
# 审计 Z-027 / Z-028 / Z-095 / Z-097：下面这些每次都按 jdy2.conf（没写就按安全默认值）覆盖 .env——
# 服务器上旧 .env 里 BRIDGE_AUTO_LINK_TENANT=true、开通套餐填的是无限套餐，不覆盖的话重跑脚本也改不掉。
#   JDY2_BRIDGE_AUTO_LINK_TENANT        默认 false；打开后也只认 JDY2_BRIDGE_AUTO_LINK_COMPANY_IDS（逗号分隔）里的企业
#   JDY2_BRIDGE_SSO_REQUIRE_MAPPING     默认 true：SSO 登录已有账号要有成员映射
#   JDY2_BRIDGE_SSO_ALLOW_PRIVILEGED    默认 false：企业超管 / 创建者不能从对端 SSO 直登
#   JDY2_BRIDGE_PROVISION_PLAN_ID       默认空 = 上游默认试用套餐（不要填无限套餐）
#   JDY2_BRIDGE_PLAN_MISSING_LOCK_DAYS  默认 3：已绑定企业超过这么多天没收到套餐快照即锁定
#   JDY2_BRIDGE_HMAC_REQUIRE_NONCE      默认 false：确认对端每次都带 X-Bridge-Nonce 后再开
#   JDY2_BRIDGE_HMAC_NONCE_IN_CANONICAL 默认 false：要和对端同时改
#   JDY2_BRIDGE_ASSERTION_SECRET / JDY2_BRIDGE_HMAC_SECRET  默认空 = 都用入站密钥
set_env "$f" BRIDGE_AUTO_LINK_TENANT "${JDY2_BRIDGE_AUTO_LINK_TENANT:-false}"
set_env "$f" BRIDGE_AUTO_LINK_COMPANY_IDS "${JDY2_BRIDGE_AUTO_LINK_COMPANY_IDS:-}"
set_env "$f" BRIDGE_PLATFORM_COMPANY_IDS "${JDY2_BRIDGE_PLATFORM_COMPANY_IDS:-1}"
set_env "$f" BRIDGE_SSO_REQUIRE_MAPPING "${JDY2_BRIDGE_SSO_REQUIRE_MAPPING:-true}"
set_env "$f" BRIDGE_SSO_ALLOW_PRIVILEGED "${JDY2_BRIDGE_SSO_ALLOW_PRIVILEGED:-false}"
set_env "$f" BRIDGE_PROVISION_PLAN_ID "${JDY2_BRIDGE_PROVISION_PLAN_ID:-}"
set_env "$f" BRIDGE_PLAN_MISSING_LOCK_DAYS "${JDY2_BRIDGE_PLAN_MISSING_LOCK_DAYS:-3}"
set_env "$f" BRIDGE_HMAC_REQUIRE_NONCE "${JDY2_BRIDGE_HMAC_REQUIRE_NONCE:-false}"
set_env "$f" BRIDGE_HMAC_NONCE_IN_CANONICAL "${JDY2_BRIDGE_HMAC_NONCE_IN_CANONICAL:-false}"
# 复核 R4 S-5：这两把密钥 conf 里没写就不动 .env——线上 .env 里如果手工配过，被写成空会和对端的签名对不上。
# 要清空请直接改 .env（或在 conf 里写成和入站密钥相同的值）
if [[ -n "${JDY2_BRIDGE_ASSERTION_SECRET:-}" ]]; then set_env "$f" BRIDGE_ASSERTION_SECRET "$JDY2_BRIDGE_ASSERTION_SECRET"; fi
if [[ -n "${JDY2_BRIDGE_HMAC_SECRET:-}" ]]; then set_env "$f" BRIDGE_HMAC_SECRET "$JDY2_BRIDGE_HMAC_SECRET"; fi
[[ "${JDY2_BRIDGE_AUTO_LINK_TENANT:-false}" == true ]] && warn "JDY2_BRIDGE_AUTO_LINK_TENANT=true：只应在联调期使用（白名单：${JDY2_BRIDGE_AUTO_LINK_COMPANY_IDS:-空}）"
set_env "$f" BRIDGE_PUBLIC_PREFIX /bridge-api
set_env "$f" BRIDGE_PUBLIC_BASE "${JDY2_BRIDGE_PUBLIC_BASE:-$PUBLIC_BASE}"
set_env "$f" VUEWEB_HOME /
# 平台内网地址：users / company 池端口取 lib.sh APPS，网关 8081
users_port=$(for line in "${APPS[@]}"; do set -- $line; [[ "$1" == users ]] && echo "$2"; done; true)
company_port=$(for line in "${APPS[@]}"; do set -- $line; [[ "$1" == company ]] && echo "$2"; done; true)
set_env "$f" USERS_SERVICE_URL "$(svc_url users "${users_port:-9206}")"
set_env "$f" COMPANY_SERVICE_URL "$(svc_url company "${company_port:-9207}")"
# 平台服务之间的公共内部口令（修复计划 2.1）：本服务调 users / company 时带 X-Internal-Service-Token。
# 值与 03-backend.sh / apply-overlay.sh 写给 users、company 的是同一个 jdy2.conf 键；没有就生成一次（幂等，已有则不动）
ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN
set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
set_env "$f" GATEWAY_URL "$(svc_url gateway "$GW_PORT")"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"
log ".env 已写（inbound 密钥长度 $in_len、outbound 密钥长度 $out_len、内部口令长度 ${#JDY2_BRIDGE_INTERNAL_TOKEN}）"

# ---- 3. composer / key / migrate --------------------------------------------------
mkdir -p "$BR_ROOT/storage/logs" "$BR_ROOT/storage/app/private" "$BR_ROOT/storage/framework/"{cache,sessions,views} "$BR_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$BR_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$BR_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$BR_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
chown -R $RUN_USER:$RUN_GROUP "$BR_ROOT/storage" "$BR_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$BR_ROOT/storage" "$BR_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$BR_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$BR_ROOT" optimize:clear >/dev/null
artisan "$BR_ROOT" migrate --force > "$JDY2_LOG/migrate-bridge.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-bridge.log"; die "bridge migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-bridge.log" || true) 个已执行"
chown -R $RUN_USER:$RUN_GROUP "$BR_ROOT/storage" "$BR_ROOT/bootstrap/cache"

# ---- 4. php-fpm 池 + nginx 站点 ---------------------------------------------------
# ---- 配置快照与还原（最终验收 R5 / R4 S-4，写法同 04-fpm-nginx.sh）-------------------------------
#   下面要改写 php-fpm 池和 nginx 站点文件。nginx -t / php-fpm -t 校验的是「/etc 里现在的整套配置」，没法先校验一个临时文件再替换，
#   所以做法是：改写每个文件之前先存一份原样（原来没有就记「没有」），校验不过或脚本中途退出时由 EXIT trap 原样放回。
#   原先校验不过只是「不 reload」，坏文件留在 /etc 里，之后谁 reload 一下（证书续期、别的脚本）这个站点甚至整个 nginx 就起不来。
CFG_SNAP=$(mktemp -d /tmp/jdy2-12-snap.XXXXXX)
CFG_FILES=(); CFG_ARMED=0; CFG_FPM_RELOADED=0
cfg_key() { printf '%s' "$1" | tr '/' '_'; }
cfg_track() {   # cfg_track <文件>：改写之前调用
  local f="$1" key; guard_path "$f"; key=$(cfg_key "$f")
  if [[ -e "$f" ]]; then cp -a "$f" "$CFG_SNAP/$key"; else : > "$CFG_SNAP/$key.absent"; fi
  CFG_FILES+=("$f"); CFG_ARMED=1
}
cfg_on_exit() {
  local rc=$? f key
  (( CFG_ARMED )) || return 0
  trap - EXIT
  warn "配置没有通过校验或脚本中途退出（退出码 $rc）：把本次改写的配置文件还原"
  for f in ${CFG_FILES[@]+"${CFG_FILES[@]}"}; do
    key=$(cfg_key "$f")
    if [[ -e "$CFG_SNAP/$key.absent" ]]; then rm -f "$f"; warn "  已删除本次新建的 $f"
    elif [[ -e "$CFG_SNAP/$key" ]]; then cp -a "$CFG_SNAP/$key" "$f"; warn "  已还原 $f"; fi
  done
  # 池已经按新配置 reload 过的话，还原之后再 reload 一次回到旧池
  if (( CFG_FPM_RELOADED )) && php-fpm -t >/dev/null 2>&1; then systemctl reload php-fpm || true; warn "  php-fpm 已按还原后的配置 reload"; fi
  warn "  快照留在 $CFG_SNAP 备查"
  exit "$rc"
}
trap cfg_on_exit EXIT
cfg_commit() {   # 两边都校验通过并 reload 之后调用：之后的失败不再还原配置
  CFG_ARMED=0; CFG_FILES=(); trap - EXIT
  [[ "$CFG_SNAP" == /tmp/jdy2-12-snap.* ]] && rm -rf "$CFG_SNAP"
  return 0
}

pool="/etc/php-fpm.d/jdy2-$BR_NAME.conf"; guard_path "$pool"
cfg_track "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$BR_NAME  （第二套实例 5174 的身份桥微服务 /opt/jdy2/bridge-service）
; 由 /opt/jdy2/bin/12-bridge-service.sh 生成，别手改。
[jdy2-$BR_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$BR_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 120s
request_slowlog_timeout = 30s
slowlog = /var/log/php-fpm/jdy2-$BR_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$BR_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 120
php_admin_value[upload_max_filesize] = 2M
php_admin_value[post_max_size] = 4M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
if ! php-fpm -t >/dev/null 2>&1; then php-fpm -t || true; die "php-fpm 配置校验失败，未 reload（改写的配置会被还原）"; fi
systemctl reload php-fpm; CFG_FPM_RELOADED=1
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$BR_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$BR_NAME.sock ]] || die "池 jdy2-$BR_NAME socket 没起来"

# H 包约定：每个 Laravel 站点都 include 公共片段 jdy2-sec-php.inc（/storage/ 只当静态文件出、index.php 以外的 .php 一律 404）。
# 片段由 04-fpm-nginx.sh 生成；还没生成时不能硬 include（nginx -t 会失败），先跳过并提醒
SEC_PHP_INC=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then SEC_PHP_INC="include /etc/nginx/conf.d/jdy2-sec-php.inc;"; else warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先跑 04-fpm-nginx.sh 再重跑本脚本），本站点暂时没有上传目录防护"; fi
site="/etc/nginx/conf.d/jdy2-$BR_NAME.conf"; guard_path "$site"
cfg_track "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$BR_NAME → php-fpm 池 jdy2-$BR_NAME（第二套实例的身份桥微服务，仅本机可达）
# 公网入口是 5174 前端站点的 location ^~ /bridge-api/（去前缀反代到这里）。
# 由 /opt/jdy2/bin/12-bridge-service.sh 生成，别手改。
upstream jdy2_${BR_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$BR_NAME.sock;
}
server {
$(jdy2_listen "$BR_PORT")
    server_name _;
    root $BR_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$BR_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$BR_NAME.error.log warn;
    client_max_body_size 4m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${BR_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${BR_NAME}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    $SEC_PHP_INC
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${BR_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    120s;
        fastcgi_read_timeout    120s;
        fastcgi_buffering off;
        fastcgi_request_buffering off;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
if ! nginx -t >/dev/null 2>&1; then nginx -t || true; die "nginx 配置校验失败，未 reload（改写的配置会被还原）"; fi
systemctl reload nginx; sleep 1
cfg_commit

# ---- 5. users-service：内部口令 + overlay 的 issue-token 路由 -------------------------
users_root="$JDY2_BE/services/users-service"
if [[ -f "$users_root/.env" ]]; then
  set_env "$users_root/.env" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
  artisan "$users_root" optimize:clear >/dev/null 2>&1 || true
  log "users-service .env：BRIDGE_INTERNAL_TOKEN 已写"
else
  warn "没找到 users-service .env（$users_root/.env），BRIDGE_INTERNAL_TOKEN 要手工加"
fi
if [[ -f "$JDY2_BIN/apply-overlay.sh" ]]; then
  log "叠 overlay（users-service BridgeTokenServiceProvider）"
  # 复核 R4 S-5：这里调的是 $JDY2_BIN 里已部署的那份 apply-overlay，它失败不应该让身份桥的部署半途中断（后面还有 cron 和自检）
  bash "$JDY2_BIN/apply-overlay.sh" backend | tail -3 || warn "apply-overlay.sh backend 失败：users-service 的 issue-token 路由可能没叠上，单独重跑 apply-overlay.sh 排查"
fi
if ! grep -q 'location \^~ /bridge-api/' /etc/nginx/conf.d/jdy2-front.conf 2>/dev/null; then
  log "5174 前端站点还没有 /bridge-api/ 入口，重跑 04-fpm-nginx.sh（幂等，只 reload）"
  bash "$JDY2_BIN/04-fpm-nginx.sh" | tail -3
fi

# ---- 6. 定时清理（jti / ticket / 旧事件）----------------------------------------------
cron="/etc/cron.d/jdy2-bridge-purge"; guard_path "$cron"
cron_filter > "$cron" <<EOF
# jdy2 身份桥：每小时清过期 jti / ticket / 旧事件（由 12-bridge-service.sh 生成）
CRON_TZ=Asia/Shanghai
17 * * * * $RUN_USER cd $BR_ROOT && php artisan bridge:purge >> $BR_ROOT/storage/logs/purge.log 2>&1
EOF
chmod 644 "$cron"

# ---- 7. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$BR_PORT/up") /health=$(http_code "http://127.0.0.1:$BR_PORT/health")"
# 审计 Z-158：/health 只回状态；运行开关在 /admin/health（要内部口令，需要时人工带 X-Internal-Token 去看）
# 审计 Z-052：限流器定义曾被编码损坏的注释吞掉，/health 仍 200、php -l 也过，只有走到带 throttle 的路由才 500。
#             所以这里直接断言这两条路由不是 5xx，是的话让脚本失败，别带着坏文件上线
ping_code=$(http_code "http://127.0.0.1:$BR_PORT/bridge/v1/ping"); land_code=$(http_code "http://127.0.0.1:$BR_PORT/sso/landing")
[[ "$ping_code" =~ ^5 && "$ping_code" != 503 ]] && die "bridge /bridge/v1/ping 返回 $ping_code（应 401；500 多半是 app/Providers/AppServiceProvider.php 被编码损坏，按 UTF-8 原样重推）"
[[ "$land_code" =~ ^5 ]] && die "bridge /sso/landing 返回 $land_code（应 400；500 多半是 app/Providers/AppServiceProvider.php 被编码损坏，按 UTF-8 原样重推）"
grep -q "RateLimiter::for('sso'" "$BR_ROOT/app/Providers/AppServiceProvider.php" && ! LC_ALL=C grep -q '[^[:print:][:space:]]' "$BR_ROOT/app/Providers/AppServiceProvider.php" \
  || warn "AppServiceProvider.php 里出现了非 ASCII 字节（仓库版本是纯 ASCII）：文件可能在推送时被转码，重推"
log "公网入口：$FRONT_PORT/bridge-api/health=$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/health")   无签名 ping 应 401（密钥未填时 503）：$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/bridge/v1/ping")   无票落地页应 400：$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/sso/landing")"
log "users-service issue-token（无口令应 403）：$(curl -s -o /dev/null -m 10 -w '%{http_code}' -X POST "http://127.0.0.1:${users_port:-9206}/api/v1/internal/bridge/issue-token" -H 'Accept: application/json' || true)"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
echo JDY2_12_DONE
