#!/usr/bin/env bash
# 03：8 个后端应用 —— .env、composer install（缺 vendor 的）、key:generate、migrate、结构性 seed、storage:link。幂等。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码（数据库机、入口机跳过）
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

LOCAL() { echo "http://127.0.0.1:$1"; }   # 上游留的占位地址（9201 / 9205 / 9208 / 9211 没有服务）仍用它
# jdy2-multihost: 服务地址按拓扑取（lib.sh 的 svc_url）；单机都是 http://127.0.0.1:<端口>，和原来一样
P_GW=$(svc_url gateway 8081); P_FORMS=$(svc_url forms 9202); P_WF=$(svc_url workflow 9203); P_RULES=$(svc_url rules 9204)
P_USERS=$(svc_url users 9206); P_COMPANY=$(svc_url company 9207); P_DF=$(svc_url datafactory 9210); P_PRINT=$(svc_url print 9212)
P_OSS=$(svc_url oss 9209)
# 上游 2026-10-29 9a87983b 起：users-service 登录选企业改走 company-service GET /api/v1/internal/companies/{id}/summary，
# 两边必须共享同一个 INTERNAL_SERVICE_TOKEN（空值一律 401 → 登录页企业名退化成「公司 #id」）。只存 jdy2.conf 与两个 .env。
ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN
# oss 取原文件（合同附件）的口令：上游两边的代码里有同一个写死的默认值，不配就等于公开。随机生成一次，网关和 oss 写同一个值。
ensure_conf_secret JDY2_OSS_RAW_TOKEN
# 代开账号（管理员新增的成员等）的初始密码：平台方约定为 123456，首次登录强制改密。jdy2.conf 里已有值的以那边为准。
grep -qE '^JDY2_PROVISION_PASSWORD=.+' "$JDY2_CONF" || printf 'JDY2_PROVISION_PASSWORD=%s\n' 123456 >> "$JDY2_CONF"
JDY2_PROVISION_PASSWORD=$(grep -E '^JDY2_PROVISION_PASSWORD=' "$JDY2_CONF" | tail -1 | cut -d= -f2-)

common_env() {   # <envfile> <name> <port> <dbsuffix>
  local f="$1" name="$2" port="$3" db="${DB_PREFIX}$4"
  guard_db "$db"
  # 不分测试 / 正式，一律 production 口径：出错不把堆栈、路径、SQL 返回给浏览器（测试环境同样挂在公网域名上）。
  # APP_ENV 不是 local 时，上游的无鉴权测试路由 /api/v1/tenant-tests/* 也不会注册。要临时看堆栈，查各服务 storage/logs。
  set_env "$f" APP_ENV production
  set_env "$f" APP_DEBUG false
  set_env "$f" LOG_LEVEL info
  set_env "$f" APP_URL "http://127.0.0.1:$port"
  set_env "$f" LOG_CHANNEL daily
  set_env "$f" LOG_DAILY_DAYS 30   # jdy2-admin: FD3（A3 §3 日志留 30 天）
  set_env "$f" DB_CONNECTION mysql
  set_env "$f" DB_HOST "$(db_host)"
  set_env "$f" DB_PORT 3306
  set_env "$f" DB_DATABASE "$db"
  set_env "$f" DB_USERNAME "$DB_USER"
  set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
  set_env "$f" CACHE_STORE file
  cache_env "$f" "$name"   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
  set_env "$f" SESSION_DRIVER file
  set_env "$f" QUEUE_CONNECTION sync
  set_env "$f" NACOS_REGISTER_ENABLED false
  set_env "$f" NACOS_SERVER_ADDR ""
  set_env "$f" NACOS_SERVICE_IP 127.0.0.1
  set_env "$f" NACOS_SERVICE_PORT "$port"
  set_env "$f" SERVICE_PORT "$port"
  set_env "$f" SERVICE_HOST 127.0.0.1
}

app_env() {   # <name> <envfile>
  local name="$1" f="$2"
  case "$name" in
    gateway)
      set_env "$f" APP_URL "$PUBLIC_BASE"
      set_env "$f" OSS_PUBLIC_URL "$PUBLIC_BASE"
      set_env "$f" MICROSERVICES_MODE microservices
      set_env "$f" ATOMIC_MODE remote
      set_env "$f" ATOMIC_METADATA_URL "$(LOCAL 9201)"
      set_env "$f" ATOMIC_FORMS_URL "$P_FORMS"
      set_env "$f" ATOMIC_WORKFLOW_URL "$P_WF"
      set_env "$f" ATOMIC_RULES_URL "$P_RULES"
      set_env "$f" ATOMIC_ORCHESTRATION_URL "$(LOCAL 9205)"
      set_env "$f" ATOMIC_USERS_URL "$P_USERS"
      set_env "$f" ATOMIC_COMPANY_URL "$P_COMPANY"
      set_env "$f" ATOMIC_ORDERS_URL "$(LOCAL 9208)"
      set_env "$f" ATOMIC_OSS_URL "$P_OSS"
      set_env "$f" ATOMIC_DATAFACTORY_URL "$P_DF"
      set_env "$f" ATOMIC_EDITION_URL "$(LOCAL 9211)"
      set_env "$f" ATOMIC_PRINT_URL "$P_PRINT"
      set_env "$f" MONGODB_DSN "mongodb://$(mongo_host):27017"
      set_env "$f" MONGODB_HOST "$(mongo_host)"
      set_env "$f" MONGODB_PORT 27017
      set_env "$f" MONGODB_DATABASE "$MONGO_DB"
      set_env "$f" TENANT_DB_ENABLED false
      set_env "$f" TENANT_DB_AUTO_PROVISION true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      set_env "$f" MOCK_DESIGNER_USER_ENABLED false
      set_env "$f" OSS_DEFAULT_DRIVER local
      set_env "$f" OSS_LOCAL_DISK public
      grep -qE '^CRON_CALLBACK_SECRET=.+' "$f" || set_env "$f" CRON_CALLBACK_SECRET "$(openssl rand -hex 16)"
      set_env "$f" OSS_RAW_TOKEN "$JDY2_OSS_RAW_TOKEN"
      # 跨域白名单（网关 overlay 的 config/cors.php 读）：jdy2.conf 写了 JDY2_CORS_ORIGINS（逗号分隔）才收紧；不写保持不限制。
      # 不替人默认收紧：有哪些别的站点在用浏览器直接调本站接口，脚本不知道。apply-overlay.sh 里是同一口径。
      if [[ -n "${JDY2_CORS_ORIGINS:-}" ]]; then set_env "$f" CORS_ALLOWED_ORIGINS "$JDY2_CORS_ORIGINS"; fi
      # 上游公开注册 / 找回密码的开关（网关 overlay 读）。**没写就是 off**，不再因为填了短信宝账号自动打开（XS / RS P1-2）：
      # 上游的找回密码会回「手机号未注册」（可批量枚举）、改完不吊销旧 token；短信登录 / 短信找回密码走 users-service 的新接口，
      # 由 JDY2_SMS_LOGIN / JDY2_SMS_RESET_PASSWORD 管，和这个开关无关。要开上游自助注册只能在 jdy2.conf 显式写 JDY2_PUBLIC_SMS_FLOWS=on。
      local sms_flows="${JDY2_PUBLIC_SMS_FLOWS:-off}"
      [[ "$sms_flows" == on || "$sms_flows" == off ]] || die "JDY2_PUBLIC_SMS_FLOWS 只能是 on 或 off"
      [[ "$sms_flows" == off ]] || warn "   JDY2_PUBLIC_SMS_FLOWS=on：上游公开注册 / 找回密码已打开（找回密码会暴露手机号是否注册、不吊销旧 token）。不是有意为之请改回 off 重跑"
      set_env "$f" AUTH_PUBLIC_SMS_FLOWS "$sms_flows"
      ;;
    users)
      set_env "$f" COMPANY_SERVICE_URL "$P_COMPANY"
      set_env "$f" COMPANY_SERVICE_TIMEOUT 10
      set_env "$f" COMPANY_SERVICE_PROVISION_TIMEOUT 60
      set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
      # 固定验证码一律不设（测试环境也不设）：有固定码时，知道手机号就能重置任何人的密码。
      # 短信走短信宝（上游 config/sms.php 只有这一个真发短信的驱动），账号来自 jdy2.conf 的
      # JDY2_SMS_BAO_USER / JDY2_SMS_BAO_PASSWORD（短信宝登录密码的 32 位小写 MD5）/ JDY2_SMS_BAO_SIGNATURE（可选）。
      # 没填就用 log：验证码只写进 users-service 的日志，没人收得到短信（管理员翻日志能注册第一个账号；06 建测试账号也是从日志里取）。
      set_env "$f" SMS_FIXED_CODE ""
      if [[ -n "${JDY2_SMS_BAO_USER:-}" && -n "${JDY2_SMS_BAO_PASSWORD:-}" ]]; then
        set_env "$f" SMS_DRIVER smsbao
        set_env "$f" SMS_BAO_USER "$JDY2_SMS_BAO_USER"
        set_env "$f" SMS_BAO_PASSWORD "$JDY2_SMS_BAO_PASSWORD"
        if [[ -n "${JDY2_SMS_BAO_SIGNATURE:-}" ]]; then set_env "$f" SMS_BAO_SIGNATURE "$JDY2_SMS_BAO_SIGNATURE"; fi
      else
        set_env "$f" SMS_DRIVER log
        warn "   jdy2.conf 没填 JDY2_SMS_BAO_USER / JDY2_SMS_BAO_PASSWORD：短信验证码只写日志、不真发（短信登录 / 找回密码接口回「短信服务未开通」）"
      fi
      # 短信验证码登录 / 短信找回密码（SL 包）的两个总开关：jdy2.conf 写了才写，不写保留 .env 现有值（代码默认 false）
      if [[ -n "${JDY2_SMS_LOGIN:-}" ]]; then
        [[ "$JDY2_SMS_LOGIN" == true || "$JDY2_SMS_LOGIN" == false ]] || die "JDY2_SMS_LOGIN 只能是 true 或 false"
        set_env "$f" JDY2_SMS_LOGIN "$JDY2_SMS_LOGIN"
      fi
      if [[ -n "${JDY2_SMS_RESET_PASSWORD:-}" ]]; then
        [[ "$JDY2_SMS_RESET_PASSWORD" == true || "$JDY2_SMS_RESET_PASSWORD" == false ]] || die "JDY2_SMS_RESET_PASSWORD 只能是 true 或 false"
        set_env "$f" JDY2_SMS_RESET_PASSWORD "$JDY2_SMS_RESET_PASSWORD"
      fi
      set_env "$f" DEFAULT_PROVISION_PASSWORD "$JDY2_PROVISION_PASSWORD"
      # 登录 token 的有效期（分钟）：jdy2.conf 写了 JDY2_TOKEN_TTL_MINUTES 才改，不写保持上游默认（30 天）
      if [[ -n "${JDY2_TOKEN_TTL_MINUTES:-}" ]]; then
        [[ "$JDY2_TOKEN_TTL_MINUTES" =~ ^[0-9]+$ ]] || die "JDY2_TOKEN_TTL_MINUTES 要是整数（分钟）"
        set_env "$f" SANCTUM_EXPIRATION_MINUTES "$JDY2_TOKEN_TTL_MINUTES"
      fi
      # 微信开放平台网站应用（扫码登录 / 绑定）：jdy2.conf 没填就不写，保留 .env 现有值
      if [[ -n "${JDY2_WECHAT_OPEN_APP_ID:-}" ]]; then set_env "$f" WECHAT_OPEN_APP_ID "$JDY2_WECHAT_OPEN_APP_ID"; fi
      if [[ -n "${JDY2_WECHAT_OPEN_APP_SECRET:-}" ]]; then set_env "$f" WECHAT_OPEN_APP_SECRET "$JDY2_WECHAT_OPEN_APP_SECRET"; fi
      ;;
    company)
      set_env "$f" USERS_SERVICE_URL "$P_USERS"
      set_env "$f" RULES_SERVICE_URL "$P_RULES"
      set_env "$f" PLATFORM_BACKEND_URL "$P_GW"
      # 微信域名校验 / 回调的公网基址：必须是填进微信后台的域名（https://…），不能用内网 127.0.0.1:8081。
      # 页面拼出的校验地址是 {base}/MP_verify_xxx.txt；Nginx 根路径再转到网关 /api/v1/weixin/domain-verify/file/。
      set_env "$f" WEIXIN_DOMAIN_VERIFY_BASE_URL "$PUBLIC_BASE"
      set_env "$f" WEIXIN_CALLBACK_BASE_URL "$PUBLIC_BASE"
      weixin_write_env "$f"
      set_env "$f" OSS_PUBLIC_URL "$PUBLIC_BASE"
      set_env "$f" PLATFORM_COMPANY_ID 1
      set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      set_env "$f" TENANT_MYSQL_TEMPLATE_CONNECTION mysql
      set_env "$f" TENANT_MONGODB_ENABLED false
      set_env "$f" MONGODB_HOST "$(mongo_host)"
      set_env "$f" MONGODB_PORT 27017
      ;;
    forms)
      set_env "$f" WORKFLOW_SERVICE_URL "$P_WF"
      set_env "$f" ATOMIC_WORKFLOW_URL "$P_WF"
      set_env "$f" ATOMIC_COMPANY_URL "$P_COMPANY"
      set_env "$f" TENANT_DB_ENABLED true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      # 表单提交后给消息中心推送是在同一个 php-fpm 进程里同步发的，上游默认等 20 秒；消息中心一慢就把 forms 池占满。降到 5 秒。
      set_env "$f" CRONTAB_TIMEOUT "${JDY2_FORMS_PUSH_TIMEOUT:-5}"
      ;;
    workflow)
      set_env "$f" TENANT_DB_ENABLED true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      ;;
    rules) ;;
    oss)
      # 文件落本地 public 盘；access_url = OSS_PUBLIC_URL/storage/<key>，由 5174 前端站 location ^~ /storage/ 直出（见 04）
      set_env "$f" OSS_PUBLIC_URL "$PUBLIC_BASE"
      set_env "$f" OSS_DEFAULT_DRIVER local
      set_env "$f" OSS_LOCAL_DISK public
      set_env "$f" FILESYSTEM_DISK local
      # 取原文件的口令和网关写同一个随机值（见本文件开头）；不再依赖代码里的默认值
      set_env "$f" OSS_RAW_TOKEN "$JDY2_OSS_RAW_TOKEN"
      ;;
    print)
      set_env "$f" ATOMIC_FORMS_URL "$P_FORMS"
      set_env "$f" ATOMIC_COMPANY_URL "$P_COMPANY"
      set_env "$f" TENANT_DB_ENABLED true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      # 打印模板正文存 Mongo（库名 = 租户库名 jdy2_company_N，与现网 company_N 不同库）；关了会 503，AI 发布打印模板也会失败
      set_env "$f" TENANT_MONGODB_ENABLED true
      set_env "$f" MONGODB_HOST "$(mongo_host)"
      ;;
    datafactory)
      set_env "$f" ATOMIC_COMPANY_URL "$P_COMPANY"
      set_env "$f" ATOMIC_FORMS_URL "$P_FORMS"
      set_env "$f" ATOMIC_OSS_URL "$P_OSS"
      set_env "$f" TENANT_DB_ENABLED true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      set_env "$f" CRON_SYNC_ENABLED false
      set_env "$f" DF_REQUIRE_COMPANY_HEADER false
      set_env "$f" MONGODB_HOST "$(mongo_host)"
      set_env "$f" MONGODB_DF_DATABASE "${DB_PREFIX}newcube_datafactory"
      set_env "$f" REDIS_HOST "$(redis_host)"
      ;;
  esac
}

composer_install() {   # <root>
  local root="$1"
  # 上游把 vendor 的一部分提交进了仓库（不完整，autoload 会炸），所以不管有没有 vendor 都跑一次 composer install，按 lock 补齐
  echo "   composer install ..."
  if ! (cd "$root" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5); then
    warn "   composer 直连失败，切阿里镜像重试"
    composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
    (cd "$root" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
  fi
  (cd "$root" && php -r 'require "vendor/autoload.php"; echo "   autoload OK\n";') || die "composer install 失败：$root"
}

seed_for() {   # <name> <root>
  local name="$1" root="$2"
  case "$name" in
    gateway)
      artisan "$root" db:seed --class=PlatformMenuTemplateSeeder --force
      artisan "$root" db:seed --class=PlatformPermDomainSeeder --force ;;
    rules)   artisan "$root" db:seed --class=PlanSeeder --force ;;
    print)   artisan "$root" db:seed --class=PrintTemplatePresetSeeder --force ;;
  esac
}

setup_one() {   # name port path dbsuffix maxc mem
  local name="$1" port="$2" path="$3" dbsfx="$4"
  local root="$JDY2_BE/$path" f
  f="$root/.env"
  # ONLY_APP=oss ./03-backend.sh → 只处理一个应用（新增服务首次部署用，省得 8 个 composer install 都跑一遍）
  if [[ -n "${ONLY_APP:-}" && "$name" != "$ONLY_APP" ]]; then return 0; fi
  log "== $name  ($path  :$port  ${DB_PREFIX}$dbsfx)"
  [[ -f "$root/artisan" ]] || die "不是 Laravel 目录：$root"
  [[ -f "$f" ]] || cp "$root/.env.example" "$f"
  common_env "$f" "$name" "$port" "$dbsfx"
  app_env "$name" "$f"
  composer_install "$root"
  fix_vendor_links "$root"
  mkdir -p "$root/storage/logs" "$root/storage/framework/"{cache,sessions,views} "$root/bootstrap/cache"
  fix_runtime_perms "$root"   # 属组 = 运行组、组可写、去掉 other 位（原先是 a+rwX，会把 harden.sh 收紧的权限放开）
  if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$root" key:generate --force >/dev/null; echo "   APP_KEY 已生成"; fi
  artisan "$root" optimize:clear >/dev/null
  echo "   migrate ..."
  if artisan "$root" migrate --force > "$JDY2_LOG/migrate-$name.log" 2>&1; then
    grep -E 'DONE|Nothing' "$JDY2_LOG/migrate-$name.log" | tail -2
    seed_for "$name" "$root" 2>&1 | tail -3 || { warn "   seed 失败：$name（见日志）"; FAILED+=("$name:seed"); }
  else
    warn "   migrate 失败：$name（详见 $JDY2_LOG/migrate-$name.log）"
    grep -m1 -A3 'FAIL' "$JDY2_LOG/migrate-$name.log" || true
    FAILED+=("$name:migrate")
  fi
  if [[ "$name" == gateway || "$name" == oss ]]; then artisan "$root" storage:link 2>&1 | tail -1 || true; fi
  fix_runtime_perms "$root"   # migrate / storage:link 是 root 跑的，新建的文件再归一遍
  # .env 里有库口令和内部口令：640 root:运行组（新建的 .env 是 cp 出来的 644）
  chown "root:$RUN_GROUP" "$f"; chmod 640 "$f"
  echo "   表数: $(mysql_jdy2 -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_PREFIX}$dbsfx'")"
}

FAILED=()
each_app setup_one
# 取原文件的口令必须网关和文件服务两边一样。ONLY_APP=oss（17 就是这么调的）时上面只处理了 oss，
# 而口令可能是这一轮刚生成的：网关那一份不跟着写，原文件就全是 403，直到有人跑 apply-overlay。所以不管 ONLY_APP 是什么都两边补齐。
for _f in "$JDY2_BE/backend/.env" "$JDY2_BE/services/oss-service/.env"; do
  [[ -f "$_f" ]] && set_env "$_f" OSS_RAW_TOKEN "$JDY2_OSS_RAW_TOKEN"
done
# 同理，代开账号的初始密码可能是这一轮刚生成的
[[ -f "$JDY2_BE/services/users-service/.env" ]] && set_env "$JDY2_BE/services/users-service/.env" DEFAULT_PROVISION_PASSWORD "$JDY2_PROVISION_PASSWORD"
log "跑完 $(date '+%F %T')；失败项：${FAILED[*]:-无}"
# 有迁移 / 填充失败时退出码非 0（原先照样打印 DONE 退出 0，调用它的 17 和人都看不出来）
if (( ${#FAILED[@]} )); then
  warn "有失败项，退出码 1：${FAILED[*]}"
  exit 1
fi
echo JDY2_03_DONE
