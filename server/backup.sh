#!/usr/bin/env bash
# 每晚备份（正式环境用；和 update.sh 更新前的那份库备份互不相干）：
#   ① 全部 jdy2_* MySQL 库  ② MongoDB 的 jdy2_* 库  ③ 配置和密钥（jdy2.conf、各服务 .env——里面有 APP_KEY，丢了已加密的数据解不开）
#   → 本机 /opt/jdy2/backup-daily/<时间>/（默认留 7 天，JDY2_BACKUP_KEEP_DAYS 可调）；
#   jdy2.conf 里填了 JDY2_BACKUP_TARGET（形如 root@10.0.0.3:/data/jdy2-backup，本机 root 到对方要能免密 ssh）时，
#   再把这一份 rsync 到 <目标>/daily/，并把上传的文件增量同步到 <目标>/files/（对方要先建好 daily 和 files 两个目录）。
#   对方那边保留多少天由对方自己清，本脚本不删远端的东西。
# 多机（jdy2-multihost）：每台机器都装、各备各有的——库只在数据库机上备（它有 db 角色），配置和密钥、日志链、上传的文件在放代码的机器上备；
#   送到备份机 / 对象存储时每台放在 daily/<本机内网地址>/、files/<本机内网地址>/ 下，互不覆盖。
#   jdy2.conf 填了 JDY2_BACKUP_REMOTE（rclone 的远端，如 cos:桶/前缀；访问密钥在 /opt/jdy2/rclone.conf）时再送一份到对象存储（异地）。
# 用法：backup.sh            跑一遍
#       backup.sh --install  装定时任务（北京时间每天 2:30，日志 /var/log/jdy2-backup.log）
# 只读库、只写 /opt/jdy2/backup-daily 和 /etc/cron.d/jdy2-backup。
# 2026-12 审计后：
#   · 备份目录和里面的文件只有 root 能读（umask 077）；库名先校验再拼进路径。
#   · 配置和密钥那一包（conf.tar.gz）可以加密：jdy2.conf 写 JDY2_BACKUP_GPG_RECIPIENT=<公钥的指纹或邮箱>（公钥先导入 root 的 gpg 钥匙圈），
#     就只留下 conf.tar.gz.gpg，明文包不落盘、不外送。私钥不要放在这台机器和备份机上。没配时照旧是明文包，每次都会提醒。
#   · 密钥清单补上了 docgen-service、写死系统的两个密钥文件。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

if [[ "${1:-}" == "--install" ]]; then
  f=/etc/cron.d/jdy2-backup; guard_path "$f"
  cron_filter > "$f" <<'EOF'
# jdy2 每晚备份（北京时间 2:30），见 /opt/jdy2/bin/backup.sh
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
30 2 * * * root /opt/jdy2/bin/jdy2-cronwrap.sh backup -- /opt/jdy2/bin/backup.sh >> /var/log/jdy2-backup.log 2>&1
EOF
  chmod 644 "$f"; touch /var/log/jdy2-backup.log
  log "已装 $f（目标：${JDY2_BACKUP_TARGET:-只留本机，没填 JDY2_BACKUP_TARGET}）"
  exit 0
fi

say() { printf '[%s] %s\n' "$(date '+%F %T')" "$*"; }
exec 8>/run/jdy2-backup.lock
flock -n 8 || { say "上一轮备份还在跑，跳过"; exit 0; }

BK_ROOT=$JDY2_ROOT/backup-daily
KEEP=${JDY2_BACKUP_KEEP_DAYS:-7}
BK="$BK_ROOT/$(date +%Y%m%d-%H%M%S)"
guard_path "$BK"
umask 077
install -d -m 700 -o root -g root "$BK_ROOT" "$BK"
FAIL=0
say "========== jdy2 backup start → $BK"

# jdy2-multihost: 每台机器备份自己有的那部分。库（第 1、2、2b 步）只在带 db 角色的机器上导；
# 配置和密钥、日志链锚点、上传的文件在放代码的机器上各备各的。单机 = 全做，和原来一样。
if has_role db; then
# ---- 1. MySQL ---------------------------------------------------------------
# 逐行读、先校验：名字不合规的库（带空格 / 反引号 / 斜杠，不可能是脚本建的）不备份，记为失败让人来看
DBS=()
while IFS= read -r db; do
  [[ -n "$db" ]] || continue
  if valid_db_name "$db"; then DBS+=("$db"); else say "库名不合规，跳过：$(printf '%q' "$db")"; FAIL=1; fi
done < <(mysql_root -N -e "SHOW DATABASES LIKE 'jdy2\\_%'" || true)
(( ${#DBS[@]} )) || { say "没列出任何 jdy2_* 库（MySQL root 连不上？），停"; exit 1; }
for db in "${DBS[@]}"; do
  if ! mysqldump_root --single-transaction --skip-lock-tables --no-tablespaces --routines=false --events=false "$db" 2>/dev/null | gzip > "$BK/$db.sql.gz"; then
    say "MySQL 备份失败：$db"; FAIL=1
  fi
done
say "MySQL：${#DBS[@]} 个库"
# jdy2-admin: FD5 —— 平台员工与权限库（36-ops-service.sh，员工 / 角色 / 加密的 TOTP 密钥）、配置变更单（网关库 ops_config_changes）随上面 jdy2_% 一起备份；
# ops-service 的 .env（APP_KEY 解 TOTP 密钥）随 lib.sh 的 OWN_SERVICES 进下面的密钥包。这里只核对员工库确实备份了。
if [[ -f "$JDY2_ROOT/ops-service/artisan" ]]; then
  [[ -s "$BK/${DB_PREFIX}ops.sql.gz" ]] && say "平台员工库 ${DB_PREFIX}ops：已备份" || { say "平台员工库 ${DB_PREFIX}ops 没备份上（ops-service 已安装）"; FAIL=1; }
fi

# ---- 2. MongoDB（打印模板正文、数据工厂）--------------------------------------
if command -v mongodump >/dev/null 2>&1 && command -v mongosh >/dev/null 2>&1; then
  # 列库失败要算失败：原先被吞掉，显示「0 个库」而整轮备份照样报 OK
  if ! MDBS=$(mongosh --quiet --host "$(mongo_host)" --port 27017 --eval 'print(db.adminCommand({listDatabases:1}).databases.map(d=>d.name).filter(n=>/^jdy2_/.test(n)).join(" "))' 2>/dev/null); then
    say "MongoDB 列库失败（mongosh 连不上？），MongoDB 没备份"; FAIL=1; MDBS=""
  fi
  for db in $MDBS; do
    valid_db_name "$db" || { say "MongoDB 库名不合规，跳过：$(printf '%q' "$db")"; FAIL=1; continue; }
    mongodump --quiet --host "$(mongo_host)" --port 27017 --db "$db" --gzip --archive="$BK/mongo-$db.archive.gz" || { say "MongoDB 备份失败：$db"; FAIL=1; }
  done
  say "MongoDB：$(echo "$MDBS" | wc -w) 个库"
else
  say "没有 mongodump / mongosh（包 mongodb-database-tools、mongodb-mongosh），MongoDB 没备份"; FAIL=1
fi

# ---- 2b. PostgreSQL（jdy2-promo: J1 —— 帧印 35-jianji.sh 的库：模板、版本、任务队列、租户）---------------------
# jdy2-multihost: 多机里帧印的服务单元在任务机上、库在这台（数据库机），所以不能只看单元文件在不在
if { [[ -f /etc/systemd/system/jdy2-zhenyin-api.service ]] || ! is_single_host; } && command -v pg_dump >/dev/null 2>&1; then
  PGDBS=$(sudo -u postgres psql -qAtX -d postgres -c "SELECT datname FROM pg_database WHERE datname LIKE 'jdy2\\_%'" 2>/dev/null) || { say "PostgreSQL 列库失败"; FAIL=1; PGDBS=""; }
  for db in $PGDBS; do
    valid_db_name "$db" || { say "PostgreSQL 库名不合规，跳过：$(printf '%q' "$db")"; FAIL=1; continue; }
    sudo -u postgres pg_dump -Fc -d "$db" > "$BK/pg-$db.dump" 2>/dev/null || { say "PostgreSQL 备份失败：$db"; FAIL=1; }
  done
  say "PostgreSQL：$(echo "$PGDBS" | wc -w) 个库（帧印上传的素材和成片在 $JDY2_ROOT/jianji-data/data，不进每晚备份：成片 jdy2 已拉回 partner 存储，素材可重传）"
fi
else
  say "这台没有 db 角色（$JDY2_ROLES）：库由数据库机上的 backup.sh 备份，这里只备配置、密钥、日志链锚点和上传的文件"
fi   # has_role db

# ---- 3. 配置和密钥 ------------------------------------------------------------
conf=()
own_envs=(); for sname in "${OWN_SERVICES[@]}"; do own_envs+=("$JDY2_ROOT/$sname/.env"); done
# jdy2-site: S1 —— 企业官网（40-site-service.sh）的 .env：APP_KEY 解暂存留言、库口令、网关口令（lib.sh 的 OWN_SERVICES 不归本包改，单独加一行）
[[ -f "$JDY2_ROOT/site-service/.env" ]] && own_envs+=("$JDY2_ROOT/site-service/.env")
for p in "$JDY2_CONF" "$JDY2_MYSQL_ROOT_CNF" "$JDY2_BE/backend/.env" "$JDY2_BE"/services/*/.env \
         "${own_envs[@]}" "$JDY2_ROOT/hardsys/.env.secrets" "$JDY2_ROOT/hardsys/console/.env" \
         "$JDY2_ROOT/crontab/configs/db.php" "$JDY2_ROOT/crontab/mqtt/config.php" \
         "$JDY2_ROOT/qrstudio/conf" "$JDY2_ROOT/mosquitto/mosquitto.conf" "$JDY2_ROOT/mosquitto/passwd" "$JDY2_FE/.env.local"; do
  [[ -e "$p" ]] && conf+=("${p#/}")
done
if (( ${#conf[@]} )); then
  GPG_TO=${JDY2_BACKUP_GPG_RECIPIENT:-}
  if [[ -n "$GPG_TO" ]]; then
    command -v gpg >/dev/null 2>&1 || { say "配了 JDY2_BACKUP_GPG_RECIPIENT 但没有 gpg 命令"; FAIL=1; GPG_TO=""; }
  fi
  if [[ -n "$GPG_TO" ]]; then
    # 明文不落盘：tar 直接管道给 gpg
    if tar -czf - -C / "${conf[@]}" | gpg --batch --yes --trust-model always --encrypt --recipient "$GPG_TO" --output "$BK/conf.tar.gz.gpg"; then
      say "配置和密钥：已加密（conf.tar.gz.gpg）"
    else
      rm -f "$BK/conf.tar.gz.gpg"; say "配置加密失败（公钥没导入 root 的钥匙圈？gpg --list-keys 看一下）"; FAIL=1
    fi
  else
    tar -czf "$BK/conf.tar.gz" -C / "${conf[@]}" || { say "配置打包失败"; FAIL=1; }
    say "提醒：配置和密钥那一包是明文（含库口令、各服务密钥），会原样送到备份机；建议配 JDY2_BACKUP_GPG_RECIPIENT 加密"
  fi
fi

# ---- 3b. 日志哈希链的每日锚点与链节归档（平台后台 Y5 / F6：库外留证，随备份送走；不含日志正文、不含密钥）-------------
LC_DIR=$JDY2_ROOT/log-chain
if [[ -d "$LC_DIR" && ! -L "$LC_DIR" ]]; then
  tar -czf "$BK/log-chain.tar.gz" -C "$JDY2_ROOT" log-chain || { say "日志链锚点打包失败"; FAIL=1; }
  say "日志链锚点 / 归档：$(find "$LC_DIR" -type f -name 'anchor-*.json' | wc -l) 个锚点"
fi
# jdy2-site: S1 —— 企业官网上传的素材（<发布根>/<站点>/media；发布出来的页面能从库里的版本快照重新生成，不备）
SITE_PUB_BK=$(grep -E '^SITE_PUBLISH_ROOT=' "$JDY2_ROOT/site-service/.env" 2>/dev/null | cut -d= -f2- | tr -d '"' || true)
if [[ -n "$SITE_PUB_BK" && -d "$SITE_PUB_BK" ]] && { [[ -z "${JDY2_SHARED_DIR:-}" ]] || is_master; }; then   # 共享盘上的只由任务机备一份
  (cd "$SITE_PUB_BK" && find . -mindepth 2 -maxdepth 2 -type d -name media -print0 | tar -czf "$BK/site-media.tar.gz" --null -T -) \
    && say "企业官网素材：已打包（site-media.tar.gz）" || { say "企业官网素材打包失败"; FAIL=1; }
fi
if [[ -f "$JDY2_ROOT/site-service/artisan" ]] && has_role db; then
  [[ -s "$BK/${DB_PREFIX}site.sql.gz" ]] && say "企业官网库 ${DB_PREFIX}site：已备份" || { say "企业官网库 ${DB_PREFIX}site 没备份上（site-service 已安装）"; FAIL=1; }
fi
say "本机这一份：$(du -sh "$BK" | cut -f1)"

# ---- 4. 本机只留 KEEP 天 ------------------------------------------------------
find "$BK_ROOT" -mindepth 1 -maxdepth 1 -type d -mtime +"$KEEP" -exec rm -rf {} + 2>/dev/null || true

# ---- 5. 送到备份机 ------------------------------------------------------------
T=${JDY2_BACKUP_TARGET:-}
# jdy2-multihost: 多机时每台机器的按日期目录放在 daily/<本机内网地址>/ 下，互不覆盖；单机还是 daily/
SUB=""; is_single_host || SUB="$JDY2_BIND_ADDR/"
# files_here <服务>：这台机器是不是这个服务存上传文件的地方（多机里每台放代码的机器都有空的 storage/app，只送真在用的那台）
files_here() {
  is_single_host && return 0
  case "$1" in gateway) is_app_host ;; *) svc_here "$1" ;; esac
}
UPLOADS=("oss:$JDY2_BE/services/oss-service/storage/app" "gateway:$JDY2_BE/backend/storage/app"
         "survey:$JDY2_ROOT/survey-service/storage/app" "weboffice:$JDY2_ROOT/weboffice-service/storage/app")
if [[ -n "$T" ]]; then
  RS=(rsync -a -e "ssh -o BatchMode=yes -o ConnectTimeout=20")
  "${RS[@]}" "$BK" "${T%/}/daily/$SUB" || { say "送备份到 $T 失败"; FAIL=1; }
  # 上传的文件：不进按日期的目录，单独一份增量同步（不带 --delete，这边误删了那边还在）
  for pair in "${UPLOADS[@]}"; do
    name=${pair%%:*}; dir=${pair#*:}
    [[ -d "$dir" ]] || continue
    files_here "$name" || continue
    "${RS[@]}" "$dir/" "${T%/}/files/$SUB$name/" || { say "同步上传文件失败：$name"; FAIL=1; }
  done
  say "已送到 $T"
else
  say "jdy2.conf 没填 JDY2_BACKUP_TARGET：只留在本机（上传的文件没有另存）"
fi

# ---- 6. 送到对象存储（异地；jdy2-multihost: 用户定的异地备份放腾讯云）------------------------------
# jdy2.conf 写 JDY2_BACKUP_REMOTE=<rclone 的远端名>:<桶>/<前缀>（如 cos:jdy2-backup-1250000000/prod）就再送一份到对象存储。
# 访问密钥只放在 $JDY2_ROOT/rclone.conf（root 600，人工在目标机上写，照 jdy2.conf.example 里的样子；本脚本不生成、不打印）。
# 建议桶开版本控制和生命周期规则：本脚本只往上放，不删远端的东西。
R=${JDY2_BACKUP_REMOTE:-}
if [[ -n "$R" ]]; then
  RC_CONF=$JDY2_ROOT/rclone.conf
  if ! command -v rclone >/dev/null 2>&1; then
    say "配了 JDY2_BACKUP_REMOTE 但没有 rclone 命令（apt install rclone）"; FAIL=1
  elif [[ ! -f "$RC_CONF" ]]; then
    say "配了 JDY2_BACKUP_REMOTE 但没有 $RC_CONF（对象存储的访问密钥）"; FAIL=1
  else
    chown root:root "$RC_CONF"; chmod 600 "$RC_CONF"
    RC=(rclone --config "$RC_CONF" --contimeout 20s --retries 3 --low-level-retries 5 -q)
    "${RC[@]}" copy "$BK" "${R%/}/daily/$SUB$(basename "$BK")" || { say "送备份到对象存储失败"; FAIL=1; }
    for pair in "${UPLOADS[@]}"; do
      name=${pair%%:*}; dir=${pair#*:}
      [[ -d "$dir" ]] || continue
      files_here "$name" || continue
      "${RC[@]}" copy "$dir" "${R%/}/files/$SUB$name" || { say "上传文件送对象存储失败：$name"; FAIL=1; }
    done
    say "已送到对象存储 ${R%%:*}:…"
  fi
fi

if (( FAIL )); then say "========== jdy2 backup FAILED（上面有失败项）"; exit 1; fi
say "========== jdy2 backup OK"
