# F 包交接单 · 写死系统 · 身份桥 · 问卷（hardsys / bridge / survey）

日期：2026-12-06。范围：`hardsys/**`、`bridge-service/**`、`survey-service/**`、`server/10-hardsys.sh`、`server/11-survey-service.sh`、`server/12-bridge-service.sh`。白名单外没有改动。

## 先看这几件事（需要主管 / 用户拍板或协调）

1. **Z-025 实际没有缓解到位。** `/hs/` 的 CSP sandbox 做成了开关 `JDY2_HS_CSP_SANDBOX`，默认 `off`。读 base-kit 前端和入场机制后的结论是：打开后生成系统和原型会**整体打不开**，不是部分功能失效——会话 cookie 是 `SameSite=Strict`（不透明源发的请求不带 cookie，`auth_request` 全 401）、vite 产物的 `<script type="module" crossorigin>` 要过 CORS、原型用 `sessionStorage`、postMessage 桥按同源校验。这是读代码得出的，没有在浏览器里实测。**G 包计划给 iframe 加不带 `allow-same-origin` 的 `sandbox` 属性会遇到同样的问题**（工作区里已经能看到 G 新增的 `overlay/vueweb/src/views/hardsys/frame-sandbox.ts`），请主管让 G 先确认。根治只能换独立域名，或者决定在此之前暂停 hardsys（那就把开关设成 `on`）。
2. **Z-095 与计划有一处偏离：nonce 没有做成无条件必填。** 仓库里的契约用例（`ContractV11Test`，注释写明「无 X-Bridge-Nonce」）说明现行契约的请求可以不带 nonce；无条件必填会让对端所有推送 401，而对端对 401 是标 DEAD 不重试。现在的做法：两倍时间窗内**同一个签名只认一次**（默认开，这才是真正防原样重放的那一道，因为默认规范串不含 nonce，单靠 nonce 去重可以换 nonce 绕过）；nonce 带了就校验并去重；`BRIDGE_HMAC_REQUIRE_NONCE`（默认 false）和 `BRIDGE_HMAC_NONCE_IN_CANONICAL`（默认 false，打开后 nonce 自动必填并进签名）两个开关留给和对端约定之后打开。
   副作用：对端在**同一秒内**重发内容完全相同的 POST 会得到 401 `HMAC_REPLAY`（合法重试需要重新取时间戳重签）。GET（只有 ping）不去重。请和对端确认它的重试是否会复用同一组签名头。
3. **Z-028 的默认值会挡住「自助开通的机构负责人」。** provision 建出来的企业，负责人就是创建者 / 超管；按计划「超管和创建者默认不允许 SSO 直登」，他从普惠智巡点「进入」会得到 403 `PRIVILEGED_SSO_DISABLED`。要放开在 `jdy2.conf` 写 `JDY2_BRIDGE_SSO_ALLOW_PRIVILEGED=true`。这是总表里已列的待决策项，上线前必须定。
4. **身份桥上线时必须重推 `bridge-service/app/Providers/AppServiceProvider.php`**（见第四段「上线步骤」）。仓库版本是正确的，服务器那份是编码损坏的。
5. **`10-hardsys.sh` 的权限收紧没有在真机上跑过**（只做了 `bash -n` 和本地渲染 heredoc）。脚本会先用 `setpriv` 以「不带 nginx 组的 jdy2-hs」逐项验证读写，全过才把它移出 nginx 组，任何一项不过就保留并告警。
6. bridge 的 phpunit 有 1 条失败是**改动前就有的**（`BridgeEventsTest::test_unknown_kind_and_missing_event_id_and_unlinked_tenant`：用例期望未知 kind 返回 422，代码按契约 §4.3 返回 200 忽略）。没有动它，建议另行决定改用例还是改代码。hardsys console 同样有 1 条改动前就失败的用例（`ProtoFlowTest::test_generate_preview_revise_and_approve`，node_modules 软链断言）。

## 一、改了哪些文件

### bridge-service（17 改 + 2 新增）

- `config/bridge.php`、`.env.example`、`phpunit.xml`、`routes/api.php`、`composer.lock`
- `app/Providers/AppServiceProvider.php`（现在是**纯 ASCII**，注释全部改成英文块注释；新增 `admin`、`internal` 两个限流器）
- `app/Bridge/PeerHmac.php`、`TenantResolver.php`、`TenantPlanService.php`、`TenantOnboarding.php`
- `app/Http/Controllers/SsoController.php`、`AdminController.php`、`BridgeEventsController.php`
- `app/Http/Middleware/RequireInternalToken.php`
- `tests/Feature/SsoLandingTest.php`、`BridgeEventsTest.php`、`ContractV11Test.php`（适配新默认值）
- 新增 `tests/Feature/AuditHardeningTest.php`（15 条）、`tests/Unit/.gitkeep`（`phpunit.xml` 引用了 `tests/Unit`，目录不存在时 phpunit 11 直接退出）

### survey-service（22 改 + 3 新增）

- `config/survey.php`、`.env.example`、`phpunit.xml`、`routes/api.php`、`composer.lock`
- `app/Http/Controllers/FillController.php`、`FileController.php`、`ResponseController.php`、`SurveyController.php`
- `app/Http/Middleware/RequireGatewayContext.php`、`app/Providers/AppServiceProvider.php`
- `app/Survey/ExamScorer.php`、`SchemaNormalizer.php`
- `h5/package.json`、`h5/pnpm-lock.yaml`、`h5/vite.config.ts`、`h5/src/api.ts`、`h5/src/storage.ts`、`h5/src/views/FillView.vue`
- `scripts/e2e-exam.sh`、`tests/Feature/ExamFlowTest.php`、`SurveyFlowTest.php`
- 新增 `app/Survey/ExamAttempt.php`、`app/Console/Commands/PurgeOrphanFiles.php`、`tests/Feature/AuditHardeningTest.php`（10 条）

### hardsys（35 改 + 3 新增，另加 10-hardsys.sh）

- console 配置与入口：`config/hardsys.php`、`config/search.php`、`bootstrap/app.php`、`routes/api.php`、`.env.example`、`phpunit.xml`、`composer.lock`
- console 代码：`app/Billing/QuotaClient.php`；`app/Console/Commands/DeployCommand.php`、`SandboxSmokeCommand.php`；`app/Deploy/DeployService.php`、`WorkspaceInspector.php`；`app/Gateway/SessionService.php`；`app/Http/Controllers/GatewayController.php`；`app/Http/Controllers/Admin/PipelineController.php`、`PmController.php`、`PrototypeController.php`、`SettingsController.php`、`SystemsController.php`；`app/Http/Middleware/PlatformContext.php`、`QuotaGate.php`；`app/Llm/LlmGateway.php`；`app/Models/HsPipelineRun.php`；`app/Pipeline/PipelineOrchestrator.php`、`SelfCheck.php`、`Toolbox.php`；`app/Platform/PlatformProbe.php`；`app/Providers/AppServiceProvider.php`；`app/Sandbox/SandboxManager.php`
- 新增 `app/Pipeline/PipelineAborted.php`、`app/Pipeline/PipelinePaused.php`、`tests/Feature/AuditHardeningTest.php`
- 用例：`tests/Feature/Pipeline/PipelineFlowTest.php`、`Pm/PmWorkbenchTest.php`、`SearchHubTest.php`
- base-kit：`.env.example`、`phpunit.xml`、`composer.lock`
- `samples/`、`evals/` 只按改到的标识符 grep 过，没有通读，没有改动。

### 部署脚本

- `server/10-hardsys.sh`：只改了计划点名处，加上主管转达的 H 包约定（见下）。
- `server/11-survey-service.sh`：写网关口令与强制开关、问卷新配置、孤儿附件 cron、H 包约定。
- `server/12-bridge-service.sh`：每次按 `jdy2.conf` 覆盖身份桥的安全开关、Z-052 的上线自检、H 包约定。

### 主管转达的 H 包约定（五条）的处理

| 约定 | 处理 |
|---|---|
| 1. 不再把 `/opt/jdy2/run` 属主改回运行用户 | `10-hardsys.sh` 里那行 `install -d … $JDY2_ROOT/run` 已删。hs worker 的锁文件挪到了 `console/storage/framework/hs-worker-<n>.lock`（jdy2-hs 自己的目录），所以**没有用** `ensure_run_lock`，也不再碰 `/opt/jdy2/run`。11、12 本来就不用这个目录。 |
| 2. 站点模板 include `jdy2-sec-php.inc` | 10、11、12 三个站点模板都在 `location ~ \.php$` 前加了。片段不存在时（04 还没重跑）跳过并告警，不让 `nginx -t` 失败。 |
| 3. `/hs/` 加 CSP 时保留 HSTS 和 nosniff | `/hs/` 片段里凡是自己写了 `add_header` 的 location 都再 include `jdy2-sec-headers.inc`；只有 CSP 一条头的 location 在 CSP 打开时才 include。公共片段已含防嵌入头，原型入口自己那条 `X-Frame-Options` 在 include 生效时不再重复写。 |
| 4. cron 文件加 `CRON_TZ=Asia/Shanghai` | `jdy2-hs-worker`、`jdy2-bridge-purge`、新增的 `jdy2-survey-purge` 都加了。 |
| 5. `/api/v1/hardsys/` 的 600 秒能否降 | **降不下来。** `PUT 计划书 → AI 回填 JSON`（脚本注释记的实测 2~5 分钟）和上传图片转文字都是在 fpm 请求里同步调模型。要降必须把这两处挪进队列，本轮没做。 |

## 二、新增或改名的 `.env` / `jdy2.conf` 键

`jdy2.conf` 的键都是可选的，不写就用默认值；请 H 写进 `jdy2.conf.example`。没有改名的键。

### 身份桥（`12-bridge-service.sh` 每次重跑都会覆盖 `.env`）

| `jdy2.conf` 键 | `.env` 键 | 默认 | 说明 |
|---|---|---|---|
| `JDY2_BRIDGE_AUTO_LINK_TENANT` | `BRIDGE_AUTO_LINK_TENANT` | false | 代码默认值也改成了 false |
| `JDY2_BRIDGE_AUTO_LINK_COMPANY_IDS` | `BRIDGE_AUTO_LINK_COMPANY_IDS` | 空 | 开关打开后也只认这里列的企业 id |
| `JDY2_BRIDGE_PLATFORM_COMPANY_IDS` | `BRIDGE_PLATFORM_COMPANY_IDS` | 1 | 要和上游 `PLATFORM_COMPANY_ID` 一致 |
| `JDY2_BRIDGE_SSO_REQUIRE_MAPPING` | `BRIDGE_SSO_REQUIRE_MAPPING` | true | |
| `JDY2_BRIDGE_SSO_ALLOW_PRIVILEGED` | `BRIDGE_SSO_ALLOW_PRIVILEGED` | false | 待决策，见开头第 3 条 |
| `JDY2_BRIDGE_PROVISION_PLAN_ID` | `BRIDGE_PROVISION_PLAN_ID` | 空（上游默认试用） | **脚本原来不写这个键，服务器 `.env` 里是无限套餐；现在重跑即被覆盖成空** |
| `JDY2_BRIDGE_PLAN_MISSING_LOCK_DAYS` | `BRIDGE_PLAN_MISSING_LOCK_DAYS` | 3 | 0 = 关闭 |
| `JDY2_BRIDGE_HMAC_REQUIRE_NONCE` | `BRIDGE_HMAC_REQUIRE_NONCE` | false | |
| `JDY2_BRIDGE_HMAC_NONCE_IN_CANONICAL` | `BRIDGE_HMAC_NONCE_IN_CANONICAL` | false | 要和对端同时改 |
| `JDY2_BRIDGE_ASSERTION_SECRET`、`JDY2_BRIDGE_HMAC_SECRET` | 同名去掉 `JDY2_` | 空 = 都用入站密钥 | 本轮只拆配置项 |
| （脚本不写） | `BRIDGE_HMAC_REPLAY_GUARD` | true | |

`BRIDGE_PUBLIC_BASE` 的代码默认值改成空（脚本一直在写它）；为空或不是 http(s) 地址时 SSO 落地返回 503。

### 问卷（`11-survey-service.sh`）

| `jdy2.conf` 键 | `.env` 键 | 默认 |
|---|---|---|
| `JDY2_GATEWAY_INTERNAL_TOKEN`（没有则生成） | `GATEWAY_INTERNAL_TOKEN` | — |
| `JDY2_GATEWAY_TOKEN_ENFORCE` | `GATEWAY_TOKEN_ENFORCE` | false |
| `JDY2_SURVEY_EXAM_REQUIRE_ATTEMPT` | `SURVEY_EXAM_REQUIRE_ATTEMPT` | true |
| `JDY2_SURVEY_UPLOAD_RATE_PER_MINUTE` | `SURVEY_UPLOAD_RATE_PER_MINUTE` | 10 |
| `JDY2_SURVEY_MAX_STORAGE_MB_PER_SURVEY` | `SURVEY_MAX_STORAGE_MB_PER_SURVEY` | 1024 |
| `JDY2_SURVEY_MAX_STORAGE_MB_PER_COMPANY` | `SURVEY_MAX_STORAGE_MB_PER_COMPANY` | 10240 |
| `JDY2_SURVEY_ORPHAN_FILE_HOURS` | `SURVEY_ORPHAN_FILE_HOURS` | 24 |

e2e 脚本读环境变量 `JDY2_E2E_USER`、`JDY2_E2E_PASS`、`JDY2_E2E_COMPANY`、可选 `JDY2_E2E_BASE`；H5 本地联调读 `VITE_DEV_PROXY`。

### hardsys（`10-hardsys.sh`）

| `jdy2.conf` 键 | 默认 | 落到哪里 |
|---|---|---|
| `JDY2_HS_QUOTA_ENFORCE` | true（原 false） | console `.env` 的 `HS_QUOTA_ENFORCE` |
| `JDY2_HS_WORKERS` | 2（1~4） | cron 行数 |
| `JDY2_HS_HOST_TOOLCHAIN` | false | `HS_HOST_TOOLCHAIN` |
| `JDY2_HS_PUBLISH_CONFIRM` | true | `HS_PUBLISH_CONFIRM` |
| `JDY2_HS_PLATFORM_COMPANY_IDS` | 1 | `HS_PLATFORM_COMPANY_IDS` |
| `JDY2_HS_CSP_SANDBOX` | off | nginx 片段 |
| `JDY2_HS_GW_DIR_MODE` | 0750 | tmpfiles（回退用 0755） |

console `.env` 里脚本不写、走代码默认值的新键：`HS_ALLOWED_IMAGES`（空）、`HS_SESSION_RECHECK`（300）、`HS_COOKIE_SECURE`（跟随公网地址协议）、`HS_ENTER_SAME_ORIGIN`（true）、`HS_QUOTA_ENFORCE_IN_JOBS`（false）、`HS_UPLOAD_MAX_PER_SYSTEM`（200）、`HS_UPLOAD_IMAGES_PER_MINUTE`（6）、`SANDBOX_COMPANY_CPU`（8）、`SANDBOX_COMPANY_MEMORY_MB`（16384）、`SANDBOX_MAX_PIDS`（2048）。

## 三、希望 `apply-overlay.sh` / 上线流程增加的自检，以及需要别的包配合的事

### 自检

- 身份桥（已写进 `12-bridge-service.sh` 末尾，建议上线脚本也照做）：本机 `GET /bridge/v1/ping` 应 401（密钥未填时 503）、`GET /sso/landing` 应 400，出现 5xx 即失败；`AppServiceProvider.php` 里不应有非 ASCII 字节。
- 身份桥：带内部口令 `GET /admin/health`，确认 `auto_link_tenant=false`、`sso_require_mapping=true`、`configured.public_base=true`。
- 问卷：网关带上口令后，日志里不再出现 `survey.gateway_token.not_enforced`，再把 `JDY2_GATEWAY_TOKEN_ENFORCE` 改成 true。
- hardsys（跑完 `10-hardsys.sh` 后）：`id -nG jdy2-hs` 不含 nginx；console `.env` 为 `root:jdy2-hs 640`；`/run/jdy2-hs/gw` 为 `root:jdy2-hs 750`；打开一套已部署的系统并调一个走 SDK 的接口，确认网关 socket 还连得上（连不上用 `JDY2_HS_GW_DIR_MODE=0755` 回退）；有 2 个 `queue:work`；脚本日志没有「暂不移出」告警。

### 需要别的包配合

- **A（网关 Bridge 控制器）**：给 survey 带 `X-Gateway-Internal-Token`（契约 2.1）。`HardsysBridgeController` 如果把真实客户端 IP 作为 `X-Forwarded-For` 透传，hardsys 入场码的 IP 绑定会自动生效（现在是接好了但没数据）。
- **A / B（Z-097 的网关侧）**：网关的 `BridgePlanClient` 在桥不可达时的处理不在本包；桥这边 `/internal/tenant-plan` 现在会对「绑定超过 3 天仍无快照」返回 `locked=true`、`lock_reason=PLAN_SNAPSHOT_MISSING`，网关按现有逻辑即可只读。
- **G（vueweb）**：
  - hardsys：给 `can_publish` 的流水线加「确认发布」按钮（`POST /api/v1/hardsys/systems/{id}/pipeline/{runId}/publish`），处理新状态 `awaiting_publish`；`output-tab.vue` 里显示 `workspace_path` 的那行要删（现在恒为 null）；模型设置页在 `can_edit=false` 时只读；处理上传的新错误码 `HS_UPLOAD_LIMIT`（422）、`HS_UPLOAD_TOO_FAST`（429）、`AI_QUOTA_EXCEEDED`（409）。
  - 问卷：发布接口的响应多了顶层 `warnings: [{code, message}]`（考试没有同时设「需登录 + 每个用户限填一次」时给出），建议在发布成功后提示；管理端预览附件要带 `?inline=1` 才内联，且只有 png / jpeg / gif / webp 会内联。
  - iframe `sandbox` 属性：见开头第 1 条。
- **H**：`JDY2_HS_PLATFORM_COMPANY_IDS`、`JDY2_BRIDGE_PLATFORM_COMPANY_IDS` 要和上游 `PLATFORM_COMPANY_ID` 一致；运维文档里提到 `/opt/jdy2/run/hs-worker.lock` 的地方已过时；`/bridge-api/` 前对 `admin|internal` 返回 404 的 nginx 规则（Z-096 的另一半）在 `04-fpm-nginx.sh`，不在本包。
- **人**：轮换 e2e 脚本里曾经写死的那个账号的口令（Z-100，值已从仓库当前版本移除，但 git 历史里还在）；和对端确认 nonce 与重试方式（开头第 2 条）；处理线上那条跨企业部署的系统的归属（Z-026）。

## 四、上线后会改变的行为

### 上线步骤（身份桥，必须一次做完）

1. 把仓库里的 `bridge-service/` 整个目录按**二进制 / UTF-8 原样**推到服务器，**必须包含 `app/Providers/AppServiceProvider.php`**。服务器上那份在以前的推送中被转码损坏，两行限流器定义被吞进注释，导致 SSO 和事件接口全部 500。推完在服务器上确认该文件不含非 ASCII 字节、能 grep 到 `RateLimiter::for('sso'`。
2. 跑 `12-bridge-service.sh`（会 `composer install`、覆盖安全开关、做上面的自检）。
3. 修好 500 和关掉两个 P0 是同一次上线：不要只重推那一个文件而不带上本包其余改动，否则等于把 Z-027、Z-028 重新暴露出来。

### 身份桥

- 纯数字 tenant 不再自动绑定企业；SSO 断言和事件里的 `companyId` / `company_id` 不再被当成租户标识；平台企业任何路径（自动、match、bind、手工 `/admin/tenants`）都绑不上。**已经落表的绑定不受影响**（线上企业 3 那条自动绑定的记录继续有效）。
- SSO 登录已有账号要求桥里有这个人在本企业的有效成员映射（来自对端的组织同步，或桥上次为他建号）。断言带了 `staff` 时，映射必须是这个 staff 的并且指向同一个津点云账号。没有映射 → 403 `MEMBER_NOT_MAPPED`。平台上已有账号但还不是本企业成员的手机号同样要先有映射。全新手机号仍按 `BRIDGE_AUTO_PROVISION` 自动建号。
  - 影响：对端新租户「先点进入、组织同步后到」的成员第一次会被拒，同步到了之后才能进；不带 `staff` 的老式断言建出来的账号下次登录会被拒（没法落映射）。
- 企业超管 / 创建者默认不能 SSO 直登（开头第 3 条）。
- 每次签发登录令牌记一条 `bridge.sso_token_issued`（notice 级，含用户、企业、staff、脱敏手机号、jti、IP）。
- HMAC：原样重放 401 `HMAC_REPLAY`；同一新事件并发投递，后到的由 500 改为 409 `EVENT_IN_PROGRESS`。
- 已绑定超过 3 天仍没收到过任何套餐快照的企业视为锁定（网关只读、SSO 不让进），收到 ACTIVE 快照自动解开。**线上 4 个绑定里有 1 个没有快照，上线后会被锁**（study/11 的现网数据；多半是 `P-E2E-PROV` 那条测试租户，上线前请核对）。
- 自助开通新建的企业用上游默认试用套餐（服务器 `.env` 里原来填的无限套餐会被脚本覆盖成空）。已开通的企业不变。
- `/health` 只回 `{"status":"ok"}`，详情在 `/admin/health`（要内部口令）。依赖 `/health` 里 `configured` 字段的监控要改。
- `/admin/*` 每 IP 每分钟 60 次；口令错的公网来源 1 分钟 10 次后 429（本机直连的网关不计数）。

### 问卷

- 「每人限填一次」在加锁事务里判，并发重复提交只有一份成功。
- 考试：点「开始答题」时向服务端领开考令牌，交卷带回；用时和是否超时由服务端判定。限时考试不带有效令牌交卷 → 409。时间没到就带 `timeout=true` 不再放宽必答。超过时限 2 分钟以上才交的卷照收但记为超时。同一个人刷新页面重新领令牌，开考时间不变。
  - **正在作答的考生**：H5 和服务一起部署；部署瞬间已经打开旧页面的考生交卷会收到 409「请刷新页面」，刷新后草稿还在。
  - 匿名考生换设备标识仍能重新计时、重考——匿名考试做不到可靠限时限次，这是待决策项（是否强制登录）。
- 标准答案和解析只在「需登录 + 每个用户限填一次」的考试里随交卷结果返回，其余考试即使配置了显示答案也只回分数。发布时会给出提示。
- 上传：每 IP 每问卷每分钟 10 次；每问卷 1GB、每企业 10GB 附件上限，超出返回 507；上传 24 小时没随答卷提交的文件每小时清理一次；删答卷时一并删附件。**清理 cron 首次运行会删掉线上已有的孤儿附件。**
- 提交限流的键从「IP」改为「IP + 问卷码」。
- 附件下载默认按 `application/octet-stream` 附件下载并带 `nosniff`；SVG 不再内联。
- 结束页跳转地址和封面不再接受 `//host`、`/\host`。已保存的问卷下次保存时才会被规范化掉。
- 管理接口缺网关口令时多一条 warning 日志（每分钟每种情况最多一条）；开关打开后拒绝。

### hardsys

- 套餐额度为 0 或用完的企业不能再发起调研、原型、流水线和图片上传。
- 模型路由设置只有平台企业超管能改。
- 只能部署本系统自己的工作区；线上那条跨企业部署的系统（`safetyceshi` 用了 `safety` 的工作区）下次从界面部署会失败，运维仍可用 `hs:deploy --source`。
- 流水线自检通过后停在「待管理员确认发布」。**G 的按钮上线之前，只能直接调接口确认。**
- 自检默认不再跑 phpunit 和 pint（宿主机工具链默认关），生成质量的检查变弱，运行时只靠沙箱冒烟。这是有意的取舍。
- 取消在下一步或下一次心跳时真正停下，不会再把系统切到新版本。
- 成员被移出、降级或移出可见范围后约 5 分钟内失去访问；改可见性或角色映射会让该系统所有人重新入场。
- 入场链接直接打开或从别的站点跳转过来返回 403。
- 每企业沙箱合计上限 8 核 / 16GB，单个沙箱 8C/16G（部署接口仍接受更大的值但会被静默夹住）。
- 新工作区版本各带一份完整 vendor 拷贝，占用更多磁盘。
- 默认 2 个队列 worker。

## 五、每个 Z 编号的处理结果

### 主责（25 条）

| Z | 结果 | 做了什么 |
|---|---|---|
| Z-024 | 只做缓解 | `HS_HOST_TOOLCHAIN` 默认关，phpunit / pint 不在宿主机跑（`php -l` 只解析，保留）；锁定文件检查失败后不再继续跑后面的检查。脚本：console `.env` 改 `root:jdy2-hs 640`、jdy2-hs 验证后移出 nginx 组、`base-kit/vendor` 改 root 只读（新工作区回落为真实拷贝）。**没做**：vendor 只读挂载；vue-tsc 和 vite build 仍在宿主机跑。jdy2-hs 的主组如果就是 nginx，这一项不生效（脚本告警）。 |
| Z-025 | 只做缓解（默认不生效） | 只加了开关，默认关。见开头第 1 条。 |
| Z-026 | 已修 | `workspaces()` 只列本企业系统的目录；部署来源限本系统 slug 目录及其下，校验 `manifest.slug`。 |
| Z-027 | 已修 | 默认值与 `.env.example` 改 false；打开也只认白名单且拒绝平台企业；候选键去掉 `companyId` / `company_id`（SSO 和事件两处）；脚本每次覆盖服务器上的旧值。 |
| Z-028 | 只做缓解 | 要求成员映射、超管 / 创建者默认不可 SSO、签发审计、断言密钥与 HMAC 密钥配置项拆开（值仍相同）。**残留**：签出的令牌是账号级的，能切到该用户名下其它企业（users-service overlay 的事，不在本包）；真正换成两把密钥要和对端一起做。 |
| Z-049 | 已修 | 脚本默认 `HS_QUOTA_ENFORCE=true`。 |
| Z-050 | 已修 | QuotaGate 改按路由模板匹配（原来按未解码路径，`%xx` 可绕过）；清单补上传、`pm/report/select`、发布；`LlmGateway` 加兜底判额（同步请求；队列任务默认豁免）；上传加每系统数量和每分钟图片数上限；上传调模型原来不带企业 id（不计费不判额），已补。 |
| Z-051 | 已修 | 写接口限平台企业超管。 |
| Z-054 | 已修（匿名考试的局限待决策） | 服务端开考令牌与用时、超时由服务端判定、答案返回条件收紧、发布时警告。是否强制登录未定。 |
| Z-091 | 已修 | 镜像白名单、资源值夹到上限、按企业的沙箱配额。 |
| Z-092 | 已修 | 会话每 5 分钟复核成员身份；改可见性 / 角色映射吊销该系统全部会话。平台不可达时保留会话、30 秒后重试。 |
| Z-093 | 只做缓解 | nginx 的 unix 监听 socket 权限固定 666 改不了，改为收紧所在目录（`root:jdy2-hs 0750`）。共享的 MySQL 中继 socket 没有动。 |
| Z-094 | 已修（后端） | 自检后默认等管理员确认发布（开关默认开），新增发布接口。前端按钮归 G。 |
| Z-095 | 已修（与计划有偏离） | 见开头第 2 条。并发同事件改回 409。 |
| Z-097 | 已修（桥侧） | 开通套餐由脚本强制回到配置值（默认试用）；绑定超过宽限期仍无快照视为锁定。网关侧「桥不可达即锁」不在本包。 |
| Z-098 | 已修 | 限填检查移进加锁事务。没有加唯一索引（按设备 / IP / 用户三种口径且允许多次作答的问卷共用一张表，唯一索引会误伤）。 |
| Z-099 | 已修 | 上传单独限流、每问卷和每企业容量上限、清理命令加 cron、删答卷同步删附件。软删除的问卷的附件没有清理。 |
| Z-100 | 已修（代码侧） | e2e 脚本改读环境变量。口令轮换归人。 |
| Z-119 | 已修 | 每步和每次心跳前复核状态；终态改条件更新；`start` / `rerun` / 发布加行锁；按系统互斥；worker 数可配。多 worker 下 file 缓存锁的行为没有实测。 |
| Z-155 | 已修 | 补 `gateway.cookie_secure`，默认跟随公网地址协议。 |
| Z-156 | 已修 | 入场拒绝 `Sec-Fetch-Site` 存在且不是 same-origin 的请求（没有改 POST：iframe 的 src 只能发 GET）；IP 绑定已接好但要等网关透传真实 IP；版本接口不再回显路径；生产环境桥接口令为空返回 503。 |
| Z-157 | 已修 | `public_base` 默认置空，SSO 落地时校验（没有做成启动即抛错：那样 `/health` 也会 500，排障更难）；phpunit 的测试密钥加注释。对端域名的默认值没动。 |
| Z-158 | 已修 | `/health` 只回状态，详情挪到 `/admin/health`。 |
| Z-159 | 已修 | 内联只允许四种位图，其余强制下载并加 `nosniff`。 |
| Z-160 | 已修 | 后端排除 `//` 和 `/\`。「跳转前显示目标域名」没做。 |

### 配合（7 条）

| Z | 结果 | 做了什么 |
|---|---|---|
| Z-052 | 已修（代码侧） | `AppServiceProvider.php` 改为纯 ASCII；加用例断言四个限流器已定义且文件无非 ASCII 字节；`12` 脚本加上线自检。重推文件归人。 |
| Z-072 | 已修 | bridge、survey、hardsys console、base-kit 的 guzzle → 7.17.2、psr7 → 2.13.6。只改了 lock。审计说 hardsys 的 guzzle 已是新版，实际只有 base-kit 是，console 当时也是 7.10.0。 |
| Z-134 | 已修 | 四处的 symfony 组件升到 7.4.24 ~ 7.4.25（部分无新版的子包停在 7.4.17 ~ 7.4.22）。 |
| Z-090 | 已修（开关默认关） | survey 的 `RequireGatewayContext` 验网关口令，空口令在开关打开时拒绝。公开填写路由不经过这个中间件，没有验。 |
| Z-096 | 已修（代码侧） | 两组路由加限流，口令错按来源计数。nginx 侧的 404 规则归 H。 |
| Z-165 | 已修 | 三个服务 phpunit 的测试 key 加注释；base-kit `.env.example` 的示例密钥清空；写死的服务器地址改占位或空默认（bridge `public_base`、survey `.env.example` 与 `vite.config.ts`、hardsys 配置与冒烟命令、`11` 脚本注释）。 |
| Z-193 | 已修 | survey h5 的 vite 7.1.4 → 7.3.7，重新生成 `pnpm-lock.yaml`。 |

### 顺带发现、没有处理的

- `composer audit` 在 bridge / survey 升级后仍报 `league/commonmark`、`league/flysystem` 等几条（不在本包的 Z 编号里）。
- `pnpm audit` 在 survey h5 报 1 条 high（`@vue/server-renderer`，来自 vue 3.5.20；H5 不做服务端渲染）。
- 上面第 6 条的两条既有失败用例。

## 验收记录

都在服务器 `/tmp/jdy2-fix-F/` 里用复制出来的文件做，做完已删除；没有读写 `/opt/jdy2`、`/etc`，没有重启服务、写库或运行 `server/*.sh`。

| 对象 | 跑了什么 | 结果 |
|---|---|---|
| bridge-service | 全部 PHP 文件 `php -l`；`nice composer install` 后 phpunit | 语法 0 错；41 条，40 过 1 败。改动前基线（HEAD 单独装依赖）26 条 1 败，是同一条。升级依赖后结果相同。 |
| survey-service | 同上 | 语法 0 错；33 条全过（基线 23 条全过）。升级依赖后相同。 |
| survey h5 | `pnpm install --frozen-lockfile`、`vue-tsc --noEmit`、`vite build` | 通过。 |
| hardsys console | `php -l`；phpunit | 语法 0 错；127 条 1 败（基线 112 条 2 败，剩下这条是既有失败，另一条既有失败现在通过）。 |
| hardsys base-kit | phpunit | 16 条全过（需要临时建一个空的 `tests/Biz`，`phpunit.xml` 引用了它）。 |
| 三个脚本、e2e 脚本 | `bash -n`（本机和服务器） | 通过。 |

没有验证到的：`10` / `11` / `12` 三个脚本没有真跑（红线不允许）；nginx 片段没有 `nginx -t`；Z-025 的失效评估和 H5 的考试流程没有在浏览器里走过；e2e 脚本没有对真实实例跑过；没有做真实的 podman 部署；限填的并发本身在 sqlite 内存库里测不出来，用例只断言了「加锁 → 复查 → 写入」的顺序。

## 追加（主管转达，上线手册 5.3）：出站请求带公共内部口令 `X-Internal-Service-Token`

缺口：身份桥调 company / users、问卷调 company、hardsys console 调 company 的请求原来都不带公共内部口令，company / users 的强制开关（`INTERNAL_TOKEN_ENFORCE`）因此打不开。现在三个服务发往平台上游服务的请求统一带上。

口径与 `docgen-service/app/Docgen/Platform/ServiceAuth.php` 相同：新 `.env` 键 `INTERNAL_SERVICE_TOKEN`，为空则不带该头；代码里一律走 `config()` 读，`config:cache` 之后仍有效。

| 服务 | 改动 | 覆盖的出站请求 |
|---|---|---|
| bridge-service | 新增 `app/Bridge/ServiceAuth.php`；`config/bridge.php` 加 `internal_service_token`；`CompanyClient::send()`、`UsersClient::send()`、`UsersClient::provisionEnterprise()` 带头；`.env.example` 加键 | 调 company-service、users-service 的全部请求。`issue-token` / `provision-enterprise` 原有的 `X-Internal-Token`（`BRIDGE_INTERNAL_TOKEN`）照旧，两把口令并存。`SsoController::gatewayMe()` 调的是网关不是上游服务，没有带。 |
| survey-service | `config/survey.php` 加 `internal_service_token`；`app/Survey/PlatformProbe.php` 带头；`.env.example` 加键 | 调 company-service 查成员等级（唯一一处） |
| hardsys console | `config/hardsys.php` 的 `platform.internal_service_token`；`app/Platform/PlatformProbe.php::get()` 带头；`.env.example` 加键 | console 调 company-service 的全部请求（都走这一个 `get()`）。console 里没有实际发往 users-service 的请求（`users_url` 只是配置项）。调 ai-service 的计费 / 额度请求用的是另一把 `X-Ai-Internal-Token`，没有动。 |

脚本：`server/10-hardsys.sh`、`11-survey-service.sh`、`12-bridge-service.sh` 各加两行——`ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN`（`jdy2.conf` 里已有则不动）和 `set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"`，都是 `lib.sh` 现有函数。没有新增 `jdy2.conf` 键。

上线后的行为：三个服务的出站请求多一个头；users / company 的强制开关关着时没有任何变化。**打开 `JDY2_INTERNAL_TOKEN_ENFORCE` 之前要先重跑 10、11、12 三个脚本**（否则这三个服务的 `.env` 里没有口令，照样不带头）。

验收（服务器 `/tmp/jdy2-fix-F/`，用完已删除）：三个脚本 `bash -n` 通过；改过的 PHP 文件 `php -l` 0 错；原有 phpunit——bridge 41 条 1 败、survey 33 条全过、hardsys console 127 条 1 败，两条失败就是前面记录的基线既有失败，没有新增。没有新增针对这个头的用例；没有对真实的 company / users 发过请求验证对端是否认这个头。

## 第二轮（依据 `audit/review/R1.md` ~ `R4.md`）

### 先看这几件事

1. **组织同步的行为变了，上线前要和对端、和用户确认。** 为堵 R2-04，对端 MEMBER 事件按手机号命中下面几类人时不再自动关联，只落一条「待确认」映射并在事件回执的 `warnings` 里说明（事件仍返回 2xx，`stats.members_pending` 计数）：企业里已有的管理员 / 超管 / 创建者；平台上已有账号但不是本企业成员的手机号；已被另一份成员档案关联的人。已有映射的成员在对端**改手机号**也不会自动跟过去。这些都要人工确认：`GET /admin/members/pending`、`POST /admin/members/map {company_id, yh_staff_id, jdy_user_id}`（内部口令）。**目前只有这个运维接口，没有界面**；企业管理员或本人自助确认是新功能，本轮没做。
   - 影响面：机构里凡是「以前自己注册过津点云账号」的员工，同步后不会自动进企业，要先在津点云把人加进企业、再人工确认映射。这类人多的话运维量不小。
2. **R2-12 只修了一半。** 一套系统只有一个沙箱，部署是「先销毁旧沙箱再起新的」，所以取消一旦晚于销毁就回不去。现在的做法：销毁旧沙箱前最后再查一次任务状态（已取消则停在这里、旧沙箱原样保留）；再晚的取消如实记录（`stats.cancelled_after_deploy` 和一条告警日志），不再出现「显示已取消、实际已上线」而没有任何痕迹。要做到「取消后保留旧部署」需要改成双沙箱切换，本轮没做。
3. R2-03 的假上游（`tests/Feature/PlatformFake.php`）已改成按真实上游的字段形状返回：不带有管理权限的查看人时，成员列表和详情没有 `mobile` / `permission_level` / `is_creator`，keyword 不按手机号搜。原有用例在这个形状下全部通过。**没有对真实的 company-service 发过请求**；真实上游判断「有管理权限」看的是授权表，假上游简化成「查看人是企业创建者」。

### 逐条处理结果

| 复核编号 | 结果 | 做了什么 / 原因 |
|---|---|---|
| R2-03（阻断） | 已修 | 特权闸改为按 user_id 调 `/org/internal/platform-users/{id}/profile` 取 `permission_level`，创建者按企业的 `creator_user_id` 比对。取不到等级、取不到创建者一律按特权拒绝（403 `PRIVILEGED_SSO_DISABLED`）。连带：`CompanyClient` 读成员列表 / 详情统一带企业创建者做 `X-User-Id`，`findMemberByMobile`（组织同步、ownerPhone 核验、`ensureOwnerAdmin` 都靠它）在真实上游下才找得到人。 |
| R2-04（阻断） | 已修（人工确认只有运维接口） | 见上面第 1 条。另外：事件不再修改被挂起的人的任何资料和权限（用例 B 的降级走不通）；REMOVED 事件只对映射确实指向的成员生效，不再按事件里的手机号找人移出；SSO 自动建号时如果该 staff 已有指向别的账号（或待确认）的映射，拒绝（403 `MEMBER_MAP_CONFLICT`）。**没做**：SSO 令牌限定企业（users-service overlay，认为归 B 包）；断言密钥和事件密钥换成两把（配置项已拆，换值要和对端一起做，归人）。 |
| R2-05 | 不修（待决策） | 按第二轮约定第 3 条，开关保持默认关，行为不改；需 H 在上线手册列为待决策。 |
| R2-06（survey 部分） | 不修（按计划） | 「先带后验」是计划 0.7 的约定，缺省关。认为归 H：把「四个开关已打开」列为签收项。survey 侧代码已就绪。 |
| R2-12 | 部分修 | 见上面第 2 条。 |
| R2-13 | 已修 | 冒烟回修一开始就把 `publish_confirmed` 置回 false，回修中途失败后从 deploy 重跑也要重新确认。 |
| R2-14 | 部分修（匿名限时仍待决策） | 开考令牌必须绑定作答人：没登录又没设备标识领不到令牌，令牌不能跨设备 / 跨人使用；按设备限填缺设备标识直接 422；不能可靠限一次的考试不再返回 `counts`（只有总分和是否及格），H5 相应兼容。**没做**：限时考试强制登录（待决策）。匿名考生换一个设备标识仍能重新计时和重考，这一点没有变。 |
| R2-27 | 部分修 | 去重 TTL 加 60 秒。去重仍只在 file 缓存里（清缓存后窗口内可重放）；`tenants/bind` 改为需企业超管确认是新流程，没做。 |
| R2-28 | 不修 | 问卷按用户限填加唯一索引：同一张表还要支持允许多次作答的问卷，要加判别列和迁移，本轮没做，仍靠行锁。hardsys 额度在 ai-service 不可达时不拦：与 ai-service 同一口径（fail-open），改成拒绝要一起定。工作区无主同名目录可被认领：没做。 |
| R3-14 | 不修（已知影响） | 部署时正在作答的考生会收到 409、匿名考试不再显示答案，都是有意的行为变化。认为归 H：手册写「避开考试时段，或首周 `JDY2_SURVEY_EXAM_REQUIRE_ATTEMPT=false`」。 |
| R4 S-1 | 认为归 H 包 | **需求**：`sync-src.sh hardsys` 的排除规则锚在服务根目录，而 hardsys 的 Laravel 应用在 `console/` 下，`rsync --delete` 会删掉线上的 `console/.env`、`console/storage/**`、`console/bootstrap/cache`。请给 hardsys 单独的排除规则：`/console/.env`、`/console/storage`、`/console/bootstrap/cache`、`/console/vendor`、`/console/node_modules`、`/base-kit/vendor`、`/base-kit/node_modules`、`/workspaces`、`/gateway`、`/.env.secrets`，并在手册阶段 4 写明 hardsys 用什么同步。上面这份清单里 `/workspaces`、`/.env.secrets`、两处 `vendor` / `node_modules` 是我按 `10-hardsys.sh` 用到的路径补的，R4 原文只列了前三项和 `/gateway`，请 H 对照线上目录核一遍。 |
| R4 S-5 | 已修 | `12` 脚本：`JDY2_BRIDGE_ASSERTION_SECRET` / `JDY2_BRIDGE_HMAC_SECRET` 在 conf 里没写时不再把 `.env` 里的值清空；调已部署的 `apply-overlay.sh backend` 失败改为告警，不中断。 |
| R4 S-6 | 已修 | `11` 脚本：H5 构建到 `h5/dist.new`，产出 `index.html` 后才和 `dist` 对调（旧的留在 `dist.old`）；`pnpm install` 或构建失败时保留原 `dist` 并告警，没有旧产物才中断。构建日志在 `$JDY2_LOG/survey-h5-build.log`。 |
| R4 S-7 | 已修（未真机验证） | `merge_env_key` 的临时文件先带上原文件权限和属主；`/run/jdy2-hs/gw` 收紧后立即以不带附加组的 `jdy2-hs` 连一次网关 socket，连不上自动放回 0755 并告警。重跑会改变默认值（额度门禁、宿主机工具链、发布确认、worker 数）是有意的，已在第四段写明。 |
| R4 J-1 | 不修 | 各脚本各自 reload php-fpm 是既有结构，合并 reload 要跨脚本改。认为归 H：手册写明串行执行和 reload 的影响。 |
| R4 J-2 | 认为归 H 包 | `ensure_conf_secret` 在 `lib.sh`。 |
| R4 J-9 | 已修 | `hardsys/base-kit/tests/Biz/.gitkeep`、`bridge-service/tests/Unit/.gitkeep`（后者第一轮已加）。docgen 的不在本包。 |
| R1 | 无本包条目 | R1 明确写了不含 hardsys / bridge / survey。 |

### 第二轮改动的文件

- bridge-service：`app/Bridge/CompanyClient.php`、`OrgSyncService.php`、`PeerHmac.php`；`app/Http/Controllers/SsoController.php`、`AdminController.php`；`app/Providers/AppServiceProvider.php`（仍是纯 ASCII）；`routes/api.php`；`tests/Feature/PlatformFake.php`、`AuditHardeningTest.php`。
- survey-service：`app/Survey/ExamAttempt.php`、`ExamScorer.php`；`app/Http/Controllers/FillController.php`；`h5/src/types.ts`、`h5/src/components/ExamResult.vue`；`tests/Feature/ExamFlowTest.php`、`AuditHardeningTest.php`。
- hardsys：`console/app/Deploy/DeployService.php`、`console/app/Pipeline/PipelineOrchestrator.php`；新增 `base-kit/tests/Biz/.gitkeep`。
- `server/10-hardsys.sh`、`11-survey-service.sh`、`12-bridge-service.sh`。
- 没有新增 `.env` / `jdy2.conf` 键。身份桥新增两个运维接口（上面第 1 条）、两个错误码（`MEMBER_MAP_CONFLICT`，回执告警里的 `MAP_CONFIRM_REQUIRED` / `MAP_REPOINT_REFUSED`）。

### 复验

服务器 `/tmp/jdy2-fix-F/`，用完已删除。

| 对象 | 结果 |
|---|---|
| bridge-service phpunit | 49 条，48 过 1 败（仍是那条基线既有失败）。新增 8 条，其中 R2 第 6.2 节的四个复现各对应一条，全部按「已堵住」断言通过：C → 403 `PRIVILEGED_SSO_DISABLED`、不签令牌；A → 映射待确认、SSO 仍 403，人工确认后才 302；B → 超管等级不变、无 PATCH 调用、SSO 403；E → 不调建成员接口、SSO 403。另有：非创建者超管被拦、等级为空 / 创建者取不到时拒绝、映射不改指、REMOVED 不按手机号移人、普通成员和新手机号照常同步。 |
| survey-service phpunit | 35 条全过（新增 2 条 R2-14 用例）。H5 `vue-tsc`、`vite build --outDir dist.new` 通过。 |
| hardsys console phpunit | 127 条 1 败（基线既有失败）。**R2-12、R2-13 没有新增用例**，只确认原有用例不受影响。 |
| hardsys base-kit phpunit | 16 条全过（这次不需要临时建目录）。 |
| 三个脚本 | `bash -n` 通过。脚本本身没有真跑，`11` 的切换逻辑和 `10` 的 socket 连通性检查都没有在真机上执行过。 |

## 收尾（最终验收 `audit/review/R5.md`：R4 S-4 中归本包的 10 / 11 / 12）

问题：这三个脚本改写 php-fpm 池和 nginx 站点文件后，`php-fpm -t` / `nginx -t` 不过只是「不 reload」，坏文件留在 `/etc` 里，之后任何一次 reload（证书续期、别的脚本）都会让站点甚至整个 nginx 起不来。

做法（三个脚本各自带一份相同的辅助函数，写法照 `04-fpm-nginx.sh` 的 trap 还原；没有放进 `lib.sh`，那是 H 的文件）：

- `nginx -t` / `php-fpm -t` 校验的是 `/etc` 里现在的整套配置，没法「先校验一个临时文件再替换」。所以改成：**改写每个文件之前先存一份原样**（原来不存在就记「不存在」），校验不过或脚本在这段中途退出时，由 EXIT trap 把改写过的文件**原样放回**（本次新建的删掉）。
- 池已经按新配置 reload 过、随后站点校验失败的，还原之后再 reload 一次 php-fpm 回到旧池。
- 两边都校验通过并 reload 之后撤掉 trap，后面的步骤（cron、自检等）失败不再还原配置。
- 失败时快照目录留在 `/tmp/jdy2-<脚本号>-snap.*` 备查，成功时删除。

| 脚本 | 纳入还原的文件 | 还原生效的区间 |
|---|---|---|
| `server/12-bridge-service.sh` | `/etc/php-fpm.d/jdy2-bridge.conf`、`/etc/nginx/conf.d/jdy2-bridge.conf` | 写池文件 → nginx reload |
| `server/11-survey-service.sh` | `/etc/php-fpm.d/jdy2-survey.conf`、`/etc/nginx/conf.d/jdy2-survey.conf` | 同上 |
| `server/10-hardsys.sh` | `/etc/php-fpm.d/jdy2-hardsys.conf`、`/etc/nginx/conf.d/jdy2-hardsys.conf`、`/etc/nginx/conf.d/jdy2-hs-front.inc` | 写池文件 → 第 4c 段 nginx reload |

没有纳入的：`10` 在这个区间里还会写 `/etc/tmpfiles.d/jdy2-hs.conf` 和两个 systemd 单元（MySQL 中继），它们不参与 `nginx -t` / `php-fpm -t` 校验，写坏了也不会让 nginx 或 php-fpm 起不来，中途失败时保持新内容。三个脚本的 cron 文件、`.env` 同样不在还原范围内。`10` 的区间比较长（中间有 tmpfiles、中继、socket 等步骤），这些步骤里任何一步 `die` 都会把池和站点还原回去，这是有意的——和 04 的口径一致，宁可整体回到跑之前的样子。

验收：三个脚本 `bash -n` 通过（本机 bash 3.2 和服务器 bash 5 各一次，服务器临时目录已删除）。辅助函数另在本机临时目录里用假的配置文件走了两条路径：校验失败时已有文件还原成旧内容、新建文件被删、php-fpm 再 reload 一次、退出码保持为 1；正常走完时文件保持新内容、退出码 0。**脚本本身没有真跑，没有在真实的 `/etc` 上触发过一次还原。**
