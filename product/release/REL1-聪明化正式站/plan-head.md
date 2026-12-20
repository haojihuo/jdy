# 发布方案：AI 聪明化 → 正式站（jdy.jdyclouds.com）· 2026-12-18

> 只读准备的产物。写本方案时没有向正式站或开发服部署、重启、改动任何东西（开发服只在 /srv/jdy-work/REL1/ 放了本方案、清单和比对用的只读脚本）。
> 前提：用户 12-18 原话「复测通过后把聪明化推到正式环境」。**F5（H1–H9）的独立复测通过之前不开始第 4 节。**
> 时间都按服务器时间（EST）。

---

## 0. 结论先说

**推荐方案：「以开发服现版为准，整批带上已休眠的代码，用开关关掉 + 定点换回 R1/R3 的文件」，前端单独合一份。**

- 后端 ai-service 的改动在 12-16～12-18 之间被 30 个批次反复改过，聪明化的文件和「计划模式」「AI 鼠标搭建」「附件按消息」的文件互相缠在一起（ChatService 被 10 批改过，ModifyService 10 批，ProposalService 9 批）。**把它们逐行拆开再测一遍不现实**。
- 但每一路能不能「不生效」情况不同：
  - **PT 点数、计划模式、AI 鼠标搭建**：代码里有总开关，关着就走老路（已逐处核对，见 §2.2）。→ 代码带上、开关关死。
  - **R1 AI 应用权限**：**没有开关**，带上就生效（会话只给创建人看、旧的「AI 系统设置→权限设置」只能收回不能新增、提示语指向正式站没有的页面）。→ 这 13 个文件**换回 R1 之前的版本**（开发服有现成备份），1 个新文件不发。已在本地拼好目标树做过静态核对：没有任何地方再引用 R1 的类和字段。
  - **R3 对话上下文**：**没有开关**，带上就生效（超长对话会自动调便宜模型整理、教程问答换了目录策略）。→ 可以干净拆掉：8 个文件不发（保留正式站现版）、2 个文件换回 R3 之前的版本、ModifyService 只把 `historyText()` 一个方法体换回去。
  - **R4 流转设置**：ai-service 里只改了资料库 kb/*.json 的措辞（「审批流」→「流转」），正式站界面还叫「审批流」，**kb 一律不发**。
  - **CC 成本核算器**：ai-service 里没有它的文件（TokenUsage 兜底那项还没做），前端页面不带即可。
  - **XA 附件按消息**（12-16 的隐私修复，不在用户点名的单子里）：和聪明化缠得最紧、拆不动，**建议一起发**，需用户点头（见 §6）。
- 前端不能用开发服的包（里面有 R1 权限门、PT 点数页、CC 页、R3 记忆面板、R4 流转页、计划模式预览、AI 鼠标浮窗，而且 VITE 变量是开发服的）。要**以正式站 .9 上的前端源码为底，只叠聪明化那几批的前端改动（约 26 个文件）**，在 .9 上用正式站自己的 .env 构建。

**统计**
| 项 | 数量 |
|---|---|
| ai-service 正式站与开发服差异 | 292 个（开发服独有 156、内容不同 136；含 1 个 .phpunit 缓存、1 个 `._` 杂文件、3 个测试） |
| 其中本次发布 | **254 个**（新 145、改 109），其中 11 个用「R1/R3 之前」的备份版本、1 个（ModifyService）在开发服现版上换回一个方法 |
| 不发、保留正式站现版 | 38 个（R1 5、R3 13、PT 3、kb 13、测试与杂项 4） |
| docgen-service | 6 个（R2 草稿模式 3 + DG1 修复 3），正式站其余文件与开发服一致 |
| 数据库迁移 | 6 条待跑，全部只加表 / 加可空列 |
| 专家 | 正式站 3 位 → 5 位（mfg_quality、project_management 新增；safety_production 升版） |
| 前端 | 正式站→开发服 src 差异：新 82、改 112、少 3；本次只合聪明化 ≈26 个（见 §3.2） |
| 网关 / overlay | 不用改 |

---

## 1. 差异从哪来（核查方法与依据）

- 正式站 ai-service：.6 / .7 / .9 代码完全一致（只有 .9 的 kb/ai.json、kb/scenario.json 比 .6/.7 新，见 §3.6），停在 12-15。
- 开发服 /opt/jdy2/ai-service = 最新（/opt/jdy2/src/ai-service 是 12-15 旧快照，不能当发布源）。**本机 git 工作区也不能当发布源**：差异文件里 35 个内容和开发服不同、3 个不存在（F2–F5 的修复是在开发服工作目录里改完直接上的）。
- 归类依据：把开发服 12-16 以来每一次部署的备份目录（/root/jdy2-pre*、各 stage 目录、/opt/jdy2/backup/docgen-pre-*）里记录的文件清单逐一对上每个差异文件，得到「哪几批碰过它」（附录 A 第 3 列）。批次代号：
  - 聪明化：AI1/AI2/AI3（12-17 小白实测 A/B/C、D1–D3 合并）、D5、N111（计划模式复测 N1–N11 **+ S 大系统规模**）、MERGE（W1/W2/W3/R2/两个专家）、FIX18、F2、F3、F4、F5、F5b、F5c
  - CUBE = aimouse（12-16 AI 鼠标搭建，含 S10/S11 安全加固、「点停止更快停」）
  - PLAN = PLAN / PLANSEC / PLANTRIAL（计划模式第一期，**老板原话「做完在开发环境，不要上传到正式服务器」**，product/43 第 8 行）
  - XA（附件按消息）、R1/R1b/R1c/R1d、R3/R3b、PT1/PT2/PT3、R4b（12:21 改 kb）
  - 少数新文件备份里没记，按文件时间和交接单归：AttachmentScope + 迁移 2026_12_29 → XA；CountWhere → F4；DocRuleSkip → F5c；NoApprovalWish、Support/Text → F2；OnlyThese → FIX18；FakeCapability、RequirementLocks → AI1；PlannedFields → PLANTRIAL。

### 1.1 分类汇总（ai-service 292 个）

| 归类 | 文件数 | 说明 |
|---|---|---|
| 聪明化（只聪明化碰过） | 116 | 含 safety_production.json（S 大系统） |
| 新专家 | 6 | mfg_quality / project_management 两个 json、3 个生成脚本与 CSV、AiExpertSeeder |
| AI 鼠标搭建（只它碰过） | 52 | CubeBuild/* 全部、cube_build 配置与路由、迁移 2026_12_28 等 |
| 计划模式（只它碰过） | 23 | Plan/*、PlanController、Sync/*（原子同步）、AiGenPlan、3 条迁移 |
| R1 | 5 | AclController、CompanyProbe、GuideGate、MemoriesController、SessionOwner(新) |
| PT | 6 | PointsClient、PointsGate、config/points.php、RunToolBatchJob、RunToolWorkflowJob、HazardStep |
| R3 | 14 | Conversation/*、Guide* 5 个、InsightService、config/guide.php、迁移 2026_12_31 |
| R4 | 12 | kb/*.json（ai.json 同时含 W1 的看板条目） |
| XA | 4 | AttachmentScope、迁移、SessionContext、AttachmentTables |
| 测试 / 杂项 | 5 | |
| **多路共改（耦合点）** | **49** | 见 1.2 |

### 1.2 耦合点（被两路以上改过的文件）

| 组合 | 数 | 代表文件 |
|---|---|---|
| 计划模式 + 聪明化 | 24 | PlanDiff/PlanPreview/PlanService/ReferenceIndex/PlatformRefs（W1/W2 在上面加了看板、报表）、Sync/SyncExecutor/Precheck/Rollback/Steps（R2 生成规则同步挂在原子同步里）、BlueprintSyncer、ImportBlueprintJob、ExecutionReport、CapabilityAnswer/CapabilityGaps、ChatController、ProposalPrompt、RequirementParser、ScopeLimits、TurnStream、GenerationPresenter、Intent… |
| AI 鼠标搭建 + R1 | 8 | AclService、AiAccessControl、CubeAccess、CubeAudit、CubeBuildController、BoundSessionGuard、QuotaController、SystemsController |
| AI 鼠标搭建 + 聪明化 / 计划模式 | 9 | GenerationRunner、FieldsService、RunClarifyJob、SessionService、ImportController、PublishController、routes/api.php… |
| XA + 聪明化 (+计划模式) | 4 | **ChatService**（XA AI1 AI2 AI3 PLAN D5 MERGE F3 F4 F5）、**StudioSender**（XA AI1 AI3 PLAN）、RequirementService、AiGenSession |
| R3 + 聪明化 | 1 | **ModifyService**（AI1 AI2 AI3 D5 N111 R3 MERGE F2 F4 F5）—— R3 只改了 historyText() 一处 |
| R3 + AI 鼠标搭建 | 1 | routes/ai_context.php |
| AI 鼠标 + 计划 + R3 + R1 | 1 | SessionController（R3b 加删除会话时清记忆一行、R1b 加「只看自己的」一行） |
| AI 鼠标 + 计划 + 聪明化 + R3 + PT | 1 | **PlanGate**（PT 的点数分支、R3 的两条路由规则、S7 软预占、计划模式 resolve） |
| 聪明化 + PT | 1 | RunPipelineJob（PT 的 finishBuild 一行，开关关时直接 return） |
| R4 + 聪明化 | 1 | kb/ai.json |

完整逐文件表见**附录 A**。

---

## 2. 拆分可行性与推荐做法

### 2.1 只发聪明化需要哪些东西
聪明化自身 116 + 新专家 6 个文件，但它们**编译和运行时依赖**：
- 计划模式的 Plan/*、Sync/*、AiGenPlan、EditMode（W1/W2/R2 直接改在这些文件里；R2 的生成规则同步 DocRuleSync 同时挂在老同步和原子同步上）；
- XA 的 AttachmentScope（ChatService / StudioSender / RequirementService 直接调用）；
- AI 鼠标搭建的 BoundSession / BoundSessionGuard / DispatchGate 等（所有 studio 路由组都挂了 BoundSessionGuard；GenerationRunner / FieldsService 用 DispatchGate 做「点停止更快停」）；
- PT 的 PointsGate（PlanGate、RunPipelineJob 引用）。
所以**这些代码必须一起上，只能靠开关让它们不生效**。

### 2.2 带上代码但关开关，安全吗（逐路核对结论）

| 路 | 开关（只列键名） | 正式站现状 | 关着时的行为 | 结论 |
|---|---|---|---|---|
| PT 点数 | ai-service `AI_POINTS_MODE`（config/points.php `enabled`，默认 false）；billing 的 `BILLING_POINTS_MODE` 不动 | 两台都没这个键 | `PointsGate::enabled()` 为假：PlanGate 不进点数分支，走原来的「算力点判额 + 预占」；`finishBuild/finishToolRun/finishToolBatch/holdFixed` 开头都先判开关直接 return | **安全，完全走旧计费**。唯一差别是聪明化 S7 的「流水线按预估软预占」（能占多少占多少，不多拦人）。另外 PT 独有的 RunToolBatchJob / RunToolWorkflowJob / HazardStep 三个不发，留正式站现版，减少面 |
| 计划模式 | `AI_PLAN_MODE`、`AI_PLAN_ATOMIC_SYNC`、`AI_PLAN_SYNC_DELETE_ROLLBACK`（config/ai_models.php，**前两个默认 true**） | 没这些键 | `AI_PLAN_MODE=false`：EditMode::applicable 恒假、一律「直接改」、不建计划、原型接口 404；`AI_PLAN_ATOMIC_SYNC=false`：BlueprintSyncer 走老同步（R2 生成规则在老同步里也有，DocRuleSync 两边共用） | **必须在 .env 里显式写 false，而且要在换代码之前写好**（默认是开）。风险：开发服一直是 true，老同步 + 新 W2/R2 代码只有单元测试覆盖 → 演练里专门测（§5） |
| AI 鼠标搭建 | `JDY2_AI_CUBE_BUILDER_ENABLED`（默认 false）；网关同名开关正式站没有 | 没这个键 | 除状态查询外全部接口当作不存在；BoundSessionGuard 对没绑定的会话什么都不做（查不到表也兜底） | **安全**。`AI_CHAT_QUEUE` 不要配（正式站没有 ai-chat 专用 worker） |
| R1 权限 | **没有开关** | ai_acl_grants 0 行；只有企业超管能用 AI 工作台 | 带上会：①会话只给创建人看（同企业另一个超管看不到别人的会话）②「AI 系统设置→权限设置」只能收回不能新增 ③小工具搭建、问数等改按 apps 判，提示语指向正式站没有的「AI 应用权限」页 ④多调一个 company-service 内部接口 | **不能带上** → 换回 R1 之前版本（2.3） |
| R3 上下文 | **没有开关**（`AI_GUIDE_CATALOG` 只管教程问答目录） | — | 带上会：超 14 条 / 6000 字自动调便宜模型整理（花点数）、教程问答目录改「只列命中模块」 | 能拆就不发 → 换回（2.3） |
| R4 | 无 | 界面叫「审批流」 | ai-service 代码里没有「流转」措辞外泄（只 ArtifactsPrompt 一处是原有的「线上流转」） | kb 不发 |
| XA | 无 | — | 附件只在所在那条消息 / 那件事里给 AI 看 | 拆不动，建议发（需用户点头） |

### 2.3 R1 / R3 定点换回清单（已在本地拼出目标树并做静态核对）

**R1：换回 R1 之前的版本（都含 AI 鼠标搭建 12-16 的安全加固，不含 R1）**
| 文件 | 用哪个版本 |
|---|---|
| app/Acl/AclService.php | 开发服 /root/jdy2-preR1-20261217-103942/files/ai-service/ |
| app/Http/Middleware/AiAccessControl.php | 同上 |
| app/Domain/CubeBuild/CubeAccess.php | 同上 |
| app/Domain/CubeBuild/Http/CubeBuildController.php | 同上（preR1b 里那份已含 R1，不能用） |
| app/Http/Controllers/QuotaController.php | /root/jdy2-preR1b-20261217-120525/files/ |
| app/Http/Controllers/SystemsController.php | 同上 |
| app/Domain/CubeBuild/Http/BoundSessionGuard.php | 同上 |
| app/Domain/CubeBuild/CubeAudit.php | /root/jdy2-preR1d-20261217-123924/files/ |
| app/Http/Controllers/SessionController.php | /root/jdy2-preR3b-20261217-111157/ai-service.tar 里那份（= 开发服现版去掉 R1b 的「只看自己的」一行和 R3b 的「删会话清记忆」一行，已 diff 确认只差这两行） |
| app/Acl/CompanyProbe.php、app/Http/Controllers/AclController.php、app/Domain/Guide/Http/GuideGate.php、app/Domain/Memory/Http/MemoriesController.php | **不发**（R1 之前的版本 = 正式站现版） |
| app/Http/Support/SessionOwner.php | **不发**（R1 新文件） |

核对：上述版本 grep 不到 `SessionOwner / ai_apps / appsFromKeys / permKeys / AI 应用权限`；pre-R1 版本的 AiAccessControl 调用的 `AclService::stopCubeRunsOf` 在 pre-R1 AclService 里有。这几个文件在 R1 之后没有被聪明化任何一批改过（时间线核对）。**R1 的 bin/r1-ai-app-perm-migrate.php 绝不在正式站跑。**

**R3：**
| 文件 | 做法 |
|---|---|
| app/Insight/InsightService.php、app/Domain/Guide/GuideService.php、GuideAgent.php、GuideRetriever.php、Http/GuideChatController.php、config/guide.php、routes/guide.php | 不发（已核对：R3/R3b 之前的版本与正式站现版**逐字节相同**） |
| app/Domain/Context/Conversation/*（4 个）、Context/Http/ConversationController.php、Guide/Http/GuideConversationController.php | 不发（新文件，换回后没人引用） |
| routes/ai_context.php | 用 /root/jdy2-preR3-20261217-104012/ai-service/routes/ai_context.php（= 正式站版 + AI 鼠标的 BoundSessionGuard） |
| app/Domain/Generation/Modify/ModifyService.php | 开发服现版，**只把 `historyText()` 方法体换回 R3 之前的 23 行**（备份 /root/jdy2-preR3-…/ai-service/app/Domain/Generation/Modify/ModifyService.php 里同名方法；方法签名没变，HISTORY_LIMIT / NOT_HISTORY 常量现版还在）。已在本地按此拼好，结果放在 /srv/jdy-work/REL1/overrides/ 供演练比对 |
| app/Http/Middleware/PlanGate.php | 照开发服现版发：多出的两条 compress/clear 路由规则在路由不存在时不会命中，无副作用 |
| 迁移 2026_12_31_200001（ai_conversation_memories） | 可跑可不跑（空表）。推荐跑：以后用户同意上 R3 时只换代码 |

**静态核对结果**（本地目标树 = 正式站 .6 代码 + 254 个发布文件）：app/ 下所有 `App\…` 类引用都能找到文件（0 缺失）；routes / bootstrap / config / database 里引用的类 0 缺失；不再出现任何 R1/R3 符号。**没有做 php -l 和单元测试（本机无 php），放到演练里做。**

### 2.4 推荐与备选
- **推荐 A（上面这套）**：254 个后端文件 + 开关；R1/R3 定点换回。优点：每个聪明化文件都是开发服上经过狠测、复测的那一份；拆分只发生在边界清楚的 13+11 个文件上。缺点：正式站会带上休眠的计划模式 / AI 鼠标搭建 / PT 代码（关着），R1/R3 换回后的组合在开发服上**没有整体跑过** → 必须演练。
- 备选 B（逐行拆出纯聪明化）：要把计划模式、XA、AI 鼠标搭建从 ChatService、ProposalService、ModifyService 等几十个文件里逐段剥掉，等于重写一遍再全量复测，不推荐。
- 备选 C（连 R1/R3 一起上，只关开关）：违背用户「R1 不能在正式站生效」，不可取；R3 要用户另外点头。

---

## 3. 其他服务

### 3.1 docgen-service（R2 草稿模式 + DG1）
正式站 .6/.7/.9 三台代码一致；与开发服只差 6 个文件，没有别的未上线改动：
- R2：app/Docgen/Generate/Planner.php、app/Docgen/Generate/ValueMapper.php、app/Docgen/Rules/RuleValidator.php
- DG1：app/Docgen/Platform/CompanyClient.php、app/Docgen/Platform/FormsClient.php、app/Providers/AppServiceProvider.php
- docgen 只在 .9 运行（监听 127.0.0.1:9223 和 172.16.0.9:9223，cron jdy2-docgen-worker），.6/.7 上有代码但不跑；三台都发，保持一致。
- opcache validate_timestamps=On，可不 reload；为保险照样 reload php8.3-fpm。
- **顺序：docgen 必须先于 ai-service**（R2 交接单：ai-service 的默认草稿模式要求 docgen 已是新版）。
- 无迁移、无配置变化（.env 里 DOCGEN_GATEWAY_TOKEN、DOCGEN_GATEWAY_TOKEN_STRICT 都已有）。

### 3.2 前端
**不能用开发服的 dist。** 正式站当前 dist = index-ByQ0fu2w.js（12-16 01:45 构建），构建源码在 .9 的 /opt/jdy2/vueweb/src（12-16 04:40 改过一次，比 dist 晚 3 小时，**演练第一步要确认它就是线上包的源码**，见 §5）。dist 发在 edge .5 和 apps .6/.7。

开发服 src 比正式站 src 多 82 个、改 112 个、少 3 个（3 个测试）。按部署批次归类：
- **要合进来的聪明化前端（≈26 个，以正式站 src 为底，只叠这些批次的改动）**
  - 新文件：views/ai-studio/composables/plain-words.ts、use-tech-details.ts（AI1「说人话」）；views/ai-studio/modules/outline-scale.vue（N111/S 大系统规模卡）
  - AI1：views/ai-studio/composables/{describe-ops.ts,use-studio.ts,use-turn.ts}、views/ai-studio/index.vue、modules/{chat-panel.vue,completeness-badge.vue,field-inspector.vue,flow-canvas.vue,flow-inspector.vue,form-canvas.vue,generation-progress.vue,proposal-card.vue,stage-rail.vue,waiting-stage.vue}、modules/chat/{ai-message.vue,process-line.vue,thread.ts}
  - N111：service/api/ai-studio.ts、use-studio.ts、chat-panel.vue、modules/outline-extra.ts
  - MERGE（W1）：service/api/ai-studio.ts、modules/page-canvas.vue（**plan-preview 两个文件不要**）
  - F2：use-studio.ts、chat-panel.vue（「目录还没规划出来」「重新规划目录」）
  - F3：modules/thinking-block.vue（思考默认收起）
  - F4：chat-panel.vue、chat/ai-message.vue、chat/thinking-fold.vue、chat/thread.ts
  - XA（若用户同意发 XA）：modules/dock/dock-attachments.vue（附件页改只读历史）
- **要剥掉的混入段**：use-studio.ts（PLAN、PLANFE、R4）、chat-panel.vue（PLAN）、ai-message.vue（PLAN）、index.vue（PLAN、R4）、proposal-card.vue（PLAN）、completeness-badge.vue / flow-canvas.vue（R4 措辞）、ai-studio.ts（PLAN）、composer.vue（PLAN、Enter）。
- **一律不带**：jdy2/cube-ai/**（45 个，AI 鼠标浮窗）及 12-16 06:12 同批的 form-designer×9、member-picker×3、layouts/base-layout、cube-system×6、approval-flow-designer 若干、service/api/form-designer.ts；R1 的 jdy2-ai-app-gate.vue、jdy2/ai-app/access.ts、store/modules/route/index.ts、org-permission、home/index.vue、ai-system/index.vue、app-market/zero-paths、custom-page/routes、service/api/ai-system.ts；PT 的 points.ts、plan-center/*、billing-plans/*；CC 的 cost-accounting/*（15 个）、router/routes/index.ts、service/api/cost-accounting.ts；R3 的 dock-context.vue、ai-conversation.ts、dock.vue、dock-model.ts、ai-insight/index.vue、guide-chat/index.vue、cube-ai/ui/context-pane.vue；R4 的 approval-flow-designer、approval-app、jdy2/approval/*、router/elegant/*、typings/*、locales、market、biz-flow、customer-center、docgen/rules-dialog.vue、sys-ai-patterns；计划模式的 plan-preview/*（7 个）。
  - 「回车换行 / Ctrl+回车发送」（Enter 批，13 个文件）不是聪明化，**默认不带**，用户要的话另说（§6）。
- 合并方法：每个文件以**正式站 .9 src 版本为底**，把每个聪明化批次的「部署前 → 部署后」差异（开发服备份目录 vueweb-src / overlay-src / fe.patch 里都有）按时间顺序三方合并（git merge-file），冲突手工解；PLAN / R4 段不要。合完对 ai-studio 跑 vitest + vue-tsc（只看改动文件新错误），再整包构建。**这一步预计要一个前端执行者 2–4 小时**，冲突集中在 use-studio.ts、chat-panel.vue、ai-message.vue。
- 构建位置：.9（有 src、node_modules、正式站 .env，31G 内存，过去也在这里构建）。复制到 /opt/jdy2/vueweb-rel1/ 再构建，不碰线上 src；`nice -n 10`、NODE_OPTIONS=--max-old-space-size=8192；不复制、不打印 .env。
- 后端改了、前端没改会怎样：后端多出的字段旧前端忽略；但 F2 的「0 张表不出确认目录」、思考块收起、W1 看板预览都看不到。**前后端同一窗口发**。

### 3.3 数据库迁移（jdy2_newcube_ai，库在 .8，只在 .9 跑一次）
正式站 migrations 表最新是 2026_12_26_100001（只读查询确认）。待跑 6 条，全部只建表 / 加可空列，老代码不读：
| 迁移 | 属于 | 内容 | 建议 |
|---|---|---|---|
| 2026_12_28_100001_create_ai_cube_tables | AI 鼠标搭建 | 建 ai_cube_* 空表 | **必须跑**：SessionService 的会话列表、SystemsController、BoundSession::assertFree（发布 / 同步前检查）直接查 ai_cube_bindings，没表会报错 |
| 2026_12_29_100001_add_attach_scope_to_sessions | XA | ai_gen_sessions 加 attach_scope_json（可空） | 跑（发 XA 必须） |
| 2026_12_30_100001_add_edit_mode_to_ai_gen_tables | 计划模式 | 几张表加 edit_mode（可空） | **必须跑**：AiGenSession / AiGenMessage / StudioSender / TurnStream / GenerationPresenter 等直接读写这一列 |
| 2026_12_30_100002_create_ai_gen_plans_table | 计划模式 | 建 ai_gen_plans 空表 | 跑 |
| 2026_12_30_100003_create_ai_gen_sync_steps_table | 计划模式（原子同步） | 建 ai_gen_sync_steps 空表 | 跑（P-C 交接要求跑之前先备份 ai_gen_import_runs） |
| 2026_12_31_200001_create_ai_conversation_memories_table | R3 | 建空表 | 可选，推荐跑（见 2.3） |
做法：`sudo -u nginx php artisan migrate --force`（.9，ai-service 目录）；之前 mysqldump 备份（§4.1）。回滚不建议 migrate:rollback（会删列），留着无害。

### 3.4 专家 seed
- 正式站：safety_production v2、erp v1、safety_assessment v1。开发服：safety_production v3、mfg_quality v3、project_management v1，其余同。
- 跑一次 `sudo -u nginx php artisan db:seed --class=AiExpertSeeder --force`（.9）：mfg_quality、project_management 首次进库（正式站从 v1 起，内容 = 开发服 v3 / v1），safety_production 升一版（N111/S「大系统默认按行业完整体系建，标准档 40–60 张」），另外两个「已是最新」。
- 之前备份 ai_experts、ai_expert_packs、ai_expert_knowledge 三表。
- 刀具专家的 AQL 抽样 CSV 自动导入没做（M 交接 §6），上正式站不受影响。

### 3.5 配置（只列键名）
**ai-service .env（.6/.7/.9 三台都要改，先备份 .env）**
- 必须新增：`AI_PLAN_MODE`=false、`AI_PLAN_ATOMIC_SYNC`=false（是否也关原子同步待定，§6-1）、`DOCGEN_GATEWAY_TOKEN`（取 .9 /opt/jdy2/docgen-service/.env 同名值，不打印；没配时 R2 生成规则在发布 / 同步时会跳过并提醒，不算失败）
- .6/.7 建议新增 `ATOMIC_DOCGEN_URL`=http://172.16.0.9:9223（默认 127.0.0.1:9223 只在 .9 通；目前调 docgen 的地方都在队列任务里，而 worker 只在 .9，但 PlatformRefs 也引用 DocgenClient，配上更稳）。发布前从 .6 用 curl 探一次 172.16.0.9:9223 通不通（只读）
- 必须**保持没有 / 为 false**：`AI_POINTS_MODE`、`JDY2_AI_CUBE_BUILDER_ENABLED`、`AI_CHAT_QUEUE`、`AI_GUIDE_CATALOG`（R3 没发，此键无人读）
- 已核对正式站没有 `AI_OUTLINE_*` 覆盖（S 交接要求核对），新默认值（标准档 40–60）会生效
- 新增可选键（不配用默认）：AI_ESTIMATE_POINTS_BASE / AI_ESTIMATE_MINUTES_BASE / AI_ESTIMATE_FORMS_PER_MINUTE、AI_OUTLINE_STANDARD_MIN/MAX/LITE/GENERIC_MODULE、AI_OUTLINE_MEMBER_MIN/MAX_STANDARD、AI_CUBE_KEEP_DAYS、AI_CUBE_RATE_PER_MINUTE、AI_PLAN_TTL_DAYS、AI_PLAN_SYNC_DELETE_ROLLBACK、AI_POINTS_*（不配）
- 先确认正式站没有 config 缓存（bootstrap/cache/config.php），有的话改完 .env 要 `config:cache`
- billing-service 的 `BILLING_POINTS_MODE`：不碰（正式站 billing 没上 PT）
- 正式站 ai-service / survey-service 的 `GATEWAY_TOKEN_ENFORCE`、company-service 的 `INTERNAL_TOKEN_ENFORCE` 仍是关（R1 交接 F2 安全隐患），本次不改、不受影响，但请用户知悉

### 3.6 网关 / overlay / 资料库
- 网关（newcube backend overlay）：聪明化不需要改。开发服网关上 R1（AI 应用菜单裁剪）、CC（Jdy2GatewayResponseFilter）、计划模式、AI 鼠标搭建的改动都不带。聪明化没有新增路由（逐个比对了 routes/*.php，新增的只有 cube_build.php、studio_plan.php 两个休眠文件，和 R3 的 conversation 路由——R3 已换回）。ai-service 路由都在原来的 `/api/v1/ai-generator/*` 透传范围里。
- workflow-service 的 NoBranchHandling 措辞（「审批流」→「流转」）是 R4，不带。
- 资料库 kb：12 个 json 的差异几乎都是 R4 改名（approval.json 68 处、scenario.json 59 处…），**不发**。kb/ai.json 里 W1 的「对话里改看板」条目（ai.modify-dashboard）如要上，需要按「审批流」措辞手工做一份，属可选。
- **正式站既有不一致**：.9 的 kb/ai.json、kb/scenario.json（12-15 15:12）比 .6/.7 新（ai.json 8 条、scenario.json 2 条内容不同）。教程问答在 .6/.7 上跑，读的是旧版。与本次无关，是否顺手把 .9 的两份同步到 .6/.7 待定（§6）。
- 移动端（mobile-h5）：R1 的手机端改动不带；聪明化没有手机端改动。

---
