#!/usr/bin/env bash
# 14：消息中心 / 定时任务服务 crontab（Gitee jdy_ddjfb/crontab，PHP 8 + H2O）第二套实例
#     —— /opt/jdy2/crontab（git，origin=gitee master）、库 jdy2_crontab、池 jdy2-crontab、127.0.0.1:9217；
#        站内信 MQTT 用独立 Mosquitto（jdy2-mosquitto.service，127.0.0.1:9219 mqtt / 9220 websockets）；
#        5174 站点 `location ^~ /crontab/` 去前缀反代到 9217，`location = /crontab-mqtt` 反代到 9220。
#     上游代码写死了现网地址（mp.jdyclouds.com / cloud / crontab.jdyclouds.com）、租户库名 company_{cid}、/alidata 路径、
#     以及「把生成的 cron 直接 cp 到 /var/spool/cron/root」。这些都不能原样跑在本机：
#       · 每次 `reset --hard origin/master` 后由本脚本的 patch_upstream 用精确字符串替换重打（数量不符即 die）；
#       · 生成的 cron 文件只装进专用用户 jdy2cron 的 crontab（root 的 /var/spool/cron/root 一个字节不碰），
#         由 /etc/cron.d/jdy2-crontab-sync 每分钟以 root 跑 crontab-sync.sh 同步。
#     幂等，可反复跑；带 --update 时先 fetch + reset 再重打补丁。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export HOME=/root

CT_ROOT=$JDY2_ROOT/crontab
CT_PORT=${JDY2_CRONTAB_PORT:-9217}
MQ_PORT=${JDY2_MQTT_PORT:-9219}
MQ_WS_PORT=${JDY2_MQTT_WS_PORT:-9220}
CT_DB=${DB_PREFIX}crontab
CT_NAME=crontab
CT_USER=jdy2cron
CT_BRANCH=master
CT_URL=https://gitee.com/jdy_ddjfb/crontab.git

# wire_callers：把网关、forms-service 调消息中心的地址写进它们的 .env（原来的第 8 步）。单机 = http://127.0.0.1:<端口>；
# 多机里消息中心只有一份（在任务机上），每台放代码的机器上的网关、forms-service 都要指过去。
wire_callers() {
  local gw_env="$JDY2_BE/backend/.env" fs_env="$JDY2_BE/services/forms-service/.env"
  if [[ -f "$gw_env" ]]; then
    set_env "$gw_env" ATOMIC_CRONTAB_URL "$(svc_url crontab "$CT_PORT")"
    artisan "$JDY2_BE/backend" config:clear >/dev/null 2>&1 || true
    log "网关 .env：ATOMIC_CRONTAB_URL=http://$(svc_host crontab):$CT_PORT（套餐到期提醒重建）"
  fi
  if [[ -f "$fs_env" ]]; then
    set_env "$fs_env" CRONTAB_API_BASE_URL "$(svc_url crontab "$CT_PORT")/web"
    artisan "$JDY2_BE/services/forms-service" config:clear >/dev/null 2>&1 || true
    log "forms-service .env：CRONTAB_API_BASE_URL=http://$(svc_host crontab):$CT_PORT/web（表单日期提醒推送）"
  fi
}
# jdy2-multihost: 消息中心、MQTT 只有一份。这台不是它所在的机器时只做上面这一件事，别的（代码、库、池、Mosquitto、定时同步）都不装
if ! svc_here crontab; then
  need_code_host
  log "消息中心在 $(svc_host crontab)（不在这台）：只把网关 / forms-service 的调用地址指过去"
  wire_callers
  echo JDY2_14_DONE
  exit 0
fi

# 消息中心的「服务器键」：serverip.s_title、timingtask.t_serverip、任务文件名 <键去掉点>.cron、代码里的 DEFAULT_SERVER_IP 四处必须一致。
# 它只是个键，不需要等于这台机器现在的公网地址（上游判断「是不是本机」时把 DEFAULT_SERVER_IP 自己也算作本机地址）。
# 原来直接取 PUBLIC_HOST（第二轮 R4 B-3）：机器迁移或 jdy2.conf 里补上 JDY2_PUBLIC_HOST 之后，新值和已部署的四处对不上 ——
# 不带 --update 时补丁锚点找不到直接 die；带 --update 时代码换成新键而库里的任务还挂在旧键上，
# 任务继续写进旧文件、同步脚本读的是新文件，定时任务全部不再执行，而且没有任何报错。
# 现在的取值顺序：jdy2.conf 的 JDY2_CRONTAB_SERVER_IP → 已部署代码里现有的键 → PUBLIC_HOST（全新安装）。
# 取到之后在第 0 步写回 jdy2.conf，以后不随 PUBLIC_HOST 变。确实要换键时改 JDY2_CRONTAB_SERVER_IP 再跑本脚本，
# 第 2、3 步会把代码、serverip、timingtask、任务文件一起迁过去。
CT_UPSTREAM_IP=103.236.97.31                    # 上游代码里写死的原值
CT_CODE_IP=""                                   # 已部署代码里现在的键（没部署过或还是上游原值时为空）
if [[ -f "$CT_ROOT/configs/common.php" ]]; then
  CT_CODE_IP=$(sed -nE "s/.*'DEFAULT_SERVER_IP' => '([0-9.]+)'.*/\\1/p" "$CT_ROOT/configs/common.php" | head -1)
  [[ "$CT_CODE_IP" == "$CT_UPSTREAM_IP" ]] && CT_CODE_IP=""
fi
CT_SERVER_IP=${JDY2_CRONTAB_SERVER_IP:-${CT_CODE_IP:-$PUBLIC_HOST}}
[[ "$CT_SERVER_IP" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die "消息中心的服务器键不是 IPv4 形式：「$CT_SERVER_IP」（看 jdy2.conf 的 JDY2_CRONTAB_SERVER_IP / JDY2_PUBLIC_HOST）"
CT_OLD_CRON_FILE=""; [[ -n "$CT_CODE_IP" && "$CT_CODE_IP" != "$CT_SERVER_IP" ]] && CT_OLD_CRON_FILE="$CT_ROOT/crontab/${CT_CODE_IP//./}.cron"
CT_CRON_FILE="$CT_ROOT/crontab/${CT_SERVER_IP//./}.cron"
GW_INTERNAL="$(svc_url gateway "$GW_PORT")"         # 代替 https://mp.jdyclouds.com（鉴权 auth/me、客户 / 成员、微信推送）
guard_path "$CT_ROOT"; guard_db "$CT_DB"
# Gitee 凭据只在要 clone（第一次装）或 --update 拉新版本时用；代码已在、不升级时不要求它
if [[ ! -d "$CT_ROOT/.git" || "${1:-}" == "--update" ]]; then [[ -f "$JDY2_GIT_CRED" ]] || die "缺 $JDY2_GIT_CRED（clone / --update 要用）"; fi

# ---- 0. jdy2.conf：端口 + MQTT 口令 ---------------------------------------------------
grep -qE '^JDY2_CRONTAB_SERVER_IP=' "$JDY2_CONF" || printf 'JDY2_CRONTAB_SERVER_IP=%s\n' "$CT_SERVER_IP" >> "$JDY2_CONF"
[[ -n "$CT_CODE_IP" && "$CT_CODE_IP" != "$CT_SERVER_IP" ]] && warn "消息中心的服务器键要从 $CT_CODE_IP 换成 $CT_SERVER_IP：本次会迁移代码、serverip、timingtask 和任务文件"
grep -qE '^JDY2_CRONTAB_PORT=' "$JDY2_CONF" || printf 'JDY2_CRONTAB_PORT=%s\n' "$CT_PORT" >> "$JDY2_CONF"
grep -qE '^JDY2_MQTT_PORT=' "$JDY2_CONF" || printf 'JDY2_MQTT_PORT=%s\n' "$MQ_PORT" >> "$JDY2_CONF"
grep -qE '^JDY2_MQTT_WS_PORT=' "$JDY2_CONF" || printf 'JDY2_MQTT_WS_PORT=%s\n' "$MQ_WS_PORT" >> "$JDY2_CONF"
# broker 里只有发布账号 jdy2mqpub（只写，只有 crontab 的 mqtt/config.php 知道）。浏览器不发共享订阅账号：
# 共享账号的口令会打进前端 bundle，等于任何人都能读 admin/push/# 下所有用户的站内信。
# 按用户订阅（上游 Api.mqttsubscribeauth 签发 sub_<adminid>，只许读本人主题）接好之前，实时推送不开放（05 写 VITE_MQTT_ENABLED=false）。
grep -qE '^JDY2_MQTT_PUB_USER=' "$JDY2_CONF" || printf 'JDY2_MQTT_PUB_USER=%s\n' "jdy2mqpub" >> "$JDY2_CONF"
grep -qE '^JDY2_MQTT_PUB_PASS=' "$JDY2_CONF" || printf 'JDY2_MQTT_PUB_PASS=%s\n' "$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 28)" >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
load_conf

# ---- 1. 代码：clone / fetch + reset --hard ------------------------------------------------
GITC=(-c "credential.helper=store --file $JDY2_GIT_CRED" -c core.quotepath=false)
CT_PENDING_RESET=0
if [[ -d "$CT_ROOT/.git" ]]; then
  if [[ "${1:-}" == "--update" ]]; then
    log "fetch $CT_ROOT"
    git -C "$CT_ROOT" "${GITC[@]}" fetch --depth 50 origin "$CT_BRANCH"
    CT_PENDING_RESET=1      # 先不 reset：第 2 步在新版本的临时副本上把补丁试打一遍，通过了才动线上这份
  fi
else
  log "clone $CT_URL → $CT_ROOT"
  git "${GITC[@]}" clone --depth 50 --branch "$CT_BRANCH" "$CT_URL" "$CT_ROOT"
  git -C "$CT_ROOT" config credential.helper "store --file $JDY2_GIT_CRED"
  git -C "$CT_ROOT" config core.quotepath false
  git -C "$CT_ROOT" config core.fileMode false
  git -C "$CT_ROOT" reset -q --hard "origin/$CT_BRANCH"
fi
log "HEAD=$(git -C "$CT_ROOT" rev-parse --short HEAD)  origin/$CT_BRANCH=$(git -C "$CT_ROOT" rev-parse --short "origin/$CT_BRANCH")  dirty(补丁前)=$(git -C "$CT_ROOT" status --porcelain | wc -l)"
[[ -d "$CT_ROOT/vendor/ybluesky/h2o" ]] || die "仓库里没有 vendor/ybluesky/h2o（上游应已提交 vendor）"

# ---- 2. 补丁（精确字符串替换；每处先数数，数量不符即 die）-----------------------------
# 整段包成一个函数，参数是要打补丁的目录（第二轮 R4 B-3）：--update 时先在「新版本的临时副本」上跑一遍，
# 任何一处锚点对不上都在那里 die，线上这份代码一个字没动；通过之后才 reset 线上目录并真正打一遍。
# 原来是先 reset --hard 再打：上游一旦改了锚点，脚本停在半路，php-fpm 跑着的就是「现网地址、没有鉴权守卫、oss.js 又回来了」的代码。
ct_patch_tree() {
local CT_ROOT="$1"      # 函数里和它调用的 patch_* 看到的都是这个目录；写进代码里的路径（任务文件等）仍是脚本开头算好的线上路径
# 只在工作区干净（刚 reset）时打；已经打过（dirty）就校验一遍结果
patch_one() {   # <file> <expect_count> <from> <to>
  local f="$CT_ROOT/$1" n="$2" from="$3" to="$4" c
  [[ -f "$f" ]] || die "补丁目标不存在：$1"
  c=$(grep -cF -- "$from" "$f" || true)
  if (( c == 0 )); then
    grep -qF -- "$to" "$f" && return 0      # 已打过
    die "补丁锚点失踪：$1 里找不到「$from」（上游改了？）"
  fi
  (( c == n )) || die "补丁锚点数量不符：$1「$from」期望 $n 处，实际 $c 处"
  local esc_from esc_to
  esc_from=$(printf '%s' "$from" | sed 's/[][\.*^$~\\]/\\&/g')     # BRE 元字符 + 分隔符 ~
  esc_to=$(printf '%s' "$to" | sed 's/[&~\\]/\\&/g')
  sed -i "s~$esc_from~$esc_to~g" "$f"
  grep -qF -- "$to" "$f" || die "补丁写入失败：$1"
}
# 上游版本不止一个要兼容（2026-12 审计修复时核实）：服务器和本地克隆都停在 d1c0c7d，而这份清单原来是照更新的上游写的
# （cli_cloud.php 里现网地址 7 处而 d1c0c7d 只有 6 处、多一个 cli_form_validate.php、installLocalCrontab 的判断行也不一样），
# 在 d1c0c7d 上第一条就 die，整个消息中心部署不下去。下面三个变体只放宽「数量 / 在哪个文件 / 哪种写法」，不放宽「必须改到」：
#   patch_all      同一个串在一个文件里出现几处就换几处（至少 1 处）；一处都没有且也不是已打过 → die。
#   patch_all_opt  同上，但文件在这个上游版本里不存在时记一句跳过（只用于「新版才有的文件」）。
#   patch_variant  同一处改动在不同版本里的原文不一样：按顺序找第一个存在的写法来换；都没有且也不是已打过 → die。
# 兜底不变：补丁段末尾仍然扫一遍代码，现网地址 / 路径 / 库名前缀有任何残留都 die，所以换少了不会悄悄过去。
patch_all() {   # <file> <from> <to>
  local f="$CT_ROOT/$1" from="$2" to="$3" c
  [[ -f "$f" ]] || die "补丁目标不存在：$1"
  c=$(grep -cF -- "$from" "$f" || true)
  if (( c == 0 )); then
    grep -qF -- "$to" "$f" && return 0      # 已打过
    die "补丁锚点失踪：$1 里找不到「$from」（上游改了？）"
  fi
  patch_one "$1" "$c" "$from" "$to"
}
patch_all_opt() {   # <file> <from> <to>
  if [[ ! -f "$CT_ROOT/$1" ]]; then log "  （这个上游版本没有 $1，跳过它的地址替换）"; return 0; fi
  patch_all "$@"
}
patch_variant() {   # <file> <to> <from 写法 1> [<from 写法 2> ...]
  local file="$1" to="$2" from; shift 2
  [[ -f "$CT_ROOT/$file" ]] || die "补丁目标不存在：$file"
  for from in "$@"; do
    if grep -qF -- "$from" "$CT_ROOT/$file"; then patch_one "$file" 1 "$from" "$to"; return 0; fi
  done
  grep -qF -- "$to" "$CT_ROOT/$file" && return 0   # 已打过
  die "补丁锚点失踪：$file 里几种已知写法都找不到（上游又改了？）：$*"
}
log "补丁：现网地址 → 本机网关 / 域名；company_ → ${TENANT_PREFIX}；/alidata → $CT_ROOT；cron 不装 root"
# 2.1 云平台 API（鉴权 auth/me、客户 / 成员、表单、微信推送）→ 本机 jdy2 网关
#     各文件里出现几处随上游版本变（d1c0c7d：6 / 2 / 无此文件 / 3 / 4；新版：7 / 2 / 1 / 4 / 4），有几处换几处。
patch_all     configs/cli_cloud.php           "https://mp.jdyclouds.com" "$GW_INTERNAL"
patch_all     configs/cli_filter.php          "https://mp.jdyclouds.com" "$GW_INTERNAL"
patch_all_opt configs/cli_form_validate.php   "https://mp.jdyclouds.com" "$GW_INTERNAL"
patch_all     configs/cli_weixin.php          "https://mp.jdyclouds.com" "$GW_INTERNAL"
patch_all     apps/unit/controllers/Api.php   "https://mp.jdyclouds.com" "$GW_INTERNAL"
# 2.2 对外地址（消息配图 URL、SSO 域）→ 5174 域名 / 前缀
patch_one configs/common.php 1 "'URL_API' => 'https://crontab.jdyclouds.com/'"  "'URL_API' => '$PUBLIC_BASE/crontab/'"
patch_one configs/common.php 1 "'URL_CLOUD' => 'https://cloud.jdyclouds.com/'" "'URL_CLOUD' => '$PUBLIC_BASE/'"
patch_one configs/common.php 1 "'URL_CUBE' => 'https://cube.jdyclouds.com/'"   "'URL_CUBE' => '$PUBLIC_BASE/'"
patch_one configs/common.php 1 "'dev', //prod:生产环境" "'prod', //prod:生产环境"
patch_one configs/common.php 1 "true, //查看程序执行情况" "false, //查看程序执行情况"
# 消息配图的地址前缀：d1c0c7d 写在 cli_send.php，新版挪到了 cli_weixin.php。哪个文件里有就换哪个；
# 两个文件里都没有（也不是已打过）只告警不停：它只影响站内信里图片的地址，不是安全补丁。
ct_img_done=0
for ct_img_f in configs/cli_send.php configs/cli_weixin.php; do
  [[ -f "$CT_ROOT/$ct_img_f" ]] || continue
  if grep -qF -- "'https://crontab.jdyclouds.com/'" "$CT_ROOT/$ct_img_f"; then
    patch_all "$ct_img_f" "'https://crontab.jdyclouds.com/'" "'$PUBLIC_BASE/crontab/'"; ct_img_done=1
  elif grep -qF -- "'$PUBLIC_BASE/crontab/'" "$CT_ROOT/$ct_img_f"; then
    ct_img_done=1                               # 已打过
  fi
done
(( ct_img_done )) || warn "cli_send.php / cli_weixin.php 里都没找到消息配图的地址前缀（上游改了写法？）：站内信里的图片地址可能还指向现网，请人工看一眼"
# 2.3 租户库名：company_{cid} → jdy2_company_{cid}
patch_one apps/unit/models/Company.php 1 "\$dbname = 'company_' . \$company_id;" "\$dbname = '${TENANT_PREFIX}' . \$company_id;"
patch_one configs/cli_pdo.php          1 "\$dbname = 'company_' . \$cid;"        "\$dbname = '${TENANT_PREFIX}' . \$cid;"
# 2.4 路径 / 本机 IP / PHP
patch_one configs/common.php 1 "'CRONTAB_ROOT' => '/alidata/www/crontab'" "'CRONTAB_ROOT' => '$CT_ROOT'"
#     服务器键这四处：原文可能是上游原值，也可能是上一次部署写进去的旧键（换键时），两种都认（见脚本开头的说明）。
ct_ip_from=("'DEFAULT_SERVER_IP' => '$CT_UPSTREAM_IP'"); ct_ret_from=("return '$CT_UPSTREAM_IP';")
ct_list_from=("'CRONTAB_LIST_FILE' => '/alidata/www/crontab/crontab/1032369731.cron'"); ct_file_from=("\$file = '/alidata/www/crontab/crontab/1032369731.cron';")
if [[ -n "$CT_OLD_CRON_FILE" ]]; then
  ct_ip_from+=("'DEFAULT_SERVER_IP' => '$CT_CODE_IP'"); ct_ret_from+=("return '$CT_CODE_IP';")
  ct_list_from+=("'CRONTAB_LIST_FILE' => '$CT_OLD_CRON_FILE'"); ct_file_from+=("\$file = '$CT_OLD_CRON_FILE';")
fi
patch_variant configs/common.php              "'DEFAULT_SERVER_IP' => '$CT_SERVER_IP'" "${ct_ip_from[@]}"
patch_variant apps/unit/models/Timingtask.php "return '$CT_SERVER_IP';" "${ct_ret_from[@]}"
patch_variant configs/common.php              "'CRONTAB_LIST_FILE' => '$CT_CRON_FILE'" "${ct_list_from[@]}"
patch_variant apps/unit/controllers/Api.php   "\$file = '$CT_CRON_FILE';" "${ct_file_from[@]}"
patch_one apps/unit/controllers/Api.php 1 "return '/alidata/www/crontab';" "return '$CT_ROOT';"
patch_one apps/unit/models/Timingtask.php 1 ": '/alidata/www/crontab';" ": '$CT_ROOT';"
patch_one configs/cli_pdo.php 1 "return '/usr/local/php8.2/bin/php';" "return '/usr/bin/php';"
# 2.5 不往 root crontab 装：installLocalCrontab 不再 sudo，installcrontab.sh 改成只写「请求同步」标记
#     这一条是安全补丁（不让 web 进程用 sudo 往 root 的 crontab 里装东西），必须打上：两种已知写法都找不到就 die。
#     写法 1 是新版上游，写法 2 是 d1c0c7d。
patch_variant apps/unit/models/Timingtask.php \
  "if (false) { // jdy2：不走 sudo；installcrontab.sh 只落同步标记，crontab-sync.sh 装进 $CT_USER 用户，不碰 /var/spool/cron/root" \
  "if (!is_writable(\$spool) && !is_writable(dirname(\$spool))) {" \
  "if (!is_writable('/var/spool/cron/root')) {" \
  "if (false) { // jdy2：cron 由 crontab-sync.sh 装进 $CT_USER 用户，不碰 /var/spool/cron/root"
# 最后一种是旧版 14 打过的结果（同样是 if (false)，只是注释不同）：换成现在的写法，语义不变
cat > "$CT_ROOT/installcrontab.sh" <<EOF
#!/bin/bash
# jdy2 版：上游会把 crontab/<ip>.cron 直接 cp 到 /var/spool/cron/root（root 的 crontab）。
# 本机绝不这么做——这里只落一个「请求同步」标记，/etc/cron.d/jdy2-crontab-sync 每分钟由 root 跑
# /opt/jdy2/bin/crontab-sync.sh，把文件装进专用用户 $CT_USER 的 crontab。由 14-crontab.sh 生成，别手改。
set -euo pipefail
name="\${1:-}"
if [[ ! "\$name" =~ ^[0-9]+\.cron\$ ]]; then echo "invalid cron name" >&2; exit 1; fi
root="\$(cd "\$(dirname "\$0")" && pwd)"
[[ -f "\$root/crontab/\$name" ]] || { echo "cron file missing" >&2; exit 1; }
mkdir -p "\$root/runtime"
date '+%F %T' > "\$root/runtime/cron.install-request"
exit 0
EOF
chmod 755 "$CT_ROOT/installcrontab.sh"

# 2.6 审计修复（2026-12，B 包）：鉴权 / 企业归属、token 落盘、上传、数据工厂回调地址、定时发送防重、建表降频、删 oss.js。
# 这批改动要往函数体里插多行代码，patch_one（单行 sed）做不了，所以放在 crontab-patches/apply-patches.php 里：
# 同样是「锚点数量不符就一个文件都不改、非 0 退出」，同样可以反复跑。清单和每处的原因见那个文件的头注释。
CT_PATCH_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/crontab-patches"
[[ -f "$CT_PATCH_DIR/apply-patches.php" ]] || die "缺 $CT_PATCH_DIR/apply-patches.php（server/crontab-patches 没有一起同步过来？）"
php "$CT_PATCH_DIR/apply-patches.php" "$CT_ROOT" || die "crontab 审计补丁没打上（上游改了锚点？见上面的输出）"
# 2.7 套餐钱包（2026-12，C 包）：任务数 / 消息条数 / 消息推送开关接入计费服务。必须在 2.6 之后。
# 同时生成 configs/jdy2_billing_config.php（billing 地址 + 内部口令，读 jdy2.conf，不回显）；口令还没有时不生成，crontab 侧一律放行。
[[ -f "$CT_PATCH_DIR/billing-apply-patches.php" ]] || die "缺 $CT_PATCH_DIR/billing-apply-patches.php"
php "$CT_PATCH_DIR/billing-apply-patches.php" "$CT_ROOT" --conf="$JDY2_CONF" || die "crontab 计费补丁没打上（上游改了锚点？见上面的输出）"
# 2.8 合作伙伴（2026-12，I 包）：内部「单人站内信」接口 web/jdy2_partner_notify.php（partner-service 的通知外发箱调它）。
# 不改上游已有文件，只放两个新文件 + 生成 configs/jdy2_partner_notify_config.php（口令 = jdy2.conf 的 JDY2_PARTNER_NOTIFY_TOKEN，
# 由 24-partner-service.sh 生成；还没有时不生成，接口一律 403）。不计 billing 的 messages（平台系统通知）。
[[ -f "$CT_PATCH_DIR/partner-notify-apply-patches.php" ]] || die "缺 $CT_PATCH_DIR/partner-notify-apply-patches.php"
php "$CT_PATCH_DIR/partner-notify-apply-patches.php" "$CT_ROOT" --conf="$JDY2_CONF" || die "crontab 合作伙伴站内信接口没装上（见上面的输出）"
# 2.9 应用功能拆开卖（契约 80）：没开通的功能，消息任务不能启用、到点不发。
php "$CT_PATCH_DIR/modlock-apply-patches.php" "$CT_ROOT" || die "crontab 功能锁补丁没打上（见上面的输出）"
# 守卫用到的部署值。数据工厂定时任务只允许回调本机网关的数据工厂接口（前缀必须以 / 结尾）；
# 多个前缀用逗号分隔写在 jdy2.conf 的 JDY2_CRONTAB_FACTORY_URL_PREFIXES 里。
CT_PLATFORM_CID=${JDY2_PLATFORM_COMPANY_ID:-1}
CT_GUARD_MODE=${JDY2_CRONTAB_GUARD_MODE:-enforce}
CT_FACTORY_PREFIXES=${JDY2_CRONTAB_FACTORY_URL_PREFIXES:-$GW_INTERNAL/api/v1/data-factory/}
[[ "$CT_PLATFORM_CID" =~ ^[0-9]+$ ]] || die "JDY2_PLATFORM_COMPANY_ID 必须是数字"
[[ "$CT_GUARD_MODE" == enforce || "$CT_GUARD_MODE" == log ]] || die "JDY2_CRONTAB_GUARD_MODE 只能是 enforce 或 log"
[[ "$CT_FACTORY_PREFIXES" =~ ^[A-Za-z0-9:/._,-]*$ ]] || die "JDY2_CRONTAB_FACTORY_URL_PREFIXES 里有不允许的字符"
# XL（RG-3）：表单服务、网关替人调用时带这个口令。没有它，提交单据后的提醒会被当成员工自己调用而拒绝
[[ "${JDY2_INTERNAL_SERVICE_TOKEN:-}" =~ ^[A-Za-z0-9_-]{16,}$ ]] || die "jdy2.conf 里没有可用的 JDY2_INTERNAL_SERVICE_TOKEN（03-backend.sh 生成）；没有它，提交单据后的提醒发不出去"
# 里面有口令：先把权限收好再写；下面统一改权限的地方还会再收一次
touch "$CT_ROOT/configs/jdy2_guard_config.php"
chown root:"$RUN_GROUP" "$CT_ROOT/configs/jdy2_guard_config.php"; chmod 640 "$CT_ROOT/configs/jdy2_guard_config.php"
! id "$CT_USER" >/dev/null 2>&1 || setfacl -m "u:$CT_USER:r" "$CT_ROOT/configs/jdy2_guard_config.php"
{
  printf '<?php\n// jdy2：由 /opt/jdy2/bin/14-crontab.sh 生成，别手改。各项含义见同目录 jdy2_guard.php 的 jdy2_guard_config()。\n'
  printf 'return [\n'
  printf "    'mode' => '%s',\n" "$CT_GUARD_MODE"
  printf "    'platform_company_id' => %s,\n" "$CT_PLATFORM_CID"
  printf "    'factory_url_prefixes' => ["
  IFS=',' read -r -a _pfx <<< "$CT_FACTORY_PREFIXES"
  for _p in "${_pfx[@]}"; do [[ -n "$_p" ]] && printf "'%s', " "$_p"; done
  printf '],\n'
  printf "    'runtime_dir' => '%s/runtime',\n" "$CT_ROOT"
  printf "    'gateway_url' => '%s',\n    'internal_token' => '%s',\n" "$GW_INTERNAL" "${JDY2_INTERNAL_SERVICE_TOKEN:-}"
  printf '];\n'
} > "$CT_ROOT/configs/jdy2_guard_config.php"
[[ -e "$CT_ROOT/static/js/oss.js" ]] && die "static/js/oss.js 还在（里面有硬编码的云存储密钥，必须删掉）"

log "补丁完成：$CT_ROOT（dirty=$(git -C "$CT_ROOT" status --porcelain 2>/dev/null | wc -l) 个文件）"
for f in configs/common.php configs/cli_cloud.php configs/cli_filter.php configs/cli_form_validate.php configs/cli_weixin.php configs/cli_send.php configs/cli_pdo.php configs/cli_inbox.php configs/jdy2_guard.php configs/jdy2_scope.php configs/jdy2_guard_config.php configs/jdy2_billing.php configs/jdy2_partner_notify.php web/jdy2_partner_notify.php apps/unit/models/Company.php apps/unit/models/Timingtask.php apps/unit/controllers/Api.php web/index.php runfactory.php sendmessage.php sendcompanymessage.php; do
  # cli_form_validate.php 只有新版上游才有（见上面 patch_all_opt）；其余文件缺了都算错
  [[ "$f" == configs/cli_form_validate.php && ! -f "$CT_ROOT/$f" ]] && continue
  php -l "$CT_ROOT/$f" >/dev/null 2>&1 || { php -l "$CT_ROOT/$f"; die "语法错误：$f"; }
done
# 上游新增文件里又写死现网地址时，补丁清单不会自己知道：代码行（非注释）里还有残留就停，先对齐清单再跑
resid=$(grep -rnE "mp\.jdyclouds\.com|/alidata/|103\.236\.97\.31|'company_' \." "$CT_ROOT/configs" "$CT_ROOT/apps" --include='*.php' | grep -vE '^[^:]+:[0-9]+:\s*(\*|//|#)' || true)
[[ -z "$resid" ]] || { echo "$resid" | head -20; die "补丁后代码里仍有写死的现网地址 / 路径 / 库名前缀（上游新增？先对齐 patch_one 清单）"; }
}   # ct_patch_tree

if (( CT_PENDING_RESET )); then
  if [[ "$(git -C "$CT_ROOT" rev-parse HEAD)" != "$(git -C "$CT_ROOT" rev-parse "origin/$CT_BRANCH")" ]]; then
    ct_try=$(mktemp -d /tmp/jdy2-crontab-try.XXXXXX)   # 整棵树带 vendor 有上百 MB，放 /tmp 不放 /run（内存盘）
    log "上游有新提交：先在临时副本 $ct_try 上试打补丁（线上代码此时不动）"
    git -C "$CT_ROOT" archive "origin/$CT_BRANCH" | tar -x -C "$ct_try"
    if ! ( ct_patch_tree "$ct_try" ) > "$ct_try.log" 2>&1; then
      tail -20 "$ct_try.log"; rm -rf "$ct_try" "$ct_try.log"
      die "新版本上游打不上补丁（见上面的输出）：线上代码没有动，仍是 $(git -C "$CT_ROOT" rev-parse --short HEAD)。对齐补丁清单后再跑 --update"
    fi
    rm -rf "$ct_try" "$ct_try.log"
  fi
  git -C "$CT_ROOT" reset -q --hard "origin/$CT_BRANCH"
  log "已 reset 到 origin/$CT_BRANCH=$(git -C "$CT_ROOT" rev-parse --short HEAD)"
fi
ct_patch_tree "$CT_ROOT"

# ---- 3. 数据库 + 本地配置文件（gitignore：configs/db.php、mqtt/config.php）--------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$CT_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$CT_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$CT_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $CT_DB 就绪（租户表按需建在 ${TENANT_PREFIX}<cid>，jdy2 用户已有 jdy2\\_% 全权）"
cat > "$CT_ROOT/configs/db.php" <<EOF
<?php
// jdy2：由 /opt/jdy2/bin/14-crontab.sh 生成（gitignore）。平台库 $CT_DB；企业库按 cid 用 ${TENANT_PREFIX}{cid}（见补丁）。
return [
	'db' => [
		'host' => '$(db_host)',
		'username' => '$DB_USER',
		'password' => '$JDY2_DB_PASS',
		'port' => 3306,
		'dbname' => '$CT_DB',
	],
	'company' => [
		'host' => '$(db_host)',
		'username' => '$DB_USER',
		'password' => '$JDY2_DB_PASS',
		'port' => 3306,
	],
];
EOF
cat > "$CT_ROOT/mqtt/config.php" <<EOF
<?php
// jdy2：由 /opt/jdy2/bin/14-crontab.sh 生成（gitignore）。站内信 MQTT → 本机 jdy2-mosquitto（127.0.0.1:$MQ_PORT），发布专用账号（ACL 只许 write）。
require('phpMQTT.php');

\$mqttConfig = array(
    'server' => '$(svc_host mqtt)',
    'port' => $MQ_PORT,
    'username' => '$JDY2_MQTT_PUB_USER',
    'password' => '$JDY2_MQTT_PUB_PASS',
    'topic_prefix' => 'admin/push'
);
EOF
# 上游 config.php.example 里 $mqttConfig 之后还有辅助函数（getAdminTopic / 客户端 ID / 连接），原样接在后面
awk 'f{print} /^\);$/{f=1}' "$CT_ROOT/mqtt/config.php.example" >> "$CT_ROOT/mqtt/config.php"
php -l "$CT_ROOT/mqtt/config.php" >/dev/null 2>&1 || { php -l "$CT_ROOT/mqtt/config.php"; die "mqtt/config.php 语法错误"; }
# 平台库：serverip（生成 cron 文件的服务器清单）—— 表由上游按需建，这里先建好并保证有本机一行
mysql_jdy2 "$CT_DB" <<EOF
CREATE TABLE IF NOT EXISTS serverip(
  \`s_id\` int(11) NOT NULL AUTO_INCREMENT COMMENT '服务器IP表自增ID',
  \`s_title\` varchar(100) DEFAULT NULL COMMENT '服务器IP',
  \`s_php\` varchar(255) DEFAULT NULL COMMENT '调用PHP命令地址',
  \`s_supplier\` varchar(100) DEFAULT NULL COMMENT '所属供应商(阿里云/腾讯云)',
  PRIMARY KEY (\`s_id\`), KEY \`s_title\` (\`s_title\`), KEY \`s_supplier\` (\`s_supplier\`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- 这套实例只有本机一台执行机：serverip 里只该有当前这一个键。别的键（机器迁移前的旧地址）一律并到当前键上，
-- 否则上游取「第一行」当默认执行机，新任务还会挂到旧键下（第二轮 R4 B-3）。
UPDATE serverip SET s_title='$CT_SERVER_IP', s_php='/usr/bin/php' WHERE s_title <> '$CT_SERVER_IP' OR s_title IS NULL;
INSERT INTO serverip (s_title, s_php, s_supplier)
  SELECT '$CT_SERVER_IP', '/usr/bin/php', 'jdy2' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM serverip WHERE s_title='$CT_SERVER_IP');
DELETE s1 FROM serverip s1 JOIN serverip s2 ON s1.s_title = s2.s_title AND s1.s_id > s2.s_id;
-- 平台库：timingtask（定时任务清单，生成 .cron 文件用）。上游只在 addtimingtask / gettimingtasklist / acceptfieldeditor 里顺带建，
-- 而 Api.updatecompanystatus（启用 / 停用企业消息任务）、Api.delcompanymessage 头一句就直接 UPDATE 它：
-- 全新实例上还没人走过前面那几条路时表不存在，接口回 500（2026-12-03 在 5174 上碰到）。
-- 表结构照抄上游 apps/unit/models/Timingtask.php 的 createtimingtask()（d1c0c7d），一个字段不多不少。
CREATE TABLE IF NOT EXISTS timingtask(
  \`t_id\` int(11) NOT NULL AUTO_INCREMENT COMMENT '定时任务表自增ID',
  \`t_adminid\` varchar(100) DEFAULT '0' COMMENT '发送人员ID',
  \`t_tasktype\` varchar(100) DEFAULT NULL COMMENT '消息类型',
  \`t_cid\` varchar(100) DEFAULT '0' COMMENT '所属企业(0表示平台端)',
  \`t_title\` varchar(100) DEFAULT NULL COMMENT '任务名称',
  \`t_serverip\` varchar(100) DEFAULT NULL COMMENT '所属服务器IP',
  \`t_platformid\` varchar(100) DEFAULT NULL COMMENT '任务平台ID',
  \`t_platform\` varchar(100) DEFAULT NULL COMMENT '任务平台',
  \`t_task\` varchar(255) DEFAULT NULL COMMENT '程序任务',
  \`t_taskid\` varchar(100) DEFAULT NULL COMMENT '程序任务ID',
  \`t_jobid\` varchar(100) DEFAULT NULL COMMENT '表单日期提醒作业ID(taskmessagejob.job_id)',
  \`t_tasktitle\` varchar(100) DEFAULT NULL COMMENT '程序任务名称',
  \`t_type\` varchar(100) DEFAULT NULL COMMENT '任务类型(周期/定时)',
  \`t_month\` varchar(100) DEFAULT NULL COMMENT '任务月份',
  \`t_day\` varchar(100) DEFAULT NULL COMMENT '任务日期',
  \`t_week\` varchar(100) DEFAULT '*' COMMENT '任务星期(0-7，0和7为周日)',
  \`t_hour\` varchar(100) DEFAULT NULL COMMENT '任务小时',
  \`t_minute\` varchar(100) DEFAULT NULL COMMENT '任务分钟',
  \`t_status\` varchar(100) DEFAULT '停用' COMMENT '任务状态',
  \`t_order\` int(10) DEFAULT '0' COMMENT '任务顺序',
  PRIMARY KEY (\`t_id\`),
  KEY \`t_adminid\` (\`t_adminid\`),
  KEY \`t_cid\` (\`t_cid\`),
  KEY \`t_title\` (\`t_title\`),
  KEY \`t_serverip\` (\`t_serverip\`),
  KEY \`t_platformid\` (\`t_platformid\`),
  KEY \`t_taskid\` (\`t_taskid\`),
  KEY \`t_type\` (\`t_type\`),
  KEY \`t_status\` (\`t_status\`),
  KEY \`t_order\` (\`t_order\`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
EOF
# 已有任务跟着换到当前键：它们的 t_serverip 决定写进哪个任务文件，留在旧键上就再也不会被同步脚本装进 cron
ct_stale=$(mysql_jdy2 -N "$CT_DB" -e "select count(*) from timingtask where t_serverip is not null and t_serverip <> '' and t_serverip <> '$CT_SERVER_IP'")
if [[ "$ct_stale" =~ ^[0-9]+$ ]] && (( ct_stale > 0 )); then
  mysql_jdy2 "$CT_DB" -e "update timingtask set t_serverip='$CT_SERVER_IP' where t_serverip is not null and t_serverip <> '' and t_serverip <> '$CT_SERVER_IP'"
  warn "timingtask：$ct_stale 条任务原来挂在别的服务器键上，已改到 $CT_SERVER_IP"
fi
# 任务文件：当前键的文件还没有、而目录里有旧键留下的文件时，把最近的那份改名过来（内容是按库生成的，行本身不含键）；
# 之后任何一次启停任务都会按库重新生成。同时落一个「请求同步」标记，让同步脚本下一分钟重装。
if [[ ! -f "$CT_CRON_FILE" ]]; then
  ct_prev=""
  [[ -n "$CT_OLD_CRON_FILE" && -f "$CT_OLD_CRON_FILE" ]] && ct_prev="$CT_OLD_CRON_FILE"
  [[ -z "$ct_prev" ]] && ct_prev=$(ls -t "$CT_ROOT"/crontab/[0-9]*.cron 2>/dev/null | head -1 || true)
  if [[ -n "$ct_prev" && -f "$ct_prev" ]]; then
    mv -f "$ct_prev" "$CT_CRON_FILE"; mkdir -p "$CT_ROOT/runtime"; date '+%F %T' > "$CT_ROOT/runtime/cron.install-request"
    warn "任务文件 $(basename "$ct_prev") 已改名为 $(basename "$CT_CRON_FILE")"
  fi
fi
log "serverip：$(mysql_jdy2 -N "$CT_DB" -e "select concat(s_title,' → ',s_php) from serverip")"

# ---- 4. 运行用户 / 目录权限 ----------------------------------------------------------------
# jdy2cron 用自己的组，不进 nginx 组：即使有人通过上游漏洞在 cron 里塞了命令，也读不到其它服务 640 root:nginx 的 .env。
# 它需要的只有：读代码（a+rX）、读 db.php / mqtt/config.php（ACL）、写 runtime / upload / crontab（ACL）。
command -v setfacl >/dev/null 2>&1 || dnf install -y -q acl >/dev/null 2>&1 || die "缺 setfacl（acl 包）"
getent group "$CT_USER" >/dev/null || groupadd -r "$CT_USER"
if id "$CT_USER" >/dev/null 2>&1; then
  usermod -g "$CT_USER" -G "" "$CT_USER"
else
  useradd -r -M -s /sbin/nologin -g "$CT_USER" -d "$CT_ROOT" "$CT_USER"
fi
install -d -m 2770 -o "$RUN_USER" -g "$RUN_GROUP" "$CT_ROOT/runtime" "$CT_ROOT/runtime/cloudauth" "$CT_ROOT/upload" "$CT_ROOT/crontab"
# 审计修复用到的运行时目录：建表检查标记、定时发送防重标记、cron 行的 flock 锁文件（都要 fpm 用户和 $CT_USER 都能写，下面的 ACL 递归覆盖）
install -d -m 2770 -o "$RUN_USER" -g "$RUN_GROUP" "$CT_ROOT/runtime/jdy2-schema" "$CT_ROOT/runtime/jdy2-sendonce" "$CT_ROOT/runtime/cronlock"
chown root:"$RUN_GROUP" "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php"; chmod 640 "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php"
chmod a+rx "$CT_ROOT"; find "$CT_ROOT" -path "$CT_ROOT/.git" -prune -o -type d -print0 | xargs -0 chmod a+rx; find "$CT_ROOT" -path "$CT_ROOT/.git" -prune -o -type f -print0 | xargs -0 chmod a+r
chmod 640 "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php"
chmod 640 "$CT_ROOT/configs/jdy2_guard_config.php"; setfacl -m "u:$CT_USER:r" "$CT_ROOT/configs/jdy2_guard_config.php"
chmod 700 "$CT_ROOT/.git"
# 计费：口令文件和 db.php 一样 root:组 640 + 给 $CT_USER 读；runtime/jdy2-billing（权益缓存、待补账）fpm 和 cron 都要能写
install -d -m 2770 -o "$RUN_USER" -g "$RUN_GROUP" "$CT_ROOT/runtime/jdy2-billing"
if [[ -f "$CT_ROOT/configs/jdy2_billing_config.php" ]]; then
  chown root:"$RUN_GROUP" "$CT_ROOT/configs/jdy2_billing_config.php"; chmod 640 "$CT_ROOT/configs/jdy2_billing_config.php"
  setfacl -m "u:$CT_USER:r" "$CT_ROOT/configs/jdy2_billing_config.php"
  php -l "$CT_ROOT/configs/jdy2_billing_config.php" >/dev/null 2>&1 || die "configs/jdy2_billing_config.php 语法错误"
fi
# 合作伙伴站内信：口令文件只给 fpm（属组）读，jdy2cron 用不着；幂等标记目录 fpm 要能写
install -d -m 2770 -o "$RUN_USER" -g "$RUN_GROUP" "$CT_ROOT/runtime/jdy2-partner-notify"
if [[ -f "$CT_ROOT/configs/jdy2_partner_notify_config.php" ]]; then
  chown root:"$RUN_GROUP" "$CT_ROOT/configs/jdy2_partner_notify_config.php"; chmod 640 "$CT_ROOT/configs/jdy2_partner_notify_config.php"
  php -l "$CT_ROOT/configs/jdy2_partner_notify_config.php" >/dev/null 2>&1 || die "configs/jdy2_partner_notify_config.php 语法错误"
fi
chmod 2770 "$CT_ROOT/runtime" "$CT_ROOT/runtime/cloudauth" "$CT_ROOT/upload" "$CT_ROOT/crontab"
setfacl -m "u:$CT_USER:r" "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php"
setfacl -R -m "u:$CT_USER:rwX" -m "d:u:$CT_USER:rwX" "$CT_ROOT/runtime" "$CT_ROOT/upload" "$CT_ROOT/crontab"
log "用户 $CT_USER：$(id "$CT_USER")；runtime/upload/crontab 2770 + ACL"

# ---- 5. Mosquitto（独立实例 jdy2-mosquitto，不碰默认 mosquitto.service）---------------------
if ! command -v mosquitto >/dev/null 2>&1; then
  log "dnf install mosquitto（EPEL）"
  dnf install -y -q mosquitto >/dev/null 2>&1 || die "mosquitto 安装失败"
fi
systemctl is-enabled mosquitto >/dev/null 2>&1 && warn "系统默认 mosquitto.service 处于 enabled（非本脚本所为，不动）"
MQ_DIR=$JDY2_ROOT/mosquitto; guard_path "$MQ_DIR"
install -d -m 750 -o mosquitto -g mosquitto "$MQ_DIR" "$MQ_DIR/data"
# jdy2-multihost: mq_extra_listeners —— 多机时（jdy2.conf 写了 JDY2_BIND_ADDR）在本机内网地址上再开同样的两个监听，
# 应用机上的站点才能把 /mqtt 转过来。单机输出空，mosquitto.conf 和原来逐字相同。输出以换行开头，接在最后一行后面。
mq_extra_listeners() {
  local a; a=$(jdy2_extra_addr)
  [[ -n "$a" ]] || return 0
  printf '\nlistener %s %s\nprotocol mqtt\nlistener %s %s\nprotocol websockets' "$MQ_PORT" "$a" "$MQ_WS_PORT" "$a"
}
cat > "$MQ_DIR/mosquitto.conf" <<EOF
# jdy2-mosquitto：站内信 MQTT（crontab 发布 admin/push/<user_id>；浏览器订阅要等按用户签发的订阅凭证接好，目前没有订阅账号）
# 由 /opt/jdy2/bin/14-crontab.sh 生成，别手改。只监听本机。
per_listener_settings false
allow_anonymous false
password_file $MQ_DIR/passwd
acl_file $MQ_DIR/acl
persistence true
persistence_location $MQ_DIR/data/
log_dest file $JDY2_LOG/mosquitto.log
log_type error
log_type warning
log_type notice
connection_messages true
max_queued_messages 1000
listener $MQ_PORT 127.0.0.1
protocol mqtt
listener $MQ_WS_PORT 127.0.0.1
protocol websockets$(mq_extra_listeners)
EOF
cat > "$MQ_DIR/acl" <<EOF
# jdy2-mosquitto ACL（由 14-crontab.sh 生成）：只有 crontab 发布账号，只写 admin/push/#。没列出的账号 / 主题一律拒绝。
user $JDY2_MQTT_PUB_USER
topic write admin/push/#
EOF
# 口令不上命令行（mosquitto_passwd -b 会把它放进进程参数）：printf 是 bash 内建，明文只写进 600 的临时文件，再 -U 就地换成哈希
( umask 077
  tmp=$(mktemp "$MQ_DIR/.passwd.XXXXXX")
  printf '%s:%s\n' "$JDY2_MQTT_PUB_USER" "$JDY2_MQTT_PUB_PASS" > "$tmp"
  mosquitto_passwd -U "$tmp" >/dev/null 2>&1 || { rm -f "$tmp"; exit 1; }
  grep -q "^$JDY2_MQTT_PUB_USER:\\\$" "$tmp" || { rm -f "$tmp"; exit 1; }
  mv -f "$tmp" "$MQ_DIR/passwd"
) || die "mosquitto 口令文件生成失败"
chmod 600 "$MQ_DIR/passwd" "$MQ_DIR/acl"; chown mosquitto:mosquitto "$MQ_DIR/passwd" "$MQ_DIR/acl" "$MQ_DIR/mosquitto.conf"
install -d -m 755 "$JDY2_LOG"; touch "$JDY2_LOG/mosquitto.log"; chown mosquitto:mosquitto "$JDY2_LOG/mosquitto.log"
unit=/etc/systemd/system/jdy2-mosquitto.service; guard_path "$unit"
cat > "$unit" <<EOF
[Unit]
Description=jdy2 Mosquitto MQTT broker (5174 站内信，127.0.0.1:$MQ_PORT / ws $MQ_WS_PORT)
After=network.target

[Service]
Type=simple
User=mosquitto
Group=mosquitto
ExecStart=/usr/sbin/mosquitto -c $MQ_DIR/mosquitto.conf
Restart=always
RestartSec=3
NoNewPrivileges=true

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable -q jdy2-mosquitto
systemctl restart jdy2-mosquitto
sleep 1
systemctl is-active -q jdy2-mosquitto || { journalctl -u jdy2-mosquitto -n 20 --no-pager; die "jdy2-mosquitto 没起来"; }
log "jdy2-mosquitto：$(systemctl is-active jdy2-mosquitto)  端口 $(ss -ltn | grep -cE ":($MQ_PORT|$MQ_WS_PORT) ")/2"

# ---- 6. php-fpm 池 + nginx 站点 ------------------------------------------------------------
pool="/etc/php-fpm.d/jdy2-$CT_NAME.conf"; guard_path "$pool"
# 校验不过就把文件还原成写之前的样子（第二轮 R4 S-4）：原来是 die 之后把坏文件留在 /etc，之后任何人 reload 都会出事
pool_bak=""; [[ -f "$pool" ]] && { pool_bak=$(mktemp); cp -p "$pool" "$pool_bak"; }
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$CT_NAME  （第二套实例 5174 的消息中心 / 定时任务服务，/opt/jdy2/crontab）
; 由 /opt/jdy2/bin/14-crontab.sh 生成，别手改。
[jdy2-$CT_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$CT_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 300s
request_slowlog_timeout = 30s
slowlog = /var/log/php-fpm/jdy2-$CT_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
env[CRONTAB_PHP_BIN] = /usr/bin/php
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$CT_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 300
php_admin_value[upload_max_filesize] = 100M
php_admin_value[post_max_size] = 110M
php_admin_value[date.timezone] = Asia/Shanghai
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
if ! php-fpm -t >/dev/null 2>&1; then
  php-fpm -t || true
  if [[ -n "$pool_bak" ]]; then cp -p "$pool_bak" "$pool"; rm -f "$pool_bak"; else rm -f "$pool"; fi
  die "php-fpm 配置校验失败：未 reload，$pool 已还原成本次运行之前的内容"
fi
[[ -n "$pool_bak" ]] && rm -f "$pool_bak"
systemctl reload php-fpm
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$CT_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$CT_NAME.sock ]] || die "池 jdy2-$CT_NAME socket 没起来"

site="/etc/nginx/conf.d/jdy2-$CT_NAME.conf"; guard_path "$site"
site_bak=""; [[ -f "$site" ]] && { site_bak=$(mktemp); cp -p "$site" "$site_bak"; }
cat > "$site" <<EOF
# nginx 站点：jdy2-$CT_NAME → php-fpm 池 jdy2-$CT_NAME（第二套实例的消息中心 / 定时任务服务，仅本机可达）
# 对外由 5174 / 域名站点 \`location ^~ /crontab/\` 去前缀反代到这里；MQTT WebSocket 由 \`location = /crontab-mqtt\` 反代到 127.0.0.1:$MQ_WS_PORT。
# 由 /opt/jdy2/bin/14-crontab.sh 生成，别手改。
upstream jdy2_${CT_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$CT_NAME.sock;
}
server {
$(jdy2_listen "$CT_PORT")
    server_name _;
    root $CT_ROOT;
    index index.php;
    access_log /var/log/nginx/jdy2-$CT_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$CT_NAME.error.log warn;
    client_max_body_size 110m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${CT_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${CT_NAME}_fpm; }
    # 上游路由：/web/{Controller}.{action}；其它路径回落到 web/index.php
    location / {
        try_files \$uri \$uri/ /web/index.php?\$args;
    }
    # 上游 Api.uploadfile 不限扩展名、用原文件名落盘：这里用前缀 location 截住 /upload/，regex 的 \.php\$ 永远匹配不到它；
    # 图片按原类型出（nosniff），其它一律 octet-stream + attachment，不让 .html/.svg 在 5174 同源下渲染（存储型 XSS → 偷 token）。
    location ^~ /upload/ {
        try_files \$uri =404;
        types { }
        default_type application/octet-stream;
        add_header X-Content-Type-Options nosniff always;
        add_header Content-Disposition attachment always;
        location ~* \.(gif|jpe?g|png|bmp|webp)\$ {
            types { image/gif gif; image/jpeg jpg jpeg; image/png png; image/bmp bmp; image/webp webp; }
            add_header X-Content-Type-Options nosniff always;
            add_header Cache-Control "public, max-age=2592000" always;
        }
    }
    # 协议网关两组接口（任意 host:port 发原始报文 / 只凭 cid 读写配置）平台没有用到，整体关闭（第二轮 R2-01）；
    # 代码里也关了（apply-patches.php），这里是第二层。大小写都挡：框架对控制器名、动作名不区分大小写。
    location ~* ^/(web/)?protocol(api|storage)\. { return 404; }
    # 上游仓库里的遗留文件，里面硬编码了云存储密钥；部署时已删除，这里再挡一层（--update 之后、补丁打上之前也下不到）
    location = /static/js/oss.js { return 404; }
    location ~ ^/(configs|apps|vendor|runtime|mqtt|crontab|doc|nginx|command)(/|\$) { deny all; return 404; }
    location ~ ^/(composer\.(json|lock)|installcrontab\.sh|command\.bat|.*\.md)\$ { deny all; return 404; }
    location ~ /\. { deny all; }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass jdy2_${CT_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    300s;
        fastcgi_read_timeout    300s;
        fastcgi_buffering off;
        fastcgi_request_buffering on;      # chunked POST 体要先缓冲，否则 php://input 为空（同 04-fpm-nginx.sh）
        fastcgi_hide_header X-Powered-By;
    }
}
EOF
if ! nginx -t >/dev/null 2>&1; then
  nginx -t || true
  if [[ -n "$site_bak" ]]; then cp -p "$site_bak" "$site"; rm -f "$site_bak"; else rm -f "$site"; fi
  die "nginx 配置校验失败：未 reload，$site 已还原成本次运行之前的内容"
fi
[[ -n "$site_bak" ]] && rm -f "$site_bak"
systemctl reload nginx; sleep 1

# ---- 7. cron：生成的任务清单装进 $CT_USER 用户 ------------------------------------------------
sync_sh="$JDY2_BIN/crontab-sync.sh"; guard_path "$sync_sh"
cat > "$sync_sh" <<EOF
#!/usr/bin/env bash
# jdy2：把 crontab 服务生成的任务清单 $CT_CRON_FILE 装进专用用户 $CT_USER 的 crontab（不碰 root）。
# 每分钟由 /etc/cron.d/jdy2-crontab-sync 跑；文件 md5 变了、或 runtime/cron.install-request 存在才重装。
#
# 安全卡口：上游把请求里的 minute/hour/day/month/week 原样拼进 cron 行（可用换行注入任意命令），t_title 也原样进注释行。
# 这里对每一行做白名单：要么空行 / 注释，要么「5 个 cron 字段 + /usr/bin/php /opt/jdy2/crontab/<脚本> <纯字母数字参数>
# [2>&1 | /usr/bin/php /opt/jdy2/crontab/addcrontabrecord.php <参数>]」。
# 不合规的行只丢掉那一行并记日志，其余照装（审计 Z-057：原来是「任一行不符就整个文件拒装」，
# 于是任何人塞进一条坏任务，全平台所有企业的定时任务就都停在上一版）。
# 每条任务外面再包一层 flock -n（审计 Z-124）：同一条任务上一轮还没跑完时，下一轮直接不启动，不会并发重复发送。
set -euo pipefail
exec 9>"/opt/jdy2/run/crontab-sync.lock"; flock -n 9 || exit 0
f="$CT_CRON_FILE"; st="$CT_ROOT/runtime/cron.installed.md5"; req="$CT_ROOT/runtime/cron.install-request"; logf="$JDY2_LOG/crontab-sync.log"
lockdir="$CT_ROOT/runtime/cronlock"
[[ -f "\$f" ]] || exit 0
new=\$(md5sum "\$f" | cut -d' ' -f1); old=\$(cat "\$st" 2>/dev/null || true)
[[ "\$new" != "\$old" || -f "\$req" ]] || exit 0

field='[0-9*/,-]{1,20}'
arg='[A-Za-z0-9_./:-]{1,120}'
job="/usr/bin/php $CT_ROOT/[A-Za-z0-9_./-]{1,120}\\.php( \$arg){0,6}"
rec="( 2>&1 \\| /usr/bin/php $CT_ROOT/addcrontabrecord\\.php( \$arg){0,6})?"
line_re="^((\$field ){5})(\$job\$rec)\$"
# 时间字段还要按取值查（第二轮 R2-02）：只看字符集的话 99、*/0 这样的值能过上面的正则，
# 但 crontab 命令会因为这一行拒绝整个文件，全平台的任务清单就停在上一版。
item_re='^([*]|([0-9]{1,2})(-([0-9]{1,2}))?)(/([0-9]{1,2}))?\$'
field_ok() {   # <字段值> <最小> <最大>
  local v="\$1" lo="\$2" hi="\$3" item a b s items
  [[ -n "\$v" && "\$v" != ,* && "\$v" != *, && "\$v" != *,,* ]] || return 1
  IFS=, read -r -a items <<< "\$v"
  for item in "\${items[@]}"; do
    [[ "\$item" =~ \$item_re ]] || return 1
    if [[ "\${BASH_REMATCH[1]}" != '*' ]]; then
      a=\$((10#\${BASH_REMATCH[2]})); b=\$a
      [[ -n "\${BASH_REMATCH[4]}" ]] && b=\$((10#\${BASH_REMATCH[4]}))
      (( a >= lo && b <= hi && a <= b )) || return 1
    fi
    if [[ -n "\${BASH_REMATCH[6]}" ]]; then
      s=\$((10#\${BASH_REMATCH[6]})); (( s >= 1 && s <= hi )) || return 1
    fi
  done
  return 0
}
sched_ok() {   # <"分 时 日 月 周 ">
  local m h d mo w rest
  read -r m h d mo w rest <<< "\$1"
  field_ok "\$m" 0 59 && field_ok "\$h" 0 23 && field_ok "\$d" 1 31 && field_ok "\$mo" 1 12 && field_ok "\$w" 0 7
}
out=\$(mktemp /opt/jdy2/run/crontab-sync.XXXXXX); trap 'rm -f "\$out"' EXIT
dropped=0; kept=0; n=0
printf 'CRON_TZ=Asia/Shanghai\n' > "\$out"
while IFS= read -r line || [[ -n "\$line" ]]; do
  n=\$((n+1))
  [[ -z "\${line//[[:space:]]/}" ]] && { printf '\n' >> "\$out"; continue; }
  # 回车 / 控制字符是 cron 字段注入的常见载体：带了就丢这一行（注释行也一样）
  if [[ "\$line" =~ [[:cntrl:]] ]]; then
    echo "\$(date '+%F %T') DROPPED line \$n (control chars)" >> "\$logf"; dropped=\$((dropped+1)); continue
  fi
  if [[ "\$line" =~ ^[[:space:]]*# ]]; then
    (( \${#line} <= 300 )) && printf '%s\n' "\$line" >> "\$out"
    continue
  fi
  if [[ "\$line" == *..* ]] || ! [[ "\$line" =~ \$line_re ]]; then
    echo "\$(date '+%F %T') DROPPED line \$n: \${line:0:160}" >> "\$logf"; dropped=\$((dropped+1)); continue
  fi
  sched="\${BASH_REMATCH[1]}"; cmd="\${BASH_REMATCH[3]}"
  if ! sched_ok "\$sched"; then
    echo "\$(date '+%F %T') DROPPED line \$n (time field out of range): \${line:0:160}" >> "\$logf"; dropped=\$((dropped+1)); continue
  fi
  # 白名单保证了命令里没有引号、分号、反引号、\$、%，放进单引号交给 flock -c 是安全的；锁文件名取命令的 md5，同一条任务同一把锁
  key=\$(printf '%s' "\$cmd" | md5sum | cut -c1-16)
  printf "%s/usr/bin/flock -n %s/%s.lock -c '%s'\n" "\$sched" "\$lockdir" "\$key" "\$cmd" >> "\$out"
  kept=\$((kept+1))
done < "\$f"
# 清单里的月日时分是消息中心按北京时间写的（它的 php-fpm 时区是 Asia/Shanghai），机器的系统时区不一定是
# （老机器是 America/New_York：2026-12-03 实测北京时间到点不发，要晚 13 个小时）。所以上面第一行先写了 CRON_TZ。
# 上面的检查都过了，crontab 命令仍可能拒绝（不同发行版的 cron 规则有出入）。它是「一行不行整份拒绝」，
# 所以装不上时再逐行用 crontab -T（只检查不安装）筛一遍，只丢它不认的那几行；这样还装不上才算失败。
# 失败时不更新 md5：下一分钟会再试，并且每次都在日志里留一条 INSTALL FAILED，不会悄悄停在旧清单上。
if ! crontab -u $CT_USER "\$out" 2>> "\$logf"; then
  out2=\$(mktemp /opt/jdy2/run/crontab-sync.XXXXXX); one=\$(mktemp /opt/jdy2/run/crontab-sync.XXXXXX)
  trap 'rm -f "\$out" "\$out2" "\$one"' EXIT
  ok2=0
  if crontab -T /dev/null >/dev/null 2>&1; then
    : > "\$out2"; kept=0
    while IFS= read -r line || [[ -n "\$line" ]]; do
      if [[ -z "\${line//[[:space:]]/}" || "\$line" =~ ^[[:space:]]*# || "\$line" == CRON_TZ=* ]]; then
        printf '%s\n' "\$line" >> "\$out2"; continue
      fi
      printf '%s\n' "\$line" > "\$one"
      if crontab -T "\$one" >/dev/null 2>&1; then
        printf '%s\n' "\$line" >> "\$out2"; kept=\$((kept+1))
      else
        echo "\$(date '+%F %T') DROPPED by crontab -T: \${line:0:160}" >> "\$logf"; dropped=\$((dropped+1))
      fi
    done < "\$out"
    crontab -u $CT_USER "\$out2" 2>> "\$logf" && ok2=1
  fi
  if (( ! ok2 )); then
    echo "\$(date '+%F %T') INSTALL FAILED for \$new: crontab refused the file, previous list is still active (will retry next minute)" >> "\$logf"
    exit 1
  fi
fi
echo "\$new" > "\$st"; rm -f "\$req"
echo "\$(date '+%F %T') installed \$new (\$kept jobs, \$dropped dropped)" >> "\$logf"
EOF
install -d -m 755 /opt/jdy2/run
chmod 755 "$sync_sh"
cron_d=/etc/cron.d/jdy2-crontab-sync; guard_path "$cron_d"
cron_filter > "$cron_d" <<EOF
# jdy2：每分钟把 crontab 服务生成的任务清单同步进 $CT_USER 用户的 crontab（见 14-crontab.sh）
CRON_TZ=Asia/Shanghai
* * * * * root $JDY2_BIN/jdy2-cronwrap.sh crontab-sync -- $sync_sh >> $JDY2_LOG/crontab-sync.log 2>&1
EOF
chmod 644 "$cron_d"
# 空清单先装一次，确认 crontab -u 可用
[[ -f "$CT_CRON_FILE" ]] || printf '######CRONTAB定时任务=>请进入CRONTAB系统操作######\n' > "$CT_CRON_FILE"
chown "$RUN_USER:$RUN_GROUP" "$CT_CRON_FILE"; chmod 664 "$CT_CRON_FILE"
# 同步失败要停下来（第二轮 R4 J-5）：原来写成「成功才打印」，失败被吞掉，脚本照样报完成
bash "$sync_sh" || die "crontab-sync.sh 没有装上（看 $JDY2_LOG/crontab-sync.log 最后几行）"
log "cron：$CT_USER 的 crontab 已同步（$(crontab -u $CT_USER -l 2>/dev/null | grep -cvE '^\s*(#|$)' || echo 0) 条任务）"

# ---- 8. 网关 / forms-service：调 crontab 的地址改指本机 ---------------------------------------
wire_callers   # jdy2-multihost: 这一段挪成了文件开头的函数（别的放代码的机器只跑它），内容没变
if ! grep -q 'location \^~ /crontab/' /etc/nginx/conf.d/jdy2-front.conf 2>/dev/null; then
  log "5174 站点还没有 /crontab/ 入口，重跑 04-fpm-nginx.sh（幂等，只 reload）"
  bash "$JDY2_BIN/04-fpm-nginx.sh" | tail -3
fi

# ---- 8.5 密钥文件权限收紧（harden.sh，幂等）----------------------------------------------------
bash "$JDY2_BIN/harden.sh" | tail -4 || warn "harden.sh 退出码非 0（上面是它最后几行输出）：权限收紧可能没做完，请单独重跑；下面的健康检查照常做"

# ---- 9. 健康 ---------------------------------------------------------------------------------
log "健康：协议网关已关闭，两个都应 404：$(http_code "http://127.0.0.1:$CT_PORT/web/Protocolapi.ping") / $(http_code "http://127.0.0.1:$CT_PORT/web/Protocolstorage.protocoltypes")"
log "健康：任务清单 /web/Api.getcrontablist（不再公开，应 401）=$(http_code "http://127.0.0.1:$CT_PORT/web/Api.getcrontablist")  伪 token 应 401：$(curl -s -o /dev/null -m 5 -w '%{http_code}' -H 'Authorization: Bearer jdy2-health-invalid' "http://127.0.0.1:$CT_PORT/web/Api.messagelist" || echo 000)  无 token 应 401：$(http_code "http://127.0.0.1:$CT_PORT/web/Api.mymessagebadge")  fpm-ping=$(curl -s -m 5 "http://127.0.0.1:$CT_PORT/fpm-ping" || echo none)"
log "经 5174 前缀：/crontab/web/Api.getcrontablist（应 401 / 403 / 404）=$(http_code "http://127.0.0.1:$FRONT_PORT/crontab/web/Api.getcrontablist")  /crontab-mqtt(无 Upgrade 应 426)=$(http_code "http://127.0.0.1:$FRONT_PORT/crontab-mqtt")"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)  root crontab 行数=$(crontab -l 2>/dev/null | wc -l)（应与部署前相同）"
echo JDY2_14_DONE
