#!/usr/bin/env bash
# 21：单据生成微服务（按规则从一张表单的记录 / 子表行生成另一张表单的记录；独立部署，不在上游 git 树里）
#     —— /opt/jdy2/docgen-service、库 jdy2_docgen（单独的数据库账号 jdy2_docgen，只对这一个库有权限）、
#        池 jdy2-docgen、127.0.0.1:9223、worker 由 /etc/cron.d/jdy2-docgen-worker 每分钟拉起。幂等，可反复跑。
#     前置：本地 .\push-dir.ps1 -Local docgen-service -Remote /opt/jdy2/docgen-service -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,.phpunit.result.cache,tests
#     跑完本脚本后要跑 apply-overlay.sh backend：网关 /api/v1/docgen/* 的转发、forms-service 的内部建单入口都在 overlay 里，
#     出站口令（jdy2.conf 的 JDY2_DOCGEN_INTERNAL_TOKEN）由它写进 forms / workflow / company-service 的 .env；
#     入站口令（JDY2_DOCGEN_GATEWAY_TOKEN，和出站口令分开，审计 Z-164）由它写进网关的 .env。
#     网关换成入站口令之前本服务仍认旧的共用口令；都换好以后把 jdy2.conf 的 JDY2_DOCGEN_GATEWAY_TOKEN_STRICT 改成 true 再跑一遍本脚本。
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-docgen.conf、/etc/nginx/conf.d/jdy2-docgen.conf、/etc/cron.d/jdy2-docgen-worker；不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_svc docgen   # jdy2-multihost: 单据生成只有一份（它的后台进程按顺序认领任务），在任务机上
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

DG_ROOT=$JDY2_ROOT/docgen-service
DG_PORT=${JDY2_DOCGEN_PORT:-9223}
DG_DB=${DB_PREFIX}docgen
DG_DB_USER=jdy2_docgen
DG_NAME=docgen
guard_path "$DG_ROOT"; guard_db "$DG_DB"
[[ -f "$DG_ROOT/artisan" ]] || die "缺 $DG_ROOT（先 push-dir）"
[[ "$DG_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_DOCGEN_PORT 只能用 92xx，现在是 $DG_PORT"

# ---- 0. jdy2.conf：端口、内部口令、数据库账号的口令（都只生成一次，不打印）------------------
grep -qE '^JDY2_DOCGEN_PORT=' "$JDY2_CONF" || printf 'JDY2_DOCGEN_PORT=%s\n' "$DG_PORT" >> "$JDY2_CONF"
ensure_conf_secret JDY2_DOCGEN_INTERNAL_TOKEN 32
# 入站口令单独一把：出站口令落在 forms / workflow / company 三个 .env 里，任何一处泄露都不该能冒充网关
ensure_conf_secret JDY2_DOCGEN_GATEWAY_TOKEN 32
ensure_conf_secret JDY2_DOCGEN_DB_PASS 24
chmod 600 "$JDY2_CONF"
load_conf

# ---- 1. 数据库 + 单独的账号 -----------------------------------------------------------
# 账号只对 jdy2_docgen 有权限：这个服务的代码就算出了漏洞，也碰不到平台别的库。口令是十六进制串，SQL 经标准输入交给 mysql。
mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$DG_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DG_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_DOCGEN_DB_PASS';
CREATE USER IF NOT EXISTS '$DG_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_DOCGEN_DB_PASS';
ALTER USER '$DG_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_DOCGEN_DB_PASS';
ALTER USER '$DG_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_DOCGEN_DB_PASS';
GRANT ALL ON \`$DG_DB\`.* TO '$DG_DB_USER'@'localhost';
GRANT ALL ON \`$DG_DB\`.* TO '$DG_DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
# jdy2-multihost: 多机时给内网来源补同样的账号和授权（单机什么都不做）
db_grant_extra_hosts "$DG_DB_USER" "$JDY2_DOCGEN_DB_PASS" "GRANT ALL ON \`$DG_DB\`.* TO '$DG_DB_USER'@'@HOST@'" || die "给内网来源建 $DG_DB_USER 账号失败"
others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$DG_DB_USER''@%' AND table_schema <> '$DG_DB'" || echo '?')
globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee LIKE '''$DG_DB_USER''@%' AND privilege_type <> 'USAGE'" || echo '?')
[[ "$others" == 0 && "$globals" == 0 ]] || die "账号 $DG_DB_USER 在别的库上有权限（库级 $others 项、全局 $globals 项），先查清楚"
log "库 $DG_DB、账号 $DG_DB_USER 就绪（账号只对这一个库有权限）"

# ---- 2. .env ----------------------------------------------------------------------
f="$DG_ROOT/.env"
[[ -f "$f" ]] || cp "$DG_ROOT/.env.example" "$f"
port_of() { local line; for line in "${APPS[@]}"; do set -- $line; [[ "$1" == "$name" ]] && echo "$2"; done; true; }
name=company; company_port=$(port_of); name=forms; forms_port=$(port_of); name=workflow; workflow_port=$(port_of)
set_env "$f" APP_NAME jdy2-docgen
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$DG_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST "$(db_host)"
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$DG_DB"
set_env "$f" DB_USERNAME "$DG_DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_DOCGEN_DB_PASS"
set_env "$f" CACHE_STORE file
cache_env "$f" docgen   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
set_env "$f" SESSION_DRIVER array
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" COMPANY_SERVICE_URL "$(svc_url company "${company_port:-9207}")"
set_env "$f" FORMS_SERVICE_URL "$(svc_url forms "${forms_port:-9202}")"
set_env "$f" WORKFLOW_SERVICE_URL "$(svc_url workflow "${workflow_port:-9203}")"   # 自动生成：问「最近结束的流程」（只读，overlay 加的内部入口）
set_env "$f" PLATFORM_CACHE_TTL 60
set_env "$f" DOCGEN_INTERNAL_TOKEN "$JDY2_DOCGEN_INTERNAL_TOKEN"
# X3 / 契约 23 E4：customer-stats 独立统计口令（只有 custops 与各源服务持有，网关不持有；apply-overlay.sh 也会写）
ensure_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32
set_env "$f" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
set_env "$f" DOCGEN_GATEWAY_TOKEN "$JDY2_DOCGEN_GATEWAY_TOKEN"
# 强制开关默认关：网关的 .env 由 apply-overlay.sh 写，它换成入站口令之前打开会让 /api/v1/docgen/* 全部 403
case "${JDY2_DOCGEN_GATEWAY_TOKEN_STRICT:-false}" in
  true|false) set_env "$f" DOCGEN_GATEWAY_TOKEN_STRICT "${JDY2_DOCGEN_GATEWAY_TOKEN_STRICT:-false}" ;;
  *) die "JDY2_DOCGEN_GATEWAY_TOKEN_STRICT 只能是 true 或 false" ;;
esac
# 平台服务之间的公共内部口令：这里只读不生成（它由 03-backend.sh / 08-ai-service.sh 生成，在这里另生成一把会和别的服务对不上）
if [[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]]; then
  set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
else
  warn "jdy2.conf 里没有 JDY2_INTERNAL_SERVICE_TOKEN：调平台服务时不带公共内部口令（对方打开强制开关之前不影响）"
fi
set_env "$f" DOCGEN_TRIGGER_RATE "${JDY2_DOCGEN_TRIGGER_RATE:-30}"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate ---------------------------------------------------
mkdir -p "$DG_ROOT/storage/logs" "$DG_ROOT/storage/app/private" "$DG_ROOT/storage/framework/"{cache/data,sessions,views} "$DG_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$DG_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$DG_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$DG_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
chown -R $RUN_USER:$RUN_GROUP "$DG_ROOT/storage" "$DG_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$DG_ROOT/storage" "$DG_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$DG_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$DG_ROOT" optimize:clear >/dev/null
artisan "$DG_ROOT" migrate --force > "$JDY2_LOG/migrate-docgen.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-docgen.log"; die "docgen migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-docgen.log" || true) 个已执行"
chown -R $RUN_USER:$RUN_GROUP "$DG_ROOT/storage" "$DG_ROOT/bootstrap/cache"
# 代码目录不让运行用户写（storage、bootstrap/cache 除外）
chown -R root:root "$DG_ROOT/app" "$DG_ROOT/config" "$DG_ROOT/routes" "$DG_ROOT/database" "$DG_ROOT/public" "$DG_ROOT/bootstrap/app.php" "$DG_ROOT/bootstrap/providers.php" 2>/dev/null || true
chmod -R go-w "$DG_ROOT/app" "$DG_ROOT/config" "$DG_ROOT/routes" "$DG_ROOT/database" "$DG_ROOT/public" 2>/dev/null || true

# ---- 4. php-fpm 池 + nginx 站点（只听 127.0.0.1）-------------------------------------
# 改 /etc 下的池文件和站点文件之前先存一份；php-fpm -t / nginx -t 不过，或者中途任何一步退出，都原样放回去（复核 R4 S-4）。
# 原先是先覆盖再校验，不过就 die：坏文件留在 /etc 里，之后谁 reload 一下（证书续期、别的脚本）全站受影响。
# 写法照 04-fpm-nginx.sh：用 trap 兜住所有退出路径；池已经按新配置 reload 过的话，还原后再 reload 一次回到旧池。
CONF_SNAP=$(mktemp -d /tmp/jdy2-21-snap.XXXXXX)
CONF_FILES=("/etc/php-fpm.d/jdy2-$DG_NAME.conf" "/etc/nginx/conf.d/jdy2-$DG_NAME.conf")
for _cf in "${CONF_FILES[@]}"; do [[ -f "$_cf" ]] && cp -a "$_cf" "$CONF_SNAP/$(basename "$(dirname "$_cf")")-$(basename "$_cf")"; done
CONF_DONE=0; FPM_RELOADED=0
conf_restore_on_exit() {
  local rc=$? cf bak
  (( CONF_DONE )) && return 0
  trap - EXIT
  warn "21 没有走完配置这一步（退出码 $rc）：还原本服务的 php-fpm 池文件和 nginx 站点文件"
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

pool="/etc/php-fpm.d/jdy2-$DG_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$DG_NAME  （第二套实例 5174 的单据生成微服务，/opt/jdy2/docgen-service）
; 由 /opt/jdy2/bin/21-docgen-service.sh 生成，别手改。
[jdy2-$DG_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$DG_NAME.sock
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
request_slowlog_timeout = 20s
slowlog = /var/log/php-fpm/jdy2-$DG_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$DG_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 120
php_admin_value[post_max_size] = 2M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm; FPM_RELOADED=1
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$DG_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$DG_NAME.sock ]] || die "池 jdy2-$DG_NAME socket 没起来"

# 上传目录不执行 PHP、index.php 以外的 .php 一律 404（04-fpm-nginx.sh 生成的公共片段，H 包约定每个 PHP 站点都 include）。
# 片段还没生成（04 没按新版跑过）时先不 include 并提醒：硬 include 一个不存在的文件会让 nginx -t 失败、整个站点起不来。
sec_php_inc=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then
  sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
else
  warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先按新版跑 04-fpm-nginx.sh，再重跑本脚本），本次站点配置未带上传目录防护"
fi
site="/etc/nginx/conf.d/jdy2-$DG_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$DG_NAME → php-fpm 池 jdy2-$DG_NAME（第二套实例的单据生成微服务，仅本机可达）
# 接口只由网关 8081 转发 /api/v1/docgen/*（带内部口令）；没有公开入口。
# 由 /opt/jdy2/bin/21-docgen-service.sh 生成，别手改。
upstream jdy2_${DG_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$DG_NAME.sock;
}
server {
$(jdy2_listen "$DG_PORT")
    server_name _;
    root $DG_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$DG_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$DG_NAME.error.log warn;
    client_max_body_size 2m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${DG_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${DG_NAME}_fpm; }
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
        fastcgi_pass jdy2_${DG_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    120s;
        fastcgi_read_timeout    120s;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx; sleep 1
CONF_DONE=1; trap - EXIT     # 两边都校验通过并 reload 了，之后的步骤失败不再还原配置
rm -rf "$CONF_SNAP"

# ---- 5. worker（cron + flock）------------------------------------------------------
# docgen:work 认领 dg_jobs 里排队的任务，跑 55 秒自己退出，下一分钟再起（代码更新后最多一分钟用上新的）。
worker="$JDY2_BIN/docgen-worker.sh"; guard_path "$worker"
cat > "$worker" <<EOF
#!/usr/bin/env bash
# jdy2 单据生成 worker。由 /etc/cron.d/jdy2-docgen-worker 每分钟拉起；参数是实例号，每个实例一把 flock 锁。
# 由 21-docgen-service.sh 生成，别手改。
n="\${1:-1}"
[[ "\$n" =~ ^[1-2]\$ ]] || exit 2
exec flock -n $JDY2_ROOT/run/docgen-worker-\$n.lock \\
  /usr/bin/php -d memory_limit=256M $DG_ROOT/artisan docgen:work --seconds=55 \\
  >> $JDY2_LOG/docgen-worker.log 2>&1
EOF
chmod 755 "$worker"
cron="/etc/cron.d/jdy2-docgen-worker"; guard_path "$cron"
{
  echo "# jdy2（5174）单据生成 worker —— 每分钟确保 1 个在跑（flock）。由 21-docgen-service.sh 生成，别手改。"
  echo "SHELL=/bin/bash"
  echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
  echo "CRON_TZ=Asia/Shanghai"
  echo "* * * * * $RUN_USER $worker 1"
} | cron_filter > "$cron"
chmod 644 "$cron"
# 锁文件目录归 root（见 lib.sh 的 ensure_run_lock）：不再把 $JDY2_ROOT/run 的属主改回运行用户（root 的 cron 锁也在这个目录，
# 目录可写就能把锁换成软链）；运行用户要用的锁文件在这里预先建好。
ensure_run_lock docgen-worker-1.lock
touch "$JDY2_LOG/docgen-worker.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/docgen-worker.log"

# ---- 6. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$DG_PORT/up") /health=$(http_code "http://127.0.0.1:$DG_PORT/health")"
log "配置：$(curl -s -m 5 "http://127.0.0.1:$DG_PORT/health")"
log "不带入站口令直连（应为 403）：$(http_code "http://127.0.0.1:$DG_PORT/api/v1/docgen/rules")"
log "对外端口上不应该有 $DG_PORT：$(ss -ltn 2>/dev/null | grep -E ":$DG_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
log "下一步：bash $JDY2_BIN/apply-overlay.sh backend（网关转发 + forms-service 内部建单入口 + 各处的口令）"
echo JDY2_21_DONE
