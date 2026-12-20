#!/usr/bin/env bash
# 38：数据库机（多机布局才用）—— 让 MySQL / MongoDB / PostgreSQL / Redis 听内网地址、建好别的机器要用的管理账号。幂等，可反复跑。
#     38-db-host.sh            配置
#     38-db-host.sh --check    只看现在的状态，不改
# 前置：00-os.sh（装好四种库）、jdy2.conf 里写好 JDY2_ROLES（含 db）、JDY2_BIND_ADDR、JDY2_APP_HOSTS、JDY2_WORKER_HOST、JDY2_EDGE_HOST。
# 单机布局不用跑（库只听 127.0.0.1，和原来一样），跑了也是直接结束。
#
# 做的事：
#   1) 口令：本机 jdy2.conf 里没有就各生成一次——JDY2_DB_ADMIN_PASS（MySQL 管理账号）、JDY2_REDIS_PASS、JDY2_ZHENYIN_DB_PASS（帧印的库）。
#      不打印。别的机器要用这三个值：cluster-secrets.sh export-db | ssh 任务机 cluster-secrets.sh import（cluster.sh 会做）。
#   2) MySQL：监听 127.0.0.1 + 内网地址；建管理账号 jdy2_admin@<每台放代码的机器>——只管 jdy2_ 开头的库（可转授），
#      加上建账号、看账号所需的几项全局权限。各服务的安装脚本在任务机 / 应用机上用它建库、建各服务自己的账号（root 仍然只能在本机用）。
#   3) MongoDB：监听 127.0.0.1 + 内网地址。**没有开认证**（和单机时一样，应用连接串里没有账号）：靠监听地址 + 防火墙只放行放代码的机器。
#   4) PostgreSQL：监听 127.0.0.1 + 内网地址；pg_hba 只放行帧印所在的那台；建库和账号 jdy2_zhenyin。
#   5) Redis：监听 127.0.0.1 + 内网地址、要口令。放代码的机器不止一台时各服务的缓存放这里（lib.sh 的 cache_env）。
# 改系统自带的配置文件（mongod.conf、pg_hba.conf、redis.conf）之前留备份（同目录 *.jdy2-bak-时间）。
# 改了监听地址要重启对应的库：只在配置真的变了的时候重启。新机器上这时还没有数据；已经在用的库上跑要挑时间。
# 这个脚本没有在真机上跑过。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
CHECK=0; [[ "${1:-}" == "--check" ]] && CHECK=1
[[ "$(id -u)" == 0 ]] || die "要 root"
if is_single_host; then log "单机布局：库都只听 127.0.0.1，不需要这个脚本"; exit 0; fi
need_role db
[[ -f "$JDY2_CONF" ]] || die "缺 $JDY2_CONF"
chmod 600 "$JDY2_CONF"

BIND=$JDY2_BIND_ADDR
ADMIN_USER=$(_mh_conf JDY2_DB_ADMIN_USER); ADMIN_USER=${ADMIN_USER:-jdy2_admin}
[[ "$ADMIN_USER" =~ ^jdy2_[a-z0-9_]{1,24}$ ]] || die "JDY2_DB_ADMIN_USER 要以 jdy2_ 开头（小写字母、数字、下划线）"
REDIS_PORT=$(_mh_conf JDY2_REDIS_PORT); REDIS_PORT=${REDIS_PORT:-6379}
[[ "$REDIS_PORT" =~ ^[0-9]{2,5}$ ]] || die "JDY2_REDIS_PORT 要是端口号"
PG_VER=16
ZY_DB=jdy2_zhenyin
ZY_DB_USER=jdy2_zhenyin
MY_BIND_CNF=/etc/mysql/mysql.conf.d/zz-jdy2-bind.cnf      # 文件名要排在 Ubuntu 自带的 mysqld.cnf 后面，后读的才算数
MONGO_CONF=/etc/mongod.conf
PG_CONF=/etc/postgresql/$PG_VER/main/conf.d/jdy2-zhenyin.conf
PG_HBA=/etc/postgresql/$PG_VER/main/pg_hba.conf
REDIS_MAIN=/etc/redis/redis.conf
REDIS_INC=/etc/redis/jdy2.conf

# db_listen <端口>：这个端口现在听在哪些地址上（逗号分隔）。
db_listen() { ss -ltnH "sport = :$1" 2>/dev/null | awk '{print $4}' | sort -u | paste -sd, || true; }

# db_put <文件> <权限> <属主:属组>：内容从标准输入来；只允许写本脚本管的那几个文件。内容没变返回 1（调用方据此决定要不要重启），变了返回 0。
db_put() {
  local f="$1" mode="$2" og="$3" tmp
  case "$f" in "$MY_BIND_CNF"|"$PG_CONF"|"$REDIS_INC") ;; *) die "红线：拒绝写入 $f" ;; esac
  tmp=$(mktemp "$f.XXXXXX") || die "写不了 $f"
  cat > "$tmp"
  if [[ -f "$f" ]] && cmp -s "$tmp" "$f"; then rm -f "$tmp"; return 1; fi
  chmod "$mode" "$tmp"; chown "$og" "$tmp"; mv -f "$tmp" "$f"
  return 0
}

# db_backup <文件>：改系统自带的配置文件之前留一份（同目录，只在今天还没留过时留）。
db_backup() {
  local f="$1" b
  b="$f.jdy2-bak-$(date +%Y%m%d)"
  [[ -e "$b" ]] || cp -p "$f" "$b"
}

# db_secret <键> <字节数>：本机 jdy2.conf 里没有就生成一次；不打印值。数据库机不是「主机」，所以不走 ensure_conf_secret。
db_secret() {
  local k="$1" n="$2"
  (
    flock 200
    if ! grep -qE "^$k=.+" "$JDY2_CONF"; then
      ( umask 077; printf '%s=%s\n' "$k" "$(openssl rand -hex "$n")" >> "$JDY2_CONF" )
      log "   已生成 $k（写入 jdy2.conf）"
    fi
  ) 200>/run/jdy2-conf.lock
}

# code_hosts：会来连库的机器 = 应用机 + 任务机 + 卫星机（jdy2.conf 的 JDY2_SVC_HOST_<服务>），去掉本机，去重，一行一个。
code_hosts() {
  local h k v seen=" $BIND 127.0.0.1 " list="${JDY2_APP_HOSTS//,/ } $JDY2_WORKER_HOST"
  while IFS='=' read -r k v; do list+=" ${v// /}"; done < <(grep -E '^JDY2_SVC_HOST_[A-Z0-9_]+=' "$JDY2_CONF" 2>/dev/null || true)
  for h in $list; do
    [[ "$seen" == *" $h "* ]] && continue
    _mh_ipv4 "$h" || continue
    seen+="$h "
    printf '%s\n' "$h"
  done
}

# ---- 只看 ---------------------------------------------------------------------------------------
if (( CHECK )); then
  log "数据库机（$BIND）现在的状态"
  for u in mysql mongod postgresql redis-server; do printf '   %-14s %s\n' "$u" "$(systemctl is-active "$u" 2>/dev/null || true)"; done
  printf '   监听  3306=%s  27017=%s  5432=%s  %s=%s\n' "$(db_listen 3306)" "$(db_listen 27017)" "$(db_listen 5432)" "$REDIS_PORT" "$(db_listen "$REDIS_PORT")"
  printf '   口令  JDY2_DB_ADMIN_PASS=%s JDY2_REDIS_PASS=%s JDY2_ZHENYIN_DB_PASS=%s\n' \
    "$(grep -qE '^JDY2_DB_ADMIN_PASS=.+' "$JDY2_CONF" && echo 有 || echo 没有)" "$(grep -qE '^JDY2_REDIS_PASS=.+' "$JDY2_CONF" && echo 有 || echo 没有)" \
    "$(grep -qE '^JDY2_ZHENYIN_DB_PASS=.+' "$JDY2_CONF" && echo 有 || echo 没有)"
  printf '   管理账号 %s 的来源：%s\n' "$ADMIN_USER" "$(mysql_root -N -e "SELECT IFNULL(GROUP_CONCAT(host),'没有') FROM mysql.user WHERE user='$ADMIN_USER'" || echo '?')"
  printf '   会来连库的机器：%s\n' "$(code_hosts | paste -sd' ')"
  exit 0
fi

[[ -n "$(code_hosts)" ]] || die "jdy2.conf 里没有 JDY2_APP_HOSTS / JDY2_WORKER_HOST：不知道该放行哪些机器"

# ---- 1. 口令 ------------------------------------------------------------------------------------
log "1) 口令（本机 jdy2.conf，没有才生成）"
db_secret JDY2_DB_ADMIN_PASS 24
db_secret JDY2_REDIS_PASS 24
db_secret JDY2_ZHENYIN_DB_PASS 24
# shellcheck disable=SC1090
source "$JDY2_CONF"
[[ "$JDY2_DB_ADMIN_PASS" =~ ^[A-Za-z0-9]+$ && "$JDY2_REDIS_PASS" =~ ^[A-Za-z0-9]+$ && "$JDY2_ZHENYIN_DB_PASS" =~ ^[A-Za-z0-9]+$ ]] \
  || die "三个口令只能由字母和数字组成（要拼进 SQL 和配置文件）：删掉 jdy2.conf 里不合规的那一行重跑会重新生成"

# ---- 2. MySQL -----------------------------------------------------------------------------------
log "2) MySQL：监听 127.0.0.1,$BIND；管理账号 $ADMIN_USER"
[[ -d /etc/mysql/mysql.conf.d ]] || die "没有 /etc/mysql/mysql.conf.d（mysql-server-8.0 没装好？先跑 00-os.sh）"
if db_put "$MY_BIND_CNF" 644 root:root <<EOF
# jdy2（38-db-host.sh 生成，别手改）：除了本机回环，再听内网地址。只有放代码的机器连得进来（防火墙 + 账号的来源限制）。
[mysqld]
bind-address = 127.0.0.1,$BIND
mysqlx-bind-address = 127.0.0.1
EOF
then
  systemctl restart mysql || die "MySQL 重启失败（journalctl -u mysql）；配置在 $MY_BIND_CNF"
  log "   监听地址有变化，已重启 MySQL"
fi
for i in $(seq 1 30); do mysql_root -e 'SELECT 1' >/dev/null && break; sleep 1; done
mysql_root -e 'SELECT 1' >/dev/null || die "MySQL root 连不上（本机 socket）"
sql=""
for h in $(code_hosts); do
  sql+="CREATE USER IF NOT EXISTS '$ADMIN_USER'@'$h' IDENTIFIED BY '$JDY2_DB_ADMIN_PASS';"$'\n'
  sql+="ALTER USER '$ADMIN_USER'@'$h' IDENTIFIED BY '$JDY2_DB_ADMIN_PASS';"$'\n'
  sql+="GRANT ALL PRIVILEGES ON \`jdy2\\_%\`.* TO '$ADMIN_USER'@'$h' WITH GRANT OPTION;"$'\n'
  sql+="GRANT CREATE USER, RELOAD, PROCESS, SHOW DATABASES ON *.* TO '$ADMIN_USER'@'$h';"$'\n'
  sql+="GRANT SELECT ON \`mysql\`.* TO '$ADMIN_USER'@'$h';"$'\n'
done
sql+="FLUSH PRIVILEGES;"$'\n'
mysql_root <<<"$sql" || die "建管理账号 $ADMIN_USER 失败"
# 名单里已经没有的机器：把它的管理账号删掉（机器下线、换了地址）
while IFS= read -r h; do
  [[ -n "$h" ]] || continue
  if ! grep -qxF "$h" <(code_hosts); then
    _mh_ipv4 "$h" || { warn "   管理账号有个来源不是 IP，没动：$h"; continue; }
    mysql_root -e "DROP USER IF EXISTS '$ADMIN_USER'@'$h'" && log "   删掉不再需要的 $ADMIN_USER@$h"
  fi
done < <(mysql_root -N -e "SELECT host FROM mysql.user WHERE user='$ADMIN_USER'" || true)
log "   $ADMIN_USER 的来源：$(mysql_root -N -e "SELECT GROUP_CONCAT(host) FROM mysql.user WHERE user='$ADMIN_USER'" || echo '?')；监听 $(db_listen 3306)"

# ---- 3. MongoDB ---------------------------------------------------------------------------------
log "3) MongoDB：监听 127.0.0.1,$BIND（没有认证，靠防火墙）"
[[ -f "$MONGO_CONF" ]] || die "没有 $MONGO_CONF（mongodb-org 没装好？先跑 00-os.sh）"
want="127.0.0.1,$BIND"
cur=$(grep -E '^[[:space:]]*bindIp:' "$MONGO_CONF" | head -1 | sed -E 's/^[[:space:]]*bindIp:[[:space:]]*//; s/[[:space:]]+$//' || true)
if [[ "$cur" != "$want" ]]; then
  grep -qE '^[[:space:]]*bindIp:' "$MONGO_CONF" || die "$MONGO_CONF 里没有 bindIp 这一行（不是官方包自带的那份？手工在 net: 下面加 bindIp: $want）"
  db_backup "$MONGO_CONF"
  sed -i -E "0,/^([[:space:]]*)bindIp:.*/s//\\1bindIp: $want/" "$MONGO_CONF"
  systemctl enable -q mongod
  systemctl restart mongod || die "MongoDB 重启失败（journalctl -u mongod）；改之前的配置在 $MONGO_CONF.jdy2-bak-*"
  log "   bindIp：${cur:-没有} → $want，已重启 MongoDB"
fi
for i in $(seq 1 30); do [[ -n "$(db_listen 27017)" ]] && break; sleep 1; done
log "   监听 $(db_listen 27017)"

# ---- 4. PostgreSQL ------------------------------------------------------------------------------
ZY_HOST=$(svc_host zhenyin 2>/dev/null || true)
log "4) PostgreSQL $PG_VER：监听 127.0.0.1,$BIND；库 / 账号 $ZY_DB（帧印在 ${ZY_HOST:-未定}）"
[[ -d "$(dirname "$PG_CONF")" && -f "$PG_HBA" ]] || die "没有 PostgreSQL $PG_VER 的配置目录（先跑 00-os.sh）"
pg_changed=0
if db_put "$PG_CONF" 644 root:root <<EOF
# jdy2 帧印（38-db-host.sh 生成，别手改）：本机回环 + 内网地址；谁能连由 pg_hba.conf 里 jdy2 那一段管
listen_addresses = '127.0.0.1,$BIND'
max_connections = 60
shared_buffers = 256MB
work_mem = 8MB
effective_cache_size = 1GB
EOF
then pg_changed=1; fi
# pg_hba：只放行帧印所在的那台，只能连这一个库、用这一个账号、口令走 scram
hba_block=$'# jdy2-multihost BEGIN（38-db-host.sh 生成，别手改这一段）\n'
if [[ -n "$ZY_HOST" && "$ZY_HOST" != 127.0.0.1 ]]; then
  hba_block+="host    $ZY_DB    $ZY_DB_USER    $ZY_HOST/32    scram-sha-256"$'\n'
fi
hba_block+='# jdy2-multihost END'
hba_now=$(sed -n '/^# jdy2-multihost BEGIN/,/^# jdy2-multihost END/p' "$PG_HBA")
if [[ "$hba_now" != "$hba_block" ]]; then
  db_backup "$PG_HBA"
  tmp=$(mktemp "$PG_HBA.XXXXXX")
  sed '/^# jdy2-multihost BEGIN/,/^# jdy2-multihost END/d' "$PG_HBA" > "$tmp"
  printf '%s\n' "$hba_block" >> "$tmp"
  chmod --reference="$PG_HBA" "$tmp"; chown --reference="$PG_HBA" "$tmp"; mv -f "$tmp" "$PG_HBA"
  pg_changed=1
fi
systemctl enable -q --now postgresql
if (( pg_changed )); then systemctl restart postgresql; log "   配置有变化，已重启 PostgreSQL"; fi
for i in $(seq 1 30); do sudo -u postgres pg_isready -q -h /var/run/postgresql && break; sleep 1; done
sudo -u postgres pg_isready -q -h /var/run/postgresql || die "PostgreSQL 没起来（journalctl -u postgresql@$PG_VER-main）"
# 和 35-jianji.sh 单机时建库建账号的语句相同；口令只经标准输入进 psql
sudo -u postgres psql -qAtX -v ON_ERROR_STOP=1 -d postgres >/dev/null <<EOF || die "建 / 改帧印的库账号失败"
\set pw '${JDY2_ZHENYIN_DB_PASS}'
SELECT format('CREATE ROLE %I LOGIN', '$ZY_DB_USER') WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$ZY_DB_USER') \gexec
ALTER ROLE $ZY_DB_USER WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD :'pw';
SELECT format('CREATE DATABASE %I OWNER %I ENCODING %L TEMPLATE template0', '$ZY_DB', '$ZY_DB_USER', 'UTF8') WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = '$ZY_DB') \gexec
REVOKE ALL ON DATABASE $ZY_DB FROM PUBLIC;
GRANT ALL ON DATABASE $ZY_DB TO $ZY_DB_USER;
EOF
sudo -u postgres psql -qAtX -v ON_ERROR_STOP=1 -d "$ZY_DB" -c "ALTER SCHEMA public OWNER TO $ZY_DB_USER; REVOKE CREATE ON SCHEMA public FROM PUBLIC;" >/dev/null || die "设置 schema 属主失败"
log "   监听 $(db_listen 5432)"

# ---- 5. Redis -----------------------------------------------------------------------------------
log "5) Redis：监听 127.0.0.1,$BIND:$REDIS_PORT，要口令"
[[ -f "$REDIS_MAIN" ]] || die "没有 $REDIS_MAIN（redis-server 没装好？先跑 00-os.sh）"
redis_changed=0
# 不设内存上限、不淘汰：缓存里有「登录状态已作废」这类记号，被淘汰掉等于作废失效。企业 100 家以内的量很小；留着默认的落盘，重启后还在。
if db_put "$REDIS_INC" 640 redis:redis <<EOF
# jdy2（38-db-host.sh 生成，别手改）：各服务共用的缓存。这个文件在 redis.conf 末尾 include，写在这里的盖过前面的。
bind 127.0.0.1 $BIND
port $REDIS_PORT
protected-mode yes
requirepass $JDY2_REDIS_PASS
maxmemory-policy noeviction
EOF
then redis_changed=1; fi
if ! grep -qxF "include $REDIS_INC" "$REDIS_MAIN"; then
  db_backup "$REDIS_MAIN"
  printf '\n# jdy2-multihost（38-db-host.sh 加的这一行）\ninclude %s\n' "$REDIS_INC" >> "$REDIS_MAIN"
  redis_changed=1
fi
systemctl enable -q redis-server
if (( redis_changed )); then systemctl restart redis-server || die "Redis 重启失败（journalctl -u redis-server）"; log "   配置有变化，已重启 Redis"; else systemctl start redis-server; fi
for i in $(seq 1 15); do [[ -n "$(db_listen "$REDIS_PORT")" ]] && break; sleep 1; done
pong=$(REDISCLI_AUTH="$JDY2_REDIS_PASS" redis-cli -h 127.0.0.1 -p "$REDIS_PORT" ping 2>/dev/null | head -1 || true)
[[ "$pong" == PONG ]] || die "Redis 带口令 ping 不通"
nopw=$(redis-cli -h 127.0.0.1 -p "$REDIS_PORT" ping 2>&1 | head -1 || true)
[[ "$nopw" == NOAUTH* ]] || die "Redis 不带口令也能用（返回 ${nopw:0:20}）：口令没生效"
log "   监听 $(db_listen "$REDIS_PORT")；带口令 PONG，不带口令被拒"

# ---- 6. 自检：没有哪个库听在所有地址上 ---------------------------------------------------------------
bad=0
for p in 3306 27017 5432 "$REDIS_PORT"; do
  l=$(db_listen "$p")
  if [[ "$l" == *"0.0.0.0:"* || "$l" == *"*:"* || "$l" == *"[::]:"* ]]; then warn "   端口 $p 听在所有地址上：$l"; bad=1; fi
  [[ "$l" == *"$BIND:$p"* ]] || { warn "   端口 $p 没听在内网地址 $BIND 上：${l:-没在听}"; bad=1; }
done
(( bad )) && die "监听地址不对（见上）"
log "完成。下一步：cluster-secrets.sh export-db | ssh <任务机> cluster-secrets.sh import；再在本机跑 harden.sh（防火墙）"
echo JDY2_38_DONE
