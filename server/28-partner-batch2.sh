#!/usr/bin/env bash
# 28：委托与沙箱第二批 —— 打开开关前的逐条自检 + 只改 jdy2.conf 里的 5 个开关（契约 product/16-委托第二批研发契约.md 第 1 节、W5）。
#     本脚本**只读**线上服务的状态（.env 键、日志、路由文件、库结构、本机接口探测），**只写** /opt/jdy2/jdy2.conf（改前备份到 /opt/jdy2/backup/）。
#     不重启服务、不跑别的脚本、不写库。改完 jdy2.conf 后要人去跑的命令，脚本最后会逐条打印。
#
#     管的 5 个开关（jdy2.conf）：
#       审计强制项（lib.sh 的 partner_delegation_effective 口径）：
#         · JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES 加上 users,company,forms,workflow（服务间口令强制；Z-016 / Z-018(Z-044) / Z-021 都靠它）
#           —— 只加不删：清单里原有的服务保留；全局 JDY2_INTERNAL_TOKEN_ENFORCE 不动（它还会连带 rules / oss / datafactory / print / 网关）。
#         · JDY2_FORMS_SCOPE_GUARD=on        Z-018 网关表单栏目守卫（缺省就是 on；写明是为了防止有人临时写了 off 忘了改回）
#         · JDY2_AUTH_MEMBER_RECHECK=true    Z-016 每次鉴权复查成员状态（缺省就是 true；同上）
#       委托第二批：
#         · JDY2_PARTNER_DELEGATION_ENABLED=true
#         · JDY2_PARTNER_SANDBOX_ENABLED=true
#
#     用法（都可以加 --dry-run：照常自检，只打印「将要改什么」，不写 jdy2.conf；check / verify 本来就不写）：
#       bash 28-partner-batch2.sh check                 全部自检，不改（= open --dry-run）
#       bash 28-partner-batch2.sh enforce [--dry-run]   第 1 步：调用方就绪 + 日志无缺口令告警 → 打开三个审计强制项
#                                                       之后人跑：apply-overlay.sh backend
#       bash 28-partner-batch2.sh verify                第 2 步：确认强制项在运行中的服务上真的生效（不带口令被拒、带口令能通）
#       bash 28-partner-batch2.sh open [--dry-run]      第 3 步：第 1 节 5 条标准逐条自检，全过才把委托 + 沙箱写 true
#                                                       之后人跑：24-partner-service.sh、apply-overlay.sh backend、25-installer-service.sh selftest
#       bash 28-partner-batch2.sh close [--dry-run]     应急：委托、沙箱写 false（审计强制项不动）；之后人跑 24 + apply-overlay.sh backend
#       bash 28-partner-batch2.sh restore <备份文件> [--dry-run]   把这 5 个键恢复成备份里的值（其它键不动）
#     退出码：0 = 全过 / 已写；1 = 有不满足的项（拒绝写）；2 = 用法错。
#
#     可调（jdy2.conf，可不写）：
#       JDY2_B2_LOG_HOURS=72          看最近多少小时的「缺口令」告警（上线手册 5.3：至少观察 3 个工作日）
#       JDY2_B2_HANDOFF_DIR=/opt/jdy2/src/product/partner-handoff   交接单所在目录（第 1 节第 2、3 条的「证据」以交接单为准）
#       JDY2_B2_SKIP="编号 编号"       总控书面确认后跳过的检查编号（如 "S2.F20"）；跳过的项照样打印，标「已人工确认跳过」
#     口令从不打印：比对 .env 和 jdy2.conf 的口令只在 shell 内部做相等判断。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root（要读各服务的 .env 和日志）"

MODE=${1:-check}; shift || true
DRY=0; RESTORE_FROM=""
while (( $# )); do
  case "$1" in
    --dry-run) DRY=1 ;;
    *) if [[ "$MODE" == restore && -z "$RESTORE_FROM" ]]; then RESTORE_FROM="$1"; else printf '用法见脚本开头\n' >&2; exit 2; fi ;;
  esac
  shift
done
case "$MODE" in check|enforce|verify|open|close|restore) ;; *) printf '用法：%s check|enforce|verify|open|close|restore [--dry-run]\n' "$0" >&2; exit 2 ;; esac
[[ "$MODE" == check || "$MODE" == verify ]] && DRY=1
load_conf

ENF_SERVICES=(users company forms workflow)
LOG_HOURS=${JDY2_B2_LOG_HOURS:-72}
[[ "$LOG_HOURS" =~ ^[0-9]+$ ]] || die "JDY2_B2_LOG_HOURS 要是整数（小时）"
HANDOFF=${JDY2_B2_HANDOFF_DIR:-$JDY2_ROOT/src/product/partner-handoff}
SKIP=" ${JDY2_B2_SKIP:-} "
GW=$JDY2_BE/backend
SVC=$JDY2_BE/services
PT=$JDY2_ROOT/partner-service
IN=$JDY2_ROOT/installer-service

# ---- 记分 ----------------------------------------------------------------------------------------
FAILS=0; FAILED_IDS=""
pass() { printf '  \033[32m[通过]\033[0m %s %s\n' "$1" "$2"; }
fail() {   # fail <编号> <说明>：编号在 JDY2_B2_SKIP 里时只记「人工确认跳过」
  if [[ "$SKIP" == *" $1 "* ]]; then printf '  \033[33m[跳过]\033[0m %s %s（JDY2_B2_SKIP 人工确认）\n' "$1" "$2"; return 0; fi
  printf '  \033[31m[不满足]\033[0m %s %s\n' "$1" "$2"; FAILS=$((FAILS+1)); FAILED_IDS="$FAILED_IDS $1"
}
check() { local id="$1" what="$2"; shift 2; if "$@"; then pass "$id" "$what"; else fail "$id" "$what"; fi; }
section() { printf '\n\033[1;36m== %s ==\033[0m\n' "$*"; }

# ---- 读值的小工具（只读）--------------------------------------------------------------------------
env_val() {   # env_val <.env 文件> <键>：最后一行的值（去引号）；没有输出空
  local v; [[ -r "$1" ]] || return 0
  v=$(grep -E "^$2=" "$1" 2>/dev/null | tail -1 | cut -d= -f2- || true)
  v=${v#[\"\']}; v=${v%[\"\']}; printf '%s' "$v"
}
same_secret() {   # same_secret <.env 文件> <键> <期望值>：不打印任何值
  local v; v=$(env_val "$1" "$2"); [[ -n "$v" && -n "$3" && "$v" == "$3" ]]
}
app_port() {   # app_port <名字>：lib.sh APPS 表里的端口
  local want="$1" line
  for line in "${APPS[@]}"; do
    # shellcheck disable=SC2086
    set -- $line
    [[ "$1" == "$want" ]] && { echo "$2"; return 0; }
  done
  echo 0
}
# 探测请求都带固定 User-Agent：被探的服务开关没开时会记一条「缺口令」告警，recent_events 按这个 UA 排除，
# 否则本脚本自己的探测会让下一次 enforce 自检在 LOG_HOURS 内一直不过
PROBE_UA=jdy2-b2-selfcheck
code_of() { curl -s -o /dev/null -m 8 -A "$PROBE_UA" -w '%{http_code}' "$@" 2>/dev/null || true; }
code_tok() {   # 带服务间口令（头从标准输入给 curl，不进进程参数）
  printf 'X-Internal-Service-Token: %s\n' "${JDY2_INTERNAL_SERVICE_TOKEN:-}" | curl -s -o /dev/null -m 8 -A "$PROBE_UA" -w '%{http_code}' -H @- "$@" 2>/dev/null || true
}
in_list() { [[ ",$(printf '%s' "${JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES:-}" | tr -d ' ')," == *",$1,"* ]]; }
enforced_in_conf() { [[ "${JDY2_INTERNAL_TOKEN_ENFORCE:-false}" == true ]] || in_list "$1"; }
pool_exists() { [[ -f /etc/php-fpm.d/jdy2-$1.conf || -n "$(ls /etc/php/*/fpm/pool.d/jdy2-$1.conf 2>/dev/null || true)" ]]; }
has_file() { [[ -f "$1" ]]; }
has_text() { [[ -f "$1" ]] && grep -qE -- "$2" "$1"; }
any_file_has() { local d="$1" re="$2"; [[ -d "$d" ]] && grep -rqlE --include='*.php' -- "$re" "$d" 2>/dev/null; }
# 交接单里某条的结论：表格行以「| 编号」开头（编号后跟字母 / 空格 / 中文都算），且这一行写了 已修 或 接受
handoff_row() {   # handoff_row <交接单文件名> <编号> <允许的结论正则>
  local f="$HANDOFF/$1"
  [[ -f "$f" ]] || return 1
  # 不用 grep -q 收尾：本脚本开了 pipefail，grep -q 先退出时上游会收到 SIGPIPE（141），整条管道判失败（WK 实测）
  grep -E "^\|[[:space:]]*\**$2([a-z]|[[:space:]]|[^0-9|])" "$f" | grep -E -- "$3" >/dev/null
}
# 日志里最近 LOG_HOURS 小时内有没有这些事件。日志行以 [YYYY-MM-DD HH:MM:SS] 开头（服务的 APP 时区；按字典序比较时间）
recent_events() {   # recent_events <日志目录> <事件正则>：输出条数
  local dir="$1" re="$2" since files
  since=$(date -d "-$LOG_HOURS hours" '+%Y-%m-%d %H:%M:%S')
  files=$(find "$dir" -maxdepth 1 -name 'laravel*.log' -mmin "-$(( (LOG_HOURS+24)*60 ))" 2>/dev/null || true)
  [[ -n "$files" ]] || { echo 0; return 0; }
  # shellcheck disable=SC2086
  grep -hE -- "$re" $files 2>/dev/null | grep -vF "$PROBE_UA" | awk -v s="$since" 'substr($0,2,19) >= s' | wc -l
}

# ======================================================================================================
# 第 1 节第 1 条（前半）：打开审计强制项之前，调用方都已就绪
# ======================================================================================================
precheck_enforce() {
  section "S1 打开审计强制项之前：调用方就绪（Z-016 / Z-018 / Z-021）"
  local tok="${JDY2_INTERNAL_SERVICE_TOKEN:-}" s d pool
  check S1.TOKEN "jdy2.conf 有 JDY2_INTERNAL_SERVICE_TOKEN" test -n "$tok"
  check S1.Z018 "JDY2_FORMS_SCOPE_GUARD 不是 off（jdy2.conf 与网关 .env）" \
    bash -c '[[ "$1" != off && "$2" != off ]]' _ "${JDY2_FORMS_SCOPE_GUARD:-on}" "$(env_val "$GW/.env" JDY2_FORMS_SCOPE_GUARD)"
  check S1.Z016 "JDY2_AUTH_MEMBER_RECHECK 不是 false（jdy2.conf 与 users .env 的 AUTH_MEMBER_RECHECK）" \
    bash -c '[[ "$1" != false && "$2" != false ]]' _ "${JDY2_AUTH_MEMBER_RECHECK:-true}" "$(env_val "$SVC/users-service/.env" AUTH_MEMBER_RECHECK)"
  # 被强制的 4 个服务自己的 .env 口令必须与 jdy2.conf 一致（否则一开就把所有正常调用方拒掉）
  for s in "${ENF_SERVICES[@]}" ; do
    check "S1.ENV.$s" "$s-service 的 INTERNAL_SERVICE_TOKEN 与 jdy2.conf 一致" same_secret "$SVC/$s-service/.env" INTERNAL_SERVICE_TOKEN "$tok"
  done
  # 直接调 users / company / forms / workflow 的调用方（上线手册 5.3 的表 + W5 新查出的 page-service）。
  # 只查部署了的（有 php-fpm 池）：口令一致才算带得上。
  check S1.CALLER.gateway "网关 .env 的 INTERNAL_SERVICE_TOKEN 一致" same_secret "$GW/.env" INTERNAL_SERVICE_TOKEN "$tok"
  for s in print datafactory; do
    [[ -f "$SVC/$s-service/.env" ]] || continue
    check "S1.CALLER.$s" "$s-service 的 INTERNAL_SERVICE_TOKEN 一致" same_secret "$SVC/$s-service/.env" INTERNAL_SERVICE_TOKEN "$tok"
  done
  for pool in ai docgen survey bridge billing partner installer page hardsys; do
    pool_exists "$pool" || continue
    case "$pool" in hardsys) d=$JDY2_ROOT/hardsys/console ;; *) d=$JDY2_ROOT/$pool-service ;; esac
    [[ -f "$d/.env" ]] || { fail "S1.CALLER.$pool" "$pool 有 php-fpm 池但没有 $d/.env"; continue; }
    check "S1.CALLER.$pool" "$pool 的 .env 有 INTERNAL_SERVICE_TOKEN 且一致（缺：重跑它自己的部署脚本，见 W5 交接单第 6 节）" same_secret "$d/.env" INTERNAL_SERVICE_TOKEN "$tok"
  done
  # page-service（自定义页面）直连 company / forms / datafactory，2026-12-07 前一律不带口令：要有 W5 的补头 Provider
  if pool_exists page; then
    check S1.CODE.page "page-service 已部署 W5 的补口令 Provider（Jdy2InternalTokenServiceProvider）" \
      has_text "$JDY2_ROOT/page-service/bootstrap/providers.php" 'Jdy2InternalTokenServiceProvider'
  fi
  # 日志：最近 LOG_HOURS 小时内被强制的服务不能再有缺口令 / 口令不一致的告警（已经强制了的服务不会再记告警，跳过）
  local n
  for s in "${ENF_SERVICES[@]}"; do
    if enforced_in_conf "$s" && [[ "$(env_val "$SVC/$s-service/.env" INTERNAL_TOKEN_ENFORCE)" == true ]]; then
      pass "S1.LOG.$s" "$s 已在强制状态，不看告警日志"; continue
    fi
    case "$s" in
      users|company) n=$(recent_events "$SVC/$s-service/storage/logs" 'jdy2\.internal_token\.(missing|mismatch|not_configured)') ;;
      forms)         n=$(recent_events "$SVC/forms-service/storage/logs" 'forms\.(internal_token_(missing|mismatch|not_configured)|missing_user_id)') ;;
      workflow)      n=$(recent_events "$SVC/workflow-service/storage/logs" 'workflow\.internal_token_(missing|mismatch|not_configured)') ;;
    esac
    check "S1.LOG.$s" "$s 最近 ${LOG_HOURS} 小时没有缺口令 / 口令不一致告警（现有 $n 条；按路径和 user_agent 查是谁）" test "$n" -eq 0
  done
}

# ======================================================================================================
# 第 1 节第 1 条（后半）：强制项在运行中的服务上已生效
# ======================================================================================================
verify_enforce() {
  section "S1V 审计强制项已打开并在运行中的服务上生效"
  local s up cp fp wp
  for s in "${ENF_SERVICES[@]}"; do
    check "S1V.CONF.$s" "jdy2.conf：$s 在服务间口令强制范围内" enforced_in_conf "$s"
    check "S1V.ENV.$s" "$s-service .env INTERNAL_TOKEN_ENFORCE=true（没有就是还没跑 apply-overlay.sh backend）" \
      test "$(env_val "$SVC/$s-service/.env" INTERNAL_TOKEN_ENFORCE)" == true
  done
  check S1V.Z018 "JDY2_FORMS_SCOPE_GUARD 不是 off" test "${JDY2_FORMS_SCOPE_GUARD:-on}" != off
  check S1V.Z016 "JDY2_AUTH_MEMBER_RECHECK 不是 false" test "${JDY2_AUTH_MEMBER_RECHECK:-true}" != false
  up=$(app_port users); cp=$(app_port company); fp=$(app_port forms); wp=$(app_port workflow)
  # .env 还没强制的服务不打「不带口令」探测：结果必然不对，还会在它日志里多记告警
  for s in "${ENF_SERVICES[@]}"; do
    if [[ "$(env_val "$SVC/$s-service/.env" INTERNAL_TOKEN_ENFORCE)" != true ]]; then
      fail "S1V.PROBE.$s" "$s 还没在强制状态，不做不带口令的探测"
      continue
    fi
    probe_no_token "$s"
  done
  # 带口令必须能通（不是 401/403）：口令写错时会把所有调用方都拒掉
  check S1V.TOKEN.company "company：带口令能取套餐额度（200）" \
    test "$(code_tok -H 'X-Company-Id: 1' "http://127.0.0.1:$cp/api/v1/internal/plan-quota-limits?keys=ai_traffic_quota")" == 200
  check S1V.TOKEN.forms "forms：带口令不再是 401" \
    bash -c '[[ "$1" != 401 && "$1" != 000 ]]' _ "$(code_tok -H 'Accept: application/json' -H 'X-Company-Id: 1' -H 'X-User-Id: 1' "http://127.0.0.1:$fp/api/v1/forms/designer/definitions")"
  check S1V.TOKEN.workflow "workflow：带口令不再是 401" \
    bash -c '[[ "$1" != 401 && "$1" != 000 ]]' _ "$(code_tok -H 'Accept: application/json' -H 'X-Company-Id: 1' -H 'X-User-Id: 1' "http://127.0.0.1:$wp/api/v1/approval-flows")"
  # 网关整体：登录态之外的冒烟（无效 token 回 401，不是 500 / 403）
  check S1V.GW "网关：无效 token 回 401" \
    test "$(code_of -H 'Accept: application/json' -H 'Authorization: Bearer jdy2-b2-selfcheck-invalid' "http://127.0.0.1:$GW_PORT/api/v1/plans")" == 401
}

probe_no_token() {   # 不带口令被拒（服务改了 .env 但没 config:cache / optimize:clear 时这里会露馅）
  local up cp fp wp
  up=$(app_port users); cp=$(app_port company); fp=$(app_port forms); wp=$(app_port workflow)
  case "$1" in
    users)
      check S1V.PROBE.users "users：不带口令调内部接口被拒（401/403）" \
        bash -c '[[ "$1" == 401 || "$1" == 403 ]]' _ "$(code_of -X POST -H 'Accept: application/json' "http://127.0.0.1:$up/api/v1/internal/jdy2/me-cache/forget")" ;;
    company)
      check S1V.PROBE.company "company：不带口令调 internal/company-menu-enable 回 403" \
        test "$(code_of -H 'Accept: application/json' "http://127.0.0.1:$cp/api/v1/internal/company-menu-enable")" == 403 ;;
    forms)
      check S1V.PROBE.forms "forms：不带口令回 401 INTERNAL_TOKEN_REQUIRED" \
        test "$(code_of -H 'Accept: application/json' -H 'X-Company-Id: 1' "http://127.0.0.1:$fp/api/v1/forms/designer/definitions")" == 401 ;;
    workflow)
      check S1V.PROBE.workflow "workflow：不带口令回 401 INTERNAL_TOKEN_REQUIRED" \
        test "$(code_of -H 'Accept: application/json' -H 'X-Company-Id: 1' "http://127.0.0.1:$wp/api/v1/approval-flows")" == 401 ;;
  esac
}

# ======================================================================================================
# 第 1 节第 2–5 条 + 总控追加项：代码已部署、证据已在交接单里
# ======================================================================================================
check_batch2() {
  local f n cronf
  section "S2 F §5：第 9、12、13、14、17、20 条有修复 / 真实环境证据（交接单 $HANDOFF）"
  check S2.F9   "F9 栏目级裁剪：网关已部署 Jdy2DelegationColumns + W2 交接单「已修」" \
    bash -c '[[ -f "$1" ]]' _ "$GW/app/Support/Jdy2/Jdy2DelegationColumns.php"
  check S2.F9H  "F9 W2 交接单结论" handoff_row W2.md 9 '已修'
  check S2.F12  "F12 submit 启动审批：网关 Jdy2DelegationGuard 有 DELEGATION_COLUMN_TYPE_UNAVAILABLE 分支" \
    has_text "$GW/app/Http/Middleware/Jdy2DelegationGuard.php" 'DELEGATION_COLUMN_TYPE_UNAVAILABLE'
  check S2.F12H "F12 W2 交接单结论" handoff_row W2.md 12 '已修'
  check S2.F13H "F13 effective-access 端到端：W2 交接单「已修（已测）」" handoff_row W2.md 13 '已测'
  check S2.F14  "F14 生效委托标记持久化：网关已部署 Jdy2DelegationActiveStore" has_file "$GW/app/Support/Jdy2/Jdy2DelegationActiveStore.php"
  check S2.F14H "F14 W2 交接单结论" handoff_row W2.md 14 '已修'
  check S2.F17H "F17 影子成员全有或全无 / 客户管理员不能编辑：W3 交接单「已修」" \
    bash -c 'grep -E "^\|[[:space:]]*17a" "$1" | grep 已修 >/dev/null && grep -E "^\|[[:space:]]*17b" "$1" | grep 已修 >/dev/null' _ "$HANDOFF/W3.md"
  check S2.F20H "F20 forms restore / revert 真实库实测：W3 交接单「已修」" handoff_row W3.md 20 '已修'
  check S2.F20  "F20「先改后删」完整恢复：partner 的 DataChanges 已带 revert（W3 交接单第 4 节给 W4 的补丁已合入并部署）" \
    any_file_has "$PT/app/Modules/Delegation" "\\\$body\\['revert'\\]"
  check S2.REST "F §5 其余条目在 W1–W4 交接单里逐条有结论（每个编号至少一行「已修 / 接受」）" f_rest_covered

  section "S3 G §5：回滚残留、立即派发、沙箱图片、生产写口真实跑通"
  # 类名 / 文件名 / 表名 / 迁移名按 W1 交接单 §1.2、§1.4、§1.5、§1.8 核对（集成 WK，2026-12-07）
  check S3.DEL   "上游撤销接口：company / forms / print 已部署 W1 的沙箱撤销控制器（补丁 57）" \
    bash -c '[[ -f "$1" && -f "$2" && -f "$3" ]]' _ "$SVC/company-service/app/Http/Controllers/Jdy2SandboxUndoPublishController.php" \
      "$SVC/forms-service/app/Http/Controllers/Jdy2SandboxUndoDefinitionsController.php" "$SVC/print-service/app/Http/Controllers/Jdy2SandboxUndoPrintTemplatesController.php"
  check S3.P57   "补丁 57 已打：三个服务 bootstrap/providers.php 有 jdy2-W1 撤销口 Provider" \
    bash -c 'grep -qF "jdy2-W1: company sandbox undo provider" "$1" && grep -qF "jdy2-W1: forms sandbox undo provider" "$2" && grep -qF "jdy2-W1: print sandbox undo provider" "$3"' _ \
      "$SVC/company-service/bootstrap/providers.php" "$SVC/forms-service/bootstrap/providers.php" "$SVC/print-service/bootstrap/providers.php"
  check S3.UNDOTOK "撤销口令（XB2）：installer / company / forms / print 四方的 INSTALLER_UNDO_TOKEN 一致且非空（不一致时撤销口 403、回滚撤不干净）" \
    undo_tokens_match
  check S3.QUEUE "残留清理队列：partner 已部署 ResidualService + AdminResidualController，installer 已部署 ResidualCleanupHandler（kind residual_cleanup）" \
    bash -c '[[ -f "$1" && -f "$2" && -f "$3" ]] && grep -qE "residual_cleanup.*ResidualCleanupHandler" "$4"' _ "$PT/app/Modules/Sandbox/Services/ResidualService.php" \
      "$PT/app/Modules/Sandbox/Http/AdminResidualController.php" "$IN/app/Tasks/ResidualCleanupHandler.php" "$IN/app/Tasks/TaskRegistry.php"
  check S3.QTBL  "残留清理队列表 sbx_residuals 已建（partner 迁移 2026_12_09_600001）" has_table "${DB_PREFIX}partner" sbx_residuals
  check S3.DISP  "发布不等 cron：installer 已部署分通道调度 LaneRegistry + 立即派发 Dispatcher" \
    bash -c '[[ -f "$1" && -f "$2" ]]' _ "$IN/app/Tasks/LaneRegistry.php" "$IN/app/Tasks/Dispatcher.php"
  check S3.LOCK  "企业写锁表 installer_company_locks、图片映射表 installer_oss_maps 已建" \
    installer_b2_tables
  check S3.OSS   "沙箱图片复制：installer 已部署 OssCopier + OssClient" \
    bash -c '[[ -f "$1" && -f "$2" ]]' _ "$IN/app/Tenant/OssCopier.php" "$IN/app/Tenant/OssClient.php"
  check S3.H     "W1 交接单写了 HttpProductionWriter 在服务器 /tmp 真实服务上的发布与回滚结果" \
    bash -c '[[ -f "$1" ]] && grep -q HttpProductionWriter "$1" && grep -qE "回滚" "$1"' _ "$HANDOFF/W1.md"
  check S3.MIG   "installer 迁移 2026_12_09_610001_installer_lanes_and_oss_maps 已跑" migrated "${DB_PREFIX}installer" '2026_12_09_610001'

  section "S4 卡在 PUBLISHING 的委托单有平台端处理入口"
  check S4.ROUTE "partner 路由里有平台端 force-terminate" has_text "$PT/routes/modules/delegation.php" 'force-terminate'
  check S4.H     "W4 交接单写了第 24 条结论" handoff_row W4.md 24 '已修'

  section "S5 Y §4 遗留（W5）"
  check S5.PREFILL "退出原因预填：InstancePresenter 有 applyReasonPrefill" has_text "$PT/app/Modules/Flow/Services/InstancePresenter.php" 'applyReasonPrefill'
  check S5.REFUND  "已退出主体违约金撤销后发起 WALLET_REFUND 复核单：ExitedPenaltyRefunds 已部署并注册" \
    bash -c '[[ -f "$1" ]] && grep -q ExitedPenaltyRefunds "$2"' _ "$PT/app/Modules/Core/Services/ExitedPenaltyRefunds.php" "$PT/app/Modules/Core/CoreServiceProvider.php"
  check S5.SEED    "SW_STD_JOIN 新种子版本：FlowSeeder 有 applyUpgrades" has_text "$PT/database/seeders/FlowSeeder.php" 'applyUpgrades'
  check S5.REVIEW  "PARTNER_REVIEW 审核岗至少 2 人（资金类双人审核）" review_post_staffed

  section "S6 总控追加：W2 网关 / W3 users-service 运行条件"
  check S6.NOTIFY "网关 POST /api/v1/internal/jdy2/delegation/notify 不带口令回 404" \
    test "$(code_of -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' --data '{}' "http://127.0.0.1:$GW_PORT/api/v1/internal/jdy2/delegation/notify")" == 404
  check S6.ACTIVE "网关 storage/app/jdy2-delegation-active 能被 $RUN_USER 写（不存在时父目录可写也算）" \
    dir_writable_by_run_user "$(env_val "$GW/.env" JDY2_DELEGATION_ACTIVE_DIR)" "$GW/storage/app/jdy2-delegation-active"
  check S6.SPOOL  "委托审计 spool 目录可写，所在分区剩余 ≥ ${JDY2_DELEGATION_SPOOL_MIN_FREE_MB:-20}MB" spool_ok
  check S6.W3MIG  "users-service 迁移 2026_12_09_700001（委托会话重试队列）已跑" migrated "${DB_PREFIX}newcube_users" '2026_12_09_700001'
  cronf=$(grep -lsE 'jdy2:delegation-session-flush' /etc/cron.d/jdy2-* 2>/dev/null | head -1 || true)
  check S6.W3CRON "每分钟 cron：users-service artisan jdy2:delegation-session-flush（/etc/cron.d/jdy2-*）" test -n "$cronf"
  check S6.CRON   "cron 服务在运行" cron_ok

  section "S7 第二批部署本身"
  check S7.PT     "partner-service 健康（/up 200）" test "$(code_of "http://127.0.0.1:${JDY2_PARTNER_PORT:-9229}/up")" == 200
  check S7.PTMIG  "partner 迁移 2026_12_09_500001 / 500002（委托）、600001（沙箱残留）已跑" migrated_both "${DB_PREFIX}partner"
  # product/32 C1：平台管理端「上线准备」里选过的测试企业也认（jdy2.conf 写了的优先）
  local tc="${JDY2_B2_TEST_COMPANY_ID:-}"
  [[ -n "$tc" ]] || tc=$(runuser -u "$RUN_USER" -- /usr/bin/php "$PT/artisan" partner:launch-value test_company_id --no-interaction 2>/dev/null | tail -1 || true)
  check S7.TEST   "选好了演练用测试企业（平台管理端「上线准备」，或 jdy2.conf 的 JDY2_B2_TEST_COMPANY_ID）" \
    bash -c '[[ "$1" =~ ^[1-9][0-9]*$ ]]' _ "$tc"
}

# F §5 其余条目：10、11、15、16、18、19、21–26 在 W1–W5 交接单表格里（或 F.md 原文条目本身标了「已补」）至少有一处「已修 / 接受 / 已补」
f_rest_covered() {
  local i miss="" files=()
  for f in W1.md W2.md W3.md W4.md W5.md F.md; do [[ -f "$HANDOFF/$f" ]] && files+=("$HANDOFF/$f"); done
  (( ${#files[@]} )) || return 1
  for i in 1 2 3 4 5 6 7 8 10 11 15 16 18 19 21 22 23 24 25 26; do
    # 假设类（1–8）在 F.md 本身就是「必须同时成立的机制」，不是未修项；只要求其余条目有结论
    (( i <= 8 )) && continue
    { grep -hE "^\|[[:space:]]*\**$i([a-z]|[[:space:]]|[^0-9|])" "${files[@]}"; grep -hE "^$i\. " "$HANDOFF/F.md" 2>/dev/null; } \
      | grep -E '已修|接受|已补' >/dev/null || miss="$miss $i"   # 不用 -q：pipefail 下上游会 SIGPIPE（141）
  done
  [[ -z "$miss" ]] || { printf '        缺结论的编号：%s\n' "$miss"; return 1; }
}
migrated() {   # migrated <库> <迁移名前缀>：migrations 表里有这一行（只读）
  guard_db "$1"
  local n; n=$(mysql_root -N -e "SELECT COUNT(*) FROM \`$1\`.migrations WHERE migration LIKE '$2%'" 2>/dev/null || echo 0)
  [[ "$n" =~ ^[0-9]+$ ]] && (( n > 0 ))
}
cron_ok() { cron_service >/dev/null; }
# 第二批 partner 迁移：W3/W4 的 2026_12_09_500001（回滚票据）、W4 的 500002（报表索引）、W1 的 600001（sbx_residuals）
migrated_both() { migrated "$1" '2026_12_09_500001' && migrated "$1" '2026_12_09_500002' && migrated "$1" '2026_12_09_600001'; }
installer_b2_tables() { has_table "${DB_PREFIX}installer" installer_company_locks && has_table "${DB_PREFIX}installer" installer_oss_maps; }
undo_tokens_match() {   # 只在 shell 内比较，不打印、不进子进程参数。XB2（RB2 P1-2）：撤销口改认 installer 专用口令
  local s want; want=$(env_val "$IN/.env" INSTALLER_UNDO_TOKEN)
  [[ -n "$want" ]] || return 1
  for s in company forms print; do same_secret "$SVC/$s-service/.env" INSTALLER_UNDO_TOKEN "$want" || return 1; done
}
has_table() {   # has_table <库> <表>：information_schema 里有这张表（只读）
  guard_db "$1"
  [[ "$2" =~ ^[a-z0-9_]+$ ]] || return 1
  local n; n=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$1' AND table_name='$2'" 2>/dev/null || echo 0)
  [[ "$n" == 1 ]]
}
review_post_staffed() {
  local db="${DB_PREFIX}partner" code="${JDY2_PARTNER_DUAL_REVIEW_POST:-PARTNER_REVIEW}" n t
  guard_db "$db"
  [[ "$code" =~ ^[A-Z0-9_]+$ ]] || return 1
  # 表名按 A 包的约定（pf_review_posts / pf_review_post_members）；表结构不同时这一项会失败，人工核对后可 JDY2_B2_SKIP="S5.REVIEW"
  t=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$db' AND table_name='pf_review_post_members'" || echo 0)
  [[ "$t" == 1 ]] || return 1
  n=$(mysql_root -N -e "SELECT COUNT(DISTINCT m.user_id) FROM \`$db\`.pf_review_post_members m JOIN \`$db\`.pf_review_posts p ON p.id = m.post_id WHERE p.code = '$code'" 2>/dev/null || echo 0)
  [[ "$n" =~ ^[0-9]+$ ]] && (( n >= 2 ))
}
dir_writable_by_run_user() {   # <配置的目录（可空）> <缺省目录>
  local d="${1:-$2}"
  [[ -d "$d" ]] || d=$(dirname "$d")
  [[ -d "$d" ]] && runuser -u "$RUN_USER" -- test -w "$d" 2>/dev/null
}
spool_ok() {
  local d free min="${JDY2_DELEGATION_SPOOL_MIN_FREE_MB:-20}"
  d=$(env_val "$GW/.env" JDY2_DELEGATION_SPOOL_DIR); d=${d:-$GW/storage/app/jdy2-delegation-audit}
  dir_writable_by_run_user "$d" "$d" || return 1
  [[ -d "$d" ]] || d=$(dirname "$d")
  free=$(df -Pm "$d" 2>/dev/null | awk 'NR==2{print $4}')
  [[ "$free" =~ ^[0-9]+$ ]] && (( free >= min ))
}

# ======================================================================================================
# 写 jdy2.conf（改前备份；dry-run 只打印）
# ======================================================================================================
BACKUP=""
backup_conf() {
  (( DRY )) && return 0
  [[ -n "$BACKUP" ]] && return 0
  guard_path "$JDY2_BAK"
  install -d -m 700 "$JDY2_BAK"
  BACKUP="$JDY2_BAK/jdy2.conf.b2-$(date +%Y%m%d%H%M%S)"
  cp -p "$JDY2_CONF" "$BACKUP"; chmod 600 "$BACKUP"
  log "已备份 jdy2.conf → $BACKUP（恢复：bash $0 restore $BACKUP）"
}
conf_set() {   # conf_set <键> <值>：值都是开关 / 服务名，不是密钥，可以打印
  local k="$1" v="$2" old
  old=$(grep -E "^$k=" "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  if [[ "$old" == "$v" ]]; then log "  $k 已经是 $v"; return 0; fi
  if (( DRY )); then log "  [dry-run] 将把 $k 从「${old:-未写}」改成「$v」"; return 0; fi
  backup_conf
  set_env "$JDY2_CONF" "$k" "$v"
  log "  $k：「${old:-未写}」→「$v」"
}
merged_enforce_list() {
  local cur s out
  cur=$(printf '%s' "${JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES:-}" | tr -d ' ')
  out=$cur
  for s in "${ENF_SERVICES[@]}"; do [[ ",$out," == *",$s,"* ]] || out="${out:+$out,}$s"; done
  printf '%s' "$out"
}
finish() {   # finish <通过后要人跑的命令…>
  printf '\n'
  if (( FAILS )); then
    warn "有 $FAILS 项不满足：$FAILED_IDS"
    warn "本次没有改 jdy2.conf。逐项处理后重跑；确需人工豁免的，总控书面确认后在 jdy2.conf 写 JDY2_B2_SKIP=\"编号 …\""
    exit 1
  fi
  log "自检全部通过"
}

case "$MODE" in
  check)
    precheck_enforce; verify_enforce; check_batch2
    finish
    log "check 模式不改任何东西。按顺序：enforce → apply-overlay.sh backend → verify → open"
    ;;
  enforce)
    precheck_enforce
    finish
    section "写 jdy2.conf：三个审计强制项"
    conf_set JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES "$(merged_enforce_list)"
    conf_set JDY2_FORMS_SCOPE_GUARD on
    conf_set JDY2_AUTH_MEMBER_RECHECK true
    (( DRY )) && { log "dry-run：没有写 jdy2.conf"; exit 0; }
    log "接着人跑：bash $JDY2_BIN/apply-overlay.sh backend（写各服务 .env 并刷缓存），再 bash $0 verify"
    log "出问题回退：bash $0 restore ${BACKUP:-<备份文件>}，再 apply-overlay.sh backend"
    ;;
  verify)
    verify_enforce
    finish
    log "审计强制项已生效。下一步：bash $0 open --dry-run"
    ;;
  open)
    verify_enforce; check_batch2
    # lib.sh 的同一口径再算一遍：委托开关写 true 之后会不会被 24 / apply-overlay 强制写回 false
    if ! JDY2_PARTNER_DELEGATION_ENABLED=true partner_delegation_effective 2>/dev/null | grep -x true >/dev/null; then
      fail S1V.LIB "lib.sh partner_delegation_effective 判定审计强制项未齐（24 / apply-overlay 会把委托写回 false）"
    fi
    finish
    section "写 jdy2.conf：委托 + 沙箱"
    conf_set JDY2_PARTNER_DELEGATION_ENABLED true
    conf_set JDY2_PARTNER_SANDBOX_ENABLED true
    (( DRY )) && { log "dry-run：没有写 jdy2.conf"; exit 0; }
    log "接着人跑：bash $JDY2_BIN/24-partner-service.sh → bash $JDY2_BIN/apply-overlay.sh backend → bash $JDY2_BIN/25-installer-service.sh selftest → bash $JDY2_BIN/24-partner-service.sh selftest"
    log "然后按 product/partner-handoff/W5-演练手册.md 用测试企业跑一遍；不通过：bash $0 close，再跑 24 + apply-overlay.sh backend"
    ;;
  close)
    section "写 jdy2.conf：关委托 + 沙箱（审计强制项不动）"
    conf_set JDY2_PARTNER_DELEGATION_ENABLED false
    conf_set JDY2_PARTNER_SANDBOX_ENABLED false
    (( DRY )) && { log "dry-run：没有写 jdy2.conf"; exit 0; }
    log "接着人跑：bash $JDY2_BIN/24-partner-service.sh → bash $JDY2_BIN/apply-overlay.sh backend"
    ;;
  restore)
    [[ -n "$RESTORE_FROM" && -f "$RESTORE_FROM" ]] || die "restore 要给备份文件（$JDY2_BAK/jdy2.conf.b2-*）"
    case "$RESTORE_FROM" in "$JDY2_BAK"/jdy2.conf.b2-*) ;; *) die "只接受 $JDY2_BAK/jdy2.conf.b2-* 备份" ;; esac
    section "写 jdy2.conf：从 $RESTORE_FROM 恢复 5 个键"
    for k in JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES JDY2_FORMS_SCOPE_GUARD JDY2_AUTH_MEMBER_RECHECK JDY2_PARTNER_DELEGATION_ENABLED JDY2_PARTNER_SANDBOX_ENABLED; do
      v=$(grep -E "^$k=" "$RESTORE_FROM" | tail -1 | cut -d= -f2- || true)
      if [[ -z "$v" ]] && ! grep -qE "^$k=" "$RESTORE_FROM"; then
        # 备份里没有这个键 = 当时用缺省值：写回缺省值（不删行，免得别的脚本 ensure_conf_default 又追加）
        case "$k" in JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES) v="" ;; JDY2_FORMS_SCOPE_GUARD) v=on ;; JDY2_AUTH_MEMBER_RECHECK) v=true ;; *) v=false ;; esac
      fi
      conf_set "$k" "$v"
    done
    (( DRY )) && { log "dry-run：没有写 jdy2.conf"; exit 0; }
    log "接着人跑：bash $JDY2_BIN/apply-overlay.sh backend → bash $JDY2_BIN/24-partner-service.sh"
    ;;
esac
