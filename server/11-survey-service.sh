#!/usr/bin/env bash
# 11：问卷微服务（问卷星式可视化问卷；独立部署，不在上游 git 树里）
#     —— /opt/jdy2/survey-service、库 jdy2_survey、池 jdy2-survey、127.0.0.1:9215；H5 填写页构建到 survey-service/h5/dist，
#        由 5174 前端站点 `location ^~ /s/` 直接静态服务（短链 <公网地址>/s/<code>）。幂等，可反复跑。
#     前置：本地 .\push-dir.ps1 -Local survey-service -Remote /opt/jdy2/survey-service -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,h5/node_modules,h5/dist
#     网关侧：newcube/backend/.env 加 ATOMIC_SURVEY_URL / SURVEY_MENU_INJECT（apply-overlay.sh 也会写），
#            /api/v1/survey/*（鉴权）与 /api/v1/survey-public/*（公开）由 overlay 的 SurveyBridgeServiceProvider 透传。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

SV_ROOT=$JDY2_ROOT/survey-service
SV_PORT=${JDY2_SURVEY_PORT:-9215}
SV_DB=${DB_PREFIX}survey
SV_NAME=survey
guard_path "$SV_ROOT"; guard_db "$SV_DB"
[[ -f "$SV_ROOT/artisan" ]] || die "缺 $SV_ROOT（先 push-dir）"
[[ -f "$SV_ROOT/h5/package.json" ]] || die "缺 $SV_ROOT/h5（push-dir 没带上 h5 目录？）"

# ---- 0. jdy2.conf：端口 --------------------------------------------------------------
grep -qE '^JDY2_SURVEY_PORT=' "$JDY2_CONF" || printf 'JDY2_SURVEY_PORT=%s\n' "$SV_PORT" >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
load_conf

# ---- 1. 数据库 --------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$SV_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$SV_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$SV_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $SV_DB 就绪"

# ---- 2. .env ----------------------------------------------------------------------
f="$SV_ROOT/.env"
[[ -f "$f" ]] || cp "$SV_ROOT/.env.example" "$f"
set_env "$f" APP_NAME jdy2-survey
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$SV_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST "$(db_host)"
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$SV_DB"
set_env "$f" DB_USERNAME "$DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
set_env "$f" CACHE_STORE file
cache_env "$f" survey   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
set_env "$f" SESSION_DRIVER file
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" SURVEY_PUBLIC_BASE "${JDY2_SURVEY_PUBLIC_BASE:-$PUBLIC_BASE/s}"
set_env "$f" SURVEY_MAX_FILE_MB 10
set_env "$f" SURVEY_MAX_FILES_PER_QUESTION 5
set_env "$f" SURVEY_PUBLIC_RATE_PER_MINUTE 60
# 权限等级来自 company-service（jdy2 实例的 company 池端口，见 lib.sh APPS）
company_port=$(for line in "${APPS[@]}"; do set -- $line; [[ "$1" == company ]] && echo "$2"; done; true)
set_env "$f" COMPANY_SERVICE_URL "$(svc_url company "${company_port:-9207}")"
# 平台服务之间的公共内部口令（修复计划 2.1）：本服务调 company 时带 X-Internal-Service-Token。
# 值与 03-backend.sh / apply-overlay.sh 写给 users、company 的是同一个 jdy2.conf 键；没有就生成一次（幂等，已有则不动）
ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN
set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
# X3 / 契约 23 E4：customer-stats 独立统计口令（只有 custops 与各源服务持有，网关不持有；apply-overlay.sh 也会写）
ensure_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32
set_env "$f" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
# jdy2-admin: FD4（X5 平台写操作审计 → log-service，jdy-log-client；契约 23 E1 / E4）：口令优先用本来源专属的 JDY2_LOG_TOKEN_SURVEY
#   （31-log-service.sh issue-token survey 发），没发时退回共享口令（只在 JDY2_LOG_SHARED_TOKEN_MODE=compat 时有效）；都没有 = 审计只进本地 outbox，不影响业务。
set_env "$f" LOG_SERVICE_URL "$(svc_url log "${JDY2_LOG_PORT:-9231}")"
set_env "$f" LOG_INTERNAL_TOKEN "${JDY2_LOG_TOKEN_SURVEY:-${JDY2_LOG_INTERNAL_TOKEN:-}}"
set_env "$f" LOG_SERVICE_NAME survey
[[ -n "${JDY2_LOG_TOKEN_SURVEY:-}" ]] || warn "jdy2.conf 没有 JDY2_LOG_TOKEN_SURVEY（survey 的日志专属口令）：审计暂用共享口令投递；共享口令关掉（off）后会投不进去——先 bash $JDY2_BIN/31-log-service.sh issue-token survey 再重跑本脚本"
set_env "$f" PLATFORM_CACHE_TTL 60
# 审计 Z-090：网关 → 本服务的内部口令（jdy2.conf 的 JDY2_GATEWAY_INTERNAL_TOKEN，没有就生成一次；网关侧 .env 由 apply-overlay.sh 写）。
# 强制开关默认 false（缺口令只记日志）：等网关带上口令、日志里不再有 survey.gateway_token.not_enforced 之后，
# 在 jdy2.conf 写 JDY2_GATEWAY_TOKEN_ENFORCE=true 重跑本脚本
ensure_conf_secret JDY2_GATEWAY_INTERNAL_TOKEN
set_env "$f" GATEWAY_INTERNAL_TOKEN "$JDY2_GATEWAY_INTERNAL_TOKEN"
set_env "$f" GATEWAY_TOKEN_ENFORCE "${JDY2_GATEWAY_TOKEN_ENFORCE:-false}"
# 审计 Z-054 / Z-099：考试开考令牌、上传限流与容量上限、孤儿附件保留时间（conf 里可选覆盖）
set_env "$f" SURVEY_EXAM_REQUIRE_ATTEMPT "${JDY2_SURVEY_EXAM_REQUIRE_ATTEMPT:-true}"
set_env "$f" SURVEY_UPLOAD_RATE_PER_MINUTE "${JDY2_SURVEY_UPLOAD_RATE_PER_MINUTE:-10}"
set_env "$f" SURVEY_MAX_STORAGE_MB_PER_SURVEY "${JDY2_SURVEY_MAX_STORAGE_MB_PER_SURVEY:-1024}"
set_env "$f" SURVEY_MAX_STORAGE_MB_PER_COMPANY "${JDY2_SURVEY_MAX_STORAGE_MB_PER_COMPANY:-10240}"
set_env "$f" SURVEY_ORPHAN_FILE_HOURS "${JDY2_SURVEY_ORPHAN_FILE_HOURS:-24}"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate / seed -------------------------------------------
mkdir -p "$SV_ROOT/storage/logs" "$SV_ROOT/storage/app/private" "$SV_ROOT/storage/framework/"{cache,sessions,views} "$SV_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$SV_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$SV_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$SV_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
php -m | grep -i '^gd$' >/dev/null || warn "PHP 没有 gd 扩展：二维码接口会 500（dnf install php-gd 后 reload php-fpm）"
php -m | grep -i '^zip$' >/dev/null || warn "PHP 没有 zip 扩展：Excel 导出会 500（dnf install php-zip 后 reload php-fpm）"
chown -R $RUN_USER:$RUN_GROUP "$SV_ROOT/storage" "$SV_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$SV_ROOT/storage" "$SV_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$SV_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$SV_ROOT" optimize:clear >/dev/null
artisan "$SV_ROOT" migrate --force > "$JDY2_LOG/migrate-survey.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-survey.log"; die "survey migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-survey.log" || true) 个已执行"
artisan "$SV_ROOT" db:seed --class=TemplateSeeder --force >/dev/null 2>&1 && log "内置模板已就绪（updateOrCreate，幂等）" || warn "TemplateSeeder 执行失败（不影响服务）"
chown -R $RUN_USER:$RUN_GROUP "$SV_ROOT/storage" "$SV_ROOT/bootstrap/cache"

# ---- 4. H5 构建（/s/ 静态页） -------------------------------------------------------
# 复核 R4 S-6：h5/dist 就是公网 /s/ 的根目录。原来原地构建，构建期间填写页不可用、构建失败就一直坏着。
# 现在构建到 dist.new，确认产出了 index.html 才和 dist 对调；任何一步失败都保留原来的 dist 不动。
# 另外原来 pnpm install 失败会被忽略（管道里只看 tail 的退出码），现在逐步判断
h5="$SV_ROOT/h5"
# jdy2-multihost: H5 只在任务机上构建一次，别的应用机用 cluster.sh 拷过来的同一份 h5/dist
if ! skip_build_here "问卷 H5 构建"; then
log "H5 构建（pnpm install + vite build → h5/dist.new → 切换到 h5/dist）"
h5="$SV_ROOT/h5"; guard_path "$h5/dist.new"; guard_path "$h5/dist.old"
if [[ -d "$h5/dist.new" ]]; then find "$h5/dist.new" -mindepth 1 -delete; fi
h5_ok=1
( cd "$h5" && pnpm install --prefer-offline > "$JDY2_LOG/survey-h5-build.log" 2>&1 ) || h5_ok=0
if (( h5_ok )); then ( cd "$h5" && pnpm exec vite build --outDir dist.new --emptyOutDir >> "$JDY2_LOG/survey-h5-build.log" 2>&1 ) || h5_ok=0; fi
tail -4 "$JDY2_LOG/survey-h5-build.log" || true
if (( h5_ok )) && [[ -f "$h5/dist.new/index.html" ]]; then
  chmod -R a+rX "$h5/dist.new"
  if [[ -d "$h5/dist.old" ]]; then find "$h5/dist.old" -mindepth 1 -delete; rmdir "$h5/dist.old"; fi
  if [[ -d "$h5/dist" ]]; then mv "$h5/dist" "$h5/dist.old"; fi
  mv "$h5/dist.new" "$h5/dist"
elif [[ -f "$h5/dist/index.html" ]]; then
  warn "H5 构建失败（见 $JDY2_LOG/survey-h5-build.log），继续使用原来的 h5/dist；修好后重跑本脚本"
else
  die "H5 构建失败且没有可用的旧产物（见 $JDY2_LOG/survey-h5-build.log）"
fi
fi   # skip_build_here
[[ -f "$SV_ROOT/h5/dist/index.html" ]] || die "H5 构建没有产出 dist/index.html"
chmod -R a+rX "$SV_ROOT/h5/dist"; chmod a+rx "$SV_ROOT" "$SV_ROOT/h5"

# ---- 5. php-fpm 池 + nginx 站点 ---------------------------------------------------
# ---- 配置快照与还原（最终验收 R5 / R4 S-4，写法同 04-fpm-nginx.sh）-------------------------------
#   下面要改写 php-fpm 池和 nginx 站点文件。nginx -t / php-fpm -t 校验的是「/etc 里现在的整套配置」，没法先校验一个临时文件再替换，
#   所以做法是：改写每个文件之前先存一份原样（原来没有就记「没有」），校验不过或脚本中途退出时由 EXIT trap 原样放回。
#   原先校验不过只是「不 reload」，坏文件留在 /etc 里，之后谁 reload 一下（证书续期、别的脚本）这个站点甚至整个 nginx 就起不来。
CFG_SNAP=$(mktemp -d /tmp/jdy2-11-snap.XXXXXX)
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
  [[ "$CFG_SNAP" == /tmp/jdy2-11-snap.* ]] && rm -rf "$CFG_SNAP"
  return 0
}

pool="/etc/php-fpm.d/jdy2-$SV_NAME.conf"; guard_path "$pool"
cfg_track "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$SV_NAME  （第二套实例 5174 的问卷微服务，/opt/jdy2/survey-service）
; 由 /opt/jdy2/bin/11-survey-service.sh 生成，别手改。
[jdy2-$SV_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$SV_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 16
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 6
pm.max_requests = 500
request_terminate_timeout = 300s
request_slowlog_timeout = 30s
slowlog = /var/log/php-fpm/jdy2-$SV_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$SV_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 300
php_admin_value[upload_max_filesize] = 12M
php_admin_value[post_max_size] = 16M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
if ! php-fpm -t >/dev/null 2>&1; then php-fpm -t || true; die "php-fpm 配置校验失败，未 reload（改写的配置会被还原）"; fi
systemctl reload php-fpm; CFG_FPM_RELOADED=1
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$SV_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$SV_NAME.sock ]] || die "池 jdy2-$SV_NAME socket 没起来"

# H 包约定：每个 Laravel 站点都 include 公共片段 jdy2-sec-php.inc（/storage/ 只当静态文件出、index.php 以外的 .php 一律 404）。
# 片段由 04-fpm-nginx.sh 生成；还没生成时不能硬 include（nginx -t 会失败），先跳过并提醒
SEC_PHP_INC=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then SEC_PHP_INC="include /etc/nginx/conf.d/jdy2-sec-php.inc;"; else warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先跑 04-fpm-nginx.sh 再重跑本脚本），本站点暂时没有上传目录防护"; fi
site="/etc/nginx/conf.d/jdy2-$SV_NAME.conf"; guard_path "$site"
cfg_track "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$SV_NAME → php-fpm 池 jdy2-$SV_NAME（第二套实例的问卷微服务，仅本机可达）
# 业务接口由网关 8081 透传 /api/v1/survey/*（鉴权）与 /api/v1/survey-public/*（公开）；H5 静态页由 5174 前端站点 /s/ 直接服务。
# 由 /opt/jdy2/bin/11-survey-service.sh 生成，别手改。
upstream jdy2_${SV_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$SV_NAME.sock;
}
server {
$(jdy2_listen "$SV_PORT")
    server_name _;
    root $SV_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$SV_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$SV_NAME.error.log warn;
    client_max_body_size 16m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${SV_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${SV_NAME}_fpm; }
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
        fastcgi_pass jdy2_${SV_NAME}_fpm;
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
if ! nginx -t >/dev/null 2>&1; then nginx -t || true; die "nginx 配置校验失败，未 reload（改写的配置会被还原）"; fi
systemctl reload nginx; sleep 1
cfg_commit

# ---- 6. 网关：ATOMIC_SURVEY_URL + 5174 前端站点 /s/ 静态 ----------------------------
gw_env="$JDY2_BE/backend/.env"
if [[ -f "$gw_env" ]]; then
  set_env "$gw_env" ATOMIC_SURVEY_URL "$(svc_url survey "$SV_PORT")"
  set_env "$gw_env" SURVEY_MENU_INJECT "${JDY2_SURVEY_MENU_INJECT:-true}"
  artisan "$JDY2_BE/backend" config:clear >/dev/null 2>&1 || true
  log "网关 .env：ATOMIC_SURVEY_URL=http://127.0.0.1:$SV_PORT  SURVEY_MENU_INJECT=${JDY2_SURVEY_MENU_INJECT:-true}"
else
  warn "没找到网关 .env（$gw_env），ATOMIC_SURVEY_URL 要手工加"
fi
if ! grep -q 'location \^~ /s/' /etc/nginx/conf.d/jdy2-front.conf 2>/dev/null; then
  log "5174 前端站点还没有 /s/ 静态入口，重跑 04-fpm-nginx.sh（幂等，只 reload）"
  bash "$JDY2_BIN/04-fpm-nginx.sh" | tail -3
fi

# ---- 6b. 定时清理孤儿附件（审计 Z-099）-----------------------------------------------
#   公开问卷匿名就能上传，传了没随答卷提交的文件原来永远不删。每小时清一次超过 SURVEY_ORPHAN_FILE_HOURS 的。
cron="/etc/cron.d/jdy2-survey-purge"; guard_path "$cron"
cron_filter > "$cron" <<EOF
# jdy2 问卷：每小时清理上传后一直没有随答卷提交的附件（由 11-survey-service.sh 生成）
CRON_TZ=Asia/Shanghai
23 * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh survey-purge-files -d $SV_ROOT -- php artisan survey:purge-files >> $SV_ROOT/storage/logs/purge-files.log 2>&1
EOF
chmod 644 "$cron"
# jdy2-admin: FD4：jdy-log-client 的 outbox → log-service 每分钟投一次（本服务没有 schedule:run，单列一条；flock 防重入，锁被占那轮记「跳过」）
flush_cron="/etc/cron.d/jdy2-survey-log-flush"; guard_path "$flush_cron"
cron_filter > "$flush_cron" <<EOF
# jdy2 survey：审计 outbox → log-service，每分钟一次（由 11-survey-service.sh 生成，别手改）
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh survey-log-flush -d $SV_ROOT -k 75 -- flock -n -E 75 $JDY2_ROOT/run/survey-log-flush.lock timeout -k 30 300 /usr/bin/php artisan jdy-log:flush --no-interaction >> $JDY2_LOG/survey-log-flush.log 2>&1
EOF
chmod 644 "$flush_cron"
ensure_run_lock survey-log-flush.lock
touch "$JDY2_LOG/survey-log-flush.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/survey-log-flush.log"

# ---- 7. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$SV_PORT/up") /health=$(http_code "http://127.0.0.1:$SV_PORT/health")"
log "配置：$(curl -s -m 5 "http://127.0.0.1:$SV_PORT/health")"
log "网关透传（鉴权入口应为 401）：$(http_code "http://127.0.0.1:$GW_PORT/api/v1/survey/me")   公开入口不存在的码应为 404：$(http_code "http://127.0.0.1:$GW_PORT/api/v1/survey-public/zzzz")"
log "H5：/s/=$(http_code "http://127.0.0.1:$FRONT_PORT/s/")  /s/preview=$(http_code "http://127.0.0.1:$FRONT_PORT/s/preview")  /s/abcdef(回落 index)=$(http_code "http://127.0.0.1:$FRONT_PORT/s/abcdef")"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
echo JDY2_11_DONE
