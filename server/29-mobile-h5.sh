#!/usr/bin/env bash
# 29：手机版 H5（mobile-h5，uni-app Vue3；原微信小程序那份源码出 H5）—— 构建到 /opt/jdy2/mobile-h5/dist，
#     由 5174 前端站点和域名站点的 `location ^~ /m/` 直接静态服务（手机浏览器打开 <公网地址>/m/）。幂等，可反复跑。
#     接口全走同源相对路径（/api → 网关、/crontab/web → 消息中心、/qr → 二维码服务），不需要额外的反代或端口。
#     用法：bash 29-mobile-h5.sh            构建 + 切换产物 + nginx /m/（第一次跑、或 04-fpm-nginx.sh 重渲染过站点文件之后）
#           bash 29-mobile-h5.sh build      只构建 + 切换产物（改了前端代码之后；不动 nginx）
#           bash 29-mobile-h5.sh nginx      只写 nginx /m/（04-fpm-nginx.sh 把 include 那一行冲掉之后）
#     前置：本地 .\push-dir.ps1 -Local mobile-h5 -Remote /opt/jdy2/mobile-h5 -Exclude cli/node_modules,unpackage,dist,dist.new,dist.old,.npm-cache,node_modules
#           服务器上要有 Node ≥ 18（npm 自带）。
#     构建不用 root（XS / RS H5-P2-4）：源码拷进低权限用户 jdy2-build 的工作目录 /opt/jdy2/mobile-h5-build/src，
#           npm ci（锁文件定版本，没变就跳过）和 uni build 都以 jdy2-build 身份跑；产物再由 root 拷回 dist.new、属主改回 root。
#           988 个依赖包的安装脚本和构建过程因此碰不到 jdy2.conf、各服务 .env 和 nginx 配置。
#     nginx：/m/ 的几个 location 写在 /etc/nginx/conf.d/jdy2-mobile-front.inc，在 jdy2-front.conf、jdy2-domain.conf 里各加一行 include
#           （写法同 22-page-service.sh 的 /pg/）。04-fpm-nginx.sh（13-domain.sh 也经由它）重渲染站点时会认这个文件、
#           自动保留 include 行（XS 已接上，同 jdy2-page-front.inc）；用旧版 04 渲染过的话再跑一遍 `bash 29-mobile-h5.sh nginx`。
#     运行时开关：/opt/jdy2/mobile-h5/dist/static/config/app-config.js（微信公众号登录、短信验证码登录、忘记密码，默认都关）。
#           本脚本每次构建会用仓库里的那份覆盖它；要长期改，改仓库里的 mobile-h5/static/config/app-config.js 再推上来。
#     只写 /opt/jdy2/mobile-h5/**、/opt/jdy2/mobile-h5-build/**、/opt/jdy2/logs、/opt/jdy2/backup、/etc/nginx/conf.d/jdy2-mobile-front.inc，
#     （第一次跑会建系统用户 jdy2-build，不能登录、没有 sudo），
#     以及 jdy2-front.conf / jdy2-domain.conf 各一行 include；nginx 只 -t + reload；不碰数据库、不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=${1:-all}
[[ "$MODE" == all || "$MODE" == build || "$MODE" == nginx ]] || die "用法：$0 [build|nginx]"
export HOME=/root CI=1

MH_ROOT=$JDY2_ROOT/mobile-h5
MH_CLI=$MH_ROOT/cli
MH_DIST=$MH_ROOT/dist
MH_LOG=$JDY2_LOG/mobile-h5-build.log
NGX_DIR=/etc/nginx/conf.d
MH_INC=$NGX_DIR/jdy2-mobile-front.inc
BUILD_USER=jdy2-build
BUILD_HOME=$JDY2_ROOT/mobile-h5-build
STAGE=$BUILD_HOME/src
guard_path "$MH_ROOT"; guard_path "$MH_DIST"; guard_path "$MH_DIST.new"; guard_path "$MH_DIST.old"; guard_path "$MH_INC"
guard_path "$BUILD_HOME"; guard_path "$STAGE"
# 以 jdy2-build 身份跑命令（先 cd /：runuser 继承 root 的当前目录；HOME / npm 缓存指到它自己的目录）
as_builder() { (cd / && runuser -u "$BUILD_USER" -- env -i PATH="$PATH" HOME="$BUILD_HOME" npm_config_cache="$BUILD_HOME/.npm" CI=1 "$@"); }

# ---- 1. 构建 → dist.new → 切换到 dist ------------------------------------------------------
# 构建失败、产物缺 index.html、产物里出现口令：都不切换，线上继续用原来的 dist。
# jdy2-multihost: 只在任务机上构建一次，别的应用机用 cluster.sh 拷过来的同一份 dist
if [[ "$MODE" == all || "$MODE" == build ]] && ! skip_build_here "手机版 H5 构建"; then
  [[ -f "$MH_CLI/package.json" && -f "$MH_ROOT/manifest.json" && -f "$MH_ROOT/index.html" ]] \
    || die "缺 $MH_ROOT 的源码（先 push-dir，见本文件开头）"
  command -v node >/dev/null 2>&1 || die "没有 node（要 Node ≥ 18）"
  node_major=$(node -p 'process.versions.node.split(".")[0]')
  (( node_major >= 18 )) || die "Node 版本太老（$(node -v)），要 ≥ 18"
  mkdir -p "$JDY2_LOG"
  : > "$MH_LOG"

  log "0) 构建用户 $BUILD_USER 与工作目录 $STAGE"
  if ! id -u "$BUILD_USER" >/dev/null 2>&1; then
    useradd --system --home-dir "$BUILD_HOME" --no-create-home --shell /usr/sbin/nologin "$BUILD_USER" || die "建用户 $BUILD_USER 失败"
    echo "   建了系统用户 $BUILD_USER（不能登录）"
  fi
  install -d -o "$BUILD_USER" -g "$BUILD_USER" -m 750 "$BUILD_HOME" "$STAGE" "$STAGE/cli"
  # 源码整份换新（cli/node_modules 留着，锁文件没变就不重装）；dist / unpackage / node_modules 不拷
  find "$STAGE" -mindepth 1 -maxdepth 1 ! -name cli -exec rm -rf {} +
  find "$STAGE/cli" -mindepth 1 -maxdepth 1 ! -name node_modules -exec rm -rf {} +
  tar -C "$MH_ROOT" --exclude=./cli/node_modules --exclude=./node_modules --exclude=./dist --exclude=./dist.new --exclude=./dist.old \
      --exclude=./unpackage --exclude=./.npm-cache -cf - . | tar -C "$STAGE" --no-same-owner --no-same-permissions -xf - \
    || die "拷源码到 $STAGE 失败"
  chown -R "$BUILD_USER:$BUILD_USER" "$STAGE"

  log "1) 构建依赖（npm ci，以 $BUILD_USER 身份；锁文件没变就跳过）"
  stamp_file="$STAGE/cli/node_modules/.jdy2-lock.sha"
  lock_sha=$(sha256sum "$STAGE/cli/package-lock.json" | cut -d' ' -f1)
  if [[ -f "$stamp_file" && "$(cat "$stamp_file")" == "$lock_sha" && -f "$STAGE/cli/node_modules/@dcloudio/vite-plugin-uni/bin/uni.js" ]]; then
    echo "   依赖已是锁文件对应的版本"
  else
    as_builder sh -c "cd '$STAGE/cli' && npm ci --no-audit --no-fund" >> "$MH_LOG" 2>&1 || { tail -20 "$MH_LOG"; die "npm ci 失败（见 $MH_LOG），线上 dist 未动"; }
    echo "$lock_sha" > "$stamp_file"; chown "$BUILD_USER:$BUILD_USER" "$stamp_file"
    echo "   npm ci 完成"
  fi

  log "2) uni build -p h5（以 $BUILD_USER 身份）→ dist.new"
  if [[ -d "$MH_DIST.new" ]]; then find "$MH_DIST.new" -mindepth 1 -delete; rmdir "$MH_DIST.new"; fi
  as_builder sh -c "cd '$STAGE/cli' && UNI_OUTPUT_DIR='$STAGE/dist.out' node uni.mjs build -p h5" >> "$MH_LOG" 2>&1 \
    || { grep -vE 'DEPRECATION|sass-lang|^\s*$|[╷│╵]' "$MH_LOG" | tail -20; die "H5 构建失败（见 $MH_LOG），线上 dist 未动"; }
  [[ -f "$STAGE/dist.out/index.html" ]] || die "构建没有产出 index.html，线上 dist 未动"
  # 产物拷回来、属主改回 root：构建用户之后改不到线上文件
  cp -a "$STAGE/dist.out" "$MH_DIST.new"; chown -R root:root "$MH_DIST.new"
  [[ -f "$MH_DIST.new/index.html" ]] || { rm -rf "$MH_DIST.new"; die "构建没有产出 index.html，线上 dist 未动"; }
  # 老版 Vant 页面（写着旧域名）uni.mjs 构建后会删；没删掉就不切换
  [[ ! -e "$MH_DIST.new/static/h5" ]] || { rm -rf "$MH_DIST.new"; die "产物里还有 static/h5/ 老页面（uni.mjs 没删掉？），线上 dist 未动"; }
  grep -q '/m/assets/' "$MH_DIST.new/index.html" || { rm -rf "$MH_DIST.new"; die "index.html 里的资源路径不是 /m/assets/（manifest.json 的 h5.publicPath 被改了？），线上 dist 未动"; }
  echo "   dist.new: $(find "$MH_DIST.new" -type f | wc -l) 个文件, $(du -sh --apparent-size "$MH_DIST.new" | cut -f1)"
  # 产物是公开文件：jdy2.conf 的口令 / 密钥 / 令牌出现在里面就不切换（检查同 05-frontend.sh）
  if ! dist_secret_scan "$MH_DIST.new"; then
    rm -rf "$MH_DIST.new"
    die "dist.new 里出现了口令 / 密钥（jdy2.conf 里的值），已删除 dist.new，线上 dist 未切换"
  fi
  echo "   产物口令检查通过"
  # 小程序默认后端是测试环境域名：H5 产物里不该出现任何写死的外部接口域名（同源部署）
  if grep -rqE 'https://(mp|jdy-cloud|crontab|qrcode)\.jdyclouds\.com' "$MH_DIST.new/assets" 2>/dev/null; then
    warn "   产物里出现了旧的 *.jdyclouds.com 接口域名（应全部走同源）：请检查 utils/core/config.js / app-config.js"
  fi

  log "3) 原子切换 dist"
  chmod -R a+rX,go-w "$MH_DIST.new"
  if [[ -d "$MH_DIST.old" ]]; then find "$MH_DIST.old" -mindepth 1 -delete; rmdir "$MH_DIST.old"; fi
  [[ -d "$MH_DIST" ]] && mv "$MH_DIST" "$MH_DIST.old"
  mv "$MH_DIST.new" "$MH_DIST"
  chmod a+rx "$MH_ROOT"
  echo "   已切换；上一版在 $MH_DIST.old（回滚：mv dist dist.bad && mv dist.old dist）"
fi

# ---- 2. nginx：/m/ 静态入口（5174 与域名站点各 include 一次）-------------------------------
if [[ "$MODE" == all || "$MODE" == nginx ]]; then
  [[ -f "$MH_DIST/index.html" ]] || die "还没有 $MH_DIST/index.html（先 bash $0 build）"
  log "4) nginx /m/"
  # 安全头文件缺了就不写（XS / RS H5-P2-2）：location 里自己写了 add_header 时 server 级的头不会继承，/m/ 会少 X-Frame-Options / nosniff
  [[ -f "$NGX_DIR/jdy2-sec-headers.inc" ]] || die "缺 $NGX_DIR/jdy2-sec-headers.inc（先按新版跑 04-fpm-nginx.sh）：/m/ 不能没有安全响应头，未改 nginx"
  hdr="include $NGX_DIR/jdy2-sec-headers.inc;"
  # /m/ 自己的 CSP（XS / RS H5-P2-1）。分两层：
  #   强制执行（Content-Security-Policy）：object-src 'none'、base-uri 'self'、form-action 'self' —— H5 不用插件、不改 <base>、不提交表单，零风险；
  #   只报告（Content-Security-Policy-Report-Only）：目标策略 script-src 'self'（index.html 已没有内联脚本）、connect-src 'self'、frame-src 'none'。
  #     先观察浏览器控制台的违规项（uni 运行时 / vue-i18n 是否用到 eval，富文本里的外链图片、视频），没问题再把这一条改成强制。
  #   jdy2-sec-headers.inc 里全站那条 Report-Only（宽松）照样会发，两条各自报告、互不影响。
  #   Permissions-Policy：摄像头（扫码）、定位只给本站，麦克风、支付等一律关。
  m_csp="object-src 'none'; base-uri 'self'; form-action 'self'"
  m_csp_ro="default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; media-src 'self' blob: https:; font-src 'self' data:; connect-src 'self'; frame-src 'none'; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'"
  m_pp="camera=(self), geolocation=(self), microphone=(self), payment=(), usb=()"
  mhdr="add_header Content-Security-Policy \"$m_csp\" always;
    add_header Content-Security-Policy-Report-Only \"$m_csp_ro\" always;
    add_header Permissions-Policy \"$m_pp\" always;"
  inc_tmp=$(mktemp /tmp/jdy2-29-inc.XXXXXX)
  cat > "$inc_tmp" <<EOF
# jdy2 手机版 H5（mobile-h5 的构建产物）：<公网地址>/m/。hash 路由（页面路径都在 # 后面），
# 所以只需把 /m/ 下找不到的路径回落到 /m/index.html，刷新不会 404。接口仍走同源 /api → 网关。
# 被 jdy2-front.conf（5174）和 jdy2-domain.conf（域名）各 include 一次。
# 由 /opt/jdy2/bin/29-mobile-h5.sh 生成，别手改；04-fpm-nginx.sh 重渲染站点时会保留 include 这一行。
# 相对 Location（XS / RS H5-P2-3）：不然 nginx 用 Host 头拼绝对地址，入口机转发时会变成 :5174
location = /m { absolute_redirect off; return 301 /m/; }
# 入口页、运行时配置、图片：不缓存（发版后旧的 index.html 会引用已经删掉的分块，表现为白屏）
location ^~ /m/ {
    alias $MH_DIST/;
    index index.html;
    try_files \$uri \$uri/ /m/index.html;
    add_header Cache-Control "no-cache" always;
    $mhdr
    $hdr
}
# 构建产物的文件名带内容哈希，可以长缓存
location ^~ /m/assets/ {
    alias $MH_DIST/assets/;
    access_log off;
    expires 1y;
    add_header Cache-Control "public, immutable" always;
    $mhdr
    $hdr
}
EOF
  stamp=$(date +%Y%m%d%H%M%S)
  bak="$JDY2_BAK/mobile-h5-pre-$stamp"; mkdir -p "$bak"; guard_path "$bak"
  inc_existed=0
  if [[ -f "$MH_INC" ]]; then inc_existed=1; cp -p "$MH_INC" "$bak/"; fi
  cat "$inc_tmp" > "$MH_INC"; rm -f "$inc_tmp"; chmod 644 "$MH_INC"
  include_line="    include $MH_INC;"
  touched=()
  for conf in "$NGX_DIR/jdy2-front.conf" "$NGX_DIR/jdy2-domain.conf"; do
    [[ -f "$conf" ]] || continue
    guard_path "$conf"
    if grep -qF "include $MH_INC;" "$conf"; then log "   $(basename "$conf")：已经有 /m/ 那一行"; continue; fi
    cp -p "$conf" "$bak/"
    if grep -qE '^\s*include /etc/nginx/conf\.d/jdy2-page-front\.inc;' "$conf"; then
      # 放在 /pg/ 那一行 include 前面（每个有它的 server 块各加一行）
      awk -v line="$include_line" '/^[[:space:]]*include \/etc\/nginx\/conf\.d\/jdy2-page-front\.inc;/ { print line } { print }' "$conf" > "$conf.jdy2-29.tmp"
    elif grep -qE '^\s*include /etc/nginx/conf\.d/jdy2-hs-front\.inc;' "$conf"; then
      awk -v line="$include_line" '/^[[:space:]]*include \/etc\/nginx\/conf\.d\/jdy2-hs-front\.inc;/ { print line } { print }' "$conf" > "$conf.jdy2-29.tmp"
    elif [[ "$(grep -cE '^\s*server\s*\{' "$conf")" == 1 ]]; then
      last=$(grep -nE '^\}' "$conf" | tail -1 | cut -d: -f1)
      [[ -n "$last" ]] || { warn "$(basename "$conf")：找不到 server 块的结尾，/m/ 没加上"; continue; }
      awk -v n="$last" -v line="$include_line" 'NR == n { print line } { print }' "$conf" > "$conf.jdy2-29.tmp"
    else
      warn "$(basename "$conf")：有几个 server 块又没有 /pg/、/hs/ 那一行，不知道加在哪；请手工在对外的 server 块里加一行：$include_line"
      continue
    fi
    cat "$conf.jdy2-29.tmp" > "$conf"; rm -f "$conf.jdy2-29.tmp"
    touched+=("$conf")
    log "   $(basename "$conf")：加了 /m/ 那一行（原文件在 $bak）"
  done
  if ! nginx -t >/dev/null 2>&1; then
    nginx -t 2>&1 | tail -5
    # 校验不过：本次动过的文件原样放回，不 reload
    for conf in "${touched[@]}"; do cat "$bak/$(basename "$conf")" > "$conf"; done
    if (( inc_existed )); then cat "$bak/$(basename "$MH_INC")" > "$MH_INC"
    elif grep -qsF "include $MH_INC;" "$NGX_DIR/jdy2-front.conf" "$NGX_DIR/jdy2-domain.conf"; then
      # include 行原来就在（不是本次加的）：删掉 inc 会让 nginx 整体起不来，留一个空占位（RS H5-P2-6）
      echo "# 占位：29-mobile-h5.sh 写 /m/ 失败后留下（nginx -t 没过），重跑 bash 29-mobile-h5.sh nginx 会覆盖" > "$MH_INC"
    else rm -f "$MH_INC"; fi
    die "nginx 配置校验失败，已还原，未 reload"
  fi
  systemctl reload nginx; sleep 1
fi

# ---- 3. 自检 ------------------------------------------------------------------------------
log "5) 自检"
code_of() { http_code "http://127.0.0.1:$FRONT_PORT$1"; }
idx=$(code_of /m/); cfg=$(code_of /m/static/config/app-config.js); deep=$(code_of /m/pages/home/index)
asset=$(grep -oE '/m/assets/index-[^"]+\.js' "$MH_DIST/index.html" | head -1 || true)
asset_code=$([[ -n "$asset" ]] && code_of "$asset" || echo none)
login_api=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -X POST -H 'accept: application/json' "http://127.0.0.1:$FRONT_PORT/api/v1/auth/login" || true)
echo "   5174：/m/=$idx  app-config.js=$cfg  回落(/m/pages/home/index)=$deep  入口脚本=$asset_code  /api/v1/auth/login(空参数，应 422)=$login_api"
if [[ -n "${PUBLIC_DOMAIN:-}" ]]; then
  dom=$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:443:127.0.0.1" "https://$PUBLIC_DOMAIN/m/" || true)
  echo "   域名：https://$PUBLIC_DOMAIN/m/=$dom"
fi
[[ "$idx" == 200 && "$cfg" == 200 && "$asset_code" == 200 ]] || die "自检没过（见上；nginx /m/ 没加上的话跑 bash $0 nginx）"
log "完成 $(date '+%F %T')：手机浏览器打开 ${PUBLIC_BASE%/}/m/"
echo JDY2_29_DONE
