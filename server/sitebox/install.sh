#!/usr/bin/env bash
# 官网专用机：安装 / 检查 / 回滚 / 卸载。在官网机上用 root 跑；只支持 Ubuntu 24.04。
#   bash install.sh check          只检查这台机器能不能装，什么都不改
#   bash install.sh                安装或升级（先跑 check；可反复跑，结果一样）
#   bash install.sh confirm        防火墙有变化时，装完 5 分钟内重新登录一次再跑它；不跑就自动撤掉防火墙（防止把自己锁在外面）
#   bash install.sh status         健康检查
#   bash install.sh probe          外面连不上时分清是机房没放行，还是本机防火墙拦的
#   bash install.sh cert <证书> <私钥>   换掉 CDN 回源这一段用的证书（默认自签）
#   bash install.sh rollback       退回上一次安装之前的程序和配置（页面内容不动，由平台重新推）
#   bash install.sh uninstall --yes   卸载：程序、账号、页面、防火墙规则、我们装的软件包全部清掉
# 安装包里的 kit/ 由平台上的 43-sitebox-push.sh pack 生成：配置 + 两把公钥 + 转发目标的证书。都不是秘密，也都登录不了平台。
# 约定：凡是递归删除，一律写完整的绝对路径，不用变量拼（变量为空时会删错地方）。
set -euo pipefail
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
KIT=$HERE/kit
E=/etc/sitebox; O=/opt/sitebox; D=/srv/sitebox; BK=/var/backups/sitebox
UNITS="sitebox-clock.service sitebox-clock.timer sitebox-firewall.service sitebox-relay.service sitebox-applyd.service sitebox-activate.service sitebox-activate.path sitebox-activate.timer sitebox-health.service sitebox-health.timer"
PKGS="nginx nftables openssh-server python3 logrotate openssl ca-certificates curl unattended-upgrades"
log()  { printf '\033[1;36m[官网机]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[官网机]\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[官网机]\033[0m %s\n' "$*" >&2; exit 1; }
[[ "$(id -u)" == 0 ]] || die "要用 root 跑"
MODE=${1:-install}
export LC_ALL=C.UTF-8 DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a

conf() { sed -n "s/^$1=//p" "${2:-$E/sitebox.conf}" 2>/dev/null | tail -1; }
installed() { [[ -f $E/installed ]]; }
web_ports() { printf '%s\n%s\n' "$(conf HTTP_PORT "$@")" "$(conf HTTPS_PORT "$@")" | grep -vx 0 | paste -sd, -; }      # web_ports <配置文件>：开着的网站端口，逗号分隔
has_pkg() { [[ "$(dpkg-query -W -f='${db:Status-Status}' "$1" 2>/dev/null)" == installed ]]; }

# ---- 检查 ---------------------------------------------------------------------------------------
STOP=0
stop() { STOP=1; printf '  \033[1;31m停下\033[0m  %s\n' "$*"; }
good() { printf '  通过  %s\n' "$*"; }
hint() { printf '  提醒  %s\n' "$*"; }

check_kit() {
  local f=$KIT/sitebox.conf k
  for k in sitebox.conf sync.pub sign.pub relay-ca.pem; do [[ -s $KIT/$k ]] || { stop "安装包不完整：缺 kit/$k（在平台上用 43-sitebox-push.sh pack 重新生成）"; return; }; done
  # 配置只当数据读，不 source；每个值按格式核对
  if ! python3 -I - "$f" <<'PY'
import ipaddress, re, sys
c = {}
for l in open(sys.argv[1]):
    l = l.strip()
    if l and not l.startswith("#"):
        k, sep, v = l.partition("=")
        if not sep: sys.exit("  停下  配置里有看不懂的行：" + l[:60])
        c[k] = v
def ips(k, required=False):
    v = [x for x in c.get(k, "").split(",") if x]
    if required and not v: sys.exit("  停下  配置缺 " + k)
    for x in v:
        try: n = ipaddress.ip_network(x, strict=False)
        except ValueError: sys.exit("  停下  %s 里有不是 IP 的值：%s" % (k, x))
        if n.prefixlen == 0: sys.exit("  停下  %s 不能写成所有地址" % k)
if not re.fullmatch(r"[a-z0-9-]{1,32}", c.get("BOX_ID", "")): sys.exit("  停下  BOX_ID 只能是小写字母、数字、横线")
ips("PLATFORM_SSH_FROM", True); ips("ADMIN_SSH_FROM"); ips("PLATFORM_BLOCK"); ips("FORBID_NET"); ips("PROBE_FROM")
for x in c.get("PUBLIC_DNS", "").split(","):
    a, _, n = x.partition("#")
    try: ipaddress.ip_address(a)
    except ValueError: sys.exit("  停下  PUBLIC_DNS 写法不对：" + x)
    if not re.fullmatch(r"[a-z0-9.-]*", n): sys.exit("  停下  PUBLIC_DNS 写法不对：" + x)
if not re.fullmatch(r"(https?://[A-Za-z0-9./-]+)?", c.get("APT_MIRROR", "")): sys.exit("  停下  APT_MIRROR 写法不对")
for k in ("DNS_OVER_TLS", "SNI_STRICT"):
    if c.get(k) not in ("0", "1"): sys.exit("  停下  %s 只能是 0 或 1" % k)
if c.get("HTTP_PORT") == "0" and c.get("HTTPS_PORT") == "0": sys.exit("  停下  HTTP_PORT、HTTPS_PORT 不能都是 0")
try: ipaddress.IPv4Address(c.get("RELAY_IP", ""))
except ValueError: sys.exit("  停下  RELAY_IP 要写一个 IPv4 地址")
for k in ("HTTP_PORT", "HTTPS_PORT"):
    if not re.fullmatch(r"0|[1-9][0-9]{0,4}", c.get(k, "")): sys.exit("  停下  %s 要写数字" % k)
for k in ("RELAY_PORT", "RATE_PAGE", "BURST_PAGE", "INBOX_MB"):
    if not re.fullmatch(r"[1-9][0-9]{0,4}", c.get(k, "")): sys.exit("  停下  %s 要写数字" % k)
if not re.fullmatch(r"[a-z0-9.-]{4,100}", c.get("RELAY_NAME", "")): sys.exit("  停下  RELAY_NAME 写法不对")
if not re.fullmatch(r"X-[A-Za-z0-9-]{2,60}", c.get("REAL_IP_HEADER", "")): sys.exit("  停下  REAL_IP_HEADER 写法不对")
PY
  then STOP=1; return; fi
  for k in sync.pub sign.pub; do ssh-keygen -l -f "$KIT/$k" >/dev/null 2>&1 || stop "kit/$k 不是 ssh 公钥"; done
  if grep -rqE -e "-----BEGIN [A-Z ]*PRIVATE KEY" "$KIT"; then stop "安装包里有私钥：不该带到官网机上，请重新生成安装包"; fi
  (( STOP )) || good "安装包完整，里面没有私钥（官网机编号 $(conf BOX_ID "$f")）"
}

# check_net：只向外发普通请求看通不通，不改东西。不通的只提醒，不拦（装的时候会处理）
check_net() {
  local m off
  m=$(conf APT_MIRROR "$KIT/sitebox.conf")
  if [[ -n "$m" ]]; then
    if curl -sfI -m 10 -o /dev/null "$m/dists/noble/InRelease"; then good "软件源镜像能连：$m"; else hint "软件源镜像连不上：$m（装的时候要用；先查 DNS 和出网）"; fi
  fi
  off=$(python3 -I "$HERE/bin/sitebox-clock" --offset 2>/dev/null || echo x)
  if [[ "$(timedatectl show -p NTPSynchronized --value 2>/dev/null)" == yes ]]; then good "时间由 NTP 同步"
  elif [[ "$off" == x ]]; then hint "时间没有同步，也取不到网络时间"
  else hint "NTP 没同步（机房的 UDP 可能不通），和网络时间差 ${off} 秒；装完改用 https 对时"; fi
}

do_check() {
  local v p u l x used sshp hp
  log "检查这台机器"
  v=$(. /etc/os-release; echo "$ID $VERSION_ID")
  if [[ "$v" == "ubuntu 24.04" ]]; then good "系统是 Ubuntu 24.04"; else stop "只支持 Ubuntu 24.04，这台是 $v"; fi
  if [[ -d /run/systemd/system ]]; then good "systemd 在运行"; else stop "没有 systemd"; fi
  command -v python3 >/dev/null || { stop "没有 python3"; return; }
  check_kit
  x=$(df -BG --output=avail / | tail -1 | tr -dc 0-9)
  if (( x >= 10 )) || installed; then good "硬盘剩 ${x}G"; else stop "硬盘只剩 ${x}G，至少要 10G"; fi
  x=$(awk '/MemTotal/{print int($2/1024)}' /proc/meminfo)
  if (( x >= 900 )); then good "内存 ${x}M"; else stop "内存只有 ${x}M，至少要 1G"; fi
  if [[ -n "${SSH_CONNECTION:-}" ]]; then good "当前 SSH 来源 ${SSH_CONNECTION%% *}：装完会放行它"
  else hint "看不到当前 SSH 的来源（经 sudo 进来的用 sudo -E）：请确认配置里的 ADMIN_SSH_FROM 写了您的地址，不然装完可能登不上"; fi

  check_net
  if installed; then
    good "这台已经装过官网机（$(cat $O/VERSION 2>/dev/null || true)）：按升级处理"
    if [[ -f $KIT/sitebox.conf && -f $E/sitebox.conf && "$(conf BOX_ID)" != "$(conf BOX_ID "$KIT/sitebox.conf")" ]]; then stop "已装的编号是 $(conf BOX_ID)，安装包是给 $(conf BOX_ID "$KIT/sitebox.conf") 的"; fi
    return
  fi

  # 机器上有没有别的东西：有就停下，一样都不覆盖
  for p in nginx apache2 httpd caddy haproxy mysql-server mariadb-server postgresql redis-server mongodb-org php-fpm docker.io docker-ce podman tomcat10; do
    if has_pkg "$p"; then stop "已经装了 $p：官网机要用干净的机器"; fi
  done
  for p in /www/server /opt/jdy2 /opt/1panel /usr/local/nginx /home/wwwroot /usr/local/apache /etc/nginx "$O" "$D"; do
    if [[ -e $p ]]; then stop "已经有 $p：机器上有别的东西"; fi
  done
  for p in dockerd mysqld httpd php-fpm; do if command -v "$p" >/dev/null; then stop "机器上有 $p 程序"; fi; done
  if [[ -d /var/www/html && -n "$(ls -A /var/www/html 2>/dev/null)" ]]; then stop "/var/www/html 里有文件"; fi
  if [[ -n "$(ls -A /srv 2>/dev/null)" ]]; then stop "/srv 里有文件：$(ls /srv | head -3 | paste -sd' ')"; fi
  for u in sitebox-sync sitebox-apply sitebox-relay; do if id "$u" >/dev/null 2>&1; then stop "已经有账号 $u"; fi; done
  # 端口
  mkdir -p /run/sshd
  sshp=" $(sshd -T 2>/dev/null | awk '$1=="port"{print $2}' | paste -sd' ' || true) 22 "
  hp=" $(web_ports "$KIT/sitebox.conf" | tr ',' ' ') "
  used=0
  while read -r l; do
    [[ -n "$l" ]] || continue
    p=${l##*:}
    if [[ "$hp" != *" $p "* ]]; then
      case "$l" in 127.*|"[::1]"*|"[::ffff:127."*) [[ $p == 53 ]] || hint "本机内部有程序在听 $l（只在本机，不影响）"; continue ;; esac
      if [[ "$sshp" == *" $p "* || " ${SITEBOX_ACCEPT_PORTS:-} " == *" $p "* ]]; then continue; fi
    fi
    used=1; stop "端口 $l 已被占用：$(ss -Hltnp "sport = :$p" 2>/dev/null | grep -o 'users:.*' | head -1 | cut -c1-80 || true)"
  done < <(ss -Hltn | awk '{print $4}' | sort -u)
  (( used )) || good "网站端口$hp空着，也没有别的对外服务"
  # 已有的防火墙规则
  if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q "Status: active"; then stop "ufw 防火墙是开着的：先 ufw disable，规则由安装程序统一管"; fi
  if systemctl is-active --quiet firewalld; then stop "firewalld 在运行"; fi
  if command -v nft >/dev/null && nft -j list ruleset 2>/dev/null | grep -q '"rule"'; then stop "已经有防火墙规则（nft list ruleset 看）"; fi
  if sshd -T 2>/dev/null | grep -qE '^(allowusers|allowgroups) '; then stop "sshd 设了 AllowUsers / AllowGroups：同步账号会被挡，先处理"; fi
  if sshd -T 2>/dev/null | grep -q '^passwordauthentication yes'; then hint "这台还允许用密码登录 SSH。防火墙会只放行管理员的地址，但仍建议改成只用密钥"; fi
}

# ---- 安装 ---------------------------------------------------------------------------------------
# 备份程序和配置（页面内容由平台重推，不备）
SAVED="opt/sitebox etc/sitebox etc/nginx/conf.d/sitebox.conf etc/ssh/sshd_config.d/10-sitebox.conf etc/logrotate.d/sitebox etc/systemd/system/nginx.service.d/sitebox.conf etc/systemd/resolved.conf.d/sitebox.conf etc/apt/sources.list.d/ubuntu.sources"
backup_now() {
  local t have=() p
  t=$BK/$(date +%Y%m%d-%H%M%S)-$$.tgz
  install -d -m 700 $BK
  for p in $SAVED; do if [[ -e /$p ]]; then have+=("$p"); fi; done
  for p in $UNITS; do if [[ -e /etc/systemd/system/$p ]]; then have+=("etc/systemd/system/$p"); fi; done
  tar -czf "$t" -C / "${have[@]}"
  chmod 600 "$t"
  ls -1 $BK/*.tgz | sort | head -n -3 | xargs -r rm -f
}

# fill <模板> <目标> <权限>：把 @名字@ 换成 V_名字 的值；内容没变不写。
fill() {
  python3 -I - "$1" "$2" "$3" <<'PY'
import os, re, sys
src, dst, mode = sys.argv[1:]
t = re.sub(r"@([A-Z0-9_]+)@", lambda m: os.environ["V_" + m.group(1)], open(src).read())
if not (os.path.exists(dst) and open(dst).read() == t):
    with open(dst + ".tmp", "w") as f: f.write(t)
    os.chmod(dst + ".tmp", int(mode, 8)); os.rename(dst + ".tmp", dst)
os.chmod(dst, int(mode, 8))
PY
}

# arm_revert：规则有变化时先定个闹钟：5 分钟内没有人「重新登录一次并确认」，就自动撤掉防火墙，免得把自己锁在外面
arm_revert() {
  systemctl stop sitebox-fw-revert.timer sitebox-fw-revert.service 2>/dev/null || true
  systemd-run -q --unit=sitebox-fw-revert --on-active=300 --timer-property=AccuracySec=1s \
    /bin/sh -c 'systemctl disable --now sitebox-firewall.service; nft delete table inet sitebox; logger -t sitebox "5 分钟内没有确认，防火墙已自动撤掉"'
  touch $E/fw-unconfirmed
}
do_confirm() {
  [[ -f $E/fw-unconfirmed ]] || { log "没有要确认的"; return 0; }
  if ! systemctl is-active --quiet sitebox-firewall; then rm -f $E/fw-unconfirmed; die "已经超过 5 分钟，防火墙自动撤掉了。确认能登录后重跑 install.sh"; fi
  systemctl stop sitebox-fw-revert.timer
  rm -f $E/fw-unconfirmed
  log "已确认：防火墙保留"
}

# do_probe：外面连不上时分清是谁的问题。装好以后看防火墙计数；没装时临时听一下（30 秒，只收不答）
do_probe() {
  local p a b
  p=$(web_ports 2>/dev/null || true); [[ -n "$p" ]] || p=$(web_ports "$KIT/sitebox.conf")
  log "30 秒内请在外面（不是这台机器）执行： curl -k -m 8 https://<公网IP>:${p##*,}/"
  if nft list table inet sitebox >/dev/null 2>&1; then
    seen() { nft list counter inet sitebox web_seen | sed -n 's/.*packets \([0-9]*\).*/\1/p'; }
    ss -Hltn | grep -qE ":(${p//,/|}) " || die "本机没有程序在听端口 $p：先看 install.sh status"
    a=$(seen); sleep 30; b=$(seen)
    if (( b > a )); then log "收到了 $((b-a)) 次连接：包到了这台机器。外面仍打不开，是因为来源不在 CDN 回源名单里（正常），或域名 / 密钥不对"
    else warn "端口在听，但一次连接都没收到：是机房那边没放行或没转发端口 $p，不是这台机器的问题"; return 1; fi
  else
    if python3 -I - "${p##*,}" <<'PY'
import socket, sys
s = socket.create_server(("0.0.0.0", int(sys.argv[1]))); s.settimeout(30)
try: c, a = s.accept(); print("  收到来自 %s 的连接" % a[0]); c.close()
except TimeoutError: sys.exit(1)
PY
    then log "包到了这台机器：机房已放行"; else warn "端口在听，但一次连接都没收到：是机房那边没放行或没转发，不是这台机器的问题"; return 1; fi
  fi
}

# do_cert <证书> <私钥>：换掉 CDN 到本机这一段用的证书（默认是自签的）
do_cert() {
  [[ -s "${1:-}" && -s "${2:-}" ]] || die "用法：install.sh cert <证书 PEM> <私钥 PEM>"
  [[ "$(openssl x509 -in "$1" -noout -pubkey)" == "$(openssl pkey -in "$2" -pubout)" ]] || die "证书和私钥不是一对"
  openssl x509 -in "$1" -noout -checkend 86400 >/dev/null || die "证书已过期或一天内过期"
  cp -p $E/origin.crt $E/origin.crt.old; cp -p $E/origin.key $E/origin.key.old
  install -m 644 "$1" $E/origin.crt; install -m 600 "$2" $E/origin.key
  if nginx -t 2>/dev/null; then systemctl reload nginx; log "回源证书已换好"; else mv $E/origin.crt.old $E/origin.crt; mv $E/origin.key.old $E/origin.key; die "nginx 不认这张证书，已换回原来的"; fi
}

# elems <4|6> <地址…>：只留 IPv4 / 只留 IPv6，写成 nft 的 elements
elems() { python3 -I -c '
import ipaddress,sys
v=int(sys.argv[1]); o=set()
for x in " ".join(sys.argv[2:]).replace(","," ").split():
    n=ipaddress.ip_network(x,strict=False)
    if n.version==v: o.add(str(n.network_address) if n.prefixlen==n.max_prefixlen else str(n))
print("elements = { %s }"%", ".join(sorted(o)) if o else "")' "$@"; }

# not_in <网段,…> <地址…>：去掉落在这些网段里的地址
not_in() { python3 -I -c '
import ipaddress,sys
nets=[ipaddress.ip_network(x,strict=False) for x in sys.argv[1].split(",") if x]
print(" ".join(a for a in sys.argv[2:] if not any(ipaddress.ip_address(a) in n for n in nets if n.version==ipaddress.ip_address(a).version)))' "$@"; }

# setup_dns：机房的 UDP 53 不通时用 DNS over TLS。系统里已经有同样的设置（主会话事先加的）就不动
setup_dns() {
  local f=/etc/systemd/resolved.conf.d/sitebox.conf
  [[ "$(conf DNS_OVER_TLS "$KIT/sitebox.conf")" == 1 ]] || return 0
  systemctl is-active --quiet systemd-resolved || { warn "没有 systemd-resolved，DNS 没有改"; return 0; }
  if [[ ! -f $f ]] && grep -rqs '^DNSOverTLS=yes' /etc/systemd/resolved.conf.d /etc/systemd/resolved.conf; then return 0; fi
  install -d -m 755 /etc/systemd/resolved.conf.d
  printf '# 官网机：机房出网的 UDP 不通，DNS 走 TCP 853（DNS over TLS）；也不用平台内网里的 DNS。由 install.sh 生成\n[Resolve]\nDNS=%s\nDNSOverTLS=yes\nDomains=~.\n' \
    "$(conf PUBLIC_DNS "$KIT/sitebox.conf" | tr ',' ' ')" > $f.new
  if cmp -s $f.new $f; then rm -f $f.new; else mv $f.new $f; systemctl restart systemd-resolved; fi
}

# setup_apt：把 Ubuntu 官方源换成镜像（只换 archive / security 两个官方地址，别的源不动）。原文件备份在 /etc/sitebox/apt-orig/
setup_apt() {
  local m f=/etc/apt/sources.list.d/ubuntu.sources
  m=$(conf APT_MIRROR "$KIT/sitebox.conf"); [[ -n "$m" && -f $f ]] || return 0
  if grep -qE '^URIs: *https?://([a-z.]*archive|security)\.ubuntu\.com' $f; then
    install -d -m 755 $E/apt-orig
    [[ -f $E/apt-orig/ubuntu.sources ]] || cp -p $f $E/apt-orig/ubuntu.sources
    sed -E "s#^URIs: *https?://([a-z.]*archive|security)\.ubuntu\.com/ubuntu/?#URIs: ${m%/}/#" $E/apt-orig/ubuntu.sources > $f.new
    chmod 644 $f.new; mv $f.new $f
    log "   软件源换成 $m（原文件在 $E/apt-orig/）"
  fi
}

do_install() {
  do_check
  (( STOP == 0 )) || die "有不满足的地方，已停下。没有改动任何东西"
  local fresh=1 added="" p me ns forbid mir old
  if installed; then fresh=0; backup_now; fi

  log "1/8 DNS、软件源、软件包"
  install -d -m 755 $E
  setup_dns
  setup_apt
  for p in $PKGS; do has_pkg "$p" || added="$added $p"; done
  if [[ -n "$added" ]]; then
    # 装上时先别启动：默认欢迎页一秒都不出现在公网上
    systemctl mask --runtime nginx.service >/dev/null 2>&1 || true
    # shellcheck disable=SC2086
    if ! { apt-get update -q >/dev/null && apt-get install -y -q --no-install-recommends $added >/dev/null; }; then
      systemctl unmask --runtime nginx.service >/dev/null 2>&1 || true
      die "装软件包失败，网络或软件源有问题。处理好重跑本命令"
    fi
    systemctl unmask --runtime nginx.service >/dev/null 2>&1 || true
  fi

  log "2/8 账号和目录"
  # 从这里起算「装过」：中途失败也能重跑或卸载
  if (( fresh )); then echo "pkgs=$added " > $E/installed; chmod 644 $E/installed; fi
  for p in sitebox-apply sitebox-sync sitebox-relay; do
    id "$p" >/dev/null 2>&1 || useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$p"
    usermod -p '*' "$p"
  done
  install -d -m 755 $O $O/bin $O/pages $D $D/acme /var/lib/sitebox-activate
  install -d -m 755 -o sitebox-apply -g sitebox-apply $D/www
  install -d -m 750 -o sitebox-apply -g sitebox-apply $D/store /var/lib/sitebox
  if ! mountpoint -q $D/inbox; then
    install -d -m 755 $D/inbox
    if [[ ! -f $D/inbox.img ]]; then
      rm -f $D/inbox.img.tmp
      fallocate -l "$(conf INBOX_MB "$KIT/sitebox.conf")M" $D/inbox.img.tmp
      mkfs.ext4 -q -F -m 0 -L sitebox-inbox $D/inbox.img.tmp
      chmod 600 $D/inbox.img.tmp; mv $D/inbox.img.tmp $D/inbox.img
    fi
    grep -q " $D/inbox " /etc/fstab || echo "$D/inbox.img $D/inbox ext4 loop,nodev,nosuid,noexec,noatime,nofail 0 0" >> /etc/fstab
    systemctl daemon-reload
    mount $D/inbox || die "收件箱挂不上（loop 设备不可用？）"
  fi
  if [[ -d $D/inbox/lost+found ]]; then rmdir $D/inbox/lost+found; fi
  chown root:root $D/inbox; chmod 755 $D/inbox      # sshd 的 chroot 要求：root 所有、别人不可写
  install -d -m 2770 -o sitebox-sync -g sitebox-apply $D/inbox/objects $D/inbox/manifests
  install -d -m 2750 -o sitebox-apply -g sitebox-sync $D/inbox/out

  log "3/8 程序"
  install -m 755 "$HERE"/bin/* $O/bin/
  install -m 644 "$HERE"/pages/*.html $O/pages/
  install -m 644 "$HERE/VERSION" $O/VERSION
  install -m 755 "$HERE/install.sh" $O/install.sh       # 卸载、回滚时用

  log "4/8 配置和公钥"
  # 当前这条 SSH 的来源一定放行，免得把自己关在外面；升级时保留以前加过的
  me=${SSH_CONNECTION:-}; me=${me%% *}
  python3 -I - "$KIT/sitebox.conf" $E/sitebox.conf "$me" <<'PY'
import os, sys
src, dst, me = sys.argv[1:]
rd = lambda p: dict(l.strip().split("=", 1) for l in open(p) if "=" in l and not l.startswith("#")) if os.path.exists(p) else {}
c, old = rd(src), rd(dst)
adm = [x for x in c.get("ADMIN_SSH_FROM", "").split(",") + old.get("ADMIN_SSH_FROM", "").split(",") + [me] if x]
c["ADMIN_SSH_FROM"] = ",".join(sorted(set(adm)))
with open(dst + ".tmp", "w") as f:
    f.write("# 官网机配置（安装程序写的；要改就改安装包里的 kit/sitebox.conf 再重跑 install.sh）\n" + "".join("%s=%s\n" % (k, c[k]) for k in sorted(c)))
os.chmod(dst + ".tmp", 0o644); os.rename(dst + ".tmp", dst)
PY
  conf BOX_ID > $E/box_id
  printf 'restrict %s\n' "$(cut -d' ' -f1,2 "$KIT/sync.pub")" > $E/authorized_keys.sync
  printf 'platform namespaces="sitebox" %s\n' "$(cut -d' ' -f1,2 "$KIT/sign.pub")" > $E/allowed_signers
  install -m 644 "$KIT/relay-ca.pem" $E/relay-ca.pem
  printf 'RELAY_IP=%s\nRELAY_PORT=%s\nRELAY_NAME=%s\n' "$(conf RELAY_IP)" "$(conf RELAY_PORT)" "$(conf RELAY_NAME)" > $E/relay.conf
  chmod 644 $E/box_id $E/authorized_keys.sync $E/allowed_signers $E/relay.conf
  if [[ ! -s $E/origin.key || ! -s $E/origin.crt ]]; then
    (umask 077; openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 -subj "/CN=origin" -keyout $E/origin.key -out $E/origin.crt 2>/dev/null)
  fi
  install -m 644 "$HERE/etc/nginx-headers.inc" $E/nginx-headers.inc
  if [[ ! -d $E/gen || ! -f $E/relay-sites.json ]]; then $O/bin/sitebox-activate --init; fi

  log "5/8 防火墙"
  mkdir -p /run/sshd
  export V_SSH_PORT V_WEB_PORTS V_RELAY_IP V_RELAY_PORT V_SSH4 V_SSH6 V_PROBE4 V_PLATFORM4 V_DNS4 V_DNS6 V_MIRROR4 V_REAL_IP_HEADER V_RATE_PAGE V_BURST_PAGE
  V_SSH_PORT="{ $(sshd -T | awk '$1=="port"{print $2}' | sort -un | paste -sd,) }"
  V_WEB_PORTS="{ $(web_ports) }"; V_RELAY_IP=$(conf RELAY_IP); V_RELAY_PORT=$(conf RELAY_PORT)
  V_REAL_IP_HEADER=$(conf REAL_IP_HEADER); V_RATE_PAGE=$(conf RATE_PAGE); V_BURST_PAGE=$(conf BURST_PAGE)
  V_SSH4=$(elems 4 "$(conf PLATFORM_SSH_FROM)" "$(conf ADMIN_SSH_FROM)"); V_SSH6=$(elems 6 "$(conf PLATFORM_SSH_FROM)" "$(conf ADMIN_SSH_FROM)")
  V_PROBE4=$(elems 4 "$(conf PROBE_FROM)")
  V_PLATFORM4=$(elems 4 "$(conf PLATFORM_SSH_FROM)" "$(conf RELAY_IP)" "$(conf PLATFORM_BLOCK)" "$(conf FORBID_NET)")
  forbid=$(conf FORBID_NET)
  # 允许查的 DNS = 配置里的公共 DNS + 系统现在用的；落在平台内网网段里的不要
  ns=$(awk '$1=="nameserver"{sub(/%.*/,"",$2); print $2}' /run/systemd/resolve/resolv.conf /etc/resolv.conf 2>/dev/null | grep -vE '^127\.|^::1$|^fe80' | sort -u | paste -sd' ' - || true)
  # shellcheck disable=SC2046,SC2086
  ns=$(not_in "$forbid" $ns $(conf PUBLIC_DNS | tr ',' '\n' | cut -d'#' -f1))
  V_DNS4=$(elems 4 "$ns"); V_DNS6=$(elems 6 "$ns")
  # 软件源解析到内网地址的（云厂商镜像常见），给 root / apt 单独放行；平台内网网段里的仍然不许去
  mir=$(python3 -I - <<'PY'
import glob, ipaddress, re, socket
hosts, out = set(), set()
for p in glob.glob("/etc/apt/sources.list") + glob.glob("/etc/apt/sources.list.d/*"):
    try: hosts |= set(re.findall(r"^[^#\n]*?https?://([A-Za-z0-9.-]+)", open(p).read(), re.M))
    except OSError: pass
for h in sorted(hosts):
    try: ips = {x[4][0] for x in socket.getaddrinfo(h, 80, socket.AF_INET)}
    except OSError: continue
    out |= {i for i in ips if not ipaddress.ip_address(i).is_global}
print(" ".join(sorted(out)))
PY
)
  # shellcheck disable=SC2086
  V_MIRROR4=$(elems 4 "$(not_in "$forbid" $mir)")
  old=$(sha256sum $E/firewall.nft 2>/dev/null | cut -c1-64 || true)
  fill "$HERE/etc/firewall.nft" $E/firewall.nft 644
  nft -c -f $E/firewall.nft || die "防火墙规则没过检查"
  for p in $UNITS; do install -m 644 "$HERE/etc/units/$p" "/etc/systemd/system/$p"; done
  install -d -m 755 /etc/systemd/system/nginx.service.d
  install -m 644 "$HERE/etc/units/nginx-dropin.conf" /etc/systemd/system/nginx.service.d/sitebox.conf
  systemctl daemon-reload
  systemctl enable -q sitebox-firewall
  if [[ "$old" != "$(sha256sum $E/firewall.nft | cut -c1-64)" ]] || ! systemctl is-active --quiet sitebox-firewall; then arm_revert; fi
  if systemctl is-active --quiet sitebox-firewall; then systemctl reload sitebox-firewall; else systemctl start sitebox-firewall; fi

  log "6/8 同步账号（只能传文件，不能执行命令）"
  fill "$HERE/etc/sshd-sitebox.conf" /etc/ssh/sshd_config.d/10-sitebox.conf 644
  if ! sshd -t; then rm -f /etc/ssh/sshd_config.d/10-sitebox.conf; die "sshd 配置没过检查，已撤掉这一段"; fi
  systemctl try-reload-or-restart ssh.service

  log "7/8 网站程序"
  rm -f /etc/nginx/sites-enabled/default
  fill "$HERE/etc/nginx-sitebox.conf" /etc/nginx/conf.d/sitebox.conf 644
  install -m 644 "$HERE/etc/logrotate" /etc/logrotate.d/sitebox
  # 安全补丁自动装
  printf 'APT::Periodic::Update-Package-Lists "1";\nAPT::Periodic::Unattended-Upgrade "1";\n' > /etc/apt/apt.conf.d/52sitebox-auto
  nginx -t 2>/dev/null || { nginx -t || true; die "nginx 配置没过检查。升级的话可以退回：bash $O/install.sh rollback"; }
  systemctl enable -q nginx sitebox-relay sitebox-applyd sitebox-activate.path sitebox-activate.timer sitebox-health.timer sitebox-clock.timer
  systemctl restart sitebox-relay sitebox-applyd
  systemctl restart nginx
  if [[ -f /var/lib/sitebox/next.json ]]; then $O/bin/sitebox-activate --force || true; fi
  systemctl restart sitebox-activate.path sitebox-activate.timer sitebox-health.timer sitebox-clock.timer
  systemctl start sitebox-clock.service || true

  log "8/8 自检"
  sleep 1
  $O/bin/sitebox-health || warn "上面标「不对」的要处理。刚装好时「转发目标连不上」通常是平台那边还没放行"
  echo
  log "装好了。把下面这一行交给平台（43-sitebox-push.sh trust），平台靠它认准这台机器："
  echo "SITEBOX_HOSTKEY $(cut -d' ' -f1,2 /etc/ssh/ssh_host_ed25519_key.pub)"
  if [[ -f $E/fw-unconfirmed ]]; then
    echo
    warn "还差一步：别关现在这个窗口，另开一个窗口重新登录这台机器，执行："
    warn "    bash /opt/sitebox/install.sh confirm"
    warn "5 分钟内没确认，防火墙会自动撤掉（怕把您锁在外面）"
  fi
}

do_rollback() {
  local t
  t=$(ls -1 $BK/*.tgz 2>/dev/null | sort | tail -1 || true)
  [[ -n "$t" ]] || die "没有可以退回的备份（只装过一次的话，用 uninstall）"
  log "退回到 $(basename "$t" .tgz) 之前的程序和配置"
  tar -tzf "$t" >/dev/null || die "备份包坏了"
  tar -xzf "$t" -C /
  systemctl daemon-reload
  systemctl reload sitebox-firewall
  if sshd -t; then systemctl try-reload-or-restart ssh.service; fi
  nginx -t 2>/dev/null || die "退回后 nginx 配置不对，请人工处理"
  systemctl restart sitebox-relay sitebox-applyd nginx
  if [[ -f /var/lib/sitebox/next.json ]]; then $O/bin/sitebox-activate --force || true; fi
  mv "$t" "$t.used"
  $O/bin/sitebox-health || true
}

do_uninstall() {
  [[ "${2:-}" == --yes ]] || die "卸载会删掉这台机器上的全部官网页面（平台上的原件不受影响）。确定的话：bash install.sh uninstall --yes"
  installed || die "这台没有装官网机"
  local pkgs p; pkgs=$(sed -n 's/^pkgs=//p' $E/installed)
  log "停服务"
  for p in sitebox-fw-revert.timer sitebox-clock.timer sitebox-health.timer sitebox-activate.timer sitebox-activate.path nginx.service $UNITS; do systemctl disable -q --now "$p" 2>/dev/null || true; done
  rm -f /etc/ssh/sshd_config.d/10-sitebox.conf; systemctl try-reload-or-restart ssh.service || true
  if mountpoint -q /srv/sitebox/inbox && ! umount /srv/sitebox/inbox 2>/dev/null; then
    for p in $(pgrep -u sitebox-sync || true); do kill "$p" || true; done
    sleep 1; umount /srv/sitebox/inbox || die "收件箱还被占用，稍后重跑"
  fi
  sed -i '\#^/srv/sitebox/inbox.img #d' /etc/fstab
  log "清文件"
  rm -f /etc/nginx/conf.d/sitebox.conf /etc/logrotate.d/sitebox /etc/apt/apt.conf.d/52sitebox-auto
  for p in $UNITS; do rm -f "/etc/systemd/system/$p"; done
  rm -f /etc/systemd/system/nginx.service.d/sitebox.conf; rmdir --ignore-fail-on-non-empty /etc/systemd/system/nginx.service.d 2>/dev/null || true
  if [[ -f /etc/systemd/resolved.conf.d/sitebox.conf ]]; then
    rm -f /etc/systemd/resolved.conf.d/sitebox.conf; rmdir --ignore-fail-on-non-empty /etc/systemd/resolved.conf.d; systemctl restart systemd-resolved || true
  fi
  if [[ -f /etc/sitebox/apt-orig/ubuntu.sources ]]; then cp -p /etc/sitebox/apt-orig/ubuntu.sources /etc/apt/sources.list.d/ubuntu.sources; fi
  systemctl daemon-reload
  systemctl reset-failed 'sitebox-*' 2>/dev/null || true
  if command -v nft >/dev/null; then nft delete table inet sitebox 2>/dev/null || true; fi
  # 只卸我们装上去的网站和防火墙软件；openssh、python3、curl、logrotate、自动安全更新这些系统公共组件留着
  if [[ "$pkgs" == *" nginx "* ]]; then
    apt-get purge -y -q nginx nginx-common >/dev/null
    rm -f /var/www/html/index.nginx-debian.html
    rmdir /var/www/html /var/www 2>/dev/null || true
    rm -rf /var/log/nginx /var/lib/nginx
  fi
  if [[ "$pkgs" == *" nftables "* ]]; then apt-get purge -y -q nftables >/dev/null; fi
  rm -rf /opt/sitebox /etc/sitebox /srv/sitebox /var/lib/sitebox /var/lib/sitebox-activate /var/backups/sitebox
  for p in sitebox-apply sitebox-sync sitebox-relay; do userdel "$p" 2>/dev/null || true; done
  log "卸载完成。本机防火墙规则也去掉了：这台机器不用了就尽快退掉，或在云厂商安全组里关好端口"
}

case "$MODE" in
  check) do_check; (( STOP == 0 )) || die "不能装：先处理上面标「停下」的"; log "可以安装：bash install.sh" ;;
  install) do_install ;;
  status) exec $O/bin/sitebox-health ;;
  rollback) installed || die "这台没有装官网机"; do_rollback ;;
  confirm) do_confirm ;;
  probe) do_probe ;;
  cert) do_cert "${2:-}" "${3:-}" ;;
  uninstall) do_uninstall "$@" ;;
  *) die "用法：bash install.sh [check|install|confirm|status|probe|cert <证书> <私钥>|rollback|uninstall --yes]" ;;
esac
