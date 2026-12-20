# M 合并 AI 聪明化（W1/W2/W3/R2/MQ/PM）上开发服 —— 合并负责人交接单

日期：2026-12-17（开发服时间 EST）。只动开发服 64.83.33.218，正式站不碰。不动 git，不开子智能体。

## 0 进度
- [x] 1 文件清单 + 线上/本地比对（本机 scratchpad：merge-new.txt 43 个新增、merge-mod.txt 50 个修改）
- [x] 2 开发服 /srv/jdy-work/MERGE（合并后）与 /srv/jdy-work/MERGEBASE（线上原样，同一套测试）跑全套并对比
- [x] 3 部署（后端 12:07、前端 12:22 EST；备份 + rollback.sh、seeder、env、reload、前端）
- [x] 4 部署后检查
- [x] 5 列出要重新同步换 DATEDIFF 公式的已发布系统（不执行）
- [x] 6 AQL CSV 自动导入评估

## 1 合入 / 排除
合入（ai-service）新增 43：
- app/Domain/Expert/AnswerLimits.php
- app/Domain/Generation/Artifacts/Dashboard/DashboardDesignPrompt.php
- app/Domain/Generation/Artifacts/Dashboard/DashboardDesigner.php
- app/Domain/Generation/Artifacts/Dashboard/DashboardLayout.php
- app/Domain/Generation/Artifacts/Dashboard/DashboardThemes.php
- app/Domain/Generation/Artifacts/Dashboard/WidgetSpec.php
- app/Domain/Generation/Artifacts/PlatformFormula.php
- app/Domain/Generation/Artifacts/PrintLayout.php
- app/Domain/Generation/Artifacts/ReportDraft.php
- app/Domain/Generation/Artifacts/ReportInference.php
- app/Domain/Generation/Artifacts/ReportSpec.php
- app/Domain/Generation/Chat/DataQuestion.php
- app/Domain/Generation/Contract/ChoiceLiterals.php
- app/Domain/Generation/DemoData/DemoDataShaper.php
- app/Domain/Generation/DocRules/DocRuleCheck.php
- app/Domain/Generation/DocRules/DocRuleFields.php
- app/Domain/Generation/DocRules/DocRuleInference.php
- app/Domain/Generation/DocRules/DocRuleMapper.php
- app/Domain/Generation/DocRules/DocRulePayload.php
- app/Domain/Generation/DocRules/DocRuleSaid.php
- app/Domain/Generation/DocRules/DocRuleStage.php
- app/Domain/Generation/DocRules/DocRuleWish.php
- app/Domain/Generation/DocRules/DocRules.php
- app/Domain/Generation/Modify/Ops/ApprovalOps.php
- app/Domain/Generation/Modify/Ops/DashboardDescriber.php
- app/Domain/Generation/Modify/Ops/DashboardDiff.php
- app/Domain/Generation/Modify/Ops/DashboardOps.php
- app/Domain/Generation/Modify/Ops/DocRuleDiff.php
- app/Domain/Generation/Modify/Ops/DocRuleOps.php
- app/Domain/Generation/Modify/Ops/FieldSense.php
- app/Domain/Generation/Modify/Ops/FormOps.php
- app/Domain/Generation/Modify/Ops/PrintOps.php
- app/Domain/Generation/Modify/Ops/ReportCoverage.php
- app/Domain/Generation/Modify/Ops/ReportIntent.php
- app/Domain/Generation/Modify/Ops/ReportOps.php
- app/Domain/Generation/Plan/DashboardPlanDiff.php
- app/Publish/DocgenClient.php
- app/Publish/Sync/DocRuleSync.php
- resources/experts/mfg_quality.json
- resources/experts/project_management.json
- resources/experts/tools/mfg_quality_aql_plan_rows.csv
- resources/experts/tools/mfg_quality_gen.py
- resources/experts/tools/project_management_gen.py

合入（ai-service）修改 50（与线上逐文件 diff 过，所有改动段都标着 W1/W2/W3/R2/质量/项目管理）：
- app/Domain/Expert/OutlinePhase.php
- app/Domain/Generation/Artifacts/DataFlowBuilder.php
- app/Domain/Generation/Artifacts/DataFlowCatalog.php
- app/Domain/Generation/Artifacts/GenericDataFlows.php
- app/Domain/Generation/Artifacts/PageBuilder.php
- app/Domain/Generation/Artifacts/PrintTemplateBuilder.php
- app/Domain/Generation/Chat/CapabilityAnswer.php
- app/Domain/Generation/Chat/ChatService.php
- app/Domain/Generation/Chat/IntentRouter.php
- app/Domain/Generation/Chat/ProposalService.php
- app/Domain/Generation/Contract/FieldNormalizer.php
- app/Domain/Generation/Contract/FormulaNormalizer.php
- app/Domain/Generation/DemoData/DemoDataPlan.php
- app/Domain/Generation/DemoData/DemoDataService.php
- app/Domain/Generation/Modify/BlueprintPatcher.php
- app/Domain/Generation/Modify/CapabilityGaps.php
- app/Domain/Generation/Modify/ChangeDiff.php
- app/Domain/Generation/Modify/ExecutionReport.php
- app/Domain/Generation/Modify/ModifyHonesty.php
- app/Domain/Generation/Modify/ModifyOps.php
- app/Domain/Generation/Modify/ModifyScope.php
- app/Domain/Generation/Modify/ModifyService.php
- app/Domain/Generation/Plan/PlanDiff.php
- app/Domain/Generation/Plan/PlanPreview.php
- app/Domain/Generation/Plan/PlanService.php
- app/Domain/Generation/Plan/PlatformRefs.php
- app/Domain/Generation/Plan/ReferenceIndex.php
- app/Domain/Generation/Prompt/ClarifyPrompt.php
- app/Domain/Generation/Prompt/DemoDataPrompt.php
- app/Domain/Generation/Prompt/FieldsPrompt.php
- app/Domain/Generation/Prompt/ModifyPrompt.php
- app/Domain/Generation/Prompt/ProposalPrompt.php
- app/Domain/Generation/Stages/ArtifactsService.php
- app/Domain/Generation/Stages/ClarifyService.php
- app/Domain/Generation/Stages/FieldsService.php
- app/Domain/Generation/Stages/OutlineService.php
- app/Http/Presenters/GenerationPresenter.php
- app/Jobs/ImportBlueprintJob.php
- app/Publish/BlueprintImporter.php
- app/Publish/BlueprintSyncer.php
- app/Publish/DemoData/DemoDataSeeder.php
- app/Publish/ImportProgress.php
- app/Publish/PageSchemaBuilder.php
- app/Publish/Sync/SyncExecutor.php
- app/Publish/Sync/SyncPrecheck.php
- app/Publish/Sync/SyncRollback.php
- app/Publish/Sync/SyncSteps.php
- config/atomic.php
- database/seeders/AiExpertSeeder.php
- resources/guide/kb/ai.json

前端 4 个（开发服 vueweb/src 为底，diff 只含 W1/R2 段）：service/api/ai-studio.ts、views/ai-studio/modules/page-canvas.vue、views/ai-studio/modules/plan-preview/plan-model.ts、views/ai-studio/modules/plan-preview/preview-overview.vue

排除（本地有、未上线、不属于这 6 路）：
- RT4 计费：app/Billing/*（含新 RoundBudget.php）、Support/Billing/BillingClient.php、QuotaController、config/deepseek.php（round 预占）
- consent：ToolsController::consentInternal、routes/api.php 的 /internal/tools/consent
- Insight：InsightService、InsightController、Insight/Agent/InsightAgent + 新 AnswerLinks/AnswerStream
- Guide/PlatformContent：Guide/Config/CardService、PlatformContent/PromptContentService + 新 StaffReview
- S19 internal-guard：bootstrap/app.php、bootstrap/providers.php
- config/tools.php（隐患识别 HTTP 说明）、Models/AiPromptTemplate.php
- R4 的 Publish/Sync/FlowNodeKindMapper.php（未接入）

## 2 开发服状态 / 脚本（/root/jdy2-MERGE-stage/，root 700）
- merge-files.tgz（93 个文件）、merge-new.txt、merge-mod.txt、live-md5.txt（比对时线上 50 个文件的 md5）、tests.tgz（本地整份 tests）、fe.patch（前端 4 文件）
- run-tests.sh：等没有 vite/phpunit 再依次跑 /srv/jdy-work/MERGEBASE（线上代码 + 本地 tests）和 /srv/jdy-work/MERGE（线上 + 合并），日志 run-tests.log、各自 full.log / junit.xml
- be.sh：预检(md5/新文件不存在/首页 200/php -l) → 备份 /root/jdy2-preMERGE-<时间>/（50 原文件 tar、.env、ai 表 + 专家三表 mysqldump、rollback.sh）→ .env 补 DOCGEN_GATEWAY_TOKEN（取 docgen-service 同名值，不打印）→ 换文件 644/755 → AiExpertSeeder → reload + queue:restart → curl + check.php（只读加载会话 40/42）
- fe.sh：须在 `flock /root/jdy2-fe.lock bash /root/jdy2-MERGE-stage/fe.sh` 下跑；/srv/jdy-work/MERGEFE 构建，标记核对，改名切换，失败自动回退
- 部署前基线：check.php 对线上旧代码：会话 40 forms=3 pages=4、会话 42 forms=61 flows=18 prints=61 pages=24，CHECK-OK；五个页面 200

## 5 要重新同步换 DATEDIFF 公式的已发布系统（只列，不执行）
数据工厂（jdy2_newcube_data_factory.df_flow_nodes）里公式含 DATEDIFF/TODAY() 的：
- 企业 24 · 会话 42「化工安全生产管理」（应用 7，发布蓝图 574）：6 条预警流 id 76/78/82/84/85/89（特种作业证书、特种设备检验、应急物资效期、隐患整改超期、职业健康体检、相关方资质到期）。部署后在工作台对会话 42「同步到系统」即可换成精确天数公式（W2：DataFlowBuilder 展开时 PlatformFormula::rewrite）。
- 企业 2 · 3 条（flow 19/21/24：特种作业证书、特种设备检验、应急物资效期）来自会话 8「厂区访客与动火作业审批系统」——那次发布 partially_succeeded，会话没有 published_blueprint_id，走不了同步；要么重新发布会话 8，要么在数据工厂手工改这 3 条公式。
- 企业 2 会话 1、企业 29 会话 20：蓝图里的 DATEDIFF 只在表单字段公式里（表单运行时公式，不是数据工厂求值器），不在 W2 修复范围。
- 企业 1（9 条，会话 2/3/34）按要求不动。

## 6 刀具专家 AQL 抽样 CSV：建系统时能不能自动导入（评估，本轮不做）
读了 resources/experts/tools/mfg_quality_gen.py、mfg_quality_aql_plan_rows.csv、Publish/DemoData/DemoDataSeeder.php、TenantWriter::createDemoInstance。
- 目标：表单 `frm_sampling_plan`「抽样规则与连续批履历」的子表 `plan_rows`「一次方案行」（lot_low 批量下界*、lot_high、row_severity*、orig_letter、aql*、eff_letter、eff_n*、ac*、re=公式）。
- 现状的缺口：CSV 只有 严格度/原字码/原行n/AQL/有效n/Ac/Re，**没有批量下界、上界**（子表必填），也没有有效字码；批量区间还取决于主表的「检验水平」（GB/T 2828.1 表 1），所以 CSV 不能原样灌。主表另有 5 个必填（检验系列、检验水平、缺陷等级、计数单位、当前严格度），而且这张表是 flow_form（两级审批），以「提交」建单会起审批。
- 现成能复用的：TenantWriter::createDemoInstance(app, definition, root_values, subform_values, createdBy, key) 已支持子表行；DemoDataSeeder 有 ApprovalWalker 能把审批走完；演示数据账本 ai_demo_instances 能记录。
- 结论：**能做，成本中等（约半天～1 天，含测试），不算「顺手」**。建议下一步：
  1. 生成脚本按表 1 给一般检验水平 II 补出每个字码的批量区间，把 CSV 换成知识包里的 `reference_rows`（form=frm_sampling_plan，主表一条模板值「GB/T 2828.1 通用模板·一般 II」，每个缺陷等级一条或三条，plan_rows 按严格度×AQL 展开）。
  2. KnowledgePack 透传该键；发布阶段在演示数据之后加一步「参考数据」：表单存在才灌，走 createDemoInstance + ApprovalWalker，账本里标 kind=reference，「清除演示数据」时跳过。
  3. 先核对平台子表单条行数上限（192 行）和 forms-service 请求体大小；不行就按严格度拆 3 条记录。
  4. 测试：MfgQualityExpertPackTest 加一条（行数、区间连续、Re=Ac+1），发布引擎测试加一条（灌入一次、重复发布不重复、清演示数据不删）。

## 3 测试对比（2026-12-17 12:06 EST，jdy-safe-run JDY_MEM=6G，vendor 从 R2DOC cp -a，同一份本地 tests）
- MERGEBASE（线上代码）：2326 个，67 错 + 103 败（大量是本地新测试测的还没上线的功能）
- MERGE（线上 + 本次合并）：2326 个，14 错 + 21 败 = 35 条，**全部在 MERGEBASE 里也失败，没有新增失败**：
  RequirementsTest 6（基线）；其余 29 条都是本次故意不带的未发布功能的测试：Rt4AiPointsTest 16、FlowNodeKindMapperTest 6（R4 第二批）、PlatformContentPromptsTest 2、Fd8ConsentTermsTest、Fd8InsightLabelsTest、GuideConfigTest、InternalGuardTest、RouteCoverageTest（consent 路由）各 1。
- 失败清单：开发服 /root/jdy2-MERGE-stage/MERGEBASE-fails.txt、MERGE-fails.txt

## 4 部署记录
### 4.1 后端（2026-12-17 12:06:53–12:07:07 EST，be.sh，日志 /root/jdy2-MERGE-stage/be-run.log）
- 93 个文件换上（root:root 644，新目录 755），没有迁移
- .env 补了 DOCGEN_GATEWAY_TOKEN（值取自 docgen-service/.env，未打印），root:nginx 640；无 config 缓存
- AiExpertSeeder：mfg_quality v1（21 模块/62 表/942 字段，排序 40）、project_management v1（17 模块/52 表/674 字段，排序 60）进库；老三位「已是最新」
- reload php8.3-fpm + queue:restart
- 检查：/ /ai-studio /login /ai-system /plan-center 全 200；check.php 只读加载会话 40（forms=3 pages=4）、42（forms=61 flows=18 prints=61 pages=24）CHECK-OK；ai-service 日志（时间按 +08）部署后无新 ERROR
- 备份：/root/jdy2-preMERGE-20261217-120653/（ai-service.tar 50 原文件、.env、ai-tables.sql.gz、ai-experts.sql.gz、new-files.txt、new-dirs.txt）
- **回退**：`bash /root/jdy2-preMERGE-20261217-120653/rollback.sh`（换回原文件、删新文件和新目录、还原 .env、专家三表还原到部署前、reload）；加 `--keep-experts` 不动专家表。会话/蓝图表全量在 ai-tables.sql.gz，还原会覆盖之后的新对话，另行确认
- 没做端到端：没用真实 docgen 对 AI 发布走一遍生成规则写入（口令已配，首次发布/同步时看导入进度里 doc_rules 一步）

### 4.2 前端
- 命令：`nohup bash -c "timeout 3000 flock /root/jdy2-fe.lock bash ./fe.sh > fe-run.log 2>&1; echo exit=\$? >> fe-run.log"`（在 /root/jdy2-MERGE-stage 下），12:07 EST 排进锁队列。结果看 fe-run.log 最后的 exit= 和 BACKUP=；回退 `bash /root/jdy2-preMERGEFE-<时间>/rollback.sh`

## 7 第二批：R4 流转设置的 AI 侧（协调人追加；额度紧，本轮只写方案和清单，没开工）
依据 product/studio-handoff/R4-流转设置.md §3。现状核实：
- `app/Publish/Sync/FlowNodeKindMapper.php` + `tests/Unit/FlowNodeKindMapperTest.php` 只在本地，开发服没有（本轮故意没带；合并后全套里它的 6 条失败就是因为类不在线上代码里，带上即过）。
- 两个新专家包的 `flow_hint`（mfg_quality 43 处、project_management 11 处提到告知确认/下发办理）**app 里没有任何代码读它**，只是标注；要映射得新写消费点。
- `BlueprintPatcher.php:578` 已有 `'add_condition_branch', 'set_node_cc', 'set_node_signature' => Ops\ApprovalOps::apply(...)`，set_node_kind 加在这一行即可；ApprovalOps 是 W3 的新文件（已上线）。

文件清单（Generation/ 共享文件只做增量）：
1. 新增：Publish/Sync/FlowNodeKindMapper.php、tests/Unit/FlowNodeKindMapperTest.php（原样）
2. Modify/Ops/ApprovalOps.php：OPS + SPEC 加 set_node_kind，`setKind()` 按 R4 §3.3（insertAfter 照 addBranch 找位置；改单不连库，deptNames 留到同步）
3. Modify/BlueprintPatcher.php：578 行 match 追加 'set_node_kind'
4. Modify/ModifyScope.php：审批类 case 追加 set_node_kind；Modify/ChangeDiff.php nodeChanges 加 node_kind（「加了一步告知确认」）
5. Prompt/ModifyPrompt.php smartSection：口语对照「让各店长确认一下/通知大家确认收到 → notify」「领导下发给各部门/派给下属去办 → handle」；「审批流」改叫「流转」
6. Artifacts/ApprovalFlowBuilder::validate walk() 认 kind（deptMembers 要 depts/deptNames）；Precheck/Rules/ApprovalRules 同样
7. Modify/CapabilityGaps.php、Chat/CapabilityAnswer.php：删「没有告知节点/只能向上」口径，以 kb approval.notify-confirm / approval.downward 为准
8. Publish：Sync/SyncExecutor 写流程前 `FlowNodeKindMapper::normalize($entry['flow'], deptByName)`，notes 进 journal；**首发 BlueprintImporter 写流程处也要同样接**（R4 交接单只写了同步）；deptByName 查当前企业 org_dept（重名取第一个）
9. flow_hint 映射：在产物阶段生成审批流的提示里（ArtifactsService 生成 approval_flows 处 / ApprovalFlowBuilder）把知识包表单的 flow_hint 原文给模型，并要求「生效后告知确认：X、Y」→ 末尾加 notify 节点（deptMembers deptNames=[X,Y] deptPick=leaders），「下发」→ handle 节点；模型漏了就按 flow_hint 规则补（纯规则，幂等）
10. 测试：ApprovalOps set_node_kind（新加/改已有/找不到驳回）、Sync 映射 + 部门查不到写 note、flow_hint 补节点；然后全套，与 MERGE 基线（35 条，见第 3 节）对比不得新增
部署：同第一批 be.sh 模式（比指纹→备份+rollback→换→reload→curl+check.php），无前端、无迁移。

### 4.3 前端结果（fe-run.log；第一次 fe-run-1.log 构建成功但脚本判成功的字样没认到，未切换，已修脚本重跑）
- 12:17 拿到锁，12:22:18 切换完成，锁已释放。补丁对线上 src 4 个文件都打上；env keys passed 45
- 标记核对新旧包一致：AI 应用权限 2/2、对话记忆 2/2、较早对话的要点 1/1、流转设置 8/8、成本核算 3/3、点数明细 2/2、AI 点数 11/11、算力点 7/7；本次文案「这版方案没做到的」「进度图」在包里
- 切换后 / /ai-studio /login /ai-system /plan-center /assets/index-DOQCIZ-9.js 全 200；dist 目录 755、文件 644、属主 root
- 备份/回退：`bash /root/jdy2-preMERGEFE-20261217-121717/rollback.sh`（dist.prev-merge-20261217-121717 换回 + 源码还原）
- overlay：plan-model.ts 的 overlay 版本和线上 src 不同（注释那一处打不上），没动；其余 3 个（ai-studio.ts、page-canvas.vue、preview-overview.vue）随后单独打上补丁同步到 /opt/jdy2/overlay/vueweb/src
- 构建时 dist_secret_scan 提示一条既有的高德 securityJsCode 明文在前端（老问题，非本次引入）

### 4.4 部署后别人的改动
- 12:05–12:16 R1 上线了 SessionOwner/SessionController 等，与本次 93 个文件不重叠
- 12:21 有人改了线上 resources/guide/kb/ai.json（「审批流」→「流转」措辞），是在本次版本上改的，W1 的 ai.modify-dashboard（support=yes）仍在，不冲突

## 3b 按协调人要求用含 R1 的线上代码重算基线（12:27–12:40 EST）
- /srv/jdy-work/MERGE2 = 部署后的线上 ai-service（含 R1 SessionOwner 等 + 本次合并）+ 本地 tests：2326 个，14 错 35 败 = 49 条 = 第 3 节的 35 条 + 14 条 R1 相关（本地这 6 个测试文件是 R1 改期望之前的旧版）
- 把 R1 的 7 个新测试文件（/root/jdy2-R1b-stage-20261217/ai-service/tests，AiAccessControl/AiActions/CubeBuild Access+S11/PlanAccess/PlanSecurityFix/StudioModelScope）放进去只跑这几组：215 个，剩 3 条（PlanAccessTest s7_viewer、CubeBuild AccessTest bound_session_old_doors、S11Test s11_1_bound_session）
- 对照 /srv/jdy-work/MERGE2B（同上但去掉本次合并、换回合并前 50 个文件）同组：**同样这 3 条**。结论：本次合并没有新增失败；这 3 条属于 R1 线上代码与其测试之间的差异，请 R1 负责人看
- R1 的 7 个文件（SessionOwner、BoundSessionGuard、CubeBuildController、SessionController、SystemsController、QuotaController、AiAccessControl）都不在本次 93 个文件里，没被覆盖（部署时也按指纹比对过）

## 8 协调人补充：NoBranchHandling 措辞（12:3x EST 已改）
- 文件在 workflow-service（不是 ai-service）：/opt/jdy2/newcube/services/workflow-service/app/Jdy2/NoBranchHandling.php 和 overlay 同名文件（两份原本一致），「不符合审批流程里」→「不符合流转里」，「在审批流里补上」→「在流转里补上」，php -l 过，root 644，reload php8.3-fpm，首页/ai-studio/login 200；本地 overlay 同改
- 回退：`bash /root/jdy2-preMERGE-20261217-120653/rollback-nobranch.sh`
- 资料库 kb/*.json：本次只在 12:07 上过 kb/ai.json（W1 段），R4 12:21 的改名改在它之上，之后没再动 kb

## 下一步
- 部署后建议：会话 42 点「同步到系统」换 DATEDIFF（第 5 节，未执行）；企业 2 会话 8 的 3 条要重新发布或手工改
- 第二批 R4 AI 侧：见第 7 节（未开工）
- AQL 参考数据自动导入：见第 6 节
