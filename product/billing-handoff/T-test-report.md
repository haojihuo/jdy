# T 集成测试报告（套餐 / 钱包 / 支付，A–G 合并后的工作树）· 2026-12-07

在开发服务器 `/tmp/jdy2-billing-T/` 里做（跑完已删除整个目录和一次性库 `jdy2_billing_test_t`）。没碰 `/opt/jdy2`、`/etc`、正式库和服务进程，没跑 `server/*.sh`，没执行任何改变 git 状态的命令。
上游取 `git -C /opt/jdy2/{newcube,vueweb,crontab} archive HEAD`（与本地 `upstream/` 同一提交：newcube bc5cfeb、vueweb 8991530、crontab d1c0c7d）。
PHP vendor 一律 `cp -a`（不软链），再在副本里 `composer install` 补 dev 依赖；前端 node_modules 也是 `cp -a` 一份到 /tmp（见 §5 原因），没写现网 node_modules。
「基线」= `git archive HEAD overlay`（即没有 billing 改动的 overlay + patches.d 里没有 15/50/75/76），与工作树版本在同一份上游上对比。

## 总表

| # | 项目 | 结果 |
|---|---|---|
| 1 | billing-service phpunit（sqlite） | OK 54 tests / 505 assertions |
| 1 | billing-service phpunit（MySQL 8.0.46 一次性库） | OK 54 / 505 |
| 1 | `tests/Concurrency`（BILLING_TEST_MYSQL=1，8 进程真并发） | OK 3 / 7，连跑 3 次都过 |
| 2 | ai-service 全量 | OK 828 / 20348 |
| 2 | page-service 全量 | OK 9 / 34 |
| 2 | docgen-service 全量 | OK 73 / 1084 |
| 2 | survey-service 全量 | OK 42 / 447 |
| 2 | weboffice-service 全量 | OK 69 / 444 |
| 3 | patch-upstream.mjs（newcube）两遍 | 第 1 遍新打 114 处（基线 100 → billing 14 处：15 号 2 处、50 号 12 处），第 2 遍新打 0 / 已打过 114，均 exit 0 |
| 3 | C 的单测（tests/Unit/Jdy2Billing） | company 27/65、forms 4/8、oss 4/8、datafactory 7/22、users 6/7，全 OK |
| 3 | D 的 Jdy2BillingGatewayTest | OK 33 / 146 |
| 3 | 网关全量 + 5 个上游服务全量 vs 基线 | 失败集合逐条（类名 + 用例名）完全相同，**0 个新失败**（见 §3） |
| 3 | `php -l` overlay/newcube 全部 PHP + 被 15/50 补丁改过的文件 | 207 个文件，0 错误 |
| 4 | crontab apply-patches.php ×2 + billing-apply-patches.php ×2 | 审计 21 处→第 2 遍 0 处；billing `--check` 可打 5 → 打 5 → 第 2 遍「已打过 5」；`php -l` 13 个文件全过 |
| 4 | CrontabBillingTest | 首跑 **1 失败**（测试夹具过期，已修，见「改动」）；修后 OK 7 / 23 |
| 5 | patch-upstream.mjs（vueweb）两遍 | 第 1 遍新打 244（基线 227），第 2 遍新打 0 / 已打过 245，exit 0 |
| 5 | `vite build` | Build successful（exit 0）；产物有 billing-admin / billing-format / billing-quota-dialog 分包；基线同样 exit 0 |
| 5 | `vue-tsc --noEmit --skipLibCheck` | 168 个错误，基线 168 个；0 个新错误（只有一条老的 locale 报错文字里的键数变了，见 §5） |
| 6 | `bash -n server/*.sh`（31 个）+ jdy2.conf.example | 全过 |
| 7 | 跨包冒烟（artisan serve 127.0.0.1:19325 + MySQL 一次性库） | **43 / 43 通过**；`billing:reconcile` exit 0（checked=2 mismatches=0）；settle / lifecycle / pay-timeout / reconcile --dry-run 均 exit 0 |

## 我改过的文件

| 文件 | 原因 |
|---|---|
| `server/crontab-patches/billing-tests/CrontabBillingTest.php`（第 103 行） | 测试夹具过期：`billing-files/configs/jdy2_billing.php:261` 后来给 `/commit` 加了 `'strict' => true`（与 Laravel 侧 BillingGate 一致，超额不记账才能「本轮不发」），测试的期望 payload 没跟上。只在期望数组末尾补 `'strict' => true`，被测代码没动。 |

没有改其它文件。

## 1. billing-service

- sqlite：`php vendor/bin/phpunit` → OK (54 tests, 505 assertions)。
- MySQL：root 走 unix socket（`mysql --no-defaults`，不读口令文件）建 `jdy2_billing_test_t`，`DB_CONNECTION=mysql DB_DATABASE=jdy2_billing_test_t …` → OK (54, 505)，耗时 20s（确认确实连的 MySQL）。
- 并发：`BILLING_TEST_MYSQL=1 … phpunit tests/Concurrency` 三次 → 每次 OK (3 tests, 7 assertions)，无 skip。

## 2. 自建服务全量

vendor 从 `/opt/jdy2/<svc>` `cp -a`，`composer install` 补 phpunit。五个服务整套都过（数字见总表），与 B.md 报告的数字一致。

## 3. 上游 overlay（newcube）

组装：上游 archive → `rsync overlay/newcube/` → `node overlay/patch-upstream.mjs --newcube nc` 两遍；基线同样流程用 HEAD 的 overlay。
company / datafactory / users 的 vendor 从现网 `cp -a` 后 `composer install`；backend / forms / oss 用上游仓库里自带的 vendor（含 phpunit）。

全量结果（工作树 | 基线）：

| 服务 | 工作树 | 基线 | 新失败 |
|---|---|---|---|
| 网关 backend | 168 tests，18 failures | 135 tests，18 failures | 0 |
| company-service | 291，7 F | 264，7 F | 0 |
| forms-service | 220，45 E + 1 F | 216，45 E + 1 F | 0 |
| oss-service | 16，8 E | 12，8 E | 0 |
| datafactory-service | 331，130 E + 4 F，1 skip | 324，130 E + 4 F，1 skip | 0 |
| users-service | 141，11 F | 135，11 F | 0 |

比较方法：两边 `--log-junit`，取每个失败 / 错误用例的「类 + 方法名」排序后 `comm`，两边集合完全一样（新增 0、消失 0）。
上游老失败的性质（与本次无关）：forms / oss 是仓库自带 vendor 里缺 `Newcube\Nacos\…SetLocaleFromAcceptLanguage`；datafactory 是 `Target class [config] does not exist`（Unit 测试没起框架）；网关 18 个是 Dashboard / Forms / MemberMenuGrant / SystemApps / SystemColumns 的老用例。
**和 D.md 的差别**：D 报 17 个老失败，这里是 18 个，但基线同样 18 个，所以是环境差异（D 用的是现网 backend 副本 + composer install，这里用上游仓库自带的 vendor），不是新问题。

## 4. crontab

在 crontab 上游 archive 副本上：
- `apply-patches.php ct` 两遍：新打 21 → 0（已打过 21）。
- `billing-apply-patches.php ct --check --conf=<空 conf>`：可打 5 处；实打（空 conf）：打 5 处，没口令不生成 `jdy2_billing_config.php`；再用一份假 conf（测试口令）连跑两遍：都是「已打过 5 处」，生成的 config 0640，口令没回显。全程用 `--conf=` 指向 /tmp 里的假文件，没读 `/opt/jdy2/jdy2.conf`。
- `php -l`：Api.php、sendcompanymessage.php、configs/jdy2_billing.php、configs/jdy2_billing_config.php，以及审计补丁改过的 9 个文件，全过。
- `CrontabBillingTest`：首跑 `test_messages_consume_402_and_ok` 失败（期望 payload 少 `strict: true`），修夹具后 OK (7 tests, 23 assertions)。
- 小观察（不影响结果）：两个补丁脚本第二遍都会再输出「+ 新文件 …」（每次都重新复制新文件 / 重新生成 config），内容相同，幂等没问题，只是输出看着像新打。

## 5. 前端（vueweb）

组装：上游 archive → `rsync overlay/vueweb/` → `patch-upstream.mjs --vueweb` 两遍；基线同样流程用 HEAD overlay（不含 75 / 76 和 billing 文件）。
node_modules：一开始照 E / F 的做法软链，`vite build` 报 `Cannot find module '@sa/uno-preset'`：工作区包是相对软链 `../../packages/…`，按实际路径解析，软链到别处的 node_modules 就找不到（E / F 当时把 node_modules 软链到现网，所以能解析到现网的 packages）。另外 vite 会往 `node_modules/.vite-temp` 写打包后的配置，软链等于写现网目录。所以改为 `cp -a` 一份到副本里（含 `packages/*/node_modules`），没写现网 node_modules。

- 补丁：第 1 遍新打 244 处（基线 227），第 2 遍新打 0 / 已打过 245，exit 0。75 号 14 处、76 号 3 处全部打上。
- `vite build`：工作树 `Build successful`，exit 0（只有上游老的 sass `@import` 弃用提示）；产物里有 `billing-admin-*.js`、`billing-format-*.js`、`billing-quota-dialog-*.js/css`。基线同样 exit 0。
- `vue-tsc --noEmit --skipLibCheck`：两边都先 `vite build` 一次（让 elegant 路由类型重新生成，否则两边的路由联合类型不一样，没法逐条比）再跑。**工作树 168 个，基线 168 个**。去掉行号后逐条 `comm`：唯一不同的是 `src/locales/langs/{zh-cn,en-us}.ts` 那条上游老错误（TS2740 缺路由键）的提示文字里「... 50 more」变成「... 55 more」，原因是 76 号补丁给 locale 多加了 5 个平台费用路由标题，错误本身是同一条。在 `billing|plan-center|ai-quota|home/|quota-badge|user-avatar|request/index` 范围内 0 个错误。
- 注：第一次 vue-tsc 和 vite build 并行跑，工作树那边路由类型中途被 elegant 重生成，得到 168 vs 169 的假差异，已按上面的方法重跑，以重跑结果为准。

## 6. Shell

`bash -n` 对 `server/*.sh` 31 个文件全部通过；`jdy2.conf.example` 也过。

## 7. 跨包冒烟

在副本里起 billing-service：`.env` 用临时生成的测试口令（只在 /tmp 600 文件里，没打印）、一次性库 `jdy2_billing_test_t`、`BILLING_ENFORCE=true`、平台企业 1、上游地址指向不可达端口；`migrate:fresh`、`db:seed` 两遍（幂等）；`php artisan serve --host=127.0.0.1 --port=19325`（9225 没被占，也没用）。脚本 `smoke.py`（Python urllib）逐项断言：

| 场景 | 结果 |
|---|---|
| 内部 entitlements：无口令 / 错口令 / 拿网关口令冒充 → 403；带口令 → 200，edition FREE | PASS |
| 平台端 `PUT /admin/meters` 打开 docgen_docs、ai_concurrent_runs、ai_points 的 enforce | PASS |
| admin 路由不带 `X-Platform-Admin` → 403 `PLATFORM_ADMIN_REQUIRED`；不带网关口令 → 403 | PASS |
| `/check` FLOW 超额（FREE docgen_docs=20，qty 25）→ 402 `{code:QUOTA_EXCEEDED, message, data:{meter,name,unit,limit,used,need,can_overage,upgrade_to}}`；额度内 → 200 allowed | PASS |
| `/commit strict=true` 超额 → 402，used 仍为 0（没记账） | PASS |
| `/commit` 不带 strict 超额 → 200，used=25；同 idempotency_key 重放不重复记 | PASS |
| reserve 50 → reserved=50；带 reservation_id commit 12.5 → reserved=0、used=12（小数零头留存）；reserve 30 再 release → reserved=0；reserve 超可用 → 402 | PASS |
| 并发：同一 slot_key acquire 两次都 200、只算 1；第二个 slot_key → 409 `CONCURRENCY_LIMIT`；release 后 used=0 | PASS |
| `/overview` member：200，`viewer.finance=false`，递归检查无任何 `*_cents` / wallet 字段；super_admin：`viewer.finance=true`，有 wallet；member 调 `/wallet` → 403 `FINANCE_FORBIDDEN`；缺企业 / 用户头 → 401 | PASS |
| 双人复核：后台入账发起人自己审批 → 403 `TWO_PERSON_REQUIRED`，换人通过；调账自己审批 → 403 `TWO_PERSON_REQUIRED` | PASS |
| 对公转账充值 399 元（带 payee）→ 上传回单（REVIEWING）→ 平台待审列表里有 → 审核入账 → 钱包现金 39900 → 报价 BASIC_MONTH 39900 → 下单 → 余额支付 PAID → 重复支付不重复扣（现金 0）→ 概览 BASIC / ACTIVE，内部 entitlements 也是 BASIC | PASS |
| 平台企业 `/check` 超大量 → 放行（exempt） | PASS |
| `billing:reconcile` | exit 0，checked=2 mismatches=0 |

## 遗留 / 观察（没有改）

1. **业务拒绝被当错误写日志**：402 / 403 / 409 这类 `BillingException`（额度不足、余额不足、双人复核、渠道未开通等）每次都以 `ERROR` 级别带完整堆栈写进 `storage/logs/laravel.log`（冒烟 5 次请求就 5 条，单测一次跑下来 100+ 条）。上线后用户每次撞额度都会刷一条 ERROR，日志会很吵、真错误不好找。建议在 `billing-service/bootstrap/app.php` 的 `withExceptions` 里对 `BillingException` 加 `dontReport`（或 report 降级）。属于 A 的范围，fix 代理正在改 billing-service，这里没动。
2. 网关老失败数 18（D.md 写 17）：基线同样 18，属环境差异，不是新问题。
3. E / F 交接单里的前端验证是把 node_modules 软链到现网（会往现网 `node_modules/.vite-temp` 写临时文件）；以后做验证建议照本报告 §5 复制一份。
4. 本报告是针对开测时刻的工作树；总控提示 R-review 的修复代理正在改 billing-service 和各 billing 文件，修完需要重跑。

---

# 复测（R-review 修复落地后，2026-12-07 第二轮）

环境同上，换目录 `/tmp/jdy2-billing-T2/`（跑完已删）；一次性库 `jdy2_billing_test_t2`（phpunit）、`jdy2_billing_test_t2s`（冒烟）都已 DROP；临时起的 billing（127.0.0.1:19325）和假 company-service（127.0.0.1:19327）已停。vendor `cp -a` + `composer install`，node_modules `cp -a`（每棵树一份，含 `packages/*/node_modules`），没碰 `/opt`、`/etc`。基线仍是 `git archive HEAD overlay`。本轮**没有改任何文件**。

| # | 项目 | 结果 |
|---|---|---|
| 1 | billing-service sqlite / MySQL | OK 71 / 687（两边都是）；`php -l` 全部无错 |
| 1 | tests/Concurrency ×3 | OK 3 / 7，三次都过 |
| 2 | ai / page / docgen / survey / weboffice 全量 | OK 832 / 20366、11 / 45、73 / 1088、42 / 447、70 / 451 |
| 3 | patch-upstream（newcube）两遍 | 新打 114 → 0（已打过 114），基线 100，exit 0 |
| 3 | C 单测 | company 30 / 71、forms 4 / 8、oss 4 / 8、datafactory 9 / 30、users 6 / 7，全 OK |
| 3 | D Jdy2BillingGatewayTest | OK 33 / 146 |
| 3 | 全量 vs 基线（失败集合逐条比） | 网关 18 = 18、company 7 = 7（294 个用例）、forms 46 = 46、oss 8 = 8、datafactory 134 = 134（333）、users 11 = 11；**新增 0、消失 0** |
| 3 | `php -l` | overlay/newcube 188 个 PHP + 19 个被补丁改过的上游文件，0 错误 |
| 4 | crontab | 审计 21 → 0；billing `--check` 可打 5、无口令打 5 不生成 config、有口令两遍「已打过 5」、config 0640；`php -l` 13 个全过；`billing-tests` OK 9 / 39 |
| 5 | patch-upstream（vueweb）两遍 | 新打 244 → 0（已打过 245），基线 227 |
| 5 | vite build | 工作树、基线都 Build successful（exit 0） |
| 5 | vue-tsc（build 之后跑） | 工作树 168 = 基线 168；唯一差异仍是 locale 那条老 TS2740 的提示文字（「50 more」→「55 more」），0 新错误 |
| 6 | bash -n | 31 个 server/*.sh + jdy2.conf.example，全过 |
| 7 | 冒烟 | **56 / 56 通过**；reconcile / settle / lifecycle / pay-timeout / reconcile --dry-run 全部 exit 0（checked=2 mismatches=0） |

## 冒烟新增的 13 项（全部 PASS）

假 company-service（`/api/v1/companies/me/subscription`）：企业 300 → `plan_id 100 / UNLIMITED`，301 → HTTP 500，其他 → FREE。

| 场景 | 结果 |
|---|---|
| 对公转账没传回单就审核 → 409 `RECEIPT_REQUIRED` | PASS |
| 审核金额 ≠ 充值单金额（50000 vs 39900）→ 422 `AMOUNT_OVERRIDE_NOT_ALLOWED` | PASS |
| 审核重放 → 不重复入账（现金仍 39900） | PASS |
| 预留键在 commit 之后再用 → 409 `IDEMPOTENCY_CONFLICT`；同键仍 ACTIVE 且内容相同 → 返回原预留；同键不同 qty → 409 | PASS ×3 |
| 存量上报：oss-service 10.5 + page-service 20.25 → 各自向上取整，权益 used = 32、返回 total = 32；oss 再报 5 → 26（只覆盖自己那行）；5 位小数 → 422 | PASS ×3 |
| 首次问到上游是 UNLIMITED 的企业 → 自动开 INTERNAL，exempt | PASS |
| 首次问到时上游不可用 → `exempt_reason: PROVISION_PENDING`、edition null（不落库） | PASS |
| 退款超过已付：带 recharge_no 50000 > 39900 → 409 `REFUND_EXCEEDS_PAID`；不带单号（按企业累计）→ 409 | PASS ×2 |
| strict 超额 402 不记账 / 非 strict 超额照记（原有项，仍过） | PASS |

日志：业务拒绝现在只记 `billing.rejected` info（冒烟 11 条），`laravel.log` 里 0 条 ERROR。第一轮报告里的「遗留 1」已修复。
小观察：没传 `X-Company-Id` 的 `resolve-names` 走 POST，假服务回 500 → 列表里的企业名称为 null，属于预期降级。

## vue-tsc「170 vs 168」的结论：不是真的新错误，没改

修复代理看到的多出 2 条（`user-avatar.vue(80)` 的 `'plan-center'` 不属于 `DropdownKey`；`locales/langs/{zh-cn,en-us}.ts` 的 `'platform-manage_billing-plans'` 不是已知键）是**类型声明过期**造成的，不是代码问题：

- `user-avatar.vue:39` 定义的是 `type DropdownKey = RouteKey | 'logout'`；`RouteKey` / `I18nRouteKey` 来自 elegant-router 生成的 `src/typings/elegant-router.d.ts`。上游仓库里提交的那份不知道 overlay 新加的 `views/plan-center`、`views/platform-manage/billing-*`（plan-center 和 billing 相关条目 0 条）。
- elegant 插件在每次 `vite build` / `vite dev` 时都会重新生成这份声明（部署的 05-frontend.sh 会构建）。重新生成后有 13 条（`"plan-center"`、`"platform-manage_billing-*"` 等），这 2 条错误就没了。
- 复现：同一棵树**构建前**跑 vue-tsc → 工作树 170、基线 169（基线也有同类的过期类型错误，例如 `survey_list`）。两边差的正好是这 3 行：`user-avatar` 1 条，加上 locale 那条 TS2740 在两个文件里变成 TS2353（各 1 条）。**构建后**跑 → 168 = 168，0 新错误。
- 所以验收口径应当是「先 vite build（或 elegant 生成）再 vue-tsc」。E / F 第一次验收是在现网 node_modules 上、生成过的树上跑的，所以是 168；修复代理那次是在新组装、还没生成的树上跑的，所以是 170。不用改 75 / 76 补丁。
