#!/usr/bin/env bash
# 09：WebOffice 微服务（WPS WebOffice 开放平台接入；独立部署，不在上游 git 树里）
#     —— /opt/jdy2/weboffice-service、库 jdy2_weboffice、池 jdy2-weboffice、127.0.0.1:9214。幂等，可反复跑。
#     前置：本地 .\push-dir.ps1 -Local weboffice-service -Remote /opt/jdy2/weboffice-service -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git
#     WPS 应用凭据：写在 /opt/jdy2/jdy2.conf 里的 JDY2_WPS_APP_ID / JDY2_WPS_APP_SECRET（控制台 solution.wps.cn → 应用管理），
#     本脚本只搬到 .env，不打印。没填就先把服务跑起来（/config 会报 enabled=false），填好后重跑本脚本即可。
#     网关侧：给 newcube/backend/.env 加 ATOMIC_WEBOFFICE_URL，并把 /wps/ 直通加进 5174 前端站点（重跑 04 的 render_front）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

WO_ROOT=$JDY2_ROOT/weboffice-service
WO_PORT=${JDY2_WEBOFFICE_PORT:-9214}
WO_DB=${DB_PREFIX}weboffice
WO_NAME=weboffice
guard_path "$WO_ROOT"; guard_db "$WO_DB"
[[ -f "$WO_ROOT/artisan" ]] || die "缺 $WO_ROOT（先 push-dir）"

# ---- 0. jdy2.conf：端口 / 凭据占位 --------------------------------------------------
grep -qE '^JDY2_WEBOFFICE_PORT=' "$JDY2_CONF" || printf 'JDY2_WEBOFFICE_PORT=%s\n' "$WO_PORT" >> "$JDY2_CONF"
grep -qE '^JDY2_WPS_APP_ID=' "$JDY2_CONF" || printf 'JDY2_WPS_APP_ID=\n' >> "$JDY2_CONF"
grep -qE '^JDY2_WPS_APP_SECRET=' "$JDY2_CONF" || printf 'JDY2_WPS_APP_SECRET=\n' >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
# 网关 → 本服务的内部口令（审计 Z-006 / Z-090）：jdy2.conf 里没有就生成一次，绝不打印。
# 网关侧的同名键由 apply-overlay.sh 写进网关 .env；两边都就位、日志里不再有 gateway_token.not_enforced 告警后，
# 再把 jdy2.conf 的 JDY2_GATEWAY_TOKEN_ENFORCE 改成 true 并重跑本脚本。
ensure_conf_secret JDY2_GATEWAY_INTERNAL_TOKEN
grep -qE '^JDY2_GATEWAY_TOKEN_ENFORCE=' "$JDY2_CONF" || printf 'JDY2_GATEWAY_TOKEN_ENFORCE=false\n' >> "$JDY2_CONF"
load_conf
[[ -n "${JDY2_WPS_APP_ID:-}" && -n "${JDY2_WPS_APP_SECRET:-}" ]] || warn "jdy2.conf 里 JDY2_WPS_APP_ID / JDY2_WPS_APP_SECRET 还是空的，服务会以「未配置」状态运行"

# ---- 1. 数据库 --------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$WO_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$WO_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$WO_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $WO_DB 就绪"

# ---- 2. .env ----------------------------------------------------------------------
f="$WO_ROOT/.env"
[[ -f "$f" ]] || cp "$WO_ROOT/.env.example" "$f"
set_env "$f" APP_NAME jdy2-weboffice
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$WO_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST "$(db_host)"
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$WO_DB"
set_env "$f" DB_USERNAME "$DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
set_env "$f" CACHE_STORE file
cache_env "$f" weboffice   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
set_env "$f" SESSION_DRIVER file
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" WPS_APP_ID "${JDY2_WPS_APP_ID:-}"
set_env "$f" WPS_APP_SECRET "${JDY2_WPS_APP_SECRET:-}"
set_env "$f" WPS_ENDPOINT "${JDY2_WPS_ENDPOINT:-https://o.wpsgo.com}"
set_env "$f" WPS_SIGNATURE_ENABLED true
set_env "$f" WPS_SIGNATURE_SKEW_SECONDS 900
set_env "$f" WEBOFFICE_PUBLIC_BASE "${JDY2_WEBOFFICE_PUBLIC_BASE:-$PUBLIC_BASE/wps}"
set_env "$f" WEBOFFICE_TOKEN_TTL 7200
set_env "$f" WEBOFFICE_LINK_TTL 1800
set_env "$f" WEBOFFICE_MAX_FILE_MB 50
# 拉取白名单现在连端口一起比（Z-055）：不写端口只放行 80/443，所以把 IP 入口的前端端口单独列出来
# 本机地址取不到（lib.sh 落到 127.0.0.1）时不把回环写进白名单（写了也会被服务侧当内网拒掉，只会误导人），
# 只留域名并提醒去 jdy2.conf 填 JDY2_PUBLIC_HOST（复核 R4 S-10：以前这里会写进一台别的机器的 IP）。
wo_allow="${PUBLIC_DOMAIN:-}"
if [[ "$PUBLIC_HOST" != 127.0.0.1 && -n "$PUBLIC_HOST" ]]; then
  wo_allow="$PUBLIC_HOST,$PUBLIC_HOST:$FRONT_PORT${PUBLIC_DOMAIN:+,$PUBLIC_DOMAIN}"
else
  warn "PUBLIC_HOST 没有可用的本机地址，在线文档的拉取白名单只含域名（${PUBLIC_DOMAIN:-空}）；请在 jdy2.conf 填 JDY2_PUBLIC_HOST 后重跑"
fi
set_env "$f" WEBOFFICE_FETCH_ALLOW_HOSTS "$wo_allow"
set_env "$f" GATEWAY_URL "$(svc_url gateway "$GW_PORT")"
set_env "$f" GATEWAY_INTERNAL_TOKEN "$JDY2_GATEWAY_INTERNAL_TOKEN"
# X3 / 契约 23 E4：customer-stats 独立统计口令（只有 custops 与各源服务持有，网关不持有；apply-overlay.sh 也会写）
ensure_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32
set_env "$f" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
set_env "$f" GATEWAY_TOKEN_ENFORCE "${JDY2_GATEWAY_TOKEN_ENFORCE:-false}"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate --------------------------------------------------
# push-dir 不带 storage / bootstrap/cache，先把目录建出来（package:discover 要写 bootstrap/cache）
mkdir -p "$WO_ROOT/storage/logs" "$WO_ROOT/storage/app/private" "$WO_ROOT/storage/framework/"{cache,sessions,views} "$WO_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$WO_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$WO_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$WO_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
chown -R $RUN_USER:$RUN_GROUP "$WO_ROOT/storage" "$WO_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$WO_ROOT/storage" "$WO_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$WO_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$WO_ROOT" optimize:clear >/dev/null
artisan "$WO_ROOT" migrate --force > "$JDY2_LOG/migrate-weboffice.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-weboffice.log"; die "weboffice migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-weboffice.log" || true) 个已执行"
chown -R $RUN_USER:$RUN_GROUP "$WO_ROOT/storage" "$WO_ROOT/bootstrap/cache"

# ---- 4. php-fpm 池 + nginx 站点 ---------------------------------------------------
# 改 /etc 下的池文件和站点文件之前先存一份；php-fpm -t / nginx -t 不过，或者中途任何一步退出，都原样放回去（复核 R4 S-4）。
# 原先是先覆盖再校验，不过就 die：坏文件留在 /etc 里，之后谁 reload 一下（证书续期、别的脚本）全站受影响。
# 写法照 04-fpm-nginx.sh：用 trap 兜住所有退出路径；池已经按新配置 reload 过的话，还原后再 reload 一次回到旧池。
CONF_SNAP=$(mktemp -d /tmp/jdy2-09-snap.XXXXXX)
CONF_FILES=("/etc/php-fpm.d/jdy2-$WO_NAME.conf" "/etc/nginx/conf.d/jdy2-$WO_NAME.conf")
for _cf in "${CONF_FILES[@]}"; do [[ -f "$_cf" ]] && cp -a "$_cf" "$CONF_SNAP/$(basename "$(dirname "$_cf")")-$(basename "$_cf")"; done
CONF_DONE=0; FPM_RELOADED=0
conf_restore_on_exit() {
  local rc=$? cf bak
  (( CONF_DONE )) && return 0
  trap - EXIT
  warn "09 没有走完配置这一步（退出码 $rc）：还原本服务的 php-fpm 池文件和 nginx 站点文件"
  for cf in "${CONF_FILES[@]}"; do
    bak="$CONF_SNAP/$(basename "$(dirname "$cf")")-$(basename "$cf")"
    # 原来有就放回原样；原来没有（第一次部署）就把这次写的删掉
    if [[ -f "$bak" ]]; then cp -a "$bak" "$cf"; else rm -f "$cf"; fi
  done
  if (( FPM_RELOADED )) && php-fpm -t >/dev/null 2>&1; then systemctl reload php-fpm || true; warn "php-fpm 已按还原后的配置 reload"; fi
  warn "快照留在 $CONF_SNAP 备查"
  exit "$rc"
}
trap conf_restore_on_exit EXIT

pool="/etc/php-fpm.d/jdy2-$WO_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$WO_NAME  （第二套实例 5174 的 WebOffice 微服务，/opt/jdy2/weboffice-service）
; 由 /opt/jdy2/bin/09-weboffice-service.sh 生成，别手改。
[jdy2-$WO_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$WO_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 300s
request_slowlog_timeout = 30s
slowlog = /var/log/php-fpm/jdy2-$WO_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$WO_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 300
php_admin_value[upload_max_filesize] = 60M
php_admin_value[post_max_size] = 60M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm; FPM_RELOADED=1
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$WO_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$WO_NAME.sock ]] || die "池 jdy2-$WO_NAME socket 没起来"

# 上传目录不执行 PHP、index.php 以外的 .php 一律 404（04-fpm-nginx.sh 生成的公共片段，H 包约定每个 PHP 站点都 include）。
# 片段还没生成（04 没按新版跑过）时先不 include 并提醒：硬 include 一个不存在的文件会让 nginx -t 失败、整个站点起不来。
sec_php_inc=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then
  sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
else
  warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先按新版跑 04-fpm-nginx.sh，再重跑本脚本），本次站点配置未带上传目录防护"
fi
site="/etc/nginx/conf.d/jdy2-$WO_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$WO_NAME → php-fpm 池 jdy2-$WO_NAME（第二套实例的 WebOffice 微服务，仅本机可达）
# 业务接口由网关 8081 透传 /api/v1/weboffice/*；WPS 回调由 5174 前端站点 /wps/ 直通到这里。
# 由 /opt/jdy2/bin/09-weboffice-service.sh 生成，别手改。
upstream jdy2_${WO_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$WO_NAME.sock;
}
server {
$(jdy2_listen "$WO_PORT")
    server_name _;
    root $WO_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$WO_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$WO_NAME.error.log warn;
    client_max_body_size 60m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${WO_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${WO_NAME}_fpm; }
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
        fastcgi_pass jdy2_${WO_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    300s;
        fastcgi_read_timeout    300s;
        fastcgi_buffering off;
        fastcgi_request_buffering off;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx; sleep 1
CONF_DONE=1; trap - EXIT     # 两边都校验通过并 reload 了，之后的步骤失败不再还原配置
rm -rf "$CONF_SNAP"

# ---- 5. 网关：ATOMIC_WEBOFFICE_URL + 5174 前端站点 /wps/ 直通 ----------------------
gw_env="$JDY2_BE/backend/.env"
if [[ -f "$gw_env" ]]; then
  set_env "$gw_env" ATOMIC_WEBOFFICE_URL "$(svc_url weboffice "$WO_PORT")"
  artisan "$JDY2_BE/backend" config:clear >/dev/null 2>&1 || true
  log "网关 .env：ATOMIC_WEBOFFICE_URL=http://127.0.0.1:$WO_PORT"
else
  warn "没找到网关 .env（$gw_env），ATOMIC_WEBOFFICE_URL 要手工加"
fi
if ! grep -q 'location \^~ /wps/' /etc/nginx/conf.d/jdy2-front.conf 2>/dev/null; then
  log "5174 前端站点还没有 /wps/ 直通，重跑 04-fpm-nginx.sh（幂等，只 reload）"
  bash "$JDY2_BIN/04-fpm-nginx.sh" | tail -3
fi

# ---- 5b. 定时清理（过期 token / 上传槽 / 暂存文件，Z-162）--------------------------
cron="/etc/cron.d/jdy2-weboffice-purge"; guard_path "$cron"
cron_filter > "$cron" <<EOF
# jdy2 WebOffice：每小时清过期 token、没走完的上传槽和暂存文件（由 09-weboffice-service.sh 生成）
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
23 * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh weboffice-purge -d $WO_ROOT -- php artisan weboffice:purge >> $WO_ROOT/storage/logs/purge.log 2>&1
EOF
chmod 644 "$cron"

# ---- 6. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$WO_PORT/up") /health=$(http_code "http://127.0.0.1:$WO_PORT/health")  via 5174 /wps/health=$(http_code "http://127.0.0.1:$FRONT_PORT/wps/health")"
log "配置：$(curl -s -m 5 "http://127.0.0.1:$WO_PORT/health")"
log "网关透传（应为 401，说明路由在、鉴权在）：$(http_code "http://127.0.0.1:$GW_PORT/api/v1/weboffice/config")"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
echo JDY2_09_DONE
