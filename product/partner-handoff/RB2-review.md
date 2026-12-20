# RB2 · 委托与沙箱第二批 独立复核（2026-12-07）

范围：W1–W5、WK 交接单第 1 段列出的改动（工作区未提交部分），对照契约 `product/16-委托第二批研发契约.md`、F.md §5、G.md §5。
方法：逐文件读 diff 和新文件，对照上游 `upstream/newcube` 的真实接口核实；服务器只做了只读查询（composer 版本、php-fpm 单元名、installer composer.json），没有建临时库、没有写任何东西。
市场、AI 生成、mobile-h5、billing 的未完成改动不在范围内，没看。

结论：**没有 P0**。下面 4 条 P1 建议在打开开关前处理，或者至少在打开前由总控书面接受；P2 可以后续做。

---

## P0（上线前必须修）

无。

理由：打开开关后，最直接的风险路径都已经 fail-closed，包括网关栏目裁剪、submit 拦截、审计 spool 探针、设计锁落盘标记、影子成员整组写入、PUBLISHING 双人终止和进入码一次性换取。下面 P1-1 的并发漏洞在当前配置下触发不了：sandbox 通道只有 1 个名额，快照任务不加锁。它要等市场注册 market 通道以后才会真正出现。

---

## P1（应修）

### P1-1 企业写锁 `lockCompany` 有两个竞态：同一企业可以同时跑两个写任务
`installer-service/app/Tasks/TaskRunner.php:25-37`（claim）、`:90-113`（lockCompany）

- **竞态 A：从还在 PENDING 的持有者手里抢锁。**
  - claim 分两步：先插锁行（第 28 行），再把任务从 PENDING 改成 RUNNING（第 31 行）。
  - 另一个 worker 在这两步之间来抢同一企业的锁：插入失败后查到持有者 A，A 的状态还是 `PENDING`，不等于 `RUNNING`（第 107 行），于是条件更新把锁抢走（第 111-112 行）。
  - 接着 A 自己的状态更新成功（n=1），照常执行。
  - 结果：A、B 两个写任务同时写同一家客户企业，A 结束时 `unlockCompany(A)` 删不到任何行。
- **竞态 B：两个 worker 抢同一条任务时，输家把赢家的锁删了。**
  - W1 先插入锁行(T)。W2 插入失败，查到持有者就是 T（`$holder === $taskId`），返回 true。
  - W1 改状态成功，开始跑 T；W2 改状态得到 0 行，进第 34 行 `unlockCompany(T)`，把 W1 正在用的锁删掉。
  - 之后同一企业的下一个写任务能直接拿到锁。
- **触发场景：** 市场注册 `market` 通道（默认 2 个名额）后，两个 market worker 同时轮询到同一条 PENDING 任务（B）；或者同一企业的 market 安装任务和 sandbox 发布任务在毫秒级内同时 claim（A）。后果正是契约 3.7 要防的「互相踩生产配置」。
- **建议修法：**
  - 抢锁只在持有者处于终态（`Task::FINAL`）或任务行已不存在时进行，`PENDING` 也视为「持有中」。
  - 或者把「插锁行 + 改任务状态」放进同一个事务：先 `SELECT … FOR UPDATE` 锁行，再改状态。
  - claim 失败时只在「这把锁是本次调用新插入的」时才删锁，用一个局部标记记下来，不能按 task_id 盲删。
  - 补一个 MySQL 真并发用例，W4 已有 8 进程并发测试的写法可以照搬。

### P1-2 三个破坏性撤销内部口只认全平台共享的 `INTERNAL_SERVICE_TOKEN`，没有和 installer 任务绑定
- **涉及的口：**
  - `overlay/newcube/services/company-service/app/Http/Controllers/Jdy2SandboxUndoPublishController.php:21-49`（DELETE form-publish）
  - `forms-service/app/Http/Controllers/Jdy2SandboxUndoDefinitionsController.php:37-87`（DELETE form-definitions）
  - `print-service/.../Jdy2SandboxUndoPrintTemplatesController.php`
- **问题：** 口令闸（`Jdy2SandboxUndoToken`、`Jdy2SandboxInternalToken`）比对的都是 `INTERNAL_SERVICE_TOKEN`。按 W5 的清点，这把口令网关、ai、docgen、survey、billing、partner、installer、page、hardsys、bridge、print、datafactory 都持有，本批 22 号脚本还把它写进了 page-service。企业号由调用方用 `X-Company-Id` 随意给。
- **触发场景：** 任何一个持有这把口令的服务被攻破，或者口令从某个 `.env`、日志里泄露，攻击者可以：
  - 对任意企业、任意栏目调 `DELETE /api/v1/internal/jdy2/form-publish/{app}/{col}`，删掉发布配置，整栏目对全员下线，原来的范围成员也一起丢失；
  - 删除任意企业里没被实例引用的表单定义版本。
- **先例：** X2 对 forms 回滚口处理过同类问题（R1 P1-5：共享口令能改写任意企业），当时改成了一次性票据。这三个新口没有沿用这个做法。
- **建议修法（任选其一）：**
  - 给 installer 单独发一把 `INSTALLER_UNDO_TOKEN`（只写进 installer 和这三个服务的 .env），口令闸改认它；
  - 或者沿用 X2 的做法：installer 发起时带上 task_id，服务端回 installer 核对「这家企业确有在跑的 delegation_rollback / residual_cleanup 任务，并且补偿记录里有这个对象」。
  - 至少要加上 `X-Service-Name=installer-service` 校验，并给每次调用记审计日志（目前只有 info 日志）。

### P1-3 残留清理「重试」和「放弃的发布整次回滚」在执行时不核对生产现状，可能误删客户在这期间自己改过的对象
- **涉及代码：**
  - `packages/jdy-tenant-kit/src/Snapshot/Rollbacker.php:68-72`（column_created → 软删栏目）、`:142-166`（undoPublish）
  - `partner-service/app/Modules/Sandbox/Services/ResidualService.php:213-254`（execute / rollbackAbandoned）
- **问题：** 残留行可能在几天到几周以后才由平台双人确认后重试。`undoEntry` 是照原补偿记录盲做的：
  - `form_published`（发布前栏目没有发布配置）：直接 `unpublishForm` 删掉这一栏目当前的全部发布配置。这期间客户可能已经把灰度范围放开给全员，这些配置也会被一起删掉。
  - `form_published`（发布前有配置）：`publishForm(old_scopes)` 会覆盖客户之后的改动。
  - `column_created`：软删栏目，即使客户已经在这个栏目里录了几周数据。
  - `rollback_publish`（平台放弃的发布整次回滚）：同样是整条 journal 逆序盲撤。
  - 只有 `definition_saved` 核对了「仍是最新一版」，`app_created` 核对了数据条数。
- **触发场景：**
  1. 补丁 57 还没部署时，企业发起回滚，撤 form_published 得到 404，进入残留队列。
  2. 客户随后把该栏目的发布范围改成全员。
  3. 两周后平台部署了 57，在残留页点「重试」，复核人通过。
  4. 该栏目的发布配置被删除，所有成员都看不到这张表。
- **建议修法：**
  - `MergeApplier` 在写 `form_published` 时把「本次写入的 scopes」也记进 entry；`undoPublish` 先读当前配置，和它不一致就抛 `IncompleteUndo('发布后企业改过发布范围')`。
  - `column_created` 重试前用 `countColumnData` 或同类只读查询核对有没有数据，有数据就转人工处理。
  - 残留详情页在审核单里展示「生产当前值和补偿记录预期值的对比」，让复核人看到再批。

### P1-4 已退出主体的违约金退回：系统发起的 WALLET_REFUND 实际只有一个人审批
- **涉及代码：** `partner-service/app/Modules/Core/Services/ExitedPenaltyRefunds.php:71`，以及 `WalletRefunds::approve`。
- **问题：** `DualReview::system()` 建的单 `requested_by = 0`，任何一位资金审核岗成员都能批（`assertReviewers(0, reviewer, true)` 只要求审核人在岗）。批完后 billing 那边的 operator = 系统操作人、approver = 审核人，形式上是两个人，实际只有一个人做过判断。再加上 `reason_code=EXIT` 会跳过 billing 的 EXCESS_ONLY 限制。
- **触发场景：** 违约账单在执行后被撤销，钱退回 DEPOSIT。主体已经退出，于是自动生成退回现金的审核单，一位审核岗成员就能把这笔保证金转成企业现金余额。
- **影响：** 金额被冲正额封顶，也是该企业自己的钱，所以影响有限。但这和资金动作一律双人的约定（R1 P1-4、X1）不一致。
- **建议修法（任选其一）：**
  - 系统单要求「先由一位岗内人员确认发起，再由另一位复核」，即两步；
  - 或者 `ExitedPenaltyRefunds` 只发待办，由平台人员手工发起 WALLET_REFUND，走正常的发起人 ≠ 审核人流程。

---

## P2（可后续）

1. **installer 新旧 worker 交接窗口没有互斥**
   - 位置：`installer-service/app/Console/Commands/InstallerWork.php:83-122`。
   - `--lane` worker 不拿 LEGACY 锁；部署瞬间如果旧代码的 worker（只持有 `installer-work.lock`、不认通道和企业锁）还在跑发布，新派发的 lane worker 可以拿到 `sandbox#1`，并发跑另一条写任务。
   - 本次开关关着，没有在途任务，所以不会触发。建议 25 号脚本部署前确认 `installer_tasks` 里没有 RUNNING，或者 lane worker 启动时也先探一下 LEGACY 锁。

2. **apply-overlay 自检里的 `grep -q` 和 pipefail**
   - 位置：`server/apply-overlay.sh:704`，`artisan … list | grep -q … || die`。
   - 这和 WK 在 28 号脚本里修掉的 SIGPIPE 是同一类问题：grep -q 命中后先退出，artisan 还在写就会吃 SIGPIPE，管道判失败，部署 die 在半截。概率低（输出小于管道缓冲区）。
   - 建议改成 `| grep … >/dev/null`。

3. **ShadowMemberGuard 的覆盖面**
   - 位置：`overlay/newcube/services/company-service/app/Http/Middleware/Jdy2DelegationShadowMemberGuard.php:35`。
   - 所有 POST 一律放行。`POST org/members/import` 按手机号处理已有成员时，是否会改到影子成员的级别或部门，没有核实。`PUT member-menu-grants/{iam}` 也不拦，客户可以给影子成员加菜单授权。
   - 另外 `keepShadowAccess` 把「到期但还没清理」的影子行也算作有权限（第 76、105 行），客户改访问成员时会把它们补回去。实际权限仍由委托 token 决定，所以影响小。
   - 建议：核实 import 的行为，并给 member-menu-grants 加拦截。

4. **「先改后删」revert 会覆盖中间的客户修改**
   - 位置：`partner-service/app/Modules/Delegation/Services/DataChanges.php:156-161`，`forms-service/.../Jdy2DelegationInstancesController.php:107-132`。
   - revert 用的是第一次修改之前的前镜像，期望版本取的是恢复后的 updated_at。如果客户在伙伴的修改和删除之间也改过这条记录，回滚会把客户的修改一起抹掉。
   - 纯 update 路径（第 170-180 行）本来也有同样的问题。账本链本身不连续时（某条记录的前镜像 updated_at ≠ 上一条的后镜像）应该判为 skipped。
   - 伪造快照的路径已经堵住：快照只来自网关自己读取的前镜像，经一次性票据下发，forms 不采信请求体。

5. **forms 删定义的引用检查只看实例**
   - 位置：`Jdy2SandboxUndoDefinitionsController.php:62-70`。
   - workflow 的 `form_definition_id`（审批实例）、datafactory 注册的数据源也可能引用这一版定义。前者通常伴随有实例，后者没核实。
   - 建议删除前再查 datafactory 有没有以这个 definition_id 注册的数据源。

6. **`undoPublish` 把空配置当成没有配置**
   - 位置：`Rollbacker.php:148`。
   - 发布前存在发布配置、只是 scopes 为空数组时，被当成「没有配置」，回滚会把这行配置删掉，而不是保留。属于小概率的不一致。

7. **ActiveStore 读文件不加锁**
   - 位置：`overlay/newcube/backend/app/Support/Jdy2/Jdy2DelegationActiveStore.php:84-121`、`:147`。
   - `has()` 不加共享锁。`mutate()` 在 `ftruncate` 和 `fwrite` 之间时，并发读会读到空文件，返回 false。
   - 只有在「partner 宕机 + 缓存为空 + 恰好碰上写」的叠加条件下，设计锁才会 fail-open 一次。建议 `read()` 加 `flock(LOCK_SH)`，或者写临时文件再 rename。

8. **GatewaySignal 把访问到期当成终态**
   - 位置：`partner-service/app/Modules/Delegation/Services/GatewaySignal.php:93`。
   - 访问到期就推 inactive。如果到期时设计锁还没解（比如 SUBMITTED 或 APPROVED 状态下 access 先到期），网关会删掉落盘标记，只剩「最后一次成功的锁清单副本」可以兜底。
   - 建议改成：有活动设计锁时继续推 active。

9. **会话补报可能重复发送、顺序被打乱**
   - 位置：`overlay/newcube/services/users-service/app/Support/Jdy2/Delegation/DelegateSessionReporter.php:66-120`。
   - cron 的 flush 和请求里顺带补报的 flush 之间没有互斥（flock 只锁了 cron 自己），同一行可能被并发发送两次，同组的保序也可能被打乱。
   - 建议请求内的补报也用 `Cache::lock` 或同一把文件锁。

10. **25 号脚本 reinstall 失败时留下半截状态**
    - 位置：`server/25-installer-service.sh:253-256`。
    - `composer reinstall` 或 diff 失败就 die，这时 app/ 已经是新代码、vendor 里的 kit 可能还是旧的，发布和回滚都会报 Error。服务器上是 Composer 2.9.2，`reinstall` 可用。
    - 建议在 die 的提示里写清回退办法：用 `/root/jdy2-prepartner-*` 恢复 installer 目录，或者手动跑 `composer reinstall`。

11. **PUBLISHING 超时后的强制终止**
    - 位置：`partner-service/app/Modules/Delegation/Services/DelegationService.php:965-993`。
    - 走超时这条路径时，安装器任务可能还在写生产，这时委托已经解锁、收回授权并归还了权益。这是设计上的取舍，后续靠 harvestAbandoned 进残留队列。
    - 建议监管页在「复核通过」按钮旁边明确写出「任务可能仍在写生产」。

---

## 复核过且没发现问题的部分

- **网关**
  - 入站和出站的 `X-Delegate-*` 头都被剥掉（`Jdy2DelegationGuard.php:63`、`Jdy2DelegationServiceProvider.php:103-108`），company 的 ShadowMemberGuard 按 `X-Delegate-Id` 分流，不会被客户伪造。
  - notify 口只认口令，不对就回 404。
  - 栏目裁剪：裁剪对象只走 partner 上下文；认不出的 2xx 响应回 502；没有 id 的节点去掉。
  - submit 拦截：上游 `submit_mode` 是 `required|in:draft,submit`，大小写敏感。网关小写化之后，任何能通过上游校验的写法都会被拦；栏目类型查不到时 fail-closed。
  - 审计 spool 探针只作用于委托请求。
  - 菜单改成精确白名单。
- **company `DelegateMembers`**
  - 整组冲突在写库之前就查完；主库和租户库用嵌套事务。
  - 撤访问成员时限定在 `iam_user_id = 影子成员`，并扣掉同一人其它在途委托单还要用的系统，不会误撤客户的正式成员。
- **forms restore 的 revert**
  - 只认 partner 兑换出来的票据，票据一次性、2 分钟有效、动作绑定。
  - 回写走上游 `updateInstance` 的校验和版本检查，不能借此写入任意企业、任意实例或任意值。
- **ai-service 异步扣费归属**
  - 入队时写入 payload，JobProcessing 时恢复，跑完或失败就清空，不会串到常驻 worker 的下一个任务。
  - 补账时用 `with()` 临时设置归属，结束后恢复。
  - billing 对委托单的核对不变。`/api/v1/ai-generator/` 经过网关长连接池，浏览器带不进这两个头。
- **委托 token 改内存、换取码一次性**
  - pending 码在 sessionStorage 里是先删后用。
  - users-service 用条件 update（`whereNull('used_at')`）保证只能用一次，并校验 `user_id` 是本人，别的用户拿到码也换不出 token，重放会失败。
  - 刷新恢复走「本人登录态 + 进入接口」，服务端照样校验委托状态和人员在册。
- **W4 接受并发与名额归还**
  - 先改状态后写人员；输家只在 `accepted_at` 为空时归还名额，输给并发接受时不会多还。
  - `PUBLISHING → TERMINATED` 只有双人执行器会走：`terminate()` 的 `expect` 和 `PLATFORM_TERMINABLE` 都不含 PUBLISHING。
  - DualReview 由执行器再校验一次发起人 ≠ 复核人。
  - 伙伴退出时正在发布：延后到发布结束再终止。
- **残留清理队列的双人确认**
  - 发起走 `DualReview::request`（委托身份不能发起），审核走 approve，发起人 ≠ 审核人。
  - 每个委托同时只能有一张待审单。
  - 执行前再核对条目仍是 OPEN。
  - installer 幂等键 `sbx:residual:<审核单>`，重复批准不会建出两个任务。
  - 条目的 entry 只来自 installer 结果，平台端没有修改 entry 的接口。
- **OssCopier**
  - 克隆时按生产企业校验文件归属，发布时按沙箱企业校验。oss 的 `X-Company-Id` 归属校验加上 `enterprise_id` 二次比对，读不到第三家企业的文件。
- **HttpProductionWriter 新增的三个方法**
  - 409（被引用）退回「另存一版旧定义」；404/405 退回老做法。
  - `definition_saved` 撤销前核对「仍是最新一版」。
- **部署脚本**
  - 28 号脚本：口令只在 bash 内部比较，经 `curl -H @-` 从标准输入传入，不进进程参数，也不打印。
  - 28 号脚本只改 5 个键，改前备份到 600 权限的文件；restore 只接受 `jdy2.conf.b2-*` 格式的备份。
  - `--dry-run`、check、verify 都不写文件；自检任何一项不过就 exit 1，不写配置。
  - lib.sh 的 `env_same` 是纯 bash 实现；22 号脚本用 `set_env` 和 `ensure_conf_secret`（只读或首次生成，不打印值）。
  - 07 号脚本的 cron 文件整份重写，幂等。
  - apply-overlay 的 `php-fpm -t` 先校验再 reload。服务器上 `php-fpm` 命令（/usr/local/sbin）和 `php-fpm.service`（指向 php8.3-fpm 的软链）都在，已只读核实。
- **种子流程、菜单、迁移归属**
  - FlowSeeder 只追加新版本（默认草稿），不改已发布版本，可重复执行。
  - 网关 InjectPartnerMenus 和 partner MenuContext 都加了同一个 key。
  - 迁移归属都核对过：installer 610001 由 25 号脚本跑，partner 500002、600001 由 24 号跑，users 700001 由 apply-overlay 跑。
