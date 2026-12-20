#!/usr/bin/env bash
# 08：AI 微服务（独立部署，不在上游 git 树里）—— /opt/jdy2/ai-service、库 jdy2_newcube_ai、池 jdy2-ai、127.0.0.1:9213、
#     队列 worker（cron + flock，不建 systemd 单元；个数 JDY2_AI_WORKERS，1～4，默认 2）。幂等，可反复跑（代码更新后重跑即可）。
#     前置：本地 .\push-dir.ps1 -Local ai-service -Remote /opt/jdy2/ai-service -Exclude vendor,node_modules,.env,storage/logs,.git
#     模型 key：从现网 ai-service 的 .env 里只读复制（只复制 AI_PROVIDER / DEEPSEEK_* / ZHIPU_*，不打印、不落日志）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

AI_ROOT=$JDY2_ROOT/ai-service
AI_PORT=${JDY2_AI_PORT:-9213}
AI_DB=${DB_PREFIX}newcube_ai
AI_NAME=ai
PROD_AI_ENV=/opt/jdy/newcube-master/services/ai-service/.env     # 只读
guard_path "$AI_ROOT"; guard_db "$AI_DB"
[[ -f "$AI_ROOT/artisan" ]] || die "缺 $AI_ROOT（先 push-dir）"

# ---- 0. jdy2.conf：内部令牌 / 端口 ------------------------------------------------
if ! grep -qE '^JDY2_AI_INTERNAL_TOKEN=.+' "$JDY2_CONF"; then
  printf 'JDY2_AI_INTERNAL_TOKEN=%s\n' "$(openssl rand -hex 24)" >> "$JDY2_CONF"
  log "已生成 AI 内部令牌（存于 $JDY2_CONF）"
fi
grep -qE '^JDY2_AI_PORT=' "$JDY2_CONF" || printf 'JDY2_AI_PORT=%s\n' "$AI_PORT" >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
load_conf
# 与 users/company-service 共享的内部口令（上游 9a87983b 起 GET /companies/{id} 要 Bearer，报告封面取企业名改走 internal summary）
ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN
# 网关 → 自研服务的内部口令（审计 Z-090，与 weboffice / survey 共用同一把，网关 .env 由 apply-overlay.sh 写同值）。
# 强制开关默认 false：缺口令 / 口令不对只记 warning。等网关侧带上、日志里不再有 ai.gateway_token.not_enforced 告警，
# 再把 jdy2.conf 的 JDY2_GATEWAY_TOKEN_ENFORCE 改成 true 并重跑本脚本。
ensure_conf_secret JDY2_GATEWAY_INTERNAL_TOKEN
# ai-service → page-service「按需求书生成页面」内部接口（/api/v1/page-internal/*）的专用口令（XA · RA P2-11）：
# 只写 ai-service 与 page-service 两边（22 也用同样的 ensure_conf_secret，谁先跑谁生成），不再借用网关 / 写死系统也有的 AI_INTERNAL_TOKEN
ensure_conf_secret JDY2_PAGE_INTERNAL_AI_TOKEN 32
grep -qE '^JDY2_GATEWAY_TOKEN_ENFORCE=' "$JDY2_CONF" || printf 'JDY2_GATEWAY_TOKEN_ENFORCE=false\n' >> "$JDY2_CONF"
# 默认队列（生成 / 发布 / 报告）的 worker 个数（审计 Z-120）。以前写死 1 个，一个企业在生成时其它企业全部排队。
grep -qE '^JDY2_AI_WORKERS=' "$JDY2_CONF" || printf 'JDY2_AI_WORKERS=2\n' >> "$JDY2_CONF"
load_conf
AI_WORKERS=${JDY2_AI_WORKERS:-2}
[[ "$AI_WORKERS" =~ ^[1-4]$ ]] || die "JDY2_AI_WORKERS 只能是 1～4，现在是 $AI_WORKERS"
# 队列 retry_after：必须大于最长的任务超时（下面 worker 的 --timeout=1800）。框架默认 90 秒，
# 任务跑过 90 秒就会被另一个 worker 再领一次并判失败，而原 worker 还在跑、还在扣点（审计 Z-068）。
AI_QUEUE_RETRY_AFTER=1900

# ---- 1. 数据库 --------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$AI_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
log "库 $AI_DB 就绪"

# ---- 2. .env ----------------------------------------------------------------------
f="$AI_ROOT/.env"
[[ -f "$f" ]] || cp "$AI_ROOT/.env.example" "$f"
set_env "$f" APP_NAME jdy2-ai
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$AI_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
set_env "$f" LOG_LEVEL info
set_env "$f" SERVICE_PORT "$AI_PORT"
set_env "$f" SERVICE_HOST 127.0.0.1
set_env "$f" NACOS_REGISTER_ENABLED false
set_env "$f" NACOS_SERVER_ADDR ""
set_env "$f" NACOS_SERVICE_IP 127.0.0.1
set_env "$f" NACOS_SERVICE_PORT "$AI_PORT"
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST "$(db_host)"
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$AI_DB"
set_env "$f" DB_USERNAME "$DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
# X3 / 契约 23 E4：customer-stats 独立统计口令（只有 custops 与各源服务持有，网关不持有；apply-overlay.sh 也会写）
ensure_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32
set_env "$f" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
# jdy2-admin: FD4（X4 平台写操作审计 → log-service，jdy-log-client；契约 23 E1 / E4）：口令优先用本来源专属的 JDY2_LOG_TOKEN_AI
#   （31-log-service.sh issue-token ai 发），没发时退回共享口令（只在 JDY2_LOG_SHARED_TOKEN_MODE=compat 时有效）；都没有 = 审计只进本地 outbox，不影响业务。
set_env "$f" LOG_SERVICE_URL "$(svc_url log "${JDY2_LOG_PORT:-9231}")"
set_env "$f" LOG_INTERNAL_TOKEN "${JDY2_LOG_TOKEN_AI:-${JDY2_LOG_INTERNAL_TOKEN:-}}"
set_env "$f" LOG_SERVICE_NAME ai
[[ -n "${JDY2_LOG_TOKEN_AI:-}" ]] || warn "jdy2.conf 没有 JDY2_LOG_TOKEN_AI（ai 的日志专属口令）：审计暂用共享口令投递；共享口令关掉（off）后会投不进去——先 bash $JDY2_BIN/31-log-service.sh issue-token ai 再重跑本脚本"
set_env "$f" CACHE_STORE file
cache_env "$f" ai   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
set_env "$f" SESSION_DRIVER file
set_env "$f" QUEUE_CONNECTION database
set_env "$f" DB_QUEUE_RETRY_AFTER "$AI_QUEUE_RETRY_AFTER"
set_env "$f" ATOMIC_MODE remote
set_env "$f" ATOMIC_USERS_URL "$(svc_url users 9206)"
set_env "$f" ATOMIC_COMPANY_URL "$(svc_url company 9207)"
set_env "$f" ATOMIC_FORMS_URL "$(svc_url forms 9202)"
set_env "$f" ATOMIC_WORKFLOW_URL "$(svc_url workflow 9203)"
set_env "$f" ATOMIC_PRINT_URL "$(svc_url print 9212)"
set_env "$f" ATOMIC_DATAFACTORY_URL "$(svc_url datafactory 9210)"
# AI 鼠标搭建（product/37）：默认关。jdy2.conf 写 JDY2_AI_CUBE_BUILDER_ENABLED=true 后重跑本脚本和 apply-overlay.sh（网关同名开关），两边都开才能用
set_env "$f" JDY2_AI_CUBE_BUILDER_ENABLED "${JDY2_AI_CUBE_BUILDER_ENABLED:-false}"
set_env "$f" DF_APP_ID 1
set_env "$f" AI_SELF_URL "http://127.0.0.1:$AI_PORT"
set_env "$f" AI_INTERNAL_TOKEN "$JDY2_AI_INTERNAL_TOKEN"
set_env "$f" PAGE_INTERNAL_AI_TOKEN "$JDY2_PAGE_INTERNAL_AI_TOKEN"
if [[ -f "$JDY2_ROOT/page-service/.env" ]]; then
  # 自检：与 page-service/.env 的 PAGE_INTERNAL_AI_TOKEN 一致（只在 bash 里比，不打印值）
  if env_same PAGE_INTERNAL_AI_TOKEN "$f" "$JDY2_ROOT/page-service/.env"; then
    log "页面服务专用内部口令：已写，与 page-service 一致"
  else
    warn "页面服务专用内部口令：与 page-service/.env 不一致或那边还没写（重跑 22-page-service.sh；之前自定义页面会停在「待生成」）"
  fi
fi
set_env "$f" GATEWAY_INTERNAL_TOKEN "$JDY2_GATEWAY_INTERNAL_TOKEN"
set_env "$f" GATEWAY_TOKEN_ENFORCE "${JDY2_GATEWAY_TOKEN_ENFORCE:-false}"
set_env "$f" AI_ACL_ENABLED true
# 演示数据：只走 forms / workflow 公开接口 + ai-service 自己的账本表 ai_demo_instances（见 docs/AI微服务接入5174实施记录.md）
set_env "$f" AI_DEMO_DATA_ENABLED true
# 报告 Word 页脚二维码 → 手机端报告页（前端常量路由 /report-view，扫码后先登录）
set_env "$f" AI_REPORT_VIEW_URL "$PUBLIC_BASE/report-view?id={id}"
# AI 小工具（docs/AI小工具实施方案）：抓表单里的图片只允许本站 / OSS 域名；OCR 密钥留空 = 标准证照模板不可选；
# 看图模型：主供应商 DeepSeek 时自动借智谱 glm-4.6v（要有 ZHIPU_API_KEY，由上面「模型 key」一步从现网复制）
set_env "$f" JDY2_PUBLIC_BASE "$PUBLIC_BASE"
oss_pub=$(grep -E '^OSS_PUBLIC_URL=' "$JDY2_BE/backend/.env" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d '"' || true)
[[ -n "$oss_pub" ]] && set_env "$f" OSS_PUBLIC_URL "$oss_pub"
# 表单图片由 oss-service（17）落在本机 local 盘：<公网>/storage/<key> ⇔ services/oss-service/public/storage/<key>，直接读盘不绕 HTTP
[[ -d "$JDY2_BE/services/oss-service/public" ]] && set_env "$f" AI_TOOL_LOCAL_PUBLIC_ROOT "$JDY2_BE/services/oss-service/public"
set_env "$f" AI_TOOL_OCR_POINTS "${JDY2_AI_TOOL_OCR_POINTS:-0.5}"
set_env "$f" TENCENT_OCR_REGION ap-guangzhou
grep -qE '^TENCENT_OCR_SECRET_ID=' "$f" || printf 'TENCENT_OCR_SECRET_ID=\nTENCENT_OCR_SECRET_KEY=\n' >> "$f"
if grep -qE '^JDY2_TENCENT_OCR_SECRET_ID=.+' "$JDY2_CONF"; then
  set_env "$f" TENCENT_OCR_SECRET_ID "$(grep -E '^JDY2_TENCENT_OCR_SECRET_ID=' "$JDY2_CONF" | tail -1 | cut -d= -f2-)"
  set_env "$f" TENCENT_OCR_SECRET_KEY "$(grep -E '^JDY2_TENCENT_OCR_SECRET_KEY=' "$JDY2_CONF" | tail -1 | cut -d= -f2-)"
fi
# 语音转文字（表单输入框的「语音输入」，腾讯云一句话识别）。密钥单独填 JDY2_TENCENT_ASR_*；
# 不填就用上面证照识别那一对（同一个腾讯云账号开了语音识别就行，config/speech.php 里回落）。
grep -qE '^TENCENT_ASR_SECRET_ID=' "$f" || printf 'TENCENT_ASR_SECRET_ID=\nTENCENT_ASR_SECRET_KEY=\n' >> "$f"
if grep -qE '^JDY2_TENCENT_ASR_SECRET_ID=.+' "$JDY2_CONF"; then
  set_env "$f" TENCENT_ASR_SECRET_ID "$(grep -E '^JDY2_TENCENT_ASR_SECRET_ID=' "$JDY2_CONF" | tail -1 | cut -d= -f2-)"
  set_env "$f" TENCENT_ASR_SECRET_KEY "$(grep -E '^JDY2_TENCENT_ASR_SECRET_KEY=' "$JDY2_CONF" | tail -1 | cut -d= -f2-)"
fi

# 模型 key：只读复制现网的，值不经过终端
if [[ -r "$PROD_AI_ENV" ]]; then
  n=0
  while IFS= read -r line; do
    k="${line%%=*}"; v="${line#*=}"
    [[ -n "$v" ]] || continue
    set_env "$f" "$k" "$v"; n=$((n+1))
  done < <(grep -E '^(AI_PROVIDER|DEEPSEEK_[A-Z_]+|ZHIPU_[A-Z_]+|OPENAI_[A-Z_]+|QWEN_[A-Z_]+)=' "$PROD_AI_ENV")
  log "已从现网 ai-service 复制 $n 个模型配置项（只读）"
else
  warn "读不到 $PROD_AI_ENV，模型 key 需手工填到 $f"
fi

# ---- 2b. Kimi（AI 生成增强，契约 17 · A1）---------------------------------------------
# 密钥来源依次：jdy2.conf 的 JDY2_AI_KIMI_API_KEY → jdy2.conf 的 JDY2_PAGE_MOONSHOT_API_KEY → page-service/.env 的 MOONSHOT_API_KEY
# （线上 Kimi 密钥一直只在后者）。取到了就写进本服务 .env 的 KIMI_API_KEY。全程只在 bash 内读写，不打印值、不进子进程参数。
# 回填 jdy2.conf（XA · RA P1-1）：**只有密钥取自 page-service/.env 时**才回填 JDY2_PAGE_MOONSHOT_API_KEY（那就是页面服务现用的那一把，
# 回填后重跑 22 写回去的还是同一个值），免得以后丢失；密钥来自 JDY2_AI_KIMI_API_KEY 时绝不回填 JDY2_PAGE_MOONSHOT_API_KEY——
# 否则下次跑 22 会把页面服务的 MOONSHOT_API_KEY 换成 ai-service 的账户。JDY2_AI_KIMI_API_KEY 本身不回填（来源是它时它本来就有值）。
# page-service 继续认 MOONSHOT_API_KEY（本脚本不碰 page-service/.env）。都没有 = 不启用 Kimi，生成链路照旧走原客户端。
PG_ENV_FILE=$JDY2_ROOT/page-service/.env
env_file_val() {   # env_file_val <file> <KEY>：把最后一行 KEY= 的值（去首尾引号）放进 ENV_VAL；不打印
  local line; ENV_VAL=""
  [[ -r "$1" ]] || return 0
  while IFS= read -r line || [[ -n "$line" ]]; do
    line=${line%$'\r'}
    if [[ "$line" == "$2="* ]]; then ENV_VAL=${line#*=}; fi
  done < "$1"
  ENV_VAL=${ENV_VAL%\"}; ENV_VAL=${ENV_VAL#\"}; ENV_VAL=${ENV_VAL%\'}; ENV_VAL=${ENV_VAL#\'}
}
kimi_key=${JDY2_AI_KIMI_API_KEY:-}; kimi_from="jdy2.conf（JDY2_AI_KIMI_API_KEY）"; kimi_src=conf_ai
if [[ -z "$kimi_key" && -n "${JDY2_PAGE_MOONSHOT_API_KEY:-}" ]]; then
  kimi_key=$JDY2_PAGE_MOONSHOT_API_KEY; kimi_from="jdy2.conf（JDY2_PAGE_MOONSHOT_API_KEY）"; kimi_src=conf_page
fi
if [[ -z "$kimi_key" ]]; then
  env_file_val "$PG_ENV_FILE" MOONSHOT_API_KEY; kimi_key=$ENV_VAL; kimi_from="page-service/.env（MOONSHOT_API_KEY）"; kimi_src=page_env
fi
conf_has_val() {   # conf_has_val <KEY>：jdy2.conf 里有非空值（KEY="" / KEY='' 算空）；不打印
  local line v=""
  while IFS= read -r line || [[ -n "$line" ]]; do
    line=${line%$'\r'}
    if [[ "$line" == "$1="* ]]; then v=${line#*=}; fi
  done < "$JDY2_CONF"
  v=${v%\"}; v=${v#\"}; v=${v%\'}; v=${v#\'}
  [[ -n "$v" ]]
}
if [[ -n "$kimi_key" ]]; then
  set_env "$f" KIMI_API_KEY "$kimi_key"
  if [[ "$kimi_src" == page_env ]]; then
    # 只在密钥取自 page-service/.env 时回填 JDY2_PAGE_MOONSHOT_API_KEY（同一把，22 写回去不变）。
    # jdy2.conf 会被 source：只回填形如 sk-xxx 的值（字母数字 . _ -），别的字符不往里写，提示人工处理
    if [[ "$kimi_key" =~ ^[A-Za-z0-9._-]+$ ]]; then
      (
        flock 200
        conf_has_val JDY2_PAGE_MOONSHOT_API_KEY || { set_env "$JDY2_CONF" JDY2_PAGE_MOONSHOT_API_KEY "$kimi_key"; log "  已回填 jdy2.conf 的 JDY2_PAGE_MOONSHOT_API_KEY（取自页面服务现用的那一把，值未打印）"; }
      ) 200>/run/jdy2-conf.lock
      chmod 600 "$JDY2_CONF"
    else
      warn "  Kimi 密钥含特殊字符，没有回填 jdy2.conf（请手工写 JDY2_PAGE_MOONSHOT_API_KEY）"
    fi
  else
    log "  密钥来自 jdy2.conf，不回填（页面服务的 MOONSHOT_API_KEY 不受影响）"
  fi
  log "Kimi：KIMI_API_KEY 有（${#kimi_key} 位，来自 $kimi_from）"
else
  log "Kimi：没有密钥（jdy2.conf 与 page-service/.env 都没有）——不启用 Kimi，一切照旧"
fi
unset kimi_key ENV_VAL kimi_src
# 型号与 page-service 现用的一致：取页面服务模型链里第一个 kimi-* / moonshot-*，取不到用 kimi-k3.1-pro
kimi_model=${JDY2_AI_KIMI_CHAT_MODEL:-}
if [[ -z "$kimi_model" ]]; then
  chain=${JDY2_PAGE_AI_MODELS:-}
  if [[ -z "$chain" ]]; then env_file_val "$PG_ENV_FILE" AI_MODELS_PAGE; chain=$ENV_VAL; fi
  if [[ -z "$chain" ]]; then env_file_val "$PG_ENV_FILE" PAGE_AI_MODELS; chain=$ENV_VAL; fi
  IFS=',' read -r -a _models <<<"$chain"
  for m in ${_models[@]+"${_models[@]}"}; do m=${m// /}; if [[ "$m" =~ ^(kimi|moonshot)-[A-Za-z0-9._-]+$ ]]; then kimi_model=$m; break; fi; done
fi
kimi_model=${kimi_model:-kimi-k3.1-pro}
[[ "$kimi_model" =~ ^[A-Za-z0-9._-]+$ ]] || die "Kimi 型号不合法：$kimi_model"
set_env "$f" KIMI_CHAT_MODEL "$kimi_model"
set_env "$f" KIMI_VISION_MODEL "${JDY2_AI_KIMI_VISION_MODEL:-$kimi_model}"
[[ -n "${JDY2_AI_KIMI_BASE_URL:-}" ]] && set_env "$f" KIMI_BASE_URL "$JDY2_AI_KIMI_BASE_URL"
log "Kimi：型号 $kimi_model（与页面服务一致）"
# 首次部署安全阀（XA · RA P1-2）：chat / fast / vision 的缺省主模型。deepseek（缺省）= 原模型主、Kimi 备（看图智谱主、Kimi 备）；
# kimi = Kimi 主。切换步骤：平台「AI 模型主备」页点「探测全部提供方」，Kimi 都通过后把 jdy2.conf 的 JDY2_AI_PRIMARY 改成 kimi 重跑本脚本
# （或在页面上把用途「固定用 Kimi」，立即生效）。切回：改回 deepseek 重跑本脚本，或页面上选「自动」。
grep -qE '^JDY2_AI_PRIMARY=' "$JDY2_CONF" || printf 'JDY2_AI_PRIMARY=deepseek\n' >> "$JDY2_CONF"
load_conf
ai_primary=${JDY2_AI_PRIMARY:-deepseek}
[[ "$ai_primary" == deepseek || "$ai_primary" == kimi ]] || die "JDY2_AI_PRIMARY 只能是 deepseek / kimi，现在是 $ai_primary"
set_env "$f" AI_MODELS_PRIMARY "$ai_primary"
if grep -qE '^AI_MODELS_(CHAT|FAST|VISION)=.+' "$f"; then
  warn "  ai-service/.env 里显式写了 AI_MODELS_CHAT / FAST / VISION，以它为准，JDY2_AI_PRIMARY 对那几个用途不生效"
fi
log "主模型：$ai_primary（$([[ "$ai_primary" == kimi ]] && echo 'Kimi 主、原模型备' || echo '原模型主、Kimi 备——探测通过后再切 kimi'))"
# 附件分析 / 联网调研与企业「外部 AI 授权」（AIK，用户拍板默认开启）：true = 企业没有授权记录视为允许、超管明确关闭才禁止；
# false = 完全不看外部 AI 授权，只看 AI 系统设置里的「附件与联网」开关（两者都是默认开）。
# 附件保留期与每企业总量（XA · RA P2-8）：超过保留期的附件文件与记录由每天的 ai:attachments-prune 清掉（会话删除后的也一并清）
att_days=${JDY2_AI_ATTACH_RETENTION_DAYS:-90}
att_company_mb=${JDY2_AI_ATTACH_MAX_COMPANY_MB:-2048}
[[ "$att_days" =~ ^[0-9]+$ && "$att_days" -ge 1 ]] || die "JDY2_AI_ATTACH_RETENTION_DAYS 要是 ≥1 的整数（天）"
[[ "$att_company_mb" =~ ^[0-9]+$ && "$att_company_mb" -ge 1 ]] || die "JDY2_AI_ATTACH_MAX_COMPANY_MB 要是 ≥1 的整数（MB）"
set_env "$f" AI_ATTACH_RETENTION_DAYS "$att_days"
set_env "$f" AI_ATTACH_MAX_COMPANY_MB "$att_company_mb"
log "附件：保留 $att_days 天，每企业总量上限 $att_company_mb MB"
ai_consent=${JDY2_AI_CONTEXT_REQUIRE_CONSENT:-true}
[[ "$ai_consent" == true || "$ai_consent" == false ]] || die "JDY2_AI_CONTEXT_REQUIRE_CONSENT 只能是 true / false"
set_env "$f" AI_CONTEXT_REQUIRE_CONSENT "$ai_consent"
log "附件与联网：默认开启；尊重企业明确关闭的外部 AI 授权=$ai_consent"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate / seed ------------------------------------------
# sync-src 不带 storage / bootstrap/cache，先把目录建出来（package:discover 要写 bootstrap/cache）
mkdir -p "$AI_ROOT/storage/logs" "$AI_ROOT/storage/framework/"{cache,sessions,views} "$AI_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$AI_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$AI_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$AI_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
mkdir -p "$AI_ROOT/storage/logs" "$AI_ROOT/storage/framework/"{cache,sessions,views} "$AI_ROOT/bootstrap/cache"
chown -R $RUN_USER:$RUN_GROUP "$AI_ROOT/storage" "$AI_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$AI_ROOT/storage" "$AI_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$AI_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$AI_ROOT" optimize:clear >/dev/null
artisan "$AI_ROOT" migrate --force > "$JDY2_LOG/migrate-ai.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-ai.log"; die "ai migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-ai.log" || true) 个已执行"
# AI 生成增强（契约 17）的 6 张表：文件要在、迁移要已执行（模型主备 / 附件 / 调研笔记 / 企业开关；生成规则 / 能力匹配）
AI_GEN_MIGRATIONS=(
  2026_12_11_100001_create_ai_model_pins_table
  2026_12_11_100002_create_ai_session_attachments_table
  2026_12_11_100003_create_ai_research_notes_table
  2026_12_11_100004_create_ai_context_settings_table
  2026_12_11_200001_create_ai_gen_rules_tables
  2026_12_11_200002_create_ai_capability_fit_tables
)
ran=$(mysql_jdy2 -N -e "SELECT migration FROM \`$AI_DB\`.migrations WHERE migration LIKE '2026\\_12\\_11\\_%'" || true)
for m in "${AI_GEN_MIGRATIONS[@]}"; do
  [[ -f "$AI_ROOT/database/migrations/$m.php" ]] || die "缺迁移文件 $m（ai-service 代码没同步全？）"
  grep -qx "$m" <<<"$ran" || die "迁移 $m 没有执行（看 $JDY2_LOG/migrate-ai.log）"
done
log "AI 生成增强：${#AI_GEN_MIGRATIONS[@]} 个迁移已执行"
# 不跑 DatabaseSeeder（它先用 Faker 造测试用户，生产没装 fakerphp），只跑两个结构性 seeder（幂等 upsert）
artisan "$AI_ROOT" db:seed --class=AiPatternSeeder --force 2>&1 | tail -1
artisan "$AI_ROOT" db:seed --class=AiExpertSeeder --force 2>&1 | tail -1
# 平台教程问答（product/guide）：把 resources/guide 的资料和配图增量同步进库；后台人工改过的条目不覆盖。
# 失败只告警：不影响其它 AI 功能，修好后重跑本脚本或在「教程资料库」页点重建
guide_out=$(artisan "$AI_ROOT" ai:guide-build 2>&1 | tail -2) || true
log "教程资料库：${guide_out:-没有输出}"
grep -q '重建完成' <<<"$guide_out" || warn "教程资料库重建失败（不影响其它功能）"
log "专家 $(mysql_jdy2 -N -e "SELECT COUNT(*) FROM $AI_DB.ai_experts" 2>/dev/null || echo '?') 位"
chown -R $RUN_USER:$RUN_GROUP "$AI_ROOT/storage" "$AI_ROOT/bootstrap/cache"

# ---- 4. php-fpm 池 + nginx 站点 ---------------------------------------------------
# 改 /etc 下的池文件和站点文件之前先存一份；php-fpm -t / nginx -t 不过，或者中途任何一步退出，都原样放回去（复核 R4 S-4）。
# 原先是先覆盖再校验，不过就 die：坏文件留在 /etc 里，之后谁 reload 一下（证书续期、别的脚本）全站受影响。
# 写法照 04-fpm-nginx.sh：用 trap 兜住所有退出路径；池已经按新配置 reload 过的话，还原后再 reload 一次回到旧池。
CONF_SNAP=$(mktemp -d /tmp/jdy2-08-snap.XXXXXX)
CONF_FILES=("/etc/php-fpm.d/jdy2-$AI_NAME.conf" "/etc/nginx/conf.d/jdy2-$AI_NAME.conf")
for _cf in "${CONF_FILES[@]}"; do [[ -f "$_cf" ]] && cp -a "$_cf" "$CONF_SNAP/$(basename "$(dirname "$_cf")")-$(basename "$_cf")"; done
CONF_DONE=0; FPM_RELOADED=0
conf_restore_on_exit() {
  local rc=$? cf bak
  (( CONF_DONE )) && return 0
  trap - EXIT
  warn "08 没有走完配置这一步（退出码 $rc）：还原本服务的 php-fpm 池文件和 nginx 站点文件"
  for cf in "${CONF_FILES[@]}"; do
    bak="$CONF_SNAP/$(basename "$(dirname "$cf")")-$(basename "$cf")"
    # 原来有就放回原样；原来没有（第一次部署）就把这次写的删掉
    if [[ -f "$bak" ]]; then cp -a "$bak" "$cf"; else rm -f "$cf"; fi
  done
  if (( FPM_RELOADED )) && php-fpm -t >/dev/null 2>&1; then systemctl reload php-fpm || true; warn "php-fpm 已按还原后的配置 reload"; fi
  warn "快照留在 $CONF_SNAP 备查"
  exit "$rc"
}
trap conf_restore_on_exit EXIT

pool="/etc/php-fpm.d/jdy2-$AI_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$AI_NAME  （第二套实例 5174 的 AI 微服务，/opt/jdy2/ai-service）
; 由 /opt/jdy2/bin/08-ai-service.sh 生成，别手改。
[jdy2-$AI_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$AI_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 16
pm.start_servers = 3
pm.min_spare_servers = 2
pm.max_spare_servers = 6
pm.max_requests = 200
; AI 生成 / SSE 是长请求
request_terminate_timeout = 1800s
request_slowlog_timeout = 60s
slowlog = /var/log/php-fpm/jdy2-$AI_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$AI_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 768M
php_admin_value[max_execution_time] = 0
php_admin_value[upload_max_filesize] = 50M
php_admin_value[post_max_size] = 50M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm; FPM_RELOADED=1
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$AI_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$AI_NAME.sock ]] || die "池 jdy2-$AI_NAME socket 没起来"

# 上传目录不执行 PHP、index.php 以外的 .php 一律 404（04-fpm-nginx.sh 生成的公共片段，H 包约定每个 PHP 站点都 include）。
# 片段还没生成（04 没按新版跑过）时先不 include 并提醒：硬 include 一个不存在的文件会让 nginx -t 失败、整个站点起不来。
sec_php_inc=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then
  sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
else
  warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先按新版跑 04-fpm-nginx.sh，再重跑本脚本），本次站点配置未带上传目录防护"
fi
site="/etc/nginx/conf.d/jdy2-$AI_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$AI_NAME → php-fpm 池 jdy2-$AI_NAME（第二套实例的 AI 微服务，仅本机可达，由网关 8081 转发）
# 由 /opt/jdy2/bin/08-ai-service.sh 生成，别手改。
upstream jdy2_${AI_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$AI_NAME.sock;
}
server {
$(jdy2_listen "$AI_PORT")
    server_name _;
    root $AI_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$AI_NAME.access.log $(jdy2_access_fmt);
    error_log  /var/log/nginx/jdy2-$AI_NAME.error.log warn;
    client_max_body_size 50m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${AI_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${AI_NAME}_fpm; }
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
        fastcgi_pass jdy2_${AI_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    1800s;
        fastcgi_read_timeout    1800s;
        fastcgi_buffering off;
        fastcgi_request_buffering off;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx; sleep 1
CONF_DONE=1; trap - EXIT     # 两边都校验通过并 reload 了，之后的步骤失败不再还原配置
rm -rf "$CONF_SNAP"

# ---- 5. 队列 worker（cron + flock；每分钟确保有 $AI_WORKERS 个 worker 在跑） ---------
# 加 worker 的前提是 retry_after 已经大于任务超时（上面第 2 步写进 .env 了），并且代码里有会话级互斥
# （PipelineService::start 行锁 + Jobs\Concerns\SessionMutex）；否则多个 worker 会重复执行同一个长任务。
worker="$JDY2_BIN/ai-worker.sh"; guard_path "$worker"
cat > "$worker" <<EOF
#!/usr/bin/env bash
# jdy2 AI 队列 worker。由 /etc/cron.d/jdy2-ai-worker 每分钟拉起；参数是实例号，每个实例一把 flock 锁；
# --max-time 到点自退，下一分钟再起（顺带吃到新代码）。不带参数 = 实例 1（兼容旧 cron 与 18 脚本的调用）。
# 实例 chat 只处理对话（队列 ai-chat），1～4 先处理对话再处理长任务：长任务占满时用户说话也有人接（契约 product/37）。
n="\${1:-1}"
[[ "\$n" =~ ^([1-4]|chat)\$ ]] || exit 2
lock=$JDY2_ROOT/run/ai-worker.lock
[[ "\$n" == 1 ]] || lock=$JDY2_ROOT/run/ai-worker-\$n.lock
queue=ai-chat,default
[[ "\$n" == chat ]] && queue=ai-chat
exec flock -n "\$lock" \\
  /usr/bin/php -d memory_limit=768M $AI_ROOT/artisan queue:work database --sleep=2 --queue=\$queue --tries=1 --timeout=1800 --max-jobs=50 --max-time=3500 \\
  >> $JDY2_LOG/ai-worker.log 2>&1
EOF
chmod 755 "$worker"
cron="/etc/cron.d/jdy2-ai-worker"; guard_path "$cron"
{
  echo "# jdy2（5174）AI 微服务队列 worker —— 每分钟确保 $AI_WORKERS 个在跑（flock 每实例一把锁）。由 08-ai-service.sh 生成，别手改。现网 jdy-ai-worker(systemd) 与此无关。"
  echo "SHELL=/bin/bash"
  echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
  echo "CRON_TZ=Asia/Shanghai"
  for i in $(seq 1 "$AI_WORKERS"); do echo "* * * * * $RUN_USER $worker $i"; done
  echo "* * * * * $RUN_USER $worker chat"
} | cron_filter > "$cron"
chmod 644 "$cron"
# AI 鼠标搭建的过期明细（契约 product/37）：每天 03:40，留 AI_CUBE_KEEP_DAYS 天
cube_cron="/etc/cron.d/jdy2-ai-cube-prune"; guard_path "$cube_cron"
{
  echo "# jdy2（5174）AI 搭建步骤、凭证、事件明细清理。由 08-ai-service.sh 生成，别手改。"
  echo "SHELL=/bin/bash"
  echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
  echo "CRON_TZ=Asia/Shanghai"
  echo "40 3 * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh ai-cube-prune -k 75 -- flock -n -E 75 $JDY2_ROOT/run/ai-cube-prune.lock /usr/bin/php $AI_ROOT/artisan ai:cube-prune >> $JDY2_LOG/ai-cube-prune.log 2>&1"
  # 每 5 分钟巡查：发起人已经没权限（授权行没了、离开企业、账号停用）的搭建停下置为结束；和 03:40 那条共用锁，撞上就跳过一轮
  echo "*/5 * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh ai-cube-sweep -k 75 -- flock -n -E 75 $JDY2_ROOT/run/ai-cube-prune.lock /usr/bin/php $AI_ROOT/artisan ai:cube-prune --sweep >> $JDY2_LOG/ai-cube-prune.log 2>&1"
} | cron_filter > "$cube_cron"
chmod 644 "$cube_cron"
ensure_run_lock ai-cube-prune.lock
touch "$JDY2_LOG/ai-cube-prune.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/ai-cube-prune.log"
# 附件定期清理（XA · RA P2-8）：每天 03:20 删超过保留期的附件文件与记录、所属会话已删的附件；flock 防重入
prune_cron="/etc/cron.d/jdy2-ai-attachments-prune"; guard_path "$prune_cron"
{
  echo "# jdy2（5174）AI 生成附件定期清理（保留期 AI_ATTACH_RETENTION_DAYS）。由 08-ai-service.sh 生成，别手改。"
  echo "SHELL=/bin/bash"
  echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
  echo "CRON_TZ=Asia/Shanghai"
  echo "20 3 * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh ai-attachments-prune -k 75 -- flock -n -E 75 $JDY2_ROOT/run/ai-attachments-prune.lock /usr/bin/php $AI_ROOT/artisan ai:attachments-prune >> $JDY2_LOG/ai-attachments-prune.log 2>&1"
} | cron_filter > "$prune_cron"
chmod 644 "$prune_cron"
ensure_run_lock ai-attachments-prune.lock
touch "$JDY2_LOG/ai-attachments-prune.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/ai-attachments-prune.log"
# jdy2-admin: FD4：jdy-log-client 的 outbox → log-service 每分钟投一次（本服务没有 schedule:run，单列一条；flock 防重入，锁被占那轮记「跳过」）
flush_cron="/etc/cron.d/jdy2-ai-log-flush"; guard_path "$flush_cron"
cron_filter > "$flush_cron" <<EOF
# jdy2 ai：审计 outbox → log-service，每分钟一次（由 08-ai-service.sh 生成，别手改）
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh ai-log-flush -d $AI_ROOT -k 75 -- flock -n -E 75 $JDY2_ROOT/run/ai-log-flush.lock timeout -k 30 300 /usr/bin/php artisan jdy-log:flush --no-interaction >> $JDY2_LOG/ai-log-flush.log 2>&1
EOF
chmod 644 "$flush_cron"
ensure_run_lock ai-log-flush.lock
touch "$JDY2_LOG/ai-log-flush.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/ai-log-flush.log"
# 锁文件目录归 root（见 lib.sh 的 ensure_run_lock）：不再把 $JDY2_ROOT/run 的属主改回运行用户（root 的 cron 锁也在这个目录，
# 目录可写就能把锁换成软链）；运行用户要用的锁文件在这里预先建好。
ensure_run_lock ai-worker.lock
for i in $(seq 2 "$AI_WORKERS"); do ensure_run_lock "ai-worker-$i.lock"; done
ensure_run_lock ai-worker-chat.lock
# 处理进程的脚本已经认得 ai-chat 了，才让程序往这条队列派
set_env "$AI_ROOT/.env" AI_CHAT_QUEUE ai-chat
artisan "$AI_ROOT" optimize:clear >/dev/null
touch "$JDY2_LOG/ai-worker.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/ai-worker.log"
# 让在跑的 worker 跑完手上的任务后退出、换上新的 .env（retry_after 是 worker 启动时读进内存的；
# 新旧 worker 并存时，旧 worker 仍按 90 秒去抢新 worker 正在跑的任务，所以必须先让旧的退掉）。
# queue:restart 只是写一个时间戳；用运行用户执行，缓存文件的属主才对。
runuser -u $RUN_USER -- /usr/bin/php "$AI_ROOT/artisan" queue:restart --no-interaction </dev/null | tail -1
sleep 3
# 立刻拉一次，不等下一分钟；如果已有在跑的，flock 直接退出
for i in $(seq 1 "$AI_WORKERS") chat; do
  setsid -f runuser -u $RUN_USER -- "$worker" "$i" </dev/null >/dev/null 2>&1 || true
done
sleep 2

# ---- 6. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$AI_PORT/up") /health=$(http_code "http://127.0.0.1:$AI_PORT/health") meta=$(http_code "http://127.0.0.1:$AI_PORT/api/v1/ai/meta")"
log "小工具：表 ai_tools=$(mysql_jdy2 -N -e "SELECT COUNT(*) FROM $AI_DB.ai_tools" 2>/dev/null || echo '?') 看图=$(artisan "$AI_ROOT" tinker --execute 'echo config("tools.vision.provider")."/".(config("tools.vision_model") ?: "未配置");' 2>/dev/null | tail -1) OCR=$(grep -qE '^TENCENT_OCR_SECRET_ID=.+' "$f" && echo 已配 || echo 未配)"
log "worker：$( { pgrep -u $RUN_USER -f "$AI_ROOT/artisan queue:work" || true; } | wc -l) 个进程（默认队列预期 $AI_WORKERS 个，手上有长任务的旧 worker 会等它跑完再换）；DB_QUEUE_RETRY_AFTER=$(grep -E '^DB_QUEUE_RETRY_AFTER=' "$f" | cut -d= -f2)"
log "网关口令：$(grep -qE '^GATEWAY_INTERNAL_TOKEN=.+' "$f" && echo 已配 || echo 未配) 强制=$(grep -E '^GATEWAY_TOKEN_ENFORCE=' "$f" | cut -d= -f2)"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  ai 9113 /up=$(http_code http://127.0.0.1:9113/up)  jdy-ai-worker=$(systemctl is-active jdy-ai-worker)"
echo JDY2_08_DONE
