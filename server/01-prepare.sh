#!/usr/bin/env bash
# 01：服务器准备 —— 装 git、建目录、生成 jdy2 库密码、建 MySQL 用户与 8 个库、写 MySQL / php-fpm 的全局参数。幂等，可重复跑。
#     01-prepare.sh --compat-check   只检查「Ubuntu / Debian 兼容层」齐不齐，不改任何东西
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# ---- 0. Ubuntu / Debian 兼容层 ------------------------------------------------------------------
# 全套脚本是按 CentOS 的路径和服务名写的：/etc/php-fpm.d、php-fpm 命令和服务、/run/php-fpm、nginx 用户、mysqld 服务、
# nginx 的 log_format main。开发服务器是 Ubuntu 24.04，靠一套手工做的「兼容层」才跑得起来，而那套东西原先不在仓库里，
# 少一项对应的脚本就停。这里把它写成代码：在 Debian 系上逐项检查，缺的补上；CentOS 系上什么都不做。幂等。
# 这一段写的是系统级的路径（不是 jdy2- 开头的），所以不经过 guard_path，每一项都只在「缺」的时候才动，改 nginx.conf 之前留备份。
compat_layer() {   # compat_layer <check|apply>
  local mode="$1" miss=0 phpv fpmbin unit nconf
  [[ -f /etc/debian_version ]] || { [[ "$mode" == check ]] && log "不是 Debian / Ubuntu，不需要兼容层"; return 0; }
  note() { if [[ "$mode" == check ]]; then warn "   缺：$*"; miss=$((miss+1)); else log "   补：$*"; fi; }
  fpmbin=$(ls /usr/sbin/php-fpm[0-9]* 2>/dev/null | sort -V | tail -1 || true)
  # jdy2-multihost: 数据库机、入口机不装 php，兼容层里 php 那几项跳过（nginx 用户、nginx、cron 那几项照做）
  if [[ -z "$fpmbin" ]] && code_host; then warn "没装 php-fpm（apt install php8.3-fpm 等），兼容层做不了"; return 1; fi
  phpv=${fpmbin#/usr/sbin/php-fpm}
  # 运行用户 nginx（各服务的 .env 是 640 root:nginx，php-fpm 池和 nginx 工作进程都以它跑）
  if ! id nginx >/dev/null 2>&1; then note "系统用户 nginx"; [[ "$mode" == apply ]] && useradd -r -M -s /usr/sbin/nologin -d /nonexistent nginx; fi
  if [[ -n "$fpmbin" ]]; then
  # 池目录、命令、服务名
  if [[ ! -e /etc/php-fpm.d ]]; then note "/etc/php-fpm.d → /etc/php/$phpv/fpm/pool.d"; [[ "$mode" == apply ]] && ln -s "/etc/php/$phpv/fpm/pool.d" /etc/php-fpm.d; fi
  if ! command -v php-fpm >/dev/null 2>&1; then note "/usr/local/sbin/php-fpm → $fpmbin"; [[ "$mode" == apply ]] && ln -s "$fpmbin" /usr/local/sbin/php-fpm; fi
  if ! systemctl cat php-fpm.service >/dev/null 2>&1; then note "服务别名 php-fpm.service → php$phpv-fpm.service"; [[ "$mode" == apply ]] && ln -s "/lib/systemd/system/php$phpv-fpm.service" /etc/systemd/system/php-fpm.service && systemctl daemon-reload; fi
  fi
  if ! systemctl cat mysqld.service >/dev/null 2>&1 && systemctl cat mysql.service >/dev/null 2>&1; then note "服务别名 mysqld.service → mysql.service"; [[ "$mode" == apply ]] && ln -s /lib/systemd/system/mysql.service /etc/systemd/system/mysqld.service && systemctl daemon-reload; fi
  if [[ -n "$fpmbin" ]]; then
  # socket 目录（重启后要能重建）和日志目录
  unit=/etc/tmpfiles.d/jdy2-php-fpm.conf
  if [[ ! -f "$unit" ]]; then note "$unit（/run/php-fpm）"; if [[ "$mode" == apply ]]; then guard_path "$unit"; printf 'd /run/php-fpm 0755 root root -\n' > "$unit"; systemd-tmpfiles --create "$unit"; fi; fi
  if [[ ! -d /var/log/php-fpm ]]; then note "/var/log/php-fpm"; [[ "$mode" == apply ]] && install -d -m 755 /var/log/php-fpm; fi
  # Debian 自带的 php-fpm 默认池（www）占着进程，用不上；不删，只提示
  [[ ! -f "/etc/php/$phpv/fpm/pool.d/www.conf" ]] || warn "   提示：默认池 /etc/php/$phpv/fpm/pool.d/www.conf 还在（用不上，可以改名停用；至少要留一个池 php-fpm 才起得来，装完 04 之后再处理）"
  fi
  # nginx：工作进程以 nginx 用户跑（上传文件去掉了 other 的读权限，www-data 读不到）；站点模板都用名叫 main 的日志格式
  nconf=/etc/nginx/nginx.conf
  if [[ -f "$nconf" ]]; then
    if ! grep -qE '^[[:space:]]*user[[:space:]]+nginx[[:space:];]' "$nconf"; then
      note "$nconf 的 user 改成 nginx"
      if [[ "$mode" == apply ]]; then
        cp -p "$nconf" "$nconf.jdy2-bak-$(date +%Y%m%d%H%M%S)"
        if grep -qE '^[[:space:]]*user[[:space:]]' "$nconf"; then sed -i -E '0,/^[[:space:]]*user[[:space:]].*/s//user nginx;/' "$nconf"; else sed -i '1i user nginx;' "$nconf"; fi
      fi
    fi
    # 先整段取出再 grep：直接 `nginx -T | grep -q` 在 pipefail 下，grep 一命中就退出、nginx -T 吃 SIGPIPE，整条管道算失败，会误判成「没有」
    ngt=$(nginx -T 2>/dev/null || true)
    if ! grep -qE '^[[:space:]]*log_format[[:space:]]+main[[:space:]]' <<<"$ngt"; then
      note "nginx 的 log_format main（写在 /etc/nginx/conf.d/jdy2-00-logformat.conf）"
      if [[ "$mode" == apply ]]; then
        guard_path /etc/nginx/conf.d/jdy2-00-logformat.conf
        cat > /etc/nginx/conf.d/jdy2-00-logformat.conf <<'EOF'
# jdy2：各站点 access_log 用的日志格式（CentOS 的 nginx.conf 自带，Debian 系没有）。由 01-prepare.sh 生成。
log_format  main  '$remote_addr - $remote_user [$time_local] "$request" '
                  '$status $body_bytes_sent "$http_referer" '
                  '"$http_user_agent" "$http_x_forwarded_for"';
EOF
      fi
    fi
    grep -qE 'include[[:space:]]+/etc/nginx/conf\.d/\*\.conf' "$nconf" || warn "   注意：$nconf 没有 include /etc/nginx/conf.d/*.conf，jdy2 的站点不会被加载（手工加在 http 块里）"
    if [[ "$mode" == apply ]] && ! nginx -t >/dev/null 2>&1; then nginx -t || true; die "兼容层改完后 nginx -t 不过：看上面的报错；nginx.conf 的备份是 $nconf.jdy2-bak-*"; fi
  else
    warn "   没装 nginx"
  fi
  # cron：Debian 自带的 cron 不认 CRON_TZ，所有定时任务会按系统时区触发；要装 cronie
  if ! command -v crond >/dev/null 2>&1; then note "cronie（Debian 自带的 cron 不认 CRON_TZ）"; if [[ "$mode" == apply ]]; then apt-get -y -q install cronie >/dev/null && systemctl disable -q --now cron 2>/dev/null || true; systemctl enable -q --now cronie 2>/dev/null || warn "   cronie 没装上：定时任务会按系统时区触发"; fi; fi
  command -v setfacl >/dev/null 2>&1 || { note "acl 包（setfacl）"; [[ "$mode" == apply ]] && apt-get -y -q install acl >/dev/null; }
  if [[ "$mode" == check ]]; then
    if (( miss )); then warn "兼容层缺 $miss 项（跑一次 01-prepare.sh 会补上）"; return 1; fi
    log "兼容层齐全（php-fpm $phpv）"
  fi
  return 0
}
if [[ "${1:-}" == "--compat-check" ]]; then compat_layer check; exit $?; fi
[[ "$(id -u)" == 0 ]] || die "要 root"
log "0) Ubuntu / Debian 兼容层"
compat_layer apply

log "1) git"
if ! command -v git >/dev/null 2>&1; then
  if command -v dnf >/dev/null 2>&1; then dnf -y -q install git >/dev/null; else apt-get -y -q install git >/dev/null; fi
fi
git --version

log "2) 目录"
mkdir -p "$JDY2_BIN" "$JDY2_LOG" "$JDY2_BAK"
# bin 里的脚本由 root 的 cron 执行，备份里是全部企业的库：都只能 root 写 / 读
chown root:root "$JDY2_BIN" "$JDY2_BAK"; chmod 755 "$JDY2_BIN"; chmod 700 "$JDY2_BAK"
install -d -o root -g root -m 755 "$JDY2_ROOT/run"   # 锁文件目录，见 lib.sh 的 ensure_run_lock
chmod 755 "$JDY2_ROOT"   # nginx 要进来读 vueweb/dist；里面的密钥文件（jdy2.conf / .gitee-credentials / ssl）各自是 600 / 700

# jdy2-multihost: 不放整套代码的机器（数据库机、入口机、卫星机）到这里为止只差全局参数——应用连库的口令、账号、平台库都由任务机建
if ! code_host; then
  [[ -f "$JDY2_CONF" ]] || die "缺 $JDY2_CONF：多机里每台机器先放好自己的 jdy2.conf（JDY2_ROLES、JDY2_BIND_ADDR 和整套拓扑；cluster.sh conf 会生成）"
  chmod 600 "$JDY2_CONF"
  load_conf
  log "3)～6) 这台不放整套应用代码（角色 $JDY2_ROLES）：库口令、账号、平台库由任务机建，跳过"
else
need_secrets
log "3) 库密码"
# jdy2.conf 可以事先建好（新机器要先写 JDY2_PUBLIC_HOST / JDY2_ENV），这里只在缺 JDY2_DB_PASS 时补一行
if ! grep -qE '^JDY2_DB_PASS=.+' "$JDY2_CONF" 2>/dev/null; then
  umask 077
  printf 'JDY2_DB_PASS=%s\n' "$(openssl rand -hex 12)" >> "$JDY2_CONF"
  umask 022
  log "   已生成库密码，写入 $JDY2_CONF"
else
  log "   $JDY2_CONF 里已有库密码，沿用"
fi
chmod 600 "$JDY2_CONF"
load_conf
log "   本机地址 PUBLIC_HOST=$PUBLIC_HOST   运行环境 JDY2_ENV=$JDY2_ENV"
# jdy2-multihost: 库不在本机时，建库建账号走数据库机上的管理账号 jdy2_admin（38-db-host.sh 建的，只管 jdy2_% 库）。
# 它的口令 JDY2_DB_ADMIN_PASS 由数据库机生成、随密钥包到这台的 jdy2.conf；这里把它写成 mysql_root 认的那个选项文件（600，不打印）。
if ! has_role db; then
  [[ -n "${JDY2_DB_ADMIN_PASS:-}" ]] || die "jdy2.conf 里没有 JDY2_DB_ADMIN_PASS：先在数据库机跑 38-db-host.sh，再 cluster-secrets.sh export-db | ssh 这台 cluster-secrets.sh import"
  guard_path "$JDY2_MYSQL_ROOT_CNF"
  ( umask 077; printf '[client]\nhost=%s\nuser=%s\npassword="%s"\n' "$(db_host)" "${JDY2_DB_ADMIN_USER:-jdy2_admin}" "$JDY2_DB_ADMIN_PASS" > "$JDY2_MYSQL_ROOT_CNF.tmp" ) && mv -f "$JDY2_MYSQL_ROOT_CNF.tmp" "$JDY2_MYSQL_ROOT_CNF"
  chown root:root "$JDY2_MYSQL_ROOT_CNF"; chmod 600 "$JDY2_MYSQL_ROOT_CNF"
  MYSQL_ROOT_ARGS=("--defaults-extra-file=$JDY2_MYSQL_ROOT_CNF")
  log "   库在 $(db_host)：管理连接写进 $JDY2_MYSQL_ROOT_CNF（账号 ${JDY2_DB_ADMIN_USER:-jdy2_admin}）"
fi
# mysql_root 把报错丢掉了，root 连不上时后面会不出声地停下，先在这里说清楚
mysql_root -e 'SELECT 1' >/dev/null || die "MySQL root 连不上：把 root 口令写进 $JDY2_MYSQL_ROOT_CNF（600；三行：[client] / user=root / password=口令）。没有这个文件时不带口令走本机 socket（只有 root 是 auth_socket 的系统才连得上）"

log "4) MySQL 用户 $DB_USER（仅 ${DB_PREFIX}% 权限）"
mysql_root <<SQL
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost'  IDENTIFIED BY '$JDY2_DB_PASS';
ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_DB_PASS';
ALTER USER '$DB_USER'@'localhost'  IDENTIFIED BY '$JDY2_DB_PASS';
GRANT ALL PRIVILEGES ON \`jdy2\\_%\`.* TO '$DB_USER'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \`jdy2\\_%\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL
# jdy2-multihost: 多机时应用机 / 任务机从内网地址连库，给这些来源补同一个账号（单机没有额外来源，这一句什么都不做）
db_grant_extra_hosts "$DB_USER" "$JDY2_DB_PASS" "GRANT ALL PRIVILEGES ON \`jdy2\\_%\`.* TO '$DB_USER'@'@HOST@'" || die "给内网来源建 $DB_USER 账号失败"

log "5) 平台库"
create_db() { local db="${DB_PREFIX}$4"; guard_db "$db"; mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$db\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"; echo "   $db"; }
each_app create_db

log "6) 用 jdy2 账号自检权限"
mysql_jdy2 -N -e "SHOW DATABASES LIKE 'jdy2\\_%'"
if mysql_jdy2 -N -e "SELECT 1 FROM newcube.migrations LIMIT 1" >/dev/null 2>&1; then
  die "jdy2 账号竟然能读现网 newcube 库，权限不对，停"
else
  log "   jdy2 读不到现网 newcube 库 ✔（预期）"
fi
fi   # code_host

log "7) MySQL / php-fpm 全局参数"
# —— MySQL：默认 max_connections=151，比各 php-fpm 池的进程总数（两百多，租户服务每个进程还要两条连接）还少，高峰会 Too many connections；
#    buffer pool 默认 128M；慢查询日志默认关。写一个 jdy2 专用的配置片段，并用 SET GLOBAL 让它立刻生效（这三项都能在线改，不用重启）。
#    按服务拆 MySQL 账号这一轮不做（现在所有服务共用 jdy2 账号）：上面第 4 步的建用户语句集中在一处，以后拆的时候照 21-docgen-service.sh 的做法逐个服务加。
mycnf=""
if [[ -d /etc/mysql/mysql.conf.d ]]; then mycnf=/etc/mysql/mysql.conf.d/jdy2-tuning.cnf
elif [[ -d /etc/my.cnf.d ]]; then mycnf=/etc/my.cnf.d/jdy2-tuning.cnf; fi
# jdy2-multihost: MySQL 的参数只在数据库机上写（别的机器上就算装了客户端、有这个目录也不写）
if ! has_role db; then
  log "   这台没有 db 角色：MySQL 参数在数据库机上写（那边跑 01 和 38-db-host.sh）"
elif [[ -n "$mycnf" ]]; then
  guard_path "$mycnf"
  # buffer pool：jdy2.conf 的 JDY2_MYSQL_BUFFER_POOL_MB 优先；没写就取内存的四分之一，最少 512M、最多 8G
  bp=${JDY2_MYSQL_BUFFER_POOL_MB:-}
  if [[ -z "$bp" ]]; then
    mem_mb=$(awk '/^MemTotal:/ {print int($2/1024)}' /proc/meminfo)
    bp=$(( mem_mb / 4 )); (( bp < 512 )) && bp=512; (( bp > 8192 )) && bp=8192
    # jdy2-multihost: 专门的数据库机（不放应用代码）给到内存的一半、最多 32G（同机还有 MongoDB、PostgreSQL、Redis）
    if ! code_host; then bp=$(( mem_mb / 2 )); (( bp < 512 )) && bp=512; (( bp > 32768 )) && bp=32768; fi
  fi
  [[ "$bp" =~ ^[0-9]+$ ]] || die "JDY2_MYSQL_BUFFER_POOL_MB 要是整数（MB）"
  mc=${JDY2_MYSQL_MAX_CONNECTIONS:-}
  if [[ -z "$mc" ]]; then
    mc=600
    # jdy2-multihost: 每台放代码的机器都有一整套 php-fpm 池，连接数上限按台数放大（最多 2400）；单机还是 600
    if ! is_single_host; then
      nh=$(printf '%s\n' ${JDY2_APP_HOSTS//,/ } $JDY2_WORKER_HOST | sort -u | grep -c . || true)
      (( nh > 1 )) && mc=$(( 600 * nh )); (( mc > 2400 )) && mc=2400
    fi
  fi
  [[ "$mc" =~ ^[0-9]+$ ]] || die "JDY2_MYSQL_MAX_CONNECTIONS 要是整数"
  cat > "$mycnf" <<EOF
# jdy2：MySQL 参数（由 /opt/jdy2/bin/01-prepare.sh 生成，别手改；要调改 jdy2.conf 后重跑 01）
[mysqld]
max_connections = $mc
innodb_buffer_pool_size = ${bp}M
slow_query_log = 1
long_query_time = 0.5
log_queries_not_using_indexes = 0
EOF
  chmod 644 "$mycnf"
  if mysql_root -e "SET GLOBAL max_connections=$mc; SET GLOBAL innodb_buffer_pool_size=$(( bp * 1024 * 1024 )); SET GLOBAL long_query_time=0.5; SET GLOBAL slow_query_log=1;"; then
    log "   $mycnf 已写，并已在线生效（max_connections=$mc，buffer pool=${bp}M，慢查询 0.5 秒）"
  else
    warn "   $mycnf 已写，但 SET GLOBAL 没成功：要等下次重启 MySQL 才生效"
  fi
else
  warn "   没找到 MySQL 的配置片段目录（/etc/mysql/mysql.conf.d 或 /etc/my.cnf.d），MySQL 参数没写"
fi
# —— php-fpm：process_control_timeout 默认是 0，reload 时不等子进程把手上的请求处理完就杀掉；而每次更新都要 reload，
#    正在提交的表单（MySQL、Mongo 写到一半）就会留下残缺数据。设成 30 秒。它是 [global] 的参数，写在池目录下的一个单独文件里。
fpmg=/etc/php-fpm.d/jdy2-00-global.conf; guard_path "$fpmg"
if [[ -d /etc/php-fpm.d ]]; then
  [[ -f "$fpmg" ]] && cp -p "$fpmg" "/tmp/jdy2-fpm-global.bak" || rm -f /tmp/jdy2-fpm-global.bak
  printf '; jdy2：php-fpm 全局参数（由 /opt/jdy2/bin/01-prepare.sh 生成，别手改）\n[global]\nprocess_control_timeout = 30s\n' > "$fpmg"
  if php-fpm -t >/dev/null 2>&1; then
    log "   $fpmg 已写（下次 reload php-fpm 起生效）"
  else
    # 校验不过就撤回，不留坏文件
    if [[ -f /tmp/jdy2-fpm-global.bak ]]; then mv -f /tmp/jdy2-fpm-global.bak "$fpmg"; else rm -f "$fpmg"; fi
    warn "   php-fpm -t 没过，已撤回 $fpmg；请手工在 php-fpm.conf 的 [global] 里加 process_control_timeout = 30s"
  fi
  rm -f /tmp/jdy2-fpm-global.bak
fi

log "8) Gitee 凭据"
if [[ -f "$JDY2_GIT_CRED" ]]; then chmod 600 "$JDY2_GIT_CRED"; log "   $JDY2_GIT_CRED 就绪"; else warn "   还没上传 $JDY2_GIT_CRED，02-clone 之前要先推上来"; fi

log "完成"
