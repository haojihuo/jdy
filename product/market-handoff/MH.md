# MH 包交接单：billing-service 应用市场增量（契约 product/15 §5.2 MH1–MH11）

日期：2026-12-07
状态：代码完成。sqlite 全量、MySQL 全量、MySQL 并发都通过；在线库结构副本上的迁移、回滚、再迁移也通过。**未部署**，部署由 MD 按 runbook 做。

## 1. 做了什么（文件清单）

改动都向后兼容：
- 已有接口只加字段和可选参数，已有表只加列。
- 原有 97 个测试原样通过。
- 老类型订单（套餐、资源包、伙伴年费、充值、违约）的行为不变。
- 只有一处新增拦截：老的平台退款口遇到市场订单返回 409 `USE_MARKET_REFUND`。老类型订单不受影响。

共 41 个文件：billing-service 38 个（新建 20 个，修改 18 个），前端 3 个。

### 迁移、配置

**`database/migrations/2026_12_10_900001_market_billing_increments.php`（新）**
- 新表：
  - 市场订单相关：`market_order_lines`、`market_refunds`、`market_outbox`
  - 结算明细与结算单：`partner_settlement_items`、`partner_statements`
  - 欠款：`partner_debts`、`partner_debt_applications`
  - 双人操作、冲回、伙伴档案：`settlement_ops`、`settlement_reversals`、`settlement_partners`
- 加列：
  - `orders.pay_recharge_no`
  - `recharges.for_order_no`
  - `editions.market_gift_items`
  - `refunds.gift_deduct_cents`
- `partner_settlement_items` 有：
  - `bundle_id / milestone_no / share_bp / retention_flag / discount_bearer`
  - 撮合字段 `settle_mode / split_instruction_no / split_status / psp_sub_merchant_id / split_at`
- down 可回滚。

**`config/billing.php`**
- 新增 `market_caller_token`。
- 新增 `market` 段：回调地址和口令、出站口令、服务地址、订单 TTL 30 分钟、`marketplace_enabled` 默认 false。
- 新增 `settlement` 段：周期模式 K12、起付额 100 元、确认期 3 个工作日、欠款抵 2 期 / 30 天、反向单宽限 15 天、保证金和抵销钱包、seller-context 缓存。

**`.env.example`**：只写键名。

**`phpunit.xml`**：测试用的市场口令。

**`app/Http/Middleware/RequireInternalToken.php`**：新增市场专用口令 `BILLING_MARKET_CALLER_TOKEN`，对应 caller = `market-service`。

**`app/Billing/Support/Accounts.php`**：新科目 `PLATFORM_PARTNER_PAYABLE`（应付伙伴货款）。

**`app/Billing/Partner/TypedWalletService.php`**：`MARKET*` 订单归入 `MARKET` 组。预存款规则里已有 `MARKET`，所以能用预存款付。

### MH1、MH2、MH5、MH9、MH10：订单

**`app/Billing/Market/MarketOrderService.php`（新）**
- 建单：
  - 幂等键 = 市场订单号，存为 `ext_idem_key = mkt:{号}`。重放返回同一张单，参数不同则 409 `IDEMPOTENCY_CONFLICT`。
  - 0 元订单不建单（422 `ZERO_AMOUNT`）。
  - 各行分摊合计必须等于订单金额（422 `LINES_MISMATCH`）。
  - 经销行的卖方、开票方只能是平台（追加节起用 `seller_type / invoice_issuer_type` 区分，见第 6 节）。
  - 撮合行在开关关闭时返回 403 `FEATURE_DISABLED {feature:'marketplace'}`。
  - 结算基数默认 = 分摊额 + 平台承担的折扣 + 补贴；自营行为 0。
- 付款：
  - 来源：企业余额（赠送金优先），或 `TYPED:PREPAID` 预存款。
  - 撮合行禁止余额付款：409 `MARKETPLACE_BALANCE_FORBIDDEN`。
  - 实付按行分摊，用最大余数法拆成现金、钱包、赠送金三份。
- 对公转账：
  - 生成一张关联订单的 BANK_TRANSFER 充值单，订单保留 `transfer_ttl_days`（7 天）。
  - 回单审核中，订单超时不关。
  - 审核入账后自动用现金付掉。
- 自动续费：`MARKET_RENEW` 且 `auto_renew` 的单，只扣现金；不足时告警 `MARKET_AUTO_RENEW_FAILED`。
- 关单、开票申请（MH9：一期只记状态和抬头；行上有 `tax_code / invoice_group`）。
- 企业端展示字段：`category=MARKET`、`market_lines`、`refunded_cents`、`market_path`、`transfer_reviewing` 等。

**`app/Billing/Market/MarketOutbox.php`（新）**
- 外发 outbox，三类消息：
  - `MARKET_CALLBACK`：支付、关单、取消、退款结果回调 market。
  - `EDITION_GIFT`：套餐赠品投递。
  - `PARTNER_EVENT`：欠款事件发给 partner-service events。
- 退避重试，次数用完标 DEAD，并发 CRITICAL 告警 `MARKET_OUTBOX_DEAD`。

**`app/Billing/OrderService.php`、`app/Http/Controllers/OrdersController.php`**
- 市场类型接入现有的 pay / cancel / presentOrder / title / lines。
- 列表的 `category` 新增 `MARKET`；`PLAN` 现在排除市场订单。
- 市场订单不触发上游同步。
- 新增 `POST /billing/orders/{no}/transfer`。

**`app/Http/Controllers/MarketInternalController.php`（新）**：内部接口，见 routes。

**`app/Console/Commands/BillingPayTimeout.php`**
- 超时关闭的市场单回调 market `CLOSED`。
- 回单在审的单不关。

**`app/Console/Commands/BillingSettle.php`**：顺带派发市场 outbox。

**`app/Console/Commands/BillingMarketOutbox.php`（新）**：`billing:market-outbox` 命令。

### MH3：原路退款

**`app/Billing/Market/MarketRefundService.php`（新）**
- 按行退部分金额（`lines[]`），也可只给总额，按各行剩余可退额的比例拆到行。
- 每行按剩余支付构成原路退：现金回现金、钱包回原钱包、赠送金回赠送金（尾差落在赠送金上）。
- 待审批的退款占住额度，两笔待审不会合计超退。
- 双人审核，两条路径：
  - market 传了 `approver_id` 且 ≠ `operator_id`：billing 直接执行。
  - 否则停在 PENDING，由平台另一人审批，审批人必须 ≠ 发起人，否则 409 `DUAL_REVIEW_REQUIRED`。
- 退款结果回调带行号（`refund_lines`）。

**`app/Billing/FinanceService.php`**
- 老的平台退款口拦住市场订单。
- 对公转账入账后（`markPaid` / `approveTransfer`）自动付市场订单。
- MH8 套餐退款扣减赠品；这个 HTTP 调用放在事务外。

### MH4：组合预检

`MarketInternalController::checkBatch`
- 同一计量项先合计数量，再调一次现有的 `EntitlementService::check`。
- 一律返回 200：`{allowed, items:[{meter, qty, allowed, code?, http_status?, message?, data}]}`。

### MH6、MH7、MH10：经销制结算

**`app/Billing/Market/SettlementService.php`（新）**
- 写明细时校验：
  - 幂等。
  - 行主人必须一致：`LINE_OWNER_MISMATCH`。
  - 不超结：Σ 基数 + 已冲回 ≤ 行结算基数，否则 `SETTLE_EXCEEDS_BASIS`。
  - 撮合开关。
- 售后冻结：`hold` / `release` 按 `hold_ref` 配对。
- 退款冲回（M2 §5.5）：
  - 未出单的明细：原地调减，减到 0 就作废。
  - 已出单且单子还能改：补一条负数行进本单并重算。
  - 已结的：补负数行，进下一期。
  - 超过可冲回额：`REVERSAL_EXCEEDS_SETTLED`。
- 应收汇总 `summary`。

**`app/Billing/Market/StatementService.php`（新）**
- 出单：
  - 按周期日出单，周期码见 K12。
  - 每个伙伴、每个周期、每种单唯一，重跑安全。
  - 不到起付额就滚入下期。
  - 先抵欠款；本期合计 ≤ 0 时开一笔欠款，单子标 NETTED。
  - 撮合行出 `COMMISSION_INVOICE` 单。
- 状态机（照 M2 §5.2）：
  - 伙伴确认 / 按行异议、3 个工作日自动确认。
  - 采购发票，金额必须等于本单应付（`INVOICE_AMOUNT_MISMATCH`）。
  - 平台验票。
- 抵销（MH7）：
  - 只有已验票的单能抵，钱包限 PREPAID / DEPOSIT。
  - 记账：借 应付伙伴货款，贷 伙伴类型化钱包。
  - 抵满即 PAID。
- 付款、扣保证金、调账 / 异议改判、确认收到应付平台款，都走 `settlement_ops`：发起人 ≠ 审批人；付款审批必须录银行流水号。

**`app/Billing/Market/DebtService.php`（新）**
- 四级追偿：
  1. NETTING：抵后续结算单，抵满 2 期且满 30 天才进下一级。
  2. DEPOSIT_DUE：告警，平台双人扣保证金。
  3. RECEIVABLE_ISSUED：出反向结算单（应付平台款）。必须先扣过保证金，或保证金为 0，否则 `DEPOSIT_FIRST`。
  4. OVERDUE：给 partner-service 发 `billing.partner_debt.overdue`。
- 结清：CLEARED；逾期后再结清的发 `billing.partner_debt.cleared`。

**`app/Billing/Market/SellerContextResolver.php`（新）**
- 伙伴端身份只由 `X-Company-Id` 推导：调 partner-service 的 `GET /api/v1/internal/partner/market/seller-context`。
- 不是伙伴：403 `NOT_A_PARTNER`。
- partner-service 不可用：503，fail-closed。

**控制器**
- `app/Http/Controllers/PartnerSettlementController.php`（新，伙伴端）
- `app/Http/Controllers/Admin/SettlementAdminController.php`（新）：平台端结算，以及市场退款审批。

**`app/Console/Commands/BillingSettlement.php`（新）**：`billing:settlement`，每天执行：
1. 明细到期；
2. 自动确认；
3. 出单；
4. 欠款升级；
5. 发外发消息。

它不动钱，支持 `--dry-run`。

**`app/Billing/Reconciler.php`、`app/Console/Commands/BillingReconcile.php`**：新增对账检查。
- 按企业（不平时同原规则冻结该企业自动扣费）：
  - `market_orders_vs_entries`
  - `market_refunds`
  - `market_lines`
  - 原 `orders_vs_revenue` 改为排除市场订单
- 平台级 `checkSettlement`（只告警 `RECONCILE_SETTLEMENT_MISMATCH`，不冻结企业）：
  - 每条明细：净额 + 佣金 = 基数
  - 每行：Σ 明细基数 + 已冲回 ≤ 行结算基数；行已终结（`settle_final_at`）时必须相等
  - `PLATFORM_PARTNER_PAYABLE` 净额 = 扣保证金合计 − 抵销合计
  - 已付结算单：实付 + 抵销 ≥ 应付

### MH8：套餐赠品

**`app/Billing/Market/EditionGiftService.php`（新）**
- 平台在版本上配置 `market_gift_items`（最多 20 项，每项要有 `product_code` 或 `product_id`，`qty` 为 1–100）。
- 套餐 NEW / RENEW / UPGRADE 订单付款后：
  - 把赠品快照进订单的 `breakdown.market_gifts`；
  - 向 market 投递 `POST /api/v1/internal/market/edition-gifts`，带 `source_ref = edition:{单号}`。
- 套餐退款：
  - 只有带赠品快照的订单才去问 market `GET …/edition-gifts/deductions`，按返回的金额从可退额里扣。
  - 问不到时返回 503 `UPSTREAM_UNAVAILABLE`。
  - 没配赠品的订单不调 market。

**`app/Http/Controllers/Admin/CatalogAdminController.php`**：版本接口读写 `market_gift_items`（只加字段）。

### 路由

**`routes/api.php`**

内部接口（前缀 `/api/v1/internal/billing`）：
- 挂 `billing.caller:market-service`：
  - `POST /market/orders`、`GET /market/orders/{no}`
  - `POST /market/orders/{no}/close`、`/auto-pay`、`/invoice-request`
  - `POST|GET /market/orders/{no}/refunds`
  - `POST /settlement-items`、`/settlement-items/hold`、`/settlement-items/release`、`/settlement-items/reverse`
- 任何内部调用方：`POST /check-batch`
- market-service 和 partner-service：`GET /partners/{subjectId}/receivable-summary`

企业端（`billing.finance`）：
- `POST /billing/orders/{no}/transfer`
- `/billing/partner/settlement-summary`、`settlement-items`、`statements[/{id}]`、`statements/{id}/confirm|dispute|invoice|offset`、`debts`

平台端：
- `/billing/admin/market-refunds[/{no}/approve|reject]`
- `/billing/admin/settlements`：列表、`generate`、`items`、`items/{id}/resolve-dispute`、`adjustments`、`ops[/{no}/approve|reject]`、`debts[/{id}/deduct-deposit|receivable]`、`reconcile`、`partners/{id}/summary`、`{id}`、`{id}/review|verify-invoice|pay-request|receivable-received|close`

**`routes/console.php`**：只加注释（cron 行说明）。

### 测试

新建：
- `tests/Feature/MarketHelpers.php`（测试辅助 trait）
- `tests/Feature/MarketOrdersTest.php`（8 个）
- `tests/Feature/MarketRefundTest.php`（3 个）
- `tests/Feature/SettlementTest.php`（4 个）
- `tests/Feature/SettlementDebtTest.php`（3 个）
- `tests/Feature/EditionGiftTest.php`（2 个）
- `tests/Concurrency/MarketConcurrencyTest.php`（2 个）

修改：`tests/TestCase.php`（`internal('market-service')` 用市场口令）。

### 前端（MH11，只动允许的 3 个文件）

**`overlay/vueweb/src/typings/billing.d.ts`**：只加类型。
- `Order` 加可选字段：`market_order_no / refunded_cents / refund_pending_cents / pay_recharge_no / transfer_reviewing / has_marketplace / market_path / market_lines`。
- 新增类型 `MarketOrderLine`。

**`overlay/vueweb/src/service/api/billing.ts`**：只加函数 `startMarketOrderTransfer`。

**`overlay/vueweb/src/views/plan-center/modules/orders-tab.vue`**
- 类别筛选加「应用市场」。
- 市场订单和伙伴订单一样在抽屉里直接付：企业余额，或能付 MARKET 的类型化钱包。
- 可「改用对公转账」，显示收款账户；回单审核中有提示。
- 详情显示应用明细、各行已退金额、已退款 / 退款审批中，并有「到应用市场查看」，按 `market_path` 跳转。
- 含撮合商品时禁用余额支付。

## 2. 怎么验证的

所有验证都在服务器 `/tmp/jdy2-mkt-MH/` 上做。vendor 是在那里 `composer install --no-scripts` 装的。

**sqlite 全量**
- 改动前基线：OK（97 tests，1218 assertions）。
- 改动后：OK（118 tests，1679 assertions）。新增 21 个；原 97 个原样通过。

**MySQL 全量**
- 临时库 `jdy2_tmp_mkt_mh_test`，`BILLING_TEST_MYSQL=1`，全量 118 个通过。
- 唯一发现的问题：MySQL 的 JSON 列会重排键，对应断言已改成按键比。

**MySQL 并发**（`tests/Concurrency`，6 个全过；其中 MH 新增 2 个，8 进程）
- 同一张市场订单 8 进程同时付：只记一笔 MARKET_PAY。
- 8 进程各退 2000（订单 10000）：恰好 5 笔成功，合计 10000，余额正确。
- 同一幂等键并发退款：只有一笔。
- 行结算基数 7000，8 进程各写 1000：恰好 7 条。
- 8 进程各冲回 1500：恰好 4 笔，剩余 1000。
- 以上每轮之后，企业对账和结算对账恒等式都为空。

**迁移**
- 用 `mysqldump --no-data` 导出线上 `jdy2_billing` 的表结构，加上 `migrations` 表数据，导入临时库 `jdy2_tmp_mkt_MH`。
- 在副本上执行 `migrate`、`migrate:rollback --step=1`、再 `migrate`，都成功；新表和新列已核对。
- 只读了线上库，没有写。

**覆盖点**
- 口令：
  - 没有口令、公共口令（哪怕自报 market-service）、伙伴口令调市场资金接口：都 403。
  - 市场口令不能调伙伴资金接口。
  - 平台端非平台管理员 403；企业端 member 403。
  - receivable-summary 只给 market 和 partner。
- 订单：
  - 建单幂等和各项校验、撮合开关 403。
  - 余额付款按行分摊、回调 market（带口令）、重复付款幂等、402、别的企业付不了。
  - 预存款付款，保证金不能付。
  - 对公转账：重复点击返回同一张；回单在审时超时不关；审核后自动付款。
  - 超时关单和内部关单都回调 CLOSED；回调重试到 DEAD 并告警。
  - 自动续费只扣现金，失败告警；开票申请；check-batch 合计和 402 数据。
- 退款：
  - 按行原路退（现金 / 赠送金比例）、幂等和冲突、待审占用、超退 409。
  - 发起人不能自批、market 双人直接执行、驳回释放占用。
  - 退回预存款；老退款口挡住市场单；按行累计和订单级对账。
- 结算：
  - 明细规则：行主人、超结、类型、撮合开关、冻结 / 解冻。
  - 完整状态机，包括非法迁移 409、验票驳回、抵销（钱包限制、超额、幂等）。
  - 付款双人：同一人 409，没有流水号 422。
  - 关闭；已结后冲回进下一期；未出单原地减；进可改的单后重算。
  - 异议剔出后裁定：KEEP 单人；ADJUST / VOID 双人，重复发起 `DUPLICATE`；自动确认；驳回操作单。
  - 恒等式检查。
- 欠款：
  - 负数期开欠款、下一期自动抵。
  - 四级顺序：没到阶段 409、有保证金不能跳过（`DEPOSIT_FIRST`）、扣保证金双人。
  - 反向单逾期后通知 partner（带口令）、确认收款双人、结清并发 cleared 事件。
  - `PLATFORM_PARTNER_PAYABLE` 对账。
- 套餐赠品：
  - 平台配置时的校验和规整。
  - 付款后投递（幂等键 `edition:{单号}`）。
  - 退款扣减（可退额 = 已付 − 已装赠品目录价）；market 不可用 503；没配赠品的订单行为不变、不调 market。

**前端**
- 做法：把线上 `/opt/jdy2/vueweb`（不含 dist）复制到 `/tmp/jdy2-mkt-MH/vueweb`，先跑基线，再换入 MH 的 3 个文件重跑。
- `vue-tsc --noEmit --skipLibCheck`：基线 168 个错误（src 167），换入后仍是 168，错误清单 diff 为空，MH 文件里 0 个错误。
- `vite build --mode prod`：成功，`dist` 已生成，无 `error during build`。

**清理**：临时库 `jdy2_tmp_mkt_mh_test`、`jdy2_tmp_mkt_MH`、导出文件和服务器目录 `/tmp/jdy2-mkt-MH` 都已删除。

## 3. 与契约不一致的地方及理由

1. **结算单状态少了 CONFIRMED。** M2 的 CONFIRMED 并进 AWAITING_INVOICE：伙伴确认后直接进待开票，`confirmed_at` 和 `auto_confirmed` 留痕。两个状态之间没有任何操作，分开只会多一次迁移。
2. **市场退款的双人审核有两条路径。**
   - market 售后已经两人签过（传 `approver_id` ≠ `operator_id`）：billing 直接执行。
   - 没传：停在 PENDING，由平台在 `/billing/admin/market-refunds` 审批。
   - 错误码用 `DUAL_REVIEW_REQUIRED`（409），与契约 §7 一致。老的 billing 退款仍是 `TWO_PERSON_REQUIRED`（403），没有改。
3. **对公转账用「充值单关联订单」实现。**
   - 订单生成一张金额 = 应付的 BANK_TRANSFER 充值单（`recharges.for_order_no`），回单上传和平台审核都复用现有页面和接口。
   - 入账后自动用现金付订单；自动付款失败时钱留在余额里，并告警 `MARKET_TRANSFER_AUTOPAY_FAILED`。
   - 「转账审核期订单保留 7 天」用 `transfer_ttl_days` 实现，回单在审时超时不关。
4. **MH5 不读 `MARKET_AUTO_RENEW_ENABLED`。** 自动续费的开关和「到期前 3 天」的时点由 market 判断。billing 只提供 `auto-pay`：只认 `MARKET_RENEW` 且建单时 `auto_renew = true` 的单，只扣现金，失败告警并返回 402。
5. **市场跳转路径。** MH11 写的是 `app-market_orders?no=`（这是路由名）。billing 返回的是路径 `market_path = /app-market/orders?no={市场单号}`，前端用 `router.push` 跳转。如果 MA 的实际路径不同，只需改 `MarketOrderService::extra()` 一行。
6. **退款冲回不自动做。** billing 退款时不自动冲回结算明细，由 market 售后在退款成功后调 `settlement-items/reverse`（可按金额或比例）。原因：哪一行、冲多少（例如里程碑、留存）只有 market 知道。
7. **工作日不含节假日。** 确认期的「3 个工作日」只跳过周末。
8. **赠送金原路退回后不再过期。** 退回的赠送金按永久赠送金入账，不恢复原来的到期日；当前账本不记赠送金批次。
9. **结算恒等式的写法。** 只有行终结（market 推最后一条明细时带 `line_final = true`）后才校验「=」，平时校验「≤」。
10. **receivable-summary 的口令。** 同时允许 market-service 和 partner-service 的专用口令调用（P1 退出、P6 上架闸门都要用）。
11. **平台「生成复核」默认只预览。** 必须显式传 `dry_run = false` 才写库，防止误点。每天的 `billing:settlement` 正常出单。
12. **撮合制一期无法付款。** 撮合行禁止余额支付，而持牌支付通道还没接，所以开关打开后撮合订单也付不了，只建好数据模型和 `COMMISSION_INVOICE` 单的路径（MZ3 的本意）。

## 4. 需要别的包配合（含 W 包）

1. **market-service（MA、MK）**
   - 提供 `POST /api/v1/internal/market/billing-callback`：
     - 认 `X-Market-Internal-Token` = `BILLING_MARKET_CALLBACK_TOKEN`；
     - 去重键 `event_key`（同一状态的重复回调都带它）；
     - body 字段见 `MarketOrderService::notify`；退款回调还有 `refund_no / refund_lines / refund_to / after_sale_no`。
   - 提供 `POST /api/v1/internal/market/edition-gifts`：认 `BILLING_MARKET_INTERNAL_TOKEN`，按 `source_ref` 幂等。
   - 提供 `GET /api/v1/internal/market/edition-gifts/deductions?company_id&order_no`：返回 `data.deduct_cents`。
   - 售后退款成功后自行调 `settlement-items/reverse`（见第 3 节第 6 条）。
   - 推最后一条明细时带 `line_final = true`。
   - 退款请求带 `operator_id`，market 侧已两人审核时再带 `approver_id`。
   - 建单的行字段按 `MarketInternalController::createOrder` 和 `MarketOrderService::normalizeLines`。
2. **partner-service（MB 第 2 波）**
   - 提供 `GET /api/v1/internal/partner/market/seller-context?company_id&user_id`：
     - 认 `X-Partner-Internal-Token`；
     - 返回 `data.subject_id`（也认 `partner_subject_id` 或 `subject.id`）；
     - 不是伙伴时返回 404 或 403。
   - 在现有 `/internal/partner/events` 处理 `billing.partner_debt.overdue` 和 `billing.partner_debt.cleared`（payload 见 `DebtService::event`）。
   - P1 退出、P6 上架闸门调 `/internal/billing/partners/{subjectId}/receivable-summary`：用 `has_overdue_debt`、`net_receivable_cents`、`unsettled_cents`。
3. **MD（部署）、W5（`jdy2.conf`）**
   - `.env` 新键：
     - 订单与回调：`BILLING_MARKET_CALLER_TOKEN`（market-service 也要持有）、`BILLING_MARKET_CALLBACK_URL / _TOKEN`、`BILLING_MARKET_INTERNAL_TOKEN`、`BILLING_MARKET_SERVICE_URL`、`BILLING_MARKETPLACE_ENABLED=false`
     - 结算：`BILLING_SETTLEMENT_*`
   - cron 加两行：
     - `* * * * * billing:market-outbox`（billing:settle 也会顺带跑，这行可选）
     - `20 2 * * * billing:settlement`
   - 部署时跑 migrate。
   - 网关：确认 `/api/v1/billing/partner/*` 和 `/api/v1/billing/orders/{no}/transfer` 能透传（同在现有 `/billing` 前缀下）。
4. **MF2（平台结算页）**：页面按 `/billing/admin/settlements*` 和 `/billing/admin/market-refunds*` 接；双人操作返回 `op_no`，审批用 `ops/{no}/approve|reject`。**伙伴端页面**按 `/billing/partner/*` 接。
5. **平台套餐页（W 包或 MF）**：编辑版本时可提交 `market_gift_items: [{product_code|product_id, sku_id?, qty}]`；GET 版本列表会返回这个字段。MH 不改套餐页。

## 5. 已知问题

1. **预存款赠送部分退款后变可用。** 用预存款付款时，若用到了预存款的「赠送部分」（PREPAID 规则 `allow_gift = true`），原路退款会把这部分退成可用余额，而不是赠送部分。账本目前只记录钱包合计；要分开需要在订单上多记一列。金额一致，对账平。
2. **欠款升级要两个条件同时满足。** 只有「抵满 2 期」且「满 30 天」才进入扣保证金阶段（M2 原文是两个条件）。如果月结期间伙伴一直没有新货款，欠款要等 2 个周期出单后才升级。
3. **伙伴身份缓存 60 秒。** seller-context 结果缓存 60 秒，伙伴身份变化（如退出）最多晚 60 秒生效。
4. **只自动跑「抵后续结算」这一级。** 扣保证金、出反向单、确认收款都是平台人工双人操作；`billing:settlement` 只做升级和通知，不动钱。
5. **前端只做了编译验证。** `vue-tsc` 基线是 168（线上树）。总控提到的 170 可能是叠加了其他包 overlay 之后的数，MH 没有新增错误。`vite build --mode prod` 成功。页面上的交互（转账、跳转市场）没有在浏览器里点过，需要在联调时验证。

## 6. 追加（总控 2026-12-07，MA 交付后，对应 MA.md §4）

### 6.1 做了什么

改动只在 billing-service 内（白名单内）：
- 改：迁移文件（尚未部署，直接在原文件里改）、MarketOrderService、SettlementService、DebtService、StatementService、SellerContextResolver、MarketInternalController、SettlementAdminController、routes/api.php、MarketOrdersTest
- 新建：tests/Feature/MarketFollowupTest.php（3 个测试）

**1. 新增 finance-check 内部口**
- `GET /api/v1/internal/billing/market/finance-check?company_id&user_id&role`，只认 market 口令。
- 规则与费用中心（RequireGatewayContext）一致：`role = super_admin` → true；`role = admin` 且在超管指定的财务管理员名单里 → true；其他 false。
- billing 不存用户角色，所以 `role` 由 market 把网关头 `X-Company-Role` 原样传过来。不传 role 时只看是否在名单里，返回 `role_checked = false`，超管会判成 false。**请 MA 一定传 role。**
- 返回 `{finance, super_admin, finance_admin, role_checked}`。

**2. K5 先行赔付追偿**

入口二选一：
- `POST /internal/billing/settlement-items/compensation-recover`
- 或在 `settlement-items/reverse` 上带 `recover_mode = COMPENSATION`

参数：`{idempotency_key, amount_cents, compensation_no?, reason?}`，再加二者之一：
- `order_no + line_no`：billing 从订单行推出伙伴主体，并校验金额 ≤ 该行实付（K5 单笔上限，超了 409 `COMPENSATION_EXCEEDS_PAID`）；
- `partner_subject_id`（+ `partner_company_id`）。

billing 登记一笔 `source = COMPENSATION` 的欠款，幂等键为 `comp:{key}`，然后按顺序追：
1. 后两期结算抵减：NETTING，出单时自动抵；
2. 扣保证金：抵满 2 期且满 30 天后进 DEPOSIT_DUE，平台双人操作；
3. 记欠款：出应付平台款反向结算单，宽限 15 天，逾期变 OVERDUE 并通知 partner；
4. 违约账单（新增）：`POST /billing/admin/settlements/debts/{id}/to-penalty`，只有 OVERDUE 能转，双人（settlement_ops `DEBT_TO_PENALTY`）。
   - 审批通过后，用现有 PenaltyService 按剩余欠款建违约账单：`ref_type = partner_debt`、`ref_id = 欠款号`，发起人 / 审批人就是违约账单的双人，之后照常冻结 → 申诉 → 执行。
   - 欠款结转为 PENALTY_ISSUED，反向结算单标 CONVERTED，并投事件 `billing.partner_debt.to_penalty`。
   - 普通退款产生的欠款逾期后也可以走这一步。

**3. 伙伴主体 id 与「自营 = 1」的冲突**
- 核对结论：会冲突。partner-service 的 `pt_subjects` 用自增 id，第一个伙伴主体就是 1。
- 已改为显式类型字段，不再靠 id 魔数：
  - 订单行新增 `owner_type / seller_type / invoice_issuer_type`，取值 `PLATFORM | PARTNER`；类型为 PLATFORM 时对应的 id 为空。
  - 经销行的卖方、开票方固定 PLATFORM（传了也忽略 `seller_partner_id`）。
  - 结算明细、seller-context、调账接口都接受主体 id = 1。
  - 只有 `owner_type = PARTNER` 且 id 一致的行才能推结算明细，自营行一律 `LINE_OWNER_MISMATCH`。
  - 不传 `owner_type` 时：`owner_partner_id > 0` 视为伙伴，否则视为自营。

**4. 售后退款与安装失败自动退款**：按总控决定，不改，仍停在 billing 待审，由平台在 `/billing/admin/market-refunds` 审批。只有 K5 走 `approver_id` 直接执行。

### 6.2 怎么验证的

- 服务器 `/tmp/jdy2-mkt-MH/`：sqlite 全量 OK（121 tests，1747 assertions）。
- MySQL 临时库 `jdy2_tmp_mkt_mh_test`：全量含并发 OK（121 tests）。
- 线上结构副本 `jdy2_tmp_mkt_MH`：migrate → rollback → migrate 成功，新增的 4 个列都在。
- 临时库和目录已删除。
- 新测试覆盖：
  - finance-check 的 6 种组合，以及非 market 口令 403；
  - 主体 id = 1 的伙伴行能结算、自营行被拒、`owner_type` 缺 id 或类型非法时 422；
  - K5 全流程：行外追偿 422、超实付 409、幂等重放和冲突；下期抵 800 → 抵满 2 期 + 30 天 → 出反向单 2200 → 逾期；没逾期转违约账单 409；双人审批（同一人 409）→ 违约账单 2200（ref 指向欠款）→ 反向单 CONVERTED；应收汇总的欠款归 0；结算对账恒等式成立。

### 6.3 需要 MA 改的地方

1. 建单行：自营行传 `owner_type: PLATFORM`（或不传 `owner_partner_id`），不要再把 0 换成 1；伙伴行传 `owner_type: PARTNER` 和 `owner_partner_id`（可以是 1）。经销行不用传 `seller_partner_id / invoice_issuer_id`，传了也会被忽略。
2. 读订单行时用 `owner_type / seller_type / invoice_issuer_type` 判断自营还是伙伴，不要用 `owner_partner_id === 1`。
3. finance-check 必须带 `role`（来自 `X-Company-Role`）。
4. K5 先行赔付：给买家的退款照旧走 refunds（带 `approver_id`）。向伙伴追偿改调 `compensation-recover`，或 reverse 带 `recover_mode = COMPENSATION`。**同一笔赔付不要再调普通 reverse 冲明细，否则会重复追。**

### 6.4 已知问题

- ~~FROZEN 回调在外层事务提交前推送~~：已在 §7 修复。
- ~~违约账单撤销或退回后欠款不恢复~~：已在 §7 修复。
- finance-check 在企业还没有设置行时，会按现有逻辑补插一行默认设置（与费用中心相同）。

## 7. 追加（总控 2026-12-07 第二轮：修复 §6.4 前两条）

### 7.1 做了什么

- **FROZEN 回调改到提交后再推**：`app/Billing/Partner/PartnerCallbackService.php` 的 `flushOrder()` 改为 `DB::afterCommit(fn () => $this->flushNow($orderNo))`。
  - 回调行（partner_callbacks）仍在业务事务里写入，相当于 outbox。立即推送这一步等最外层事务提交后才执行。
  - 不在事务中时立即执行，所以原有调用方行为不变。
  - 事务回滚时不推送，回调行也随之回滚。
  - 推送失败时，由原有的重试命令补推。
- **违约账单撤销或退回时恢复欠款**：
  - `PenaltyService::cancel()`（申诉期内撤销 FROZEN）和 `reverse()`（执行后退回）都在同一事务内调用 `DebtService::restoreFromPenalty()`。
  - 生效条件：违约账单的 `ref_type = partner_debt`（即来自 `debts/{id}/to-penalty`），并且对应欠款当前是 `PENALTY_ISSUED`，`penalty_no` 与该账单一致。不满足条件的违约账单行为完全不变。
  - 处理内容：
    - 欠款回到 `OVERDUE`（待追），`penalty_no` 清空，`recovered_cents` 扣回。
    - 新增一条冲销明细 `PENALTY_VOID`（金额为负）。
    - 反向结算单从 `CONVERTED` 恢复为 `OVERDUE`。
    - 发出事件 `billing.partner_debt.penalty_voided`。
  - 恢复后可以照常线下收款结清，也可以再次转违约账单。
    - 第二次转换起，违约账单的幂等键带序号（`debt-penalty:{debt_no}:2`…）。第一次转换的键不变，向后兼容。
    - 从这一轮开始，`to_penalty` 和 `penalty_voided` 事件的 event_key 都带 `:{penalty_no}` 后缀，这样多次转换不会重键。
- 没有新增迁移，也没有新增或改动接口。

### 7.2 怎么验证的

- 新增 `tests/Feature/MarketPenaltyLinkTest.php`，共 2 个测试：
  - ① 转违约账单审批时，记录每次 partner 回调发生时的 `DB::transactionLevel()`，断言等于测试基线层数，即发生在审批事务提交之后；并断言 FROZEN 回调行为 DONE。
    - 反证：把修复临时改回同步推送后，该测试失败。
  - ② 依次验证：
    - cancel 后欠款恢复为 OVERDUE，结算单恢复为 OVERDUE，产生事件，逾期汇总为 3000；
    - 再转一次 → execute → reverse，欠款再次恢复，明细为 [3000,-3000,3000,-3000]；
    - 之后收款双人审核通过，欠款 CLEARED；
    - 与欠款无关的违约账单撤销不受影响；
    - Reconciler 的 checkSettlement 和 checkCompany 均无差异。
- `MarketFollowupTest` 中 to_penalty 的 event_key 断言同步加了后缀。
- 全量测试：sqlite 和 MySQL（临时库 `jdy2_tmp_mkt_mh_test`，含并发测试）都通过，结果均为 `OK (123 tests, 1790 assertions)`。
- 用完已删除临时库和 `/tmp/jdy2-mkt-MH/`。

### 7.3 对其他包的影响

- partner-service：FROZEN 回调会比原来稍晚到达（在事务提交之后），回调内容不变。
- 违约账单撤销或退回后，partner 端看到的欠款状态会回到逾期（应收汇总 `overdue_debt_cents` 随之恢复）。新增事件 `billing.partner_debt.penalty_voided`，需要订阅的一方可以按需接入。
