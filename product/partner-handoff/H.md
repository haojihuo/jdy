# H 包交接单 —— billing-service 合作伙伴增量（契约 product/13 §5 H1–H11）

日期：2026-12-07　状态：代码完成，sqlite 全量 + MySQL 全量 + MySQL 并发通过；**未部署**（部署由 I 包按 runbook 做）。

## 1. 做了什么（文件清单）

全部改动向后兼容：已有接口只加字段 / 加可选参数，已有表只加列，已有测试 71 个原样通过。

**迁移 / 种子（只新增）**
- `billing-service/database/migrations/2026_12_08_100001_partner_billing_increments.php`（新）：新表 `wallet_types`、`typed_wallets`、`typed_wallet_ops`、`penalties`、`partner_callbacks`、`partner_refunds`、`entitlement_grants`、`billing_gifts`、`edition_coupons`、`sandbox_companies`；加列 `orders`(sub_type,title,ext_service,ext_idem_key 唯一,ref_type,ref_id,target_wallet_type,order_lines,paid_typed_cents,paid_wallet_code,operator_id)、`wallet_entries.wallet_code`、`usage_ledger`/`reservations`(origin_company_id,delegation_id)。up 里补跑 CatalogSeeder 与 PartnerBillingSeeder（只插缺的）。down 可回滚。
- `database/seeders/CatalogSeeder.php`：计量项 `partner_outreach_weekly`（CAP，FREE/BASIC/PRO/FLAGSHIP/INTERNAL = 3/10/20/30/-1）；版本 `SANDBOX`（rank 98，不售卖）及其配额。
- `database/seeders/PartnerBillingSeeder.php`（新）+ `DatabaseSeeder.php`：PREPAID（预存款）、DEPOSIT（保证金）两个钱包类型。

**复式记账 / 钱包**
- `app/Billing/Support/Accounts.php`：新科目 `TYPED_AVAILABLE` / `TYPED_GIFT` / `TYPED_FROZEN`（分录带 `wallet_code`）、`PLATFORM_PENALTY_INCOME`。
- `app/Billing/WalletService.php`：分录第 4 元素 = 钱包编码；锁顺序 主钱包 → 类型化钱包（按编码排序）；任何桶不得为负。
- `app/Billing/Partner/TypedWalletService.php`（新）：freeze / unfreeze / deduct / release / transfer-to-cash / refund-to-cash，幂等、规则校验、双人；禁止组合校验 `validateRules`；双人项既认操作名也认 J 包业务名（PENALTY/WITHDRAW/UNFREEZE）。
- `app/Billing/Reconciler.php` + `Admin/ReportsController.php`：`billing:reconcile` 新增检查 `typed_wallet_balance`、`partner_orders_vs_entries`、`penalty_income`、`penalty_frozen_cash`、`penalty_frozen_typed`；原 `orders_vs_revenue` 排除伙伴类订单并计入 `paid_typed_cents`。

**H1/H2 伙伴订单与回调**
- `app/Billing/Partner/PartnerOrderService.php`（新）：PARTNER_FEE / WALLET_TOPUP / PENALTY 建单（幂等键 `ext_idem_key`）、分行 `lines[].credit_to = REVENUE | 钱包编码`、付款（企业余额 / `TYPED:编码`；赠送金只抵 REVENUE 行）。
- `app/Billing/Partner/PartnerCallbackService.php`（新）+ `Console/Commands/BillingPartnerCallbacks.php`（新，`billing:partner-callbacks`）：outbox 表 `partner_callbacks`，退避 1,2,5,10,30,60,120,240,480,720 分钟，用完标 DEAD + CRITICAL 告警 `PARTNER_CALLBACK_DEAD`。`BillingPayTimeout`（超时关闭回调 CLOSED）、`BillingSettle`（顺带派发回调）。
- `app/Billing/OrderService.php`、`Http/Controllers/OrdersController.php`：企业端 `/billing/orders` 列表（新增可选 `type`、`category=PARTNER|PLAN`）/ 详情 / `/pay`（新增可选 `source`）/ `/cancel` 覆盖三种新类型；伙伴订单不触发上游同步；报价支持 `coupon_id`。

**H3/H4 类型化钱包、违约账单**
- `app/Billing/Partner/PenaltyService.php`（新）：建单即冻结（默认先 CASH 后 DEPOSIT，`BILLING_PENALTY_DEDUCT_ORDER` 可改）、不足挂待缴；执行 → 违约金收入；撤销（仅冻结中）；补缴（申诉期内 409 `PENALTY_IN_APPEAL`）。
- `Http/Controllers/TypedWalletController.php`（新，企业端）、`Admin/WalletTypesAdminController.php`（新，平台端，读写都兼容 J 包 `Api.PartnerCore.WalletType` 平铺字段与别名）。

**H5–H10**
- `app/Billing/Partner/GrantService.php`（新）+ `EntitlementService.php`：加成合并（OVERRIDE/ADD/MAX/MIN/OR，多来源取大，豁免企业不合并），快照每项加 `limit_breakdown {edition, partner[], packs}`。
- `app/Billing/Partner/AttributionService.php`（新）+ `InternalController.php` + `UsageService.php`：只有带 `X-Delegate-Id` 才看 `payer_company_id`，并以 partner-service delegate-context 为准；客户出点数时按上限 402（`data.reason = DELEGATION_AI_CAP`）；上下文不可用按当前企业记 + WARN 告警 `DELEGATE_CONTEXT_UNAVAILABLE`。
- `app/Billing/Partner/GiftService.php`（新）：礼包（资源包、赠送金、钱包赠送、版本月数）、套餐券、收回。
- `app/Billing/Partner/SandboxService.php`（新）+ `Upstream/UpstreamSync.php`、`Admin/CompaniesAdminController.php`、`EnterpriseController.php`：沙箱企业（SANDBOX 版、配置硬上限、流量记到付款企业、不同步上游、平台列表默认隐藏、不能自助买版本）。
- `Http/Controllers/PartnerInternalController.php`（新）、`WalletController.php`（流水标题）、`routes/api.php`、`routes/console.php`、`config/billing.php`（`partner`、`sandbox_quotas`）、`.env.example`（只写键名）。

**测试**
- `tests/Feature/PartnerOrdersTest.php`（新，8 个）、`tests/Feature/PartnerEntitlementTest.php`（新，8 个）、`tests/Concurrency/MysqlConcurrencyTest.php`（加 1 个：违约冻结 + 余额扣款 + 保证金扣罚并发）。

**前端（H11，只动允许的 4 个文件）**
- `overlay/vueweb/src/typings/billing.d.ts`：只加类型（`Order` 加可选字段，新增 `TypedWallet`、`TypedWalletTxn`、`EditionCoupon`、`PenaltyInfo`、`PartnerOrderLine`、`PaySource`、`PayOptions`）。
- `overlay/vueweb/src/service/api/billing.ts`：只加函数 `payBillingOrderWith`、`fetchTypedWallets`、`fetchTypedWalletTransactions`、`fetchBillingCoupons`；`fetchBillingOrders` 参数加可选 `type`/`category`。
- `overlay/vueweb/src/views/plan-center/modules/orders-tab.vue`：类别筛选；违约账单状态 / 冻结 / 待缴 / 申诉提示；伙伴订单在详情抽屉里直接付（可选预存款）；违约账单不显示取消；`?order_no=` 直接打开详情。
- `overlay/vueweb/src/views/plan-center/modules/wallet-tab.vue`：有余额的类型化钱包卡片（可用 / 赠送 / 冻结 / 应缴 / 差额）+「钱包流水」。

### 新增接口一览（都在 `/api/v1`）

内部（`X-Billing-Internal-Token`）`/internal/billing/…`：`POST /orders`、`GET /orders/{no}`、`POST /orders/{no}/close`、`POST /orders/{no}/pay`、`POST /orders/{no}/refund`、`POST /penalties`、`POST /penalties/{no}/execute|cancel`、`GET /typed-wallets/{companyId}`、`PUT /typed-wallets/{companyId}/{code}/requirement`、`POST /typed-wallets/{freeze|unfreeze|deduct|release|transfer-to-cash|refund-to-cash}`、`GET|PUT|DELETE /grants`、`POST /gifts`、`POST /gifts/{key}/revoke`、`POST /coupons`、`DELETE /coupons/{id}`、`PUT /sandbox-companies`、`DELETE /sandbox-companies/{id}`、`GET /companies/{id}/summary|receivables`；原 `/reserve`、`/commit` 加可选 `payer_company_id`（仅委托头下生效），响应在改记时多 `billed_company_id`、`attribution`。

企业端（网关，财务权限）`/billing/…`：`GET /typed-wallets`、`GET /typed-wallets/{code}/transactions`、`GET /coupons`；`POST /orders/{no}/pay` 加可选 `source`（`MAIN` / `TYPED:编码`）。

平台端 `/billing/admin/…`：`GET|POST /wallet-types`、`PUT /wallet-types/{code 或 id}`。

### 钱包类型管理接口（给 J 包对齐，P1 §4.2 的 25 项）

路径（经网关，平台管理员）：`GET /api/v1/billing/admin/wallet-types` → `{items: WalletType[]}`；`POST /api/v1/billing/admin/wallet-types`（新建，`code` 必须 `^[A-Z][A-Z0-9_]{1,31}$`，重复 409 `DUPLICATE`）；`PUT /api/v1/billing/admin/wallet-types/{code 或数字 id}`（**按键合并**，只传要改的项）。违反禁止组合 → 422 `WALLET_RULE_VIOLATION`；有余额时停用 / 已开户时改会计性质 → 409 `WALLET_RULE_VIOLATION`。

写入时既可以平铺在顶层，也可以放进 `rules` 对象；读出时两处都有（顶层平铺 + `rules` 原样）。左列是 billing 内部名，括号里是也认的别名（读出时别名也会给）。

| # | 字段 | 取值 |
|---|---|---|
| 1 | `code` `name` `description` `sort` | 编码只读（建后不能改） |
| 2 | `scope` | `PARTNER` / `ALL` |
| 3 | `nature` | `PREPAID` / `DEPOSIT`（已开户不能改） |
| 4 | `rechargeable` | bool |
| 5 | `recharge_channels` | `BANK_TRANSFER` `ADMIN_CREDIT` `MAIN_CASH` `ONLINE` 的数组 |
| 6 | `recharge_min_cents`（`min_recharge_cents`）、`recharge_max_cents`（`max_recharge_cents`） | 分，0 = 不限；WALLET_TOPUP 建单时校验 |
| 7 | `withdraw_mode` | `NONE` / `EXCESS_ONLY` / `ANYTIME` / `ON_EXIT`（大写） |
| 8 | `withdraw_to`（`withdraw_targets`） | `MAIN_CASH` / `SAME_NAME_ACCOUNT` 的数组 |
| 9 | `withdraw_fee_permille`、`withdraw_min_interval_days` | 整数（只存，partner-service 按需读） |
| 10 | `transfer_out_to` | 钱包编码数组 |
| 11 | `transfer_in_from` | 只能 `["MAIN_CASH"]` |
| 12 | `consumable` | bool（DEPOSIT 不能为 true） |
| 13 | `payable_order_types` | `PARTNER_FEE` `EDITION` `PACK` `MARKET` 的数组 |
| 14 | `auto_renew_source` | bool |
| 15 | `freezable` | bool |
| 16 | `penaltyable`（`penalizable`） | bool |
| 17 | `appeal_days`（`penalty_appeal_days`） | 天 |
| 18 | `required_source`、`required_fixed_cents`、`required_aggregate` | `NONE`/`FIXED`/`FROM_PLANS`；分；`SUM`/`MAX` |
| 19 | `shortfall_action`、`shortfall_grace_days` | `WARN`/`RESTRICT`/`SUSPEND`；天 |
| 20 | `exit_mode` | `REFUND_AFTER_HOLD` / `TO_MAIN_CASH` / `MANUAL`（`FORFEIT` 被拒） |
| 21 | `exit_hold_days` | 天 |
| 22 | `allow_gift` | bool |
| 23 | `dual_review` | 数组，认业务名 `RECHARGE` `WITHDRAW` `PENALTY` `ADJUST` `UNFREEZE`，也认操作名 `deduct` `refund-to-cash` `transfer-to-cash` `unfreeze` `release` `freeze`。映射：PENALTY→deduct（deduct 本来就一律双人）、WITHDRAW→refund-to-cash + transfer-to-cash、UNFREEZE→unfreeze + release；RECHARGE / ADJUST 在 billing 侧无对应操作，只存。种子：PREPAID `["deduct"]`，DEPOSIT `["deduct","refund-to-cash"]` |
| 24 | `invoice_mode` | `NONE` / `ON_CONSUME` / `ON_RECHARGE` |
| 25 | `status` | 读出 `ACTIVE` / `DISABLED`；写入认 `ACTIVE`/`DISABLED`/`1`/`0`，或 `enabled: bool` |

只读附加字段：`id`、`in_use`（已有企业开户）、`enabled`、`version`（每次修改 +1）、`accounts`、`total_available_cents`、`total_gift_cents`、`total_frozen_cents`、`updated_at`。禁止组合（422）：DEPOSIT + consumable；ANYTIME + PREPAID + allow_gift；withdraw_to 含非同名账户；transfer_in_from 不是 MAIN_CASH；payable_order_types 超出四种；`interest` 为真；`penalty_income_to` 不是 PLATFORM；exit_mode 不在三种内。种子编码是 `PREPAID`（按契约 H3；P1 表里写的 `PREPAY` 不用）。

### 给 A 包的契约外接口（按 A.md「需要 H」实现，实际形状）

- `POST /internal/billing/orders/{no}/pay`，body `{sources: ['TYPED:PREPAID','MAIN_CASH'], use_gift: false}`（也认单个 `source`）。按顺序试，第一个能整单付清的来源付。来源名：`MAIN_CASH` / `MAIN` / `BALANCE` / `CASH` 都表示企业余额，`TYPED:{code}` 表示类型化钱包。某个来源余额不够或钱包规则不允许就试下一个；全都不行时返回最后一个来源的错误（通常是 402 `INSUFFICIENT_BALANCE`）。其他错误（订单已关闭、超时等 409）直接返回。成功时返回订单（与 GET 相同），并多一个 `paid_source`；已付的单重复调用返回 PAID。企业号取订单自己的，`use_gift` 默认 false。
- `POST /internal/billing/orders/{no}/refund`，body `{amount_cents, to:'CASH', idempotency_key, reason}`（reason 必填）。只限已付的 PARTNER_FEE，可以多次部分退。可退额：企业余额付的单 = 现金付款 − 入账到钱包的行（保证金那几行不退，赠送金部分不退）；类型化钱包付的单 = 钱包付款额，且**退回原钱包，不退成现金**，此时返回 `to: 'TYPED:PREPAID'`。超额 409 `REFUND_EXCEEDS_PAID`，`data.refundable_cents` 给出还能退多少；同一幂等键换金额 409 `IDEMPOTENCY_CONFLICT`，重放时 `duplicate: true`。返回 `{refund_no, order_no, company_id, amount_cents, to, idempotency_key, reason, refunded_cents, refundable_cents, created_at, duplicate}`。订单状态仍是 PAID，订单详情多一个 `refunded_cents`。每笔退款都回调，`status: 'REFUNDED'`，`event_key = {order_no}:REFUNDED:{refund_no}`，载荷多 `refund_no, refund_cents, refunded_cents, refund_to`。分录 biz_type 为 `PARTNER_REFUND`（借平台收入，贷现金或钱包），记在新表 `partner_refunds`，对账新增检查 `partner_refunds`。
- `POST /gifts` 的返回 `items[]` 里每项带 `ref`、`kind`、`item_code`（原样回传请求里的 item_code）。`kind` 取值：`PACK | GIFT_CASH | TYPED_GIFT | EDITION`（已直接开通或顺延）`| COUPON | SKIPPED`。`kind=COUPON` 时 `ref` 是套餐券 id，收回用 `DELETE /coupons/{ref}`；其他情况 `ref` 是 `{礼包幂等键}@{序号}`（如 `gift:12@0`），收回用 `POST /gifts/{rawurlencode(ref)}/revoke`。请求项里 `meter`、`meter_key` 都认，`voucher_validity_days` 也认（套餐券有效期）。
- `POST /internal/billing/gifts/{ref}/revoke`：ref 是 `幂等键@序号` 时只收回该项，是礼包幂等键时整包收回。body 里的 idempotency_key 可传，不使用，每项天然只收回一次，重复调用返回 `duplicate: true`；序号不存在返回 404。返回 `{idempotency_key, ref, items:[{index,type,billing_ref,revoked|revoked_cents}], status: PARTIAL|REVOKED, duplicate}`。已生效的版本月数不收回（`revoked:false`）。
- `GET /internal/billing/typed-wallets/{companyId}` → `{items:[…]}`，每项有 `wallet_code, code, name, nature, available_cents, gift_cents, frozen_cents, required_cents, shortfall_cents, min_recharge_cents, max_recharge_cents`（同值的 `recharge_min_cents / recharge_max_cents` 也给，0 = 不限）。`hold_until` 恒为 null：billing 不知道伙伴何时退出，退出冻结到期日请 A 自己记。
- `GET /internal/billing/companies/{id}/receivables` 新增平铺的 `items[]`：待付的伙伴订单加上 FROZEN / EXECUTED 状态的违约账单，每项有 `order_no, type, status, title, amount_cents, due_cents`，违约单另带 `penalty`。`pending_orders[]`、`penalties[]` 里每项也带 `type`。`arrears_cents` 只算已执行未缴的部分；申诉中的违约金单独放在 `penalties_in_appeal_cents`；`total_due_cents` 是两者之和再加上未结的超额费用。
- 回调状态比 A.md 写的多：除 `PAID|CLOSED|REFUNDED` 外，还有 `CANCELLED`（企业取消订单）、违约单的 `FROZEN` / `EXECUTED` / `CANCELLED`。A 对不认识的状态请忽略并返回 2xx，否则 billing 会一直重试，最后标 DEAD 并告警。
- A 的 `deleteGrants` 用查询串传 company_id/source/source_ref，billing 认。

## 2. 怎么验证的

服务器 `/tmp/jdy2-partner-H/`（vendor 用 `cp -a`）：
- `php -l` 全部 PHP 文件无错。
- sqlite：`php vendor/bin/phpunit` → **OK (89 tests, 1133 assertions)**（原 71 个 + 新 18 个；并发组在 sqlite 下跳过）；MySQL 临时库全量同样 OK (89 / 1133)。
- MySQL 临时库 `jdy2_tmp_partner_h_test`（库名必须带 test，否则并发测试自跳过；用完已 DROP）：`BILLING_TEST_MYSQL=1` 并发 4 个全过（含新增「违约冻结 + 余额扣款 + 保证金扣罚同时发生无负数、每张违约单 冻结现金 + 冻结钱包 + 待缴 = 金额、对账平」），Feature 全量在 MySQL 下也全过。
- 线上库**只导结构**（`mysqldump --no-data` + migrations 表）到临时库，跑 `php artisan migrate` 只执行新迁移、seed、`billing:reconcile` → `checked=0 mismatches=0`；`migrate:rollback --step=1` 后再 migrate 均成功。
- 覆盖契约 §5 末尾点名的：幂等（建单 / 钱包操作 / 违约单 / 礼包）、deduct 双人（缺 approver、approver = operator 都 409）、冻结不足挂待缴、加成合并四种方式 + OVERRIDE + 多来源取大、`payer_company_id` 无委托头被忽略、对账新科目（含篡改违约金收入被 `penalty_income` 报出）；另有权限 403、状态机非法跳转（撤销已执行 / 执行已撤销 / 申诉期补缴 / 企业取消违约单）、回调重试到 DEAD。
- 前端：服务器 /tmp 副本（/opt/jdy2/vueweb 工作树 + 本地 overlay/vueweb + `patch-upstream.mjs`，node_modules 含 packages/*/node_modules 均 `cp -a`）：先 `vite build --mode prod` 成功；再 `vue-tsc --noEmit --skipLibCheck` = 169 个错误。把 H 改的 4 个文件换回线上原版再跑同样是 169，错误清单 diff 为空——**H 新增 0 个错误**（169 比基线 168 多出的 1 个来自 overlay 里其他包的新文件，不在 H 的文件里）。

## 3. 与契约不一致的地方及理由

1. **科目命名**：没有为每种钱包单独建科目，而是通用 `TYPED_AVAILABLE/GIFT/FROZEN` + `wallet_entries.wallet_code`。钱包类型由平台配置随时新增，按编码区分不用改代码；对账按 (科目, 编码) 汇总。
2. **违约账单建单必须带 `operator_id` 和 `approver_id`（且不同）**：建单就冻结资金，按双人处理；执行 / 撤销只要 operator。
3. **一张违约单最多冻结一种类型化钱包**（按扣款顺序第一个可扣罚的）。多钱包分摊对账和申诉都复杂，现阶段只有保证金可扣罚。
4. **客户 AI 上限**只在 `/reserve` 和「strict 且不带预留」的 `/commit` 拒；事后记账（非 strict）照记不拒，避免已经消耗的用量丢账。
5. **回调派发**：除了独立命令 `billing:partner-callbacks`，`billing:settle`（现有每分钟任务）也会顺带派发，所以不加 cron 也能工作；付款 / 关闭当时也会立即尝试一次。
6. **`BILLING_PARTNER_SERVICE_URL` 可不填**：默认取回调 URL 的 scheme+host+port 调 delegate-context。
7. **套餐券**是「付款后再顺延券上的月数」，不是减价；只能用在新购 / 续费 / 升级到券上的版本。
8. **赠送金不能付入账到钱包的行**（如保证金），也不能付充值单和违约金；有钱包行的订单不能用类型化钱包付（防钱包互转）。
9. **transfer-to-cash 只允许 `exit_mode = TO_MAIN_CASH` 的钱包**，何时转由 partner-service 决定（退出时）。
10. **企业端违约账单**：伙伴订单在「订单」抽屉里直接付，没走公共收银台——收银台按订单总额判余额，违约账单应付的是待缴；收银台文件不在 H 的改动范围内。
11. 额外加了契约没列的接口：`PUT …/typed-wallets/{cid}/{code}/requirement`（应缴额，带 revision 防乱序）、`POST /gifts/{key}/revoke`、`GET /grants`、企业端钱包流水和套餐券列表。

## 4. 需要别的包配合

- **I 包**：billing `.env` 写 `BILLING_PARTNER_CALLBACK_URL=http://127.0.0.1:9229/api/v1/internal/partner/billing-callback`、`BILLING_PARTNER_INTERNAL_TOKEN=<与 partner-service 的内部口令相同>`（I.md 已计划），之后 `php artisan migrate --force` + `config:cache`；可选 cron `* * * * * php artisan billing:partner-callbacks`（不加也行，见 3.5）。部署前按惯例备份 billing 库。
- **A 包**：实现 `POST /api/v1/internal/partner/billing-callback`，校验 `X-Partner-Internal-Token`，按 `event_key` 幂等；`status` 取值 `PAID / CLOSED / CANCELLED / FROZEN / EXECUTED`（违约单状态变化也回调），载荷含 `order_no,type,sub_type,company_id,ref_type,ref_id,idempotency_key,amount_cents,paid_cents,paid_wallet_code,paid_at,lines`；返回 2xx 才算成功。建违约单时传 `operator_id` 和不同的 `approver_id`；用 `/typed-wallets/{op}` 时 deduct 和配置了双人的操作要传 `approver_id`。伙伴中心「去支付」跳 `pay_path`（`/plan-center?tab=orders&order_no=…`）。
- **F 包**：实现 `GET /api/v1/internal/partner/delegate-context?company_id&user_id&delegation_id` → `{valid, payer_company_id, ai_payer: PARTNER|CUSTOMER, ai_cap_points, used_points}`（可包在 `{code,data}` 里），并让网关在委托会话里给 billing 的 `/reserve`、`/commit` 带 `X-Delegate-Id`。
- **G 包**：沙箱建好后调 `PUT /internal/billing/sandbox-companies {sandbox_company_id, origin_company_id, payer_company_id, delegation_id}`，回收时 `DELETE /internal/billing/sandbox-companies/{id}`。
- **J 包**：钱包类型页用 `/billing/admin/wallet-types`，已兼容 `Api.PartnerCore.WalletType` 的平铺字段、`status: ACTIVE|DISABLED`、`in_use`、按 id 更新；别名 `penalizable→penaltyable`、`withdraw_targets→withdraw_to`、`min/max_recharge_cents→recharge_min/max_cents`、`penalty_appeal_days→appeal_days`。双人项 `RECHARGE/ADJUST` 在 billing 侧没有对应操作（充值走订单、调账走平台调账），保存了但不生效。收银台 orderNo 模式付 PARTNER_FEE / WALLET_TOPUP 可用（金额 = 订单总额）；违约账单请别走收银台。

## 5. 已知问题

- 公共收银台（`components/billing/billing-checkout.vue`，不在 H 范围）不支持选预存款付款；原有套餐订单用预存款付只能调接口（`source=TYPED:PREPAID`），页面上暂时只有伙伴订单抽屉能选。
- `billing-format.ts` 的 `ORDER_TYPE` 没有新类型的中文名；列表靠后端返回的 `title` 显示，不受影响。
- 类型化钱包的「充值渠道 / 提现手续费 / 最短提现间隔 / 不足处理」等规则只存不执行（partner-service 侧按需读取）。
- 组装后的前端副本 vue-tsc 总数 169（基线 168），多出的 1 个不在 H 的文件里，需要总控 / 对应包确认。
- 服务器临时目录 /tmp/jdy2-partner-H 与临时库均已删除。
