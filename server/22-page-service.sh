#!/usr/bin/env bash
# 22：自定义页面微服务（「自定义页面」栏目的页面、版本、数据清单、取数、编译；独立部署，不在上游 git 树里）
#     —— /opt/jdy2/page-service、库 jdy2_page（单独的数据库账号 jdy2_page，只对这一个库有权限）、
#        池 jdy2-page、127.0.0.1:9224。幂等，可反复跑。
#     用法：bash 22-page-service.sh            整套（下面的全部）
#           bash 22-page-service.sh assistant  只做 .env、迁移和第 9 节「页面助手」（不动库账号、工具链、运行库、编译进程、nginx）
#     页面助手（AI 生成页面，第 9 节）：jdy2.conf 里 JDY2_PAGE_AI_COMPANIES=企业号,企业号 才装（空着 = 不开，谁也用不了）：
#       · 模型密钥、ai-service 的内部口令写进页面服务的 .env（密钥从 jdy2.conf 的 JDY2_PAGE_*_API_KEY 取，
#         没有就从写死系统控制台的 .env 里原地抄；只报有没有、多长，不打印值）；
#       · 后台进程：/opt/jdy2/bin/page-worker.sh，/etc/cron.d/jdy2-page-worker 每分钟拉起（缺省 3 个，各一把 flock 锁）；
#       · 截图：单独的系统用户 jdy2-pgshot（rootless podman，自己的 subuid、自己的一份 Playwright 镜像，和写死系统的用户、镜像不相干）、
#         systemd 的 jdy2-page-shoot.socket + jdy2-page-shoot@.service —— 每来一个连接起一个**断网、只读**的容器拍一张图；
#         页面服务自己不调 podman、不用 sudo。JDY2_PAGE_SHOT=off 可以不装截图（助手照样能用，只是不看图）。
#         镜像的来路按顺序试：JDY2_PAGE_SHOT_IMAGE_TAR 指的 tar（内网机器用 podman save 带过去）→ 本机写死系统用户已有的那份（导出再导入）
#         → JDY2_PAGE_SHOT_IMAGE_MIRROR 镜像站 → 直接拉。
#     另外装三样：
#       · 编译工具链（page-service/toolchain：npm ci，版本都钉死）和沙箱框架里的运行库（node build-runtime.mjs）；
#       · 编译进程：systemd 的 jdy2-page-build.socket + jdy2-page-build@.service —— 每来一个连接拉起一个 node，
#         临时的低权限用户、没有网络、文件系统只读、只看得见工具链目录、限内存和时间。页面源码不可信，不在 php-fpm 里编。
#       · 5174 / 域名站点的 /pg/ 地址（页面文件、运行库），带内容安全策略头：/etc/nginx/conf.d/jdy2-page-front.inc，
#         并在 jdy2-front.conf、jdy2-domain.conf 里各加一行 include。**重跑 04-fpm-nginx.sh 会把这一行冲掉，要再跑一遍本脚本。**
#     前置：本地 .\push-dir.ps1 -Local page-service -Remote /opt/jdy2/page-service -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,.phpunit.result.cache,tests,_overlay,dist,.npm-cache
#     跑完本脚本后要跑 apply-overlay.sh backend：网关 /api/v1/pages/* 的转发、「自定义页面」栏目类型都在 overlay 里，
#     内部口令（jdy2.conf 的 JDY2_PAGE_INTERNAL_TOKEN）由它写进网关的 .env。
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-page.conf、/etc/nginx/conf.d/jdy2-page*、/etc/nginx/conf.d/jdy2-front.conf 和
#     jdy2-domain.conf（各加一行）、/etc/systemd/system/jdy2-page-build*、jdy2-page-shoot*、/etc/cron.d/jdy2-page-worker，
#     系统用户 jdy2-pgshot 和它在 /etc/subuid、/etc/subgid 里的一行；不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_svc page   # jdy2-multihost: 自定义页面只有一份（编译、截图、页面包都在本地盘），在任务机上
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=${1:-all}
[[ "$MODE" == all || "$MODE" == assistant ]] || die "用法：$0 [assistant]"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

PG_ROOT=$JDY2_ROOT/page-service
PG_PORT=${JDY2_PAGE_PORT:-9224}
PG_DB=${DB_PREFIX}page
PG_DB_USER=jdy2_page
PG_NAME=page
PG_TOOL=$PG_ROOT/toolchain
PG_BUNDLES=$PG_ROOT/storage/app/bundles
PG_SOCK_DIR=/run/jdy2-page-build
PG_SOCK=$PG_SOCK_DIR/build.sock
guard_path "$PG_ROOT"; guard_db "$PG_DB"
[[ -f "$PG_ROOT/artisan" ]] || die "缺 $PG_ROOT（先 push-dir）"
[[ -f "$PG_TOOL/package-lock.json" && -f "$PG_TOOL/compile.mjs" ]] || die "缺 $PG_TOOL（先 push-dir）"
[[ "$PG_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_PAGE_PORT 只能用 92xx，现在是 $PG_PORT"
NODE_BIN=$(command -v node || true)
[[ -x "$NODE_BIN" ]] || die "没有 node（要 20 以上）"
node_major=$("$NODE_BIN" -p 'process.versions.node.split(".")[0]')
[[ "$node_major" -ge 20 ]] || die "node 版本太低：$("$NODE_BIN" --version)，要 20 以上"

# ---- 0. jdy2.conf：端口、内部口令、数据库账号的口令（都只生成一次，不打印）------------------
grep -qE '^JDY2_PAGE_PORT=' "$JDY2_CONF" || printf 'JDY2_PAGE_PORT=%s\n' "$PG_PORT" >> "$JDY2_CONF"
ensure_conf_secret JDY2_PAGE_INTERNAL_TOKEN 32
# ai-service →「按需求书生成页面」内部接口的专用口令（XA · RA P2-11；08 也用同样的 ensure_conf_secret，谁先跑谁生成）
ensure_conf_secret JDY2_PAGE_INTERNAL_AI_TOKEN 32
ensure_conf_secret JDY2_PAGE_DB_PASS 24
# 服务间口令（W5）：页面服务直连 company / forms / datafactory 要带 X-Internal-Service-Token（Jdy2InternalTokenServiceProvider），
# 和上游各服务同一把；apply-overlay.sh 也用同样的 ensure_conf_secret，谁先跑谁生成，已有就只读出来
ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN
chmod 600 "$JDY2_CONF"
load_conf

# ---- 1. 数据库 + 单独的账号 -----------------------------------------------------------
# 账号只对 jdy2_page 有权限：这个服务的代码就算出了漏洞，也碰不到平台别的库。口令是十六进制串，SQL 经标准输入交给 mysql。
if [[ "$MODE" == all ]]; then
mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$PG_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$PG_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_PAGE_DB_PASS';
CREATE USER IF NOT EXISTS '$PG_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_PAGE_DB_PASS';
ALTER USER '$PG_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_PAGE_DB_PASS';
ALTER USER '$PG_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_PAGE_DB_PASS';
GRANT ALL ON \`$PG_DB\`.* TO '$PG_DB_USER'@'localhost';
GRANT ALL ON \`$PG_DB\`.* TO '$PG_DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
# jdy2-multihost: 多机时给内网来源补同样的账号和授权（单机什么都不做）
db_grant_extra_hosts "$PG_DB_USER" "$JDY2_PAGE_DB_PASS" "GRANT ALL ON \`$PG_DB\`.* TO '$PG_DB_USER'@'@HOST@'" || die "给内网来源建 $PG_DB_USER 账号失败"
others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$PG_DB_USER''@%' AND table_schema <> '$PG_DB'" || echo '?')
globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee LIKE '''$PG_DB_USER''@%' AND privilege_type <> 'USAGE'" || echo '?')
[[ "$others" == 0 && "$globals" == 0 ]] || die "账号 $PG_DB_USER 在别的库上有权限（库级 $others 项、全局 $globals 项），先查清楚"
log "库 $PG_DB、账号 $PG_DB_USER 就绪（账号只对这一个库有权限）"
fi

# ---- 2. .env ----------------------------------------------------------------------
f="$PG_ROOT/.env"
[[ -f "$f" ]] || cp "$PG_ROOT/.env.example" "$f"
port_of() { local line; for line in "${APPS[@]}"; do set -- $line; [[ "$1" == "$name" ]] && echo "$2"; done; true; }
name=company; company_port=$(port_of); name=forms; forms_port=$(port_of); name=datafactory; df_port=$(port_of)
set_env "$f" APP_NAME jdy2-page
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$PG_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST "$(db_host)"
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$PG_DB"
set_env "$f" DB_USERNAME "$PG_DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_PAGE_DB_PASS"
set_env "$f" CACHE_STORE file
cache_env "$f" page   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
set_env "$f" SESSION_DRIVER array
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" COMPANY_SERVICE_URL "$(svc_url company "${company_port:-9207}")"
set_env "$f" FORMS_SERVICE_URL "$(svc_url forms "${forms_port:-9202}")"
set_env "$f" DATA_FACTORY_SERVICE_URL "$(svc_url datafactory "${df_port:-9210}")"
set_env "$f" PLATFORM_CACHE_TTL 60
set_env "$f" PAGE_INTERNAL_TOKEN "$JDY2_PAGE_INTERNAL_TOKEN"
set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"   # 页面服务 → company / forms / datafactory（config/jdy2_internal.php 读）
# X3 / 契约 23 E4：customer-stats 独立统计口令（只有 custops 与各源服务持有，网关不持有；apply-overlay.sh 也会写）
ensure_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32
set_env "$f" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
# jdy2-admin: FD4（X5 平台写操作审计 → log-service，jdy-log-client；契约 23 E1 / E4）：口令优先用本来源专属的 JDY2_LOG_TOKEN_PAGE
#   （31-log-service.sh issue-token page 发），没发时退回共享口令（只在 JDY2_LOG_SHARED_TOKEN_MODE=compat 时有效）；都没有 = 审计只进本地 outbox，不影响业务。
set_env "$f" LOG_SERVICE_URL "$(svc_url log "${JDY2_LOG_PORT:-9231}")"
set_env "$f" LOG_INTERNAL_TOKEN "${JDY2_LOG_TOKEN_PAGE:-${JDY2_LOG_INTERNAL_TOKEN:-}}"
set_env "$f" LOG_SERVICE_NAME page
[[ -n "${JDY2_LOG_TOKEN_PAGE:-}" ]] || warn "jdy2.conf 没有 JDY2_LOG_TOKEN_PAGE（page 的日志专属口令）：审计暂用共享口令投递；共享口令关掉（off）后会投不进去——先 bash $JDY2_BIN/31-log-service.sh issue-token page 再重跑本脚本"
set_env "$f" PAGE_ACCESS_CACHE "${JDY2_PAGE_ACCESS_CACHE:-15}"
set_env "$f" PAGE_QUERY_CACHE "${JDY2_PAGE_QUERY_CACHE:-5}"
set_env "$f" PAGE_QUERY_RATE "${JDY2_PAGE_QUERY_RATE:-600}"
set_env "$f" PAGE_BUILD_RATE "${JDY2_PAGE_BUILD_RATE:-30}"
set_env "$f" PAGE_BUILD_DRIVER socket
set_env "$f" PAGE_BUILD_SOCKET "$PG_SOCK"
set_env "$f" PAGE_NODE_BIN "$NODE_BIN"
set_env "$f" PAGE_BUNDLE_DIR "$PG_BUNDLES"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate ---------------------------------------------------
mkdir -p "$PG_ROOT/storage/logs" "$PG_ROOT/storage/app/private" "$PG_BUNDLES" "$PG_ROOT/storage/framework/"{cache/data,sessions,views} "$PG_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$PG_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$PG_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$PG_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
chown -R $RUN_USER:$RUN_GROUP "$PG_ROOT/storage" "$PG_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$PG_ROOT/storage" "$PG_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$PG_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$PG_ROOT" optimize:clear >/dev/null
artisan "$PG_ROOT" migrate --force > "$JDY2_LOG/migrate-page.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-page.log"; die "page migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-page.log" || true) 个已执行"
chown -R $RUN_USER:$RUN_GROUP "$PG_ROOT/storage" "$PG_ROOT/bootstrap/cache"
# 编译产物：nginx 直接读（/pg/b/），目录要能进、文件要能读
chmod 755 "$PG_ROOT/storage" "$PG_ROOT/storage/app" "$PG_BUNDLES"
# 代码目录不让运行用户写（storage、bootstrap/cache 除外）
chown -R root:root "$PG_ROOT/app" "$PG_ROOT/config" "$PG_ROOT/routes" "$PG_ROOT/database" "$PG_ROOT/public" "$PG_ROOT/docs" "$PG_ROOT/bootstrap/app.php" "$PG_ROOT/bootstrap/providers.php" 2>/dev/null || true
chmod -R go-w "$PG_ROOT/app" "$PG_ROOT/config" "$PG_ROOT/routes" "$PG_ROOT/database" "$PG_ROOT/public" "$PG_ROOT/docs" 2>/dev/null || true

# ---- 4. 编译工具链 + 运行库 ----------------------------------------------------------
# 依赖只在这里装（联网）；编译时不联网。package-lock.json 没变就不重装。
if [[ "$MODE" == all ]]; then    # 第 4～7 节：只做页面助手时整个跳过
lock_sum=$(sha256sum "$PG_TOOL/package-lock.json" | cut -d' ' -f1)
if [[ "$(cat "$PG_TOOL/node_modules/.jdy2-lock-sum" 2>/dev/null || true)" != "$lock_sum" ]]; then
  log "npm ci（工具链依赖）"
  (cd "$PG_TOOL" && npm ci --no-audit --no-fund --loglevel=error 2>&1 | tail -5) || die "npm ci 失败"
  [[ -d "$PG_TOOL/node_modules/@vue/compiler-sfc" && -d "$PG_TOOL/node_modules/esbuild" ]] || die "npm ci 以后依赖不全"
  printf '%s\n' "$lock_sum" > "$PG_TOOL/node_modules/.jdy2-lock-sum"
else
  log "工具链依赖没变，不重装"
fi
(cd "$PG_TOOL" && "$NODE_BIN" build-runtime.mjs) || die "运行库构建失败"
[[ -f "$PG_TOOL/dist/current.json" ]] || die "运行库构建以后没有 dist/current.json"
# 工具链和运行库：root 的，别人只读（编译进程用临时用户跑，要能读能执行）
chown -R root:root "$PG_TOOL"
chmod -R u+rwX,go+rX,go-w "$PG_TOOL"
log "运行库：$("$NODE_BIN" -p "require('$PG_TOOL/dist/current.json').version")"
if (cd "$PG_TOOL" && "$NODE_BIN" --test "test/*.test.mjs" > "$JDY2_LOG/page-toolchain-test.log" 2>&1); then
  log "工具链自检用例：$(grep -E '^. pass ' "$JDY2_LOG/page-toolchain-test.log" | tr -dc '0-9') 个通过"
else
  tail -30 "$JDY2_LOG/page-toolchain-test.log"; die "工具链自检用例没过，没往下装"
fi

# ---- 5. 编译进程（systemd 按连接拉起）--------------------------------------------------
sock_unit=/etc/systemd/system/jdy2-page-build.socket; guard_path "$sock_unit"
svc_unit=/etc/systemd/system/jdy2-page-build@.service; guard_path "$svc_unit"
cat > "$sock_unit" <<EOF
# jdy2 自定义页面：编译进程的入口。页面服务（php-fpm，$RUN_USER）连这个 socket，每个连接由 systemd 拉起一个编译进程。
# 由 /opt/jdy2/bin/22-page-service.sh 生成，别手改。
[Unit]
Description=jdy2 page-service compile socket

[Socket]
ListenStream=$PG_SOCK
SocketUser=root
SocketGroup=$RUN_GROUP
SocketMode=0660
DirectoryMode=0755
Accept=yes
MaxConnections=6
Backlog=16

[Install]
WantedBy=sockets.target
EOF
cat > "$svc_unit" <<EOF
# jdy2 自定义页面：编译一个页面（一个连接一个进程）。标准输入输出就是那条连接：读一段 JSON、回一段 JSON、退出。
# 页面源码不可信：临时用户（DynamicUser）、没有网络、文件系统只读、/opt/jdy2 下只看得见工具链目录、限内存和时间。
# 由 /opt/jdy2/bin/22-page-service.sh 生成，别手改。
[Unit]
Description=jdy2 page-service compile (one page per connection)
CollectMode=inactive-or-failed

[Service]
ExecStart=$NODE_BIN --max-old-space-size=384 $PG_TOOL/compile.mjs
WorkingDirectory=$PG_TOOL
StandardInput=socket
StandardOutput=socket
StandardError=journal
Environment=NODE_ENV=production
DynamicUser=yes
PrivateNetwork=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectSystem=strict
ProtectHome=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
NoNewPrivileges=yes
RestrictSUIDSGID=yes
RestrictNamespaces=yes
RestrictRealtime=yes
RestrictAddressFamilies=AF_UNIX
LockPersonality=yes
CapabilityBoundingSet=
AmbientCapabilities=
UMask=0077
# /opt/jdy2 下面别的东西（各服务的代码、.env、jdy2.conf）一概看不见
TemporaryFileSystem=$JDY2_ROOT:ro
BindReadOnlyPaths=$PG_TOOL
MemoryMax=768M
TasksMax=128
CPUQuota=200%
RuntimeMaxSec=25
TimeoutStopSec=2
KillMode=control-group
EOF
systemctl daemon-reload
systemctl enable --now jdy2-page-build.socket >/dev/null 2>&1 || { systemctl status jdy2-page-build.socket --no-pager | tail -5; die "编译 socket 没起来"; }
# 单元文件改过：socket 要重起才用上新的监听设置（在跑的编译进程不受影响，下一个连接用新的服务单元）
systemctl restart jdy2-page-build.socket
[[ -S "$PG_SOCK" ]] || die "编译 socket $PG_SOCK 没有"
log "编译 socket：$(systemctl is-active jdy2-page-build.socket) $(stat -c '%U:%G %a' "$PG_SOCK")"

# ---- 6. php-fpm 池 + nginx 站点（只听 127.0.0.1）-------------------------------------
pool="/etc/php-fpm.d/jdy2-$PG_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$PG_NAME  （第二套实例的自定义页面微服务，/opt/jdy2/page-service）
; 由 /opt/jdy2/bin/22-page-service.sh 生成，别手改。
[jdy2-$PG_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$PG_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 60s
request_slowlog_timeout = 20s
slowlog = /var/log/php-fpm/jdy2-$PG_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$PG_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 60
php_admin_value[post_max_size] = 2M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$PG_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$PG_NAME.sock ]] || die "池 jdy2-$PG_NAME socket 没起来"

site="/etc/nginx/conf.d/jdy2-$PG_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$PG_NAME → php-fpm 池 jdy2-$PG_NAME（第二套实例的自定义页面微服务，仅本机可达）
# 接口只由网关 8081 转发 /api/v1/pages/*（带内部口令）；没有公开入口。页面文件（/pg/）不走这里，走前端站点。
# 由 /opt/jdy2/bin/22-page-service.sh 生成，别手改。
upstream jdy2_${PG_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$PG_NAME.sock;
}
server {
$(jdy2_listen "$PG_PORT")
    server_name _;
    root $PG_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$PG_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$PG_NAME.error.log warn;
    client_max_body_size 2m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${PG_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${PG_NAME}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${PG_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    60s;
        fastcgi_read_timeout    60s;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF

# ---- 7. 前端站点的 /pg/ 地址（页面文件 + 运行库，带内容安全策略头）------------------------
# 页面在两层框架里跑（平台页面 → 转发页 shell.html → 真正的页面 frame.html），两层都是 sandbox="allow-scripts"、没有同源身份：
#   shell.html  只有我们的转发脚本；它的策略规定「里面那一层只能打开本站 /pg/rt/ 下的地址」，页面想把自己跳到外站带数据出去会被拦下；
#   frame.html  跑页面的代码：脚本、样式只能是本站 /pg/ 下的；图片只能是本站文件服务（/storage/）；不许连任何地方（connect-src 'none'）；
#               不许再套框架、不许提交表单；不许建点对点连接（webrtc 'block'——connect-src 管不到它，
#               实测不写这一条时页面能建 RTCPeerConnection 并向任意 STUN 服务器发包）。
# 策略里写的是完整的来源（协议 + 主机），不写 'self'：没有同源身份的框架里 'self' 各浏览器的算法不完全一样。
# 「只能被本站嵌进去」（frame-ancestors）只写在 shell.html 上：frame.html 的上一层是没有同源身份的 shell，
# 写了会把自己人也拦在外面。别的站直接嵌 frame.html 拿不到数据（数据是平台页面用登录人的身份取了递进来的）。
inc=/etc/nginx/conf.d/jdy2-page-front.inc; guard_path "$inc"
o='$scheme://$http_host'
csp_shell="default-src 'none'; script-src $o/pg/rt/; style-src 'unsafe-inline'; frame-src $o/pg/rt/; base-uri 'none'; form-action 'none'; frame-ancestors $o"
csp_frame="default-src 'none'; script-src $o/pg/rt/ $o/pg/b/; style-src $o/pg/rt/ $o/pg/b/ 'unsafe-inline'; img-src $o/storage/ data: blob:; font-src data:; connect-src 'none'; frame-src 'none'; child-src 'none'; worker-src 'none'; media-src 'none'; object-src 'none'; manifest-src 'none'; base-uri 'none'; form-action 'none'; webrtc 'block'"
common_headers() {   # $1 = 缓存策略
  cat <<EOF
        add_header X-Content-Type-Options nosniff always;
        add_header Referrer-Policy no-referrer always;
        add_header Cache-Control "$1" always;
EOF
}
{
  cat <<EOF
# jdy2 自定义页面：页面文件和沙箱运行库的地址（/pg/），带内容安全策略头。只有静态文件，不进 PHP。
# 被 jdy2-front.conf（5174）和 jdy2-domain.conf（域名）各 include 一次。
# 由 /opt/jdy2/bin/22-page-service.sh 生成，别手改；重跑 04-fpm-nginx.sh 以后要再跑一遍 22（include 那一行会被冲掉）。
location ^~ /pg/ {
    access_log /var/log/nginx/jdy2-page-static.access.log $(jdy2_access_fmt);

    # 转发页
    location ~ "^/pg/rt/([0-9][0-9A-Za-z.-]{0,31})/shell\\.html\$" {
        alias $PG_TOOL/dist/pg/rt/\$1/shell.html;
        default_type text/html;
        charset utf-8;
        add_header Content-Security-Policy "$csp_shell" always;
$(common_headers no-cache)
    }
    # 跑页面的那一层
    location ~ "^/pg/rt/([0-9][0-9A-Za-z.-]{0,31})/frame\\.html\$" {
        alias $PG_TOOL/dist/pg/rt/\$1/frame.html;
        default_type text/html;
        charset utf-8;
        add_header Content-Security-Policy "$csp_frame" always;
        add_header X-DNS-Prefetch-Control off always;
        add_header Permissions-Policy "camera=(), microphone=(), geolocation=(), payment=(), usb=(), clipboard-read=(), display-capture=()" always;
$(common_headers no-cache)
    }
    # 运行库（地址里带版本和内容摘要，内容变了地址就变，可以长期缓存）
    location ~ "^/pg/rt/([0-9][0-9A-Za-z.-]{0,31})/(runtime\\.js|runtime\\.css|shell\\.js)\$" {
        alias $PG_TOOL/dist/pg/rt/\$1/\$2;
        charset utf-8;
        gzip on;
        gzip_types application/javascript text/css;
$(common_headers "public, max-age=31536000, immutable")
    }
    # 页面编译出来的文件（编号是随机的，一个编号的内容不会变）
    location ~ "^/pg/b/([a-f0-9]{32})/(page\\.js|page\\.css)\$" {
        alias $PG_BUNDLES/\$1/\$2;
        charset utf-8;
        gzip on;
        gzip_types application/javascript text/css;
$(common_headers "public, max-age=31536000, immutable")
    }
    return 404;
}
EOF
} > "$inc"

stamp=$(date +%Y%m%d)
bak="$JDY2_BAK/page-pre-$stamp"; mkdir -p "$bak"
include_line="    include $inc;"
for conf in /etc/nginx/conf.d/jdy2-front.conf /etc/nginx/conf.d/jdy2-domain.conf; do
  [[ -f "$conf" ]] || continue
  guard_path "$conf"
  if grep -qF "$inc" "$conf"; then log "$(basename "$conf")：已经有 /pg/ 那一行"; continue; fi
  [[ -f "$bak/$(basename "$conf")" ]] || cp -p "$conf" "$bak/"
  if grep -qE '^\s*include /etc/nginx/conf\.d/jdy2-hs-front\.inc;' "$conf"; then
    # 放在写死系统那一行 include 前面（每个有它的 server 块各加一行）
    awk -v line="$include_line" '/^[[:space:]]*include \/etc\/nginx\/conf\.d\/jdy2-hs-front\.inc;/ { print line } { print }' "$conf" > "$conf.jdy2-page.tmp"
  elif [[ "$(grep -cE '^\s*server\s*\{' "$conf")" == 1 ]]; then
    # 只有一个 server 块：放在文件最后一个 } 前面
    last=$(grep -nE '^\}' "$conf" | tail -1 | cut -d: -f1)
    [[ -n "$last" ]] || { warn "$(basename "$conf")：找不到 server 块的结尾，/pg/ 没加上"; continue; }
    awk -v n="$last" -v line="$include_line" 'NR == n { print line } { print }' "$conf" > "$conf.jdy2-page.tmp"
  else
    warn "$(basename "$conf")：有几个 server 块又没有写死系统那一行，不知道该加在哪；请手工在对外的 server 块里加一行：$include_line"
    continue
  fi
  cat "$conf.jdy2-page.tmp" > "$conf"; rm -f "$conf.jdy2-page.tmp"
  log "$(basename "$conf")：加了 /pg/ 那一行（原文件在 $bak）"
done
if ! nginx -t >/dev/null 2>&1; then
  nginx -t 2>&1 | tail -5
  # 校验不过：把这次动过的两个站点文件还原，不 reload
  for conf in /etc/nginx/conf.d/jdy2-front.conf /etc/nginx/conf.d/jdy2-domain.conf; do
    [[ -f "$bak/$(basename "$conf")" ]] && cat "$bak/$(basename "$conf")" > "$conf"
  done
  die "nginx 配置校验失败，两个站点文件已还原，未 reload"
fi
systemctl reload nginx; sleep 1
fi    # 第 4～7 节到这里

# ---- 9. 页面助手（AI 生成页面）：密钥、后台进程、截图 -----------------------------------
# 写在健康检查前面，编号排在后面是因为它是后加的。
PG_AI_COMPANIES=${JDY2_PAGE_AI_COMPANIES:-}
PG_WORKERS=${JDY2_PAGE_AI_WORKERS:-3}
PG_SHOT_USER=jdy2-pgshot
PG_SHOT_HOME=$JDY2_ROOT/pgshot
PG_SHOT_TOOL=$PG_TOOL/shoot
PG_SHOT_JOBS=$PG_ROOT/storage/app/shot-jobs
PG_SHOT_DIR=$PG_ROOT/storage/app/shots
PG_SHOT_SOCK_DIR=/run/jdy2-page-shoot
PG_SHOT_SOCK=$PG_SHOT_SOCK_DIR/shoot.sock
PG_SHOT_IMAGE=${JDY2_PAGE_SHOT_IMAGE:-mcr.microsoft.com/playwright:v1.49.0-noble}
PG_SHOT_STATE=off
[[ "$PG_AI_COMPANIES" =~ ^([0-9]+(,[0-9]+)*)?$ ]] || die "JDY2_PAGE_AI_COMPANIES 要是逗号隔开的企业号，现在不是"
[[ "$PG_WORKERS" =~ ^[1-6]$ ]] || die "JDY2_PAGE_AI_WORKERS 只能是 1～6"

env_has() { grep -qE "^$2=.+" "$1"; }
env_len() {   # 只报长度，不打印值
  local line; line=$(grep -m1 -E "^$2=" "$1" 2>/dev/null || true); line=${line#*=}; line=${line%$'\r'}
  line=${line#\"}; line=${line%\"}; line=${line#\'}; line=${line%\'}
  printf '%s' "${#line}"
}
env_eq_val() {   # env_eq_val <file> <KEY> <值>：文件里 KEY 的值（最后一行，去首尾引号）等于给定值返回 0；只在 bash 里比较，不打印
  local a="" line
  while IFS= read -r line || [[ -n "$line" ]]; do
    line=${line%$'\r'}
    if [[ "$line" == "$2="* ]]; then a=${line#*=}; fi
  done < "$1"
  a=${a%\"}; a=${a#\"}; a=${a%\'}; a=${a#\'}
  [[ "$a" == "$3" ]]
}
copy_key() {   # copy_key <页面服务 .env 里的名字> <jdy2.conf 里的名字> <写死系统 .env 里的名字前缀>：值不经过命令行参数、不打印
  # 页面服务 .env 里已经有非空值时**不覆盖**（XA · RA P1-1）：页面服务现用的密钥不会被 jdy2.conf / 写死系统里另一把悄悄换掉；
  # 两边不同只提醒。确实要换（轮换密钥）：jdy2.conf 写 JDY2_PAGE_AI_KEYS_OVERWRITE=1 再跑本脚本，换完删掉这行。
  local key="$1" conf_name="$2" hs_prefix="$3" value="" from="" line name
  local hs_env="${JDY2_PAGE_AI_KEYS_FROM:-$JDY2_ROOT/hardsys/console/.env}"
  if env_has "$f" "$key" && [[ "${JDY2_PAGE_AI_KEYS_OVERWRITE:-0}" != 1 ]]; then
    if [[ -n "${!conf_name:-}" ]] && ! env_eq_val "$f" "$key" "${!conf_name}"; then
      warn "  $key：页面服务 .env 里已有（$(env_len "$f" "$key") 位），与 jdy2.conf 的 $conf_name 不同——保留现有的不覆盖（要换：JDY2_PAGE_AI_KEYS_OVERWRITE=1）"
    else
      log "  $key：有（$(env_len "$f" "$key") 位，原来就在页面服务的 .env 里，不覆盖）"
    fi
    return 0
  fi
  if [[ -n "${!conf_name:-}" ]]; then
    value=${!conf_name}; from="jdy2.conf"
  elif [[ -f "$hs_env" ]]; then
    # 写死系统控制台每家配了两把（_A / _B）：页面助手用 _B，没有再用 _A，和控制台错开各用各的限流额度
    for name in "${hs_prefix}_B" "${hs_prefix}_A" "$hs_prefix"; do
      line=$(grep -m1 -E "^$name=" "$hs_env" || true); line=${line#*=}; line=${line%$'\r'}
      line=${line#\"}; line=${line%\"}; line=${line#\'}; line=${line%\'}
      if [[ -n "$line" ]]; then value=$line; from="写死系统控制台的 .env（$name）"; break; fi
    done
  fi
  if [[ -n "$value" ]]; then
    set_env "$f" "$key" "$value"
    log "  $key：有（${#value} 位，来自 $from）"
  elif env_has "$f" "$key"; then
    log "  $key：有（$(env_len "$f" "$key") 位，原来就在页面服务的 .env 里）"
  else
    set_env "$f" "$key" ""
    warn "  $key：没有"
  fi
}

set_env "$f" PAGE_AI_COMPANIES "$PG_AI_COMPANIES"
# ai-service 的地址和内部口令：总是写（AI 生成增强 A9）。ai-service 按需求书让页面 AI 做页面走 /api/v1/page-internal/*，
# 认的就是这把口令；以前只在页面助手开着时写，没开的实例上内部接口一律 403，ai-service 只能报「自定义页面服务暂时不可用（403）」。
set_env "$f" AI_SERVICE_URL "$(svc_url ai "${JDY2_AI_PORT:-9213}")"
if [[ -n "${JDY2_AI_INTERNAL_TOKEN:-}" ]]; then
  set_env "$f" AI_INTERNAL_TOKEN "$JDY2_AI_INTERNAL_TOKEN"
  # 自检：与 ai-service .env 的 AI_INTERNAL_TOKEN 一致（只在 bash 里比，不打印值）
  if env_same AI_INTERNAL_TOKEN "$f" "$JDY2_ROOT/ai-service/.env"; then
    log "  ai-service 内部口令：已写，与 ai-service 一致"
  else
    warn "  ai-service 内部口令：与 ai-service/.env 不一致或 ai-service 还没装（先跑 / 重跑 08-ai-service.sh 再跑本脚本）"
  fi
else
  warn "  jdy2.conf 里没有 JDY2_AI_INTERNAL_TOKEN（先跑 08-ai-service.sh）：助手不记点数、不查额度，ai-service 按需求书生成页面会被拒（403）"
fi
# 「按需求书生成页面」内部接口的专用口令（XA · RA P2-11）：page-internal 只认它，不再认 AI_INTERNAL_TOKEN
set_env "$f" PAGE_INTERNAL_AI_TOKEN "$JDY2_PAGE_INTERNAL_AI_TOKEN"
if env_same PAGE_INTERNAL_AI_TOKEN "$f" "$JDY2_ROOT/ai-service/.env"; then
  log "  页面服务专用内部口令：已写，与 ai-service 一致"
else
  warn "  页面服务专用内部口令：与 ai-service/.env 不一致或 ai-service 还没写（重跑 08-ai-service.sh；之前自定义页面会停在「待生成」）"
fi
# Kimi 密钥以 MOONSHOT_API_KEY 为准（config/models.php：MOONSHOT_* 有值时优先，KIMI_* 只兜底）；本脚本不写 KIMI_API_KEY。
# 有人手工在 .env 里配了不同的 KIMI_API_KEY 时提醒一句（只比较，不打印值）。
env_val_eq() {   # env_val_eq <file> <键1> <键2>：两个键的值（最后一行，去首尾引号）相同返回 0；只在 bash 里比较，不打印
  local a="" b="" line
  while IFS= read -r line || [[ -n "$line" ]]; do
    line=${line%$'\r'}
    if [[ "$line" == "$2="* ]]; then a=${line#*=}; fi
    if [[ "$line" == "$3="* ]]; then b=${line#*=}; fi
  done < "$1"
  a=${a%\"}; a=${a#\"}; b=${b%\"}; b=${b#\"}
  [[ "$a" == "$b" ]]
}
if env_has "$f" KIMI_API_KEY && env_has "$f" MOONSHOT_API_KEY && ! env_val_eq "$f" KIMI_API_KEY MOONSHOT_API_KEY; then
  warn "  .env 里 KIMI_API_KEY 与 MOONSHOT_API_KEY 不同：页面服务用 MOONSHOT_API_KEY，KIMI_API_KEY 不生效"
fi
if [[ -z "$PG_AI_COMPANIES" ]]; then
  log "页面助手：没开（jdy2.conf 里没有 JDY2_PAGE_AI_COMPANIES）；后台进程和截图都不装"
  set_env "$f" PAGE_SHOT_DRIVER off
  rm -f /etc/cron.d/jdy2-page-worker
else
  log "页面助手：对企业 $PG_AI_COMPANIES 开"
  # -- 9.1 密钥和 ai-service -----------------------------------------------------------
  copy_key MOONSHOT_API_KEY JDY2_PAGE_MOONSHOT_API_KEY MOONSHOT_API_KEY
  copy_key DASHSCOPE_API_KEY JDY2_PAGE_DASHSCOPE_API_KEY DASHSCOPE_API_KEY
  copy_key ZHIPU_API_KEY JDY2_PAGE_ZHIPU_API_KEY ZHIPU_API_KEY
  env_has "$f" MOONSHOT_API_KEY || env_has "$f" DASHSCOPE_API_KEY || env_has "$f" ZHIPU_API_KEY || warn "  三家的密钥一把都没有：助手的接口会回「没配好」"
  [[ -n "${JDY2_PAGE_AI_MODELS:-}" ]] && set_env "$f" PAGE_AI_MODELS "$JDY2_PAGE_AI_MODELS"
  if [[ -n "${JDY2_AI_INTERNAL_TOKEN:-}" ]]; then log "  记点数、查额度：已接 ai-service 的内部口令（上面已写）"; fi
  chmod 640 "$f"; chown root:$RUN_GROUP "$f"

  # -- 9.2 后台进程（cron + flock）------------------------------------------------------
  # page:assist-work 认领排着队的任务；55 秒以后不再接新的、手上那个做完才退，下一分钟再起（代码更新后最多一分钟用上新的）。
  # 等人回答的时候任务不占进程。
  worker="$JDY2_BIN/page-worker.sh"; guard_path "$worker"
  cat > "$worker" <<EOF
#!/usr/bin/env bash
# jdy2 自定义页面助手的后台进程。由 /etc/cron.d/jdy2-page-worker 每分钟拉起；参数是实例号，每个实例一把 flock 锁。
# 由 22-page-service.sh 生成，别手改。
n="\${1:-1}"
[[ "\$n" =~ ^[1-6]\$ ]] || exit 2
cd $PG_ROOT || exit 1
exec flock -n $JDY2_ROOT/run/page-worker-\$n.lock \\
  /usr/bin/php -d memory_limit=384M $PG_ROOT/artisan page:assist-work --seconds=55 \\
  >> $JDY2_LOG/page-worker.log 2>&1
EOF
  chmod 755 "$worker"
  cron="/etc/cron.d/jdy2-page-worker"; guard_path "$cron"
  {
    echo "# jdy2 自定义页面助手的后台进程 —— 每分钟确保 $PG_WORKERS 个在跑（flock）。由 22-page-service.sh 生成，别手改。"
    echo "SHELL=/bin/bash"
    echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
    for i in $(seq 1 "$PG_WORKERS"); do echo "* * * * * $RUN_USER $worker $i"; done
  } | cron_filter > "$cron"
  chmod 644 "$cron"
  # jdy2-admin: FD4 安全修复（P1）：run 目录必须归 root（root 的 log-digest / cronwrap / 锁都在这里）；原来这行每次重跑都把它改回 nginx。
  # 运行用户要用的锁文件预先建好（同 08 的 ai-worker）
  for i in $(seq 1 "$PG_WORKERS"); do ensure_run_lock "page-worker-$i.lock"; done
  touch "$JDY2_LOG/page-worker.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/page-worker.log"
  log "  后台进程：$PG_WORKERS 个，每分钟由 cron 拉起，日志 $JDY2_LOG/page-worker.log"

  # -- 9.3 截图 -----------------------------------------------------------------------
  install -d -o $RUN_USER -g $RUN_GROUP -m 750 "$PG_SHOT_DIR"
  if [[ "${JDY2_PAGE_SHOT:-on}" == off ]]; then
    log "  截图：JDY2_PAGE_SHOT=off，不装（助手不看图）"
  elif ! command -v podman >/dev/null 2>&1; then
    warn "  截图：这台机器没有 podman，不装（助手不看图）"
  elif [[ ! -f "$PG_SHOT_TOOL/shoot.mjs" || ! -f "$PG_SHOT_TOOL/serve.sh" || ! -f "$PG_SHOT_TOOL/package-lock.json" ]]; then
    warn "  截图：缺 $PG_SHOT_TOOL（先 push-dir -Local page-service\\toolchain\\shoot），不装"
  else
    guard_path "$PG_SHOT_HOME"
    # 用户：不能登录、家目录在 /opt/jdy2 下（镜像就存在它的家目录里，约 2.5 GB）
    if ! id "$PG_SHOT_USER" >/dev/null 2>&1; then
      useradd --system --user-group --create-home --home-dir "$PG_SHOT_HOME" --shell /usr/sbin/nologin "$PG_SHOT_USER" || die "建不了用户 $PG_SHOT_USER"
      log "  截图：建了系统用户 $PG_SHOT_USER"
    fi
    PG_SHOT_UID=$(id -u "$PG_SHOT_USER"); PG_SHOT_GROUP=$(id -gn "$PG_SHOT_USER")
    chown "$PG_SHOT_USER:$PG_SHOT_GROUP" "$PG_SHOT_HOME"; chmod 700 "$PG_SHOT_HOME"
    # rootless 容器要一段 subuid / subgid：两个文件里都没有它才加，接在现有各段的后面
    if ! grep -qE "^$PG_SHOT_USER:" /etc/subuid || ! grep -qE "^$PG_SHOT_USER:" /etc/subgid; then
      next=$(cat /etc/subuid /etc/subgid 2>/dev/null | awk -F: 'BEGIN { m = 200000 } NF >= 3 && $2 + $3 > m { m = $2 + $3 } END { print m }')
      grep -qE "^$PG_SHOT_USER:" /etc/subuid || usermod --add-subuids "$next-$((next + 65535))" "$PG_SHOT_USER" || die "加 subuid 失败"
      grep -qE "^$PG_SHOT_USER:" /etc/subgid || usermod --add-subgids "$next-$((next + 65535))" "$PG_SHOT_USER" || die "加 subgid 失败"
      log "  截图：给 $PG_SHOT_USER 加了 subuid / subgid（从 $next 起 65536 个）"
    fi
    loginctl enable-linger "$PG_SHOT_USER" 2>/dev/null || true
    systemctl start "user@$PG_SHOT_UID.service" 2>/dev/null || true
    for i in $(seq 1 20); do [[ -S "/run/user/$PG_SHOT_UID/bus" ]] && break; sleep 0.5; done
    [[ -d "/run/user/$PG_SHOT_UID" ]] || warn "  /run/user/$PG_SHOT_UID 不存在，rootless podman 会起不来"
    shot_podman() {   # 先 cd /：runuser 继承 root 的当前目录，这个用户进不去会报错
      (cd / && runuser -u "$PG_SHOT_USER" -- env HOME="$PG_SHOT_HOME" XDG_RUNTIME_DIR="/run/user/$PG_SHOT_UID" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$PG_SHOT_UID/bus" podman "$@")
    }
    shot_podman system migrate >/dev/null 2>&1 || true

    # 截图脚本的依赖（playwright-core，版本和镜像对着；不下载浏览器）
    shot_sum=$(sha256sum "$PG_SHOT_TOOL/package-lock.json" | cut -d' ' -f1)
    if [[ "$(cat "$PG_SHOT_TOOL/node_modules/.jdy2-lock-sum" 2>/dev/null || true)" != "$shot_sum" ]]; then
      log "  npm ci（截图脚本的依赖）"
      (cd "$PG_SHOT_TOOL" && PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm ci --no-audit --no-fund --loglevel=error 2>&1 | tail -5) || die "截图脚本 npm ci 失败"
      [[ -d "$PG_SHOT_TOOL/node_modules/playwright-core" ]] || die "npm ci 以后没有 playwright-core"
      printf '%s\n' "$shot_sum" > "$PG_SHOT_TOOL/node_modules/.jdy2-lock-sum"
    fi
    chown -R root:root "$PG_SHOT_TOOL"; chmod -R u+rwX,go+rX,go-w "$PG_SHOT_TOOL"; chmod 755 "$PG_SHOT_TOOL/serve.sh"

    # 镜像
    if ! shot_podman image exists "$PG_SHOT_IMAGE"; then
      hs_uid=$(id -u jdy2-hs 2>/dev/null || true)
      hs_podman() { (cd / && runuser -u jdy2-hs -- env HOME=/home/jdy2-hs XDG_RUNTIME_DIR="/run/user/$hs_uid" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$hs_uid/bus" podman "$@"); }
      if [[ -n "${JDY2_PAGE_SHOT_IMAGE_TAR:-}" && -f "${JDY2_PAGE_SHOT_IMAGE_TAR:-}" ]]; then
        log "  截图镜像：从 $JDY2_PAGE_SHOT_IMAGE_TAR 导入"
        shot_podman load -q < "$JDY2_PAGE_SHOT_IMAGE_TAR" 2>&1 | tail -2 || warn "  导入失败"
      elif [[ -n "$hs_uid" ]] && hs_podman image exists "$PG_SHOT_IMAGE" 2>/dev/null; then
        log "  截图镜像：本机写死系统的用户有一份，导出再导入到 $PG_SHOT_USER 名下（约 2.5 GB，几分钟；那一份不动）"
        hs_podman save "$PG_SHOT_IMAGE" 2>/dev/null | shot_podman load -q 2>&1 | tail -2 || warn "  导出导入失败"
      elif [[ -n "${JDY2_PAGE_SHOT_IMAGE_MIRROR:-}" ]]; then
        log "  截图镜像：podman pull $JDY2_PAGE_SHOT_IMAGE_MIRROR → tag 为 $PG_SHOT_IMAGE"
        (shot_podman pull -q "$JDY2_PAGE_SHOT_IMAGE_MIRROR" 2>&1 | tail -3) && shot_podman tag "$JDY2_PAGE_SHOT_IMAGE_MIRROR" "$PG_SHOT_IMAGE" || warn "  拉取失败"
      else
        log "  截图镜像：podman pull $PG_SHOT_IMAGE（约 2.5 GB）"
        (shot_podman pull -q "$PG_SHOT_IMAGE" 2>&1 | tail -3) || warn "  拉取失败"
      fi
    fi
    if shot_podman image exists "$PG_SHOT_IMAGE"; then
      log "  截图镜像：$(shot_podman images --format '{{.Repository}}:{{.Tag}} {{.Size}}' 2>/dev/null | grep -F "${PG_SHOT_IMAGE%%:*}" | head -1)"
      # 任务目录：页面服务的用户建任务、写数据；截图用户（目录的组）读数据、写图。带 setgid，里面新建的跟着这个组。
      install -d -o $RUN_USER -g "$PG_SHOT_GROUP" -m 2770 "$PG_SHOT_JOBS"
      find "$PG_SHOT_JOBS" -mindepth 1 -maxdepth 1 -mmin +60 -exec rm -rf {} + 2>/dev/null || true

      shot_sock_unit=/etc/systemd/system/jdy2-page-shoot.socket; guard_path "$shot_sock_unit"
      shot_svc_unit=/etc/systemd/system/jdy2-page-shoot@.service; guard_path "$shot_svc_unit"
      cat > "$shot_sock_unit" <<EOF
# jdy2 自定义页面助手：截图的入口。页面服务的后台进程（$RUN_USER）连这个 socket 写一行「任务号 页面文件编号 运行库版本」，
# 每个连接由 systemd 拉起一次截图（以 $PG_SHOT_USER 的身份起一个断网的容器）。
# 由 /opt/jdy2/bin/22-page-service.sh 生成，别手改。
[Unit]
Description=jdy2 page-service screenshot socket

[Socket]
ListenStream=$PG_SHOT_SOCK
SocketUser=root
SocketGroup=$RUN_GROUP
SocketMode=0660
DirectoryMode=0755
Accept=yes
MaxConnections=$PG_WORKERS
Backlog=8

[Install]
WantedBy=sockets.target
EOF
      cat > "$shot_svc_unit" <<EOF
# jdy2 自定义页面助手：拍一张图（一个连接一次）。标准输入输出就是那条连接：读一行、拍、回一行、退出。
# 以 $PG_SHOT_USER 跑（rootless podman 要它自己的用户会话：linger 开着，XDG_RUNTIME_DIR 在 serve.sh 里设）。
# 这里不能加 NoNewPrivileges / RestrictNamespaces 这一类：rootless podman 要用 newuidmap 和用户命名空间。
# 真正的隔离在容器上：没有网、文件系统只读、去掉全部特权、限内存和进程数（见 toolchain/shoot/serve.sh）。
# 由 /opt/jdy2/bin/22-page-service.sh 生成，别手改。
[Unit]
Description=jdy2 page-service screenshot (one page per connection)
CollectMode=inactive-or-failed

[Service]
ExecStart=/bin/bash $PG_SHOT_TOOL/serve.sh
User=$PG_SHOT_USER
Group=$PG_SHOT_GROUP
WorkingDirectory=/
StandardInput=socket
StandardOutput=socket
StandardError=journal
Environment=HOME=$PG_SHOT_HOME
Environment=PG_SHOT_JOBS=$PG_SHOT_JOBS
Environment=PG_SHOT_RT=$PG_TOOL/dist/pg/rt
Environment=PG_SHOT_BUNDLES=$PG_BUNDLES
Environment=PG_SHOT_TOOL=$PG_SHOT_TOOL
Environment=PG_SHOT_IMAGE=$PG_SHOT_IMAGE
Environment=PG_SHOT_TIMEOUT=120
UMask=0007
RuntimeMaxSec=145
TimeoutStopSec=5
EOF
      systemctl daemon-reload
      systemctl enable --now jdy2-page-shoot.socket >/dev/null 2>&1 || { systemctl status jdy2-page-shoot.socket --no-pager | tail -5; die "截图 socket 没起来"; }
      systemctl restart jdy2-page-shoot.socket
      [[ -S "$PG_SHOT_SOCK" ]] || die "截图 socket $PG_SHOT_SOCK 没有"
      log "  截图 socket：$(systemctl is-active jdy2-page-shoot.socket) $(stat -c '%U:%G %a' "$PG_SHOT_SOCK")"
      PG_SHOT_STATE=socket
    else
      warn "  截图镜像没装上：助手先不看图（装好镜像以后重跑本脚本）"
    fi
  fi
  set_env "$f" PAGE_SHOT_DRIVER "$PG_SHOT_STATE"
  set_env "$f" PAGE_SHOT_SOCKET "$PG_SHOT_SOCK"
  set_env "$f" PAGE_SHOT_JOBS_DIR "$PG_SHOT_JOBS"
  set_env "$f" PAGE_SHOT_DIR "$PG_SHOT_DIR"
  artisan "$PG_ROOT" optimize:clear >/dev/null
  chown -R $RUN_USER:$RUN_GROUP "$PG_ROOT/storage/framework" "$PG_ROOT/storage/logs" "$PG_ROOT/bootstrap/cache"
  # 自检：模型配了哪几个、截图通不通（真起一次容器拍一张固定的页面）。只打印名字和「有 / 没有」，不打印密钥。
  check_args=(); [[ "$PG_SHOT_STATE" == socket ]] && check_args+=(--shot)
  (cd "$PG_ROOT" && runuser -u "$RUN_USER" -- php artisan page:assist-check "${check_args[@]}" --no-interaction 2>&1 | sed 's/^/  /') || warn "  助手自检没过，看上面的输出"
fi

# jdy2-admin: FD4：jdy-log-client 的 outbox → log-service 每分钟投一次（本服务没有 schedule:run，单列一条；flock 防重入，锁被占那轮记「跳过」）
flush_cron="/etc/cron.d/jdy2-page-log-flush"; guard_path "$flush_cron"
cron_filter > "$flush_cron" <<EOF
# jdy2 page：审计 outbox → log-service，每分钟一次（由 22-page-service.sh 生成，别手改）
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh page-log-flush -d $PG_ROOT -k 75 -- flock -n -E 75 $JDY2_ROOT/run/page-log-flush.lock timeout -k 30 300 /usr/bin/php artisan jdy-log:flush --no-interaction >> $JDY2_LOG/page-log-flush.log 2>&1
EOF
chmod 644 "$flush_cron"
ensure_run_lock page-log-flush.lock
touch "$JDY2_LOG/page-log-flush.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/page-log-flush.log"

# ---- 8. 健康 ----------------------------------------------------------------------
rt=$("$NODE_BIN" -p "require('$PG_TOOL/dist/current.json').version")
log "健康：/up=$(http_code "http://127.0.0.1:$PG_PORT/up") /health=$(http_code "http://127.0.0.1:$PG_PORT/health")"
log "配置：$(curl -s -m 5 "http://127.0.0.1:$PG_PORT/health")"
log "不带内部口令直连（应为 403）：$(http_code "http://127.0.0.1:$PG_PORT/api/v1/pages?system_id=1")"
# W5：调上游时补服务间口令的 Provider 要注册上，.env 要有口令（只看有没有，不打印值）；没有的话打开服务间口令强制后页面全部取不到数据
if grep -q 'Jdy2InternalTokenServiceProvider' "$PG_ROOT/bootstrap/providers.php" 2>/dev/null && grep -qE '^INTERNAL_SERVICE_TOKEN=.+' "$f"; then
  log "服务间口令：Provider 已注册，.env 有 INTERNAL_SERVICE_TOKEN"
else
  warn "服务间口令：page-service 没有注册 Jdy2InternalTokenServiceProvider 或 .env 缺 INTERNAL_SERVICE_TOKEN（代码没同步全？）——打开 users/company/forms 服务间口令强制前必须补上"
fi
log "对外端口上不应该有 $PG_PORT：$(ss -ltn 2>/dev/null | grep -E ":$PG_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
front_port=$FRONT_PORT
log "运行库地址（应为 200 200 200）：$(http_code "http://127.0.0.1:$front_port/pg/rt/$rt/shell.html") $(http_code "http://127.0.0.1:$front_port/pg/rt/$rt/frame.html") $(http_code "http://127.0.0.1:$front_port/pg/rt/$rt/runtime.js")"
log "别的地址（应为 404 404 404）：$(http_code "http://127.0.0.1:$front_port/pg/") $(http_code "http://127.0.0.1:$front_port/pg/rt/$rt/current.json") $(http_code "http://127.0.0.1:$front_port/pg/b/00000000000000000000000000000000/page.js")"
log "frame.html 的策略头：$(curl -s -m 5 -o /dev/null -D - "http://127.0.0.1:$front_port/pg/rt/$rt/frame.html" | grep -ci '^content-security-policy:.*connect-src .none.') 个（应为 1）"
# 用页面服务的身份（$RUN_USER）经 socket 真编一个页面
smoke=$(runuser -u "$RUN_USER" -- php -r '
  $c = @stream_socket_client("unix://" . $argv[1], $errno, $errstr, 3);
  if (!$c) { echo "connect-failed"; exit; }
  stream_set_timeout($c, 25);
  fwrite($c, json_encode(["source" => file_get_contents($argv[2]), "sources" => ["hazards"]]));
  stream_socket_shutdown($c, STREAM_SHUT_WR);
  $d = json_decode((string) stream_get_contents($c), true);
  echo is_array($d) ? (($d["ok"] ?? false) ? "ok " . strlen((string) $d["js"]) . " bytes, " . ($d["ms"] ?? "?") . " ms" : "errors: " . json_encode($d["errors"], JSON_UNESCAPED_UNICODE)) : "no-reply";
' "$PG_SOCK" "$PG_TOOL/test/fixtures/ok.vue" 2>&1 || true)
log "经 socket 编译一个页面：$smoke"
[[ "$smoke" == ok* ]] || warn "编译进程没有正常回结果，看 journalctl -u 'jdy2-page-build@*' -n 30"
log "下一步：bash $JDY2_BIN/apply-overlay.sh backend（网关转发 + 栏目类型 + 网关的内部口令），再 bash $JDY2_BIN/05-frontend.sh"
echo JDY2_22_DONE
