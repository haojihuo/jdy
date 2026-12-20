# 10 · hardsys「写死系统」学习笔记

> 范围：`low-code/hardsys/**`、`server/10-hardsys.sh`、网关 overlay 里的 hardsys 部分（`HardsysBridge*` / `InjectHardsysMenu`）、前端 `views/hardsys`、`views/hardsys-studio`、`views/basic-settings/hardsys-settings`、`service/api/hardsys.ts`、`store/modules/hardsys`。
> 核对时间：2026-12-06。服务器 `/opt/jdy2/hardsys/console` 的代码与本地仓库逐文件比对，**去掉 CRLF 后完全一致**（146 个 PHP 文件）。以下除特别说明外，路径都相对 `low-code/`。

---

## 1. 概述：「写死系统」是什么

| 维度 | 低代码表单系统（forms / workflow / CUBE） | 写死系统（hardsys） |
|---|---|---|
| 产物 | 平台元数据（表单 schema、流程定义），由平台通用引擎解释执行 | **真代码**：一套独立的 Laravel 11 后端 + Vue3/Element Plus 前端（基于 `base-kit`），有自己的表、接口、状态机、单据号 |
| 运行位置 | 平台进程内，跟租户共享库 | 每套系统一个 **rootless podman 容器**（`hs-sys-{slug}`），独立库 `jdy2_hs_{slug}` |
| 怎么产生 | 用户拖拽配置 | **AI 产品经理**（研究 → 提问 → 计划书）→ **AI 原型**（页面 + 截图 + 打分）→ **AI 代码流水线**（后端 / 前端 / 自检 / 回修 / 冒烟）→ 部署；也可手写样板（`samples/safety`）用 `assemble.ps1` 装配后部署 |
| 怎么接入平台 | 原生菜单 | 网关在 `/api/v1/users/menu` 响应里**追加**「写死系统」菜单；运行页是同源 iframe `/hs/{slug}/`，nginx `auth_request` 问控制面放行并签身份头 |
| 平台能力 | 直接用 | 只能经沙箱内 `PlatformClient` → unix socket → 控制面 `/internal/v1/*`（服务账号 + scope + 审计） |

一句话：hardsys 是「第二套 AI 能力」——让 AI 把一段业务需求做成一个**可独立部署、跑在沙箱里的定制应用**，平台只负责入口、身份、权限映射与隔离。

批次（README 与代码注释里的「第 N 批」）：
- 第 1 批：控制面骨架、沙箱、部署、网关鉴权、内部 SDK、手写样板 safety。
- 第 2 批：AI 产品经理（研究 / 提问 / 计划书）+ 工作台 `hardsys-studio`。
- 第 3 批：设计级原型（生成 / 构建 / 截图 / 多模态打分 / 自修正 / 假外壳预览）。
- 第 4 批 a：代码生成流水线 + 版本（**代码已上线，但服务器上 `hs_pipeline_runs` / `hs_versions` 都是 0 行——从未真跑过**）。
- 第 4 批 b（未做）：`notify` / `approvals/*` 内部 SDK 现在回 501。

---

## 2. 架构图

```
                         浏览器（5174 平台前端，同源）
     ┌──────────────────────────┬──────────────────────────────┬──────────────────────────┐
     │ /api/v1/users/menu        │ /api/v1/hardsys/**            │ /hs/{slug}/**  (iframe)   │
     ▼                           ▼                               ▼
 网关 8081 (newcube overlay)   nginx ^~ /api/v1/hardsys/ → 8081  nginx jdy2-hs-front.inc
  InjectHardsysMenu ──GET /menu─┐  HardsysBridgeController        ├ /_hs/(enter|logout) → 9301
  (追加菜单)                    │  (+X-Company-Id/X-User-Id       ├ /_proto/** → auth_request → alias workspaces/{slug}/proto/current
                               │   +X-HS-Bridge-Token)           └ 其余 → auth_request /_hs/auth(9301)
                               ▼              ▼                         → 200 + X-HS-Upstream + 签名身份头
                    ┌────────────────────────────────────┐              → proxy_pass unix:/run/jdy2-hs/web/{slug}/app.sock
                    │ 控制面 console (Laravel 11)          │                         │
                    │ 127.0.0.1:9301，fpm 池 jdy2-hardsys  │                         ▼
                    │ 运行用户 jdy2-hs(uid1000, 组 nginx)  │     ┌───────────── 沙箱 hs-sys-{slug} ─────────────┐
                    │ 库 jdy2_hardsys                       │     │ rootless podman, --network none, --read-only  │
                    │  ├ api.php   /api/v1/hardsys/*        │     │ --cap-drop ALL, no-new-privileges,            │
                    │  ├ gateway.php /_hs/auth, enter...    │     │ --userns keep-id:uid=10001, 1C/2G/512pids      │
                    │  ├ gateway.php /internal/v1/* ◄───────┼─────┤ socat app.sock → php -S 127.0.0.1:8080        │
                    │  └ web.php /healthz                   │ gw  │ /app = 工作区(ro)  /app/storage,/tmp = tmpfs   │
                    │ 队列 worker（cron+flock 单实例）       │sock │ /run/hs/gw/gateway.sock (ro) ── SDK ──┘        │
                    │  RunPmJob / BuildPrototypeJob /        │     │ /run/hs/db/mysql.sock (ro) ── jdy2-hs-dbrelay  │
                    │  RunPipelineJob（队列 hardsys）        │     │   (systemd-socket-proxyd → 127.0.0.1:3306)     │
                    └───┬───────────┬───────────┬───────────┘     └────────────────────────────────────────────────┘
                        │           │           │
          LLM 多家（智谱/Kimi/DeepSeek/豆包/通义）  搜索(智谱/Kimi/博查)  ai-service 9213（记账/判额）
          平台微服务 company 9207 / users 9206（PlatformProbe：成员等级、部门）
          宿主命令：pnpm vue-tsc/vite、php -l、pint、phpunit、git（流水线自检，**在宿主跑**）
          一次性截图容器 hs-shot-*（Playwright 镜像，--network none）
```

服务器实际状态（2026-12-05 只读核对）：
- `/opt/jdy2/hardsys/`：`base-kit build console evals gateway proto samples tools workspaces`（`gateway/`、`build/` 为历史遗留目录）。
- 容器：`hs-sys-safety`、`hs-sys-safetyceshi` 都在跑；镜像 `localhost/jdy2-hs-runtime:php8.3`（126 MB）、`alpine:3.20`（smoke 用）、`playwright:v1.49.0-noble`（2.54 GB）。
- `hs_systems`：`safety`(company 2, deployed)、`safety-pm`(company 2, prototyping)、`safetyceshi`(**company 1**, deployed，部署源是 `workspaces/safety`)。
- worker：`hs-worker.sh` 进程在跑；`failed_jobs` 1 条（10-19 `BuildPrototypeJob` 超时）。
- `.env`：`HS_QUOTA_ENFORCE=false`（只记账不拦）、`HARDSYS_PUBLIC_BASE=https://cloud.ddjfb-jdy.com`、`SANDBOX_DRIVER=podman`、`HS_BRIDGE_TOKEN` 已设置。
- `proto/baseline/{list,form,board}.png` 三张基线图已放好。

---

## 3. 生命周期流程

### 3.1 系统状态机（`hs_systems.status`）

```
draft ──pm/start──► planning ──计划书 approve──► prototyping ──原型 approve──► developing
  │                                                                    │ pipeline/start
  │  （手工：设置页选工作区直接 deploy）                                 ▼
  └──────────────────────────────► deployed ◄── 流水线 deploy 步 ── developing
                                     │ undeploy
                                     ▼
                                  disabled
```
落点：`PmOrchestrator.php:53`(planning)、`:202`(prototyping)、`ProtoOrchestrator.php:228`(developing)、`PipelineOrchestrator.php:58`(developing)、`DeployService.php:136`(deployed)、`:160`(disabled)。
注意迁移注释里的枚举（`generating/testing/delivered`）已过时，实际值以代码为准。

### 3.2 阶段一：AI 产品经理（RunPmJob，timeout 3600）

`PmOrchestrator::run()`（`console/app/Pm/PmOrchestrator.php:65`）在 `hs_pm_sessions.status` 上推进：
1. **researching**：`TermExtractor` 抽术语 → `ResearchEngine` 建研究卡（标准 / 法规 / 行业 / 竞品 / 概念）并联网检索（`SearchHub`：智谱 / Kimi / 博查；`KimiFetcher` 抓正文；`SourceGrader` 分级；`ContentCleaner` 清洗）→ `ensureMinCompetitors`（≥3 家）。检索词先过 `QueryScrubber`（剔企业名 / 成员 / 部门）。
2. **reporting**：`ReportWriter` 分 3 段 JSON 调用写研究报告 → 程序核引用 → 另一家模型抽核。
3. **thinking**：`PmAgent` 带工具的 agent 循环（search / fetch / read_pdf / lookup_standard / compare_products / read_platform_org / read_platform_forms / update_requirements / ask_user / finish），`QuestionGate` 保证同 key 只问一次、必须有 why、有第二意见。
4. **asking** ⇄ 用户 `answer` / `message` / `defaults`（「你看着办」：取推荐项 + 缺口默认，写进计划书第 9 节）。
5. **planning**：完整度 ≥ 95 → `PlanWriter`（主笔 → 评审 → 修订 → 仲裁）→ `plan_ready`；`PUT /plans/{id}` 手改 Markdown（同步 ~60 s～5 min，桥接超时 570 s）→ `approve`（有冲突须 force）。
- 保险丝 `Pm/Research/Budget.php`：≤2000 次检索 / 每步 ≤60 分钟 / ≤4M tokens / ≤400 循环，超限只收口不报错。

### 3.3 阶段二：设计级原型（BuildPrototypeJob，timeout 7200）

`ProtoOrchestrator::run()`（`console/app/Proto/ProtoOrchestrator.php:54`）：
1. **spec**：`ProtoGenerator.spec` 计划书 JSON → roles / entities+fields / pages+actions+perms，`ProtoSpec::normalize` 修键名补缺省。
2. **scaffold**：程序写 `src/proto/{manifest,data,router}.ts` + `hardsys.json`（不经模型）。
3. **pages**：每页一次 `prototype` 阶段模型调用（并发 `HS_PROTO_CONCURRENCY`，默认 3），`ProtoFiles` 白名单只许写 `src/pages/**`、`src/proto/**`。
4. **lint**：`ProtoLint`（禁 axios/fetch/XHR、禁写死颜色、禁 console/TODO、禁 iframe/link/object、必须 `<script setup lang="ts">` + `<HsPage>`）。
5. **build**：`ProtoBuilder` 把 `base-kit/web` 拷到 `workspaces/{slug}/proto/v{n}/web`（node_modules 符号链接）→ **宿主** `pnpm vue-tsc + vite build`；报错回喂模型修（≤ `HS_PROTO_MAX_BUILD_FIXES`=2）→ 原子切 `proto/current → v{n}/dist`。
6. **shoot**：`Screenshotter` 起一次性 `hs-shot-{slug}-v{n}-xxxx` 容器（Playwright，`--network none`，只读挂 dist + `tools/shoot`），每页 × 每角色 1440×900；`tools/shoot/shoot.mjs` 读 `/shots/plan.json`，永远 exit 0，错误写 `result.json`。
7. **judge**：`ProtoJudge` 多模态（豆包 → 通义）对照 `proto/baseline/*.png` 打 similarity / usability；平均 < 0.75 → 带截图与 issues 改页 → 重 build/shoot/judge（≤3 轮，`time_budget` 4200 s 后不再开新轮）→ `ready`。
- 对话改原型：`POST /prototypes/{id}/revise` → 新原型版本 + 计划书新版本（`review.source=prototype`）。
- 批准：`POST /prototypes/{id}/approve` → 系统 `developing`。
- 预览：`POST /prototypes/{id}/session` 发一次性码，iframe `/hs/{slug}/_hs/enter?code=…&next=/hs/{slug}/_proto/`。

### 3.4 阶段三：代码生成流水线（RunPipelineJob，timeout 7200）

`PipelineOrchestrator`（`console/app/Pipeline/PipelineOrchestrator.php`），步骤常量 `HsPipelineRun::STEPS = spec, backend, frontend, assemble, selfcheck, deploy, deliver`：

| 步 | 做什么 | 关键类 |
|---|---|---|
| spec | `Assembler.prepare` 拷 base-kit 到 `workspaces/{slug}/src/v{n}`；`CodeSpec.build`（`code_spec` 阶段模型 + `normalize`）得到实体 / 字段 / 状态机 / 单据号 / 接口 / 菜单 / 权限点 | `CodeSpec.php:37,82` |
| backend | 程序写 `routes/business.php` + `hardsys.json`（`BackendWriter::scaffold`，`:67`）；每实体一次 `backend_code` 调用并行（`ParallelRunner` 用 `artisan invoke-serialized-closure` 子进程池），失败的再重试一次 | `BackendWriter.php` |
| frontend | 原型页 → 真页面（每页一次 `frontend_code`），之后静态红线 lint，失败回修 ≤ `max_repairs` | `FrontendWriter.php` |
| assemble | 硬链接 vendor / node_modules（`cp -al`），`git init/commit` | `Assembler.php:106,129` |
| selfcheck | 六项：locked（ai-locked 逐字节一致）/ php（`php -l`+pint）/ routes（路由↔权限点）/ tsc / vite / phpunit；失败 → `Repairer` 回修（第 1 轮 deepseek-flash，之后升级 kimi-k2.7-code-highspeed → glm-5.3），locked 失败直接拦不修 | `SelfCheck.php`、`Repairer.php` |
| deploy | `DeployService.deploy` 上沙箱 → `Smoke` 经 app.sock 带签名身份头打每个接口；失败回修 + 复检 php/routes/phpunit | `PipelineOrchestrator.php:376` |
| deliver | 写 `hs_versions`（changelog / reports / commit），旧 deployed 版本 → retired，`hs_systems.current_version_id` | `:416` |

- 心跳写 `run.stats.heartbeat_at`；`GET /pipeline` 时 `markStuckIfNeeded`（15 分钟无心跳 → stuck）。
- 重跑：`rerun(fromStep)`，之前步骤须都 ok，保留结果，之后重置（`:68`）。
- 时间预算 `HS_PIPELINE_TIME_BUDGET` 5400 s，超了在下一步开始前失败。

### 3.5 部署（手工或流水线共用）

`DeployService::deploy()`（`console/app/Deploy/DeployService.php:45`）：
1. 读工作区 `hardsys.json` → `hs_systems.manifest`（`WorkspaceInspector` 只允许 `workspaces/` 之下、必须有 `artisan`、`public/index.php`、`hardsys.json`、`bootstrap/cache/packages.php`）。
2. **轮换**服务账号 token（存 sha256）与身份签名密钥（`encrypted` cast）。
3. scope 默认集（users.read / org.read / perms.read）+ 角色映射默认（首次）。
4. `DatabaseProvisioner`：用 `jdy2_hsadmin`（只对 `jdy2\_hs\_%` 有权）建库 `jdy2_hs_{slug}` + 专属用户（`mysql_native_password`，host 127.0.0.1/localhost）。
5. 写 `workspaces/{slug}.env`（0600，APP_KEY / HS_IDENTITY_SECRET / HS_SERVICE_TOKEN / DB_*）。
6. **先销毁旧沙箱**，再按配额申请新沙箱（`SandboxManager.launch`）。
7. 经 app.sock 轮询 `/hs/{slug}/healthz`（默认 90 s）→ 切 `current_deployment_id`，`revokeAllForSystem` 踢掉所有会话，审计 `admin.deploy`。
- 容器入口 `base-kit/runtime/entrypoint.sh`：等 DB → `artisan migrate --force` → `php -S 127.0.0.1:8080` → `socat UNIX-LISTEN:/run/hs/web/app.sock`。

### 3.6 用户访问一套已部署系统

```
平台菜单「写死系统 → X」→ views/hardsys/view?systemId=N
 → POST /api/v1/hardsys/systems/N/session（控制面校 visibleTo，发 40 位一次性码，Cache 90 s，码里带成员画像快照）
 → iframe /hs/{slug}/_hs/enter?code=…（控制面 redeem → hs_sessions 一行，cookie hs_sess_{slug}: HttpOnly, SameSite=Strict, Path=/hs/{slug}, TTL 8h）
 → 302 /hs/{slug}/ → 之后每个请求 nginx auth_request /_hs/auth
     → 控制面：slug→系统→upstream→会话→路径黑名单→ HMAC 签 X-HS-*（含 method+uri+ts）
     → nginx 清掉 Cookie/Authorization，带签名头 proxy 到 app.sock
 → 沙箱 base-kit VerifyHsIdentity 验签（sign_ttl 300 s）+ 企业匹配 → Gate 经 /internal/v1/perms/resolve 取权限点与数据范围
```

---

## 4. 控制面路由与数据表

### 4.1 路由（`console/routes/*.php`，中间件别名在 `console/bootstrap/app.php`）

| 前缀 / 路由 | 中间件 | 说明 |
|---|---|---|
| `GET /api/v1/hardsys/ping` | 无 | 健康 |
| `GET /me`、`GET /menu`、`POST /systems/{id}/session` | `hs.platform` | 任何成员；menu 只返回已部署且 visibleTo 的系统 + `can_manage` |
| `GET /platform/members|depts`、`/workspaces`、`/systems` CRUD、`visibility`、`scopes`、`role-mappings`、`deploy`、`undeploy`、`deployments`、`audit`、`stats` | `hs.platform` + `hs.admin` + `hs.quota` | 企业超管 / 管理员 |
| `/systems/{id}/pm/*`（start/show/messages/events/answer/message/defaults/stop/resume/plan/research/search-log/report/report/select/requirements/usage）、`/plans*`、`/uploads*` | 同上 | 第 2 批 |
| `/systems/{id}/pm/prototype`、`/prototypes*`（index/show/shots/revise/approve/session） | 同上 | 第 3 批 |
| `/systems/{id}/pipeline*`（start/show/{run}/rerun/cancel）、`/versions*`（list/show/export zip） | 同上 | 第 4 批 a |
| `GET|PUT /settings/models` | 同上 | 模型路由覆盖（**全局**，见问题） |
| `GET /_hs/auth`、`GET /hs/{slug}/_hs/enter`、`POST /hs/{slug}/_hs/logout` | 无中间件组（不走 web/session/CSRF） | 网关对外半边 |
| `/internal/v1/whoami|users|org/tree|perms/resolve`；`notify`、`approvals/*`（501） | `hs.service` | 只认 unix socket 站点注入的 `HS_INTERNAL_CHANNEL=1` + Bearer 服务账号 |
| `GET /healthz` | web | 库 / 模型 provider / 搜索 / 沙箱配额 |

中间件：
- `PlatformContext`：校 `X-HS-Bridge-Token`（配置了才校）+ 取 `X-Company-Id/X-User-Id/X-User-Name`。
- `RequireCompanyAdmin`：`PlatformProbe.member()` 等级 ∈ super_admin/admin。
- `QuotaGate`：只对 POST/PUT 的「花钱」路径问 ai-service 余额（pm 50 / proto 100 / pipeline 300 点；其它只要 >0）。服务器现在 `HS_QUOTA_ENFORCE=false`。
- `ServiceAccountAuth`：内部通道 + token → 绑定 system（企业隔离以服务账号为准，不信沙箱传的 company_id）。

Artisan 命令（`console/app/Console/Commands`）：`hs:deploy`、`hs:sandbox-smoke`、`hs:search-smoke`、`hs:models-smoke`、`hs:eval <suite>`、`hs:usage-backfill`。

### 4.2 数据表（库 `jdy2_hardsys`，迁移在 `console/database/migrations/`）

| 批次 | 表 | 要点 |
|---|---|---|
| base | `hs_systems` | company_id、slug（**全局 unique**）、status、visibility(json)、manifest(json)、settings(json，含加密 app_key)、current_{deployment,version,pm_session,prototype}_id、menu_icon |
| base | `hs_model_calls` | 每次 LLM 调用：stage/role/provider/model/purpose/tokens/耗时/计费（billing 迁移加字段） |
| base | `hs_model_evals` | `hs:eval` 结果，batch 号 |
| base | `hs_sandboxes` | 沙箱台账：name/image/cpus/mem/pids/status/container_id/spec/last_stats；destroy 后改名 `name~id` 保留历史 |
| 1 | `hs_deployments` | label、source_path、image、资源、db_name/db_user、sandbox_id、status、log、last_error |
| 1 | `hs_service_accounts` | `hs_{slug}`、token_hash(sha256)、token_prefix、identity_secret(encrypted) |
| 1 | `hs_scopes` | system × scope × enabled（KNOWN / PENDING / DEFAULT_ENABLED 在 `Models/HsScope.php:16-31`） |
| 1 | `hs_role_mappings` | permission × subject(level/dept/user/all) × data_scope(self/dept/all) |
| 1 | `hs_sessions` | id=sha256(token)，成员画像快照（level / dept_ids），expires_at |
| 1 | `hs_audit` | actor(user/service/admin/system)、action、result、resource、detail |
| 2 | `hs_pm_sessions`、`hs_messages`、`hs_events`（前端轮询游标）、`hs_research_cards`、`hs_sources`（url_hash 全局去重）、`hs_search_log`、`hs_requirements`、`hs_questions`、`hs_research_reports`、`hs_plans`（九节 JSON + markdown + review + conflicts）、`hs_uploads`、`hs_settings`（KV，模型覆盖） | |
| 3 | `hs_prototypes` | version、status、spec/pages/roles/files/shots/scores、dist_path、revision_note |
| 4a | `hs_pipeline_runs`、`hs_pipeline_steps`、`hs_versions` | 服务器上均 0 行 |
| 框架 | `jobs` / `failed_jobs` / `cache` 等 | 队列用 database 驱动 |

每个系统另有业务库 `jdy2_hs_{slug}`，由容器启动时 `migrate` 自建表（base-kit 基础表 `0001_01_01_000000_create_hs_base_tables.php` + 业务迁移）。

### 4.3 模型路由（`console/config/models.php:71-102`，可被 `hs_settings` 覆盖）

pm_brain / research_conclude / plan：glm-5.3 主、kimi-k3 评审、qwen3.8-max 兜底 / 仲裁；research_skim：deepseek-flash；research_read：kimi-k3；prototype：glm-5.3-flash（→豆包）；prototype_judge：豆包（多模态）；code_spec / backend_code / frontend_code：glm-5.3（→kimi-k2.7-code）；repair：deepseek-flash 逐级升级；read_material：豆包读图；quick：glm-5.3-flashx。`LlmGateway::chat` 按 primary → fallback 候选切换，`PayloadShaper` 兜各家参数差异（如智谱要求空 `properties` 为 `{}`）。

---

## 5. 沙箱与隔离

### 5.1 容器参数（`console/app/Sandbox/PodmanRunner.php:63-122`）

`podman run -d --cpus --memory --memory-swap(=memory) --pids-limit --cap-drop ALL --security-opt no-new-privileges --network none --restart on-failure:3 --read-only --userns keep-id:uid=10001,gid=10001 --tmpfs /tmp,/app/storage(noexec,nosuid) --env-file … -v …`
- `create()` 前检查 cgroup manager 必须是 systemd（否则资源限制无效，拒绝创建；`:51`）。所以必须带 `XDG_RUNTIME_DIR` + `DBUS_SESSION_BUS_ADDRESS` 以 jdy2-hs 跑。
- 挂载（`DeployService.php:119-124`）：工作区 → `/app`(ro)；`/run/jdy2-hs/gw` → `/run/hs/gw`(ro)；`/run/jdy2-hs/db` → `/run/hs/db`(ro)；`/run/jdy2-hs/web/{slug}` → `/run/hs/web`(rw，socat 在里面建 app.sock)。
- 运行时镜像 `base-kit/runtime/Dockerfile`：php:8.3-cli-alpine + pdo_mysql 等；`disable_functions=exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec,putenv,dl`；USER 10001。
- 配额：`SandboxManager.assertQuota` 所有活跃沙箱合计 ≤16 核 / 24 GB（`config/hardsys.php:24-25`）；单沙箱默认 1C/2G/512 pids。

### 5.2 三条 socket 通道（宿主无新增 TCP 监听）

| 通道 | 宿主侧 | 容器侧 | 访问控制 |
|---|---|---|---|
| 入口 | nginx proxy_pass `unix:/run/jdy2-hs/web/{slug}/app.sock` | socat → php -S 127.0.0.1:8080 | nginx auth_request + HMAC 身份头 |
| 平台 SDK | nginx `listen unix:/run/jdy2-hs/gw/gateway.sock`，只放行 `/internal/`，注入 `HS_INTERNAL_CHANNEL=1` | `/run/hs/gw/gateway.sock`（所有沙箱共用一个） | 服务账号 Bearer + scope + 审计 |
| 数据库 | systemd `jdy2-hs-dbrelay.socket`（socket-proxyd → 127.0.0.1:3306），0600 jdy2-hs | `/run/hs/db/mysql.sock`（所有沙箱共用） | 每系统独立 MySQL 用户只对自己的库有权 |

### 5.3 网关身份 / 会话安全设计

- 浏览器只拿到 `hs_sess_{slug}`（HttpOnly + SameSite=Strict + Path 隔离），平台 token 不进沙箱（nginx 清 Cookie / Authorization）。
- 身份头 HMAC 覆盖 method + uri + ts + 身份字段，`sign_ttl` 300 s，防换路径重放。
- `GatewayController::blockedPath`（`:157`）：拦 `..`、`.env`、`.git`、`vendor/`、`storage/`、`artisan`、`hardsys.json` 等。
- 原型路径 `/hs/{slug}/_proto/` 只验会话、不签身份、nginx alias 直出静态文件，文件名正则 `[A-Za-z0-9._/-]+`。
- 每次部署轮换 token / secret，并踢掉该系统所有会话。

### 5.4 AI 写代码的红线

- `base-kit/ai-locked.json`：`locked`（bootstrap、app/Hs/**、routes/api.php、runtime/**、web/src/hs/** 等）与 `business.allowed`（hardsys.json、routes/business.php、app/Models、app/Http/Controllers/Biz、migrations、tests/Biz、web/src/pages 等）。
- `PipelineFiles::write`（`console/app/Pipeline/PipelineFiles.php:70`）：只写 allowed 且非 locked，拒 `..`、绝对路径、符号链接。
- 自检第①项逐字节比对锁定文件；`Repairer` 不许改 `routes/business.php`。
- 业务访问平台只能经 `App\Hs\PlatformClient`；PM 研究阶段外部文本以「不可信外部文本」块传给模型。

---

## 6. 前端（平台侧，overlay 文件；服务器工作副本在 vueweb-src/src）

| 文件 | 作用 |
|---|---|
| `views/hardsys/routes.ts` | 路由 meta 补丁：`hardsys`（一级菜单 order 7）、`hardsys_view`（multiTab）、`hardsys_preview`（隐藏）、`hardsys-studio`（blank 布局、隐藏）、`basic-settings_hardsys-settings` |
| `store/modules/hardsys/index.ts` | `fetchHsMenu` 拿已部署可见系统，`injectSubmenus` 把占位子项换成 `hardsys_view--{id}`；由 `patch-upstream.mjs` 往 route store 插 3 行（`store/modules/route/index.ts:15,169,296`） |
| `views/hardsys/view/index.vue`（192 行） | 运行页：换码 → iframe；postMessage `hs:ready/title/toast/session-expired`，只认同源 + 本 iframe |
| `views/hardsys/preview/index.vue`（258 行） | 原型假外壳：真侧栏 / 顶栏、黄横幅、角色切换 `hs:role`、页面跳转 `hs:navigate`、批准 |
| `views/hardsys-studio/index.vue` + `modules/*` + `composables/use-pm.ts` | 工作台：stage-nav、chat-panel（问答 /「你看着办」）、research / requirements / plan / preview / develop / output / console 各 tab、model-settings、material-uploader（前端解析 docx/pdf 成文字、图片转 dataURL）。`use-pm.ts` 用 setTimeout 轮询 `/pm/events?after=` |
| `views/basic-settings/hardsys-settings/*` | 设置页：系统列表 + 配额、新建、system-drawer（部署 / 可见性 visibility-form / 角色映射 role-mapping-editor / 审计 audit-list） |
| `service/api/hardsys.ts`（977 行） | 全部 API 与类型定义 |

base-kit 前端（生成系统内部）：`base-kit/web/src/hs/{api,bridge,proto,store,theme.css,components/HsPage|HsTable|UserPicker|DeptPicker}`；`bridge.ts` 与父页 postMessage，`proto.ts` 原型模式下用假身份。

---

## 7. 关键文件路径:行号

| 主题 | 位置 |
|---|---|
| 目录约定 / 拓扑 / 运维命令 | `hardsys/README.md` |
| 配置总表 | `hardsys/console/config/hardsys.php:7-176`（sandbox 13-37、gateway 50-59、deploy 62-89、proto 92-120、pipeline 123-147、billing 150-164） |
| 模型阶段路由 | `hardsys/console/config/models.php:71-102` |
| 中间件别名 / 网关路由组 | `hardsys/console/bootstrap/app.php` |
| 业务 API 路由 | `hardsys/console/routes/api.php:15-91` |
| 网关 / 内部 SDK 路由 | `hardsys/console/routes/gateway.php:17-31` |
| auth_request 逻辑 | `hardsys/console/app/Http/Controllers/GatewayController.php:34-81`，enter `:84`，黑名单 `:157` |
| 一次性码 / 会话 | `hardsys/console/app/Gateway/SessionService.php:40-112` |
| 身份头签名 | `hardsys/console/app/Gateway/IdentitySigner.php:21-71` |
| 管理员判定 | `hardsys/console/app/Http/Middleware/RequireCompanyAdmin.php:17` |
| 额度闸门 | `hardsys/console/app/Http/Middleware/QuotaGate.php:23-56` |
| 部署 | `hardsys/console/app/Deploy/DeployService.php:45-152`，env 项 `:246-288` |
| 工作区校验 | `hardsys/console/app/Deploy/WorkspaceInspector.php:16-93` |
| 沙箱台账 / 配额 | `hardsys/console/app/Sandbox/SandboxManager.php:45-143` |
| podman 参数 | `hardsys/console/app/Sandbox/PodmanRunner.php:49-122` |
| PM 状态机 | `hardsys/console/app/Pm/PmOrchestrator.php:42,65` |
| 原型编排 | `hardsys/console/app/Proto/ProtoOrchestrator.php:54,218` |
| 流水线编排 | `hardsys/console/app/Pipeline/PipelineOrchestrator.php:43(start) 68(rerun) 104(run) 175(stuck) 376(deploy) 416(deliver)` |
| 自检六项 | `hardsys/console/app/Pipeline/SelfCheck.php:14-60` |
| 宿主命令 | `hardsys/console/app/Pipeline/Toolbox.php:17-80` |
| 文件红线 | `hardsys/console/app/Pipeline/PipelineFiles.php:57-89`；`hardsys/base-kit/ai-locked.json` |
| 回修 | `hardsys/console/app/Pipeline/Repairer.php:26-104` |
| 业务路由脚手架 + hardsys.json | `hardsys/console/app/Pipeline/BackendWriter.php:67-111` |
| 系统 / 会话入口 | `hardsys/console/app/Http/Controllers/Admin/SystemsController.php:52(store) 163(deploy) 207(session)` |
| 菜单 | `hardsys/console/app/Http/Controllers/Admin/MeController.php:29-45` |
| 全局模型设置 | `hardsys/console/app/Http/Controllers/Admin/SettingsController.php:20-50` |
| 版本导出 | `hardsys/console/app/Http/Controllers/Admin/PipelineController.php:124` |
| base-kit 路由 / 身份 | `hardsys/base-kit/routes/api.php`、`base-kit/app/Hs/Middleware/VerifyHsIdentity.php`、`base-kit/app/Hs/Gate.php`、`base-kit/app/Hs/Hs.php`、`base-kit/app/Hs/PlatformClient.php` |
| 运行时镜像 / 入口 | `hardsys/base-kit/runtime/Dockerfile`、`runtime/entrypoint.sh` |
| 样板 | `hardsys/samples/safety/**`（隐患上报→整改→复查） |
| 装配脚本 | `hardsys/tools/assemble.ps1`；截图 `hardsys/tools/shoot/shoot.mjs` |
| 评测 | `hardsys/evals/{smoke,requirements,research,plan,prototype,code}/cases.json`、`console/app/Evals/CaseScorer.php` |
| 服务器部署脚本 | `server/10-hardsys.sh`（DB 56-76、.env 78-140、fpm/nginx 163-275、tmpfiles+dbrelay 276-329、5174 入口 inc 331-452、镜像 455-477、worker 479-510、原型依赖 512-573、流水线依赖 575-629） |
| 网关透传 | `overlay/newcube/backend/app/Http/Controllers/Api/V1/HardsysBridgeController.php`（超时 19-39） |
| 菜单注入 | `overlay/newcube/backend/app/Http/Middleware/InjectHardsysMenu.php:28-85` |
| 注册 | `overlay/newcube/backend/app/Providers/HardsysBridgeServiceProvider.php:26-50` |
| 前端 | `overlay/vueweb/src/views/hardsys/**`、`views/hardsys-studio/**`、`views/basic-settings/hardsys-settings/**`、`service/api/hardsys.ts`、`store/modules/hardsys/index.ts` |

---

## 8. 问题 / 技术债（按严重程度）

### P0 安全

1. **AI 生成的测试在宿主机上执行，绕过整个沙箱**。流水线自检 `phpunit`（`Toolbox.php:57`）、`pint`、`vite build` 都在宿主以 `jdy2-hs` 身份运行，而 `tests/Biz/**`、`app/**`、`database/migrations/2*` 都在 AI 可写范围。宿主 PHP 没有 `disable_functions`、有外网；`jdy2-hs` 在 `nginx` 组，能读 `/opt/jdy2/hardsys/.env.secrets` 与 `console/.env`（640 root:nginx，含所有模型 / 搜索密钥、`HS_DB_ADMIN_PASS`、控制面库密码），还能操纵 podman 和所有工作区。一次提示注入（研究阶段抓回的网页内容进到计划书 → 代码）就能让生成的测试读走全部密钥。**phpunit / vite 应该放进 `--network none` 的一次性容器里跑**（跟截图容器同一套路）。
2. **生成系统的前端与平台同源，iframe 没有 `sandbox` 属性**（`views/hardsys/view/index.vue` 里的 `<iframe>`）。平台 token 存在 `localStorage`（`store/modules/auth/shared.ts:4`），AI 生成的页面或它的任何 XSS 都能 `window.parent.localStorage.getItem('token')` 拿到平台登录态。nginx 清 Cookie / Authorization 只挡了请求头，挡不住同源 JS。可以改成独立子域，或者至少加 `sandbox="allow-scripts allow-forms"`（不给 allow-same-origin），并调整 cookie 方案。
3. **工作区跨租户共享**。`GET /workspaces` 列出 `workspaces/` 下所有工作区，`POST /systems/{id}/deploy` 的 `source` 可以填任意 slug，而且 manifest 的 slug 不和系统比对（`WorkspaceInspector`、`SystemsController.php:163`）。服务器上已经出现这种情况：`safetyceshi`（company 1）部署的是 `workspaces/safety`（company 2 的系统）的代码。
4. **`hardsys.json` 在 AI 可写清单里，而它决定了容器镜像和资源**。`DeployService.php:59-62` 读 `resources.image/cpus/memory_mb`，`Repairer` 只排除 `routes/business.php`，所以回修模型能改 `hardsys.json` 的 image / 资源。另外 deploy API 允许任何企业管理员申请最多 16 核 / 24 GB，一个租户就能占满全机沙箱配额。

### P1 正确性 / 可靠性

5. **单 worker 串行**：cron + flock 只起一个 `queue:work --queue=hardsys`，而 PM（≤60 分钟/步）、原型（35~90 分钟）、流水线（≤90 分钟）全在这一个队列里，所有租户互相排队。
6. **流水线「取消」不生效**：`PipelineController::cancel`（`:92`）只改 DB 状态，`PipelineOrchestrator::run` 循环里不重新检查 `isBusy()`，任务会继续跑完，最后还可能把状态覆盖成 succeeded / failed。
7. **部署是先删后建，没有回滚**（`DeployService.php:107`）：新版本 healthz 失败时旧沙箱已经没了，系统停服，`current_deployment_id` 还指着已经停掉的旧部署。部署是同步 HTTP（桥接超时 150 s）。
8. **第 4 批从未真跑**：服务器上 `hs_pipeline_runs` / `hs_versions` 都是 0 行，`develop-tab` / 版本导出等链路没有生产验证；README 也没写第 4 批。
9. **业务路由只给 GET index 自动挂 `hs.can`**（`BackendWriter.php:84`），其他写接口靠模型在控制器里自己 `Hs::authorize`。`routes` 自检只核「路由 ↔ 权限点声明一致」，不核控制器里有没有真的鉴权。
10. **会话里的权限画像是快照**：level / dept_ids 在发码时固化，最长 8 h 有效。成员被降级或离职后，直到会话过期都保持原权限（`SessionService.php:40-90`）。

### P2 技术债

11. `PUT /settings/models` 写全局 `hs_settings`，任何一个企业管理员都能改所有租户的模型路由（`SettingsController.php:42`）；`/healthz`、评测分数也是全局的。
12. `hs_systems.slug` 全局唯一，租户之间会抢名字；slug 正则限 2~20 位。
13. `config/hardsys.php:8` 的 `public_base` 默认值还是旧 IP `114.66.45.215`（服务器 `.env` 已覆盖）；迁移注释里的 status 枚举与代码不一致；自检日志一处写「六项全部通过」，交付消息写「自检七项通过」（`PipelineOrchestrator.php:370,431`）。
14. `HardsysBridgeServiceProvider` 在 `register()` 里调 `env()`，网关一旦 `config:cache`，这些值都变成默认值 / 空（桥接口令会丢）。
15. `InjectHardsysMenu` 在每次 `/users/menu` 时同步请求控制面（3 s 超时），控制面慢的时候会拖慢平台菜单加载。
16. 桥接对所有响应都按 `asJson()->post($request->all())` 转发，multipart 无法透传（所以上传只能由前端先解析成文字 / dataURL）；回包只透传 Content-Type / Cache-Control，丢了 `Content-Disposition`，导出 zip 的文件名会丢。
17. 控制面只在配置了 `HS_BRIDGE_TOKEN` 时才校验桥接口令，没配置时本机任意进程都能伪造 `X-Company-Id` / `X-User-Id`（服务器已配置）。
18. `HS_QUOTA_ENFORCE=false`：现在只记账不拦截。
19. 服务器工作区布局混杂：`safety` 是手工装配的扁平工作区，流水线产物是 `{slug}/src/v{n}`，原型在 `{slug}/proto/v{n}`；服务器上还有遗留目录 `/opt/jdy2/hardsys/{gateway,build}`。仓库文件是 CRLF（Windows 推送），靠脚本 `sed` 兜底。

---

## 9. 改需求速查

| 想改… | 去哪 |
|---|---|
| 加一个控制面接口 | `console/routes/api.php` 加路由（注意放在 `hs.admin` 组内外）→ `Admin/*Controller` → 前端 `service/api/hardsys.ts`；如果耗时超过 30 s，要同步改 `HardsysBridgeController::timeoutFor` |
| 改谁能管理 / 看系统 | 管理权限 `RequireCompanyAdmin`；可见性 `HsSystem::visibleTo`（`Models/HsSystem.php:76`）+ 设置页 `visibility-form.vue` |
| 改平台菜单出现规则 | `InjectHardsysMenu.php` + `MeController::menu` + 前端 `store/modules/hardsys` |
| 换 / 调模型 | `config/models.php` 的 stages（或工作台「设置 → 模型」写 `hs_settings` 覆盖）；跑 `hs hs:models-smoke`、`hs hs:eval <suite>` 验证 |
| 改沙箱资源 / 网络 / 挂载 | `config/hardsys.php` sandbox 段 + `DeployService::deploy` 的 volumes + `PodmanRunner::createArgs` |
| 改运行时镜像（加 PHP 扩展） | `base-kit/runtime/Dockerfile` → 服务器 `HS_BUILD_IMAGE=1 bash /opt/jdy2/bin/10-hardsys.sh` |
| 给生成系统新增平台能力（如发消息） | `routes/gateway.php` 的 internal 路由 + `Internal/SdkController` + `HsScope::KNOWN/PENDING` + `base-kit/app/Hs/PlatformClient.php` + `ai-locked.json` 的 `platform.methods`（提示词会引用） |
| 改 AI 能写哪些文件 | `base-kit/ai-locked.json`（`PipelineFiles`、`SelfCheck.locked`、`assemble.ps1` 都以它为准）；原型另有 `Proto/ProtoFiles.php` |
| 改原型质量门槛 / 轮数 | `.env` `HS_PROTO_MIN_SCORE / MAX_ROUNDS / TIME_BUDGET / CONCURRENCY`；lint 规则在 `Proto/ProtoLint.php`；基线图在 `/opt/jdy2/hardsys/proto/baseline` |
| 改流水线步骤 / 自检项 | `HsPipelineRun::STEPS/STEP_LABELS` + `PipelineOrchestrator::run` 的 match + `SelfCheck`；前端 `develop-tab.vue` 的步骤条 |
| 改 PM 研究预算 | `Pm/Research/Budget.php`；提问规则在 `Pm/Agent/QuestionGate.php`；领域检查表在 `Pm/Requirements/ChecklistLibrary.php` |
| 改额度 | `config/hardsys.php` billing（`HS_QUOTA_MIN_*`、`HS_QUOTA_ENFORCE`）+ `QuotaGate::COSTLY` |
| 新加数据表 | `console/database/migrations/` 新迁移 → 服务器跑 `10-hardsys.sh`（里面会 migrate） |
| 发布控制面代码 | 本地 `push-dir.ps1 -Local hardsys -Remote /opt/jdy2/hardsys -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,...` → `push.ps1 -Local server\10-hardsys.sh -Run`（脚本会 `queue:restart`） |
| 改 /hs/ 的 nginx 入口 | 只改 `server/10-hardsys.sh` §4c 生成的 `jdy2-hs-front.inc`（不要手改服务器文件），`nginx -t` 后 reload |
| 排障 | worker 日志 `/opt/jdy2/logs/hs-worker.log`；容器 `hs_podman logs hs-sys-{slug}`；`curl --unix-socket /run/jdy2-hs/web/{slug}/app.sock http://hs/hs/{slug}/healthz`；审计 `SELECT … FROM hs_audit`；PM 状态 `hs_pm_sessions.stats`；artisan 一律 `cd console` 后用 README 里的 `hs()` 函数以 jdy2-hs 身份跑（root 跑完要 chown storage） |

本地测试：`console` 下 `vendor/bin/phpunit`（sqlite 内存库 + Http::fake，假 Runner：`tests/Unit/FakeProcessRunner.php`、`Feature/Proto/FakeBuildRunner|FakeShotRunner`、`Feature/Pipeline/FakePipelineRunner`）；`base-kit` 14 个测试；`assemble.ps1 -Source samples\safety -SkipWeb` 跑样板的 18 个测试。
