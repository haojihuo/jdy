#!/bin/bash
# 组装 DV 精简集（只含 AI 鼠标搭建）到 dv/tree/。在本机仓库里跑：bash product/cube-ai-design/dv/mktree.sh
# 共享文件：取工作区版本（这些文件里开发服版和工作区版的差别只有 AI 鼠标的几行，2026-12-16 逐个核对过）；
# 例外 routes/*.php：取开发服现版，api.php 追加一行 require，6 个路由文件的 v1/ai 组加 BoundSessionGuard（工作区版 api.php 还带 XH 的 /internal/tools/consent，不带）。
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); R=$(cd "$HERE/../../.." && pwd); T=$HERE/tree; H=${DV_HOST:-root@64.83.33.218}
rm -rf "${T:?}"; mkdir -p "$T"; cd "$R"
NEW=$(git status --porcelain -uall | awk '$1=="??"{print $2}' | grep -E '^(ai-service/app/Domain/CubeBuild/|ai-service/app/Console/Commands/CubePruneCommand.php|ai-service/app/Infrastructure/Llm/DispatchGate.php|ai-service/config/cube_build.php|ai-service/database/migrations/2026_12_28_100001_create_ai_cube_tables.php|ai-service/routes/cube_build.php|ai-service/tests/Feature/CubeBuild/|ai-service/tests/Support/(CubeBlueprints|CubeDesigner|RunsCubeBuild).php|ai-service/tests/Support/CubeSim/|overlay/newcube/backend/app/Http/Middleware/Jdy2CubeActorGuard.php|overlay/newcube/backend/app/Providers/Jdy2CubeServiceProvider.php|overlay/newcube/backend/config/jdy2_cube.php|overlay/newcube/backend/tests/Feature/Jdy2CubeActorGuardTest.php|overlay/vueweb/src/jdy2/cube-ai/|overlay/patches.d/(99v-cube-ai-form|99w-cube-ai-float|99x-cube-ai-approval|99z-zz-cube-ai-late).mjs)')
SHARED="ai-service/app/Infrastructure/DeepSeek/DeepSeekClient.php ai-service/app/Infrastructure/DeepSeek/DeepSeekException.php ai-service/app/Domain/Generation/GenerationRunner.php ai-service/app/Domain/Generation/GenerationFailedException.php ai-service/app/Domain/Generation/Stages/FieldsService.php ai-service/app/Domain/Generation/SessionService.php ai-service/app/Http/Controllers/PublishController.php ai-service/app/Http/Controllers/ImportController.php ai-service/app/Http/Controllers/SystemsController.php ai-service/app/Http/Controllers/DemoDataController.php ai-service/app/Domain/Actions/Data/DemoGate.php ai-service/app/Http/Middleware/PlanGate.php ai-service/app/Jobs/RunChatJob.php ai-service/app/Jobs/RunClarifyJob.php ai-service/app/Providers/AppServiceProvider.php ai-service/app/Acl/AclService.php ai-service/app/Http/Controllers/SessionController.php ai-service/app/Http/Middleware/AiAccessControl.php ai-service/app/Http/Controllers/QuotaController.php overlay/newcube/backend/app/Providers/AiBridgeServiceProvider.php overlay/newcube/backend/app/Http/Middleware/Jdy2AuditTap.php"
for f in $NEW $SHARED; do mkdir -p "$(dirname "$T/$f")"; cp "$f" "$T/$f"; done
mkdir -p "$T/ai-service/routes"
# 路由文件一律取开发服现版，只加 D1 的 BoundSessionGuard（S11-1）那一处；不带别的包的路由改动
for r in api ai_rules studio_experts ai_context studio_actions studio_chat; do f="$T/ai-service/routes/$r.php"; scp -q "$H:/opt/jdy2/ai-service/routes/$r.php" "$f"
  grep -q 'BoundSessionGuard' "$f" || perl -0pi -e 's/AiAccessControl::class, PlanGate::class\]/AiAccessControl::class, \\App\\Domain\\CubeBuild\\Http\\BoundSessionGuard::class, PlanGate::class]/' "$f"
  [[ $(grep -c 'BoundSessionGuard' "$f") == 1 ]] || { echo "$r.php：BoundSessionGuard 没加上或加了不止一处"; exit 1; }; done
grep -q "cube_build.php" "$T/ai-service/routes/api.php" || echo "require __DIR__.'/cube_build.php'; // 契约 37：AI 鼠标搭建（开关默认关）" >> "$T/ai-service/routes/api.php"
# QuotaController：工作区版还带 RT4-6（额度页不用缓存，summary 第三个参数），开发服没有，退回开发服写法，只留 AI 鼠标（S11 复测 2）的几行
q="$T/ai-service/app/Http/Controllers/QuotaController.php"
perl -0pi -e 's/\n        \/\/ 额度页直接问 billing 拿最新数[^\n]*\n        \$summary = \$this->quota->summary\(\$companyId, \$detail, true\);/\n        \$summary = \$this->quota->summary(\$companyId, \$detail);/' "$q"
grep -q 'summary($companyId, $detail, true)' "$q" && { echo "QuotaController 的 RT4-6 没退掉"; exit 1; }
# FE_FROM=目录：前端（overlay/vueweb 和 cube 补丁）取这个目录里的旧版本，不取工作区（D4 还在改前端时用）
if [[ -n "${FE_FROM:-}" ]]; then rm -rf "${T:?}/overlay/vueweb" "$T"/overlay/patches.d/99[vwx]-cube-ai-*.mjs "$T"/overlay/patches.d/99z-zz-cube-ai-late.mjs
  cp -a "$FE_FROM/overlay/vueweb" "$T/overlay/vueweb"; cp "$FE_FROM"/overlay/patches.d/99[vwx]-cube-ai-*.mjs "$FE_FROM"/overlay/patches.d/99z-zz-cube-ai-late.mjs "$T/overlay/patches.d/"; echo "前端取自 $FE_FROM"; fi
# HOLD_FROM=目录 HOLD="路径 …"：这几个路径（文件或目录）取旧 tree 里的版本，不取工作区（别的包还没改完时用；旧 tree 里没有就删掉）
if [[ -n "${HOLD_FROM:-}" ]]; then for h in ${HOLD:?}; do rm -rf "${T:?}/${h:?}"; if [[ -e "$HOLD_FROM/$h" ]]; then mkdir -p "$(dirname "$T/$h")"; cp -a "$HOLD_FROM/$h" "$T/$h"; fi; echo "暂取旧版：$h"; done; fi
(cd "$T" && find . -type f | sed 's#^\./##' | sort | while read -r f; do printf '%s  %s\n' "$(md5 -q "$f" 2>/dev/null || md5sum < "$f" | cut -d' ' -f1)" "$f"; done) > "$HERE/tree.md5"
echo "精简集 $(wc -l < "$HERE/tree.md5") 个文件 → $T"
