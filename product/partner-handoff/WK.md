# WK 交接单：委托与沙箱第二批 集成（2026-12-07）

依据：`product/16-委托第二批研发契约.md`、W1–W5 交接单、`00-总控联调清单.md`「第二批（W 包）」。只做集成，没有重写各包逻辑。
约定执行：没执行改变 git 状态的命令；没改 `/opt/jdy2`、`/etc`；没重启服务；没写线上库；没跑 `server/*.sh` 的写操作（28 只在 `/tmp` 副本跑 check 和 `--dry-run`）。服务器只用了 `/tmp/jdy2-b2-WK/`，以及临时库 `jdy2_tmp_b2_WK_{partner,installer,users}`（已删）。没有写入或打印任何密钥值。市场文件（`market-service`、`installer-service/app/Market`、kit 新目录、网关 Market*、billing）一个都没改。

## 1. 做了什么（文件清单）

### 1.1 菜单与路由（W1 §4）

| 文件 | 改动 |
|---|---|
| `overlay/newcube/backend/app/Http/Middleware/InjectPartnerMenus.php` | `PLATFORM_ITEMS` 在「委托监管」后面加了 `platform-manage_partner-sandbox-residuals => 沙箱残留清理 / menu-cube`。不放进 `DELEGATION_KEYS`，因为第一批留下的残留在委托开关关着时也要能处理。 |
| `partner-service/app/Modules/Core/Services/MenuContext.php` | `PLATFORM_ITEMS` 加同一个 key。**W1 交接单里没写这一步，但必须要有**：网关只下发 menu-context 返回的 `platform` 列表和自己白名单的交集，只改网关的话菜单出不来。 |
| `overlay/newcube/backend/tests/Feature/Jdy2PartnerGatewayTest.php` | `test_whitelist_covers_every_contract_route_key` 的契约 key 表加了这个 key。这条用例本来就禁止白名单里出现表外的 key。 |
| `overlay/vueweb/src/components/partner/partner-routes.ts` | import W1 的 `partnerSandboxResidualsRoutePatches`，在「委托监管」后面并进 `partnerRoutePatches`。标题沿用 W1 的设置，另外补了 `localIcon` 和 `requiresServerMenu: true`（没下发菜单的人直接输地址进不来）。 |
| `server/apply-overlay.sh`（do_frontend） | 页面目录存在时，自检 partner-routes.ts 已经并入 `partnerSandboxResidualsRoutePatches`，没有就 die（写法同 G 的 delegationReviewRoutePatches）。 |

### 1.2 部署链路

| 文件 | 改动 |
|---|---|
| `server/apply-overlay.sh` `partner_migrate` | 迁移清单加了 users-service `2026_12_09_700001_create_jdy2_delegate_session_outbox_table`（W3）。update.sh 的整体 migrate 本来就会跑到它，这里保证单独跑 `apply-overlay.sh backend` 时也能跑到。 |
| `server/apply-overlay.sh` 新增 `partner_b2_selfcheck`（由 `partner_selfcheck` 调用，放在「没有 partner 口令就返回」之前） | 结构自检，不过就 die：<br>• 三个 `jdy2-W1:` marker（补丁 57）；<br>• 9 个 W1 / W3 新 PHP 文件的语法；<br>• company / forms / print 三个撤销口的路由；<br>• users 的 `jdy2:delegation-session-flush` 命令。<br>**口令一致性自检**：company / forms / print 的 `INTERNAL_SERVICE_TOKEN` 与 installer 的 `.env` 是否一致。用 lib 新增的 `env_same` 在 bash 里比较，不打印、不进参数；不一致只告警（计入 AUDIT_WARN），因为后果是回滚退回老做法，不会报错。本机没装 installer 时跳过。 |
| `server/apply-overlay.sh` 新增 `fpm_reload_after_backend`（do_backend 末尾） | 先 `php-fpm -t`，通过才 `systemctl reload php-fpm`（平滑 reload）；不通过只告警。各池开了 `validate_timestamps`，这一步是兜底，保证 57 / W3 新注册的 Provider 一定生效。update.sh 之后还会再 reload 一次，重复无害。 |
| `server/lib.sh` | 新增 `env_same <键> <文件1> <文件2>`（只读）。 |
| `server/07-cron.sh` | `/etc/cron.d/jdy2-maintenance` 加一条，每分钟以 nginx 用户在 users-service 跑 `flock -n …/run/delegation-session-flush.lock … artisan jdy2:delegation-session-flush`，输出到 `logs/delegation-session.log`。同时补了 `ensure_run_lock delegation-session-flush.lock` 和建日志文件。文件每次整体重写，幂等。 |
| `server/22-page-service.sh` | 第 0 节加 `ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN`：和 apply-overlay 同一个键，已有就只读出来。第 2 节 .env 加 `set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"`（W5 §4 原文）。第 8 节健康检查加一行：Provider 已注册、.env 有这个键（只看有没有）。**没加 `config:cache`**：这个脚本一直用的是 `optimize:clear`，不缓存配置，.env 每次请求都会读，加了反而改变现有行为。 |
| `server/25-installer-service.sh` | **新发现的部署缺陷，已修**：kit 是 path 仓库（`symlink:false`，拷贝进 vendor），lock 里的 reference 只跟着 kit 的 composer.json 变。kit 代码改了、composer.json 没变时，`composer install` 认为没有变化，vendor 里留的还是旧 kit，结果 W1 的 `UndoCapableWriter` 找不到，发布、回滚全部报 Error（副本里实测 9 个用例 Error）。现在 `composer install` 之后先 `composer reinstall jdy2/tenant-kit`，再 `diff -rq packages/…/src vendor/…/src`，不一致就 die，最后 `dump-autoload -o --no-dev`。 |

迁移落在哪一步（都已核对）：

| 迁移 | 在哪一步跑 |
|---|---|
| installer `2026_12_09_610001` | 25 的整体 `migrate` |
| partner `2026_12_09_500001`、`500002`、`600001` | 24 的整体 `migrate` |
| users `700001` | update.sh 整体 migrate，加上 apply-overlay `partner_migrate` |
| 补丁 57 | `patch-upstream.mjs` 自动加载 patches.d |

### 1.3 28 的 S3 与 W1 / W4 实际交付核对（`server/28-partner-batch2.sh`）

- **S3.DEL**：补上 company 的 `Jdy2SandboxUndoPublishController`。原来只查 forms / print 两个。
- **新增 S3.P57**：查三个 `jdy2-W1:` marker。
- **新增 S3.UNDOTOK**：查三服务与 installer 的口令是否一致。
- **S3.QUEUE**：原来只查 installer 的 `ResidualCleanupHandler`，现在改成同时查：
  - partner 的 `ResidualService`、`AdminResidualController`；
  - installer 的 `ResidualCleanupHandler`；
  - `TaskRegistry` 里有 `residual_cleanup → ResidualCleanupHandler`。
- **新增 S3.QTBL**：表 `sbx_residuals`。
- **S3.DISP**：在 `LaneRegistry` 之外加查 `Dispatcher`。
- **新增 S3.LOCK**：表 `installer_company_locks`、`installer_oss_maps`。
- **S3.OSS**：在 `OssCopier` 之外加查 `OssClient`。
- **S3.MIG**：改为精确匹配 `2026_12_09_610001`。
- **S7.PTMIG**：改为精确匹配 `500001`、`500002`、`600001`。原来按 `2026_12_09_5*` 前缀匹配，第一批之后的 500001 已经能让它通过，W4 的 500002 有没有跑都看不出来。
- 新增函数 `has_table`、`installer_b2_tables`、`undo_tokens_match`，都只读，口令只在 shell 里比较。
- **顺带修了 28 的一个真 bug**：脚本开了 `pipefail`，`f_rest_covered` / `handoff_row` 用 `… | grep -q` 收尾时，上游会收到 SIGPIPE（退出码 141），整条管道被判失败，S2.REST 恒报「缺结论 10 11 15 16 18 19 22 23 24 25 26」（W5 当时也是这个结果）。现在改成 `grep … >/dev/null`，S2.REST 已通过。

### 1.4 W5 遗留：平台套餐页提示

- `overlay/vueweb/src/views/platform-manage/partner-plans/modules/plan-editor.vue`（「保证金」标签页）：
  - 表单项改名为「入驻是否必交预存款」；
  - 旁边加标签「必交 ¥X / 不必交」；
  - 提示改用 W5 建议的文案：「元；大于 0 = 入驻必须预存不少于此数（不足部分并入入驻缴费单），0 = 入驻不要求预存款」。
- `…/partner-plans/index.vue`：在「保证金」列后加一列「入驻必交预存款」，`prepay_required_cents > 0` 时显示金额，否则显示「否」。
- 只改展示，字段、接口、金额都没动。

## 2. 怎么验证的（服务器 `/tmp/jdy2-b2-WK/`）

准备：
- 本地仓库 rsync 到 `src/`。
- `cp -a /opt/jdy2/newcube`：删掉所有 `.env`，测试时 DB / Mongo / Redis 端口都指向 1，防止打到线上库；composer 补装 dev 依赖。
- vueweb 做 rsync，node_modules 用软链。
- partner / installer 的代码来自 src，vendor 从 /opt 用 `cp -a` 复制，再用 composer 补装 dev 依赖。

| 项 | 结果 |
|---|---|
| 补丁连跑两次（newcube） | 第一次新打 8 处：57 的 3 处、市场 17 / 59 的 5 处。第二次 131 处全是「已打过」，0 处新打。退出码都是 0 |
| 补丁连跑两次（vueweb） | 第一次新打的包括 78 的 storage.ts / main.ts 4 处，以及 rsync 覆盖后重打的计费小补丁。第二次 275 处全是「已打过」，0 处新打 |
| 网关全量 | 叠新 overlay 前的基线：228 个用例，18 个失败。叠新 overlay 后：264 个用例（新增 W2、市场等），18 个失败。用 junit 失败清单逐条 diff，**完全相同**，都是 Dashboard / Forms / SystemApps 等存量用例。`Jdy2PartnerGatewayTest`（含改过的白名单用例）、`MarketGatewayTest` 都通过 |
| partner-service 全量 | 304 个用例，3135 条断言，全过；10 个跳过（原有的 MySQL 并发用例）。包含 MenuContext 的改动 |
| installer 全量 | 先是 29 个用例里 9 个 Error（`UndoCapableWriter` not found，原因见 1.2 的 25 号脚本）。`composer reinstall jdy2/tenant-kit` 后 29 个用例、241 条断言全过 |
| kit tests/Unit | 24 个用例、162 条断言，全过（用 installer 的 vendor 加自写的 bootstrap） |
| company 委托 / 沙箱 | `Jdy2DelegationCompanyTest`、`Jdy2DelegationShadowMembersTest`、`Jdy2SandboxCompanyTest`、`Jdy2SandboxUndoPublishTest`、`tests/Unit/Jdy2Delegation`：27 个用例、192 条断言 OK |
| forms 委托 / 撤销 | `Jdy2DelegationInstancesTest`、`Jdy2DelegationInstancesE2ETest`、`Jdy2SandboxUndoDefinitionsTest`：15 个用例 OK，6 个跳过（E2E 默认要真实库环境变量才跑） |
| users 委托 | `Jdy2DelegationSessionOutboxTest`、`Jdy2DelegationTokenTest`、`Jdy2NotifySmsTest`：30 个用例、197 条断言 OK |
| print 撤销 | `Jdy2SandboxUndoPrintTemplatesTest`：2 个用例 OK |
| 路由 / 命令 | `route:list` 能看到 company `DELETE internal/jdy2/form-publish/{systemAppId}/{columnId}`、forms `DELETE …/form-definitions/{id}`、print `POST …/print-templates/{id}/restore`；users 有 `jdy2:delegation-session-flush` |
| 迁移（MySQL 临时库） | partner 全量 migrate，其中 500001、500002、600001 都是 DONE；installer 的 610001 是 DONE，users 700001 按 `--path` 跑也是 DONE。这三处第二次再跑都是「Nothing」。information_schema 能查到 `sbx_residuals`、`installer_company_locks`、`installer_oss_maps`、`jdy2_delegate_session_outbox`。临时库已删，剩 0 个 |
| `partner_b2_selfcheck` | 用 harness 套在副本上跑：company / forms 的口令写成相同的测试值、print 写成不同的测试值。结果：marker、路由、命令、语法全过，只有 print 报口令不一致，AUDIT_WARN=1，符合预期 |
| vue-tsc | src 错误：基线 167 个，叠新 overlay 后 167 个（≤ 170）。错误清单去掉行号后逐条 diff，完全相同；partner 相关目录 0 个 |
| vite build | 成功（输出到副本的 dist）。产物里能找到 `partner-sandbox-residuals` 路由和「入驻必交预存款」文案 |
| 脚本语法 | 服务器上 `bash -n` lib / apply-overlay / 07 / 22 / 25 / 28 全过 |
| 28 dry-run（副本 `bin/`，交接单目录指向 src/product） | 全部跑完，jdy2.conf 的 mtime 没变，backup 目录没有新增 `b2-*`：<br>• `check` 40 项不满足，退出码 1；<br>• `open --dry-run` 34 项，退出码 1；<br>• `enforce --dry-run` 7 项，退出码 1；<br>• `close --dry-run` 退出码 0（两个键已是 false） |

**28 不满足项（线上还没部署第二批，都是预期内的）**：
- **S1（enforce 前置条件）**：
  - `S1.CALLER.bridge`：bridge 的 .env 缺口令，要重跑 12，需用户同意；
  - `S1.CALLER.page`、`S1.CODE.page`：page 还没按新 22 部署；
  - `S1.LOG.users/company/forms/workflow`：72 小时内有告警，分别是 6、102、34、1 条，主要来自 page-service。
- **S1V.***：强制开关没开。
- **S2.F9 / F12 / F14 / F20**：W2 / W4 的代码还没部署到 /opt。
- **S3.DEL / P57 / QUEUE / QTBL / DISP / LOCK / OSS / MIG**：W1 还没部署。S3.UNDOTOK、S3.H 已通过。
- **S4.ROUTE**、**S5.PREFILL / REFUND / SEED**：没部署。
- **S5.REVIEW**：审核岗 0 人。
- **S6.W3MIG / W3CRON**：没部署。
- **S7.PTMIG**：没部署。
- **S7.TEST**：没填测试企业。

在副本里核对过：S2–S5 查的所有文件、marker、`residual_cleanup` 映射、`force-terminate`、`applyUpgrades`、`$body['revert']` 都存在，部署后这些项会通过。


## 3. 与契约不一致的地方及理由

1. **改了 partner-service 的 `MenuContext.php`**。这个文件不在任何 W 包白名单里，但不改它残留清理菜单就出不来（理由见 1.1）。只加了一个 key，partner 全量测试通过。
2. **改了 25-installer-service.sh**。任务清单里没有这一项，但不改的话按现有流程（sync-src 不碰 vendor，再跑 25）部署 W1，installer 发布、回滚会全部失败。
3. **改了 28 的 `handoff_row` / `f_rest_covered`**（pipefail 的 bug），不只是改 S3 的名字。
4. **22 没加 `config:cache`**（W5 §4 建议「写完 config:cache」）：理由见 1.2。
5. **apply-overlay 加了平滑 reload**。原来 apply-overlay 不 reload，依赖 opcache 时间戳校验；W1 要求「重启 company / forms / print 的 fpm，或清 opcache」，这里用 `php-fpm -t` 加 reload 兜底。

## 4. 需要别的包配合 / 部署顺序

- **部署顺序**（演练手册第 0 节可按这个补）：
  1. `sync-src.sh` 同步 overlay、packages、partner-service、installer-service、page-service、bin；
  2. **25**（重装 kit、跑 610001）；
  3. **24**（跑 500002、600001，MenuContext）；
  4. **22**（page 写口令）；
  5. `apply-overlay.sh all`（57、W3 迁移、自检、reload）；
  6. **07**（加 cron）；
  7. **05**（前端重建）；
  8. 最后 `28 check`。
- **bridge**：重跑 12 要用户同意，WK 没动。
- **W3 / MG**：`ai-service/bootstrap/providers.php` 现在只有 W3 那一行。市场的 MG 加自己那一行时，两行都要保留。
- **W4 演练走查**（委托标签页 F5 刷新、浏览器实点）仍按 W4.md 和演练手册在线上做，WK 没在浏览器实点。
- 残留清理菜单要等 24 重跑后才出现：menu-context 缓存 60 秒，网关缓存 60 秒。

## 5. 已知问题

- 残留清理菜单不受委托开关控制，平台管理员一直能看到，队列为空时页面就是空的。如果希望开关关着时隐藏，把 key 加进 `InjectPartnerMenus::DELEGATION_KEYS`，并在 MenuContext 里同样过滤。
- `partner_b2_selfcheck` 的口令一致性只告警、不 die。apply-overlay 第一次跑时，如果 25 还没跑，installer 的 `.env` 可能没有新口令，会出现告警，重跑 25 后再跑 apply-overlay 即可。
- 网关 18 个存量失败、vue-tsc 167 个存量错误都和本批无关，没有处理。
- 市场的半成品（补丁 17 / 59、网关 Market*、kit 新目录）都叠进了副本，本次回归里没有发现由它们引起的失败。
- `/tmp/jdy2-b2-WK` 已删除；临时库 `jdy2_tmp_b2_WK*` 剩 0 个。
