# A 包交接：billing-service（套餐 / 权益 / 用量账本 / 钱包 / 支付）

契约：`product/10-套餐钱包研发契约.md`。新服务目录 `billing-service/`（Laravel 11，PHP ≥ 8.2，照 docgen-service 的骨架），监听 `127.0.0.1:9225`，库 `jdy2_billing`。
没有执行任何改变 git 状态的命令；只改了 `billing-service/**` 和本文件。

---

## 1. 做了什么（文件清单）

共 88 个文件（不含 vendor / storage）。

**骨架（从 docgen-service 复制后改名）**
`artisan`、`composer.json`（name 改为 `newcube/billing-service`）、`composer.lock`（content-hash 已按新 composer.json 重算：`b6f9fa40…`，依赖与 docgen 完全相同）、`phpunit.xml`、`.editorconfig`、`.gitattributes`、`.gitignore`、`public/*`、`bootstrap/{app.php,providers.php,.gitignore,cache/.gitignore}`、`config/{app,auth,cache,database,filesystems,logging,queue,session}.php`
- `config/app.php` 时区默认 `Asia/Shanghai`；`config/cache.php` 默认 `file`（docgen 是 database，本服务没有 cache 表）；`config/database.php` 的 mysql 加 `isolation_level = READ COMMITTED`（原因见 §5）。
- `bootstrap/app.php`：`/up`；只信 127.0.0.1 的 `X-Forwarded-For`；中间件别名；所有 api/* 异常统一 `{code,message,data}`（含 500 `INTERNAL_ERROR`，不会回 HTML）。

**配置**
- `config/billing.php`：全部读 env，说明在文件头。
- `.env.example`：只有键名（口令、密码、收款账户、支付参数全部为空）。

**库（3 个迁移 + 种子）**
- `database/migrations/2026_12_07_000001_create_billing_catalog_tables.php`：editions、edition_quotas（按 version 留历史）、meters、skus、packs
- `…000002_create_billing_subscription_usage_tables.php`：subscriptions、subscription_logs、company_settings、pack_instances、usage_monthly、usage_ledger、reservations、concurrency_slots、stock_reports
- `…000003_create_billing_money_tables.php`：wallets、wallet_txns、wallet_entries（复式分录）、quotes、orders、payments、recharges、refunds、wallet_adjustments、callback_logs、audit_logs、alerts、reconcile_runs
- 幂等唯一键：`usage_ledger(company_id, idempotency_key)`、`reservations(company_id, idempotency_key)`、`wallet_txns.idempotency_key`、`orders.quote_no`、`payments.pay_no`、`alerts.dedupe_key` 等。
- `database/seeders/CatalogSeeder.php`（`DatabaseSeeder` 调它）：§3 全部计量项和单价（micros）、§4 五个版本 + 配额、5 个 SKU、8 个资源包。**只补缺不覆盖**（平台改过的价格 / 配额 / enforce 不会被重跑冲掉）。

**业务（app/Billing）**
`Catalog`、`CompanyRegistry`（平台 / 桥企业认定、企业设置行锁）、`SubscriptionService`（懒建 FREE、到期 / 宽限 / 回落 / 降级生效）、`EntitlementService`（快照、check）、`UsageService`（reserve / commit / release / 并发槽 / 存量上报）、`WalletService`（复式记账、FOR UPDATE、不许负数、幂等）、`OrderService`（报价、下单、余额支付 + 履约同事务、升级折算、降级排期）、`FinanceService`（充值、回单、转账审核、调账 / 入账双人、退款双人）、`SettleService`（按量结算：赠送金 → 现金，整分，余数结转；停 / 恢复续用；低余额）、`Reconciler`、`AlertService`、`AuditLogger`、`Payments/*`（D9 插件：`AdminCredit`、`BankTransfer` 可用；`WechatPay`、`Alipay` 骨架，一期恒为未开通）、`Upstream/UpstreamClient` + `UpstreamSync`（写回 company-service / rules-service）、`Support/*`。

**接口**
`app/Http/Controllers/{InternalController, EnterpriseController, OrdersController, WalletController, PayNotifyController}`、`Admin/{CatalogAdminController, CompaniesAdminController, FinanceAdminController, ReportsController}`；中间件 `RequireInternalToken`、`RequireGatewayToken`、`RequireGatewayContext`、`RequireFinance`、`RequirePlatformAdmin`；`routes/api.php`、`routes/web.php`（`/health`）、`routes/console.php`（只有注释）。

**命令（app/Console/Commands）**
`billing:settle [--no-sync]`、`billing:lifecycle`、`billing:reconcile [--dry-run]`（不平时退出码 2）、`billing:pay-timeout`、`billing:sync-upstream-plans [--dry-run] [--strict]`、`billing:migrate-existing [--dry-run] [--ids=1,2] [--plan-id=100]`。

**测试**
`tests/TestCase.php`；`tests/Feature/{AuthPermissionTest, EntitlementCheckTest, UsageLedgerTest, OrderTest, LifecycleTest, FinanceTest, ReconcileTest, UpstreamSyncTest, WalletLockTest}.php`（54 个）；`tests/Concurrency/MysqlConcurrencyTest.php`（多进程真并发，默认跳过，只在一次性 MySQL 库上手工跑）。

### 完整路由表（61 条，`php artisan route:list --except-vendor`）

```
GET  /up                                   Laravel 健康检查
GET  /health                               {ok, db, seeded, token_configured}，不含敏感信息
GET  /                                     （骨架自带）

# 内部（X-Billing-Internal-Token；X-Company-Id / X-User-Id / X-Service-Name）
GET  /api/v1/internal/billing/entitlements/{companyId}
POST /api/v1/internal/billing/check
POST /api/v1/internal/billing/reserve
POST /api/v1/internal/billing/commit
POST /api/v1/internal/billing/release
POST /api/v1/internal/billing/concurrency/acquire
POST /api/v1/internal/billing/concurrency/release
POST /api/v1/internal/billing/stock-report

# 支付回调（网关原样转发，带 X-Billing-Gateway-Token；不要求登录头）
POST /api/v1/pay/notify/{channel}

# 企业端（X-Billing-Gateway-Token + X-Company-Id + X-User-Id + X-Company-Role[super_admin|admin|member]）
GET  /api/v1/billing/overview                       全员（非财务不含金额）
GET  /api/v1/billing/usage                          全员
GET  /api/v1/billing/catalog                        全员（非财务价格为 null）
GET  /api/v1/billing/settings                       全员（非财务不含金额字段）
POST /api/v1/billing/alerts/{id}/read               全员（附加）
PUT  /api/v1/billing/settings                       超管
POST /api/v1/billing/trial                          超管
POST /api/v1/billing/quote                          财务
GET  /api/v1/billing/orders                         财务
POST /api/v1/billing/orders                         财务
GET  /api/v1/billing/orders/{no}                    财务
POST /api/v1/billing/orders/{no}/pay                财务
POST /api/v1/billing/orders/{no}/cancel             财务
GET  /api/v1/billing/wallet                         财务
GET  /api/v1/billing/wallet/transactions            财务
GET  /api/v1/billing/recharges                      财务
POST /api/v1/billing/recharges                      财务
POST /api/v1/billing/recharges/{no}/receipt         财务

# 平台端（上面的网关头 + X-Platform-Admin: 1）
GET|PUT /api/v1/billing/admin/editions | skus | packs | meters
GET  /api/v1/billing/admin/companies
GET  /api/v1/billing/admin/companies/{id}
POST /api/v1/billing/admin/companies/{id}/subscription
POST /api/v1/billing/admin/companies/{id}/grant
PUT  /api/v1/billing/admin/companies/{id}/flags                         （附加）
GET|POST /api/v1/billing/admin/wallet-adjustments
POST /api/v1/billing/admin/wallet-adjustments/{id}/approve | reject
GET|POST /api/v1/billing/admin/credits
POST /api/v1/billing/admin/credits/{id}/approve | reject
GET  /api/v1/billing/admin/transfers
POST /api/v1/billing/admin/transfers/{no}/approve | reject
GET|POST /api/v1/billing/admin/refunds
POST /api/v1/billing/admin/refunds/{id}/approve | reject
GET  /api/v1/billing/admin/reports/revenue | usage | cost
GET  /api/v1/billing/admin/reconcile
```

财务 = `super_admin`，或 `admin` 且在企业设置的财务管理员名单里（D8）。限流：企业 / 平台 300 次/分，内部 6000 次/分，回调 600 次/分。

---

## 2. 怎么验证的

本机没有 PHP。在开发服务器 `/tmp/jdy2-billing-A/` 里验证（代码 rsync 过去，`composer install` 装依赖，没碰 /opt、/etc、正式库和服务，没跑 server/*.sh），**跑完已删除目录和临时库**。

```
composer validate                         → valid（content-hash 已对上）
find app bootstrap config database routes tests -name '*.php' | xargs -n1 php -l   → 全部无语法错误
php vendor/bin/phpunit                    → OK (54 tests, 505 assertions)        sqlite 内存库
DB_CONNECTION=mysql DB_DATABASE=jdy2_billing_test_a … php vendor/bin/phpunit
                                          → OK (54 tests, 505 assertions)        MySQL 8.0.46 一次性库
BILLING_TEST_MYSQL=1 … php vendor/bin/phpunit tests/Concurrency
                                          → OK (3 tests)，连跑 3 次都过           8 进程真并发
```

MySQL 是 root 走 unix socket 免密（`mysql --no-defaults`，没读任何口令文件）建的一次性库 `jdy2_billing_test_a`，用完已 DROP。

覆盖的点：
- **扣减顺序**：套餐 → 资源包（先到期先用，过期包不用）→ 续用（micros 记应付）→ 不能续用时 overflow；结算赠送金优先、整分、余数结转。
- **幂等**：同 `idempotency_key` 只记一次（含并发同键）；同一报价重复下单得同一订单；重复支付不重复扣；重复审核不重复入账；同一 slot_key 重复占槽只算一个。
- **并发 / 锁**：sqlite 下断言钱包查询带 `FOR UPDATE`；MySQL 多进程：8 进程 × 5 笔抢 2000 分余额恰好成功 20 笔、余额 0、对账平；8 进程 × 10 键 × 每键 2 次 strict commit 抢 200 额度，恰好入账 200；8 进程抢 1 个并发槽只成功 1 个。
- **权限**：无内部口令 / 错口令 / 用网关口令冒充 → 403；无网关口令 → 403；缺企业或用户头 → 401；非平台管理员调 admin → 403 `PLATFORM_ADMIN_REQUIRED`；成员 / 普通管理员看不到金额、调财务接口 → 403 `FINANCE_FORBIDDEN`。
- **双人复核**：调账、后台入账、退款同一人审批 → 403 `TWO_PERSON_REQUIRED`；换人通过。
- **错误码与 HTTP 状态**：402 `QUOTA_EXCEEDED` / `INSUFFICIENT_BALANCE`（带 need_cents、balance_cents）、403 `FEATURE_NOT_IN_PLAN`、409 `CONCURRENCY_LIMIT`（data `{meter, limit}`）、400 `CHANNEL_NOT_ENABLED`、422 `VALIDATION_FAILED`、409 `QUOTE_STALE` 等。
- **订单**：服务端定价（客户端传的金额忽略）、升级折算（BASIC 月付剩 15 天升 PRO = 30000 分）、降级到期生效、续费从原到期日顺延、FREE 不能买资源包、已取消 / 超时订单不能付。
- **生命周期**：到期 → GRACE 7 天 → FREE；试用每家一次、到期回 FREE；INTERNAL 永不过期、不受限；未知企业懒建 FREE。
- **对账**：篡改缓存余额 → 不平、冻结自动扣费、出告警；冻结期间结算不扣；平台解冻后告警转已处理。
- **上游**：Http::fake 验证建 / 改套餐、INTERNAL 只映射 UNLIMITED(100) 不改它、change-plan 后 extend-period、平台企业不写回、上游挂了命令照样退出 0、`--strict` 退出 1；存量迁移 dry-run 不写、重跑幂等、已有付费订阅的不覆盖。
- **部署命令冒烟（MySQL）**：`migrate:fresh`、`db:seed --class=CatalogSeeder` 连跑两次、`billing:sync-upstream-plans`（上游不通 → 每个版本 UNAVAILABLE，退出 0）、`billing:settle`、`billing:lifecycle`、`billing:reconcile`、`billing:pay-timeout` 都退出 0；`billing:migrate-existing --ids=31,32` 连跑两次幂等。

---

## 3. 与契约不一致的地方及理由

1. **INTERNAL 在上游对应已有的 `UNLIMITED`（id 100），不另建套餐，也不改它的配额**。存量几十家企业都在 100 上，另建就要把它们在上游全改一遍。`billing:sync-upstream-plans` 只把 INTERNAL 映射到 100。
2. **写回 company-service 的 `charge_mode` 用 `paid_billing`（付费版）/ `free`（FREE、INTERNAL）**，不用 `paid`：上游 `paid` 会自动建合同。
3. **上游配额里「不限」写 2000000000**：rules-service 的 quota_value 是 `integer|min:0`，没有 -1。
4. **`/commit` 默认永不拒绝**（B、C 的要求：用量已经发生了）。超出额度、又不能续用的部分照记为 `overflow`（算在套餐用量上）。要「先扣后做」的调用方传 `strict: true`，额度不够时 402 且不入账。`allow_over` 仍然接受，等同默认行为。拦截靠 `/check`（FLOW 也支持）和 `/reserve`。
5. **`/commit` 的 `reservation_id` 找不到、属于别的计量项、已过期、已释放，都不报错**，按不带预留照记；同一个 `idempotency_key` 严格只记一次。附加 `keep_reservation: true`：分段提交时只扣掉本次的量，剩余预留继续有效。
6. **`qty` 支持最多 4 位小数**（B 的要求，ai_points）。整数账不变：`usage_monthly.frac_units` 存万分之一的零头，凑满 1 才记进整数账，余数留到下次；跨月零头清零（每家每计量项每月最多少记不到 1 个点）。`usage_ledger.qty_input` 存原值；返回 `qty`（本次计入的整数）和 `qty_input`。`/reserve`、`/check` 小数向上取整。超过 4 位小数 → 422。
7. **`/check` 拒绝默认按 §5.1 的 HTTP 状态 + 错误码返回**（C 的要求，和契约一致）；传 `strict: false` 时改为 HTTP 200 + `{allowed:false, reason_code, http_status, …}`。功能开关：`meter` 传 `f_xxx`，或用 `feature` 字段传，关着时 403 `FEATURE_NOT_IN_PLAN`。`df_min_schedule_minutes` 是反向上限（传的值小于版本下限就拒）。
8. **`/concurrency/acquire` 同一 `slot_key` 重复占槽是续期**（返回 `renewed: true`，刷新 TTL），不多占名额。
9. **权益快照**：顶层 `company_id, edition, edition_name, status, is_trial, expires_at, grace_ends_at, version, enforce, exempt, exempt_reason, overage_enabled, meters, features`；每个 meter `{type, name, unit, enforce, limit, used, upgrade_to}`，FLOW 另有 `used_total, reserved, pack_remaining, available, can_overage`，CAP 另有 `reverse`。平台 / 桥企业的 `edition` 写 `PLATFORM` / `BRIDGE`（订阅表里实际仍是 FREE）。
10. **`charged_from.gift / cash` 在 commit 时恒为 0**：续用的钱由 `billing:settle` 每分钟扣（契约 §5.2 正文就是这样写的）；commit 返回 `overage_cents`（整分，向下取整）和 `overage_micros`。
11. **试用没有宽限期**：试用到期直接回 FREE。
12. **在线渠道一期恒为未开通**：即使 `.env` 里配了微信 / 支付宝参数也返回 400 `CHANNEL_NOT_ENABLED`（骨架没有真正的下单 / 验签实现）。回调接口照样把原文落 `callback_logs`（去掉口令、Cookie、Authorization 头）再返回 400。
13. **订单超时**：余额支付的订单默认 7 天（`BILLING_ORDER_TTL_MINUTES=10080`，覆盖「差额走对公转账 → 人工审核 → 再付」，E 的要求）；升级订单 1 天（折算按天变）；在线支付单 30 分钟（`BILLING_PAY_INTENT_TTL_MINUTES`）；对公转账充值单 7 天不传回单就关（传了回单的不关）。
14. **对公转账审核是单人**（发起方是企业，平台一人审）；审批人不能是该企业充值单的发起用户。调账、后台入账、退款是双人。
15. **赠送金有效期 `gift_expires_at` 只记录、不自动过期**：钱包没有按批次的赠送金，一期不做过期扣回。
16. **企业名称、操作人姓名**：billing 只有编号。企业名称通过 company-service `resolve-names` 补（问不到就是 null）；`initiator_name / approver_name / operator_name` 为 null，页面显示编号。
17. **降级到 FREE**：报价 `type=DOWNGRADE, sku_code=FREE`，金额 0，到期后生效。
18. **附加接口**（契约没列，页面要用）：企业端 `POST /alerts/{id}/read`；平台端 `PUT /admin/companies/{id}/flags`（身份桥 / 平台标记、解冻自动扣费、恢复续用；解冻同时把该企业的对账告警标为已处理）、各审核单的 reject、credits 的 list / approve / reject。
19. **返回形状**按 E（`overlay/vueweb/src/typings/billing.d.ts`）和 F（`billing-admin.d.ts`、F.md §4）对齐，同时保留了契约原字段名（例如报价同时有 `amount_cents` 和 `payable_cents`，订单列表接受 `page_size` 和 `limit`，调账接受带符号的 `amount_cents` 或 `direction`，指派版本接受 `remark` 或 `reason`、`expires_at` 只给日期按当天 23:59:59、给 null 为永不过期）。企业端充值单状态映射：`SUBMITTED → REVIEWING`、`PAID → SUCCESS`（原值在 `raw_status`）；平台端转账列表状态：`PENDING_REVIEW / APPROVED / PENDING / REJECTED / CLOSED / ALL`。报表：`/reports/revenue?from&to&group_by=day|month` → `{total_cents, recharge_cents, refund_cents, orders, series[], by_type[]}`；`/reports/usage` → items `{company_id, company_name, meter, qty, overage_cents}`；`/reports/cost` → items `{meter, name, unit, qty, revenue_cents, cost_cents, margin_cents}`；`/reconcile?status=OPEN|RESOLVED|ALL` → `{last_run_at, ok, items[{id, company_id, company_name, check, expected, actual, diff, status, message, created_at}]}`。
20. **MySQL 隔离级别 READ COMMITTED**（`DB_ISOLATION_LEVEL` 可覆盖）。真并发测试发现：REPEATABLE READ 下「先锁企业设置行，再数占用槽」会读到拿锁前的快照，8 个进程全占到槽。改 RC 后修复；同时 `usage_monthly` 改为先 `SELECT … FOR UPDATE`、没有才插（原来先 `INSERT IGNORE` 会拿共享锁导致死锁），用量的三个事务加了死锁自动重试 3 次。

---

## 4. 需要别的包配合

**G（部署 23-billing-service.sh）**
- `.env` 键（`.env.example` 已列全，值都空）：`APP_KEY`、`DB_HOST/PORT/DATABASE/USERNAME/PASSWORD`、`BILLING_GATEWAY_TOKEN`、`BILLING_INTERNAL_TOKEN`、`BILLING_ENFORCE`、`PLATFORM_COMPANY_ID`（或 `BILLING_PLATFORM_COMPANY_IDS`，多个用逗号，优先）、`COMPANY_SERVICE_URL`、`RULES_SERVICE_URL`、`USERS_SERVICE_URL`（写了也不用）、`INTERNAL_SERVICE_TOKEN`（写回上游时带 `X-Internal-Service-Token`，空就不带）。可选：`BILLING_BRIDGE_COMPANY_IDS`、`BILLING_PLATFORM_PROBE`（默认 true）、`BILLING_UPSTREAM_SYNC`（默认 true）、`BILLING_UPSTREAM_TIMEOUT`、`BILLING_ORDER_TTL_MINUTES`、`BILLING_PAY_INTENT_TTL_MINUTES`、`BILLING_TRANSFER_TTL_DAYS`、`BILLING_RECHARGE_MIN_CENTS / MAX_CENTS`、`DB_ISOLATION_LEVEL`。
- 收款账户键名已改成和 G 一致：`BILLING_BANK_ACCOUNT_NAME`、`BILLING_BANK_ACCOUNT_NO`、`BILLING_BANK_NAME`，另有可选 `BILLING_BANK_BRANCH`、`BILLING_BANK_REMARK_HINT`（旧名 `BILLING_BANK_PAYEE_*` 也认）。微信 `WECHAT_PAY_APP_ID / MCH_ID / API_V3_KEY / SERIAL_NO / PRIVATE_KEY_PATH / PLATFORM_CERT_PATH / NOTIFY_URL`，支付宝 `ALIPAY_APP_ID / PRIVATE_KEY_PATH / PUBLIC_KEY_PATH / NOTIFY_URL`（私钥都是文件路径）。
- `CACHE_STORE=file`（`.env.example` 已写；config 默认也改成 file）。
- 部署顺序：`composer install --no-dev` → `key:generate`（没有时）→ `migrate --force` → `db:seed --force`（或 `--class=Database\\Seeders\\CatalogSeeder`，两个等价）→ `billing:sync-upstream-plans` → `billing:migrate-existing` → `config:cache`。三个都幂等。注意：
  - `billing:sync-upstream-plans` **上游不通时也退出 0**（每个版本标 UNAVAILABLE，并提示）；G 写的「失败就停」要停的话加 `--strict`（任一版本失败退出 1）。
  - `billing:migrate-existing` 问不到 company-service 时**退出 1**（不知道哪些企业在 UNLIMITED 上，宁可停下）；可以用 `--ids=` 手工给企业号。
- cron：`* * * * * billing:settle`、`*/5 * * * * billing:pay-timeout`、`10 0 * * * billing:lifecycle`、`30 1 * * * billing:reconcile`（`reconcile` 发现不平时退出码 2，cron 日志里能看到）。`billing:settle` 自己有一把 5 分钟自动过期的缓存锁防叠跑，和 flock 不冲突。
- 自检：`/up` 200、`/health` 200；内部接口不带口令 403；企业端 / 平台端不带网关口令 403；问平台企业 entitlements 200（只可能写 `company_settings` / `subscriptions` 的懒建行）。

**D（网关）**
- 企业端 / 平台端转发时盖：`X-Billing-Gateway-Token`、`X-Company-Id`、`X-User-Id`、`X-Company-Role`（`super_admin|admin|member`，其他值当 member）、平台端再加 `X-Platform-Admin: 1`。缺企业或用户头 → 401 `MISSING_AUTH_CONTEXT`。
- 回调 `/api/v1/pay/notify/{channel}` 只要网关口令。
- billing 自己的错误一律 JSON（含 500）。
- 已知限制：网关订阅写守卫（`EnforceCompanySubscriptionWriteGuard`）对只读快照有缓存，billing 改套餐后清不掉网关的缓存，最多滞后其缓存时长。

**B / C（调用方）**
- 内部请求头：`X-Billing-Internal-Token`、`X-Company-Id`、`X-User-Id`（可选）、`X-Service-Name`（记进账本）。
- 小任务：`/check`（FLOW 也行）→ 干活 → `/commit`；大任务：`/reserve` → 干活 → `/commit`（带 `reservation_id`）或 `/release`。commit 默认不拒；要原子「扣了才做」用 `strict: true`。
- 短信、问卷提交（C）：直接 commit，不会被拦。
- 平台企业、桥企业、INTERNAL：快照 `exempt: true`，所有接口放行，用量照记（`usage_ledger.exempt=1`）。

**E / F（前端）**
- 形状见 §3 第 19 条；没实现的：操作人姓名（null）、赠送金过期。
- 对账告警的「处理」走 `PUT /admin/companies/{id}/flags {auto_deduct_frozen:false, remark}`。

**总控**
- `billing-service/` 需要纳入提交；`product/10` §5.2 建议补记：commit 默认不拒 + `strict`、`qty` 小数、`keep_reservation`、`/check` 的 `strict=false`。

---

## 5. 已知问题

1. **微信 / 支付宝只有骨架**：`create / query / verifyNotify / close / refund / downloadBill` 都没有真实现，开通前要补并做验签测试。退款「原路退回」一期只是记账 + 渠道返回 `MANUAL`，财务线下打款。
2. **企业名称依赖 company-service 的 `resolve-names`**：上游没有这个接口或挂了时，列表里 `company_name` 为 null；平台端按名称搜索企业也不可用（按企业号、版本 code 搜仍可用）。
3. **写回上游失败不回滚本地**：订单已履约，`subscriptions.upstream_sync_status = FAILED/PENDING`，`billing:settle` 每分钟重试（PENDING 立即、FAILED 超过 10 分钟）；未同步期间上游的人数 / 系统数等配额仍是旧值。
4. **小数用量跨月零头清零**（每家每计量项每月最多少记 < 1 个单位）。
5. **报表的收入按记账时间**，充值按 `payments.paid_at`，退款按审批时间；订单收入不按计量项拆分（成本报表单列 `order_revenue_cents`）。
6. **sqlite 不支持行锁**：常规测试在 sqlite 上跑；锁和并发的正确性靠 `tests/Concurrency`（需要一次性 MySQL 库，测试会 `migrate:fresh` 清空所连的库，库名必须带 `test` 才会跑）。
7. 平台认定除了配置名单，还会问 company-service 的 `GET /api/v1/companies/me/subscription`（结果缓存 1 小时，问不到只看名单）；在 company-service 上把某企业标成平台后，最多 1 小时生效，或在平台端 flags 里直接标。

---

## 6. 复核修复（R-review.md，2026-12-08）

只改了 `billing-service/**` 和本节。新增迁移 `database/migrations/2026_12_08_000001_billing_review_fixes.php`（**只加不改**：新表 `subscription_periods`、`stock_report_values`、`gift_lots`，`wallets.overage_held_micros`、`reservations.overage_hold_micros`；旧表 `stock_reports` 保留并把已有行搬进新表；每步先判断是否存在，重跑安全）。新增测试 `tests/Feature/ReviewFixesTest.php`（15 个）。

**P1-1 升级抵扣按实付**：每笔已付订单记一段 `subscription_periods`（NEW：[现在, 到期]；RENEW：[原到期, 新到期]；DOWNGRADE：[生效日, +周期]；UPGRADE：作废旧段，新记 [现在, 到期]，价值 = 带过来的抵扣 + 升级实付）。抵扣 = 同版本未作废各段 实付 × 剩余时长 / 段长（按秒、向下取整），**不看当前价目表、不看周期**；封顶为目标版本剩余期价值（应付不为负）。订阅来源不是 `ORDER/DOWNGRADE`（平台指派、试用、迁移、回落免费、自动开通）抵扣为 0，且这些变化会作废已有段。付款时抵扣按付款那一刻重算取较小值。报价 `breakdown.current` 形状改为 `{source, unused_paid_cents, credit_cents, periods[]}`（前端没读它；`lines` 不变）。存量回填：来源是订单且未到期的订阅按 started_at 之后已付订单合计补一段。

**P1-2 对公转账审核**：只能审 `SUBMITTED`（已传回单；PENDING → 409 `RECEIPT_REQUIRED`）；入账金额永远是充值单金额。**接口变化**：`POST /admin/transfers/{no}/approve` 仍接受 `amount_cents`（兼容旧页面），但必须等于充值单金额，否则 422 `AMOUNT_OVERRIDE_NOT_ALLOWED`（金额不同：驳回让企业重下，或走双人调账）。整个审核在一个事务里，先 `FOR UPDATE` 锁充值单，`SUBMITTED → PAID` 只发生一次；重放返回当前状态（APPROVED）不重复入账。仍是单人审（审批人 ≠ 发起人）。

**P1-3 不降级无限企业**：首次被问到、本地没有订阅时先问 company-service `GET /companies/me/subscription`：`plan_id = BILLING_LEGACY_UNLIMITED_PLAN_ID(100)` 或 INTERNAL 的 `upstream_plan_id`，或 `plan_code = UNLIMITED` → 开 INTERNAL（`source=MIGRATION`、上游已同步，和 migrate-existing 一样）；问不到 → **不落库**，本次权益快照 `exempt: true, exempt_reason: "PROVISION_PENDING", edition: null`，报价 / 下单等 503 `BILLING_UNAVAILABLE`，下次（负缓存 30 秒后）再问；其他 → FREE。`UpstreamSync` 改套餐前（目标不是 INTERNAL、来源不是 `ADMIN_ASSIGN`）实时问上游：上游是无限套餐时，自动开的 FREE 就地改成 INTERNAL（不写回）；其他来源记 `upstream_sync_status=BLOCKED`（新值，不重试）+ 平台告警 `UPSTREAM_SYNC_BLOCKED`；只有平台显式指派才会写回。新 env：`BILLING_AUTO_PROVISION_CHECK_UPSTREAM`（默认 true，只有测试关）。上游是 TRIAL/FREE-VERIFIED 以外的手工套餐（非无限）仍按 D4 开 FREE 并写回 —— 见下面「延后」。

**P1-4 存量上报**：`POST /stock-report` 的 `value` 接受小数（最多 4 位，`>= 0`），向上取整存；按 `(企业, 计量项, X-Service-Name)` 各存一行，权益 `used` 和 STOCK `/check` 用各服务之和。返回加了 `service`、`value_input`、`total`。**调用方必须带稳定的 `X-Service-Name`**（同一服务每次一样，否则会被当成两家相加）。

**P1-5 预留幂等**：同 `idempotency_key` 只有原预留仍 ACTIVE、未过期、计量项和数量都相同才返回原预留（`duplicate: true`）；已提交 / 释放 / 过期或内容不同 → **409 `IDEMPOTENCY_CONFLICT`**（data `{reservation_id, status, meter, qty}`），调用方必须换新键（B 包 ai-service 的 15 分钟桶键要改成每次放行用新键）。**余额续用原子化**（P2-5）：reserve / strict commit 的续用判断在钱包行锁里做；reserve 把续用部分按单价预占到 `wallets.overage_held_micros`（预留行记 `overage_hold_micros`），可用余额 = 有效赠送金 + 现金 − 待结算 − 预占；commit / release / 过期时退回预占。

**P2 资金类**
- 退款上限：带原充值单（`recharge_no`，或页面填在 `order_no` 里的充值单号 / 后台入账单号 AC…）→ ≤ 该单入账现金 − 该单已申请/已退；带订单号 → ≤ 订单现金实付 − 已退；都不带 → ≤ 企业累计充值入账现金 − 累计已申请/已退。超了 409 `REFUND_EXCEEDS_PAID`（data 带 `paid_cents / refunded_cents / refundable_cents`）。检查和冻结在同一把钱包锁里。
- `markPaid` 校验渠道（不一致 409 `CHANNEL_MISMATCH`），并且只给 PENDING 的支付单入账（已关闭 409 `PAYMENT_NOT_PAYABLE`）。
- 资源包付款时复核：已下架 409 `PACK_NOT_FOR_SALE`；版本不够 / 试用 / INTERNAL 409 `PACK_NOT_ALLOWED`；价格变了 409 `QUOTE_STALE`。
- `PUT /admin/companies/{id}/flags`：**去掉了 `is_platform` / `is_bridge`**（页面没用），传了就 422 `FLAG_NOT_EDITABLE` 并记审计 `admin.company.flags.denied`；只能改部署配置。`auto_deduct_frozen` / `overage_suspended` 不变。
- 平台指派不再清掉已付款的到期降级：保留，到新到期日生效（指派为永不过期时不会自动生效，要人工处理）。**`POST /admin/companies/{id}/subscription` 返回多了 `warnings: [{code: "PENDING_PAID_DOWNGRADE_KEPT", message, order_no, pending_edition_code}]`**，F 页面应显示。
- 平台企业探测失败负缓存 30 秒（`BILLING_PLATFORM_PROBE_FAIL_TTL`），和自动开通共用同一个上游快照缓存。
- 赠送金有效期生效：带 `gift_expires_at` 的赠送金调增 / 入账记一个批次 `gift_lots`；花赠送金先扣快到期的批次；`billing:settle` 每分钟把过期批次剩余部分记一笔 `GIFT_EXPIRE`（借 企业赠送金 贷 调账）扣回，对账照样平；余额支付、结算、续用可用余额都不算已过期的部分。发起时有效期早于现在 422 `INVALID_EXPIRES_AT`。
- 日志：`BillingException` 中 < 500 的业务拒绝（402/403/409/422…）只记一行 info（`billing.rejected`），不再按 ERROR 带堆栈；5xx 照常上报。

**验证**（开发服务器 `/tmp/jdy2-billing-FX/`，vendor 用 composer install，跑完已删目录和临时库）：
```
php -l 全部文件                                       → 无语法错误
php vendor/bin/phpunit                                → OK (71 tests, 687 assertions)   sqlite
DB_CONNECTION=mysql DB_DATABASE=jdy2_billing_test_fx … → OK (71 tests, 687 assertions)   MySQL 一次性库（root socket 建 / 删）
BILLING_TEST_MYSQL=1 … tests/Concurrency（连跑 3 次）   → OK (3 tests) ×3
迁移在已有数据上：先只跑旧 3 个迁移 + 种子 + 插旧 stock_reports / wallets 行，再 migrate → 新表带上旧行、新列默认 0；再跑一次 migrate 无事可做
```

**需要别的包配合**
- B（ai-service 等）：`/reserve` 每次放行用新的随机 `idempotency_key`（同键已用过会 409 `IDEMPOTENCY_CONFLICT`）；存量上报可以直接报小数，但 `X-Service-Name` 要稳定。
- C（overlay 服务）：同上（oss 等存量上报）。
- F（平台端）：转账审核去掉金额输入框（或只读显示充值单金额）；退款表单「原充值单号」建议改名 `recharge_no` 并必填（现在选填，不填按企业累计充值封顶）；识别 `REFUND_EXCEEDS_PAID`、`RECEIPT_REQUIRED`、`AMOUNT_OVERRIDE_NOT_ALLOWED`；指派返回的 `warnings` 要提示。
- G（部署）：新迁移随 `migrate --force` 走；可选新 env `BILLING_PLATFORM_PROBE_FAIL_TTL`、`BILLING_AUTO_PROVISION_CHECK_UPSTREAM`（`.env.example` 已加）。建议 06-account.sh 建无限企业后调平台指派 INTERNAL（R-review P1-3 建议，billing 侧已兜底）。
- D / E：无接口变化；快照可能出现 `exempt_reason: "PROVISION_PENDING"`（edition 为 null），按豁免处理即可。

**延后（没改）**：P1-6（users-service 短信，不在本包）；P2-3 之外的 P2：8 回调原文表增长、10~17 各服务接入、18~20 前端；P1-3 里「上游是 TRIAL/FREE-VERIFIED 以外的手工套餐时开 FREE 但标 SKIPPED 不写回」没做（只保护了 UNLIMITED）；钱包页面不展示赠送金批次 / 到期明细；对公转账仍是单人审核（金额已锁死、必须有回单）。
