#!/usr/bin/env bash
# 17：文件服务 oss-service（上游 services/oss-service，之前 5174 一直没部署 → 表单里任何图片 / 附件上传都 500：
#     网关 /api/v1/oss/files 透传到 ATOMIC_OSS_URL=127.0.0.1:9209 连不上）。AI 小工具的「拍照识别」要能上传图片，所以补上。
#     —— /opt/jdy2/newcube/services/oss-service、库 jdy2_newcube_oss、池 jdy2-oss、127.0.0.1:9209；
#        local 盘：文件落 storage/app/public/<key>，access_url = <公网>/storage/<key>，由 5174 前端站 `location ^~ /storage/` 直出（04）。
#     它已加进 lib.sh 的 APPS，所以 update.sh（composer / migrate / 健康）与 health.sh 以后自动带上；本脚本只负责首次就绪。幂等。
#     只碰 /opt/jdy2、jdy2_* 库、jdy2-* 配置；php-fpm / nginx 只 -t 后 reload。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf

OSS_ROOT=$JDY2_BE/services/oss-service
OSS_DB=${DB_PREFIX}newcube_oss
OSS_PORT=9209
guard_path "$OSS_ROOT"; guard_db "$OSS_DB"
[[ -f "$OSS_ROOT/artisan" ]] || die "缺 $OSS_ROOT（上游树里没有 oss-service？）"
printf '%s\n' "${APPS[@]}" | grep '^oss ' >/dev/null || die "lib.sh 的 APPS 里没有 oss（先推新版 lib.sh）"

# ---- 1. 数据库（jdy2 用户在 01 里已对 jdy2\_% 全权，这里只建库）-------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$OSS_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
log "库 $OSS_DB 就绪"

# ---- 2. .env / composer / migrate / storage:link：复用 03，只跑 oss 一个 --------------------
ONLY_APP=oss bash "$JDY2_BIN/03-backend.sh" | grep -vE '^JDY2_03_DONE$'
[[ -L "$OSS_ROOT/public/storage" ]] || die "storage:link 没生效：$OSS_ROOT/public/storage"
# 上传目录由 php-fpm 运行用户写：属组 = 运行组、组可写、去掉 other 位（原先是 a+rwX，全员可写）
mkdir -p "$OSS_ROOT/storage/app/public"
fix_runtime_perms "$OSS_ROOT"
# .env 里有库口令、APP_KEY、取原文件的口令：640 root:运行组（03 已经设过，这里再确认一次）
chown "root:$RUN_GROUP" "$OSS_ROOT/.env"; chmod 640 "$OSS_ROOT/.env"

# ---- 3. php-fpm 池 + nginx 站点（04 全量渲染，幂等；同时把前端站 /storage/ 路由改到 9209）------
bash "$JDY2_BIN/04-fpm-nginx.sh"

# ---- 4. 自检 -------------------------------------------------------------------------------
code=$(http_code "http://127.0.0.1:$OSS_PORT/health" 10)
[[ "$code" == 200 ]] || die "oss-service /health 返回 $code"
log "oss-service /health 200"

# 自检直接打 oss 的端口，没经过网关：自己带上服务间口令（S19 M2，拦截档下不带会 403）。口令从标准输入给 curl，不进进程参数
load_conf
oss_curl() { printf 'X-Internal-Service-Token: %s\n' "${JDY2_INTERNAL_SERVICE_TOKEN:-}" | curl -s -H @- -H 'Accept: application/json' "$@"; }

# 真上传一张 1x1 PNG（enterprise_id=0 不合法会 422，用 1；biz_domain 标记为自检，随后删掉）
tmp=/tmp/jdy2-oss-probe.png; guard_path "$tmp"
printf 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' | base64 -d > "$tmp"
resp=$(oss_curl -m 20 -X POST "http://127.0.0.1:$OSS_PORT/api/v1/oss/files" \
  -F enterprise_id=1 -F biz_domain=jdy2-selfcheck -F visibility=public -F "file=@$tmp;type=image/png" || true)
rm -f "$tmp"
# POST 返回模型本身（object_key），前端随后 GET /oss/files/{id} 拿 access_url —— 自检也照这个顺序走
id=$(printf '%s' "$resp" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["id"]??"";')
[[ -n "$id" ]] || die "上传自检失败：$resp"
url=$(oss_curl -m 10 "http://127.0.0.1:$OSS_PORT/api/v1/oss/files/$id" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["access_url"]??"";')
[[ -n "$url" ]] || die "GET /oss/files/$id 没有 access_url"
log "上传 OK：#$id → $url"
# 上传目录不执行 PHP 的自检：放一个探针文件，直接访问必须拿不到「执行结果」（04 的 jdy2-sec-php.inc 没生效就停）
probe="$OSS_ROOT/storage/app/public/jdy2-selfcheck-$$.php"; guard_path "$probe"
printf '<?php echo "JDY2-PHP-" . "EXECUTED";' > "$probe"   # 标记拼起来才出现，源码被原样下载时不会误报
body=$(curl -s -m 10 "http://127.0.0.1:$OSS_PORT/storage/$(basename "$probe")" || true)
rm -f "$probe"
[[ "$body" != *JDY2-PHP-EXECUTED* ]] || die "严重：oss 站点会执行上传目录里的 PHP（/storage/*.php），04 的站点模板没带 jdy2-sec-php.inc？"
log "上传目录不执行 PHP ✔"
# 通过 5174 前端站拿回来（走 location ^~ /storage/ → 9209）
# jdy2-multihost: 前端站的 /storage/ 转到主应用机的 oss（svc_host oss）；本机不是它时，刚传到本机 oss 的文件
# 那边本来就没有，这一步只在真正对外提供 oss 的机器上验
path=${url#*://*/}
if svc_here oss; then
  c2=$(http_code "http://127.0.0.1:$FRONT_PORT/$path" 10)
  # 附件地址要签名（XD）：强制档下不带签名回 403 才对，记录档照给 200。两种都说明请求走到了 oss-service
  want=200; [[ "${JDY2_OSS_LINK_MODE:-log}" != enforce ]] || want=403
  [[ "$c2" == "$want" ]] || die "前端站 /$path 返回 $c2，应为 $want（04 的 /storage/ location 没生效？）"
  log "前端站 /storage/ OK：/$path = $c2（附件地址签名：${JDY2_OSS_LINK_MODE:-log}）"
else
  log "前端站直出：本机不对外提供 oss（/storage/ → $(svc_host oss)），跳过；在 $(svc_host oss) 上验"
fi
[[ -z "$id" ]] || oss_curl -m 10 -o /dev/null -X DELETE "http://127.0.0.1:$OSS_PORT/api/v1/oss/files/$id" || true

# ---- 5. 网关指向：ATOMIC_OSS_URL 早在 03 里就写成 127.0.0.1:9209，确认一下 ----------------------
grep -qE "^ATOMIC_OSS_URL=$(svc_url oss "$OSS_PORT")" "$JDY2_BE/backend/.env" || warn "网关 .env 的 ATOMIC_OSS_URL 不是 $(svc_host oss):$OSS_PORT，网关侧上传仍会失败"
grep -qE "^OSS_PUBLIC_URL=" "$JDY2_BE/backend/.env" || warn "网关 .env 没有 OSS_PUBLIC_URL"

log "oss-service 就绪  $(date '+%F %T')"
echo JDY2_17_DONE
