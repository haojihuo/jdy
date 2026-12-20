#!/usr/bin/env bash
# 05：前端 —— .env.local（gitignore 的 *.local）、pnpm install、vite build 到 dist.new 后原子切换为 dist。幂等。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
# jdy2-multihost: 前端只在任务机上构建一次，别的应用机和入口机用 cluster.sh 拷过去的同一份 dist
need_code_host
if skip_build_here "前端构建"; then echo JDY2_05_DONE; exit 0; fi
cd "$JDY2_FE"
guard_path "$JDY2_FE"
export HOME=/root CI=1

log "1) .env.local"
load_conf
cat > .env.local <<EOF
# jdy2（5174 第二套实例）本机覆盖：API 走同源反代，由 nginx jdy2-front.conf 转给网关 127.0.0.1:$GW_PORT
VITE_API_BASE_URL=$PUBLIC_BASE
VITE_AI_API_BASE_URL=$PUBLIC_BASE
EOF
# 消息中心 / MQTT / 二维码：仓库 .env 默认指向现网（crontab.jdyclouds.com / qrcode.jdyclouds.com），现网 crontab 只认 mp.jdyclouds.com 的 token，
# 5174 必须指向本机的 jdy2-crontab（14）/ jdy2-mosquitto / jdy2-qrstudio（16）。没跑 14 / 16 时保持仓库默认（不写键）。
# MQTT 账号口令一律不进前端：readEnv 按键名动态取 import.meta.env，Vite 会把全部 VITE_* 整体嵌进 bundle，写了就等于公开。
# 仓库 .env 若带了 VITE_MQTT_USERNAME / PASSWORD，这里用空值盖掉。
cat >> .env.local <<EOF
VITE_MQTT_USERNAME=
VITE_MQTT_PASSWORD=
EOF
if [[ -f /etc/nginx/conf.d/jdy2-crontab.conf ]]; then
  # 实时推送暂不开放：按用户订阅（Api.mqttsubscribeauth → sub_<adminid>，只读本人主题）在本机 broker 接好之前保持 false；
  # 收件箱 / 角标 / 发送照常走 HTTP。
  cat >> .env.local <<EOF
VITE_CRONTAB_API_BASE_URL=$PUBLIC_BASE/crontab/web
VITE_MQTT_ENABLED=false
VITE_MQTT_URL=${PUBLIC_BASE/http/ws}/crontab-mqtt
EOF
else
  # 没装消息中心：写空地址。不写的话会回落到上游 .env 里另一套部署的域名，本站用户的登录 token 就会被带到那个站点去。
  cat >> .env.local <<EOF
VITE_CRONTAB_API_BASE_URL=
VITE_MQTT_ENABLED=false
VITE_MQTT_URL=
EOF
  warn "没有 jdy2-crontab（先跑 14-crontab.sh）：消息中心地址写成空，相关页面不可用"
fi
if [[ -f /etc/systemd/system/jdy2-qrstudio.service ]]; then
  cat >> .env.local <<EOF
VITE_QRSTUDIO_IFRAME_URL=$PUBLIC_BASE/qrstudio/
VITE_QRSTUDIO_API_BASE_URL=$PUBLIC_BASE/qr
EOF
else
  # 没装二维码服务：写空地址。二维码页会把完整的登录 token 用 postMessage 交给这个地址的 iframe，
  # 回落到上游 .env 的外域默认值就等于把 token 交给另一个站点。
  cat >> .env.local <<EOF
VITE_QRSTUDIO_IFRAME_URL=
VITE_QRSTUDIO_API_BASE_URL=
EOF
  warn "没有 jdy2-qrstudio（先跑 16-qrstudio.sh）：二维码地址写成空，二维码管理页不可用"
fi
# 微信开放平台扫码登录 / 绑定：仓库 .env 的回调 origin 指向现网 cloud.jdyclouds.com，扫码后会跳回现网页面。
# 回调 origin 必须落在开放平台「授权回调域」下；回调域是别的域名时在那里做中转，见 jdy2.conf.example。
WX_ORIGIN=${JDY2_WECHAT_OPEN_REDIRECT_ORIGIN:-$PUBLIC_BASE}
cat >> .env.local <<EOF
VITE_WECHAT_OPEN_REDIRECT_ORIGIN=$WX_ORIGIN
EOF
# 前端会信任这个 origin 发来的 postMessage（扫码拿到的授权 code）。它不是本站时：对方站点上任何能发消息的页面
# 都可以往本站的「绑定微信」里塞别人的 code。能用本站域名就用本站域名；必须用外域时那边只做 302 中转。
_wx_host=${WX_ORIGIN#*://}; _wx_host=${_wx_host%%/*}
_pb_host=${PUBLIC_BASE#*://}; _pb_host=${_pb_host%%/*}
[[ "$_wx_host" == "$_pb_host" ]] || warn "微信扫码回调 origin（$WX_ORIGIN）不是本站（$PUBLIC_BASE）：本站会信任那个站点发来的消息，确认那边只做中转"
if [[ -n "${JDY2_WECHAT_OPEN_APP_ID:-}" ]]; then echo "VITE_WECHAT_OPEN_APP_ID=$JDY2_WECHAT_OPEN_APP_ID" >> .env.local; fi
grep -v '^#' .env.local | sed -E 's/^(VITE_MQTT_PASSWORD=).*/\1***/'

log "2) pnpm install（lock 不变时很快）"
# 依赖升级开关是在叠 overlay 时生效的（apply-overlay.sh frontend 改 package.json），这里只是把当前状态说出来，方便对账
if [[ "$JDY2_FRONTEND_DEP_UPGRADES" == 1 ]]; then
  log "   JDY2_FRONTEND_DEP_UPGRADES=1：本次构建带前端依赖升级（要先跑过 apply-overlay.sh frontend）"
fi
# overlay 往 package.json 加了几个依赖，和上游的锁文件对不上，所以和 update.sh 一样不能 --frozen-lockfile
pnpm install --no-frozen-lockfile --prefer-offline 2>&1 | tail -3

log "3) vite build → dist.new"
# node 默认堆上限约 4 GB，前端全量构建已经会顶到它（FATAL ERROR: heap out of memory）。机器内存够 12 GB 才放宽到 8 GB
if [[ "${NODE_OPTIONS:-}" != *max-old-space-size* ]] && (( $(awk '/^MemAvailable/{print int($2/1024)}' /proc/meminfo) > 12000 )); then
  export NODE_OPTIONS="${NODE_OPTIONS:+$NODE_OPTIONS }--max-old-space-size=8192"
fi
rm -rf dist.new
# 不跑 package.json 的 postbuild（只是打印横幅）；typecheck 由上游 CI 负责，这里只出产物
VITE_BUILD_OUT_DIR=dist.new pnpm exec vite build 2>&1 | grep -vE '^\s*$|transforming|rendering chunks|computing gzip' | tail -8
[[ -f dist.new/index.html ]] || die "build 没有产出 dist.new/index.html"
echo "   dist.new: $(find dist.new -type f | wc -l) 个文件, $(du -sh dist.new | cut -f1)"
echo "   API 基址: $(grep -hoE "https?://($PUBLIC_HOST|${PUBLIC_DOMAIN:-__none__})(:[0-9]+)?" dist.new/assets/*.js | sort | uniq -c | tr '\n' ' ')"
# 产物是公开文件：jdy2.conf 的口令 / 密钥 / 令牌、vueweb/.env 里上游提交的口令，任何一个出现在 dist.new 里就不切换
# （检查在 lib.sh 的 dist_secret_scan，update.sh 每天更新时用的是同一个）
if ! dist_secret_scan "$JDY2_FE/dist.new"; then
  rm -rf dist.new
  die "dist.new 里出现了口令 / 密钥（jdy2.conf 或 vueweb/.env* 里的值），已删除 dist.new，线上 dist 未切换"
fi
echo "   产物口令检查：jdy2.conf 与 .env 里的口令 / 密钥 / 令牌均未出现在 dist.new"
if ! dist_audit_check "$JDY2_FE/dist.new"; then
  rm -rf dist.new
  die "dist.new 没过审计检查（见上一行），已删除 dist.new，线上 dist 未切换。多半是 overlay 的前端补丁没叠上：先跑 apply-overlay.sh frontend"
fi

log "4) 原子切换"
rm -rf dist.prev
[[ -d dist ]] && mv dist dist.prev
mv dist.new dist
chmod -R a+rX,go-w dist
chmod 600 .env.local; [[ ! -f .env ]] || chmod 640 .env   # S19 L1：前端的 .env 只有构建（root）用
printf '   5174 index=%s\n' "$(http_code "http://127.0.0.1:$FRONT_PORT/")"
log "完成 $(date '+%F %T')"
echo JDY2_05_DONE
