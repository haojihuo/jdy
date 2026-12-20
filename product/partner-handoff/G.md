# G 包交接：安装器与沙箱

## 1. 做了什么（文件清单）

一共 131 个文件，全部是新建，没有改动别的包的文件。

### `packages/jdy-tenant-kit/`（33 个）

PHP 包，命名空间 `Jdy2\TenantKit`。

各组件：
- **Support**
  - `Canonical`：规范化与哈希。
  - `Ids`：号段规则。新对象 ≥ 1e9；伙伴影子成员 ≥ 9e9。
- **Store**
  - `Db`、`DocumentStore`
  - 两种实现：`Array`、`Mongo`。Mongo 实现克隆时保留 BSON 类型。
  - `TableNames`
- **Package / LogicalPackage**
  - 逻辑包格式 `jdy2-logical/1`。
  - 每个对象带哈希，整包带内容哈希；读回时校验，被改过的包拒绝使用。
- **Refs / RefRegistry**
  - 引用编码为 `{"$ref":"col:N"}`。
  - 同时做泄漏扫描和伙伴号段扫描。
- **Reader / TenantReader**
  - 只读导出以下对象：系统、栏目、表单（最新定义）、审批（active 版本）、打印模板、看板 / 聚合页（已发布定义）、发布范围。
- **Diff / DiffBuilder + FieldTypes**
  - 两方差异，字段按 code 对齐。
  - 删除的字段附带数据条数，默认处理方式为「隐藏」。
  - 字段类型变更按兼容矩阵判断。
- **Lint / Linter**，规则共 11 条：
  - 引用了伙伴号段成员
  - 不兼容的类型变更
  - 被删字段仍被引用（公式 / 设置 / 审批 / 打印 / 其他表单 / 看板）
  - 只读系统被改
  - 删除系统
  - 引用包外系统
  - 未解析的定义引用
  - 数据工厂引用
  - 发布范围被改
  - 流程表单没有审批流
- **Merge**
  - `ProductionWriter` 接口。
  - `ConflictDetector`：比较生产当前指纹与基线指纹。
  - `MergeApplier`：
    - 字段删除默认改为隐藏。
    - 冲突要逐个选「覆盖 / 跳过」，有未处理的冲突时一笔都不写。
    - 系统、栏目、表单是关键步骤，失败即停；其余步骤失败时整体记为 partial。
    - 补偿记录逐步回调，便于落库。
- **Snapshot**
  - `Rollbacker`：按补偿记录逆序执行；撤不回的项照实列出。
  - `SnapshotVerifier`
- **Clone / SandboxCloner**
  - 只支持 MySQL，按原 id 复制。
  - 组织镜像会脱敏，并覆盖沙箱里原有的组织表。
  - 自增起点抬到 1e9。
- **tests**
  - Unit：3 个文件，共 14 个用例。
  - `Loopback/loopback.php`：在服务器临时库上跑完整回环。
  - `Loopback/real_clone_check.php`：只读生产，克隆到临时库后逐对象比对。
  - Support：`EmulatedWriter` / `Fixture` / `SqliteTenant`。

### `installer-service/`（57 个）

Laravel 11，端口 9227。

- **任务表**：`installer_tasks`、`installer_task_logs`（迁移 `2026_12_08_000001`）。
- **四种任务**：
  - `SandboxCloneHandler`：调授权助手 → 克隆 → 生产读出与沙箱读出全量比对 → 生成基线包。
  - `DelegationSnapshotHandler`：生成差异、lint，以及配额需求 `quota`。
  - `DelegationPublishHandler`：
    - 先复查 lint，再拍 `pre_publish` 快照，然后 MergeApplier 经 HTTP 写生产。
    - 补偿记录每一步都落库。
    - 失败时自动回滚，任务状态为 `COMPENSATED` 或 `COMPENSATE_INCOMPLETE`。
    - 审核人平台账号按生产 `iam_user.user_id` 换成企业成员 id。
  - `DelegationRollbackHandler`：逆序补偿后，再与 `pre_publish` 快照逐对象比对。
- **TaskRunner**
- **`installer:work`**：
  - 单实例，用 `storage/framework/installer-work.lock` 文件锁。
  - 被杀后留下的 RUNNING 任务按类型补偿：发布任务按已落库的补偿记录自动回滚。
- **接口**：都在 `/api/v1/internal/installer/` 下，要求头 `X-Installer-Internal-Token`；口令没配置时一律 403。

  | 方法 | 路径 | 说明 |
  |---|---|---|
  | POST | `tasks` | 幂等键 `idempotency_key`；`run_now` 只对 snapshot 有效 |
  | GET | `tasks` | |
  | GET | `tasks/{id}?after_seq=` | |
  | POST | `tasks/{id}/cancel` | 只能取消 PENDING |
  | GET | `tasks/{id}/artifacts/{name}` | |
  | POST | `precheck` | 只读，同步返回冲突与 blocking lint |

- **生产写口**：`HttpProductionWriter`，只调 company / forms / workflow / print 的服务接口。
- **其他**：
  - `SandboxGrant` 调授权助手。
  - `PackageStore`：逻辑包存本机 `storage/app/private/packages`，读取时校验路径和哈希。
  - `composer.lock` 已在服务器生成，依赖版本与 billing 同（Laravel 11.50 / phpunit 11.5）。

### company-service overlay（8 个，加补丁 56）

- 迁移 `2026_12_08_600001`：中心库表 `jdy2_sandbox_companies`，字段为
  - `company_id` 唯一
  - `parent_company_id`
  - `delegation_id`
  - `delegation_no`
  - `status`
  - `error`
  - `expires_at`
  - `destroyed_at`
- `Jdy2SandboxCompaniesController`：
  - `POST /api/v1/internal/jdy2/sandbox-companies`
    - 按委托单幂等。
    - 先写登记行，再复用 `ProvisionDatabaseService` 建库。
    - 不建订阅。
    - 关掉菜单：组织、管理员权限、认证、消息推送、二维码。
  - `DELETE …/{id}`
    - 只删登记在册的沙箱，且库名必须等于「前缀 + id」。
    - 删 MySQL 库和 Mongo 库，再写 `destroyed_at`。
- `Jdy2SandboxGuard`（全局中间件）：
  - 沙箱企业的写接口一律 403 `SANDBOX_ORG_READONLY`，覆盖 org / admin-perm / member-menu-grants / weixin / company-cert / 企业资料。
  - 平台客户列表和套餐计数排除沙箱。
  - 对沙箱企业改套餐、延期、停用、签合同一律 403。
- 其余文件：
  - `Jdy2SandboxInternalToken`：无条件校验 `X-Internal-Service-Token`。
  - `SandboxCompanies` 判定类。
  - `SandboxDatabases`：删库。
  - `Jdy2SandboxServiceProvider`
  - 测试 `Jdy2SandboxCompanyTest`
- `overlay/patches.d/56-partner-sandbox.mjs`：在 company-service 的 `providers.php` 加 1 行，锚在 20-identity 插入的那一行之后，带 marker，幂等。

### partner-service `Sandbox` 模块（18 个）

- **契约接口**：`Contracts/SandboxGateway`，签名逐字照抄契约。
- **`SandboxService`**（接口实现）：
  - 在容器里用 scoped 绑定 `SandboxGateway`。
  - `create` 的顺序：
    1. `DesignLocks::lock`
    2. company-service 建沙箱企业
    3. users-service `PUT /api/v1/internal/jdy2/sandbox-companies/{id}`（F 的沙箱标记）
    4. billing H8 `PUT /internal/billing/sandbox-companies`
    5. installer `sandbox_clone`
  - `destroy`：删企业，删 billing 别名，在 users 侧去标记。
- **`Upstreams`**：installer / company / users / billing 四个出站。
- **`Support/Access`**：权限判定，规则见下面「接口」一节。
- **接口**：
  - 企业端 / 伙伴端（`partner.web`），前缀 `/api/v1/partner/sandbox/`：
    - `delegations/{id}/status`
    - `…/submissions/{sid}/review`、`review/refresh`、`precheck`、`publish`
    - `publishes/latest`
    - `rollback`
    - `tasks/{taskId}`
    - 权限：
      - 客户超管可以看、发布、回滚。
      - 审核人和伙伴参与员工只能看。
      - 委托会话一律 403。
      - 不相干的企业返回 404。
    - 发布和回滚经 F 的 `DelegationService` 走状态机。
  - 平台端（`partner.admin`），前缀 `/api/v1/partner/admin/sandbox/`：
    - `sandboxes`
    - `sandboxes/{id}`
    - `sandboxes/{id}/sync`
    - `sandboxes/{id}/destroy`：走双人审核 `SANDBOX_DESTROY`。
    - `tasks/{id}`
- **退出义务**：`ExitObligationListener` 监听 `membership.exit_requested`，对在途的发布或回滚登记义务 `SANDBOX` / `sbx:pub:{id}`；任务结束时结清。
- **定时任务**：`sandbox:tick` 每分钟跑：
  - 同步克隆 / 发布 / 回滚任务。
  - 补登 billing 别名。
  - 委托结束满 30 天的沙箱自动销毁。
- **事件**：`sandbox.ready / published / publish_failed / rolled_back / rollback_incomplete / destroyed`。
- **迁移** `2026_12_08_600001`：`sbx_sandboxes`、`sbx_reviews`、`sbx_publishes`。
- **路由**：`routes/modules/sandbox.php`。
- **测试**：`tests/Modules/Sandbox`。

### 前端（15 个）

- `typings/partner-sandbox.d.ts`
- `service/api/partner-sandbox.ts`
- `views/service-provider/delegation-review/`：`index.vue`、`routes.ts`，以及 `modules/` 下的差异树、节点详情、lint、发布对话框、任务进度、发布报告。

## 2. 怎么验证的

只在服务器 `/tmp/jdy2-partner-G/` 里跑，已删除。临时库只用了以下几个，跑完都已删除，现在没有残留的 `jdy2_tmp%` 库：
- `jdy2_tmp_partner_g_prod` / `_sbx` / `_real`，以及同名的 Mongo 库
- `jdy2_tmp_partner_G`

| 项目 | 结果 |
|---|---|
| kit 单测 | 14 个 / 101 断言，全过 |
| 回环 loopback（临时库，结构照 `jdy2_company_1`） | 13 个对象克隆后哈希全一致 → 差异 → 合并 10 项 → 重新导出与预期一致 → 回滚 8 步 → 整包哈希等于发布前快照 |
| 真实数据克隆比对（只读生产） | company 1：6 个系统 757 个对象，0 不一致，8 秒；company 2：3 个系统 464 个对象，0 不一致 |
| installer-service phpunit | 16 个 / 133 断言，全过 |
| company-service overlay | 本包 5 个 / 64 断言，全过 |
| partner-service 全量 | 208 个全过，跳过 5 个（含本包的 2 个并发用例）；`tests/Modules/Sandbox` 16 个 / 140 断言 |
| 并发（MySQL 临时库 `jdy2_tmp_partner_G`，6 进程） | 同时 create 只执行一次；同时 publish 只产生一条发布 |
| 前端 | vue-tsc 168 个错误，等于基线；vite build 通过 |

各项测试覆盖的内容：
- **installer-service**：
  - 无口令 / 错口令 / 口令未配置都 403；带口令访问 `tasks/0` 得 404。
  - 校验、幂等重放、`after_seq` 增量日志、只能取消 PENDING。
  - worker 单实例；异常走 recover；被杀后补偿。
  - 提交 → 发布 → 回滚整条链与快照逐对象比对。
  - 关键步骤失败自动 COMPENSATED。
  - worker 被杀时按已落库的补偿记录回滚。
  - lint error 挡住发布；包被篡改时拒绝。
  - 冲突未处理时一笔都不写，选「跳过」后可以发布。
  - 灰度审核人从平台账号换成成员 id。
- **company-service overlay**：
  - 口令；建沙箱幂等、不建订阅。
  - 非沙箱绝不删库；销毁幂等。
  - 组织写接口关闭只对沙箱生效。
  - 平台列表和计数排除沙箱，平台对沙箱的写操作 403。
  - company-service 全量对比：失败 14 个，与不装本包时一致，都是上游原有的失败。
- **partner-service**：
  - 开关；编排顺序；幂等；失败后重试换新的幂等键。
  - 设计锁冲突、上游故障时不克隆。
  - 状态机：发布前不能回滚、在途时不能再次发布 / 预检 / 销毁、只能回滚一次。
  - 预检的冲突与配额；暂存的发布选项会合并进发布。
  - 发布失败后回到 READY；snapshot 先返回 pending，读取时补齐。
  - 销毁清理三方，且幂等；30 天到期回收。
  - 退出义务的登记与结清。
  - 接口权限：无网关口令 403、跨企业 404、普通成员 403、伙伴不能发布、委托会话 403、非平台管理员 403。
  - 双人审核：同一人审批得 409 `DUAL_REVIEW_REQUIRED`，另一人审批后才执行。

## 3. 与契约不一致及理由

1. **设计锁在克隆前上，不是「create 成功后」**。克隆前先锁，基线才等于生产；锁有冲突时直接返回 409 `DESIGN_LOCK_CONFLICT`，不建企业、不克隆。
2. **`status()` 发布失败后返回 `READY` + `error`，不是 `FAILED`**。沙箱本身还能用，F 已经把「PUBLISHING 之后变成 READY」当作发布失败处理。`FAILED` 只用于建沙箱失败。
3. **`snapshotForReview` 是同步调用**，靠 installer 的 `run_now` 只读执行。如果在 90 秒内没跑完，返回 `summary.pending=true`，审核页读取时再补齐。因此 F 落库的 `lint_json` / `summary_json` 可能是空的，审核页以 G 的 review 接口为准。
4. **新增错误码**：`DESIGN_LOCK_CONFLICT`（409）、`SANDBOX_SNAPSHOT_FAILED`（502）、`NOT_FOUND`（404）；company-service 侧 `SANDBOX_ORG_READONLY`、`NOT_A_SANDBOX`。
5. **数据工厂数据流不迁移**（P5 §3.3 第 8 步）。installer 账号读不到中心库的数据工厂，id 也不保真。看板保留生产的数据流 id，lint 给 `DATAFACTORY_REF` 警告。
6. **以下对象一期不覆盖**：
   - AI 小工具：ai-service 本期不改，列入「上线后配置清单」。
   - 样例数据：克隆时只写一条日志警告，不复制数据。
   - 消息推送、二维码、单据转换、自定义页面：P5 Q13 已定一期不进沙箱，沙箱菜单已关闭。
   - 以下改动不合并：系统图标、栏目排序、栏目类型变更、打印模板的 `is_default`、发布范围（跳过并在报告里列出）。
   - 打印模板删除后回滚：会重建，但得到新 id。
7. **逻辑包存 installer 本机，不放 oss**。oss 的越权问题修好之前不放。
8. **委托单状态由 F 改**。G 的 `publish` / `rollback` 接口经 F 的 `DelegationService` 调用。F 只透传 `hidden_fields_mode` / `gray_release`，逐字段覆盖和冲突处理由 G 先暂存在 `sbx_reviews`，再合并进去。

## 4. 需要别的包配合

### I（部署）

- **installer `.env`**：
  - 25 现在没写 `MONGODB_URI`、`TENANT_FORMS_PER_APP`、`TENANT_PRINT_PER_APP`。代码默认值是 `mongodb://127.0.0.1:27017` / `false` / `true`，与本服务器一致；请在 25 里显式写上。
  - 另有可选键：`INSTALLER_WORKER_MAX_SECONDS`、`INSTALLER_STALE_SECONDS`、`INSTALLER_UPSTREAM_TIMEOUT`。
- **与 25 已核对一致**：
  - 路由 `/api/v1/internal/installer/tasks/0`：带口令 404，不带 403。
  - 命令 `installer:work`。
  - composer path 仓库 `../packages/jdy-tenant-kit`，对应 `/opt/jdy2/packages`。
  - 授权助手的调用方式与退出码 2 / 3。
- **installer 有自己的一把进程内锁**（`storage/framework/installer-work.lock`），与 cron 外层的 `run/installer-work.lock` 并存，不冲突。
- **partner-service `.env.example`**（A 的文件）请补可选键：`SANDBOX_COMPANY_TIMEOUT`、`SANDBOX_INSTALLER_TIMEOUT`、`SANDBOX_SNAPSHOT_TIMEOUT`。必需的 `INSTALLER_URL` / `INSTALLER_INTERNAL_TOKEN` / `JDY2_USERS_URL` / `JDY2_COMPANY_URL` / `INTERNAL_SERVICE_TOKEN`，24 已经写了。
- **部署时跑补丁 56**，并跑 company-service 的 migrate。
- **销毁沙箱后 `jdy2_installer_rw` 的库授权不会撤销**：库已删，id 也不复用，风险低。如需撤销，建议授权助手在库不存在时也允许 `revoke`，或由 25 定期清理。

### F（委托）

- 已按 F.md 接入：绑定 `SandboxGateway`、调用 `DesignLocks::lock`、users-service 沙箱标记的 PUT / DELETE；中心库表名仍为 `jdy2_sandbox_companies`，带 `destroyed_at`。
- **克隆会用客户组织镜像整表覆盖沙箱的 `org_dept` / `iam_user` / `org_user_dept`**。F 给沙箱加影子成员（≥ 9e9）必须在 `status=READY` 之后，也就是 `syncSandboxState` 转 READY 时的 `access->touch`。现有顺序正好满足，请不要提前。
- **G 会更新 `dlg_delegations.sandbox_destroyed_at` 和 `sandbox_state`**（destroy 时）。

### 路由聚合（I / J）

- 把前端 `delegationReviewRoutePatches`（在 `views/service-provider/delegation-review/routes.ts`）聚合进 router 的 `moduleRoutePatches`，做法同 `planCenterRoutePatches`。
- `activeMenu` 设为 `service-provider_delegations`。

### H（billing）

- 已按 H8 调用。`delegation_id` 以字符串传。
- 预检调用 `/internal/billing/check` 时传 `strict=false`，计量项是 `max_cube_systems`（新系统数）和 `max_forms_per_system`（发布后该系统的表单数）。billing 不可用时预检不放行。

### A

- `.env.example` 补键（见上）。
- 报表 `delegation` 由 F 挂，G 不另挂。

## 5. 已知问题

- **回滚不完整**：上游没有删除打印模板 / 删除定义的接口，回滚撤不掉的项记为 `ROLLBACK_INCOMPLETE`，并在报告里逐条列出，需要平台人工清理。目前没有清理队列页面，只能在平台端沙箱详情里看到。
- **`COMPENSATE_INCOMPLETE`**：发布失败且自动回滚也不完整时，生产会留下部分改动。G 把沙箱置为 READY 并给出明确的 error，F 显示为发布失败，需要人工处理。
- **没找到审核人成员时**：灰度发布但生产里找不到审核人的企业成员，新栏目按上游默认发布范围处理，任务日志里有警告。
- **`installer:work` 要等 cron**：发布要等下一分钟的 cron 才开始；只有 snapshot 是立即执行。
- **company-service 的沙箱判定**：缓存 60 秒，查不到登记表时放行，等于上游原样行为。沙箱企业只开了 CUBE 系统、系统设置、数据工厂等菜单；由于菜单在租户库，克隆不会覆盖它。
- **测试与回环的局限**：
  - `HttpProductionWriter` 的各个上游写接口路径已按上游路由核对，但没有在线上对真实服务跑过一次发布。回环用的是 `EmulatedWriter`（同语义直接写临时库）。**第二批打开 `PARTNER_SANDBOX_ENABLED` 前，建议用一家测试企业做一次真实的发布 → 回滚。**
  - 生产写入时 `X-User-Id` 用的是发布人，也就是客户超管的平台账号。company-service 栏目写接口挂了 `EnsureFormDesignerMaintainEdit`，所以必须是有设计权限的人发布。发布直接调各服务、不经网关，因此不会被设计锁的 423 拦住，这是有意的。
- 沙箱 oss 图片没有复制，打印模板里的图片仍指向生产 oss 的 id。
- **partner-service 全量测试有偶发失败**：有一次全量跑出现 4 个 Score 用例失败，单独跑和复跑都通过，与本包无关，疑似时间相关。
