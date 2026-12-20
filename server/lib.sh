#!/usr/bin/env bash
# jdy2（5174 第二套实例）公共常量与函数。所有 jdy2 脚本 source 本文件。
# 红线：只允许触碰 jdy2* 命名资源；任何路径/库名/端口若落到现网（/opt/jdy、jdy-*、newcube*、company_*、5173/8080/91xx）立即退出。
set -euo pipefail

JDY2_ROOT=/opt/jdy2
JDY2_BE=$JDY2_ROOT/newcube
JDY2_FE=$JDY2_ROOT/vueweb
JDY2_BIN=$JDY2_ROOT/bin
JDY2_LOG=$JDY2_ROOT/logs
JDY2_BAK=$JDY2_ROOT/backup
JDY2_CONF=$JDY2_ROOT/jdy2.conf          # 含 JDY2_DB_PASS
JDY2_GIT_CRED=$JDY2_ROOT/.gitee-credentials

# 这台机器自己的地址（不带域名时的入口 http://<地址>:5174）。在 jdy2.conf 写 JDY2_PUBLIC_HOST=<本机 IP>。
# 没写时取本机的第一个地址。原先这里写死了老机器的 IP 当默认值：新机器没填就会把别人机器的地址写进在线文档的拉取白名单等处。
# 消息中心（14-crontab.sh）登记定时任务用的「服务器 IP」不跟这个值走：它写进了消息中心的库和任务文件名，
# 14 用单独的 JDY2_CRONTAB_SERVER_IP（没写时沿用已装代码里的值），所以这里变了不会让定时任务失联。
PUBLIC_HOST=$(hostname -I 2>/dev/null | awk '{print $1}' || true)
[[ "$PUBLIC_HOST" =~ ^[0-9]+(\.[0-9]+){3}$ ]] || PUBLIC_HOST=127.0.0.1
FRONT_PORT=5174
GW_PORT=8081
# 运行环境：test（默认：可以建测试账号、每天自动跟上游更新）/ production（jdy2.conf 写 JDY2_ENV=production）。
# 2026-12 审计之后两种环境都关调试、都没有固定验证码（test 环境同样挂在公网上）；区别只剩测试账号、自动更新、短信通道是否必填。
JDY2_ENV=test
if [[ -f "$JDY2_CONF" ]]; then
  _ph=$(grep -E '^JDY2_PUBLIC_HOST=' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  [[ -n "${_ph:-}" ]] && PUBLIC_HOST="$_ph"
  _pe=$(grep -E '^JDY2_ENV=' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  [[ -n "${_pe:-}" ]] && JDY2_ENV="$_pe"
  unset _ph _pe
fi
case "$JDY2_ENV" in test|production) ;; *) printf '[jdy2] jdy2.conf 的 JDY2_ENV 只能是 test 或 production（现在是 %s）\n' "$JDY2_ENV" >&2; exit 1 ;; esac
PUBLIC_BASE="http://$PUBLIC_HOST:$FRONT_PORT"
# 域名 + HTTPS（13-domain.sh）：jdy2.conf 里有 JDY2_PUBLIC_BASE 时所有脚本写出去的公网地址都用它（IP:5174 入口仍保留）
PUBLIC_DOMAIN=""
if [[ -f "$JDY2_CONF" ]]; then
  _pb=$(grep -E '^JDY2_PUBLIC_BASE=' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  [[ -n "${_pb:-}" ]] && PUBLIC_BASE="${_pb%/}"
  _pd=$(grep -E '^JDY2_DOMAIN=' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  [[ -n "${_pd:-}" ]] && PUBLIC_DOMAIN="$_pd"
  unset _pb _pd
fi

# 前端依赖升级的开关（G 包的补丁脚本读这个环境变量：1 才会改 package.json 里那几个依赖的版本）。
# 缺省 0。放在这里统一导出：apply-overlay.sh（手工叠加）和 update.sh（每晚重新叠加）都是从本文件拿到同一个值，
# 两处不一致的话，每晚更新会把 package.json 打回旧版本。它要和这次的安全修复分开、单独一次上线（见上线手册）。
if [[ -f "$JDY2_CONF" ]]; then
  _du=$(grep -E '^JDY2_FRONTEND_DEP_UPGRADES=' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  [[ -n "${_du:-}" ]] && JDY2_FRONTEND_DEP_UPGRADES="$_du"
  unset _du
fi
JDY2_FRONTEND_DEP_UPGRADES="${JDY2_FRONTEND_DEP_UPGRADES:-0}"
case "$JDY2_FRONTEND_DEP_UPGRADES" in 0|1) ;; *) printf '[jdy2] jdy2.conf 的 JDY2_FRONTEND_DEP_UPGRADES 只能是 0 或 1\n' >&2; exit 1 ;; esac
export JDY2_FRONTEND_DEP_UPGRADES

DB_USER=jdy2
DB_PREFIX=jdy2_
TENANT_PREFIX=jdy2_company_
MONGO_DB=jdy2_newcube

RUN_USER=nginx
RUN_GROUP=nginx

# name  port  相对路径                   db 后缀            fpm max_children  memory
APPS=(
  "gateway     8081 backend                       newcube               32 512M"
  # users / company 承担全站鉴权（每个请求都要问它们），原先各 8 个进程，开发服务器上已经出现过 max children reached；调到 32
  "users       9206 services/users-service        newcube_users         32 256M"
  "company     9207 services/company-service      newcube_company       32 256M"
  "forms       9202 services/forms-service        newcube_forms         16 512M"
  "workflow    9203 services/workflow-service     newcube_workflow      8  256M"
  "rules       9204 services/rules-service        newcube_rules         8  256M"
  "print       9212 services/print-service        newcube_print         8  512M"
  "datafactory 9210 services/datafactory-service  newcube_data_factory  16 512M"
  # 2026-11-10 起：文件服务（表单图片 / 附件上传，网关 ATOMIC_OSS_URL 指它）。local 盘，文件落 services/oss-service/storage/app/public，
  # 由 5174 前端站 /storage/ 直出（04 脚本）。首次部署用 17-oss-service.sh；之后 update.sh / health.sh 按 APPS 一并处理。
  "oss         9209 services/oss-service          newcube_oss           8  256M"
)

# 自研服务（代码在本仓库、各有自己的部署脚本）。harden / backup / sync-src 都从这里取，新增服务只改这一处。
# hardsys 不在里面：它的目录属主和权限由 10-hardsys.sh 自己管（root:nginx 750，console/.env 另有口径）。
# billing-service（计费，23-billing-service.sh）2026-12 加入：它的 .env 里有库口令和两把口令，备份、权限收紧、同步都要带上。
# partner-service（合作伙伴，24-partner-service.sh）、installer-service（安装器 / 沙箱，25-installer-service.sh）2026-12 加入：同上。
OWN_SERVICES=(ai-service weboffice-service survey-service bridge-service docgen-service billing-service partner-service installer-service)
# jdy2-market: MD —— 应用市场 market-service（26-market-service.sh，契约 product/15 §1）2026-12 加入：.env 里有库口令和五把口令，
# 备份密钥包、权限收紧、同步都要带上。单独一行追加，不改上面那行（别的包也在改本文件）。
OWN_SERVICES+=(market-service)
# jdy2-admin: FD3 —— 平台后台第一波：日志中心 log-service（31-log-service.sh，库 jdy2_log）、客户中心 custops-service（32-custops-service.sh，库 jdy2_custops）。
# .env 里有库口令和内部口令：备份密钥包、权限收紧、同步都要带上。单独一行追加。
OWN_SERVICES+=(log-service custops-service)
# jdy2-admin: FD5 —— 平台后台第三波：平台员工与权限 ops-service（36-ops-service.sh，库 jdy2_ops）。.env 里有 APP_KEY（TOTP 密钥用它加密，丢了 2FA 全部失效）、
# 库口令和三把口令：备份密钥包、权限收紧、同步都要带上。单独一行追加。
OWN_SERVICES+=(ops-service)
# jdy2-promo: J1 —— 帧印（jianji，35-jianji.sh；Node 服务 + PostgreSQL 库 jdy2_zhenyin）：.env 里有库口令和文件签名密钥。
# 备份密钥包（backup.sh 另按 pg_dump 备份它的库）、权限收紧、同步都带上。代码目录里只有 node_modules / dist 是本机产物（同步时排除）。
OWN_SERVICES+=(jianji)

log()  { printf '\033[1;36m[jdy2]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[jdy2]\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[jdy2]\033[0m %s\n' "$*" >&2; exit 1; }

# 红线自检：任何会被写的路径必须在 /opt/jdy2 下或是 jdy2-* 配置
guard_path() {
  case "$1" in
    /opt/jdy2|/opt/jdy2/*|/etc/nginx/conf.d/jdy2-*|/etc/php-fpm.d/jdy2-*|/etc/sudoers.d/jdy2-*|/etc/mysql/mysql.conf.d/jdy2-*|/etc/my.cnf.d/jdy2-*|/etc/cron.d/jdy2-*|/etc/systemd/system/jdy2-*|/etc/tmpfiles.d/jdy2-*|/run/jdy2-*|/var/log/jdy2-*|/tmp/jdy2-*|/etc/logrotate.d/jdy2-*) ;;
    *) die "红线：拒绝写入 $1" ;;
  esac
}
# nginx 站点 access_log 用的格式（W1 LG0）：04-fpm-nginx.sh 生成了 log_format jdy2_main（带耗时、request_id）就用它，否则退回 01 的 main。
# 各服务脚本的站点模板里写 $(jdy2_access_fmt)，免得在 04 之前跑时 nginx -t 因为格式不存在而失败。
jdy2_access_fmt() { if grep -qs 'log_format jdy2_main' /etc/nginx/conf.d/jdy2-00-maps.conf; then echo jdy2_main; else echo main; fi; }
# 库名会被拼进 root 执行的 SQL 和备份文件路径（update.sh / backup.sh），只校验前缀不够：
# jdy2 账号对 jdy2\_% 有 CREATE 权限，能建出名字里带反引号、空格、斜杠的库。这里只放行小写字母、数字、下划线。
valid_db_name() { [[ "$1" =~ ^jdy2_[a-z0-9_]{1,58}$ ]]; }
guard_db() {
  valid_db_name "$1" || die "红线：拒绝操作数据库 $1（只允许 jdy2_ 开头、由小写字母 / 数字 / 下划线组成）"
}

each_app() {   # each_app <callback>  → cb name port path dbsuffix maxc mem
  local cb="$1" line
  for line in "${APPS[@]}"; do
    # shellcheck disable=SC2086
    set -- $line
    "$cb" "$1" "$2" "$3" "$4" "$5" "$6" || return $?   # 任一服务失败即停，让调用方能 || 处理
  done
}

load_conf() {
  [[ -f "$JDY2_CONF" ]] || die "缺 $JDY2_CONF（先跑 01-prepare.sh）"
  # shellcheck disable=SC1090
  source "$JDY2_CONF"
  # jdy2-multihost: 数据库机、入口机不放应用代码，也就不该有应用连库的口令；单机和放代码的机器照旧必须有
  if [[ -z "${JDY2_DB_PASS:-}" ]] && code_host; then die "$JDY2_CONF 里没有 JDY2_DB_PASS"; fi
}

# MySQL root 的连法：有 /opt/jdy2/mysql-root.cnf（600，内容 [client] / user=root / password=…）就用它；
# 没有就不带任何口令、走本机 socket（Ubuntu 的 root 是 auth_socket，本来就这样连）。
# 脚本里不再有写死的 root 口令：root 需要口令而又没有这个文件时，mysql_root 直接失败，由调用方报错（见 01-prepare.sh）。
JDY2_MYSQL_ROOT_CNF=$JDY2_ROOT/mysql-root.cnf
if [[ -f "$JDY2_MYSQL_ROOT_CNF" ]]; then MYSQL_ROOT_ARGS=("--defaults-extra-file=$JDY2_MYSQL_ROOT_CNF"); else MYSQL_ROOT_ARGS=(-uroot); fi
mysql_root() { mysql "${MYSQL_ROOT_ARGS[@]}" "$@" 2>/dev/null; }
mysqldump_root() { mysqldump "${MYSQL_ROOT_ARGS[@]}" "$@"; }   # 调用方自己决定要不要 2>/dev/null
# mysql_jdy2：口令只进 $JDY2_RUN_TMP 下的临时 [client] 文件（mktemp 建出来就是 600，/run 是 tmpfs），不上命令行、不进环境变量。
# 用 --defaults-extra-file，系统 / 用户配置里的其它选项照常生效；但别处的 password 会盖掉它（~/.my.cnf、.mylogin.cnf 在它之后读），
# 所以连之前先 --print-defaults 数一遍口令类选项，不是正好 1 个就拒绝连接。kill -9 时文件会留在 /run（重启清掉）。
JDY2_RUN_TMP=/run
mysql_jdy2() { load_conf; _mysql_jdy2 "$@"; }
_mysql_jdy2() (   # 子 shell：trap 只管这一次调用，不动调用方的 trap；标准输入原样交给 mysql，退出码就是 mysql 的
  local q=$JDY2_DB_PASS n
  # 选项文件里的写法：整体加双引号（# 和首尾空格不再特殊），\ " 换行 回车 tab 用反斜杠转义
  q=${q//\\/\\\\}; q=${q//\"/\\\"}; q=${q//$'\n'/\\n}; q=${q//$'\r'/\\r}; q=${q//$'\t'/\\t}
  cnf=$(umask 077 && mktemp "$JDY2_RUN_TMP/jdy2-mysql.XXXXXX") || exit 1
  trap 'rm -f "$cnf"' EXIT
  trap 'exit 129' HUP; trap 'exit 130' INT; trap 'exit 143' TERM
  printf '[client]\npassword="%s"\n' "$q" > "$cnf" || exit 1
  n=$(mysql --defaults-extra-file="$cnf" --print-defaults </dev/null 2>/dev/null | grep -oE -- '--(skip-)?password[123]?(=|[[:space:]]|$)' | wc -l || true)
  [[ $n == 1 ]] || { warn "mysql_jdy2：MySQL 客户端配置里口令类选项应正好 1 个（实际 $n 个，别处另配了 password 或读不了配置），拒绝连接"; exit 1; }
  mysql --defaults-extra-file="$cnf" -u"$DB_USER" -h"$(db_host)" "$@" 2>/dev/null   # jdy2-multihost: 单机 = 127.0.0.1（db_host 在文件末尾）
)

set_env() {   # set_env <file> <KEY> <VALUE>
  # 值里常有口令：只经 bash 内建（read / printf）写，不进任何子进程的参数；值按字面写入，& \ | 都不特殊。
  # 替换时写同目录临时文件，带上原文件的权限和属主再 mv 覆盖；所有 KEY= / #KEY= 行都换成 KEY=值（同原先 sed 的行为）。
  local f="$1" k="$2" v="$3" tmp line wrote=1
  guard_path "$f"
  [[ "${f##*/}" != .env ]] || env_tighten "$f" || return 1     # 新建的 .env 是从样例复制来的 644：先收紧再写口令
  if grep -qE "^#?\s*$k=" "$f"; then
    tmp=$(mktemp "$f.XXXXXX") || return 1
    if chmod --reference="$f" "$tmp" && chown --reference="$f" "$tmp" &&
       while IFS= read -r line || [[ -n "$line" ]]; do
         if [[ "$line" =~ ^#?[[:space:]]*$k= ]]; then printf '%s=%s\n' "$k" "$v"; else printf '%s\n' "$line"; fi || { wrote=0; break; }
       done < "$f" > "$tmp" && (( wrote )) && mv -f "$tmp" "$f"; then
      return 0
    fi
    rm -f "$tmp"; return 1
  else
    printf '%s=%s\n' "$k" "$v" >> "$f"
  fi
}
# env_tighten <.env 文件>：别人（other）能读就收成 640 root:运行组（S19 L1）。php-fpm、队列、计划任务都用运行组的账号跑，照样读得到；
# artisan 由 root 跑。已经收紧过的（含写死系统自己的用户组）不动。
env_tighten() {
  local f="$1" m
  [[ -f "$f" && ! -L "$f" && "$(id -u)" == 0 ]] || return 0
  m=$(stat -c '%a' "$f" 2>/dev/null) || return 0
  (( (8#$m & 7) == 0 )) && return 0
  guard_path "$f"
  case "$f" in "$JDY2_ROOT"/hardsys/*) chmod o-rwx "$f" ;; *) chown "root:$RUN_GROUP" "$f" && chmod 640 "$f" ;; esac
}
# env_tighten_all：网关、上游各服务、自研服务的 .env 全部过一遍
env_tighten_all() {
  local f
  for f in "$JDY2_BE/backend/.env" "$JDY2_BE"/services/*/.env "$JDY2_ROOT"/*-service/.env; do env_tighten "$f" || warn "$f 的权限收不紧"; done
}

weixin_write_env() {   # weixin_write_env <company-service 的 .env>：公众号向导给用户抄的「IP 白名单」地址（jdy2.conf 的 JDY2_WEIXIN_EGRESS_IPS）。03 和 apply-overlay.sh 共用
  local ips="${JDY2_WEIXIN_EGRESS_IPS:-}"; ips="${ips//[[:space:]]/}"
  if [[ -z "$ips" ]]; then
    warn "jdy2.conf 没写 JDY2_WEIXIN_EGRESS_IPS：公众号绑定向导第 2 步不会显示要加进白名单的 IP"
    return 0
  fi
  [[ "$ips" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}(,[0-9]{1,3}(\.[0-9]{1,3}){3})*$ ]] || die "JDY2_WEIXIN_EGRESS_IPS 写法不对（IPv4，多个用逗号分隔）：$ips"
  set_env "$1" WEIXIN_EGRESS_IPS "$ips"
}
ensure_conf_secret() {   # ensure_conf_secret <KEY> [hex_bytes]：jdy2.conf 里没有就生成一次（幂等），并把值导入当前 shell；绝不打印值
  local k="$1" n="${2:-24}"
  guard_path "$JDY2_CONF"
  # jdy2-multihost: 多机里口令只由主机（任务机）生成，别的机器从密钥包里拿；各机各生成一份的话互相对不上
  if ! is_single_host && ! is_master && ! grep -qE "^$k=.+" "$JDY2_CONF" 2>/dev/null; then
    die "jdy2.conf 里没有 $k：多机里口令只在任务机上生成。先在任务机上跑这一步，再用 cluster-secrets.sh 把密钥包带到这台"
  fi
  # 加锁后再查一遍再写：两个脚本同时跑（08、09、11 都会生成同一个网关口令）时，不加锁会各追加一行，后写的把先写的盖掉
  (
    flock 200
    if ! grep -qE "^$k=.+" "$JDY2_CONF"; then
      printf '%s=%s\n' "$k" "$(openssl rand -hex "$n")" >> "$JDY2_CONF"
      log "已生成 $k（写入 jdy2.conf）"
    fi
  ) 200>/run/jdy2-conf.lock
  # shellcheck disable=SC1090
  source "$JDY2_CONF"
}

artisan() {   # artisan <app_root> <args...>
  local root="$1"; shift
  guard_path "$root"
  (cd "$root" && php artisan "$@" --no-interaction </dev/null)
}

http_code() { curl -s -o /dev/null -m "${2:-10}" -w '%{http_code}' "$1" || true; }

# 上游 forms/workflow/rules 把一份过期的 vendor/newcube/nacos-laravel-support 实体拷贝提交进了仓库，
# 而 lock 里的 reference 与之相同，composer install 不会刷新它 → 缺新中间件类而 500。
# 统一把它换成指向 packages/ 的 symlink（composer reinstall 对 path 仓库就是建 symlink），再重建 autoload。
# 每次 git reset --hard 后都要重跑（git 会把实体目录还原回来）。
fix_vendor_links() {   # <app_root>
  local root="$1" pkg="$root/vendor/newcube/nacos-laravel-support"
  guard_path "$root"
  if [[ -d "$pkg" && ! -L "$pkg" ]]; then
    (cd "$root" && COMPOSER_ALLOW_SUPERUSER=1 composer reinstall newcube/nacos-laravel-support --no-interaction --quiet 2>&1 | tail -2) || true
  fi
  [[ -L "$pkg" ]] || { rm -rf "$pkg"; mkdir -p "$(dirname "$pkg")"; ln -s "$JDY2_BE/packages/nacos-laravel-support" "$pkg"; }
  [[ -f "$pkg/src/Http/Middleware/SetLocaleFromAcceptLanguage.php" ]] || warn "   $root：nacos 包里仍没有 SetLocaleFromAcceptLanguage（symlink 目标不对？）"
  (cd "$root" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
}

# ---- 2026-12 审计后新增的公共函数（函数名只增不改：B / E / F 的脚本也在 source 本文件）----

ensure_conf_default() {   # ensure_conf_default <KEY> <默认值>：jdy2.conf 里没有这个键就追加一行默认值（非密钥的开关 / 参数用）
  local k="$1" v="$2"
  guard_path "$JDY2_CONF"
  grep -qE "^$k=" "$JDY2_CONF" || printf '%s=%s\n' "$k" "$v" >> "$JDY2_CONF"
  # shellcheck disable=SC1090
  source "$JDY2_CONF"
}

# Laravel 的可写目录（storage、bootstrap/cache）：属组统一成运行组、组可读写、目录 setgid、去掉 other 位。
# 原先 03 / 17 / update 用的是 chmod -R a+rwX，每跑一次就把 harden.sh 收紧的权限放开一次；现在所有脚本都调这一个函数。
# root 跑 artisan 留下的 root:root 文件靠「属组 + setgid」让 php-fpm 仍然读写得到，不需要 other 位。
fix_runtime_perms() {   # fix_runtime_perms <app_root>
  local root="$1" d
  guard_path "$root"
  for d in "$root/storage" "$root/bootstrap/cache"; do
    [[ -d "$d" ]] || continue
    chgrp -R "$RUN_GROUP" "$d" 2>/dev/null || true
    chmod -R g+rwX,o-rwx "$d" 2>/dev/null || true
    find "$d" -type d -exec chmod g+s {} + 2>/dev/null || true
  done
}

# /opt/jdy2/run 归 root（755）：里面有 root 的 cron 用的锁文件，目录要是归运行用户，它就能把锁文件换成软链让 root 去截断任意文件。
# 目录不可写以后，非 root 的 worker 建不了自己的锁文件，所以部署脚本要替它预先建好：
#   ensure_run_lock ai-worker.lock            # 属主 = 运行用户
#   ensure_run_lock hs-worker.lock jdy2-hs    # 指定属主
# flock 打开已存在的文件不需要目录写权限。
# env_same <键> <.env 文件1> <.env 文件2>：两个文件里这个键的值（最后一行，去首尾引号）都不为空且相同时返回 0。
# 只在 bash 内比较，不打印、不进任何子进程参数。服务间口令「两边一致」的自检用（委托第二批 WK）。
env_same() {
  local k="$1" a b line
  [[ -f "$2" && -f "$3" ]] || return 1
  a=""; while IFS= read -r line || [[ -n "$line" ]]; do if [[ "$line" == "$k="* ]]; then a=${line#*=}; fi; done < "$2"
  b=""; while IFS= read -r line || [[ -n "$line" ]]; do if [[ "$line" == "$k="* ]]; then b=${line#*=}; fi; done < "$3"
  a=${a%\"}; a=${a#\"}; b=${b%\"}; b=${b#\"}
  [[ -n "$a" && "$a" == "$b" ]]
}

ensure_run_lock() {   # ensure_run_lock <文件名> [属主]
  local name="$1" owner="${2:-$RUN_USER}" dir="$JDY2_ROOT/run"
  [[ "$name" =~ ^[A-Za-z0-9._-]+$ ]] || die "ensure_run_lock：文件名不合法 $name"
  guard_path "$dir"
  install -d -o root -g root -m 755 "$dir"
  [[ -L "$dir/$name" ]] && rm -f "$dir/$name"      # 有人放了软链就删掉重建
  [[ -e "$dir/$name" ]] || : > "$dir/$name"
  chown "$owner" "$dir/$name"; chmod 644 "$dir/$name"
}

# cron 服务名各发行版不同：CentOS 是 crond，Ubuntu 是 cron（开发服务器装的是 cronie）。返回正在跑的那个；都没跑返回 1。
cron_service() {
  local u
  for u in crond cronie cron; do
    if systemctl is-active -q "$u" 2>/dev/null; then echo "$u"; return 0; fi
  done
  return 1
}
ensure_cron_running() {
  local u
  if u=$(cron_service); then return 0; fi
  for u in crond cronie cron; do
    if systemctl enable -q --now "$u" 2>/dev/null; then warn "cron 服务原先没在运行，已拉起 $u"; return 0; fi
  done
  warn "没找到可用的 cron 服务（crond / cronie / cron），定时任务不会执行"
  return 1
}

# 前端产物是公开文件：构建完、切换上线之前扫一遍，里面出现密钥就不切换。05-frontend.sh 和 update.sh 共用。
#   · jdy2.conf 里键名以 PASS / PASSWORD / SECRET / SECRET_KEY / TOKEN 结尾的值（库口令、内部口令、微信 AppSecret 等），
#   · 上游 vueweb/.env 和本机 .env.local 里键名以 PASSWORD / SECRET / TOKEN 结尾的值（上游把 MQTT 口令提交进了 .env）
#   出现任何一个 → 返回 1。模式只进 600 的临时文件，不上命令行。
#   只认「结尾」：键名中间带这些词的不是密钥——VITE_SERVICE_EXPIRED_TOKEN_CODES 是一串业务状态码，本来就该在产物里
#   （原先按「包含」匹配把它当成了密钥，干净的产物也过不了）；JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES 是服务名清单。
#   · 高德的 securityJsCode（VITE_AMAP_SECURITY_CODE）目前前端确实在用，只警告不拦：要等改成 nginx 代理注入之后才能从前端拿掉。
dist_secret_scan() {   # dist_secret_scan <产物目录>
  local dir="$1" pat rc=0 f amap
  [[ -d "$dir" ]] || { warn "dist_secret_scan：没有目录 $dir"; return 1; }
  pat=$(mktemp) || return 1
  {
    grep -E '^[A-Z0-9_]*(PASS|PASSWORD|SECRET|SECRET_KEY|TOKEN)=.{8,}' "$JDY2_CONF" 2>/dev/null | cut -d= -f2- || true
    for f in "$JDY2_FE/.env" "$JDY2_FE/.env.local" "$JDY2_FE/.env.production"; do
      [[ -f "$f" ]] || continue
      grep -E '^VITE_[A-Z0-9_]*(PASSWORD|SECRET|SECRET_KEY|TOKEN)=.{6,}' "$f" | cut -d= -f2- || true
    done
  } | sed -e "s/^['\"]//" -e "s/['\"]\$//" | awk 'length($0) >= 6' > "$pat"
  if [[ -s "$pat" ]] && grep -rqF -f "$pat" "$dir"; then
    rc=1
    # 说清楚是哪个键命中的（只打印键名，不打印值），否则误报时没法排查
    local kv k v
    while IFS= read -r kv; do
      k=${kv%%=*}; v=${kv#*=}; v=${v#[\'\"]}; v=${v%[\'\"]}
      (( ${#v} >= 6 )) || continue
      if grep -rqF -- "$v" "$dir"; then warn "   产物里出现了 $k 的值"; fi
    done < <(grep -hE '^[A-Z0-9_]*(PASS|PASSWORD|SECRET|SECRET_KEY|TOKEN)=.{6,}' "$JDY2_CONF" "$JDY2_FE/.env" "$JDY2_FE/.env.local" "$JDY2_FE/.env.production" 2>/dev/null || true)
  fi
  rm -f "$pat"
  amap=$(grep -hE '^VITE_AMAP_SECURITY_CODE=.{8,}' "$JDY2_FE/.env.local" "$JDY2_FE/.env" 2>/dev/null | head -1 | cut -d= -f2- | sed -e "s/^['\"]//" -e "s/['\"]\$//" || true)
  if [[ -n "$amap" ]] && grep -rqF -- "$amap" "$dir"; then
    warn "   产物里有高德的 securityJsCode（明文在前端，高德建议走服务端代理）：在高德控制台给这个 key 绑定域名白名单"
  fi
  return $rc
}

# 构建产物的审计检查（G 包交接单第 3 节），构建完、切换之前做。05-frontend.sh 和 update.sh 共用。
#   · 产物里出现 VITE_MQTT_PASSWORD / VITE_APIFOX_TOKEN / VITE_WECHAT_OA_APP_ID 这些「键名」：说明又有代码用动态方式读 import.meta.env，
#     全部 VITE_* 被整包带进了产物（以后谁加一个密钥类的 VITE_ 变量就自动公开）→ 返回 1。
#   · 出现以前写死的那个外部回退地址 → 返回 1。
#   · 拆出来的框架包 vendor-core 不存在，或它反过来依赖入口包：只警告（影响的是加载性能，不是安全）。
dist_audit_check() {   # dist_audit_check <产物目录>
  local dir="$1" f
  [[ -d "$dir/assets" ]] || { warn "dist_audit_check：没有目录 $dir/assets"; return 1; }
  if grep -rlE 'VITE_MQTT_PASSWORD|VITE_APIFOX_TOKEN|VITE_WECHAT_OA_APP_ID' "$dir" >/dev/null 2>&1; then
    warn "   产物里出现了 VITE_ 环境变量的键名：有代码在动态读 import.meta.env，全部 VITE_* 被整包嵌进去了"; return 1
  fi
  if grep -rlF '103.236.97.28' "$dir" >/dev/null 2>&1; then
    warn "   产物里出现了以前写死的外部回退地址（103.236.97.28）"; return 1
  fi
  f=$(ls "$dir"/assets/vendor-core-*.js 2>/dev/null | head -1 || true)
  if [[ -z "$f" ]]; then warn "   产物里没有 vendor-core-*.js（拆包补丁没生效？）"
  elif grep -q 'from"./' "$f"; then warn "   vendor-core 反过来依赖了别的分块（拆包规则要调）"; fi
  return 0
}

# 合作伙伴「委托」开关的生效值（契约 product/13 Z11）：jdy2.conf 写了 JDY2_PARTNER_DELEGATION_ENABLED=true 也不一定生效——
# 委托会把伙伴员工放进客户企业，依赖审计修复的三项防线真正处在「强制」状态：
#   Z-016 成员 / 委托 token 吊销：users-service 每次鉴权复查（JDY2_AUTH_MEMBER_RECHECK 不能是 false）+ users、company 服务间口令强制
#   Z-018 表单数据权限：网关栏目守卫没关（JDY2_FORMS_SCOPE_GUARD 不是 off）+ forms 服务间口令强制（缺头拒绝，Z-044）
#   Z-021 审批流模板权限：workflow 服务间口令强制
# 「服务间口令强制」= JDY2_INTERNAL_TOKEN_ENFORCE=true，或 JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES 里列了对应服务。
# 输出 true / false；不满足时把缺了哪几项写到 stderr（调用方自己决定 warn 还是 die）。24 和 apply-overlay.sh 共用，口径只在这一处。
partner_delegation_effective() {
  local want="${JDY2_PARTNER_DELEGATION_ENABLED:-false}" list missing="" s
  if [[ "$want" != true ]]; then echo false; return 0; fi
  list=",$(printf '%s' "${JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES:-}" | tr -d ' '),"
  for s in users company forms workflow; do
    [[ "${JDY2_INTERNAL_TOKEN_ENFORCE:-false}" == true || "$list" == *",$s,"* ]] || missing="$missing 服务间口令强制($s)"
  done
  [[ "${JDY2_FORMS_SCOPE_GUARD:-on}" != off ]] || missing="$missing JDY2_FORMS_SCOPE_GUARD=off(Z-018)"
  [[ "${JDY2_AUTH_MEMBER_RECHECK:-true}" != false ]] || missing="$missing JDY2_AUTH_MEMBER_RECHECK=false(Z-016)"
  if [[ -n "$missing" ]]; then
    printf '%s\n' "委托开关要求的审计强制项没开：$missing" >&2
    echo false; return 0
  fi
  echo true
}

# ======================== jdy2-market: MD —— 应用市场部署公共函数（26 / 27 共用；只增不改） ========================
# 两个市场脚本都支持 --dry-run：什么都不写（jdy2.conf、.env、/etc、库、文件），只把「会做什么」列出来。
#   · 口令、.env 键：只报「已有 / 会生成 / 会写入 / 不变」，**绝不打印值**；
#   · 生成的文件（池、站点、cron、runner）：渲染到 $MKT_DRY_DIR 下，和现有文件比，报「新建 / 不变 / 有变化（差几行）」；
#   · 命令（建库、composer、migrate、reload）：只报「会执行：<说明>」。
# 真跑时同一套函数直接落地，保证 dry-run 看到的就是真跑会做的。
MKT_DRY=${MKT_DRY:-0}
MKT_DRY_DIR=""
mkt_dry_init() {   # mkt_dry_init <脚本代号>：dry-run 时建渲染目录（/tmp/jdy2-mkt-dry-<代号>.XXXXXX，600 文件、700 目录）
  (( MKT_DRY )) || return 0
  local base="${MKT_DRY_BASE:-/tmp}"; base=${base%/}
  [[ "$base" == /tmp || "$base" == /tmp/jdy2-* ]] || die "MKT_DRY_BASE 只能是 /tmp 或 /tmp/jdy2-* 下"
  mkdir -p "$base"
  MKT_DRY_DIR=$(umask 077 && mktemp -d "$base/jdy2-mkt-dry-$1.XXXXXX") || die "建 dry-run 临时目录失败"
  log "[dry-run] 不写任何东西；生成的文件渲染到 $MKT_DRY_DIR（只含配置，不含口令值）"
}
mkt_conf_secret() {   # mkt_conf_secret <KEY> [hex 字节数]：jdy2.conf 没有就生成（幂等、不打印）；dry-run 只报
  local k="$1" n="${2:-32}"
  if (( MKT_DRY )); then
    if grep -qE "^$k=.+" "$JDY2_CONF" 2>/dev/null; then log "[dry-run] jdy2.conf：$k 已有"
    else log "[dry-run] jdy2.conf：$k 没有 → 会生成（openssl rand -hex $n）"; printf -v "$k" '%s' "DRY-RUN-PLACEHOLDER-$k"; fi
    return 0
  fi
  ensure_conf_secret "$k" "$n"
}
mkt_conf_default() {   # mkt_conf_default <KEY> <默认值>：jdy2.conf 没有这个键就追加默认值（非密钥）；dry-run 只报
  local k="$1" v="$2"
  if (( MKT_DRY )); then
    if grep -qE "^$k=" "$JDY2_CONF" 2>/dev/null; then log "[dry-run] jdy2.conf：$k 已有（${!k:-空}）"
    else log "[dry-run] jdy2.conf：$k 没有 → 会追加默认值 $v"; printf -v "$k" '%s' "$v"; fi
    return 0
  fi
  ensure_conf_default "$k" "$v"
}
mkt_env() {   # mkt_env <.env 文件> <KEY> <值>：真跑 = set_env；dry-run 只报状态（不打印值）
  local f="$1" k="$2" v="$3" cur line found=0
  if (( ! MKT_DRY )); then set_env "$f" "$k" "$v"; return; fi
  if [[ ! -f "$f" ]]; then log "[dry-run] $f 还没有 → 会从 .env.example 建，再写 $k"; return 0; fi
  cur=""
  while IFS= read -r line || [[ -n "$line" ]]; do
    if [[ "$line" =~ ^#?[[:space:]]*$k= ]]; then cur=${line#*=}; found=1; fi
  done < "$f"
  if (( ! found )); then log "[dry-run] $(basename "$(dirname "$f")")/.env：$k 没有 → 会追加"
  elif [[ "$cur" == "$v" ]]; then :
  else log "[dry-run] $(basename "$(dirname "$f")")/.env：$k 会更新"; fi
}
MKT_PUT_CHANGED=0
# _mkt_put_in <目标文件>：把标准输入原样送到标准输出；目标是 /etc/cron.d/jdy2-* 时先过 cron_filter（多机里滤掉不该在本机跑的任务行，
# 单机原样）。jdy2-multihost: MH-B。
_mkt_put_in() { case "$1" in /etc/cron.d/jdy2-*) cron_filter ;; *) cat ;; esac; }
mkt_put() {   # mkt_put <目标文件> <权限> <属主:属组>：内容从标准输入来。内容没变就不动；dry-run 渲染到临时目录并报差异
  local dst="$1" mode="$2" own="$3" tmp n
  guard_path "$dst"
  MKT_PUT_CHANGED=0
  if (( MKT_DRY )); then
    tmp="$MKT_DRY_DIR/$(printf '%s' "$dst" | tr '/' '_')"
    _mkt_put_in "$dst" > "$tmp"
    if [[ ! -f "$dst" ]]; then log "[dry-run] 会新建 $dst（$mode $own，$(wc -l < "$tmp") 行）"; MKT_PUT_CHANGED=1
    elif cmp -s "$tmp" "$dst"; then log "[dry-run] $dst 不变"
    else n=$(diff "$dst" "$tmp" 2>/dev/null | grep -cE '^[<>]' || true); log "[dry-run] $dst 会更新（差 $n 行，渲染结果 $tmp）"; MKT_PUT_CHANGED=1; fi
    return 0
  fi
  tmp=$(mktemp "$dst.jdy2-mkt.XXXXXX") || return 1
  _mkt_put_in "$dst" > "$tmp" || { rm -f "$tmp"; return 1; }
  if [[ -f "$dst" ]] && cmp -s "$tmp" "$dst"; then
    rm -f "$tmp"; chmod "$mode" "$dst"; chown "$own" "$dst"; return 0
  fi
  chmod "$mode" "$tmp" && chown "$own" "$tmp" && mv -f "$tmp" "$dst" || { rm -f "$tmp"; return 1; }
  MKT_PUT_CHANGED=1
}
mkt_run() {   # mkt_run <说明> <命令...>：dry-run 只报「会执行」
  local d="$1"; shift
  if (( MKT_DRY )); then log "[dry-run] 会执行：$d"; return 0; fi
  "$@"
}

# ======================== jdy2-multihost: MH-A —— 多机拓扑（product/25 阶段 A；只增不改） ========================
# 把各脚本里写死的 127.0.0.1 / localhost 收到这一处。**jdy2.conf 里一个拓扑键都不写 = 单机**：下面所有函数的输出和改造前
# 写死的值逐字相同（db_host → 127.0.0.1；svc_url users 9206 → http://127.0.0.1:9206；jdy2_listen 9213 → 一行 listen 127.0.0.1:9213;
# db_extra_hosts → 空）。多机时每台机器的 jdy2.conf 写自己的角色和各角色机器的内网 IP：
#   JDY2_ROLES            这台机器的角色，逗号分隔：edge 入口 / app 应用 / db 数据库 / worker 任务。没写 = 四个都有（单机）
#   JDY2_BIND_ADDR        这台机器的内网 IPv4。写了以后各服务的 nginx 站点除 127.0.0.1 外再监听它（别的机器才调得到）；
#                         不接受 0.0.0.0。JDY2_ROLES 不是四个都有时必须写
#   JDY2_APP_HOSTS        应用机内网 IP，逗号分隔。第一台是「主应用机」：只能有一份的服务（oss 上传文件）放在它上面
#   JDY2_APP_VIP          别的机器调「应用机上的服务」时用的地址。没写 = 主应用机
#   JDY2_WORKER_HOST      任务机内网 IP
#   JDY2_DB_HOST          数据库机内网 IP（MySQL）。JDY2_MONGO_HOST / JDY2_PG_HOST / JDY2_REDIS_HOST 没写时跟它走
#   JDY2_EDGE_HOST        入口机内网 IP
#   JDY2_SVC_HOST_<NAME>  单独指定某个服务在哪台机器（如 JDY2_SVC_HOST_ZHENYIN=10.0.0.9，帧印单拆一台时用），优先于角色
#   JDY2_DB_CLIENT_HOSTS  MySQL 账号在 localhost / 127.0.0.1 之外放行的来源，逗号分隔（IP，或 10.0.0.% 这样的写法）。
#                         没写 = 应用机 + 任务机 + 本机的内网 IP
# 值的写法和 jdy2.conf 别的键一样：等号两边没有空格、值后面不跟注释。这些键都不是密钥。

# _mh_conf <键>：取 jdy2.conf 里这个键的值（最后一行，去掉空格）；文件里没有时退回同名环境变量；都没有输出空。
_mh_conf() {
  local k="$1" v=""
  if [[ -f "$JDY2_CONF" ]]; then v=$(grep -E "^$k=" "$JDY2_CONF" 2>/dev/null | tail -1 | cut -d= -f2- || true); fi
  [[ -n "$v" ]] || v="${!k:-}"
  printf '%s' "${v// /}"
}

JDY2_ROLES=$(_mh_conf JDY2_ROLES); JDY2_ROLES=${JDY2_ROLES:-edge,app,db,worker}
JDY2_BIND_ADDR=$(_mh_conf JDY2_BIND_ADDR)
JDY2_APP_HOSTS=$(_mh_conf JDY2_APP_HOSTS)
JDY2_APP_VIP=$(_mh_conf JDY2_APP_VIP)
JDY2_WORKER_HOST=$(_mh_conf JDY2_WORKER_HOST)
JDY2_DB_HOST=$(_mh_conf JDY2_DB_HOST)
JDY2_MONGO_HOST=$(_mh_conf JDY2_MONGO_HOST)
JDY2_PG_HOST=$(_mh_conf JDY2_PG_HOST)
JDY2_REDIS_HOST=$(_mh_conf JDY2_REDIS_HOST)
JDY2_EDGE_HOST=$(_mh_conf JDY2_EDGE_HOST)
JDY2_DB_CLIENT_HOSTS=$(_mh_conf JDY2_DB_CLIENT_HOSTS)

# has_role <角色>：这台机器有没有这个角色（edge / app / db / worker）。
has_role() { [[ ",$JDY2_ROLES," == *",$1,"* ]]; }

# is_single_host：四个角色都在这台机器上（= 改造前的单机布局）时返回 0。
is_single_host() { has_role edge && has_role app && has_role db && has_role worker; }

# _mh_ipv4 <值>：是一个 IPv4 地址且不是 0.0.0.0 时返回 0。
_mh_ipv4() { [[ "$1" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ && "$1" != 0.0.0.0 ]]; }

# _mh_check：拓扑键的合法性和「这台机器的角色需要知道哪些别的机器」。lib.sh 被 source 时执行一次；
# 不合格直接退出，免得后面把空地址写进 .env / nginx（命令替换里的失败不会让调用它的那条命令失败）。
_mh_check() {
  local r h
  for r in ${JDY2_ROLES//,/ }; do
    case "$r" in edge|app|db|worker) ;; *) die "jdy2.conf 的 JDY2_ROLES 只能由 edge / app / db / worker 组成（现在有 $r）" ;; esac
  done
  [[ -z "$JDY2_BIND_ADDR" ]] || _mh_ipv4 "$JDY2_BIND_ADDR" || die "jdy2.conf 的 JDY2_BIND_ADDR 要写这台机器的内网 IPv4（不能是 0.0.0.0）"
  for h in ${JDY2_APP_HOSTS//,/ } $JDY2_APP_VIP $JDY2_WORKER_HOST $JDY2_DB_HOST $JDY2_MONGO_HOST $JDY2_PG_HOST $JDY2_REDIS_HOST $JDY2_EDGE_HOST; do
    _mh_ipv4 "$h" || die "jdy2.conf 的拓扑键里有不是 IPv4 的值：$h"
  done
  for h in ${JDY2_DB_CLIENT_HOSTS//,/ }; do
    [[ "$h" =~ ^[0-9]{1,3}(\.([0-9]{1,3}|%)){1,3}$ ]] || die "jdy2.conf 的 JDY2_DB_CLIENT_HOSTS 只能是 IP 或 10.0.0.% 这样的写法（现在有 $h）"
  done
  if is_single_host; then return 0; fi
  [[ -n "$JDY2_BIND_ADDR" ]] || die "多机布局（JDY2_ROLES=$JDY2_ROLES）要在 jdy2.conf 写 JDY2_BIND_ADDR=<这台机器的内网 IP>"
  if { has_role app || has_role worker; } && ! has_role db; then
    [[ -n "$JDY2_DB_HOST" ]] || die "这台机器没有 db 角色：jdy2.conf 要写 JDY2_DB_HOST=<数据库机的内网 IP>"
  fi
  if { has_role edge || has_role worker; } && ! has_role app; then
    [[ -n "$JDY2_APP_HOSTS" ]] || die "这台机器没有 app 角色：jdy2.conf 要写 JDY2_APP_HOSTS=<应用机的内网 IP，逗号分隔>"
  fi
  if has_role app && ! has_role worker; then
    [[ -n "$JDY2_WORKER_HOST" ]] || die "这台机器没有 worker 角色：jdy2.conf 要写 JDY2_WORKER_HOST=<任务机的内网 IP>"
  fi
  return 0
}
_mh_check

# is_app_host / is_worker_host：这台机器是不是「那台」应用机 / 任务机。有角色还不够：JDY2_APP_HOSTS / JDY2_WORKER_HOST 写了的话以它为准
# （帧印单拆出去的那台也带 worker 角色，但 JDY2_WORKER_HOST 指的不是它——它只装 JDY2_SVC_HOST_ZHENYIN 指给它的服务）。单机两个都成立。
is_app_host()    { has_role app    && [[ -z "$JDY2_APP_HOSTS"   || ",$JDY2_APP_HOSTS," == *",$JDY2_BIND_ADDR,"* ]]; }
is_worker_host() { has_role worker && [[ -z "$JDY2_WORKER_HOST" || "$JDY2_WORKER_HOST" == "$JDY2_BIND_ADDR" ]]; }

# 共享盘（product/25 阶段 B）：多台机器都能读写的目录。没写 = 各机用自己的本地盘，这时「带本地文件的服务」只在任务机上对外提供
# （见 svc_role 的 files）；写了 = 这些服务回到每台应用机，文件放共享盘（39-shared-storage.sh 把各服务的 storage/app 挪过去）。
JDY2_SHARED_DIR=$(_mh_conf JDY2_SHARED_DIR)

# svc_role <服务名>：这个服务由哪种角色的机器对外提供。
#   app    每台应用机各一份（不在本地盘上留文件的服务）
#   app1   只在主应用机（oss：上传的文件在它的本地盘上）
#   files  会在本地盘上留文件、又有后台任务要读这些文件的服务（AI 附件、安装包、推广素材、问卷导出、在线文档、日志链、企业官网发布根与服务商素材）：
#          没有共享盘时只在任务机上提供，有共享盘（JDY2_SHARED_DIR）时同 app
#   worker 只在任务机
# 不认识的名字返回 1（svc_host 会报出来）。新增服务时在这里登记。
svc_role() {
  case "$1" in
    gateway|users|company|forms|workflow|rules|print|datafactory|bridge|ops|billing|market|custops) echo app ;;
    ai|weboffice|survey|installer|partner|log|site) echo files ;;
    oss) echo app1 ;;
    docgen|page|crontab|qrstudio|mqtt|hardsys|zhenyin) echo worker ;;
    *) return 1 ;;
  esac
}

# svc_host <服务名>：这台机器该用哪个地址去连这个服务。服务就在本机时一律给 127.0.0.1（各站点始终监听 127.0.0.1）。
# 先看 JDY2_SVC_HOST_<NAME>，没有再按 svc_role 找对应角色的机器。
svc_host() {
  local name="$1" var role h
  var="JDY2_SVC_HOST_$(printf '%s' "$name" | tr 'a-z-' 'A-Z_')"
  h=$(_mh_conf "$var")
  if [[ -z "$h" ]]; then
    role=$(svc_role "$name") || { warn "svc_host：不认识的服务名 $name（在 lib.sh 的 svc_role 里登记）"; return 1; }
    if [[ "$role" == files ]]; then
      if [[ -n "$JDY2_SHARED_DIR" ]]; then role=app; else role=worker; fi
    fi
    case "$role" in
      app)    if is_app_host; then h=127.0.0.1; else h=${JDY2_APP_VIP:-${JDY2_APP_HOSTS%%,*}}; fi ;;
      app1)   h=${JDY2_APP_HOSTS%%,*}; if [[ -z "$h" ]] && has_role app; then h=127.0.0.1; fi ;;
      worker) if is_worker_host; then h=127.0.0.1; else h=$JDY2_WORKER_HOST; fi ;;
    esac
  fi
  if [[ "$h" == "$JDY2_BIND_ADDR" || "$h" == localhost ]]; then h=127.0.0.1; fi
  [[ -n "$h" ]] || { warn "svc_host：不知道 $name 在哪台机器（看 jdy2.conf 的 JDY2_APP_HOSTS / JDY2_WORKER_HOST / $var）"; return 1; }
  _mh_ipv4 "$h" || { warn "svc_host：$var 不是 IPv4"; return 1; }
  printf '%s' "$h"
}

# svc_url <服务名> <端口>：http://<svc_host>:<端口>，不带结尾的斜杠。单机 = http://127.0.0.1:<端口>。
svc_url() {
  local h
  h=$(svc_host "$1") || return 1
  printf 'http://%s:%s' "$h" "$2"
}

# _mh_local_or <地址>：空、localhost、本机内网 IP 都换成 127.0.0.1，别的原样输出。
_mh_local_or() {
  if [[ -z "$1" || "$1" == localhost || "$1" == "$JDY2_BIND_ADDR" ]]; then printf '127.0.0.1'; else printf '%s' "$1"; fi
}

# db_host / mongo_host / pg_host / redis_host：这台机器连 MySQL / MongoDB / PostgreSQL / Redis 用的地址。单机 = 127.0.0.1。
db_host()    { _mh_local_or "$JDY2_DB_HOST"; }
mongo_host() { _mh_local_or "${JDY2_MONGO_HOST:-$JDY2_DB_HOST}"; }
pg_host()    { _mh_local_or "${JDY2_PG_HOST:-$JDY2_DB_HOST}"; }
redis_host() { _mh_local_or "${JDY2_REDIS_HOST:-$JDY2_DB_HOST}"; }

# jdy2_extra_addr：除 127.0.0.1 之外还要监听的本机内网地址；单机（没写 JDY2_BIND_ADDR）输出空。
jdy2_extra_addr() {
  if [[ -n "$JDY2_BIND_ADDR" && "$JDY2_BIND_ADDR" != 127.0.0.1 ]]; then printf '%s' "$JDY2_BIND_ADDR"; fi
}

# jdy2_listen <端口>：nginx 站点里的 listen 行（四个空格缩进，末尾不带换行，放在 heredoc 里原来那一行的位置）。
# 单机 = 「    listen 127.0.0.1:<端口>;」一行，和改造前逐字相同；写了 JDY2_BIND_ADDR 时多一行监听内网地址。绝不出现 0.0.0.0。
jdy2_listen() {
  local port="$1" extra
  printf '    listen 127.0.0.1:%s;' "$port"
  extra=$(jdy2_extra_addr)
  if [[ -n "$extra" ]]; then printf '\n    listen %s:%s;' "$extra" "$port"; fi
}

# db_extra_hosts：MySQL 账号在 localhost / 127.0.0.1 之外还要放行的来源，一行一个；单机输出空。
# 没写 JDY2_DB_CLIENT_HOSTS 时 = 应用机 + 任务机 + 本机的内网 IP（去重）。
db_extra_hosts() {
  local h list="$JDY2_DB_CLIENT_HOSTS" seen=" localhost 127.0.0.1 "
  if [[ -z "$list" ]]; then
    list="$JDY2_APP_HOSTS,$JDY2_WORKER_HOST"
    if ! is_single_host; then list="$list,$JDY2_BIND_ADDR"; fi
  fi
  for h in ${list//,/ }; do
    [[ "$seen" == *" $h "* ]] && continue
    seen+="$h "
    printf '%s\n' "$h"
  done
}

# db_account_hosts：MySQL 账号要建在哪些来源上，一行一个：localhost、127.0.0.1，再加 db_extra_hosts。
# 给原来写成 for h in localhost 127.0.0.1 的循环用；单机时和原来一样。
db_account_hosts() { printf '%s\n' localhost 127.0.0.1; db_extra_hosts; }

# db_grant_extra_hosts <账号> <口令> <SQL 模板>...：给 db_extra_hosts 里的每个来源补建账号并授权。
#   · 口令不为空：先 CREATE USER IF NOT EXISTS / ALTER USER（和各脚本对 localhost 账号的做法一样）；为空 = 账号由别处建，这里只授权
#   · SQL 模板里的 @HOST@ 换成来源，一条模板一句（不带结尾分号），例：'GRANT ALL ON `jdy2_page`.* TO '\''jdy2_page'\''@'\''@HOST@'\'''
#   · SQL 经标准输入交给 mysql_root，口令不上命令行；单机（没有额外来源）什么都不做，返回 0
# 各脚本原来给 localhost / 127.0.0.1 授权的语句一个字没动，这个函数只是在它们后面补多机用的来源。
db_grant_extra_hosts() {
  local user="$1" pass="$2" h t sql=""
  shift 2
  for h in $(db_extra_hosts); do
    if [[ -n "$pass" ]]; then
      sql+="CREATE USER IF NOT EXISTS '$user'@'$h' IDENTIFIED BY '$pass';"$'\n'
      sql+="ALTER USER '$user'@'$h' IDENTIFIED BY '$pass';"$'\n'
    fi
    for t in "$@"; do sql+="${t//@HOST@/$h};"$'\n'; done
  done
  [[ -n "$sql" ]] || return 0
  mysql_root <<<"$sql"
}

# ======================== jdy2-multihost: MH-B —— 按角色安装（product/25 阶段 B；只增不改） ========================
# 做法（细节在 product/release 的多机部署说明里）：
#   · 「放代码的机器」= 应用机和任务机。各服务的安装脚本在每台放代码的机器上都完整跑一遍（代码、.env、依赖、建库迁移都是幂等的），
#     所以每台都有全部 PHP 服务的池和站点；谁真正接请求由 svc_host 决定（别的机器的 .env、nginx 都指向它）。
#   · 只能有一份的东西各自只在一台机器上：
#       定时任务、队列进程      只在任务机（cron_filter 把不该在本机跑的任务行滤掉，cron 文件照写、只剩表头）
#       消息中心 / MQTT、二维码、单据生成、自定义页面、帧印   只在 svc_host 指的那台（脚本开头 need_svc，别的机器直接跳过）
#       前端构建、口令和 APP_KEY 的生成   只在任务机（「主机」，见 is_master；产物和密钥包由 cluster.sh 带给别的机器）
#       写死系统 hardsys        多机里不装
#   · 数据库机只跑 38-db-host.sh（三种库 + Redis）和备份；入口机只跑 nginx（04 的入口站点）和证书。
#   · 安装顺序：数据库机 → 任务机 → 其余应用机 → 入口机（cluster.sh 按这个顺序做）。
# 单机（四个角色都在）时下面的判断全部成立，cron_filter 原样输出：和阶段 A 之前逐字相同。

# _mh_check_b：阶段 B 多出来的一致性检查。把别的机器的 jdy2.conf 原样抄过来、忘了改本机那两行时，在这里拦下。
_mh_check_b() {
  local k v owns=0
  [[ -z "$JDY2_SHARED_DIR" || "$JDY2_SHARED_DIR" =~ ^/[A-Za-z0-9._/-]+$ ]] || die "jdy2.conf 的 JDY2_SHARED_DIR 要写绝对路径（只用字母、数字、. _ - /）"
  if is_single_host; then return 0; fi
  if has_role app && ! is_app_host; then
    die "这台机器有 app 角色，但 JDY2_APP_HOSTS（$JDY2_APP_HOSTS）里没有本机的内网地址 $JDY2_BIND_ADDR：JDY2_ROLES / JDY2_BIND_ADDR 是每台机器各写各的"
  fi
  if has_role worker && ! is_worker_host; then
    # 允许的例外：这台只装单独指过来的服务（JDY2_SVC_HOST_<NAME>=本机）
    if [[ -f "$JDY2_CONF" ]]; then
      while IFS='=' read -r k v; do
        [[ "$k" == JDY2_SVC_HOST_* && "${v// /}" == "$JDY2_BIND_ADDR" ]] && owns=1
      done < <(grep -E '^JDY2_SVC_HOST_[A-Z0-9_]+=' "$JDY2_CONF" 2>/dev/null || true)
    fi
    (( owns )) || die "这台机器有 worker 角色，但 JDY2_WORKER_HOST（$JDY2_WORKER_HOST）不是本机的内网地址 $JDY2_BIND_ADDR，也没有 JDY2_SVC_HOST_<服务>=本机"
  fi
  return 0
}
_mh_check_b

# code_host：这台机器放不放整套应用代码（应用机、任务机放；数据库机、入口机不放）。
# 带 worker 角色但不是 JDY2_WORKER_HOST 的机器是「卫星机」（只装 JDY2_SVC_HOST_<服务> 单独指过来的那个服务，比如单拆出去的帧印），不放整套代码。
code_host() { has_role app || { has_role worker && is_worker_host; }; }

# is_satellite：卫星机（见上）。
is_satellite() { has_role worker && ! is_worker_host && ! has_role app; }

# JDY2_SECRETS_MARK：cluster-secrets.sh import 成功后留的记号。多机里不是主机的机器，装服务之前必须先导入过密钥包。
JDY2_SECRETS_MARK=$JDY2_ROOT/.cluster-secrets-imported

# need_secrets：多机里不是主机的机器上，没导入过密钥包就停下（不然各机会各自生成 APP_KEY 和口令，互相解不开、对不上）。单机、主机直接通过。
# 卫星机不收整包（它只拿指给它的那个服务的几个键，cluster-secrets.sh export-keys），所以没有这个记号：这里放过，
# 缺键时由 ensure_conf_secret 拦下（不是主机的机器上它不生成，只报缺哪个键）。
need_secrets() {
  if is_single_host || is_master || is_satellite; then return 0; fi
  [[ -f "$JDY2_SECRETS_MARK" ]] || die "这台还没导入密钥包：先在任务机上装完，再 cluster-secrets.sh export | ssh 这台 cluster-secrets.sh import（cluster.sh 会按顺序做）"
}

# is_primary_app：主应用机（JDY2_APP_HOSTS 的第一台；单机就是本机）。前端构建、建测试账号这类「做一次就够」的事在它上面做。
is_primary_app() { has_role app && [[ -z "$JDY2_APP_HOSTS" || "${JDY2_APP_HOSTS%%,*}" == "$JDY2_BIND_ADDR" ]]; }

# svc_here <服务名>：这个服务是不是由本机对外提供（svc_host 指回本机）。写死系统 hardsys 只在单机里有。
svc_here() {
  local h
  if [[ "$1" == hardsys ]] && ! is_single_host; then return 1; fi
  h=$(svc_host "$1" 2>/dev/null) || return 1
  [[ "$h" == 127.0.0.1 ]]
}

# need_role <角色>...：这台机器有其中任意一个角色才往下跑；没有就说明一句、正常结束（退出码 0，发布脚本按顺序跑全部脚本时不会中断）。
need_role() {
  local r
  for r in "$@"; do has_role "$r" && return 0; done
  log "跳过 $(basename "$0")：它只在 $(printf '%s ' "$@")角色的机器上跑，这台是 $JDY2_ROLES"
  exit 0
}

# need_code_host：只在放代码的机器（应用机、任务机）上跑；不是主机的还要先导入过密钥包。
need_code_host() {
  if ! code_host; then
    log "跳过 $(basename "$0")：它只在应用机、任务机上跑，这台是 $JDY2_ROLES"
    exit 0
  fi
  need_secrets
}

# need_svc <服务名>：这个服务由本机提供才往下跑，否则说明一句、正常结束。
need_svc() {
  if ! svc_here "$1"; then
    log "跳过 $(basename "$0")：$1 不在这台机器上（这台的角色是 $JDY2_ROLES）"
    exit 0
  fi
  need_secrets
}

# is_master：「主机」= 任务机（单机就是本机；三台布局里是应用 + 任务那台）。它装全套、最先装：
#   · 全集群只该做一次的事在它上面做：前端构建、建测试账号、给企业库补结构；
#   · 口令和各服务的 APP_KEY 由它生成，再由 cluster-secrets.sh 带给别的放代码的机器（各机的 APP_KEY 不一样，加密过的数据就互相解不开）。
is_master() { is_worker_host; }

# need_master：只在主机上跑一次（见 is_master）。
need_master() {
  is_master && return 0
  log "跳过 $(basename "$0")：它全集群只做一次，在任务机上做（这台的角色是 $JDY2_ROLES，内网地址 ${JDY2_BIND_ADDR:-未写}）"
  exit 0
}

# 前端产物（构建一次、各机同一份）：只在主机上构建，别的应用机和入口机由 cluster.sh 把下面这些目录原样拷过去。
# 各机各自构建的话文件名里的哈希可能对不上——页面从这台拿、脚本到那台取，就是 404。新增前端时在这里登记目录。
JDY2_STATIC_DIRS=("$JDY2_FE/dist" "$JDY2_ROOT/survey-service/h5/dist" "$JDY2_ROOT/mobile-h5/dist")

# skip_build_here <说明>：这台不是主机时返回 0（调用方跳过构建那一段），并说明产物从哪来。单机、主机返回 1。
skip_build_here() {
  if is_master; then return 1; fi
  log "跳过$1：只在任务机上构建，这台的产物由 cluster.sh 从任务机拷过来"
  return 0
}

# cache_shared：缓存要不要放到各机共用的 Redis 上。放代码的机器不止一台时必须共用：登录状态作废、限流计数、
# 各种开关的短时缓存都在缓存里，各机一份的话这台作废了那台还认。单机、三台布局（放代码的只有一台）不用，还是文件缓存。
cache_shared() {
  local h n=0 seen=" "
  if is_single_host; then return 1; fi
  for h in ${JDY2_APP_HOSTS//,/ } $JDY2_WORKER_HOST; do
    if [[ "$seen" != *" $h "* ]]; then seen+="$h "; n=$((n+1)); fi
  done
  (( n > 1 ))
}

# cache_env <.env 文件> <服务名>：cache_shared 成立时把这个服务的缓存指到 Redis（在数据库机上，38-db-host.sh 装的），否则什么都不做
# ——所以各脚本原来那行 CACHE_STORE file 不用动，这个函数跟在它后面。每个服务一个前缀，互相看不到对方的键。
# 口令 JDY2_REDIS_PASS 在 jdy2.conf 里（数据库机生成，cluster-secrets.sh 带过来）；dry-run 时只报不写。
cache_env() {
  local f="$1" name="$2"
  cache_shared || return 0
  [[ -n "${JDY2_REDIS_PASS:-}" ]] || die "多台机器共用缓存要 Redis 口令：jdy2.conf 里没有 JDY2_REDIS_PASS（先在数据库机跑 38-db-host.sh，再用 cluster-secrets.sh 带过来）"
  [[ "$name" =~ ^[a-z0-9]+$ ]] || die "cache_env：服务名不合法 $name"
  mkt_env "$f" CACHE_STORE redis
  mkt_env "$f" REDIS_CLIENT phpredis
  mkt_env "$f" REDIS_HOST "$(redis_host)"
  mkt_env "$f" REDIS_PORT "${JDY2_REDIS_PORT:-6379}"
  mkt_env "$f" REDIS_PASSWORD "$JDY2_REDIS_PASS"
  mkt_env "$f" REDIS_PREFIX "jdy2_${name}_"
  mkt_env "$f" CACHE_PREFIX "jdy2_${name}_cache_"
  # 定时任务「上一轮没跑完就不重入」的记号留在本机（文件缓存）：放到共用的 Redis 上的话，两台机器同一分钟各跑各的那种任务
  # （比如每台都要重写的员工映射）会互相挡住。全集群只跑一份的任务只在任务机上，记号在哪都一样。
  mkt_env "$f" SCHEDULE_CACHE_DRIVER file
}

# cron_job_scope <任务名>：这条定时任务该在哪些机器上跑。
#   single        全集群只跑一份 → 任务机（缺省：调度器、队列进程、清理、结算、对账……）
#   svc:<服务名>  清的是「本机这份服务」攒在本地盘上的东西（日志缓冲、审计缓冲）→ 提供这个服务的机器各跑各的；任务机上也跑
#                 （队列进程同样会往本地缓冲里写）
#   host          读的是本机的文件（日志摘要、配置总览）→ 装了这个 cron 文件的机器都跑
# 任务名 = cron 行里 jdy2-cronwrap.sh 后面那个词；没经过 cronwrap 的行取命令里第一个 .sh 的文件名（不带 .sh）。新增任务默认 single。
cron_job_scope() {
  case "$1" in
    ai-log-flush)      echo svc:ai ;;
    survey-log-flush)  echo svc:survey ;;
    page-log-flush)    echo svc:page ;;
    market-backup)     echo svc:installer ;;
    # billing-flush 补交的是 company / forms / oss / datafactory / users 各自攒在本机 storage/app/jdy2-billing-pending.jsonl 里的用量
    billing-flush)     echo svc:forms ;;
    log-flush|gateway-delegation-audit-flush|gateway-referral-spool-flush) echo svc:gateway ;;
    # ops-schedule 只做一件事：重写本机的员工映射文件（run/ops/staff-map.json，本机网关和各服务读它），所以每台放代码的机器各跑各的
    log-tail|log-digest|config-status|config-status-trigger|backup|update|ops-schedule) echo host ;;
    *) echo single ;;
  esac
}

# cron_job_here <任务名>：按 cron_job_scope，这条任务该不该在本机跑。
cron_job_here() {
  local scope
  scope=$(cron_job_scope "$1")
  case "$scope" in
    host)   return 0 ;;
    single) is_worker_host ;;
    svc:*)  svc_here "${scope#svc:}" || is_worker_host ;;
  esac
}

# cron_filter：标准输入是一份 cron 文件的内容，把不该在本机跑的任务行换成一行注释后输出；表头（SHELL / PATH / CRON_TZ）和注释原样。
# 单机时原样输出（不逐行处理，逐字相同）。各脚本写 /etc/cron.d/jdy2-* 时都经过它（mkt_put 对 /etc/cron.d/jdy2-* 自动套用）。
cron_filter() {
  local line job
  if is_single_host; then cat; return 0; fi
  while IFS= read -r line || [[ -n "$line" ]]; do
    if [[ "$line" =~ ^[[:space:]]*[*0-9@] ]]; then
      job=""
      if [[ "$line" =~ jdy2-cronwrap\.sh[[:space:]]+([a-z0-9._-]+) ]]; then job=${BASH_REMATCH[1]}
      elif [[ "$line" =~ /([A-Za-z0-9._-]+)\.sh ]]; then job=${BASH_REMATCH[1]}
      fi
      if ! cron_job_here "$job"; then
        printf '# jdy2-multihost：这条任务不在本机跑（%s，本机角色 %s）\n' "${job:-未命名}" "$JDY2_ROLES"
        continue
      fi
    fi
    printf '%s\n' "$line"
  done
}

# mh_trusted_proxy：这台机器的 nginx / 网关该信哪些上一跳带来的 X-Forwarded-For，逗号分隔。
# jdy2.conf 写了 JDY2_TRUSTED_PROXY 就用它；没写时多机里 = 入口机，任务机再加上应用机（应用机会把任务机上的页面转过来）；单机输出空。
mh_trusted_proxy() {
  local v
  v=$(_mh_conf JDY2_TRUSTED_PROXY)
  if [[ -z "$v" ]] && ! is_single_host && ! has_role edge; then
    v=$JDY2_EDGE_HOST
    if ! is_app_host && [[ -n "$JDY2_APP_HOSTS" ]]; then v="${v:+$v,}$JDY2_APP_HOSTS"; fi
  fi
  printf '%s' "$v"
}
# 多机里没在 jdy2.conf 写 JDY2_TRUSTED_PROXY 时给它上面的默认值；各脚本随后 source jdy2.conf，写了的照旧以文件为准。单机不动这个变量。
if ! is_single_host && [[ -z "${JDY2_TRUSTED_PROXY:-}" ]]; then
  JDY2_TRUSTED_PROXY=$(mh_trusted_proxy)
  [[ -n "$JDY2_TRUSTED_PROXY" ]] || unset JDY2_TRUSTED_PROXY
fi

# 内网证书（多机）：入口机到应用机、应用机到任务机之间走 HTTPS，用的是一张自签的内网证书（04-fpm-nginx.sh 在任务机上生成，
# cluster-secrets.sh 分发：证书给所有机器，私钥只给应用机和任务机）。公网证书和它的私钥只在入口机上。单机不用它。
# 端口默认 443（听在内网地址和 127.0.0.1 上）：各脚本的自检都是 curl --resolve 域名:443:127.0.0.1，这样不用改。
JDY2_INNER_CERT=$JDY2_ROOT/ssl/inner.crt
JDY2_INNER_KEY=$JDY2_ROOT/ssl/inner.key
JDY2_INNER_PORT=$(_mh_conf JDY2_INNER_PORT); JDY2_INNER_PORT=${JDY2_INNER_PORT:-443}
[[ "$JDY2_INNER_PORT" =~ ^[0-9]{2,5}$ ]] || die "jdy2.conf 的 JDY2_INNER_PORT 要是端口号"

# app_hosts：应用机内网地址，一行一个（入口机的 upstream、发布脚本用）。
app_hosts() { local h; for h in ${JDY2_APP_HOSTS//,/ }; do printf '%s\n' "$h"; done; }

# ======================== 内部口令检查（S19 M2，共用包 packages/jdy-internal-guard） ========================
# 12 个服务的入站检查：请求必须来自网关或合法的内部服务。档位 off / log / enforce，默认 log（只记录）。
#   jdy2.conf：JDY2_INTERNAL_GUARD_MODE=log                         全部服务的档位
#              JDY2_INTERNAL_GUARD_MODES=oss:enforce,print:enforce   单独改某几个（优先于上一行）
# 用 41-internal-guard.sh 看状态、看日志、切换。users / company / rules / forms / workflow 是另一套开关（JDY2_INTERNAL_TOKEN_ENFORCE*）。
GUARD_SERVICES=(oss datafactory print ai billing market page site installer survey docgen weboffice)
guard_root() { case "$1" in oss|datafactory|print) printf '%s' "$JDY2_BE/services/$1-service" ;; *) printf '%s' "$JDY2_ROOT/$1-service" ;; esac; }
guard_loaded() { [[ -f "$JDY2_ROOT/packages/jdy-internal-guard/load.php" ]] && grep -q 'jdy-internal-guard/load.php' "$(guard_root "$1")/bootstrap/app.php" 2>/dev/null; }   # 共用包在、服务也接上了
guard_mode() {   # guard_mode <服务>：算出这个服务该是哪一档；写法不对就停
  local all="${JDY2_INTERNAL_GUARD_MODE:-log}" list="${JDY2_INTERNAL_GUARD_MODES:-}" one
  [[ "$all" =~ ^(off|log|enforce)$ ]] || die "JDY2_INTERNAL_GUARD_MODE 只能是 off / log / enforce"
  [[ -z "$list" || "$list" =~ ^[a-z]+:(off|log|enforce)(,[a-z]+:(off|log|enforce))*$ ]] || die "JDY2_INTERNAL_GUARD_MODES 写法不对（例：oss:enforce,print:enforce）"
  local known=" ${GUARD_SERVICES[*]} " IFS=,
  for one in $list; do
    [[ "$known" == *" ${one%%:*} "* ]] || die "JDY2_INTERNAL_GUARD_MODES 里有不认识的服务：${one%%:*}"
    [[ "${one%%:*}" != "$1" ]] || all=${one##*:}
  done
  printf '%s' "$all"
}
# guard_write_env：把档位写进本机已装的各服务 .env；开了配置缓存的重新缓存。幂等，没变化就不动。
guard_write_env() {
  local svc root mode cur since="$JDY2_ROOT/run/internal-guard"
  mkdir -p "$since"
  for svc in "${GUARD_SERVICES[@]}"; do
    root=$(guard_root "$svc"); [[ -f "$root/.env" ]] || continue
    mode=$(guard_mode "$svc") || exit 1
    cur=$(grep -E '^INTERNAL_GUARD_MODE=' "$root/.env" | tail -1 | cut -d= -f2 || true)
    if [[ "$cur" != "$mode" ]]; then
      set_env "$root/.env" INTERNAL_GUARD_MODE "$mode"
      log "内部口令检查：$svc ${cur:-（没写过）} → $mode"
    fi
    # 配置缓存里是旧值 / 还没有这一项：重新缓存
    if [[ -f "$root/bootstrap/cache/config.php" ]] && { [[ "$cur" != "$mode" ]] || ! grep -q "'internal_guard'" "$root/bootstrap/cache/config.php"; }; then
      artisan "$root" config:cache >/dev/null || { warn "$svc config:cache 失败（档位要等下次缓存才生效）"; continue; }
      fix_runtime_perms "$root"
    fi
    # 从哪天开始有记录：41-internal-guard.sh ready 用它算「只记录」够不够天数
    if [[ "$mode" == off ]] || ! guard_loaded "$svc"; then rm -f "$since/$svc.since"; elif [[ ! -f "$since/$svc.since" ]]; then date '+%F %T' > "$since/$svc.since"; fi
  done
}
