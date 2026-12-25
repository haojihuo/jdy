#!/usr/bin/env bash
# 43：企业官网自有域名 —— 平台这一侧（契约 product/51 第 4 节）。在 site-service 和发布目录所在的那台机器上跑（正式环境是任务机）。
#   bash 43-sitebox-push.sh prepare    建推送账号、专用密钥、转发入口的证书、推送服务（先不启动）。幂等
#   bash 43-sitebox-push.sh ingress    写官网机专用入口（独立端口，只放行官网机、只有两个地址），nginx -t 通过才重载；ufw 开着时加一条放行
#   bash 43-sitebox-push.sh pack [文件]  生成官网机安装包（没有任何私钥）
#   bash 43-sitebox-push.sh trust '<SITEBOX_HOSTKEY 那一行>'   认准官网机的主机指纹，并启动推送
#   bash 43-sitebox-push.sh status     看同步状态
#   bash 43-sitebox-push.sh dry-run    只算现在会推什么，不连官网机
#   bash 43-sitebox-push.sh stop | start   暂停 / 恢复推送（暂停时官网机继续用最后一份）
#   bash 43-sitebox-push.sh remove --yes   撤掉平台这一侧的全部东西（官网机上的要另外卸载）
# 配置（jdy2.conf，没有密钥）：
#   JDY2_SITEBOX_HOST        官网机地址（同内网写内网 IP）                 必填
#   JDY2_SITEBOX_SSH_PORT    官网机的 SSH 端口                             默认 22
#   JDY2_SITEBOX_ID          官网机编号                                    默认 box1
#   JDY2_SITEBOX_RELAY_IP    官网机从哪个地址连本机的转发入口              默认本机内网地址 JDY2_BIND_ADDR
#   JDY2_SITEBOX_RELAY_PORT  转发入口端口                                  默认 8444
#   JDY2_SITEBOX_LISTEN      入口听在哪个地址（走公网且有 NAT 时和上面不同）  默认同 RELAY_IP
#   JDY2_SITEBOX_ALLOW       入口放行哪些来源                              默认官网机地址
#   JDY2_SITEBOX_SSH_FROM    官网机看到的「平台来源地址」                  默认本机内网地址
#   JDY2_SITEBOX_ADMIN_FROM  管理员从哪些地址登录官网机（逗号分隔）
#   JDY2_SITEBOX_BLOCK       平台的公网 IP（逗号分隔）：官网机不许主动去连
#   JDY2_SITEBOX_FORBID_NET  平台内网网段                                  默认 172.16.0.0/12
#   JDY2_SITEBOX_HTTPS_PORT  CDN 回源连官网机的 https 端口                  默认 51101
#   JDY2_SITEBOX_HTTP_PORT   http 回源端口，0 = 不开                       默认 0
#   JDY2_SITEBOX_SNI_STRICT  0 = 先握手再按 Host 断开；1 = 域名不认识就不给证书   默认 0
#   JDY2_SITEBOX_PROBE_FROM  平台「测试连接」从哪些地址敲回源端口（逗号分隔；只能连上，拿不到内容）
#   JDY2_SITEBOX_REAL_IP_HEADER  CDN 把访客地址放在哪个请求头              默认 X-Forwarded-For
#   JDY2_SITEBOX_UPSTREAM    入口转给谁                                    默认 http://127.0.0.1:9233（本机的 site-service）
# 密钥都在 /etc/jdy2-sitebox/，只在本机生成，不进仓库、不进安装包：
#   keys/sync_ed25519  登录官网机收件箱用（那边只能传文件）    keys/sign_ed25519  给清单签名用（官网机只认它）
#   relay.key          转发入口的证书私钥
# 演练：JDY2_SITEBOX_INST=-rh 时所有名字带后缀，入口配置写到 $JDY2_SITEBOX_NGX_DIR，不重载线上 nginx、不动防火墙；上面的配置都可以用同名环境变量给。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
CMD=${1:-}
KITSRC=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/sitebox
[[ -f "$KITSRC/install.sh" ]] || die "没有 $KITSRC（跑一次 sync-src.sh bin）"
INST=${JDY2_SITEBOX_INST:-}
[[ "$INST" =~ ^(-[a-z0-9]{1,8})?$ ]] || die "JDY2_SITEBOX_INST 写法不对"
ETC=/etc/jdy2-sitebox$INST
UNIT=jdy2-sitebox-push$INST
STATE=jdy2-sitebox$INST
RUN=$JDY2_ROOT/run/sitebox$INST
USR=jdy2-sitepush
NGX_DIR=${JDY2_SITEBOX_NGX_DIR:-/etc/nginx/conf.d}
[[ -z "$INST" || "$NGX_DIR" != /etc/nginx/* ]] || die "演练时要给 JDY2_SITEBOX_NGX_DIR，不能写线上 nginx 目录"

# sb <名字> [默认]：先看环境变量，再看 jdy2.conf
sb() { local k=JDY2_SITEBOX_$1 v; v=${!k:-}; [[ -n "$v" ]] || v=$(_mh_conf "$k"); printf '%s' "${v:-${2:-}}"; }
HOST=$(sb HOST); SSH_PORT=$(sb SSH_PORT 22); ID=$(sb ID box1)
RELAY_IP=$(sb RELAY_IP "${JDY2_BIND_ADDR:-}"); RELAY_PORT=$(sb RELAY_PORT 8444); LISTEN=$(sb LISTEN "$RELAY_IP")
ALLOW=$(sb ALLOW "$HOST"); SSH_FROM=$(sb SSH_FROM "${JDY2_BIND_ADDR:-}"); ADMIN_FROM=$(sb ADMIN_FROM); BLOCK=$(sb BLOCK)
FORBID=$(sb FORBID_NET 172.16.0.0/12); UPSTREAM=$(sb UPSTREAM http://127.0.0.1:9233)
ORIGIN=$(sb ORIGIN_DIR "$JDY2_ROOT/site-service/storage/app/site-origin")
PUBLISH=$(sb PUBLISH_ROOT "$(sed -n 's/^SITE_PUBLISH_ROOT=//p' "$JDY2_ROOT/site-service/.env" 2>/dev/null | tail -1 | tr -d '"' || true)"); PUBLISH=${PUBLISH:-$JDY2_ROOT/site-publish}

ip_ok() { [[ "$1" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ && "$1" != 127.* && "$1" != 0.0.0.0 ]]; }
need_conf() {
  ip_ok "$HOST" || die "jdy2.conf 缺 JDY2_SITEBOX_HOST（官网机地址）"
  ip_ok "$RELAY_IP" || die "缺 JDY2_SITEBOX_RELAY_IP（官网机从哪个地址连本机；同内网就是本机内网 IP）"
  ip_ok "$LISTEN" || die "JDY2_SITEBOX_LISTEN 要写一个具体的 IPv4 地址，不能听所有地址"
  ip_ok "$SSH_FROM" || die "缺 JDY2_SITEBOX_SSH_FROM（官网机看到的平台来源地址）"
  [[ "$RELAY_PORT" =~ ^[0-9]{2,5}$ && "$RELAY_PORT" != 80 && "$RELAY_PORT" != 443 ]] || die "转发端口要单独一个，不能用 80 / 443"
  [[ "$SSH_PORT" =~ ^[0-9]{1,5}$ && "$ID" =~ ^[a-z0-9-]{1,32}$ ]] || die "JDY2_SITEBOX_SSH_PORT 或 JDY2_SITEBOX_ID 写法不对"
  [[ "$UPSTREAM" =~ ^https?://[0-9.]+:[0-9]+$ ]] || die "JDY2_SITEBOX_UPSTREAM 写法不对"
}

# tpl <模板> <目标> <权限>：把 @名字@ 换成 T_名字
tpl() {
  python3 -I - "$1" "$2" "$3" <<'PY'
import os, re, sys
src, dst, mode = sys.argv[1:]
t = re.sub(r"@([A-Z_]+)@", lambda m: os.environ["T_" + m.group(1)], open(src).read())
with open(dst + ".tmp", "w") as f: f.write(t)
os.chmod(dst + ".tmp", int(mode, 8)); os.rename(dst + ".tmp", dst)
PY
}

do_prepare() {
  need_conf
  id "$USR" >/dev/null 2>&1 || useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$USR"
  install -d -m 755 "$ETC" "$ETC/bin"
  install -d -m 750 -o root -g "$USR" "$ETC/keys"
  install -d -m 755 -o "$USR" -g "$USR" "$RUN"
  install -m 755 "$KITSRC/platform/sitebox-push" "$ETC/bin/sitebox-push"
  local k
  for k in sync sign; do
    if [[ ! -s "$ETC/keys/${k}_ed25519" ]]; then ssh-keygen -q -t ed25519 -N '' -C "jdy2-sitebox-$k" -f "$ETC/keys/${k}_ed25519"; fi
    # ssh 要求私钥只有自己能读：归推送账号
    chown "$USR:$USR" "$ETC/keys/${k}_ed25519"; chmod 600 "$ETC/keys/${k}_ed25519"
  done
  [[ -f "$ETC/keys/known_hosts" ]] || install -m 644 /dev/null "$ETC/keys/known_hosts"
  if [[ ! -s "$ETC/relay.key" || ! -s "$ETC/relay.crt" ]]; then
    (umask 077; openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 -subj "/CN=sitebox-relay.internal" \
      -addext "subjectAltName=DNS:sitebox-relay.internal" -keyout "$ETC/relay.key" -out "$ETC/relay.crt" 2>/dev/null)
    chmod 644 "$ETC/relay.crt"
  fi
  cat > "$ETC/push.conf" <<CONF
# 由 43-sitebox-push.sh 生成，别手改
BOX_ID=$ID
BOX_HOST=$HOST
BOX_PORT=$SSH_PORT
ORIGIN_DIR=$ORIGIN
PUBLISH_ROOT=$PUBLISH
KEY_DIR=$ETC/keys
STATE_DIR=/var/lib/$STATE
STATUS_FILE=$RUN/status.json
CONF
  chmod 644 "$ETC/push.conf"
  T_ETC=$ETC T_PUBLISH=$PUBLISH T_ORIGIN=$ORIGIN T_RUN=$RUN T_STATE=$STATE T_BOX_HOST=$HOST tpl "$KITSRC/platform/jdy2-sitebox-push.service" "/etc/systemd/system/$UNIT.service" 644
  systemctl daemon-reload
  # 升级时换上新程序
  if systemctl is-active --quiet "$UNIT"; then systemctl restart "$UNIT"; fi
  log "推送账号、密钥、服务已备好（$UNIT，还没启动）。接着：ingress → pack → 到官网机上安装 → trust"
}

do_ingress() {
  need_conf
  [[ -s "$ETC/relay.crt" ]] || die "先跑 prepare"
  local a allow="" conf="$NGX_DIR/jdy2-sitebox-ingress$INST.conf" old=""
  for a in ${ALLOW//,/ }; do ip_ok "$a" || die "JDY2_SITEBOX_ALLOW 只能是单个 IPv4 地址"; allow+="    allow $a;"$'\n'; done
  if [[ -f "$conf" ]]; then old=$(mktemp); cp -p "$conf" "$old"; fi
  T_UPSTREAM=$UPSTREAM tpl "$KITSRC/platform/ingress-pass.inc" "$ETC/ingress-pass.inc" 644
  T_ETC=$ETC T_INST=$INST T_INST_=${INST//-/_} T_LISTEN=$LISTEN:$RELAY_PORT T_ALLOW=${allow%$'\n'} tpl "$KITSRC/platform/ingress.conf" "$conf" 644
  if [[ -n "$INST" ]]; then log "演练：入口配置写到 $conf，没有重载线上 nginx"; return 0; fi
  if ! nginx -t 2>/dev/null; then
    nginx -t || true
    if [[ -n "$old" ]]; then cp -p "$old" "$conf"; else rm -f "$conf"; fi
    die "nginx 配置没过检查，已恢复原样，没有重载"
  fi
  systemctl reload nginx
  if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q "Status: active"; then
    for a in ${ALLOW//,/ }; do ufw allow from "$a" to any port "$RELAY_PORT" proto tcp comment 'jdy2 sitebox relay' >/dev/null; done
    log "防火墙已放行 ${ALLOW} → $RELAY_PORT（别的端口对它仍是关的）"
  fi
  log "官网机入口：$LISTEN:$RELAY_PORT，只放行 $ALLOW"
}

do_pack() {
  need_conf
  [[ -s "$ETC/relay.crt" ]] || die "先跑 prepare"
  local out=${1:-/root/sitebox-kit-$ID.tar.gz} t
  t=$(mktemp -d)
  mkdir -p "$t/sitebox/kit"
  cp -r "$KITSRC/VERSION" "$KITSRC/install.sh" "$KITSRC/bin" "$KITSRC/etc" "$KITSRC/pages" "$t/sitebox/"
  cp "$ETC/keys/sync_ed25519.pub" "$t/sitebox/kit/sync.pub"
  cp "$ETC/keys/sign_ed25519.pub" "$t/sitebox/kit/sign.pub"
  cp "$ETC/relay.crt" "$t/sitebox/kit/relay-ca.pem"
  python3 -I - "$KITSRC/sitebox.conf.example" "$t/sitebox/kit/sitebox.conf" "BOX_ID=$ID" "PLATFORM_SSH_FROM=$SSH_FROM" "ADMIN_SSH_FROM=$ADMIN_FROM" \
    "RELAY_IP=$RELAY_IP" "RELAY_PORT=$RELAY_PORT" "PLATFORM_BLOCK=$BLOCK" "FORBID_NET=$FORBID" \
    "HTTPS_PORT=$(sb HTTPS_PORT 51101)" "HTTP_PORT=$(sb HTTP_PORT 0)" "SNI_STRICT=$(sb SNI_STRICT 0)" "PROBE_FROM=$(sb PROBE_FROM)" "REAL_IP_HEADER=$(sb REAL_IP_HEADER X-Forwarded-For)" <<'PY'
import re, sys
t = open(sys.argv[1]).read()
for kv in sys.argv[3:]:
    k, v = kv.split("=", 1)
    t, n = re.subn(r"(?m)^%s=.*$" % k, lambda m: kv, t)
    assert n == 1, k
open(sys.argv[2], "w").write(t)
PY
  if grep -rqE -e "-----BEGIN [A-Z ]*PRIVATE KEY" "$t/sitebox"; then die "安装包里混进了私钥，已停止（临时目录 $t）"; fi
  find "$t/sitebox" -type d -exec chmod 755 {} +; find "$t/sitebox" -type f -exec chmod 644 {} +
  chmod 755 "$t/sitebox/install.sh" "$t/sitebox/bin/"*
  tar -czf "$out" --owner=root --group=root -C "$t" sitebox
  find "$t" -depth -delete
  log "安装包：$out（sha256 $(sha256sum "$out" | cut -c1-16)…，没有私钥）"
}

do_trust() {
  need_conf
  local line="${1#SITEBOX_HOSTKEY }" n
  [[ "$line" =~ ^ssh-ed25519\ [A-Za-z0-9+/=]{60,80}$ ]] || die "要给官网机安装完打印的那一行：SITEBOX_HOSTKEY ssh-ed25519 …"
  n=$HOST; [[ "$SSH_PORT" == 22 ]] || n="[$HOST]:$SSH_PORT"
  printf '%s %s\n' "$n" "$line" > "$ETC/keys/known_hosts"; chmod 644 "$ETC/keys/known_hosts"
  [[ -f "$ORIGIN/manifest.json" && -f "$ORIGIN/egress.json" ]] || warn "$ORIGIN 里还没有 manifest.json / egress.json：site-service 生成后会自动开始推"
  systemctl enable -q "$UNIT"; systemctl restart "$UNIT"
  log "已启动推送。过一会儿看：bash 43-sitebox-push.sh status"
}

do_remove() {
  [[ "${1:-}" == --yes ]] || die "会删掉推送服务、专用密钥和转发入口。确定的话：remove --yes"
  systemctl disable -q --now "$UNIT" 2>/dev/null || true
  rm -f "/etc/systemd/system/$UNIT.service" "$NGX_DIR/jdy2-sitebox-ingress$INST.conf"
  systemctl daemon-reload
  if [[ -z "$INST" ]]; then
    if nginx -t 2>/dev/null; then systemctl reload nginx; else die "nginx -t 没过，没有重载，请人工看"; fi
    if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q "Status: active"; then
      for a in ${ALLOW//,/ }; do ufw delete allow from "$a" to any port "$RELAY_PORT" proto tcp >/dev/null 2>&1 || true; done
    fi
  fi
  local d
  for d in "/etc/jdy2-sitebox$INST" "/var/lib/jdy2-sitebox$INST" "/opt/jdy2/run/sitebox$INST"; do
    if [[ -d "$d" ]]; then find "$d" -depth -delete; fi
  done
  if ! ls /etc/systemd/system/jdy2-sitebox-push*.service >/dev/null 2>&1; then userdel "$USR" 2>/dev/null || true; fi
  log "平台这一侧已撤掉"
}

case "$CMD" in
  prepare) do_prepare ;;
  ingress) do_ingress ;;
  pack) do_pack "${2:-}" ;;
  trust) do_trust "${2:-}" ;;
  status) systemctl --no-pager -n 8 status "$UNIT" || true; cat "$RUN/status.json" 2>/dev/null && echo || warn "还没有状态" ;;
  dry-run) SITEBOX_PUSH_CONF=$ETC/push.conf "$ETC/bin/sitebox-push" --dry-run ;;
  start) systemctl enable -q --now "$UNIT" ;;
  stop) systemctl disable -q --now "$UNIT" ;;
  remove) do_remove "${2:-}" ;;
  *) die "用法：$0 prepare|ingress|pack|trust|status|dry-run|start|stop|remove" ;;
esac
