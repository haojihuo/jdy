# S · 大系统默认按行业完整体系建（2026-12-17）

按 product/45-大系统搭建规模方案.md 的 S1–S7 实现，外加协调追加的计划模式复测 N7。**只改了代码和测试，没部署，没动开发服 /opt/jdy2，没动 git，没调真实模型。**

## 1 做了什么（白话）

- 「帮我生成一个安全生产管理系统」这类「一套 / 系统 / 平台 / 大项目」的话，默认按行业完整体系建：安全生产勾上的 12 个模块蓝本 61 张 → 建 60 张（标准档夹在 40~60），每个模块都有，不再有整块模块消失。
- 三档：精简 15 张（「精简 / 小工具 / 一张表 / 一个台账」，或卡上选精简，或点数不够）；标准（默认）；完整（「完整 / 全部 / 全套」，连默认没勾的可选模块一起建，封顶 80）。话里看不出时：有 ≥30 张蓝本的专家按标准，否则精简。
- 客户给数字优先，且分三种意思：「就要 / 只要 / 一共 / 大概 N 张」照数；「N 张左右 / 起步 / 以上 / 多 / 至少 N 张」是下限（至少 N，蓝本更多照蓝本补）；「最多 / 不超过 / 以内」是上限。
- ScopeLimits 不再把「我们就一个工厂」「一共 3 个厂区」「就 3 个分公司要用」当成表数：数字后要跟 张/份/块，或「个」后紧跟 表、单、台账、模块、功能、东西、冒号，或「个」在句末。
- 提示词：标准 / 完整档恢复改造前的「一个模块通常 3~8 张、宁可拆细」「蓝本必须有，一张不能少，在此基础上补充」；精简档和客户说死数量时保持现在口径。
- 页面：数据流上限 = min(20, max(10, 表单数/3))；统计页 8→15；业务域看板 5→8；safety_production.json 报表 8→18 条（新增 10 条，见第 3 节）。按假模型跑，安全生产标准档 60 张表单 → 约 84 个页面。
- 目录确认卡加「规模」三档，每档显示表单数、页面数（含看板、统计页）、预计点数、分钟；点别的档只重新规划目录。点数不够标准档时，服务端先按精简规划，卡上和回复里说明原因（「本月还剩 200 点，按完整体系建（约 60 张、360 点）不够，先按精简版规划」）。
- 话里有「化工 / 危化 / 危险化学品 / 危险品 / 剧毒 / 易制毒 / 易制爆 / 易燃易爆 / 重大危险源」时，追问卡默认勾上「危险化学品管理」；「不涉及危化品」这种否定说法不勾。
- 通用模式（没有专家）：标准档每模块最多 6 张，合计不超过 40；超过 20 张时一个模块一次调用（防截断），20 张以内仍一次调用铺完。追问提示词在「一套系统」时改为 8~14 个模块、推荐约 80%~90%。
- 流水线开工按预估冻结点数（软预占，见第 4 节）。字段阶段的停止：现有的 DispatchGate 已经是每派一张前查一次停止标志（比「每 6 张」更细），没改。
- 回复：标准档说「按安全生产的完整体系搭了 60 张表单，生成后连同看板和统计页约 84 个页面。还有……可以继续加」；精简档照旧「先搭了 15 张核心表单……」。

### N7（计划模式复测，协调追加）
- 「就三张表：门店档案（门店名称、店长、地址）；巡检单（…）；整改单（…）」：追问卡上三张都默认勾上、标推荐（ScopeLimits::applyToModules 把客户点名的打开；ClarifyService::onlyWhatTheyNamed 改用 ScopeLimits 认出的点名清单，括号里的字段不再被当成表名）。
- 推荐答案跟着客户原话走：`ClarifyService::alignWithWords` —— 选项原文就在客户话里的只推荐它；客户说了某样「手打 / 手填 / 直接填」或「从××选」、这道题又在问「手填还是选」时，推荐和他说的一致的那几项。追问提示词也加了一条同样的要求。

## 2 改动文件

后端（ai-service）：
- `config/ai_generation.php`：outline_phase 新键 `lite`（兼容老的 AI_OUTLINE_SINGLE）、`standard_min/max`、`member_min/max_standard`、`generic_module`；estimate 新键 `minutes_base`、`forms_per_minute`
- `app/Domain/Expert/UserWish.php`：`$size`、`$countMode`
- `app/Domain/Expert/OutlinePhase.php`：分档、`limitFor/standardLimit/sizeFor`、`exact/bound/broad/needsModuleCalls/planned`、完整档带上可选模块、通用模式每模块名额、`sentence()` 措辞
- `app/Domain/Generation/Stages/OutlineService.php`：`generate($session, ?$size)`、`scaleFor`（点数不够降精简）、`scaleRecord`（蓝图 `outline_scale`）、通用模式按模块、按模块时补规则核对、`phaseText` 按档
- `app/Domain/Generation/Prompt/ExpertModuleOutlinePrompt.php`、`OutlinePrompt.php`、`ClarifyPrompt.php`
- `app/Domain/Generation/Stages/ClarifyService.php`：`tickIndustry`、`alignWithWords`、`onlyWhatTheyNamed` 认名单
- `app/Domain/Requirements/ScopeLimits.php`：`countIn` 收紧（S4）、`applyToModules` 打开点名的（N7）——都是在当前版本上增量改，已有用例全过
- `app/Domain/Generation/Stages/ArtifactsService.php`（`dataFlowLimit`）、`Artifacts/PageBuilder.php`（15 / 8）、`Artifacts/GenericDataFlows.php`（通用报表按表单数 4~12 条）
- `app/Billing/GenerationEstimate.php`：`pointsFor/minutesFor/pagesFor/tiers`，`remaining` 改 public
- `app/Billing/QuotaService.php`：`admit(..., $softReserve)`；`app/Http/Middleware/PlanGate.php`：流水线按预估软预占
- `app/Http/Presenters/GenerationPresenter.php`：outline / studio 视图加 `scale`
- `app/Http/Controllers/OutlineController.php`、`app/Jobs/RunOutlineJob.php`：POST /outline 可带 `size`（lite / standard / full）
- `resources/experts/safety_production.json`：data_flows 末尾追加 10 条，原有内容一字没动

前端（overlay/vueweb/src，都是增量）：
- `service/api/ai-studio.ts`：`AiOutlineSize / AiOutlineScaleOption / AiOutlineScale`、`AiStudioView.scale`、`generateStudioOutline(sessionId, size?)`
- `views/ai-studio/composables/use-studio.ts`：import 加 `AiOutlineSize`，新增并导出 `replanOutline(size)`；别的没动（同事的撤回 / unmet 改动都在）
- `views/ai-studio/modules/outline-scale.vue`（新）、`outline-extra.ts`（`scaleOptionText / scaleOptions`）、`outline-extra.test.ts`
- `views/ai-studio/modules/chat-panel.vue`：确认目录卡里加一行 `<OutlineScale>`，点数不够的提示加了「可以换成精简版」

测试：
- 新增 / 改：`tests/Feature/OutlinePhaseTest.php`（老用例按精简档钉住；新增三档、下限 / 上限、多专家 60、会话 9/11/12/13/15/39 回归、卡上换档、点数不够降精简、通用按模块、化工勾危化、N7 两条）、`tests/Fixtures/scale/safety-sessions.json`（开发服只读导出）、`tests/Unit/ScopeLimitsTest.php`（S4 十条 + 「就一个工厂」不裁）、`tests/Feature/SafetyProductionAcceptanceTest.php`（恢复原句「我是一家化工厂，要一套安全生产管理系统」，仍断言 ≥45 张、≥12 模块）
- 跟着行为改的老用例：`ExpertOutlineTest`（大树用例放开标准档上限；「没有专家一次要整棵树」改成小工具的说法）、`ExpertClarifyTest`（通用追问提示词 8~14；化工厂勾上危化）、`ExpertDataFlowTest`（报表 18 条后夹具 16 张表单要两批审批打印）

## 3 新增的 10 条报表（safety_production.json）

隐患按等级月度统计、隐患整改超期预警、职业健康体检到期预警、应急演练统计、安全检查得分统计、安全考核奖惩统计、相关方资质到期预警、安全目标责任书考核统计、设备点检异常统计、安全生产费用投入统计。槽位 code 都对过蓝本字段；`SafetyExpertPackTest::test_every_expert_data_flow_expands_into_a_publishable_graph` 逐条展开、校验通过。

## 4 测试结果（开发服 jdy-safe-run，工作目录 /srv/jdy-work/SCALE、/srv/jdy-work/SCALEFE）

- 跑过：ai-service 全套 phpunit（JDY_MEM=6G，当时服务器上没有别的重型任务）：2143 个，**只有基线那 6 个 RequirementsTest 失败**（2 错误 + 4 失败，名单和基线一致），没有新增失败。
- 跑过并通过：相关几组（OutlinePhase / ScopeLimits / SafetyExpertPack / ExpertOutline / SafetyProductionAcceptance / Clarify* / ExpertDataFlow / Quota* / Billing* / Generic* / Session35 / PageBuilder / Studio* / ExpertTeam*）354 个全过。
- 跑过并通过：`views/ai-studio`、`jdy2/cube-ai`、`utils` 下全部前端 node 测试（tsx --test）137 个，137 过。
- 跑过：`vue-tsc --noEmit --skipLibCheck` 退出码 2，共 178 个错误，**本次改动的文件（service/api/ai-studio.ts、use-studio.ts、chat-panel.vue、outline-scale.vue、outline-extra.ts）里 0 个**。178 和 P-B 交接单里同样这套目录拼法（upstream + overlay，node_modules 取自 PLAN-B）记的数一致；和任务里说的基线 132 对不上，应是拼目录的方式不同，没有在改动前的前端上再跑一遍对照。
- 没跑：前端构建（按要求留到部署时）、浏览器点击、真实模型。

## 5 部署时注意

1. **专家资料要重新灌**：库里的安全生产知识包是 seeder 灌的，部署后要跑 `php artisan db:seed --class=AiExpertSeeder --force`；seeder 发现知识包被手工修订过会跳过（日志「被手工修订过，跳过」），那就要人工合并这 10 条报表。
2. **正式站要查 `AI_OUTLINE_*` 覆盖**（本次没查正式站，只记下）：如果正式站设了 `AI_OUTLINE_SINGLE`，现在它作为精简档的兜底值仍生效；`AI_OUTLINE_TEAM / MAX / MEMBER_*` 有设置会盖住新默认。开发服按方案 45 核对过没有设置。
3. **点数**：默认从约 90 点（15 张）变成约 360 点（60 张）。每月 200 点的套餐会落到精简档并看到原因；建议上线前确认套餐和资源包口径。
4. **流水线软预占**：开工时按「表单数 × 6 点」预占，余额只够一部分时只占余额那么多，不会因为预估大而拒；开了余额续用 / 钱包不判额的企业照旧只占起步 20 点。预占 15 分钟过期（`AI_QUOTA_RESERVE_TTL`），80 张的大目录约 6 分钟跑完，够用。
5. 前端要和后端一起上：后端多了 `scale` 字段、POST /outline 多了可选 `size`，旧前端不认也不会坏；新前端配旧后端时规模行不显示。
6. 部署后建议一次真实模型复测：「我是一家化工厂，要一套安全生产管理系统」，只跑到目录确认（约 16 次调用、60 点），看张数、卡上三档、页面预估。会话 41 那句（N7）也只跑到追问卡即可。
7. 开发服 7:30 左右（服务器时间）看到 `uptime` 只有 7 分钟，说明又重启过一次，不是本次任务引起的（当时还没跑任何测试）。
