# XB2 交接单：RB2 复核修复（委托与沙箱第二批，2026-12-07）

约定执行情况：
- 没执行改变 git 状态的命令。
- 没改 `/opt/jdy2`、`/etc`，没重启服务，没写线上库，没跑 `server/*.sh` 的写操作（28 只在 `/tmp` 副本里跑 check 和 `--dry-run`）。
- 服务器只用了 `/tmp/jdy2-b2-XB2/`，以及临时库 `jdy2_tmp_b2_XB2`、`jdy2_tmp_b2_XB2_partner`。目录和两个库都已删除，剩 0 个。
- 没写入、也没打印任何密钥值。
- 市场相关的文件一个都没改：`installer-service/app/Market/**`、market-service、partner 的 MarketListing / MarketFulfil。
- `LaneRegistry` 的签名没变。

## 1. RB2 逐条结论

| RB2 | 结论 | 怎么修的 / 理由 |
|---|---|---|
| P1-1 企业写锁竞态 | 已修 | **领取改成一个事务**（`TaskRunner::claim`，MySQL 下用 READ COMMITTED）：<br>• 先 `FOR UPDATE` 锁住任务行，确认它仍是 PENDING；<br>• 再 `FOR UPDATE` 读企业锁行。没有锁行就 `insertOrIgnore`，只有插入了 1 行才算拿到；<br>• 锁行持有者是自己 → 直接拿到；<br>• 持有者还没进入终态（PENDING 也算）→ 拿不到；<br>• 持有者已结束，或任务行已不存在 → 用 `where task_id = 旧持有者` 条件更新接手；<br>• 最后条件更新任务为 RUNNING。<br>**按 task_id 认持有者**：`unlockCompany` 只删 `task_id = 自己` 的那一行，删掉了 claim 里那次不看持有者的解锁。<br>**并发冲突**：1205 / 1213 当作「没领到」，记 info 日志后返回 false。 |
| P1-2 撤销口只认共享口令 | 已修 | **专用口令**：installer 调 company / forms / print 三个撤销口时，只带新的 `X-Installer-Undo-Token`（`.env` 键 `INSTALLER_UNDO_TOKEN`），外加 `X-Service-Name=installer-service`，不再带 `X-Internal-Service-Token`。三个服务的中间件只认这个口令，没配置时整组关闭（403），每次调用（包括被拒的）都记审计日志。<br>**部署**：口令由 25 号脚本的 `ensure_conf_secret JDY2_INSTALLER_UNDO_TOKEN` 生成，25 号脚本写 installer 的 `.env`，apply-overlay 写另外三个服务的 `.env`。`partner_b2_selfcheck` 和 28 的 `S3.UNDOTOK` 都核对四份 `.env` 一致且非空，不打印口令值。<br>**只撤登记过的对象**：`HttpProductionWriter::limitUndoTo(journal)` 只放行本次发布 journal 里登记过的定义 / 打印模板 / 发布配置，其它的直接返回 403、不发请求。<br>• 发布失败时的自动回滚、`recover`、`delegation_rollback` 都按 journal 限定；<br>• `residual_cleanup` 只执行「本企业（同一委托）某个 `delegation_publish` 任务 journal 里确实有」的条目，其余返回 ok=false、不执行。<br>**forms 附加限制**：forms 删定义只允许删该栏目最新的一版（否则 409 `DEFINITION_NOT_LATEST`）。 |
| P1-3 残留重试 / 放弃回滚不核对生产现状 | 已修 | **记录发布写入的范围**：kit 发布 `form_published` 时，在 journal 里记下 `new_scopes`（读回生产实际写入的发布范围）。<br>**撤销前先核对**（`Rollbacker`）：<br>• 发布配置：现状 ≠ `new_scopes` → 判为「企业之后改过发布范围」，不删，进残留；<br>• 审批流：当前启用版本 ≠ 发布时启用的版本 → 不改回；<br>• 页面：当前发布版本 ≠ 发布时的版本 → 不改回；<br>• 已经撤过的条目再执行 → 幂等返回「无需处理」。<br>**严格模式**（残留重试，以及 partner `rollbackAbandoned` 下发的 `strict: true`）：<br>• 第二批之前的旧条目没有 `new_scopes`、核对不了 → 不动，进残留；<br>• 新建栏目里已有数据 → 不软删，进残留。<br>• 企业自己发起的回滚是非严格模式，保持原行为。 |
| P1-4 系统发起的 WALLET_REFUND 实际一人审 | 已修 | 在 `DualReview::approve` 里统一处理**所有** `requested_by=0` 的资金审核单：<br>• 第一位资金岗审核人批准，只用条件更新记下 `first_reviewed_by`（新迁移 `2026_12_09_600002`），单子仍是 PENDING，并写审计 `dual_review.first_approve`；<br>• 同一人再批 → 409 `DUAL_REVIEW_REQUIRED`；<br>• 另一位不同的资金岗成员批准才执行。<br>另外，`assertPostStaffed` 对资金动作一律要求岗内至少 2 人。 |
| P2-1 新旧 worker 交接窗口 | 已修 | 新代码的 cron 兜底 worker 拿到 LEGACY 锁后，再拿一把 `GEN2` 锁。<br>`--lane` worker 启动时先探测：LEGACY 被别人持有、但 GEN2 没人持有，说明升级前的旧 worker 还在跑，这时直接退出，等它结束后由 cron 接手。 |
| P2-2 `grep -q` + pipefail | 已修 | 修了 apply-overlay 里 704 行的那处，以及另外 4 处 `… \| grep -q`。<br>同样的写法在 04、07、10、11、16、17、23、24、25、28、harden.sh 里都改成了 `\| grep … >/dev/null`。<br>扫描 `server/` 全部脚本，已经没有管道后面接 `grep -q` 的地方；读文件用的 `grep -q 文件` 不受影响，没改。 |
| P2-3 ShadowMemberGuard 覆盖面 | 已修（import 部分是保守处理） | **菜单授权**：`PUT member-menu-grants/{iam}` 的目标是影子成员时，返回 409。<br>**导入**：`POST org/members/import` 不再整个放行：<br>• 企业有影子成员、且其中有已软删的，直接拒绝。import 按手机号处理已有成员，可能把软删的影子成员恢复回来。这一点没逐行核实，所以保守拒绝；<br>• 其余情况在导入前后各取一次影子成员的级别、部门、删除状态。有变化就记 `Log::error('jdy2.delegation.shadow_import_changed')`，供人工核对。<br>RB2 提到的 `keepShadowAccess` 把到期未清理的影子行也算作有权限：**接受**。实际权限仍以委托 token 为准，到期的行由清理任务删掉。 |
| P2-4 「先改后删」revert 覆盖客户修改 | 已修 | `DataChanges::rollback` 在回滚前逐组检查账本链：每一条的后镜像 `updated_at` 必须等于下一条的前镜像 `updated_at`。<br>• 不相等（`CHANGED_BETWEEN`）或缺了时间戳（`CHAIN_UNVERIFIABLE`）→ 整组判为 skipped，不动生产，留在回滚结果里待人工确认；<br>• 纯 update 的链和「先改后删」的链都走这一步检查。 |
| P2-5 forms 删定义只查实例引用 | 后续 | datafactory 的数据源注册在另一个服务里，要新增一个跨服务只读接口。<br>本批已经把可删范围收窄到「本次发布登记过、且是该栏目最新一版」的定义，大部分风险已经覆盖。 |
| P2-6 `undoPublish` 把空 scopes 当成没有配置 | 接受 / 后续 | 「有配置行、但范围为空」是小概率状态，RB2 也这么判断。<br>本批核对和幂等判断用的都是规范化后的范围。要区分「空」和「没有」，得改 kit 快照格式，留到后续。 |
| P2-7 ActiveStore 读写不加锁 | 已修 | 用单独的 `c<id>.lock`：写入方拿 `LOCK_EX`，读取方拿 `LOCK_SH`。<br>写入先写临时文件再 `rename` 替换，读取方不会再看到空文件或只写了一半的文件。 |
| P2-8 GatewaySignal 把访问到期当终态 | 后续 | 改的是 partner Delegation 的状态信号，要和设计锁的解锁时机一起联调。<br>现在还有「最后一次成功的锁清单副本」兜底，影响有限。 |
| P2-9 会话补报并发重复发送 | 已修 | `DelegateSessionReporter::flush()` 在共享文件锁 `storage/framework/jdy2-delegate-session-flush.lock` 上做非阻塞 `flock`，cron 和请求内的补报用的是同一把锁。<br>别的进程正在 flush 时，这次直接返回 0，不重复发送，也不打乱同组顺序。锁文件打不开时记 warning 后照常补报。 |
| P2-10 25 号脚本 kit 半截状态 | 已修 | 新增 `kit_switch`，不再用 `composer reinstall`：<br>• 先把 kit 复制到 `vendor/jdy2` 下的临时目录，用 diff 核对；<br>• 再用两次 `mv` 切换，然后 `dump-autoload`，并用 php 试加载 `UndoCapableWriter` / `ProductionStateReader`；<br>• 任何一步失败都会把旧 kit 移回去、重新 dump-autoload，然后 die，提示怎么恢复。<br>vendor 里的 kit 已经和源码一致时跳过。 |
| P2-11 PUBLISHING 超时强制终止 | 后续 | 是前端监管页的文案改动（「任务可能仍在写生产」），不在本包的文件范围内。 |

## 2. 怎么验证的（服务器 `/tmp/jdy2-b2-XB2/`，WK 的方法）

准备工作：
- 本地仓库 rsync 到 `src/`。
- `cp -a /opt/jdy2/newcube`，叠上 overlay，跑补丁（新打 8 处，已打过 122 处）。
- 删掉所有 `.env`，测试时 DB / Redis / Mongo 端口都指向 1。
- partner / installer 的 vendor 从 `/opt` 用 `cp -a` 复制，再用 composer 补装 dev 依赖。
- kit 按源码覆盖进 installer 的 vendor。

| 项 | 结果 |
|---|---|
| installer 全量（sqlite） | 39 个用例、282 条断言全过，4 个跳过（MySQL 并发用例）。新增 `XB2Test`，覆盖竞态 B、PENDING 持有者、只删自己的锁、lane worker 让位旧 worker、撤销口令与登记范围；`W1PublishTest` 的残留用例改成「未登记的不执行 → 登记后重试成功」 |
| **企业写锁真并发（MySQL 临时库 `jdy2_tmp_b2_XB2`）** | `CompanyLockMysqlTest`：4 个场景（同一任务、同企业不同任务、混合、接手已结束的残留锁）× 25 轮，每轮 fork 8 个进程同时 claim。共 325 条断言全过：每轮恰好 1 个进程领到，同一企业只有 1 条 RUNNING，锁行持有者就是它；输家不删赢家的锁。用时 57 秒 |
| kit tests/Unit | 30 个用例、190 条断言全过，其中新增的 `XB2UndoGuardTest` 6 个 |
| partner 全量 | 318 个用例、3284 条断言，10 个跳过（原有的 MySQL 并发用例）。3 个失败都在 `MarketListingTest` / `MarketFulfilTest`（MB/MS2 正在改的文件，与本包无关，没动）。<br>为配合 P1-4 两步审核，更新了 5 处旧用例：BillingFlowAlignment、W5ExitedPenaltyRefund ×2、X1MoneyFix、YPenaltyReverse。新增 `DataRollbackTest::test_customer_change_between_partner_edits_is_skipped` |
| partner 迁移（MySQL 临时库） | 全量 migrate，`600002` 显示 DONE；再跑一次显示 Nothing to migrate；`first_reviewed_by` / `first_reviewed_at` 两列都在 |
| 网关全量 | 265 个用例，**18 个失败（与基线相同）**，都是 Dashboard / FormDesignerMaintain / Forms / MemberMenuGrant / SystemApps / SystemColumns 的存量用例；`Jdy2DelegationGuardTest`（含新增的并发读写用例）通过 |
| company 委托 / 沙箱 | `Jdy2DelegationCompanyTest`、`ShadowMembersTest`、`SandboxCompanyTest`、`SandboxUndoPublishTest`、`tests/Unit/Jdy2Delegation`：29 个用例、206 条断言全过 |
| forms | `Jdy2DelegationInstancesTest`、`Jdy2DelegationInstancesE2ETest`、`Jdy2SandboxUndoDefinitionsTest`：15 个用例全过，6 个跳过（E2E 要真实库环境变量才跑）。<br>测试里多次 `withHeaders` 的头会叠加，导致「缺 X-Service-Name」的用例被误放行。三个撤销口测试都改成每次请求前先 `flushHeaders()` |
| users | `Jdy2DelegationSessionOutboxTest`（含新增的 flush 锁用例）、`TokenTest`、`NotifySmsTest`：31 个用例全过 |
| print | `Jdy2SandboxUndoPrintTemplatesTest`：2 个用例全过 |
| 脚本 | 服务器上 `server/*.sh` 全部 `bash -n` 通过；全仓库已经没有管道后接 `grep -q` 的写法 |
| 28（副本 `bin/`，交接单目录指向 `src/product`） | `check`：41 项不满足，退出码 1。比 WK 多 1 项，是新增的 `S3.UNDOTOK`，口令还没部署，属于预期。<br>`open --dry-run`：退出码 1。`enforce --dry-run`：退出码 1。`close --dry-run`：退出码 0。<br>跑完后 `jdy2.conf` 的 mtime 没变，backup 目录数量没变（20 → 20） |

## 3. 与契约 / 任务说明不一致的地方

- **P1-2 选的是专用口令，没做一次性票据**：改动面更小，三个服务只换一个中间件，不需要新表，也不需要 installer 和各服务之间回调。<br>「只撤本次发布登记过的对象」在 installer 侧做，不在各服务侧做：各服务没有发布 journal，在 installer 侧核对最直接。
- **P1-4 新增了一列 `first_reviewed_by`**（迁移 600002）。人工发起的单子仍是「发起人 + 一位审核人」，规则不变。
- **forms 删定义收紧为只删最新一版**：RB2 没有要求，属于 P1-2「只撤登记过的对象」的补充约束。
- **RealEnv 脚本已跟进**：`installer-service/tests/RealEnv/real_publish_rollback.php` 和 `run.sh` 已改成先登记、再带专用口令，但本次**没有重跑**（要起 4 个真实服务）。

## 4. 需要别的包配合 / 部署顺序

1. **先跑 25-installer-service.sh**：生成 `JDY2_INSTALLER_UNDO_TOKEN`，写进 installer 的 `.env`，用 kit_switch 换 kit。
2. **再跑 `apply-overlay.sh backend`**：把口令写进 company / forms / print 的 `.env`，自检四方一致。<br>顺序反过来也行，apply-overlay 也会调用 `ensure_conf_secret`，但两个脚本都要跑。
3. **partner 跑迁移 600002**（24 号脚本）。
4. **前端（后续）**：
   - 审核单要显示 `first_reviewed_by`，提示「已有第一位审核人，待另一位复核」；
   - 残留详情页要展示「生产现状 / 期望值」。
5. **28 的 `S3.UNDOTOK`** 要在第 1、2 步都完成后才会通过。

## 5. 已知问题

- **P1-1 的回归基线没取到**：W 批的企业锁改动没提交，拿不到 XB2 改之前的那一版，所以没法用旧版跑一遍并发用例作对照。新版 4 个场景 × 25 轮全过。
- **两位第二审核人同时点批准时可能重复执行**：执行前没有对 `status = PENDING` 做条件抢占，这是原有问题，不是 P1-4 新引入的。资金调用带幂等键（`idempotency_key`），由 billing 去重兜底。接受 / 后续。
- **partner 有 3 个市场用例失败**（`MarketListingTest` ×2、`MarketFulfilTest` ×1），属于 MB/MS2 在改的范围，本包没动。
- **网关 18 个存量失败**与本批无关，没处理。
