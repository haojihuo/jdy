# F 包交接单（委托身份与委托单）

## 1. 做了什么

### partner-service（模块 `app/Modules/Delegation`，表前缀 `dlg_`）

**迁移与种子**
- 迁移 `2026_12_08_500001_create_delegation_tables.php`，共 14 张表：
  - 委托单 `dlg_delegations`，以及范围模板、系统、人员、会话、时间线 `dlg_events`；
  - 审计 `dlg_audit_logs`、数据变更账本 `dlg_data_changes`；
  - 提交、发布、设计锁 `dlg_design_locks`、进入码；
  - 作品 / 同意两张表只建表，留给二期。
- 种子 `DelegationSeeder`：
  - 4 个模板：T1 新建系统、T2 修改已有系统、T3 数据维护、T4 搭建+数据；
  - 17 个 `delegation.*` 通知模板，文案为 `{title}` / `{content}`，平台可改。

**`Support/`**
- `Status`：状态机跳转表，以及几个状态组：终态、伙伴干活区间、审核人试填区间、在途、可终止、可暂停、可回滚数据。
- `Scope`：范围规范化。
  - 操作里永远没有 export；勾了 create/update/delete 会自动补上 view。
  - 数据维护必须勾到栏目；没选 data 类型就不能给数据权限。
  - 敏感字段的打码规则名与网关 `Jdy2DelegationMasker` 一致，未知规则一律整段打码。

**`Services/`**
- `DelegationService`：所有动作都在这里。改状态只走 `transition()`，它会按跳转表校验，并用 `WHERE status=旧值` 做乐观锁、写时间线。
  - 企业侧：建 / 改草稿、发出、取消、暂停 / 恢复、终止、延期、改 AI 付款方（Z6）、重试沙箱、审核（通过 / 驳回）、发布预检、发布、全员上线、回滚发布、验收、审核人试填。
  - 伙伴侧：接受（指派人员、占用权益）、拒绝、换人、进入（一次性码）、进度、提交、撤回、申请终止。
  - 系统回调：会话上报、首次进入、沙箱状态轮询。
  - 公共收尾 `finalize()`：释放权益、解设计锁、收回授权、结清退出义务。
- `AccessSync`：把「此刻谁能进哪边」整组推给 users-service（授权 grants）和 company-service（影子成员）。
  - 失败时记 `access_sync_error`，定时任务按 `access_version ≠ access_synced_version` 重试。
- `DelegateContext`：H7 的 `delegate-context`。
- `DesignLocks`：`lock` / `unlock` / `isLocked` / `forceUnlock` / `activeFor`，供 G 调用。
- `DataChanges`：账本与逆序回滚。
- `AuditLogs`：ingest、查询、CSV 导出（防公式注入）、清理。
- `Upstream`：调 users / company / forms 的客户端。
- `SandboxBridge`：G 的 `SandboxGateway` 没绑定时，搭建类一律拒绝。
- `Cooperations`：读 D 的合作关系；D 不存在时按「无合作」处理（fail-closed）。
- `Timers`：定时规则。

**其他目录**
- `Listeners/PartnerLifecycleListener`：处理平台冻结 / 解冻、清退、身份终止 / 退出、退出申请（登记义务）、合作结束 / 冻结 / 解冻。
- `Console/DelegationTick` 与 `Schedule.php`：`delegation:tick` 每分钟跑；`--daily` 每天 03:30 跑，负责沙箱回收和审计清理。
- `DelegationServiceProvider`：配置合并为 `config('delegation.*')`、`DesignLocks` 单例、事件订阅、平台报表 `report('delegation')`。
- `Http/Controllers`：Customer、Workbench、Admin、Internal，加上公用的 `Concerns`。
- 路由 `routes/modules/delegation.php`：
  - 企业端 `/api/v1/partner/delegations/customer/**`，`partner.web`；
  - 伙伴端 `/api/v1/partner/delegations/workbench/**`，`partner.web`；
  - 平台端 `/api/v1/partner/admin/delegations/**`，`partner.admin`；
  - 内部 `/api/v1/internal/partner/{delegate-context, design-locks, audit/ingest, data-changes, data-changes/{id}, delegation-sessions}`，`partner.internal`。
- 测试 `tests/Modules/Delegation/**`：5 个测试类，加上 `DelegationTestCase` 和 `Fakes/`（假沙箱，以及 G 接口未交付时用的同签名占位接口）。

### 上游 overlay（由 F-SVC、F-GW、F-FE 三个分支完成）

**users-service**
- 授权 / 进入码 / 沙箱标记三张表（迁移 `2026_12_08_500001_*`）。
- `DelegateGrants`、`DelegateTokenPolicy`：委托 token 绝对 8 小时、空闲 30 分钟、单会话，撤销后由 /auth/me 判 401。
- `DelegateSessionReporter`。
- `Jdy2DelegationController`：exchange、exit、grants 增改 / 删除、issue-token、sandbox-companies。
- 钩子：/auth/me 带 delegate 块；ensure 遇到沙箱企业回 409。

**company-service**
- 影子成员表与 `DelegateMembers`，影子成员不占席位。
- `Jdy2DelegationScopeGuard`：按委托范围裁剪 effective-access、tree、designable，范围外回 403/404。
- 内部接口 delegate-members。

**forms-service**
- `Jdy2DelegationInstancesController`：restore / revert / soft-delete，供回滚用。
- 调用时必须同时带 `X-Partner-Internal-Token` 和 `X-Internal-Service-Token`。

**ai-service**
- 只改了 `BillingClient::send()`：入站带 `X-Delegate-Id` 时，把它透传给 /reserve、/commit，并在 body 里放 `payer_company_id`；不带时什么都不加。

**网关 backend**
- 中间件：
  - `Jdy2DelegationGuard`：白名单 / 黑名单、栏目 × 操作、导出禁止、敏感字段打码、批量删除阈值、变更前后镜像、审计 spool、写入 `jdy2_delegate` 属性。
  - `Jdy2DelegationDesignLock`：命中设计锁回 423。
  - `Jdy2DelegationMenu`：委托会话下裁剪 `users/menu`（api 组最外层）。
- `Jdy2DelegationAuthController`：exchange / exit。
- `Jdy2DelegationPartnerClient`、`Routes`、`Masker`、`AuditSpool`、`Files`（生产委托的 OSS 文件白名单）。
- 命令 `jdy2:delegation-audit-flush`。

**补丁**
- `overlay/patches.d/55-partner-delegation.mjs`：users / company / forms / backend 各注册一行 provider。
- `overlay/patches.d/78-partner-delegation-fe.mjs`：18 处锚点，marker 前缀 `jdy2-partner-F:`。

**前端 `overlay/vueweb/src`**
- 页面：`views/service-provider/delegations`、`views/partner-center/delegations`、`views/platform-manage/partner-delegations`、`views/delegate-enter`。
- `components/delegation/**`：委托模式外壳、横幅、水印、401/423 处理、会话存储。
- `service/api/partner-delegation.ts`、`typings/partner-delegation.d.ts`。

## 2. 测试与验证

所有测试都在服务器 `/tmp/jdy2-partner-F/*` 下跑，跑完已删除。vendor 用 `cp -a` 复制，再用 composer 补装 dev 依赖。全程没有动 /opt、/etc，没有重启服务，没有执行 git 命令。

**partner-service**
- `phpunit tests/Modules/Delegation`：26 个测试、358 个断言，全过。
- 全量 `phpunit`：173 个测试、1745 个断言，全过；5 个跳过，都是 A 的 MySQL 并发测试。
- 改动文件全部过了 `php -l`；`route:list` 能看到 46 条委托路由。

覆盖面：

| 方面 | 覆盖内容 |
|---|---|
| 隔离 | 跨企业 404；跨伙伴 404；客户普通成员 / admin 看不到、不能建；审核人只能看不能管；未指派的伙伴员工 404；草稿对伙伴不可见 |
| 委托会话 | 带 `X-Delegate-Id` 的请求调用客户端 / 伙伴端接口，一律 403 `DELEGATE_SESSION_FORBIDDEN` |
| 上下文 | 只对「客户企业 + 在册 + 角色能进这一侧 + 干活状态 + 未过期」返回 valid；其他企业、伙伴自己的企业、不在册、builder 进生产、缺参数一律无效 |
| 内部接口 | 无口令 403，网关口令也是 403 |
| 状态与撤销 | 暂停 / 提交 / 终止 / 访问到期 / 换人 / 伙伴冻结 / 清退之后，上下文立即无效，users 收到空授权或删除；恢复 / 驳回 / 回滚后重新授权 |
| 付款方 | 默认由伙伴企业付；改为客户付款后带上限，`scope_version` 加 1；审核人试填永远记在客户名下 |
| 范围 | export 被丢掉，view 自动补上，敏感字段规则统一 |
| 门槛与权益 | 无合作或合作已结束时发不出（412）；同时委托数超限 402；接受时幂等占用权益，进入终态后归还 |
| 非法跳转 | 一律 409；直接调 `transition()` 也会抛异常 |
| 回滚 | 逆序执行：c 恢复（状态还原成 draft）→ b 撤销新增（带版本）→ a 回到最早的前镜像（带最晚后镜像的 `updated_at`）；先增后删的什么都不做；失败的写不进回滚；冲突跳过、不覆盖；重复回滚幂等；终止后 14 天内可回滚，超期 409；终止后网关不能再登记变更 |
| 账本与审计 | 账本企业不符 403、不在册 403、request_id 幂等；审计 ingest 拒收别家企业、幂等去重；CSV 防公式注入 |
| 搭建流程 | 沙箱准备 → 就绪 → 授权只推沙箱企业 → 提交快照 → 审核人试填 → 审核通过 → 发布 → 解锁 → 全员上线 → 回滚后重新上锁 → 终止后解锁；准备失败后可重试；平台强制解锁、平台终止 |
| 生命周期 | 申请退出时登记 DELEGATION 义务，委托结束时结清；清退终止委托；合作结束终止该企业的单子，其他企业不受影响 |
| 定时 | 接受超时 → EXPIRED；访问到期 → 收回 |
| 其他 | 报表钩子 |

**users-service**（F-SVC）
- 16 个测试、136 个断言，全过。
- 覆盖：
  - 撤销 / 暂停 / 到期 / 空闲 30 分钟 / 绝对 8 小时之后，/auth/me 回 401；
  - 伙伴本人的 token 在 exchange 前后都能用；
  - 单会话；
  - 进入码一次性、过期失效、换人不能用；
  - 委托 token 不能改密、不能再 exchange；
  - SSO token 不能 exchange。

**company-service**
- 12 个测试、74 个断言，全过。
- 覆盖：范围裁剪、范围外系统回 403/404、影子成员不占席位、请求头与登记对不上回 403。

**forms-service**
- 4 个测试、22 个断言，全过。

**网关**（F-GW）
- `Jdy2DelegationGuardTest`：27 个测试、156 个断言，全过（第二轮补网关风险后）。
- 覆盖：范围外系统 / 栏目 / 企业被拦、导出被拦、打码、批量删除阈值、423、请求头剥离 / 注入；第二轮新增 6 个：设计锁未知时对委托 token / 有生效委托的企业 503、publish 与 access-members 加锁、data-sources 按栏目裁剪与 display-fields 按定义真实栏目校验、OSS 文件白名单、users/menu 裁剪（含中间件位于 api 组最外层）。

**全量回归里的老失败**
- users 19 个、company 14 个、forms 2 个、backend 17 个（第二轮在当前 /opt 副本上为 18 个，带不带 F 的 provider 逐条相同）。
- 拿掉 F 的 provider 后重跑，失败列表逐条相同，说明是原有问题，不是 F 引入的。

**补丁幂等**
- 55：第一遍 patched，第二遍 already。
- 在干净 clone 上跑全部补丁：118 处，第二遍 0 处新改。
- 78：第一遍 18 处，第二遍 18 处全部 already。

**前端**
- vite build 通过。
- vue-tsc 169 个错误（基线 168），F 的文件 0 错误；多出的 1 个在 J 的 `partner-routes.ts:24`（activeMenu 类型）。

**I.md 转达的 users 测试 `call()` 可见性冲突**
- 当前文件里的辅助方法已经叫 `req()`，无需再改。

## 3. 与契约 / 规格不一致的地方

1. **审计日志**：单表 `dlg_audit_logs` 加 `month` 列和索引，没有按月分表。量大时可以按 `month` 迁移拆表。
2. **users 的沙箱标记表**：名为 `jdy2_sandbox_company_marks`，规格写的是 `_companies_mark`。company-service 读 G 的 `jdy2_sandbox_companies` 表（`destroyed_at` 为空才算）；表不存在时一律回 409（fail-closed）。
3. **forms restore**：多了可选参数 `statuses{id: draft|submitted}`，用来还原删除前的状态。
4. **`jdy2_delegate` 属性**：由 `Jdy2DelegationGuard` 写入，因为 auth 中间件不是 F 的文件；在任何控制器执行之前一定已写好。字段比约定多 `delegation_no`、`payer_company_id`、`staff_role`。
5. **批量删除**：用「每张委托单、滚动一小时」计数，超过 `bulk_delete_confirm`（默认 50，0 表示关闭）后回 409。网关里没有「客户确认」流程，要放行就由企业在委托单上调大阈值。
6. **新增接口**：
   - 前端多用了 `GET workbench/{id}/staff` 和 `GET workbench/{id}/timeline`，已实现；
   - 企业端另有 `retry-prepare`、`GET {id}/data-changes` 返回的 `rollback_open`；
   - 平台端另有 `POST admin/delegations/{id}/resume`。
7. **列表形状**：时间线、人员、会话、提交、模板、可选服务商、候选人直接返回数组，因为前端用 `arr()` 取；分页列表返回 `{items, total}`。
8. **企业端权限**：
   - 「管理」= 企业角色在 `DELEGATION_CUSTOMER_ROLES`（默认只有 `super_admin`，宁紧勿松），或者是这张委托单的创建人；
   - 「查看」另外包括审核人；
   - 审核人最多 3 个，不填时默认是创建人。
9. **验收超时**：验收期（14 天）满了自动完成，完成 7 天后关闭。
10. **合作冻结与平台冻结**：两者都会暂停委托。合作冻结记 `paused_by=COOP`，平台冻结记 `FREEZE`；同一事件里 D 先把单子停成 COOP 的，会升级成 FREEZE，只有平台解冻才恢复。客户不能恢复这两种暂停。
11. **打码规则**：
    - `phone` 统一转成网关用的 `mobile`；
    - 前端范围编辑器传 `default`，后端按 `full`（整段打码）处理；
    - 前端目前没有逐字段选择打码规则的控件。

## 4. 需要别的包配合

### I（部署）

**迁移**
- users：`services/users-service/database/migrations/2026_12_08_500001_create_jdy2_delegation_tables.php`
- company：`services/company-service/database/migrations/2026_12_08_500001_create_jdy2_delegate_members_table.php`
- partner-service：`2026_12_08_500001_create_delegation_tables.php`，然后跑 `db:seed`（会调到 `DelegationSeeder`）。

**.env 键名**（只给键名）

| 服务 | 必填 | 可选 |
|---|---|---|
| partner-service | `JDY2_USERS_URL`、`JDY2_COMPANY_URL`、`JDY2_FORMS_URL`、`INTERNAL_SERVICE_TOKEN`、`PARTNER_DELEGATION_ENABLED`、`PARTNER_SANDBOX_ENABLED` | `DELEGATION_CUSTOMER_ROLES`、`DELEGATION_HTTP_TIMEOUT` |
| users | `PARTNER_SERVICE_URL`、`PARTNER_INTERNAL_TOKEN`、`INTERNAL_SERVICE_TOKEN` | `DELEGATE_TOKEN_MAX_HOURS`、`DELEGATE_TOKEN_IDLE_MINUTES` |
| company | `INTERNAL_SERVICE_TOKEN` | — |
| forms | `PARTNER_INTERNAL_TOKEN` | — |
| 网关 | `ATOMIC_PARTNER_URL`、`PARTNER_INTERNAL_TOKEN` | — |

users 和 company 没配 `INTERNAL_SERVICE_TOKEN` 时，委托内部接口一直是关的。

**定时任务**
- partner-service 的 `schedule:run` 必须在跑（`delegation:tick` 每分钟一次）。授权同步失败的重试依赖它。
- 网关如果没有 `schedule:run`，要加 `* * * * * php artisan jdy2:delegation-audit-flush`。
- spool 目录 `storage/app/jdy2-delegation-audit` 要对 fpm 可写。

**其他**
- 部署时跑补丁 55 和 78。
- 菜单注入三个 routeKey：`service-provider_delegations`、`partner-center_delegations`、`platform-manage_partner-delegations`。`delegate-enter` 不需要菜单。
- 委托会话下 `users/menu` 已由网关 `Jdy2DelegationMenu` 裁剪（Jdy2DelegationServiceProvider 在 booted 后 prepend 到 api 组最外层，晚于 InjectPartnerMenus 等注入）。I 无需额外处理，只要补丁 55 已打。

### G（沙箱）

1. 绑定 `App\Modules\Sandbox\Contracts\SandboxGateway`。没绑定时，搭建类委托在接受时返回 FEATURE_DISABLED 或 UPSTREAM，不会退化成在生产里搭。
2. `create` 成功后调 `DesignLocks::lock($delegationId, $customerCompanyId, $systemIds)`；返回值里的 `conflicts` 非空，表示该系统已被别的委托锁住。
3. 沙箱企业建好、销毁时分别调 users 的 `PUT` / `DELETE /api/v1/internal/jdy2/sandbox-companies/{id}`；表名保持 `jdy2_sandbox_companies`，并带 `destroyed_at` 列。
4. `status()` 的 `state` 按契约取值。F 在 PREPARING 时等 READY / FAILED，在 PUBLISHING 时等 PUBLISHED，或 FAILED / READY / ROLLED_BACK（视为发布失败）。
5. 审核页 `service-provider_delegation-review` 接收 `?id=&submission=`。

### H（billing）

- 只认带 `X-Delegate-Id` 的 `payer_company_id`，并经 `delegate-context` 核对（`valid` 为 true 才采信）。`used_points` 恒为 0，由 billing 自己统计。
- 「没有委托头时忽略 payer」的测试归 H；F 这边只保证 ai-service 不带头时不加 payer。

### J（前端）

- 修 `partner-routes.ts:24` 的 activeMenu 类型。

### E（评价）

- 验收后会建待办，跳 `service-provider_feedback?target=delegation:<id>`。

## 5. 安全假设与未覆盖路径（逐条）

### 假设：失效时以下机制必须同时成立

1. **网关剥离同名头**：网关会剥掉浏览器自带的 `X-Delegate-*`、`X-Real-User-Id`（`INBOUND_HEADERS`）。partner-service、ai-service、company-service 都相信这些头来自网关。
2. **ai-service 只听本机**：如果 ai-service 被直连，伪造 `X-Delegate-Id` 也只会让 billing 去 `delegate-context` 核对，核对不过就不改付款方。
3. **吊销不只靠一条路**，有三条：
   - users 的授权删除，加上 token 删除；
   - 网关 me-cache 15 秒；
   - 网关每 30 秒复核 `delegate-context`，`valid=false` 时立即 401，并作废 me-cache。

   `AccessSync` 推送失败时只记 `access_sync_error`，每分钟重试；在此期间仍由第 3 条兜底，所以最坏情况下 30 秒内生效。
4. **`delegate-context` 自带纵深检查**：直接读伙伴身份的 `PLATFORM_FROZEN` / `EXPELLED` 标记和 `EXITED` 状态，不依赖暂停事件是否已经处理到。
5. **委托 token 钉在企业上**：
   - 委托 token 固定在目标企业，网关按 token 改写 `X-Company-Id`；
   - 范围里填了别家企业的 system_id 也碰不到别家数据，因为上下文只在 `company_id` 等于客户企业或沙箱企业时有效；
   - 伙伴自己的企业对这个上下文永远无效，所以伙伴本人的 token 不会被当成委托处理。
6. **伙伴能指派的人有限**：只能是本伙伴企业 `pt_company_staff` 里有 `DELEGATE_STAFF` / `PARTNER_ADMIN` 角色的人，或者伙伴超管本人。不能把任意 user_id 塞进客户企业。
7. **进入码**：
   - 只把 sha256 哈希交给 users，本地也只存哈希，60 秒有效；
   - 一次性由 users 保证（已测）；
   - 码会短暂出现在 URL 里，前端拿到后立即 `replaceState` 抹掉。
8. **网关登记数据变更时的校验**：
   - 委托单必须在干活状态；
   - `company_id` 必须等于客户企业；
   - 写的人必须在册。
   拿不到账本 id 时网关拒绝这次写（fail-closed）。

### 未覆盖 / 已知风险

9. **网关：栏目级裁剪**。栏目的 tree / visible-tree 在网关里没有按栏目裁剪，靠 company-service 的 `X-Delegate-Id` 裁剪。
10. **网关：数据源（已补）**。生产委托下：
    - `data-sources` 必须带范围内 `system_id`，响应按栏目裁剪，只留 `column_id` 有 view 的行；没有 `column_id` 的行一律去掉。
    - `display-fields` 带 `definition_id` 时，以定义真实所属的系统 / 栏目为准，请求里另带的 system_id / column_id 与之不符就 403。不带时必须同时给 `system_id` 和 `column_id`，且该栏目有 view；参数不够判断一律 403。
    - 残余：如果上游以后在 data-sources 响应里换了栏目字段名，裁剪会把行全部去掉（宁缺不漏）。
11. **网关：文件（已补，按「见过才放」）**。生产委托下，`oss/files/{id}`、`/raw`、`/temporary-url`、`/thumbnails` 只放两类文件：本委托自己上传的（`POST oss/files` 响应 id），以及本委托在范围内读写表单实例时，响应里出现过的附件。名单按委托单放在网关缓存里，8 小时，最多 5000 个；不在名单里的回 403 `DELEGATION_SCOPE_DENIED`。
    - 残余 1：附件识别是启发式的（对象带 id 且带 url / name / size / mime 等字段，或字符串里出现 `/oss/files/{id}`）。识别漏掉的附件会打不开（误拒，不会多放）。
    - 残余 2：同一份响应里，如果非附件对象恰好带 id 加 name 之类的字段，它的 id 也会进名单。前提是这份响应本身已在范围内，且该 id 对应的文件仍须属于本企业（Jdy2OssGuard），所以影响仅限于「范围内记录里出现过的数字」。
    - 残余 3：缓存清空或过了 8 小时，要重新打开一次记录才能再看附件。沙箱委托不走这套名单（沙箱企业里只有克隆系统和样例数据）。
12. **网关：审批**。流程表单的提交依赖 `approval-runtime/start` 被拒；如果 `submit_mode=submit` 本身就会启动审批，这条路径没有拦。
13. **网关：effective-access**。影子成员调 `effective-access` 拿到 403 时，控制器会在转发前就返回 403，需要 company 按范围应答（F-SVC 已实现，但没有端到端测过）。
14. **网关：设计锁（已改为有条件 fail-closed）**。
    - partner-service 不可用时，先沿用最近一次成功拿到的锁列表（最长 24 小时）。
    - 连旧列表也没有时：当前请求是委托 token，或网关本地记着「该企业近 24 小时内有生效委托」（拿到过非空锁列表，或有过生产委托请求）→ 拦设计写操作，回 503 `DESIGN_LOCK_UNKNOWN`；普通企业照常放行，并记 warning。
    - 委托 token 的设计写也经过设计锁（以前直接跳过）。
    - `PUT system-apps/{sid}/columns/{cid}/publish`、`PUT system-apps/{sid}/access-members` 已纳入设计锁。
    - 老路由 `columns/{id}` 路径里没有系统号，又没带 `X-System-Id` 时：只要企业有任何一把锁就拒绝（不变）。
    - 残余：「有生效委托」的标记只在网关本地缓存里。网关缓存被清空，且 partner-service 恰好同时不可用时，普通员工的设计写仍会放行，直到 partner-service 恢复。
15. **网关：上下文缓存**。上下文缓存 30 秒，范围变更最多 30 秒后才生效。
16. **网关：审计丢失**。审计 spool 写失败只记错误日志，不阻断请求；后镜像写失败会进重试 spool。
17. **company-service**：
    - 客户管理员可以在组织界面编辑或移除影子成员。移除会让 token 失效；提权仍会被 ScopeGuard 和网关白名单拦住。
    - `DelegateMembers::replace` 中途遇到冲突（409 `MEMBER_ALREADY_IN_COMPANY`）时，前面已处理的成员会保留，即部分生效。
18. **沙箱隔离归 G**。沙箱里的影子成员是 super_admin（lead / builder），沙箱企业本身是否隔离由 G 负责。审核人在沙箱里试填时，AI 点数记在客户名下。
19. **ai-service 异步扣费**。排队或异步的 commit 拿不到入站请求头，委托归属会丢；沙箱场景由 H8 的沙箱别名兜住，生产里的数据维护委托这部分会记在客户名下。
20. **forms 回滚只测了单元层**。forms restore / revert 没有在真实 MySQL + Mongo 上端到端测过，只测了鉴权、校验，以及 partner 侧的调用形状和顺序。
    - 审批中的记录、带只读字段的记录，revert 可能失败，会逐条返回 failed，不会静默。
    - 同一实例「先改后删」只能恢复删除，记为 `PARTIAL_RESTORED_ONLY`，前面的修改不会回退。
21. **会话上报尽力而为**。users 上报会话失败不阻断；首次进入改由审计 ingest 兜底推进，会话列表可能缺几条。
22. **前端**：
    - XSS 能读到 sessionStorage 里的委托 token，风险与 localStorage 里的本人 token 同级；
    - `axios.create` 建的实例收不到 423 提示；
    - localforage 没有被重定向；
    - 水印和横幅只是威慑，真正的留痕靠后端审计。
23. **partner-service 的并发**。
    - 改状态有乐观锁，并发下只有一个成功。
    - 权益占用的 MySQL 真并发没有在本包测（A 的 acquire 已有并发测试）。
    - 进入码登记与本地写入不在同一个事务里：users 登记成功、本地写入失败时，码不会返回给前端，users 那边 60 秒后过期，无害。
24. **伙伴退出 / 合作结束时卡在 PUBLISHING 的单子**。这种单子终止不了，会记 warning 并补一次授权同步；伙伴在 PUBLISHING 状态本来就没有授权。发布结束后，需要平台在委托监管页手动终止。目前没有自动补终止。
25. **平台报表**。只按创建时间统计；接受率按「已发出」计算。
26. **网关：委托会话菜单裁剪只管「看得到」**。`Jdy2DelegationMenu` 按 routeKey 白名单裁剪：都保留 `home`、`cube`、`cube_*`；沙箱另加系统设计、审批流，以及按范围放的数据工厂和 `ai-*`。上游新增的菜单默认被裁掉，需要时加白名单；格式认不出时返回空菜单。真正的权限闸门仍是 `Jdy2DelegationGuard` 的接口白名单。
