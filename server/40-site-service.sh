#!/usr/bin/env bash
# 40：企业官网 site-service（契约 product/27、product/28 S1；接口 product/site-handoff/S1-接口.md，交接单 S1.md）
#     —— /opt/jdy2/site-service、库 jdy2_site（账号 jdy2_site，只对本库）、池 jdy2-site、127.0.0.1:9233、
#        发布根 /opt/jdy2/site-publish（多机有共享盘时 $JDY2_SHARED_DIR/site-publish）、
#        公网入口 /etc/nginx/conf.d/jdy2-site-front.inc（/site/<slug>/ 静态站、/site-api/、/site-preview/、/site-media/），
#        定时任务 /etc/cron.d/jdy2-site（每分钟 schedule:run：每 5 分钟内容源增量重渲 / 维护检查 / 留言补写；只在任务机）。幂等，可反复跑。
#     用法：bash 40-site-service.sh             整套
#           bash 40-site-service.sh --dry-run   什么都不写，只列出会做什么（口令只报有没有，不打印值）
#           bash 40-site-service.sh selftest    只做最后一节的健康检查和自检（不改任何东西）
#     演练：JDY2_SITE_REHEARSE=/tmp/jdy2-<x>/rh bash 40-site-service.sh
#           所有写入都落在演练目录（jdy2.conf、代码、nginx / fpm / cron 片段、网关 .env、发布根都在里面），库用 jdy2_tmp_<x>*，
#           不 reload nginx / php-fpm，自检用 php -S 起在 JDY2_SITE_PORT（演练时必须 195xx）。演练目录里要先放好：
#           jdy2.conf（测试值）、site-service/（代码）、gw.env（假网关 .env）。
#     前置：代码已同步（push-dir / sync-src.sh site-service 与 packages/jdy-log-client）。
#     口令（jdy2.conf，只生成一次，不打印）：
#       · JDY2_SITE_GATEWAY_TOKEN  网关 → site（X-Site-Gateway-Token）。网关那份由第 8 节写。
#       · JDY2_SITE_DB_PASS        本服务的库账号。
#       · 读表单 / 写留言 / 问企业状态用平台统一的 JDY2_INTERNAL_SERVICE_TOKEN（forms / company 现有接口认它）。
#     开关（jdy2.conf）：JDY2_SITE_ENABLED=true、JDY2_SITE_PUBLIC_FORM_ENABLED=true、JDY2_SITE_AI_ENABLED=true、
#       JDY2_SITE_DELEGATE_ENABLED=true（Q3 代建，site 与网关各写一份）、JDY2_SITE_PARTNER_KIT_ENABLED=true（Q2 素材工具）、
#       JDY2_SITE_BASE_DOMAIN=（空 = 路径模式 /site/<slug>/；写了 = 二级域名 <slug>.<域名>，要泛解析和泛域名证书 JDY2_SITE_CERT / JDY2_SITE_KEY）
#     多机（lib.sh 角色）：
#       · 官网有本地文件（发布出来的静态站、上传素材）：没有共享盘时只在任务机上提供（同 page-service），
#         有共享盘（JDY2_SHARED_DIR）时每台应用机都提供、发布根放共享盘；JDY2_SVC_HOST_SITE=<IP> 可单独指定
#       · 不提供官网的放代码机器：只写 jdy2-site-front.inc，把 /site/ 等四个入口转给提供官网的那台（内网 https）
#       · 定时任务只在任务机（cron_filter）；入口机不用跑本脚本（它把整站转给应用机）
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-site.conf、/etc/nginx/conf.d/jdy2-site*.conf|inc、/etc/cron.d/jdy2-site、
#     jdy2-front.conf / jdy2-domain.conf 里加一行 include；不碰现网，不写别的库。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source "$(dirname "${BASH_SOURCE[0]}")/strip-hook.sh"   # 公网入口清头，见该文件
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=all
for a in "$@"; do
  case "$a" in
    --dry-run) MKT_DRY=1 ;;
    selftest) MODE=selftest ;;
    *) die "用法：$0 [--dry-run | selftest]" ;;
  esac
done

# ---- 演练模式：一切落在 /tmp/jdy2-* 下 ---------------------------------------------------------------------
RH=${JDY2_SITE_REHEARSE:-}
if [[ -n "$RH" ]]; then
  [[ "$RH" =~ ^/tmp/jdy2-[A-Za-z0-9._/-]+$ && "$RH" != *..* ]] || die "JDY2_SITE_REHEARSE 只能是 /tmp/jdy2-* 下的目录"
  [[ -f "$RH/jdy2.conf" && -f "$RH/site-service/artisan" ]] || die "演练目录要先放好 jdy2.conf 和 site-service/"
  JDY2_CONF=$RH/jdy2.conf
  JDY2_LOG=$RH/logs; JDY2_BIN=$RH/bin; JDY2_BAK=$RH/backup
  mkdir -p "$JDY2_LOG" "$JDY2_BIN" "$JDY2_BAK"
  log "演练模式：$RH（不 reload 服务，不碰 /etc、/opt）"
else
  need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
fi
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

SITE_PORT=${JDY2_SITE_PORT:-9233}
SITE_NAME=site
if [[ -n "$RH" ]]; then
  SITE_ROOT=$RH/site-service
  SITE_DB=${JDY2_SITE_DB:-jdy2_tmp_s1}
  SITE_DB_USER=${JDY2_SITE_DB_USER:-jdy2_tmp_s1u}
  ETC_NGX=$RH/nginx; ETC_FPM=$RH/php-fpm.d; ETC_CRON=$RH/cron.d
  GW_ENV=$RH/gw.env
  SITE_PUB=$RH/site-publish
  [[ "$SITE_PORT" =~ ^195[0-9][0-9]$ ]] || die "演练端口只能用 195xx（JDY2_SITE_PORT）"
  [[ "$SITE_DB" == jdy2_tmp_* && "$SITE_DB_USER" == jdy2_tmp_* ]] || die "演练库 / 账号只能是 jdy2_tmp_*"
  mkdir -p "$ETC_NGX" "$ETC_FPM" "$ETC_CRON"
else
  SITE_ROOT=$JDY2_ROOT/site-service
  SITE_DB=${DB_PREFIX}site
  SITE_DB_USER=jdy2_site
  ETC_NGX=/etc/nginx/conf.d; ETC_FPM=/etc/php-fpm.d; ETC_CRON=/etc/cron.d
  GW_ENV=$JDY2_BE/backend/.env
  if [[ -n "${JDY2_SHARED_DIR:-}" ]] && ! is_single_host; then SITE_PUB=$JDY2_SHARED_DIR/site-publish; else SITE_PUB=$JDY2_ROOT/site-publish; fi
  [[ "$SITE_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_SITE_PORT 只能用 92xx，现在是 $SITE_PORT"
fi
FRONT_INC=$ETC_NGX/jdy2-site-front.inc
guard_path "$SITE_ROOT"; guard_db "$SITE_DB"
[[ -n "$RH" || -z "${JDY2_SHARED_DIR:-}" || "$SITE_PUB" == "$JDY2_SHARED_DIR"/* ]] || die "发布根不对"
# 发布根不在 guard_path 白名单（共享盘）时只允许 jdy2 的共享盘目录
case "$SITE_PUB" in /opt/jdy2/*|/tmp/jdy2-*) ;; *) [[ -n "${JDY2_SHARED_DIR:-}" && "$SITE_PUB" == "$JDY2_SHARED_DIR/site-publish" ]] || die "红线：发布根 $SITE_PUB" ;; esac

# ---- 官网由哪台机器提供（lib.sh 的 svc_role：site = files 类，JDY2_SVC_HOST_SITE 优先）-------------------------------------
site_host() {
  local h
  if [[ -n "$RH" ]]; then h=127.0.0.1
  else h=$(svc_host site) || die "不知道官网在哪台机器（JDY2_SVC_HOST_SITE / JDY2_WORKER_HOST）"; fi
  printf '%s' "$h"
}
SITE_HOST=$(site_host)
SITE_URL="http://$SITE_HOST:$SITE_PORT"
site_here() { [[ "$SITE_HOST" == 127.0.0.1 ]]; }

if [[ ! -f "$SITE_ROOT/artisan" ]] && site_here; then
  if (( MKT_DRY )); then warn "[dry-run] 缺 $SITE_ROOT（真跑前先同步代码）；下面按「全新部署」列计划"
  else die "缺 $SITE_ROOT（先 push-dir 或 sync-src.sh site-service）"; fi
fi

curl_tok() {   # curl_tok <头名> <口令> <其余 curl 参数...>：输出状态码；口令只进 600 临时文件
  local name=$1 tok=$2 hdr code; shift 2
  hdr=$(umask 077 && mktemp /tmp/jdy2-site-hdr.XXXXXX) || { echo 000; return 0; }
  printf '%s: %s\nAccept: application/json\n' "$name" "$tok" > "$hdr"
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H @"$hdr" "$@" || true)
  rm -f "$hdr"; echo "${code:-000}"
}
env_pair_same() {   # env_pair_same <文件1> <键1> <文件2> <键2>：两边值非空且相同（不打印）
  local a="" b="" line
  [[ -f "$1" && -f "$3" ]] || return 1
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$2="* ]] && a=${line#*=}; done < "$1"
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$4="* ]] && b=${line#*=}; done < "$3"
  a=${a%\"}; a=${a#\"}; b=${b%\"}; b=${b#\"}
  [[ -n "$a" && "$a" == "$b" ]]
}

# ---- 9. 健康 + 自检（selftest 只跑这一节）--------------------------------------------------------------
selftest() {
  local rc=0 code up base="http://127.0.0.1:$SITE_PORT"
  up=$(http_code "$base/up")
  log "健康：/up=$up /health=$(http_code "$base/health")"
  [[ "$up" == 200 ]] || { warn "/up 不是 200"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H 'X-Company-Id: 1' -H 'X-User-Id: 1' "$base/api/v1/website/site" || true)
  log "自检：不带网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带网关口令不是 403"; rc=1; }
  code=$(curl_tok X-Site-Gateway-Token "wrong-$RANDOM" -H 'X-Company-Id: 1' -H 'X-User-Id: 1' "$base/api/v1/website/site")
  log "自检：错的网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "错口令不是 403"; rc=1; }
  code=$(curl_tok X-Site-Gateway-Token "$JDY2_SITE_GATEWAY_TOKEN" -H 'X-Company-Id: 999999' -H 'X-User-Id: 1' "$base/api/v1/website-admin/ping")
  log "自检：非平台企业调平台端（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "非平台企业能进平台端"; rc=1; }
  code=$(http_code "$base/site-api/v1/fallback?slug=no-such-site-x")
  log "自检：公开兜底页（不存在的站点，应为 404）：$code"
  [[ "$code" == 404 ]] || { warn "兜底页不是 404"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d '{"fields":{"phone":"1"}}' "$base/site-api/v1/s/aaaaaaaaaaaaaaaaaaaa/leads" || true)
  log "自检：给不存在的站点留言（应为 404）：$code"
  [[ "$code" == 404 ]] || { warn "留言接口对不存在的站点不是 404"; rc=1; }
  code=$(http_code "$base/site-preview/$(printf 'a%.0s' {1..64})/")
  log "自检：无效预览令牌（应为 404）：$code"
  [[ "$code" == 404 ]] || { warn "无效预览令牌不是 404"; rc=1; }
  [[ -d "$SITE_PUB/_live" ]] && log "发布根：$SITE_PUB（_live 在）" || { warn "发布根 $SITE_PUB/_live 不在"; rc=1; }
  if [[ -f "$SITE_ROOT/artisan" ]]; then
    if (cd "$SITE_ROOT" && runuser -u $RUN_USER -- php artisan site:lint --no-interaction >/dev/null 2>&1); then log "模板安全检查 site:lint：通过"
    else warn "模板安全检查 site:lint 没过（php artisan site:lint 看详情）"; rc=1; fi
  fi
  if [[ -f "$GW_ENV" ]]; then
    env_pair_same "$SITE_ROOT/.env" SITE_GATEWAY_TOKEN "$GW_ENV" SITE_GATEWAY_TOKEN && log "自检：网关与 site 的 SITE_GATEWAY_TOKEN 一致，OK" \
      || { warn "网关与 site 的 SITE_GATEWAY_TOKEN 不一致或为空（企业端全 403）"; rc=1; }
  fi
  if [[ -z "$RH" ]]; then
    log "对外端口上不应该有 $SITE_PORT：$(ss -ltn 2>/dev/null | grep -E ":$SITE_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
    if [[ -f /etc/cron.d/jdy2-site ]]; then log "定时任务：已装；cron 服务=$(cron_service || echo 未运行)"
    else warn "没有 /etc/cron.d/jdy2-site（内容不会自动更新、欠费不会进维护）"; rc=1; fi
  fi
  return $rc
}

# 不提供官网的放代码机器：只把四个公网入口转给提供官网的那台（内网 https，同 04 的 render_page_peer）
peer_front() {
  mkt_put "$FRONT_INC" 644 root:root <<EOF
# jdy2 企业官网公网入口：官网在 $SITE_HOST 上（发布出来的文件在它的本地盘 / 共享盘），这台只转过去。由 40-site-service.sh 生成（多机），别手改。
location ~ ^/(site|site-api|site-preview|site-media|site-library)/ {
        proxy_pass https://$SITE_HOST:$JDY2_INNER_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header Connection "";
        proxy_ssl_verify on;
        proxy_ssl_trusted_certificate $JDY2_INNER_CERT;
        proxy_ssl_name $JDY2_DOMAIN;
        proxy_ssl_server_name on;
        proxy_ssl_session_reuse on;
        client_max_body_size 64k;
        add_header X-Jdy2-None "";
}
EOF
}

if [[ "$MODE" == selftest ]]; then
  [[ -n "${JDY2_SITE_GATEWAY_TOKEN:-}" ]] || die "jdy2.conf 里没有 JDY2_SITE_GATEWAY_TOKEN（先整套跑一遍）"
  site_here || { log "官网不在这台（在 $SITE_HOST）：自检到那台去跑"; exit 0; }
  if selftest; then echo JDY2_40_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi
mkt_dry_init 40

# ---- 0. jdy2.conf：端口、口令、开关 -----------------------------------------------------------------------
if ! grep -qE '^JDY2_SITE_PORT=' "$JDY2_CONF"; then
  if (( MKT_DRY )); then log "[dry-run] jdy2.conf：会追加 JDY2_SITE_PORT=$SITE_PORT"; else printf 'JDY2_SITE_PORT=%s\n' "$SITE_PORT" >> "$JDY2_CONF"; fi
fi
mkt_conf_secret JDY2_SITE_GATEWAY_TOKEN 32
mkt_conf_secret JDY2_SITE_DB_PASS 24
# 官网自有域名与 CDN（product/51）：总开关默认关；模拟解析只给开发服用；ORIGIN_PROBE 在境外的开发服要关（机房会拦）
mkt_conf_default JDY2_SITE_CUSTOM_DOMAIN_ENABLED false
mkt_conf_default JDY2_SITE_DOMAIN_SIMULATE_DNS false
mkt_conf_default JDY2_SITE_ORIGIN_PROBE true
mkt_conf_default JDY2_SITE_ENABLED true
mkt_conf_default JDY2_SITE_PUBLIC_FORM_ENABLED true
mkt_conf_default JDY2_SITE_LIBRARY_AUTOFILL false   # 平台素材库（product/50）：AI 起稿首屏没图时按行业自动配一套，默认关
mkt_conf_default JDY2_SITE_AI_ENABLED true   # 契约 H9：AI 起稿默认开（没有模型密钥时接口自己回「暂不可用」）
(( MKT_DRY )) || { chmod 600 "$JDY2_CONF"; load_conf; }
for k in JDY2_SITE_ENABLED JDY2_SITE_PUBLIC_FORM_ENABLED JDY2_SITE_AI_ENABLED JDY2_SITE_LIBRARY_AUTOFILL; do
  case "${!k:-}" in true|false) ;; *) die "$k 只能是 true / false" ;; esac
done
for k in JDY2_SITE_CUSTOM_DOMAIN_ENABLED JDY2_SITE_DOMAIN_SIMULATE_DNS JDY2_SITE_ORIGIN_PROBE; do
  case "${!k:-}" in true|false) ;; *) die "$k 只能是 true / false" ;; esac
done
BASE_DOMAIN=${JDY2_SITE_BASE_DOMAIN:-}
[[ -z "$BASE_DOMAIN" || "$BASE_DOMAIN" =~ ^([a-z0-9-]+\.)+[a-z]{2,}$ ]] || die "JDY2_SITE_BASE_DOMAIN 不是域名"
if (( ! MKT_DRY )); then
  for o in JDY2_INTERNAL_SERVICE_TOKEN JDY2_BILLING_INTERNAL_TOKEN JDY2_OPS_GATEWAY_TOKEN JDY2_OPS_INTERNAL_TOKEN JDY2_CUSTOPS_GATEWAY_TOKEN \
           JDY2_GATEWAY_INTERNAL_TOKEN JDY2_LOG_INTERNAL_TOKEN JDY2_MARKET_INTERNAL_TOKEN JDY2_PARTNER_INTERNAL_TOKEN JDY2_AI_INTERNAL_TOKEN; do
    [[ -z "${!o:-}" || "$JDY2_SITE_GATEWAY_TOKEN" != "${!o}" ]] || die "JDY2_SITE_GATEWAY_TOKEN 不能和 $o 相同"
  done
fi

if ! site_here; then
  log "官网由 $SITE_HOST 提供（这台 $JDY2_ROLES）：只写公网入口转发"
  peer_front
  echo JDY2_40_PEER_DONE
  exit 0
fi

# ---- 1. 数据库 + 单独的账号（只对 jdy2_site）--------------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 库 $SITE_DB：$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$SITE_DB'" | sed 's/^1$/已有/;s/^0$/没有 → 会建/')"
  log "[dry-run] 账号 $SITE_DB_USER（会 CREATE IF NOT EXISTS + ALTER 口令 + GRANT 本库）"
else
  mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$SITE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$SITE_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_SITE_DB_PASS';
CREATE USER IF NOT EXISTS '$SITE_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_SITE_DB_PASS';
ALTER USER '$SITE_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_SITE_DB_PASS';
ALTER USER '$SITE_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_SITE_DB_PASS';
GRANT ALL ON \`$SITE_DB\`.* TO '$SITE_DB_USER'@'localhost';
GRANT ALL ON \`$SITE_DB\`.* TO '$SITE_DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
  if [[ -z "$RH" ]]; then
    db_grant_extra_hosts "$SITE_DB_USER" "$JDY2_SITE_DB_PASS" "GRANT ALL ON \`$SITE_DB\`.* TO '$SITE_DB_USER'@'@HOST@'" || die "给内网来源建 $SITE_DB_USER 账号失败"
  fi
  others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$SITE_DB_USER''@%' AND table_schema <> '$SITE_DB'" || echo '?')
  globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee LIKE '''$SITE_DB_USER''@%' AND privilege_type <> 'USAGE'" || echo '?')
  [[ "$others" == 0 && "$globals" == 0 ]] || die "账号 $SITE_DB_USER 在别的库上有权限（库级 $others 项、全局 $globals 项），先查清楚"
  log "库 $SITE_DB、账号 $SITE_DB_USER 就绪（只对本库有权限）"
fi

# ---- 2. 发布根（运行用户可写；nginx 只从 _live 出文件）---------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 发布根 $SITE_PUB（$RUN_USER 750；_live 755）：$([[ -d "$SITE_PUB" ]] && echo 已有 || echo 会建)"
else
  install -d -m 755 -o $RUN_USER -g $RUN_GROUP "$SITE_PUB"
  install -d -m 755 -o $RUN_USER -g $RUN_GROUP "$SITE_PUB/_live"
  [[ -L "$SITE_PUB" || -L "$SITE_PUB/_live" ]] && die "发布根或 _live 是软链，不敢用：$SITE_PUB"
fi

# ---- 3. site .env ------------------------------------------------------------------------------------
f="$SITE_ROOT/.env"
if [[ ! -f "$f" ]] && (( ! MKT_DRY )); then
  if [[ -f "$SITE_ROOT/.env.example" ]]; then cp "$SITE_ROOT/.env.example" "$f"; else : > "$f"; fi
fi
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }
mkt_env "$f" APP_NAME jdy2-site
mkt_env "$f" APP_ENV production
mkt_env "$f" APP_DEBUG false
mkt_env "$f" APP_TIMEZONE Asia/Shanghai
mkt_env "$f" APP_URL "http://127.0.0.1:$SITE_PORT"
mkt_env "$f" LOG_CHANNEL daily
mkt_env "$f" LOG_DAILY_DAYS 30
mkt_env "$f" LOG_LEVEL info
mkt_env "$f" DB_CONNECTION mysql
mkt_env "$f" DB_HOST "$(db_host)"
mkt_env "$f" DB_PORT 3306
mkt_env "$f" DB_DATABASE "$SITE_DB"
mkt_env "$f" DB_USERNAME "$SITE_DB_USER"
mkt_env "$f" DB_PASSWORD "$JDY2_SITE_DB_PASS"
mkt_env "$f" CACHE_STORE file
[[ -n "$RH" ]] || cache_env "$f" site   # jdy2-multihost: 放代码的机器不止一台时缓存（预览令牌、限流）放共用 Redis
mkt_env "$f" SESSION_DRIVER array
mkt_env "$f" QUEUE_CONNECTION sync
mkt_env "$f" SITE_ENABLED "${JDY2_SITE_ENABLED:-true}"
mkt_env "$f" SITE_AI_ENABLED "${JDY2_SITE_AI_ENABLED:-true}"
mkt_env "$f" SITE_PUBLIC_FORM_ENABLED "${JDY2_SITE_PUBLIC_FORM_ENABLED:-true}"
mkt_env "$f" SITE_LIBRARY_AUTOFILL "${JDY2_SITE_LIBRARY_AUTOFILL:-false}"
mkt_env "$f" SITE_GATEWAY_TOKEN "$JDY2_SITE_GATEWAY_TOKEN"
mkt_env "$f" SITE_PLATFORM_COMPANY_IDS "${JDY2_PLATFORM_COMPANY_ID:-1}"
mkt_env "$f" SITE_BASE_DOMAIN "$BASE_DOMAIN"
mkt_env "$f" SITE_PUBLIC_BASE "$PUBLIC_BASE"
mkt_env "$f" SITE_PUBLISH_ROOT "$SITE_PUB"
mkt_env "$f" SITE_CUSTOM_DOMAIN_ENABLED "${JDY2_SITE_CUSTOM_DOMAIN_ENABLED:-false}"
mkt_env "$f" SITE_DOMAIN_SIMULATE_DNS "${JDY2_SITE_DOMAIN_SIMULATE_DNS:-false}"
mkt_env "$f" SITE_ORIGIN_PROBE "${JDY2_SITE_ORIGIN_PROBE:-true}"
mkt_env "$f" SITE_CDN_EGRESS_IPS "${JDY2_SITE_CDN_EGRESS_IPS:-}"   # 本服务器出口公网 IP（NAT 后面要写），平台页提示用
mkt_env "$f" SITE_DOMAIN_BLOCKED "${JDY2_SITE_DOMAIN_BLOCKED:-}"   # 平台自己的域名，客户不能绑
if [[ -n "$RH" ]]; then
  mkt_env "$f" COMPANY_SERVICE_URL "http://127.0.0.1:1"
  mkt_env "$f" FORMS_SERVICE_URL "http://127.0.0.1:1"
  mkt_env "$f" BILLING_URL "http://127.0.0.1:1"
  mkt_env "$f" LOG_SERVICE_URL ""
else
  mkt_env "$f" COMPANY_SERVICE_URL "$(svc_url company 9207)"
  mkt_env "$f" FORMS_SERVICE_URL "$(svc_url forms 9202)"
  mkt_env "$f" BILLING_URL "$(svc_url billing "${JDY2_BILLING_PORT:-9225}")"
  mkt_env "$f" LOG_SERVICE_URL "$(svc_url log "${JDY2_LOG_PORT:-9231}")"
fi
mkt_env "$f" INTERNAL_SERVICE_TOKEN "${JDY2_INTERNAL_SERVICE_TOKEN:-}"
[[ -n "${JDY2_INTERNAL_SERVICE_TOKEN:-}" ]] || warn "jdy2.conf 没有 JDY2_INTERNAL_SERVICE_TOKEN：读表单、写留言、问企业状态都会失败"
mkt_env "$f" BILLING_ENABLED "${JDY2_BILLING_ENABLED:-true}"
mkt_env "$f" BILLING_INTERNAL_TOKEN "${JDY2_BILLING_INTERNAL_TOKEN:-}"
mkt_env "$f" LOG_INTERNAL_TOKEN "${JDY2_LOG_TOKEN_SITE:-${JDY2_LOG_INTERNAL_TOKEN:-}}"
mkt_env "$f" LOG_SERVICE_NAME site
[[ -n "${JDY2_LOG_TOKEN_SITE:-}" || -z "${JDY2_LOG_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 没有 JDY2_LOG_TOKEN_SITE：审计暂用共享口令——先 bash $JDY2_BIN/31-log-service.sh issue-token site 再重跑本脚本"
# AI 起稿 / 改写 / SEO（S4 app/SiteAi）：记点数走 ai-service 内部口令；模型密钥照 22 的读法——
# 本服务 .env 已有非空值就不覆盖；否则 jdy2.conf 的 JDY2_SITE_<键>，再否则从本实例 ai-service 的 .env 只读复制。值不经命令行、不打印。
if [[ -n "$RH" ]]; then
  mkt_env "$f" AI_SERVICE_URL "http://127.0.0.1:1"
else
  mkt_env "$f" AI_SERVICE_URL "$(svc_url ai "${JDY2_AI_PORT:-9213}")"
fi
if [[ -n "${JDY2_AI_INTERNAL_TOKEN:-}" ]]; then mkt_env "$f" AI_INTERNAL_TOKEN "$JDY2_AI_INTERNAL_TOKEN"
else warn "jdy2.conf 没有 JDY2_AI_INTERNAL_TOKEN（先跑 08-ai-service.sh）：AI 起稿不记点数、查不了额度"; fi
site_ai_env=$JDY2_ROOT/ai-service/.env
site_copy_key() {   # site_copy_key <键>：见上
  local key=$1 conf="JDY2_SITE_$1" v="" line has=0
  if [[ -f "$f" ]]; then
    while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" =~ ^$key=.+ ]] && has=1; done < "$f"
  fi
  (( has )) && { log "   $key：本服务 .env 已有，不覆盖"; return 0; }
  if [[ -n "${!conf:-}" ]]; then v=${!conf}
  elif [[ -z "$RH" && -f "$site_ai_env" ]]; then
    while IFS= read -r line || [[ -n "$line" ]]; do line=${line%$'\r'}; [[ "$line" == "$key="* ]] && v=${line#*=}; done < "$site_ai_env"
    v=${v#\"}; v=${v%\"}; v=${v#\'}; v=${v%\'}
  fi
  if [[ -n "$v" ]]; then mkt_env "$f" "$key" "$v"; log "   $key：已写（${#v} 位）"; fi
}
for k in DEEPSEEK_API_KEY DEEPSEEK_BASE_URL MOONSHOT_API_KEY DASHSCOPE_API_KEY ZHIPU_API_KEY; do site_copy_key "$k"; done
grep -qE '^DEEPSEEK_API_KEY=.+' "$f" 2>/dev/null || warn "没有 DEEPSEEK_API_KEY：AI 起稿会回「暂不可用」（jdy2.conf 写 JDY2_SITE_DEEPSEEK_API_KEY，或先让 ai-service 的 .env 有它）"
# jdy2-site: FD7 服务商上架与分销（契约 product/29）：Q3 代建（SiteDelegate）、Q2 素材工具（SitePartnerKit）、Q5 主题市场（SiteMarket）、
# S5 平台 2FA（SiteAdmin）。口令只从 jdy2.conf 现有的值读（26 / 24 / 36 生成的），这里不生成、不打印；没有就留空 = 相应功能 fail-closed。
mkt_conf_default JDY2_SITE_DELEGATE_ENABLED true
mkt_conf_default JDY2_SITE_PARTNER_KIT_ENABLED true
(( MKT_DRY )) || load_conf
for k in JDY2_SITE_DELEGATE_ENABLED JDY2_SITE_PARTNER_KIT_ENABLED; do
  case "${!k:-true}" in true|false) ;; *) die "$k 只能是 true / false" ;; esac
done
mkt_env "$f" SITE_DELEGATE_ENABLED "${JDY2_SITE_DELEGATE_ENABLED:-true}"
mkt_env "$f" SITE_PARTNER_KIT_ENABLED "${JDY2_SITE_PARTNER_KIT_ENABLED:-true}"
if [[ -n "$RH" ]]; then
  site_partner_url="http://127.0.0.1:1"; site_market_url="http://127.0.0.1:1"; site_ops_url="http://127.0.0.1:1"
else
  site_partner_url=$(svc_url partner "${JDY2_PARTNER_PORT:-9229}") || die "算不出 partner-service 地址"
  site_market_url=$(svc_url market "${JDY2_MARKET_PORT:-9226}") || die "算不出 market-service 地址"
  site_ops_url=$(svc_url ops "${JDY2_OPS_PORT:-9222}") || die "算不出 ops-service 地址"
fi
mkt_env "$f" ATOMIC_PARTNER_URL "$site_partner_url"   # Q3
mkt_env "$f" PARTNER_URL "$site_partner_url"          # Q2
mkt_env "$f" ATOMIC_MARKET_URL "$site_market_url"     # Q3
mkt_env "$f" MARKET_URL "$site_market_url"            # Q2
mkt_env "$f" MARKET_SERVICE_URL "$site_market_url"    # Q5
mkt_env "$f" PARTNER_INTERNAL_TOKEN "${JDY2_PARTNER_INTERNAL_TOKEN:-}"
mkt_env "$f" MARKET_INTERNAL_TOKEN "${JDY2_MARKET_INTERNAL_TOKEN:-}"
[[ -n "${JDY2_PARTNER_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 没有 JDY2_PARTNER_INTERNAL_TOKEN（先跑 24-partner-service.sh）：代建授权、服务商素材都不放行"
[[ -n "${JDY2_MARKET_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 没有 JDY2_MARKET_INTERNAL_TOKEN（先跑 26-market-service.sh）：代建授权、素材提交上架、主题市场授权都不可用"
mkt_env "$f" SITE_OPS_URL "$site_ops_url"
mkt_env "$f" SITE_OPS_INTERNAL_TOKEN "${JDY2_OPS_INTERNAL_TOKEN:-}"
[[ -n "${JDY2_OPS_INTERNAL_TOKEN:-}" ]] || warn "jdy2.conf 没有 JDY2_OPS_INTERNAL_TOKEN（先跑 36-ops-service.sh）：平台端 2FA 校验不可用（下线 / 恢复 / 代客调整 503）"
# Q2 服务商素材安装目录（S1 渲染器从这里加载已上架的服务商区块 / 主题）：php-fpm 运行用户可写；多机有共享盘时放共享盘（每台渲染机都要看得到）
if [[ -z "$RH" && -n "${JDY2_SHARED_DIR:-}" ]] && ! is_single_host; then SITE_KIT_DIR=$JDY2_SHARED_DIR/site-kit; else SITE_KIT_DIR=$SITE_ROOT/storage/app/site-kit; fi
mkt_env "$f" SITE_KIT_STORAGE "$SITE_KIT_DIR"
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }

# ---- 4. composer / key / migrate -----------------------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会执行：composer install --no-dev；APP_KEY 没有就 key:generate；migrate --force；config:cache；site:lint"
  log "[dry-run] 素材安装目录 $SITE_KIT_DIR：$([[ -d "$SITE_KIT_DIR" ]] && echo 已有 || echo 会建)（$RUN_USER 可写 2770）"
else
  mkdir -p "$SITE_ROOT/storage/logs" "$SITE_ROOT/storage/app/private" "$SITE_ROOT/storage/framework/"{cache/data,sessions,views} "$SITE_ROOT/bootstrap/cache"
  log "composer install"
  if ! (cd "$SITE_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
    composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
    (cd "$SITE_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
  fi
  (cd "$SITE_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
  chown -R $RUN_USER:$RUN_GROUP "$SITE_ROOT/storage" "$SITE_ROOT/bootstrap/cache"
  chmod -R u+rwX,g+rwX "$SITE_ROOT/storage" "$SITE_ROOT/bootstrap/cache"
  if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$SITE_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成（暂存留言用它加密：别轮换）"; fi
  artisan "$SITE_ROOT" optimize:clear >/dev/null
  artisan "$SITE_ROOT" migrate --force > "$JDY2_LOG/migrate-site.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-site.log"; die "site migrate 失败"; }
  log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-site.log" || true) 个已执行"
  artisan "$SITE_ROOT" config:cache >/dev/null || die "config:cache 失败"
  artisan "$SITE_ROOT" view:clear >/dev/null || true
  chown -R $RUN_USER:$RUN_GROUP "$SITE_ROOT/storage" "$SITE_ROOT/bootstrap/cache"
  [[ -n "$RH" ]] || fix_runtime_perms "$SITE_ROOT"
  # Q2 安装目录（installed/sections、installed/themes、versions、preview）：运行用户可写，别人不可读
  case "$SITE_KIT_DIR" in /opt/jdy2/*|/tmp/jdy2-*) ;; *) [[ -n "${JDY2_SHARED_DIR:-}" && "$SITE_KIT_DIR" == "$JDY2_SHARED_DIR/site-kit" ]] || die "红线：素材目录 $SITE_KIT_DIR" ;; esac
  for d in "$SITE_KIT_DIR" "$SITE_KIT_DIR/installed" "$SITE_KIT_DIR/installed/sections" "$SITE_KIT_DIR/installed/themes" "$SITE_KIT_DIR/versions" "$SITE_KIT_DIR/preview"; do
    install -d -m 2770 -o $RUN_USER -g $RUN_GROUP "$d"
  done
  [[ -L "$SITE_KIT_DIR" ]] && die "素材目录是软链，不敢用：$SITE_KIT_DIR"
  runuser -u $RUN_USER -- test -w "$SITE_KIT_DIR/installed/sections" || die "素材安装目录 $SITE_KIT_DIR 对 $RUN_USER 不可写"
  log "素材安装目录 $SITE_KIT_DIR（$RUN_USER 可写）"
  chown -R root:root "$SITE_ROOT/app" "$SITE_ROOT/config" "$SITE_ROOT/routes" "$SITE_ROOT/database" "$SITE_ROOT/public" "$SITE_ROOT/resources" "$SITE_ROOT/bootstrap/app.php" "$SITE_ROOT/bootstrap/providers.php" 2>/dev/null || true
  chmod -R go-w "$SITE_ROOT/app" "$SITE_ROOT/config" "$SITE_ROOT/routes" "$SITE_ROOT/database" "$SITE_ROOT/public" "$SITE_ROOT/resources" 2>/dev/null || true
fi

# ---- 5. php-fpm 池 + 服务站点（只听 127.0.0.1 / 内网地址）-----------------------------------------------------
mkt_put "$ETC_FPM/jdy2-$SITE_NAME.conf" 644 root:root <<EOF
; php-fpm 池：jdy2-$SITE_NAME  （第二套实例的企业官网微服务，$SITE_ROOT）
; 由 40-site-service.sh 生成，别手改。
[jdy2-$SITE_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$SITE_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 600s   ; AI 起稿（S4）单次可到几分钟
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$SITE_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 600
php_admin_value[upload_max_filesize] = 11M
php_admin_value[post_max_size] = 12M
EOF
pool_changed=$MKT_PUT_CHANGED
if (( ! MKT_DRY )) && [[ -z "$RH" ]]; then
  php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
  if (( pool_changed )) || [[ ! -S /run/php-fpm/jdy2-$SITE_NAME.sock ]]; then systemctl reload php-fpm; fi
  for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$SITE_NAME.sock ]] && break; sleep 0.5; done
  [[ -S /run/php-fpm/jdy2-$SITE_NAME.sock ]] || die "池 jdy2-$SITE_NAME socket 没起来"
fi
sec_php_inc=""
[[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]] && sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
if (( ! MKT_DRY )) && [[ -z "$RH" ]]; then strip_snap "$ETC_NGX"; fi
mkt_put "$ETC_NGX/jdy2-$SITE_NAME.conf" 644 root:root <<EOF
upstream jdy2_${SITE_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$SITE_NAME.sock;
}
# 官网公开文件的缓存时间（jdy2-site-front.inc、jdy2-site-host.conf 用）。文件名或 ?v= 由内容算出来的，内容变了地址就变 → 一年；
# 其余（页面、不带 v 的样式、主题自带图）每次都问一遍。只对打得开的文件生效，404 走 @site_fallback，不带这个头。
map "\$uri?\$args" \$jdy2_site_cache {
    default "no-cache";
    "~/_media/[a-f0-9]{32}(?:-[0-9]{2,4})?\\.(?:jpg|png|webp|gif|pdf|docx?|xlsx?)\\?"  "public, max-age=31536000, immutable";
    "~/_assets/inline-[a-f0-9]{12}\\.js\\?"                                             "public, max-age=31536000, immutable";
    "~/_assets/site\\.(?:css|js)\\?v=[a-f0-9]{12}\$"                                       "public, max-age=31536000, immutable";
}
server {
$(jdy2_listen "$SITE_PORT")
    server_name _;
    root $SITE_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$SITE_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$SITE_NAME.error.log warn;
    client_max_body_size 12m;
    gzip off;
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    $sec_php_inc
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${SITE_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_read_timeout 600s;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
svc_changed=$MKT_PUT_CHANGED

# ---- 6. 公网入口 jdy2-site-front.inc（由 jdy2-front.conf / jdy2-domain.conf include）------------------------------
# /site/<slug>/… 只从 <发布根>/_live/<slug> 出文件（_live/<slug> → ../<id>/current → v<n>）；文件没有 → @site_fallback 问 site-service
# （旧 slug 301、维护中 503、其它 404）。目录地址不带斜杠时补斜杠（页面里的链接都是相对地址）。
SITE_CSP="default-src 'self'; img-src 'self' https: data:; media-src 'self' https:; script-src 'self' https://hm.baidu.com https://js.users.51.la; style-src 'self' 'unsafe-inline'; font-src 'self' data:; connect-src 'self' https://hm.baidu.com; frame-src 'none'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'"
site_headers() {   # 缩进 8 格
  cat <<EOF
        add_header Content-Security-Policy "$SITE_CSP" always;
        add_header X-Content-Type-Options nosniff always;
        add_header Referrer-Policy strict-origin-when-cross-origin always;
        add_header X-Frame-Options SAMEORIGIN always;
        add_header Strict-Transport-Security "max-age=${JDY2_HSTS_MAX_AGE:-15552000}" always;
EOF
}
proxy_site() {   # 缩进 8 格：转给 site-service，浏览器同名的身份头一律清掉
  cat <<EOF
        proxy_pass http://127.0.0.1:$SITE_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Connection "";
        proxy_set_header X-Site-Gateway-Token "";
        proxy_set_header X-Company-Id "";
        proxy_set_header X-User-Id "";
        proxy_set_header X-Platform-Admin "";
        proxy_set_header X-Internal-Service-Token "";
        proxy_set_header Cookie "";
        proxy_set_header Authorization "";
EOF
}
mkt_put "$FRONT_INC" 644 root:root <<EOF
# jdy2 企业官网公网入口（路径模式 /site/<slug>/）。由 40-site-service.sh 生成，别手改。发布根 $SITE_PUB。
location = /site/ { return 404; }
location ~ "^/site/([a-z0-9-]{3,32})\$" { return 301 /site/\$1/; }
# 页面地址（最后一段没有点）不带斜杠 → 补斜杠
location ~ "^/site/([a-z0-9-]{3,32})/((?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+)\$" { return 301 /site/\$1/\$2/; }
location ~ "^/site/(?<site_slug>[a-z0-9-]{3,32})/(?<site_path>.*)\$" {
        root $SITE_PUB/_live;
        autoindex off;
        if (\$site_path ~ "(^|/)\.") { return 404; }
        try_files /\$site_slug/\$site_path /\$site_slug/\$site_path/index.html @site_fallback;
        access_log /var/log/nginx/jdy2-site-public.access.log $(jdy2_access_fmt);
        # 页面 no-cache；文件名是内容哈希的图片、脚本一年（见 jdy2-site.conf 里的 map）
        add_header Cache-Control \$jdy2_site_cache;
$(site_headers)
}
location @site_fallback {
$(proxy_site | sed "s#proxy_pass http://127.0.0.1:$SITE_PORT;#proxy_pass http://127.0.0.1:$SITE_PORT/site-api/v1/fallback?slug=\$site_slug\&path=\$site_path;#")
}
# 公开接口：留言、访问统计、加载更多（站点页面用相对 /site-api/ 调）
location ^~ /site-api/ {
$(proxy_site)
        client_max_body_size 64k;
}
# 预览（iframe；响应头 CSP sandbox 由 site-service 自己发）
location ^~ /site-preview/ {
$(proxy_site)
        client_max_body_size 1k;
        add_header X-Jdy2-None "";
}
# 编辑器里看素材缩略图（文件名是内容哈希，不可猜）
location ~ "^/site-media/([0-9]{1,18})/media/([a-f0-9]{32}(?:-[0-9]{2,4})?\.(?:jpg|png|webp|gif|pdf|doc|docx|xls|xlsx))\$" {
        alias $SITE_PUB/\$1/media/\$2;
        expires 30d;
        add_header Content-Security-Policy "default-src 'none'; sandbox" always;
        add_header X-Content-Type-Options nosniff always;
}
# 平台素材库图片（product/50；文件名带内容哈希，永远不变 → 缓存一年；下架也不删文件，旧官网不坏图）
location ^~ /site-library/ {
        if (\$uri !~ "^/site-library/[a-z0-9][a-z0-9-]*\.[a-f0-9]+\.webp\$") { return 404; }
        alias $SITE_PUB/_library/;
        autoindex off;
        access_log off;
        add_header Cache-Control "public, max-age=31536000, immutable";
        add_header Content-Security-Policy "default-src 'none'; sandbox" always;
        add_header X-Content-Type-Options nosniff always;
}
EOF
inc_changed=$MKT_PUT_CHANGED

# 二级域名模式（JDY2_SITE_BASE_DOMAIN）：单独一个 server，<slug>.<域名> → _live/<slug>。多机时要在入口机另配（交接单写了）。
HOST_CONF=$ETC_NGX/jdy2-site-host.conf
if [[ -n "$BASE_DOMAIN" ]]; then
  esc=${BASE_DOMAIN//./\\.}
  ssl_lines="    listen 80;"
  if [[ -n "${JDY2_SITE_CERT:-}" && -f "${JDY2_SITE_CERT}" && -n "${JDY2_SITE_KEY:-}" && -f "${JDY2_SITE_KEY}" ]]; then
    ssl_lines="    listen 443 ssl http2;
    ssl_certificate     $JDY2_SITE_CERT;
    ssl_certificate_key $JDY2_SITE_KEY;"
  else
    warn "二级域名模式没有泛域名证书（JDY2_SITE_CERT / JDY2_SITE_KEY）：先只开 http"
  fi
  mkt_put "$HOST_CONF" 644 root:root <<EOF
# jdy2 企业官网二级域名 <slug>.$BASE_DOMAIN。由 40-site-service.sh 生成，别手改。
server {
$ssl_lines
    server_name "~^(?<site_slug>[a-z0-9-]{3,32})\.$esc\$";
    root $SITE_PUB/_live/\$site_slug;
    autoindex off;
    access_log /var/log/nginx/jdy2-site-public.access.log $(jdy2_access_fmt);
    client_max_body_size 64k;
    set \$site_path "";
    location ^~ /site-api/ {
$(proxy_site)
    }
    location ^~ /site-library/ {
            if (\$uri !~ "^/site-library/[a-z0-9][a-z0-9-]*\.[a-f0-9]+\.webp\$") { return 404; }
            alias $SITE_PUB/_library/;
            autoindex off;
            access_log off;
            add_header Cache-Control "public, max-age=31536000, immutable";
            add_header Content-Security-Policy "default-src 'none'; sandbox" always;
            add_header X-Content-Type-Options nosniff always;
    }
    location ~ "^/((?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+)\$" { return 301 /\$1/; }
    location / {
        if (\$uri ~ "(^|/)\.") { return 404; }
        set \$site_path \$uri;
        try_files \$uri \$uri/index.html @site_fallback;
        add_header Cache-Control \$jdy2_site_cache;
$(site_headers)
    }
    location @site_fallback {
$(proxy_site | sed "s#proxy_pass http://127.0.0.1:$SITE_PORT;#proxy_pass http://127.0.0.1:$SITE_PORT/site-api/v1/fallback?slug=\$site_slug\&path=\$site_path;#")
    }
}
EOF
elif [[ -f "$HOST_CONF" ]]; then
  if (( MKT_DRY )); then log "[dry-run] 会删 $HOST_CONF（没写 JDY2_SITE_BASE_DOMAIN）"; else guard_path "$HOST_CONF"; rm -f "$HOST_CONF"; inc_changed=1; fi
fi

# 把 include 加进 5174 / 域名站点（同 35 的做法；04 / 13 重跑会冲掉这一行，重跑本脚本即可补上——交接单写了）
touched=()
if [[ -z "$RH" ]]; then
  line="    include $FRONT_INC;"
  stamp=$(date +%Y%m%d%H%M%S); bak="$JDY2_BAK/site-pre-$stamp"
  for conf in "$ETC_NGX/jdy2-domain.conf" "$ETC_NGX/jdy2-domain-inner.conf" "$ETC_NGX/jdy2-front.conf"; do
    [[ -f "$conf" ]] || continue
    guard_path "$conf"
    if grep -qF "include $FRONT_INC;" "$conf"; then log "   $(basename "$conf")：已经有官网那一行"; continue; fi
    anchor=""
    for a in jdy2-zhenyin-front.inc jdy2-promo-front.inc jdy2-mobile-front.inc jdy2-page-front.inc jdy2-market-front.inc jdy2-hs-front.inc; do
      if grep -qE "^\s*include /etc/nginx/conf\.d/${a//./\\.};" "$conf"; then anchor=$a; break; fi
    done
    if (( MKT_DRY )); then log "[dry-run] $(basename "$conf")：会在 ${anchor:-server 块末尾} 前加一行 include $FRONT_INC"; continue; fi
    mkdir -p "$bak"; cp -p "$conf" "$bak/"
    if [[ -n "$anchor" ]]; then
      awk -v line="$line" -v pat="include /etc/nginx/conf.d/$anchor;" 'index($0, pat) && $0 ~ /^[[:space:]]*include / && !done { print line; done=1 } { print }' "$conf" > "$conf.jdy2-40.tmp"
    else
      warn "$(basename "$conf")：没有已知的 include 行，不知道加在哪；请手工在对外 server 块里加：$line"; continue
    fi
    cat "$conf.jdy2-40.tmp" > "$conf"; rm -f "$conf.jdy2-40.tmp"; touched+=("$conf")
    log "   $(basename "$conf")：加了官网那一行（原文件在 $bak）"
  done
fi
if (( ! MKT_DRY )) && [[ -z "$RH" ]]; then strip_run "$ETC_NGX"; fi
if (( ! MKT_DRY )) && [[ -z "$RH" ]] && (( svc_changed || inc_changed || ${#touched[@]} || STRIP_CHANGED )); then
  if ! nginx -t >/dev/null 2>&1; then
    nginx -t 2>&1 | tail -5
    for conf in "${touched[@]}"; do cp -p "$bak/$(basename "$conf")" "$conf"; done
    die "nginx 配置校验失败，已把 include 行退回；未 reload"
  fi
  systemctl reload nginx; sleep 1
fi
strip_done

# ---- 7. 定时任务（每分钟 schedule:run；多机只在任务机，cron_filter 自动滤）-------------------------------------------
runner="$JDY2_BIN/site-task.sh"
mkt_put "$runner" 755 root:root <<EOF
#!/usr/bin/env bash
# jdy2：企业官网定时任务（每 5 分钟内容源重渲 / 维护检查 / 留言补写）。由 /etc/cron.d/jdy2-site 以 $RUN_USER 身份每分钟拉起；由 40-site-service.sh 生成，别手改。
exec 9>>$JDY2_ROOT/run/site-schedule.lock || exit 1
flock -n 9 || exit 0
cd $SITE_ROOT || exit 1
exec timeout -k 30 900 /usr/bin/php artisan schedule:run --no-interaction >> $JDY2_LOG/site-cron.log 2>&1 </dev/null
EOF
if (( ! MKT_DRY )) && [[ -z "$RH" ]]; then
  ensure_run_lock site-schedule.lock
  touch "$JDY2_LOG/site-cron.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/site-cron.log"
fi
mkt_put "$ETC_CRON/jdy2-site" 644 root:root <<EOF
# jdy2 企业官网（site-service）定时任务。由 40-site-service.sh 生成，别手改。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh site-schedule -- $runner
EOF
(( MKT_DRY )) || [[ -n "$RH" ]] || ensure_cron_running || true

# ---- 8. 网关 .env（网关不开 config:cache，下一个请求就生效）-------------------------------------------------------
if [[ -f "$GW_ENV" ]]; then
  mkt_env "$GW_ENV" ATOMIC_SITE_URL "$SITE_URL"
  mkt_env "$GW_ENV" SITE_GATEWAY_TOKEN "$JDY2_SITE_GATEWAY_TOKEN"
  mkt_env "$GW_ENV" SITE_ENABLED "${JDY2_SITE_ENABLED:-true}"
  mkt_env "$GW_ENV" SITE_DELEGATE_ENABLED "${JDY2_SITE_DELEGATE_ENABLED:-true}"        # Q3 代建入口 + 菜单
  mkt_env "$GW_ENV" SITE_PARTNER_KIT_ENABLED "${JDY2_SITE_PARTNER_KIT_ENABLED:-true}"  # Q5 菜单里的「官网素材」
  (( MKT_DRY )) || [[ -n "$RH" ]] || { chmod 640 "$GW_ENV"; chown root:$RUN_GROUP "$GW_ENV"; }
  log "网关 .env：ATOMIC_SITE_URL / SITE_GATEWAY_TOKEN / SITE_ENABLED=${JDY2_SITE_ENABLED:-true} / SITE_DELEGATE_ENABLED=${JDY2_SITE_DELEGATE_ENABLED:-true} / SITE_PARTNER_KIT_ENABLED=${JDY2_SITE_PARTNER_KIT_ENABLED:-true}"
else
  warn "没有 $GW_ENV：网关转不到官网（先跑 03 / apply-overlay.sh backend）"
fi

if (( MKT_DRY )); then
  log "[dry-run] 会执行第 9 节自检；没有写任何东西。渲染结果在 $MKT_DRY_DIR"
  echo JDY2_40_DRYRUN_DONE
  exit 0
fi
SRV_PID=""
if [[ -n "$RH" ]]; then
  # 演练：没有 nginx / fpm，用 php 内置服务器起在 195xx 上跑自检，跑完就停
  (cd "$SITE_ROOT" && runuser -u $RUN_USER -- php -S 127.0.0.1:$SITE_PORT -t public public/index.php >/dev/null 2>&1 &)
  for i in $(seq 1 40); do [[ "$(http_code "http://127.0.0.1:$SITE_PORT/up" 2)" == 200 ]] && break; sleep 0.25; done
fi
rc=0; selftest || rc=1
if [[ -n "$RH" ]]; then pkill -f "^php -S 127.0.0.1:$SITE_PORT " 2>/dev/null || true; fi
if (( rc == 0 )); then
  log "下一步：bash $JDY2_BIN/apply-overlay.sh backend（网关 WebsiteBridge、website-admin 守卫）→ 23-billing-service.sh（种 f_website）→ 05-frontend.sh"
  echo JDY2_40_DONE
else
  die "装好了，但自检没过（见上）。看 $SITE_ROOT/storage/logs、/var/log/nginx/jdy2-$SITE_NAME.error.log；修好后 bash $0 selftest"
fi
