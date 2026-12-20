# DG1 docgen「发布记录 definition_id 为空当没发布」修复（2026-12-18）

只上了开发服（root@64.83.33.218）。正式站、企业 1、ai-service、hardsys、git 都没碰。
（写主仓 product/studio-handoff/ 被钩子拦下，按规矩放在开发服 /srv/jdy-work/DG1/，请主会话搬到 product/studio-handoff/DG1-docgen定义ID为空-20261218.md）

## 1. 问题
AI 导入写的 form_publish 不带 definition_id（TenantWriter::publishForm 设计如此）。开发服 docgen 的 CompanyClient::publishedDefinitionId 遇到「有发布记录但 definition_id=NULL」返回 null，被当成「没发布」，会话 62（企业 24）首发 doc_rules 一步报 DOCGEN_RULE_INVALID。

## 2. 改动（只把这处修复增量合进线上版，没有用本地整文件覆盖）
部署前线上 /opt/jdy2/docgen-service 与 /opt/jdy2/src/docgen-service 这 5 个文件与本地 git HEAD 一致（sha256 前缀 CompanyClient 204be560、FormsClient 97f131be、AppServiceProvider 29672d78）。R2 草稿模式改的是 RuleValidator/ValueMapper/Planner，不在本次文件里，原样保留。
- app/Docgen/Platform/CompanyClient.php：构造函数加可选参数 ?FormsClient $forms = null；publishedDefinitionId 在「有发布记录但 definition_id 为空」时改调 FormsClient::latestDefinitionId 取该栏目最新保存的定义号（与平台填单同口径，只读不回写）。没发布记录或取不到仍返回 null。
- app/Docgen/Platform/FormsClient.php：新增 latestDefinitionId()，调 forms-service GET /api/v1/forms/designer/definitions?system_id=&column_id=（上游已支持取栏目最新定义）；返回的 system_id/column_id 对不上返回 null。
- app/Providers/AppServiceProvider.php：构造 CompanyClient 时传入 FormsClient。
- 没带上本地别人未上线的改动：CompanyClient 的 canMaintainForms/designableSystemIds（BuildGate）、bootstrap/app.php、providers.php、各 Controller、FakePlatform 的 systems/maintain/designable 等。
- 测试：tests/FakePlatform.php（发布记录回 definition_id: $def ?: null，0=有记录无版本号；按栏目取最新定义；计数 latestLookups、故障开关 latestDown）；tests/Feature/DocgenFlowTest.php 新增 2 个用例：
  - test_published_without_definition_id_falls_back_to_latest_definition：来源/目标 definition_id 为空 → meta/fields 回 201/200，规则能存能启用；有版本号的照旧直接用、不按栏目查。
  - test_null_definition_id_fallback_keeps_guards：真没发布 → 422 DOCGEN_NOT_PUBLISHED、规则存不了；栏目没保存过表单 → 422；定义不属于该系统 → 422；表单服务出错 → 422；非管理员 → 403。

## 3. 测试（/srv/jdy-work/DG1，jdy-safe-run，持 flock /root/jdy2-heavy.lock）
- 线上原代码基线：跑过并通过 77 个 / 1130 断言。
- 合入后全套：跑过并通过 79 个 / 1148 断言。
- 反证：CompanyClient/AppServiceProvider 换回原版跑 2 个新用例 → 第 1 个失败；换回新版 → 2 个通过。

## 4. 部署
- 时间：2026-12-17 23:43:25 EST（北京 12-18 12:43）。
- 先备份；install 到临时名再 mv 改名；属主权限与原来一致（docgen-service 下 app root:root 644、tests 664；src 下全部 root:root 664）。两处各 5 个文件。
- opcache validate_timestamps=1、无配置缓存、worker 由 cron 每分钟起，不需 reload；php -l 用 sudo -u nginx；find storage bootstrap/cache -user root 为空。
- 部署后 curl：/ 200、/ai-studio 200、/login 200；docgen 不带口令 403（正常）。验证结束后复查仍全 200。
- 回滚：bash /opt/jdy2/backup/docgen-pre-dg1-20261217-234325/rollback.sh

## 5. 会话 62（企业 24）验证
- 超管 53 临时凭证（personal_access_tokens id 1588，绑企业 24，2 小时；未打印，测完已删，run/tk 已删），jdy-safe-run 以 nobody 走网关。
- POST /sessions/62/publish 续跑 run 32（attempt 4）：succeeded 93/93，doc_rules 1/1；会话 phase=published、system_app_id=10。
- 平台库 jdy2_docgen.dg_rules id 291：企业 24「整改单 → 验收单」，enabled，来源 系统10/栏目173/定义111，目标 系统10/栏目172/定义110，submit_mode=draft，8 条映射，审批通过自动生成，以「整改责任人」名义；id_map dr_b5305e0b7a → {id 291, enabled true}。
- 网关 GET /docgen/meta/fields 栏目 173/172 回 definition_id 111/110；GET /docgen/rules/291 200。
- 端到端：整改单提交测试记录 → 审批自动通过 → docgen 生成验收单草稿 6b24bb424fa1c93ac60eda86（定义 110，created_by=53，项目经理/申请人/申请日期/验收类型/轮次/结论/状态按映射带过去）；dg_triggers 196 done、dg_jobs 161 done、dg_links 187 active。
- 点数：0 点，未调用模型（ai_usage_ledger 最大 id 前后都是 3227），未记账本。

## 6. 留下的测试数据（企业 24，可删）
- 整改单 3 张：6b24bac5d27a55234300f9e6（草稿）、6b24bacf20ae73d314055df6（成员字段误填平台用户号 53，dg_triggers 195 失败「不是本企业的成员」——测试数据格式问题，不是缺陷；成员字段存组织成员号，53 在企业 24 是 1）、6b24bb3f5045c7c42a0121f7（成功那张）；内容都写了「DG1 验证用（可删）」。
- 生成的验收单草稿 6b24bb424fa1c93ac60eda86；审批实例 1、2（系统 10）。

## 7. 注意
- 本地工作区 docgen-service 未动（仍是那批 10+ 个未提交文件，含本修复原始版和 BuildGate 等别人的改动）。本次新测试只在开发服（/opt/jdy2/src/docgen-service/tests，暂存 /srv/jdy-work/DG1/stage/）。以后合并 BuildGate 那批时，以开发服当前这 3 个 app 文件为基础叠加。
- 正式站 docgen 仍是旧版（同样缺陷），上正式站需用户点头。
