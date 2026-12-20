# RC：委托第二批发布切分（2026-12-07）

基线 HEAD = `1f34dae`（第一批）。只读分析：没有执行改变 git 状态的命令，没改源文件。自测在 `/private/tmp/claude-501/rc-check/`（复制 `.git` 后的副本）里做，用完已删除。

产出：
- `product/partner-handoff/RC-batch2-files.txt`：178 个纯第二批文件，加 1 个本文件（可选）。
- `product/partner-handoff/RC-batch2-mixed.patch`：2 个混合文件，只取第二批的 hunk。在真实仓库的 index 上 `git apply --cached --check` 已通过。
- 本文件。

## 1. 文件清单（RC-batch2-files.txt）

依据各交接单第 1 段的文件清单（W1 §1.8、W2 §1、W3 文件清单、W4 §1、W5 §1、WK §1、XB2 正文），和 `git status` 逐个交叉核对。另外把所有已修改文件的 diff 逐个看过，确认清单里每个已修改文件只含第二批改动。

**交接单漏列、但纳入了的**（清单里标了 `[漏列]`）：
- XB2 没有文件清单，以下按正文和代码注释（`XB2`）认定：
  - kit `src/Merge/ProductionStateReader.php`、`tests/Unit/XB2UndoGuardTest.php`
  - installer `tests/Feature/XB2Test.php`、`CompanyLockMysqlTest.php`
  - company / forms 的 `Jdy2SandboxUndoToken.php`
  - company `config/jdy2.php`、forms `config/jdy2_delegation.php`、print `config/jdy2_print.php`（这三个只加了 `installer_undo_token`）
  - partner 迁移 `2026_12_09_600002`、`DualReview.php`、3 个旧用例
  - server 下 04 / 10 / 11 / 16 / 17 / 23 / 24 / harden 的 `grep -q` 修正
- 文档：
  - `product/16-委托第二批研发契约.md`
  - `RB2-review.md`
  - `00-总控联调清单.md`（只新增了「第二批（W 包）」一节）
  - **交接单必须一起提交**：28 号脚本的 S2 检查读 `/opt/jdy2/src/product/partner-handoff`。

**核对后认定不是第二批的已修改文件**（不提交）：
- ai-service：除 `BillingClient.php`、`bootstrap/providers.php` 以外的全部（AG1 / AG2 / MG），包括 `.env.example`、`routes/api.php`、`PlanGate.php`
- billing-service 全部（市场）
- docgen `routes/api.php`（MG）
- page-service 的 `Llm/*`、`Page/Assistant/*`、`bootstrap/app.php`、`config/models.php`、`routes/api.php`（AG）
- partner `Score/Listeners/EventIngest.php`、`Score/Support/Defaults.php`、`database/seeders/DatabaseSeeder.php`（市场 MB）
- vueweb `service/api/billing.ts`、`typings/billing.d.ts`、`plan-center/modules/orders-tab.vue`（市场 MH）
- vueweb `ai-studio/index.vue`、`chat-panel.vue`（AG）

**任务说明里点名可能混合、核对后其实是纯第二批的**（整文件进清单）：

| 文件 | 核对结果 |
|---|---|
| `server/apply-overlay.sh`、`server/lib.sh`、`server/jdy2.conf.example`、`server/07-cron.sh`、`server/22-page-service.sh`、`server/25-installer-service.sh` | 全部 hunk 都是 WK / XB2 / W5 的，没有市场、H5、AI 的改动 |
| 网关 `InjectPartnerMenus.php`、partner `MenuContext.php` | 只加了残留清理菜单 1 行 |
| `page-service/bootstrap/providers.php` | 只有 W5 一行 |
| installer `phpunit.xml`、`.env.example` | 都是 W1 / XB2 的改动 |

`installer-service/app/Providers/AppServiceProvider.php` 和 `bootstrap/app.php` 里有 W1 给市场留的自动发现，带 `is_file` 守卫：没有市场文件时不生效，所以没拆。

composer 文件没有任何改动。

## 2. 混合文件补丁（RC-batch2-mixed.patch）

| 文件 | 第二批取什么 | 留在工作区给别的项目 |
|---|---|---|
| `ai-service/bootstrap/providers.php` | W3 的 `Jdy2DelegateBillingServiceProvider` 一行 | AG1 的 `LlmServiceProvider` 一行 |
| `installer-service/app/Http/Controllers/TaskController.php` | W1 的全部 hunk（Dispatcher、lane、企业锁、`claim(…,'http')`、kick、index 筛选）；`kind` 校验用 `Rule::in($this->registry->kinds())` | 市场 MI 的 `array_diff(…, \App\Market\Services\MarketTasks::KINDS)` |

**TaskController 是交接单没提到的引用断裂**：
- 工作区版本里，`kind` 校验无条件引用 `\App\Market\Services\MarketTasks`。
- 只提交第二批时，这个类不存在，**所有建任务请求都会 500**，沙箱克隆、发布、回滚全部不可用。
- 补丁里恢复成 W1 的写法：W1 的 `W1SchedulerTest::test_store_assigns_lane_and_company_lock_then_dispatches` 断言 `kind=install`（市场注册的类型）可以建任务，正好对应这个写法。
- 补丁里那一行加了 `// … RC 切分 …` 注释，说明市场的过滤随市场一起提交。

提交后，工作区里这两个文件仍会显示 M，剩下的是 AG / MI 的改动，留给它们各自的提交。

提交命令（总控执行）：

```bash
cd /Users/apple/Desktop/claude-project/low-code
grep -v '^#' product/partner-handoff/RC-batch2-files.txt | sed 's/[[:space:]]*#.*$//' | grep -v '^$' | tr '\n' '\0' | xargs -0 git add --
git apply --cached product/partner-handoff/RC-batch2-mixed.patch
git diff --cached --stat | tail -1    # 预期 181 个文件（178 + RC.md + 2 个混合）
git commit -m "feat(partner): 委托与沙箱第二批（W1–W5、WK、XB2）"
```

RC-batch2-files.txt 和 RC-batch2-mixed.patch 本身不在清单里，提交后会留在工作区（untracked）。

## 3. 副本组提交后的检查

做法：复制 `.git` 到副本，`checkout HEAD`，按清单 `git add`，再 `git apply --cached` 补丁，然后提交，得到 180 个文件，13089 行增、361 行删。之后把副本工作区重置成提交后的树，在树上做检查。

| 检查 | 结果 |
|---|---|
| 在 partner / installer / kit / 网关和服务 overlay / server 脚本 / ai 和 page 的 Provider / 前端第二批文件里 grep `App\Market`、`MarketTasks`、`Merge3`、`MarketListing`、`MarketFulfil`、`MarketCooperations`、`ModelGateway`、`SessionContext`、`LlmService`、`Infrastructure\Llm`、kit 的 `Portable / Archive / Inventory / Adapters / Mapping / Security` | 改完 TaskController 后只剩 installer `AppServiceProvider` 里带 `is_file` 守卫的自动发现，以及 `TaskRegistry` 里的注释，**没有断裂** |
| 类引用解析（第二批 PHP 文件里的 `use`、`::class`、`new`，按服务映射到文件；overlay 的上游类对照 `upstream/newcube`） | 全部能解析。kit 的 `Tests\Support\*` 在 `tests/Support` 下 |
| 前端 import 解析（第二批 vue / ts 文件，`@/` 对照 overlay 和 `upstream/vueweb/src`） | 全部能解析，没有引用 `tenant-diff`、`market*` |
| `bash -n` 全部 `server/*.sh`（34 个）和 `installer-service/tests/RealEnv/run.sh` | 全过 |
| patches.d | 57 的锚点是上游的 `App\Providers\AppServiceProvider::class,`，78 的锚点是上游 `storage.ts` / `main.ts` 原有行，都不引用 17 / 59 / 79。59 对 forms 的 `providers.php` 用同一锚点各插一行，彼此独立 |
| `php -l` | **没做**：本机没有 php；没有服务器 ssh 权限（被拒），所以没在服务器上跑。请在有 php 的机器上，于仓库根目录执行：`grep -v '^#' product/partner-handoff/RC-batch2-files.txt \| sed 's/[[:space:]]*#.*$//' \| grep '\.php$' \| xargs -n1 php -l \| grep -v '^No syntax'`；再对两个混合文件各跑一次 `php -l`。WK / XB2 当时已在服务器副本上跑过 phpunit 全量，能部分替代 |

## 4. SW_STD_JOIN v2 草稿怎么发布（用户已同意；以下命令**没有执行**）

- 24 号脚本会跑 `db:seed`。`FlowSeeder::applyUpgrades()` 在当前最高版本是 1、并且没有草稿时，写入 v2 草稿（`UPGRADE_STATUS='draft'`）。
- **没有专门的 artisan 命令**（Flow 模块只有 `partner:flow tick|outbox|pay-sync`）。现成的发布入口是 `DefinitionService::publish()`：会校验、编译，写 `published_by`，并记审计 `flow.publish`。

调用方式（任选一种）：

1. **平台界面（推荐，留下真实操作人）**：平台管理员进「伙伴流程 → 流程设计器」，打开 SW_STD_JOIN，点「发布」。
2. **平台接口**（等价于第 1 种，用平台管理员的登录 token 经网关调）：
   ```
   POST /api/v1/partner/admin/flow/flows/SW_STD_JOIN/publish
   ```
3. **服务器 artisan tinker**（tinker 在 `require` 里，`--no-dev` 也有）。`<平台管理员用户id>` 换成真实 id，第一批的系统操作账号是 1：
   ```bash
   cd /opt/jdy2/partner-service && runuser -u nginx -- php artisan tinker --no-interaction \
     --execute='dump(app(\App\Modules\Flow\Services\DefinitionService::class)->publish("SW_STD_JOIN", <平台管理员用户id>, null));'
   ```

发布前后的检查：

```bash
mysql jdy2_partner -e "SELECT flow_code,version,status,published_at,published_by FROM pf_flow_versions WHERE flow_code='SW_STD_JOIN' ORDER BY version"
# 发布前应看到 v1 published、v2 draft；发布后 v2 published，v1 保持 published（在途实例按 v1 跑完）
```

注意：
- 发布后，标准档入驻要过「平台审核」节点。先给 `PARTNER_REVIEW` 审核岗配至少 2 位平台管理员（W5 演练手册 0.4，28 的 S5.REVIEW 也查这一项）。
- B 包的用例 `OnboardingFlowTest::test_standard_plan_free_flow` 只在 sqlite 种子上跑，种子仍是 draft，所以不受线上发布影响。

## 5. 部署顺序（依据 WK §4、XB2 §4、W3 / W4 / W1 迁移）

前提：
- 每一步都要用户同意后才执行（见 memory：服务器改动须确认）。
- 开关保持关闭：委托、沙箱、强制项。按 W5 演练手册分步打开。
- 用户已决定不用身份桥，不跑 12。28 的 `S1.CALLER.bridge` 届时按 `JDY2_B2_SKIP` 走书面确认。

| # | 步骤 | 体检命令 |
|---|---|---|
| 0 | 本地按第 2 节提交，push 到裸库 dev。服务器做备份，仿照 `/root/jdy2-prepartner-20261207` 建 `/root/jdy2-preb2-<日期>`：备份 `jdy2_partner`、`jdy2_installer`、users / company 库、各 `.env`、`jdy2.conf`、代码目录。把 `/opt/jdy2/src` 换成新提交的 `git archive`，旧的留作 `src.prev-b2`。**只有归档提交才能保证市场、AI、H5 的未提交文件不上服务器** | `test ! -e /opt/jdy2/src/market-service && test ! -e /opt/jdy2/src/overlay/patches.d/17-market-gateway.mjs && test ! -e /opt/jdy2/src/installer-service/app/Market && echo CLEAN` |
| 1 | 依次跑 `sync-src.sh bin`、`overlay`、`packages`、`partner-service`、`installer-service`、`ai-service` | `ls /opt/jdy2/overlay/patches.d/ \| grep -E '^(17\|59\|79)-'` 应为空；`ls /opt/jdy2/bin/28-partner-batch2.sh` |
| 1b | **page-service 不归 sync-src 管**（WK §4 写了「sync-src … page-service」，但 sync-src 并不支持 page-service）。手工放入 W5 的 4 个文件：`app/Providers/Jdy2InternalTokenServiceProvider.php`、`config/jdy2_internal.php`、`bootstrap/providers.php`、`tests/Feature/Jdy2InternalTokenTest.php`。先 `diff /opt/jdy2/src/page-service/bootstrap/providers.php /opt/jdy2/page-service/bootstrap/providers.php`，确认线上只差这一行 | `grep -c Jdy2InternalTokenServiceProvider /opt/jdy2/page-service/bootstrap/providers.php` 应为 2（use + 注册） |
| 2 | `bash /opt/jdy2/bin/25-installer-service.sh`（kit_switch 换 kit、生成 `JDY2_INSTALLER_UNDO_TOKEN`、migrate `610001`） | `bash /opt/jdy2/bin/25-installer-service.sh selftest`；`diff -rq /opt/jdy2/packages/jdy-tenant-kit/src /opt/jdy2/installer-service/vendor/jdy2/tenant-kit/src`；`mysql jdy2_installer -e "SELECT migration FROM migrations WHERE migration LIKE '2026_12_09_610001%'; SHOW TABLES LIKE 'installer_%'"`（应有 `installer_company_locks`、`installer_oss_maps`） |
| 3 | `bash /opt/jdy2/bin/24-partner-service.sh`（migrate `500002`、`600001`、`600002`；`db:seed` 写 v2 草稿；带 MenuContext） | `curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:9229/up`（200）；`mysql jdy2_partner -e "SELECT migration FROM migrations WHERE migration REGEXP '2026_12_09_(500002\|600001\|600002)'; SHOW COLUMNS FROM pt_admin_requests LIKE 'first_review%'; SHOW TABLES LIKE 'sbx_residuals'"`；`cd /opt/jdy2/partner-service && php artisan route:list --path=admin/delegations \| grep -E 'summary\|force-terminate'` |
| 4 | `bash /opt/jdy2/bin/22-page-service.sh`（写 page 的 `INTERNAL_SERVICE_TOKEN`） | 脚本日志里有「服务间口令：Provider 已注册，.env 有 INTERNAL_SERVICE_TOKEN」；`grep -cE '^INTERNAL_SERVICE_TOKEN=.+' /opt/jdy2/page-service/.env`（1） |
| 5 | `bash /opt/jdy2/bin/apply-overlay.sh all`：backend 部分打 57 补丁、写三个服务的撤销口令、跑 users `700001` 迁移、`partner_b2_selfcheck`、平滑 reload php-fpm；frontend 部分打 78 补丁并自检残留页路由 | 日志 `AUDIT_WARN` 为 0（撤销口令四方一致）；`grep -c 'jdy2-W1:' /opt/jdy2/newcube/services/{company,forms,print}-service/bootstrap/providers.php`（各 1）；`cd /opt/jdy2/newcube/services/users-service && php artisan list \| grep delegation-session-flush`；`php artisan migrate:status \| grep 700001` |
| 6 | **ai-service 要重新部署**：W3 改了 `BillingClient` 并新注册了 Provider，队列 worker 要 `queue:restart` 才会换上新代码。跑 `bash /opt/jdy2/bin/08-ai-service.sh`（composer、`optimize:clear`、migrate（本批没有 ai 迁移）、reload、`queue:restart`）。最小替代做法：`artisan optimize:clear` 加 `queue:restart`，再 reload php-fpm | `grep -c Jdy2DelegateBillingServiceProvider /opt/jdy2/ai-service/bootstrap/providers.php`（1）；`grep -c LlmServiceProvider /opt/jdy2/ai-service/bootstrap/providers.php`（0）；`tail -3 /opt/jdy2/logs/ai-worker.log`；ai `/up` 返回 200 |
| 7 | `bash /opt/jdy2/bin/07-cron.sh`（加 `jdy2:delegation-session-flush`） | `grep -l delegation-session-flush /etc/cron.d/jdy2-*`；`systemctl is-active crond`；1 分钟后 `tail /opt/jdy2/logs/delegation-session.log` |
| 8 | `bash /opt/jdy2/bin/05-frontend.sh`（前端重建，含 78 补丁和残留清理页） | `grep -rl partner-sandbox-residuals /opt/jdy2/vueweb/dist/assets \| head -1`；`grep -rl '入驻必交预存款' /opt/jdy2/vueweb/dist/assets \| head -1`（dist 实际路径以 05 输出为准） |
| 9 | `bash /opt/jdy2/bin/harden.sh`（权限归位，25 换了 vendor）；`bash /opt/jdy2/bin/health.sh` | health 全绿 |
| 10 | 发布 SW_STD_JOIN v2（第 4 节）；`PARTNER_REVIEW` 岗配满 2 人 | 第 4 节的 SQL |
| 11 | `bash /opt/jdy2/bin/28-partner-batch2.sh check`（只读） | 预期仍不满足的项：S1V.*（强制项没开）、S1.CALLER.bridge（不用身份桥）、S1.LOG.*（72 小时日志窗口）、S7.TEST（没填测试企业），以及审核岗没配满前的 S5.REVIEW。S2 / S3 / S4 / S5 / S6 / S7.PTMIG 应全部通过 |

之后按 W5 演练手册第 1–5 节执行：建测试企业 → `28 enforce` → 观察 3 天 → `28 open` → 演练 A / B / C。

## 风险和提醒

- TaskController 的市场引用如果没拆掉，就会出现第 2 节说的问题：建任务全部 500。按本补丁提交即可避免。
- 以后市场 MI 提交时，要把 `array_diff(…MarketTasks::KINDS)` 加回来；MG / AG 提交时，ai `providers.php` 要保留 W3 那一行（00 清单已记）。
- `php -l` 没有在本机执行，见第 3 节。
