#!/usr/bin/env bash
# jdy2-market: MG —— 给二维码服务 qrstudio 装「应用市场内部口」（M3 §3.5 E3 方案 B：服务口令，不中转用户 token）。
#
# 用法：bash apply.sh <qrstudio 根目录 或 其 backend 目录> [--check | --dry-run]
#   线上：bash /opt/jdy2/bin/market-patches/qrstudio/apply.sh /opt/jdy2/qrstudio     （由 27-market-installer.sh 调）
#   --dry-run  只检查上游形状并列出将要做的动作，不写任何文件；形状对不上退出 1。
#   --check    不写文件，只判断是否已完整装好：已装好且与补丁一致退出 0；还没装 / 有文件过期退出 3；上游形状对不上退出 1。
#   不带参数   应用：形状检查 → 复制新文件 → 给 AuthPathMatcher 打一处锚点补丁。可反复执行，第二次全部「已是最新 / 已打过」。
#
# 做的事（只新增文件 + 一处注册点）：
#   1. 复制 files/main/** → backend/src/main/java/**（包 com.qrstudio.market：口令过滤器、控制器、服务、存储、DTO、异常出口）
#      复制 files/test/** → backend/src/test/java/**（JUnit 5 + Mockito + MockMvc，跟随 mvn test 跑）
#   2. auth/AuthPathMatcher.java 的 isPublic() 里、`String path = stripQuery(requestUri);` 之后插 4 行（带 marker 注释）：
#      /internal/market/** 不走津点云 Bearer（口令由先执行的 MarketInternalTokenFilter 验）。为什么要这一处：
#      上游 AuthTokenFilter 对所有非白名单路径都要 Bearer，市场口没有用户 token，不加白名单就永远 401。
#      过滤器和白名单用同一个 MarketInternalPaths.matches()，不会出现「绕过 Bearer 却没验口令」的路径。
#   3. jdy2-qr-heal：企业首次建二维码表中断后的自愈。新文件 tenant/provision/TenantFirstInitRecovery.java，
#      TenantDatabaseMigrationService.migrate() 开头插 1 行、TenantDatabaseProvisionService.waitUntilReadyOrFailed() 开头插 4 行。
#      只在首个版本从没成功过、二维码表全空时清掉重建；有数据只写告警日志，不动。
#
#   4. jdy2-qr-scope：二维码管理按所属系统核对（安全审计 RG-1）。新包 managescope/（拦截器 + 请求体核对，向网关
#      GET /api/v1/auth/manage-scope?for=qr 问范围，网关没有这个口时二维码管理一律 502，所以网关要先发）；
#      QrConfigService.resolveConfiguredMissingSystemIds() 开头插 3 行。扫码不受影响。
#
#   5. jdy2-qr-h5origin：扫码落地页把「平台没配移动 H5 地址」说成平台配置问题（RT3 R18，OB）。
#      ScanMobilePage.copyFor() 里 safeMessage 那一行之后插几行：只认 ENTRY_TARGET_MISSING 且原文是
#      「移动 H5 地址未配置」这一种，别的提示不变；跳转逻辑、状态码不变。
#
# 幂等标记：AuthPathMatcher.java 里出现 "jdy2-market: MG"、建表两个文件里出现 "jdy2-qr-heal" 即视为已打过；新文件逐个 cmp，相同则跳过。
# 注意：16-qrstudio.sh --update 会 git reset --hard（锚点补丁被还原，新文件是 untracked 会留下），
#       此时市场口会全部 401（失败即关闭，不会放开）。所以 16 --update 之后必须重跑本脚本并重新构建。
# 本脚本不构建、不重启服务；构建 / 替换 jar / 重启由 27-market-installer.sh 负责。
set -euo pipefail

MARK='jdy2-market: MG'
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MODE=apply
ROOT=""
for a in "$@"; do
  case "$a" in
    --check) MODE=check ;;
    --dry-run) MODE=dry ;;
    -h|--help) sed -n '2,22p' "${BASH_SOURCE[0]}"; exit 0 ;;
    -*) echo "未知参数：$a" >&2; exit 2 ;;
    *) ROOT="$a" ;;
  esac
done
[[ -n "$ROOT" ]] || { echo "用法: bash apply.sh <qrstudio 根目录> [--check|--dry-run]" >&2; exit 2; }
ROOT="${ROOT%/}"
if [[ -f "$ROOT/pom.xml" && -d "$ROOT/src/main/java/com/qrstudio" ]]; then
  BACKEND="$ROOT"
elif [[ -f "$ROOT/backend/pom.xml" && -d "$ROOT/backend/src/main/java/com/qrstudio" ]]; then
  BACKEND="$ROOT/backend"
else
  echo "不是 qrstudio 源码目录：$ROOT（找不到 backend/pom.xml 与 src/main/java/com/qrstudio）" >&2; exit 2
fi
MAIN="$BACKEND/src/main/java"
TEST="$BACKEND/src/test/java"
PKG="$MAIN/com/qrstudio"
MATCHER="$PKG/auth/AuthPathMatcher.java"
ANCHOR='        String path = stripQuery(requestUri);'
HEAL='jdy2-qr-heal'
HEAL_M="$PKG/tenant/provision/TenantDatabaseMigrationService.java";  HEAL_MA='    public void migrate(String jdbcUrl, String username, String password) {'
SCOPE='jdy2-qr-scope'
SCOPE_F="$PKG/qrconfig/service/QrConfigService.java";  SCOPE_A='    private Set<String> resolveConfiguredMissingSystemIds() {'
HEAL_P="$PKG/tenant/provision/TenantDatabaseProvisionService.java";  HEAL_PA='    private void waitUntilReadyOrFailed(long companyId, String tenantName) {'
H5O='jdy2-qr-h5origin'
H5O_F="$PKG/scan/service/ScanMobilePage.java";  H5O_A='        String safeMessage = StringUtils.hasText(message) ? message.trim() : "该二维码当前不可用。";'

# ---- 1. 上游形状：我们的代码依赖这些签名 / 约定，任何一个变了就别装（装上去要么编译不过，要么行为不对）
fail=()
need() { # need <相对 backend 的文件> <固定字符串>
  local f="$BACKEND/$1"
  if [[ ! -f "$f" ]]; then fail+=("$1 不存在"); return; fi
  grep -qF -- "$2" "$f" || fail+=("$1 里找不到：$2")
}
J=src/main/java/com/qrstudio
need "$J/auth/AuthPathMatcher.java"        'public static boolean isPublic(String requestUri)'
need "$J/auth/AuthTokenFilter.java"        'Ordered.HIGHEST_PRECEDENCE + 10'
need "$J/auth/AuthTokenFilter.java"        'AuthPathMatcher.isPublic(request.getRequestURI())'
need "$J/tenant/context/TenantContextFilter.java" 'Ordered.HIGHEST_PRECEDENCE + 20'
need "$J/tenant/context/TenantContextFilter.java" 'applyHeaderTenant'
need "$J/tenant/context/TenantContext.java" 'public static void setCompanyId(Long companyId)'
need "$J/tenant/provision/TenantDatabaseProvisionService.java" 'public void ensureProvisioned(long companyId, String tenantName)'
need "$J/qrcode/QrCodeIssueService.java"   'public List<QrCode> issueForConfig(QrConfig config)'
need "$J/qrcode/QrCodeIssueService.java"   'public void revokeByConfigId(long configId)'
need "$J/qrconfig/service/ConfigOperationLogService.java" 'public void record('
need "$J/qrconfig/service/ConfigOperationLogService.java" 'ACTION_DISABLE = "disable"'
need "$J/qrconfig/support/QrConfigPrintMetadata.java" 'public static String normalizeEntryPurpose(String purpose)'
need "$J/qrconfig/support/DisplayFieldNameMode.java" 'public static String responseMode('
need "$J/qrconfig/entity/QrConfig.java"    'private String clientRequestId;'
need "$J/qrconfig/controller/QrConfigController.java" '@RequestMapping("/api/v1/qr-configs")'
need "$J/qrconfig/controller/QrConfigController.java" '@GetMapping("/{id}")'
need "$J/integration/cube/service/CubeSystemService.java" 'public synchronized Optional<Set<String>> listVisibleFormIds('
need "$J/config/MybatisPlusConfig.java"    '@MapperScan("com.qrstudio.**.mapper")'
need src/main/resources/db/migration/tenant/V1__init_tenant.sql 'uk_qr_config_client_request_id'
# 路径前提：没有 context-path（完整路径就是 /internal/market/**）
if grep -qE '^\s*context-path\s*:' "$BACKEND/src/main/resources/application.yml" 2>/dev/null; then
  fail+=("application.yml 设置了 context-path：市场口路径前提不成立")
fi
if [[ -f "$MATCHER" ]] && ! grep -qF "$MARK" "$MATCHER"; then
  n=$(grep -cxF -- "$ANCHOR" "$MATCHER" || true)
  [[ "$n" == 1 ]] || fail+=("AuthPathMatcher.java 锚点出现 $n 次（应为 1）：$ANCHOR")
fi
for x in "$HEAL_M|$HEAL_MA" "$HEAL_P|$HEAL_PA" "$SCOPE_F|$SCOPE_A" "$H5O_F|$H5O_A"; do
  f=${x%%|*}; if [[ -f "$f" ]] && ! grep -qE "$HEAL|$SCOPE|$H5O" "$f"; then n=$(grep -cxF -- "${x#*|}" "$f" || true); [[ "$n" == 1 ]] || fail+=("$(basename "$f") 锚点出现 $n 次（应为 1）：${x#*|}"); fi
done
need "$J/tenant/provision/TenantDatabaseMigrationService.java" 'static final String TENANT_HISTORY_TABLE = "qr_flyway_schema_history";'
need "$J/tenant/provision/TenantDatabaseProvisionService.java" 'private void tryInitialize(long companyId, String tenantName)'
need "$J/tenant/provision/TenantDatabaseProvisionService.java" 'private final JdbcTemplate registryJdbcTemplate;'
need "$J/scan/service/ScanMobilePage.java" 'private record PageCopy(String kind, String title, String message, String description, String hint)'
need "$J/scan/service/UniappEntryUrl.java" '"移动 H5 地址未配置，无法跳转"'
if (( ${#fail[@]} )); then
  printf 'qrstudio 市场补丁：上游形状对不上，没有安装：\n' >&2
  printf '  ! %s\n' "${fail[@]}" >&2
  exit 1
fi

# ---- 2. 新文件
pending=0
copy_tree() { # copy_tree <补丁子目录> <目标根>
  local src="$HERE/files/$1" dst_root="$2" f rel dst
  while IFS= read -r -d '' f; do
    rel="${f#"$src"/}"
    dst="$dst_root/$rel"
    if [[ -f "$dst" ]] && cmp -s "$f" "$dst"; then
      echo "  = 已是最新  ${dst#"$BACKEND"/}"
      continue
    fi
    local what="新文件"; [[ -f "$dst" ]] && what="更新"
    pending=1
    case "$MODE" in
      apply) install -d -m 755 "$(dirname "$dst")"; install -m 644 "$f" "$dst"; echo "  + $what  ${dst#"$BACKEND"/}" ;;
      *)     echo "  ~ 将$what  ${dst#"$BACKEND"/}" ;;
    esac
  done < <(find "$src" -type f -name '*.java' ! -name '._*' -print0 | sort -z)
}
echo "qrstudio 市场补丁（$MODE）→ $BACKEND"
copy_tree main "$MAIN"
copy_tree test "$TEST"

# 目标包里若有补丁之外的旧文件（以前版本留下的），只提示不删：删源码要人看过
if [[ -d "$PKG/market" ]]; then
  while IFS= read -r -d '' f; do
    rel="${f#"$MAIN"/}"
    [[ -f "$HERE/files/main/$rel" ]] || echo "  ? 补丁里没有的文件（请人工确认是否删除）：src/main/java/$rel"
  done < <(find "$PKG/market" -type f -print0)
fi

# ---- 3. AuthPathMatcher 锚点补丁
if grep -qF "$MARK" "$MATCHER"; then
  echo "  = 已打过    AuthPathMatcher.java（$MARK）"
else
  pending=1
  if [[ "$MODE" == apply ]]; then
    tmp="$(mktemp)"
    awk -v anchor="$ANCHOR" '
      { print }
      $0 == anchor {
        print "        // jdy2-market: MG —— 市场内部口（/internal/market/**）不走津点云 Bearer：口令、企业头由先执行的"
        print "        // MarketInternalTokenFilter（HIGHEST_PRECEDENCE+5）校验，两处用同一个 MarketInternalPaths.matches()"
        print "        if (com.qrstudio.market.MarketInternalPaths.matches(path)) {"
        print "            return true;"
        print "        }"
      }' "$MATCHER" > "$tmp"
    cat "$tmp" > "$MATCHER"   # 用 cat 覆盖而不是 mv：保留原文件的属主 / 权限
    rm -f "$tmp"
    grep -qF "$MARK" "$MATCHER" || { echo "AuthPathMatcher.java 补丁写入失败" >&2; exit 1; }
    echo "  + 已打补丁  AuthPathMatcher.java"
  else
    echo "  ~ 将打补丁  AuthPathMatcher.java（锚点后插 5 行）"
  fi
fi

# ---- 4. 首次建表中断自愈（jdy2-qr-heal）：两个锚点后各插几行
heal() { # heal <文件> <锚点> <要插的内容> [标记，缺省 jdy2-qr-heal]
  local f="$1" tmp HEAL="${4:-$HEAL}"
  if grep -qF "$HEAL" "$f"; then echo "  = 已打过    $(basename "$f")（$HEAL）"; return 0; fi
  pending=1
  if [[ "$MODE" != apply ]]; then echo "  ~ 将打补丁  $(basename "$f")"; return 0; fi
  tmp="$(mktemp)"; ANCHOR_LINE="$2" INSERT="$3" awk '{ print } $0 == ENVIRON["ANCHOR_LINE"] { print ENVIRON["INSERT"] }' "$f" > "$tmp"
  cat "$tmp" > "$f"; rm -f "$tmp"
  grep -qF "$HEAL" "$f" || { echo "$(basename "$f") 补丁写入失败" >&2; exit 1; }
  echo "  + 已打补丁  $(basename "$f")"
}
heal "$HEAL_M" "$HEAL_MA" '        TenantFirstInitRecovery.beforeMigrate(jdbcUrl, username, password); // jdy2-qr-heal'
heal "$HEAL_P" "$HEAL_PA" '        if (TenantFirstInitRecovery.takeOverStale(registryJdbcTemplate, companyId)) { // jdy2-qr-heal：服务在建表途中被重启
            tryInitialize(companyId, tenantName);
            return;
        }'
# ---- 5. 按所属系统核对（jdy2-qr-scope，XL / RG-1）：核对在新文件 managescope/ 里，这里只让「系统已删除」的码不再出现在超管以外的列表里
heal "$SCOPE_F" "$SCOPE_A" '        if (com.qrstudio.managescope.QrManageScope.hideDeletedSystems()) { // jdy2-qr-scope
            return Set.of();
        }' "$SCOPE"

# ---- 6. 扫码落地页：平台没配移动 H5 地址时说清是平台配置（jdy2-qr-h5origin，OB / RT3 R18）
heal "$H5O_F" "$H5O_A" '        if ("ENTRY_TARGET_MISSING".equals(code) && safeMessage.startsWith("移动 H5 地址未配置")) { // jdy2-qr-h5origin
            return new PageCopy(
                    "invalid",
                    "无法跳转",
                    safeMessage,
                    "平台还没有配置手机端页面地址，这是平台的配置问题，不是这张二维码或入口码配错了，企业管理员自己改不了。",
                    "请联系平台管理员在「二维码与移动 H5」里配置手机端地址后重试");
        }' "$H5O"

case "$MODE" in
  check)
    if (( pending )); then echo "check：未装或有文件过期"; exit 3; fi
    echo "check：已完整安装"; exit 0 ;;
  dry) echo "dry-run：未写任何文件"; exit 0 ;;
  *) echo "完成。之后需要重新构建 jar 并重启 jdy2-qrstudio 才生效（由 27 负责）。" ;;
esac
