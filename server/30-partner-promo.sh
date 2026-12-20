#!/usr/bin/env bash
# 30：服务商推广 —— 推广视频（PV）+ 邀请码 / 落地页 / 推荐绑定（PR）+ 注册建企业链路与注册模式（PR2）的部署集成。
#     契约 product/19（方案 18）；交接单 product/promo-handoff/{PV,PR,PR2}.md，复核与修复 RP-review.md。幂等，可反复跑。
#     用法：bash 30-partner-promo.sh                         整套（jdy2.conf 默认值 → 三处 .env → 只读账号列级授权 → 迁移 → 评分事件种子 → 上传上限 → nginx → 自检）
#           bash 30-partner-promo.sh --dry-run               什么都不写，只列出会做什么（口令只报有没有，不打印值；生成的文件渲染到 /tmp 比差异）
#           bash 30-partner-promo.sh --zy-secrets=<文件>     先把帧印平台租户的 api_key / webhook_secret 导入 jdy2.conf（只补缺的键、不打印值），
#                                                            文件是从帧印服务器 /opt/zhenyin/secrets/platform-tenant.json 拷来的（root 所有、600），导入后删掉
#           bash 30-partner-promo.sh nginx                   只写 nginx（04-fpm-nginx.sh / 13-domain.sh 重渲染站点、include 行被冲掉之后）
#           bash 30-partner-promo.sh selftest                只做第 9 节自检（不改任何东西）
#     前置：24（partner-service）已跑、partner 代码含 Modules/{Promo,Referral}（sync-src.sh partner-service）；
#           网关 / users-service 的 overlay（Jdy2ReferralCapture、短信注册）由 apply-overlay.sh backend 叠上（它也核对三处注册模式一致）；
#           07-cron.sh 重跑一次装网关 jdy2:referral-spool-flush；前端 05-frontend.sh、H5 29-mobile-h5.sh build 照常。
#
#     开关（jdy2.conf，默认全关，按 18 §4 的上线顺序开；改完重跑本脚本）：
#       JDY2_PARTNER_PROMO_VIDEO_ENABLED  → partner PARTNER_PROMO_VIDEO_ENABLED（推广视频：模板中心、服务商生成、推广页菜单）
#       JDY2_PARTNER_REFERRAL             → partner PARTNER_REFERRAL_ENABLED（邀请码、/r/ 扫码、落地页、绑定、推荐归属菜单）
#       JDY2_REGISTER_MODE=closed|invite_only|open → 网关 JDY2_REGISTER_MODE、users-service JDY2_REGISTER_MODE、partner REFERRAL_REGISTER_MODE 三处同值。
#           invite_only 要 JDY2_PARTNER_REFERRAL=true 且短信通道真通（否则 fail-closed：谁都注册不了）。
#     其它键见 jdy2.conf.example 末尾「服务商推广」段（只写了键名）。
#
#     只读账号（RP R-03）：绑定判定要读 users 库的注册时间 / 手机号和成员关系，而 24 按设计不给 jdy2_partner_ro 整个 users 库（口令哈希、token）。
#       本脚本只授**列级** SELECT：users(id, mobile, name, status, created_at)、user_companies(user_id, company_id, member_status)，
#       partner .env 写 REFERRAL_USERS_DB（PARTNER_RO_USERS_DB 仍按 24 留空，Coop 不读 users 库）。
#     时区（RP R-01）：users / company-service 按自己的 APP_TIMEZONE（线上 UTC）写时间，partner 是 Asia/Shanghai；
#       REFERRAL_CENTRAL_TZ 取 users-service .env 的 APP_TIMEZONE（没写按 UTC）。
#     nginx：/r/<码>、/api/v1/partner-public/referral/、/api/v1/partner-public/promo/、底片上传口写在 /etc/nginx/conf.d/jdy2-promo-front.inc，
#       jdy2-front.conf、jdy2-domain.conf 各 include 一次（写法同 29 的 /m/）；限速区在 jdy2-promo-zones.conf（http 级）。
#       04-fpm-nginx.sh 重渲染站点时认 jdy2-promo-front.inc、自动保留 include 行；用旧版 04 渲染过的话再跑 `bash 30-partner-promo.sh nginx`。
#     上传大小：JDY2_PROMO_UPLOAD_MB（默认 20 = 不动 24 的 partner 池 20M / 站点 22m）。大于 20 时把 partner 池的 upload / post 上限、
#       站点 client_max_body_size、超时（300s）按它改（**重跑 24 会改回去，之后要再跑本脚本**）；网关和公网站点还受 JDY2_MAX_BODY（04，默认 50m）限制。
#     只写 /opt/jdy2/jdy2.conf、/opt/jdy2/partner-service/{.env,storage}、网关 / users-service 的 .env（只一个键）、/opt/jdy2/logs、/opt/jdy2/backup、
#       /etc/nginx/conf.d/jdy2-promo-*.{inc,conf}、jdy2-front.conf / jdy2-domain.conf 各一行 include、
#       （JDY2_PROMO_UPLOAD_MB>20 时）/etc/php-fpm.d/jdy2-partner.conf 与 /etc/nginx/conf.d/jdy2-partner.conf 的上传 / 超时几行；
#       库：jdy2_partner 迁移、jdy2_partner_ro 的列级 SELECT。nginx / php-fpm 只 -t + reload；不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=all
ZY_SECRETS=""
for a in "$@"; do
  case "$a" in
    --dry-run) MKT_DRY=1 ;;
    --zy-secrets=*) ZY_SECRETS="${a#--zy-secrets=}" ;;
    selftest) MODE=selftest ;;
    nginx) MODE=nginx ;;
    *) die "用法：$0 [--dry-run] [--zy-secrets=<文件>] | nginx | selftest" ;;
  esac
done
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 HOME=/root

PT_ROOT=$JDY2_ROOT/partner-service
PT_PORT=${JDY2_PARTNER_PORT:-9229}
PT_RO_USER=jdy2_partner_ro
GW=$JDY2_BE/backend
USERS=$JDY2_BE/services/users-service
USERS_DB=${DB_PREFIX}newcube_users
NGX_DIR=/etc/nginx/conf.d
PROMO_INC=$NGX_DIR/jdy2-promo-front.inc
PROMO_ZONES=$NGX_DIR/jdy2-promo-zones.conf
PT_POOL=/etc/php-fpm.d/jdy2-partner.conf
PT_SITE=$NGX_DIR/jdy2-partner.conf
guard_path "$PT_ROOT"; guard_path "$PROMO_INC"; guard_path "$PROMO_ZONES"; guard_path "$PT_POOL"; guard_path "$PT_SITE"; guard_db "$USERS_DB"
[[ "$PT_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_PARTNER_PORT 只能用 92xx，现在是 $PT_PORT"

has_cmd() {   # has_cmd <app_root> <命令名>
  (cd "$1" && php artisan list --raw --no-interaction </dev/null 2>/dev/null) | awk '{print $1}' | grep -xF -- "$2" >/dev/null
}
env_get() {   # env_get <.env> <KEY>：最后一行的值（去首尾引号）；只在 bash 里读，不打印
  local line v=""
  [[ -f "$1" ]] || { echo ""; return 0; }
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$2="* ]] && v=${line#*=}; done < "$1"
  v=${v%\"}; v=${v#\"}; printf '%s' "$v"
}
env_q() {   # 值里有空格、# 或引号时加双引号（落地页平台名 / 简介这一类），同 24 的 env_quote
  local v="$1" re='[[:space:]#"'"'"'\\$]'
  if [[ "$v" =~ $re ]]; then v=${v//\\/\\\\}; v=${v//\"/\\\"}; v=${v//\$/\\\$}; printf '"%s"' "$v"; else printf '%s' "$v"; fi
}
is_bool() { [[ "$1" == true || "$1" == false ]]; }
is_int()  { [[ "$1" =~ ^[0-9]{1,6}$ ]]; }
is_url()  { [[ -z "$1" || "$1" =~ ^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~/%-]*)?$ ]]; }

# ---- 9. 自检（selftest 单独可跑；整套最后也跑）----------------------------------------------------------
selftest() {
  local rc=0 code loc hdr out a b c n mode promo ref
  mode=${JDY2_REGISTER_MODE:-closed}; promo=${JDY2_PARTNER_PROMO_VIDEO_ENABLED:-false}; ref=${JDY2_PARTNER_REFERRAL:-false}
  log "自检（开关：推广视频 $promo、邀请绑定 $ref、注册模式 $mode）"
  code=$(http_code "http://127.0.0.1:$PT_PORT/up"); log "   partner /up=$code"; [[ "$code" == 200 ]] || { warn "partner-service /up 不是 200"; rc=1; }
  # /r/ 经 5174 公网站点：无效码也应 302 到 H5 落地页（?invalid=code / disabled），不签票据
  loc=$(curl -s -o /dev/null -D - -m 10 "http://127.0.0.1:$FRONT_PORT/r/ABCDEFGH" 2>/dev/null | tr -d '\r' | awk 'NR==1{print $2} tolower($1)=="location:"{print $2}' | paste -sd' ' || true)
  log "   5174 /r/ABCDEFGH → $loc"
  [[ "$loc" == 302* && "$loc" == *"/m/#/pages/invite/index?invalid="* ]] || { warn "/r/ 没有 302 到落地页（nginx include 没加上？跑 bash $0 nginx）"; rc=1; }
  code=$(http_code "http://127.0.0.1:$FRONT_PORT/api/v1/partner-public/referral/landing?t=x"); log "   落地页信息 landing=$code（应 200）"
  [[ "$code" == 200 ]] || { warn "落地页信息接口不是 200"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data '{}' "http://127.0.0.1:$FRONT_PORT/api/v1/partner-public/promo/zhenyin/webhook" || true)
  log "   帧印回调（不带签名）=$code（推广视频关 503 / 开 401）"
  [[ ( "$promo" == false && "$code" == 503 ) || ( "$promo" == true && "$code" == 401 ) ]] || { warn "帧印回调口返回 $code 与开关不符"; rc=1; }
  # 内部口：不经公网；带口令查一张假票据应 200 + valid=false，不带口令被拒
  code=$(http_code "http://127.0.0.1:$FRONT_PORT/api/v1/internal/partner/referral/ticket-check?ticket=x"); log "   公网 /api/v1/internal/partner/referral/*=$code（不应 200）"
  [[ "$code" != 200 ]] || { warn "内部接口从公网站点可达"; rc=1; }
  if [[ -n "${JDY2_PARTNER_INTERNAL_TOKEN:-}" ]]; then
    hdr=$(umask 077 && mktemp /run/jdy2-30-hdr.XXXXXX) || return 1
    printf 'X-Partner-Internal-Token: %s\nX-Service-Name: gateway\nAccept: application/json\n' "$JDY2_PARTNER_INTERNAL_TOKEN" > "$hdr"
    out=$(curl -s -m 10 -H @"$hdr" "http://127.0.0.1:$PT_PORT/api/v1/internal/partner/referral/ticket-check?ticket=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA" || true)
    rm -f "$hdr"
    if [[ "$out" == *'"valid":false'* ]]; then log "   内部 ticket-check（带口令、假票）：valid=false"; else warn "内部 ticket-check 回包不对（口令对不上？）"; rc=1; fi
  fi
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' "http://127.0.0.1:$PT_PORT/api/v1/internal/partner/referral/ticket-check?ticket=x" || true)
  log "   内部 ticket-check 不带口令=$code（应 401/403）"; [[ "$code" == 401 || "$code" == 403 ]] || { warn "内部接口不带口令没被拒"; rc=1; }
  # 只读账号列级授权（2 个主机 × 8 列）；整库 / 整表权限不该有
  n=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.column_privileges WHERE grantee IN ('''$PT_RO_USER''@''localhost''','''$PT_RO_USER''@''127.0.0.1''') AND table_schema='$USERS_DB' AND privilege_type='SELECT'" || echo '?')
  log "   $PT_RO_USER 对 $USERS_DB 的列级 SELECT：$n/16"; [[ "$n" == 16 ]] || { warn "列级授权不全：绑定判定读不到注册时间（bind 会一直 skipped ro_unavailable）"; rc=1; }
  n=$(mysql_root -N -e "SELECT (SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$PT_RO_USER''@%' AND table_schema='$USERS_DB') + (SELECT COUNT(*) FROM information_schema.table_privileges WHERE grantee LIKE '''$PT_RO_USER''@%' AND table_schema='$USERS_DB')" || echo '?')
  [[ "$n" == 0 ]] || { warn "$PT_RO_USER 对 $USERS_DB 有库级 / 表级权限（$n 项）：能读到口令哈希，按设计只该有列级"; rc=1; }
  # 三处注册模式
  a=$(env_get "$GW/.env" JDY2_REGISTER_MODE); b=$(env_get "$USERS/.env" JDY2_REGISTER_MODE); c=$(env_get "$PT_ROOT/.env" REFERRAL_REGISTER_MODE)
  log "   注册模式：网关 ${a:-未写} / users ${b:-未写} / partner ${c:-未写}（jdy2.conf $mode）"
  [[ "$a" == "$mode" && "$b" == "$mode" && "$c" == "$mode" ]] || { warn "三处注册模式和 jdy2.conf 不一致"; rc=1; }
  out=$(curl -s -m 10 -H 'Accept: application/json' "http://127.0.0.1:$FRONT_PORT/api/v1/auth/sms/options" || true)
  if [[ "$out" == *'"register_mode"'* ]]; then
    [[ "$out" == *"\"register_mode\":\"$mode\""* ]] || { warn "网关 /auth/sms/options 的 register_mode 不是 $mode"; rc=1; }
  else
    warn "网关 /auth/sms/options 没有 register_mode（apply-overlay.sh backend 还没叠 PR2？）"; rc=1
  fi
  # 命令与 cron
  for c in partner:referral partner:referral-score-event-types promo:run; do has_cmd "$PT_ROOT" "$c" || { warn "partner 没有 $c 命令"; rc=1; }; done
  grep -qs 'jdy2:referral-spool-flush' /etc/cron.d/jdy2-maintenance || { warn "/etc/cron.d/jdy2-maintenance 里没有 jdy2:referral-spool-flush（重跑 07-cron.sh）"; rc=1; }
  if [[ "$mode" != closed && "$ref" != true ]]; then warn "注册模式 $mode 但 JDY2_PARTNER_REFERRAL=false：invite_only 下谁都注册不了（fail-closed）"; fi
  return $rc
}

if [[ "$MODE" == selftest ]]; then
  if selftest; then log "自检通过"; echo JDY2_30_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi

if [[ ! -f "$PT_ROOT/artisan" || ! -f "$PT_ROOT/app/Modules/Referral/ReferralServiceProvider.php" || ! -f "$PT_ROOT/app/Modules/Promo/PromoServiceProvider.php" ]]; then
  if (( MKT_DRY )); then warn "[dry-run] $PT_ROOT 还没有推广模块（真跑前先 sync-src.sh partner-service、跑 24）；下面照常列计划"
  else die "$PT_ROOT 还没有推广模块 Modules/{Promo,Referral}（先 sync-src.sh partner-service、跑 24）"; fi
fi
mkt_dry_init 30

# ---- 1. jdy2.conf：帧印密钥导入（可选）+ 默认值 + 校验 ------------------------------------------------------
if [[ -n "$ZY_SECRETS" && "$MODE" == all ]]; then
  log "1a) 导入帧印平台租户密钥（$ZY_SECRETS）"
  [[ -f "$ZY_SECRETS" && ! -L "$ZY_SECRETS" ]] || die "--zy-secrets 文件不存在或是软链：$ZY_SECRETS"
  [[ "$(stat -c '%u %a' "$ZY_SECRETS")" == "0 600" ]] || die "--zy-secrets 文件要 root 所有、600（现在 $(stat -c '%U %a' "$ZY_SECRETS")）"
  command -v jq >/dev/null 2>&1 || die "没有 jq（dnf / apt 装一下）"
  zy_key=$(jq -r '.api_key // empty' "$ZY_SECRETS" 2>/dev/null || true)
  zy_whs=$(jq -r '.webhook_secret // empty' "$ZY_SECRETS" 2>/dev/null || true)
  [[ "$zy_key" =~ ^[A-Za-z0-9_.:-]{16,256}$ && "$zy_whs" =~ ^[A-Za-z0-9_.:-]{16,256}$ ]] || die "--zy-secrets 文件里 api_key / webhook_secret 缺失或格式不对（不打印内容）"
  for pair in "JDY2_PROMO_ZHENYIN_API_KEY:zy_key" "JDY2_PROMO_ZHENYIN_WEBHOOK_SECRET:zy_whs"; do
    k=${pair%%:*}; vn=${pair#*:}
    if grep -qE "^$k=.+" "$JDY2_CONF"; then
      [[ "${!k:-}" == "${!vn}" ]] && log "   $k 已有且相同" || warn "   $k 已有且与文件不同：不覆盖（要换先手工删掉 jdy2.conf 那一行再跑）"
    elif (( MKT_DRY )); then log "[dry-run] jdy2.conf：$k 没有 → 会从文件导入（不打印值）"
    else
      ( flock 200; set_env "$JDY2_CONF" "$k" "${!vn}" ) 200>/run/jdy2-conf.lock
      log "   $k 已导入 jdy2.conf（不打印值）"
    fi
  done
  zy_key=""; zy_whs=""
  if (( ! MKT_DRY )); then
    chmod 600 "$JDY2_CONF"; load_conf
    if command -v shred >/dev/null 2>&1; then shred -u "$ZY_SECRETS"; else rm -f "$ZY_SECRETS"; fi
    log "   已删除临时文件 $ZY_SECRETS"
  fi
fi

if [[ "$MODE" == all ]]; then
  log "1) jdy2.conf 默认值（开关全关）"
  mkt_conf_default JDY2_PARTNER_PROMO_VIDEO_ENABLED false
  mkt_conf_default JDY2_PARTNER_REFERRAL false
  mkt_conf_default JDY2_REGISTER_MODE closed
  mkt_conf_default JDY2_PROMO_DAILY_RENDER_LIMIT 10
  mkt_conf_default JDY2_PROMO_STORAGE local
  mkt_conf_default JDY2_PROMO_RETENTION_DAYS 90
  mkt_conf_default JDY2_REFERRAL_TICKET_DAYS 30
  mkt_conf_default JDY2_REFERRAL_COMPANY_WITHIN_DAYS 7
  mkt_conf_default JDY2_REFERRAL_EFFECTIVE_ACTIVE_DAYS 3
  mkt_conf_default JDY2_PROMO_UPLOAD_MB 20
  (( MKT_DRY )) || { chmod 600 "$JDY2_CONF"; load_conf; }
fi
PROMO_ON=${JDY2_PARTNER_PROMO_VIDEO_ENABLED:-false}
REF_ON=${JDY2_PARTNER_REFERRAL:-false}
REG_MODE=${JDY2_REGISTER_MODE:-closed}
UPLOAD_MB=${JDY2_PROMO_UPLOAD_MB:-20}
is_bool "$PROMO_ON" || die "JDY2_PARTNER_PROMO_VIDEO_ENABLED 只能是 true 或 false"
is_bool "$REF_ON" || die "JDY2_PARTNER_REFERRAL 只能是 true 或 false"
[[ "$REG_MODE" == closed || "$REG_MODE" == invite_only || "$REG_MODE" == open ]] || die "JDY2_REGISTER_MODE 只能是 closed / invite_only / open（现在是 $REG_MODE）"
[[ "$UPLOAD_MB" =~ ^[0-9]{1,4}$ ]] && (( UPLOAD_MB >= 1 && UPLOAD_MB <= 2048 )) || die "JDY2_PROMO_UPLOAD_MB 要是 1–2048 的整数（MB）"
for k in JDY2_PROMO_DAILY_RENDER_LIMIT JDY2_PROMO_RETENTION_DAYS JDY2_REFERRAL_TICKET_DAYS JDY2_REFERRAL_COMPANY_WITHIN_DAYS JDY2_REFERRAL_EFFECTIVE_ACTIVE_DAYS; do
  [[ -z "${!k:-}" ]] || is_int "${!k}" || die "$k 要是整数"
done
[[ "${JDY2_PROMO_STORAGE:-local}" == local || "${JDY2_PROMO_STORAGE:-local}" == oss ]] || die "JDY2_PROMO_STORAGE 只能是 local 或 oss"
if [[ "${JDY2_PROMO_STORAGE:-local}" == oss ]]; then
  for k in JDY2_PROMO_OSS_ENDPOINT JDY2_PROMO_OSS_BUCKET JDY2_PROMO_OSS_ACCESS_KEY_ID JDY2_PROMO_OSS_ACCESS_KEY_SECRET; do
    [[ -n "${!k:-}" ]] || die "JDY2_PROMO_STORAGE=oss 但 jdy2.conf 没有 $k"
  done
fi
# 公网地址：没写就由 jdy2 对外域名拼（只有 13-domain.sh 配过域名才有；IP:5174 的测试机不拼，伙伴端拿不到短链、帧印回调只靠轮询）
DOMAIN_BASE=""; [[ -n "$PUBLIC_DOMAIN" ]] && DOMAIN_BASE="https://$PUBLIC_DOMAIN"
REF_BASE=${JDY2_REFERRAL_PUBLIC_BASE:-$DOMAIN_BASE}
CB_BASE=${JDY2_PROMO_CALLBACK_BASE:-$DOMAIN_BASE}
RET_URL=${JDY2_PROMO_EDITOR_RETURN_URL:-${DOMAIN_BASE:+$DOMAIN_BASE/platform-manage/partner-promo-templates}}
ZY_BASE=${JDY2_PROMO_ZHENYIN_BASE_URL:-}
[[ -z "$REF_BASE" || "$REF_BASE" =~ ^(https?://)?[A-Za-z0-9.-]+(:[0-9]{1,5})?/?$ ]] || die "JDY2_REFERRAL_PUBLIC_BASE 写法不对（域名，可带 https://，不带路径）：$REF_BASE"
for u in "$CB_BASE" "$RET_URL" "$ZY_BASE"; do is_url "$u" || die "推广的地址写法不对：$u"; done
if [[ "$REG_MODE" != closed && "$REF_ON" != true ]]; then warn "JDY2_REGISTER_MODE=$REG_MODE 但 JDY2_PARTNER_REFERRAL=false：invite_only 下 ticket-check 一律无效，谁都注册不了（fail-closed）；open 下注册放开但不记归属"; fi
if [[ "$PROMO_ON" == true && "$REF_ON" != true ]]; then warn "推广视频开了、邀请绑定没开：含 promo_url 的模板会报「邀请码还没开通」（PV 开关要在 PR 之后开）"; fi
if [[ "$PROMO_ON" == true && ( -z "$ZY_BASE" || -z "${JDY2_PROMO_ZHENYIN_API_KEY:-}" ) ]]; then warn "推广视频开了但帧印地址 / Key 没配：模板中心会提示 ZHENYIN_NOT_CONFIGURED"; fi
if [[ "$PROMO_ON" == true && -z "${JDY2_PROMO_ZHENYIN_WEBHOOK_SECRET:-}" ]]; then warn "没配帧印回调密钥：所有回调 401，成片只靠每分钟轮询"; fi
if [[ "$REG_MODE" != closed ]]; then
  drv=$(env_get "$USERS/.env" SMS_DRIVER)
  [[ -n "$drv" && "$drv" != log && "$drv" != array && "$drv" != null ]] || warn "注册模式 $REG_MODE 但 users-service 的 SMS_DRIVER 是「${drv:-空}」（不是真实通道）：收不到验证码，注册走不通"
fi

if [[ "$MODE" == all ]]; then
# ---- 2. partner-service .env ------------------------------------------------------------------------------
log "2) partner-service .env"
f="$PT_ROOT/.env"
[[ -f "$f" ]] || (( MKT_DRY )) || die "缺 $f（先跑 24-partner-service.sh）"
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }     # 先收紧再写口令
central_tz=$(env_get "$USERS/.env" APP_TIMEZONE); central_tz=${central_tz:-UTC}
[[ "$central_tz" =~ ^[A-Za-z_]+(/[A-Za-z_+-]+)*$ ]] || die "users-service 的 APP_TIMEZONE 写法不对：$central_tz"
mkt_env "$f" PARTNER_PROMO_VIDEO_ENABLED "$PROMO_ON"
mkt_env "$f" PARTNER_REFERRAL_ENABLED "$REF_ON"
mkt_env "$f" REFERRAL_REGISTER_MODE "$REG_MODE"
mkt_env "$f" REFERRAL_PUBLIC_BASE "$REF_BASE"
mkt_env "$f" REFERRAL_TICKET_DAYS "${JDY2_REFERRAL_TICKET_DAYS:-30}"
mkt_env "$f" REFERRAL_COMPANY_WITHIN_DAYS "${JDY2_REFERRAL_COMPANY_WITHIN_DAYS:-7}"
mkt_env "$f" REFERRAL_EFFECTIVE_ACTIVE_DAYS "${JDY2_REFERRAL_EFFECTIVE_ACTIVE_DAYS:-3}"
mkt_env "$f" REFERRAL_USERS_DB "$USERS_DB"
mkt_env "$f" REFERRAL_CENTRAL_TZ "$central_tz"
mkt_env "$f" PROMO_ZHENYIN_BASE_URL "$ZY_BASE"
mkt_env "$f" PROMO_ZHENYIN_API_KEY "${JDY2_PROMO_ZHENYIN_API_KEY:-}"
mkt_env "$f" PROMO_ZHENYIN_WEBHOOK_SECRET "${JDY2_PROMO_ZHENYIN_WEBHOOK_SECRET:-}"
mkt_env "$f" PROMO_CALLBACK_BASE "$CB_BASE"
mkt_env "$f" PROMO_EDITOR_RETURN_URL "$RET_URL"
mkt_env "$f" PROMO_DAILY_RENDER_LIMIT "${JDY2_PROMO_DAILY_RENDER_LIMIT:-10}"
mkt_env "$f" PROMO_UPLOAD_MB "$UPLOAD_MB"   # F3：前端 / 接口按同一上限先校验（>20 时下面第 6 步同时放大 partner 池 / 站点）
mkt_env "$f" PROMO_STORAGE "${JDY2_PROMO_STORAGE:-local}"
mkt_env "$f" PROMO_RETENTION_DAYS "${JDY2_PROMO_RETENTION_DAYS:-90}"
# 可选键：jdy2.conf 写了才写（JDY2_<名字> → <名字>），不写用代码默认值（config/promo.php、config/referral.php）
for k in PROMO_MAX_INFLIGHT PROMO_BATCH_PER_RUN PROMO_LOCAL_ROOT PROMO_DOWNLOAD_TTL PROMO_RENDER_QUALITY PROMO_STUCK_HOURS PROMO_MAX_OUTPUT_MB \
         PROMO_EDITOR_TTL PROMO_POLL_AFTER PROMO_WEBHOOK_TOLERANCE \
         PROMO_OSS_ENDPOINT PROMO_OSS_BUCKET PROMO_OSS_ACCESS_KEY_ID PROMO_OSS_ACCESS_KEY_SECRET PROMO_OSS_PREFIX \
         REFERRAL_EFFECTIVE_PAID REFERRAL_RATE_IP_PER_MIN REFERRAL_RATE_CODE_PER_MIN REFERRAL_RATE_LANDING_PER_MIN \
         REFERRAL_PLATFORM_NAME REFERRAL_PLATFORM_INTRO; do
  v="JDY2_$k"
  [[ -n "${!v:-}" ]] && mkt_env "$f" "$k" "$(env_q "${!v}")"
done
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }

# ---- 3. 网关 / users-service：注册模式（与 partner 的 REFERRAL_REGISTER_MODE 同值）-----------------------------
log "3) 注册模式 $REG_MODE → 网关、users-service（这两处没有配置缓存，改完下一个请求生效）"
for f in "$GW/.env" "$USERS/.env"; do
  if [[ -f "$f" ]]; then mkt_env "$f" JDY2_REGISTER_MODE "$REG_MODE"
  else warn "缺 $f：注册模式没写（这一处按代码默认 closed）"; fi
done
[[ -z "$(env_get "$GW/.env" AUTH_PUBLIC_SMS_FLOWS)" || "$(env_get "$GW/.env" AUTH_PUBLIC_SMS_FLOWS)" == off ]] \
  || log "   注：网关 AUTH_PUBLIC_SMS_FLOWS=on 只放开上游找回密码，上游老注册入口（/auth/register、sms/send scene=register）在任何开关下都 403"

# ---- 4. 只读账号：users 库两张表的列级 SELECT（RP R-03）----------------------------------------------------------
log "4) $PT_RO_USER 只读账号列级授权（$USERS_DB.users / user_companies）"
GRANT_SQL=""
for h in $(db_account_hosts); do   # jdy2-multihost: 单机 = localhost、127.0.0.1（和原来一样），多机再加内网来源
  GRANT_SQL+="GRANT SELECT (id, mobile, name, status, created_at) ON \`$USERS_DB\`.\`users\` TO '$PT_RO_USER'@'$h';
GRANT SELECT (user_id, company_id, member_status) ON \`$USERS_DB\`.\`user_companies\` TO '$PT_RO_USER'@'$h';
"
done
if (( MKT_DRY )); then
  n=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.column_privileges WHERE grantee LIKE '''$PT_RO_USER''@%' AND table_schema='$USERS_DB'" || echo '?')
  log "[dry-run] 现有列级 SELECT $n/16 → 会执行 4 条 GRANT SELECT(列) …（幂等）"
else
  t=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$USERS_DB' AND table_name IN ('users','user_companies')" || echo 0)
  [[ "$t" == 2 ]] || die "$USERS_DB 里没有 users / user_companies（库名不对？）"
  u=$(mysql_root -N -e "SELECT COUNT(*) FROM mysql.user WHERE user='$PT_RO_USER'" || echo 0)
  u_want=$(db_account_hosts | wc -l | tr -d ' ')   # jdy2-multihost: 单机 = 2
  [[ "$u" == "$u_want" ]] || die "只读账号 $PT_RO_USER 不全（$u/$u_want，先跑 24）"
  mysql_root <<<"$GRANT_SQL FLUSH PRIVILEGES;" || die "列级授权失败"
  log "   已授列级 SELECT（不含 password / remember_token 等列）"
fi

# ---- 5. 迁移 + 评分事件类型种子 + 存储目录 ----------------------------------------------------------------------
log "5) partner 迁移、partner:referral-score-event-types、存储目录"
if (( MKT_DRY )); then
  if [[ -f "$PT_ROOT/artisan" ]]; then
    pend=$(cd "$PT_ROOT" && php artisan migrate:status --pending --no-interaction 2>/dev/null | grep -cE '2026_12_12_[12]' || true)
    log "[dry-run] 推广迁移（2026_12_12_1* / 2*）待执行：${pend:-?} 个"
  fi
  log "[dry-run] 会执行：migrate --force；partner:referral-score-event-types（幂等）；mkdir storage/app/promo；配置缓存按现状刷新"
else
  had_cache=0; [[ -f "$PT_ROOT/bootstrap/cache/config.php" ]] && had_cache=1
  artisan "$PT_ROOT" optimize:clear >/dev/null
  mkdir -p "$JDY2_LOG"
  artisan "$PT_ROOT" migrate --force > "$JDY2_LOG/migrate-partner-promo.log" 2>&1 || { tail -10 "$JDY2_LOG/migrate-partner-promo.log"; die "partner 迁移失败（见 $JDY2_LOG/migrate-partner-promo.log）"; }
  has_cmd "$PT_ROOT" partner:referral-score-event-types || die "partner 没有 partner:referral-score-event-types 命令（代码没同步全？）"
  artisan "$PT_ROOT" partner:referral-score-event-types > "$JDY2_LOG/partner-referral-score-types.log" 2>&1 \
    || { tail -5 "$JDY2_LOG/partner-referral-score-types.log"; die "partner:referral-score-event-types 失败"; }
  tail -2 "$JDY2_LOG/partner-referral-score-types.log"
  install -d -m 2770 -o "$RUN_USER" -g "$RUN_GROUP" "$PT_ROOT/storage/app/promo"
  fix_runtime_perms "$PT_ROOT"
  (( had_cache )) && artisan "$PT_ROOT" config:cache >/dev/null
  chown -R "$RUN_USER:$RUN_GROUP" "$PT_ROOT/storage" "$PT_ROOT/bootstrap/cache" 2>/dev/null || true
  log "   迁移已跑（$JDY2_LOG/migrate-partner-promo.log）；配置缓存：$( (( had_cache )) && echo 已重建 || echo 不开 )"
fi

# ---- 6. 上传大小（底片经网关 → partner；>20MB 才动 24 写的池 / 站点）-----------------------------------------------
log "6) 底片上传上限 ${UPLOAD_MB}MB"
gw_body=${JDY2_MAX_BODY:-50m}; gw_mb=${gw_body%[mMkK]}
[[ "$gw_body" =~ [kK]$ ]] && gw_mb=$(( gw_mb / 1024 ))
(( UPLOAD_MB <= gw_mb )) || warn "JDY2_PROMO_UPLOAD_MB=$UPLOAD_MB 超过网关 / 公网站点的 JDY2_MAX_BODY=$gw_body：要同时把 JDY2_MAX_BODY 调到 ≥ ${UPLOAD_MB}m 并重跑 04，否则网关先 413"
up=$(( UPLOAD_MB > 20 ? UPLOAD_MB : 20 )); post=$(( up + 2 )); tmo=$(( UPLOAD_MB > 20 ? 300 : 60 ))
FPM_CHANGED=0
if [[ -f "$PT_POOL" ]]; then
  sed -e "s/^php_admin_value\[upload_max_filesize\] = .*/php_admin_value[upload_max_filesize] = ${up}M/" \
      -e "s/^php_admin_value\[post_max_size\] = .*/php_admin_value[post_max_size] = ${post}M/" \
      -e "s/^php_admin_value\[max_execution_time\] = .*/php_admin_value[max_execution_time] = $tmo/" \
      -e "s/^request_terminate_timeout = .*/request_terminate_timeout = ${tmo}s/" "$PT_POOL" | mkt_put "$PT_POOL" 644 root:root
  FPM_CHANGED=$MKT_PUT_CHANGED
else warn "没有 $PT_POOL（24 还没跑？）：partner 池的上传上限没动"; fi
SITE_CHANGED=0
if [[ -f "$PT_SITE" ]]; then
  sed -e "s/^\(\s*\)client_max_body_size .*;/\1client_max_body_size ${post}m;/" "$PT_SITE" | mkt_put "$PT_SITE" 644 root:root
  SITE_CHANGED=$MKT_PUT_CHANGED
fi
if (( FPM_CHANGED && ! MKT_DRY )); then
  php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败（$PT_POOL），未 reload"; }
  systemctl reload php-fpm; log "   partner 池上传 ${up}M / 超时 ${tmo}s，php-fpm 已平滑 reload"
fi
fi   # MODE == all

# ---- 7. nginx：公开入口 include + 限速区 ------------------------------------------------------------------------
log "7) nginx：/r/、/api/v1/partner-public/{referral,promo}/、底片上传口"
rl_key='$jdy2_rl_ip'
grep -qs 'jdy2_rl_ip' "$NGX_DIR/jdy2-00-security.conf" || { rl_key='$binary_remote_addr'; warn "   jdy2-00-security.conf 里没有 \$jdy2_rl_ip（旧版 04），限速按 \$binary_remote_addr"; }
mkt_put "$PROMO_ZONES" 644 root:root <<EOF
# jdy2 服务商推广公开入口的限速区（http 级）。由 /opt/jdy2/bin/30-partner-promo.sh 生成，别手改。
# 扫码 / 落地页：每个来源地址每分钟 60 次（应用内另有按 IP、按码限流）；回调 / 成片下载：每秒 10 次。
limit_req_zone $rl_key zone=jdy2_promo_pub:10m rate=60r/m;
limit_req_zone $rl_key zone=jdy2_promo_file:10m rate=10r/s;
EOF
ZONES_CHANGED=$MKT_PUT_CHANGED
PROXY_HDRS='proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Connection "";
        # 网关 / 服务间身份头只能由网关带：公网进来的一律清掉（partner 的公开口本来不认它们，这里再兜一层）
        proxy_set_header X-Partner-Gateway-Token "";
        proxy_set_header X-Partner-Internal-Token "";
        proxy_set_header X-Service-Name "";
        proxy_set_header X-Company-Id "";
        proxy_set_header X-User-Id "";
        proxy_set_header X-Real-User-Id "";
        proxy_set_header X-Platform-Admin "";
        proxy_set_header X-Company-Role "";
        proxy_set_header X-Delegate-Id "";'
up_mb=${UPLOAD_MB:-20}
# 这一段经网关：身份头和内部口令头照 04 的同一份清单清掉（S19 M3）；04 还是旧版、没生成这个文件时不写
STRIP_INC=""
[[ ! -f "$(dirname "$PROMO_INC")/jdy2-strip-headers.inc" ]] || STRIP_INC="    include $(dirname "$PROMO_INC")/jdy2-strip-headers.inc;"$'\n'
mkt_put "$PROMO_INC" 644 root:root <<EOF
# jdy2 服务商推广的公开入口（契约 product/19 §2；PR.md §3、PV.md §3、RP-review.md）。被 jdy2-front.conf（5174）和 jdy2-domain.conf（域名）各 include 一次。
# 由 /opt/jdy2/bin/30-partner-promo.sh 生成，别手改；04-fpm-nginx.sh 重渲染站点时会保留 include 这一行。
# 只放行 partner-service 的 partner-public/referral、partner-public/promo 两组公开口；/api/v1/internal/** 不对外（走通用 /api → 网关，网关不转发）。
#
# 推广短链 /r/<邀请码>[?s=素材短号] → partner 记点击、签票据、302 到 H5 落地页（相对地址）
location ~ "^/r/([A-Za-z0-9]{4,16})$" {
    limit_req zone=jdy2_promo_pub burst=20 nodelay;
    limit_req_status 429;
    rewrite ^/r/([A-Za-z0-9]+)\$ /api/v1/partner-public/referral/r/\$1 break;
    proxy_pass http://$(svc_host partner):$PT_PORT;
    $PROXY_HDRS
    proxy_read_timeout 30s;
}
# 落地页信息 / Logo（免登录，不经网关）
location ^~ /api/v1/partner-public/referral/ {
    limit_req zone=jdy2_promo_pub burst=60 nodelay;
    limit_req_status 429;
    proxy_pass http://$(svc_host partner):$PT_PORT;
    $PROXY_HDRS
    proxy_read_timeout 30s;
}
# 帧印回调（HMAC 验签 + 投递号防重放）与成片 / 封面签名下载（HMAC、绑定主体、10 分钟）：免登录、不经网关
location ^~ /api/v1/partner-public/promo/ {
    limit_req zone=jdy2_promo_file burst=30 nodelay;
    limit_req_status 429;
    client_max_body_size 1m;
    proxy_pass http://$(svc_host partner):$PT_PORT;
    $PROXY_HDRS
    proxy_read_timeout 300s;
    proxy_buffering off;
}
# 平台上传底片（经网关鉴权）：放宽本口的请求体与超时；其余平台 / 伙伴接口照通用 /api
location = /api/v1/partner/admin/promo/templates {
    client_max_body_size ${up_mb}m;
    proxy_pass http://$(svc_host gateway):$GW_PORT;
    proxy_http_version 1.1;
    proxy_set_header Host \$http_host;
    proxy_set_header X-Real-IP \$remote_addr;
    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto \$scheme;
    proxy_set_header X-Forwarded-Host \$http_host;
    proxy_set_header Connection "";
$STRIP_INC    proxy_read_timeout 600s;
    proxy_send_timeout 600s;
    proxy_request_buffering off;
}
EOF
INC_CHANGED=$MKT_PUT_CHANGED
include_line="    include $PROMO_INC;"
touched=()
stamp=$(date +%Y%m%d%H%M%S)
bak="$JDY2_BAK/partner-promo-pre-$stamp"
for conf in "$NGX_DIR/jdy2-front.conf" "$NGX_DIR/jdy2-domain.conf"; do
  [[ -f "$conf" ]] || continue
  guard_path "$conf"
  if grep -qF "include $PROMO_INC;" "$conf"; then log "   $(basename "$conf")：已经有推广那一行"; continue; fi
  anchor=""
  for a in jdy2-mobile-front.inc jdy2-page-front.inc jdy2-hs-front.inc; do
    if grep -qE "^\s*include /etc/nginx/conf\.d/${a//./\\.};" "$conf"; then anchor=$a; break; fi
  done
  if (( MKT_DRY )); then log "[dry-run] $(basename "$conf")：会在 ${anchor:-server 块末尾} 前加一行 include $PROMO_INC"; continue; fi
  mkdir -p "$bak"; guard_path "$bak"; cp -p "$conf" "$bak/"
  if [[ -n "$anchor" ]]; then
    awk -v line="$include_line" -v pat="include /etc/nginx/conf.d/$anchor;" 'index($0, pat) && $0 ~ /^[[:space:]]*include / { print line } { print }' "$conf" > "$conf.jdy2-30.tmp"
  elif [[ "$(grep -cE '^\s*server\s*\{' "$conf")" == 1 ]]; then
    last=$(grep -nE '^\}' "$conf" | tail -1 | cut -d: -f1)
    [[ -n "$last" ]] || { warn "$(basename "$conf")：找不到 server 块结尾，推广入口没加上"; continue; }
    awk -v n="$last" -v line="$include_line" 'NR == n { print line } { print }' "$conf" > "$conf.jdy2-30.tmp"
  else
    warn "$(basename "$conf")：有几个 server 块又没有 /m/、/pg/、/hs/ 那一行，不知道加在哪；请手工在对外的 server 块里加一行：$include_line"
    continue
  fi
  cat "$conf.jdy2-30.tmp" > "$conf"; rm -f "$conf.jdy2-30.tmp"
  touched+=("$conf")
  log "   $(basename "$conf")：加了推广那一行（原文件在 $bak）"
done
if (( ! MKT_DRY )) && (( INC_CHANGED || ZONES_CHANGED || ${#touched[@]} || ${SITE_CHANGED:-0} )); then
  if ! nginx -t >/dev/null 2>&1; then
    nginx -t 2>&1 | tail -5
    for conf in "${touched[@]}"; do cat "$bak/$(basename "$conf")" > "$conf"; done
    die "nginx 配置校验失败：已还原本次加的 include 行（$PROMO_INC / $PROMO_ZONES 留着供排查），未 reload"
  fi
  systemctl reload nginx; sleep 1
  log "   nginx 已 reload"
fi

# ---- 8/9. 收尾 + 自检 ---------------------------------------------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会执行第 9 节自检；没有写任何东西。渲染结果在 $MKT_DRY_DIR"
  echo JDY2_30_DRYRUN_DONE
  exit 0
fi
log "8) 提醒：网关 / users-service 的 overlay（Jdy2ReferralCapture、短信注册）由 apply-overlay.sh backend 叠；网关 spool 重投 cron 由 07-cron.sh 装"
if selftest; then log "完成 $(date '+%F %T')"; echo JDY2_30_DONE
else warn "自检有项没过（见上）；配置已写入，修好后跑 bash $0 selftest"; echo JDY2_30_DONE_WITH_WARNINGS; fi
