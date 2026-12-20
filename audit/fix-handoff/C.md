# C 包交接单 · 表单与审批（forms / workflow）

2026-12-06。全部是 overlay 新增文件加一个分文件补丁，没有整文件覆盖上游文件，没有改白名单以外的文件。

## 一、改了哪些文件（26 个，全部新增）

**补丁脚本**

- `overlay/patches.d/30-forms-workflow.mjs`：20 处锚点（文件头注释里逐条列了动了上游哪里）。

**网关 `overlay/newcube/backend/`**

| 文件 | 作用 |
|---|---|
| `app/Providers/Jdy2FormsGuardServiceProvider.php` | 按路径给上游已有路由追加下面四个中间件，不改 `routes/api.php` |
| `app/Http/Middleware/Jdy2FormsInstanceScope.php` | Z-018：实例接口的数据权限按「定义真正所属的栏目」算 |
| `app/Http/Middleware/Jdy2FormsDesignerSourceGuard.php` | Z-080：设计器两个数据源接口加应用授权 |
| `app/Http/Middleware/Jdy2ApprovalFlowGuard.php` | Z-021：审批流模板读写权限 |
| `app/Http/Middleware/Jdy2ApprovalStartGuard.php` | Z-022：公开启流入口不再相信调用方 |
| `app/Http/Middleware/Jdy2FormsGuardSupport.php` | 上面四个共用的查询（不是中间件，只是放在一起） |

**forms-service `overlay/newcube/services/forms-service/`**

| 文件 | 作用 |
|---|---|
| `config/jdy2_audit.php` | 口令、强制开关、业务时区、推送超时上限 |
| `app/Providers/Jdy2FormsGuardServiceProvider.php` | 挂中间件、内部入口、对账命令；调 workflow 时带口令；压推送超时 |
| `app/Http/Middleware/Jdy2InternalCallerGuard.php` | Z-044、Z-041：服务间口令、X-User-Id（受开关控制） |
| `app/Http/Middleware/Jdy2FormAccessColumnGuard.php` | Z-018 第二层：权限头对应的栏目必须和 definition 一致 |
| `app/Http/Middleware/Jdy2InstanceIdempotency.php` | Z-114：可选的 `Idempotency-Key` |
| `app/Http/Middleware/Jdy2DefinitionBaseGuard.php` | Z-117：可选的 `base_definition_id` |
| `app/Http/Controllers/Jdy2InternalFormsController.php` | 给网关用的两个只读内部入口 |
| `app/Jdy2/DefinitionScopeResolver.php`、`SerialCounter.php`、`InstanceWriteState.php`、`NamedLock.php` | 定义归属、流水号取号与建表、writing 状态与整型版本、命名锁 |
| `app/Console/Commands/Jdy2ReconcileInstances.php` | Z-088：对账命令 `jdy2:forms-reconcile` |

**workflow-service `overlay/newcube/services/workflow-service/`**

| 文件 | 作用 |
|---|---|
| `config/jdy2_audit.php` | 口令、强制开关、system_ids 上限、启流锁等待秒数 |
| `app/Providers/Jdy2WorkflowGuardServiceProvider.php` | 挂下面三个中间件 |
| `app/Http/Middleware/Jdy2InternalCallerGuard.php` | Z-044：服务间口令（受开关控制） |
| `app/Http/Middleware/Jdy2ApprovalFlowSaveGuard.php` | Z-186：模板保存串行 + 可选版本校验 |
| `app/Http/Middleware/Jdy2ApprovalListGuard.php` | Z-130：system_ids 上限、可选分页、可选去掉 form_data |
| `app/Jdy2/RuntimeGuard.php`、`NamedLock.php` | Z-087 / Z-114：建表前核对应用存在、启流命名锁 |

**被锚点补丁改到的上游文件（9 个）**

- 网关：`bootstrap/providers.php`、`FormsEngineController.php`（2 处）、`ApprovalFlowEngineController.php`（1 处）、`ApprovalRuntimeEngineController.php`（2 处）
- forms-service：`bootstrap/providers.php`、`FormSerialNumberGenerator.php`（3 处）、`TenantMongoWriter.php`（1 处）、`FormInstanceService.php`（7 处）
- workflow-service：`bootstrap/providers.php`、`ApprovalRuntimeService.php`（3 处）

**和第 0 步同步回来的补丁的关系**

- `ApprovalRuntimeService.php` 上的「发起人可改字段」（`jdy2-overlay: initiator editable fields`，在 `scopeToViewer`）：没有碰，也不需要调整。本包的三处锚点在 `start()` 和 `withTenant()`。
- `DocgenFinishedInstancesController.php`：没有碰。它的路由 `/internal/docgen/*` 有自己的口令，本包的口令中间件对这个前缀不重复拦。
- `FormInstanceService.php` 上 docgen 的两处（B7）：打完本包补丁后两个 marker 都还在，已核对。

## 二、新增或改名的 `.env` / `jdy2.conf` 键

没有新增 `jdy2.conf` 键。下面是各服务 `.env` 要有的键（键名都在计划 2.1 里，没有改名）：

| 服务 | 键 | 说明 |
|---|---|---|
| forms-service、workflow-service | `INTERNAL_SERVICE_TOKEN` | 来自 `JDY2_INTERNAL_SERVICE_TOKEN`。**必须写**，否则开关打开后全部拒绝 |
| forms-service、workflow-service | `INTERNAL_TOKEN_ENFORCE` | 来自 `JDY2_INTERNAL_TOKEN_ENFORCE`，默认 false |
| forms-service | `CRONTAB_TIMEOUT` | Z-187，建议 5。不写也行：代码里已经把它压到 8 秒以内 |

可选键（不写就用默认值，H 不需要处理，只在排障时用）：

- forms-service：`JDY2_BUSINESS_TIMEZONE`（默认 `Asia/Shanghai`）、`JDY2_FORM_PUSH_TIMEOUT_CAP`（默认 8，0 表示不设上限）、`JDY2_IDEMPOTENCY_STALE_SECONDS`（默认 120）
- workflow-service：`JDY2_APPROVAL_MAX_SYSTEM_IDS`（默认 200）、`JDY2_APPROVAL_START_LOCK_WAIT`（默认 5）
- 网关：`JDY2_FORMS_SCOPE_GUARD`（默认 on；写 `off` 会关掉 Z-018 的网关守卫，回到修复前的行为，只用于排障）

**不需要跑迁移**：

- 索引表的 `version` 列是第一次带 `expected_updated_at` 保存时按需加的（一条 `ALTER TABLE … ADD COLUMN … DEFAULT 0`，MySQL 8 是瞬时操作）。加不上就退回原来按 `updated_at` 比较的做法，不影响保存。计划里「由 H 加定点迁移」这一步可以省掉。
- 「写入中」状态用的是索引表已有的 `status` 列（新值 `writing`），没有新列。
- 公开建单的防重复键复用 docgen 已有的 `docgen_idempotency` 表（已有迁移）。表不存在时不拦，照常建单。

**需要 H 加一条 cron（建议）**：对账命令按企业执行，forms-service 自己不知道有哪些企业，要由脚本从企业库取 id 循环。

```
php artisan jdy2:forms-reconcile <企业id>            # 默认只报告
php artisan jdy2:forms-reconcile <企业id> --apply    # 实际处理第 1、2 类
```

建议先不带 `--apply` 跑几天看报告。第 3 类（已提交却没有审批实例的流程单）即使带 `--apply` 也只报告，要再加 `--revert-unstarted` 才会退回草稿：栏目如果是后来才改成流程表单的，之前的老数据本来就没有审批实例，不该被退回，所以要人看过报告再决定。

## 三、希望 `apply-overlay.sh` 增加的自检

1. forms-service `php artisan route:list --path=internal/jdy2` 里有 `definition-scope` 和 `approval-payload` 两条。**这条最重要**：网关的 Z-018 守卫问不到 `definition-scope` 时会拒绝所有表单实例接口（502），不会放行。
2. forms-service `php artisan list` 里有 `jdy2:forms-reconcile`。
3. `grep -c 'jdy2-audit:' newcube/services/forms-service/app/Domain/Forms/FormInstanceService.php` 等于 7；同一文件里 `jdy2-overlay: docgen readonly mode` 仍是 2 处。
4. `grep -c 'jdy2-audit:' newcube/services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php` 等于 3；`jdy2-overlay: initiator editable fields` 仍是 1 处。
5. 网关 `php artisan route:list -v --path=forms/instances` 的中间件列里有 `Jdy2FormsInstanceScope`；`--path=approval-flows` 里有 `Jdy2ApprovalFlowGuard`；`--path=approval-runtime/start` 里有 `Jdy2ApprovalStartGuard`。
6. forms-service、workflow-service 的 `.env` 里 `INTERNAL_SERVICE_TOKEN` 非空（只查有没有，不打印值）。

如果以后给这三个服务做 `route:cache`：必须在叠完 overlay 之后做。中间件是 Provider 启动后追加到路由上的，先缓存再叠会漏掉。

## 四、上线后会改变的行为

**立刻生效（没有开关）**

| 编号 | 变化 | 影响谁 |
|---|---|---|
| Z-018 | 表单实例接口（列表、查询、详情、增删改、子表行）的数据权限一律按 definition 真正所属的栏目算。请求里不带或带错 `system_id` / `column_id` 都会被网关改成真实值。 | **调用方不用改代码**。受影响的是以前靠「不带栏目」读写自己无权数据的调用：技能包脚本、`apps/yinhuan` 如果用的账号对目标栏目没有发布权限，现在会拿到空列表或 403。用管理员账号的不受影响。 |
| Z-021 | 审批流模板：写接口要求表单设计器维护权限且该应用在可搭建范围内；读接口要求对该应用有访问权。 | 现在以普通成员身份改审批流的人会 403。 |
| Z-022 | `POST /approval-runtime/start`：请求里的 `initiator_id`、`form_data`、`field_map`、`form_definition_id` 被丢弃，改用库里的真实数据；只能给自己创建、已提交、**从来没有审批记录**的单据发起；响应只回实例 id 和状态。 | 网页端不直接调它（已 grep `upstream/vueweb`、`overlay/vueweb`、`apps/`、`skills/`、各自研服务，只有一行调试日志提到它）。小程序源码不在本仓库，无法确认。 |
| Z-080 | 设计器两个数据源接口要求对目标应用有访问权（可访问或可搭建）。 | 对目标应用完全没有权限的成员会 403。 |
| Z-069 | 流水号的日期段和按日 / 月 / 年重置的周期按北京时间算。 | 上线后北京时间 0~8 点提交的单据编号日期变成当天；按日重置的计数器在北京时间 0 点归 1。上线当天计数会跳一次。 |
| Z-087 | 审批运行时接口传不存在的 `system_id` 返回 422，不再建表。 | 无正常调用受影响。 |
| Z-087 / Z-114 | 同一张单并发启流只会有一条在办审批；等锁超过 5 秒的那个请求启流失败。 | 无。 |
| Z-088 | 启流失败且确认审批那边没有在办实例时，单据退回草稿，响应里 `approval.reverted_to_draft = true`、`approval.message` 有提示语。问不到审批服务时保持原状。 | 提交人会看到单据回到草稿，可以再点提交。前端目前不认这个字段，见第六节给 G 的话。 |
| Z-088 | 建单顺序变成「索引行先占 `writing` → 写 Mongo → 转正」；索引分页的那个列表不显示 `writing` 的行。 | 正常情况下无感知。直接读索引表的脚本会多看到一个状态值。 |
| Z-130 | `system_ids` 超过 200 个返回 422。 | 企业应用数超过 200 的才会碰到。 |
| Z-187 | 表单提交后的消息推送超时上限 8 秒（原来线上 20 秒）。 | 消息中心响应超过 8 秒的推送会失败（和原来一样不重试）。 |

**新增的可选入参（不带时行为不变）**

| 接口 | 入参 | 不一致时 |
|---|---|---|
| `POST /forms/instances` | 请求头 `Idempotency-Key`（8~128 个可见字符） | 同键再来返回同一实例（200，`replayed: true`）；处理中 409 `IDEMPOTENCY_IN_PROGRESS` |
| `POST /forms/designer/definitions` | `base_definition_id` | 409 `DEFINITION_STALE`，带 `latest_definition_id` |
| `POST /approval-flows` | `expected_updated_at` | 409 `APPROVAL_FLOW_STALE`，带当前 `updated_at` |
| `GET /approval-runtime/tasks/mine`、`/instances/mine` | `page`、`per_page`（最大 200）、`omit_form_data` | 带了分页会多返回 `pagination` |

**受强制开关控制（`INTERNAL_TOKEN_ENFORCE`，默认 false）**

- 关：forms-service、workflow-service 收到没带 `X-Internal-Service-Token` 的请求只记一条 warning（事件名 `forms.internal_token_missing` / `workflow.internal_token_missing` 等，同一路径每分钟最多一条，不含口令值），请求照常处理。建单不带 `X-User-Id` 同样只记日志（`forms.missing_user_id`），仍然记在 5 号用户名下。
- 开：没带口令、口令不对、口令没配置，一律 401；三个建数据的入口不带 `X-User-Id` 返回 422，不再默认 5 号用户。
- **打开前**要确认日志里不再出现上面这些事件。已知要带口令的调用方：网关（A 已做）、forms → workflow（本包已做）、数据工厂 → forms（D）、docgen → forms / workflow、AI 发布器 → forms（E）。docgen 的 `/internal/docgen/*` 入口用它自己的口令，不受这个开关影响。

## 五、每个 Z 编号的处理结果

| 编号 | 结果 | 说明 |
|---|---|---|
| Z-018 | 已修 | 网关和 forms-service 两层都做了。 |
| Z-021 | 已修 | |
| Z-022 | 已修 | 保留了入口，没有删路由。 |
| Z-044 | 已修，待开开关 | 默认只记日志。 |
| Z-041（配合） | 已修，待开开关 | forms 的 `internal/forms/dashboard-query/*` 和其它路由一起受口令中间件管。 |
| Z-069 | 已修 | |
| Z-087 | 已修 | |
| Z-114 | 已修 | 后端部分。前端生成键归 G。 |
| Z-117 | 已修 | 后端部分。前端带 `base_definition_id` 归 G。定义表的 `version` 列仍然永远写 1，没有改成真实递增。 |
| Z-186 | 已修 | 后端部分。前端带 `expected_updated_at` 需要 G 跟进。 |
| Z-080 | 只做缓解 | 数据源接口加了应用授权；字段级权限需要产品方案。 |
| Z-088 | 只做缓解 | 写入顺序、失败补偿、对账命令、启流失败退草稿。没有上 Mongo 事务。更新和删除路径的顺序没有动。 |
| Z-115 | 只做缓解 | 整型版本让并发的两个请求只有一个能抢到。**没有做的**：版本号没有暴露给前端，前端仍然用 `expected_updated_at`，所以「先后两次保存落在同一秒」仍然分不出来；不带该参数的保存仍然不做检查；子表仍然是先删后插。 |
| Z-130 | 只做缓解 | 分页是查出结果后切的，省的是传输量，数据库那一侧的开销没有变；`hasTable` 没有加缓存；没有新增计数接口。 |
| Z-185 | 只做缓解 | 取号和建计数表的并发问题已修。**没有做的**：号仍然在写 Mongo 之前取，后续失败会跳号；流水号值本身没有唯一约束；索引表 `ensureMysqlIndexTable` 的建表竞态没有动。 |
| Z-187 | 只做缓解 | 只压了超时，没有做待推送表和重试。 |

主责 15 条：已修 9 条（其中 Z-044 待开开关），只做缓解 6 条，未修 0 条。配合 1 条已修。

## 六、需要别的包或主管配合的事

**给 G（前端）**

1. 表单提交：生成一次性 `Idempotency-Key` 头（Z-114）。网关已透传。
2. 设计器保存：带 `base_definition_id`，处理 409 `DEFINITION_STALE`（Z-117）。
3. 审批流设计器保存：带 `expected_updated_at`（打开时读到的该版本 `updated_at` 原样传回），处理 409 `APPROVAL_FLOW_STALE`（Z-186）。这条不在计划 2.3 的清单里，是本包新加的可选入参。
4. 首页待办：用 `page` / `per_page` / `omit_form_data=1`（Z-130）。
5. 提交响应里 `approval.reverted_to_draft === true` 时，把 `approval.message` 显示给用户。现在前端不认这个字段，用户会看到「提交成功」但单据其实在草稿里。**这条建议和后端同一次上线。**

**给 H**

- 第二节的 `.env` 键、对账 cron，第三节的自检。
- 计划里「新增版本列和状态列走 overlay 迁移」这一步不需要了，原因见第二节。

**给 D、E**：数据工厂、docgen、AI 发布器调 forms / workflow 时带 `X-Internal-Service-Token`，建数据时带 `X-User-Id`。没带之前不能打开强制开关。

**给 A / 主管，关于 Z-143（网关把遗留演示接口 404）**

- `forms/schemas*`、`flows/definitions`、`flows/instances`：在 `upstream/vueweb`、`overlay/vueweb`、`apps/`、`skills/` 和各自研服务里都没有搜到调用，前端不依赖。
- 唯一的调用方是上游的 `orchestration-service`（演示用的 `demoOrder`），它**直连** workflow-service 的 `/api/v1/flows/instances`，不经过网关，所以不受 A 的 404 影响。但它不带服务间口令：打开 `INTERNAL_TOKEN_ENFORCE` 之后这个演示接口会 401。网关上对应的入口是 `/orchestrate/demo-order`，是否一并关掉由 A 定。
- A 已经在网关统一带口令和透传 `Idempotency-Key`，本包原来写的同样两段已经删掉，没有重复。

**没法在本仓库确认的事**

- 小程序是否直接调 `approval-runtime/start`：源码不在仓库里。如果它调了并且依赖自带 `form_data`，现在会被服务端的真实数据替换（正常使用结果一致）；如果它给已有审批记录的单据再调一次，现在会 409。

## 七、验收

在服务器 `/tmp/jdy2-fix-C/` 做，已删除。

1. 干净上游 + overlay，`patch-upstream.mjs` 跑两遍：第一遍退出码 0，本包 22 处新打；第二遍退出码 0，本包 0 处新打。（第二遍显示 20 处「已打过」而不是 22，是因为 `store()` 的三处是一组，已打过时只记一次。）
2. `php -l`：本包新增和被本包改到的 42 个 PHP 文件全部通过。
3. 原有 marker：docgen 两处、发起人可改字段一处，都还在。
4. 冒烟脚本（不连真实库，用复制出来的 vendor 启动应用）：网关 61 项、forms-service 53 项、workflow-service 27 项，全部通过。覆盖各中间件的放行 / 拒绝分支、开关开和关、路由上确实挂了中间件且排在登录之后。
5. 端到端脚本：forms-service 52 项、workflow-service 18 项，全部通过。为了测 MySQL 和 Mongo 特有的语句，在 `/tmp/jdy2-fix-C/` 里临时起了一个一次性的 mysqld（只开套接字、不开网络）和一个 mongod（127.0.0.1:37017），**没有连线上的库**，测完已停掉并删除。覆盖：建单的写入顺序和失败补偿、流水号时区、8 进程并发取号（40 个号连续不重复）、8 进程并发启流（只有一条在办）、整型版本抢占、启流失败退草稿、对账命令三类数据、两个内部入口、定义基线校验、防重复键。

端到端测试发现并修掉了一个本包自己引入的问题：一开始建计数表只是「容忍表已存在」，但上游的建表是先 `CREATE TABLE` 再 `ALTER` 加唯一索引两条语句，并发时后到的请求会在唯一索引加上之前取号，结果 40 个号全是 0001。现在改成一条 `CREATE TABLE IF NOT EXISTS` 连唯一键一起建。

**没有验证的**

- 没有用真实账号在线上走一遍（红线不允许）。网关守卫是直接调用中间件、用假的下游响应测的，没有经过真实的登录中间件和 company-service。
- 应用隔离模式（`TENANT_APP_DB_ENABLED=true`）只做了代码走查，没有跑。线上现在是关的。
- 冒烟和端到端脚本没有进仓库（不在白名单里），在本机 `/private/tmp/claude-501/s/409559626670/scratchpad/smoke/` 和 `/private/tmp/claude-501/s/409559626670/scratchpad/verify.sh`，重启后可能被清掉。需要保留的话请主管指定位置。

## 八、追加（2026-12-06，主管追加的两件事）

**1. forms-service 发往 company-service 的请求带服务间口令**

- 改了 `overlay/newcube/services/forms-service/app/Providers/Jdy2FormsGuardServiceProvider.php`：原来只给发往 workflow-service 的请求带 `X-Internal-Service-Token`，现在 company-service（消息推送查成员的 `CompanyMemberClient`）也带。
- 口令读配置 `jdy2_audit.internal_token`（来自 `.env` 的 `INTERNAL_SERVICE_TOKEN`），为空不带。按「主机 + 端口」认目标，写法和 B 包 users / company 的 `Jdy2IdentityServiceProvider` 一致。
- 发往消息中心（crontab）的请求**没有带**：它是独立的消息引擎，用自己的 `Authorization`，不在计划 2.1 的口令范围里。如果 H 核对出它也要带，告诉我加一行即可。
- forms-service 里的出站请求一共四处，查过了：`WorkflowRuntimeClient`（workflow，带）、`CompanyMemberClient`（company，带）、`CrontabMessageClient` 和 `InvalidFormPushTaskStopper`（crontab，不带）。没有直连 users-service 的。
- workflow-service 没有任何出站 HTTP 请求（上游代码和本包 overlay 里都搜不到 `Http::`），不需要改。
- 没有新增 `.env` 键。

**2. 两遍计数差 2 处：是本包的，已修**

- 原因：`30-forms-workflow.mjs` 里 `FormInstanceService::store()` 的三处补丁是一组。第一遍三处各记一次「新打」，第二遍我只记了一次「已打过」，所以总数少 2。补丁本身两遍都是打全的，只是记账少了。
- 修法：第二遍对三处各记一次「已打过」。
- 修后带全部 patches.d 跑两遍：第一遍「新打 268、已打过 1」，第二遍「新打 0、已打过 269」，对得上。按文件分：本包两遍都是 22，`40-dataplane` 两遍都是 43，`70-frontend` 两遍都是 60。
- 第七节第 1 条里「第二遍显示 20 处已打过」的说法作废，现在是 22 处。

**这次的验收**（服务器 `/tmp/jdy2-fix-C/`，已删除）

- 干净上游两遍幂等应用，退出码都是 0，计数如上。
- `php -l` 42 个文件无错；docgen 两处、「发起人可改字段」一处原有 marker 都在。
- 冒烟：forms-service 56 项（比上次多 3 项：调 company 带口令、同主机不同端口不带、口令为空不带）、workflow-service 27 项、网关 61 项，全部通过。
- 端到端脚本（要临时起 MySQL 和 Mongo 的那两个）这次没有重跑：这次改的两处不在它们覆盖的路径上。

## 九、追加（2026-12-06，config:cache 兼容）

**改动**

- 新增 `overlay/newcube/backend/config/jdy2_forms.php`（主管划入本包白名单）：`scope_guard`，读 `.env` 的 `JDY2_FORMS_SCOPE_GUARD`，键名和缺省值不变（缺省 on，只有明确写 `off` 才关，写错的值按 on）。
- `overlay/newcube/backend/app/Providers/Jdy2FormsGuardServiceProvider.php`：删掉了 `register()` 里那一处 `env()`（本包网关侧唯一一处运行期 `env()`）。
- `overlay/newcube/backend/app/Http/Middleware/Jdy2FormsInstanceScope.php`：改读 `config('jdy2_forms.scope_guard')`，原来读的是 `config('atomic.jdy2_forms_scope_guard')`。
- 本包新增文件现在是 27 个。

**forms-service / workflow-service 的检查结果**：本包在这两个服务里的代码没有运行期 `env()`，开关和口令从一开始就放在各自的 `config/jdy2_audit.php` 里，不用改。同目录下 docgen 的 `DocgenFormsServiceProvider`（`DOCGEN_INTERNAL_TOKEN`）仍然是在 Provider 里 `env()`，开 `config:cache` 后口令会变成空、入口关闭；它不是本包的文件，没有动，请主管转给负责 docgen 的包。

**给 H**：改了 `JDY2_FORMS_SCOPE_GUARD` 之后，如果网关开了 `config:cache`，要重新缓存或 `optimize:clear` 才生效。

**验收**（服务器 `/tmp/jdy2-fix-C/`，一次性 `.env`，已删除）

- `config:cache` 前后读值一致：
  - 网关 `jdy2_forms`：不写键、`on`、`off`、写错的值四种情况，缓存前后分别是 true / true / false / true。
  - forms-service、workflow-service 的 `jdy2_audit`：不写键和全部写上两种情况，缓存前后逐项相同（口令只比了「空 / 已配置及长度」，没有打印值）。
  - 三个应用的 `config:cache` 都成功生成了缓存文件。
- 两遍幂等应用退出码都是 0（新打 268 / 已打过 269，本包两遍都是 22）；`php -l` 通过（含新增的配置文件）；原有 marker 都在。
- 冒烟：网关 61 项、forms-service 56 项、workflow-service 27 项，全部通过。冒烟是在没有配置缓存的状态下跑的。

## 十、第二轮（2026-12-06，依据 `audit/review/R1.md`～`R4.md`）

### 逐条处理结果

| 复核编号 | 结果 | 说明 |
|---|---|---|
| R3-01（阻断） | 已修 | 见下面「R3-01」。 |
| R3-06（应修） | 已修（后端） | 见下面「R3-06」。前端「启用后清空基线」的建议归 G，后端修了之后不做也不会再误报。 |
| docgen 口令读 `env()`（主管点名） | 已修 forms、workflow 两处 | company-service 那一处归 B。 |
| R3-17（建议） | 已修 | 取号时如果发现计数表没有唯一键（同一周期出现两行），直接报错让提交失败，不再悄悄发重号。上线自检仍建议 H 查一遍所有 `form_serial_sequences` 表都有 `uk_serial_seq_scope`。 |
| R3-12（建议） | 不修 | 网关问不到 forms-service 的 `definition-scope` 时回 502。复核建议的另一条路是「路由不存在的 404 临时放行」，那等于在这段时间里回到「不带栏目就不设限」，我没有采用。请 H 在上线手册里写明 forms-service 的 overlay 先于或同时于网关生效；真要应急可以用网关的 `JDY2_FORMS_SCOPE_GUARD=off`。 |
| R1-06（应修 · 上线条件） | 不改代码 | forms / workflow 的口令强制开关默认关是计划 2.1 的约定（先带后验）。打开条件见第四节。这次修 R3-01 之后，开关打开前「内部调用方是谁」仍然没有校验，这一点没有变。 |
| R3-11（建议） | 认为归 G / A | 开关打开后口令不一致时下游回 401、前端会把用户登出。本包这一侧的 401 是 `INTERNAL_TOKEN_REQUIRED`，前端或网关可以按这个 code 区分「服务间口令问题」和「登录失效」。本包没有改。 |
| R1-01～05、R1-07～13，R2 全部，R3-02～05、R3-07～10、R3-13～16、R3-18～20，R4 全部 | 不在本包白名单 | 逐条看过，没有落在 forms / workflow 或本包网关文件上的。 |

R1 表里 Z-018 的服务侧、Z-022 标的是「读码」：这次 Z-018 服务侧有了真正经过中间件的实测（见验收）；Z-022 仍然只有直接调用中间件的冒烟，没有经过真实登录。

### R3-01：栏目核对把 ai / docgen 的直连请求全部 403

改了 `Jdy2FormAccessColumnGuard.php` 和 `config/jdy2_audit.php`：

- 只核对「请求自己声明的栏目」：带了 `system_id` 或 `column_id` 的，带了的那个必须和 definition 的真实归属一致，否则 403。
- **两个都没带的请求放行**。这就是 ai-service、docgen-service 直连的形态：只带 `definition_id`，权限头是它们自己按这张定义算的，没有声明的栏目可核对。它们的权限头（`can_read`、创建人范围等）照常生效。
- 这类调用方「是谁」由服务间口令管：`INTERNAL_TOKEN_ENFORCE` 打开后，不带有效口令的请求在 `Jdy2InternalCallerGuard` 就被 401 了；企业来自它们显式给的 `X-Company-Id`。带有效口令但声明了别的栏目的请求仍然 403，口令不豁免不一致。
- 新增开关 `JDY2_FORM_ACCESS_COLUMN_GUARD`（forms-service `.env`，可选）：`enforce`（缺省）/ `log`（只记日志）/ `off`。写错的值按 `enforce`。H 不需要写这个键。

第一版为什么错：我把「带权限头但不带栏目」当成了越权形态，没有去看直连调用方的请求长什么样，冒烟也只测了网关形态。

### R3-06：启用另一个版本后保存原版本误报 409

复核报告说这条是子代理的静态结论，没有核实后端。我核实了：上游 `ApprovalFlowService::enable()` 在把原启用版本降为历史时确实同时刷新了它的 `updated_at`，而 Z-186 的保存校验比的正是这个值，所以误报成立。

修法：`30-forms-workflow.mjs` 新增 1 处锚点，降级时只改状态、不再改 `updated_at`。被启用的那个版本的 `updated_at` 照旧刷新。

副作用：被降为历史的版本，`updated_at` 不再反映「什么时候被降级的」。这个字段在审批流里只用于展示和这次的保存校验，没有搜到别的用途。

### docgen 口令

- 新增 `overlay/newcube/services/forms-service/config/docgen.php`、`overlay/newcube/services/workflow-service/config/docgen.php`，键 `internal_token`，读 `DOCGEN_INTERNAL_TOKEN`，键名和缺省值不变。
- `DocgenFormsServiceProvider.php`、`DocgenWorkflowServiceProvider.php` 删掉了 `register()` 里的 `env()`。`RequireDocgenToken` 本来就读 `config('docgen.internal_token')`，不用改。

### 这一轮改动的文件

- 新增 2 个：上面两个 `config/docgen.php`。
- 修改 7 个：`Jdy2FormAccessColumnGuard.php`、forms 的 `config/jdy2_audit.php`、`SerialCounter.php`、`DocgenFormsServiceProvider.php`、`DocgenWorkflowServiceProvider.php`、`30-forms-workflow.mjs`；被补丁新改到的上游文件 1 个（workflow 的 `ApprovalFlowService.php`）。
- 本包锚点从 22 处变成 23 处。

### 验收（服务器 `/tmp/jdy2-fix-C/`，已删除）

全部通过。

- 干净上游两遍幂等应用：退出码都是 0，第一遍新打 269 / 已打过 1，第二遍已打过 270；本包两遍都是 23。
- `php -l` 45 个文件无错；docgen 两处、「发起人可改字段」一处原有 marker 都在。
- 冒烟：forms-service 62 项、workflow-service 27 项、网关 61 项。
- 端到端：forms-service 62 项、workflow-service 21 项。和第一轮一样，在临时目录里起了一次性的 mysqld（只开套接字）和 mongod（127.0.0.1:37017），没有连线上的库，测完已停掉删除。
- **R3-01 按复核的复现方式补跑**。请求经过 forms-service 的 HTTP 内核和全部中间件，连的是真实的 MySQL / Mongo，没有用 `Http::fake`：

  ```
  200  docgen detail（只带 definition_id + mongo_instance_id）
  200  docgen listRecords（system() 权限头）
  200  ai-service 问数 scopedQuery
  200  ai-service 演示数据删除（Mongo 里确实标成 deleted）
  200  数据工厂（不带权限头）
  200  网关形态（带真实 system_id / column_id）
  403  权限按栏目 10 算、数据在栏目 9（Z-018 第二层仍然生效）
  403  带有效口令但声明了别的栏目
  401  强制开关打开后，不带口令的直连请求
  ```

- **R3-06 补跑**：启用 B 后 A 的 `updated_at` 不变，带启用前的读数保存 A 得到 200（原来 409）；A 的内容真的被改过之后，旧读数仍然 409。
- R3-17：在一张没有唯一键的计数表上取两次号，第二次报错，不返回重复的号。
- `config:cache` 前后读值一致：forms、workflow 的 `docgen.internal_token`（不写键 / 写了），forms 的 `access_column_guard`（不写键 / `log` / 写错的值）。缓存状态下实际发请求：forms 的 docgen 入口不带口令 403、口令错 403、口令对 422（过了口令，到了参数校验）；workflow 的不带口令 403、口令对 503（过了口令，测试环境没开租户模式）。

**没有验证的**：没有起真实的 ai-service、docgen-service 进程去调 forms-service，请求形状是照它们的客户端代码（`FormsClient.php`、`FormsQueryClient.php`、`TenantWriter.php`）手写的。
