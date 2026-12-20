# MA 交接单：market-service 骨架与核心（第 1 波）

服务：`market-service/`，Laravel 11，127.0.0.1:9226，库 `jdy2_market`。模块自动发现：每个模块的 `<X>ServiceProvider`、`Console/*`、`Schedule.php`，路由在 `routes/modules/*.php`。返回统一用 `{code:'OK', message, data}`，错误码由 `App\Support\MarketException` 给出。

## 1. 做了什么（文件清单）

共 151 个文件，全部在 `market-service/` 下（不含 vendor、storage）。没有碰其他包的文件。

**框架与公共**
- `composer.json`、`composer.lock`、`artisan`、`bootstrap/{app,providers}.php`
- `config/*.php`，其中 `config/market.php` 是本服务的全部配置
- `public/*`、`routes/{api,web,console}.php`
- `.env.example`：只有键名；23 个功能开关全部为 false；`MARKET_LICENSE_ENFORCE=off`
- `phpunit.xml`：口令都是假值，用内存 sqlite
- `app/Support/{Api,AuditLogger,Clock,MarketException}.php`
- `app/Providers/AppServiceProvider.php`（模块发现）

**中间件** `app/Http/Middleware/`
- `RequireGatewayToken`、`MarketContext`、`RequirePlatformAdmin`、`RequireInternalToken`、`RequireFeature`
- 路由组：
  - `market.web` = 网关口令 + 上下文 + 限流
  - `market.admin` = 在 `market.web` 基础上加平台管理员
  - `market.internal` = 内部口令 + 限流
  - `internal.token:billing-callback` 只认回调专用口令
  - `feature:<key>` 只拦写请求

**Core** `app/Modules/Core/`
- 服务：
  - `Services/{Features, MarketEvents, Outbox, DualReview, Notifier, Sequence, SellerContext}`
  - 外部服务客户端：`Services/{BillingClient, PartnerClient, InstallerClient, GatewayClient}`
  - 网关用：`Services/MenuContext`
- `Support/{HttpJson, BundleAllocator}`
- 第 2 波接口与默认实现，在 `CoreServiceProvider` 里用 `bindIf` 注册，MB 和 MS2 可以覆盖：
  - `Contracts/{PricingResolver, ListPricePricingResolver}`
  - `Contracts/{ListingGate, DefaultListingGate}`
  - `Contracts/{SellerWhitelist, NullSellerWhitelist}`
  - `Contracts/{PromotedListings, NullPromotedListings}`
  - `Contracts/{SplitGateway, NullSplitGateway}`
- 控制器：`Http/Controllers/{InternalController, DualReviewController}`
- 命令：`Console/{OutboxCommand, NotifyDispatchCommand}`，调度在 `Schedule.php`

**Catalog**
- `Services/{Catalog, ProductEditor, ProductStateMachine}`、`Support/Types`
- `Http/Controllers/{CatalogController, AdminCatalogController}`
- `CatalogServiceProvider`：双人执行器「强制下架」「召回」

**Trade**
- 服务：`Services/{Checkout, Orders, OrderLines, Fulfillers, Settlement, PurchaseRequests, Cart, TradeSweeper}`
- 接口：`Contracts/LineFulfiller`
- 控制器：`Http/Controllers/{OrderController, PartnerSalesController, AdminOrderController, InternalController}`
- 监听：`Listeners/TradeListeners`；命令 `Console/TradeSweepCommand`；`Schedule.php`

**License**
- 服务：`Services/{Licenses, Installations, Renewals, LicenseSweep, RuntimeSnapshot, Gifts}`
- 履约器：`Fulfillers/{InstallFulfiller, EntitleFulfiller}`
- 控制器：`Http/Controllers/{LicenseController, AdminController, InternalController}`
- 监听：`Listeners/PartnerLifecycle`；命令 `Console/LicenseSweepCommand`；`Schedule.php`

**AfterSale**
- `Services/{AfterSales, Compensations}`、`Http/Controllers/AfterSaleController`
- 命令 `Console/AfterSaleSweepCommand`；`Schedule.php`

**Promo**
- `Services/PromoEngine`、`Http/Controllers/PromoController`
- 命令 `Console/PromoSweepCommand`；`Schedule.php`

**Reports**
- `Services/Reports`、`Http/Controllers/ReportController`
- 命令 `Console/ReportsAggregateCommand`；`Schedule.php`

**路由** `routes/modules/{core, catalog, trade, license, aftersale, promo, reports}.php`，共 100 条 `api/v1` 路由。

**迁移** `database/migrations/2026_12_10_1{0,1,2,3,4,5,6}0001_*`：只用 `2026_12_10_1*`，没有占用 2* 和 3*。

**种子** `database/seeders/{DatabaseSeeder, CoreSeeder, CatalogSeeder, PromoSeeder}`

**测试** `tests/TestCase.php`，以及 `tests/Modules/` 下：
- Core：`{Access, DualReview, Outbox, Concurrency}Test`
- Catalog：`CatalogTest`
- Trade：`{OrderFlow, Fulfilment}Test`、`BillingFake`
- 其余：`License/LicenseTest`、`AfterSale/AfterSaleTest`、`Promo/PromoTest`、`Reports/ReportsTest`

## 2. 怎么验证（命令与结果）

在服务器临时目录 `/tmp/jdy2-mkt-MA/market-service` 里跑（只用这个目录，用完已删）：

```bash
composer install --no-scripts                 # 含 dev，从 composer 缓存装
php vendor/bin/phpunit                        # 内存 sqlite
# 结果：OK, Tests: 50, Assertions: 395, Skipped: 3（3 条是只在 MySQL 上跑的并发用例）

DB_CONNECTION=mysql DB_DATABASE=jdy2_tmp_mkt_ma DB_USERNAME=root DB_SOCKET=/var/run/mysqld/mysqld.sock php vendor/bin/phpunit
# 结果：OK (50 tests, 400 assertions)，含 ConcurrencyTest
# 这一项用 fork 做真并发：提交令牌、授权 source_ref、双人审批

php artisan migrate:fresh --seed --force      # sqlite 文件库：全部迁移和种子 DONE
php artisan route:list --except-vendor        # 100 条 api/v1 路由
php artisan schedule:list                     # 各模块调度都已注册
```

临时库 `jdy2_tmp_mkt_ma` 已删，`/tmp/jdy2-mkt-MA` 已删。线上库、`/opt/jdy2`、`/etc` 和服务都没有动。

**用例覆盖**
- 权限：非平台 403、成员越权 403、缺口令 403、委托会话 403、跨企业 404
- 开关关闭时写接口 403
- 价格只信服务端：前端传的价格被忽略；回调金额对不上时返回 `BILLING_MISMATCH`
- 幂等：提交令牌、回调、退款、授权、赠品
- 状态机：订单 / 行、授权 C2/C3/K15、售后
- 双人审核：本人不能批，返回 `DUAL_REVIEW_REQUIRED`
- K3 组合部分退、K4 COPY 已装不退、K5 赔付、K7 转副本、K8 赠品
- 本轮新增：
  - 结算明细带 `line_final`，退款后冲回
  - 退款时带 `approver_id`
  - billing 停在待审的退款，要等回调并反查确认后才生效
  - 自动续费：建 `MARKET_RENEW` 单（`auto_renew=true`）后调 auto-pay

## 3. 与契约不一致的地方

**与 MG.md §4 的形状对照：全部满足，以下几处有出入**
1. `runtime-snapshot` 的 `tools.<tool_id>` 比 MG 要的多一个 `license_id`，即 `{state, license_id, product_id}`。`readonly_since` 只在以下状态给出：READONLY / TRIAL_FROZEN / SUSPENDED / EXPIRED；组合子项继承父项状态。
2. `tool-license` 多一个 `market_tool` 字段，即 `{tool_id, allowed, state, license_id, product_id, market_tool}`。`market_tool=false` 表示不是市场工具，此时 `allowed=true`。
3. `menu-context` 收到 `company_role` 但不使用：成员能看到的入口由各页面自己判断。`platform_admin=1`，或者企业属于平台企业（`PLATFORM_COMPANY_ID` / `MARKET_PLATFORM_COMPANY_IDS`）时，返回 platform 菜单。所有 routeKey 都在 MG 的白名单或隐藏键里。
4. cache-bust 的调用方式：
   - 直连 `MARKET_GATEWAY_INTERNAL_URL`（默认 `http://127.0.0.1:8081`），路径 `/api/v1/internal/market/cache-bust`
   - 头 `X-Market-Internal-Token`（= `MARKET_INTERNAL_TOKEN`），不带任何反代头
   - 体 `{company_id}`，经 Outbox 重试
5. 内部口 `internal.token:gateway` 两种口令都认：`MARKET_INTERNAL_TOKEN` 和 `MARKET_GATEWAY_TOKEN`。

**与 MH.md §4 的形状对照：已按 billing 代码对齐**
1. **billing-callback**：`POST /api/v1/internal/market/billing-callback`。
   - 只认 `X-Market-Internal-Token` = `MARKET_BILLING_CALLBACK_TOKEN`，它要和 billing 的 `BILLING_MARKET_CALLBACK_TOKEN` 同值。
   - 回调体只当通知，处理方式：
     - 订单类回调：按 `market_order_no` 反查 billing 订单。`paid_cents + paid_typed_cents` 必须够付；企业、`ref_id`、金额三项都要对上。
     - 转账回调：billing 订单是 PENDING 且 `transfer_reviewing` 为真时，进入「转账审核」。
     - 退款类回调（带 `refund_no`，或 status 是 REFUNDED / REFUND_REJECTED）：反查 `GET .../refunds`，按 `refund_no` 或 `idempotency_key`（= market 的 `refund_key`）对上本地记录，以 billing 的状态为准。
   - 不是 market 发起的退款，只记日志，返回 IGNORED。
   - 重复的 `event_key` 靠各处的 CAS 去重。
2. **edition-gifts**：`POST /api/v1/internal/market/edition-gifts`，认 `MARKET_INTERNAL_TOKEN`（= billing 的 `BILLING_MARKET_INTERNAL_TOKEN`）。
   - 收 billing 的 EDITION_GIFT 投递体，`items` 每项为 `{product_code|product_id, sku_id?, qty}`。
   - 幂等粒度比 billing 的 `edition:<单号>` 更细：每个赠品一张授权，`source_ref = gift:<billing 单号>:<商品 id>`。
   - 到期规则：订阅类 SKU 用投递体里的 `expires_at`；买断 / 免费类是永久 COPY。
   - 伙伴商品受 `edition_gift_partner` 开关控制，关闭时跳过，返回 `SKIPPED / FEATURE_DISABLED`。
3. **edition-gifts/deductions**：`GET ?company_id&order_no`，返回 `data.deduct_cents`，即已安装赠品的目录价合计，另附明细 `items`。另外加了一个口 `POST edition-gifts/revoke`，用来收回未安装的赠品，billing 目前不调用。
4. **退款**：`POST /internal/billing/market/orders/{billing 单号}/refunds`，体为：
   - 必带 `{idempotency_key: refund_key, lines:[{line_no, amount_cents>0}], reason, reason_kind: AFTERSALE|COMPENSATION|AUTO, operator_id}`
   - 售后单另带 `after_sale_no`
   - 带 `approver_id` 的情况：只有 K5 先行赔付，因为它在 market 里已两人审核（`operator_id` = 发起人，`approver_id` = 审批人），billing 收到后直接执行。
   - 不带 `approver_id` 的情况：售后退款（买家无理由退款、伙伴同意、超时视同同意、平台仲裁）和安装失败 48 小时自动退款，按 MH §3 第 2 条停在 billing 待审，由平台在 `/billing/admin/market-refunds` 审批，审批后回调 market 才生效。**这意味着售后的「自动退款」实际要等平台在 billing 点一次审批**；如果总控要求免审，需要 billing 给出 market 单人自动退款的通道，或由总控把这几类改成在 market 里双人审核。
5. **结算明细**：`POST settlement-items`。
   - 行交付（DELIVERED）时推一条，字段为：
     - `{idempotency_key=<市场单号>:<行>:<伙伴>:0:SALE, item_type: SALE, order_no=<市场单号>, line_no, partner_subject_id, membership_id, product_id}`
     - `{basis_cents, commission_bp, settle_due_at = 交付 + 售后期, bundle_id, discount_bearer, settle_mode, line_final: true}`
   - 软件行只有这一条，所以就是最后一条。服务行由 MS2 按里程碑推，最后一条要带 `line_final`。
   - 建单时每行带 `settle_basis_cents`：伙伴行 = 实付 + 平台承担；自营行 = 0。
   - `owner_partner_id` 的约定不同：market 内部用 0 表示自营，传给 billing 时换成 1（billing 的约定）。
6. **冲回**：退款成功后调 `settlement-items/reverse`，体为 `{order_no, line_no, refund_no, idempotency_key: rv:<refund_key>:<行>, basis_cents | ratio_bp:10000(该行已全退), reason}`。
   - 平台 / 安装器责任的退款不冲回伙伴（M1 §5.3）。
   - 交付前发生的伙伴责任退款：推明细时紧接着补一条冲回（键 `rv:pre:<单号>:<行>`），保证行终结后满足 billing 的恒等式「明细 + 冲回 = 行结算基数」。
7. **冻结 / 解冻**：`hold` / `release` 的体为 `{order_no, line_no, hold_ref: as:<售后单号>}`。售后单结束（DONE / CLOSED / CANCELLED）一律解冻。
8. **自动续费**：
   - 开关由 market 判断：`MARKET_AUTO_RENEW_ENABLED`，加上企业在授权上设的 `auto_renew`。
   - 时点：到期前 3 天，由 `license:sweep` 每 5 分钟检查。
   - 动作：建 `MARKET_RENEW` 单，带 `auto_renew: true`，然后调 `POST .../auto-pay`。返回 402 时只记日志，单子留给企业手动付。
9. **跳转路径**：market 订单详情的前端路由就是 `/app-market/orders?no=<市场单号>`（routeKey `app-market_orders`，参数 `no`），与 billing 的 `market_path` 一致，**不用改**。

**其他偏差**
- 市场总开关关闭时，`/market/admin/**` 仍可用（平台要能收尾）；企业端和伙伴端返回 403。
- 表名按模块前缀取：`mka_compensations`（赔付）、`lic_install_tokens`（安装令牌）。
- 新增 `/market/admin/dual-reviews`（列表、批准、驳回），作为双人审核的统一入口。
- 自营商品可以走状态机里任意合法迁移，不需要过审核。
- 组合分摊的尾差落在最后一项。
- `NullSplitGateway` 放在 Core（撮合制还没启用）。
- 结算明细在行 DELIVERED 时推，`settle_due_at` = 交付 + 售后期，不是在 COMPLETED 时推。
- 通知按角色投递（超管 / 财务 / 伙伴角色），不按具体人。
- 「从系统一键打包」和安全更新留给 MB。召回 = 版本置为 YANKED，再走双人审核。
- 商品 LOCKED（伙伴暂停 / 退出）期间不能续费；K7 说「续到义务截止」可以续，这里没有实现。
- 漏斗没有计算 ACTIVE7（7 日活跃）这一级。
- MANAGED 无理由退款没有检查「业务数据 ≤ 20 行」这个条件，需要 MI 提供数据量口。
- 兜底查单（`poll`）随 `market:trade-sweep` 每分钟跑，不是每 5 分钟。

## 4. 需要别的包配合（含 W 包）

**MH（billing）**
- 没有 `GET /internal/billing/market/finance-check?company_id&user_id`（返回 `{finance: bool}`）。market 目前按 false 处理，所以只有超管能确认订单、付款。请补上，或告诉 MA 从哪里判断财务角色。
- 售后单人退款要等 billing 审批，见第 3 节 MH 第 4 条，请总控定。
- `reverse` 不支持 K5「待结算款 → 保证金 → 应付平台款 → 违约账单」的追偿顺序。现在先行赔付只冲伙伴的待结算明细；没有明细时（交付前）只在推明细时补冲。保证金和应付追偿需要 billing 另给口。
- 伙伴主体 id 为 1 时，billing 会当作自营。请确认 partner 的主体 id 从 2 起，或者 billing 改用 0 表示自营。

**MD（部署）**
- cron 加 `* * * * * php artisan schedule:run`，在 market-service 目录下跑。
- env 键对应关系（只列键名）：
  - market `MARKET_BILLING_CALLBACK_TOKEN` = billing `BILLING_MARKET_CALLBACK_TOKEN`
  - market `MARKET_INTERNAL_TOKEN` = billing `BILLING_MARKET_INTERNAL_TOKEN` = 网关 / ai 的 `MARKET_INTERNAL_TOKEN`
  - `BILLING_MARKET_CALLER_TOKEN`：两边同值
  - billing `BILLING_MARKET_CALLBACK_URL` = `http://127.0.0.1:9226/api/v1/internal/market/billing-callback`
  - 其余键见 `.env.example`
- 部署时执行 `composer install --no-dev`、`migrate --force`、`db:seed --force`。

**MB（partner，第 2 波）**
- `GET /internal/partner/market/seller-context`：market 读 `data.subject_id`、`team_roles`。
- 共建作品同意：`/market/works/{id}`、`/consents`。
- 在 `PromoEngine` 里接 `flashPrice`。
- 用 `bindIf` 覆盖 `PricingResolver`、`ListingGate`、`SellerWhitelist`、`PromotedListings`。
- 接收 market 发出的 `PARTNER_EVENT`（`market.*`）和 `PARTNER_OBLIGATION` register / resolve。

**MI（installer）**
- `license_enforce` 动作：suspend / readonly / restore / convert_copy。
- `uninstall_mode=export_keep_30d`。
- 预检 `mode=field_match`。
- 任务列表，以及安装事件 payload 字段：`task_id`、`license_id`、`installation_id`、`data.system_ids`。
- 提供 MANAGED 数据量口（见第 3 节）。

**MG（网关）**
- `cache-bust` 口按 MG.md 已提供；market 只发 `{company_id}`。

**MS2 / MF**
- 服务里程碑结算明细由 MS2 推，最后一条带 `line_final`。
- MF 的订单详情页用 `/app-market/orders?no=`。

## 5. 已知问题

- billing 停在待审的退款，market 侧的售后单停在 REFUND_REVIEW，直到 billing 回调为止；兜底任务每 5 分钟会重新提交仍是 PENDING 且还没提交成功的退款。
- 如果把 COPY 赠品收回再重发，会被 `source_ref` 去重挡住；这是有意的设计，需要时请人工处理。
- `ConcurrencyTest` 只在 MySQL + pcntl 环境下运行；跑完会清空测试库里除 `migrations` 外的全部表。
- 没有接通真实的 billing、partner、installer、网关做回环，全部用 `Http::fake` 按对方代码里的形状来测。回环由 MD 在 E2E 里做。
- 退款反查依赖 billing 的 `GET .../refunds` 带 `idempotency_key` 字段；billing 现有代码已经带上。

## 6. 追加（总控 2026-12-07，对应 MH.md §6.3）

**改了什么**（只动 MA 自己的文件，没碰第 2 波模块目录）
- `app/Modules/Trade/Services/Settlement.php`
  - 新增 `isPartnerLine($l)`：行上有 `owner_type` 就看它，否则看 `owner_partner_id > 0`。market 内部一直用 0 表示自营，伙伴主体 id = 1 是合法伙伴。
  - 推明细、冲回、售后义务都改用 `isPartnerLine` 判断。
  - 新增 `recoverCompensation()`。交付前补冲回时排除 COMPENSATION 来源的退款。
- `app/Modules/Trade/Services/Orders.php`（billingBody）
  - 自营行传 `owner_type: PLATFORM`，`owner_partner_id` 为 null，不再把 0 换成 1。
  - 伙伴行传 `owner_type: PARTNER` 和 `owner_partner_id`（可以是 1）。
  - 每行都传 `seller_type: PLATFORM` 和 `invoice_issuer_type: PLATFORM`，不再传 `seller_partner_id` / `invoice_issuer_id`。
- `app/Http/Middleware/MarketContext.php` 和 `app/Modules/Core/Services/BillingClient.php`
  - finance-check 带 `role`，值取自 `X-Company-Role`。缓存键里加了 role。
  - 超管在本地直接判为 true；只有 admin 才去问 billing。
- `app/Modules/Trade/Listeners/TradeListeners.php`、`app/Modules/Core/CoreServiceProvider.php`
  - K5 先行赔付的退款成功后，只发 `compensation_recover`：
    - 接口 `POST settlement-items/compensation-recover`
    - 体 `{idempotency_key: cp:<赔付单号>:<行>, amount_cents, compensation_no, order_no, line_no, reason}`
    - 与明细是否已推无关
  - 同一笔赔付不再调普通 reverse。普通退款照旧调 reverse。

**测试**
- 新增和改动的用例：
  - 伙伴主体 id = 1：明细和建单行都带 PARTNER / 1。
  - 自营行带 PLATFORM，`owner_partner_id` 为 null。
  - finance-check 带 `role=admin`。
  - K5 只出现一条 compensation_recover。交付后先做一次普通退款，产生一条 reverse；之后的赔付不再增加 reverse。
- 结果：
  - sqlite：52 个用例全过（407 条断言，3 个仅 MySQL 的跳过）。
  - MySQL 临时库：52 个用例全过（412 条断言）。
- 临时目录和临时库已删除。

**仍是已知问题**
- 第 3 节「需要 MH」里的 finance-check、K5 追偿、主体 id = 1 这三条已由 MH §6 解决。
- 售后退款仍停在 billing 待审，这是总控的决定。

## 7. 追加（总控 2026-12-07，对应 MI.md §4「MA」）

**改了什么**
- **签名后换 sha**：`Catalog/CatalogServiceProvider` 监听 `installer.sign.done`。
  - 用 `data.unsigned_sha256` 找到对应版本，把 `package_sha256` 换成 `data.package_sha256`（签名包的 sha），同时记 `signed_at`。
  - 两个值都必须是 64 位十六进制，否则不处理；重复事件不会重复改。
- **InstallerClient 新增方法**：
  - `installations(company_id, license_id?)`、`installation(id, company_id)`
  - `dataVolume(id, company_id, limit)`
  - `exportDownload(task_id, company_id)`：收二进制，过期返回 410 `EXPORT_EXPIRED`，不存在返回 404
  - `residualRetry(id)` / `residualDismiss(id)`
- **对应接入点**：
  - 企业端 `GET /market/tasks/{taskId}/export`：只有超管能用，任务必须属于本企业，响应原样返回 zip，并带 `no-store`。
  - 平台 `POST /market/admin/installer/residuals/{id}/retry|dismiss`：会记审计；另有 `GET /market/admin/installer/installations?company_id&license_id`。
  - 托管无理由退款：对每个在用的安装实例查 `data-volume`（`limit=21`），超过 20 行就拒绝。查不到时按拒绝处理（fail-closed），可以改走质量售后。原第 3 节「≤20 行未检查」这条已经解决。
- **部门绑定**：新增 `Installations::bindings()`。
  - `"dept:<key>": [部门 id…]` 原样传给 installer，`install`、`bundle_install`、`repair` / `bindings` 三条路径都传。
  - id 会去重，只保留正整数；格式不对返回 422。
  - 角色键原样传。
- 组合子项状态为 `rollback_incomplete` 时，订单行也记为安装失败；子项没有 `installation_id` 时只更新订单行，原本就能处理。

**测试**
- 新文件 `tests/Modules/License/InstallerOpsTest.php`，覆盖 sign.done、部门透传、导出（本企业 / 跨企业 / 管理员 / 410）、残留、实例查询。
- `AfterSaleTest` 新增「数据量 21 行拒绝、20 行放行」。

## 8. 追加（总控 2026-12-07，对应 MS2.md §1.4、§4）

**复核 MS2 改 MA 的 3 处：保留，其中 1 处加了保护**
- `License/Services/Renewals.php` 第 36–41 行：LOCKED 商品续费时问 `LockedRenewal::allow`，价格按 `cap_until` 和 `fixed_amount_cents` 折算。Checkout 认 `fixed_amount_cents`，没有问题。原第 3 节「LOCKED 不能续费」这条偏差已经消除。
- `License/Fulfillers/EntitleFulfiller.php` 第 41–43 行：新到期取 `min(到期 + 月数, cap_until)`。
  - **MA 加了一行**：结果不能早于现有到期日。
  - 原因：同一义务期内先后付了两张续费单时，第二张不应把授权往回缩。
- `Trade/Http/Controllers/InternalController.php` 第 16–18 行：`market_order_no` 以 MP 开头的回调转给 Promotions。
  - market 自己的订单号前缀是 MO，不会冲突。
  - 有 `class_exists` 兜底。

**settle_mode 改为按商品 `sale_mode` 写**（`Trade/Services/Orders.php`）
- 同时满足以下三条才写撮合：
  - 商品 `sale_mode = MARKETPLACE`
  - 是伙伴商品
  - `MARKET_MARKETPLACE_ENABLED` 开着
- 撮合行的取值：
  - `settle_mode = MARKETPLACE`
  - `seller_partner_id` 和 `invoice_issuer_id` = 伙伴主体
  - `payee_id = PARTNER:<主体>`
  - 建单时传给 billing：`seller_type` / `invoice_issuer_type` = PARTNER，并带两个 id
- 其他情况一律 RESALE，取值与原来相同。
- 注意：billing 的撮合开关关闭时会拒绝撮合行，两边开关要一起打开。
- 新增测试 `FulfilmentTest::test_settle_mode_follows_product_sale_mode`：开关关时 RESALE；开关开时 MARKETPLACE，且 billing 收到 PARTNER；自营商品始终 RESALE。

**验证（含 MB / MS2 已落地的模块）**
- sqlite：80 个用例全过（759 条断言，3 个仅 MySQL 的跳过）。
- MySQL 临时库：80 个用例全过（764 条断言）。
- `/tmp/jdy2-mkt-MA` 和 `jdy2_tmp_mkt_ma` 已删除。
