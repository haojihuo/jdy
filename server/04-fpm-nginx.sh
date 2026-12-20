#!/usr/bin/env bash
# 04：渲染 jdy2-* php-fpm 池 + nginx 站点（含 5174 前端同源反代；jdy2.conf 有 JDY2_DOMAIN 时再加 443 域名入口 jdy2-domain.conf），校验后优雅 reload。幂等。
#     只写 /etc/php-fpm.d/jdy2-*.conf 与 /etc/nginx/conf.d/jdy2-*；现网 jdy-* 一个字节不碰。
#     校验不过时把这两处的 jdy2-* 文件还原成跑之前的样子再退出，不会留下半套坏配置。
#
# 2026-12 审计后的改动（细节见各段注释）：
#   · 上传目录不再执行 PHP、非图片强制下载（jdy2-sec-php.inc，每个 Laravel 站点都 include）；
#   · 公网入口封掉 /wps/ 业务接口、身份桥管理接口、消息中心任务清单等（jdy2-00-security.conf 的 $jdy2_deny）；
#   · 安全响应头、限速、限长连接数、gzip（jdy2-sec-headers.inc / jdy2-sec-front.inc）；
#   · 5174 明文入口：有域名入口时默认只监听本机（JDY2_FRONT_LISTEN）；
#   · AI 工作台的长连接走单独的池 jdy2-gateway-long，普通网关池的终止时间从 30 分钟降下来；
#   · users / company 池加大（lib.sh 的 APPS）；各池带 open_basedir / disable_functions 模板（JDY2_FPM_SANDBOX=on 才启用）。
# 可选测试方式（不碰 /etc）：JDY2_RENDER_ONLY=1 JDY2_NGX_DIR=<临时目录> JDY2_FPM_DIR=<临时目录> bash 04-fpm-nginx.sh
#   只把文件渲染到这两个目录就退出，不校验、不 reload；再用 nginx -t -c <临时主配置> 测语法。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
RENDER_ONLY="${JDY2_RENDER_ONLY:-0}"
if [[ "$RENDER_ONLY" != 1 ]]; then [[ "$(id -u)" == 0 ]] || die "要 root"; fi

# 可选端口覆盖（JDY2_WEBOFFICE_PORT / JDY2_BRIDGE_PORT …）和下面用到的开关都来自 jdy2.conf；没有就用默认
# shellcheck disable=SC1090
[[ -f "$JDY2_CONF" ]] && source "$JDY2_CONF" || true

# jdy2-multihost: 这台机器渲染哪一种（细节在文件后半「多机」一节）：
#   full   单机，或入口和应用在同一台：和原来一样（池 + 各服务站点 + 5174 + 公网域名入口）
#   inner  多机里的应用机 / 任务机：池 + 各服务站点 + 5174（只听本机）+ 域名入口改听内网地址、用内网证书，只给入口机和别的应用机转发用
#   edge   多机里的入口机：没有 PHP，只有公网域名入口，静态文件本机出、其余转给应用机
# 数据库机、卫星机没有 nginx 站点，直接跳过。
MH_MODE=full
if ! is_single_host; then
  if code_host && ! has_role edge; then MH_MODE=inner
  elif has_role edge && ! code_host; then MH_MODE=edge
  elif ! code_host; then log "跳过 $(basename "$0")：这台（$JDY2_ROLES）没有 php-fpm 池和 nginx 站点"; exit 0
  fi
  if [[ "$MH_MODE" == inner ]]; then need_secrets; fi
fi

# >>> JDY2-SEC-SNIPPETS BEGIN ------------------------------------------------------------------------
# nginx 安全片段（2026-12 审计）。这一段在 04-fpm-nginx.sh 和 hotfix-audit-2026-12.sh 里逐字相同：
# 04 重新生成站点时写这几个文件，手工上线脚本（第 3 步）写的也是这几个文件，所以先跑哪个结果都一样。
# 改这一段必须两个文件一起改；验收时用 diff 比对两边的这一段，再比对两边生成的文件。
# 只用 bash 内建和 cat，不依赖 lib.sh（上线脚本要能在脚本没同步的服务器上单独跑）。
#
# 生成 4 个文件（目录 JDY2_NGX_DIR，默认 /etc/nginx/conf.d）：
#   jdy2-00-security.conf  http 级：隐藏版本号、公网禁止访问的路径表（$jdy2_deny）、限速 / 限连接的分区
#   jdy2-sec-headers.inc   安全响应头。每个自己写了 add_header 的 location 都要再 include 一次
#                          （nginx 的规矩：location 里只要有一条 add_header，上一级的就全部不继承）
#   jdy2-sec-front.inc     公网站点（5174、域名 443）server 级：响应头 + 禁止访问 + 限速 + gzip
#   jdy2-sec-php.inc       各 Laravel 站点 server 级：/storage/ 只当静态文件出、index.php 以外的 .php 一律 404
# 可调的项都读 jdy2.conf（见 jdy2.conf.example「nginx 安全」一节），不设就用下面的默认值。
: "${JDY2_NGX_DIR:=/etc/nginx/conf.d}"
JDY2_SEC_FILES=(jdy2-00-security.conf jdy2-sec-headers.inc jdy2-sec-front.inc jdy2-sec-php.inc)

# 允许把本站放进 iframe 的外站（空格分隔的 origin）。
# 身份桥的对接约定里，普惠智巡的控台会把落地页和之后的津点云页面放进它的 iframe，所以装了身份桥时默认放行对方；
# jdy2.conf 写 JDY2_FRAME_ANCESTORS=none 表示谁都不许嵌（只允许同源）。
jdy2_sec_frame_ancestors() {
  local v="${JDY2_FRAME_ANCESTORS:-}" o
  if [[ "$v" == none ]]; then return 0; fi
  if [[ -z "$v" && -f "${JDY2_ROOT:-/opt/jdy2}/bridge-service/artisan" ]]; then
    # 和 bridge-service/config/bridge.php 的 frame_ancestors 默认值保持一致：约定里的两个控台域名 + 对方落地页的 origin
    v="https://snap1.diandianjfb.cn https://snap.jdyclouds.com"
    o="${JDY2_BRIDGE_PEER_LANDING:-}"
    if [[ "$o" =~ ^(https?://[A-Za-z0-9.-]+(:[0-9]+)?)(/|$) ]]; then
      o="${BASH_REMATCH[1]}"
      [[ " $v " == *" $o "* ]] || v="$v $o"
    fi
  fi
  [[ -z "$v" || "$v" =~ ^[A-Za-z0-9:/.*\ -]+$ ]] || { printf '[jdy2] JDY2_FRAME_ANCESTORS 里有不认识的字符：%s\n' "$v" >&2; return 1; }
  printf '%s' "$v"
}

jdy2_sec_render() {
  local d="$JDY2_NGX_DIR" k v fa csp
  local rl="${JDY2_RATE_LIMIT:-on}"
  # 登录这一档的缺省值和网关里的限流（按来源地址每分钟 120 次）对齐：两层口径不一样时实际生效的是更严的那层，
  # 原先这里是 30 次 / 分，同一个出口地址的办公室十几个人早上一起登录，后面的人就被挡了。
  local r_auth="${JDY2_RL_AUTH:-120r/m}" r_sms="${JDY2_RL_SMS:-10r/m}" r_api="${JDY2_RL_API:-100r/s}"
  local hsts="${JDY2_HSTS_MAX_AGE:-15552000}" per_ip="${JDY2_STREAM_PER_IP:-20}"
  # 先全部验一遍再动文件：这些值会原样进 nginx 配置
  for k in r_auth r_sms r_api; do
    v="${!k}"; [[ "$v" =~ ^[0-9]+r/[sm]$ ]] || { printf '[jdy2] 限速写法不对（要像 30r/m、100r/s）：%s\n' "$v" >&2; return 1; }
  done
  [[ "$rl" == on || "$rl" == off ]] || { printf '[jdy2] JDY2_RATE_LIMIT 只能是 on 或 off\n' >&2; return 1; }
  [[ "$hsts" =~ ^[0-9]+$ ]] || { printf '[jdy2] JDY2_HSTS_MAX_AGE 要是秒数\n' >&2; return 1; }
  [[ "$per_ip" =~ ^[0-9]+$ ]] || { printf '[jdy2] JDY2_STREAM_PER_IP 要是整数\n' >&2; return 1; }
  fa=$(jdy2_sec_frame_ancestors) || return 1
  # CSP 先只报告不拦截（浏览器控制台能看到违规项），观察一段时间再决定要不要转成强制。
  # 白名单：微信扫码登录（res.wx.qq.com / open.weixin.qq.com）、高德地图（*.amap.com）、WPS 在线文档的 iframe。
  csp="${JDY2_CSP_REPORT_ONLY:-default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' blob: https://res.wx.qq.com https://*.amap.com; style-src 'self' 'unsafe-inline' https://*.amap.com; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self' ws: wss: https://*.amap.com; frame-src 'self' blob: https://open.weixin.qq.com https://*.wps.cn https://*.wpsgo.com https://*.kdocs.cn; worker-src 'self' blob:; object-src 'none'; base-uri 'self'}"
  [[ "$csp" != *'"'* && "$csp" != *'$'* && "$csp" != *$'\n'* ]] || { printf '[jdy2] JDY2_CSP_REPORT_ONLY 里不能有双引号、$ 或换行\n' >&2; return 1; }

  # ---- 1. http 级 ----
  cat > "$d/jdy2-00-security.conf" <<EOF
# jdy2 安全公共配置（http 级）。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。
server_tokens off;

# 公网入口一律不放行的路径。只在公网站点生效（jdy2-sec-front.inc 里判断），本机直连各服务端口不受影响。
# \$uri 是 nginx 解码、归并 ../ 和重复斜杠之后的路径，用编码绕不过去。
map \$uri \$jdy2_deny {
    default 0;
    # 上传目录里的脚本：第一道，在入口就挡掉（第二道在各 PHP 站点的 jdy2-sec-php.inc）
    "~*^/storage/.*\\.(php[0-9]?|phtml|phar|pht|inc)(/|\$)" 1;
    # 在线文档：/wps/ 不经网关直通 weboffice-service，那边只认请求头里的企业 / 用户编号。
    # 公网只放行 WPS 回调（另有签名校验）、带签名的文件直链、健康检查；业务接口必须走 /api/v1/weboffice/（网关鉴权）。
    "~^/wps/(?!v3/3rd/|files/[^/]+/content\$|health\$)" 1;
    # 身份桥的管理 / 内部接口只给本机调
    "~^/bridge-api/(admin|internal)(/|\$)" 1;
    # 消息中心：任务清单是免登录的；oss.js 里有上游写死的云存储密钥
    "~*^/crontab/.*getcrontablist" 1;
    "~*^/crontab/static/js/oss\\.js" 1;
    "~*^/crontab/(apidoc\\.html|index\\.php)?\$" 1;
    # 消息中心上游自带的「协议网关」两组接口：能按请求内容向任意主机端口发原始数据，口令是上游仓库里提交的默认值，
    # 配置接口不验登录。本平台的前端不用它们，公网一律不放行（14-crontab.sh 另把这个功能本身关掉）。
    "~*^/crontab/.*protocol(api|storage)" 1;
    # 二维码服务的运维端点和说明文档
    "~^/qr/actuator(/|\$)" 1;
    "~*^/qrstudio/.*\\.md\$" 1;
    # S13-1：分号、反斜杠、控制字符。二维码服务（Java）会把分号后面的半截当参数丢掉，它看到的路径和上面这些规则看到的不一样；
    # 本平台的地址里都用不到（上传文件名可能带分号，/storage/ 不拦）。
    "~[\x00-\x1f\x5c\x7f]" 1;
    "~^/(?!storage/).*;" 1;
    # 消息中心的框架会把路径里所有的 /web 删掉再认接口名：x/web 夹在接口名中间就能躲开上面按名字拦的规则
    "~^/crontab/(?!upload/|static/).+/web" 1;
}

# 限速按来源地址分桶。键为空的请求不计数，所以用 map 只挑出要限的路径，站点里一行 limit_req 就够，不用为它们另开 location。
# 注意：前面有 CDN / 入口机而又没配 JDY2_TRUSTED_PROXY 时，所有人的来源地址都是那台机器，限速会变成全站共用一个桶。
# 登录、发短信这两档只数 POST：扫码登录时页面会不停地 GET 状态，不该算进去。
# 分桶用的来源地址（XS / RS P2-1）：IPv4 用整个地址；IPv6 取前 64 位（一个 /64 里能换 2^64 个地址，按整个地址分桶等于不限）。
# \$remote_addr 是压缩写法：前 4 段都写出来的直接取前 4 段；"::" 落在前 4 段里的，取 "::" 前面那截（同一个 /64 只会落到很少几个桶）。
# IPv4 映射地址（::ffff:a.b.c.d）按原样。
map \$remote_addr \$jdy2_rl_ip {
    default \$binary_remote_addr;
    "~*^::ffff:" \$binary_remote_addr;
    "~*^(?<jdy2_v6p>[0-9a-f]+:[0-9a-f]+:[0-9a-f]+:[0-9a-f]+):" "\$jdy2_v6p::/64";
    "~*^(?<jdy2_v6c>(?:[0-9a-f]+(?::[0-9a-f]+){0,2})?)::" "\$jdy2_v6c::/64c";
}
map "\$request_method:\$uri" \$jdy2_rl_auth_key {
    default "";
    "~^POST:/api/v1/auth/(login|companies|prelogin-session|register|reset-password|create-enterprise|wechat/)" \$jdy2_rl_ip;
}
# 短信这一档只数「发码」和「找回密码」（RS P2-10）：一次验证码登录要调 code、companies、login 三个接口，全算进来时
# 同一出口的办公室三个人同时登录就会 429；验码的撞码防护在 users-service（同号 24 小时验错上限、同 IP 每小时验错上限）。
map "\$request_method:\$uri" \$jdy2_rl_sms_key {
    default "";
    "~^POST:/api/v1/auth/sms/(code|send|reset-password)\$" \$jdy2_rl_ip;
}
map \$uri \$jdy2_rl_api_key {
    default "";
    "~^/(api|crontab|wps|bridge-api|qr)/" \$jdy2_rl_ip;
}
# 长连接（AI 工作台的流式输出、站内信 WebSocket）按来源地址限同时在线的条数
map \$uri \$jdy2_lc_stream_key {
    default "";
    "~^/(api/v1/ai-generator/|mqtt\$|crontab-mqtt\$)" \$jdy2_rl_ip;
}
limit_req_zone  \$jdy2_rl_auth_key   zone=jdy2_auth:10m   rate=$r_auth;
limit_req_zone  \$jdy2_rl_sms_key    zone=jdy2_sms:10m    rate=$r_sms;
limit_req_zone  \$jdy2_rl_api_key    zone=jdy2_api:20m    rate=$r_api;
limit_conn_zone \$jdy2_lc_stream_key zone=jdy2_stream:10m;
limit_req_status 429;
limit_conn_status 429;
EOF

  # ---- 2. 安全响应头 ----
  {
    echo "# jdy2 安全响应头。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。"
    echo "# HSTS 只在 HTTPS 下起作用，5174 明文入口带上它浏览器会忽略，所以两个入口共用这一份。"
    echo "add_header Strict-Transport-Security \"max-age=$hsts\" always;"
    echo "add_header X-Content-Type-Options \"nosniff\" always;"
    echo "add_header Referrer-Policy \"strict-origin-when-cross-origin\" always;"
    if [[ -n "$fa" ]]; then
      echo "# 允许嵌入本站的外站来自 jdy2.conf 的 JDY2_FRAME_ANCESTORS（没写而装了身份桥时用对接约定里的默认值）"
      echo "add_header Content-Security-Policy \"frame-ancestors 'self' $fa\" always;"
    else
      echo "add_header X-Frame-Options \"SAMEORIGIN\" always;"
    fi
    echo "add_header Content-Security-Policy-Report-Only \"$csp\" always;"
  } > "$d/jdy2-sec-headers.inc"

  # ---- 3. 公网站点 server 级 ----
  {
    echo "# jdy2 公网站点（5174、域名 443）的 server 级安全配置。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。"
    echo "include $d/jdy2-sec-headers.inc;"
    echo "if (\$jdy2_deny) { return 404; }"
    if [[ "$rl" == on ]]; then
      echo "# 登录 / 注册 / 重置密码 / 建企业、发短信、其余接口：三档限速（速率在 jdy2-00-security.conf）"
      echo "limit_req zone=jdy2_auth burst=60 nodelay;"
      echo "limit_req zone=jdy2_sms burst=5 nodelay;"
      echo "limit_req zone=jdy2_api burst=300 nodelay;"
      echo "limit_conn jdy2_stream $per_ip;"
    else
      echo "# jdy2.conf 写了 JDY2_RATE_LIMIT=off：不限速"
    fi
    echo "# 文本类响应压缩（入口 JS 2.6MB，压完约四分之一）。事件流（text/event-stream）不在列表里，不受影响。"
    echo "gzip on;"
    echo "gzip_min_length 1024;"
    echo "gzip_comp_level 5;"
    echo "gzip_vary on;"
    echo "gzip_proxied any;"
    echo "gzip_types text/plain text/css text/xml application/json application/javascript application/xml image/svg+xml;"
  } > "$d/jdy2-sec-front.inc"

  # ---- 4. Laravel 站点 server 级 ----
  cat > "$d/jdy2-sec-php.inc" <<'EOF'
# jdy2 各 Laravel 站点的 server 级安全配置。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。
# 必须写在站点的 `location ~ \.php$` 之前（正则 location 按出现顺序匹配）。
#
# 上传的文件（public/storage → storage/app/public）只当静态文件出，永远不交给 php-fpm：
# 原先这里没有拦截，上传一个 .php 再访问 /storage/<路径> 就能在服务器上执行。
# ^~ 前缀命中后不再看外面的正则 location，所以 `\.php$` 轮不到它。
location ^~ /storage/ {
    try_files $uri =404;
    # 默认一律按「下载」出，不让浏览器当网页渲染（上传的 .html / .svg 会在主站同源里执行脚本）
    types { }
    default_type application/octet-stream;
    add_header X-Content-Type-Options nosniff always;
    add_header Content-Disposition attachment always;
    # 合同附件、付款凭证不能用永久地址公开访问（上游 docker 配置里有这条，这边的模板原先漏了）
    location ~ "^/storage/[0-9]+/company-contract(-voucher)?/" { return 403; }
    # 位图、PDF、音视频按原类型出，页面里才能直接显示 / 预览 / 播放（这几类浏览器不会当脚本执行；svg 不在内，它能带脚本）
    location ~* \.(gif|jpe?g|png|bmp|webp|pdf|mp4|webm|mp3|m4a|wav|ogg)$ {
        types { image/gif gif; image/jpeg jpg jpeg; image/png png; image/bmp bmp; image/webp webp; application/pdf pdf;
                video/mp4 mp4; video/webm webm; audio/mpeg mp3; audio/mp4 m4a; audio/wav wav; audio/ogg ogg; }
        add_header X-Content-Type-Options nosniff always;
    }
}
# Laravel 只有 public/index.php 一个入口，别的 .php 一律不执行
location ~ ^/(?!index\.php$).*\.php(/|$) { return 404; }
EOF
}
# <<< JDY2-SEC-SNIPPETS END --------------------------------------------------------------------------

NGX_DIR="$JDY2_NGX_DIR"
FPM_DIR="${JDY2_FPM_DIR:-/etc/php-fpm.d}"
# 渲染到哪就校验哪：正式跑只能是这两个目录（guard_path 把关），测试渲染只能进 /tmp/jdy2-*
out_guard() {
  if [[ "$RENDER_ONLY" == 1 ]]; then
    case "$1" in /tmp/jdy2-*) ;; *) die "JDY2_RENDER_ONLY=1 时只能渲染到 /tmp/jdy2-* 下：$1" ;; esac
  else
    guard_path "$1"
  fi
}
MAX_BODY="${JDY2_MAX_BODY:-50m}"
[[ "$MAX_BODY" =~ ^[0-9]+[mMkK]$ ]] || die "JDY2_MAX_BODY 写法不对（要像 50m）：$MAX_BODY"
# 大文件上传：只有 POST /api/v1/oss/files 这一条路径放宽到 JDY2_UPLOAD_MAX_MB（默认 1024，再加 16MB 给表单头），别的接口仍是 MAX_BODY。
# 网关和 oss-service 的 .env 可以写同名项改小；企业套餐各自的上限由 oss-service 判。
UPLOAD_MAX_MB="${JDY2_UPLOAD_MAX_MB:-1024}"
[[ "$UPLOAD_MAX_MB" =~ ^[0-9]+$ ]] && (( UPLOAD_MAX_MB >= 50 )) || die "JDY2_UPLOAD_MAX_MB 要是不小于 50 的整数（MB）：$UPLOAD_MAX_MB"
UPLOAD_BODY=$(( UPLOAD_MAX_MB + 16 ))
# 长连接专用的网关站点：和 8081 是同一份网关代码，只是换一个 php-fpm 池
GW_LONG_PORT="${JDY2_GW_LONG_PORT:-8082}"
GW_TERMINATE="${JDY2_GW_TERMINATE:-600}"
[[ "$GW_LONG_PORT" =~ ^[0-9]+$ && "$GW_TERMINATE" =~ ^[0-9]+$ ]] || die "JDY2_GW_LONG_PORT / JDY2_GW_TERMINATE 要是整数"

# 各池的终止时间（秒）。原先网关池为了撑住 AI 的长连接整个设成 1800 秒，结果任何卡住的普通请求也能占一个进程 30 分钟。
#   gateway       默认 600：写死系统的计划书回填经网关要 2~5 分钟（10-hardsys.sh 的 nginx 片段给了 600 秒），不能再低
#   gateway-long  1800：只接 /api/v1/ai-generator/（生成流水线最长约 26 分钟）
#   users/company 120：全站鉴权都压在这两个池上，不该有长请求；建企业（建租户库 + 迁移）最长约 90 秒
pool_terminate() {
  case "$1" in
    gateway)       echo "$GW_TERMINATE" ;;
    gateway-long)  echo 1800 ;;
    users|company) echo 120 ;;
    *)             echo 300 ;;
  esac
}

write_pool() {   # <池名（不带 jdy2- 前缀）> <应用目录> <max_children> <memory>
  local name="$1" root="$2" maxc="$3" mem="$4"
  local start=$(( maxc / 4 )); (( start < 2 )) && start=2
  local minsp=$(( maxc / 8 )); (( minsp < 1 )) && minsp=1
  local maxsp=$(( maxc / 2 )); (( maxsp < start )) && maxsp=$start
  local f="$FPM_DIR/jdy2-$name.conf"; out_guard "$f"
  local term; term="$(pool_terminate "$name")s"
  # 所有 PHP 服务都以同一个系统用户跑，一个服务被攻破就能读别的服务的密钥、执行系统命令。
  # 拆用户这一轮不做，先给出两条限制的模板：jdy2.conf 写 JDY2_FPM_SANDBOX=on 才启用（默认是注释掉的）。
  # 启用前要在测试环境走一遍上传、打印、导出：open_basedir 之外的路径、被禁的函数一用就报错。
  local sb=";"; [[ "${JDY2_FPM_SANDBOX:-off}" == on ]] && sb=""
  cat > "$f" <<EOF
; php-fpm 池：jdy2-$name  （第二套实例 5174，$root）
; 由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改。
[jdy2-$name]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$name.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
listen.backlog = 512
pm = dynamic
pm.max_children = $maxc
pm.start_servers = $start
pm.min_spare_servers = $minsp
pm.max_spare_servers = $maxsp
pm.max_requests = 500
request_terminate_timeout = $term
request_slowlog_timeout = 30s
slowlog = /var/log/php-fpm/jdy2-$name-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$name-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = $mem
php_admin_value[max_execution_time] = 0
php_admin_value[upload_max_filesize] = ${MAX_BODY^^}
php_admin_value[post_max_size] = ${MAX_BODY^^}
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
; 隔离模板（JDY2_FPM_SANDBOX=on 时去掉分号）。上游各服务互相引用 $JDY2_BE/packages，所以范围只能收到整个上游目录
${sb}php_admin_value[open_basedir] = $JDY2_BE/:$JDY2_ROOT/run/ops/:/tmp/:/usr/share/php/:/usr/share/zoneinfo/:/etc/ssl/:/etc/pki/
${sb}php_admin_value[disable_functions] = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec
EOF
  echo "   $f"
}
render_pool() {   # name port path dbsfx maxc mem
  write_pool "$1" "$JDY2_BE/$3" "$5" "$6"
}

# 大文件（≥ 50MB）的连接数：每个来源地址 3 条，每台机器的网关、oss-service 各 4 条，超了回 429
# （一次上传会依次经过前站、网关、oss-service，三层不能共用一个计数）。大文件在每一层都要先落临时文件，不限会写满系统盘。
render_upload() {
  local f="$NGX_DIR/jdy2-00-upload.conf"; out_guard "$f"
  cat > "$f" <<'EOF'
# jdy2 大文件上传（/api/v1/oss/files）用的变量和连接数分区。由 04-fpm-nginx.sh 生成，别手改。
map $content_length $jdy2_big_all {
    default "";
    "~^[5-9][0-9]{7}$" 1;
    "~^[0-9]{9,}$" 1;
}
map $jdy2_big_all $jdy2_big_ip {
    default "";
    1 $binary_remote_addr;
}
# 没带登录凭证的大文件不收，免得白写一份临时文件
map "$jdy2_big_all:$http_authorization" $jdy2_big_anon {
    default 0;
    "1:" 1;
}
limit_conn_zone $jdy2_big_all zone=jdy2_big_gateway:1m;
limit_conn_zone $jdy2_big_all zone=jdy2_big_oss:1m;
limit_conn_zone $jdy2_big_ip  zone=jdy2_big_ip:5m;
EOF
  echo "   $f"
}

write_site() {   # <站点名> <端口> <应用目录> <池名>
  local name="$1" port="$2" root="$3" pool="$4"
  local rt; rt="$(pool_terminate "$pool")s"
  local f="$NGX_DIR/jdy2-$name.conf"; out_guard "$f"
  # 上传目录：一般站点只当静态文件出；oss 站点先交给程序核对签名、到期、回收站，再由 nginx 发文件（product/fix-handoff/XD-附件.md）
  local sec="    # /storage/ 只出静态文件、index.php 以外的 .php 一律 404（上传的文件不能被执行）。必须在下面的 PHP 入口之前。
    include $NGX_DIR/jdy2-sec-php.inc;"
  if [[ "$name" == oss ]]; then
    sec="    # /storage/ 一律进 index.php（Jdy2StorageController），文件内容走下面两个 internal 目录：只有程序放行以后 nginx 才发，
    # 浏览器直接访问 /_jdy2_files/ 是 404。这里只按文件内容发，不交给 php-fpm 执行。类型和下载方式由程序的响应头决定
    location ^~ /storage/ {
        include fastcgi_params;
        fastcgi_param SCRIPT_NAME     /index.php;
        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_param JDY2_ACCEL      1;
        fastcgi_pass jdy2_${name//-/_}_fpm;
        fastcgi_connect_timeout 10s;
        fastcgi_read_timeout    60s;
        fastcgi_hide_header X-Powered-By;
    }
    location ^~ /_jdy2_files/public/ { internal; alias $root/storage/app/public/; add_header X-Content-Type-Options nosniff always; }
    location ^~ /_jdy2_files/local/  { internal; alias $root/storage/app/; add_header X-Content-Type-Options nosniff always; }
    # Laravel 只有 public/index.php 一个入口，别的 .php 一律不执行
    location ~ ^/(?!index\.php\$).*\.php(/|\$) { return 404; }"
  fi
  # 只有网关和 oss-service 收大文件
  local up=""
  if [[ "$name" == gateway || "$name" == oss ]]; then
    up="
    # 大文件上传：直接进 index.php（走上面的 try_files 会落回 server 级的 $MAX_BODY）
    location = /api/v1/oss/files {
        client_max_body_size ${UPLOAD_BODY}m;
        limit_conn jdy2_big_$name 4;
        include fastcgi_params;
        fastcgi_param SCRIPT_NAME     /index.php;
        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_param PHP_ADMIN_VALUE \"upload_max_filesize=${UPLOAD_BODY}M
post_max_size=${UPLOAD_BODY}M\";
        fastcgi_pass jdy2_${name//-/_}_fpm;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    $rt;
        fastcgi_read_timeout    $rt;
        fastcgi_request_buffering on;
        fastcgi_hide_header X-Powered-By;
    }"
  fi
  cat > "$f" <<EOF
# nginx 站点：jdy2-$name → php-fpm 池 jdy2-$pool（第二套实例，仅本机可达）
# 由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改。
upstream jdy2_${name//-/_}_fpm {
    # 不留长连接（2026-12-05）：长连接是每个 nginx 工作进程各留各的，一条空着的长连接占住一个 php-fpm 进程，
    # 池子小（8 个）时别的工作进程进来的请求要等它 60 秒超时。所以这里没有 keepalive，下面也没有 fastcgi_keep_conn。
    server unix:/run/php-fpm/jdy2-$pool.sock;
}
server {
$(jdy2_listen "$port")
    server_name _;
    root $root/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$name.access.log jdy2_main;
    error_log  /var/log/nginx/jdy2-$name.error.log warn;
    client_max_body_size $MAX_BODY;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${name//-/_}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${name//-/_}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
$sec
    # Laravel 只有这一个入口；写成精确匹配，别的路径即使以 .php 结尾也到不了 php-fpm
    location = /index.php {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${name//-/_}_fpm;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    $rt;
        fastcgi_read_timeout    $rt;
        fastcgi_buffering off;
        # 请求体必须缓冲（nginx 默认）：关掉后 Transfer-Encoding: chunked 的 POST（Java HttpURLConnection，如 qrstudio 调
        # /external-auth/context）到 php-fpm 时没有 CONTENT_LENGTH，php://input 为空 → Laravel 校验 422。响应仍不缓冲（SSE）。
        fastcgi_request_buffering on;
        fastcgi_hide_header X-Powered-By;
    }$up
    location ~ /\.(?!well-known) { deny all; }
}
EOF
  echo "   $f"
}
render_site() {   # name port path ...
  write_site "$1" "$2" "$JDY2_BE/$3" "$1"
}

# 转给后端之前，把只有网关和内部服务才该写的请求头清掉（S19 M3）：浏览器自己带上来的一律不算数。
# 后端本来就不信它们（网关按登录凭证重写身份头、内部接口核对口令），这里是前面再加一道。
# **不能清**的（浏览器和小程序正常要带）：Authorization、Idempotency-Key、X-System-Id、X-Device-Id、X-Ops-Verify-Token（二次验证）、
#   X-Delegate-Batch-Id、X-Request-Id、X-WebOffice-Token、X-Jdy2-Cube-*（AI 搭建凭证）、X-XSRF-TOKEN、X-Cron-Secret（数据工厂回调，有自己的核对）。
# 名字带下划线的写法（X_Company_Id）nginx 默认就丢弃，不用另外列。
JDY2_STRIP_HEADERS=(
  # 身份
  X-Company-Id X-User-Id X-Real-User-Id X-User-Name X-Operator-Id X-Operator-Name X-Operator-Email X-Company-Role
  X-User-Is-Admin X-User-Is-Super-Admin X-Platform-Admin X-Platform-Company X-Service-Name
  X-Form-Is-Super-Admin X-Form-Access-Enforce X-Form-Can-Read X-Form-Can-Create X-Form-Can-Mutate X-Form-Data-Scope X-Form-Created-By-In
  X-Delegate-Id X-Delegate-Mode X-Delegate-Payer-Company-Id X-Ops-Verified X-Ops-Staff-Id X-Ops-Scope X-Ops-2fa-User X-Ops-2fa-At
  X-Site-Delegate-Grant X-Site-Delegate-Role X-Site-Delegate-Partner-Company X-Site-Delegate-Ts X-Site-Delegate-Sig
  # 内部口令
  X-Internal-Service-Token X-Gateway-Internal-Token X-Internal-Token X-Ai-Internal-Token X-Page-Gateway-Token X-Site-Gateway-Token X-Site-Internal-Token
  X-Docgen-Gateway-Token X-Docgen-Internal-Token X-Billing-Gateway-Token X-Billing-Internal-Token X-Market-Gateway-Token X-Market-Internal-Token
  X-Partner-Gateway-Token X-Partner-Internal-Token X-Installer-Internal-Token X-Installer-Undo-Token X-Custops-Gateway-Token X-Custops-Ops-Token
  X-Ops-Gateway-Token X-Ops-Internal-Token X-Log-Gateway-Token X-Log-Internal-Token X-Customer-Stats-Token X-Oss-Raw-Token X-Notify-Token X-Jdy2-Notify-Token
)
render_strip() {
  local f="$NGX_DIR/jdy2-strip-headers.inc" h; out_guard "$f"
  {
    echo "# jdy2：转给后端之前清掉外面带进来的身份头和内部口令头。由 04-fpm-nginx.sh 生成，别手改。只能放在写了 proxy_set_header 的 location 里。"
    echo "proxy_headers_hash_max_size 2048;"
    echo "proxy_headers_hash_bucket_size 128;"
    for h in "${JDY2_STRIP_HEADERS[@]}"; do printf 'proxy_set_header %s "";\n' "$h"; done
  } > "$f"
  echo "   $f"
}

# 5174 入口与域名 HTTPS 入口共用同一组 location（只有 Host 头写法不同：5174 带端口，域名不带）
front_locations() {   # <host_expr> <inc>
  local H="$1" inc="$2"
  local STRIP="include $NGX_DIR/jdy2-strip-headers.inc;"   # 清掉外面带进来的身份头和内部口令头，见 render_strip
  local HDR="include $NGX_DIR/jdy2-sec-headers.inc;"   # 自己写了 add_header 的 location 都要带上它，见该文件头部说明
  # 自定义页面 /pg/ 入口由 22-page-service.sh 写进 jdy2-page-front.inc；装过就保留这一行（原先重跑 04 会把它冲掉，页面全部打不开）
  local PG_INC=""
  [[ -f "$NGX_DIR/jdy2-page-front.inc" ]] && PG_INC="    include $NGX_DIR/jdy2-page-front.inc;"
  # 手机版 H5 /m/ 入口由 29-mobile-h5.sh 写进 jdy2-mobile-front.inc；装过就保留这一行（否则重跑 04 / 13 后 /m/ 404），放在 /pg/ 前面
  local MH_INC=""
  [[ -f "$NGX_DIR/jdy2-mobile-front.inc" ]] && MH_INC="    include $NGX_DIR/jdy2-mobile-front.inc;"
  # jdy2-promo: RP —— 服务商推广的公开入口（/r/<邀请码>、/api/v1/partner-public/{referral,promo}/、底片上传）由 30-partner-promo.sh
  # 写进 jdy2-promo-front.inc；装过就保留这一行（否则重跑 04 / 13 后扫码 404、帧印回调进不来），放在 /m/ 前面
  local PROMO_INC=""
  [[ -f "$NGX_DIR/jdy2-promo-front.inc" ]] && PROMO_INC="    include $NGX_DIR/jdy2-promo-front.inc;"
  # jdy2-market: FD —— 应用市场公网屏蔽（/qr/internal/、/crontab/web/jdy2_market 一律 404）由 27-market-installer.sh 写进
  # jdy2-market-front.inc；装过就保留这一行（否则重跑 04 / 13 后屏蔽丢失，要再跑 27），位置同 27：写死系统 include 前
  local MK_INC=""
  [[ -f "$NGX_DIR/jdy2-market-front.inc" ]] && MK_INC="    include $NGX_DIR/jdy2-market-front.inc;"
  # jdy2-promo: J1 —— 帧印 /zhenyin/ 入口由 35-jianji.sh 写进 jdy2-zhenyin-front.inc；装过就保留这一行（否则重跑 04 / 13 后编辑器和出片 API 404）
  local ZY_INC=""
  [[ -f "$NGX_DIR/jdy2-zhenyin-front.inc" ]] && ZY_INC="    include $NGX_DIR/jdy2-zhenyin-front.inc;"
  # jdy2-site: FD7 —— 企业官网 /site/ /site-api/ /site-preview/ /site-media/ 入口由 40-site-service.sh 写进 jdy2-site-front.inc；
  # 装过就保留这一行（否则重跑 04 / 13 后官网全部 404），位置同 40：帧印 include 前
  local SITE_INC=""
  [[ -f "$NGX_DIR/jdy2-site-front.inc" ]] && SITE_INC="    include $NGX_DIR/jdy2-site-front.inc;"$'\n'   # 自带换行：没装时输出与原来逐字节相同
  cat <<EOF
    location / {
        try_files \$uri \$uri/ /index.html;
    }
    # 首页不缓存：发版后旧的 index.html 会引用已经删掉的分块，表现为白屏
    location = /index.html {
        add_header Cache-Control "no-cache";
        $HDR
    }
    # 构建产物的文件名带内容哈希，内容变了名字就变，可以放心长缓存
    location /assets/ {
        access_log off;
        expires 1y;
        add_header Cache-Control "public, immutable";
        $HDR
    }
    # 大文件上传：只有这一条路径放宽请求体上限
    location = /api/v1/oss/files {
        if (\$jdy2_big_anon) { return 401; }
        client_max_body_size ${UPLOAD_BODY}m;
        limit_conn jdy2_big_ip 3;
        proxy_pass http://$(svc_host gateway):$GW_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header Connection "";
        $STRIP
        proxy_read_timeout 660s;
        proxy_send_timeout 660s;
        proxy_buffering off;
        proxy_request_buffering off;
    }
    # AI 工作台：SSE 长连接（生成流水线最长 ~26 分钟），单独放宽读超时，并且走长连接专用的网关池（127.0.0.1:$GW_LONG_PORT），
    # 不和普通接口抢同一个池：原先一个用户开三十几条流就能把网关池占满，全站 502。每个来源地址同时几条在 jdy2-sec-front.inc 里限。
    location ^~ /api/v1/ai-generator/ {
        proxy_pass http://$(svc_host gateway):$GW_LONG_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header Connection "";
        $STRIP
        proxy_read_timeout 1800s;
        proxy_send_timeout 1800s;
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_cache off;
    }
    # WPS WebOffice 集群回调 + 签名直链：/wps/ 直通 weboffice-service（去掉 /wps 前缀），不经网关。
    # 控制台「回调地址」填 <公网地址>/wps。公网只放行回调、签名直链和健康检查，其余路径在 server 级就 404 了
    # （jdy2-00-security.conf 的 \$jdy2_deny）：weboffice 的业务接口只认请求头里的企业 / 用户编号，不能让浏览器直接够到。
    location ^~ /wps/ {
        proxy_pass http://$(svc_host weboffice):${JDY2_WEBOFFICE_PORT:-9214}/;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Prefix /wps;
        # 网关身份头只能由网关带；从公网进来的一律清掉
        proxy_set_header X-Company-Id "";
        proxy_set_header X-User-Id "";
        proxy_set_header X-Gateway-Internal-Token "";
        proxy_set_header Connection "";
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
        proxy_buffering off;
        proxy_request_buffering off;
    }
    # 身份桥（普惠智巡 ↔ 津点云，bridge-service）：/bridge-api/ 去前缀直通 127.0.0.1:${JDY2_BRIDGE_PORT:-9216}，不经网关。
    # 同源挂在 5174 下，落地页才能写 vueweb 的 localStorage；HMAC canonical 用公网路径（X-Forwarded-Prefix）。见 12-bridge-service.sh
    # /bridge-api/admin、/bridge-api/internal 在 server 级已经 404（\$jdy2_deny）。
    location ^~ /bridge-api/ {
        # 这里不带公共安全头：身份桥自己按路由决定能不能被对方的 iframe 嵌入（落地页可以，其余只许同源），
        # 也自己发 no-referrer / nosniff；公共头里的 X-Frame-Options 会把落地页的嵌入挡掉。只补一条 HSTS，
        # 同时靠这条 add_header 让本 location 不继承 server 级的那一组。
        add_header Strict-Transport-Security "max-age=${JDY2_HSTS_MAX_AGE:-15552000}" always;
        proxy_pass http://$(svc_host bridge):${JDY2_BRIDGE_PORT:-9216}/;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header X-Forwarded-Prefix /bridge-api;
        proxy_set_header Connection "";
        proxy_read_timeout 120s;
        proxy_send_timeout 120s;
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_hide_header X-Powered-By;
    }
    # 问卷填写 H5（survey-service/h5 构建产物）：短链 <公网地址>/s/<code> 与编辑器预览 /s/preview。
    # 静态 SPA，history 路由回落到 /s/index.html；接口仍走同源 /api → 网关。见 11-survey-service.sh
    location ^~ /s/ {
        alias $JDY2_ROOT/survey-service/h5/dist/;
        index index.html;
        try_files \$uri \$uri/ /s/index.html;
    }
    # 消息中心 / 定时任务（Gitee crontab，PHP）：/crontab/ 去前缀直通 127.0.0.1:${JDY2_CRONTAB_PORT:-9217}。
    # PC（VITE_CRONTAB_API_BASE_URL）/ 小程序（CRONTAB_API_BASE_URL）调 <公网>/crontab/web/Api.xxx。见 14-crontab.sh
    # 免登录的任务清单（getcrontablist、根路径的清单页）、接口文档、带云存储密钥的 static/js/oss.js 在 server 级已经 404（\$jdy2_deny）。
    location ^~ /crontab/ {
        proxy_pass http://$(svc_host crontab):${JDY2_CRONTAB_PORT:-9217}/;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header X-Forwarded-Prefix /crontab;
        proxy_set_header Connection "";
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_hide_header X-Powered-By;
    }
    # 站内信 MQTT over WebSocket（jdy2-mosquitto 127.0.0.1:${JDY2_MQTT_WS_PORT:-9220}）：PC 用 VITE_MQTT_URL=wss://<域名>/mqtt 订阅 admin/push/<uid>
    # 路径用 /mqtt 与现网 crontab.jdyclouds.com 一致——百度云加速的「动态加速」按域名 + URI 放行 WebSocket，用户按现网配置填的是 /mqtt；
    # /crontab-mqtt 保留为别名（直连 5174 端口时两者都通）。
    location = /mqtt { rewrite ^ /crontab-mqtt last; }
    location = /crontab-mqtt {
        access_log /var/log/nginx/jdy2-ws.log jdy2_ws;
        proxy_pass http://$(svc_host mqtt):${JDY2_MQTT_WS_PORT:-9220}/;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$jdy2_connection_upgrade;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
        proxy_buffering off;
    }
    # 二维码服务（Gitee qrstudio，Spring Boot 127.0.0.1:${JDY2_QRSTUDIO_PORT:-9218}）：/qr/ 去前缀反代后端（含公开短链 /qr/q/<code> 与 /qr/api/v1/**），
    # /qrstudio/ 静态托管 iframe 前端（frontend/），PC「二维码管理」用 VITE_QRSTUDIO_IFRAME_URL 嵌入。见 16-qrstudio.sh
    # /qr/actuator（运维端点）和 /qrstudio/ 下的 .md 说明文档在 server 级已经 404（\$jdy2_deny）；健康检查请直接问本机端口。
    location ^~ /qr/ {
        proxy_pass http://$(svc_host qrstudio):${JDY2_QRSTUDIO_PORT:-9218}/;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header X-Forwarded-Prefix /qr;
        proxy_set_header Connection "";
        proxy_read_timeout 120s;
        proxy_send_timeout 120s;
        proxy_buffering off;
        proxy_request_buffering off;
    }
    location ^~ /qrstudio/ {
        alias $JDY2_ROOT/qrstudio/frontend/;
        index index.html;
        try_files \$uri \$uri/ =404;
        location ~* \.(js|css|svg|png|woff2?)\$ { expires 1h; }
    }
    # 上传文件直出：oss-service（127.0.0.1:9209，local 盘 public/storage → storage/app/public）的 access_url 形如 <公网>/storage/<key>。
    # 先问 oss-service，404 再回落网关（网关自己 storage:link 下的旧文件 / 其它服务）。见 17-oss-service.sh
    # oss 站点核对签名后再发文件（附件地址带 ?jt=，几小时过期），缓存时间由它的响应头定：这里不能再写 expires / public，
    # 否则 CDN 和公用电脑会把别人的附件留 7 天。网关站点只当静态文件出（jdy2-sec-php.inc）。两边都不执行 PHP，合同目录 403。
    location ^~ /storage/ {
        proxy_pass http://$(svc_host oss):9209;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Connection "";
        $STRIP
        proxy_intercept_errors on;
        error_page 404 502 = @jdy2_gw_storage;
        # 后面的站点已经带了 nosniff，这里的公共头里还有一条，去掉后面那条免得重复
        proxy_hide_header X-Content-Type-Options;
        $HDR
    }
    location @jdy2_gw_storage {
        proxy_pass http://$(svc_host gateway):$GW_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header Connection "";
        $STRIP
    }
    location ~ ^/(api|storage|up|health|sanctum|broadcasting)(/|\$) {
        proxy_pass http://$(svc_host gateway):$GW_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header Connection "";
        $STRIP
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
        proxy_buffering off;
        proxy_request_buffering off;
    }
    # 微信公众平台域名校验文件：微信只认根路径 /MP_verify_xxx.txt；业务实际在
    # 网关 /api/v1/weixin/domain-verify/file/{filename}（company-service）。CDN 建议对该路径关闭缓存。
    location ~ ^/MP_verify_[A-Za-z0-9]+\.txt\$ {
        proxy_pass http://$(svc_host gateway):$GW_PORT/api/v1/weixin/domain-verify/file\$request_uri;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header Connection "";
        $STRIP
        proxy_buffering off;
        add_header Cache-Control "no-store";
        $HDR
    }
$SITE_INC$ZY_INC
$PROMO_INC
$MH_INC
$PG_INC
$MK_INC
    # 写死系统（hardsys）：/hs/{slug}/** 入口，见 10-hardsys.sh
    include $inc;
EOF
}

# http 级 map（WebSocket 升级头），单独一个文件，front / domain 两个 server 共用；conf.d/*.conf 都在同一 http 块里
render_maps() {
  # 文件名带 00 让它在所有 jdy2-*.conf 之前加载（conf.d 按字母序 include；map 变量是惰性解析无所谓，log_format 必须先定义）
  local f="$NGX_DIR/jdy2-00-maps.conf"; out_guard "$f"
  rm -f "$NGX_DIR/jdy2-maps.conf"
  cat > "$f" <<'EOF'
# jdy2 公共 map / log_format（由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改；文件名 00 保证最先加载）
map $http_upgrade $jdy2_connection_upgrade {
    default upgrade;
    ''      close;
}
# WebSocket 入口专用日志（排查 CDN 有没有把 Upgrade / Connection 头带到源站）
log_format jdy2_ws '$time_local $remote_addr "$request" $status proto=$server_protocol upgrade="$http_upgrade" connection="$http_connection" ws-proto="$http_sec_websocket_protocol" via="$http_via" xff="$http_x_forwarded_for"';
# 通用访问日志（平台后台 W1 / A3 LG0）：ISO 时间、耗时（rt 总耗时 / urt 上游耗时，秒）、
# rid = 网关签发的 X-Request-Id（Jdy2AuditTap 写在响应头里，和日志中心的审计、登录日志对得上）、nrid = nginx 自己的请求号
log_format jdy2_main '$time_iso8601 $remote_addr "$request" $status $body_bytes_sent "$http_referer" "$http_user_agent" xff="$http_x_forwarded_for" rt=$request_time urt=$upstream_response_time rid=$upstream_http_x_request_id nrid=$request_id';
EOF
  echo "   $f"
}

# 前面还有一层反向代理（三台机器的部署里，公网入口机把请求转给本机）时，nginx 看到的来源地址是那台入口机，
# 按地址限流（本文件的限速、问卷公开填写、身份桥登录）和日志里的 IP 就都成了同一个。jdy2.conf 写 JDY2_TRUSTED_PROXY=<入口机内网 IP>
# （多个用逗号隔开，可以写网段）以后，这里生成一个 http 级的 realip 配置：只信这些地址带来的 X-Forwarded-For。
# 没写就不生成（老机器前面是 CDN，没配过，保持原样）。注意它对这台 nginx 上所有站点都生效。
render_realip() {
  local f="$NGX_DIR/jdy2-00-realip.conf"; out_guard "$f"
  if [[ -z "${JDY2_TRUSTED_PROXY:-}" ]]; then
    if [[ -f "$f" ]]; then rm -f "$f"; echo "   已删除 $f（jdy2.conf 没有 JDY2_TRUSTED_PROXY）"; fi
    return 0
  fi
  local ip
  for ip in ${JDY2_TRUSTED_PROXY//,/ }; do   # 先全部验一遍再动文件
    [[ "$ip" =~ ^[0-9a-fA-F.:]+(/[0-9]+)?$ ]] || die "JDY2_TRUSTED_PROXY 里的 $ip 不是 IP 或网段"
  done
  {
    echo "# 真实来源地址：只信入口机带来的 X-Forwarded-For。由 /opt/jdy2/bin/04-fpm-nginx.sh 按 jdy2.conf 的 JDY2_TRUSTED_PROXY 生成，别手改。"
    for ip in ${JDY2_TRUSTED_PROXY//,/ }; do echo "set_real_ip_from $ip;"; done
    echo "real_ip_header X-Forwarded-For;"
    echo "real_ip_recursive on;"
  } > "$f"
  echo "   $f"
}

hs_inc() {
  # 写死系统 /hs/ 入口由 10-hardsys.sh 写进 jdy2-hs-front.inc（.inc 不会被 conf.d/*.conf 自动加载，只在这里 include）；
  # 还没跑 10 时先放一个空占位，免得 include 找不到文件
  local inc="$NGX_DIR/jdy2-hs-front.inc"; out_guard "$inc"
  [[ -f "$inc" ]] || printf '# 占位：写死系统 /hs/ 入口由 /opt/jdy2/bin/10-hardsys.sh 生成\n' > "$inc"
  echo "$inc"
}

# 5174 是明文 HTTP。有了域名（HTTPS）入口以后它只剩本机健康检查在用，却把登录口令、token 明文暴露在公网上，
# 所以默认：配了域名 → 只监听本机；没配域名（它就是唯一入口）→ 照旧对外。jdy2.conf 的 JDY2_FRONT_LISTEN 可以强制：
#   public   对外监听（0.0.0.0 和 [::]）      local   只监听 127.0.0.1      其它值   当作要监听的那一个 IP
front_listen_lines() {
  local mode="${JDY2_FRONT_LISTEN:-}"
  # jdy2-multihost: 多机里不是入口机的机器（应用机、任务机）：入口机走的是内网 HTTPS 那个站点（render_domain 的 inner 版），
  # 这个明文站点只剩本机自检在用，默认只听本机，不许对外
  if ! is_single_host && ! has_role edge; then
    [[ "$mode" != public ]] || die "这台机器不是入口机（JDY2_ROLES=$JDY2_ROLES）：JDY2_FRONT_LISTEN 不能是 public，去掉它或写内网地址"
    [[ -n "$mode" ]] || mode=local
  fi
  if [[ -z "$mode" ]]; then
    if [[ -n "${JDY2_DOMAIN:-}" && -n "${JDY2_SSL_CERT:-}" && -n "${JDY2_SSL_KEY:-}" ]]; then mode=local; else mode=public; fi
  fi
  case "$mode" in
    public) printf '    listen %s default_server;\n    listen [::]:%s default_server;\n' "$FRONT_PORT" "$FRONT_PORT" ;;
    local)  printf '    listen 127.0.0.1:%s default_server;\n' "$FRONT_PORT" ;;
    *)      [[ "$mode" =~ ^[0-9.]+$ ]] || die "JDY2_FRONT_LISTEN 只能是 public、local 或一个 IPv4 地址（现在是 $mode）"
            # 本机健康检查都走 127.0.0.1，所以指定了别的地址时本机这一条也要留着
            printf '    listen 127.0.0.1:%s default_server;\n' "$FRONT_PORT"
            [[ "$mode" == 127.0.0.1 ]] || printf '    listen %s:%s;\n' "$mode" "$FRONT_PORT" ;;
  esac
}

render_front() {
  local f="$NGX_DIR/jdy2-front.conf"; out_guard "$f"
  local inc; inc=$(hs_inc)
  local listen; listen=$(front_listen_lines) || exit 1
  {
    cat <<EOF
# 第二套实例前端（Gitee 上游 vueweb master）：$FRONT_PORT 入口；/api /storage /up /health 同源反代到网关 127.0.0.1:$GW_PORT
# 由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改。
server {
$listen
    server_name _;
    root $JDY2_FE/dist;
    index index.html;
    access_log /var/log/nginx/jdy2-front.access.log jdy2_main;
    error_log  /var/log/nginx/jdy2-front.error.log warn;
    client_max_body_size $MAX_BODY;
    # 安全响应头、公网禁止访问的路径、限速、gzip
    include $NGX_DIR/jdy2-sec-front.inc;

EOF
    front_locations '$host:$server_port' "$inc"
    echo "}"
  } > "$f"
  echo "   $f"
}

# 域名 HTTPS 入口（13-domain.sh 写 jdy2.conf：JDY2_DOMAIN / JDY2_SSL_CERT / JDY2_SSL_KEY）：443 ssl 同一组 location，80 只做 301。
# 只新增 server 块（按 server_name 命中），不改 nginx.conf 默认 80 站点，也不碰任何 jdy-*。
render_domain() {
  local f="$NGX_DIR/jdy2-domain.conf"; out_guard "$f"
  if [[ "$MH_MODE" == inner ]]; then render_domain_inner "$f"; return 0; fi
  if [[ -z "${JDY2_DOMAIN:-}" || -z "${JDY2_SSL_CERT:-}" || -z "${JDY2_SSL_KEY:-}" ]]; then
    if [[ -f "$f" ]]; then
      # 这台机器上已经有域名入口，而 jdy2.conf 里没有域名配置：十有八九是 jdy2.conf 没补齐（开发服务器就出过这种状态），
      # 照原先的写法会把 HTTPS 入口直接删掉。现在停下来让人确认；确实要撤掉域名入口时加 JDY2_ALLOW_DROP_DOMAIN=1。
      [[ "${JDY2_ALLOW_DROP_DOMAIN:-0}" == 1 ]] || die "jdy2.conf 没有 JDY2_DOMAIN / JDY2_SSL_CERT / JDY2_SSL_KEY，但 $f 存在。先把这三项补进 jdy2.conf（值可以从 $f 里抄），或者确认要撤掉域名入口后加 JDY2_ALLOW_DROP_DOMAIN=1 重跑"
      warn "JDY2_ALLOW_DROP_DOMAIN=1：删除 $f"; rm -f "$f"
    fi
    return 0
  fi
  [[ "$JDY2_DOMAIN" =~ ^[A-Za-z0-9.-]+$ ]] || die "JDY2_DOMAIN 不合法：$JDY2_DOMAIN"
  if [[ "$RENDER_ONLY" != 1 ]]; then
    [[ -r "$JDY2_SSL_CERT" && -r "$JDY2_SSL_KEY" ]] || die "证书文件不存在：$JDY2_SSL_CERT / $JDY2_SSL_KEY"
  fi
  local inc; inc=$(hs_inc)
  {
    cat <<EOF
# 第二套实例域名入口：https://$JDY2_DOMAIN（443，与 $FRONT_PORT 完全同一组 location）；80 仅 301 到 https。
# 由 /opt/jdy2/bin/04-fpm-nginx.sh 生成（配置来自 /opt/jdy2/jdy2.conf 的 JDY2_DOMAIN / JDY2_SSL_CERT / JDY2_SSL_KEY），别手改。
server {
    listen 80;
    listen [::]:80;
    server_name $JDY2_DOMAIN;
    access_log /var/log/nginx/jdy2-domain.access.log jdy2_main;
    # 证书续期（certbot webroot）要能从 80 端口取到校验文件，其余一律跳 https
    location ^~ /.well-known/acme-challenge/ { root $JDY2_FE/dist; default_type text/plain; }
    location / { return 301 https://\$host\$request_uri; }
}
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name $JDY2_DOMAIN;
    ssl_certificate     $JDY2_SSL_CERT;
    ssl_certificate_key $JDY2_SSL_KEY;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;
    ssl_session_cache shared:jdy2_ssl:10m;
    ssl_session_timeout 1d;
    ssl_session_tickets off;
    root $JDY2_FE/dist;
    index index.html;
    access_log /var/log/nginx/jdy2-domain.access.log jdy2_main;
    error_log  /var/log/nginx/jdy2-domain.error.log warn;
    client_max_body_size $MAX_BODY;
    # 安全响应头（HSTS 也在里面）、公网禁止访问的路径、限速、gzip
    include $NGX_DIR/jdy2-sec-front.inc;

EOF
    front_locations '$host' "$inc"
    echo "}"
  } > "$f"
  echo "   $f"
}

# ==== 多机（jdy2-multihost）==========================================================================
# 请求的路：浏览器 →（公网证书）入口机 →（内网证书）应用机的域名站点 → 本机各服务 / 任务机上的服务。
# 应用机、任务机上的「域名站点」和单机的是同一组 location（front_locations），只是改听内网地址、换成内网证书、没有 80 端口那一段，
# 所以路由只有这一份，入口机不用跟着每个新入口改配置。内网这一段也走 HTTPS：应用看到的协议、Host 和单机时一样
# （X-Forwarded-Proto=https、Host=域名），生成的链接、Cookie 的 Secure、页面的内容安全策略都不用另外处理。
#
# 内网证书：一张自签证书（名字就是对外域名），任务机上生成一次，证书给所有机器、私钥只给应用机和任务机（cluster-secrets.sh）。
# 各机把它放进系统的可信证书里：本机自检（curl --resolve 域名:443:127.0.0.1）不用改，nginx 转发时也校验对方。
# 公网证书和它的私钥只在入口机上。
MH_TRUST=/usr/local/share/ca-certificates/jdy2-inner.crt

# mh_need_domain：多机必须先定好对外域名（内网证书、各服务的公网地址都按它生成）。
mh_need_domain() {
  [[ -n "${JDY2_DOMAIN:-}" ]] || die "多机部署要先在每台机器的 jdy2.conf 里写 JDY2_DOMAIN 和 JDY2_PUBLIC_BASE=https://<域名>"
  [[ "$JDY2_DOMAIN" =~ ^[A-Za-z0-9.-]+$ ]] || die "JDY2_DOMAIN 不合法：$JDY2_DOMAIN"
}

# mh_inner_cert_ok：内网证书在不在、名字对不对得上现在的域名。
mh_inner_cert_ok() {
  local san
  [[ -s "$JDY2_INNER_CERT" ]] || return 1
  san=$(openssl x509 -in "$JDY2_INNER_CERT" -noout -ext subjectAltName 2>/dev/null | tr -d ' ' || true)
  [[ ",${san//$'\n'/,}," == *"DNS:$JDY2_DOMAIN,"* ]]
}

# mh_inner_cert <要不要私钥：key|nokey>：保证内网证书在。任务机上没有（或域名换了）就生成；别的机器没有就停下，让人先带密钥包过来。
mh_inner_cert() {
  local want_key="$1" d
  [[ "$RENDER_ONLY" == 1 ]] && return 0
  d=$(dirname "$JDY2_INNER_CERT")
  if ! mh_inner_cert_ok || { [[ "$want_key" == key ]] && [[ ! -s "$JDY2_INNER_KEY" ]]; }; then
    is_master || die "这台没有内网证书（$JDY2_INNER_CERT，名字要是 $JDY2_DOMAIN）：它在任务机上生成，用 cluster-secrets.sh 带过来（cluster.sh 会做）"
    guard_path "$JDY2_INNER_CERT"; guard_path "$JDY2_INNER_KEY"
    install -d -m 700 -o root -g root "$d"
    ( umask 077
      openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 \
        -subj "/CN=$JDY2_DOMAIN" -addext "subjectAltName=DNS:$JDY2_DOMAIN" \
        -keyout "$JDY2_INNER_KEY.tmp" -out "$JDY2_INNER_CERT.tmp" >/dev/null 2>&1 ) || die "生成内网证书失败"
    mv -f "$JDY2_INNER_KEY.tmp" "$JDY2_INNER_KEY"; mv -f "$JDY2_INNER_CERT.tmp" "$JDY2_INNER_CERT"
    log "   已生成内网证书 $JDY2_INNER_CERT（自签，10 年，名字 $JDY2_DOMAIN）；别的机器要重新带一次密钥包"
  fi
  chown root:root "$JDY2_INNER_CERT"; chmod 644 "$JDY2_INNER_CERT"
  if [[ -e "$JDY2_INNER_KEY" ]]; then chown root:root "$JDY2_INNER_KEY"; chmod 600 "$JDY2_INNER_KEY"; fi
  # 放进系统可信证书（只有这一个文件名；这个目录不在 guard_path 的白名单里，所以单独限定）
  if [[ -d "$(dirname "$MH_TRUST")" ]] && ! cmp -s "$JDY2_INNER_CERT" "$MH_TRUST" 2>/dev/null; then
    [[ "$MH_TRUST" == /usr/local/share/ca-certificates/jdy2-inner.crt ]] || die "红线：拒绝写入 $MH_TRUST"
    install -m 644 -o root -g root "$JDY2_INNER_CERT" "$MH_TRUST"
    update-ca-certificates >/dev/null 2>&1 || warn "   update-ca-certificates 没成功：本机用域名做的自检会报证书不可信"
    log "   内网证书已加进系统可信证书（$MH_TRUST）"
  fi
}

# mh_proxy_ssl：转给内网另一台机器的域名站点时校验对方证书的那几行（缩进 8 格）。
mh_proxy_ssl() {
  cat <<EOF
        proxy_ssl_verify on;
        proxy_ssl_trusted_certificate $JDY2_INNER_CERT;
        proxy_ssl_name $JDY2_DOMAIN;
        proxy_ssl_server_name on;
        proxy_ssl_session_reuse on;
EOF
}

# render_page_peer：自定义页面的文件（运行库、编译出来的页面）在提供自定义页面服务的那台机器的本地盘上。
# 别的应用机 / 任务机上没有这些文件，/pg/ 整个转给那台的域名站点（那边是 22-page-service.sh 写的真正的 /pg/，带内容安全策略头）。
# 自定义页面就在本机时这里什么都不做（22 自己写这个文件）。
render_page_peer() {
  local inc="$NGX_DIR/jdy2-page-front.inc" owner
  svc_here page && return 0
  owner=$(svc_host page)
  out_guard "$inc"
  cat > "$inc" <<EOF
# jdy2 自定义页面 /pg/：页面文件在 $owner 的本地盘上，这台只转过去。由 04-fpm-nginx.sh 生成（多机），别手改。
location ^~ /pg/ {
        proxy_pass https://$owner:$JDY2_INNER_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header Connection "";
$(mh_proxy_ssl)
        # 响应头（内容安全策略等）由那台原样带回来。这条空的 add_header 不会发出任何头，只是让本 location 不再叠加 server 级的那一组
        add_header X-Jdy2-None "";
}
EOF
  echo "   $inc（转给 $owner）"
}

# render_domain_inner <文件>：应用机 / 任务机的域名站点——和单机的 443 站点同一组 location，改听内网地址、用内网证书，没有 80 端口。
render_domain_inner() {
  local f="$1" inc
  mh_need_domain
  mh_inner_cert key
  inc=$(hs_inc)
  {
    cat <<EOF
# 第二套实例域名站点（多机，内网）：https://$JDY2_DOMAIN → 这台的 $JDY2_BIND_ADDR:$JDY2_INNER_PORT，只给入口机和别的应用机转发用，不对外。
# 和单机的 443 站点完全同一组 location；公网证书在入口机上，这里用内网证书。由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改。
server {
    listen 127.0.0.1:$JDY2_INNER_PORT ssl http2;
    listen $JDY2_BIND_ADDR:$JDY2_INNER_PORT ssl http2;
    server_name $JDY2_DOMAIN;
    ssl_certificate     $JDY2_INNER_CERT;
    ssl_certificate_key $JDY2_INNER_KEY;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;
    ssl_session_cache shared:jdy2_ssl:10m;
    ssl_session_timeout 1d;
    ssl_session_tickets off;
    root $JDY2_FE/dist;
    index index.html;
    access_log /var/log/nginx/jdy2-domain.access.log jdy2_main;
    error_log  /var/log/nginx/jdy2-domain.error.log warn;
    client_max_body_size $MAX_BODY;
    # 安全响应头（HSTS 也在里面）、公网禁止访问的路径、限速、gzip
    include $NGX_DIR/jdy2-sec-front.inc;

EOF
    front_locations '$host' "$inc"
    echo "}"
  } > "$f"
  echo "   $f（内网 $JDY2_BIND_ADDR:$JDY2_INNER_PORT）"
}

# render_edge：入口机的站点。静态文件（/assets/，文件名带哈希）本机出，本机没有的和其余全部转给应用机；
#   · 应用机不止一台时轮着发；一台连着 3 次连不上 / 超时 / 回 502、503，就摘掉 10 秒再试（nginx 开源版只有这种被动检查）；
#   · 禁止访问的路径、限速、上传大小和应用机上是同一份（jdy2-sec-front.inc 去掉响应头那一行）；
#   · 安全响应头由应用机带回来，这里不重复加，只有 HSTS 归入口机发（应用机带回来的那条去掉，免得两条）；
#   · 来源地址：X-Forwarded-For 只写入口机亲眼看到的地址（不信浏览器自己带的），应用机的 nginx 只信入口机带来的这个头。
render_edge() {
  local f="$NGX_DIR/jdy2-domain.conf" h hsts="${JDY2_HSTS_MAX_AGE:-15552000}" zy="${JDY2_ZHENYIN_PATH:-/zhenyin}" px="$NGX_DIR/jdy2-edge-proxy.inc"
  out_guard "$f"; out_guard "$px"
  mh_need_domain
  [[ -n "${JDY2_SSL_CERT:-}" && -n "${JDY2_SSL_KEY:-}" ]] || die "入口机要先有公网证书：把证书放到 $JDY2_ROOT/ssl/ 后跑 13-domain.sh $JDY2_DOMAIN"
  [[ -n "$JDY2_APP_HOSTS" ]] || die "jdy2.conf 没有 JDY2_APP_HOSTS（应用机的内网地址）"
  [[ "$zy" =~ ^/[a-z][a-z0-9-]{1,30}$ ]] || die "JDY2_ZHENYIN_PATH 写法不对：$zy"
  if [[ "$RENDER_ONLY" != 1 ]]; then
    [[ -r "$JDY2_SSL_CERT" && -r "$JDY2_SSL_KEY" ]] || die "证书文件不存在：$JDY2_SSL_CERT / $JDY2_SSL_KEY"
  fi
  mh_inner_cert nokey
  cat > "$px" <<EOF
# jdy2 入口机：转给应用机的公共几行。由 04-fpm-nginx.sh 生成（多机），别手改。
proxy_pass https://jdy2_app;
proxy_http_version 1.1;
proxy_set_header Host \$host;
proxy_set_header X-Real-IP \$remote_addr;
proxy_set_header X-Forwarded-For \$remote_addr;
proxy_set_header X-Forwarded-Proto https;
proxy_set_header X-Forwarded-Host \$host;
$(mh_proxy_ssl | sed -E 's/^ {8}//')
proxy_connect_timeout 5s;
# 这台应用机连不上、超时或回 502 / 503 就换下一台（POST 这类请求只在还没发出去时才换，不会重复提交）
proxy_next_upstream error timeout http_502 http_503;
proxy_next_upstream_tries 2;
proxy_next_upstream_timeout 15s;
proxy_buffering off;
proxy_request_buffering off;
proxy_hide_header Strict-Transport-Security;
EOF
  echo "   $px"
  {
    cat <<EOF
# 第二套实例公网入口（多机，入口机）：https://$JDY2_DOMAIN。静态文件本机出，其余转给应用机（$JDY2_APP_HOSTS）的内网域名站点。
# 由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改。
upstream jdy2_app {
$(for h in $(app_hosts); do printf '    server %s:%s max_fails=3 fail_timeout=10s;\n' "$h" "$JDY2_INNER_PORT"; done)
    keepalive 32;
}
server {
    listen 80;
    listen [::]:80;
    server_name $JDY2_DOMAIN;
    access_log /var/log/nginx/jdy2-domain.access.log jdy2_main;
    # 证书续期（certbot webroot）要能从 80 端口取到校验文件，其余一律跳 https
    location ^~ /.well-known/acme-challenge/ { root $JDY2_FE/dist; default_type text/plain; }
    location / { return 301 https://\$host\$request_uri; }
}
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name $JDY2_DOMAIN;
    ssl_certificate     $JDY2_SSL_CERT;
    ssl_certificate_key $JDY2_SSL_KEY;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;
    ssl_session_cache shared:jdy2_ssl:10m;
    ssl_session_timeout 1d;
    ssl_session_tickets off;
    root $JDY2_FE/dist;
    access_log /var/log/nginx/jdy2-domain.access.log jdy2_main;
    error_log  /var/log/nginx/jdy2-domain.error.log warn;
    client_max_body_size $MAX_BODY;
    add_header Strict-Transport-Security "max-age=$hsts" always;
    # 公网禁止访问的路径、限速、gzip：和应用机上同一份（去掉响应头那一行，响应头由应用机带回来）
$(grep -vE '^include .*jdy2-sec-headers\.inc;' "$NGX_DIR/jdy2-sec-front.inc" | grep -vE '^#' | sed 's/^/    /')

    # 构建产物（文件名带内容哈希）：本机直接出；本机没有的（刚发布、还没同步过来）转给应用机
    location /assets/ {
        access_log off;
        expires 1y;
        add_header Cache-Control "public, immutable";
        include $NGX_DIR/jdy2-sec-headers.inc;
        try_files \$uri @jdy2_app;
    }
    location @jdy2_app {
        include $px;
        proxy_set_header Connection "";
    }
    # 站内信 WebSocket
    location ~ ^/(mqtt|crontab-mqtt)\$ {
        access_log /var/log/nginx/jdy2-ws.log jdy2_ws;
        include $px;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$jdy2_connection_upgrade;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }
    # AI 工作台的长连接（生成流水线最长约 26 分钟）
    location ^~ /api/v1/ai-generator/ {
        include $px;
        proxy_set_header Connection "";
        proxy_read_timeout 1800s;
        proxy_send_timeout 1800s;
        proxy_cache off;
    }
    # 大文件上传：和应用机上那一段一致
    location = /api/v1/oss/files {
        if (\$jdy2_big_anon) { return 401; }
        client_max_body_size ${UPLOAD_BODY}m;
        limit_conn jdy2_big_ip 3;
        include $px;
        proxy_set_header Connection "";
        proxy_read_timeout 660s;
        proxy_send_timeout 660s;
    }
    # 帧印：底片（视频素材）最大 500MB，和应用机上那一段（35-jianji.sh）一致
    location ^~ $zy/ {
        include $px;
        proxy_set_header Connection "";
        client_max_body_size 520m;
        proxy_read_timeout 900s;
        proxy_send_timeout 900s;
    }
    # 其余全部：页面、接口、上传的文件、各个子入口（/s/ /m/ /pg/ /r/ /wps/ /qr/ /crontab/ ……）都由应用机的域名站点分发
    location / {
        include $px;
        proxy_set_header Connection "";
        # 普通接口最长 600 秒（应用机上网关池的终止时间），留一点余量
        proxy_read_timeout 660s;
        proxy_send_timeout 660s;
    }
}
EOF
  } > "$f"
  echo "   $f（入口机）"
}

# edge_main：入口机上的整个流程——只有 nginx，没有 php-fpm。校验不过就把 jdy2-* 配置还原。
edge_main() {
  local snap h code bad=0
  if [[ "$RENDER_ONLY" == 1 ]]; then
    out_guard "$NGX_DIR/x"; mkdir -p "$NGX_DIR"
    log "只渲染（JDY2_RENDER_ONLY=1，入口机）：站点 → $NGX_DIR；不校验、不 reload"
    jdy2_sec_render || die "安全片段生成失败"
    render_maps; render_realip; render_upload; render_edge
    return 0
  fi
  snap=$(mktemp -d /tmp/jdy2-04-snap.XXXXXX)
  cp -a "$NGX_DIR"/jdy2-* "$snap/" 2>/dev/null || true
  # edge_restore：把 nginx 的 jdy2-* 配置还原成本次运行之前的样子
  edge_restore() { rm -f "$NGX_DIR"/jdy2-*; cp -a "$snap"/. "$NGX_DIR"/ 2>/dev/null || true; warn "已把 $NGX_DIR/jdy2-* 还原成本次运行之前的样子（快照留在 $snap 备查）"; }
  trap 'rc=$?; trap - EXIT; warn "04（入口机）没有走完（退出码 $rc）"; edge_restore; exit $rc' EXIT
  log "1) nginx 站点（入口机）"
  jdy2_sec_render || die "安全片段生成失败"
  for h in "${JDY2_SEC_FILES[@]}"; do out_guard "$NGX_DIR/$h"; echo "   $NGX_DIR/$h"; done
  render_maps
  render_realip
  render_upload
  render_edge
  mkdir -p "$JDY2_FE/dist/assets"
  if ! nginx -t >/dev/null 2>&1; then nginx -t || true; die "nginx 配置校验失败，未 reload"; fi
  systemctl reload nginx
  trap - EXIT; rm -rf "$snap"
  sleep 1
  log "2) 健康"
  for h in $(app_hosts); do
    code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:$JDY2_INNER_PORT:$h" "https://$JDY2_DOMAIN:$JDY2_INNER_PORT/up" || true)
    printf '   应用机 %-15s /up=%s\n' "$h" "$code"
    [[ "$code" == 200 ]] || bad=1
  done
  printf '   公网入口 https://%s  index=%s  /up=%s  http→301=%s  禁止访问的路径（应 404）=%s\n' "$JDY2_DOMAIN" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:443:127.0.0.1" "https://$JDY2_DOMAIN/" || true)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:443:127.0.0.1" "https://$JDY2_DOMAIN/up" || true)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:80:127.0.0.1" "http://$JDY2_DOMAIN/" || true)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:443:127.0.0.1" "https://$JDY2_DOMAIN/crontab/web/Api.getcrontablist" || true)"
  (( bad )) && warn "有应用机不通（上面不是 200 的）：应用机装好了吗？防火墙放行入口机到 $JDY2_INNER_PORT 了吗？"
  log "完成"
}

render_all_pools() {
  each_app render_pool
  # 长连接专用的网关池：进程数默认 24（JDY2_GW_LONG_WORKERS），内存同网关池
  local n="${JDY2_GW_LONG_WORKERS:-24}"
  [[ "$n" =~ ^[0-9]+$ ]] && (( n >= 2 )) || die "JDY2_GW_LONG_WORKERS 要是不小于 2 的整数"
  write_pool gateway-long "$JDY2_BE/backend" "$n" 512M
}
render_all_sites() {
  jdy2_sec_render || die "安全片段生成失败"
  for f in "${JDY2_SEC_FILES[@]}"; do out_guard "$NGX_DIR/$f"; echo "   $NGX_DIR/$f"; done
  each_app render_site
  render_strip          # 要在 render_front / render_domain 之前
  write_site gateway-long "$GW_LONG_PORT" "$JDY2_BE/backend" gateway-long
  render_maps
  render_realip
  render_upload
  if [[ "$MH_MODE" == inner ]]; then mh_need_domain; render_page_peer; fi   # jdy2-multihost: 要在 render_front 之前（它看这个文件在不在）
  render_front
  render_domain
}

# jdy2-multihost: 入口机走自己的流程（没有 php-fpm 池）
if [[ "$MH_MODE" == edge ]]; then edge_main; exit 0; fi

if [[ "$RENDER_ONLY" == 1 ]]; then
  out_guard "$NGX_DIR/x"; out_guard "$FPM_DIR/x"
  mkdir -p "$NGX_DIR" "$FPM_DIR"
  log "只渲染（JDY2_RENDER_ONLY=1）：池 → $FPM_DIR，站点 → $NGX_DIR；不校验、不 reload"
  render_all_pools
  render_all_sites
  exit 0
fi

# 跑之前把现有的 jdy2-* 配置整份存一份；php-fpm -t / nginx -t 不过就原样放回去。
# 原先校验不过只是「不 reload」，坏文件留在 /etc 里，之后谁 reload 一下（比如证书续期）全站就下线。
SNAP=$(mktemp -d /tmp/jdy2-04-snap.XXXXXX)
mkdir -p "$SNAP/nginx" "$SNAP/fpm"
cp -a "$NGX_DIR"/jdy2-* "$SNAP/nginx/" 2>/dev/null || true
cp -a "$FPM_DIR"/jdy2-* "$SNAP/fpm/" 2>/dev/null || true
restore_snap() {   # <nginx|fpm>
  local dir="$NGX_DIR"; [[ "$1" == fpm ]] && dir="$FPM_DIR"
  rm -f "$dir"/jdy2-*
  cp -a "$SNAP/$1"/. "$dir"/ 2>/dev/null || true
  warn "已把 $dir/jdy2-* 还原成本次运行之前的样子（快照留在 $SNAP 备查）"
}
# 兜住所有中途退出：渲染到一半 die（证书读不到、JDY2_TRUSTED_PROXY 写错……）、校验不过、命令出错，
# 都把两处配置一起还原；池已经按新配置 reload 过的话，还原后再 reload 一次回到旧池。SNAP_DONE=1 表示正常走完，不还原。
SNAP_DONE=0; FPM_RELOADED=0
on_exit_restore() {
  local rc=$?
  (( SNAP_DONE )) && return 0
  trap - EXIT
  warn "04 没有走完（退出码 $rc）：还原 nginx 和 php-fpm 的 jdy2-* 配置"
  restore_snap nginx; restore_snap fpm
  if (( FPM_RELOADED )) && php-fpm -t >/dev/null 2>&1; then systemctl reload php-fpm || true; warn "php-fpm 已按还原后的配置 reload"; fi
  exit "$rc"
}
trap on_exit_restore EXIT

log "1) php-fpm 池"
install -d -m 755 /var/log/php-fpm /run/php-fpm
render_all_pools
if ! php-fpm -t >/dev/null 2>&1; then php-fpm -t || true; die "php-fpm 配置校验失败，未 reload"; fi
systemctl reload php-fpm; FPM_RELOADED=1
wait_sock_one() { local s="/run/php-fpm/jdy2-$1.sock" i; for i in $(seq 1 60); do [[ -S "$s" ]] && return 0; sleep 0.5; done; die "池 jdy2-$1 socket 没起来"; }
wait_sock() { wait_sock_one "$1"; }
each_app wait_sock
wait_sock_one gateway-long
echo "   sockets: $(ls /run/php-fpm/ | grep jdy2 | tr '\n' ' ')"

log "2) nginx 站点"
render_all_sites
mkdir -p "$JDY2_FE/dist"; [[ -f "$JDY2_FE/dist/index.html" ]] || echo '<!doctype html><title>jdy2</title><p>jdy2 frontend building...</p>' > "$JDY2_FE/dist/index.html"
if ! nginx -t >/dev/null 2>&1; then nginx -t || true; die "nginx 配置校验失败，未 reload"; fi
systemctl reload nginx
# reload 换不了监听地址（比如 5174 从 0.0.0.0 改成只听本机：旧进程占着 0.0.0.0:5174，新地址 bind 失败），
# 这时 nginx 照旧跑老配置、systemctl 却返回成功。用长连接池端口验一下：没起来就整个重启一次（约 1 秒断连）。
sleep 1
if ! ss -ltn "sport = :$GW_LONG_PORT" 2>/dev/null | grep LISTEN >/dev/null; then
  warn "nginx reload 后 $GW_LONG_PORT 没在监听（多半是监听地址变了，reload 换不了）：restart nginx"
  systemctl restart nginx
  sleep 1
  ss -ltn "sport = :$GW_LONG_PORT" 2>/dev/null | grep LISTEN >/dev/null || die "restart 之后 $GW_LONG_PORT 仍没在监听，看 /var/log/nginx/error.log"
fi
SNAP_DONE=1; trap - EXIT     # 两边都校验通过并 reload 了，之后的自检失败不再还原配置
rm -rf "$SNAP"
sleep 1

log "3) 健康"
h() { printf '   %-12s :%-5s /up=%s /health=%s fpm-ping=%s\n' "$1" "$2" "$(http_code "http://127.0.0.1:$2/up")" "$(http_code "http://127.0.0.1:$2/health")" "$(curl -s -m 5 "http://127.0.0.1:$2/fpm-ping" || echo none)"; }
each_app h
h gateway-long "$GW_LONG_PORT"
printf '   %-12s :%-5s index=%s  /up(via proxy)=%s\n' front "$FRONT_PORT" "$(http_code "http://127.0.0.1:$FRONT_PORT/")" "$(http_code "http://127.0.0.1:$FRONT_PORT/up")"
# 止血规则自检：这几条不是 404 / 403 就说明片段没生效，直接报错（脚本退出码非 0，但配置已经 reload，需要人看）
sec_bad=""
sc() { local want="$1" path="$2" got; got=$(http_code "http://127.0.0.1:$FRONT_PORT$path"); [[ "$got" == "$want" ]] || sec_bad="$sec_bad $path=$got(应为$want)"; }
sc 404 /storage/jdy2-selfcheck.php
sc 404 /wps/api/v1/weboffice/config
sc 404 /bridge-api/admin/tenants
sc 404 /crontab/web/Api.getcrontablist
sc 404 /crontab/static/js/oss.js
sc 404 /qr/actuator/env
sc 404 '/qr/actuator;x/env'
sc 404 '/crontab/web/Api.getcron/webtablist'
sc 403 /storage/1/company-contract/jdy2-selfcheck.pdf
[[ "$(http_code "http://127.0.0.1:9209/storage/jdy2-selfcheck.php")" == 404 ]] || sec_bad="$sec_bad oss站点/storage/*.php"
[[ "$(http_code "http://127.0.0.1:$GW_PORT/jdy2-selfcheck.php")" == 404 ]] || sec_bad="$sec_bad 网关站点/*.php"
if [[ -n "$sec_bad" ]]; then warn "止血规则自检没过：$sec_bad"; else echo "   止血规则自检：上传目录不执行 PHP、/wps/ 业务接口、身份桥管理接口、消息中心任务清单、二维码运维端点均已封住"; fi
if [[ -n "${JDY2_DOMAIN:-}" && -f "$NGX_DIR/jdy2-domain.conf" ]]; then
  printf '   %-12s https://%s  index=%s  /up=%s  http→301=%s\n' domain "$JDY2_DOMAIN" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:443:127.0.0.1" "https://$JDY2_DOMAIN/" || true)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:443:127.0.0.1" "https://$JDY2_DOMAIN/up" || true)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:80:127.0.0.1" "http://$JDY2_DOMAIN/" || true)"
fi

if [[ -d /opt/jdy ]]; then
  # 只有老机器上有另一套（现网 5173）：顺手看一眼它没受影响
  log "4) 现网回归（只读）"
  printf '   gateway 8080 /up=%s   front 5173 =%s   forms 9102 /health=%s   company 9107 /health=%s   ai 9113 /up=%s\n' \
    "$(http_code http://127.0.0.1:8080/up)" "$(http_code http://127.0.0.1:5173/)" "$(http_code http://127.0.0.1:9102/health)" "$(http_code http://127.0.0.1:9107/health)" "$(http_code http://127.0.0.1:9113/up)"
  printf '   workers: ai=%s gateway=%s   php-fpm=%s nginx=%s\n' "$(systemctl is-active jdy-ai-worker)" "$(systemctl is-active jdy-gateway-worker)" "$(systemctl is-active php-fpm)" "$(systemctl is-active nginx)"
fi
[[ -z "$sec_bad" ]] || die "止血规则自检没过（见上），配置已 reload，请人工检查"
log "完成"
