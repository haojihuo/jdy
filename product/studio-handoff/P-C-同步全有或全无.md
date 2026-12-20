# P-C 计划模式第一期 · C 块：同步到在用系统「要么全改，要么不改」

日期：2026-12-17。依据 `product/43-计划模式研发契约.md` 第 7 节、第 11.1 节 C 组。**只改代码和测试，没有部署，没有调真实模型。**

## 1 做了什么

点「同步到系统」以后（开关 `ai_models.plan.atomic_sync` 开着时）：

1. **排步骤**（`SyncSteps`）：比较最新蓝图、上次落库的蓝图、地址簿，排成三段。
   - create：新栏目（父在子前、分组在单据前）→ 新单据的定义并发布 → 新打印模板 → 新审批流 → 新报表 → 新页面
   - update：系统改名、栏目改名 / 移动 → 改过的单据另存新版定义 → 审批流新版本并启用 → 打印模板原地更新 → 报表整图替换并发布 → 页面另存并发布 → 没变的单据补默认发布权限
   - delete：报表 → 打印模板 → 单据栏目 → 分组栏目（深的先删）
2. **预检**（`SyncPrecheck`，一律不写平台）：悬空引用（选择数据指向的单据、报表取的单据和字段、打印 / 审批 / 页面挂的栏目）、要改要删的对象在地址簿里有没有平台 id、定义和仪表盘能不能在本地拼出来、平台连不连得上（读一下这套系统）。不过就 `failed` + `SYNC_PRECHECK_FAILED`，平台一处不动。
3. **执行**（`SyncExecutor`）：每一步先写日志行 `started`，写到一半拿到平台 id 先记上，做完补「怎么撤回」和地址簿变化，标 `done`。一步失败就停。
4. **退回**（`SyncRollback`）：按日志倒序做反操作。全部退回 → `rolled_back`，地址簿还原，基准不动，客户看到「同步没成功，正在用的系统已经退回同步前的样子：<原因>。你的改动还在工作台里，可以再点『同步到系统』。」
5. **退回也失败** → `incomplete`（`phase_reached = rollback`），蓝图被锁，只能「重试同步」，重试从停下的那一步接着退。
6. 全部成功 → `succeeded`，推 `published_blueprint_id`（原逻辑）。

开关关掉 = 老逻辑一字不变（领取时定下这一趟走哪种，记在 `ai_gen_import_runs.sync_mode`）。

### 删除段：实测可恢复，纳入退回

开发服实测（第 3 节）栏目删除是标记删除、能恢复、数据还在，所以**删除段失败也整体退回**：删掉的栏目恢复，删掉的打印模板、报表按上次落库的内容重建（新 id，地址簿跟着换）。由第二个开关 `ai_models.plan.atomic_sync_delete_rollback`（默认开）控制；关掉就是契约原写法：删除段失败不退回，标 `incomplete`（`phase_reached = delete`），重试只把剩下的删完再推基准。两种都有测试。

### 各步的撤回方式

| 步骤 | 撤回 |
|---|---|
| 建栏目 | 删掉（标记删除），地址簿 `columns_trashed` 记下；同 key 以后再建时**恢复它**而不是新建（平台按 `client_node_id` 唯一，删了的也占着，再建会撞） |
| 新单据的定义 / 新栏目上的审批流 / 新栏目上的页面 | 不单独撤，跟着栏目没了 |
| 改过的单据另存新版 | 用上次落库蓝图里的旧定义再存一版 |
| 审批流新版本 | 重新启用旧版本 id；不行就新建一版写入旧内容再启用 |
| 打印模板原地更新 / 新建 / 删除 | 用旧内容再更新 / 删掉 / 按旧内容重建 |
| 报表整图替换 / 新建 / 删除 | 用旧图再替换并发布 / 删掉 / 按旧图重建并发布 |
| 页面另存 | 发布记录挪回旧版定义 |
| 改名 / 移动 / 系统改名 | 改回去 |
| 删栏目 | 恢复（`POST …/columns/{id}/restore`） |
| 补默认发布权限 | 不撤（只是给从没发布过的单据补「全员 · 本人数据」，平台没有撤销发布的接口） |

## 2 文件清单

新建
- `ai-service/app/Publish/Sync/SyncSteps.php` 排步骤（比较逻辑从 BlueprintSyncer 抽出一份；老逻辑那份原样留着）
- `ai-service/app/Publish/Sync/SyncPrecheck.php` 预检
- `ai-service/app/Publish/Sync/SyncExecutor.php` 执行一步（契约表里没列，执行逻辑太长单独放，归 C）
- `ai-service/app/Publish/Sync/SyncJournal.php` 写日志、查日志、按日志算地址簿
- `ai-service/app/Publish/Sync/SyncRollback.php` 退回
- `ai-service/app/Publish/Sync/SyncPlatform.php` 两个额外平台接口：只读探活、恢复栏目（`TenantWriter` 不归本块，没动它）
- `ai-service/app/Publish/Sync/SyncIncompleteException.php` 锁住时抛的异常（`StageConflictException` 子类，自带 render，回应码 `SYNC_INCOMPLETE`、409；没改 `bootstrap/app.php`）
- `ai-service/app/Models/AiGenSyncStep.php`
- `ai-service/database/migrations/2026_12_30_100003_create_ai_gen_sync_steps_table.php`（`ai_gen_sync_steps` 表 + `ai_gen_import_runs.sync_mode / phase_reached`，down 可回滚）
- `ai-service/tests/Feature/Plan/AtomicSyncTest.php`

修改（都是只加，不动别人已有的改动）
- `ai-service/app/Publish/BlueprintSyncer.php`：加 `syncAtomic()`、`rollbackAfterCrash()`；老的 `sync()` 和各 `syncXxx()` 一行没改
- `ai-service/app/Publish/SyncOutcome.php`：加 `phaseReached`、`syncMode`；老逻辑回报内容不变
- `ai-service/app/Jobs/ImportBlueprintJob.php`：`runSync()` 原子模式走 `syncAtomic`（同一趟加缓存锁，防两个任务同时跑）；`failed()` 原子模式先退回再报
- `ai-service/app/Domain/Generation/ImportRunStatus.php`：加 `Incomplete`（`canResume()` 为真）
- `ai-service/app/Domain/Generation/Import/ImportRunService.php`：`claimSync()` 续跑 incomplete、新趟记 `sync_mode` 和同步前地址簿；`finishSync()` 原子模式整份替换地址簿、记 `phase_reached`；`latestIdMap()` 改成 **public**（给 A 块），并把「原子同步退回成功」的那一趟也算进地址簿来源（退回时重建的打印模板 / 报表 id 变了）；新增 `syncState()`、`isAtomic()`、`syncIncomplete()`
- `ai-service/app/Http/Controllers/ImportController.php`：`finishSync` 状态放开 `rolled_back,incomplete`（只许原子同步报，否则 422 `SYNC_STATUS_INVALID`），收 `phase_reached`；`claimSync` 原子模式回应多一段 `sync: {mode, resume, already_running, phase_reached}`，蓝图给这一趟绑定的那一版；`latest` 的 run 多 `sync_state / incomplete_phase / steps_summary`
- `ai-service/app/Http/Controllers/PublishController.php`：`sync()` 续跑时回应带 `message`（「上次同步没完成，正在接着……」）和 `run.resumed`；已有一趟在跑就不再派任务
- `ai-service/app/Domain/Generation/Blueprint/BlueprintRepository.php`：`save()` 开头加锁
- `ai-service/config/ai_models.php`：新加 `plan` 段，`atomic_sync`（`AI_PLAN_ATOMIC_SYNC`，默认 true）、`atomic_sync_delete_rollback`（`AI_PLAN_SYNC_DELETE_ROLLBACK`，默认 true）。**A 块加 `plan.ttl_days` 时加在同一个 `plan` 数组里。**

## 3 开发服实测（契约风险 3、5、6）

用测试企业 24 的超管现场签凭证（不输出），只动脚本自己新建的临时系统「PLANC临时-093421」（系统 5），测完删掉。没碰别人的系统，没碰会话 33/36/37 的系统。

| 实测 | 结果 |
|---|---|
| 删除表单栏目（里面有 1 条数据） | 200；栏目从栏目树消失，按表单读数据 404 |
| 恢复这个栏目 `POST /system-apps/{s}/columns/{id}/restore` | 200；栏目回到原分组下，**数据 1 条还在**，发布记录（权限）还在，还能接着填 |
| 删非空分组不带 cascade | 409 `cascade_required`（所以删除段是先删单据、再删分组） |
| 带 cascade 删分组再恢复分组 | 分组回来了，**子栏目不会跟着回来**，要逐个恢复（退回就是逐个恢复，因为删除也是逐个删的） |
| 审批流 v1 启用 → 开 v2 写入启用 → 再启用 v1 | v1 变回 active、v2 变 history，当前生效节点是 v1 的「主管审批」。**平台允许重新启用历史版本** |
| 删启用中的审批流版本 | 422「启用中的版本不可删除」（所以给已有单据新加的审批流退不掉时会标「同步没完成」，见遗留 3） |
| 删临时系统 | 有数据时 409 `SYSTEM_APP_HAS_COLUMN_DATA`，先删 2 条数据再删系统 200 |

结论：删栏目可恢复 → 删除段纳入退回（第 1 节）；审批流退回用「重新启用旧版本」，新建一版写旧内容只作兜底。

残留：删系统后平台留下系统 5 的表单定义、审批流 v1 两条孤儿记录（平台删系统本来就不清这些），没有入口能看到。临时脚本已从开发服删掉。

## 4 测试

`tests/Feature/Plan/AtomicSyncTest.php`，平台全部 `Http::fake` 打桩，运行记录 / 日志走 sqlite 内存库，任务收尾回报转给真的 `ImportRunService::finishSync`。

| 用例 | 覆盖 |
|---|---|
| `test_c1_…` | T-C1 步骤顺序；平台写调用顺序；新单据选择数据指向本趟新建栏目；成功推基准；删掉的从地址簿去掉 |
| `test_c2_…`（5 组） | T-C2 缺地址簿 / 悬空引用 / 定义拼不出 / 报表字段不在 / 平台不通 → 写调用 0 次，`failed/SYNC_PRECHECK_FAILED`，地址簿和基准不变 |
| `test_c3_…`（首、中、末 3 组） | T-C3 create 段第 k 步失败 → 只撤做过的，`rolled_back`，地址簿和基准不变 |
| `test_c4_…` | T-C4 update 段失败（报表存好了、发布失败）→ 报表换回旧图、打印改回旧名旧内容、审批流启用旧版、定义另存旧版、改名改回、系统名改回、新栏目删掉 |
| `test_c5_c7_c8_…` | T-C5 退回途中失败 → `incomplete/rollback`；T-C8 期间存蓝图抛 `SYNC_INCOMPLETE`（409），顶栏三字段；重试同一条记录续退 → `rolled_back`；T-C7 退过的不再退 |
| `test_c6_c7_…` | T-C6（删除不纳入退回时）删除段失败 → `incomplete/delete`；重试只删剩下的两个 → `succeeded`、推基准；T-C7 删过的不再删 |
| `test_c6_a_delete_failure_with_delete_rollback…` | 删除纳入退回：栏目恢复、报表 / 打印按旧内容重建、地址簿换新 id，下一趟取到的就是它 |
| `test_c9_…` | T-C9 开关关掉：没有 `sync` 段、没有日志、没有探活，失败照旧 `partially_succeeded`；老运行记录报 `rolled_back` 被 422 |
| `test_c10_…` | T-C10 任务崩溃，`failed()` 先退回再报 `rolled_back` |
| 另 2 个 | 连点两次不会派两个任务；PublishController 续跑文案 |

运行（开发服 `/srv/jdy-work/PLAN-C`，`jdy-safe-run`）：见第 5 节。

## 5 测试结果

开发服 `/srv/jdy-work/PLAN-C`（工作区代码 rsync 过去，排除 .env / vendor；vendor 用 `cp -a` 从 D3B 拷，composer.lock 指纹相同），全部经 `jdy-safe-run`，sqlite 内存库，没建 MySQL 库。

- **跑过并通过**：`tests/Feature/Plan/AtomicSyncTest.php` 17 个用例（含数据组）、199 个断言全过。
- **全量 ai-service**：2014 个用例、84295 个断言；2 个错误 + 5 个失败：
  - `RequirementsTest` 6 个——和 D3 交接单里记的存量失败同一批（D3B 对照同样这 6 个），不属本块；
  - `Tests\Unit\Plan\PlanDiffTest::test_the_prototype_example_end_to_end`——A 块正在写的新测试（纯内存的 PlanDiff，「巡检单打印」的 cause 文案对不上），不碰本块任何文件。
  - 没有新增失败，比已知失败集（29 个）少。原有的 `PublishAiSyncDataFlowTest`、`ImportStageTest`、`StudioChatTest`、`RouteCoverageTest`、`ProposalServiceTest`、`AiAccessControlTest` 等全过（T-C9）。
- **没跑**：真实平台上的端到端同步（本期不部署）。

## 6 遗留 / 需要知道的

1. **没部署**。部署时要跑迁移 `2026_12_30_100003`（按契约 11.3 先备份 `ai_gen_import_runs`），开关默认开；正式站不要带上去（老板说不上正式）。若正式站以后要关，`.env` 写 `AI_PLAN_ATOMIC_SYNC=false`。
2. 平台没有「只校验不写」的接口：预检只能挡本地能看出的问题，平台侧真实失败靠退回兜底。
3. **给已有单据新加审批流**（以前没有审批流、这次新加）这一步退回时要删一个启用中的版本，平台不许（实测 422），会标「同步没完成」，重试也退不掉。这种情况很少（单据从普通表单改成流程表单时 node_type 本身也不同步，老逻辑一样做不对）。要彻底解决得平台加「停用审批流」接口。
4. 「补默认发布权限」、「已有栏目上第一次建页面」两步退回时不撤（平台没有撤销发布的接口），影响只是多了一条默认权限 / 一个草稿页面。
5. 选择数据互相引用的多张**新**单据：先建的那张拿不到后建那张的 definition_id（只填 column_id），和老逻辑、首次导入一样。
6. `DemoGate`（不归本块）只认最近一趟结构性运行是 succeeded / partially_succeeded：同步退回（rolled_back）或没完成后，演示数据入口会被挡，直到下一次同步成功。和以前「同步失败后挡住」是同一个行为。
7. 删栏目后地址簿里会留 `columns_trashed`（key → 栏目 id），只在同 key 再建时用来恢复；其它读地址簿的代码不认这个键，不受影响。
8. 前端（B 块）要读的：`GET /sessions/{s}/import?kind=sync` 的 `run.sync_state / incomplete_phase / steps_summary`；`POST /sessions/{s}/sync` 回应里的 `message`；改动被拒时的 `SYNC_INCOMPLETE`。
9. A 块：`ImportRunService::latestIdMap()` 已是 public；`config/ai_models.php` 的 `plan` 数组已建好，`ttl_days` 加进去即可。
