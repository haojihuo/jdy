#!/usr/bin/env bash
# 多机：一条命令装 / 发布 / 回滚 / 看健康。**在能登录入口机的那台电脑上跑**（本仓库的检出目录里），不在服务器上跑。
# 它自己不做安装，只是按顺序经 ssh 让各机跑各自的 server/*.sh（那些脚本自己看本机角色，不该做的自己跳过）。
#
#   cluster.sh check                 只读：各机连不连得上、系统版本、内网地址、时区、时钟、能不能出网
#   cluster.sh conf [内网IP]         只打印：会写进各机 jdy2.conf 的拓扑键（不含任何密钥）
#   cluster.sh init                  头一回装：装系统软件包 → 数据库机 → 任务机 → 其余应用机 → 入口机 → 备份任务 / 加固 / 防火墙 → 健康
#   cluster.sh release               发布当前检出的代码：先备份 → 同一个顺序重跑各脚本（都是幂等的）→ 健康。不动上游代码的版本
#   cluster.sh release --upstream    同上，并让任务机把上游代码（newcube / vueweb 等）更新到分支最新
#   cluster.sh rollback              各机的 src 换回上一版（src.prev-*）再照发布的顺序跑一遍。库的结构不会退回去，见发布说明
#   cluster.sh health                各机跑 health.sh，汇总；再比各机的密钥指纹、代码和前端产物的版本
#   cluster.sh verify                只比密钥指纹和版本（不打印任何值）
#   cluster.sh secrets [--replace]   只重新分发密钥包（数据库机 → 任务机 → 应用机；内网证书 → 入口机）。--replace：应用机上各服务的 .env
#                                    整份换成任务机的（人在任务机上改了已有的密钥时用），换完要接着 release --from apps
#   cluster.sh static                只重新分发前端产物（任务机 → 应用机、入口机）
#   cluster.sh run <内网IP|all> <命令…>   在一台或全部机器上跑一条命令
# 公共选项（放在子命令后面）：
#   --from <阶段>   从这个阶段接着做（上一次中途停了以后用）   --only <阶段>   只做这一个阶段
#   --rev <提交>    发布这个提交（默认当前检出的 HEAD）          --no-backup     发布 / 回滚前不备份
#   阶段名：push os backup db master apps edge finish health
#
# 配置：当前目录的 cluster.conf（或环境变量 CLUSTER_CONF 指的文件），照 server/cluster.conf.example 写。里面**不放任何密钥**。
# 每类机器跑哪些脚本在 server/cluster.steps。日志在当前目录的 cluster-logs/<时间>/。
#
# 密钥怎么走：口令和各服务的密钥都在目标机上生成（数据库机生成库的管理口令，任务机生成其余的），机器之间经
# 「ssh 甲 导出 | ssh 乙 导入」的管道带过去——数据流经这台电脑的内存，但不落盘、不显示。要人提供的东西
# （码云凭据、短信 / 模型 / 微信 / 支付的密钥、公网证书、对象存储的访问密钥）由人直接放到对应的机器上，见发布说明。
#
# 要求：bash 3.2 及以上（macOS 自带的可以）、ssh、git。各机 root 的 authorized_keys 里有这台电脑的公钥；内网机器经入口机跳转。
# 这个脚本没有在真的多机环境里跑过（写的时候机器还没到位）。
set -eo pipefail
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
REPO=$(cd "$HERE/.." && pwd)
CONF=${CLUSTER_CONF:-$PWD/cluster.conf}
STEPS_FILE=${CLUSTER_STEPS:-$HERE/cluster.steps}
BIN=/opt/jdy2/bin
PHASES="push os backup db master apps edge finish health"

# say / warn / die：说明、提醒、报错退出（都写到标准错误，标准输出留给 conf / run 的结果）。
say()  { printf '\033[1;36m[cluster]\033[0m %s\n' "$*" >&2; }
warn() { printf '\033[1;33m[cluster]\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[cluster]\033[0m %s\n' "$*" >&2; exit 1; }

# is_ip <值>：是不是一个 IPv4 地址。
is_ip() { [[ "$1" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]]; }

# load_conf：读 cluster.conf，检查必填项，算出各机清单。
load_conf() {
  [[ -f "$CONF" ]] || die "没有 $CONF：照 server/cluster.conf.example 写一份（不放密钥）"
  # shellcheck disable=SC1090
  source "$CONF"
  local h
  [[ -n "$CL_EDGE_SSH" ]] || die "cluster.conf 缺 CL_EDGE_SSH（从这台电脑登录入口机用的 用户@地址）"
  CL_EDGE_SSH_PORT=${CL_EDGE_SSH_PORT:-22}; CL_SSH_USER=${CL_SSH_USER:-root}; CL_SSH_PORT=${CL_SSH_PORT:-22}
  CL_SSH_STRICT=${CL_SSH_STRICT:-yes}; CL_ENV=${CL_ENV:-production}
  for h in "$CL_EDGE" "$CL_WORKER" "$CL_DB"; do is_ip "$h" || die "cluster.conf 的 CL_EDGE / CL_WORKER / CL_DB 要写内网 IPv4（现在有：${h:-空}）"; done
  [[ -n "$CL_APPS" ]] || die "cluster.conf 缺 CL_APPS（应用机内网 IP，逗号分隔）"
  for h in ${CL_APPS//,/ }; do is_ip "$h" || die "CL_APPS 里有不是 IPv4 的值：$h"; done
  [[ -z "$CL_ZHENYIN" ]] || is_ip "$CL_ZHENYIN" || die "CL_ZHENYIN 要写内网 IPv4"
  [[ "$CL_DOMAIN" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] || die "cluster.conf 的 CL_DOMAIN 要写域名（小写）"
  [[ -n "$CL_TIMEZONE" ]] || die "cluster.conf 缺 CL_TIMEZONE：各机要和数据来源的机器同一个系统时区（开发服务器是 America/New_York），不然搬过来的时间会错位"
  [[ -z "$CL_SSH_KEY" || "$CL_SSH_KEY" != *" "* ]] || die "CL_SSH_KEY 的路径里不能有空格"
  [[ -z "$CL_KNOWN_HOSTS" || "$CL_KNOWN_HOSTS" != *" "* ]] || die "CL_KNOWN_HOSTS 的路径里不能有空格"
  if [[ "$CL_EDGE" == "$CL_WORKER" && "$CL_EDGE" == "$CL_DB" && ",$CL_APPS," == *",$CL_EDGE,"* ]]; then
    die "四个角色都在 $CL_EDGE 一台上：这是单机布局，直接在那台上跑各脚本，用不着 cluster.sh"
  fi
  MASTER=$CL_WORKER
  # 全部机器，按安装顺序、去重：数据库机 → 任务机 → 其余应用机 → 入口机 → 卫星机
  HOSTS=""
  for h in "$CL_DB" "$CL_WORKER" ${CL_APPS//,/ } "$CL_EDGE" $CL_ZHENYIN; do
    case " $HOSTS " in *" $h "*) ;; *) HOSTS="$HOSTS $h" ;; esac
  done
  HOSTS=${HOSTS# }
  # 其余应用机（不含任务机）
  APPS_REST=""
  for h in ${CL_APPS//,/ }; do [[ "$h" == "$MASTER" ]] || APPS_REST="$APPS_REST $h"; done
  APPS_REST=${APPS_REST# }
}

# roles_of <内网IP>：这台机器的角色，逗号分隔（edge / app / db / worker）。
roles_of() {
  local ip="$1" r=""
  [[ "$ip" == "$CL_EDGE" ]] && r="$r,edge"
  case ",$CL_APPS," in *",$ip,"*) r="$r,app" ;; esac
  [[ "$ip" == "$CL_DB" ]] && r="$r,db"
  if [[ "$ip" == "$CL_WORKER" || ( -n "$CL_ZHENYIN" && "$ip" == "$CL_ZHENYIN" ) ]]; then r="$r,worker"; fi
  printf '%s' "${r#,}"
}

# is_code <内网IP>：这台放不放整套应用代码（应用机、任务机）。
is_code() { case ",$CL_APPS,$CL_WORKER," in *",$1,"*) return 0 ;; esac; return 1; }

# conf_for <内网IP>：会写进这台 jdy2.conf 的键（拓扑和公共设置，没有密钥），一行一个。
conf_for() {
  local ip="$1" line k
  printf 'JDY2_ROLES=%s\n' "$(roles_of "$ip")"
  printf 'JDY2_BIND_ADDR=%s\n' "$ip"
  printf 'JDY2_APP_HOSTS=%s\n' "$CL_APPS"
  printf 'JDY2_WORKER_HOST=%s\n' "$CL_WORKER"
  printf 'JDY2_DB_HOST=%s\n' "$CL_DB"
  printf 'JDY2_EDGE_HOST=%s\n' "$CL_EDGE"
  [[ -z "$CL_ZHENYIN" ]] || printf 'JDY2_SVC_HOST_ZHENYIN=%s\n' "$CL_ZHENYIN"
  printf 'JDY2_DOMAIN=%s\n' "$CL_DOMAIN"
  printf 'JDY2_PUBLIC_BASE=https://%s\n' "$CL_DOMAIN"
  printf 'JDY2_ENV=%s\n' "$CL_ENV"
  printf 'JDY2_TIMEZONE=%s\n' "$CL_TIMEZONE"
  printf 'JDY2_HS_MENU_INJECT=false\n'
  [[ -z "$CL_ADMIN_CIDRS" ]] || printf 'JDY2_ADMIN_CIDRS=%s\n' "$CL_ADMIN_CIDRS"
  [[ -z "$CL_BACKUP_REMOTE" ]] || printf 'JDY2_BACKUP_REMOTE=%s\n' "$CL_BACKUP_REMOTE"
  [[ -z "$CL_SHARED_DIR" ]] || printf 'JDY2_SHARED_DIR=%s\n' "$CL_SHARED_DIR"
  # 其它公共设置：CL_COMMON_CONF 指的文件里的 JDY2_ 键（非密钥）。名字像密钥的拒绝——密钥不经过这台电脑的文件
  if [[ -n "$CL_COMMON_CONF" ]]; then
    [[ -f "$CL_COMMON_CONF" ]] || die "CL_COMMON_CONF 指的文件不存在：$CL_COMMON_CONF"
    while IFS= read -r line || [[ -n "$line" ]]; do
      [[ -z "$line" || "$line" == \#* ]] && continue
      [[ "$line" =~ ^(JDY2_[A-Z0-9_]+)=[^[:space:]]*$ ]] || die "$CL_COMMON_CONF 里有不合规的行（要 JDY2_键=值，值里没有空格、后面不跟注释）：${line%%=*}"
      k=${BASH_REMATCH[1]}
      case "$k" in
        *PASS*|*SECRET*|*TOKEN*|*_KEY|*_KEY_*|*APPSECRET*) die "$CL_COMMON_CONF 里的 $k 像是密钥：密钥由人直接写到任务机的 /opt/jdy2/jdy2.conf，不放在这台电脑上" ;;
        JDY2_ROLES|JDY2_BIND_ADDR|JDY2_APP_HOSTS|JDY2_WORKER_HOST|JDY2_DB_HOST|JDY2_EDGE_HOST|JDY2_DOMAIN|JDY2_PUBLIC_BASE) die "$CL_COMMON_CONF 里不要写 $k：它由 cluster.conf 决定" ;;
      esac
      printf '%s\n' "$line"
    done < "$CL_COMMON_CONF"
  fi
}

# ssh_opts：ssh 的公共选项，放进全局数组 SSH_BASE。
ssh_opts() {
  SSH_BASE=(ssh -o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=30 -o ServerAliveCountMax=6 -o "StrictHostKeyChecking=$CL_SSH_STRICT")
  [[ -z "$CL_SSH_KEY" ]] || SSH_BASE+=(-i "$CL_SSH_KEY" -o IdentitiesOnly=yes)
  [[ -z "$CL_KNOWN_HOSTS" ]] || SSH_BASE+=(-o "UserKnownHostsFile=$CL_KNOWN_HOSTS")
  [[ -z "$CL_SSH_BIND" ]] || SSH_BASE+=(-b "$CL_SSH_BIND")
  PROXY=$(printf '%q ' "${SSH_BASE[@]}" -p "$CL_EDGE_SSH_PORT" -W '%h:%p' "$CL_EDGE_SSH")
}

# rsh <内网IP> <命令>：在那台机器上跑一条命令。入口机直接连，别的机器经入口机跳转。标准输入、输出原样接过去。
rsh() {
  local ip="$1"; shift
  if [[ "$ip" == "$CL_EDGE" ]]; then
    "${SSH_BASE[@]}" -p "$CL_EDGE_SSH_PORT" "$CL_EDGE_SSH" "$@"
  else
    "${SSH_BASE[@]}" -p "$CL_SSH_PORT" -o "ProxyCommand=$PROXY" "$CL_SSH_USER@$ip" "$@"
  fi
}

# steps_of <段名>：cluster.steps 里这一段的步骤，一行一个（去掉注释和空行，@DOMAIN@ 换成域名）。
steps_of() {
  local want="$1" sec="" line
  [[ -f "$STEPS_FILE" ]] || die "没有 $STEPS_FILE"
  while IFS= read -r line || [[ -n "$line" ]]; do
    line=${line%$'\r'}
    [[ -z "$line" || "$line" == \#* ]] && continue
    if [[ "$line" =~ ^\[([a-z]+)\]$ ]]; then sec=${BASH_REMATCH[1]}; continue; fi
    [[ "$sec" == "$want" ]] && printf '%s\n' "${line//@DOMAIN@/$CL_DOMAIN}"
  done < "$STEPS_FILE"
  return 0
}

# run_step <内网IP> <步骤>：在那台机器上跑 /opt/jdy2/bin 里的一个脚本（步骤 = [名字=值 …] 脚本名 [参数 …]）。
# 输出进日志文件；失败时显示日志的末尾并返回 1。
run_step() {
  local ip="$1" line="$2" envs="" script log t0 re='^[A-Za-z0-9 ._/:=@-]+$'
  [[ "$line" =~ $re ]] || die "cluster.steps 里这一步有不允许的字符：$line"
  # shellcheck disable=SC2086
  set -- $line
  while [[ "$1" =~ ^[A-Z_][A-Z0-9_]*= ]]; do envs="$envs $1"; shift; done
  script="$1"; shift
  [[ "$script" =~ ^[A-Za-z0-9._-]+\.sh$ ]] || die "cluster.steps 里这一步不是脚本名：$line"
  STEP_N=$((STEP_N + 1))
  log="$LOGDIR/$(printf '%03d' "$STEP_N")-$ip-${script%.sh}.log"
  t0=$(date +%s)
  printf '\033[1;36m[cluster]\033[0m   [%s] %s … ' "$ip" "$line" >&2
  if rsh "$ip" "cd $BIN && env$envs bash ./$script $*" > "$log" 2>&1 < /dev/null; then
    printf '好（%s 秒）\n' "$(( $(date +%s) - t0 ))" >&2
    grep -hE '^\[jdy2\].*(提醒|注意|WARN)|JDY2_[0-9A-Z_]+_DONE_WITH_WARNINGS' "$log" 2>/dev/null | head -5 >&2 || true
    return 0
  fi
  printf '失败\n' >&2
  tail -20 "$log" >&2
  warn "   完整输出：$log"
  return 1
}

# run_steps <内网IP> <段名> [要跳过的脚本名…]：依次跑这一段的步骤，哪一步失败就停。
run_steps() {
  local ip="$1" sec="$2" skip line s w
  shift 2
  skip=" $* "
  while IFS= read -r line; do
    # 这一步的脚本名 = 去掉前面 名字=值 以后的第一个词
    s=""
    for w in $line; do case "$w" in [A-Z_]*=*) ;; *) s=$w; break ;; esac; done
    case "$skip" in *" $s "*) continue ;; esac
    if ! run_step "$ip" "$line"; then
      # 头一回装时上游 company-service 在空库上建表会失败：用仓库里的表结构种子先建出来，再跑一遍 03（部署文档第 5.4 节 3b）
      if [[ "$s" == 03-backend.sh && "$ip" == "$MASTER" && "$CMD" == init ]]; then
        warn "   03 没过：按部署文档先跑 03b-company-bootstrap.sh，再重跑 03"
        run_step "$ip" "03b-company-bootstrap.sh" && run_step "$ip" "$line" && continue
      fi
      die "[$ip] $line 没过，停在这里。修好以后：cluster.sh $CMD --from $PHASE_NOW"
    fi
  done < <(steps_of "$sec")
}

# pipe_hosts <源机> <源命令> <目标机> <目标命令> <说明>：ssh 源机 源命令 | ssh 目标机 目标命令。两头的说明文字进日志。
pipe_hosts() {
  local a="$1" ca="$2" b="$3" cb="$4" what="$5" log
  STEP_N=$((STEP_N + 1))
  log="$LOGDIR/$(printf '%03d' "$STEP_N")-$a-to-$b.log"
  printf '\033[1;36m[cluster]\033[0m   [%s → %s] %s … ' "$a" "$b" "$what" >&2
  if rsh "$a" "$ca" 2>> "$log" < /dev/null | rsh "$b" "$cb" >> "$log" 2>&1; then
    printf '好\n' >&2
  else
    printf '失败\n' >&2; tail -12 "$log" >&2
    die "[$a → $b] $what 没过（日志 $log）。修好以后：cluster.sh $CMD --from $PHASE_NOW"
  fi
}

# sync_code <内网IP>：放代码的机器上把 /opt/jdy2/src 里的服务代码、overlay 同步到运行位置（sync-src.sh 全量）。
# 不在放代码那一步一起做：新代码要等库的结构更新完（任务机那一轮）才换到应用机上，换早了就是「新代码跑在旧的表结构上」。
sync_code() {
  local ip="$1" log
  STEP_N=$((STEP_N + 1))
  log="$LOGDIR/$(printf '%03d' "$STEP_N")-$ip-sync-src.log"
  printf '\033[1;36m[cluster]\033[0m   [%s] 代码同步到运行位置 … ' "$ip" >&2
  if rsh "$ip" "bash /opt/jdy2/src/server/sync-src.sh" > "$log" 2>&1 < /dev/null; then printf '好\n' >&2
  else printf '失败\n' >&2; tail -12 "$log" >&2; die "[$ip] 代码同步没过（日志 $log）。修好以后：cluster.sh $CMD --from $PHASE_NOW"; fi
}

# push_src <内网IP>：把要发布的提交放到那台的 /opt/jdy2/src（旧的改名 src.prev-<时间>，留最近 3 份），并把脚本同步到 /opt/jdy2/bin。
# 服务代码这时还不换（见 sync_code）。放代码的机器拿整个仓库；数据库机、入口机只拿 server/（脚本）。
push_src() {
  local ip="$1" paths=""
  is_code "$ip" || paths="server"
  # 卫星机多带帧印自己的代码（35-jianji.sh 从 /opt/jdy2/src/jianji 同步）
  if [[ -n "$paths" && -n "$CL_ZHENYIN" && "$ip" == "$CL_ZHENYIN" ]]; then paths="server jianji"; fi
  STEP_N=$((STEP_N + 1))
  local log="$LOGDIR/$(printf '%03d' "$STEP_N")-$ip-src.log"
  printf '\033[1;36m[cluster]\033[0m   [%s] 放代码 %s%s … ' "$ip" "$REV" "${paths:+（只有 $paths）}" >&2
  # shellcheck disable=SC2086
  if git -C "$REPO" archive --format=tar "$REV" $paths | gzip -c | rsh "$ip" "set -e; umask 022; mkdir -p /opt/jdy2; cd /opt/jdy2; rm -rf src.new; mkdir src.new; tar -xzf - -C src.new; printf '%s\n' '$REV' > src.new/.jdy2-release; if [ -d src ]; then mv src src.prev-$TS; fi; mv src.new src; ls -d src.prev-* 2>/dev/null | sort | head -n -3 | xargs -r rm -rf; command -v rsync >/dev/null 2>&1 || { apt-get update -q >/dev/null; DEBIAN_FRONTEND=noninteractive apt-get install -y -q rsync >/dev/null; }; bash /opt/jdy2/src/server/sync-src.sh bin" > "$log" 2>&1; then
    printf '好\n' >&2
  else
    printf '失败\n' >&2; tail -12 "$log" >&2; die "[$ip] 放代码没过（日志 $log）"
  fi
}

# merge_conf <内网IP>：把 conf_for 的键写进那台的 /opt/jdy2/jdy2.conf（同名的键换掉，别的键不动；文件 600）。这些键里没有密钥。
merge_conf() {
  local ip="$1"
  conf_for "$ip" | rsh "$ip" 'set -e; umask 077; mkdir -p /opt/jdy2; f=/opt/jdy2/jdy2.conf; touch "$f"; chmod 600 "$f"; n=$(mktemp /opt/jdy2/.jdy2conf.XXXXXX); t=$(mktemp /opt/jdy2/.jdy2conf.XXXXXX); cat > "$n"; keys=$(cut -d= -f1 "$n" | paste -sd"|"); test -n "$keys"; grep -vE "^($keys)=" "$f" > "$t" || true; cat "$n" >> "$t"; cat "$t" > "$f"; rm -f "$t" "$n"' \
    || die "[$ip] 写 jdy2.conf 的拓扑键失败"
}

# ---- 各阶段 -------------------------------------------------------------------------------------

# phase_push：每台机器写拓扑键、放代码、换上这一版的脚本（服务代码到各机自己那一轮才换，见 sync_code）。
# 回滚时不放新代码，而是把 src 换回上一版。
phase_push() {
  local ip
  for ip in $HOSTS; do
    merge_conf "$ip"
    if [[ "$CMD" == rollback ]]; then
      rsh "$ip" "set -e; cd /opt/jdy2; p=\$(ls -d src.prev-* 2>/dev/null | sort | tail -1); test -n \"\$p\" || { echo '没有 src.prev-*，退不了'; exit 1; }; mv src src.rolledback-$TS; mv \"\$p\" src; bash /opt/jdy2/src/server/sync-src.sh bin >/dev/null; cat src/.jdy2-release 2>/dev/null || true" < /dev/null \
        | sed "s/^/[cluster]   [$ip] 换回：/" >&2 || die "[$ip] 换回上一版失败"
    else
      push_src "$ip"
    fi
  done
}

# phase_os：每台机器装系统软件包（00-os.sh）。只在 init 时做。
phase_os() {
  local ip
  for ip in $HOSTS; do run_step "$ip" "00-os.sh" || die "[$ip] 00-os.sh 没过。修好以后：cluster.sh $CMD --from os"; done
}

# phase_backup：发布、回滚前先备份（数据库机备全部库，任务机备配置和密钥）。init 时还没有东西可备，跳过。
phase_backup() {
  if [[ "$CMD" == init ]]; then return 0; fi
  if (( NO_BACKUP )); then warn "按 --no-backup 跳过备份"; return 0; fi
  run_step "$CL_DB" "backup.sh" || die "数据库机备份没过：不往下发布。确实要跳过用 --no-backup"
  [[ "$MASTER" == "$CL_DB" ]] || run_step "$MASTER" "backup.sh" || die "任务机备份没过：不往下发布"
}

# phase_db：数据库机。
phase_db() { run_steps "$CL_DB" db; }

# phase_master：任务机——先拿到数据库机生成的口令，再跑整套。上游代码只在 init / --upstream 时更新。
phase_master() {
  local skip=""
  if [[ "$MASTER" != "$CL_DB" ]]; then
    pipe_hosts "$CL_DB" "$BIN/cluster-secrets.sh export-db" "$MASTER" "$BIN/cluster-secrets.sh import" "库的管理口令、Redis 口令"
  fi
  if [[ "$CMD" == init || "$UPSTREAM" == 1 ]]; then
    rsh "$MASTER" "test -s /opt/jdy2/.gitee-credentials" < /dev/null \
      || die "任务机上没有 /opt/jdy2/.gitee-credentials（取上游代码的码云凭据，600）：由人放上去，再 cluster.sh $CMD --from master"
  else
    skip="02-clone.sh"
  fi
  sync_code "$MASTER"
  run_steps "$MASTER" code $skip
}

# phase_apps：其余应用机——上游代码、密钥包、前端产物从任务机带过来，再跑整套（02 它自己会跳过）。一台一台做。
phase_apps() {
  local ip
  for ip in $APPS_REST; do
    say "  应用机 $ip"
    sync_code "$ip"
    pipe_hosts "$MASTER" "$BIN/cluster-sync.sh pack upstream" "$ip" "$BIN/cluster-sync.sh unpack upstream" "上游后端代码"
    pipe_hosts "$MASTER" "$BIN/cluster-secrets.sh export" "$ip" "$BIN/cluster-secrets.sh import" "密钥包"
    pipe_hosts "$MASTER" "$BIN/cluster-sync.sh pack static" "$ip" "$BIN/cluster-sync.sh unpack static" "前端产物"
    run_steps "$ip" code 02-clone.sh
  done
  phase_sat
}

# phase_sat：卫星机（帧印单拆出去的那台，cluster.conf 的 CL_ZHENYIN）。它不放整套代码、不收整包，只拿帧印那几个键再装帧印。
# 帧印的平台租户（35-jianji.sh init-tenant）是头一回装完以后由人做一次的事，做法见发布说明；这里不替人做。
phase_sat() {
  if [[ -z "$CL_ZHENYIN" ]] || is_code "$CL_ZHENYIN"; then return 0; fi
  say "  卫星机 $CL_ZHENYIN（帧印）"
  pipe_hosts "$MASTER" "$BIN/cluster-secrets.sh export-keys JDY2_ZHENYIN_ JDY2_PROMO_ZHENYIN_" "$CL_ZHENYIN" "$BIN/cluster-secrets.sh import" "帧印的那几个键"
  run_steps "$CL_ZHENYIN" sat
}

# phase_edge：入口机——内网证书、前端产物从任务机带过来，再做 nginx 入口。入口机同时是应用机 / 任务机时，前面已经做过了。
phase_edge() {
  if is_code "$CL_EDGE"; then say "  入口机也是放代码的机器：入口已经在前面做了"; return 0; fi
  pipe_hosts "$MASTER" "$BIN/cluster-secrets.sh export-cert" "$CL_EDGE" "$BIN/cluster-secrets.sh import" "内网证书"
  pipe_hosts "$MASTER" "$BIN/cluster-sync.sh pack static" "$CL_EDGE" "$BIN/cluster-sync.sh unpack static" "前端产物"
  run_steps "$CL_EDGE" edge
}

# phase_finish：每台机器装备份任务、加固、防火墙。入口机放最后（它的防火墙规则里有登录用的那一条）。
phase_finish() {
  local ip
  for ip in $HOSTS; do run_steps "$ip" finish; done
}

# verify_all：比各机的密钥指纹（不是值）和代码 / 前端产物的版本；有对不上的返回 1。
verify_all() {
  local ip bad=0 base other diff
  mkdir -p "$LOGDIR/verify"
  for ip in $HOSTS; do
    rsh "$ip" "$BIN/cluster-secrets.sh verify" < /dev/null > "$LOGDIR/verify/$ip.fp" 2>/dev/null || { warn "  [$ip] 取不到密钥指纹"; bad=1; }
    rsh "$ip" "$BIN/cluster-sync.sh stamp" < /dev/null > "$LOGDIR/verify/$ip.stamp" 2>/dev/null || { warn "  [$ip] 取不到版本记号"; bad=1; }
  done
  base="$LOGDIR/verify/$MASTER.fp"
  for ip in $HOSTS; do
    [[ "$ip" == "$MASTER" ]] && continue
    other="$LOGDIR/verify/$ip.fp"
    # 这台有的每一项（除「已导入」记号）任务机上都该有一模一样的一行；应用机还要反过来：任务机有的它都得有
    diff=$(grep -v '^mark:' "$other" | grep -vxFf "$base" | cut -d' ' -f1 | tr '\n' ' ' || true)
    if is_code "$ip"; then
      diff="$diff$(grep -vE '^(mark|dbkey):' "$base" | grep -vxFf "$other" | cut -d' ' -f1 | tr '\n' ' ' || true)"
      grep -q '^mark:imported yes' "$other" || { warn "  [$ip] 还没导入过密钥包"; bad=1; }
    fi
    if [[ -n "${diff// /}" ]]; then warn "  [$ip] 和任务机对不上的项：$diff"; bad=1; else say "  [$ip] 密钥和任务机一致（$(grep -vc '^mark:' "$other") 项）"; fi
  done
  # 版本：各机的 src 一样；放代码的机器上游提交一样；有前端产物的机器产物一样
  local msrc mup mst s
  msrc=$(grep -o 'src=[^ ]*' "$LOGDIR/verify/$MASTER.stamp" || true)
  mup=$(grep -o 'upstream=[^ ]*' "$LOGDIR/verify/$MASTER.stamp" || true)
  mst=$(tr ' ' '\n' < "$LOGDIR/verify/$MASTER.stamp" | grep '/dist=' | sort | tr '\n' ' ' || true)
  say "  任务机：$msrc $mup $mst"
  for ip in $HOSTS; do
    [[ "$ip" == "$MASTER" ]] && continue
    s="$LOGDIR/verify/$ip.stamp"
    [[ "$(grep -o 'src=[^ ]*' "$s" || true)" == "$msrc" ]] || { warn "  [$ip] 代码版本和任务机不一样：$(grep -o 'src=[^ ]*' "$s" || echo 无)"; bad=1; }
    if is_code "$ip"; then
      [[ "$(grep -o 'upstream=[^ ]*' "$s" || true)" == "$mup" ]] || { warn "  [$ip] 上游代码的提交和任务机不一样"; bad=1; }
    fi
    if is_code "$ip" || [[ "$ip" == "$CL_EDGE" ]]; then
      [[ "$(tr ' ' '\n' < "$s" | grep '/dist=' | sort | tr '\n' ' ' || true)" == "$mst" ]] || { warn "  [$ip] 前端产物和任务机不一样（cluster.sh static 重新分发）"; bad=1; }
    fi
  done
  return $bad
}

# phase_health：各机跑 health.sh（输出进日志并显示），再比密钥指纹和版本，最后从这台电脑访问一次公网入口。
phase_health() {
  local ip bad=0 code
  for ip in $HOSTS; do
    say "  ---- $ip（$(roles_of "$ip")）"
    if rsh "$ip" "bash $BIN/health.sh" < /dev/null > "$LOGDIR/health-$ip.log" 2>&1; then :; else warn "  [$ip] health.sh 返回了非 0"; bad=1; fi
    sed "s/^/    /" "$LOGDIR/health-$ip.log" >&2
  done
  say "  ---- 各机之间"
  verify_all || bad=1
  if command -v curl >/dev/null 2>&1; then
    code=$(curl -s -o /dev/null -m 15 -w '%{http_code}' "https://$CL_DOMAIN/" || true)
    say "  从这台电脑访问 https://$CL_DOMAIN/ → ${code:-连不上}"
    [[ "$code" == 200 ]] || bad=1
  fi
  if (( bad )); then warn "健康检查有没过的项（见上；各机的输出在 $LOGDIR/）"; return 1; fi
  say "健康检查全过"
}

# do_check：只读的预检。
do_check() {
  local ip out
  printf '%-15s %-18s %s\n' 内网地址 角色 情况
  for ip in $HOSTS; do
    out=$(rsh "$ip" ". /etc/os-release; a=\$(ip -4 -o addr show | grep -c ' $ip/' || true); net=-; if command -v curl >/dev/null 2>&1; then net=\$(curl -s -o /dev/null -m 6 -w '%{http_code}' https://gitee.com/ || true); fi; echo \"\$PRETTY_NAME | 本机有这个地址=\$a | 时区=\$(timedatectl show -p Timezone --value 2>/dev/null) | 时钟=\$(date +%s) | 核=\$(nproc) 内存=\$(awk '/MemTotal/{print int(\$2/1048576)}' /proc/meminfo)G | 出网=\$net | uid=\$(id -u)\"" < /dev/null 2>&1) || out="连不上：$out"
    printf '%-15s %-18s %s\n' "$ip" "$(roles_of "$ip")" "$out"
  done
  printf '这台电脑的时钟=%s；期望的时区=%s。放代码的机器要能出网（出网=200 一类），数据库机可以不出网。\n' "$(date +%s)" "$CL_TIMEZONE"
}

# ---- 入口 ---------------------------------------------------------------------------------------
CMD=${1:-}; [[ -n "$CMD" ]] && shift
FROM=""; ONLY=""; REV=""; NO_BACKUP=0; UPSTREAM=0; REPLACE=0; ARGS=()
while (( $# )); do
  case "$1" in
    --replace) REPLACE=1; shift ;;
    --from) FROM="$2"; shift 2 ;;
    --only) ONLY="$2"; shift 2 ;;
    --rev) REV="$2"; shift 2 ;;
    --no-backup) NO_BACKUP=1; shift ;;
    --upstream) UPSTREAM=1; shift ;;
    *) ARGS+=("$1"); shift ;;
  esac
done
case "$CMD" in
  ""|-h|--help|help) sed -n '2,23p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 0 ;;
esac
load_conf
ssh_opts
TS=$(date +%Y%m%d-%H%M%S)
STEP_N=0; PHASE_NOW=""

case "$CMD" in
  conf)
    for ip in ${ARGS[0]:-$HOSTS}; do printf '# ---- %s（%s）\n' "$ip" "$(roles_of "$ip")"; conf_for "$ip"; done
    exit 0 ;;
  check) do_check; exit 0 ;;
  run)
    target=${ARGS[0]:-}; [[ -n "$target" && ${#ARGS[@]} -ge 2 ]] || die "用法：cluster.sh run <内网IP|all> <命令…>"
    cmdline="${ARGS[*]:1}"
    if [[ "$target" == all ]]; then list=$HOSTS; else list=$target; fi
    rc=0
    for ip in $list; do
      case " $HOSTS " in *" $ip "*) ;; *) die "$ip 不在 cluster.conf 的机器里" ;; esac
      printf '==== %s（%s）\n' "$ip" "$(roles_of "$ip")"
      rsh "$ip" "$cmdline" < /dev/null || rc=1
    done
    exit $rc ;;
esac

LOGDIR="$PWD/cluster-logs/$TS-$CMD"
mkdir -p "$LOGDIR"; chmod 700 "$PWD/cluster-logs" "$LOGDIR" 2>/dev/null || true

case "$CMD" in
  verify)  if verify_all; then say "各机一致"; else die "有对不上的（见上）"; fi; exit 0 ;;
  health)  phase_health; exit $? ;;
  secrets)
    PHASE_NOW=master
    [[ "$MASTER" == "$CL_DB" ]] || pipe_hosts "$CL_DB" "$BIN/cluster-secrets.sh export-db" "$MASTER" "$BIN/cluster-secrets.sh import" "库的管理口令、Redis 口令"
    imp="$BIN/cluster-secrets.sh import"
    if (( REPLACE )); then imp="env JDY2_SECRETS_ENV_REPLACE=1 $imp"; fi
    for ip in $APPS_REST; do pipe_hosts "$MASTER" "$BIN/cluster-secrets.sh export" "$ip" "$imp" "密钥包$( (( REPLACE )) && echo '（各服务的 .env 整份换成任务机的）')"; done
    is_code "$CL_EDGE" || pipe_hosts "$MASTER" "$BIN/cluster-secrets.sh export-cert" "$CL_EDGE" "$BIN/cluster-secrets.sh import" "内网证书"
    if [[ -n "$CL_ZHENYIN" ]] && ! is_code "$CL_ZHENYIN"; then
      pipe_hosts "$MASTER" "$BIN/cluster-secrets.sh export-keys JDY2_ZHENYIN_ JDY2_PROMO_ZHENYIN_" "$CL_ZHENYIN" "$BIN/cluster-secrets.sh import" "帧印的那几个键"
    fi
    if (( REPLACE )); then warn "应用机上各服务的 .env 现在是任务机的那一份（地址还是任务机的）：马上跑 cluster.sh release --from apps，让各机把地址改回自己的"
    else warn "密钥变了的话，各机要重跑安装脚本才用得上：cluster.sh release --from master"; fi
    exit 0 ;;
  static)
    PHASE_NOW=apps
    for ip in $APPS_REST; do pipe_hosts "$MASTER" "$BIN/cluster-sync.sh pack static" "$ip" "$BIN/cluster-sync.sh unpack static" "前端产物"; done
    is_code "$CL_EDGE" || pipe_hosts "$MASTER" "$BIN/cluster-sync.sh pack static" "$CL_EDGE" "$BIN/cluster-sync.sh unpack static" "前端产物"
    exit 0 ;;
  init|release|rollback) ;;
  *) die "不认识的子命令 $CMD（cluster.sh help 看用法）" ;;
esac

# init / release / rollback：按阶段走
[[ -z "$FROM" || " $PHASES " == *" $FROM "* ]] || die "--from 后面要是阶段名：$PHASES"
[[ -z "$ONLY" || " $PHASES " == *" $ONLY "* ]] || die "--only 后面要是阶段名：$PHASES"
if [[ "$CMD" != rollback ]]; then
  REV=$(git -C "$REPO" rev-parse --short=12 "${REV:-HEAD}") || die "取不到要发布的提交"
  [[ -z "$(git -C "$REPO" status --porcelain 2>/dev/null | head -1)" ]] || warn "工作区有没提交的改动：发布的是提交 $REV，不含这些改动"
else
  REV="上一版"
fi
say "$CMD：$REV → $(echo "$HOSTS" | wc -w | tr -d ' ') 台（$HOSTS）；任务机 $MASTER；日志 $LOGDIR"
started=0; [[ -z "$FROM" ]] && started=1
for PHASE_NOW in $PHASES; do
  [[ "$PHASE_NOW" == "$FROM" ]] && started=1
  (( started )) || continue
  [[ -z "$ONLY" || "$ONLY" == "$PHASE_NOW" ]] || continue
  [[ "$PHASE_NOW" == os && "$CMD" != init ]] && continue
  say "阶段 $PHASE_NOW"
  "phase_$PHASE_NOW"
done
say "$CMD 完成（$REV）"
