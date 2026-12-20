# AIK 交接单 · AI 生成增强集成（契约 17，AG1 + AG2 → 总控）

> 2026-12-07。只改本地工作区，没有执行任何改变 git 状态的命令；服务器只用了 `/tmp/jdy2-ai-AIK/`（已删）与临时库 `jdy2_tmp_ai_AIK`（已删），没动 /opt/jdy2、/etc、线上库，没重启服务，没跑 server/*.sh；全程没有读出、写入或打印任何密钥值。
> 没碰：market-service、installer-service/app/Market、网关 Market*、billing-service、ai-service/app/Market 与 ToolsController、短信登录相关（Jdy2Sms* / Jdy2Auth* / users-service / 登录页）、委托第二批发布切分、Jdy2Delegation*、InjectPartnerMenus、InjectBillingPlatformMenu。

## 1. 做了什么

**补丁（overlay/patches.d）**
- `81-ai-models-platform.mjs`（= AG1-patch-ai-models.mjs）、`82-ai-rules.mjs`（= AG2-patch-ai-rules.mjs 去掉 ai-system/routes.ts 那一段）。78 / 79 已被委托 / 市场占用，排到 80-ui 之后。两者与 76-billing-platform 用同一组锚点（只在锚点前后插入、锚点不变，互不冲突）。
- ai-settings / ai-settings_rules 的路由 meta 直接写进 overlay 自己的 `vueweb/src/views/ai-system/routes.ts`：那是 overlay 新增文件，apply-overlay 每次 rsync 都会把它还原，锚点补丁打在它上面每次都会「新打 1 处」。
- `product/ai-handoff/AG1-patch-ai-models.mjs`、`AG2-patch-ai-rules.mjs` 留作原件，以 patches.d 里的为准。

**网关菜单**（`overlay/newcube/backend/app/Http/Middleware/Jdy2GatewayResponseFilter.php`，原来就负责 AI 页面的菜单下发；`config/jdy2_guard.php`）
- 企业端：`menu_grant_ai` 缺省加 `ai-settings,ai-settings_rules`（与 ai-system / ai-studio 同一条件：ai-service acl/me 说 can.read，问不到退回「有 CUBE 系统设置菜单」）。
- 平台端：新键 `menu_platform_ai`（`JDY2_GW_MENU_PLATFORM_AI`，缺省 `platform-manage_ai-models,platform-manage_ai-rules`，置空即关）。只给「平台企业 + 超级管理员」（与 ai-service 的 ModelsController / 平台规则接口同一判断）；挂在「平台管理」下，没有这一级就补上（排在个人中心前），写法同 InjectBillingPlatformMenu，幂等。
- 新测试 `tests/Feature/Jdy2AiMenuGatewayTest.php`（6 个）。

**前端**
- `views/ai-system/index.vue` 头部加「生成规则」按钮（`router.hasRoute('ai-settings_rules')` 为真才显示）。
- `views/ai-studio/modules/context-strip.vue`：附件按钮旁常驻「附件会发送给第三方大模型（如 Kimi）分析」，提示里也写；不能上传时显示后端给的原因（企业关了附件 / 未授权外部 AI），只授权了一类文件时提示只能传哪类。`service/api/ai-context.ts` 补 3 个可选字段。

**附件 / 联网受企业「外部 AI 授权」约束**（总控决定；**已按第 6 节改为默认开启**；平台已有 `ai_company_consents`，即「AI 小工具 → 外部 AI 授权」，只读复用）
- 新 `ai-service/app/Domain/Context/ExternalAiGate.php`：附件要 allow_external_ai，图片再要 allow_images、文档再要 allow_files；联网调研要 allow_external_ai。没有授权行按 `tools.consent.default_allow`（生产 false）。问不到按未授权。
- 接入：`AttachmentService::capabilities`（enabled / disabled_reason / images_allowed / files_allowed）、`store`（422 `EXTERNAL_AI_NOT_ALLOWED`）、`analyze`（真正外发前再核，撤销授权后识别直接 failed，不调模型）；`ResearchService::availability`（reason `consent_required`，自动调研与手动搜索都走它，不调模型不花钱）。AG1 的企业开关照旧叠加。
- 总开关 `AI_CONTEXT_REQUIRE_CONSENT`（`config/ai_models.php` 的 `consent.required`，缺省 true）。
- 授权里的「服务商名单」没核：那份名单（config/tools.php，归小工具）只列 deepseek / zhipu / tencent-ocr，没有 kimi，按名单核会让设过名单的企业永远用不了。
- 新测试 `tests/Feature/AiContextConsentTest.php`（4 个）。

**page-service 生成页面计费按委托归属**（W3 的透传方式）
- `app/Support/Billing/BillingClient.php`：reserve / commit 加可选 `$delegate`，带了就发 `X-Delegate-Id`、体里放 `payer_company_id`；billing 不可用进待补账时把归属存进 payload 的 `_delegate`，`flushPending` 取出来照带。acquire / release / check 不带。
- `app/Billing/PageBilling.php`：`startAssist(..., ?array $delegate)` 预留时带、记在任务 billing 段；`finishAssist` 提交时带（`runDelegate()`：billing 段优先，旧任务退回 state.delegate）。
- `app/Page/Assistant/Assistant.php`：只把内部接口（auto 模式，ai-service 交来的）带的归属传给 startAssist；手动做页面的请求没有归属（网关不许委托会话进 pages 接口）。
- `app/Billing/AiService.php::report` + `RunSink`：每次模型调用记点数（ai-service `/internal/usage`）带 `X-Delegate-Id / X-Delegate-Payer-Company-Id` 头，ai-service 的 DelegateAttribution 在请求里交给 billing。
- `tests/Feature/BillingIntegrationTest.php` 加 1 个用例（预留、提交、待补账补交都带归属；无归属时一字不差）。

**自定义页面栏目：差异同步与回滚**
- 同步：自定义页面栏目不在蓝图 columns 里，`BlueprintSyncer` 不会删它（加用例）；`ImportBlueprintJob::runSync` 同步后调 `CustomPagePublisher::publishAfterSync` 补建新判成自定义页面、还没建的（与首次发布同一个发布器，在做 / 做好的不再交，失败只标「待生成」，不影响同步结果）。
- 回滚：`PublishController::rollback` 在删应用成功后调 `CustomPagePublisher::resetAfterRollback`，把指向该应用的行退回 spec_ready / spec_pending、清掉栏目 / 页面 / 任务号（原来停在 generating / ready，重新发布后 publishable() 不挑它们，页面永远建不出来）。
- `tests/Feature/AiCustomPageTest.php` 加 2 个用例。

**部署脚本**
- `server/08-ai-service.sh` 第 2b 节（Kimi）：密钥依次取 jdy2.conf `JDY2_AI_KIMI_API_KEY` → `JDY2_PAGE_MOONSHOT_API_KEY` → `/opt/jdy2/page-service/.env` 的 `MOONSHOT_API_KEY`；用 lib.sh 的 `set_env` 写 ai-service `.env` 的 `KIMI_API_KEY`；回填 jdy2.conf 的 `JDY2_PAGE_MOONSHOT_API_KEY`、`JDY2_AI_KIMI_API_KEY`（只在为空时写，flock 同 ensure_conf_secret；值不是 `[A-Za-z0-9._-]+` 时不回填并提示，因为 jdy2.conf 会被 source）；全程 bash 内读写，只报位数。型号 `KIMI_CHAT_MODEL` / `KIMI_VISION_MODEL` 取页面服务模型链里第一个 kimi-*（`JDY2_PAGE_AI_MODELS` → page .env 的 `AI_MODELS_PAGE` / `PAGE_AI_MODELS`），缺省 `kimi-k3.1-pro`；可用 `JDY2_AI_KIMI_CHAT_MODEL` / `_VISION_MODEL` / `_BASE_URL` 覆盖。
- 08 migrate 之后核对 6 个迁移（2026_12_11_100001–100004、200001–200002）文件在、已执行，否则 die。
- `server/22-page-service.sh`：`AI_SERVICE_URL`、`AI_INTERNAL_TOKEN` 移到页面助手开关之外，总是写；随后 `env_same` 与 ai-service/.env 比对（不打印）。不写 `KIMI_API_KEY`；.env 里手工配了与 MOONSHOT 不同的 KIMI_API_KEY 时只提醒。
- `page-service/config/models.php`：改成 `MOONSHOT_*` 有值时优先、`KIMI_*` 只兜底（AG1 原来是 KIMI 优先，会让别名盖掉现有密钥）。
- `server/jdy2.conf.example` 补 `JDY2_AI_KIMI_API_KEY` 等说明。

## 2. 验证（服务器 /tmp/jdy2-ai-AIK，叠了当前全部 overlay；用完已删）

| 项 | 结果 |
|---|---|
| 补丁幂等 | `/opt/jdy2/{newcube,vueweb}` 副本叠 overlay 后连跑 patch-upstream 两次：第一次新打 54 处（含别的智能体尚未部署的补丁；81 / 82 各 3 处），第二次 **新打 0 处、已打过 434 处**，rc=0 |
| ai-service 全量 | sqlite 内存库，composer dev：**884 个全过**（改完测试后再跑一遍全量确认）（AG1+AG2 的 878 + 本次 6） |
| page-service 全量 | **24 个全过**（原 23 + 本次 1） |
| 迁移 | 临时库 `jdy2_tmp_ai_AIK`（root socket）：migrate → status 6 个 Ran → rollback --step=6 → 再 migrate 都通过；库已删。08 里核对迁移用的 LIKE 转义在 MySQL 上实测过 |
| 网关全量 | `.env` 换成 `.env.example`、sqlite 内存库（不连线上库）：271 个，**失败 18 个**，与存量清单逐类相同（Dashboard×5、FormDesigner×1、Forms×5、MemberMenuGrant×2、SystemApps×4、SystemColumns×1）；`Jdy2AiMenuGatewayTest` 6 个全过 |
| 前端 | `/opt/jdy2/vueweb` 副本（软链 node_modules）叠全部 overlay + 补丁：`vite build --mode prod` **成功**，elegant 生成了 platform-manage_ai-models / ai-rules、ai-settings_rules。`vue-tsc --noEmit --skipLibCheck`：src **171** 条，**超过 170 的目标 1 条，但不是本次引入**：把 AIK 的 4 个前端改动还原后在同一棵树上再跑一次，同样 171 条、按文件逐条分布完全相同；本次改动 / AG1 / AG2 的文件 0 条。多出来的来自树里其它在改的部分（登录页、wechat 路由、locale 的登录键等，不在本包范围） |
| apply-overlay 情景 | 再 rsync 一遍 overlay 后打补丁：81 / 82 仍是 0 处新打（另有 18 处属别的包打在 overlay 自有文件上的补丁，每次 rsync 后都会重打，与本包无关） |
| 脚本 | `bash -n` 08 / 22 通过；没有在服务器上执行 |

## 3. 部署要加的

- jdy2.conf：可不加任何键（08 自动从 page-service/.env 取 Kimi 密钥并回填）。附件 / 联网与外部 AI 授权的关系见第 6 节（08 写 `AI_CONTEXT_REQUIRE_CONSENT`，缺省 true）。想关平台 AI 菜单：网关 `.env` 写 `JDY2_GW_MENU_PLATFORM_AI=`。
- ~~生产上企业默认没有外部 AI 授权、上线后全部置灰~~ —— 已按用户拍板改为默认开启，见第 6 节。
- 网关 `.env` 若已显式设过 `JDY2_GW_MENU_GRANT_AI`，要手工加上 `ai-settings,ai-settings_rules`（当前 server/ 脚本不写这个键）。
- 迁移、cron / worker：无新增（迁移随 08 的 migrate 执行）。

## 4. 风险、矛盾与未做

1. **未用真实 Kimi 调通**（AG1 遗留）：部署后按第 5 节在「AI 模型主备」页探测 chat / vision；报 400 设 `KIMI_JSON_MODE=false`。问数 agent 仍只用原客户端（后续）。
2. 契约 / AG1 原写「JDY2_AI_KIMI_API_KEY 也写进 page-service 的 KIMI_API_KEY」，与总控后定的「别名不得覆盖 MOONSHOT_API_KEY」冲突，按后者：22 不写 KIMI_API_KEY，page-service 配置改为 MOONSHOT 优先。
3. 差异同步里删掉某个分组时，挂在其下的自定义页面栏目会怎样取决于平台删分组的行为（未验证，可能报错进同步错误清单）；page-service 那边挂在已删栏目上的旧页面记录（回滚后）不清理。
4. 外部 AI 授权的「服务商名单」未核（名单里没有 kimi，见第 1 节）；如要核，需在 config/tools.php（小工具 / 市场范围）里加 kimi 选项。
5. page-service 委托计费只接到「ai-service 按需求书交来的任务」；手动做页面的请求本来就进不了委托会话。billing-service 侧是否已按 payer 扣费沿用 W3 / H7 的既有逻辑，没改。
6. AI 设置里还没有 AG1 企业开关（联网 / 附件）的前端页面（AG1 §5-8），接口已有，本次没做。

## 5. 部署 AI 生成增强的脚本顺序与体检命令

顺序（代码先同步到 /opt/jdy2/src 与 bin，按现有流程）：
1. 同步代码：ai-service、page-service、overlay（含 patches.d/81、82）、server/*.sh 到服务器（sync-src / push-dir，按现行做法）。
2. `bash /opt/jdy2/bin/08-ai-service.sh` —— 写 KIMI_*、回填 jdy2.conf、migrate 并核对 6 个迁移。
3. `bash /opt/jdy2/bin/22-page-service.sh` —— 总是写 AI_INTERNAL_TOKEN 并与 ai-service 比对。
4. `bash /opt/jdy2/bin/apply-overlay.sh backend` —— 网关菜单（Jdy2GatewayResponseFilter / jdy2_guard）。
5. `bash /opt/jdy2/bin/apply-overlay.sh frontend` 或 `bash /opt/jdy2/bin/05-frontend.sh`（按现行做法）—— 打 81 / 82 补丁、重建前端。

体检（都不打印密钥）：
```bash
# Kimi 密钥与型号（只看有没有 / 位数）
for f in /opt/jdy2/ai-service/.env /opt/jdy2/page-service/.env; do echo "$f"; grep -E '^(KIMI_API_KEY|MOONSHOT_API_KEY)=' "$f" | awk -F= '{print "  "$1": "(length($2)>0?"有("length($2)"位)":"空")}'; grep -E '^KIMI_(CHAT|VISION)_MODEL=' "$f"; done
grep -E '^(JDY2_AI_KIMI_API_KEY|JDY2_PAGE_MOONSHOT_API_KEY)=' /opt/jdy2/jdy2.conf | awk -F= '{print $1": "(length($2)>0?"有":"空")}'
# 内部口令两边一致（只比，不打印）
bash -c 'source /opt/jdy2/bin/lib.sh; env_same AI_INTERNAL_TOKEN /opt/jdy2/page-service/.env /opt/jdy2/ai-service/.env && echo AI_INTERNAL_TOKEN 一致 || echo 不一致'
# 迁移
cd /opt/jdy2/ai-service && php artisan migrate:status | grep 2026_12_11
# 前端补丁：81 / 82 的标记都在（各 1 处 + 2 处）
grep -c 'jdy2-ai: AG[12] route' /opt/jdy2/vueweb/src/views/platform-manage/routes.ts /opt/jdy2/vueweb/src/locales/langs/zh-cn.ts /opt/jdy2/vueweb/src/locales/langs/en-us.ts
# 前端路由已生成
grep -c "platform-manage_ai-models\|platform-manage_ai-rules\|ai-settings_rules" /opt/jdy2/vueweb/src/router/elegant/routes.ts
# page-service 内部接口：不带口令 403；ai-service 模型状态（平台超管登录后在「平台管理 → AI 模型主备」点 chat / vision 的「探测」）
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:${JDY2_PAGE_PORT:-9224}/api/v1/page-internal/spec-capability
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:9213/api/v1/ai/meta
# 日志里看授权拦截 / 委托归属
grep -h 'ai.context.consent_lookup_failed\|ai.custom_page' /opt/jdy2/ai-service/storage/logs/laravel-*.log | tail
```

## 6. 追加（2026-12-08，总控 / 用户拍板）：附件分析与联网调研默认开启

**规则**（`ai-service/app/Domain/Context/ExternalAiGate.php`，仍只读复用 `ai_company_consents`，不改该表与小工具代码）：
- 企业**没有**授权记录 → 允许（不再看 `tools.consent.default_allow`，那是小工具「授权后启用」的口径）。
- 有记录且 `allow_external_ai=false`（超管在「AI 小工具 → 外部 AI 授权」里明确关闭 / 撤回）→ 附件与联网都禁止，studio 按钮置灰并写明「企业已关闭外部 AI」。
- 有记录且总开关开：图片附件再看 `allow_images`、文档附件再看 `allow_files`（都是超管明确勾选的结果）。
- 读授权记录异常 → 按禁止。上传与真正识别前各核一次（撤回后已上传的附件不会再外发）。
- 该表能表达「明确关闭」（有行 + 开关为 false），所以不需要往 AG1 开关表加字段。另外，**AI 系统设置**里新增「附件与联网」按钮（AI 管理员可见，`views/ai-system/components/context-settings-dialog.vue`），就是 AG1 的企业开关 `ai_context_settings`（默认 true），企业可在这里单独关附件 / 联网，关后同样置灰。
- 上传处常驻提示「附件会发送给第三方大模型（如 Kimi）分析」保留；对话框里两项开关也写了会发给第三方。

**配置 / 部署**：`config/ai_models.php` 的 `consent.required`（`AI_CONTEXT_REQUIRE_CONSENT`，缺省 true）含义改为「尊重企业明确关闭的外部 AI 授权」（true，默认）/「完全不看外部 AI 授权，只看 AI 系统设置的开关」（false）。08 现在显式写 `AI_CONTEXT_REQUIRE_CONSENT=${JDY2_AI_CONTEXT_REQUIRE_CONSENT:-true}`（只允许 true / false）；jdy2.conf.example 补了说明。

**测试**：`tests/Feature/AiContextConsentTest.php` 改为 6 个——没有记录 = 允许（并把小工具缺省口径设成拒绝来证明不依赖它）、明确关闭 = 上传 422 / 联网 consent_required / 不调模型、AI 系统设置开关可单独关、图片 / 文件单项、撤回后识别直接失败、关闭后再打开恢复。服务器 `/tmp/jdy2-ai-AIK` 重跑 ai-service 全量 **886 个全过**（884 + 2）。前端（新对话框 + AI 系统设置按钮）：同样方式重建副本，补丁连跑第二次新打 0 处，`vite build` 成功，vue-tsc src 仍 171 条（与第 2 节同一存量），本次改动的文件 0 条。`bash -n` 08 通过。副本与临时目录已删。
