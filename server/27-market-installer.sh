#!/usr/bin/env bash
# 27：应用市场的 installer 增量 + 各服务市场口（契约 product/15 §1、§5.3、§6.2；MD 包。25 不动，本脚本只做市场增量）
#     —— installer：市场键、按通道的 cron（installer:work --lane=market / review）、installer:market-events、
#                   Ed25519 发布签名密钥（生成或导入，**已有的绝不覆盖**）、托管包加密密钥（同样不覆盖）、
#                   vendor/jdy2/tenant-kit 按 packages/ 重装（它是拷贝不是软链，kit 更新后不重装 installer 用的还是旧 kit）、
#                   租户账号 jdy2_installer_rw 授中心库 jdy2_sandbox_companies 的 SELECT（没有它所有沙箱安装 403，MI §4）；
#        各服务：ai / docgen / datafactory / forms 的市场口令（JDY2_<SVC>_MARKET_TOKEN，installer 和服务两边同值），
#                datafactory / forms 两条 migrate --path（主库的市场表）；
#                crontab 市场补丁（market-apply-patches.php）；qrstudio 市场补丁 + conf/market.env + systemd drop-in
#                （**要重启 qrstudio 才生效**，本脚本不重启，最后打印步骤）；
#        nginx：/etc/nginx/conf.d/jdy2-market-front.inc（公网 /qr/internal/、/crontab/web/jdy2_market 一律 404，双保险），
#               在 jdy2-front.conf / jdy2-domain.conf 里各加一行 include（照 22 的做法）。**重跑 04-fpm-nginx.sh 会冲掉这一行，要再跑一遍本脚本。**
#     用法：bash 27-market-installer.sh                          整套
#           bash 27-market-installer.sh --dry-run                什么都不写，只列出会做什么（口令、密钥只报有没有）
#           bash 27-market-installer.sh --import-sign-key=<文件>  签名私钥用已有的（64 字节私钥或 32 字节种子，原始或 base64）；
#                                                                 目标位置已有私钥时拒绝（不覆盖），要换钥匙走轮换（见 MD.md §1）
#           bash 27-market-installer.sh selftest                 只做自检
#     前置：25（installer）、26（market）、apply-overlay.sh backend（datafactory / forms 的市场文件要先叠上）已跑。
#     只写 /opt/jdy2/**、/etc/cron.d/jdy2-market-installer、/etc/systemd/system/jdy2-qrstudio.service.d/jdy2-market.conf、
#     /etc/nginx/conf.d/jdy2-market-front.inc、/etc/nginx/conf.d/jdy2-{front,domain}.conf（只加一行 include）；不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=all; IMPORT_KEY=""
for a in "$@"; do
  case "$a" in
    --dry-run) MKT_DRY=1 ;;
    --import-sign-key=*) IMPORT_KEY=${a#*=} ;;
    selftest) MODE=selftest ;;
    *) die "用法：$0 [--dry-run] [--import-sign-key=<私钥文件>] | selftest" ;;
  esac
done
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

IN_ROOT=$JDY2_ROOT/installer-service
IN_PORT=${JDY2_INSTALLER_PORT:-9227}
IN_RW_USER=jdy2_installer_rw
MK_PORT=${JDY2_MARKET_PORT:-9226}
CENTER_DB=${DB_PREFIX}newcube_company
KEY_DIR=$JDY2_ROOT/keys/market
AI_ROOT=$JDY2_ROOT/ai-service
DG_ROOT=$JDY2_ROOT/docgen-service
DF_ROOT=$JDY2_BE/services/datafactory-service
FM_ROOT=$JDY2_BE/services/forms-service
CT_ROOT=$JDY2_ROOT/crontab
QR_ROOT=$JDY2_ROOT/qrstudio
QR_CONF=$QR_ROOT/conf
QR_USER=jdy2-qr
QR_DROPIN=/etc/systemd/system/jdy2-qrstudio.service.d/jdy2-market.conf
NGX_INC=/etc/nginx/conf.d/jdy2-market-front.inc
DF_MIG=database/migrations/2026_12_11_000001_create_df_market_suspensions_table.php
FM_MIG=database/migrations/2026_12_11_000001_create_market_instance_tables.php
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
guard_path "$IN_ROOT"; guard_path "$KEY_DIR"; guard_db "$CENTER_DB"
if [[ ! -f "$IN_ROOT/artisan" ]]; then
  if (( MKT_DRY )); then warn "[dry-run] 缺 $IN_ROOT（真跑前先 25-installer-service.sh）"; else die "缺 $IN_ROOT（先 sync-src.sh installer-service + 25-installer-service.sh）"; fi
fi
[[ -n "${JDY2_MARKET_INTERNAL_TOKEN:-}" ]] || { (( MKT_DRY )) && warn "[dry-run] jdy2.conf 里还没有 JDY2_MARKET_INTERNAL_TOKEN（26 还没跑）" || die "jdy2.conf 里没有 JDY2_MARKET_INTERNAL_TOKEN（先跑 26-market-service.sh）"; }
# dry-run 且 26 没跑时用占位（只用于计划输出，不写任何东西）
(( MKT_DRY )) && : "${JDY2_MARKET_INTERNAL_TOKEN:=dry-run-placeholder}"

has_cmd() { (cd "$1" && php artisan list --raw --no-interaction </dev/null 2>/dev/null) | awk '{print $1}' | grep -xF -- "$2" >/dev/null; }
curl_tok() {   # curl_tok <头名> <口令> <其余 curl 参数...>：输出状态码；口令只进 600 临时文件
  local name=$1 tok=$2 hdr code; shift 2
  hdr=$(umask 077 && mktemp /run/jdy2-mkt27-hdr.XXXXXX) || { echo 000; return 0; }
  printf '%s: %s\nX-Service-Name: deploy-selftest\nAccept: application/json\n' "$name" "$tok" > "$hdr"
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H @"$hdr" "$@" || true)
  rm -f "$hdr"; echo "${code:-000}"
}
env_pair_same() {   # <文件1> <键1> <文件2> <键2>：两边值非空且相同（bash 内比较，不打印）
  local a="" b="" line
  [[ -f "$1" && -f "$3" ]] || return 1
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$2="* ]] && a=${line#*=}; done < "$1"
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$4="* ]] && b=${line#*=}; done < "$3"
  a=${a%\"}; a=${a#\"}; b=${b%\"}; b=${b#\"}
  [[ -n "$a" && "$a" == "$b" ]]
}
kit_php() {   # kit_php <php 代码>：用 installer 的 autoload 跑一段 php（签名密钥生成 / 校验）；代码里不放任何密钥值
  (cd "$IN_ROOT" && php -r "require 'vendor/autoload.php'; $1")
}

# ---- 自检 -------------------------------------------------------------------------------------------
selftest() {
  local rc=0 code f k
  code=$(http_code "http://127.0.0.1:$IN_PORT/up"); log "installer /up=$code"; [[ "$code" == 200 ]] || { warn "installer /up 不是 200"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' "http://127.0.0.1:$IN_PORT/api/v1/internal/installer/market/managed-systems?company_id=1" || true)
  log "自检：installer 市场口不带口令（应为 403）：$code"; [[ "$code" == 403 ]] || { warn "installer 市场口不带口令不是 403"; rc=1; }
  if [[ -n "${JDY2_INSTALLER_INTERNAL_TOKEN:-}" ]]; then
    code=$(curl_tok X-Installer-Internal-Token "$JDY2_INSTALLER_INTERNAL_TOKEN" "http://127.0.0.1:$IN_PORT/api/v1/internal/installer/market/managed-systems?company_id=1")
    log "自检：installer 市场口用 G 的内部口令（应为 403：市场口只认专用口令）：$code"; [[ "$code" == 403 ]] || { warn "G 的内部口令能进市场口"; rc=1; }
  fi
  code=$(curl_tok X-Installer-Internal-Token "$JDY2_INSTALLER_MARKET_TOKEN" "http://127.0.0.1:$IN_PORT/api/v1/internal/installer/market/managed-systems?company_id=1")
  log "自检：installer 市场口带专用口令（应为 200）：$code"; [[ "$code" == 200 ]] || { warn "installer 市场口带专用口令不是 200"; rc=1; }
  # 口令配对（只比较、不打印）
  for k in "INSTALLER_MARKET_TOKEN:$JDY2_ROOT/market-service/.env:INSTALLER_MARKET_TOKEN" "MARKET_INTERNAL_TOKEN:$JDY2_ROOT/market-service/.env:MARKET_INTERNAL_TOKEN" \
           "AI_MARKET_TOKEN:$AI_ROOT/.env:AI_MARKET_TOKEN" "DOCGEN_MARKET_TOKEN:$DG_ROOT/.env:DOCGEN_MARKET_TOKEN" \
           "DATAFACTORY_MARKET_TOKEN:$DF_ROOT/.env:DATAFACTORY_MARKET_TOKEN" "FORMS_MARKET_TOKEN:$FM_ROOT/.env:FORMS_MARKET_TOKEN" \
           "QRSTUDIO_MARKET_TOKEN:$QR_CONF/market.env:QRSTUDIO_MARKET_TOKEN"; do
    local a=${k%%:*} b=${k##*:} of=${k#*:}; of=${of%:*}
    [[ -f "$of" ]] || { warn "自检：没有 $of，跳过 installer $a 的配对检查"; continue; }
    if env_pair_same "$IN_ROOT/.env" "$a" "$of" "$b"; then log "自检：installer $a ↔ $of 一致，OK"
    else warn "自检：installer $a 与 $of 的 $b 不一致或为空"; rc=1; fi
  done
  # ai 的市场口令没配时 ToolLicenseGate 超过 24 小时拿不到授权就放行（安全复核 S5），这里单独提醒
  grep -qE '^MARKET_INTERNAL_TOKEN=.+' "$AI_ROOT/.env" 2>/dev/null || { [[ -f "$AI_ROOT/.env" ]] && { warn "自检：ai-service 没有 MARKET_INTERNAL_TOKEN：市场工具运行前查不到授权（24 小时后放行）"; rc=1; }; }
  # 签名密钥：能加载、能导出公钥（只打印 key id）
  if [[ -f "${JDY2_MARKET_SIGN_KEY_PATH:-/nonexistent}" ]]; then
    if K="$JDY2_MARKET_SIGN_KEY_PATH" kit_php 'echo strlen(\Jdy2\TenantKit\Archive\Signer::publicKeyFromFile(getenv("K"))) > 0 ? "ok" : "bad";' 2>/dev/null | grep -qx ok; then
      log "自检：发布签名密钥 ${JDY2_MARKET_SIGN_KEY_ID:-?} 可加载（$(stat -c '%U:%G %a' "$JDY2_MARKET_SIGN_KEY_PATH")）"
    else warn "自检：发布签名密钥加载失败"; rc=1; fi
  else warn "自检：没有发布签名私钥（${JDY2_MARKET_SIGN_KEY_PATH:-未配置}）：正式安装一律验签失败"; rc=1; fi
  [[ -f "${JDY2_MARKET_PKG_ENC_KEY_PATH:-/nonexistent}" ]] && log "自检：包加密密钥在（$(stat -c '%U:%G %a' "$JDY2_MARKET_PKG_ENC_KEY_PATH")）" || { warn "自检：没有包加密密钥（托管包正文不加密）"; rc=1; }
  # installer 租户账号对沙箱登记表的 SELECT（MI §4）
  code=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.table_privileges WHERE grantee IN ('''$IN_RW_USER''@''localhost''','''$IN_RW_USER''@''127.0.0.1''') AND table_schema='$CENTER_DB' AND table_name='jdy2_sandbox_companies' AND privilege_type='SELECT'" || echo '?')
  log "自检：$IN_RW_USER 对 $CENTER_DB.jdy2_sandbox_companies 的 SELECT：$code/2"; [[ "$code" == 2 ]] || { warn "installer 租户账号读不到沙箱登记表：沙箱安装会全部 403"; rc=1; }
  # 公网屏蔽：/qr/internal/、crontab 市场口经 5174 一律 404
  code=$(http_code "http://127.0.0.1:$FRONT_PORT/qr/internal/market/ping"); log "自检：5174 /qr/internal/market/ping（应为 404）：$code"; [[ "$code" == 404 ]] || { warn "/qr/internal/ 没屏蔽"; rc=1; }
  code=$(http_code "http://127.0.0.1:$FRONT_PORT/crontab/web/jdy2_market.php?action=ping"); log "自检：5174 /crontab/web/jdy2_market.php（应为 404）：$code"; [[ "$code" == 404 ]] || { warn "crontab 市场口经公网可达"; rc=1; }
  # crontab / qrstudio 补丁装好了没有
  if [[ -d "$CT_ROOT/configs" ]]; then
    php "$HERE/crontab-patches/market-apply-patches.php" "$CT_ROOT" --check >/dev/null 2>&1 && [[ -f "$CT_ROOT/configs/jdy2_market_config.php" ]] \
      && log "自检：crontab 市场口已装" || { warn "自检：crontab 市场口没装好"; rc=1; }
  fi
  if [[ -d "$QR_ROOT/backend" ]]; then
    bash "$HERE/market-patches/qrstudio/apply.sh" "$QR_ROOT" --check >/dev/null 2>&1; code=$?
    case $code in 0) log "自检：qrstudio 市场补丁已装（源码层；jar 是否已重新构建看 16 的构建时间）" ;; 3) warn "自检：qrstudio 市场补丁没装或过期（重跑本脚本）"; rc=1 ;; *) warn "自检：qrstudio 上游形状对不上（apply.sh --check 退出 $code）"; rc=1 ;; esac
  fi
  if [[ -f /etc/cron.d/jdy2-market-installer ]]; then log "定时任务：/etc/cron.d/jdy2-market-installer 已装（$(grep -cE '^[^#A-Z]' /etc/cron.d/jdy2-market-installer) 条）"
  else warn "没有 /etc/cron.d/jdy2-market-installer（安装事件不回传、market / review 通道只靠 25 的兜底 worker）"; rc=1; fi
  return $rc
}
if [[ "$MODE" == selftest ]]; then
  if selftest; then echo JDY2_27_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi
mkt_dry_init 27

# ---- 0. jdy2.conf：口令、密钥路径、通道 ----------------------------------------------------------------
mkt_conf_secret JDY2_INSTALLER_MARKET_TOKEN 32
for s in AI DOCGEN DATAFACTORY FORMS CRONTAB QRSTUDIO; do mkt_conf_secret "JDY2_${s}_MARKET_TOKEN" 32; done
mkt_conf_default JDY2_MARKET_SIGN_KEY_ID "jdy2-$(date +%Y%m)"
SIGN_KEY_DEFAULT_PATH=0
if ! grep -qE '^JDY2_MARKET_SIGN_KEY_PATH=.+' "$JDY2_CONF"; then SIGN_KEY_DEFAULT_PATH=1; fi
mkt_conf_default JDY2_MARKET_SIGN_KEY_PATH "$KEY_DIR/sign-${JDY2_MARKET_SIGN_KEY_ID}.key"
mkt_conf_default JDY2_MARKET_PKG_ENC_KEY_PATH "$KEY_DIR/pkg-enc.key"
mkt_conf_default JDY2_INSTALLER_LANES "market:2,review:1,sandbox:1"
(( MKT_DRY )) || { chmod 600 "$JDY2_CONF"; load_conf; }
[[ "$JDY2_MARKET_SIGN_KEY_ID" =~ ^[A-Za-z0-9._-]{1,64}$ ]] || die "JDY2_MARKET_SIGN_KEY_ID 只能是字母数字和 . _ -（现在是 $JDY2_MARKET_SIGN_KEY_ID）"
guard_path "$JDY2_MARKET_SIGN_KEY_PATH"; guard_path "$JDY2_MARKET_PKG_ENC_KEY_PATH"
[[ "$JDY2_INSTALLER_LANES" =~ ^[a-z]+:[1-9][0-9]?(,[a-z]+:[1-9][0-9]?)*$ ]] || die "JDY2_INSTALLER_LANES 写法不对（如 market:2,review:1,sandbox:1）"
_toks=(JDY2_INSTALLER_MARKET_TOKEN JDY2_AI_MARKET_TOKEN JDY2_DOCGEN_MARKET_TOKEN JDY2_DATAFACTORY_MARKET_TOKEN JDY2_FORMS_MARKET_TOKEN JDY2_CRONTAB_MARKET_TOKEN JDY2_QRSTUDIO_MARKET_TOKEN)
for i in "${!_toks[@]}"; do
  for j in "${!_toks[@]}"; do (( j > i )) && [[ "${!_toks[$i]}" == "${!_toks[$j]}" ]] && die "${_toks[$i]} 和 ${_toks[$j]} 不能相同"; done
  for o in JDY2_INSTALLER_INTERNAL_TOKEN JDY2_MARKET_INTERNAL_TOKEN JDY2_INTERNAL_SERVICE_TOKEN JDY2_AI_INTERNAL_TOKEN; do
    [[ -z "${!o:-}" || "${!_toks[$i]}" != "${!o}" ]] || die "${_toks[$i]} 不能和 $o 相同"
  done
done
unset _toks
ngram=$(mysql_root -N -e "SELECT @@ngram_token_size" 2>/dev/null || echo '?')
[[ "$ngram" == 2 ]] && log "MySQL ngram_token_size=2，OK" || warn "MySQL ngram_token_size=$ngram（应为 2，市场搜索中文二字词命中率差；改 my.cnf 要重启 MySQL，本脚本不做）"

# ---- 1. installer 的 kit：vendor/jdy2/tenant-kit 是拷贝，按 packages/ 重装（照 25 的 kit_switch：临时目录 + 两次 rename，失败换回）---------
KIT_SRC=$JDY2_ROOT/packages/jdy-tenant-kit
kit_sync() {
  local src="$KIT_SRC" dst="$IN_ROOT/vendor/jdy2/tenant-kit" new old
  [[ -f "$src/composer.json" ]] || die "没有 $src（先 sync-src.sh packages）"
  if [[ -d "$dst" ]] && diff -rq "$src/src" "$dst/src" >/dev/null 2>&1 && cmp -s "$src/composer.json" "$dst/composer.json"; then
    log "jdy-tenant-kit：installer vendor 里已是 packages/ 的版本"; return 0
  fi
  if (( MKT_DRY )); then log "[dry-run] jdy-tenant-kit：installer vendor 里的 kit 与 packages/ 不一致 → 会重装（临时目录 + rename，失败换回）"; return 0; fi
  install -d "$IN_ROOT/vendor/jdy2"
  rm -rf "$IN_ROOT/vendor/jdy2/".tenant-kit-new.* "$IN_ROOT/vendor/jdy2/".tenant-kit-old.* 2>/dev/null || true
  new=$(mktemp -d "$IN_ROOT/vendor/jdy2/.tenant-kit-new.XXXXXX") || die "建 kit 临时目录失败（vendor 没动）"
  old="$IN_ROOT/vendor/jdy2/.tenant-kit-old.$$"
  kit_fail() {
    rm -rf "$new"
    if [[ -d "$old" ]]; then rm -rf "$dst"; mv "$old" "$dst"; (cd "$IN_ROOT" && composer dump-autoload -o --no-dev --quiet 2>&1 | tail -3) || true; fi
    die "$1（vendor 里的 kit 已换回切换前的版本）"
  }
  { cp -a "$src/." "$new/" && rm -rf "$new/vendor" && chmod 755 "$new"; } || kit_fail "复制 kit 到临时目录失败"
  diff -rq "$src/src" "$new/src" >/dev/null || kit_fail "临时目录里的 kit 和 packages/ 不一致"
  if [[ -d "$dst" ]]; then mv "$dst" "$old" || kit_fail "挪开旧 kit 失败"; fi
  mv "$new" "$dst" || kit_fail "新 kit 换入失败"
  (cd "$IN_ROOT" && composer dump-autoload -o --no-dev --quiet 2>&1 | tail -3) || kit_fail "composer dump-autoload 失败"
  rm -rf "$old"
  log "jdy-tenant-kit：已按 packages/ 换入 installer vendor"
}
if [[ -f "$IN_ROOT/artisan" ]]; then
  kit_sync
  # 市场用到的 kit 目录（MK）都要加载得到：G 的老 kit 没有这些类，装了也是 Error
  if (( ! MKT_DRY )); then
    kit_php 'foreach (["Jdy2\\TenantKit\\Archive\\Signer","Jdy2\\TenantKit\\Archive\\Envelope","Jdy2\\TenantKit\\Merge3\\ThreeWayMerger"] as $c) { if (!class_exists($c)) { fwrite(STDERR, "缺 $c\n"); exit(1); } }' \
      || die "installer 加载不到 kit 的市场类（packages/jdy-tenant-kit 不是含 MK 的版本？）"
  fi
fi

# ---- 2. 发布签名密钥（Ed25519）、包加密密钥：生成或导入，已有的绝不覆盖 -------------------------------------
# 目录 root:nginx 750；私钥 nginx 0600（installer 以 nginx 跑：HTTP 池和 cron worker 都要读）；公钥 0644（不是秘密）。
if (( MKT_DRY )); then
  [[ -d "$KEY_DIR" ]] && log "[dry-run] 密钥目录 $KEY_DIR 已有（$(stat -c '%U:%G %a' "$KEY_DIR")）" || log "[dry-run] 会建密钥目录 $KEY_DIR（root:$RUN_GROUP 750）"
else
  install -d -o root -g "$RUN_GROUP" -m 750 "$KEY_DIR"
fi
SK=$JDY2_MARKET_SIGN_KEY_PATH; PK=${SK%.key}.pub; [[ "$PK" != "$SK" ]] || PK="$SK.pub"
if [[ -f "$SK" ]]; then
  [[ -z "$IMPORT_KEY" ]] || die "已有签名私钥 $SK，拒绝用 --import-sign-key 覆盖（要换钥匙：新 key id + 新路径，旧公钥写进 JDY2_MARKET_SIGN_EXTRA_PUBLIC_KEYS）"
  log "发布签名私钥已有（$SK），不动"
elif [[ -n "$IMPORT_KEY" ]]; then
  [[ -f "$IMPORT_KEY" ]] || die "--import-sign-key 指的文件不存在：$IMPORT_KEY"
  if (( MKT_DRY )); then log "[dry-run] 会导入签名私钥 $IMPORT_KEY → $SK（nginx 0600），并导出公钥 $PK"
  else
    K="$IMPORT_KEY" kit_php '\Jdy2\TenantKit\Archive\Signer::loadSecretKey(getenv("K")); echo "ok";' >/dev/null 2>&1 || die "要导入的私钥格式不对（要 64 字节私钥或 32 字节种子，原始或 base64）"
    ( umask 077; cp "$IMPORT_KEY" "$SK" ); chown "$RUN_USER:$RUN_GROUP" "$SK"; chmod 600 "$SK"
    K="$SK" kit_php 'echo \Jdy2\TenantKit\Archive\Signer::publicKeyFromFile(getenv("K"));' > "$PK" || die "导出公钥失败"
    chmod 644 "$PK"
    log "已导入发布签名私钥 → $SK（key id $JDY2_MARKET_SIGN_KEY_ID），公钥 $PK"
  fi
elif (( ! SIGN_KEY_DEFAULT_PATH )) && grep -qE '^JDY2_MARKET_SIGN_KEY_PATH=.+' "$JDY2_CONF"; then
  # jdy2.conf 里**本来就配了**路径但文件不在：多半是迁机忘了带私钥。不自动生成新钥匙（旧包会全部验签失败），让人决定
  die "jdy2.conf 配了 JDY2_MARKET_SIGN_KEY_PATH=$SK 但文件不存在：用 --import-sign-key=<备份的私钥> 导入；确实要新钥匙就删掉这一行再跑（会按新 key id 生成）"
else
  if (( MKT_DRY )); then log "[dry-run] 没有发布签名私钥 → 会用 kit Signer::generateKeyFiles 生成 $SK（nginx 0600）+ $PK"
  else
    [[ -f "$PK" ]] && die "公钥 $PK 已在而私钥不在：不生成（generateKeyFiles 不覆盖），先查清楚"
    S="$SK" P="$PK" kit_php '\Jdy2\TenantKit\Archive\Signer::generateKeyFiles(getenv("S"), getenv("P")); echo "ok";' >/dev/null || die "生成签名密钥失败"
    chown "$RUN_USER:$RUN_GROUP" "$SK"; chmod 600 "$SK"; chmod 644 "$PK"
    log "已生成发布签名密钥（key id $JDY2_MARKET_SIGN_KEY_ID）：私钥 $SK，公钥 $PK。**把私钥离线备份一份**（丢了已发布的包都要重签）"
  fi
fi
EK=$JDY2_MARKET_PKG_ENC_KEY_PATH
if [[ -f "$EK" ]]; then log "包加密密钥已有（$EK），不动"
elif (( MKT_DRY )); then log "[dry-run] 没有包加密密钥 → 会生成 $EK（32 字节随机，base64，nginx 0600）"
else
  ( umask 077; openssl rand -base64 32 > "$EK" ) || die "生成包加密密钥失败"
  chown "$RUN_USER:$RUN_GROUP" "$EK"; chmod 600 "$EK"
  log "已生成托管包加密密钥 $EK。**离线备份一份**（丢了已存的托管包正文无法解密）"
fi

# ---- 3. installer .env 的市场键（MI §4）、通道名额 → migrate → config:cache ----------------------------------
# jdy2-market: ME 系统操作人 MARKET_SYSTEM_OPERATOR_ID：审核沙箱试装以它的身份写系统 / 表单（建沙箱时记成创建人 = 沙箱超管，
# 见 installer app/Market/Support/Operator.php）。conf 里写了 JDY2_MARKET_SYSTEM_OPERATOR_ID 就用；没写就查平台企业租户库里
# 在职超管（iam_user.permission_level=super_admin，id 最小的一位）的平台用户 id——不写死。查不到时真跑直接停。
PF_CID=${JDY2_MARKET_REVIEW_ORIGIN_COMPANY_ID:-${JDY2_PLATFORM_COMPANY_ID:-1}}
[[ "$PF_CID" =~ ^[1-9][0-9]*$ ]] || die "平台企业 id 不合法：$PF_CID"
SYS_OP=${JDY2_MARKET_SYSTEM_OPERATOR_ID:-}
if [[ -z "$SYS_OP" ]]; then
  SYS_OP=$(mysql_root -N -e "SELECT user_id FROM \`${TENANT_PREFIX}${PF_CID}\`.iam_user WHERE company_id = $PF_CID AND permission_level = 'super_admin' AND employment_status = 1 AND deleted_at IS NULL ORDER BY id LIMIT 1" || true)
  [[ -n "$SYS_OP" ]] && log "系统操作人：平台企业 $PF_CID 的超管，平台用户 id=$SYS_OP（自动查得；要固定可在 jdy2.conf 写 JDY2_MARKET_SYSTEM_OPERATOR_ID）"
fi
if [[ ! "$SYS_OP" =~ ^[1-9][0-9]*$ ]]; then
  if (( MKT_DRY )); then warn "[dry-run] 查不到平台企业 $PF_CID 的在职超管，系统操作人先按 1 演示"; SYS_OP=1
  else die "查不到平台企业 $PF_CID 的在职超管（${TENANT_PREFIX}${PF_CID}.iam_user），请在 jdy2.conf 写 JDY2_MARKET_SYSTEM_OPERATOR_ID=<平台超管用户 id>"; fi
fi
f="$IN_ROOT/.env"
if [[ -f "$f" || $MKT_DRY == 1 ]]; then
  port_of() { local line; for line in "${APPS[@]}"; do set -- $line; [[ "$1" == "$name" ]] && echo "$2"; done; true; }
  name=forms; forms_port=$(port_of); name=datafactory; df_port=$(port_of)
  mkt_env "$f" INSTALLER_MARKET_TOKEN "$JDY2_INSTALLER_MARKET_TOKEN"
  mkt_env "$f" MARKET_INTERNAL_TOKEN "$JDY2_MARKET_INTERNAL_TOKEN"
  mkt_env "$f" MARKET_URL "$(svc_url market "$MK_PORT")"
  mkt_env "$f" GATEWAY_INTERNAL_URL "$(svc_url gateway "$GW_PORT")"
  mkt_env "$f" MARKET_SIGN_KEY_ID "$JDY2_MARKET_SIGN_KEY_ID"
  mkt_env "$f" MARKET_SIGN_KEY_PATH "$JDY2_MARKET_SIGN_KEY_PATH"
  mkt_env "$f" MARKET_SIGN_EXTRA_PUBLIC_KEYS "${JDY2_MARKET_SIGN_EXTRA_PUBLIC_KEYS:-}"
  mkt_env "$f" MARKET_PKG_ENC_KEY_PATH "$JDY2_MARKET_PKG_ENC_KEY_PATH"
  mkt_env "$f" MARKET_PACKAGE_DIR "$IN_ROOT/storage/app/packages"
  mkt_env "$f" MARKET_EXPORT_DIR "$IN_ROOT/storage/app/market-exports"
  mkt_env "$f" MARKET_SNAPSHOT_DIR "$IN_ROOT/storage/app/market-snapshots"
  mkt_env "$f" MARKET_OBJECTS_BATCH2_ENABLED "${JDY2_MARKET_OBJECTS_BATCH2_ENABLED:-false}"
  mkt_env "$f" MARKET_PLATFORM_DOMAINS "${JDY2_MARKET_PLATFORM_DOMAINS:-${PUBLIC_DOMAIN:+$PUBLIC_DOMAIN,}$PUBLIC_HOST}"
  mkt_env "$f" MARKET_SYSTEM_OPERATOR_ID "$SYS_OP"
  mkt_env "$f" MARKET_REVIEW_ORIGIN_COMPANY_ID "$PF_CID"
  for k in MARKET_EXPORT_KEEP_DAYS MARKET_UPGRADE_ROLLBACK_DAYS MARKET_DF_MIN_SCHEDULE_MINUTES MARKET_AI_RUN_MAX_POINTS MARKET_UPSTREAM_TIMEOUT \
           MARKET_REVIEW_DELEGATION_FLOOR MARKET_REVIEW_SANDBOX_COMPANY_ID DATA_FACTORY_APP_ID; do
    v="JDY2_$k"; [[ -n "${!v:-}" ]] && mkt_env "$f" "$k" "${!v}"
  done
  mkt_env "$f" AI_SERVICE_URL "$(svc_url ai "${JDY2_AI_PORT:-9213}")"
  mkt_env "$f" AI_MARKET_TOKEN "$JDY2_AI_MARKET_TOKEN"
  mkt_env "$f" DATAFACTORY_SERVICE_URL "$(svc_url datafactory "${df_port:-9210}")"
  mkt_env "$f" DATAFACTORY_MARKET_TOKEN "$JDY2_DATAFACTORY_MARKET_TOKEN"
  mkt_env "$f" FORMS_SERVICE_URL "$(svc_url forms "${forms_port:-9202}")"
  mkt_env "$f" FORMS_MARKET_TOKEN "$JDY2_FORMS_MARKET_TOKEN"
  mkt_env "$f" DOCGEN_SERVICE_URL "$(svc_url docgen "${JDY2_DOCGEN_PORT:-9223}")"
  mkt_env "$f" DOCGEN_MARKET_TOKEN "$JDY2_DOCGEN_MARKET_TOKEN"
  # crontab / qrstudio 都直连本机端口（经 nginx 带反代头会被它们自己 404）
  mkt_env "$f" CRONTAB_MARKET_URL "$(svc_url crontab "${JDY2_CRONTAB_PORT:-9217}")/web/jdy2_market.php"
  mkt_env "$f" CRONTAB_MARKET_TOKEN "$JDY2_CRONTAB_MARKET_TOKEN"
  mkt_env "$f" QRSTUDIO_MARKET_URL "$(svc_url qrstudio "${JDY2_QRSTUDIO_PORT:-9218}")/internal/market"
  mkt_env "$f" QRSTUDIO_MARKET_TOKEN "$JDY2_QRSTUDIO_MARKET_TOKEN"
  # 通道名额（W1 config/installer.php 的 INSTALLER_LANE_<通道>_WORKERS）
  IFS=',' read -r -a _lanes <<< "$JDY2_INSTALLER_LANES"
  for l in "${_lanes[@]}"; do mkt_env "$f" "INSTALLER_LANE_$(printf '%s' "${l%%:*}" | tr a-z A-Z)_WORKERS" "${l##*:}"; done
  unset _lanes
  if (( ! MKT_DRY )); then
    chmod 640 "$f"; chown root:$RUN_GROUP "$f"
    install -d -o "$RUN_USER" -g "$RUN_GROUP" -m 700 "$IN_ROOT/storage/app/packages" "$IN_ROOT/storage/app/market-exports" "$IN_ROOT/storage/app/market-snapshots"
    artisan "$IN_ROOT" migrate --force > "$JDY2_LOG/migrate-installer-market.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-installer-market.log"; die "installer migrate 失败（app/Market 的表）"; }
    artisan "$IN_ROOT" config:cache >/dev/null || die "installer config:cache 失败"
    chown -R $RUN_USER:$RUN_GROUP "$IN_ROOT/storage" "$IN_ROOT/bootstrap/cache"
    fix_runtime_perms "$IN_ROOT"
    has_cmd "$IN_ROOT" installer:market-events || warn "installer 里没有 installer:market-events（installer 代码不是含 MI 的版本？）"
    log "installer：市场键、通道名额（$JDY2_INSTALLER_LANES）已写，migrate 已跑，配置缓存已刷新"
  else
    log "[dry-run] 会执行：installer 包仓库 / 导出 / 快照目录（nginx 700）、migrate --force（含 app/Market 迁移）、config:cache"
  fi
else
  die "没有 $f（先跑 25-installer-service.sh）"
fi

# ---- 4. installer 租户账号授中心库 jdy2_sandbox_companies 的 SELECT（MI §4：没有它所有沙箱安装 fail-closed 403）--------
has_tbl=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$CENTER_DB' AND table_name='jdy2_sandbox_companies'" || echo 0)
if [[ "$has_tbl" != 1 ]]; then
  warn "$CENTER_DB 里还没有 jdy2_sandbox_companies（company-service 的 overlay 迁移没跑：apply-overlay.sh backend）：先跳过授权，跑完再重跑本脚本"
elif (( MKT_DRY )); then
  log "[dry-run] 会 GRANT SELECT ON $CENTER_DB.jdy2_sandbox_companies TO $IN_RW_USER@localhost / @127.0.0.1（表级，不给整库）"
else
  mysql_root <<SQL || die "给 $IN_RW_USER 授沙箱登记表 SELECT 失败"
GRANT SELECT ON \`$CENTER_DB\`.\`jdy2_sandbox_companies\` TO '$IN_RW_USER'@'localhost';
GRANT SELECT ON \`$CENTER_DB\`.\`jdy2_sandbox_companies\` TO '$IN_RW_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
  # jdy2-multihost: 多机时内网来源的同名账号（25 建的）也要这张表的 SELECT（单机什么都不做）
  db_grant_extra_hosts "$IN_RW_USER" "" "GRANT SELECT ON \`$CENTER_DB\`.\`jdy2_sandbox_companies\` TO '$IN_RW_USER'@'@HOST@'" || die "给内网来源的 $IN_RW_USER 授沙箱登记表 SELECT 失败"
  # 只能是这一张表的 SELECT：别的表级授权一律不该有
  extra=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.table_privileges WHERE grantee LIKE '''$IN_RW_USER''@%' AND NOT (table_schema='$CENTER_DB' AND table_name='jdy2_sandbox_companies' AND privilege_type='SELECT')" || echo '?')
  [[ "$extra" == 0 ]] || die "$IN_RW_USER 有预期之外的表级权限（$extra 项），先查清楚"
  log "$IN_RW_USER：$CENTER_DB.jdy2_sandbox_companies SELECT 已授（只这一张表）"
fi

# ---- 5. 各服务市场口令；datafactory / forms 两条 migrate --path ---------------------------------------------
svc_env() {   # svc_env <服务根目录> <键> <值> [<键> <值> ...]：.env 在才写
  local root="$1"; shift
  [[ -f "$root/.env" ]] || { warn "没有 $root/.env，跳过（这个服务没装？）"; return 0; }
  while (( $# >= 2 )); do mkt_env "$root/.env" "$1" "$2"; shift 2; done
  (( MKT_DRY )) || { chmod 640 "$root/.env"; chown root:$RUN_GROUP "$root/.env"; }
}
# ai：工具导出导入、ToolRunner 运行前查授权（MG §4）。ai 不开 config:cache（08），env 直接生效；队列 worker 请退一次换新 env
svc_env "$AI_ROOT" AI_MARKET_TOKEN "$JDY2_AI_MARKET_TOKEN" MARKET_URL "$(svc_url market "$MK_PORT")" MARKET_INTERNAL_TOKEN "$JDY2_MARKET_INTERNAL_TOKEN"
if [[ -f "$AI_ROOT/artisan" ]]; then
  if (( MKT_DRY )); then log "[dry-run] 会执行：ai-service queue:restart（worker 平滑退出，下一分钟 cron 拉起读新 .env）"
  else artisan "$AI_ROOT" queue:restart >/dev/null || warn "ai-service queue:restart 失败（worker 要等自然退出才读到新口令）"; fi
fi
svc_env "$DG_ROOT" DOCGEN_MARKET_TOKEN "$JDY2_DOCGEN_MARKET_TOKEN"
svc_env "$DF_ROOT" DATAFACTORY_MARKET_TOKEN "$JDY2_DATAFACTORY_MARKET_TOKEN"
svc_env "$FM_ROOT" FORMS_MARKET_TOKEN "$JDY2_FORMS_MARKET_TOKEN"
# 这两个上游服务不能开 config:cache（apply-overlay.sh 的自检会警告），env 直接生效；只跑市场那一个迁移文件（主库，幂等）
for pair in "$DF_ROOT:$DF_MIG" "$FM_ROOT:$FM_MIG"; do
  root=${pair%%:*}; mig=${pair#*:}
  [[ -f "$root/artisan" ]] || continue
  if [[ ! -f "$root/$mig" ]]; then warn "$root 里没有 $mig（还没跑 apply-overlay.sh backend）：先跳过，叠完再重跑本脚本"; continue; fi
  if (( MKT_DRY )); then log "[dry-run] 会执行：$(basename "$root") migrate --force --path=$mig"; continue; fi
  artisan "$root" migrate --force --path="$mig" > "$JDY2_LOG/migrate-$(basename "$root")-market.log" 2>&1 \
    || { tail -10 "$JDY2_LOG/migrate-$(basename "$root")-market.log"; die "$(basename "$root") 市场迁移失败"; }
  fix_runtime_perms "$root"
done
(( MKT_DRY )) || log "ai / docgen / datafactory / forms 的市场口令已写；datafactory / forms 市场表迁移已跑"

# ---- 6. crontab 市场补丁（MG：在审计 / 计费 / 伙伴补丁之后；不改上游已有文件）----------------------------------------
if [[ -d "$CT_ROOT/configs" ]]; then
  php "$HERE/crontab-patches/market-apply-patches.php" "$CT_ROOT" --check --conf="$JDY2_CONF" >/dev/null || die "crontab 市场补丁：上游形状对不上（php $HERE/crontab-patches/market-apply-patches.php $CT_ROOT --check 看原因）"
  if (( MKT_DRY )); then log "[dry-run] 会执行：crontab 市场补丁（复制 3 个新文件、生成 configs/jdy2_market_config.php，640 root:$RUN_GROUP）"
  else
    php "$HERE/crontab-patches/market-apply-patches.php" "$CT_ROOT" --conf="$JDY2_CONF" || die "crontab 市场补丁没装上"
    chown root:"$RUN_GROUP" "$CT_ROOT/configs/jdy2_market_config.php" 2>/dev/null && chmod 640 "$CT_ROOT/configs/jdy2_market_config.php"
    install -d -m 2770 -o "$RUN_USER" -g "$RUN_GROUP" "$CT_ROOT/runtime/jdy2-market"
    for x in configs/jdy2_market.php configs/jdy2_market_codec.php web/jdy2_market.php configs/jdy2_market_config.php; do
      [[ -f "$CT_ROOT/$x" ]] && { php -l "$CT_ROOT/$x" >/dev/null 2>&1 || die "crontab 语法错误：$x"; }
    done
    log "crontab：市场内部口已装（重跑 14-crontab.sh 之后要再跑本脚本：14 会重新应用上游与审计补丁）"
  fi
else
  warn "没有 $CT_ROOT（14-crontab.sh 没跑？）：消息 / 定时任务对象装不进去"
fi

# ---- 7. qrstudio 市场补丁 + 口令文件 + systemd drop-in（不构建、不重启：最后打印步骤）-----------------------------------
QR_RESTART_NEEDED=0
if [[ -d "$QR_ROOT/backend" ]]; then
  bash "$HERE/market-patches/qrstudio/apply.sh" "$QR_ROOT" --dry-run >/dev/null || die "qrstudio 市场补丁：上游形状对不上（bash $HERE/market-patches/qrstudio/apply.sh $QR_ROOT --dry-run 看原因）"
  set +e; bash "$HERE/market-patches/qrstudio/apply.sh" "$QR_ROOT" --check >/dev/null 2>&1; qrc=$?; set -e
  if (( qrc != 0 )); then
    QR_RESTART_NEEDED=1
    mkt_run "qrstudio 市场补丁（复制 com.qrstudio.market 新文件 + AuthPathMatcher 一处锚点）" bash "$HERE/market-patches/qrstudio/apply.sh" "$QR_ROOT" || die "qrstudio 市场补丁没装上"
  else
    log "qrstudio 市场补丁源码层已装（jar 是否已重建看 $QR_ROOT/current.jar 的时间）"
  fi
  # 口令单独一个文件（16 每次 cat > 重写 qrstudio.env，写在那里会丢）；属组 jdy2-qr 读
  if id "$QR_USER" >/dev/null 2>&1 || (( MKT_DRY )); then
    mkt_put "$QR_CONF/market.env" 640 "root:$QR_USER" <<EOF
# jdy2-qrstudio 应用市场内部口口令（由 /opt/jdy2/bin/27-market-installer.sh 生成，值来自 jdy2.conf 的 JDY2_QRSTUDIO_MARKET_TOKEN；别手改）
QRSTUDIO_MARKET_TOKEN=$JDY2_QRSTUDIO_MARKET_TOKEN
EOF
    (( MKT_PUT_CHANGED )) && QR_RESTART_NEEDED=1
  else
    warn "没有用户 $QR_USER（16-qrstudio.sh 没跑？），口令文件先不写"
  fi
  # jdy2-market: FD —— 16 不建 drop-in 目录；没有它 mkt_put 的 mktemp 直接失败、27 中途退出
  [[ -d "$(dirname "$QR_DROPIN")" ]] || mkt_run "建目录 $(dirname "$QR_DROPIN")" install -d -o root -g root -m 755 "$(dirname "$QR_DROPIN")"
  mkt_put "$QR_DROPIN" 644 root:root <<EOF
# jdy2-market：qrstudio 读应用市场内部口口令（由 /opt/jdy2/bin/27-market-installer.sh 生成，别手改）。
# 单独的 drop-in：16-qrstudio.sh 重写主 unit 文件时不会冲掉它；文件不存在时（-）不影响启动，市场口一律 403。
[Service]
EnvironmentFile=-$QR_CONF/market.env
EOF
  if (( MKT_PUT_CHANGED )); then QR_RESTART_NEEDED=1; mkt_run "systemctl daemon-reload（只重读 unit，不重启任何服务）" systemctl daemon-reload; fi
else
  warn "没有 $QR_ROOT/backend（16-qrstudio.sh 没跑？）：二维码对象装不进去"
fi

# ---- 8. nginx：公网屏蔽 /qr/internal/、crontab 市场口（双保险：两个服务自己见到反代头也 404）---------------------------
mkt_put "$NGX_INC" 644 root:root <<'EOF'
# jdy2-market：应用市场内部口不对公网开放（由 /opt/jdy2/bin/27-market-installer.sh 生成，别手改）。
# 被 jdy2-front.conf（5174）和 jdy2-domain.conf（域名）各 include 一次。前缀比 /qr/、/crontab/ 长，按最长前缀优先命中。
location ^~ /qr/internal/ { return 404; }
location ^~ /crontab/web/jdy2_market { return 404; }
EOF
ngx_changed=$MKT_PUT_CHANGED
inc_line="    include $NGX_INC;"
bak="$JDY2_BAK/market-pre-$(date +%Y%m%d)"
ngx_touched=()
for conf in /etc/nginx/conf.d/jdy2-front.conf /etc/nginx/conf.d/jdy2-domain.conf; do
  [[ -f "$conf" ]] || continue
  guard_path "$conf"
  if grep -qF "$NGX_INC" "$conf"; then continue; fi
  if ! grep -qE '^\s*include /etc/nginx/conf\.d/jdy2-hs-front\.inc;' "$conf"; then
    warn "$(basename "$conf")：找不到写死系统那一行 include，不知道该加在哪；请手工在对外 server 块里加：$inc_line"; continue
  fi
  if (( MKT_DRY )); then log "[dry-run] 会在 $(basename "$conf") 的写死系统 include 前加一行 include $NGX_INC"; continue; fi
  mkdir -p "$bak"; [[ -f "$bak/$(basename "$conf")" ]] || cp -p "$conf" "$bak/"
  awk -v line="$inc_line" '/^[[:space:]]*include \/etc\/nginx\/conf\.d\/jdy2-hs-front\.inc;/ { print line } { print }' "$conf" > "$conf.jdy2-market.tmp"
  cat "$conf.jdy2-market.tmp" > "$conf"; rm -f "$conf.jdy2-market.tmp"
  ngx_touched+=("$conf"); ngx_changed=1
  log "$(basename "$conf")：加了市场屏蔽那一行（原文件在 $bak）"
done
if (( ! MKT_DRY && ngx_changed )); then
  if ! nginx -t >/dev/null 2>&1; then
    nginx -t 2>&1 | tail -5
    for conf in "${ngx_touched[@]}"; do cat "$bak/$(basename "$conf")" > "$conf"; done
    die "nginx 配置校验失败，站点文件已还原，未 reload"
  fi
  systemctl reload nginx; sleep 1
fi

# ---- 9. 定时任务：安装事件回传 + 按通道的 worker（25 的 /etc/cron.d/jdy2-installer 是不带 --lane 的兜底，照留）---------------
# 通道 worker 各自先抢该通道的名额锁（W1 LaneLocks），名额满就立即退出，与 25 的兜底 worker、接口拉起的 worker 不会超并发。
runner="$JDY2_BIN/market-installer-task.sh"
mkt_put "$runner" 755 root:root <<EOF
#!/usr/bin/env bash
# jdy2 应用市场 installer 定时任务。由 /etc/cron.d/jdy2-market-installer 拉起；参数：events | lane-market | lane-review。
# 由 27-market-installer.sh 生成，别手改。每个任务一把 flock 锁，上一轮没完就跳过。
t="\${1:-}"
case "\$t" in
  events)      cmd=(installer:market-events); lim=600 ;;
  lane-market) cmd=(installer:work --lane=market); lim=7200 ;;
  lane-review) cmd=(installer:work --lane=review); lim=7200 ;;
  *) echo "未知任务：\$t" >&2; exit 2 ;;
esac
exec 9>>$JDY2_ROOT/run/market-installer-\$t.lock || exit 1
flock -n 9 || exit 0
cd $IN_ROOT || exit 1
exec timeout -k 60 "\$lim" /usr/bin/php -d memory_limit=1024M artisan "\${cmd[@]}" --no-interaction >> $JDY2_LOG/market-installer.log 2>&1 </dev/null
EOF
if (( ! MKT_DRY )); then
  for t in events lane-market lane-review; do ensure_run_lock "market-installer-$t.lock"; done
  touch "$JDY2_LOG/market-installer.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/market-installer.log"
fi
mkt_put /etc/cron.d/jdy2-market-installer 644 root:root <<EOF
# jdy2（5174）应用市场 installer 定时任务。由 /opt/jdy2/bin/27-market-installer.sh 生成，别手改。时间都是北京时间。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
# 安装 / 升级 / 卸载 / 打包事件回传 market（installer:market-events）
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh market-installer-events -- $runner events
# 按通道的 worker（名额见 jdy2.conf 的 JDY2_INSTALLER_LANES）
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh market-installer-lane-market -- $runner lane-market
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh market-installer-lane-review -- $runner lane-review
EOF
(( MKT_DRY )) || ensure_cron_running || true

# ---- 10. 收尾 ---------------------------------------------------------------------------------------
qr_steps() {
  log "★ 需重启 qrstudio 才生效（本脚本不重启）："
  log "    1) bash $JDY2_BIN/16-qrstudio.sh --rebuild      # 带市场补丁重新构建 jar 并重启 jdy2-qrstudio（会短暂中断二维码服务，挑低峰）"
  log "    2) bash $0 selftest                             # 确认 qrstudio 市场口、公网屏蔽都对"
  log "    注意：以后 16-qrstudio.sh --update（git reset）会冲掉 AuthPathMatcher 的锚点，之后必须再跑本脚本 + 16 --rebuild"
}
if (( MKT_DRY )); then
  (( QR_RESTART_NEEDED )) && qr_steps
  log "[dry-run] 没有写任何东西。渲染结果在 $MKT_DRY_DIR"
  echo JDY2_27_DRYRUN_DONE
  exit 0
fi
(( QR_RESTART_NEEDED )) && qr_steps
if selftest; then
  echo JDY2_27_DONE
else
  (( QR_RESTART_NEEDED )) && warn "qrstudio 相关自检要在重启 qrstudio 之后才会过"
  die "装好了，但自检没过（见上）。修好后 bash $0 selftest"
fi
