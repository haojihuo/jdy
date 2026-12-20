#!/usr/bin/env bash
# 帧印 · 生产部署（正式域名 + HTTPS 反代，反代用 Caddy，自动申请 / 续期 Let's Encrypt 证书）
#
# 为什么选 Caddy 不选 nginx：单机单域名，Caddy 自带 ACME（证书申请、续期、OCSP）一行配置搞定，
# 不需要另装 certbot 和续期定时器；Ubuntu 24.04 官方源（universe）就有 caddy 包，不引第三方源。
#
# 用法（root，在渲染机上执行；可重复执行）：
#   bash deploy/prod-deploy.sh --domain video.example.com --return-origins https://www.example.com [选项]
#
# 选项：
#   --domain D            正式域名（必填）。DNS 的 A 记录要先指到本机，否则证书申请失败
#   --return-origins L    编辑器发布后允许跳回的调用方来源，逗号分隔（如 https://www.example.com）；写进 EDITOR_RETURN_ORIGINS
#   --acme-email E        证书到期提醒邮箱（可选）
#   --update-env          允许改写 .env 里已有的「非秘钥」键（PUBLIC_BASE_URL 等，改前备份）；默认只追加缺失的键，不覆盖
#   --skip-build          不重新构建镜像（只改反代 / 防火墙 / .env）
#   --keep-5174           HTTPS 通了以后仍保留 5174 端口对外（默认关掉，只留 22/80/443）
#   --init-tenant NAME    顺带初始化平台租户（调用 deploy/init-platform-tenant.sh，Key 写文件，终端只打印前缀）
#   --dry-run             只打印将要做的事（不装包、不写文件、不重启），并做本地自检
#
# 不会做的事：不覆盖已有 .env 的秘钥（DB_PASSWORD / FILE_SIGNING_SECRET 永远不动）；不打印任何秘钥值。
# 目录：ZY_HOME（默认 /opt/zhenyin）下 src/ 为源码，.env 为主副本（server-deploy.sh 会拷到 src/.env）。
set -euo pipefail

ZY_HOME="${ZY_HOME:-/opt/zhenyin}"
SRC="$ZY_HOME/src"
ENV_FILE="$ZY_HOME/.env"
CADDYFILE="${CADDYFILE:-/etc/caddy/Caddyfile}"
MARK="# managed-by: zhenyin prod-deploy.sh"

DOMAIN=""; ORIGINS=""; EMAIL=""; UPDATE_ENV=0; SKIP_BUILD=0; KEEP_5174=0; INIT_TENANT=""; DRY=0
while [ $# -gt 0 ]; do
  case "$1" in
    --domain) DOMAIN="${2:-}"; shift 2 ;;
    --return-origins) ORIGINS="${2:-}"; shift 2 ;;
    --acme-email) EMAIL="${2:-}"; shift 2 ;;
    --update-env) UPDATE_ENV=1; shift ;;
    --skip-build) SKIP_BUILD=1; shift ;;
    --keep-5174) KEEP_5174=1; shift ;;
    --init-tenant) INIT_TENANT="${2:-}"; shift 2 ;;
    --dry-run) DRY=1; shift ;;
    -h|--help) sed -n '2,25p' "$0"; exit 0 ;;
    *) echo "未知参数：$1（--help 查看用法）" >&2; exit 2 ;;
  esac
done

say()  { echo "==> $*"; }
warn() { echo "!!  $*" >&2; }
die()  { echo "XX  $*" >&2; exit 1; }
# 执行或（dry-run）只打印
run()  { if [ "$DRY" = 1 ]; then echo "[dry-run] $*"; else eval "$@"; fi; }

# ---------- 参数校验 ----------
[ -n "$DOMAIN" ] || die "缺少 --domain"
echo "$DOMAIN" | grep -Eq '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$' || die "域名格式不对：$DOMAIN（只用小写字母、数字、连字符）"
if [ -n "$EMAIL" ]; then echo "$EMAIL" | grep -Eq '^[^@ ]+@[^@ ]+\.[^@ ]+$' || die "邮箱格式不对：$EMAIL"; fi
CLEAN_ORIGINS=""
if [ -n "$ORIGINS" ]; then
  IFS=',' read -r -a arr <<<"$ORIGINS"
  for o in "${arr[@]}"; do
    o="$(echo "$o" | tr -d ' ')"
    [ -z "$o" ] && continue
    echo "$o" | grep -Eq '^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?$' || die "--return-origins 每项必须是 origin（协议 + 主机 [+ 端口]，不带路径）：$o"
    case "$o" in http://*) warn "回跳来源 $o 是 http，生产建议只用 https";; esac
    CLEAN_ORIGINS="${CLEAN_ORIGINS:+$CLEAN_ORIGINS,}$o"
  done
else
  warn "没有 --return-origins：编辑器不接受 return_url，发布后不会出现「返回平台」按钮"
fi

# ---------- 自检 ----------
say "自检（dry-run=$DRY）"
CHECK_FAIL=0
chk() { if eval "$2" >/dev/null 2>&1; then echo "  ok   $1"; else if [ "$DRY" = 1 ]; then echo "  WARN $1"; else echo "  FAIL $1"; CHECK_FAIL=1; fi; fi; }
chk "root 用户" '[ "$(id -u)" = 0 ]'
chk "源码目录 $SRC" '[ -f "$SRC/docker-compose.yml" ]'
chk "docker compose 可用" 'docker compose version'
chk "server-deploy.sh 存在" '[ -f "$SRC/deploy/server-deploy.sh" ]'
chk "docker-compose.yml 支持 ZY_BIND" 'grep -q ZY_BIND "$SRC/docker-compose.yml"'
chk "Ubuntu（caddy 从官方源安装）" 'grep -qi ubuntu /etc/os-release'
MYIP="$(curl -fsS --max-time 5 https://api.ipify.org 2>/dev/null || true)"
DNSIP="$(getent ahostsv4 "$DOMAIN" 2>/dev/null | awk 'NR==1{print $1}' || true)"
if [ -n "$MYIP" ] && [ -n "$DNSIP" ] && [ "$MYIP" != "$DNSIP" ]; then
  warn "域名 $DOMAIN 解析到 $DNSIP，本机公网 IP 是 $MYIP：证书会申请失败，先改 DNS"
elif [ -z "$DNSIP" ]; then
  warn "域名 $DOMAIN 还没有解析（或本机查不到）：证书会申请失败，先配 DNS A 记录"
else
  echo "  ok   DNS $DOMAIN → ${DNSIP}"
fi
[ "$CHECK_FAIL" = 0 ] || die "自检没通过（见上面 FAIL）"

# ---------- 1. .env：只追加缺失的键；秘钥永远不动 ----------
say "环境变量 $ENV_FILE"
declare -A WANT=(
  [PUBLIC_BASE_URL]="https://$DOMAIN"
  [ZY_BIND]="127.0.0.1"
  [COOKIE_SECURE]="true"
  [TRUST_PROXY]="127.0.0.1,172.16.0.0/12"
  [FETCH_ALLOW_HTTP]="false"
  [EDITOR_RETURN_ORIGINS]="$CLEAN_ORIGINS"
)
ORDER=(PUBLIC_BASE_URL ZY_BIND COOKIE_SECURE TRUST_PROXY FETCH_ALLOW_HTTP EDITOR_RETURN_ORIGINS)
SECRET_KEYS="DB_PASSWORD FILE_SIGNING_SECRET"

getv() { grep -E "^$1=" "$ENV_FILE" 2>/dev/null | tail -1 | cut -d= -f2- || true; }

if [ ! -f "$ENV_FILE" ]; then
  say "  .env 不存在：新建（秘钥现生成，不打印）"
  if [ "$DRY" = 1 ]; then
    echo "[dry-run] 写 $ENV_FILE（600）：DB_PASSWORD=<生成> FILE_SIGNING_SECRET=<生成> 以及："
    for k in "${ORDER[@]}"; do echo "[dry-run]   $k=${WANT[$k]}"; done
    echo "[dry-run]   WORKER_CONCURRENCY=1 FFMPEG_THREADS=3 RATE_LIMIT_PER_MIN=300 LOG_LEVEL=info"
  else
    mkdir -p "$ZY_HOME"
    ( umask 077
      {
        echo "DB_PASSWORD=$(openssl rand -hex 24)"
        echo "FILE_SIGNING_SECRET=$(openssl rand -hex 32)"
        for k in "${ORDER[@]}"; do echo "$k=${WANT[$k]}"; done
        echo "WORKER_CONCURRENCY=1"; echo "FFMPEG_THREADS=3"; echo "RATE_LIMIT_PER_MIN=300"; echo "LOG_LEVEL=info"
      } > "$ENV_FILE" )
    chmod 600 "$ENV_FILE"
  fi
else
  for s in $SECRET_KEYS; do
    [ -n "$(getv "$s")" ] || die ".env 里缺少秘钥 $s：不自动补（会让已有数据库 / 已签发链接失效），请人工核对"
  done
  BACKED=0
  for k in "${ORDER[@]}"; do
    want="${WANT[$k]}"; have="$(getv "$k")"
    if ! grep -qE "^$k=" "$ENV_FILE"; then
      run "printf '%s\n' '$k=$want' >> '$ENV_FILE'"
      echo "  追加 $k=$want"
    elif [ "$have" != "$want" ]; then
      if [ "$UPDATE_ENV" = 1 ]; then
        if [ "$BACKED" = 0 ]; then run "cp -p '$ENV_FILE' '$ENV_FILE.bak-$(date +%Y%m%d%H%M%S)'"; BACKED=1; fi
        run "sed -i 's#^$k=.*#$k=$want#' '$ENV_FILE'"
        echo "  改写 $k：$have → $want"
      else
        warn "  $k 现值「$have」与期望「$want」不同：保留现值（要改加 --update-env）"
      fi
    else
      echo "  ok   $k"
    fi
  done
  run "chmod 600 '$ENV_FILE'"
fi

# ---------- 2. 构建 + 启动（server-deploy.sh 会把 $ENV_FILE 拷到 src/.env，端口按 ZY_BIND 绑定） ----------
if [ "$SKIP_BUILD" = 0 ]; then
  say "构建并启动容器（deploy/server-deploy.sh）"
  run "bash '$SRC/deploy/server-deploy.sh'"
else
  say "跳过构建；只同步 .env 并按新配置重建容器"
  run "cp '$ENV_FILE' '$SRC/.env' && (cd '$SRC' && docker compose up -d --remove-orphans)"
fi

# ---------- 3. Caddy ----------
say "HTTPS 反代（Caddy）"
if ! command -v caddy >/dev/null 2>&1; then
  run "apt-get update -q && DEBIAN_FRONTEND=noninteractive apt-get install -y -q caddy"
fi
GLOBAL=""
[ -n "$EMAIL" ] && GLOBAL="{
	email $EMAIL
}
"
CADDY_CONF="$MARK
${GLOBAL}$DOMAIN {
	encode gzip
	header {
		Strict-Transport-Security \"max-age=31536000\"
		-Server
	}
	# 上传底片最大 500MB（与 MAX_VIDEO_BYTES 一致），留一点余量
	request_body {
		max_size 520MB
	}
	reverse_proxy 127.0.0.1:5174 {
		transport http {
			read_timeout 15m
			write_timeout 15m
		}
	}
	log {
		output file /var/log/caddy/zhenyin-access.log {
			roll_size 50MiB
			roll_keep 5
		}
	}
}
"
if [ "$DRY" = 1 ]; then
  echo "[dry-run] 写 $CADDYFILE："; echo "$CADDY_CONF" | sed 's/^/[dry-run]   | /'
  if [ -f "$CADDYFILE" ] && ! grep -qF "$MARK" "$CADDYFILE"; then echo "[dry-run] 现有 $CADDYFILE 不是本脚本写的：先备份为 $CADDYFILE.bak-<时间>"; fi
  echo "[dry-run] caddy validate --adapter caddyfile --config $CADDYFILE && systemctl enable --now caddy && systemctl reload caddy"
else
  mkdir -p "$(dirname "$CADDYFILE")" /var/log/caddy
  if [ -f "$CADDYFILE" ] && ! grep -qF "$MARK" "$CADDYFILE"; then cp -p "$CADDYFILE" "$CADDYFILE.bak-$(date +%Y%m%d%H%M%S)"; fi
  TMPC="$(mktemp)"; printf '%s' "$CADDY_CONF" > "$TMPC"
  caddy validate --adapter caddyfile --config "$TMPC" >/dev/null || { rm -f "$TMPC"; die "Caddyfile 校验失败"; }
  install -m 644 "$TMPC" "$CADDYFILE"; rm -f "$TMPC"
  chown -R caddy:caddy /var/log/caddy 2>/dev/null || true
  systemctl enable --now caddy >/dev/null
  systemctl reload caddy
fi

# ---------- 4. 防火墙：放行 80/443 ----------
say "防火墙"
run "ufw allow 80/tcp >/dev/null"
run "ufw allow 443/tcp >/dev/null"

# ---------- 5. 健康检查（走 HTTPS） ----------
say "HTTPS 健康检查 https://$DOMAIN/healthz"
OK=0
if [ "$DRY" = 1 ]; then
  echo "[dry-run] curl -fsS https://$DOMAIN/healthz（最多等 120 秒，首次要申请证书）"; OK=1
else
  for i in $(seq 1 40); do
    if curl -fsS --max-time 5 "https://$DOMAIN/healthz" >/dev/null 2>&1; then OK=1; echo "HTTPS_OK"; break; fi
    sleep 3
  done
fi
if [ "$OK" = 1 ]; then
  if [ "$KEEP_5174" = 0 ]; then
    # RP R-16：docker 发布的端口绕过 ufw；.env 的 ZY_BIND 没改成 127.0.0.1（没加 --update-env 时只提示）就不能说「已只监听本机」
    if [ "$(getv ZY_BIND)" = "127.0.0.1" ]; then
      say "HTTPS 已通：关掉 5174 对外端口（容器已只监听 127.0.0.1）"
      run "ufw delete allow 5174/tcp >/dev/null 2>&1 || true"
      if [ "$DRY" != 1 ] && command -v ss >/dev/null 2>&1 && ss -ltnH 'sport = :5174' 2>/dev/null | awk '{print $4}' | grep -vqE '^127\.0\.0\.1:'; then
        warn "5174 仍在非 127.0.0.1 上监听（容器未按新 ZY_BIND 重建？）：请确认 docker compose up -d 已执行"
      fi
    else
      warn "ZY_BIND 现值不是 127.0.0.1：docker 发布的 5174 会绕过 ufw 继续对外（明文 HTTP）。加 --update-env 重跑，或手工改 .env 后 docker compose up -d"
    fi
  fi
else
  warn "HTTPS 还没通（看 journalctl -u caddy）：5174 暂不关闭，修好后重跑本脚本"
fi

# ---------- 6. 平台租户（可选） ----------
if [ -n "$INIT_TENANT" ]; then
  say "平台租户初始化"
  if [ "$DRY" = 1 ]; then
    bash "$(dirname "$0")/init-platform-tenant.sh" --name "$INIT_TENANT" --dry-run
  else
    bash "$SRC/deploy/init-platform-tenant.sh" --name "$INIT_TENANT"
  fi
fi

say "完成。编辑链接和成片链接的域名来自 PUBLIC_BASE_URL=$(getv PUBLIC_BASE_URL 2>/dev/null || echo "https://$DOMAIN")"
[ "$DRY" = 1 ] && echo "DRY_RUN_OK"
exit 0
