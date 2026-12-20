# R — 独立复核：套餐 · 钱包 · 支付（2026-12-07）

范围：`billing-service/**`、各服务计量接入（ai / page / docgen / survey / weboffice、overlay 上游五个服务 + `50-billing-services.mjs`、`server/crontab-patches/billing*`）、网关（`BillingBridgeController`、`BillingContext`、`EnforceBillingFeatures`、`BillingBridgeServiceProvider`）、前端（plan-center、components/billing、platform-manage/billing-*、75/76 补丁）、部署（`23-billing-service.sh`、`apply-overlay.sh` 的 billing 部分）。
只读审查，没有运行任何东西。每一条都对着代码路径核对过（服务接入和前端两块由子代理逐行读，我抽查了其中的 P1）。先读代码形成结论，没有先看交接单。

**结论：P0 0 条，P1 6 条，P2 20 条。** 核心账务（复式记账、钱包行锁、余额不为负、幂等键、整数分 / 微元、报价归属本企业、服务端定价、双人审核同人校验、回调未开通渠道拒绝、身份头由网关重拼）整体是对的。P1 集中在三处：升级折算、对公转账审核、存量 / 新建无限企业被自动降级，另有三条计量接入的漏计。

---

## P1（上线前要修）

### P1-1 升级折算按「当前 SKU 价 + 最近一次订单的周期」算抵扣，不按实付，可以套出差价
- 位置：`billing-service/app/Billing/OrderService.php:236-252`（`proration`）。周期来自 `:241` 的 `$sub->cycle`；`fulfil` RENEW 在 `:423` 写 `'cycle' => $order->cycle`。
- 场景：
  1. 买 PRO 年付（999000 分，365 天）。
  2. 再续 1 个月 PRO 月付（99900 分）。RENEW 允许换周期，订阅的 cycle 变成 MONTH，剩余约 395 天。
  3. 升级到 FLAGSHIP 时，抵扣按 PRO 月价折日：99900/30 × 395 ≈ 1,315,350 分，而实际只付了 1,098,900 分。
  4. 多抵约 2,160 元。
- 同一个根因还有两种情况：
  - 平台改价后，老订阅的抵扣跟着新价变。
  - 平台指派（ADMIN_ASSIGN）的付费版也被当成「已付」抵扣，`isPaidActive` 在 `:148` 不看来源。
- 修复建议：
  - 订阅上记「本期实付」：每个订单的 `paid_cents` 和覆盖的天数（或日单价）。
  - 抵扣 = 剩余天数 × 实付日单价，并且不超过未消耗的实付。
  - 非订单来源（ADMIN_ASSIGN / MIGRATION / TRIAL）抵扣为 0。
  - 至少禁止 RENEW 改变周期。

### P1-2 对公转账审核可以由一个平台管理员按任意金额入账，绕过双人审核
- 位置：
  - `billing-service/app/Http/Controllers/Admin/FinanceAdminController.php:207`：`amount_cents` 只校验 `integer|min:1`，没有上限。
  - `billing-service/app/Billing/FinanceService.php:152-159`：按实际到账改写支付单和充值单金额后直接 `markPaid`。
- 场景：
  - 任意企业下一张 1 元的对公转账充值单，状态是 PENDING，回单都可以不传（`:146` 接受 PENDING）。
  - 平台任何一个管理员都可以「审核通过」，填 `amount_cents=100000000`，企业现金直接加 100 万元。
  - 后台入账（ADMIN_CREDIT）和调账要双人，这条路径不要。
- 修复建议：
  - 实际金额 ≠ 充值单金额时不直接入账：要么转成一笔待第二人审批的 ADMIN_CREDIT / 调账，要么只允许 ≤ 原金额。
  - 只允许审核 SUBMITTED（已传回单）的单子。
  - 整个审核放进一个事务，先 `lockForUpdate` 充值单。现在 `:139` 无锁读，两个人并发审核时充值单金额和实际入账会不一致。

### P1-3 「首次被问到自动开免费版」+ 写回上游，会把没迁移的 UNLIMITED(100) 企业在上游降成 FREE
- 位置：
  - `billing-service/app/Billing/SubscriptionService.php:43-68`：`createFree` 不看上游套餐，写 `upstream_sync_status=PENDING`。
  - `billing-service/app/Billing/Upstream/UpstreamSync.php:210-225`：`upstream_plan_id` 为空时调 change-plan。
  - `billing-service/app/Console/Commands/BillingSettle.php`：`syncPending` 每分钟跑。
- 场景：
  - `billing:migrate-existing` 只在部署时按上游 plan 100 的名单跑一次。
  - 之后用 `server/06-account.sh` 新建的无限企业（它就是用 plan_id=100 建企业）一旦被网关功能开关或任何服务问到权益，就自动开 FREE。
  - 1 分钟内被写回上游 `companies.plan_id = FREE`：成员 10、管理员 1、系统 1，AI 额度也随之变化。
  - 部署时设了 `JDY2_BILLING_MIGRATE_EXISTING=0`，或迁移中途失败后服务已经在接流量，也会这样。
  - 上游 TRIAL / FREE-VERIFIED 以外的手工套餐同样会被覆盖（D4 只说 TRIAL / 无订阅 → FREE）。
- 修复建议：
  - `createFree` 时问一次上游当前套餐：是 `legacy_unlimited_plan_id` 就直接开 INTERNAL，标 `upstream_sync_status=OK`。
  - 不是 TRIAL / FREE-VERIFIED / 无套餐的，开 FREE 但标 `SKIPPED`，不写回，并告警给平台人工处理。
  - 另外把 06-account.sh 改成建完企业后调平台指派 INTERNAL。

### P1-4 storage_mb 存量上报：小数被 422 拒掉，几个服务互相覆盖（子代理发现，已抽查）
- 位置：
  - `page-service/app/Billing/PageBilling.php:134` 上报 `round(bytes/1048576, 4)`（小数）。survey、weboffice、oss 同理。
  - `billing-service/app/Http/Controllers/InternalController.php:141` 校验 `'value' => 'required|integer|min:0'`。
  - `billing-service/app/Billing/UsageService.php:456` 按 `(company_id, meter_key)` upsert，后写的覆盖先写的。
- 场景：
  - page / survey / weboffice 的上报几乎全部 422，调用方只看 `ok()==false`，静默丢弃。
  - 能落表的那一条也会被下一家服务覆盖。
  - `storage_mb.used` 只反映 oss，或者最后上报的那家服务。page / survey / weboffice 的 `check('storage_mb')` 用这个 used 判断，于是可以远超套餐存储。
- 修复建议：
  - 上报 `(int) ceil(mb)`。
  - `stock_reports` 主键加上 `service`，`stockValue()` 按企业 + 计量项求和。

### P1-5 ai-service 的预留幂等键在 15 分钟桶内复用，第二次起跳过余额 / 额度检查
- 位置：
  - `ai-service/app/Billing/AiBilling.php:109-110`：`$key = 'ai-gate:'.$companyId.':'.$actionKey.':'.$bucket`。`actionKey = sha1(user|method|path)`，桶 = `now / 900s`。
  - billing 端 `UsageService.php:122-125`：同键直接返回旧预留，不管它的状态，也不再检查。
- 场景：
  - 开了余额续用以后，本地检查放行（remaining=-1），billing `/reserve` 是唯一的 INSUFFICIENT_BALANCE 闸门。
  - 同一用户在 15 分钟内重复跑同一个工具或问数，拿到的是已经 COMMITTED / RELEASED 的旧预留，不会返回 402。
  - commit 不是 strict，`overage_pending_micros` 会超过余额无限累积，钱收不回来。
  - 即使没开续用，第二次起也不再占预留额度。
- 修复建议：
  - 每次放行的请求用新的随机键（actionKey 只用于本地去重）。
  - 或者 billing 端遇到同键但状态 ≠ ACTIVE 时按新请求处理，或返回 409 要求换键。

### P1-6 users-service 短信在发送之后用 strict=true 记账，超额短信不计费、也不记溢出
- 位置：
  - `overlay/newcube/services/users-service/app/Jdy2Billing/MeteredSmsSender.php:24-35`：先 `send` 再 `record`。
  - `overlay/newcube/services/users-service/app/Jdy2Billing/BillingGate.php:135`：commit 总是 `+ ['strict' => true]`。
- 场景：
  - 额度用完、余额不够时，billing 回 402 并且不记账（strict）。
  - `record()` 只写日志，已经发出去的短信白发。
  - 用量账本也看不到这部分溢出，对账和成本报表少记。
  - 每条短信的幂等键是 `Str::uuid()`，重试会重复记，这一点影响较小。
- 修复建议：
  - `record()` 走非 strict commit（billing 默认就只记不拦）。
  - 发送前另做一次 `check`（或者 strict 的 reserve）来决定发不发。

---

## P2（可以上线后修）

**billing-service**

1. **退款金额不受原充值单约束。**`FinanceService.php:366-394`：`recharge_no` 可选，金额只受现金余额约束，同一张充值单可以多次退款。建议按原充值单累计已退金额 ≤ 充值金额，并要求必须填原单号。
2. **赠送金有效期没有生效。**`gift_expires_at` 只存不用（`FinanceService.php:248`），没有任何过期扣回逻辑。页面显示有效期，会误导。
3. **平台指派会清掉已付款的到期降级。**`SubscriptionService::apply` 默认清空 `pending_*`（`:160-165`），`assign()` 会把已付款的到期降级（`OrderService.php:434-438`）静默清掉，那笔钱既不履约也不退。建议指派前检查 `pending_order_no` 并要求先处理。
4. **资源包付款时不复核版本。**PACK 订单付款时不校验 `basis_revision`，也不重新检查版本 rank（`OrderService.php:385`）。下单后回落免费版，照样能付款履约，有效期按 12 个月算（`packExpiry`）。
5. **余额续用的余额检查不原子。**`EntitlementService.php:312-319` 和 `UsageService.php:102-113` 只比 spendable 和本次需要的钱，不占用余额，并发请求可以同时通过。commit 不是 strict，`overage_pending_micros` 可以超过余额，由 settle 停用续用兜底，形成小额欠款。建议在 reserve 时把预计费用记入一个「预占」列。
6. **company-service 不通时每次都探测平台企业。**`CompanyRegistry::isPlatform` 探测失败会 `Cache::forget`（`:75-79`），于是每次 `context()` 都同步 HTTP 一次（超时 10 秒）。overview 一次请求会调好几次 `context()`，各服务调 billing 会因此整体超时、被当成 billing 不可用。建议失败也负缓存 30-60 秒。
7. **单个平台管理员可以把任意企业标成平台或身份桥企业。**`PUT /admin/companies/{id}/flags`（`CompaniesAdminController.php:250-271`），标了就全面免计费，只有审计，没有双人。建议 `is_platform` / `is_bridge` 改为双人审核，或者只读配置。
8. **回调原文表无限增长。**公开回调每次请求都写 `callback_logs`，正文最多 64KB（`PayNotifyController.php:36`），只按 IP 每分钟 600 次限流，可以被刷库。建议未开通的渠道不落正文，或者加清理任务。
9. **到账时不校验渠道。**`markPaid` 不校验 `payments.channel` 是否等于回调渠道（`FinanceService.php:102-134`）。二期开在线渠道前要加上。

**服务接入（子代理发现，我没逐条复核）**

10. **WPS 编辑槽只在发令牌失败时释放。**`weboffice-service/app/WebOffice/Billing/WebOfficeBilling.php:47-48`，TTL 7200 秒。用户开关几个文档就把 `wps_concurrency` 占满 2 小时，其他人收到 409。
11. **datafactory 的 df_runs 在事务里提交。**`50-billing-services.mjs:107` 在 run 落库事务内 commit：回滚后照样扣量。402 时不推进 `next_run_at`，每分钟反复撞 billing。
12. **crontab 消息计费键不稳定。**`server/crontab-patches/billing-apply-patches.php:62,82` 用 `uniqid()` 或按分钟的时间做键，重试会重复计费。
13. **overlay 在非拒绝类 4xx 上丢用量。**`PendingUsage.php:122-126`、`BillingGate.php:150-153` 遇到口令错误这类 4xx 直接丢掉，不进待补账，和 Laravel 服务的做法不一致。
14. **页面助手预检用了契约外的错误码。**`page-service/app/Billing/AiService.php:55,58` 用 `AI_NOT_IN_PLAN` 403、`AI_QUOTA_EXCEEDED` 409，前端统一对话框认不出来，而且 409 和 CONCURRENCY_LIMIT 冲突。
15. **docgen 批量期间重复占额度。**`DocgenBilling.php:58` 逐份 commit 时不带 `reservation_id`，预留和已用重复占额度，并发时会误报 402。
16. **两处小泄漏 / 误伤。**ai `QuotaReservations::guarded` 拿锁超时时，预留 id 丢失，要等 TTL 过期。Laravel `BillingClient::entitlements` 遇到任何非拒绝的非 2xx（比如单家企业的 429）都会触发全局 `billing:down`。
17. **（待核实）短信计费企业的来源。**`MeteredSmsSender` 从请求头取 `X-Company-Id`。公开的验证码接口上，网关是否覆盖客户端自带的这个头没有核实；如果不覆盖，可以把短信算到别家企业头上。

**前端（子代理发现）**

18. **非财务用户看到 ¥0.00。**`components/billing/billing-quota-dialog.vue:66`：余额不足对话框对非财务用户显示「本次需要 ¥0.00，当前可用余额 ¥0.00」（服务端按 D8 不给金额）。建议字段缺失时改成「请联系财务管理员充值」。
19. **财务权限未知时按「有权限」处理。**`billing-quota-dialog.vue:24,~134`：`finance` 为 null（概览没加载完或加载失败）时显示购买按钮。按钮只是跳转，不泄露数据，但应改成 `=== true`。
20. **结算页不会重新报价。**`components/billing/billing-checkout.vue:143`：报价过期后只弹提示，没有重新报价的入口。

---

## 核对过、没问题的

**口令与身份**
- 三种入站口令都是 `hash_equals`，配置为空一律拒绝（`RequireGatewayContext`、`RequireGatewayToken`、`RequireInternalToken`）。
- 部署脚本保证两把口令不同；selftest 测了缺口令时回 403。
- 网关转发时整组身份头重新拼，浏览器自带的 `X-Company-Id / X-User-Id / X-Company-Role / X-Platform-Admin / X-Billing-*` 一个都不带过去。
- `/billing/admin` 的大小写和斜杠变体也走平台校验；平台判定问不到时按「不是」（fail-closed）。
- 回调把身份头盖成 0，并去掉 `x-billing-*` 前缀的头。

**财务权限与跨企业访问**
- 所有金额接口都挂了 `billing.finance` 中间件。
- 指定的财务管理员还必须当前是 admin。
- overview、usage、catalog、settings、alerts 对非财务用户都不给金额字段。
- 订单、充值单、预留、报价都按 `company_id` 过滤，拿不到别家企业的单子。

**账务**
- 钱包所有改动都先 `FOR UPDATE` 锁钱包行，扣完任一企业科目为负就整笔回滚。
- 每笔流水借贷必须相等。
- `wallet_txns.idempotency_key`、订单号、报价号、`usage_ledger` 和 `reservations` 的 `(company, key)` 都有唯一约束，并发时按唯一约束兜底返回第一次的结果。
- 锁顺序固定：订阅 → 订单 → 钱包；月度行 → 资源包 → 钱包。
- 微元换算正确：1 分 = 10,000 微元，结算取整分、余数结转。
- 订单金额全部来自服务端报价；报价有过期时间并锁定当时的订阅 revision，付款时 revision 变了就 QUOTE_STALE。

**退款、双人审核、回调、对账**
- 退款只从现金冻结，审批要另一个人。
- 调账、后台入账要另一个人。
- 未开通的渠道回调返回 CHANNEL_NOT_ENABLED；线下渠道验签恒为失败，不可能通过回调入账。
- 支付单按 `pay_no` 加锁幂等。
- 对账覆盖了余额重算、借贷平衡、订单与收入、按量应付三项。

**豁免与降级策略**
- 平台、身份桥、INTERNAL 企业豁免。
- FREE 在首次查询时自动开通（但见 P1-3）。
- D11 的大 / 小任务划分正确；功能开关 fail-open，而且只拦写操作（weboffice 全部拦，契约本来就这样写）。
- 错误码和 HTTP 状态原样透传。

**迁移命令**
- `billing:sync-upstream-plans` 不碰 UNLIMITED(100)：INTERNAL 只做映射。
- 上游已有的套餐 code 是 TRIAL、FREE-VERIFIED、UNLIMITED，和 FREE、BASIC、PRO、FLAGSHIP 不冲突。
- `billing:migrate-existing` 按上游 `is_current` 订阅取 plan 100 的企业，幂等：已是 INTERNAL 的跳过，已有付费订阅的不覆盖。

**部署**
- 口令只生成一次，不打印，`.env` 是 640。
- 库账号只对 billing 库有权限，脚本会检查。
- 执行顺序：migrate → seed → 同步上游套餐 → 存量迁移 → 起 fpm / nginx → 装 cron。
- 配置改动失败会还原。

**前端**
- 分转元正确，充值用 `Math.round(x*100)`。
- 下单只传 `quote_id`。
- 全局拦截器只认 5 个 billing 错误码，不吞其他错误，也不会自己触发自己。
- 补丁的锚点找不到时直接失败。
- 没有用 `v-html`；打开回单链接前有 URL 安全校验。
