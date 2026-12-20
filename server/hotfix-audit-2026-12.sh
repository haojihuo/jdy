#!/usr/bin/env bash
# 2026-12 审计 · 手工上线脚本（配置类问题的止血）。由人在服务器上分步执行；仓库里的任何脚本都不会调用它。
#
# 为什么单独有这个脚本：
#   服务器上的 /opt/jdy2/bin 是旧版脚本、jdy2.conf 缺很多键，这时重跑 03 / 04 / 12 / 14 / 21 会把站点弄下线或者把口令换掉。
#   所以最急的几件事（上传目录能执行 PHP、调试模式、固定验证码、公网直通、root 的 cron 脚本放在全员可写目录……）
#   用这个脚本直接改线上现有的配置文件，不依赖任何代码部署，也不依赖服务器上的 lib.sh（本脚本自带需要的函数）。
#   它不 source lib.sh、不调用任何编号脚本。
#
# 用法（默认只打印要做什么，不动手）：
#   bash hotfix-audit-2026-12.sh --list                  列出全部步骤
#   bash hotfix-audit-2026-12.sh --step 3                预演第 3 步（只打印）
#   bash hotfix-audit-2026-12.sh --step 3 --apply        真正执行第 3 步
#   bash hotfix-audit-2026-12.sh --step 2,3,4 --apply    连续执行几步（任何一步失败就停）
#   bash hotfix-audit-2026-12.sh --group A               预演一组（A = 1~6 紧急止血；B = 7~8；C = 9~10）
#   bash hotfix-audit-2026-12.sh --rollback 3 --apply    把第 3 步改过的东西还原
#   --dry-run   明确只预演（和不带 --apply 一样）       --yes   第 6 步（含它的回滚）不再停下来问
#   --force     回滚第 3 / 8 / 10 步时，即使文件在执行之后又被改过也覆盖（当前文件会先另存）
#
# 约定：
#   · 每一步都可以重复执行，已经做过的部分会跳过。
#   · 每一步动手之前先留底，放在 /opt/jdy2/backup/hotfix-audit-2026-12/<步骤号>/。--rollback 用的就是这些：
#       改 .env / jdy2.conf 的步骤（4、5、6、7）按「键」留底和回滚：只把本脚本改过的那几个键改回原值，文件里别的内容不动。
#         回滚时某个键的当前值已经不是本脚本写的那个（说明之后有人或别的脚本改过），这个键就跳过并报出来，不覆盖。
#         所以补过 jdy2.conf、上过代码之后再回滚这几步也是安全的——但回滚第 6 步等于恢复固定验证码，脚本会再问一次。
#       改整个文件的步骤（3 nginx、8 MQTT、10 参数文件）按文件留底。回滚前先比对：文件在本脚本执行之后又被改过
#         （比如用新版 04 重新生成过站点）就拒绝覆盖，要人确认后加 --force；覆盖前会把当前文件另存一份。
#       权限类改动（2）记的是原来的属主和权限清单。
#   · 日志在 /opt/jdy2/backup/hotfix-audit-2026-12/hotfix.log。任何口令、密钥的值都不打印、不进日志。
#   · 只改 /opt/jdy2 下的文件和 /etc 下 jdy2- 开头的配置；nginx 只 reload（先 nginx -t，不过就自动还原）；不重启任何服务、不动库里的数据。
#
# 步骤一览（详细说明见各步骤函数前的注释，--list 也会打印）：
#   A 组 · 紧急止血，不依赖任何代码部署
#     1 预检（只读）            2 权限（bin / run / 代码目录 / 备份 / .env）
#     3 nginx 止血              4 上游各服务关调试
#     5 两个密钥换成随机值      6 清掉固定短信验证码（会让没配短信通道的站点暂时不能注册 / 找回密码）
#   B 组 · 开关与站内信
#     7 三个开关                8 删掉 MQTT 订阅账号
#   C 组 · 有前提条件
#     9 恢复消息中心的 ACL（前提：消息中心的鉴权补丁已经部署）
#     10 MySQL / php-fpm 参数（只写文件，要等维护窗口重启或 reload 才生效）
#
# 不在本脚本里（只能由人做，见 audit/上线手册.md）：系统补丁升级、防火墙、MongoDB 开认证、改平台超管口令、
#   云厂商和第三方平台那边的密钥轮换、MQTT 发布账号口令轮换（第 8 步只给出操作提示）。
#
# 在整个上线里的位置（完整顺序见 audit/上线手册.md）：
#   A 组（1~6）最先做，当天就可以做，不用等任何代码部署，也不用先补齐 jdy2.conf。
#   B 组（7~8）随后做。第 7 步的三个值，之后重跑新版 08 / 10 / 12 时会按 jdy2.conf 再写一遍（默认值相同）。
#   第 9 步等消息中心补丁（新版 14-crontab.sh + crontab-patches/）部署之后；第 10 步随时可做，生效要等维护窗口。
#   之后用新版 04 重新生成 nginx 站点时，第 3 步写的 4 个片段文件会被原样重写（同一段代码生成），站点文件换成新模板。
#   用新版 03 重写 .env 时，第 4~6 步改的值保持不变（03 写的是同样的值，两个密钥取 jdy2.conf 里第 5 步生成的）。
#
# 「上线后会改变的行为」汇总在 audit/上线手册.md 第 7 节；本脚本每一步前面的注释也写了这一步会改变什么。
set -euo pipefail
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

JDY2_ROOT=/opt/jdy2
CONF=$JDY2_ROOT/jdy2.conf
BE=$JDY2_ROOT/newcube
FE=$JDY2_ROOT/vueweb
BK_ROOT=$JDY2_ROOT/backup/hotfix-audit-2026-12
LOGF=$BK_ROOT/hotfix.log
NGX=/etc/nginx/conf.d
FRONT_PORT=5174
GW_PORT=8081
OWN_SERVICES=(ai-service weboffice-service survey-service bridge-service docgen-service)
CODE_DIRS=("$BE" "$FE" "$JDY2_ROOT/overlay" "${OWN_SERVICES[@]/#/$JDY2_ROOT/}")

APPLY=0; YES=0; FORCE=0; MODE=""; STEPS=(); ROLLBACK=""
usage() { sed -n '2,47p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; }
while (( $# )); do
  case "$1" in
    --list)      MODE=list ;;
    --step)      MODE=step; shift; IFS=', ' read -r -a _s <<<"${1:-}"; STEPS+=("${_s[@]}") ;;
    --group)     MODE=step; shift
                 case "${1:-}" in A|a) STEPS+=(1 2 3 4 5 6) ;; B|b) STEPS+=(7 8) ;; C|c) STEPS+=(9 10) ;; *) echo "--group 只能是 A、B、C" >&2; exit 2 ;; esac ;;
    --rollback)  MODE=rollback; shift; ROLLBACK="${1:-}" ;;
    --apply)     APPLY=1 ;;
    --dry-run)   APPLY=0 ;;
    --yes)       YES=1 ;;
    --force)     FORCE=1 ;;
    -h|--help)   usage; exit 0 ;;
    *) echo "不认识的参数：$1（--help 看用法）" >&2; exit 2 ;;
  esac
  shift
done
[[ -n "$MODE" ]] || { usage; exit 0; }

# ---- 公共函数 -------------------------------------------------------------------------------------
_log() {   # 屏幕 + 日志文件（预演时不写日志文件）
  printf '%s\n' "$*"
  if (( APPLY )) && [[ -d "$BK_ROOT" ]]; then printf '[%s] %s\n' "$(date '+%F %T')" "$*" >> "$LOGF"; fi
}
say()  { _log "[hotfix] $*"; }
warn() { _log "[hotfix] 注意：$*" >&2; }
die()  { _log "[hotfix] 失败：$*" >&2; exit 1; }
plan() { _log "   [将执行] $*"; }                     # 预演时用：说明要做什么
doing(){ _log "   [执行] $*"; }
skip() { _log "   [跳过] $*"; }
# act <说明> <命令…>：预演时只打印说明；--apply 时打印并执行
act()  { local d="$1"; shift; if (( APPLY )); then doing "$d"; "$@"; else plan "$d"; fi; }

need_root() { [[ "$(id -u)" == 0 ]] || die "要 root"; }
only_under() {   # 红线：只允许写这些位置
  case "$1" in
    /opt/jdy2|/opt/jdy2/*|/etc/nginx/conf.d/jdy2-*|/etc/php-fpm.d/jdy2-*|/etc/php/*/fpm/pool.d/jdy2-*|/etc/mysql/mysql.conf.d/jdy2-*|/etc/my.cnf.d/jdy2-*) ;;
    *) die "红线：拒绝写入 $1" ;;
  esac
}
bk_dir() { local d="$BK_ROOT/$1"; if (( APPLY )); then install -d -m 700 "$BK_ROOT" "$d"; fi; printf '%s' "$d"; }

# backup_file <步骤> <文件>：把文件存到 <备份目录>/<步骤>/files/<原路径>，并在清单里记一行。
# 只在第一次存（清单里已经有这个路径就不动），所以备份里永远是上线之前的内容。文件原先不存在也记下来，回滚时删除。
backup_file() {
  local step="$1" f="$2" d man
  only_under "$f"
  (( APPLY )) || return 0
  d=$(bk_dir "$step"); man="$d/manifest"
  touch "$man"; chmod 600 "$man"
  # 清单每行：类型 权限 属主 路径。路径已经在清单里就不再存（保住第一次的备份）
  if awk -v f="$f" '{p = $0; sub(/^[^ ]+ [^ ]+ [^ ]+ /, "", p); if (p == f) found = 1} END {exit !found}' "$man"; then return 0; fi
  if [[ -e "$f" ]]; then
    install -d -m 700 "$d/files$(dirname "$f")"
    cp -a "$f" "$d/files$f"
    # 属主和权限另记一份：还原时以这里记的为准，不依赖备份副本自己的权限（备份目录会被收紧）
    printf 'file %s %s\n' "$(stat -c '%a %u:%g' "$f")" "$f" >> "$man"
  else
    printf 'absent - - %s\n' "$f" >> "$man"
  fi
}
# mark_after <步骤>：一步做完后，把清单里每个文件此刻的指纹记下来。回滚时用它判断「文件在这之后有没有再被改过」。
file_sum() { if [[ -e "$1" ]]; then sha256sum "$1" | cut -d' ' -f1; else echo absent; fi; }
mark_after() {
  local step="$1" d="$BK_ROOT/$1" kind m og f
  (( APPLY )) || return 0
  [[ -f "$d/manifest" ]] || return 0
  : > "$d/after"; chmod 600 "$d/after"
  while read -r kind m og f; do
    [[ -n "$f" ]] || continue
    printf '%s %s\n' "$(file_sum "$f")" "$f" >> "$d/after"
  done < "$d/manifest"
}
# restore_files <步骤>：按清单把文件放回去（原先不存在的删掉）。
# 先全部比对一遍：有文件在本脚本执行之后又被改过，就整步拒绝（除非 --force），不做「改一半」的回滚。
# 真正覆盖之前把当前文件另存到 <备份目录>/<步骤>/before-rollback-<时间>/。
restore_files() {
  local step="$1" d="$BK_ROOT/$1" kind m og f want cur changed=() keep
  [[ -f "$d/manifest" ]] || { say "第 $step 步没有文件备份清单（没执行过，或者这一步不改整个文件）"; return 0; }
  while read -r kind m og f; do
    [[ -n "$f" ]] || continue
    only_under "$f"
    cur=$(file_sum "$f")
    case "$kind" in
      file)   [[ "$cur" != absent && "$cur" == "$(file_sum "$d/files$f")" ]] && continue ;;   # 已经和备份一样，不用动
      absent) [[ "$cur" == absent ]] && continue ;;
    esac
    want=$(awk -v f="$f" '{p = $0; sub(/^[^ ]+ /, "", p); if (p == f) print $1}' "$d/after" 2>/dev/null | tail -1)
    [[ -n "$want" && "$cur" == "$want" ]] || changed+=("$f")
  done < "$d/manifest"
  if (( ${#changed[@]} )); then
    warn "这些文件在第 $step 步执行之后又被改过（或者没有执行后的记录）："
    for f in "${changed[@]}"; do _log "      $f"; done
    if (( ! FORCE )); then
      die "为了不抹掉后来的改动，回滚没有执行。确认要用执行前的版本覆盖它们，再加 --force（当前文件会先另存一份）"
    fi
    warn "--force：照样覆盖"
  fi
  keep="$d/before-rollback-$(date +%Y%m%d-%H%M%S)"
  while read -r kind m og f; do
    [[ -n "$f" ]] || continue
    cur=$(file_sum "$f")
    case "$kind" in
      file)
        [[ "$cur" != absent && "$cur" == "$(file_sum "$d/files$f")" ]] && continue
        if (( APPLY )) && [[ -e "$f" ]]; then install -d -m 700 "$keep$(dirname "$f")"; cp -a "$f" "$keep$f"; fi
        act "还原 $f（$og $m）" bash -c 'cp -f "$1" "$2" && chown "$3" "$2" && chmod "$4" "$2"' _ "$d/files$f" "$f" "$og" "$m" ;;
      absent)
        [[ "$cur" == absent ]] && continue
        if (( APPLY )); then install -d -m 700 "$keep$(dirname "$f")"; cp -a "$f" "$keep$f"; fi
        act "删除本脚本新建的 $f" rm -f "$f" ;;
    esac
  done < "$d/manifest"
  if (( APPLY )) && [[ -d "$keep" ]]; then say "覆盖前的文件另存在 $keep"; fi
}

# set_env <文件> <键> <值>：值只经 bash 内建写入（不进任何进程的参数），按字面写；保留原文件的属主和权限。
set_env() {
  local f="$1" k="$2" v="$3" tmp line
  only_under "$f"
  if grep -qE "^#?[[:space:]]*$k=" "$f"; then
    tmp=$(mktemp "$f.XXXXXX")
    chmod --reference="$f" "$tmp"; chown --reference="$f" "$tmp"
    while IFS= read -r line || [[ -n "$line" ]]; do
      if [[ "$line" =~ ^#?[[:space:]]*$k= ]]; then printf '%s=%s\n' "$k" "$v"; else printf '%s\n' "$line"; fi
    done < "$f" > "$tmp"
    mv -f "$tmp" "$f"
  else
    [[ -z "$(tail -c1 "$f")" ]] || printf '\n' >> "$f"
    printf '%s=%s\n' "$k" "$v" >> "$f"
  fi
}
env_get() { grep -E "^$2=" "$1" 2>/dev/null | tail -1 | cut -d= -f2- || true; }     # 只用于判断，不要把结果打印出来
env_is() { [[ "$(env_get "$1" "$2")" == "$3" ]]; }
env_del() {   # env_del <文件> <键>：删掉这个键的行（回滚「原先没有这个键」时用）
  local f="$1" k="$2" tmp line
  only_under "$f"
  tmp=$(mktemp "$f.XXXXXX")
  chmod --reference="$f" "$tmp"; chown --reference="$f" "$tmp"
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^$k= ]] || printf '%s\n' "$line"
  done < "$f" > "$tmp"
  mv -f "$tmp" "$f"
}
val_sum() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }
# key_record <步骤> <文件> <键> <新值>：改一个键之前留底。每个（文件，键）一个记录文件，放在 <备份目录>/<步骤>/keys/，600：
#   第 1 行 文件；第 2 行 键；第 3 行 原先有没有（present / absent）；第 4 行 本脚本写进去的新值的指纹；第 5 行起 原值。
# 原值只存第一次（重跑不覆盖）；新值指纹每次更新。原值可能是口令，所以只落在这个只有 root 能读的目录里，不进日志。
key_record() {
  local step="$1" f="$2" k="$3" new="$4" d rec old state
  (( APPLY )) || return 0
  d=$(bk_dir "$step"); install -d -m 700 "$d/keys"
  rec="$d/keys/$(printf '%s\n%s' "$f" "$k" | sha256sum | cut -c1-24)"
  if [[ -f "$rec" ]]; then
    state=$(sed -n 3p "$rec"); old=$(tail -n +5 "$rec")
  else
    if grep -qE "^$k=" "$f"; then state=present; old=$(env_get "$f" "$k"); else state=absent; old=""; fi
  fi
  ( umask 077; printf '%s\n%s\n%s\n%s\n%s\n' "$f" "$k" "$state" "$(val_sum "$new")" "$old" > "$rec" )
}
# restore_keys <步骤>：把这一步改过的键逐个改回去。当前值不是本脚本写的那个值的键跳过并报出来。
restore_keys() {
  local step="$1" d="$BK_ROOT/$1/keys" rec f k state want old cur n=0 skipped=0
  [[ -d "$d" ]] || { say "第 $step 步没有按键的留底（没执行过，或者这一步不改配置键）"; return 0; }
  for rec in "$d"/*; do
    [[ -f "$rec" ]] || continue
    f=$(sed -n 1p "$rec"); k=$(sed -n 2p "$rec"); state=$(sed -n 3p "$rec"); want=$(sed -n 4p "$rec"); old=$(tail -n +5 "$rec")
    only_under "$f"
    [[ -f "$f" ]] || { warn "$f 不在了，跳过 $k"; continue; }
    cur=$(env_get "$f" "$k")
    if [[ "$state" == present && "$cur" == "$old" ]] && grep -qE "^$k=" "$f"; then continue; fi          # 已经是原值
    if [[ "$state" == absent ]] && ! grep -qE "^$k=" "$f"; then continue; fi                              # 已经没有这个键
    if [[ "$(val_sum "$cur")" != "$want" ]]; then
      warn "$f 的 $k 在本脚本执行之后又被改过，不动它（要改回去请手工处理）"; skipped=$((skipped+1)); continue
    fi
    if [[ "$state" == present ]]; then
      if (( APPLY )); then doing "$f：$k 改回原值"; set_env "$f" "$k" "$old"; else plan "$f：$k 改回原值"; fi
    else
      if (( APPLY )); then doing "$f：删掉本脚本加的 $k"; env_del "$f" "$k"; else plan "$f：删掉本脚本加的 $k"; fi
    fi
    n=$((n+1))
  done
  say "按键回滚：$n 个键$( (( APPLY )) && echo 已改回 || echo 将改回 )，$skipped 个因为之后被改过而跳过"
}
# env_ensure <步骤> <文件> <键> <期望值> <显示用的值>：不是期望值就改（先按键留底）。显示用的值传 '***' 表示这是密钥
env_ensure() {
  local step="$1" f="$2" k="$3" v="$4" show="${5:-$4}"
  [[ -f "$f" ]] || { skip "$f 不存在"; return 0; }
  if env_is "$f" "$k" "$v" && grep -qE "^$k=" "$f"; then skip "$f 的 $k 已经是 $show"; return 0; fi
  if (( APPLY )); then key_record "$step" "$f" "$k" "$v"; doing "$f：$k → $show"; set_env "$f" "$k" "$v"; else plan "$f：$k → $show"; fi
}
conf_get() { [[ -f "$CONF" ]] && env_get "$CONF" "$1" || true; }
# conf_secret <步骤> <键> [字节数]：jdy2.conf 里没有就随机生成一个追加进去（先备份 jdy2.conf）。值通过全局变量 SECRET 返回，不打印。
SECRET=""
conf_secret() {
  local step="$1" k="$2" n="${3:-24}"
  SECRET=$(conf_get "$k")
  if [[ -n "$SECRET" ]]; then skip "jdy2.conf 里已有 $k，沿用"; return 0; fi
  if (( APPLY )); then
    SECRET=$(openssl rand -hex "$n")
    key_record "$step" "$CONF" "$k" "$SECRET"      # 只记这一个键；回滚不会碰 jdy2.conf 里后来补的其它键
    [[ -z "$(tail -c1 "$CONF")" ]] || printf '\n' >> "$CONF"
    printf '%s=%s\n' "$k" "$SECRET" >> "$CONF"; chmod 600 "$CONF"
    doing "jdy2.conf：生成 $k（随机值，不显示）"
  else
    plan "jdy2.conf：生成 $k（随机值）"; SECRET="(预演)"
  fi
}
http_code() { curl -s -o /dev/null -m "${2:-10}" -w '%{http_code}' "$1" 2>/dev/null || true; }
run_group() {   # php-fpm 的运行组：从网关池的配置里读，读不到用 nginx
  local g; g=$(grep -hE '^group[[:space:]]*=' /etc/php-fpm.d/jdy2-gateway.conf /etc/php/*/fpm/pool.d/jdy2-gateway.conf 2>/dev/null | head -1 | sed 's/.*=[[:space:]]*//' || true)
  printf '%s' "${g:-nginx}"
}
laravel_env_files() {   # 上游网关 + 各微服务里实际存在的 .env
  local f
  for f in "$BE/backend/.env" "$BE"/services/*/.env; do [[ -f "$f" ]] && printf '%s\n' "$f"; done
  return 0
}
drop_config_cache() {   # <步骤> <应用目录>：有 config 缓存时 .env 的改动不生效，把缓存文件挪进备份（Laravel 没有缓存就每次读 .env）
  local step="$1" root="$2" c="$2/bootstrap/cache/config.php"
  [[ -f "$c" ]] || return 0
  if (( APPLY )); then backup_file "$step" "$c"; doing "删除 config 缓存 $c（否则 .env 的改动不生效）"; rm -f "$c"; else plan "删除 config 缓存 $c"; fi
}

# >>> JDY2-SEC-SNIPPETS BEGIN ------------------------------------------------------------------------
# nginx 安全片段（2026-12 审计）。这一段在 04-fpm-nginx.sh 和 hotfix-audit-2026-12.sh 里逐字相同：
# 04 重新生成站点时写这几个文件，手工上线脚本（第 3 步）写的也是这几个文件，所以先跑哪个结果都一样。
# 改这一段必须两个文件一起改；验收时用 diff 比对两边的这一段，再比对两边生成的文件。
# 只用 bash 内建和 cat，不依赖 lib.sh（上线脚本要能在脚本没同步的服务器上单独跑）。
#
# 生成 4 个文件（目录 JDY2_NGX_DIR，默认 /etc/nginx/conf.d）：
#   jdy2-00-security.conf  http 级：隐藏版本号、公网禁止访问的路径表（$jdy2_deny）、限速 / 限连接的分区
#   jdy2-sec-headers.inc   安全响应头。每个自己写了 add_header 的 location 都要再 include 一次
#                          （nginx 的规矩：location 里只要有一条 add_header，上一级的就全部不继承）
#   jdy2-sec-front.inc     公网站点（5174、域名 443）server 级：响应头 + 禁止访问 + 限速 + gzip
#   jdy2-sec-php.inc       各 Laravel 站点 server 级：/storage/ 只当静态文件出、index.php 以外的 .php 一律 404
# 可调的项都读 jdy2.conf（见 jdy2.conf.example「nginx 安全」一节），不设就用下面的默认值。
: "${JDY2_NGX_DIR:=/etc/nginx/conf.d}"
JDY2_SEC_FILES=(jdy2-00-security.conf jdy2-sec-headers.inc jdy2-sec-front.inc jdy2-sec-php.inc)

# 允许把本站放进 iframe 的外站（空格分隔的 origin）。
# 身份桥的对接约定里，普惠智巡的控台会把落地页和之后的津点云页面放进它的 iframe，所以装了身份桥时默认放行对方；
# jdy2.conf 写 JDY2_FRAME_ANCESTORS=none 表示谁都不许嵌（只允许同源）。
jdy2_sec_frame_ancestors() {
  local v="${JDY2_FRAME_ANCESTORS:-}" o
  if [[ "$v" == none ]]; then return 0; fi
  if [[ -z "$v" && -f "${JDY2_ROOT:-/opt/jdy2}/bridge-service/artisan" ]]; then
    # 和 bridge-service/config/bridge.php 的 frame_ancestors 默认值保持一致：约定里的两个控台域名 + 对方落地页的 origin
    v="https://snap1.diandianjfb.cn https://snap.jdyclouds.com"
    o="${JDY2_BRIDGE_PEER_LANDING:-}"
    if [[ "$o" =~ ^(https?://[A-Za-z0-9.-]+(:[0-9]+)?)(/|$) ]]; then
      o="${BASH_REMATCH[1]}"
      [[ " $v " == *" $o "* ]] || v="$v $o"
    fi
  fi
  [[ -z "$v" || "$v" =~ ^[A-Za-z0-9:/.*\ -]+$ ]] || { printf '[jdy2] JDY2_FRAME_ANCESTORS 里有不认识的字符：%s\n' "$v" >&2; return 1; }
  printf '%s' "$v"
}

jdy2_sec_render() {
  local d="$JDY2_NGX_DIR" k v fa csp
  local rl="${JDY2_RATE_LIMIT:-on}"
  # 登录这一档的缺省值和网关里的限流（按来源地址每分钟 120 次）对齐：两层口径不一样时实际生效的是更严的那层，
  # 原先这里是 30 次 / 分，同一个出口地址的办公室十几个人早上一起登录，后面的人就被挡了。
  local r_auth="${JDY2_RL_AUTH:-120r/m}" r_sms="${JDY2_RL_SMS:-10r/m}" r_api="${JDY2_RL_API:-100r/s}"
  local hsts="${JDY2_HSTS_MAX_AGE:-15552000}" per_ip="${JDY2_STREAM_PER_IP:-20}"
  # 先全部验一遍再动文件：这些值会原样进 nginx 配置
  for k in r_auth r_sms r_api; do
    v="${!k}"; [[ "$v" =~ ^[0-9]+r/[sm]$ ]] || { printf '[jdy2] 限速写法不对（要像 30r/m、100r/s）：%s\n' "$v" >&2; return 1; }
  done
  [[ "$rl" == on || "$rl" == off ]] || { printf '[jdy2] JDY2_RATE_LIMIT 只能是 on 或 off\n' >&2; return 1; }
  [[ "$hsts" =~ ^[0-9]+$ ]] || { printf '[jdy2] JDY2_HSTS_MAX_AGE 要是秒数\n' >&2; return 1; }
  [[ "$per_ip" =~ ^[0-9]+$ ]] || { printf '[jdy2] JDY2_STREAM_PER_IP 要是整数\n' >&2; return 1; }
  fa=$(jdy2_sec_frame_ancestors) || return 1
  # CSP 先只报告不拦截（浏览器控制台能看到违规项），观察一段时间再决定要不要转成强制。
  # 白名单：微信扫码登录（res.wx.qq.com / open.weixin.qq.com）、高德地图（*.amap.com）、WPS 在线文档的 iframe。
  csp="${JDY2_CSP_REPORT_ONLY:-default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' blob: https://res.wx.qq.com https://*.amap.com; style-src 'self' 'unsafe-inline' https://*.amap.com; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self' ws: wss: https://*.amap.com; frame-src 'self' blob: https://open.weixin.qq.com https://*.wps.cn https://*.wpsgo.com https://*.kdocs.cn; worker-src 'self' blob:; object-src 'none'; base-uri 'self'}"
  [[ "$csp" != *'"'* && "$csp" != *'$'* && "$csp" != *$'\n'* ]] || { printf '[jdy2] JDY2_CSP_REPORT_ONLY 里不能有双引号、$ 或换行\n' >&2; return 1; }

  # ---- 1. http 级 ----
  cat > "$d/jdy2-00-security.conf" <<EOF
# jdy2 安全公共配置（http 级）。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。
server_tokens off;

# 公网入口一律不放行的路径。只在公网站点生效（jdy2-sec-front.inc 里判断），本机直连各服务端口不受影响。
# \$uri 是 nginx 解码、归并 ../ 和重复斜杠之后的路径，用编码绕不过去。
map \$uri \$jdy2_deny {
    default 0;
    # 上传目录里的脚本：第一道，在入口就挡掉（第二道在各 PHP 站点的 jdy2-sec-php.inc）
    "~*^/storage/.*\\.(php[0-9]?|phtml|phar|pht|inc)(/|\$)" 1;
    # 在线文档：/wps/ 不经网关直通 weboffice-service，那边只认请求头里的企业 / 用户编号。
    # 公网只放行 WPS 回调（另有签名校验）、带签名的文件直链、健康检查；业务接口必须走 /api/v1/weboffice/（网关鉴权）。
    "~^/wps/(?!v3/3rd/|files/[^/]+/content\$|health\$)" 1;
    # 身份桥的管理 / 内部接口只给本机调
    "~^/bridge-api/(admin|internal)(/|\$)" 1;
    # 消息中心：任务清单是免登录的；oss.js 里有上游写死的云存储密钥
    "~*^/crontab/.*getcrontablist" 1;
    "~*^/crontab/static/js/oss\\.js" 1;
    "~*^/crontab/(apidoc\\.html|index\\.php)?\$" 1;
    # 消息中心上游自带的「协议网关」两组接口：能按请求内容向任意主机端口发原始数据，口令是上游仓库里提交的默认值，
    # 配置接口不验登录。本平台的前端不用它们，公网一律不放行（14-crontab.sh 另把这个功能本身关掉）。
    "~*^/crontab/.*protocol(api|storage)" 1;
    # 二维码服务的运维端点和说明文档
    "~^/qr/actuator(/|\$)" 1;
    "~*^/qrstudio/.*\\.md\$" 1;
    # S13-1：分号、反斜杠、控制字符。二维码服务（Java）会把分号后面的半截当参数丢掉，它看到的路径和上面这些规则看到的不一样；
    # 本平台的地址里都用不到（上传文件名可能带分号，/storage/ 不拦）。
    "~[\x00-\x1f\x5c\x7f]" 1;
    "~^/(?!storage/).*;" 1;
    # 消息中心的框架会把路径里所有的 /web 删掉再认接口名：x/web 夹在接口名中间就能躲开上面按名字拦的规则
    "~^/crontab/(?!upload/|static/).+/web" 1;
}

# 限速按来源地址分桶。键为空的请求不计数，所以用 map 只挑出要限的路径，站点里一行 limit_req 就够，不用为它们另开 location。
# 注意：前面有 CDN / 入口机而又没配 JDY2_TRUSTED_PROXY 时，所有人的来源地址都是那台机器，限速会变成全站共用一个桶。
# 登录、发短信这两档只数 POST：扫码登录时页面会不停地 GET 状态，不该算进去。
map "\$request_method:\$uri" \$jdy2_rl_auth_key {
    default "";
    "~^POST:/api/v1/auth/(login|companies|prelogin-session|register|reset-password|create-enterprise|wechat/)" \$binary_remote_addr;
}
map "\$request_method:\$uri" \$jdy2_rl_sms_key {
    default "";
    "~^POST:/api/v1/auth/sms/" \$binary_remote_addr;
}
map \$uri \$jdy2_rl_api_key {
    default "";
    "~^/(api|crontab|wps|bridge-api|qr)/" \$binary_remote_addr;
}
# 长连接（AI 工作台的流式输出、站内信 WebSocket）按来源地址限同时在线的条数
map \$uri \$jdy2_lc_stream_key {
    default "";
    "~^/(api/v1/ai-generator/|mqtt\$|crontab-mqtt\$)" \$binary_remote_addr;
}
limit_req_zone  \$jdy2_rl_auth_key   zone=jdy2_auth:10m   rate=$r_auth;
limit_req_zone  \$jdy2_rl_sms_key    zone=jdy2_sms:10m    rate=$r_sms;
limit_req_zone  \$jdy2_rl_api_key    zone=jdy2_api:20m    rate=$r_api;
limit_conn_zone \$jdy2_lc_stream_key zone=jdy2_stream:10m;
limit_req_status 429;
limit_conn_status 429;
EOF

  # ---- 2. 安全响应头 ----
  {
    echo "# jdy2 安全响应头。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。"
    echo "# HSTS 只在 HTTPS 下起作用，5174 明文入口带上它浏览器会忽略，所以两个入口共用这一份。"
    echo "add_header Strict-Transport-Security \"max-age=$hsts\" always;"
    echo "add_header X-Content-Type-Options \"nosniff\" always;"
    echo "add_header Referrer-Policy \"strict-origin-when-cross-origin\" always;"
    if [[ -n "$fa" ]]; then
      echo "# 允许嵌入本站的外站来自 jdy2.conf 的 JDY2_FRAME_ANCESTORS（没写而装了身份桥时用对接约定里的默认值）"
      echo "add_header Content-Security-Policy \"frame-ancestors 'self' $fa\" always;"
    else
      echo "add_header X-Frame-Options \"SAMEORIGIN\" always;"
    fi
    echo "add_header Content-Security-Policy-Report-Only \"$csp\" always;"
  } > "$d/jdy2-sec-headers.inc"

  # ---- 3. 公网站点 server 级 ----
  {
    echo "# jdy2 公网站点（5174、域名 443）的 server 级安全配置。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。"
    echo "include $d/jdy2-sec-headers.inc;"
    echo "if (\$jdy2_deny) { return 404; }"
    if [[ "$rl" == on ]]; then
      echo "# 登录 / 注册 / 重置密码 / 建企业、发短信、其余接口：三档限速（速率在 jdy2-00-security.conf）"
      echo "limit_req zone=jdy2_auth burst=60 nodelay;"
      echo "limit_req zone=jdy2_sms burst=5 nodelay;"
      echo "limit_req zone=jdy2_api burst=300 nodelay;"
      echo "limit_conn jdy2_stream $per_ip;"
    else
      echo "# jdy2.conf 写了 JDY2_RATE_LIMIT=off：不限速"
    fi
    echo "# 文本类响应压缩（入口 JS 2.6MB，压完约四分之一）。事件流（text/event-stream）不在列表里，不受影响。"
    echo "gzip on;"
    echo "gzip_min_length 1024;"
    echo "gzip_comp_level 5;"
    echo "gzip_vary on;"
    echo "gzip_proxied any;"
    echo "gzip_types text/plain text/css text/xml application/json application/javascript application/xml image/svg+xml;"
  } > "$d/jdy2-sec-front.inc"

  # ---- 4. Laravel 站点 server 级 ----
  cat > "$d/jdy2-sec-php.inc" <<'EOF'
# jdy2 各 Laravel 站点的 server 级安全配置。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。
# 必须写在站点的 `location ~ \.php$` 之前（正则 location 按出现顺序匹配）。
#
# 上传的文件（public/storage → storage/app/public）只当静态文件出，永远不交给 php-fpm：
# 原先这里没有拦截，上传一个 .php 再访问 /storage/<路径> 就能在服务器上执行。
# ^~ 前缀命中后不再看外面的正则 location，所以 `\.php$` 轮不到它。
location ^~ /storage/ {
    try_files $uri =404;
    # 默认一律按「下载」出，不让浏览器当网页渲染（上传的 .html / .svg 会在主站同源里执行脚本）
    types { }
    default_type application/octet-stream;
    add_header X-Content-Type-Options nosniff always;
    add_header Content-Disposition attachment always;
    # 合同附件、付款凭证不能用永久地址公开访问（上游 docker 配置里有这条，这边的模板原先漏了）
    location ~ "^/storage/[0-9]+/company-contract(-voucher)?/" { return 403; }
    # 位图、PDF、音视频按原类型出，页面里才能直接显示 / 预览 / 播放（这几类浏览器不会当脚本执行；svg 不在内，它能带脚本）
    location ~* \.(gif|jpe?g|png|bmp|webp|pdf|mp4|webm|mp3|m4a|wav|ogg)$ {
        types { image/gif gif; image/jpeg jpg jpeg; image/png png; image/bmp bmp; image/webp webp; application/pdf pdf;
                video/mp4 mp4; video/webm webm; audio/mpeg mp3; audio/mp4 m4a; audio/wav wav; audio/ogg ogg; }
        add_header X-Content-Type-Options nosniff always;
    }
}
# Laravel 只有 public/index.php 一个入口，别的 .php 一律不执行
location ~ ^/(?!index\.php$).*\.php(/|$) { return 404; }
EOF
}
# <<< JDY2-SEC-SNIPPETS END --------------------------------------------------------------------------

# ---- 第 1 步 · 预检（只读）-------------------------------------------------------------------------
# 看一遍现状，告诉你后面每一步有没有要做的事；什么都不改，带不带 --apply 都一样。
step_1_title="预检（只读）：现状和后面各步要不要做"
step_1() {
  local bad=0 f n v
  [[ -d "$JDY2_ROOT" ]] || die "没有 $JDY2_ROOT"
  say "磁盘：$(df -h "$JDY2_ROOT" | awk 'NR==2 {print $4" 可用（"$5" 已用）"}')"
  n=$(df -Pm "$JDY2_ROOT" | awk 'NR==2 {print $4}'); (( n > 1024 )) || { warn "可用空间不到 1G，备份可能放不下"; bad=1; }
  for v in nginx curl openssl awk getfacl setfacl; do command -v "$v" >/dev/null 2>&1 || { warn "缺命令 $v"; bad=1; }; done
  if nginx -t >/dev/null 2>&1; then say "nginx -t：现在的配置是好的"; else warn "nginx -t 现在就不过：先修好再做第 3 步"; bad=1; fi
  if [[ -f "$CONF" ]]; then
    say "jdy2.conf：$(stat -c '%U:%G %a' "$CONF")，$(grep -cE '^[A-Z0-9_]+=' "$CONF") 个键"
    for v in JDY2_DOMAIN JDY2_PUBLIC_BASE JDY2_ENV JDY2_PUBLIC_HOST JDY2_TRUSTED_PROXY JDY2_OSS_RAW_TOKEN JDY2_PROVISION_PASSWORD JDY2_SMS_BAO_USER; do
      printf '   %-28s %s\n' "$v" "$( [[ -n "$(conf_get "$v")" ]] && echo 有 || echo 没有 )"
    done
    say "   （本脚本只在第 5 步往 jdy2.conf 里加两个随机口令；上面其它键缺着不影响本脚本，但重跑编号脚本之前必须补齐）"
    [[ -z "$(conf_get JDY2_MQTT_PASS)" ]] || say "   jdy2.conf 里还有 JDY2_MQTT_USER / JDY2_MQTT_PASS（旧的订阅账号）：第 8 步做完后手工删掉这两行"
  else
    warn "没有 $CONF"; bad=1
  fi
  say "--- 各步现状 ---"
  # 2
  for f in "$JDY2_ROOT/bin" "$JDY2_ROOT/run" "${CODE_DIRS[@]}" "$JDY2_ROOT/backup"; do
    [[ -e "$f" ]] && printf '   [2] %-40s %s\n' "$f" "$(stat -c '%U:%G %a' "$f")"
  done
  # 3
  for f in "$NGX/jdy2-front.conf" "$NGX/jdy2-domain.conf"; do
    [[ -f "$f" ]] || continue
    printf '   [3] %-40s %s\n' "$f" "$(grep -q 'jdy2-sec-front.inc' "$f" && echo 已带安全片段 || echo 还没有安全片段)"
  done
  if [[ -f "$NGX/jdy2-oss.conf" ]]; then
    printf '   [3] %-40s %s\n' "$NGX/jdy2-oss.conf" "$(grep -qE 'jdy2-sec-php.inc|location \^~ /storage/' "$NGX/jdy2-oss.conf" && echo '上传目录已不执行 PHP' || echo '上传目录会执行 PHP（待修）')"
  fi
  rate_limit_hint
  # 4
  while IFS= read -r f; do
    printf '   [4] %-62s APP_ENV=%s APP_DEBUG=%s LOG_LEVEL=%s\n' "${f#"$BE"/}" "$(env_get "$f" APP_ENV)" "$(env_get "$f" APP_DEBUG)" "$(env_get "$f" LOG_LEVEL)"
  done < <(laravel_env_files)
  # 5 / 6
  f="$BE/services/users-service/.env"
  if [[ -f "$f" ]]; then
    printf '   [5] 代开账号默认密码：%s\n' "$( [[ -n "$(conf_get JDY2_PROVISION_PASSWORD)" ]] && env_is "$f" DEFAULT_PROVISION_PASSWORD "$(conf_get JDY2_PROVISION_PASSWORD)" && echo '已是 jdy2.conf 里的随机值' || echo '不是 jdy2.conf 里的随机值（待换）')"
    printf '   [6] 固定短信验证码：%s；短信驱动 %s\n' "$( [[ -n "$(env_get "$f" SMS_FIXED_CODE)" ]] && echo '还设着（待清）' || echo 没有 )" "$(env_get "$f" SMS_DRIVER)"
  fi
  printf '   [5] 取原文件口令 OSS_RAW_TOKEN：网关 %s / 文件服务 %s\n' "$( [[ -n "$(env_get "$BE/backend/.env" OSS_RAW_TOKEN)" ]] && echo 已配 || echo '没配（用的是代码里的公开默认值）')" \
    "$( [[ -n "$(env_get "$BE/services/oss-service/.env" OSS_RAW_TOKEN)" ]] && echo 已配 || echo 没配 )"
  # 7
  [[ -f "$JDY2_ROOT/bridge-service/.env" ]] && printf '   [7] BRIDGE_AUTO_LINK_TENANT=%s\n' "$(env_get "$JDY2_ROOT/bridge-service/.env" BRIDGE_AUTO_LINK_TENANT)"
  [[ -f "$JDY2_ROOT/hardsys/console/.env" ]] && printf '   [7] HS_QUOTA_ENFORCE=%s\n' "$(env_get "$JDY2_ROOT/hardsys/console/.env" HS_QUOTA_ENFORCE)"
  [[ -f "$JDY2_ROOT/ai-service/.env" ]] && printf '   [7] ai-service DB_QUEUE_RETRY_AFTER=%s\n' "$(env_get "$JDY2_ROOT/ai-service/.env" DB_QUEUE_RETRY_AFTER)"
  # 8
  if [[ -f "$JDY2_ROOT/mosquitto/acl" ]]; then
    printf '   [8] MQTT 能订阅（read）的账号：%s\n' "$(mqtt_read_users | tr '\n' ' ' | sed 's/ $//; s/^$/没有/')"
  fi
  # 9
  if [[ -d "$JDY2_ROOT/crontab" ]] && id jdy2cron >/dev/null 2>&1; then
    printf '   [9] 消息中心 ACL：%s；鉴权补丁：%s\n' "$(sudo -u jdy2cron test -r "$JDY2_ROOT/crontab/configs/db.php" && echo 正常 || echo '丢了（定时消息跑不了）')" "$(crontab_guard_present && echo 已部署 || echo '还没部署（第 9 步会拒绝执行）')"
  fi
  # 10
  printf '   [10] MySQL 参数片段：%s；php-fpm process_control_timeout 片段：%s\n' "$( [[ -f /etc/mysql/mysql.conf.d/jdy2-tuning.cnf || -f /etc/my.cnf.d/jdy2-tuning.cnf ]] && echo 有 || echo 没有 )" "$( [[ -f /etc/php-fpm.d/jdy2-00-global.conf ]] && echo 有 || echo 没有 )"
  (( bad == 0 )) || die "预检有问题（见上面的「注意」），先处理"
  say "预检通过"
}
# 限速按来源地址分桶。前面有 CDN / 入口机而没配可信代理时，所有访客的来源地址都是同一个，限速会把全站一起限住。
# 看最近的访问日志：某一个地址占了大半请求，就判断为「前面有代理」。
RL_SAFE=1
rate_limit_hint() {
  local lg top total share ip
  RL_SAFE=1
  [[ -n "$(conf_get JDY2_TRUSTED_PROXY)" ]] && return 0
  lg=/var/log/nginx/jdy2-domain.access.log; [[ -s "$lg" ]] || lg=/var/log/nginx/jdy2-front.access.log
  [[ -s "$lg" ]] || return 0
  total=$(tail -n 5000 "$lg" | grep -vcE '^(127\.0\.0\.1|::1) ' || true)
  (( total >= 200 )) || return 0
  read -r top ip < <(tail -n 5000 "$lg" | grep -vE '^(127\.0\.0\.1|::1) ' | awk '{print $1}' | sort | uniq -c | sort -rn | head -1) || true
  share=$(( top * 100 / total ))
  if (( share >= 60 )); then
    RL_SAFE=0
    printf '   [3] 最近的访问里 %s%% 来自同一个地址 %s：前面像是有 CDN / 入口机，而 jdy2.conf 没有 JDY2_TRUSTED_PROXY。\n' "$share" "$ip"
    printf '       第 3 步会先不开限速（其余规则照常）；配好 JDY2_TRUSTED_PROXY 并重跑 04 之后限速才能按真实访客生效。\n'
  fi
}

# ---- 第 2 步 · 权限 --------------------------------------------------------------------------------
# 改什么：
#   · /opt/jdy2/bin：root:root 755，里面的文件去掉组和其它人的写权限，.sh 设为 755。
#     （root 的 cron 每分钟执行这里的脚本，目录原来是 777：任何本机用户换掉脚本，一分钟内拿到 root。）
#   · /opt/jdy2/run：root:root 755，删掉里面的软链。已有的锁文件保持原属主，worker 照常能用。
#   · 八个代码目录（newcube、vueweb、overlay、五个自研服务）：顶层 root:root，去掉所有文件和目录的「其它人可写」。
#     storage、bootstrap/cache 不在此列：它们改成 属组=php-fpm 的运行组、组可写、其它人无权限。
#   · 备份目录 700；各服务 .env 640 root:运行组。
# 会改变的行为：非 root、非 php-fpm 运行用户的本机账号不能再改代码、读备份和密钥。php-fpm 仍能读代码、写 storage。
#   Windows 上的 push-dir.ps1（旧版）再推一次会把权限重新放开——推送脚本已在仓库里改好，要用新版。
# 回滚：按执行前记下的清单把属主和权限逐项改回去。
step_2_title="权限：bin / run / 代码目录 / 备份 / .env"
PERM_LIST=""
perm_record() {   # 把「将要被改」的路径的现状追加到清单：NUL 分隔，每条是 权限<空格>uid:gid<空格>路径
  if (( APPLY )); then cat >> "$PERM_LIST"; else cat > /dev/null; fi   # 预演时也要把管道读完，否则上游的 find 会因为管道断开而失败
}
step_2() {
  need_root
  local g d f n PRUNE
  g=$(run_group)
  getent group "$g" >/dev/null || die "运行组 $g 不存在"
  PRUNE=( \( -name node_modules -o -name .git -o -path '*/storage' -o -path '*/bootstrap/cache' \) -prune -o )
  if (( APPLY )); then
    d=$(bk_dir 2); PERM_LIST="$d/perms-$(date +%Y%m%d-%H%M%S).list"; : > "$PERM_LIST"; chmod 600 "$PERM_LIST"
  fi

  # —— bin
  d="$JDY2_ROOT/bin"
  if [[ -d "$d" ]]; then
    n=$(find "$d" -xdev ! -type l \( ! -user root -o ! -group root -o -perm /022 \) | wc -l)
    if [[ "$(stat -c '%U:%G %a' "$d")" == "root:root 755" && "$n" == 0 ]]; then skip "$d 已经是 root:root 755，文件都只有 root 可写"
    else
      find "$d" -xdev ! -type l -printf '%m %U:%G %p\0' | perm_record
      act "$d → root:root 755；里面 $n 个文件 / 目录去掉组和其它人的写权限，*.sh 设 755" bash -c '
        find "$1" -xdev ! -type l -exec chown root:root {} +
        find "$1" -xdev -type d -exec chmod 755 {} +
        find "$1" -xdev -type f -name "*.sh" -exec chmod 755 {} +
        find "$1" -xdev -type f ! -name "*.sh" -exec chmod go-w {} +' _ "$d"
    fi
  fi

  # —— run
  d="$JDY2_ROOT/run"
  if [[ -d "$d" ]]; then
    n=$(find "$d" -maxdepth 1 -type l | wc -l)
    if [[ "$(stat -c '%U:%G %a' "$d")" == "root:root 755" && "$n" == 0 ]]; then skip "$d 已经是 root:root 755"
    else
      find "$d" -maxdepth 0 -printf '%m %U:%G %p\0' | perm_record
      act "$d → root:root 755（里面已有的锁文件不动）" bash -c 'chown root:root "$1"; chmod 755 "$1"' _ "$d"
      if (( n )); then
        warn "$d 里有 $n 个软链（正常不该有，可能是被人放的）：$(find "$d" -maxdepth 1 -type l -printf '%f→%l ' )"
        act "删除这些软链" find "$d" -maxdepth 1 -type l -delete
      fi
    fi
  fi

  # —— 代码目录
  for d in "${CODE_DIRS[@]}"; do
    [[ -d "$d" ]] || continue
    # 运行用户在 storage 之外写过东西的目录：去掉其它人可写以后它就写不了了，先报出来（正常应该一个都没有）
    f=$(find "$d" -xdev "${PRUNE[@]}" ! -user root -printf '%u %h\n' 2>/dev/null | sort | uniq -c | sort -rn | head -5 || true)
    [[ -z "$f" ]] || warn "$d 里 storage 之外有不属于 root 的文件（去掉其它人可写之后，这些目录它的属主仍可写、别人不行）：$(echo "$f" | tr '\n' ';')"
    n=$(find "$d" -xdev "${PRUNE[@]}" -perm /002 ! -type l -print 2>/dev/null | wc -l)
    if [[ "$n" == 0 && "$(stat -c '%U:%G' "$d")" == "root:root" ]]; then skip "$d 没有「其它人可写」的文件"
    else
      { find "$d" -maxdepth 0 -printf '%m %U:%G %p\0'; find "$d" -xdev -mindepth 1 "${PRUNE[@]}" -perm /002 ! -type l -printf '%m %U:%G %p\0' 2>/dev/null; } | perm_record
      act "$d：顶层 root:root，$n 个文件 / 目录去掉「其它人可写」" bash -c '
        d="$1"; chown root:root "$d"; chmod u+rwx,go-w "$d"
        find "$d" -xdev \( -name node_modules -o -name .git -o -path "*/storage" -o -path "*/bootstrap/cache" \) -prune -o -perm /002 ! -type l -exec chmod o-w {} +' _ "$d"
    fi
  done

  # —— storage / bootstrap/cache
  for d in "$BE/backend" "$BE"/services/*/ "${OWN_SERVICES[@]/#/$JDY2_ROOT/}"; do
    d=${d%/}
    for f in "$d/storage" "$d/bootstrap/cache"; do
      [[ -d "$f" ]] || continue
      n=$(find "$f" -xdev ! -type l \( -perm /007 -o ! -group "$g" \) -print 2>/dev/null | wc -l)
      if [[ "$n" == 0 ]]; then skip "$f 已经是属组 $g、其它人无权限"
      else
        find "$f" -xdev ! -type l -printf '%m %U:%G %p\0' 2>/dev/null | perm_record
        act "$f：属组 $g、组可读写、目录 setgid、去掉其它人的全部权限（$n 项）" bash -c '
          chgrp -R "$2" "$1"; chmod -R g+rwX,o-rwx "$1"; find "$1" -xdev -type d -exec chmod g+s {} +' _ "$f" "$g"
      fi
    done
  done

  # —— 备份
  for d in "$JDY2_ROOT/backup" "$JDY2_ROOT/backup-daily"; do
    [[ -d "$d" ]] || continue
    # 本脚本自己的备份目录（$BK_ROOT，本身是 700）不进去：里面的副本要保持原样
    n=$(find "$d" -xdev -path "$BK_ROOT" -prune -o ! -type l -perm /077 -print 2>/dev/null | wc -l)
    if [[ "$n" == 0 ]]; then skip "$d 已经只有 root 能读"
    else
      find "$d" -xdev -path "$BK_ROOT" -prune -o ! -type l -perm /077 -printf '%m %U:%G %p\0' 2>/dev/null | perm_record
      act "$d：700，里面 $n 项去掉组和其它人的全部权限（里面是全部企业的库备份）" bash -c '
        find "$1" -xdev -path "$2" -prune -o ! -type l -perm /077 -exec chmod go-rwx {} +' _ "$d" "$BK_ROOT"
    fi
  done

  # —— .env
  while IFS= read -r f; do
    if [[ "$(stat -c '%U:%G %a' "$f")" == "root:$g 640" ]]; then continue; fi
    find "$f" -maxdepth 0 -printf '%m %U:%G %p\0' | perm_record
    act "$f → 640 root:$g（现在是 $(stat -c '%U:%G %a' "$f")）" bash -c 'chown "root:$2" "$1"; chmod 640 "$1"' _ "$f" "$g"
  done < <(laravel_env_files; for d in "${OWN_SERVICES[@]}"; do [[ -f "$JDY2_ROOT/$d/.env" ]] && printf '%s\n' "$JDY2_ROOT/$d/.env"; done)
  for f in "$CONF" "$JDY2_ROOT"/jdy2.conf.bak-* "$JDY2_ROOT/mysql-root.cnf" "$JDY2_ROOT/.gitee-credentials"; do
    [[ -f "$f" ]] || continue
    [[ "$(stat -c '%U:%G %a' "$f")" == "root:root 600" ]] && continue
    find "$f" -maxdepth 0 -printf '%m %U:%G %p\0' | perm_record
    act "$f → 600 root:root" bash -c 'chown root:root "$1"; chmod 600 "$1"' _ "$f"
  done

  if (( APPLY )); then
    [[ -s "$PERM_LIST" ]] || rm -f "$PERM_LIST"
    # 自检：php-fpm 还读得到、写得到该读写的地方
    local u; u=$(grep -hE '^user[[:space:]]*=' /etc/php-fpm.d/jdy2-gateway.conf 2>/dev/null | head -1 | sed 's/.*=[[:space:]]*//' || true); u=${u:-nginx}
    sudo -u "$u" test -r "$BE/backend/.env" || die "php-fpm 用户 $u 读不到网关 .env 了：立刻执行 --rollback 2 --apply"
    sudo -u "$u" test -w "$BE/backend/storage/logs" || die "php-fpm 用户 $u 写不了网关 storage 了：立刻执行 --rollback 2 --apply"
    sudo -u "$u" test -r "$FE/dist/index.html" || die "nginx 用户读不到前端产物了：立刻执行 --rollback 2 --apply"
    # 上传目录（图片直出要读、上传要写）和各 worker 的锁文件
    local up="$BE/services/oss-service/storage/app/public" lk bad=""
    if [[ -d "$up" ]]; then sudo -u "$u" test -r "$up" -a -w "$up" || die "php-fpm 用户读写不了上传目录 $up：立刻执行 --rollback 2 --apply"; fi
    for lk in "$JDY2_ROOT"/run/*.lock; do
      [[ -f "$lk" ]] || continue
      sudo -u "$(stat -c %U "$lk")" test -r "$lk" || bad="$bad $(basename "$lk")"
    done
    [[ -z "$bad" ]] || die "这些锁文件它的属主读不到了（worker 会起不来）：$bad。立刻执行 --rollback 2 --apply"
    say "自检：php-fpm 用户 $u 仍能读网关 .env、写 storage、读前端产物、读写上传目录，各锁文件属主可读；网关 /up=$(http_code "http://127.0.0.1:$GW_PORT/up")"
  fi
}
rollback_2() {
  need_root
  local d="$BK_ROOT/2" l m og p n=0
  # 多次执行会有多份清单：从最新的往最老的依次还原，最后落在第一次执行之前的状态
  while IFS= read -r l; do
    [[ -n "$l" ]] || continue
    say "按清单还原：$l"
    if (( APPLY )); then
      while IFS=' ' read -r -d '' m og p; do
        [[ -e "$p" ]] || continue
        only_under "$p"
        chown -h "$og" "$p" 2>/dev/null || true; chmod "$m" "$p" 2>/dev/null || true; n=$((n+1))
      done < "$l"
    else
      plan "还原 $(tr -cd '\0' < "$l" | wc -c) 项的属主和权限"
    fi
  done < <(ls -1 "$d"/perms-*.list 2>/dev/null | sort -r)
  (( APPLY )) && say "已还原 $n 项" || true
}

# ---- 第 3 步 · nginx 止血 --------------------------------------------------------------------------
# 改什么（规则本身在上面「JDY2-SEC-SNIPPETS」那一段，和 04-fpm-nginx.sh 逐字相同，以后用新版 04 重新生成站点结果一样）：
#   · 新建 4 个片段文件：jdy2-00-security.conf、jdy2-sec-headers.inc、jdy2-sec-front.inc、jdy2-sec-php.inc。
#   · 现有站点文件只做「插入一行 include」这一种改动：
#       jdy2-front.conf / jdy2-domain.conf 的 server 里 include jdy2-sec-front.inc（域名站点原来那行 HSTS 换成它）；
#       两个站点的 /storage/ 里补上公共响应头；/bridge-api/ 里补一行 HSTS（让身份桥自己的响应头不被公共头盖掉）；
#       每个 Laravel 站点（jdy2-oss.conf、jdy2-gateway.conf …）在 `location ~ \.php$` 前 include jdy2-sec-php.inc。
#   · nginx -t 通过才 reload；不通过就把所有文件还原成执行前的样子。
# 会改变的行为：
#   · /storage/ 下的文件：.php 等脚本一律 404；位图和 PDF 照常显示，其余类型（html、svg、docx、视频……）变成下载；合同目录 403。
#   · 公网 404：/wps/ 下除 WPS 回调、签名直链、健康检查之外的路径；/bridge-api/admin、/bridge-api/internal；
#     消息中心的任务清单页、接口文档、static/js/oss.js；/qr/actuator；/qrstudio/ 下的 .md。
#   · 登录、注册、重置密码、发短信、其余接口按来源地址限速，超了返回 429（预检发现前面有代理而没配可信代理时，这次先不开限速）。
#   · 响应多了安全头；本站只允许同源（装了身份桥时再加上约定的对方控台域名）用 iframe 嵌入。文本类响应开 gzip。
#   · 这一步不动 5174 的监听地址、不拆长连接池、不改缓存头——那些等用新版 04 重新生成时一起上。
# 回滚：把执行前存下的站点文件放回去、删掉新建的片段文件，nginx -t 后 reload。
#   站点文件在本步之后又被改过（例如用新版 04 重新生成过）时拒绝回滚：那时该用 04 的方式处理，不该用这里的旧备份盖回去。
step_3_title="nginx 止血：上传目录不执行 PHP、封公网直通、安全头、限速"
ngx_insert() {   # ngx_insert <文件> <awk 条件（匹配锚点行）> <before|after|replace> <要插入的文本> <判重用的串>
  local f="$1" cond="$2" where="$3" text="$4" mark="$5" tmp n
  grep -qF -- "$mark" "$f" && return 0
  n=$(awk "$cond {c++} END {print c+0}" "$f")
  (( n >= 1 )) || return 1
  tmp=$(mktemp "$f.XXXXXX")
  awk -v text="$text" -v where="$where" "
    $cond { if (where == \"before\") { print text; print; next }
            if (where == \"after\")  { print; print text; next }
            if (where == \"replace\") { print text; next } }
    { print }" "$f" > "$tmp"
  chmod --reference="$f" "$tmp"; chown --reference="$f" "$tmp"; mv -f "$tmp" "$f"
}
step_3() {
  need_root
  local f changed=0 inc_front inc_hdr inc_php hsts new_files=() sites=() s
  [[ -f "$CONF" ]] && { set +u; # shellcheck disable=SC1090
    source "$CONF"; set -u; }
  JDY2_NGX_DIR="$NGX"
  inc_front="include $NGX/jdy2-sec-front.inc;"
  inc_hdr="include $NGX/jdy2-sec-headers.inc;"
  inc_php="include $NGX/jdy2-sec-php.inc;"
  hsts="${JDY2_HSTS_MAX_AGE:-15552000}"
  nginx -t >/dev/null 2>&1 || die "nginx -t 现在就不过，先修好"
  [[ -f "$NGX/jdy2-front.conf" ]] || die "没有 $NGX/jdy2-front.conf"
  rate_limit_hint
  if (( ! RL_SAFE )) && [[ -z "${JDY2_RATE_LIMIT:-}" ]]; then export JDY2_RATE_LIMIT=off; fi

  # 要动的站点文件
  for f in "$NGX"/jdy2-*.conf; do
    s=$(basename "$f")
    case "$s" in jdy2-00-*|jdy2-front.conf|jdy2-domain.conf|jdy2-crontab.conf) continue ;; esac   # 消息中心的站点不是 Laravel，它的上传目录已有拦截
    grep -qE '^[[:space:]]*location ~ \\\.php\$ \{' "$f" || continue
    grep -qE '^[[:space:]]*root .*/public;' "$f" || continue
    if grep -qE 'location \^~ /storage/' "$f"; then skip "$s 自己已经有 /storage/ 的拦截"; continue; fi
    sites+=("$f")
  done

  if (( ! APPLY )); then
    plan "新建 / 更新 4 个片段文件：${JDY2_SEC_FILES[*]}（限速：${JDY2_RATE_LIMIT:-on}）"
    for f in "$NGX/jdy2-front.conf" "$NGX/jdy2-domain.conf"; do
      [[ -f "$f" ]] || continue
      grep -qF 'jdy2-sec-front.inc' "$f" && skip "$(basename "$f") 已带安全片段" || plan "$(basename "$f")：server 里 include jdy2-sec-front.inc；/storage/ 补公共响应头；/bridge-api/ 补 HSTS"
    done
    for f in "${sites[@]}"; do
      grep -qF 'jdy2-sec-php.inc' "$f" && skip "$(basename "$f") 已带 jdy2-sec-php.inc" || plan "$(basename "$f")：在 location ~ \\.php\$ 前 include jdy2-sec-php.inc"
    done
    plan "nginx -t 通过后 reload；不通过则全部还原"
    return 0
  fi

  # 备份：片段文件（可能不存在）+ 所有要动的站点文件
  for f in "${JDY2_SEC_FILES[@]/#/$NGX/}" "$NGX/jdy2-front.conf" "$NGX/jdy2-domain.conf" "${sites[@]}"; do
    [[ -e "$f" || "$f" == *jdy2-sec-* || "$f" == *jdy2-00-security.conf ]] && backup_file 3 "$f"
  done

  restore_and_die() { warn "$1；把 nginx 配置还原成执行前的样子"; APPLY=1 FORCE=1 restore_files 3 >/dev/null 2>&1 || true; nginx -t >/dev/null 2>&1 || warn "还原之后 nginx -t 仍不过，立刻人工检查 $NGX（备份在 $BK_ROOT/3/files）"; die "$1（已还原，nginx 没有 reload）"; }

  doing "生成片段文件（限速：${JDY2_RATE_LIMIT:-on}）"
  jdy2_sec_render || restore_and_die "片段文件生成失败"

  for f in "$NGX/jdy2-front.conf" "$NGX/jdy2-domain.conf"; do
    [[ -f "$f" ]] || continue
    s=$(basename "$f")
    if ! grep -qF 'jdy2-sec-front.inc' "$f"; then
      # 域名站点：原来 server 级的那一行 HSTS 换成片段（片段里有 HSTS，留着会发两遍）；没有那一行就和 5174 一样插在 client_max_body_size 后面
      if grep -qE '^    add_header Strict-Transport-Security ' "$f"; then
        ngx_insert "$f" '/^    add_header Strict-Transport-Security /' replace "    $inc_front" 'jdy2-sec-front.inc' || restore_and_die "$s：换 HSTS 那一行失败"
      else
        ngx_insert "$f" '/^    client_max_body_size / && !done++' after "    $inc_front" 'jdy2-sec-front.inc' || restore_and_die "$s：找不到 server 级的 client_max_body_size 行"
      fi
      doing "$s：server 里 include jdy2-sec-front.inc"; changed=1
    fi
    # /storage/：这个 location 自己有 add_header，不会继承 server 级的头，要再 include 一次
    if ! grep -qF 'proxy_hide_header X-Content-Type-Options;' "$f"; then
      if ngx_insert "$f" '/^        add_header Cache-Control "public";/' after "        proxy_hide_header X-Content-Type-Options;
        $inc_hdr" 'proxy_hide_header X-Content-Type-Options;'; then doing "$s：/storage/ 补公共响应头"; changed=1
      else warn "$s：没找到 /storage/ 里的 add_header Cache-Control \"public\"; 这一行，/storage/ 的公共响应头没补（不影响「不执行 PHP」和「强制下载」）"; fi
    fi
    # /bridge-api/：补一行 HSTS，顺带让它不继承公共头（身份桥自己决定落地页能不能被对方嵌入）
    if grep -qE '^    location \^~ /bridge-api/ \{' "$f" && ! grep -qF 'jdy2-hotfix: bridge' "$f"; then
      ngx_insert "$f" '/^    location \^~ \/bridge-api\/ \{/' after "        add_header Strict-Transport-Security \"max-age=$hsts\" always;   # jdy2-hotfix: bridge（不继承公共安全头，见 04 模板的注释）" 'jdy2-hotfix: bridge' \
        || restore_and_die "$s：/bridge-api/ 插入失败"
      doing "$s：/bridge-api/ 补 HSTS"; changed=1
    fi
  done
  for f in "${sites[@]}"; do
    grep -qF 'jdy2-sec-php.inc' "$f" && continue
    ngx_insert "$f" '/^[[:space:]]*location ~ \\\.php\$ \{/' before "    $inc_php" 'jdy2-sec-php.inc' || restore_and_die "$(basename "$f")：找不到 location ~ \\.php\$"
    doing "$(basename "$f")：include jdy2-sec-php.inc"; changed=1
  done

  if ! nginx -t >/dev/null 2>&1; then
    nginx -t 2>&1 | tail -5 | while IFS= read -r s; do _log "   nginx: $s"; done
    restore_and_die "nginx -t 没通过"
  fi
  doing "nginx -t 通过，reload"
  systemctl reload nginx || nginx -s reload
  mark_after 3
  sleep 1
  step_3_verify
}
step_3_verify() {
  local bad="" base="http://127.0.0.1:$FRONT_PORT" probe body
  chk() { local want="$1" path="$2" got; got=$(http_code "$base$path"); [[ "$got" == "$want" ]] || bad="$bad $path=$got(应为$want)"; }
  chk 404 /storage/jdy2-selfcheck.php
  chk 404 /wps/api/v1/weboffice/config
  chk 404 /bridge-api/admin/tenants
  chk 404 /crontab/web/Api.getcrontablist
  chk 404 /crontab/static/js/oss.js
  chk 404 /qr/actuator/env
  chk 404 '/qr/actuator;x/env'
  chk 404 '/crontab/web/Api.getcron/webtablist'
  chk 200 /
  chk 200 /up
  # 真放一个探针文件进上传目录，确认不会被执行（放完即删）
  probe="$BE/services/oss-service/storage/app/public/jdy2-selfcheck-$$.php"
  if [[ -d "$(dirname "$probe")" ]]; then
    # 标记拼起来才出现：源码原样被当下载返回时不含完整标记，只有真被执行了才有（原来的写法源码里就带着标记，必然误报）
    printf '<?php echo "JDY2-PHP-" . "EXECUTED";' > "$probe"; chmod 644 "$probe"
    body=$(curl -s -m 10 "http://127.0.0.1:9209/storage/$(basename "$probe")" || true)
    rm -f "$probe"
    [[ "$body" != *JDY2-PHP-EXECUTED* ]] || bad="$bad 上传目录里的PHP仍被执行"
  fi
  if [[ -n "$bad" ]]; then warn "自检没过：$bad。配置已 reload；如果是站点打不开，执行 --rollback 3 --apply"; return 1; fi
  say "自检通过：首页和 /up 正常；上传目录不执行 PHP；/wps/ 业务接口、身份桥管理接口、消息中心任务清单、oss.js、二维码运维端点均为 404"
  say "响应头：$(curl -sI -m 10 "$base/" | grep -iE '^(x-frame-options|x-content-type-options|content-security-policy:|strict-transport)' | tr -d '\r' | cut -c1-80 | tr '\n' '|')"
}
rollback_3() {
  need_root
  restore_files 3
  if (( APPLY )); then
    nginx -t >/dev/null 2>&1 || die "还原后 nginx -t 不过，人工检查 $NGX（备份在 $BK_ROOT/3/files）"
    systemctl reload nginx || nginx -s reload
    say "nginx 已还原并 reload"
  fi
}

# ---- 第 4 步 · 上游各服务关调试 ---------------------------------------------------------------------
# 改什么：网关和上游各微服务（.env 存在的）的 APP_ENV=production、APP_DEBUG=false、LOG_LEVEL=info。
#   自研服务（AI、问卷、身份桥、在线文档、单据、写死系统）本来就是这个口径，不动。
# 会改变的行为：接口出错不再把异常堆栈、文件路径、SQL 返回给浏览器，只返回通用的错误信息（排查改看各服务 storage/logs）；
#   上游的无鉴权测试路由 /api/v1/tenant-tests/* 不再注册；日志量变小。
# 生效方式：没有 config 缓存时 Laravel 每个请求都重新读 .env，改完立刻生效，不需要 reload php-fpm
#   （reload 会打断正在处理的请求）。有缓存的话本步骤会把缓存文件移走。
# 回滚：只把这三个键改回原值（按键回滚，.env 里别的键不动）。
step_4_title="上游各服务：APP_ENV=production、APP_DEBUG=false、LOG_LEVEL=info"
step_4() {
  need_root
  local f body
  while IFS= read -r f; do
    env_ensure 4 "$f" APP_ENV production
    env_ensure 4 "$f" APP_DEBUG false
    env_ensure 4 "$f" LOG_LEVEL info
    drop_config_cache 4 "$(dirname "$f")"
  done < <(laravel_env_files)
  if (( APPLY )); then
    sleep 1
    body=$(curl -s -m 10 -H 'Accept: application/json' "http://127.0.0.1:$GW_PORT/api/v1/jdy2-hotfix-nonexist" || true)
    if [[ "$body" == *'"trace"'* || "$body" == *'"exception"'* ]]; then
      warn "网关的错误响应里还带着堆栈：可能是 opcache 或 config 缓存没刷新。在业务低峰执行 systemctl reload php-fpm 后再看"
    else
      say "自检：网关对不存在的接口不再返回堆栈；/up=$(http_code "http://127.0.0.1:$GW_PORT/up")"
    fi
  fi
}
rollback_4() { need_root; restore_keys 4; say "（被移走的 config 缓存文件不放回去：没有缓存时 Laravel 直接读 .env，更稳）"; }

# ---- 第 5 步 · 两个密钥换成随机值 -------------------------------------------------------------------
# 改什么：
#   · OSS_RAW_TOKEN（网关向文件服务取合同等原文件时带的口令）：两边现在都没配，用的是上游代码里写死的公开默认值。
#     生成随机值存进 jdy2.conf（JDY2_OSS_RAW_TOKEN），写进网关和文件服务两个 .env（同一个值）。
#   · DEFAULT_PROVISION_PASSWORD（代开账号的初始密码）：线上是公开的弱口令。生成随机值存进 jdy2.conf（JDY2_PROVISION_PASSWORD），写进 users-service 的 .env。
# 会改变的行为：以后代开的账号初始密码是随机值（管理员在 jdy2.conf 里看；身份桥进来的用户不受影响，他们不用密码登录）。
#   已经代开、还没改过密码的老账号，密码仍是原来那个弱口令——要另行处理（见上线手册）。
# 回滚：只动本步写的键——三个 .env 里的两个键改回原值，jdy2.conf 里删掉本步生成的两行；别的键不动。
step_5_title="密钥：OSS_RAW_TOKEN、代开账号默认密码换成随机值"
step_5() {
  need_root
  [[ -f "$CONF" ]] || die "没有 $CONF"
  conf_secret 5 JDY2_OSS_RAW_TOKEN 24
  env_ensure 5 "$BE/backend/.env" OSS_RAW_TOKEN "$SECRET" '***'
  env_ensure 5 "$BE/services/oss-service/.env" OSS_RAW_TOKEN "$SECRET" '***'
  conf_secret 5 JDY2_PROVISION_PASSWORD 9
  env_ensure 5 "$BE/services/users-service/.env" DEFAULT_PROVISION_PASSWORD "$SECRET" '***'
  SECRET=""
  drop_config_cache 5 "$BE/backend"; drop_config_cache 5 "$BE/services/oss-service"; drop_config_cache 5 "$BE/services/users-service"
  if (( APPLY )); then say "自检：文件服务 /health=$(http_code http://127.0.0.1:9209/health)  users /health=$(http_code http://127.0.0.1:9206/health)"; fi
}
rollback_5() {
  need_root
  warn "回滚这一步 = 取原文件的口令回到「没配」、代开账号的初始密码回到原来那个公开的弱口令。"
  warn "如果已经上过 D 包的代码（它没有默认口令），回滚后合同附件、审批签名原文件会全部 403。"
  restore_keys 5
}

# ---- 第 6 步 · 清掉固定短信验证码 -------------------------------------------------------------------
# 改什么：users-service 的 .env 里 SMS_FIXED_CODE 置空。短信驱动还是 log（没接短信通道）时，同时把网关的
#   AUTH_PUBLIC_SMS_FLOWS 写成 off（网关的新代码部署后会读它：公开注册、找回密码直接关闭；旧代码不认识这个键，无害）。
# 为什么急：现在任何人对任何一个已注册的手机号「发验证码 → 填固定码 → 重置密码」就能接管账号，包括平台超管。
# 会改变的行为 —— 执行前请确认：
#   短信通道没配置（SMS_DRIVER=log）时，验证码只写在 users-service 的日志里，用户收不到：
#   注册、找回密码、用验证码改密码 对普通用户将不可用，直到在 jdy2.conf 填好短信宝并用新版 03 重写 .env。
#   这期间要给人注册或重置密码，只能由管理员从 users-service 的日志里查验证码。已登录的用户、账号密码登录不受影响。
# 回滚：只把这两个键改回原值（等于恢复固定码，不建议；回滚时会再问一次）。
step_6_title="清掉固定短信验证码（短信通道没配时，注册 / 找回密码将暂时不可用）"
step_6() {
  need_root
  local f="$BE/services/users-service/.env" drv ans
  [[ -f "$f" ]] || die "没有 $f"
  drv=$(env_get "$f" SMS_DRIVER); drv=${drv:-log}
  if [[ -z "$(env_get "$f" SMS_FIXED_CODE)" ]]; then skip "固定短信验证码已经是空的"; else
    say "当前短信驱动：$drv"
    if [[ "$drv" == log ]]; then
      say "！短信通道没有配置：清掉固定码之后，验证码只写进 users-service 的日志，用户收不到。"
      say "！注册、找回密码、验证码改密码 将不可用，直到配置好短信通道。账号密码登录和已登录的用户不受影响。"
    fi
    if (( APPLY )) && (( ! YES )); then
      read -r -p "[hotfix] 确认清掉固定短信验证码？输入 yes 继续：" ans
      [[ "$ans" == yes ]] || die "没有确认，第 6 步没有执行"
    fi
    env_ensure 6 "$f" SMS_FIXED_CODE ""  '(空)'
  fi
  if [[ "$drv" == log ]]; then env_ensure 6 "$BE/backend/.env" AUTH_PUBLIC_SMS_FLOWS off; fi
  drop_config_cache 6 "$BE/services/users-service"; drop_config_cache 6 "$BE/backend"
  if (( APPLY )); then say "自检：users /health=$(http_code http://127.0.0.1:9206/health)"; fi
}
rollback_6() {
  need_root
  local ans
  warn "回滚这一步 = 恢复固定短信验证码：任何人知道手机号就能重置那个账号的密码。一般不应该回滚。"
  if (( APPLY )) && (( ! YES )); then
    read -r -p "[hotfix] 确认要恢复固定短信验证码？输入 yes 继续：" ans
    [[ "$ans" == yes ]] || die "没有确认，没有回滚"
  fi
  restore_keys 6
}

# ---- 第 7 步 · 三个开关 ----------------------------------------------------------------------------
# 改什么（对应的服务没装就跳过）：
#   · 身份桥 BRIDGE_AUTO_LINK_TENANT=false：开着时，对方报一个纯数字的租户号就自动绑定到同编号的企业，可以绑走别人的企业。
#   · 写死系统 HS_QUOTA_ENFORCE=true：AI 额度门禁现在是关的，套餐额度用完也能继续用。
#   · AI 服务 DB_QUEUE_RETRY_AFTER=1900：必须大于最长任务的超时（1800 秒），否则一个还在跑的任务会被第二个 worker 重复执行。
# 会改变的行为：身份桥首次对接的企业不再自动绑定，要在管理端手工绑定；写死系统里额度为 0 或用完的企业发起研究 / 原型 / 流水线会被拒绝；
#   AI 的队列参数要等 worker 自己退出重启后生效（worker 每隔一段时间自退，由 cron 每分钟拉起，不需要手工重启）。
# 回滚：只把这三个键改回原值。
step_7_title="开关：BRIDGE_AUTO_LINK_TENANT=false、HS_QUOTA_ENFORCE=true、DB_QUEUE_RETRY_AFTER"
step_7() {
  need_root
  local f v
  f="$JDY2_ROOT/bridge-service/.env";  env_ensure 7 "$f" BRIDGE_AUTO_LINK_TENANT false; drop_config_cache 7 "$JDY2_ROOT/bridge-service"
  f="$JDY2_ROOT/hardsys/console/.env"; env_ensure 7 "$f" HS_QUOTA_ENFORCE true;        drop_config_cache 7 "$JDY2_ROOT/hardsys/console"
  f="$JDY2_ROOT/ai-service/.env"
  if [[ -f "$f" ]]; then
    v=$(env_get "$f" DB_QUEUE_RETRY_AFTER)
    if [[ "$v" =~ ^[0-9]+$ ]] && (( v >= 1900 )); then skip "$f 的 DB_QUEUE_RETRY_AFTER 已经是 $v"; else env_ensure 7 "$f" DB_QUEUE_RETRY_AFTER 1900; fi
    drop_config_cache 7 "$JDY2_ROOT/ai-service"
  else skip "$f 不存在"; fi
}
rollback_7() { need_root; restore_keys 7; }

# ---- 第 8 步 · 删掉 MQTT 订阅账号 -------------------------------------------------------------------
# 改什么：/opt/jdy2/mosquitto 的 acl 里凡是有 read 权限的账号（现在是那个共享订阅账号）整段删掉，passwd 里对应的行删掉，
#   然后让 mosquitto 重新读配置（发 HUP，不重启、不断开发布端）。
# 为什么：这个账号的口令打在公开的前端 JS 里，能订阅所有企业所有用户的站内信；日志显示外部地址正在用它。
# 会改变的行为：浏览器收不到实时推送，站内信靠页面轮询刷新（有延迟）；正在用这个账号订阅的外部连接从此收不到任何消息。
#   消息的发送、收件箱、角标不受影响。
# 这一步之后还要人做的（脚本只提示，不代做）：
#   · 发布账号的口令也要换（旧口令在上游的 git 历史里）：重跑新版 14-crontab.sh 之前删掉 jdy2.conf 的 JDY2_MQTT_PUB_PASS 让它重新生成；
#   · 删掉 jdy2.conf 里的 JDY2_MQTT_USER / JDY2_MQTT_PASS 两行；
#   · 用新版 05-frontend.sh 重建前端，把口令从公开的 JS 里拿掉（重建之前它还在 JS 里，只是已经没用了）。
# 回滚：把 acl 和 passwd 放回去，再让 mosquitto 重新读配置（等于恢复那个公开的账号，不建议）。
step_8_title="MQTT：删掉订阅账号和它的 read 权限"
MQ_DIR=$JDY2_ROOT/mosquitto
mqtt_read_users() {   # acl 里有 read / readwrite 主题的账号
  [[ -f "$MQ_DIR/acl" ]] || return 0
  awk '$1 == "user" {u = $2} $1 == "topic" && ($2 == "read" || $2 == "readwrite" || NF == 2) && u != "" {print u}' "$MQ_DIR/acl" | sort -u
}
mqtt_reload() {
  if systemctl is-active -q jdy2-mosquitto; then
    systemctl kill -s HUP jdy2-mosquitto && say "已让 jdy2-mosquitto 重新读账号和 ACL（HUP）"
  else
    warn "jdy2-mosquitto 没在运行，改动会在它下次启动时生效"
  fi
}
step_8() {
  need_root
  local users u tmp
  [[ -f "$MQ_DIR/acl" && -f "$MQ_DIR/passwd" ]] || { skip "没有 $MQ_DIR/acl 或 passwd（这台机器没装站内信的 mosquitto）"; return 0; }
  users=$(mqtt_read_users)
  if [[ -z "$users" ]]; then skip "acl 里已经没有能订阅的账号"; else
    for u in $users; do
      [[ "$u" =~ ^[A-Za-z0-9_.-]+$ ]] || die "acl 里的账号名不认识：$u"
      if (( ! APPLY )); then plan "删除账号 $u：acl 里它的整段、passwd 里它的行"; continue; fi
      backup_file 8 "$MQ_DIR/acl"; backup_file 8 "$MQ_DIR/passwd"
      doing "acl：删除 user $u 整段"
      tmp=$(mktemp "$MQ_DIR/.acl.XXXXXX")
      awk -v u="$u" '$1 == "user" {drop = ($2 == u)} !drop {print}' "$MQ_DIR/acl" > "$tmp"
      chmod --reference="$MQ_DIR/acl" "$tmp"; chown --reference="$MQ_DIR/acl" "$tmp"; mv -f "$tmp" "$MQ_DIR/acl"
      doing "passwd：删除 $u"
      tmp=$(mktemp "$MQ_DIR/.passwd.XXXXXX")
      grep -vE "^$u:" "$MQ_DIR/passwd" > "$tmp" || true
      chmod --reference="$MQ_DIR/passwd" "$tmp"; chown --reference="$MQ_DIR/passwd" "$tmp"; mv -f "$tmp" "$MQ_DIR/passwd"
    done
    if (( APPLY )); then
      grep -qE '^user ' "$MQ_DIR/acl" || warn "acl 里一个账号都不剩了：发布账号也被删了？检查 $MQ_DIR/acl，必要时 --rollback 8 --apply"
      mark_after 8
      mqtt_reload
    fi
  fi
  say "还要人做的三件事：① 换发布账号的口令（删 jdy2.conf 的 JDY2_MQTT_PUB_PASS 后重跑新版 14-crontab.sh）；② 删 jdy2.conf 的 JDY2_MQTT_USER / JDY2_MQTT_PASS；③ 用新版 05-frontend.sh 重建前端"
}
rollback_8() { need_root; restore_files 8; if (( APPLY )); then mqtt_reload; fi; }

# ---- 第 9 步 · 恢复消息中心的 ACL -------------------------------------------------------------------
# 改什么：给 jdy2cron 用户补回迁机时丢掉的 ACL（读 configs/db.php、mqtt/config.php；读写 runtime、upload、crontab 三个目录），
#   和 14-crontab.sh 里那两行 setfacl 完全一样。
# 前提（脚本会检查，不满足就拒绝执行）：消息中心的鉴权补丁已经部署到 /opt/jdy2/crontab。
#   原因：ACL 一恢复，定时任务就真的会跑；而没打补丁的消息中心允许任何人往里写「定时去请求任意地址」的任务。两件事必须按这个顺序上。
# 会改变的行为：企业的定时提醒、表单日期提醒、数据工厂定时恢复执行；积压着的定时消息会在恢复后集中发出一批。
# 回滚：按执行前存下的 ACL 还原（setfacl --restore）。
step_9_title="消息中心 ACL 恢复（前提：鉴权补丁已部署）"
CT_ROOT=$JDY2_ROOT/crontab
# 鉴权补丁的标记（B 包的 14-crontab.sh + crontab-patches/ 部署时留下的）：守卫配置文件 configs/jdy2_guard.php 在，
# 并且 Api.php 里有补丁打上的 jdy2-audit: 标记。两样都在才算部署了。
crontab_guard_present() {
  [[ -f "$CT_ROOT/configs/jdy2_guard.php" ]] || return 1
  grep -q 'jdy2-audit:' "$CT_ROOT/apps/unit/controllers/Api.php" 2>/dev/null
}
step_9() {
  need_root
  local d
  [[ -d "$CT_ROOT" ]] || { skip "没有 $CT_ROOT（这台机器没装消息中心）"; return 0; }
  id jdy2cron >/dev/null 2>&1 || die "没有 jdy2cron 用户"
  crontab_guard_present || die "消息中心的鉴权补丁还没部署（没有 $CT_ROOT/configs/jdy2_guard.php，或 Api.php 里没有 jdy2-audit: 标记）。先用新版 14-crontab.sh（连同 crontab-patches/）部署，再做这一步"
  if sudo -u jdy2cron test -r "$CT_ROOT/configs/db.php" && sudo -u jdy2cron test -w "$CT_ROOT/runtime"; then skip "ACL 是好的：jdy2cron 读得到配置、写得了 runtime"; return 0; fi
  if (( APPLY )); then
    d=$(bk_dir 9)
    [[ -f "$d/acl.before" ]] || getfacl -R -p "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php" "$CT_ROOT/runtime" "$CT_ROOT/upload" "$CT_ROOT/crontab" > "$d/acl.before" 2>/dev/null
  fi
  act "setfacl：jdy2cron 读 configs/db.php、mqtt/config.php" setfacl -m "u:jdy2cron:r" "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php"
  act "setfacl：jdy2cron 读写 runtime、upload、crontab（含以后新建的文件）" setfacl -R -m "u:jdy2cron:rwX" -m "d:u:jdy2cron:rwX" "$CT_ROOT/runtime" "$CT_ROOT/upload" "$CT_ROOT/crontab"
  if (( APPLY )); then
    sudo -u jdy2cron test -r "$CT_ROOT/configs/db.php" && sudo -u jdy2cron test -w "$CT_ROOT/runtime" || die "设完 ACL 之后 jdy2cron 仍然读写不了，人工检查"
    say "自检：jdy2cron 读得到配置、写得了 runtime。积压的定时消息会在接下来几分钟内集中发出。"
  fi
}
rollback_9() {
  need_root
  [[ -f "$BK_ROOT/9/acl.before" ]] || { say "第 9 步没有 ACL 备份"; return 0; }
  act "按备份还原 ACL" setfacl --restore="$BK_ROOT/9/acl.before"
}

# ---- 第 10 步 · MySQL / php-fpm 参数（只写文件）-----------------------------------------------------
# 改什么：
#   · MySQL：新建 jdy2-tuning.cnf（max_connections=600、innodb_buffer_pool_size=内存的四分之一（最多 8G）、慢查询日志 0.5 秒）。
#     只写文件，不重启、不执行任何 SQL。
#   · php-fpm：新建 jdy2-00-global.conf（process_control_timeout = 30s：reload 时等正在处理的请求最多 30 秒，而不是立刻杀掉）。
#     写完用 php-fpm -t 校验，不过就撤回。不 reload。
# 什么时候生效：MySQL 要重启（需要维护窗口）；不想等的话这几项都能在线改，脚本最后会把语句打印出来，由人在 MySQL 里执行。
#   php-fpm 那一项在下一次 reload php-fpm 时生效。
# 会改变的行为：生效后 MySQL 占用的内存变多（buffer pool），开始记慢查询日志（注意磁盘）；php-fpm reload 变成等请求处理完。
# 回滚：删掉这两个文件（已经生效的要再重启 / reload 一次才恢复）。
step_10_title="MySQL / php-fpm 参数：只写文件，生效要等维护窗口"
step_10() {
  need_root
  local mycnf="" fpmg bp mc mem_mb fpmbin
  if [[ -d /etc/mysql/mysql.conf.d ]]; then mycnf=/etc/mysql/mysql.conf.d/jdy2-tuning.cnf; elif [[ -d /etc/my.cnf.d ]]; then mycnf=/etc/my.cnf.d/jdy2-tuning.cnf; fi
  bp=$(conf_get JDY2_MYSQL_BUFFER_POOL_MB)
  if [[ -z "$bp" ]]; then mem_mb=$(awk '/^MemTotal:/ {print int($2/1024)}' /proc/meminfo); bp=$(( mem_mb / 4 )); (( bp < 512 )) && bp=512; (( bp > 8192 )) && bp=8192; fi
  mc=$(conf_get JDY2_MYSQL_MAX_CONNECTIONS); mc=${mc:-600}
  [[ "$bp" =~ ^[0-9]+$ && "$mc" =~ ^[0-9]+$ ]] || die "jdy2.conf 的 JDY2_MYSQL_BUFFER_POOL_MB / JDY2_MYSQL_MAX_CONNECTIONS 要是整数"
  if [[ -z "$mycnf" ]]; then warn "没找到 MySQL 的配置片段目录，MySQL 参数没写"
  elif [[ -f "$mycnf" ]]; then skip "$mycnf 已存在"
  else
    if (( APPLY )); then
      backup_file 10 "$mycnf"; doing "写 $mycnf（max_connections=$mc，buffer pool=${bp}M，慢查询 0.5 秒）"
      printf '# jdy2：MySQL 参数（内容和 01-prepare.sh 生成的一样；要调改 jdy2.conf 后重跑 01）\n[mysqld]\nmax_connections = %s\ninnodb_buffer_pool_size = %sM\nslow_query_log = 1\nlong_query_time = 0.5\nlog_queries_not_using_indexes = 0\n' "$mc" "$bp" > "$mycnf"
      chmod 644 "$mycnf"
    else plan "写 $mycnf（max_connections=$mc，buffer pool=${bp}M，慢查询 0.5 秒）；不重启 MySQL"; fi
  fi
  fpmg=/etc/php-fpm.d/jdy2-00-global.conf
  if [[ ! -d /etc/php-fpm.d ]]; then warn "没有 /etc/php-fpm.d，php-fpm 参数没写"
  elif [[ -f "$fpmg" ]]; then skip "$fpmg 已存在"
  else
    if (( APPLY )); then
      backup_file 10 "$fpmg"; doing "写 $fpmg（process_control_timeout = 30s）"
      printf '; jdy2：php-fpm 全局参数（内容和 01-prepare.sh 生成的一样）\n[global]\nprocess_control_timeout = 30s\n' > "$fpmg"
      fpmbin=$(command -v php-fpm || ls /usr/sbin/php-fpm* 2>/dev/null | head -1 || true)
      if [[ -n "$fpmbin" ]] && ! "$fpmbin" -t >/dev/null 2>&1; then rm -f "$fpmg"; die "php-fpm -t 没通过，已撤回 $fpmg"; fi
      say "php-fpm -t 通过（没有 reload）"
    else plan "写 $fpmg（process_control_timeout = 30s）；php-fpm -t 校验，不 reload"; fi
  fi
  mark_after 10
  say "生效方式：MySQL 重启（维护窗口）；或者由人在 MySQL 里在线执行："
  say "   SET GLOBAL max_connections=$mc; SET GLOBAL innodb_buffer_pool_size=$(( bp * 1024 * 1024 )); SET GLOBAL long_query_time=0.5; SET GLOBAL slow_query_log=1;"
  say "php-fpm：下一次 systemctl reload php-fpm 起生效。"
}
rollback_10() { need_root; restore_files 10; say "文件已处理；已经生效的参数要重启 MySQL / reload php-fpm 才恢复"; }

# ---- 入口 -----------------------------------------------------------------------------------------
ALL_STEPS=(1 2 3 4 5 6 7 8 9 10)
list_steps() {
  local n t g
  echo "步骤（A 组 1~6：紧急止血，不依赖任何代码部署；B 组 7~8；C 组 9~10 有前提条件）："
  for n in "${ALL_STEPS[@]}"; do
    t="step_${n}_title"; g=A; (( n >= 7 )) && g=B; (( n >= 9 )) && g=C
    printf '  %2s [%s] %s\n' "$n" "$g" "${!t}"
  done
  echo "每一步的详细说明（改什么、会改变什么行为、怎么回滚）在脚本里该步骤函数前面的注释里。"
  echo "备份与日志：$BK_ROOT"
}
valid_step() { [[ "$1" =~ ^([1-9]|10)$ ]]; }

case "$MODE" in
  list) list_steps ;;
  step)
    (( ${#STEPS[@]} )) || die "--step 后面要跟步骤号"
    for n in "${STEPS[@]}"; do valid_step "$n" || die "没有第 $n 步（--list 看全部）"; done
    need_root
    if (( APPLY )); then mkdir -p "$JDY2_ROOT/backup"; install -d -m 700 "$BK_ROOT"; touch "$LOGF"; chmod 600 "$LOGF"; fi
    for n in "${STEPS[@]}"; do
      t="step_${n}_title"
      say "===== 第 $n 步：${!t}  $( (( APPLY )) && echo '【执行】' || echo '【预演，不改任何东西；加 --apply 才执行】')"
      "step_$n"
      say "===== 第 $n 步结束"
    done
    ;;
  rollback)
    valid_step "$ROLLBACK" || die "--rollback 后面要跟步骤号"
    [[ "$ROLLBACK" != 1 ]] || die "第 1 步是只读的，没有可回滚的"
    need_root
    t="step_${ROLLBACK}_title"
    say "===== 回滚第 $ROLLBACK 步：${!t}  $( (( APPLY )) && echo '【执行】' || echo '【预演；加 --apply 才执行】')"
    "rollback_$ROLLBACK"
    say "===== 回滚结束"
    ;;
esac
