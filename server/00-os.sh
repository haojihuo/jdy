#!/usr/bin/env bash
# 00：系统软件 —— 按这台机器的角色（jdy2.conf 的 JDY2_ROLES）装 Ubuntu 24.04 上要用的包。幂等：已经装了的不动。
#     00-os.sh            装
#     00-os.sh --check    只看缺什么，不装（缺东西退出码 1）
#
# 版本和开发服务器对齐：PHP 8.3（ondrej 源）、nginx、MySQL 8.0、MongoDB 8.0（官方源）、PostgreSQL 16、Redis、Node 22（nodesource 源）、
# pnpm 10、composer 2、OpenJDK 17、mosquitto、cronie、ufw、rclone、certbot。
#
#   每台都装    curl ca-certificates gnupg openssl rsync jq git zip unzip acl sudo cronie ufw rclone python3
#   入口机      nginx certbot
#   应用机 / 任务机（放代码的机器）
#               nginx、PHP 8.3 及扩展（含 redis、mongodb）、MySQL / MongoDB / PostgreSQL / Redis 的客户端工具（建库、备份、自检用）、
#               Node 22 + pnpm、composer
#     任务机再加  OpenJDK 17（二维码服务）、mosquitto（站内信）、podman（自定义页面的编译 / 截图容器）
#   入口机和放代码的机器上没有 nginx 用户时建一个（系统用户、不能登录）：php-fpm、各服务的文件都以它的名义运行，密钥包落地也要它
#   数据库机    MySQL 8.0、MongoDB 8.0、PostgreSQL 16、Redis（只装；监听地址、账号、口令由 38-db-host.sh 配）
#   卫星机      nginx 不装；Node 22、PostgreSQL 客户端（帧印自己还要的 ffmpeg 等由 35-jianji.sh 装）
#
# 要联网：Ubuntu 官方源之外还要 ppa.launchpadcontent.net、repo.mongodb.org、deb.nodesource.com、getcomposer.org、registry.npmjs.org。
# 机房访问不了这些地址时，先在 jdy2.conf 里写镜像地址再跑：
#   JDY2_APT_PHP=<ondrej/php 的镜像，完整的 deb 行里的地址>     JDY2_APT_MONGO=<repo.mongodb.org/apt/ubuntu 的镜像>
#   JDY2_APT_NODE=<deb.nodesource.com/node_22.x 的镜像>          JDY2_NPM_REGISTRY=<npm 镜像>
# 时区：jdy2.conf 写了 JDY2_TIMEZONE 就设成它。MySQL 用的是系统时区，**所有机器必须同一个时区，而且要和数据来源那台一样**
# （开发服务器是 America/New_York），不然迁过来的时间会整体错位。没写就不动。
#
# 这个脚本只装包、加软件源、设时区，不写任何 jdy2 的配置；不删、不降级已有的包。它没有在全新机器上跑过（开发服务器当初是手工装的）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
CHECK=0; [[ "${1:-}" == "--check" ]] && CHECK=1
[[ "$(id -u)" == 0 ]] || die "要 root"
[[ -f /etc/os-release ]] || die "认不出系统"
# shellcheck disable=SC1091
. /etc/os-release
[[ "${ID:-}" == ubuntu && "${VERSION_ID:-}" == 24.04 ]] || die "这个脚本只管 Ubuntu 24.04（这台是 ${PRETTY_NAME:-未知}）"
export DEBIAN_FRONTEND=noninteractive
CODENAME=${VERSION_CODENAME:-noble}
PHPV=8.3
MISSING=0

# pkg_ok <包名>：这个包装没装好。
pkg_ok() { dpkg-query -W -f='${Status}' "$1" 2>/dev/null | grep -q 'install ok installed'; }

# apt_need <说明> <包名...>：缺哪个装哪个；--check 时只报。
apt_need() {
  local what="$1" p need=(); shift
  for p in "$@"; do pkg_ok "$p" || need+=("$p"); done
  if (( ${#need[@]} == 0 )); then echo "   $what：齐"; return 0; fi
  if (( CHECK )); then warn "   $what：缺 ${need[*]}"; MISSING=$((MISSING + ${#need[@]})); return 0; fi
  log "   $what：装 ${need[*]}"
  apt-get install -y -q --no-install-recommends "${need[@]}" >/dev/null || die "apt 安装失败：${need[*]}"
}

# apt_source <名字> <钥匙地址> <deb 行（不带 signed-by）>：加一个第三方源（钥匙放 /etc/apt/keyrings/jdy2-<名字>.gpg）。已经有同名文件就不动。
apt_source() {
  local name="$1" keyurl="$2" line="$3" key="/etc/apt/keyrings/jdy2-$1.gpg" list="/etc/apt/sources.list.d/jdy2-$1.list"
  if [[ -s "$list" && -s "$key" ]]; then return 0; fi
  if (( CHECK )); then warn "   软件源 $name：没加"; MISSING=$((MISSING + 1)); return 0; fi
  install -d -m 755 /etc/apt/keyrings
  curl -fsSL -m 60 "$keyurl" | gpg --dearmor > "$key.tmp" || { rm -f "$key.tmp"; die "取不到 $name 的签名钥匙：$keyurl（机房不通的话在 jdy2.conf 写镜像，见本文件开头）"; }
  [[ -s "$key.tmp" ]] || { rm -f "$key.tmp"; die "$name 的签名钥匙是空的"; }
  mv -f "$key.tmp" "$key"; chmod 644 "$key"
  printf 'deb [signed-by=%s] %s\n' "$key" "$line" > "$list"
  log "   加了软件源 $name"
  APT_DIRTY=1
}

# has_any_source <关键字>：现有的软件源里（不管是谁加的）有没有这个关键字，有就不再加一份。
has_any_source() { grep -rqsE "$1" /etc/apt/sources.list /etc/apt/sources.list.d/ 2>/dev/null; }

APT_DIRTY=0
log "0) 这台的角色：$JDY2_ROLES$(is_single_host && echo '（单机）' || true)"

# ---- 时区 ---------------------------------------------------------------------------------------
TZ_WANT=$(_mh_conf JDY2_TIMEZONE)
TZ_NOW=$(timedatectl show -p Timezone --value 2>/dev/null || cat /etc/timezone 2>/dev/null || echo 未知)
if [[ -n "$TZ_WANT" ]]; then
  [[ "$TZ_WANT" =~ ^[A-Za-z_]+(/[A-Za-z_+-]+){0,2}$ && -f "/usr/share/zoneinfo/$TZ_WANT" ]] || die "jdy2.conf 的 JDY2_TIMEZONE 不是合法时区：$TZ_WANT"
  if [[ "$TZ_NOW" == "$TZ_WANT" ]]; then echo "   时区：$TZ_NOW"
  elif (( CHECK )); then warn "   时区：现在是 $TZ_NOW，jdy2.conf 要的是 $TZ_WANT"; MISSING=$((MISSING + 1))
  else timedatectl set-timezone "$TZ_WANT"; log "   时区：$TZ_NOW → $TZ_WANT（已经在跑的 MySQL 要重启才认新时区）"; fi
else
  warn "   时区：$TZ_NOW（jdy2.conf 没写 JDY2_TIMEZONE，没动。所有机器要同一个时区，并和数据来源那台一样）"
fi

# ---- 每台都要的 ---------------------------------------------------------------------------------
log "1) 基础工具"
if (( ! CHECK )); then apt-get update -q >/dev/null 2>&1 || warn "   apt-get update 有报错（继续用现有索引）"; fi
apt_need "基础" curl ca-certificates gnupg openssl rsync jq git zip unzip acl sudo cronie ufw rclone python3

# ---- 第三方源 -----------------------------------------------------------------------------------
if code_host; then
  if ! has_any_source 'ondrej.*php'; then
    apt_source php "https://keyserver.ubuntu.com/pks/lookup?op=get&search=0xB8DC7E53946656EFBCE4C1DD71DAEAAB4AD4CAB6" \
      "$( v=$(_mh_conf JDY2_APT_PHP); echo "${v:-https://ppa.launchpadcontent.net/ondrej/php/ubuntu}" ) $CODENAME main"
  fi
fi
if code_host || has_role db || is_satellite; then
  if ! has_any_source 'mongodb-org/8\.0'; then
    apt_source mongodb "https://www.mongodb.org/static/pgp/server-8.0.asc" \
      "$( v=$(_mh_conf JDY2_APT_MONGO); echo "${v:-https://repo.mongodb.org/apt/ubuntu}" ) $CODENAME/mongodb-org/8.0 multiverse"
  fi
fi
if code_host || is_satellite; then
  if ! has_any_source 'nodesource.*node_22'; then
    apt_source nodesource "https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key" \
      "$( v=$(_mh_conf JDY2_APT_NODE); echo "${v:-https://deb.nodesource.com/node_22.x}" ) nodistro main"
  fi
fi
if (( APT_DIRTY )); then apt-get update -q >/dev/null 2>&1 || die "加了新软件源以后 apt-get update 失败（源的地址通不通？）"; fi

# ---- 入口机 -------------------------------------------------------------------------------------
if has_role edge; then
  log "2) 入口机：nginx、certbot"
  apt_need "入口" nginx certbot
fi

# ---- 放代码的机器 ---------------------------------------------------------------------------------
if code_host; then
  log "3) 应用机 / 任务机：nginx、PHP $PHPV、各库的客户端、Node、composer"
  apt_need "nginx" nginx
  apt_need "PHP $PHPV" "php$PHPV-fpm" "php$PHPV-cli" "php$PHPV-bcmath" "php$PHPV-bz2" "php$PHPV-curl" "php$PHPV-gd" "php$PHPV-igbinary" "php$PHPV-intl" \
    "php$PHPV-mbstring" "php$PHPV-mongodb" "php$PHPV-msgpack" "php$PHPV-mysql" "php$PHPV-opcache" "php$PHPV-readline" "php$PHPV-redis" "php$PHPV-sqlite3" \
    "php$PHPV-xml" "php$PHPV-xsl" "php$PHPV-zip"
  if ! has_role db; then
    apt_need "库的客户端" mysql-client-8.0 mongodb-mongosh mongodb-database-tools postgresql-client-16 redis-tools
  fi
  apt_need "Node 22" nodejs
  if ! command -v pnpm >/dev/null 2>&1; then
    if (( CHECK )); then warn "   pnpm：没有"; MISSING=$((MISSING + 1))
    else
      reg=$(_mh_conf JDY2_NPM_REGISTRY)
      npm install -g ${reg:+--registry "$reg"} pnpm@10 >/dev/null 2>&1 || die "pnpm 没装上（npm install -g pnpm@10）"
      log "   装了 pnpm $(pnpm -v 2>/dev/null || true)"
    fi
  else echo "   pnpm：$(pnpm -v 2>/dev/null || true)"; fi
  if ! command -v composer >/dev/null 2>&1; then
    if (( CHECK )); then warn "   composer：没有"; MISSING=$((MISSING + 1))
    else
      # 官方安装器，先核对官方公布的 sha384 再执行
      tmp=$(mktemp /tmp/composer-setup.XXXXXX.php)
      sig=$(curl -fsSL -m 30 https://composer.github.io/installer.sig || true)
      curl -fsSL -m 120 -o "$tmp" https://getcomposer.org/installer || { rm -f "$tmp"; die "取不到 composer 安装器"; }
      [[ -n "$sig" && "$(sha384sum "$tmp" | cut -d' ' -f1)" == "$sig" ]] || { rm -f "$tmp"; die "composer 安装器的校验和对不上，没有执行"; }
      php "$tmp" --quiet --install-dir=/usr/local/bin --filename=composer --2 || { rm -f "$tmp"; die "composer 没装上"; }
      rm -f "$tmp"
      log "   装了 $(composer --version 2>/dev/null | head -1 || true)"
    fi
  else echo "   composer：$(composer --version 2>/dev/null | head -1 | cut -d' ' -f1-3 || true)"; fi
  if is_worker_host; then
    # podman：自定义页面的截图（22-page-service.sh）用；没有它页面助手就不看图，别的不受影响
    log "4) 任务机：OpenJDK 17、mosquitto、podman"
    apt_need "任务机" openjdk-17-jdk-headless mosquitto podman
  fi
fi

# ---- 运行用户 nginx（入口机、放代码的机器）----------------------------------------------------------
# Ubuntu 的 nginx 包自带的用户是 www-data，全套脚本用的是 nginx（01-prepare.sh 的兼容层也会建）。提前到这里建：
# cluster-secrets.sh import、cluster-sync.sh unpack 在 01 之前就要用它当属主 / 属组。
if has_role edge || code_host; then
  if id nginx >/dev/null 2>&1; then echo "   运行用户 nginx：uid=$(id -u nginx) gid=$(id -g nginx)"
  elif (( CHECK )); then warn "   运行用户 nginx：没有"; MISSING=$((MISSING + 1))
  else
    useradd -r -M -s /usr/sbin/nologin -d /nonexistent nginx
    log "   建了运行用户 nginx：uid=$(id -u nginx) gid=$(id -g nginx)（用共享盘的话各机要一样）"
  fi
fi

# ---- 卫星机 -------------------------------------------------------------------------------------
if is_satellite; then
  log "3) 卫星机：Node 22、PostgreSQL 客户端"
  apt_need "卫星机" nodejs postgresql-client-16
fi

# ---- 数据库机 -----------------------------------------------------------------------------------
if has_role db; then
  log "5) 数据库机：MySQL 8.0、MongoDB 8.0、PostgreSQL 16、Redis"
  apt_need "MySQL" mysql-server-8.0
  apt_need "MongoDB" mongodb-org
  apt_need "PostgreSQL" postgresql-16
  # Redis 只有多机才用（两台以上放代码的机器共用缓存）；单机还是文件缓存，不装
  if ! is_single_host; then apt_need "Redis" redis-server redis-tools; fi
  if (( ! CHECK )); then
    systemctl enable -q --now mysql mongod postgresql 2>/dev/null || warn "   有库没起来：systemctl status mysql mongod postgresql"
  fi
fi

if (( CHECK )); then
  if (( MISSING )); then warn "缺 $MISSING 项（跑一次 00-os.sh 会补上）"; exit 1; fi
  log "系统软件齐全"
  exit 0
fi
log "完成。下一步：数据库机跑 38-db-host.sh；别的机器跑 01-prepare.sh"
echo JDY2_00_DONE
