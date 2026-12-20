#!/usr/bin/env bash
# firewall：按这台机器的角色写防火墙规则（ufw）。幂等，可反复跑；harden.sh 在多机布局下末尾会调它。
#   firewall.sh            写规则并启用
#   firewall.sh --dry-run  只打印会放行什么，不动防火墙
#   firewall.sh --status   只看现在的状态（health.sh / harden.sh --check 用），没启用时退出码 1
#
# 什么时候生效：
#   · 多机布局（JDY2_ROLES 不是四个角色都有）默认生效；jdy2.conf 写 JDY2_FIREWALL=0 可以关掉（比如机房另有安全组，不想两处管）。
#   · 单机布局默认不动防火墙（和改造前一样）；想在单机上也用，jdy2.conf 写 JDY2_FIREWALL=1。
#
# 规则（进来的默认全拒，只放行下面这些；出去的默认放行，数据库机例外）：
#   入口机      80、443 对所有人；SSH 只对 JDY2_ADMIN_CIDRS（管理员的出口地址，逗号分隔；没写 = 对所有人并给出警告）
#   应用机 / 任务机 / 卫星机
#               内网入口端口（JDY2_INNER_PORT，默认 443）← 入口机、别的放代码的机器
#               服务端口（网关 8081、各服务 9200～9299，含消息中心、二维码、MQTT、帧印）← 别的放代码的机器、卫星机
#               SSH ← 入口机（跳板）
#   数据库机    3306 / 27017 / 5432 / Redis ← 放代码的机器、卫星机；SSH ← 入口机
#               出去的默认拒绝，只放行：内网各机、DNS、NTP，配了异地备份（JDY2_BACKUP_REMOTE）时再加 443
#               （要临时装包、打补丁：jdy2.conf 写 JDY2_FW_DB_OUT=open 重跑，做完去掉再重跑）
#   一台机器有几个角色就把几份规则合起来。同一台机器自己连自己走 127.0.0.1，不受防火墙管。
#
# 本脚本加过的规则记在 /opt/jdy2/run/firewall.rules（一行一条）；下次跑时先删掉不再需要的，再补上新的。别人手工加的规则不动。
# 防呆：启用之前会看「现在这条 SSH 连接的来源地址」在不在放行名单里，不在就停下不启用（免得把自己关在外面）；
#       确认无误要硬来：JDY2_FW_FORCE=1 bash firewall.sh
# SSH 端口取 jdy2.conf 的 JDY2_SSH_PORT，没写就取 sshd 现在听的端口。本脚本不改 sshd 的端口（改端口见部署说明）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=${1:-apply}
case "$MODE" in apply|--dry-run|--status) ;; *) die "用法：$0 [--dry-run|--status]" ;; esac

FW_STATE=$JDY2_ROOT/run/firewall.rules
FW_ON=$(_mh_conf JDY2_FIREWALL)
if [[ -z "$FW_ON" ]]; then if is_single_host; then FW_ON=0; else FW_ON=1; fi; fi

# fw_status：ufw 现在是不是启用的；打印一行状态。没启用返回 1。
fw_status() {
  local s
  command -v ufw >/dev/null 2>&1 || { echo "防火墙：没有装 ufw"; return 1; }
  s=$(ufw status 2>/dev/null | head -1 || true)
  echo "防火墙：$s；本脚本管的规则 $( [[ -f "$FW_STATE" ]] && grep -c . "$FW_STATE" || echo 0 ) 条"
  [[ "$s" == "Status: active" ]]
}
if [[ "$MODE" == --status ]]; then
  if [[ "$FW_ON" != 1 ]]; then echo "防火墙：这台不由 firewall.sh 管（单机布局，或 JDY2_FIREWALL=0）"; exit 0; fi
  fw_status; exit $?
fi
if [[ "$FW_ON" != 1 ]]; then
  log "防火墙：这台不由 firewall.sh 管（单机布局默认不动；要用在 jdy2.conf 写 JDY2_FIREWALL=1）"
  exit 0
fi

# ---- 算出要放行什么 -----------------------------------------------------------------------------
# fw_cidr_ok <值>：是 IPv4 地址或 IPv4 网段（a.b.c.d/n）时返回 0。
fw_cidr_ok() { [[ "$1" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}(/[0-9]{1,2})?$ ]]; }

# fw_ssh_ports：SSH 端口，空格分隔。
fw_ssh_ports() {
  local p
  p=$(_mh_conf JDY2_SSH_PORT)
  if [[ -z "$p" ]]; then p=$(sshd -T 2>/dev/null | awk '$1=="port"{print $2}' | sort -un | paste -sd' ' || true); fi
  printf '%s' "${p:-22}"
}

# fw_sat_hosts：卫星机的内网地址（jdy2.conf 里所有 JDY2_SVC_HOST_<服务> 指到的、又不是应用机 / 任务机的地址），一行一个。
fw_sat_hosts() {
  local k v
  [[ -f "$JDY2_CONF" ]] || return 0
  while IFS='=' read -r k v; do
    v=${v// /}
    [[ -n "$v" && ",$JDY2_APP_HOSTS,$JDY2_WORKER_HOST," != *",$v,"* ]] && printf '%s\n' "$v"
  done < <(grep -E '^JDY2_SVC_HOST_[A-Z0-9_]+=' "$JDY2_CONF" 2>/dev/null || true)
  return 0
}

# fw_code_peers：会来连这台机器的「放代码的机器」= 应用机 + 任务机 + 卫星机，去掉本机，去重，一行一个。
fw_code_peers() {
  local h seen=" $JDY2_BIND_ADDR 127.0.0.1 "
  for h in ${JDY2_APP_HOSTS//,/ } $JDY2_WORKER_HOST $(fw_sat_hosts); do
    [[ "$seen" == *" $h "* ]] && continue
    seen+="$h "
    printf '%s\n' "$h"
  done
}

RULES=()          # 每条是 ufw 的参数（不带 comment），如：allow from 10.0.0.2 to any port 443 proto tcp
SSH_FROM=()       # SSH 放行的来源（防呆用）
# fw_add <ufw 参数...>：登记一条规则（去重）。
fw_add() {
  local r="$*" x
  for x in "${RULES[@]:-}"; do [[ "$x" == "$r" ]] && return 0; done
  RULES+=("$r")
}

SSH_PORTS=$(fw_ssh_ports)
REDIS_PORT=$(_mh_conf JDY2_REDIS_PORT); REDIS_PORT=${REDIS_PORT:-6379}
ADMIN=$(_mh_conf JDY2_ADMIN_CIDRS)
SVC_PORTS="$GW_PORT,9200:9299"

# 1) SSH
if has_role edge; then
  if [[ -n "$ADMIN" ]]; then
    for c in ${ADMIN//,/ }; do
      fw_cidr_ok "$c" || die "jdy2.conf 的 JDY2_ADMIN_CIDRS 只能是 IPv4 地址或网段（现在有 $c）"
      for p in $SSH_PORTS; do fw_add allow from "$c" to any port "$p" proto tcp; done
      SSH_FROM+=("$c")
    done
  else
    warn "jdy2.conf 没写 JDY2_ADMIN_CIDRS：入口机的 SSH 对所有来源开放。写上管理员的出口地址（逗号分隔）后重跑"
    for p in $SSH_PORTS; do fw_add allow "$p/tcp"; done
    SSH_FROM+=("0.0.0.0/0")
  fi
fi
if ! is_single_host && ! has_role edge; then
  [[ -n "$JDY2_EDGE_HOST" ]] || die "jdy2.conf 没有 JDY2_EDGE_HOST（入口机的内网地址）：内网机器的 SSH 只放行它"
  for p in $SSH_PORTS; do fw_add allow from "$JDY2_EDGE_HOST" to any port "$p" proto tcp; done
  SSH_FROM+=("$JDY2_EDGE_HOST")
fi

# 2) 入口：80 / 443 对所有人；单机布局还有按 IP 访问的 5174
if has_role edge; then
  fw_add allow 80/tcp
  fw_add allow 443/tcp
  if is_single_host; then fw_add allow "$FRONT_PORT/tcp"; fi
fi

# 3) 放代码的机器、卫星机：内网入口端口 + 服务端口
if ! is_single_host && { code_host || is_satellite; }; then
  if code_host && ! has_role edge && [[ -n "$JDY2_EDGE_HOST" ]]; then
    fw_add allow from "$JDY2_EDGE_HOST" to any port "$JDY2_INNER_PORT" proto tcp
  fi
  for h in $(fw_code_peers); do
    if code_host && ! has_role edge; then fw_add allow from "$h" to any port "$JDY2_INNER_PORT" proto tcp; fi
    fw_add allow from "$h" to any port "$SVC_PORTS" proto tcp
  done
fi

# 4) 数据库机：四个库端口只对放代码的机器、卫星机
if ! is_single_host && has_role db; then
  for h in $(fw_code_peers); do
    fw_add allow from "$h" to any port "3306,27017,5432,$REDIS_PORT" proto tcp
  done
fi

# 5) 数据库机出去的方向（只有「纯」数据库机才收紧；和应用合在一台的要出网调模型、发短信）
DB_OUT=$(_mh_conf JDY2_FW_DB_OUT); DB_OUT=${DB_OUT:-closed}
OUT_DENY=0
if ! is_single_host && has_role db && ! code_host && ! has_role edge && [[ "$DB_OUT" != open ]]; then
  OUT_DENY=1
  for h in $(fw_code_peers) $JDY2_EDGE_HOST; do fw_add allow out to "$h"; done
  fw_add allow out 53
  fw_add allow out 123/udp
  if [[ -n "$(_mh_conf JDY2_BACKUP_REMOTE)" ]]; then fw_add allow out 443/tcp; fi
fi

# ---- 只打印 -------------------------------------------------------------------------------------
log "防火墙规则（角色 $JDY2_ROLES，内网地址 ${JDY2_BIND_ADDR:-未写}）：进来的默认拒绝；出去的默认$( ((OUT_DENY)) && echo 拒绝 || echo 放行)"
for r in "${RULES[@]}"; do echo "   ufw $r"; done
if [[ "$MODE" == --dry-run ]]; then
  if command -v ufw >/dev/null 2>&1; then
    # ufw 自己的 --dry-run 只校验写法、不改任何东西
    for r in "${RULES[@]}"; do
      # shellcheck disable=SC2086
      ufw --dry-run $r >/dev/null 2>&1 || warn "   ufw 不认这条写法：$r"
    done
  fi
  echo JDY2_FIREWALL_DRYRUN_DONE
  exit 0
fi

# ---- 防呆：现在这条 SSH 连接还进得来吗 ---------------------------------------------------------------
# fw_ip_in <地址> <地址或网段>：地址在不在这个网段里（用 python3 的 ipaddress；没有 python3 时只认完全相同）。
fw_ip_in() {
  if command -v python3 >/dev/null 2>&1; then
    python3 -c 'import ipaddress,sys; sys.exit(0 if ipaddress.ip_address(sys.argv[1]) in ipaddress.ip_network(sys.argv[2], strict=False) else 1)' "$1" "$2" 2>/dev/null
  else
    [[ "$1" == "${2%/32}" ]]
  fi
}
me=${SSH_CONNECTION%% *}
if [[ -n "${SSH_CONNECTION:-}" && -n "$me" && "${JDY2_FW_FORCE:-0}" != 1 ]]; then
  ok=0
  for c in "${SSH_FROM[@]:-}"; do [[ -n "$c" ]] && fw_ip_in "$me" "$c" && ok=1; done
  (( ok )) || die "现在这条 SSH 连接来自 $me，不在放行名单（${SSH_FROM[*]:-空}）里：启用以后你就进不来了。入口机写对 JDY2_ADMIN_CIDRS、内网机器从入口机跳过来再跑；确认无误要硬来用 JDY2_FW_FORCE=1"
fi

# ---- 写规则 -------------------------------------------------------------------------------------
command -v ufw >/dev/null 2>&1 || die "没有 ufw（00-os.sh 会装；或 apt-get install -y ufw）"
guard_path "$FW_STATE"
mkdir -p "$(dirname "$FW_STATE")"
# 先删掉上次加过、这次不要了的
if [[ -f "$FW_STATE" ]]; then
  while IFS= read -r old; do
    [[ -n "$old" ]] || continue
    keep=0
    for r in "${RULES[@]}"; do [[ "$r" == "$old" ]] && keep=1; done
    if (( ! keep )); then
      # shellcheck disable=SC2086
      ufw delete $old >/dev/null 2>&1 && echo "   去掉旧规则：$old" || warn "   旧规则没删掉（可能已经不在）：$old"
    fi
  done < "$FW_STATE"
fi
ufw default deny incoming >/dev/null
if (( OUT_DENY )); then ufw default deny outgoing >/dev/null; else ufw default allow outgoing >/dev/null; fi
for r in "${RULES[@]}"; do
  # shellcheck disable=SC2086
  ufw $r comment jdy2 >/dev/null || die "ufw 加规则失败：$r"
done
printf '%s\n' "${RULES[@]}" > "$FW_STATE.tmp"; chmod 600 "$FW_STATE.tmp"; mv -f "$FW_STATE.tmp" "$FW_STATE"
ufw --force enable >/dev/null
fw_status || die "ufw 没启用起来"
echo JDY2_FIREWALL_DONE
