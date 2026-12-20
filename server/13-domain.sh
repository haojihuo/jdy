#!/usr/bin/env bash
# 13：给 jdy2（5174）加域名 + HTTPS 入口（https://<JDY2_DOMAIN>，443），IP:5174 入口原样保留。幂等，可反复跑。
#     证书：事先用 push.ps1 推到 /opt/jdy2/ssl/fullchain.pem 与 /opt/jdy2/ssl/privkey.key（600，root）。
#     步骤：校验证书 → jdy2.conf 写 JDY2_DOMAIN / JDY2_SSL_CERT / JDY2_SSL_KEY / JDY2_PUBLIC_BASE
#          → 04-fpm-nginx.sh 渲染 jdy2-domain.conf（-t 后 reload）→ 各服务 .env 公网地址切到域名（config:clear）
#          → 05-frontend.sh 重新构建前端（API 基址 = https 域名）→ 健康（--resolve 到本机，不依赖 CDN / DNS）。
#     用法：bash 13-domain.sh <域名>          首次（把域名写进 jdy2.conf）
#           bash 13-domain.sh                 之后（从 jdy2.conf 读）
#           SKIP_FRONTEND=1 bash 13-domain.sh  只改 nginx / .env，不重建前端
#     红线：只写 /opt/jdy2/** 与 /etc/nginx/conf.d/jdy2-domain.conf；nginx 只 -t + reload；现网 5173 / jdy-* 一个字节不碰。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf

SSL_DIR=$JDY2_ROOT/ssl
CERT=${JDY2_SSL_CERT:-$SSL_DIR/fullchain.pem}
KEY=${JDY2_SSL_KEY:-$SSL_DIR/privkey.key}
DOMAIN=${1:-${JDY2_DOMAIN:-}}
[[ -n "$DOMAIN" ]] || die "用法：13-domain.sh <域名>（或先在 jdy2.conf 写 JDY2_DOMAIN）"
[[ "$DOMAIN" =~ ^[a-z0-9.-]+$ ]] || die "域名不合法：$DOMAIN"

# jdy2-multihost: 多机里公网证书只在入口机上。
#   入口机（MH_EDGE）   只做证书、jdy2.conf、nginx 入口（第 1～3 步）和健康；没有服务的 .env，也不构建前端
#   应用机 / 任务机（MH_INNER）  没有公网证书：跳过第 1 步，nginx 那一步渲染的是内网域名站点，.env 照改，前端只在任务机构建
#   数据库机、卫星机     没有这些，直接跳过
MH_INNER=0; MH_EDGE=0
if ! is_single_host; then
  if code_host && ! has_role edge; then MH_INNER=1; need_secrets
  elif has_role edge && ! code_host; then MH_EDGE=1
  elif ! code_host; then log "跳过 $(basename "$0")：这台（$JDY2_ROLES）没有域名入口"; exit 0
  fi
fi

if (( MH_INNER )); then
log "1) 证书：公网证书在入口机上，这台用内网证书（04-fpm-nginx.sh 管）"
else
# ---- 1. 证书 ------------------------------------------------------------------------------
log "1) 证书 $CERT"
[[ -s "$CERT" && -s "$KEY" ]] || die "缺证书 / 私钥：先 push.ps1 -Local <pem> -Remote $CERT 与 -Local <key> -Remote $KEY"
guard_path "$CERT"; guard_path "$KEY"
chown root:root "$CERT" "$KEY"; chmod 644 "$CERT"; chmod 600 "$KEY"; chmod 700 "$SSL_DIR"
openssl x509 -in "$CERT" -noout >/dev/null 2>&1 || die "证书不是 PEM x509"
# 私钥与证书配对（公钥指纹比对，兼容 RSA / EC）
pub_c=$(openssl x509 -in "$CERT" -noout -pubkey 2>/dev/null | openssl md5 | cut -d' ' -f2)
pub_k=$(openssl pkey -in "$KEY" -pubout 2>/dev/null | openssl md5 | cut -d' ' -f2)
[[ -n "$pub_c" && "$pub_c" == "$pub_k" ]] || die "私钥与证书不配对"
san=$(openssl x509 -in "$CERT" -noout -ext subjectAltName 2>/dev/null | tr -d ' ' | tr ',' '\n' | grep -oE 'DNS:.*' | sed 's/^DNS://' | tr '\n' ' ')
wild="*.${DOMAIN#*.}"
if ! grep -qwF -- "$DOMAIN" <<<"$san" && ! grep -qwF -- "$wild" <<<"$san"; then
  die "证书 SAN（$san）不覆盖 $DOMAIN"
fi
exp=$(openssl x509 -in "$CERT" -noout -enddate | cut -d= -f2)
days=$(( ( $(date -d "$exp" +%s) - $(date +%s) ) / 86400 ))
(( days > 0 )) || die "证书已过期（$exp）"
(( days > 30 )) || warn "证书 $days 天后过期（$exp）"
chain=$(grep -c 'BEGIN CERTIFICATE' "$CERT")
echo "   SAN: $san"
echo "   到期: $exp（$days 天）  链内证书数: $chain$( (( chain < 2 )) && echo '（只有叶子证书，部分客户端可能提示链不完整；建议用 fullchain）')"
fi   # MH_INNER

# ---- 2. jdy2.conf -------------------------------------------------------------------------
log "2) jdy2.conf"
set_env "$JDY2_CONF" JDY2_DOMAIN "$DOMAIN"
if (( ! MH_INNER )); then
set_env "$JDY2_CONF" JDY2_SSL_CERT "$CERT"
set_env "$JDY2_CONF" JDY2_SSL_KEY "$KEY"
fi
set_env "$JDY2_CONF" JDY2_PUBLIC_BASE "https://$DOMAIN"
chmod 600 "$JDY2_CONF"
PUBLIC_BASE="https://$DOMAIN"; PUBLIC_DOMAIN="$DOMAIN"
echo "   JDY2_PUBLIC_BASE=$PUBLIC_BASE（IP 入口 http://$PUBLIC_HOST:$FRONT_PORT 仍保留）"

# ---- 3. nginx：443 域名入口（04 渲染 jdy2-domain.conf，-t 后 reload） -------------------------
log "3) nginx 域名入口（04-fpm-nginx.sh）"
# 输出先落日志再挑着显示：原先直接接 grep，04 失败了也当成功往下走（只看 jdy2-domain.conf 在不在，旧文件也算）
if ! bash "$JDY2_BIN/04-fpm-nginx.sh" > "$JDY2_LOG/13-domain-04.log" 2>&1; then
  tail -5 "$JDY2_LOG/13-domain-04.log"; die "04-fpm-nginx.sh 失败（完整输出在 $JDY2_LOG/13-domain-04.log）"
fi
grep -E 'jdy2-domain|domain|止血规则' "$JDY2_LOG/13-domain-04.log" || true
[[ -f /etc/nginx/conf.d/jdy2-domain.conf ]] || die "jdy2-domain.conf 没渲染出来"

# jdy2-multihost: 入口机到这里就完了（04 的输出里已经有各应用机和公网入口的健康）
if (( MH_EDGE )); then
  grep -E '应用机|公网入口' "$JDY2_LOG/13-domain-04.log" || true
  echo JDY2_13_DONE
  exit 0
fi

# ---- 4. 各服务 .env 公网地址 → 域名 -----------------------------------------------------------
log "4) 各服务 .env 公网地址 → $PUBLIC_BASE"
reload_app() {   # <root>  config:clear + chown（不用 optimize:clear，避免清掉路由缓存以外的东西时报错）
  local root="$1"; [[ -f "$root/artisan" ]] || return 0
  artisan "$root" config:clear >/dev/null 2>&1 || true
  artisan "$root" cache:clear >/dev/null 2>&1 || true
  fix_runtime_perms "$root"   # 和 harden.sh 同一口径（原先是 chown -R 运行用户）
}
f="$JDY2_BE/backend/.env";                       set_env "$f" APP_URL "$PUBLIC_BASE"; set_env "$f" OSS_PUBLIC_URL "$PUBLIC_BASE"; reload_app "$JDY2_BE/backend";                echo "   gateway   APP_URL / OSS_PUBLIC_URL"
f="$JDY2_BE/services/company-service/.env"
set_env "$f" OSS_PUBLIC_URL "$PUBLIC_BASE"
set_env "$f" WEIXIN_DOMAIN_VERIFY_BASE_URL "$PUBLIC_BASE"
set_env "$f" WEIXIN_CALLBACK_BASE_URL "$PUBLIC_BASE"
reload_app "$JDY2_BE/services/company-service"
echo "   company   OSS_PUBLIC_URL / WEIXIN_DOMAIN_VERIFY_BASE_URL / WEIXIN_CALLBACK_BASE_URL"
if [[ -f "$JDY2_ROOT/ai-service/.env" ]]; then
  set_env "$JDY2_ROOT/ai-service/.env" AI_REPORT_VIEW_URL "$PUBLIC_BASE/report-view?id={id}"; reload_app "$JDY2_ROOT/ai-service"; echo "   ai        AI_REPORT_VIEW_URL"
fi
if [[ -f "$JDY2_ROOT/weboffice-service/.env" ]]; then
  f="$JDY2_ROOT/weboffice-service/.env"
  set_env "$f" WEBOFFICE_PUBLIC_BASE "${JDY2_WEBOFFICE_PUBLIC_BASE:-$PUBLIC_BASE/wps}"
  set_env "$f" WEBOFFICE_FETCH_ALLOW_HOSTS "$PUBLIC_HOST,$DOMAIN"
  reload_app "$JDY2_ROOT/weboffice-service"; echo "   weboffice WEBOFFICE_PUBLIC_BASE / FETCH_ALLOW_HOSTS（WPS 控制台回调地址要改成 $PUBLIC_BASE/wps）"
fi
if [[ -f "$JDY2_ROOT/hardsys/console/.env" ]]; then
  set_env "$JDY2_ROOT/hardsys/console/.env" HARDSYS_PUBLIC_BASE "$PUBLIC_BASE"; reload_app "$JDY2_ROOT/hardsys/console"; echo "   hardsys   HARDSYS_PUBLIC_BASE"
fi
if [[ -f "$JDY2_ROOT/survey-service/.env" ]]; then
  set_env "$JDY2_ROOT/survey-service/.env" SURVEY_PUBLIC_BASE "${JDY2_SURVEY_PUBLIC_BASE:-$PUBLIC_BASE/s}"; reload_app "$JDY2_ROOT/survey-service"; echo "   survey    SURVEY_PUBLIC_BASE"
fi
if [[ -f "$JDY2_ROOT/bridge-service/.env" ]]; then
  set_env "$JDY2_ROOT/bridge-service/.env" BRIDGE_PUBLIC_BASE "${JDY2_BRIDGE_PUBLIC_BASE:-$PUBLIC_BASE}"; reload_app "$JDY2_ROOT/bridge-service"; echo "   bridge    BRIDGE_PUBLIC_BASE（普惠智巡 Atlas 的 base_url / launch_url / origin 要改成域名）"
fi
# 二维码：QR_PUBLIC_BASE_URL 和（没单独配时）移动 H5 地址都跟着域名走，由 16-qrstudio.sh 统一重写并重启服务。
# 多机部署时 qrstudio 在任务机上：这里只提示，到任务机重跑 16-qrstudio.sh（jdy2.conf 已同步域名）。
if [[ -f "$JDY2_ROOT/qrstudio/conf/qrstudio.env" ]]; then
  if bash "$JDY2_BIN/16-qrstudio.sh" > "$JDY2_LOG/13-domain-16.log" 2>&1; then
    echo "   qrstudio  QR_PUBLIC_BASE_URL / QR_MOBILE_H5_ORIGIN（已重跑 16-qrstudio.sh）"
  else
    warn "16-qrstudio.sh 重跑失败（输出在 $JDY2_LOG/13-domain-16.log）：二维码公网地址 / 移动 H5 地址可能还是旧值"
  fi
else
  echo "   qrstudio  本机未安装；多机部署请到任务机重跑 16-qrstudio.sh（入口码的公网地址 / 移动 H5 地址跟着域名走）"
fi

# ---- 5. 前端重建（VITE_API_BASE_URL = https 域名） -----------------------------------------------
if [[ "${SKIP_FRONTEND:-0}" == 1 ]]; then
  warn "SKIP_FRONTEND=1：前端没有重建，dist 里 API 基址仍是旧值"
else
  log "5) 前端重建（05-frontend.sh，几分钟）"
  if ! bash "$JDY2_BIN/05-frontend.sh" > "$JDY2_LOG/13-domain-05.log" 2>&1; then
    tail -5 "$JDY2_LOG/13-domain-05.log"; die "05-frontend.sh 失败，前端没有重建，dist 里的 API 基址仍是旧值（完整输出在 $JDY2_LOG/13-domain-05.log）"
  fi
  grep -E 'VITE_|API 基址|dist|index=|JDY2_05_DONE' "$JDY2_LOG/13-domain-05.log" | sed -E 's/^(VITE_MQTT_PASSWORD=).*/\1***/' || true
fi

# ---- 6. 健康（--resolve 到本机，不走 CDN / 公网 DNS） --------------------------------------------
log "6) 健康"
hc() { curl -s -o /dev/null -m 15 -w '%{http_code}' --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN$1" || true; }
echo "   https://$DOMAIN/ index=$(hc /)  /up=$(hc /up)  /health=$(hc /health)  /bridge-api/health=$(hc /bridge-api/health)  /s/=$(hc /s/)  /wps/health=$(hc /wps/health)"
echo "   http://$DOMAIN/ → $(curl -s -o /dev/null -m 10 -w '%{http_code} %{redirect_url}' --resolve "$DOMAIN:80:127.0.0.1" "http://$DOMAIN/abc" || true)"
echo "   TLS: $(echo | openssl s_client -connect 127.0.0.1:443 -servername "$DOMAIN" 2>/dev/null | openssl x509 -noout -subject -enddate 2>/dev/null | tr '\n' ' ')"
echo "   API 基址（dist）: $(grep -hoE "https?://($PUBLIC_HOST|$DOMAIN)(:[0-9]+)?" "$JDY2_FE/dist/assets/"*.js 2>/dev/null | sort | uniq -c | tr '\n' ' ')"
echo "   IP 入口仍可用：http://127.0.0.1:$FRONT_PORT/up=$(http_code "http://127.0.0.1:$FRONT_PORT/up")"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
echo JDY2_13_DONE
