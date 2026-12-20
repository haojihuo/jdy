#!/usr/bin/env bash
# 把 AI 接入的 overlay 叠到上游代码上（幂等；每次 git reset --hard 之后都要重跑）。
#   /opt/jdy2/bin/apply-overlay.sh            # 后端 + 前端
#   /opt/jdy2/bin/apply-overlay.sh backend    # 只叠网关
#   /opt/jdy2/bin/apply-overlay.sh frontend   # 只叠前端（不装依赖、不构建）
#   /opt/jdy2/bin/apply-overlay.sh backend-files   # 只写 .env、叠后端文件和补丁（update.sh 在 reset 之后立刻用，见该函数注释）
#   /opt/jdy2/bin/apply-overlay.sh --check    # 只检查锚点还在不在，不写
#
# overlay 目录：/opt/jdy2/overlay/{newcube,vueweb}/ 是整文件新增（rsync 叠上去），
#               /opt/jdy2/overlay/patch-upstream.mjs + patches.d/*.mjs 是对上游文件的锚点式小改动（见各文件头部清单）。
# 2026-12 审计后：do_backend 末尾调 do_backend_audit —— 写各服务的服务间口令和强制开关、刷自动加载和缓存、做各修复包要求的自检。
#   自检分两档：结构性的（补丁标记、路由、语法）不过就 die，update.sh 会回退；行为探测（curl）不过只告警，
#   因为它依赖服务当时的状态。口令相关的探测在强制开关关着时也能过：关着时只查「带口令能通」，开着才查「不带口令被拒」。
# 只写 /opt/jdy2/newcube、/opt/jdy2/vueweb；现网 /opt/jdy 一个字节不碰。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码

OVERLAY=$JDY2_ROOT/overlay
PATCHER=$OVERLAY/patch-upstream.mjs
[[ -f "$PATCHER" ]] || die "缺 $PATCHER（先 push overlay）"

WHAT="${1:-all}"
CHECK=""
[[ "$WHAT" == "--check" ]] && { WHAT=all; CHECK=--check; }

# 只叠文件和补丁，不跑 composer / artisan / 自检。update.sh 在 git reset 之后立刻调它：
# reset 会把上游文件里的补丁全部冲掉（守卫 Provider 的注册行也在里面），越早叠回去，「没有守卫」的时间越短。
do_backend_files() {
  guard_path "$JDY2_BE"
  audit_write_env
  rsync -a "$OVERLAY/newcube/" "$JDY2_BE/"
  node "$PATCHER" --newcube "$JDY2_BE"
  log "overlay/backend-files：文件和补丁已叠上（没有刷自动加载、没有自检；随后要跑一次完整的 backend）"
}

do_backend() {
  guard_path "$JDY2_BE"
  if [[ -z "$CHECK" ]]; then
    audit_write_env          # 先写口令和开关，再让新代码落盘
    rsync -a "$OVERLAY/newcube/" "$JDY2_BE/"
    log "overlay/backend：已复制 $(find "$OVERLAY/newcube" -type f | wc -l) 个新文件到 $JDY2_BE"
  fi
  node "$PATCHER" --newcube "$JDY2_BE" $CHECK
  [[ -n "$CHECK" ]] && return 0
  # 网关 .env：AI 服务地址 + 内部令牌（令牌只存在 /opt/jdy2/jdy2.conf 与两个 .env 里）
  load_conf
  [[ -n "${JDY2_AI_INTERNAL_TOKEN:-}" ]] || die "$JDY2_CONF 里没有 JDY2_AI_INTERNAL_TOKEN（先跑 08-ai-service.sh）"
  local env="$JDY2_BE/backend/.env"
  set_env "$env" ATOMIC_AI_URL "$(svc_url ai "${JDY2_AI_PORT:-9213}")"
  set_env "$env" AI_INTERNAL_TOKEN "$JDY2_AI_INTERNAL_TOKEN"
  set_env "$env" AI_HIDE_MANAGED_FROM_CUBE "${JDY2_AI_HIDE_MANAGED:-true}"
  # WebOffice 微服务（09-weboffice-service.sh）：网关 /api/v1/weboffice/* 透传目标
  set_env "$env" ATOMIC_WEBOFFICE_URL "$(svc_url weboffice "${JDY2_WEBOFFICE_PORT:-9214}")"
  # 写死系统控制面（10-hardsys.sh）：网关 /api/v1/hardsys/* 透传目标 + 桥接口令 + /users/menu 注入开关
  set_env "$env" ATOMIC_HARDSYS_URL "$(svc_url hardsys "${JDY2_HARDSYS_PORT:-9301}")"
  if [[ -n "${JDY2_HS_BRIDGE_TOKEN:-}" ]]; then
    set_env "$env" HS_BRIDGE_TOKEN "$JDY2_HS_BRIDGE_TOKEN"
  else
    warn "$JDY2_CONF 里没有 JDY2_HS_BRIDGE_TOKEN（还没跑 10-hardsys.sh？）：网关→控制面暂不带桥接口令"
  fi
  set_env "$env" HS_MENU_INJECT "${JDY2_HS_MENU_INJECT:-true}"
  # 问卷微服务（11-survey-service.sh）：网关 /api/v1/survey/* 与公开 /api/v1/survey-public/* 透传目标 + 菜单注入开关
  set_env "$env" ATOMIC_SURVEY_URL "$(svc_url survey "${JDY2_SURVEY_PORT:-9215}")"
  set_env "$env" SURVEY_MENU_INJECT "${JDY2_SURVEY_MENU_INJECT:-true}"
  # 身份桥（12-bridge-service.sh）：网关套餐中心 / 只读守卫查「企业是否绑定普惠智巡 + TENANT_PLAN 快照」（契约 v1.2 §4.5）
  if [[ -n "${JDY2_BRIDGE_INTERNAL_TOKEN:-}" ]]; then
    set_env "$env" ATOMIC_BRIDGE_URL "$(svc_url bridge "${JDY2_BRIDGE_PORT:-9216}")"
    set_env "$env" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
    set_env "$env" BRIDGE_PLAN_LOCK_ENFORCE "${JDY2_BRIDGE_PLAN_LOCK_ENFORCE:-true}"
  fi
  # 微信小程序能力桥（MpBridgeServiceProvider）：小程序码 / 订阅消息 / openid 绑定。AppSecret 只从 jdy2.conf 来，
  # 用户没填 JDY2_MP_APPSECRET 时路由照常注册、接口回 503 MP_NOT_CONFIGURED，小程序端静默降级。
  # AppID 只从 jdy2.conf 来（原先这里有一个写死的默认 AppID：没填时会悄悄用别人的小程序）
  set_env "$env" MP_APPID "${JDY2_MP_APPID:-}"
  set_env "$env" MP_APPSECRET "${JDY2_MP_APPSECRET:-}"
  set_env "$env" MP_ENV_VERSION "${JDY2_MP_ENV_VERSION:-trial}"
  local mp_tmpl="${JDY2_MP_SUBSCRIBE_TEMPLATES:-}"; [[ -n "$mp_tmpl" ]] || mp_tmpl='{}'
  echo "$mp_tmpl" | php -r 'exit(is_array(json_decode(stream_get_contents(STDIN), true)) ? 0 : 1);' || die "JDY2_MP_SUBSCRIBE_TEMPLATES 不是合法 JSON 对象（形如 {\"survey_result\":\"模板id\",\"message\":\"模板id\"}）"
  [[ "$mp_tmpl" != *"'"* ]] || die "JDY2_MP_SUBSCRIBE_TEMPLATES 里不能有单引号（它在 .env 里要用单引号包起来）"
  set_env "$env" MP_SUBSCRIBE_TEMPLATES "'$mp_tmpl'"      # .env 里单引号包起来，JSON 的双引号才不被 dotenv 吃掉
  [[ -n "${JDY2_MP_APPID:-}" && -n "${JDY2_MP_APPSECRET:-}" ]] || warn "$JDY2_CONF 里没有 JDY2_MP_APPID / JDY2_MP_APPSECRET：小程序码 / 订阅消息接口会回 503（填好后重跑本脚本即可）"
  # 单据生成微服务（21-docgen-service.sh）：网关 /api/v1/docgen/* 转发目标 + 内部口令。没装时不写，转发回 503 DOCGEN_NOT_CONFIGURED。
  if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" ]]; then
    set_env "$env" ATOMIC_DOCGEN_URL "$(svc_url docgen "${JDY2_DOCGEN_PORT:-9223}")"
    set_env "$env" DOCGEN_INTERNAL_TOKEN "$JDY2_DOCGEN_INTERNAL_TOKEN"
  fi
  # 自定义页面微服务（22-page-service.sh）：网关 /api/v1/pages* 转发目标 + 内部口令。没装时不写，转发回 503 PAGE_NOT_CONFIGURED。
  if [[ -n "${JDY2_PAGE_INTERNAL_TOKEN:-}" ]]; then
    set_env "$env" ATOMIC_PAGE_URL "$(svc_url page "${JDY2_PAGE_PORT:-9224}")"
    set_env "$env" PAGE_INTERNAL_TOKEN "$JDY2_PAGE_INTERNAL_TOKEN"
  fi
  (cd "$JDY2_BE/backend" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
  artisan "$JDY2_BE/backend" optimize:clear >/dev/null 2>&1 || true
  local n; n=$(artisan "$JDY2_BE/backend" route:list --path=ai-generator 2>/dev/null | grep -c 'ai-generator' || true)
  (( n >= 3 )) || die "网关里没看到 ai-generator 路由（providers.php 注入失败？）"
  local w; w=$(artisan "$JDY2_BE/backend" route:list --path=weboffice 2>/dev/null | grep -c 'weboffice' || true)
  (( w >= 1 )) || die "网关里没看到 weboffice 路由（WebOfficeBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  local h; h=$(artisan "$JDY2_BE/backend" route:list --path=hardsys 2>/dev/null | grep -c 'hardsys' || true)
  (( h >= 1 )) || die "网关里没看到 hardsys 路由（HardsysBridgeServiceProvider 没注册？）"
  local s; s=$(artisan "$JDY2_BE/backend" route:list --path=survey 2>/dev/null | grep -c 'survey' || true)
  (( s >= 2 )) || die "网关里没看到 survey / survey-public 路由（SurveyBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  local pc; pc=$(artisan "$JDY2_BE/backend" route:list --path=plan-center 2>/dev/null | grep -c 'plan-center/overview' || true)
  (( pc >= 1 )) || die "网关里没看到 plan-center/overview 路由（PlanCenterBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  local mpn; mpn=$(artisan "$JDY2_BE/backend" route:list --path=mp/ 2>/dev/null | grep -cE 'mp/(config|session|wxacode|subscribe|notify)' || true)
  (( mpn >= 5 )) || die "网关里只看到 $mpn 条 mp/* 路由（预期 5，MpBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  local dgr; dgr=$(artisan "$JDY2_BE/backend" route:list --path=docgen 2>/dev/null | grep -c 'api/v1/docgen' || true)
  (( dgr >= 1 )) || die "网关里没看到 docgen 路由（DocgenBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  log "overlay/backend：网关 ai-generator 路由 $n 条、weboffice 路由 $w 条、hardsys 路由 $h 条、survey 路由 $s 条、plan-center 路由 $pc 条、mp 路由 $mpn 条、docgen 路由 $dgr 条，OK"
  # 自定义页面：网关转发的两条路由（取数一条、其余一条），外加「多认一种栏目类型 custom_page」的两处白名单（网关、company-service）
  local pgr; pgr=$(artisan "$JDY2_BE/backend" route:list --path=pages 2>/dev/null | grep -c 'api/v1/pages' || true)
  (( pgr >= 2 )) || die "网关里只看到 $pgr 条 pages 路由（预期 2，PageBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  local pgf
  for pgf in "$JDY2_BE/backend/app/Http/Controllers/Api/V1/SystemColumnsEngineController.php" "$JDY2_BE/services/company-service/app/Models/Tenant/SystemColumn.php"; do
    grep -q "'custom_page'" "$pgf" || die "$pgf 里没有 custom_page 栏目类型（patch-upstream.mjs 第 20 组锚点失效？）"
    php -l "$pgf" >/dev/null 2>&1 || die "$pgf 语法检查失败"
  done
  log "overlay/backend：网关 pages 路由 $pgr 条，栏目类型 custom_page 两处白名单都在，OK"
  # 微信小程序：网关 AuthEngineController 三处 client 校验必须已放行 miniprogram（patch-upstream.mjs 片段替换）
  local aec="$JDY2_BE/backend/app/Http/Controllers/Api/V1/AuthEngineController.php"
  local mp; mp=$(grep -c "in:pc,h5,miniprogram'" "$aec" 2>/dev/null || true)
  (( mp >= 3 )) || die "网关 AuthEngineController 里 miniprogram client 放行只有 $mp 处（预期 3，patch-upstream.mjs 片段失效？）"
  php -l "$aec" >/dev/null 2>&1 || die "网关 AuthEngineController.php 语法检查失败"
  log "overlay/backend：网关 auth client 校验放行 miniprogram $mp 处，OK"

  # 上游 2026-10-29 9a87983b 起：GET /api/v1/companies/{id} 要用户 Bearer，users-service 登录选企业改走
  # GET /api/v1/internal/companies/{id}/summary，头 X-Internal-Service-Token 必须等于两边 .env 的 INTERNAL_SERVICE_TOKEN，
  # 空值一律 401 → 登录页企业名退化成「公司 #id」（2026-11-05 5174 实际踩到）。.env 不在 git 里，reset 不会丢，但新装 / 漏写时这里兜底。
  ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN
  local svc
  for svc in users-service company-service; do
    [[ -f "$JDY2_BE/services/$svc/.env" ]] && set_env "$JDY2_BE/services/$svc/.env" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
  done
  # ai-service 报告封面取企业名也走这个内部接口（CompanyProbe::companyName）
  if [[ -f "$JDY2_ROOT/ai-service/.env" ]]; then
    set_env "$JDY2_ROOT/ai-service/.env" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
    artisan "$JDY2_ROOT/ai-service" optimize:clear >/dev/null 2>&1 || true
  fi

  # 套餐中心：company-service 的 GET /api/v1/internal/plan-center/usage（BridgeCompanyServiceProvider 注册，与身份桥无关，始终检查）
  local compsvc="$JDY2_BE/services/company-service"
  if [[ -f "$compsvc/.env" ]]; then
    (cd "$compsvc" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
    artisan "$compsvc" optimize:clear >/dev/null 2>&1 || true
    local u; u=$(artisan "$compsvc" route:list --path=internal/plan-center 2>/dev/null | grep -c 'plan-center/usage' || true)
    (( u >= 1 )) || die "company-service 里没看到 internal/plan-center/usage 路由（BridgeCompanyServiceProvider 注入失败？）"
    log "overlay/backend：company-service plan-center usage 路由 $u 条，OK"
    # 内部摘要接口带口令必须 200（上游老版本没有这条路由时是 404，也放行）
    # 口令头经 printf（内建）从 stdin 交给 curl 的 -H @-，不进 curl 的进程参数
    local sm; sm=$(printf 'X-Internal-Service-Token: %s\n' "$JDY2_INTERNAL_SERVICE_TOKEN" |
      curl -s -m 5 -o /dev/null -w '%{http_code}' -H @- \
      "http://127.0.0.1:9207/api/v1/internal/companies/1/summary" || true)
    case "$sm" in
      200) log "overlay/backend：company-service internal/companies/1/summary 带 INTERNAL_SERVICE_TOKEN → 200，OK" ;;
      404) log "overlay/backend：上游还没有 internal/companies/{id}/summary（老版本），跳过" ;;
      *)   warn "company-service internal/companies/1/summary 带口令回 $sm（预期 200）：登录页企业名会变成「公司 #id」，查两边 .env 的 INTERNAL_SERVICE_TOKEN" ;;
    esac
  fi

  # 单据生成：forms-service 叠了内部建单入口（DocgenFormsServiceProvider + DocgenInternalController + 占位表），
  # 并在 FormInstanceService::store 上打了两处锚点（多一个可选参数 $readonlyMode，公开入口不传、行为不变）。
  # 两处锚点必须都在：只打上一处的话内部入口会把只读字段照样剔掉，控制器自己也会拒绝（503 DOCGEN_PATCH_MISSING）。
  local forms="$JDY2_BE/services/forms-service"
  local fis="$forms/app/Domain/Forms/FormInstanceService.php"
  if [[ -f "$fis" ]]; then
    grep -q 'jdy2-overlay: docgen readonly mode (param)' "$fis" || die "forms-service FormInstanceService::store 上没看到 docgen 的参数锚点（patch-upstream.mjs 锚点失效？）"
    grep -q 'jdy2-overlay: docgen readonly mode (use)' "$fis" || die "forms-service FormInstanceService::store 上没看到 docgen 的调用锚点（patch-upstream.mjs 锚点失效？）"
    php -l "$fis" >/dev/null 2>&1 || die "forms-service FormInstanceService.php 语法检查失败（锚点插入位置不对？）"
    php -l "$forms/app/Http/Controllers/DocgenInternalController.php" >/dev/null 2>&1 || die "forms-service DocgenInternalController.php 语法检查失败"
    if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" && -f "$forms/.env" ]]; then
      set_env "$forms/.env" DOCGEN_INTERNAL_TOKEN "$JDY2_DOCGEN_INTERNAL_TOKEN"
    fi
    (cd "$forms" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
    artisan "$forms" optimize:clear >/dev/null 2>&1 || true
    # 只跑这一个迁移文件（占位表建在 forms-service 的主库里），上游别的迁移不在这里动
    artisan "$forms" migrate --force --path=database/migrations/2026_12_04_000001_create_docgen_idempotency_table.php >/dev/null 2>&1 \
      || die "forms-service 的 docgen_idempotency 表没建成"
    chown -R $RUN_USER:$RUN_GROUP "$forms/storage" "$forms/bootstrap/cache" 2>/dev/null || true   # root 跑 artisan 可能新建了日志文件
    local dfr; dfr=$(artisan "$forms" route:list --path=internal/docgen 2>/dev/null | grep -c 'internal/docgen/instances' || true)
    (( dfr >= 1 )) || die "forms-service 里没看到 internal/docgen/instances 路由（DocgenFormsServiceProvider 注入失败？）"
    # 不带口令必须 403；带口令、空请求体必须是 422（进到了校验这一步，说明口令两边一致）。口令头经 stdin 交给 curl，不进进程参数。
    local forms_port; forms_port=$(for line in "${APPS[@]}"; do set -- $line; [[ "$1" == forms ]] && echo "$2"; done; true)
    local no; no=$(curl -s -m 5 -o /dev/null -w '%{http_code}' -X POST "http://127.0.0.1:${forms_port:-9202}/api/v1/internal/docgen/instances" || true)
    [[ "$no" == 403 ]] || die "forms-service 内部建单入口不带口令回 $no（必须是 403）"
    if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" ]]; then
      local yes; yes=$(printf 'X-Docgen-Internal-Token: %s\n' "$JDY2_DOCGEN_INTERNAL_TOKEN" |
        curl -s -m 5 -o /dev/null -w '%{http_code}' -X POST -H @- -H 'Content-Type: application/json' -d '{}' \
        "http://127.0.0.1:${forms_port:-9202}/api/v1/internal/docgen/instances" || true)
      [[ "$yes" == 422 ]] || die "forms-service 内部建单入口带口令、空请求体回 $yes（预期 422）"
      log "overlay/backend：forms-service 内部建单入口 $dfr 条路由，不带口令 403、带口令空请求 422，OK"
    else
      log "overlay/backend：forms-service 内部建单入口已叠上；jdy2.conf 没有 JDY2_DOCGEN_INTERNAL_TOKEN（还没跑 21-docgen-service.sh），入口关闭"
    fi

    # 单据生成的回写入口（DocgenWritebackController + App\Docgen\DocgenRecordWriter，都是新文件，上游文件不动）。
    # 它只用上游的公开方法；「字段是不是只读」照上游 FormReadonlyValueGuard 的三个私有方法各写了一份——
    # 上游改了这三个方法，这里的判断就可能和页面保存时不一致（回写进去的值被用户编辑盖掉，或者该拒的没拒），所以盯着它们的内容。
    if [[ -f "$forms/app/Docgen/DocgenRecordWriter.php" ]]; then
      php -l "$forms/app/Docgen/DocgenRecordWriter.php" >/dev/null 2>&1 || die "forms-service DocgenRecordWriter.php 语法检查失败"
      php -l "$forms/app/Http/Controllers/DocgenWritebackController.php" >/dev/null 2>&1 || die "forms-service DocgenWritebackController.php 语法检查失败"
      grep -q 'public function updateById(' "$forms/app/Infrastructure/Mongo/TenantMongoWriter.php" \
        && grep -q 'public function findOneById(' "$forms/app/Infrastructure/Mongo/TenantMongoWriter.php" \
        || die "forms-service TenantMongoWriter 里没有 updateById / findOneById（上游改了？回写入口要跟着改）"
      local m; for m in formDefinitions formInstancesIndex mongoFormInstances mongoFormSchemas; do
        grep -q "public function $m(" "$forms/app/Services/Tenant/AppObjectNames.php" || die "forms-service AppObjectNames 里没有 $m（上游改了？回写入口要跟着改）"
      done
      local guard="$forms/app/Domain/Forms/FormReadonlyValueGuard.php" fn want got
      for fn in \
        isEffectivelyReadonly:9442099a7aa8c930e1255646f0ff551cf7d4e12cdcb31d8e68ba54d9f5e6b0b9 \
        hasSubformAncestor:ebacced63582c4e12288e4c2755c2358bff68b3da409df6f0950100feddbb4a7 \
        isFormulaField:8a40d820e310cb8f9ca18a3f6df87c822681bdfff4aebf3d07d1c9bd8247a240; do
        want="${fn#*:}"; fn="${fn%%:*}"
        got=$(awk -v fn="private function $fn(" 'index($0, fn){f=1} f{print} f&&/^    }\r?$/{exit}' "$guard" 2>/dev/null | tr -d ' \t\r\n' | sha256sum | cut -c1-64)
        [[ "$got" == "$want" ]] || die "forms-service FormReadonlyValueGuard::$fn 和回写入口照着写的那一版不一样了（上游改了只读的判断）：对着新的改 overlay 的 DocgenRecordWriter，再更新这里的校验值"
      done
      local wfr; wfr=$(artisan "$forms" route:list --path=internal/docgen 2>/dev/null | grep -c 'internal/docgen/instances/fields' || true)
      (( wfr >= 1 )) || die "forms-service 里没看到 internal/docgen/instances/fields 路由（DocgenFormsServiceProvider 没更新？）"
      local wno; wno=$(curl -s -m 5 -o /dev/null -w '%{http_code}' -X PATCH "http://127.0.0.1:${forms_port:-9202}/api/v1/internal/docgen/instances/fields" || true)
      [[ "$wno" == 403 ]] || die "forms-service 内部回写入口不带口令回 $wno（必须是 403）"
      if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" ]]; then
        local wyes; wyes=$(printf 'X-Docgen-Internal-Token: %s\n' "$JDY2_DOCGEN_INTERNAL_TOKEN" |
          curl -s -m 5 -o /dev/null -w '%{http_code}' -X PATCH -H @- -H 'Content-Type: application/json' -d '{}' \
          "http://127.0.0.1:${forms_port:-9202}/api/v1/internal/docgen/instances/fields" || true)
        [[ "$wyes" == 422 ]] || die "forms-service 内部回写入口带口令、空请求体回 $wyes（预期 422）"
      fi
      log "overlay/backend：forms-service 内部回写入口在，不带口令 403，上游只读判断没变，OK"
      # 并单的「跟随来源」：按来源标识列改子表的行（同一个 DocgenRecordWriter 里的 patchRows，新入口，上游文件不动）。
      if grep -q 'public function patchRows(' "$forms/app/Docgen/DocgenRecordWriter.php"; then
        grep -q 'public function mongoFormInstanceLines(' "$forms/app/Services/Tenant/AppObjectNames.php" \
          || die "forms-service AppObjectNames 里没有 mongoFormInstanceLines（上游改了？改子表行的入口要跟着改）"
        local rfr; rfr=$(artisan "$forms" route:list --path=internal/docgen 2>/dev/null | grep -c 'internal/docgen/instances/rows' || true)
        (( rfr >= 1 )) || die "forms-service 里没看到 internal/docgen/instances/rows 路由（DocgenFormsServiceProvider 没更新？）"
        local rno; rno=$(curl -s -m 5 -o /dev/null -w '%{http_code}' -X PATCH "http://127.0.0.1:${forms_port:-9202}/api/v1/internal/docgen/instances/rows" || true)
        [[ "$rno" == 403 ]] || die "forms-service 内部改行入口不带口令回 $rno（必须是 403）"
        if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" ]]; then
          local ryes; ryes=$(printf 'X-Docgen-Internal-Token: %s\n' "$JDY2_DOCGEN_INTERNAL_TOKEN" |
            curl -s -m 5 -o /dev/null -w '%{http_code}' -X PATCH -H @- -H 'Content-Type: application/json' -d '{}' \
            "http://127.0.0.1:${forms_port:-9202}/api/v1/internal/docgen/instances/rows" || true)
          [[ "$ryes" == 422 ]] || die "forms-service 内部改行入口带口令、空请求体回 $ryes（预期 422）"
        fi
        log "overlay/backend：forms-service 内部改行入口在，不带口令 403，OK"
      fi
    fi
  fi

  # 单据生成：company-service 的「目标栏目只能由程序生成」（DocgenCompanyServiceProvider + 全局中间件 DocgenCreateLock + 锁表）。
  # 上游文件只动 providers.php 一行；effective-access 的 can_create 在出口改，控制器和路由都不动。
  if [[ -f "$compsvc/.env" && -f "$compsvc/app/Providers/DocgenCompanyServiceProvider.php" ]]; then
    grep -q 'DocgenCompanyServiceProvider' "$compsvc/bootstrap/providers.php" || die "company-service providers.php 里没有 DocgenCompanyServiceProvider（patch-upstream.mjs 锚点失效？）"
    local dgf
    for dgf in Providers/DocgenCompanyServiceProvider.php Http/Middleware/DocgenCreateLock.php Http/Middleware/RequireDocgenToken.php Http/Controllers/DocgenColumnLocksController.php; do
      php -l "$compsvc/app/$dgf" >/dev/null 2>&1 || die "company-service $dgf 语法检查失败"
    done
    if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" ]]; then
      set_env "$compsvc/.env" DOCGEN_INTERNAL_TOKEN "$JDY2_DOCGEN_INTERNAL_TOKEN"
    fi
    (cd "$compsvc" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
    artisan "$compsvc" optimize:clear >/dev/null 2>&1 || true
    # 只跑这一个迁移文件（锁表建在 company-service 的主库里），上游别的迁移不在这里动
    artisan "$compsvc" migrate --force --path=database/migrations/2026_12_05_000001_create_docgen_column_locks_table.php >/dev/null 2>&1 \
      || die "company-service 的 docgen_column_locks 表没建成"
    chown -R $RUN_USER:$RUN_GROUP "$compsvc/storage" "$compsvc/bootstrap/cache" 2>/dev/null || true
    local dcl; dcl=$(artisan "$compsvc" route:list --path=internal/docgen 2>/dev/null | grep -c 'internal/docgen/column-locks' || true)
    (( dcl >= 2 )) || die "company-service 里只看到 $dcl 条 internal/docgen/column-locks 路由（预期 2，DocgenCompanyServiceProvider 注入失败？）"
    local comp_port; comp_port=$(for line in "${APPS[@]}"; do set -- $line; [[ "$1" == company ]] && echo "$2"; done; true)
    local cno; cno=$(curl -s -m 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:${comp_port:-9207}/api/v1/internal/docgen/column-locks?company_id=1" || true)
    [[ "$cno" == 403 ]] || die "company-service 锁表接口不带口令回 $cno（必须是 403）"
    if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" ]]; then
      local cyes; cyes=$(printf 'X-Docgen-Internal-Token: %s\n' "$JDY2_DOCGEN_INTERNAL_TOKEN" |
        curl -s -m 5 -o /dev/null -w '%{http_code}' -H @- "http://127.0.0.1:${comp_port:-9207}/api/v1/internal/docgen/column-locks?company_id=1" || true)
      [[ "$cyes" == 200 ]] || die "company-service 锁表接口带口令回 $cyes（预期 200）"
      log "overlay/backend：company-service 锁表接口 $dcl 条路由，不带口令 403、带口令 200，OK"
    else
      log "overlay/backend：company-service 的 DocgenCreateLock 已叠上；jdy2.conf 没有 JDY2_DOCGEN_INTERNAL_TOKEN，同步接口关闭（锁表为空，不影响任何栏目）"
    fi
    # 现有接口回归：没有锁的栏目照旧（这里只看接口还通，不看内容）
    local up; up=$(curl -s -m 10 -o /dev/null -w '%{http_code}' "http://127.0.0.1:${comp_port:-9207}/up" || true)
    [[ "$up" == 200 ]] || die "company-service /up 回 $up（DocgenCreateLock 挂成全局中间件后服务起不来？）"
  fi

  # 单据生成：workflow-service 的「最近结束的流程」只读内部入口（DocgenWorkflowServiceProvider + 控制器 + 口令中间件）。
  # 上游文件只动 providers.php 一行；审批引擎、路由、表结构都不动，这个入口不写库。
  local wfsvc="$JDY2_BE/services/workflow-service"
  if [[ -f "$wfsvc/.env" && -f "$wfsvc/app/Providers/DocgenWorkflowServiceProvider.php" ]]; then
    grep -q 'DocgenWorkflowServiceProvider' "$wfsvc/bootstrap/providers.php" || die "workflow-service providers.php 里没有 DocgenWorkflowServiceProvider（patch-upstream.mjs 锚点失效？）"
    local dwf
    for dwf in Providers/DocgenWorkflowServiceProvider.php Http/Middleware/RequireDocgenToken.php Http/Controllers/DocgenFinishedInstancesController.php; do
      php -l "$wfsvc/app/$dwf" >/dev/null 2>&1 || die "workflow-service $dwf 语法检查失败"
    done
    # 控制器用到的上游类和方法必须还在（上游改了名这里先停下，不带着坏的入口上线）
    grep -q 'public static function instancesTable' "$wfsvc/app/Domain/Workflow/Runtime/ApprovalRuntimeSchema.php" \
      || die "workflow-service ApprovalRuntimeSchema::instancesTable 不在了（上游改了？DocgenFinishedInstancesController 要跟着改）"
    grep -q 'public function configureMysql' "$wfsvc/app/Services/Tenant/TenantConnectionManager.php" \
      || die "workflow-service TenantConnectionManager::configureMysql 不在了（上游改了？DocgenFinishedInstancesController 要跟着改）"
    # 发起人又是当前节点审批人时，审批详情要带上可改字段（patch-upstream.mjs 在 scopeToViewer 里加的那一段）
    local wrt="$wfsvc/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php"
    grep -q 'jdy2-overlay: initiator editable fields' "$wrt" || die "workflow-service ApprovalRuntimeService::scopeToViewer 上没看到发起人可改字段那一段（patch-upstream.mjs 锚点失效？）"
    php -l "$wrt" >/dev/null 2>&1 || die "workflow-service ApprovalRuntimeService.php 语法检查失败"
    if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" ]]; then
      set_env "$wfsvc/.env" DOCGEN_INTERNAL_TOKEN "$JDY2_DOCGEN_INTERNAL_TOKEN"
    fi
    (cd "$wfsvc" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
    artisan "$wfsvc" optimize:clear >/dev/null 2>&1 || true
    chown -R $RUN_USER:$RUN_GROUP "$wfsvc/storage" "$wfsvc/bootstrap/cache" 2>/dev/null || true
    local dwr; dwr=$(artisan "$wfsvc" route:list --path=internal/docgen 2>/dev/null | grep -c 'internal/docgen/finished-instances' || true)
    (( dwr >= 1 )) || die "workflow-service 里没看到 internal/docgen/finished-instances 路由（DocgenWorkflowServiceProvider 注入失败？）"
    local wf_port; wf_port=$(for line in "${APPS[@]}"; do set -- $line; [[ "$1" == workflow ]] && echo "$2"; done; true)
    local wfq="http://127.0.0.1:${wf_port:-9203}/api/v1/internal/docgen/finished-instances"
    local wno; wno=$(curl -s -m 5 -o /dev/null -w '%{http_code}' "$wfq?company_id=1&system_id=1&column_ids=1&statuses=approved&lookback=60" || true)
    [[ "$wno" == 403 ]] || die "workflow-service 的 finished-instances 不带口令回 $wno（必须是 403）"
    if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" ]]; then
      # 带口令、不带参数必须是 422（进到了校验这一步，说明口令两边一致）
      local wyes; wyes=$(printf 'X-Docgen-Internal-Token: %s\n' "$JDY2_DOCGEN_INTERNAL_TOKEN" |
        curl -s -m 5 -o /dev/null -w '%{http_code}' -H @- "$wfq" || true)
      [[ "$wyes" == 422 ]] || die "workflow-service 的 finished-instances 带口令、不带参数回 $wyes（预期 422）"
      log "overlay/backend：workflow-service finished-instances $dwr 条路由，不带口令 403、带口令空参数 422，OK"
    else
      log "overlay/backend：workflow-service 的 finished-instances 已叠上；jdy2.conf 没有 JDY2_DOCGEN_INTERNAL_TOKEN，入口关闭"
    fi
    # 回写以后同步审批实例里存的那份单据内容（DocgenInstanceSnapshotController，新文件；只改 form_data 这一列，不动 updated_at）。
    if [[ -f "$wfsvc/app/Http/Controllers/DocgenInstanceSnapshotController.php" ]]; then
      php -l "$wfsvc/app/Http/Controllers/DocgenInstanceSnapshotController.php" >/dev/null 2>&1 || die "workflow-service DocgenInstanceSnapshotController.php 语法检查失败"
      local wsq="http://127.0.0.1:${wf_port:-9203}/api/v1/internal/docgen/instance-snapshots/fields"
      local wsr; wsr=$(artisan "$wfsvc" route:list --path=internal/docgen 2>/dev/null | grep -c 'internal/docgen/instance-snapshots/fields' || true)
      (( wsr >= 1 )) || die "workflow-service 里没看到 internal/docgen/instance-snapshots/fields 路由（DocgenWorkflowServiceProvider 没更新？）"
      local wsno; wsno=$(curl -s -m 5 -o /dev/null -w '%{http_code}' -X PATCH "$wsq" || true)
      [[ "$wsno" == 403 ]] || die "workflow-service 的 instance-snapshots 不带口令回 $wsno（必须是 403）"
      if [[ -n "${JDY2_DOCGEN_INTERNAL_TOKEN:-}" ]]; then
        local wsyes; wsyes=$(printf 'X-Docgen-Internal-Token: %s\n' "$JDY2_DOCGEN_INTERNAL_TOKEN" |
          curl -s -m 5 -o /dev/null -w '%{http_code}' -X PATCH -H @- -H 'Content-Type: application/json' -d '{}' "$wsq" || true)
        [[ "$wsyes" == 422 ]] || die "workflow-service 的 instance-snapshots 带口令、空请求体回 $wsyes（预期 422）"
      fi
      log "overlay/backend：workflow-service 同步审批实例内容的入口在，不带口令 403，OK"
    fi
    local wup; wup=$(curl -s -m 10 -o /dev/null -w '%{http_code}' "http://127.0.0.1:${wf_port:-9203}/up" || true)
    [[ "$wup" == 200 ]] || die "workflow-service /up 回 $wup（加了 DocgenWorkflowServiceProvider 后服务起不来？）"
  fi

  # 微信小程序：users-service AuthConstants::passwordAuthClients() 必须已放行 miniprogram（patch-upstream.mjs 锚点），
  # 否则小程序账密登录 422「选中的client无效」。opcache 开了 validate_timestamps，改完文件无需 reload。
  local users="$JDY2_BE/services/users-service"
  local ac="$users/app/Domain/Auth/AuthConstants.php"
  if [[ -f "$ac" ]]; then
    grep -q 'jdy2-overlay: miniprogram password login' "$ac" || die "users-service AuthConstants 里没看到 miniprogram 白名单（patch-upstream.mjs 锚点失效？）"
    php -l "$ac" >/dev/null 2>&1 || die "users-service AuthConstants.php 语法检查失败（锚点插入位置不对？）"
    artisan "$users" optimize:clear >/dev/null 2>&1 || true
    log "overlay/backend：users-service 账密登录 client 白名单含 miniprogram，OK"
  fi

  # 身份桥（12-bridge-service.sh）：users-service 叠了 BridgeTokenServiceProvider（providers.php 锚点 + 新文件），
  # 要写内部口令、刷自动加载与缓存，并确认 POST /api/v1/internal/bridge/issue-token 在。bridge-service 没装时跳过。
  if [[ -n "${JDY2_BRIDGE_INTERNAL_TOKEN:-}" && -f "$users/.env" ]]; then
    set_env "$users/.env" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
    (cd "$users" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
    artisan "$users" optimize:clear >/dev/null 2>&1 || true
    local b; b=$(artisan "$users" route:list --path=internal/bridge 2>/dev/null | grep -c 'issue-token' || true)
    (( b >= 1 )) || die "users-service 里没看到 internal/bridge/issue-token 路由（BridgeTokenServiceProvider 注入失败？）"
    local p; p=$(artisan "$users" route:list --path=internal/bridge 2>/dev/null | grep -c 'provision-enterprise' || true)
    (( p >= 1 )) || die "users-service 里没看到 internal/bridge/provision-enterprise 路由（BridgeProvisionController 没叠上？）"
    log "overlay/backend：users-service issue-token 路由 $b 条、provision-enterprise 路由 $p 条，OK"
    # company-service：BridgeCompanyServiceProvider（providers.php 锚点 + 新文件）→ GET /api/v1/internal/bridge/companies（契约 v1.1 §4b 按名搜企业）
    local comp="$JDY2_BE/services/company-service"
    if [[ -f "$comp/.env" ]]; then
      set_env "$comp/.env" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
      (cd "$comp" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
      artisan "$comp" optimize:clear >/dev/null 2>&1 || true
      local c; c=$(artisan "$comp" route:list --path=internal/bridge 2>/dev/null | grep -c 'internal/bridge/companies' || true)
      (( c >= 1 )) || die "company-service 里没看到 internal/bridge/companies 路由（BridgeCompanyServiceProvider 注入失败？）"
      log "overlay/backend：company-service bridge companies 路由 $c 条，OK"
    fi
  else
    log "overlay/backend：jdy2.conf 没有 JDY2_BRIDGE_INTERNAL_TOKEN（还没跑 12-bridge-service.sh），跳过 users-service 桥接检查"
  fi

  do_backend_audit
  fpm_reload_after_backend
}

# 叠完后平滑 reload 一次 php-fpm（委托第二批 WK）：57 给 company / forms / print 新注册了 Provider，W3 给 users 加了中间件 / 命令。
# 各池开了 opcache.validate_timestamps（2 秒内看得到新文件），reload 是兜底：让常驻 worker 一定换上新的 providers.php 和自动加载表。
# php-fpm -t 不过就不 reload（只告警，现有进程照旧服务）；reload 是平滑的，不断连接。update.sh 之后还会再 reload 一次，重复无害。
fpm_reload_after_backend() {
  command -v php-fpm >/dev/null 2>&1 || { warn "overlay/backend：本机没有 php-fpm 命令，跳过 reload"; return 0; }
  if php-fpm -t >/dev/null 2>&1; then
    systemctl reload php-fpm && log "overlay/backend：php-fpm 已平滑 reload（company / forms / print / users 的新 Provider 生效）" \
      || warn "overlay/backend：systemctl reload php-fpm 没成功，请人手动 reload"
  else
    warn "overlay/backend：php-fpm -t 校验没过，没有 reload（新 Provider 靠 opcache 时间戳校验生效）；请人看一下 php-fpm -t"
  fi
}

# ======================== 2026-12 审计：各服务的口令 / 开关 / 自检 ========================
app_port() {   # app_port <名字> → 端口
  local want="$1" line
  for line in "${APPS[@]}"; do
    # shellcheck disable=SC2086
    set -- $line
    if [[ "$1" == "$want" ]]; then echo "$2"; return 0; fi
  done
  return 1
}
bool_conf() {   # bool_conf <值> <键名>：只接受 true / false
  case "$1" in true|false) echo "$1" ;; *) die "jdy2.conf 的 $2 只能是 true 或 false（现在是 $1）" ;; esac
}
need_marker() {   # need_marker <文件> <固定串> <最少几处> <说明>
  local f="$1" pat="$2" min="$3" what="$4" n
  [[ -f "$f" ]] || die "自检：缺文件 $f（$what）"
  n=$(grep -cF -- "$pat" "$f" || true)
  (( n >= min )) || die "自检：$what —— ${f#"$JDY2_BE"/} 里「$pat」只有 $n 处（至少 $min）。补丁锚点失效？"
}
need_route() {   # need_route <路由清单文本> <正则> <说明>
  grep -qE -- "$2" <<<"$1" || die "自检：$3 —— 路由清单里没有 $2"
}
php_lint() { php -l "$1" >/dev/null 2>&1 || die "自检：语法检查失败 $1"; }
# 行为探测：只告警不 die。probe <期望状态码（可写 200|404 这样的多个）> <说明> <curl 参数…>
AUDIT_WARN=0
probe() {
  local want="$1" what="$2" got; shift 2
  got=$(curl -s -m 8 -o /dev/null -w '%{http_code}' "$@" || true)
  if [[ "|$want|" == *"|$got|"* ]]; then return 0; fi
  warn "自检（行为）：$what —— 返回 $got，预期 $want"; AUDIT_WARN=$((AUDIT_WARN+1))
}
# 带服务间口令的探测：口令头从标准输入给 curl，不进进程参数
probe_tok() {
  local want="$1" what="$2" got; shift 2
  got=$(printf 'X-Internal-Service-Token: %s\n' "$JDY2_INTERNAL_SERVICE_TOKEN" | curl -s -m 8 -o /dev/null -w '%{http_code}' -H @- "$@" || true)
  if [[ "|$want|" == *"|$got|"* ]]; then return 0; fi
  warn "自检（行为）：$what —— 返回 $got，预期 $want"; AUDIT_WARN=$((AUDIT_WARN+1))
}
refresh_app() {   # 新增了 Provider / 中间件 / 配置文件的服务：刷自动加载和缓存，权限归位
  local root="$1"
  [[ -f "$root/artisan" ]] || return 0
  (cd "$root" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
  artisan "$root" optimize:clear >/dev/null 2>&1 || true
  fix_runtime_perms "$root"
}

# 写各服务 .env 里的口令和开关。**在叠代码之前调用**：D 包的代码没有 OSS_RAW_TOKEN 的默认值，代码先落盘、口令后写的话，
# 中间那段时间（composer、迁移、一串自检，任何一步失败都会停在那）合同附件和审批签名的原文件全是 403。
# 这些键旧代码要么本来就读（OSS_RAW_TOKEN、INTERNAL_SERVICE_TOKEN），要么不认识，先写进去没有副作用。
enf_int=false; enf_gw=false; enf_list=",,"
enf_for() { if [[ "$enf_int" == true || "$enf_list" == *",$1,"* ]]; then echo true; else echo false; fi; }
audit_write_env() {
  local gw="$JDY2_BE/backend" S="$JDY2_BE/services" env svc f
  local users="$S/users-service" company="$S/company-service" rules="$S/rules-service" forms="$S/forms-service"
  local workflow="$S/workflow-service" oss="$S/oss-service" print="$S/print-service" df="$S/datafactory-service"
  load_conf
  # ---- 1. 口令和开关（契约见 audit/00-修复计划.md 第 2 节）----
  ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN
  ensure_conf_secret JDY2_GATEWAY_INTERNAL_TOKEN      # 08 / 09 / 11 谁先跑谁生成；这里兜底，三边用的是同一个
  ensure_conf_secret JDY2_OSS_RAW_TOKEN               # D 包去掉了代码里的默认值：两边不写同一个随机值，合同附件、审批签名原文件一律 403
  enf_int=$(bool_conf "${JDY2_INTERNAL_TOKEN_ENFORCE:-false}" JDY2_INTERNAL_TOKEN_ENFORCE)
  enf_gw=$(bool_conf "${JDY2_GATEWAY_TOKEN_ENFORCE:-false}" JDY2_GATEWAY_TOKEN_ENFORCE)
  # 服务间口令的强制开关可以按服务分批打开：JDY2_INTERNAL_TOKEN_ENFORCE=true 是全部打开；
  # 还没到全开的时候，在 JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES 里列出先打开的服务（逗号分隔：
  # gateway users company rules forms workflow oss datafactory print）。哪些能先开、依据是什么，见 audit/上线手册.md 第 5 节。
  enf_list=",${JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES:-},"
  [[ "$enf_list" =~ ^,([a-z]+(,[a-z]+)*)?,$ ]] || die "JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES 写法不对（逗号分隔的服务名）"
  local tz="${JDY2_BUSINESS_TIMEZONE:-Asia/Shanghai}"
  [[ "$tz" =~ ^[A-Za-z_]+(/[A-Za-z_+-]+)*$ ]] || die "JDY2_BUSINESS_TIMEZONE 写法不对：$tz"

  # 网关
  env="$gw/.env"
  set_env "$env" GATEWAY_INTERNAL_TOKEN "$JDY2_GATEWAY_INTERNAL_TOKEN"     # 网关 → AI / 在线文档 / 问卷
  set_env "$env" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"     # 网关 → 上游各服务
  set_env "$env" INTERNAL_TOKEN_ENFORCE "$(enf_for gateway)"
  set_env "$env" OSS_RAW_TOKEN "$JDY2_OSS_RAW_TOKEN"
  # 平台后台 M1：「平台管理」按 10 个分组显示（false = 平铺，回滚用）
  set_env "$env" JDY2_PLATFORM_MENU_GROUPED "${JDY2_PLATFORM_MENU_GROUPED:-true}"
  # 网关 → 单据服务的入站口令（21 生成）；没有就不写，网关回退用旧的共用口令
  if [[ -n "${JDY2_DOCGEN_GATEWAY_TOKEN:-}" ]]; then set_env "$env" DOCGEN_GATEWAY_TOKEN "$JDY2_DOCGEN_GATEWAY_TOKEN"; fi
  # 跨域白名单：jdy2.conf 写了才收紧；不写保持原样（网关对空值的处理是不限制）
  if [[ -n "${JDY2_CORS_ORIGINS:-}" ]]; then set_env "$env" CORS_ALLOWED_ORIGINS "$JDY2_CORS_ORIGINS"; fi
  # 上游公开注册 / 找回密码：**没写就是 off**，填了短信宝也不自动打开（和 03-backend.sh 同一口径，XS / RS P1-2）
  local sms_flows="${JDY2_PUBLIC_SMS_FLOWS:-off}"
  [[ "$sms_flows" == on || "$sms_flows" == off ]] || die "JDY2_PUBLIC_SMS_FLOWS 只能是 on 或 off"
  set_env "$env" AUTH_PUBLIC_SMS_FLOWS "$sms_flows"
  sms_auth_write_env "$sms_flows"
  # 入口机 / CDN 的地址也要告诉网关，否则它看到的来源地址是那台机器
  if [[ -n "${JDY2_TRUSTED_PROXY:-}" ]]; then set_env "$env" JDY2_GW_TRUSTED_PROXIES "127.0.0.1,::1,$JDY2_TRUSTED_PROXY"; fi

  # 上游各服务：同一个服务间口令 + 同一个强制开关
  local sname
  for svc in "$users" "$company" "$rules" "$forms" "$workflow" "$oss" "$df" "$print"; do
    [[ -f "$svc/.env" ]] || continue
    sname=$(basename "$svc"); sname=${sname%-service}
    set_env "$svc/.env" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
    set_env "$svc/.env" INTERNAL_TOKEN_ENFORCE "$(enf_for "$sname")"
  done
  # XB2（RB2 P1-2）：沙箱撤销口（补丁 57）只认 installer 专用口令，只写 company / forms / print 三个服务（installer 那份由 25 写）。
  # 25 与这里谁先跑谁生成（ensure_conf_secret 幂等、不打印值）；四方一致性由 partner_b2_selfcheck 核对
  ensure_conf_secret JDY2_INSTALLER_UNDO_TOKEN 32
  for svc in "$company" "$forms" "$print"; do
    [[ -f "$svc/.env" ]] && set_env "$svc/.env" INSTALLER_UNDO_TOKEN "$JDY2_INSTALLER_UNDO_TOKEN"
  done
  if [[ -f "$users/.env" ]]; then
    set_env "$users/.env" GATEWAY_INTERNAL_URL "$(svc_url gateway "$GW_PORT")"     # 冻结 / 移除成员后通知网关立即作废鉴权缓存
    if [[ -n "${JDY2_TOKEN_TTL_MINUTES:-}" ]]; then
      [[ "$JDY2_TOKEN_TTL_MINUTES" =~ ^[0-9]+$ ]] || die "JDY2_TOKEN_TTL_MINUTES 要是整数（分钟）"
      set_env "$users/.env" SANCTUM_EXPIRATION_MINUTES "$JDY2_TOKEN_TTL_MINUTES"
    fi
    if [[ -n "${JDY2_TOKEN_IDLE_MINUTES:-}" ]]; then
      [[ "$JDY2_TOKEN_IDLE_MINUTES" =~ ^[0-9]+$ ]] || die "JDY2_TOKEN_IDLE_MINUTES 要是整数（分钟）"
      set_env "$users/.env" TOKEN_IDLE_MINUTES "$JDY2_TOKEN_IDLE_MINUTES"
    fi
    # 身份桥代建企业允许用的套餐：必须包含身份桥自己配的那个（JDY2_BRIDGE_PROVISION_PLAN_ID），否则「一键创建企业」回 422
    local plans="${JDY2_BRIDGE_ALLOWED_PLAN_IDS:-}"
    if [[ -n "${JDY2_BRIDGE_PROVISION_PLAN_ID:-}" && ",$plans," != *",${JDY2_BRIDGE_PROVISION_PLAN_ID},"* ]]; then plans="${plans:+$plans,}$JDY2_BRIDGE_PROVISION_PLAN_ID"; fi
    [[ -z "$plans" || "$plans" =~ ^[0-9]+(,[0-9]+)*$ ]] || die "JDY2_BRIDGE_ALLOWED_PLAN_IDS / JDY2_BRIDGE_PROVISION_PLAN_ID 要是套餐 id（逗号分隔的整数）"
    set_env "$users/.env" BRIDGE_ALLOWED_PLAN_IDS "$plans"
    # 代开账号的初始密码：为空或太弱时 users-service 会拒绝代开。这里只查，不改（值由 03 / 上线脚本第 5 步写）
    local pp; pp=$(grep -E '^DEFAULT_PROVISION_PASSWORD=' "$users/.env" | tail -1 | cut -d= -f2- || true)
    (( ${#pp} >= 6 )) || warn "users-service 的 DEFAULT_PROVISION_PASSWORD 为空或不到 6 位：按手机号给没注册的人开账号会被拒绝（跑 03-backend.sh 或上线脚本第 5 步）"
    pp=""
  fi
  [[ -f "$oss/.env" ]] && set_env "$oss/.env" OSS_RAW_TOKEN "$JDY2_OSS_RAW_TOKEN"
  # 公众号绑定向导（契约 product/31）：向导要给用户「服务器 IP」和「网页授权域名」，登录门要拿站点地址核对微信跳回的网址
  if [[ -f "$company/.env" ]]; then
    weixin_write_env "$company/.env"
    [[ -z "${JDY2_WEIXIN_EGRESS_IPS:-}" ]] || set_env "$gw/.env" JDY2_WEIXIN_EGRESS_IPS "${JDY2_WEIXIN_EGRESS_IPS//[[:space:]]/}"   # 上线准备页展示（product/32 C1）
    if [[ -n "${PUBLIC_BASE:-}" ]]; then
      set_env "$company/.env" WEIXIN_DOMAIN_VERIFY_BASE_URL "$PUBLIC_BASE"
      set_env "$company/.env" WEIXIN_CALLBACK_BASE_URL "$PUBLIC_BASE"
    fi
  fi
  if [[ -f "$forms/.env" ]]; then
    set_env "$forms/.env" CRONTAB_TIMEOUT "${JDY2_FORMS_PUSH_TIMEOUT:-5}"
    set_env "$forms/.env" JDY2_BUSINESS_TIMEZONE "$tz"       # 流水号的日期段、按日重置
    # 低代码第四波 Z1：Excel 导入导出开关，默认开；已有值（运维手动关掉的）不覆盖
    grep -qE '^FORMS_IMPORT_ENABLED=' "$forms/.env" || set_env "$forms/.env" FORMS_IMPORT_ENABLED true
    grep -qE '^FORMS_EXPORT_ENABLED=' "$forms/.env" || set_env "$forms/.env" FORMS_EXPORT_ENABLED true
  fi
  [[ -f "$df/.env" ]] && set_env "$df/.env" BUSINESS_TIMEZONE "$tz"   # 数据工厂公式 NOW()、自定义 cron。和上一行是 jdy2.conf 的同一个键

  # 可选开关的透传：jdy2.conf 里写了才写进 .env，不写就用各服务代码里的默认值（清单和默认值见 jdy2.conf.example）。
  #   · JDY2_GW_ 开头的键原名写进网关 .env（网关守卫的全部开关和阈值都是这个前缀）；
  #   · 下面表里的键：jdy2.conf 的 JDY2_<名字> → 对应服务 .env 的 <名字>。
  local k pt
  for k in $(compgen -v JDY2_GW_ || true); do
    [[ "$k" == JDY2_GW_LONG_PORT || "$k" == JDY2_GW_LONG_WORKERS || "$k" == JDY2_GW_TERMINATE || "$k" == JDY2_GW_TRUSTED_PROXIES ]] && continue   # 前三个是 04 的 nginx / 池参数；第四个上面已按 JDY2_TRUSTED_PROXY 写
    [[ -n "${!k}" ]] && set_env "$gw/.env" "$k" "${!k}"
  done
  # AI 鼠标搭建（product/37）：和 ai-service（08 脚本）同名开关，默认关
  set_env "$gw/.env" JDY2_AI_CUBE_BUILDER_ENABLED "${JDY2_AI_CUBE_BUILDER_ENABLED:-false}"
  # JDY2_FORMS_SCOPE_GUARD=off 会把表单的栏目权限守卫整个关掉（回到修复前：改个栏目参数就能读写别的栏目的数据），只能应急时短暂用
  [[ "${JDY2_FORMS_SCOPE_GUARD:-on}" != off ]] || warn "jdy2.conf 写了 JDY2_FORMS_SCOPE_GUARD=off：表单的栏目权限守卫已整个关闭，只应在应急时短暂使用，问题处理完立刻去掉"
  [[ "${JDY2_DF_DEBUG_ROUTES_ENABLED:-false}" != true ]] || warn "jdy2.conf 写了 JDY2_DF_DEBUG_ROUTES_ENABLED=true：数据工厂的调试接口已打开，线上不应该开"
  for pt in "$gw:OSS_OWNERSHIP_GUARD" "$gw:OSS_PURGE_ADMIN_ONLY" "$gw:DATAFACTORY_MENU_GUARD" "$gw:PRINT_WRITE_GUARD" "$gw:PRINT_READ_GUARD" "$gw:JDY2_FORMS_SCOPE_GUARD" \
            "$gw:DATAFACTORY_MEMBER_READ_EXEMPT" "$gw:OSS_PLATFORM_CERT_READ" "$gw:OSS_PLATFORM_CERT_DOMAINS" "$gw:OSS_PLATFORM_CERT_MENU_KEYS" "$gw:PLAN_CENTER_MENU_FOR_PLATFORM" \
            "$df:DF_DEBUG_ROUTES_ENABLED" \
            "$oss:OSS_UPLOAD_ALLOWED_EXTENSIONS" "$oss:OSS_UPLOAD_ALLOWLIST_ENFORCE" "$oss:OSS_UPLOAD_MAX_KB" "$oss:OSS_ENTERPRISE_QUOTA_MB" "$oss:OSS_QUOTA_ENFORCE" \
            "$print:PRINT_TEMPLATE_STRICT_KEYS" \
            "$df:DF_EXTERNAL_HOST_GUARD" "$df:DF_EXTERNAL_HOST_ALLOWLIST" "$df:DF_SCHEDULE_MIN_MINUTES" "$df:DF_RUN_STALE_SECONDS"; do
    svc=${pt%%:*}; k=${pt##*:}
    f="JDY2_${k#JDY2_}"
    [[ -f "$svc/.env" && -n "${!f:-}" ]] && set_env "$svc/.env" "$k" "${!f}"
  done

  customer_stats_write_env   # X3 / 契约 23 E4：customer-stats 独立统计口令（网关绝不持有）
  customer_ops_write_env     # FD5 / Y2：客户运维内部接口口令（company-service；网关绝不持有）
  billing_write_env
  partner_write_env
  market_write_env     # jdy2-market: MD

  log "overlay/audit：各服务 .env 的口令和开关已写（服务间口令强制：全局 $enf_int，单独打开「${JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES:-无}」；网关口令强制：$enf_gw）"
}

# ======================== customer-stats 独立统计口令（X3 / 契约 23 E4） ========================
# 16 个源服务的 customer-stats 只认 X-Customer-Stats-Token = JDY2_CUSTOMER_STATS_TOKEN（没配一律 403）；调用方只有 custops-service。
# 网关会给转发请求自动附带内部口令（FD3 P0），所以统计口令**网关绝不持有**：网关 .env 里出现这个键就删掉，出现这个值就停下。
# 自研服务（ai / page / survey / docgen / weboffice / billing / partner / market / installer）与 custops 也由各自脚本写（08…26、32），这里兜底同步；
# 开了配置缓存的重新缓存。幂等：set_env 有则替换、无则追加；不打印值。
customer_stats_write_env() {
  local S="$JDY2_BE/services" gwenv="$JDY2_BE/backend/.env" svc root line tmp keep wrote=1
  ensure_conf_secret JDY2_CUSTOMER_STATS_TOKEN 32
  [[ ${#JDY2_CUSTOMER_STATS_TOKEN} -ge 32 ]] || die "jdy2.conf 的 JDY2_CUSTOMER_STATS_TOKEN 太短（至少 32 位）"
  for svc in users company forms workflow oss datafactory print; do
    [[ -f "$S/$svc-service/.env" ]] && set_env "$S/$svc-service/.env" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
  done
  for svc in ai page survey docgen weboffice billing partner market installer custops; do
    root="$JDY2_ROOT/$svc-service"
    [[ -f "$root/.env" ]] || continue
    if [[ $svc == custops ]]; then
      set_env "$root/.env" CS_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
    else
      set_env "$root/.env" JDY2_CUSTOMER_STATS_TOKEN "$JDY2_CUSTOMER_STATS_TOKEN"
    fi
    if [[ -f "$root/bootstrap/cache/config.php" ]]; then
      artisan "$root" config:cache >/dev/null || warn "$svc-service config:cache 失败（统计口令要等下次缓存才生效）"
      fix_runtime_perms "$root"
    fi
  done
  # 网关：删掉任何 *CUSTOMER_STATS_TOKEN 键；任何键的值等于统计口令就停下（只用 bash 内建比较，不让值进子进程参数）
  if [[ -f "$gwenv" ]]; then
    keep=0
    while IFS= read -r line || [[ -n "$line" ]]; do
      [[ "$line" =~ ^#?[[:space:]]*[A-Z0-9_]*CUSTOMER_STATS_TOKEN= ]] && { keep=1; continue; }
      [[ "$line" == *=* && "${line#*=}" == "$JDY2_CUSTOMER_STATS_TOKEN" ]] && die "网关 .env 里有个键的值就是 customer-stats 统计口令（${line%%=*}）：网关绝不能持有它，请改掉这个键后重跑"
    done < "$gwenv"
    if (( keep )); then
      tmp=$(mktemp "$gwenv.XXXXXX") || die "网关 .env 临时文件建不了"
      if chmod --reference="$gwenv" "$tmp" && chown --reference="$gwenv" "$tmp" &&
         while IFS= read -r line || [[ -n "$line" ]]; do
           [[ "$line" =~ ^#?[[:space:]]*[A-Z0-9_]*CUSTOMER_STATS_TOKEN= ]] && continue
           printf '%s\n' "$line" || { wrote=0; break; }
         done < "$gwenv" > "$tmp" && (( wrote )) && mv -f "$tmp" "$gwenv"; then
        warn "网关 .env 里有 *CUSTOMER_STATS_TOKEN 键，已删除（网关不持有统计口令）"
      else
        rm -f "$tmp"; die "网关 .env 里的 *CUSTOMER_STATS_TOKEN 键删不掉"
      fi
    fi
  fi
  log "customer-stats 统计口令：已写 7 个上游服务与已安装的自研服务 / custops；网关不持有"
}

# ======================== 客户运维内部接口口令（FD5 / 契约 24 Y2） ========================
# custops → company-service `api/v1/internal/customer-ops/*`（overlay + 补丁 94）只认 X-Custops-Ops-Token = JDY2_CUSTOPS_OPS_TOKEN（没配一律 503）。
# billing / partner 由 23 / 24 写，custops 由 32 写；这里写 company-service 并兜底同步已安装的 billing / partner。网关绝不持有（出现这个键就删不了也停下）。
customer_ops_write_env() {
  local S="$JDY2_BE/services" gwenv="$JDY2_BE/backend/.env" root
  ensure_conf_secret JDY2_CUSTOPS_OPS_TOKEN 32
  [[ ${#JDY2_CUSTOPS_OPS_TOKEN} -ge 32 ]] || die "jdy2.conf 的 JDY2_CUSTOPS_OPS_TOKEN 太短（至少 32 位）"
  [[ -f "$S/company-service/.env" ]] && set_env "$S/company-service/.env" JDY2_CUSTOPS_OPS_TOKEN "$JDY2_CUSTOPS_OPS_TOKEN"
  for root in "$JDY2_ROOT/billing-service" "$JDY2_ROOT/partner-service"; do
    [[ -f "$root/.env" ]] || continue
    set_env "$root/.env" JDY2_CUSTOPS_OPS_TOKEN "$JDY2_CUSTOPS_OPS_TOKEN"
    if [[ -f "$root/bootstrap/cache/config.php" ]]; then
      artisan "$root" config:cache >/dev/null || warn "$(basename "$root") config:cache 失败（客户运维口令要等下次缓存才生效）"
      fix_runtime_perms "$root"
    fi
  done
  if [[ -f "$gwenv" ]] && grep -qE '^#?[[:space:]]*[A-Z0-9_]*CUSTOPS_OPS_TOKEN=' "$gwenv"; then
    die "网关 .env 里有 *CUSTOPS_OPS_TOKEN 键：网关不能持有客户运维口令，请删掉后重跑"
  fi
  log "客户运维口令：已写 company-service 与已安装的 billing / partner；网关不持有"
}

# ======================== 套餐 · 钱包 · 支付（billing-service，契约 product/10；D 包） ========================
# 网关 .env：ATOMIC_BILLING_URL、BILLING_GATEWAY_TOKEN（转发口令）、BILLING_INTERNAL_TOKEN（读权益快照）、BILLING_ENFORCE（总开关）；
# C 包接入 billing 的上游服务（users / company / forms / oss / datafactory）：BILLING_URL、BILLING_INTERNAL_TOKEN。
# 自研的 ai / page / docgen / survey / weboffice 由 23-billing-service.sh 写，这里不管。
# 口令只从 jdy2.conf 读（23-billing-service.sh 生成），这里**绝不生成**：没有就整段跳过并告警（网关转发回 503、功能开关放行、
# 上游服务按各自的回落逻辑走），等装好 billing 再重跑本脚本。幂等：set_env 有则替换、无则追加。
billing_write_env() {
  local gw="$JDY2_BE/backend" S="$JDY2_BE/services" svc
  if [[ -z "${JDY2_BILLING_GATEWAY_TOKEN:-}" || -z "${JDY2_BILLING_INTERNAL_TOKEN:-}" ]]; then
    warn "$JDY2_CONF 里没有 JDY2_BILLING_GATEWAY_TOKEN / JDY2_BILLING_INTERNAL_TOKEN（还没跑 23-billing-service.sh？）：网关和上游服务的 billing 配置先不写，/api/v1/billing/* 会回 503"
    return 0
  fi
  local url; url=$(svc_url billing "${JDY2_BILLING_PORT:-9225}") || die "billing 的地址算不出来"
  local enf; enf=$(bool_conf "${JDY2_BILLING_ENFORCE:-true}" JDY2_BILLING_ENFORCE)
  set_env "$gw/.env" ATOMIC_BILLING_URL "$url"
  set_env "$gw/.env" BILLING_GATEWAY_TOKEN "$JDY2_BILLING_GATEWAY_TOKEN"
  set_env "$gw/.env" BILLING_INTERNAL_TOKEN "$JDY2_BILLING_INTERNAL_TOKEN"
  set_env "$gw/.env" BILLING_ENFORCE "$enf"
  for svc in users-service company-service forms-service oss-service datafactory-service; do
    [[ -f "$S/$svc/.env" ]] || continue
    set_env "$S/$svc/.env" BILLING_URL "$url"
    set_env "$S/$svc/.env" BILLING_INTERNAL_TOKEN "$JDY2_BILLING_INTERNAL_TOKEN"
  done
  log "overlay/billing：网关和上游服务的 billing 地址、口令已写（总开关 BILLING_ENFORCE=$enf）"
}

# billing 的自检：路由在不在是结构性的（D 包的新文件，不在就 die）；billing 通不通是行为探测（只告警）
billing_selfcheck() {
  local gw="$JDY2_BE/backend" rl f
  for f in app/Providers/BillingBridgeServiceProvider.php app/Http/Controllers/Api/V1/BillingBridgeController.php \
           app/Http/Middleware/EnforceBillingFeatures.php app/Http/Middleware/InjectBillingPlatformMenu.php app/Support/Jdy2/BillingContext.php; do
    php_lint "$gw/$f"
  done
  rl=$(artisan "$gw" route:list --path=api/v1 2>/dev/null || true)
  need_route "$rl" 'api/v1/billing/admin/\{path\?\}' "网关 billing 平台端转发（BillingBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  need_route "$rl" 'api/v1/billing/\{path\?\}' "网关 billing 企业端转发"
  need_route "$rl" 'api/v1/pay/notify/\{channel\}' "网关支付回调转发"
  if [[ -z "${JDY2_BILLING_GATEWAY_TOKEN:-}" ]]; then
    log "overlay/billing：路由在；jdy2.conf 没有 billing 口令，跳过行为探测"
    return 0
  fi
  local bp="${JDY2_BILLING_PORT:-9225}" gwu="http://127.0.0.1:$GW_PORT"
  probe 200 "billing-service：健康检查 /up" "http://127.0.0.1:$bp/up"
  # 网关口令对得上：带口令的 /billing/overview 不该是 403（没有登录态，billing 回 400 / 401 / 422 都算口令通了）；不带口令必须 403
  probe 403 "billing-service：不带网关口令被拒" -H 'Accept: application/json' "http://127.0.0.1:$bp/api/v1/billing/overview"
  local got; got=$(printf 'X-Billing-Gateway-Token: %s\n' "$JDY2_BILLING_GATEWAY_TOKEN" |
    curl -s -m 8 -o /dev/null -w '%{http_code}' -H @- -H 'Accept: application/json' -H 'X-Company-Id: 0' -H 'X-User-Id: 0' "http://127.0.0.1:$bp/api/v1/billing/overview" || true)
  [[ "$got" != 403 && "$got" != 000 ]] || { warn "自检（行为）：billing-service 带网关口令仍回 $got —— 网关 .env 的 BILLING_GATEWAY_TOKEN 与 billing 不一致或 billing 没起来"; AUDIT_WARN=$((AUDIT_WARN+1)); }
  probe 401 "网关：/api/v1/billing/* 不登录回 401" -H 'Accept: application/json' "$gwu/api/v1/billing/overview"
}

# ======================== 合作伙伴（partner-service，契约 product/13；I 包） ========================
# 网关 .env：ATOMIC_PARTNER_URL、PARTNER_GATEWAY_TOKEN（转发口令）、PARTNER_INTERNAL_TOKEN（菜单上下文 / 活跃上报）、
#   PARTNER_DELEGATION_ENABLED（= lib.sh 的 partner_delegation_effective：审计强制项没开齐就强制 false）；
# users-service .env：PARTNER_NOTIFY_TOKEN（内部通知短信接口的口令，和 crontab 站内信同一把）。
# K 包补：网关 PARTNER_SIGNAL_SALT（活跃打点带 ip/ua 加盐哈希）；users-service PARTNER_SERVICE_URL + PARTNER_INTERNAL_TOKEN（F：委托会话上报）；
#   forms-service PARTNER_INTERNAL_TOKEN（F：回滚内部口要同时带两把口令）。company 的 INTERNAL_SERVICE_TOKEN 由上面公共段写。
# 口令只从 jdy2.conf 读（24-partner-service.sh 生成），这里绝不生成：没有就跳过并告警（网关 /api/v1/partner/* 回 503，菜单只给服务商名录）。
partner_write_env() {
  local gw="$JDY2_BE/backend" users="$JDY2_BE/services/users-service" forms="$JDY2_BE/services/forms-service" dlg why
  if [[ -z "${JDY2_PARTNER_GATEWAY_TOKEN:-}" || -z "${JDY2_PARTNER_INTERNAL_TOKEN:-}" ]]; then
    warn "$JDY2_CONF 里没有 JDY2_PARTNER_GATEWAY_TOKEN / JDY2_PARTNER_INTERNAL_TOKEN（还没跑 24-partner-service.sh？）：网关的 partner 配置先不写，/api/v1/partner/* 会回 503"
    return 0
  fi
  dlg=$(partner_delegation_effective 2>/dev/null); why=$(partner_delegation_effective 2>&1 >/dev/null || true)
  [[ -z "$why" ]] || warn "JDY2_PARTNER_DELEGATION_ENABLED=true 但$why —— 网关按 false 写（代运营入口不开）"
  set_env "$gw/.env" ATOMIC_PARTNER_URL "$(svc_url partner "${JDY2_PARTNER_PORT:-9229}")"
  set_env "$gw/.env" PARTNER_GATEWAY_TOKEN "$JDY2_PARTNER_GATEWAY_TOKEN"
  set_env "$gw/.env" PARTNER_INTERNAL_TOKEN "$JDY2_PARTNER_INTERNAL_TOKEN"
  set_env "$gw/.env" PARTNER_DELEGATION_ENABLED "$dlg"
  # 盐为空 = 网关不带 ip/ua 哈希（未加盐的 IP 哈希能被穷举还原）；24 会生成
  set_env "$gw/.env" PARTNER_SIGNAL_SALT "${JDY2_PARTNER_SIGNAL_SALT:-}"
  [[ -n "${JDY2_PARTNER_SIGNAL_SALT:-}" ]] || warn "jdy2.conf 里没有 JDY2_PARTNER_SIGNAL_SALT（还没跑新版 24？）：活跃打点不带关联识别信号"
  if [[ -n "${JDY2_PARTNER_NOTIFY_TOKEN:-}" && -f "$users/.env" ]]; then
    set_env "$users/.env" PARTNER_NOTIFY_TOKEN "$JDY2_PARTNER_NOTIFY_TOKEN"
  fi
  if [[ -f "$users/.env" ]]; then
    set_env "$users/.env" PARTNER_SERVICE_URL "$(svc_url partner "${JDY2_PARTNER_PORT:-9229}")"
    set_env "$users/.env" PARTNER_INTERNAL_TOKEN "$JDY2_PARTNER_INTERNAL_TOKEN"
  fi
  [[ -f "$forms/.env" ]] && set_env "$forms/.env" PARTNER_INTERNAL_TOKEN "$JDY2_PARTNER_INTERNAL_TOKEN"
  log "overlay/partner：网关 partner 地址、口令已写（代运营 PARTNER_DELEGATION_ENABLED=$dlg）；users-service 通知短信口令$([[ -n "${JDY2_PARTNER_NOTIFY_TOKEN:-}" ]] && echo 已写 || echo 没有)"
}

# ======================== jdy2-market: MD —— 应用市场（market-service，契约 product/15；MG 交接单 §4 MD） ========================
# 网关 .env：ATOMIC_MARKET_URL、MARKET_GATEWAY_TOKEN（转发口令）、MARKET_INTERNAL_TOKEN（menu-context / runtime-snapshot / cache-bust）、
#   MARKET_LICENSE_ENFORCE（运行时闸门 off / shadow / on，首发 off）、MARKET_MENU_INJECT（菜单注入总开关，默认 true）；
#   可选（jdy2.conf 写了才写）：MARKET_SNAPSHOT_TTL / _STALE_TTL / _EMPTY_TTL、MARKET_READONLY_ACT_DAYS、MARKET_PLATFORM_VERSION、MARKET_SCHEMA_VERSION。
# datafactory / forms .env：DATAFACTORY_MARKET_TOKEN / FORMS_MARKET_TOKEN（installer 调它们市场口的专用口令；27 也写，同值）。
# 网关、datafactory、forms 都不开 config:cache（见 do_backend_audit），env 改完下一个请求就生效。
# 口令只从 jdy2.conf 读（26 / 27 生成），这里绝不生成：没有就跳过并告警（网关 /api/v1/market/* 回 503、菜单不下发）。
market_write_env() {
  local gw="$JDY2_BE/backend" S="$JDY2_BE/services" k v
  if [[ -z "${JDY2_MARKET_GATEWAY_TOKEN:-}" || -z "${JDY2_MARKET_INTERNAL_TOKEN:-}" ]]; then
    warn "$JDY2_CONF 里没有 JDY2_MARKET_GATEWAY_TOKEN / JDY2_MARKET_INTERNAL_TOKEN（还没跑 26-market-service.sh？）：网关的 market 配置先不写，/api/v1/market/* 回 503、不下发市场菜单"
    return 0
  fi
  local enf="${JDY2_MARKET_LICENSE_ENFORCE:-off}"
  case "$enf" in off|shadow|on) ;; *) die "JDY2_MARKET_LICENSE_ENFORCE 只能是 off / shadow / on（现在是 $enf）" ;; esac
  local menu; menu=$(bool_conf "${JDY2_MARKET_MENU_INJECT:-true}" JDY2_MARKET_MENU_INJECT)
  set_env "$gw/.env" ATOMIC_MARKET_URL "$(svc_url market "${JDY2_MARKET_PORT:-9226}")"
  set_env "$gw/.env" MARKET_GATEWAY_TOKEN "$JDY2_MARKET_GATEWAY_TOKEN"
  set_env "$gw/.env" MARKET_INTERNAL_TOKEN "$JDY2_MARKET_INTERNAL_TOKEN"
  set_env "$gw/.env" MARKET_LICENSE_ENFORCE "$enf"
  set_env "$gw/.env" MARKET_MENU_INJECT "$menu"
  for k in MARKET_SNAPSHOT_TTL MARKET_SNAPSHOT_STALE_TTL MARKET_SNAPSHOT_EMPTY_TTL MARKET_READONLY_ACT_DAYS MARKET_PLATFORM_VERSION MARKET_SCHEMA_VERSION; do
    v="JDY2_$k"; [[ -n "${!v:-}" ]] && set_env "$gw/.env" "$k" "${!v}"
  done
  [[ -f "$S/datafactory-service/.env" && -n "${JDY2_DATAFACTORY_MARKET_TOKEN:-}" ]] && set_env "$S/datafactory-service/.env" DATAFACTORY_MARKET_TOKEN "$JDY2_DATAFACTORY_MARKET_TOKEN"
  [[ -f "$S/forms-service/.env" && -n "${JDY2_FORMS_MARKET_TOKEN:-}" ]] && set_env "$S/forms-service/.env" FORMS_MARKET_TOKEN "$JDY2_FORMS_MARKET_TOKEN"
  [[ "$enf" == off ]] || warn "JDY2_MARKET_LICENSE_ENFORCE=$enf：运行时闸门已$([[ "$enf" == on ]] && echo 拦截 || echo 记日志)（首发应为 off，按 M3 §9.4 顺序由总控打开）"
  log "overlay/market：网关 market 地址、口令已写（闸门 $enf，菜单注入 $menu）；datafactory / forms 市场口令$([[ -n "${JDY2_FORMS_MARKET_TOKEN:-}" ]] && echo 已写 || echo '没有（27 还没跑）')"
}

# 市场的自检（MG 17 补丁头的绊线）：EnforceMarketLicense / InjectMarketMenus 真挂在 api 组和优先级表里、/api/v1/market/* 路由在
#   —— 结构性的，不过就 die（闸门没挂上 = 授权到期也照样能写）；Market* 新文件逐个过语法（审计那一轮的 lint 正则只认 Jdy2* / jdy2_*）。
# market 通不通、反代头能不能进内部口是行为探测，只告警。
market_selfcheck() {
  local gw="$JDY2_BE/backend" f out
  while IFS= read -r f; do
    [[ -f "$JDY2_BE/$f" ]] && php_lint "$JDY2_BE/$f"
  done < <(cd "$OVERLAY/newcube" && find . -name '*.php' \( -iname '*market*' -o -path '*/app/Market/*' \) | sed 's|^\./||' | sort -u)
  [[ -f "$gw/app/Providers/MarketBridgeServiceProvider.php" ]] || { log "overlay/market：网关里没有 MarketBridgeServiceProvider（这版 overlay 不含市场），跳过"; return 0; }
  need_marker "$gw/bootstrap/providers.php" 'jdy2-market: MG gateway provider' 1 "网关市场 Provider 已注册（17-market-gateway.mjs）"
  out=$(cd "$gw" && php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
    $r = $app->make(Illuminate\Routing\Router::class);
    $api = $r->getMiddlewareGroups()["api"] ?? [];
    $ok = in_array(App\Http\Middleware\EnforceMarketLicense::class, $api, true)
       && in_array(App\Http\Middleware\EnforceMarketLicense::class, $r->middlewarePriority, true)
       && in_array(App\Http\Middleware\InjectMarketMenus::class, $api, true) === (bool) config("jdy2_market.menu_inject", true)
       && $r->getRoutes()->match(Illuminate\Http\Request::create("/api/v1/market/home", "GET")) !== null;
    echo $ok ? "OK\n" : "MISSING\n"; exit($ok ? 0 : 1);' 2>&1 | tail -1 || true)
  [[ "$out" == OK ]] || die "自检：网关的应用市场闸门 / 菜单注入 / 转发路由没挂好（EnforceMarketLicense 必须在 api 组和 middlewarePriority 里）：$out"
  fix_runtime_perms "$gw"
  log "overlay/market：EnforceMarketLicense、InjectMarketMenus、/api/v1/market/* 路由都挂好了"
  if [[ -z "${JDY2_MARKET_GATEWAY_TOKEN:-}" ]]; then
    log "overlay/market：jdy2.conf 没有 market 口令，跳过行为探测"
    return 0
  fi
  local gwu="http://127.0.0.1:$GW_PORT" mp="${JDY2_MARKET_PORT:-9226}"
  [[ -f "$JDY2_ROOT/market-service/artisan" ]] && probe 200 "market-service：健康检查 /up" "http://127.0.0.1:$mp/up"
  probe 401 "网关：/api/v1/market/platform-info 不登录回 401" -H 'Accept: application/json' "$gwu/api/v1/market/platform-info"
  probe 404 "网关：cache-bust 带反代头回 404（只给本机 market 直连）" -X POST -H 'Accept: application/json' -H 'X-Forwarded-For: 203.0.113.1' "$gwu/api/v1/internal/market/cache-bust"
  probe 404 "网关：/api/v1/market/internal/* 不对外转发" -H 'Accept: application/json' "$gwu/api/v1/market/internal/menu-context"
}

# ======================== jdy2-promo: RP —— 服务商推广（PR2 网关链路；契约 product/19，交接单 promo-handoff/PR2.md、RP-review.md） ========================
# 结构性（不过就 die）：补丁 83 在网关 providers.php 注册了 Jdy2ReferralServiceProvider；新文件语法；中间件真在 api 组里、
#   jdy2:referral-spool-flush 命令在（07-cron.sh 每分钟跑它）；/api/v1/auth/sms/register 路由在。
# 新类（Jdy2Referral*）靠 do_backend_audit 第 2 步的 refresh_app（composer dump-autoload -o + optimize:clear）进自动加载表；
#   这里再对网关补一次 dump-autoload，单独重跑本函数时也不会因为类表旧了而误报。
# 注册模式 JDY2_REGISTER_MODE 三处（网关、users-service、partner 的 REFERRAL_REGISTER_MODE）由 30-partner-promo.sh 写，这里只核对一致（只告警）。
promo_referral_selfcheck() {
  local gw="$JDY2_BE/backend" users="$JDY2_BE/services/users-service" f out rl a b c
  [[ -f "$gw/app/Providers/Jdy2ReferralServiceProvider.php" ]] || { log "overlay/promo：网关里没有 Jdy2ReferralServiceProvider（这版 overlay 不含服务商推广），跳过"; return 0; }
  need_marker "$gw/bootstrap/providers.php" 'jdy2-pr2: referral provider' 1 "网关推广链路 Provider 已注册（83-referral-capture-fe.mjs）"
  grep -q 'Jdy2ReferralServiceProvider' "$gw/bootstrap/providers.php" || die "自检：网关 providers.php 里没有 Jdy2ReferralServiceProvider"
  for f in app/Providers/Jdy2ReferralServiceProvider.php app/Http/Middleware/Jdy2ReferralCapture.php app/Support/Jdy2/Jdy2ReferralClient.php \
           app/Support/Jdy2/Jdy2ReferralTicket.php app/Support/Jdy2/Jdy2ReferralSpool.php app/Console/Commands/Jdy2ReferralSpoolFlush.php config/jdy2_referral.php; do
    php_lint "$gw/$f"
  done
  (cd "$gw" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
  out=$(cd "$gw" && php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
    $r = $app->make(Illuminate\Routing\Router::class);
    $api = $r->getMiddlewareGroups()["api"] ?? [];
    $ok = in_array(App\Http\Middleware\Jdy2ReferralCapture::class, $api, true)
       && $r->getRoutes()->match(Illuminate\Http\Request::create("/api/v1/auth/sms/register", "POST")) !== null;
    echo $ok ? "OK\n" : "MISSING\n"; exit($ok ? 0 : 1);' 2>&1 | tail -1 || true)
  [[ "$out" == OK ]] || die "自检：网关的推广注册链路没挂好（Jdy2ReferralCapture 不在 api 组，或 /api/v1/auth/sms/register 路由不在）：$out"
  artisan "$gw" list --raw 2>/dev/null | awk '{print $1}' | grep -qx 'jdy2:referral-spool-flush' || die "自检：网关没有 jdy2:referral-spool-flush 命令（07-cron.sh 每分钟要跑它）"
  if [[ -f "$users/artisan" ]]; then
    rl=$(artisan "$users" route:list --path=auth/sms 2>/dev/null || true)
    need_route "$rl" 'api/v1/auth/sms/register' "users-service 短信注册接口（PR2）"
  fi
  fix_runtime_perms "$gw"
  # 三处注册模式一致（只读 .env、只比较、不打印别的键）
  a=$(grep -E '^JDY2_REGISTER_MODE=' "$gw/.env" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d "\"' " || true)
  b=$(grep -E '^JDY2_REGISTER_MODE=' "$users/.env" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d "\"' " || true)
  c=$(grep -E '^REFERRAL_REGISTER_MODE=' "$JDY2_ROOT/partner-service/.env" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d "\"' " || true)
  if [[ "${a:-closed}" != "${b:-closed}" || "${a:-closed}" != "${c:-closed}" ]]; then
    warn "自检（行为）：注册模式三处不一致（网关 ${a:-未写=closed}、users ${b:-未写=closed}、partner ${c:-未写=closed}）：跑 30-partner-promo.sh 统一"; AUDIT_WARN=$((AUDIT_WARN+1))
  fi
  log "overlay/promo：Jdy2ReferralServiceProvider / Jdy2ReferralCapture / 短信注册路由 / spool 重投命令都在；注册模式 ${a:-closed}"
}

# 委托（F）/ 沙箱（G）在上游服务主库里的表：只跑这几个迁移文件（幂等；update.sh 的整体 migrate 也会跑到，这里保证单独叠 overlay 时也齐）。
#   users-service    2026_12_08_500001_create_jdy2_delegation_tables（委托授权 / 进入码 / 沙箱标记）
#   company-service  2026_12_08_500001_create_jdy2_delegate_members_table（影子成员）、2026_12_08_600001_create_jdy2_sandbox_companies_table（沙箱登记，授权助手依赖）
#   users-service    2026_12_09_700001_create_jdy2_delegate_session_outbox_table（第二批 W3：会话上报重试队列，cron jdy2:delegation-session-flush 读它）
# 第二批 partner-service 的 2026_12_09_500002（W4 报表索引）、2026_12_09_600001（W1 残留清理队列 sbx_residuals）和
# installer-service 的 2026_12_09_610001（W1 分通道 / 企业锁 / oss 映射）不在这里：24 / 25 整体 migrate 时跑到（自研服务库不随上游走）。
partner_migrate() {
  local S="$JDY2_BE/services" pair svc mf
  for pair in users-service:2026_12_08_500001_create_jdy2_delegation_tables.php \
              company-service:2026_12_08_500001_create_jdy2_delegate_members_table.php \
              company-service:2026_12_08_600001_create_jdy2_sandbox_companies_table.php \
              users-service:2026_12_09_700001_create_jdy2_delegate_session_outbox_table.php; do
    svc=${pair%%:*}; mf=${pair#*:}
    [[ -f "$S/$svc/database/migrations/$mf" ]] || die "缺 $svc 的迁移 $mf（overlay 没叠全？）"
    artisan "$S/$svc" migrate --force --path="database/migrations/$mf" > "$JDY2_LOG/migrate-partner-$svc.log" 2>&1 \
      || { tail -10 "$JDY2_LOG/migrate-partner-$svc.log"; die "$svc 迁移 $mf 失败"; }
    chown -R $RUN_USER:$RUN_GROUP "$S/$svc/storage" "$S/$svc/bootstrap/cache" 2>/dev/null || true
  done
  log "overlay/partner：users-service / company-service 的委托、沙箱迁移已跑（幂等）"
}

# 短信验证码登录 / 短信找回密码（SL 包，复核修复 XS）：users-service 的两个总开关、与上游公开短信流程的互斥告警。
# 开关 jdy2.conf 写了才写（true / false），不写保留 users .env 现有值（代码默认 false）。由 audit_write_env 在叠代码前调用。
sms_auth_write_env() {   # <网关 AUTH_PUBLIC_SMS_FLOWS 的值>
  local flows="$1" users="$JDY2_BE/services/users-service" k v reset
  if [[ -f "$users/.env" ]]; then
    for k in JDY2_SMS_LOGIN JDY2_SMS_RESET_PASSWORD; do
      v="${!k:-}"; [[ -n "$v" ]] || continue
      [[ "$v" == true || "$v" == false ]] || die "jdy2.conf 的 $k 只能是 true 或 false（现在是 $v）"
      set_env "$users/.env" "$k" "$v"
    done
  fi
  if [[ "$flows" == on ]]; then
    warn "JDY2_PUBLIC_SMS_FLOWS=on：网关放开了上游公开注册 / 找回密码（找回密码回「手机号未注册」可枚举、不吊销旧 token）。不是有意为之请在 jdy2.conf 改成 off 重跑"
    reset=$(grep -E '^JDY2_SMS_RESET_PASSWORD=' "$users/.env" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d "\"' " || true)
    [[ "$reset" != true ]] || warn "users-service 已开短信找回密码（JDY2_SMS_RESET_PASSWORD=true），上游那条找回密码又开着：两条链路同时可用，上游那条会泄露是否注册，请把 JDY2_PUBLIC_SMS_FLOWS 改回 off"
  fi
}

# 短信登录的两张表（users-service 主库，迁移 2026_12_10_300001，幂等：有表就跳过）。单独叠 overlay 时也要齐，否则开关一开发码就 500。
# 再做结构性自检：Provider 注册、5 条路由、上游短信宝发送器的手机号掩码补丁（27-sms-auth.mjs）。
sms_auth_migrate() {
  local users="$JDY2_BE/services/users-service" gw="$JDY2_BE/backend" mf="2026_12_10_300001_create_jdy2_sms_auth_tables.php" rl
  [[ -f "$users/artisan" ]] || return 0
  [[ -f "$users/database/migrations/$mf" ]] || die "缺 users-service 的迁移 $mf（overlay 没叠全？）"
  artisan "$users" migrate --force --path="database/migrations/$mf" > "$JDY2_LOG/migrate-sms-auth.log" 2>&1 \
    || { tail -10 "$JDY2_LOG/migrate-sms-auth.log"; die "users-service 迁移 $mf 失败"; }
  chown -R $RUN_USER:$RUN_GROUP "$users/storage" "$users/bootstrap/cache" 2>/dev/null || true
  need_marker "$users/bootstrap/providers.php" 'jdy2-sl: sms auth provider' 1 "users-service 短信登录 Provider（27）"
  need_marker "$gw/bootstrap/providers.php" 'jdy2-sl: sms auth provider' 1 "网关短信登录 Provider（27）"
  need_marker "$users/app/Domain/Auth/SmsBaoSender.php" 'jdy2-sl: mask mobile' 2 "短信宝发送器日志手机号掩码（27）"
  php_lint "$users/app/Domain/Auth/SmsBaoSender.php"
  rl=$(artisan "$users" route:list --path=auth/sms 2>/dev/null || true)
  need_route "$rl" 'api/v1/auth/sms/code' "users-service 短信登录发码接口"
  need_route "$rl" 'api/v1/auth/sms/reset-password' "users-service 短信找回密码接口"
  log "overlay/sms-auth：users-service 短信登录迁移已跑（幂等），Provider / 路由 / 掩码补丁在"
}

# partner 的自检：新文件语法、路由在不在（结构性，不过就 die）；partner 通不通只告警
partner_selfcheck() {
  local gw="$JDY2_BE/backend" users="$JDY2_BE/services/users-service" rl f
  # 补丁 55（F：users / company / forms / 网关各注册一个 provider）、56（G：company 沙箱 provider）必须已打上
  need_marker "$users/bootstrap/providers.php" 'jdy2-partner-F: users delegation provider' 1 "users-service 委托 Provider（55）"
  need_marker "$JDY2_BE/services/company-service/bootstrap/providers.php" 'jdy2-partner-F: company delegation provider' 1 "company-service 委托 Provider（55）"
  need_marker "$JDY2_BE/services/forms-service/bootstrap/providers.php" 'jdy2-partner-F: forms delegation provider' 1 "forms-service 委托 Provider（55）"
  need_marker "$gw/bootstrap/providers.php" 'jdy2-partner-F: delegation gateway provider' 1 "网关委托 Provider（55）"
  need_marker "$JDY2_BE/services/company-service/bootstrap/providers.php" 'jdy2-partner-G: company sandbox provider' 1 "company-service 沙箱 Provider（56）"
  for f in app/Providers/PartnerBridgeServiceProvider.php app/Http/Controllers/Api/V1/PartnerBridgeController.php \
           app/Http/Middleware/InjectPartnerMenus.php app/Http/Middleware/Jdy2ActivityPing.php app/Support/Jdy2/PartnerClient.php; do
    php_lint "$gw/$f"
  done
  for f in app/Jdy2Notify/NotifySmsService.php app/Http/Controllers/Jdy2NotifySmsController.php app/Providers/Jdy2NotifySmsServiceProvider.php; do
    php_lint "$users/$f"
  done
  rl=$(artisan "$gw" route:list --path=api/v1/partner 2>/dev/null || true)
  need_route "$rl" 'api/v1/partner/admin/\{path\?\}' "网关 partner 平台端转发（PartnerBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  need_route "$rl" 'api/v1/partner/\{path\?\}' "网关 partner 企业端转发"
  rl=$(artisan "$users" route:list --path=api/v1/internal/jdy2 2>/dev/null || true)
  need_route "$rl" 'api/v1/internal/jdy2/notify-sms' "users-service 通知短信接口（51-partner-users.mjs 没打上？）"
  partner_b2_selfcheck
  if [[ -z "${JDY2_PARTNER_GATEWAY_TOKEN:-}" ]]; then
    log "overlay/partner：路由在；jdy2.conf 没有 partner 口令，跳过行为探测"
    return 0
  fi
  local pp="${JDY2_PARTNER_PORT:-9229}" gwu="http://127.0.0.1:$GW_PORT"
  probe 200 "partner-service：健康检查 /up" "http://127.0.0.1:$pp/up"
  probe 403 "partner-service：不带网关口令被拒" -H 'Accept: application/json' "http://127.0.0.1:$pp/api/v1/partner/me"
  probe 401 "网关：/api/v1/partner/* 不登录回 401" -H 'Accept: application/json' "$gwu/api/v1/partner/me"
  probe 403 "users-service：通知短信不带口令被拒" -X POST -H 'Accept: application/json' "http://127.0.0.1:$(grep -E '^users ' <(printf '%s\n' "${APPS[@]}") | awk '{print $2}')/api/v1/internal/jdy2/notify-sms"
}

# 委托第二批（W1 / W3，集成 WK）的结构自检 + 口令一致性：
#   补丁 57 在 company / forms / print 各注册 1 个撤销用内部口（installer 回滚、残留清理调用）；
#   W3 的 users-service jdy2:delegation-session-flush 命令（07-cron.sh 每分钟跑）。
#   XB2（RB2 P1-2）：撤销口只认 installer 专用口令 INSTALLER_UNDO_TOKEN——installer / company / forms / print 四方 .env 必须一致且非空，
#   否则撤销口 403、回滚 / 残留清理撤不干净（进残留队列，不报错）：只告警（25 还没跑时 installer 的 .env 可能没有）。只比较、不打印值。
partner_b2_selfcheck() {
  local S="$JDY2_BE/services" svc rl f inst="$JDY2_ROOT/installer-service/.env"
  need_marker "$S/company-service/bootstrap/providers.php" 'jdy2-W1: company sandbox undo provider' 1 "company-service 沙箱撤销口 Provider（57）"
  need_marker "$S/forms-service/bootstrap/providers.php" 'jdy2-W1: forms sandbox undo provider' 1 "forms-service 沙箱撤销口 Provider（57）"
  need_marker "$S/print-service/bootstrap/providers.php" 'jdy2-W1: print sandbox undo provider' 1 "print-service 沙箱撤销口 Provider（57）"
  for f in company-service/app/Providers/Jdy2SandboxUndoCompanyServiceProvider.php company-service/app/Http/Controllers/Jdy2SandboxUndoPublishController.php \
           company-service/app/Http/Middleware/Jdy2SandboxUndoToken.php \
           forms-service/app/Providers/Jdy2SandboxUndoFormsServiceProvider.php forms-service/app/Http/Middleware/Jdy2SandboxUndoToken.php \
           forms-service/app/Http/Controllers/Jdy2SandboxUndoDefinitionsController.php \
           print-service/app/Providers/Jdy2SandboxUndoPrintServiceProvider.php print-service/app/Http/Middleware/Jdy2SandboxUndoPrintToken.php \
           print-service/app/Http/Controllers/Jdy2SandboxUndoPrintTemplatesController.php \
           users-service/app/Console/Commands/Jdy2DelegationSessionFlush.php; do
    php_lint "$S/$f"
  done
  rl=$(artisan "$S/company-service" route:list --path=api/v1/internal/jdy2/form-publish 2>/dev/null || true)
  need_route "$rl" 'api/v1/internal/jdy2/form-publish/' "company-service 删除发布配置内部口（57）"
  rl=$(artisan "$S/forms-service" route:list --path=api/v1/internal/jdy2/form-definitions 2>/dev/null || true)
  need_route "$rl" 'api/v1/internal/jdy2/form-definitions/' "forms-service 删除表单定义内部口（57）"
  rl=$(artisan "$S/print-service" route:list --path=api/v1/internal/jdy2/print-templates 2>/dev/null || true)
  need_route "$rl" 'api/v1/internal/jdy2/print-templates/.*/restore' "print-service 恢复打印模板内部口（57）"
  # XB2（RB2 P2-2）：不用 grep -q 收尾——本脚本开了 pipefail，grep -q 命中先退出时 artisan 还在写会吃 SIGPIPE，整条管道判失败
  artisan "$S/users-service" list 2>/dev/null | grep 'jdy2:delegation-session-flush' >/dev/null || die "自检：users-service 没有 jdy2:delegation-session-flush 命令（W3 overlay 没叠上？）"
  if [[ -f "$inst" ]]; then
    for svc in company forms print; do
      if env_same INSTALLER_UNDO_TOKEN "$S/$svc-service/.env" "$inst"; then :; else
        warn "自检：$svc-service 与 installer-service 的 INSTALLER_UNDO_TOKEN 不一致或为空（重跑 25-installer-service.sh 再跑本脚本 backend）：沙箱回滚 / 残留清理的撤销口会 403"
        AUDIT_WARN=$((AUDIT_WARN+1))
      fi
    done
    log "overlay/partner：57 撤销口 3 个、W3 会话补报命令在；installer / company / forms / print 四方的撤销口令一致性已核对（不打印值）"
  else
    log "overlay/partner：57 撤销口 3 个、W3 会话补报命令在；本机没装 installer-service，跳过撤销口令一致性"
  fi
}

do_backend_audit() {
  # .env 的口令和开关已经在叠代码之前由 audit_write_env 写好，这里只做刷新和自检
  local gw="$JDY2_BE/backend" S="$JDY2_BE/services" env svc f
  local users="$S/users-service" company="$S/company-service" rules="$S/rules-service" forms="$S/forms-service"
  local workflow="$S/workflow-service" oss="$S/oss-service" print="$S/print-service" df="$S/datafactory-service"

  # ---- 2. 刷自动加载和缓存（各包新增了 Provider、中间件、config/*.php）----
  for svc in "$gw" "$users" "$company" "$rules" "$forms" "$workflow" "$oss" "$print" "$df"; do refresh_app "$svc"; done
  # 没有配置缓存才对：overlay 里原有的 AiBridge / Docgen 等 Provider 在 register() 里直接读 env()，一开 config:cache 这些配置全部读成空
  for svc in "$gw" "$users" "$company" "$rules" "$forms" "$workflow" "$oss" "$print" "$df"; do
    [[ ! -f "$svc/bootstrap/cache/config.php" ]] || warn "$svc 有配置缓存（bootstrap/cache/config.php）：这套部署不能开 config:cache，执行 php artisan config:clear"
  done
  # 租户库迁移：company 现在按「已迁移」标记跳过每请求迁移，部署时主动迁一遍最稳（命令行不看标记）
  if [[ -f "$company/artisan" ]]; then
    if artisan "$company" tenant:migrate --all > "$JDY2_LOG/tenant-migrate.log" 2>&1; then log "overlay/audit：company-service 租户库迁移已跑（$JDY2_LOG/tenant-migrate.log）"
    else warn "company-service tenant:migrate --all 没成功（见 $JDY2_LOG/tenant-migrate.log）；不影响本次叠加，请人看一下"; fi
    fix_runtime_perms "$company"
  fi

  # ---- 3. 结构性自检：不过就停 ----
  local rl
  # A：网关守卫
  need_marker "$gw/bootstrap/providers.php" 'jdy2-audit: A gateway guard' 1 "网关守卫 Provider 已注册"
  need_marker "$gw/bootstrap/app.php" 'jdy2-audit: Z-053 trust proxies' 1 "网关信任本机反代"
  need_marker "$gw/bootstrap/providers.php" 'jdy2-audit: D dataplane guard' 1 "文件 / 打印 / 数据工厂守卫 Provider 已注册"
  for f in config/jdy2_guard.php config/jdy2_dataplane.php config/cors.php app/Providers/Jdy2GatewayGuardServiceProvider.php app/Providers/Jdy2DataPlaneGuardServiceProvider.php; do php_lint "$gw/$f"; done
  rl=$(artisan "$gw" route:list -v 2>/dev/null || true)
  need_route "$rl" 'api/v1/internal/jdy2/auth-cache/revoke' "网关鉴权缓存作废接口"
  need_route "$rl" 'api/v1/auth/logout-all' "网关转发「退出全部设备」"
  grep -q 'Jdy2AuthenticateWithUsersServiceToken' <<<"$rl" || die "自检：网关路由的鉴权中间件不是 Jdy2AuthenticateWithUsersServiceToken（别名没有指向 overlay 的子类）"
  # C：表单 / 审批在网关上的三道守卫（中间件是 Provider 启动后追加到路由上的，所以看路由清单）
  for f in Jdy2FormsInstanceScope Jdy2ApprovalFlowGuard Jdy2ApprovalStartGuard; do
    grep -q "$f" <<<"$rl" || die "自检：网关路由清单里没有中间件 $f（表单 / 审批守卫没挂上）"
  done
  # B：users / company
  if [[ -f "$users/artisan" ]]; then
    rl=$(artisan "$users" route:list 2>/dev/null || true)
    need_route "$rl" 'api/v1/internal/jdy2/membership-removed' "users-service 成员移除通知接口"
    need_route "$rl" 'api/v1/auth/logout-all' "users-service 退出全部设备"
    need_route "$rl" 'api/v1/internal/jdy2/me-cache/forget' "users-service 的个人信息缓存作废接口"
    artisan "$users" list 2>/dev/null | grep 'jdy2:prune-tokens' >/dev/null || die "自检：users-service 没有 jdy2:prune-tokens 命令"
  fi
  if [[ -f "$company/artisan" ]]; then
    artisan "$company" list 2>/dev/null | grep 'jdy2:retry-provision' >/dev/null || die "自检：company-service 没有 jdy2:retry-provision 命令"
  fi
  # C：forms / workflow。definition-scope 最要紧：网关的表单守卫问不到它时会拒绝所有表单实例接口
  if [[ -f "$forms/artisan" ]]; then
    rl=$(artisan "$forms" route:list --path=internal/jdy2 2>/dev/null || true)
    need_route "$rl" 'internal/jdy2/forms/definition-scope' "forms-service 的 definition-scope（网关表单守卫依赖它）"
    need_route "$rl" 'approval-payload' "forms-service 的 approval-payload"
    artisan "$forms" list 2>/dev/null | grep 'jdy2:forms-reconcile' >/dev/null || die "自检：forms-service 没有 jdy2:forms-reconcile 命令"
    f="$forms/app/Domain/Forms/FormInstanceService.php"
    need_marker "$f" 'jdy2-audit:' 7 "forms-service 写路径上的补丁"
    need_marker "$f" 'jdy2-overlay: docgen readonly mode' 2 "单据生成的两处锚点仍在"
    php_lint "$f"
  fi
  if [[ -f "$workflow/artisan" ]]; then
    f="$workflow/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php"
    need_marker "$f" 'jdy2-audit:' 3 "workflow-service 审批运行时的补丁"
    need_marker "$f" 'jdy2-overlay: initiator editable fields' 1 "发起人可改字段那一段仍在"
    php_lint "$f"
  fi
  # D：文件 / 打印 / 数据工厂
  if [[ -f "$oss/artisan" ]]; then
    need_marker "$oss/app/Domain/Oss/OssFileService.php" 'jdy2-audit:' 3 "oss-service 归属与上传检查"
    need_marker "$oss/app/Http/Controllers/OssFilesController.php" 'jdy2-audit:' 1 "oss-service 控制器补丁"
    php_lint "$oss/app/Domain/Oss/OssFileService.php"; php_lint "$oss/app/Http/Controllers/OssFilesController.php"
    rl=$(artisan "$oss" route:list --path=internal/jdy2 2>/dev/null || true)
    need_route "$rl" 'internal/jdy2/oss/files/\{id\}/owner' "oss-service 归属查询接口"
  fi
  if [[ -f "$print/artisan" ]]; then
    f=$(find "$print/app" -name TemplateRenderService.php | head -1)
    need_marker "${f:-$print/app/TemplateRenderService.php}" 'jdy2-audit:' 4 "print-service 渲染上限"
    php_lint "$f"
  fi
  if [[ -f "$df/artisan" ]]; then
    local pair name min
    for pair in DynamicMysqlConnection.php:5 FlowRunnerService.php:4 FlowScheduleService.php:4 ExternalConnectionController.php:5 CleanFormulaEvaluator.php:3; do
      name=${pair%%:*}; min=${pair##*:}
      f=$(find "$df/app" -name "$name" | head -1)
      need_marker "${f:-$df/app/$name}" 'jdy2-audit:' "$min" "datafactory-service $name 的补丁"
      php_lint "$f"
    done
  fi
  # overlay 新增的 PHP 文件逐个过语法（各包交接单都要求；一个坏文件会让整个服务 500）。jdy2-market: ME 加上 Market* 类与 app/Market/**
  while IFS= read -r f; do
    [[ -f "$JDY2_BE/$f" ]] && php_lint "$JDY2_BE/$f"
  done < <(cd "$OVERLAY/newcube" && find . \( -name 'Jdy2*.php' -o -name 'Market*.php' -o -path '*/app/Market/*.php' -o -path '*/config/jdy2_*.php' -o -path '*/app/Support/Jdy2/*.php' \) | sed 's|^\./||' | sort -u)
  log "overlay/audit：结构性自检通过（补丁标记、路由、命令、语法）"

  # ---- 4. 行为探测：只告警 ----
  AUDIT_WARN=0
  local gwu="http://127.0.0.1:$GW_PORT" up cp rp fp op dp glog gsize
  up=$(app_port users); cp=$(app_port company); rp=$(app_port rules); fp=$(app_port forms); op=$(app_port oss); dp=$(app_port datafactory)
  glog=$(ls -t "$gw"/storage/logs/*.log 2>/dev/null | head -1 || true)
  gsize=0; [[ -n "$glog" ]] && gsize=$(stat -c %s "$glog")
  probe 404 "网关：上游的无鉴权测试路由已关" -X POST "$gwu/api/v1/tenant-tests/provision-fixed"
  probe 404 "网关：平台菜单模板内部接口不对公网来源开放" -H 'X-Forwarded-For: 203.0.113.1' "$gwu/api/v1/internal/platform-menu-templates"
  probe 401 "网关：无效 token 回 401（原先是 500）" -H 'Accept: application/json' -H 'Authorization: Bearer jdy2-selfcheck-invalid' "$gwu/api/v1/plans"
  probe 401 "users-service：无效 token 回 401" -H 'Accept: application/json' -H 'Authorization: Bearer jdy2-selfcheck-invalid' "http://127.0.0.1:$up/api/v1/auth/me"
  # 守卫排到鉴权前面会让全站 403：网关在这种情况下会写一条日志，本次探测期间出现就当失败处理
  if [[ -n "$glog" ]] && tail -c +"$((gsize+1))" "$glog" 2>/dev/null | grep 'jdy2_guard.middleware_order_broken' >/dev/null; then
    die "自检：网关日志出现 jdy2_guard.middleware_order_broken —— 守卫排到了鉴权中间件前面，所有登录用户都会被拒"
  fi
  # 服务间口令：带口令必须能通（开关开没开都一样）；开关开着时再查不带口令被拒
  probe_tok '200|404' "company-service：带服务间口令能调内部接口" "http://127.0.0.1:$cp/api/v1/internal/companies/1/summary"
  # AI 的额度判断靠这个接口取套餐上限：取不到时已有记录的企业沿用旧额度，从没取到过的企业会按不限量放行
  probe_tok '200' "company-service：带服务间口令能取套餐额度（AI 判额依赖它）" -H 'X-Company-Id: 1' "http://127.0.0.1:$cp/api/v1/internal/plan-quota-limits?keys=ai_traffic_quota"
  probe_tok '200' "oss-service：带服务间口令能查文件归属" "http://127.0.0.1:$op/api/v1/internal/jdy2/oss/files/999999999/owner"
  if [[ "$(enf_for company)" == true ]]; then probe 403 "company-service：强制开关已开，不带口令被拒" "http://127.0.0.1:$cp/api/v1/internal/company-menu-enable"; fi
  if [[ "$(enf_for rules)" == true ]]; then probe '401|403' "rules-service：强制开关已开，不带口令被拒" "http://127.0.0.1:$rp/api/v1/plans"; fi
  if [[ "$(enf_for forms)" == true ]]; then probe 401 "forms-service：强制开关已开，不带口令被拒" -H 'X-Company-Id: 1' "http://127.0.0.1:$fp/api/v1/forms/designer/definitions"; fi
  probe 404 "oss-service：别的企业的文件按不存在处理" -H 'X-Company-Id: 999999999' "http://127.0.0.1:$op/api/v1/oss/files/1"
  probe 403 "oss-service：取原文件不带口令被拒" "http://127.0.0.1:$op/api/v1/oss/files/1/raw"
  probe 404 "datafactory：调试探针不带口令 404" -X POST -H 'X-Company-Id: 1' "http://127.0.0.1:$dp/api/v1/tenant/self-crud-probe"
  probe 404 "datafactory：别人的数据流草稿 404" -H 'X-Company-Id: 1' "http://127.0.0.1:$dp/api/v1/flows/999999999/draft?app_id=1"
  # AI / 在线文档 / 单据（装了才查）
  if [[ -f "$JDY2_ROOT/ai-service/artisan" ]]; then
    local ap="${JDY2_AI_PORT:-9213}" ra
    probe 403 "ai-service：编码绕过内部接口已关" "http://127.0.0.1:$ap/api/v1/ai/%69nternal/usage"
    ra=$(grep -E '^DB_QUEUE_RETRY_AFTER=' "$JDY2_ROOT/ai-service/.env" 2>/dev/null | tail -1 | cut -d= -f2- || true)
    [[ "$ra" =~ ^[0-9]+$ ]] && (( ra >= 1900 )) || { warn "自检：ai-service 的 DB_QUEUE_RETRY_AFTER 没写或小于 1900（重跑 08 / 18；在此之前不要加 worker）"; AUDIT_WARN=$((AUDIT_WARN+1)); }
    grep -qE '^GATEWAY_INTERNAL_TOKEN=.+' "$JDY2_ROOT/ai-service/.env" 2>/dev/null || { warn "自检：ai-service 的 .env 还没有 GATEWAY_INTERNAL_TOKEN（重跑 08）；在此之前不要打开 JDY2_GATEWAY_TOKEN_ENFORCE"; AUDIT_WARN=$((AUDIT_WARN+1)); }
    if [[ "$enf_gw" == true ]]; then probe 401 "ai-service：网关口令强制开关已开，不带口令被拒" "http://127.0.0.1:$ap/api/v1/ai/meta"; fi
  fi
  if [[ -f "$JDY2_ROOT/weboffice-service/artisan" && "$enf_gw" == true ]]; then
    probe 401 "weboffice：网关口令强制开关已开，不带口令被拒" "http://127.0.0.1:${JDY2_WEBOFFICE_PORT:-9214}/api/v1/weboffice/config"
  fi
  if [[ -f "$JDY2_ROOT/bridge-service/app/Providers/AppServiceProvider.php" ]]; then
    # 这个文件在以前的推送里被转码损坏过（两行限流器定义被吞进注释，SSO 全部 500）：不许有非 ASCII 字节、限流器定义必须在
    f="$JDY2_ROOT/bridge-service/app/Providers/AppServiceProvider.php"
    if LC_ALL=C grep -q '[^[:print:][:space:]]' "$f" || ! grep -q "RateLimiter::for('sso'" "$f"; then
      warn "自检：$f 含非 ASCII 字节或缺少限流器定义 —— 身份桥要按 UTF-8 原样整目录重推后重跑 12-bridge-service.sh"; AUDIT_WARN=$((AUDIT_WARN+1))
    fi
  fi
  billing_selfcheck
  partner_migrate
  sms_auth_migrate
  partner_selfcheck
  market_selfcheck     # jdy2-market: MD
  promo_referral_selfcheck     # jdy2-promo: RP
  if (( AUDIT_WARN )); then warn "overlay/audit：行为探测有 $AUDIT_WARN 项没过（见上），不影响本次叠加，请人看一下"
  else log "overlay/audit：行为探测全部通过（服务间口令强制开关：全局 $enf_int，单独打开的服务「${JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES:-无}」；网关口令强制开关：$enf_gw）"; fi
}

do_frontend() {
  # jdy2-multihost: 前端源码只在任务机上（只有它构建），别的应用机没有这棵树
  if skip_build_here "前端叠加"; then return 0; fi
  guard_path "$JDY2_FE"
  if [[ -z "$CHECK" ]]; then
    rsync -a "$OVERLAY/vueweb/" "$JDY2_FE/"
    log "overlay/frontend：已复制 $(find "$OVERLAY/vueweb" -type f | wc -l) 个新文件到 $JDY2_FE"
  fi
  node "$PATCHER" --vueweb "$JDY2_FE" $CHECK
  [[ -n "$CHECK" ]] && return 0
  # 审计补丁的源码侧自检（构建产物的检查在 lib.sh 的 dist_audit_check，由 05 / update.sh 在构建后做）
  grep -q 'jdy2-audit: Z-029' "$JDY2_FE/src/views/user-center/wechat-service/wechat-receive/dialog.vue" \
    || die "前端：公众号消息弹窗的 XSS 补丁没打上（jdy2-audit: Z-029）"
  grep -q 'jdy2-audit: Z-178' "$JDY2_FE/src/main.ts" || warn "前端：main.ts 里没有全局错误提示的补丁标记（jdy2-audit: Z-178）"
  # 合作伙伴前端（77：J 路由 / 入口；78：F 委托外壳与路由）。G 的 delegationReviewRoutePatches 经 J 的 partner-routes.ts 一起并进 moduleRoutePatches
  if [[ -f "$JDY2_FE/src/components/partner/partner-routes.ts" ]]; then
    grep -q 'jdy2-partner: J route patches' "$JDY2_FE/src/router/routes/index.ts" || die "router/routes/index.ts 里没有 partnerRoutePatches（77-partner-entry.mjs 锚点失效？）"
    grep -q 'jdy2-partner-F: route patches' "$JDY2_FE/src/router/routes/index.ts" || die "router/routes/index.ts 里没有 delegationRoutePatches（78-partner-delegation-fe.mjs 锚点失效？）"
    grep -q 'delegationReviewRoutePatches' "$JDY2_FE/src/components/partner/partner-routes.ts" || die "partner-routes.ts 没并入 G 的 delegationReviewRoutePatches"
    if [[ -f "$JDY2_FE/src/views/platform-manage/partner-sandbox-residuals/routes.ts" ]]; then
      grep -q 'partnerSandboxResidualsRoutePatches' "$JDY2_FE/src/components/partner/partner-routes.ts" || die "partner-routes.ts 没并入 W1 的 partnerSandboxResidualsRoutePatches（残留清理页）"
    fi
    log "overlay/frontend：合作伙伴路由补丁（77 / 78，含 G 的差异审核页）在"
  fi
  log "overlay/frontend：审计补丁标记在"
  # 自定义页面的设计工作台（patch-upstream.mjs 第 20i、20j 组）：路由认得到、栏目配置里的「设计页面」进得去
  if [[ -f "$JDY2_FE/src/views/custom-page-studio/index.vue" ]]; then
    grep -q "'custom-page-studio'," "$JDY2_FE/src/router/routes/patch.ts" || die "router/routes/patch.ts 里没有 custom-page-studio（第 20i 组锚点失效？）"
    grep -q 'customPageRoutePatches,' "$JDY2_FE/src/router/routes/index.ts" || die "router/routes/index.ts 里没有 customPageRoutePatches（第 20i 组锚点失效？）"
    grep -q "name: 'custom-page-studio' as never" "$JDY2_FE/src/views/basic-settings/cube-system/column-config/preview.vue" || die "栏目配置的 preview.vue 里没有进设计工作台的跳转（第 20j 组锚点失效？）"
    log "overlay/frontend：自定义页面设计工作台的路由和栏目配置里的入口都在，OK"
  fi
}

case "$WHAT" in
  all)      do_backend; do_frontend ;;
  backend)  do_backend ;;
  backend-files) do_backend_files ;;
  frontend) do_frontend ;;
  *) die "用法: apply-overlay.sh [all|backend|backend-files|frontend|--check]" ;;
esac
