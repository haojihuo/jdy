#!/usr/bin/env bash
# 35：帧印（jianji，视频叠加模板引擎：Fastify API + PostgreSQL 队列 + Skia/FFmpeg 渲染 worker）部署到本机。幂等，可反复跑。
#     交接单 product/promo-handoff/J1.md；帧印自身说明 jianji/README.md。服务商推广视频（30-partner-promo.sh、partner-service Promo 模块）用它出片。
#
#   用法：bash 35-jianji.sh                 整套：jdy2.conf 默认值 / 口令 → 系统包 → PostgreSQL（只听 127.0.0.1）→ 运行用户 / 目录 → 字体 →
#                                          代码同步（/opt/jdy2/src/jianji → /opt/jdy2/jianji）→ 构建 → .env → systemd（api + worker）→ nginx → 自检
#         bash 35-jianji.sh --dry-run       什么都不写，只列出会做什么（口令只报有没有，不打印值；生成的文件渲染到 /tmp/jdy2-mkt-dry-35.* 比差异）
#         bash 35-jianji.sh init-tenant     建平台租户（帧印 cli init-platform），把 API Key / 回调密钥写进 jdy2.conf（600，不打印值），
#                                          并补 JDY2_PROMO_ZHENYIN_BASE_URL=本机地址；已有 Key 就什么都不做。之后跑 30-partner-promo.sh 落到 partner .env
#         bash 35-jianji.sh nginx           只写 nginx 入口（04 / 13 重渲染站点后 include 行被冲掉时用；新版 04 会自己保留）
#         bash 35-jianji.sh selftest        只做自检（不改任何东西）
#         （--dry-run 可以和 init-tenant / nginx 一起用）
#
#   布局：
#     代码   /opt/jdy2/jianji（root 所有；node_modules、apps/*/dist 是本机构建产物，同步时不删）
#     数据   /opt/jdy2/jianji-data/data（上传素材 assets/、成片 outputs/、tmp/、cache/；属主 jdy2-zhenyin，750）
#     字体   /opt/jdy2/jianji-data/fonts（Noto Sans / Serif SC 子集 OTF，官方仓库 github.com/notofonts/noto-cjk，按下面写死的 sha256 校验）
#     配置   /opt/jdy2/jianji/.env（由本脚本从 jdy2.conf 渲染，640 root:nginx，与其它服务一致；systemd 以 root 读）
#     服务   jdy2-zhenyin-api.service（127.0.0.1:$JDY2_ZHENYIN_PORT）、jdy2-zhenyin-worker.service（渲染），用户 jdy2-zhenyin（nologin）
#     库     PostgreSQL 16（Ubuntu 官方源），只听 127.0.0.1；库 / 账号 jdy2_zhenyin，口令 JDY2_ZHENYIN_DB_PASS（jdy2.conf）
#     入口   https://<域名>$JDY2_ZHENYIN_PATH/ → nginx 剥掉前缀转到本机端口（/etc/nginx/conf.d/jdy2-zhenyin-front.inc，
#            jdy2-domain.conf / jdy2-front.conf 各 include 一次）。编辑器 CSP 是 frame-ancestors 'none'，平台页用新标签页打开。
#     清理   帧印 worker 自己每小时清：成片超过 JDY2_ZHENYIN_RETENTION_DAYS 天删文件、tmp 超 24 小时、cache 超 1 小时、过期编辑会话。
#            jdy2 这边的成片拉回 partner-service 本地存储，按 PROMO_RETENTION_DAYS（90 天）由 partner 自己清。
#
#   jdy2.conf 键（没有就写默认值；口令只生成一次、不打印）：
#     JDY2_ZHENYIN_PORT=9240                本机端口（只能 92xx，且不能被别的进程占）
#     JDY2_ZHENYIN_PATH=/zhenyin            对外路径前缀
#     JDY2_ZHENYIN_WORKER_CONCURRENCY       渲染并发，只能 1 或 2（缺省按机器：≥8 核且 ≥8G 内存 2，否则 1）
#     JDY2_ZHENYIN_FFMPEG_THREADS           每路渲染的 FFmpeg 线程（缺省 4）
#     JDY2_ZHENYIN_RETENTION_DAYS=7         帧印侧成片保留天数（jdy2 拉回后另存）
#     JDY2_ZHENYIN_DB_PASS / JDY2_ZHENYIN_FILE_SECRET     口令（生成）
#     init-tenant 写：JDY2_ZHENYIN_TENANT_ID、JDY2_PROMO_ZHENYIN_API_KEY、JDY2_PROMO_ZHENYIN_WEBHOOK_SECRET（口令）、JDY2_PROMO_ZHENYIN_BASE_URL
#
#   只写：/opt/jdy2/jdy2.conf、/opt/jdy2/jianji、/opt/jdy2/jianji-data、/opt/jdy2/logs、/etc/systemd/system/jdy2-zhenyin-*.service、
#         /etc/nginx/conf.d/jdy2-zhenyin-front.inc、jdy2-domain.conf / jdy2-front.conf 各一行 include、
#         /etc/postgresql/16/main/conf.d/jdy2-zhenyin.conf；系统包（apt）；PostgreSQL 里的 jdy2_zhenyin 库和账号。
#   不碰：现网、hardsys / jdy2-hs、MySQL、其它服务的 .env（partner 的帧印配置由 30 写）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source "$(dirname "${BASH_SOURCE[0]}")/strip-hook.sh"   # 公网入口清头，见该文件
# jdy2-multihost: 帧印只有一份，在任务机上（或 JDY2_SVC_HOST_ZHENYIN 指的那台）。别的放代码的机器只写 nginx 入口（转到帧印那台），
# 口令仍由任务机生成（帧印单拆到卫星机时，卫星机从密钥包里拿）。既不是帧印那台、也不放代码的机器直接跳过。
ZY_PEER=0
if ! svc_here zhenyin; then
  if ! code_host; then log "跳过 $(basename "$0")：帧印不在这台机器上（这台的角色是 $JDY2_ROLES）"; exit 0; fi
  ZY_PEER=1
fi
need_secrets
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=all
for a in "$@"; do
  case "$a" in
    --dry-run) MKT_DRY=1 ;;
    init-tenant) MODE=init-tenant ;;
    nginx) MODE=nginx ;;
    selftest) MODE=selftest ;;
    *) die "用法：$0 [--dry-run] [init-tenant | nginx | selftest]" ;;
  esac
done
load_conf
export HOME=/root DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l NEEDRESTART_SUSPEND=1   # apt 装包后不让 needrestart 自动重启别的服务

ZY_SRC=$JDY2_ROOT/src/jianji
ZY_ROOT=$JDY2_ROOT/jianji
ZY_DATA_ROOT=$JDY2_ROOT/jianji-data
ZY_DATA=$ZY_DATA_ROOT/data
ZY_FONTS=$ZY_DATA_ROOT/fonts
ZY_ENV=$ZY_ROOT/.env
ZY_USER=jdy2-zhenyin
ZY_DB=jdy2_zhenyin
ZY_DB_USER=jdy2_zhenyin
PG_VER=16
PG_CONF_D=/etc/postgresql/$PG_VER/main/conf.d
PG_CONF=$PG_CONF_D/jdy2-zhenyin.conf
UNIT_API=/etc/systemd/system/jdy2-zhenyin-api.service
UNIT_WORKER=/etc/systemd/system/jdy2-zhenyin-worker.service
NGX_DIR=/etc/nginx/conf.d
ZY_INC=$NGX_DIR/jdy2-zhenyin-front.inc
NODE_MAJOR_MIN=22   # jianji：Dockerfile node:22、@types/node 22、esbuild --target=node22
for p in "$ZY_ROOT" "$ZY_DATA_ROOT" "$UNIT_API" "$UNIT_WORKER" "$ZY_INC"; do guard_path "$p"; done
guard_db "$ZY_DB"
# PostgreSQL 的 conf.d 不在 lib.sh 的红线白名单里（那张表按 MySQL / php / nginx 写的）：这里单独限定只写这一个文件名
[[ "$PG_CONF" == /etc/postgresql/*/main/conf.d/jdy2-zhenyin.conf ]] || die "红线：拒绝写入 $PG_CONF"

# 字体：官方仓库 notofonts/noto-cjk 的 SC 子集 OTF（帧印浏览器编辑器和渲染 worker 用同一份文件，见 jianji/README.md）。
# sha256 在 2026-12-08 首次下载时记下；上游换了文件会校验失败，人工确认后再改这里。
FONTS=(
  "Sans/SubsetOTF/SC/NotoSansSC-Regular.otf faa6c9df652116dde789d351359f3d7e5d2285a2b2a1f04a2d7244df706d5ea9"
  "Sans/SubsetOTF/SC/NotoSansSC-Medium.otf 7633f5a016d4dd95e685a69633d818aabc4644c4b08e26bd35b1b30c45ed5dda"
  "Sans/SubsetOTF/SC/NotoSansSC-Bold.otf c6cb5a93abaa9edc8ee7463b7ebb7f42d618d40e6ed2f7a5371c97b0b64767c0"
  "Serif/SubsetOTF/SC/NotoSerifSC-Regular.otf e8f396decc1f0963a016a989c3d8852e863d1350996f573860a80767c83a1cd3"
  "Serif/SubsetOTF/SC/NotoSerifSC-Bold.otf 24693d48bdb9152f0a06b02af625638a1097abd6de4010ebba027f6e82710527"
)
FONT_BASE=https://github.com/notofonts/noto-cjk/raw/main

# ---- 0. jdy2.conf：默认值与口令 ------------------------------------------------------------------------------------
conf_defaults() {
  local cpus mem_g conc
  cpus=$(nproc 2>/dev/null || echo 1)
  mem_g=$(awk '/^MemTotal:/{printf "%d", $2/1024/1024}' /proc/meminfo 2>/dev/null || echo 1)
  conc=1; (( cpus >= 8 && mem_g >= 8 )) && conc=2
  mkt_conf_default JDY2_ZHENYIN_PORT 9240
  mkt_conf_default JDY2_ZHENYIN_PATH /zhenyin
  mkt_conf_default JDY2_ZHENYIN_WORKER_CONCURRENCY "$conc"
  mkt_conf_default JDY2_ZHENYIN_FFMPEG_THREADS 4
  mkt_conf_default JDY2_ZHENYIN_RETENTION_DAYS 7
  mkt_conf_secret JDY2_ZHENYIN_DB_PASS 24
  mkt_conf_secret JDY2_ZHENYIN_FILE_SECRET 32
  (( MKT_DRY )) || { chmod 600 "$JDY2_CONF"; load_conf; }
}
ZY_PORT=${JDY2_ZHENYIN_PORT:-9240}
ZY_PATH=${JDY2_ZHENYIN_PATH:-/zhenyin}
validate_conf() {
  ZY_PORT=${JDY2_ZHENYIN_PORT:-9240}; ZY_PATH=${JDY2_ZHENYIN_PATH:-/zhenyin}
  [[ "$ZY_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_ZHENYIN_PORT 只能用 92xx（现在是 $ZY_PORT）"
  [[ "$ZY_PATH" =~ ^/[a-z][a-z0-9-]{1,30}$ ]] || die "JDY2_ZHENYIN_PATH 写法不对（形如 /zhenyin）：$ZY_PATH"
  case "$ZY_PATH" in /api|/m|/pg|/hs|/r|/s|/storage|/qr|/crontab|/bridge-api|/assets) die "JDY2_ZHENYIN_PATH=$ZY_PATH 和已有入口冲突" ;; esac
  [[ "${JDY2_ZHENYIN_WORKER_CONCURRENCY:-1}" =~ ^[12]$ ]] || die "JDY2_ZHENYIN_WORKER_CONCURRENCY 只能是 1 或 2"
  [[ "${JDY2_ZHENYIN_FFMPEG_THREADS:-4}" =~ ^[1-9]$|^1[0-6]$ ]] || die "JDY2_ZHENYIN_FFMPEG_THREADS 要是 1–16"
  [[ "${JDY2_ZHENYIN_RETENTION_DAYS:-7}" =~ ^[0-9]{1,3}$ ]] && (( ${JDY2_ZHENYIN_RETENTION_DAYS:-7} >= 1 )) || die "JDY2_ZHENYIN_RETENTION_DAYS 要是 1–999"
  # 端口被别的进程占着（不是我们自己的 node）就停
  local who
  who=$(ss -ltnpH "sport = :$ZY_PORT" 2>/dev/null | grep -oE 'users:\(\("[^"]+"' | head -1 | sed -E 's/^users:\(\("//; s/"$//' || true)
  [[ -z "$who" || "$who" == node ]] || die "端口 $ZY_PORT 已被 $who 占用：换一个 JDY2_ZHENYIN_PORT（92xx）"
}
public_base() {   # 帧印 PUBLIC_BASE_URL：jdy2 对外域名 + 前缀；没配域名时用 JDY2_PUBLIC_BASE（IP:5174 入口）
  printf '%s%s' "${PUBLIC_BASE%/}" "$ZY_PATH"
}

# ---- 1. 系统包 -------------------------------------------------------------------------------------------------------
install_packages() {
  log "1) 系统包（Ubuntu 官方源）：postgresql-$PG_VER、ffmpeg、jq；Node 用已装的 nodesource（≥ $NODE_MAJOR_MIN）"
  [[ -f /etc/os-release ]] && . /etc/os-release
  [[ "${ID:-}" == ubuntu ]] || die "本脚本按 Ubuntu 写的（现在是 ${ID:-?}）"
  local need=() p pkgs="postgresql-$PG_VER postgresql-client-$PG_VER ffmpeg jq rsync ca-certificates curl"
  # jdy2-multihost: 库在数据库机上时这台只装 PostgreSQL 的客户端
  has_role db || pkgs="postgresql-client-$PG_VER ffmpeg jq rsync ca-certificates curl"
  for p in $pkgs; do
    dpkg-query -W -f='${Status}' "$p" 2>/dev/null | grep -q 'install ok installed' || need+=("$p")
  done
  if (( ${#need[@]} )); then
    if (( MKT_DRY )); then log "[dry-run] 会执行：apt-get install -y --no-install-recommends ${need[*]}"
    else
      apt-get update -qq >/dev/null 2>&1 || warn "   apt-get update 有报错（继续用现有索引）"
      apt-get install -y -qq --no-install-recommends "${need[@]}" >/dev/null || die "apt 安装失败：${need[*]}"
      log "   已装：${need[*]}"
    fi
  else
    log "   都已安装"
  fi
  command -v node >/dev/null 2>&1 || die "没有 node：先按 nodesource 官方源装 Node $NODE_MAJOR_MIN（本机其它服务的构建也用它）"
  local major; major=$(node -p 'process.versions.node.split(".")[0]' 2>/dev/null || echo 0)
  (( major >= NODE_MAJOR_MIN )) || die "Node 版本太旧（$(node -v)），帧印要 $NODE_MAJOR_MIN+"
  if (( ! MKT_DRY )); then
    local enc; enc=$(ffmpeg -hide_banner -encoders 2>/dev/null || true)   # 不用管道接 grep -q：pipefail 下 ffmpeg 会被 SIGPIPE 判失败
    [[ "$enc" == *libx264* ]] || die "ffmpeg 里没有 libx264 编码器"
  fi
}

# PostgreSQL 的配置片段不在 lib.sh guard_path 白名单里，mkt_put 会拒绝；这里只为这一个文件写一个同样语义的版本（内容不变不动，dry-run 只比差异）
PG_PUT_CHANGED=0
pg_put() {
  local tmp
  PG_PUT_CHANGED=0
  [[ "$PG_CONF" == /etc/postgresql/*/main/conf.d/jdy2-zhenyin.conf ]] || die "红线：拒绝写入 $PG_CONF"
  tmp=$(mktemp "${MKT_DRY_DIR:-/tmp}/jdy2-35-pg.XXXXXX") || return 1
  cat > "$tmp"
  if [[ -f "$PG_CONF" ]] && cmp -s "$tmp" "$PG_CONF"; then rm -f "$tmp"; (( MKT_DRY )) && log "[dry-run] $PG_CONF 不变"; return 0; fi
  PG_PUT_CHANGED=1
  if (( MKT_DRY )); then log "[dry-run] 会写 $PG_CONF（渲染结果 $tmp）"; return 0; fi
  chmod 644 "$tmp"; chown root:root "$tmp"; mv -f "$tmp" "$PG_CONF"
}

# ---- 2. PostgreSQL：只听 127.0.0.1，库 / 账号 -----------------------------------------------------------------------------
pg_setup() {
  # jdy2-multihost: 库在数据库机上：监听、账号、库都由那边的 38-db-host.sh 建好了（口令 JDY2_ZHENYIN_DB_PASS 也是那边生成、随密钥包过来的）
  if ! has_role db; then
    log "2) PostgreSQL 在数据库机 $(pg_host)：库 $ZY_DB、账号 $ZY_DB_USER 由 38-db-host.sh 建，这里只看连不连得上"
    (( MKT_DRY )) && return 0
    pg_isready -q -h "$(pg_host)" -p 5432 || die "连不上 $(pg_host):5432 的 PostgreSQL（数据库机跑过 38-db-host.sh 了吗？防火墙放行这台了吗？）"
    return 0
  fi
  log "2) PostgreSQL $PG_VER：只听 127.0.0.1；库 $ZY_DB、账号 $ZY_DB_USER"
  if (( MKT_DRY )) && [[ ! -d $PG_CONF_D ]]; then log "[dry-run] PostgreSQL 还没装：会写 $PG_CONF（listen_addresses=127.0.0.1）、建库和账号"; return 0; fi
  [[ -d $PG_CONF_D ]] || die "没有 $PG_CONF_D（postgresql-$PG_VER 没装好？）"
  pg_put <<'EOF'
# jdy2 帧印（35-jianji.sh 生成，别手改）：只听本机回环地址，不对外；连接数和内存按单机小库设
listen_addresses = '127.0.0.1'
max_connections = 60
shared_buffers = 256MB
work_mem = 8MB
effective_cache_size = 1GB
EOF
  local changed=$PG_PUT_CHANGED
  (( MKT_DRY )) && { log "[dry-run] 会执行：systemctl enable --now postgresql；改了配置就 restart；建 / 改账号口令（经标准输入，不上命令行）、建库"; return 0; }
  systemctl enable -q --now postgresql
  if (( changed )); then systemctl restart postgresql; log "   配置有变化，已重启 PostgreSQL"; fi
  local i; for i in $(seq 1 30); do sudo -u postgres pg_isready -q -h /var/run/postgresql && break; sleep 1; done
  sudo -u postgres pg_isready -q -h /var/run/postgresql || die "PostgreSQL 没起来（journalctl -u postgresql@$PG_VER-main）"
  # 口令只经标准输入进 psql（psql 变量 :'pw' 负责加引号转义），不进命令行参数
  sudo -u postgres psql -qAtX -v ON_ERROR_STOP=1 -d postgres >/dev/null <<EOF || die "建 / 改账号失败"
\set pw '${JDY2_ZHENYIN_DB_PASS}'
SELECT format('CREATE ROLE %I LOGIN', '$ZY_DB_USER') WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$ZY_DB_USER') \gexec
ALTER ROLE $ZY_DB_USER WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD :'pw';
SELECT format('CREATE DATABASE %I OWNER %I ENCODING %L TEMPLATE template0', '$ZY_DB', '$ZY_DB_USER', 'UTF8') WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = '$ZY_DB') \gexec
REVOKE ALL ON DATABASE $ZY_DB FROM PUBLIC;
GRANT ALL ON DATABASE $ZY_DB TO $ZY_DB_USER;
EOF
  sudo -u postgres psql -qAtX -v ON_ERROR_STOP=1 -d "$ZY_DB" -c "ALTER SCHEMA public OWNER TO $ZY_DB_USER; REVOKE CREATE ON SCHEMA public FROM PUBLIC;" >/dev/null || die "设置 schema 属主失败"
  local listen; listen=$(ss -ltnH 'sport = :5432' 2>/dev/null | awk '{print $4}' | sort -u | paste -sd' ')
  [[ "$listen" == "127.0.0.1:5432" ]] || die "PostgreSQL 监听地址不对：$listen（应只有 127.0.0.1:5432）"
  log "   库和账号就绪；监听 $listen"
}

# ---- 3. 运行用户、目录、字体 ----------------------------------------------------------------------------------------------
dirs_fonts() {
  log "3) 运行用户 $ZY_USER、数据目录 $ZY_DATA、字体 $ZY_FONTS"
  if (( MKT_DRY )); then
    id "$ZY_USER" >/dev/null 2>&1 && log "[dry-run] 用户 $ZY_USER 已有" || log "[dry-run] 会建系统用户 $ZY_USER（nologin，无家目录）"
    log "[dry-run] 会建 $ZY_DATA（750 $ZY_USER）、$ZY_FONTS（755 root）；缺的字体从 $FONT_BASE 下载并按 sha256 校验"
    return 0
  fi
  id "$ZY_USER" >/dev/null 2>&1 || useradd -r -M -s /usr/sbin/nologin -d "$ZY_DATA_ROOT" "$ZY_USER"
  install -d -o root -g root -m 755 "$ZY_DATA_ROOT" "$ZY_FONTS"
  install -d -o "$ZY_USER" -g "$ZY_USER" -m 750 "$ZY_DATA"
  local d; for d in assets outputs tmp cache; do install -d -o "$ZY_USER" -g "$ZY_USER" -m 750 "$ZY_DATA/$d"; done
  local line rel sum name tmp got
  for line in "${FONTS[@]}"; do
    rel=${line% *}; sum=${line##* }; name=$(basename "$rel")
    if [[ -f "$ZY_FONTS/$name" ]] && [[ "$(sha256sum "$ZY_FONTS/$name" | cut -d' ' -f1)" == "$sum" ]]; then continue; fi
    tmp=$(mktemp "$ZY_FONTS/.dl.XXXXXX")
    curl -fsSL --proto '=https' --tlsv1.2 --retry 3 -m 300 -o "$tmp" "$FONT_BASE/$rel" || { rm -f "$tmp"; die "字体下载失败：$name"; }
    got=$(sha256sum "$tmp" | cut -d' ' -f1)
    [[ "$got" == "$sum" ]] || { rm -f "$tmp"; die "字体 $name 校验不对（sha256 $got，应为 $sum）：上游换了文件？人工确认后改本脚本 FONTS 表"; }
    chmod 644 "$tmp"; mv -f "$tmp" "$ZY_FONTS/$name"
    log "   字体 $name 已下载（sha256 校验通过）"
  done
  log "   字体 ${#FONTS[@]} 个就绪"
}

# ---- 4. 代码同步 + 构建 ---------------------------------------------------------------------------------------------------
sync_build() {
  log "4) 代码 $ZY_SRC → $ZY_ROOT；构建（web 前缀 $ZY_PATH/）"
  [[ -f "$ZY_SRC/package.json" && -d "$ZY_SRC/apps/server" ]] || die "$ZY_SRC 里没有帧印代码（先把仓库放到 /opt/jdy2/src）"
  local RS=(rsync -rlt --delete --chmod=Dgo-w,Fgo-w
    --exclude '/.env' --exclude 'node_modules' --exclude 'dist' --exclude '/package-lock.json' --exclude '/.jdy2-build'
    --exclude '/film/out' --exclude '/test-results' --exclude '._*' --exclude '.DS_Store' --exclude '/fonts')
  if (( MKT_DRY )); then
    local n; n=$("${RS[@]}" -n --itemize-changes "$ZY_SRC/" "$ZY_ROOT/" 2>/dev/null | grep -cvE '^\.d' || true)
    log "[dry-run] 代码同步会动 ${n:-?} 项；源码或前缀变了才重新 npm ci / build"
    return 0
  fi
  install -d -o root -g root -m 755 "$ZY_ROOT"
  "${RS[@]}" "$ZY_SRC/" "$ZY_ROOT/"
  # 依赖：有锁文件（仓库里的 package-lock.json 或上次生成的）就 npm ci，否则 npm install 生成一份；registry 用 npm 官方源
  [[ -f "$ZY_SRC/package-lock.json" ]] && install -m 644 "$ZY_SRC/package-lock.json" "$ZY_ROOT/package-lock.json"
  local want have
  # 锁文件不进指纹（第一次 npm install 才生成它，进了指纹会多构建一次；直接依赖在 package.json 里都写死了版本）
  want=$( { cd "$ZY_ROOT" && find package.json tsconfig.base.json packages apps -type f \
              -not -path '*/node_modules/*' -not -path '*/dist/*' -print0 2>/dev/null | sort -z | xargs -0 sha256sum; echo "base=$ZY_PATH/"; } | sha256sum | cut -d' ' -f1)
  have=$(cat "$ZY_ROOT/.jdy2-build" 2>/dev/null || true)
  if [[ "$want" == "$have" && -f "$ZY_ROOT/apps/server/dist/main.cjs" && -f "$ZY_ROOT/apps/web/dist/index.html" ]]; then
    log "   源码和前缀都没变，跳过构建"; ZY_REBUILT=0; return 0
  fi
  mkdir -p "$JDY2_LOG"
  (
    cd "$ZY_ROOT"
    export npm_config_registry=https://registry.npmjs.org/ npm_config_audit=false npm_config_fund=false npm_config_update_notifier=false
    if [[ -f package-lock.json ]]; then npm ci --no-audit --no-fund --loglevel=error
    else npm install --no-audit --no-fund --loglevel=error; fi
    ZY_WEB_BASE="$ZY_PATH/" npm run build
  ) > "$JDY2_LOG/jianji-build.log" 2>&1 || { tail -20 "$JDY2_LOG/jianji-build.log"; die "帧印构建失败（$JDY2_LOG/jianji-build.log）"; }
  [[ -f "$ZY_ROOT/apps/server/dist/main.cjs" && -f "$ZY_ROOT/apps/web/dist/index.html" ]] || die "构建产物不全"
  grep -q "src=\"$ZY_PATH/assets/" "$ZY_ROOT/apps/web/dist/index.html" || die "前端产物没带前缀 $ZY_PATH/（vite base 没生效？）"
  printf '%s\n' "$want" > "$ZY_ROOT/.jdy2-build"
  chown -R root:root "$ZY_ROOT"; chmod -R go-w "$ZY_ROOT"
  ZY_REBUILT=1
  log "   构建完成（$JDY2_LOG/jianji-build.log）"
}
ZY_REBUILT=0
ZY_TMP=""
trap 'rm -f "${ZY_TMP:-/nonexistent}"' EXIT

# ---- 5. .env（从 jdy2.conf 渲染）+ systemd ----------------------------------------------------------------------------------
# zy_host：帧印监听的地址。单机只听 127.0.0.1；多机里别的机器的 nginx 要转过来、partner-service 要调它，Node 只能听一个地址，
# 所以听全部地址，靠防火墙（harden.sh）只放行内网里放代码的那几台。
zy_host() { if is_single_host; then echo 127.0.0.1; else echo 0.0.0.0; fi; }
# zy_trust：帧印信哪些上一跳带来的 X-Forwarded-For。单机只有本机 nginx；多机再加上各应用机、任务机（它们的 nginx 会转过来）。
zy_trust() {
  local v=127.0.0.1 h
  if ! is_single_host; then
    for h in ${JDY2_APP_HOSTS//,/ } $JDY2_WORKER_HOST; do
      [[ ",$v," == *",$h,"* || "$h" == "$JDY2_BIND_ADDR" ]] || v="$v,$h"
    done
  fi
  echo "$v"
}
render_env() {
  local conc=${JDY2_ZHENYIN_WORKER_CONCURRENCY:-1} origin
  origin=$(printf '%s' "${PUBLIC_BASE%/}" | sed -E 's#^(https?://[^/]+).*#\1#')
  cat <<EOF
# 帧印运行配置：由 /opt/jdy2/bin/35-jianji.sh 从 jdy2.conf 渲染，别手改（改 jdy2.conf 后重跑 35）。含库口令和文件签名密钥。
NODE_ENV=production
HOST=$(zy_host)
PORT=$ZY_PORT
DATABASE_URL=postgres://$ZY_DB_USER:${JDY2_ZHENYIN_DB_PASS}@$(pg_host):5432/$ZY_DB
DATA_DIR=$ZY_DATA
WEB_DIR=$ZY_ROOT/apps/web/dist
FONTS_DIR=$ZY_FONTS
PUBLIC_BASE_URL=$(public_base)
API_BASE_URL=http://127.0.0.1:$ZY_PORT
FILE_SIGNING_SECRET=${JDY2_ZHENYIN_FILE_SECRET}
FETCH_ALLOW_HTTP=false
EDITOR_RETURN_ORIGINS=$origin
COOKIE_SECURE=$([[ "$PUBLIC_BASE" == https://* ]] && echo true || echo false)
TRUST_PROXY=$(zy_trust)
WORKER_CONCURRENCY=$conc
FFMPEG_THREADS=${JDY2_ZHENYIN_FFMPEG_THREADS:-4}
RETENTION_DAYS=${JDY2_ZHENYIN_RETENTION_DAYS:-7}
RATE_LIMIT_PER_MIN=600
LOG_LEVEL=info
EOF
}
render_unit() {   # <api|worker>
  local role="$1" mem cpu desc
  if [[ "$role" == api ]]; then mem=1G; cpu=200%; desc="jdy2 帧印 API（127.0.0.1:$ZY_PORT）"
  else mem=$(( ${JDY2_ZHENYIN_WORKER_CONCURRENCY:-1} * 3 ))G; cpu=$(( ${JDY2_ZHENYIN_WORKER_CONCURRENCY:-1} * ${JDY2_ZHENYIN_FFMPEG_THREADS:-4} * 100 ))%; desc="jdy2 帧印渲染 worker"; fi
  cat <<EOF
# 由 /opt/jdy2/bin/35-jianji.sh 生成，别手改
[Unit]
Description=$desc
After=network.target postgresql.service
Wants=postgresql.service
$([[ "$role" == worker ]] && echo "After=jdy2-zhenyin-api.service")

[Service]
Type=simple
User=$ZY_USER
Group=$ZY_USER
WorkingDirectory=$ZY_ROOT
EnvironmentFile=$ZY_ENV
Environment=ROLE=$role
ExecStart=/usr/bin/node --enable-source-maps $ZY_ROOT/apps/server/dist/main.cjs
Restart=always
RestartSec=5
TimeoutStopSec=30
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
PrivateDevices=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
RestrictSUIDSGID=true
LockPersonality=true
ReadWritePaths=$ZY_DATA
UMask=0027
MemoryMax=$mem
CPUQuota=$cpu
TasksMax=512
LimitNOFILE=65536
$([[ "$role" == worker ]] && echo "Nice=5")

[Install]
WantedBy=multi-user.target
EOF
}
env_and_units() {
  log "5) $ZY_ENV（640 root:$RUN_GROUP）+ systemd：jdy2-zhenyin-api、jdy2-zhenyin-worker（并发 ${JDY2_ZHENYIN_WORKER_CONCURRENCY:-1}）"
  [[ -d "$ZY_ROOT" ]] || (( MKT_DRY )) || die "没有 $ZY_ROOT"
  if (( MKT_DRY )) && [[ ! -d "$ZY_ROOT" ]]; then log "[dry-run] 会写 $ZY_ENV（不打印值）"
  else render_env | mkt_put "$ZY_ENV" 640 "root:$RUN_GROUP"; fi
  local env_changed=$MKT_PUT_CHANGED
  render_unit api | mkt_put "$UNIT_API" 644 root:root; local ua=$MKT_PUT_CHANGED
  render_unit worker | mkt_put "$UNIT_WORKER" 644 root:root; local uw=$MKT_PUT_CHANGED
  if (( MKT_DRY )); then log "[dry-run] 会执行：daemon-reload；enable；有变化就 restart api → 等 /health → restart worker"; return 0; fi
  systemctl daemon-reload
  systemctl enable -q jdy2-zhenyin-api jdy2-zhenyin-worker
  if (( env_changed || ua || ZY_REBUILT )) || ! systemctl is-active -q jdy2-zhenyin-api; then systemctl restart jdy2-zhenyin-api; log "   api 已（重）启动"; fi
  local i ok=0
  for i in $(seq 1 60); do [[ "$(http_code "http://127.0.0.1:$ZY_PORT/health" 3)" == 200 ]] && { ok=1; break; }; sleep 1; done
  (( ok )) || { journalctl -u jdy2-zhenyin-api -n 30 --no-pager | tail -30; die "帧印 api 没起来（/health 不是 200）"; }
  if (( env_changed || uw || ZY_REBUILT )) || ! systemctl is-active -q jdy2-zhenyin-worker; then systemctl restart jdy2-zhenyin-worker; log "   worker 已（重）启动"; fi
  sleep 2; systemctl is-active -q jdy2-zhenyin-worker || { journalctl -u jdy2-zhenyin-worker -n 30 --no-pager | tail -30; die "帧印 worker 没起来"; }
}

# ---- 6. nginx ------------------------------------------------------------------------------------------------------------
nginx_setup() {
  log "6) nginx：$ZY_PATH/ → 127.0.0.1:$ZY_PORT（剥前缀），$ZY_INC 由 jdy2-domain.conf / jdy2-front.conf include"
  if (( ! MKT_DRY )); then strip_snap "$NGX_DIR"; fi
  mkt_put "$ZY_INC" 644 root:root <<EOF
# jdy2 帧印（视频模板编辑器 / 出片 API / 签名下载）的公网入口。由 /opt/jdy2/bin/35-jianji.sh 生成，别手改。
# 前缀 $ZY_PATH/ 剥掉后转给本机帧印（它的页面、接口都按根路径写，前缀由 PUBLIC_BASE_URL 告诉它）。
# 帧印自己有 API Key 鉴权、编辑链接（一次性令牌换 HttpOnly 会话）、签名下载、按租户 / IP 限流和安全响应头（CSP frame-ancestors 'none'）。
location = $ZY_PATH { return 301 $ZY_PATH/; }
location ^~ $ZY_PATH/ {
    proxy_pass http://$(svc_host zhenyin):$ZY_PORT/;
    proxy_http_version 1.1;
    proxy_set_header Host \$http_host;
    proxy_set_header X-Real-IP \$remote_addr;
    proxy_set_header X-Forwarded-For \$remote_addr;
    proxy_set_header X-Forwarded-Proto \$scheme;
    proxy_set_header X-Forwarded-Host \$http_host;
    proxy_set_header Connection "";
    # 网关 / 服务间身份头不往帧印带
    proxy_set_header X-Partner-Gateway-Token "";
    proxy_set_header X-Partner-Internal-Token "";
    proxy_set_header X-Service-Name "";
    proxy_set_header X-User-Id "";
    proxy_set_header X-Company-Id "";
    proxy_set_header X-Platform-Admin "";
    # 安全响应头由帧印自己发（CSP frame-ancestors 'none'、X-Frame-Options DENY、Referrer-Policy no-referrer、nosniff）；
    # 本 location 写了 add_header，server 级 jdy2-sec-headers.inc 的那几条就不再叠加（叠加会出现两条 Referrer-Policy，后者更松），只补 HSTS
    add_header Strict-Transport-Security "max-age=15552000" always;
    # 底片（视频素材）最大 500MB，编辑器里直接上传
    client_max_body_size 520m;
    proxy_request_buffering off;
    proxy_buffering off;
    proxy_read_timeout 900s;
    proxy_send_timeout 900s;
}
EOF
  local inc_changed=$MKT_PUT_CHANGED conf anchor a touched=() stamp bak line="    include $ZY_INC;"
  stamp=$(date +%Y%m%d%H%M%S); bak="$JDY2_BAK/jianji-pre-$stamp"
  for conf in "$NGX_DIR/jdy2-domain.conf" "$NGX_DIR/jdy2-front.conf"; do
    [[ -f "$conf" ]] || continue
    guard_path "$conf"
    if grep -qF "include $ZY_INC;" "$conf"; then log "   $(basename "$conf")：已经有帧印那一行"; continue; fi
    anchor=""
    for a in jdy2-promo-front.inc jdy2-mobile-front.inc jdy2-page-front.inc jdy2-market-front.inc jdy2-hs-front.inc; do
      if grep -qE "^\s*include /etc/nginx/conf\.d/${a//./\\.};" "$conf"; then anchor=$a; break; fi
    done
    if (( MKT_DRY )); then log "[dry-run] $(basename "$conf")：会在 ${anchor:-server 块末尾} 前加一行 include $ZY_INC"; continue; fi
    mkdir -p "$bak"; cp -p "$conf" "$bak/"
    if [[ -n "$anchor" ]]; then
      awk -v line="$line" -v pat="include /etc/nginx/conf.d/$anchor;" 'index($0, pat) && $0 ~ /^[[:space:]]*include / && !done { print line; done=1 } { print }' "$conf" > "$conf.jdy2-35.tmp"
    elif [[ "$(grep -cE '^\s*server\s*\{' "$conf")" == 1 ]]; then
      local last; last=$(grep -nE '^\}' "$conf" | tail -1 | cut -d: -f1)
      [[ -n "$last" ]] || { warn "$(basename "$conf")：找不到 server 块结尾，没加"; rm -f "$conf.jdy2-35.tmp"; continue; }
      awk -v n="$last" -v line="$line" 'NR == n { print line } { print }' "$conf" > "$conf.jdy2-35.tmp"
    else
      warn "$(basename "$conf")：几个 server 块又没有已知的 include 行，不知道加在哪；请手工在对外 server 块里加：$line"; continue
    fi
    cat "$conf.jdy2-35.tmp" > "$conf"; rm -f "$conf.jdy2-35.tmp"; touched+=("$conf")
    log "   $(basename "$conf")：加了帧印那一行（原文件在 $bak）"
  done
  if (( ! MKT_DRY )); then strip_run "$NGX_DIR"; fi
  if (( ! MKT_DRY )) && (( inc_changed || ${#touched[@]} || STRIP_CHANGED )); then
    if ! nginx -t >/dev/null 2>&1; then
      nginx -t 2>&1 | tail -5
      for conf in "${touched[@]}"; do cat "$bak/$(basename "$conf")" > "$conf"; done
      die "nginx 配置校验失败：已还原 include 行，未 reload"
    fi
    systemctl reload nginx; sleep 1; log "   nginx 已 reload"
  fi
  strip_done
}

# ---- 7. 平台租户（init-tenant）----------------------------------------------------------------------------------------------
init_tenant() {
  log "平台租户：Key / 回调密钥 → jdy2.conf（不打印值）"
  local base="http://127.0.0.1:$ZY_PORT"
  if grep -qE '^JDY2_PROMO_ZHENYIN_API_KEY=.+' "$JDY2_CONF" && grep -qE '^JDY2_PROMO_ZHENYIN_WEBHOOK_SECRET=.+' "$JDY2_CONF"; then
    log "   jdy2.conf 已有 JDY2_PROMO_ZHENYIN_API_KEY / WEBHOOK_SECRET，不重复建（要换：帧印 cli revoke-key 后删掉这两行再跑）"
  elif (( MKT_DRY )); then
    log "[dry-run] 会执行：帧印 cli init-platform --name jdy2-platform → 输出只进 /run 下 600 临时文件 → jq 取 api_key / webhook_secret 写 jdy2.conf → 删临时文件"
  else
    [[ "$(http_code "$base/health" 3)" == 200 ]] || die "帧印 api 没在跑（先跑整套 35）"
    command -v jq >/dev/null 2>&1 || die "没有 jq"
    local tmp key whs tid conc=${JDY2_ZHENYIN_WORKER_CONCURRENCY:-1}
    tmp=$(umask 077 && mktemp /run/jdy2-35-tenant.XXXXXX) || die "建临时文件失败"
    ZY_TMP=$tmp
    # 以服务用户跑 cli（读同一份 .env）；输出含完整 Key，只进 600 临时文件
    ( set -a; . "$ZY_ENV"; set +a; cd "$ZY_ROOT" && setpriv --reuid="$ZY_USER" --regid="$ZY_USER" --init-groups \
        node apps/server/dist/main.cjs cli init-platform --name jdy2-platform --concurrency "$conc" --queue 2000 --rate 600 ) > "$tmp" 2>/dev/null \
      || die "init-platform 失败（同名租户已存在？用 cli list-tenants 看；已有租户要新 Key 用 cli create-key --tenant <ID>）"
    key=$(tail -1 "$tmp" | jq -r '.api_key // empty' 2>/dev/null || true)
    whs=$(tail -1 "$tmp" | jq -r '.webhook_secret // empty' 2>/dev/null || true)
    tid=$(tail -1 "$tmp" | jq -r '.tenant_id // empty' 2>/dev/null || true)
    [[ "$key" =~ ^zy_live_[A-Za-z0-9_-]{16,200}$ && "$whs" =~ ^whsec_[A-Za-z0-9_-]{16,200}$ && "$tid" =~ ^tnt_[A-Za-z0-9_-]{4,64}$ ]] || die "init-platform 输出不对（不打印内容）"
    (
      flock 200
      set_env "$JDY2_CONF" JDY2_PROMO_ZHENYIN_API_KEY "$key"
      set_env "$JDY2_CONF" JDY2_PROMO_ZHENYIN_WEBHOOK_SECRET "$whs"
      set_env "$JDY2_CONF" JDY2_ZHENYIN_TENANT_ID "$tid"
    ) 200>/run/jdy2-conf.lock
    key=""; whs=""
    if command -v shred >/dev/null 2>&1; then shred -u "$tmp" 2>/dev/null || rm -f "$tmp"; else rm -f "$tmp"; fi
    chmod 600 "$JDY2_CONF"; load_conf
    log "   已建平台租户 $tid；Key / 回调密钥已写 jdy2.conf（不打印，连前缀也不打印）"
  fi
  # jdy2-multihost: 写进 jdy2.conf 的地址要让别的机器上的 partner-service 也调得到（这份 jdy2.conf 会随密钥包到各机），多机里写内网地址
  is_single_host || base="http://$JDY2_BIND_ADDR:$ZY_PORT"
  if (( MKT_DRY )); then log "[dry-run] jdy2.conf：JDY2_PROMO_ZHENYIN_BASE_URL ${JDY2_PROMO_ZHENYIN_BASE_URL:+已有}${JDY2_PROMO_ZHENYIN_BASE_URL:-没有 → 会写 $base}"
  elif [[ -z "${JDY2_PROMO_ZHENYIN_BASE_URL:-}" ]]; then
    ( flock 200; set_env "$JDY2_CONF" JDY2_PROMO_ZHENYIN_BASE_URL "$base" ) 200>/run/jdy2-conf.lock
    chmod 600 "$JDY2_CONF"; load_conf; log "   JDY2_PROMO_ZHENYIN_BASE_URL=$base"
  elif [[ "$JDY2_PROMO_ZHENYIN_BASE_URL" != "$base" ]]; then
    warn "   JDY2_PROMO_ZHENYIN_BASE_URL 是 $JDY2_PROMO_ZHENYIN_BASE_URL（不是本机 $base），不改"
  fi
  log "   接着：bash $JDY2_BIN/30-partner-promo.sh（把帧印地址 / Key / 回调密钥落到 partner .env）"
}

# ---- 8. 自检 -------------------------------------------------------------------------------------------------------------
selftest() {
  local rc=0 code listen hdr
  log "自检（端口 $ZY_PORT、前缀 $ZY_PATH）"
  local units="jdy2-zhenyin-api jdy2-zhenyin-worker postgresql"
  has_role db || units="jdy2-zhenyin-api jdy2-zhenyin-worker"   # jdy2-multihost: 库在数据库机上
  for u in $units; do
    systemctl is-active -q "$u" && log "   $u：active" || { warn "$u 没在运行"; rc=1; }
  done
  listen=$(ss -ltnH "sport = :$ZY_PORT" 2>/dev/null | awk '{print $4}' | sort -u | paste -sd' ')
  [[ "$listen" == "$(zy_host):$ZY_PORT" ]] && log "   帧印只听 $listen" || { warn "帧印监听地址不对：${listen:-无}"; rc=1; }
  if has_role db && is_single_host; then
  listen=$(ss -ltnH 'sport = :5432' 2>/dev/null | awk '{print $4}' | sort -u | paste -sd' ')
  [[ "$listen" == "127.0.0.1:5432" ]] && log "   PostgreSQL 只听 $listen" || { warn "PostgreSQL 监听地址不对：${listen:-无}"; rc=1; }
  fi
  code=$(http_code "http://127.0.0.1:$ZY_PORT/health"); log "   本机 /health=$code"; [[ "$code" == 200 ]] || rc=1
  code=$(http_code "http://127.0.0.1:$ZY_PORT/v1/templates"); log "   不带 Key /v1/templates=$code（应 401）"; [[ "$code" == 401 ]] || rc=1
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Authorization: Bearer zy_live_nottherealkey000000000' "http://127.0.0.1:$ZY_PORT/v1/templates" || true)
  log "   假 Key /v1/templates=$code（应 401）"; [[ "$code" == 401 ]] || rc=1
  code=$(http_code "http://127.0.0.1:$ZY_PORT/files/outputs/x/y.mp4?exp=1&sig=00"); log "   无效签名 /files/=$code（应 403）"; [[ "$code" == 403 ]] || rc=1
  code=$(http_code "http://127.0.0.1:$ZY_PORT/e/AAAAAAAAAAAAAAAAAAAAAAAA"); log "   无效编辑链接 /e/=$code（应 410）"; [[ "$code" == 410 ]] || rc=1
  # 公网入口（经 nginx）：域名走 443，没有域名走 5174
  if [[ -n "$PUBLIC_DOMAIN" ]]; then
    hdr=$(curl -s -D - -o /dev/null -m 10 --resolve "$PUBLIC_DOMAIN:443:127.0.0.1" "https://$PUBLIC_DOMAIN$ZY_PATH/health" | tr -d '\r' || true)
  else
    hdr=$(curl -s -D - -o /dev/null -m 10 "http://127.0.0.1:$FRONT_PORT$ZY_PATH/health" | tr -d '\r' || true)
  fi
  code=$(printf '%s\n' "$hdr" | awk 'NR==1{print $2}')
  log "   公网 $ZY_PATH/health=$code"; [[ "$code" == 200 ]] || { warn "公网入口不通（nginx include 没加上？跑 bash $0 nginx）"; rc=1; }
  printf '%s\n' "$hdr" | grep -qi "^content-security-policy:.*frame-ancestors 'none'" && log "   CSP frame-ancestors 'none'：有" || { warn "公网响应没有 CSP frame-ancestors 'none'"; rc=1; }
  if [[ -n "$PUBLIC_DOMAIN" ]]; then
    code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:443:127.0.0.1" -H 'Accept: text/html' "https://$PUBLIC_DOMAIN$ZY_PATH/editor/x" || true)
    log "   公网编辑器页面=$code（应 200）"; [[ "$code" == 200 ]] || rc=1
  fi
  local f; for f in "${FONTS[@]}"; do [[ -f "$ZY_FONTS/$(basename "${f% *}")" ]] || { warn "缺字体 $(basename "${f% *}")"; rc=1; }; done
  [[ "$(stat -c '%a %U' "$ZY_ENV" 2>/dev/null)" == "640 root" ]] || { warn "$ZY_ENV 权限不是 640 root"; rc=1; }
  [[ "$(stat -c '%U %a' "$ZY_DATA" 2>/dev/null)" == "$ZY_USER 750" ]] || { warn "$ZY_DATA 属主 / 权限不对"; rc=1; }
  grep -qE '^JDY2_PROMO_ZHENYIN_API_KEY=.+' "$JDY2_CONF" && log "   平台租户 Key：已写 jdy2.conf" || warn "   平台租户还没建（bash $0 init-tenant）"
  local disk; disk=$(df -P "$ZY_DATA" | awk 'NR==2{print $5}'); log "   数据盘已用 $disk；成片 $(du -sh "$ZY_DATA/outputs" 2>/dev/null | cut -f1)"
  return $rc
}

# ---- 入口 ----------------------------------------------------------------------------------------------------------------
# jdy2-multihost: 帧印不在这台（见文件开头）：任务机照常生成口令，然后只写 nginx 入口
if (( ZY_PEER )); then
  mkt_dry_init 35
  if is_master; then log "0) jdy2.conf 默认值 / 口令（帧印在 $(svc_host zhenyin)，口令仍在任务机生成）"; conf_defaults; fi
  validate_conf
  if [[ -d "$NGX_DIR" ]] && command -v nginx >/dev/null 2>&1; then nginx_setup; fi
  (( MKT_DRY )) && echo JDY2_35_DRYRUN_DONE || echo JDY2_35_PEER_DONE
  exit 0
fi
case "$MODE" in
  selftest) validate_conf; if selftest; then log "自检通过"; echo JDY2_35_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi ;;
  nginx)    mkt_dry_init 35; validate_conf; nginx_setup; (( MKT_DRY )) && echo JDY2_35_DRYRUN_DONE || echo JDY2_35_NGINX_DONE; exit 0 ;;
  init-tenant) mkt_dry_init 35; validate_conf; init_tenant; (( MKT_DRY )) && echo JDY2_35_DRYRUN_DONE || echo JDY2_35_TENANT_DONE; exit 0 ;;
esac
mkt_dry_init 35
log "0) jdy2.conf 默认值 / 口令"
conf_defaults
validate_conf
install_packages
pg_setup
dirs_fonts
sync_build
env_and_units
nginx_setup
if (( MKT_DRY )); then log "[dry-run] 没有写任何东西。渲染结果在 $MKT_DRY_DIR"; echo JDY2_35_DRYRUN_DONE; exit 0; fi
if selftest; then log "完成 $(date '+%F %T')"; echo JDY2_35_DONE
else warn "自检有项没过（见上）"; echo JDY2_35_DONE_WITH_WARNINGS; fi
