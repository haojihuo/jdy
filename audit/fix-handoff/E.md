# E 包交接单 · AI · 在线文档 · 单据（ai-service / weboffice-service / docgen-service）

> 2026-12-06。只改了白名单内的文件：`ai-service/**`、`weboffice-service/**`、`docgen-service/**`、`server/08-ai-service.sh`、`server/18-ai-tool-worker.sh`、`server/09-weboffice-service.sh`、`server/21-docgen-service.sh`。没有执行任何改变 git 状态的命令。
> 验收全部在服务器 `/tmp/jdy2-fix-E/` 里做，已删除。四个部署脚本只做了 `bash -n`，**没有在服务器上实际运行**。

## 一、改了哪些文件

### ai-service（72 个：改 52，新增 20）

| 文件 | 说明 |
|---|---|
| `routes/api.php` | 路由拆成两组：内部回报接口（11 条）只挂 `RequireInternalToken`；业务接口挂 `RequireGatewayToken → AiAccessControl → PlanGate`。内部路由加了 `whereNumber` |
| `app/Http/Support/RouteRel.php`（新） | 把「命中的路由定义」换成判定用的相对模板（参数位为 `*`），两个中间件都用它，不再看请求路径原文 |
| `app/Http/Middleware/RequireInternalToken.php`（新） | 内部分组只认 `X-Ai-Internal-Token`，没配口令一律拒绝 |
| `app/Http/Middleware/RequireGatewayToken.php`（新） | 校验 `X-Gateway-Internal-Token`，受 `GATEWAY_TOKEN_ENFORCE` 控制 |
| `app/Http/Middleware/AiAccessControl.php` | 改用路由模板判定；内部形状的路由仍兜底要内部口令；前缀判断改成按整段比较 |
| `app/Http/Middleware/PlanGate.php` | 清单按路由模板重写并补齐（草稿 / 改写 / 批量 / 带演示数据的发布 / 报告重生成）；加豁免名单；加频率限流；判额改为「判额 + 预占」 |
| `app/Billing/QuotaReservations.php`（新）、`QuotaGuard.php`（新）、`QuotaService.php`、`UsageContext.php`、`UsageRecorder.php` | 预占（企业级锁、先进先出冲正、过期自愈）；执行层兜底（模型客户端调用前再判一次，同一动作只判一次） |
| `app/Infrastructure/DeepSeek/DeepSeekClient.php`、`app/Providers/AppServiceProvider.php`、`app/Tools/Runtime/VisionProvider.php`、`bootstrap/app.php` | 模型客户端加 `beforeCall` 钩子并接上 `QuotaGuard`；`QuotaException` 统一回包 |
| `app/Http/Concerns/ResolvesRequestContext.php`、`AclController.php`、`ExpertController.php`、`ExpertKnowledgeController.php` | 管理员专属写操作在控制器里再判一次角色（`requireAiCapability`） |
| `app/Http/Controllers/QuotaController.php` | hardsys 回报用量时同样冲正预占 |
| `app/Tools/Runtime/SafeHttpFetcher.php`（新）、`FileFetcher.php`、`ImageFetcher.php` | SSRF：两个 Fetcher 共用一个出口（逐跳校验重定向、固定解析结果、IPv6 字面量、解析失败拒绝、白名单域名限端口） |
| `app/Tools/Runtime/FileTextExtractor.php` | docx / xlsx 解压前检查解压后总大小和条目数 |
| `config/queue.php`、`app/Jobs/*.php`（10 个） | `retry_after` 默认值 90 → 1900；全部 Job 加 `failOnTimeout = true` |
| `app/Jobs/Concerns/SessionMutex.php`（新）、`RunPipelineJob / RunClarifyJob / RunOutlineJob / RunChatJob` | 会话级互斥 |
| `app/Domain/Generation/Pipeline/PipelineService.php`、`app/Http/Concerns/StartsTurns.php` | 「看有没有在跑 → 占位 → 派任务」放进会话行锁，任务在提交后再派 |
| `app/Http/Support/StreamSlots.php`（新）、`app/Http/Concerns/LimitsStreams.php`（新）、`TurnController.php`、`PipelineController.php`、`InsightController.php`、`app/Insight/InsightService.php` | SSE 并发名额；回合事件流单条连接上限 25 分钟 → 5 分钟；错误事件只回通用文案 |
| `app/Http/Controllers/PublishController.php`、`app/Acl/CompanyProbe.php` | 发布 / 同步 / 导入 / 放弃导入前核对操作人的搭建权限 |
| `app/Publish/DemoData/ApprovalWalker.php`、`DemoDataSeeder.php` | 演示数据默认不冒用真实成员 |
| `app/Http/Controllers/InsightReportController.php` | 报告默认只有生成者和 AI 管理员可见 |
| `app/Support/ServiceAuth.php`（新）、`TenantWriter.php`、`FormsQueryClient.php`、`ScopeResolver.php`、`SemanticCardRepository.php`、`ColumnAccessProbe.php`、`PlanLimitClient.php`、`CompanyProbe.php` | 所有出站请求带 `X-Internal-Service-Token`（配了才带） |
| `config/atomic.php`、`config/deepseek.php`、`config/tools.php`、`.env.example`、`phpunit.xml` | 新配置项；注释里的真实服务器地址改成占位符；测试用固定值加「仅测试用」说明 |
| `composer.json`、`composer.lock` | `phpoffice/phpword` 约束 `1.3` → `^1.4`（为了带上修掉 XXE 的 `phpoffice/math 0.3.0`）；其余只动 lock |
| `tests/TestCase.php`、`tests/Feature/DemoDataLedgerTest.php` | 测试基类注入假 DNS；演示数据用例按新默认行为调整 |
| 新增测试 8 个 | `RouteCoverageTest`、`EncodedPathBypassTest`、`QuotaHardeningTest`、`GatewayTokenTest`、`StreamLimitTest`、`PublishAndReportAccessTest`、`Unit/SafeHttpFetcherTest`、`Unit/HardeningUnitTest` |

### weboffice-service（19 个：改 14，新增 5）

- 改：`.env.example`、`phpunit.xml`、`composer.lock`、`config/weboffice.php`、`routes/api.php`、`app/Http/Middleware/RequireGatewayContext.php`、`app/Http/Middleware/VerifyWpsSignature.php`、`app/Http/Controllers/DocumentController.php`、`app/Http/Controllers/WpsCallbackController.php`、`app/Providers/AppServiceProvider.php`、`app/WebOffice/DocumentRegistry.php`、`app/WebOffice/DocxFooterGuard.php`、`app/WebOffice/WpsSignature.php`、`tests/Feature/WebOfficeFlowTest.php`
- 新增：`app/WebOffice/FetchUrlGuard.php`（地址校验）、`app/WebOffice/ContentSniffer.php`（魔数校验）、`app/Console/Commands/PurgeCommand.php`（`weboffice:purge`）、`tests/Unit/FetchUrlGuardTest.php`、`tests/Feature/HardeningTest.php`

### docgen-service（22 个：改 19，新增 3）

- 改：`.env.example`、`phpunit.xml`、`composer.lock`、`config/docgen.php`、`config/logging.php`、`routes/web.php`、`app/Http/Middleware/RequireGatewayContext.php`、`app/Http/Controllers/RulesController.php`、`app/Docgen/Platform/{CompanyClient,FormsClient,WorkflowClient}.php`、`app/Docgen/Rules/{LockSync,RuleConfig,RuleValidator}.php`、`app/Docgen/Generate/{Planner,JobRunner}.php`、`app/Docgen/Auto/{TriggerRunner,TriggerScanner}.php`、`app/Docgen/Links/LinkTracer.php`
- 新增：`app/Docgen/Platform/ServiceAuth.php`（出站身份头和服务间口令）、`app/Docgen/Auto/AutoAudit.php`（自动生成审计日志）、`tests/Feature/DocgenAuditFixTest.php`

### 部署脚本（4 个）

- `server/08-ai-service.sh`：生成 / 写入网关口令和强制开关；写 `DB_QUEUE_RETRY_AFTER=1900`；默认队列 worker 改为多实例（`JDY2_AI_WORKERS`，1～4，默认 2），启动前先 `queue:restart` 让旧 worker 退掉。
- `server/18-ai-tool-worker.sh`：同样写 `DB_QUEUE_RETRY_AFTER`（本脚本可单独跑）；重启后按 `JDY2_AI_WORKERS` 拉起默认队列 worker。
- `server/09-weboffice-service.sh`：写网关口令和强制开关；`WEBOFFICE_FETCH_ALLOW_HOSTS` 改成带端口的写法；新增每小时清理的 cron。
- `server/21-docgen-service.sh`：生成 / 写入入站口令和严格开关；写出站用的服务间口令。

按 H 包阶段一的约定（`audit/fix-handoff/H-阶段一.md` 第 62、63、65 行），四个脚本另做了三处调整，改完都过了 `bash -n`：

1. **锁文件目录**：08、18、21 不再 `install -d -o <运行用户> … /opt/jdy2/run`，改用 `lib.sh` 的 `ensure_run_lock` 预建各自的锁文件（`ai-worker.lock`、`ai-worker-N.lock`、`ai-tool-worker-N.lock`、`docgen-worker-1.lock`）。18 会顺手拉起默认队列的 worker，所以也补建 `ai-worker*.lock`。09 没有锁文件。
2. **站点模板**：08、09、21 生成的 nginx 站点在 `location ~ \.php$` 之前加了 `include /etc/nginx/conf.d/jdy2-sec-php.inc;`。片段文件不存在时（04 还没按新版跑过）不写这一行并给出提醒，否则 `nginx -t` 会失败、站点起不来。**所以要先跑新版 04，再跑 08 / 09 / 21。**
3. **cron 时区**：`jdy2-ai-worker`、`jdy2-ai-tool-worker`、`jdy2-docgen-worker`、`jdy2-weboffice-purge` 四个 cron 文件都加了 `CRON_TZ=Asia/Shanghai`（`jdy2-weboffice-purge` 同时补了 `SHELL` 和 `PATH`）。

没有整文件覆盖上游文件；没有动 overlay。

## 二、新增或改名的 `.env` / `jdy2.conf` 键（只写键名）

### 由本包脚本写入

| `jdy2.conf` 键 | 写到哪个 `.env` 的哪个键 | 默认 | 说明 |
|---|---|---|---|
| `JDY2_GATEWAY_INTERNAL_TOKEN` | ai、weboffice：`GATEWAY_INTERNAL_TOKEN` | 脚本 08 / 09 用 `ensure_conf_secret` 生成（谁先跑谁生成，另一个复用） | 网关 `.env` 的同名键要写同值（H） |
| `JDY2_GATEWAY_TOKEN_ENFORCE` | ai、weboffice：`GATEWAY_TOKEN_ENFORCE` | false | 计划 2.1 的强制开关 |
| `JDY2_AI_WORKERS` | 不进 `.env`，决定 cron 里 worker 的个数 | 2 | 1～4 |
| — | ai：`DB_QUEUE_RETRY_AFTER` | 1900 | 脚本 08、18 都写；必须大于 worker 的 `--timeout=1800` |
| `JDY2_DOCGEN_GATEWAY_TOKEN` | docgen：`DOCGEN_GATEWAY_TOKEN` | 脚本 21 生成 | **新键**。网关 → docgen 的入站口令，请求头仍是 `X-Docgen-Gateway-Token`；为空时回退到 `DOCGEN_INTERNAL_TOKEN` |
| `JDY2_DOCGEN_GATEWAY_TOKEN_STRICT` | docgen：`DOCGEN_GATEWAY_TOKEN_STRICT` | false | 关：旧的共用口令仍放行并记告警；开：只认入站口令 |
| 现有 `JDY2_INTERNAL_SERVICE_TOKEN` | docgen：`INTERNAL_SERVICE_TOKEN`（新写入）；ai 已有 | 脚本 21 只读不生成 | 出站带 `X-Internal-Service-Token` |

`DOCGEN_INTERNAL_TOKEN`（头 `X-Docgen-Internal-Token`）键名不变，现在只做 docgen → forms / workflow / company 的出站口令。overlay 里三处 `RequireDocgenToken` 验的就是它，不用改。

`WEBOFFICE_FETCH_ALLOW_HOSTS` **语义变了**：元素是 `host` 或 `host:port`，不写端口只放行 80 / 443。脚本 09 已按新写法生成。

### 有默认值、脚本不写的可选键

- **ai-service**
  - 额度与限流：`AI_QUOTA_RESERVE_DEFAULT`（1）、`AI_QUOTA_RESERVE_TTL`（900）、`AI_RATE_PER_USER_PER_MINUTE`（60）、`AI_RATE_PER_COMPANY_PER_MINUTE`（300）
  - SSE：`AI_SSE_MAX_PER_USER`（3）、`AI_SSE_MAX_PER_COMPANY`（8）、`AI_SSE_TURN_MAX_SECONDS`（300）、`AI_SSE_SLOT_TTL`（45）
  - 行为开关：`AI_PUBLISH_REQUIRE_BUILD_PERM`（true）、`AI_DEMO_IMPERSONATE_MEMBERS`（false）、`AI_REPORT_SHARED_IN_COMPANY`（false）、`AI_TOOL_FETCH_ALLOW_PUBLIC`（true）
  - 其它：`AI_TOOL_FILE_MAX_UNZIP_MB`（100）、`AI_TOOL_FILE_MAX_ZIP_ENTRIES`（2000）、`AI_SESSION_LOCK_WAIT`（30）
  - `AI_TOOL_IMAGE_ALLOW_HOSTS` 的元素现在也可以写成 `host:port`，不写端口只放行 80 / 443
- **weboffice-service**：`WEBOFFICE_EDIT_POLICY`（`company`，可选 `creator`）、`WEBOFFICE_READONLY_EXPORT`（false）、`WPS_REQUIRE_APP_ID_HEADER`（true）、`WPS_REPLAY_GUARD`（`write`，可选 `all` / `off`）、`WEBOFFICE_RATE_READ_PER_MINUTE`（240）、`WEBOFFICE_RATE_WRITE_PER_MINUTE`（60）、`WEBOFFICE_MAX_UNZIP_MB`（200）、`WEBOFFICE_PURGE_TOKEN_DAYS`（7）
- **docgen-service**：`DOCGEN_AUDIT_LOG_DAYS`（180）

### 新 cron

- `/etc/cron.d/jdy2-ai-worker`：从 1 行变成 `JDY2_AI_WORKERS` 行（脚本 08 生成）。
- `/etc/cron.d/jdy2-weboffice-purge`：每小时跑 `weboffice:purge`（脚本 09 生成）。

## 三、希望别的包配合的事，以及 `apply-overlay.sh` 自检

### A 包

1. **ai / weboffice**：A 的交接单写的是「全局出站中间件按目标地址统一带 `X-Gateway-Internal-Token`」，与本包对得上，无需再改。本包两个服务在开关关着时只记 warning：`ai.gateway_token.not_enforced`、`weboffice.gateway_token.not_enforced`。
2. **weboffice 删除权限**：企业管理员的请求请带 `X-User-Is-Admin: 1`（`WebOfficeBridgeController::headers()`）。服务侧只在网关口令校验通过时才认这个头。A 不带的话，只有创建者能删文档。
3. **docgen 入站口令**：`DocgenBridgeServiceProvider.php`、`DocgenBridgeController.php` 把 `X-Docgen-Gateway-Token` 的来源改成网关 `.env` 的 `DOCGEN_GATEWAY_TOKEN`，为空回退 `DOCGEN_INTERNAL_TOKEN`。在这之前 docgen 靠回退照常工作。
4. ai-service 的内部分组（`/api/v1/ai/internal/*` 等）继续只认 `X-Ai-Internal-Token`，网关的 `HideAiManagedSystemApps`、`PlanCenterBridgeController` 现有调用不用改。

### B 包 / C 包

1. ai-service 调 company / forms / workflow / print / datafactory 的所有出站请求现在都带 `X-Internal-Service-Token`（配了才带）和 `X-Company-Id`；带不带 `X-User-Id` 见下面两个例外。
2. **两个没有操作人的出站请求**，打开 `INTERNAL_TOKEN_ENFORCE` 时请留意：
   - ai-service 命令行 `ai:insight-semantics` 调 `GET /api/v1/forms/designer/definitions`：只带企业和服务间口令，没有 `X-User-Id`（C 的守卫只对三个 POST 入口要求 `X-User-Id`，目前不受影响）。
   - ai-service `PlanLimitClient` 调 `GET /api/v1/internal/plan-quota-limits`：只带企业和服务间口令。
3. docgen 每个出站请求都带 `X-Company-Id`、`X-User-Id`、`X-Operator-Id` 和 `X-Internal-Service-Token`。唯一例外是 `PUT /api/v1/internal/docgen/column-locks`（company-service）：跨企业整批对账，只带两把口令，不带身份头。B 给 company 内部路由加身份校验时要豁免它。
4. 自动生成的 `X-User-Id` 是规则的最后修改人；`finished-instances` 的 `X-User-Id` 是该系统里规则的最后修改人；内部建单的 `X-User-Id` 等于请求体的 `created_by`。

### H 包

1. `jdy2.conf.example` 登记：`JDY2_GATEWAY_INTERNAL_TOKEN`、`JDY2_GATEWAY_TOKEN_ENFORCE`、`JDY2_AI_WORKERS`、`JDY2_DOCGEN_GATEWAY_TOKEN`、`JDY2_DOCGEN_GATEWAY_TOKEN_STRICT`。
2. `apply-overlay.sh` 往网关 `.env` 写：`GATEWAY_INTERNAL_TOKEN`（值取 `JDY2_GATEWAY_INTERNAL_TOKEN`）、`DOCGEN_GATEWAY_TOKEN`（值取 `JDY2_DOCGEN_GATEWAY_TOKEN`）。之后网关 `.env` 可以不再写 `DOCGEN_INTERNAL_TOKEN`。
3. `server/04-fpm-nginx.sh`：`/wps/` 只放行 `v3/3rd/`、`files/`、`health`，对 `/wps/api/` 返回 404（Z-006 的 nginx 半边）。
4. Z-047 的 nginx 半边（`limit_conn`、SSE 独立 fpm 池）不在本包。
5. `harden.sh` 如有 cron 清单，加上 `jdy2-weboffice-purge`。
6. 服务器现有 ai-service `.env` 没有 `DB_QUEUE_RETRY_AFTER`：代码里的默认值已改成 1900，重跑脚本 08 或 18 也会写入。**在 worker 换上新配置之前不要手工加 worker。**

### G / I 包

- `overlay/vueweb/src/views/docgen/rules-dialog.vue` 还没有 `require_target_create` 的开关，现在只能通过接口设置。
- ai-studio 的回合事件流（`use-turn.ts`）已经由 G 适配了「连接被收尾 / 429 后退回轮询」，与本包的行为对得上。

### 建议的 `apply-overlay.sh` 自检

| 检查 | 预期 |
|---|---|
| 不带任何头 `GET http://127.0.0.1:9213/api/v1/ai/%69nternal/usage` | 403，`code=AI_INTERNAL_ONLY`（以前是 401，说明编码绕过已关上） |
| 带正确 `X-Ai-Internal-Token` 和 `X-Company-Id` 的 `GET /api/v1/ai/internal/usage` | 200（hardsys 判额依赖它） |
| ai `.env` 的 `DB_QUEUE_RETRY_AFTER` | 存在且 ≥ 1900 |
| 强制开关打开后，不带口令 `GET http://127.0.0.1:9213/api/v1/ai/meta` | 401，`code=GATEWAY_TOKEN_INVALID`；`/up`、`/health` 仍 200 |
| 强制开关打开后，不带口令 `GET http://127.0.0.1:9214/api/v1/weboffice/config` | 401，`code=GATEWAY_TOKEN_INVALID` |
| 带入站口令直连 `http://127.0.0.1:9223/api/v1/docgen/rules`（不带身份头） | 401（缺身份头） |
| docgen `/health` 的 `gateway_token_configured` | true |

## 四、上线后会改变的行为

### ai-service

1. **编码路径不再绕过**：`%xx` 编码的路径按命中的路由判定，内部接口没有内部口令一律 403。
2. **额度**
   - 新增判额的入口：`tools/draft`、`tools/{id}/refine`、`tools/{id}/batch`、带 `demo_data` 的 `publish`、`insight/reports/{id}/regenerate`。额度用完后这些入口会返回 409。
   - 不再判额的入口：删除报告、人工保存目录 / 产物 / 字段、各阶段的「确认」。它们本来就不调模型，以前被正则顺带拦了。
   - 执行层兜底：额度用完后，任何替企业调模型的动作在第一次模型调用时被拒绝（同一次请求 / 同一个队列任务内只判一次，进行中不会被打断）。
   - 预占：同一企业并发发起的动作互相看得见。余额只够一条流水线时，第二条会收到 409，而不是两条一起跑。预占 15 分钟后自动回收。
   - 频率：会花钱的写操作每人每分钟 60 次、每企业每分钟 300 次，超出返回 429 `AI_RATE_LIMITED`。
3. **SSE**
   - 同一用户对同一会话只留一条流，新连接顶掉旧连接；每人最多 3 条、每企业最多 8 条，超出返回 429 `AI_STREAM_LIMIT`，前端退回轮询。
   - 回合事件流单条连接最长 5 分钟（原 25 分钟），到点带 `timeout` 收尾，前端从断点重连。老向导的 `pipeline/stream` 时长没动。
   - 问数出错时浏览器只看到通用文案，轮次的 `error` 字段也只存通用文案，原文进日志。
4. **发布**：发布、同步、老向导导入、放弃导入之前核对操作人。只有企业超管，或被授予 `formDesignerMaintain` 的管理员能做，其他人返回 403 `AI_PUBLISH_FORBIDDEN`。**被授予 AI 工作台 editor 的普通员工不能再发布。**
5. **演示数据**：创建人 / 发起人一律是触发演示数据的操作人本人；审批只自动办理「审批人就是操作人」的待办，其余单子停在审批中，清除演示数据时会撤回。审批意见改为「【演示数据】系统自动办理，非审批人本人操作」。演示数据看起来会比以前单调。
6. **报告**：数据报告只有生成者和 AI 管理员能看、能导出，其他人访问返回 404。Word 页脚二维码扫出来的手机端页面同样受此限制。
7. **队列**：默认队列从 1 个 worker 变成 2 个；任务超时即判失败，不再放回队列；同一会话的第二个后台任务会被跳过（日志 `ai.job.session_busy_skipped`）。
8. **小工具抓取**：重定向到内网、IPv6 字面量形式的内网地址、解析不出来的域名都会被拒绝；白名单域名只能访问配置的端口；下载失败不再回显底层错误。解压后超过 100MB 或条目超过 2000 的 docx / xlsx 被拒绝。
9. **报告导出**：`phpoffice/phpword` 从 1.3.0 升到 1.4.0，报告 Word 导出的现有用例全过，但没有人工比对过版式。

### weboffice-service

1. **删除文档**：只有创建者，或带管理员头且口令校验通过的请求可以删，其他同企业成员 403。
2. **只读 token**：WPS 权限回调的下载、复制、打印由 1 变 0，预览不受影响。要恢复设 `WEBOFFICE_READONLY_EXPORT=true`。
3. **按地址登记**
   - 相对路径只认 `/storage/`、`/api/v1/oss/`。
   - 绝对地址要对上白名单的主机和端口，且不能解析到内网或本机；网关主机不再自动放行。
   - 用户的 `Authorization` 只带给网关，不带给外部主机。
   - 内容按魔数校验；txt / csv 仍支持，但拒绝含 NUL 或以 `{`、`[`、`<` 开头的内容。
4. **WPS 回调**：不带 `X-App-Id` 的回调改为 401；带 Body 的写回调，同一「签名 + Date」在窗口内第二次出现返回 401。GET 不去重，因为 Date 精确到秒，编辑器同秒重复请求是正常的。
5. **限流**：业务接口按「企业 + 用户」限流，超出 429。
6. **docx 解压**：解压后超过 200MB 时页脚锁处理拒绝，保存本身仍按原件落版本。

### docgen-service

1. 出站请求多了身份头和服务间口令，对端强制开关未开时无影响。
2. 自动生成多写一个日志文件 `storage/logs/docgen-audit-*.log`，事件为 `auto_read` 和 `auto_write`，只记编号和结局，不含字段值和口令。
3. 规则 `config` 多一个 `require_target_create`，默认 false，行为不变。打开后，手工预览和开始生成时操作人对目标栏目没有新建权限会返回 403；它与 `lock_target` 同开时保存返回 422。单张重试不重新校验。
4. `/health` 多两个布尔字段，不含口令值。

### 建议的上线顺序（本包相关）

1. 先跑新版 04（生成 `jdy2-sec-php.inc`），再跑脚本 08、18、09、21（此时所有强制开关都是关的）。
2. 叠 overlay，让网关带上 `X-Gateway-Internal-Token` 并换用 docgen 入站口令。
3. 观察日志里没有 `ai.gateway_token.not_enforced`、`weboffice.gateway_token.not_enforced`、`docgen.gateway_token.legacy` 之后，把 `JDY2_GATEWAY_TOKEN_ENFORCE`、`JDY2_DOCGEN_GATEWAY_TOKEN_STRICT` 改成 true，重跑 08、09、21。

## 五、每个 Z 编号的处理结果

| 编号 | 结果 | 说明 |
|---|---|---|
| Z-023 | 已修（服务侧） | 两个中间件按路由定义判定；内部接口单独分组；管理员专属写操作在控制器里再判角色。网关侧拒绝 `%` / `..` 归 A |
| Z-045 | 已修 | 清单补齐并有路由覆盖测试；执行层兜底；频率限流 |
| Z-046 | 已修 | 公共出口 `SafeHttpFetcher`。白名单外的公网地址默认仍允许（表单里可能贴外链图），可用 `AI_TOOL_FETCH_ALLOW_PUBLIC=false` 关掉 |
| Z-047 | 只做缓解 | 服务侧的并发名额、回合流时长上限、通用错误文案已做。问数 Agent 仍在 fpm 里同步跑（改队列不在计划要点里）；nginx `limit_conn` 和独立池归 H；网关侧归 A |
| Z-048 | 已修 | 发布前核对搭建权限；演示数据不再冒名。遗留：清除演示数据时仍带 `X-Form-Is-Super-Admin` 删自己写的数据；蓝图内容本身的注入风险不在本条修法内 |
| Z-055 | 已修 | 见第四节 weboffice 第 3 点 |
| Z-056 | 只做缓解 | 删除限创建者或管理员；`editable` 由服务端判定，只能往下调。默认策略下同企业成员仍可编辑（与现状一致，`WEBOFFICE_EDIT_POLICY=creator` 可收紧）；列表和下载仍对同企业成员开放，等文档级权限模型决策 |
| Z-068 | 已修 | 配置默认值、两个脚本、`failOnTimeout` |
| Z-072 | 已修（本包三个服务） | guzzle 7.10.0 → 7.17.2，psr7 2.9.0 → 2.13.6 |
| Z-089 | 已修 | 默认只有生成者和 AI 管理员可见；没有做「共享给」名单 |
| Z-090 | 已修（ai、weboffice 服务侧） | 默认开关关闭。survey 归 F |
| Z-118 | 已修（AI 侧） | 预占 + 冲正。company 侧的事务内 HTTP 归 B |
| Z-120 | 已修 | 行锁、会话互斥、worker 数可配 |
| Z-134 | 已修（本包三个服务） | symfony 7.4.x 各组件升到当前补丁版本 |
| Z-136 | 已修（ai-service 部分） | `phpoffice/math` 0.2.0 → 0.3.0（随 phpword 1.4.0）。backend 的 mongodb 属上游，未动 |
| Z-161 | 已修 | 去掉空串候选；`X-App-Id` 必带；写回调去重 |
| Z-162 | 已修 | 清理命令和 cron；限流；解压上限 |
| Z-163 | 已修为规则可选项 | 默认保持现状；前端开关未做 |
| Z-164 | 已修 | 入站 / 出站口令拆开，自动生成写审计日志。自动生成仍以系统身份读来源（设计如此，现在留痕）。网关侧换口令等 A / H |
| Z-165 | 已修（本包三个服务） | `phpunit.xml` 加「仅测试用」说明；`.env.example` 无示例密钥；注释里的真实地址改占位符 |
| Z-189 | 已修 | 解压后大小与条目数上限 |
| Z-006（配合） | 已做 | weboffice 服务侧验口令；nginx 侧归 H |
| Z-044（配合） | 已做 | AI 发布器和 docgen 出站带身份和服务间口令 |

三个服务 `composer audit` 剩余告警：`laravel/framework` 28 条（v11.50.0，属 Z-071 待决策，未动）、`league/flysystem` 1 条。ai-service 的 guzzle、psr7、symfony、commonmark、phpoffice/math 告警已清零。

## 六、验收

| 服务 | 做了什么 | 结果 |
|---|---|---|
| ai-service | 临时目录 `composer install`（带 dev）；`app config routes bootstrap tests database` 全部 PHP 文件 `php -l`；phpunit；依赖升级后从干净目录重装再跑一遍；`composer install --no-dev --dry-run` | 修复前基线 749 个用例通过；修复后 **801 个用例、20183 个断言全过**（新增 52 个）；`php -l` 无错；`--no-dev` 可解析 |
| weboffice-service | 同上，另跑 `artisan route:list`、`artisan list` | **62 个用例、385 个断言全过**；路由 28 条；`weboffice:purge` 已注册 |
| docgen-service | 同上 | **54 个用例、808 个断言全过**（原 47 + 新增 7） |
| 四个脚本 | 本机和服务器 `bash -n` | 通过 |

没有验证的部分：

- 四个部署脚本没有实际运行过（红线），多 worker 的 cron、`queue:restart` 的衔接只读过代码。
- 行锁、会话互斥、预占的并发行为只有单进程用例（phpunit 用 sqlite 和内存缓存），没有在 MySQL + 文件缓存 + 多 worker 下压测。
- 回合事件流 5 分钟收尾后的前端重连，只对照了 G 包 `use-turn.ts` 的代码，没有在浏览器里走过。
- `WPS_REQUIRE_APP_ID_HEADER` 默认 true 的依据是 WPS 文档写明每条回调都带该头，没有线上回调验证。上线后如果日志出现 `x_app_id_missing`，把它设为 false 即可。
- 「谁有搭建系统的权限」取的是 company-service `internal/admin-perm/effective` 返回的 `permission_level` 和 `perm_keys`；`perm_keys` 里出现 `formDesignerMaintain` 是否一定代表「可编辑」，只读了上游代码，没有用真实账号核对。

## 七、第二轮（2026-12-06，依据 `audit/review/R1 ~ R4`）

只改了白名单内的文件，没有做 git 写操作。服务器 `/tmp/jdy2-fix-E/` 用完已删。四个脚本仍然只做了 `bash -n`（本机和服务器），没有实际运行。

### 7.1 逐条处理结果

| 复核编号 | 级别 | 结果 | 说明 |
|---|---|---|---|
| R2-09 | 应修（本轮修复引入） | 已修 | 三处一起改：对象不存在时只判额不预占；请求返回 4xx / 5xx 或抛异常时立即撤掉这笔预占；单个用户的在途预占最多 3 笔，超出挤掉他自己最早的。见 7.2 |
| R3-01 | 阻断上线（C × E） | E 侧已修 | 按复核员的修法 2 做了调用方一侧：ai-service 和 docgen 带权限头直连 forms-service 时，带上 definition 真正所属的 `system_id` / `column_id`。C 侧守卫要不要放宽（修法 1）**认为归 C 包**，两边都做也不冲突。见 7.3 |
| R2-06 | 应修 | 不改缺省，交 H 列签收项 | 见 7.4 |
| R2-07 | 应修 | 不改缺省，交 H 列签收项 | 见 7.4 |
| R2-15 | 建议 | 不修 | 同一人同一路径的并发请求仍共用一笔预占。超支上限受每分钟 60 次限流和执行层判额约束；要改成按请求各占一笔，就得给每个异步任务加「结束时释放」的收尾点，改动面大，本轮不做 |
| R2-16 | 建议 | 已修（ai 侧） | 套餐接口查不到时沿用上次成功查到的额度（保留 7 天）并记 `ai.quota.limit_lookup_stale`（error 级），不再直接按不限量放行。从没查到过的企业仍放行。复核员建议的自检「带口令调套餐接口返回 200」**认为归 H 包** |
| R2-17 | 建议 | 已修（ai、weboffice） | IPv6 改成白名单：只认全球单播 `2000::/3`，并排除 6to4、Teredo、文档段、ORCHID、基准测试段。复核员点名的 `2002:7f00:1::`、`64:ff9b:1::/48`、`fec0::/10`、`2001:db8::/32`、`2001:0::/32`、`ff00::/8` 现在都拒绝 |
| R2-18 | 建议 | 已修 | 下载改成流式读取，边读边数，超过上限即停；对方报了 `Content-Length` 且超限时不读 |
| R2-19 | 建议 | 已修 | `X-Ai-Internal-Token` 不再能通过业务路由的网关口令检查，只在内部分组有效。发布器回环、hardsys、网关的内部调用走的都是内部分组，不受影响 |
| R2-20 | 建议 | 已修（服务侧） | SSE 加全平台合计上限，默认 12（`AI_SSE_MAX_TOTAL`，要小于 ai 池的 16）。nginx 限连接和独立池仍归 H |
| R2-21 | 建议 | 已修 | `WEBOFFICE_EDIT_POLICY=creator` 时，非创建者非管理员带已存在的 key 重新上传，不接收新内容，把现有文档按只读发给他。默认策略下行为不变 |
| R4 S-8 | 应修 | 已修 | `18-ai-tool-worker.sh` 两处 `pgrep … | wc -l` 改成吞掉 pgrep 的退出码；08 里同样写法的一处也改了 |
| R4 S-10 | 应修 | 09 侧已修 | `lib.sh` 的默认值 H 已改。09 这边补了一层：本机地址取不到（落到 127.0.0.1）时白名单只写域名并告警，不写回环 |
| R4 J-9 | 建议 | 已修（docgen） | 加了 `docgen-service/tests/Unit/.gitkeep`。base-kit、bridge-service **认为归 F 包** |

四份报告里其余条目不在本包白名单内：R2-01 / 02 / 08 / 22（crontab 补丁，B）、R2-03 / 04 / 27（bridge，F）、R2-05（待决策，H）、R2-10 / 11 / 23 / 24 / 25（前端，G）、R2-12 / 13 / 14 / 28（hardsys、survey，F）、R2-26（部署后复跑）。R1 全部条目在网关和上游服务侧。

### 7.2 R2-09 的修法和复验

- `PlanGate`：判额之前先看目标对象（小工具、生成会话、问数会话、报告）在本企业是否存在。不存在就只判额（额度用完仍然 409，不能靠乱填 id 绕过），不留预占。
- `PlanGate`：控制器返回状态码 ≥ 400 或抛异常时，按 actionKey 撤掉这笔预占。2xx（含 202、流式 200）保留，等真实用量来冲。
- `QuotaReservations`：预占记上发起人；同一人的在途预占达到 `AI_QUOTA_RESERVE_MAX_PER_USER`（默认 3）时挤掉他自己最早的。一个人最多占住 3 × 单笔起步余额（流水线 20 点，即 60 点）。
- 复验：把复核员的复现写成了用例 `QuotaHardeningTest::test_running_nonexistent_tools_cannot_starve_the_company`（额度 10 点，用户 77 对 10 个不存在的小工具点运行）。现在预占合计为 0，受害者不再收到 409，账本 0 行。另有三个用例覆盖失败即释放、单用户上限、按 key 释放。
- 遗留：对**真实存在**的对象发起且成功受理的请求，预占照常保留 15 分钟。有 editor 权限的人对 3 个真实会话点 `pipeline/start` 仍可占住 60 点；这是预占本来的用途，靠单用户上限封顶。

### 7.3 R3-01 的修法和复验

- ai-service
  - `FormsQueryClient::scopedQuery / scopedAll`（问数的明细、计数、受限范围聚合）：`system_id` 取当前应用，`column_id` 按 definition 从语义卡查。查不到卡时两个都不带。
  - `TenantWriter::deleteFormInstance`（清除演示数据）：`column_id` 取演示数据账本上记的栏目号。
- docgen-service
  - `FormsClient::detail`（手工生成读来源单据）和 `listRecords`（读规则表）：用已有的 `definitionScope()` 取归属并在进程内缓存，每个 definition 多一次 `designer/definitions` 请求。
- 复验
  - docgen 的假平台（`tests/FakePlatform.php`）现在照 `Jdy2FormAccessColumnGuard` 的规则判：带了权限头而 `system_id` / `column_id` 不对就回 403 `FORM_ACCESS_SCOPE_MISMATCH`。原有 54 个用例在这条规则下全过。
  - ai-service 新增 `FormsScopeParamsTest`（3 个用例），假 forms-service 按同一规则判。
  - **没有做的**：没有像复核员那样起真的 forms-service 打一遍。C 包守卫的实现如果在第二轮里变了（例如参数名或取值位置），需要再对一次。

### 7.4 交 H 包列为签收项（R2-06、R2-07，本包不改缺省值）

开关关着时，Z-006 / Z-090 的服务侧等于没生效：不带口令、只伪造 `X-Company-Id` / `X-User-Id` 就能从本机直连使用 ai、weboffice；docgen 非严格模式下，forms / workflow / company 持有的出站口令仍可当入站口令用。这是「先带后验」的过渡状态，上线不能停在这一步。

请 H 在上线手册里把下面四项列为签收项，并加进自检：

| 签收项 | 怎么查 |
|---|---|
| `JDY2_GATEWAY_TOKEN_ENFORCE=true`，且 08、09 已重跑 | 不带口令 `GET http://127.0.0.1:9213/api/v1/ai/meta` 返回 401 `GATEWAY_TOKEN_INVALID`；`GET http://127.0.0.1:9214/api/v1/weboffice/config` 同样 401 |
| 打开之前日志里已经没有过渡期告警 | ai 的 `ai.gateway_token.not_enforced`、weboffice 的 `weboffice.gateway_token.not_enforced` 连续一段时间为 0 |
| `JDY2_DOCGEN_GATEWAY_TOKEN_STRICT=true`，且 21 已重跑 | docgen `/health` 的 `gateway_token_strict=true`、`gateway_token_configured=true`；日志里没有 `docgen.gateway_token.legacy` |
| 首轮稳定后把三个脚本的缺省值改成 true | 08、09、21 里各一行 `printf 'JDY2_…=false'`，改缺省是 H 与用户的决定，本包没动 |

survey 的同名开关归 F。

### 7.5 第二轮改动的文件

- **ai-service**（改 16，新增 1）
  - 额度：`app/Http/Middleware/PlanGate.php`、`app/Billing/QuotaReservations.php`、`app/Billing/QuotaService.php`、`app/Billing/PlanLimitClient.php`
  - 口令与 SSE：`app/Http/Middleware/RequireGatewayToken.php`、`app/Http/Support/StreamSlots.php`
  - 抓取：`app/Tools/Runtime/SafeHttpFetcher.php`、`FileFetcher.php`、`ImageFetcher.php`
  - forms 归属参数：`app/Insight/Tools/FormsQueryClient.php`、`app/Publish/TenantWriter.php`、`app/Publish/DemoData/DemoDataSeeder.php`
  - 配置：`config/deepseek.php`
  - 测试：`tests/Feature/QuotaHardeningTest.php`、`GatewayTokenTest.php`、`StreamLimitTest.php`、`DemoDataLedgerTest.php`、`tests/Unit/SafeHttpFetcherTest.php`，新增 `tests/Feature/FormsScopeParamsTest.php`
- **weboffice-service**（改 4）：`app/Http/Controllers/DocumentController.php`、`app/WebOffice/FetchUrlGuard.php`、`tests/Feature/HardeningTest.php`、`tests/Unit/FetchUrlGuardTest.php`
- **docgen-service**（改 2，新增 1）：`app/Docgen/Platform/FormsClient.php`、`tests/FakePlatform.php`、新增 `tests/Unit/.gitkeep`
- **脚本**：`server/08-ai-service.sh`、`server/18-ai-tool-worker.sh`、`server/09-weboffice-service.sh`

新增可选配置键（都有默认值，脚本不写）：`AI_QUOTA_RESERVE_MAX_PER_USER`（3）、`AI_SSE_MAX_TOTAL`（12）。

### 7.6 第二轮会改变的行为

1. 对不存在的小工具 / 会话 / 报告发起花钱操作：响应不变（额度够时 404，不够时 409），只是不再占额度。
2. 同一个人同时挂着的预占超过 3 笔时，最早的被挤掉。
3. 套餐接口临时不可用时，已经查到过额度的企业继续按原额度判，不再临时变成不限量。
4. 拿 `X-Ai-Internal-Token` 调 ai-service 业务接口，在强制开关打开后返回 401（以前放行）。开关关着时只多一条告警。
5. 全平台同时在线的 SSE 超过 12 条时，新连接收到 429，前端退回轮询。
6. 小工具抓取：超过大小上限的文件在读到上限时就中断；IPv6 字面量地址除全球单播外一律拒绝。
7. docgen 每个 definition 第一次读来源或规则表时，多一次取定义归属的请求。
8. weboffice 在「仅创建者可编辑」策略下，别人带同一个 key 重新上传不再产生新版本。

### 7.7 第二轮验收

| 服务 | 结果 |
|---|---|
| ai-service | 临时目录 `composer install` 后全量 `php -l` 无错；phpunit **813 个用例、20267 个断言全过**（第一轮 801，新增 12） |
| weboffice-service | **63 个用例、413 个断言全过**（第一轮 62） |
| docgen-service | **54 个用例、816 个断言全过**（假平台加了栏目核对规则） |
| 脚本 08、18、09、21 | 本机和服务器 `bash -n` 通过 |

第一轮「没有验证的部分」仍然成立，另加两条：流式下载只在假 HTTP 响应上测过，没有对真实的大文件地址跑过；全局 SSE 上限与 H 的 nginx 限连接没有联调。

## 八、收尾（2026-12-06，依据 `audit/review/R4.md` S-4、`audit/review/R5.md` R5-04）

只改了白名单内的文件，没有做 git 写操作。服务器 `/tmp/jdy2-fix-E/` 用完已删。

| 编号 | 结果 | 说明 |
|---|---|---|
| R4 S-4（08、09、21） | 已修 | 改 `/etc` 下本服务的 php-fpm 池文件和 nginx 站点文件之前先存快照，用 `trap … EXIT` 兜住所有退出路径：`php-fpm -t` / `nginx -t` 不过或中途任何一步退出，两个文件原样放回（原来没有的就删掉这次写的）；池已按新配置 reload 过的话，还原后再 reload 一次。两边都校验通过并 reload 之后解除 trap |
| R5-04 | 已修 | 预占加了 id，出口只按 id 撤本次请求自己放的那一笔。同一动作已有在途预占时，这次请求沿用旧的、不再放新的，所以它失败时没有东西可撤，上一次已受理的那笔不受影响 |

### S-4 的做法说明

- 主管的要求是「写临时文件、校验通过再替换，失败还原」。`php-fpm -t` 和 `nginx -t` 校验的是 `/etc` 里的整套配置，单个临时文件没法独立校验，所以采用的是 04 的同一种写法：**先快照、就地写、校验不过就还原**。效果相同：校验失败后 `/etc` 里留下的是运行前的文件。
- `lib.sh` 里还没有公共的快照 / 还原函数（R4 建议提到 lib，归 H）。三个脚本各自内联了一份同样的十几行；H 以后提公共函数时可以直接替换。
- 只管本服务自己的两个文件（`/etc/php-fpm.d/jdy2-<服务>.conf`、`/etc/nginx/conf.d/jdy2-<服务>.conf`），不动别的 `jdy2-*`。
- 快照目录是 `/tmp/jdy2-<脚本号>-snap.XXXXXX`：正常走完会删；触发还原时保留备查，日志里会打印路径。
- 18 不写 `/etc` 下的池和站点文件，不涉及。

### R5-04 的做法说明

- `QuotaReservations::guarded()` 现在返回新放进去的预占 id（没放则为 null）；`QuotaService::admit()` 把它放在返回数组的 `reservation_id` 里；`PlanGate` 在请求失败时调 `release(企业, id)`。
- `release()` 的第二个参数从「动作 key」变成「预占 id」。这是本包内部接口，没有别的调用方。
- 升级瞬间缓存里已有的旧格式预占没有 id，按 id 撤不到，靠 15 分钟过期回收。

### 收尾验收

| 项 | 结果 |
|---|---|
| ai-service phpunit | **815 个用例、20277 个断言全过**（第二轮 813，新增 2；另有 1 个用例改写） |
| 新增用例 | `test_failed_repeat_does_not_drop_the_in_flight_reservation`、`test_failed_repeat_through_http_keeps_the_first_reservation`（后者走 HTTP：先放一笔在途预占，同一人同一路径再发一次失败的请求，预占合计不变） |
| 脚本 08、18、09、21 | 本机和服务器 `bash -n` 通过 |
| 还原逻辑 | 在本机用临时目录演练过一次：已有文件被改写后中途失败 → 还原成旧内容；原来不存在的文件 → 被删除；退出码保持原值 |

weboffice-service、docgen-service 本次没有改动，没有重跑。三个脚本的还原路径没有在真的 `/etc` 上跑过（红线），`systemctl reload` 那一支只读过代码。
