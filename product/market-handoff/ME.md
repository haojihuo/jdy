# ME 交接单：应用市场端到端补齐、S3 / S4 / S6、网关优先级、W1 撤销口令、打包页成员映射、27 系统操作人

日期：2026-12-08。我没有执行任何改变 git 状态的命令。线上的 `/opt/jdy2` 和 `/etc` 没动，没重启服务，也没写线上库。只有 27 的 dry-run 对线上中心库做了一次只读 SELECT，用来查平台超管。
服务器上只用了 `/tmp/jdy2-mkt-ME/`、临时库 `jdy2_tmp_mkt_me_e2e_*` 和临时账号 `mee2e`，用完都已删除；MD 留下的 `/tmp/jdy2-mkt-MD/main` 也一并删了（见 §2.6）。
接手前 MD 的 E2E 分支已结束（5 例 / 247 断言），它对 installer 的改动（AccessMembersWriter、Operator、UndoScope、沙箱 operator_user_id）原样保留，靠端到端验证。

## 1. 做了什么（文件清单）

### 1.1 安全复核遗留（S3 / S4 / S6）和网关优先级
| 文件（所属包） | 改动 |
|---|---|
| `installer-service/app/Market/Support/DesignAccess.php`（MI，新） | S3：问 company-service `GET /api/v1/system-apps/designable`，带企业号、操作人、内部口令和服务名。<br>· 返回 403 = 没有设计权<br>· 其它失败或连不上 = 503 `UPSTREAM_UNAVAILABLE`（fail-closed）<br>· 返回体接受 list 和 `items` 两种形状 |
| `installer-service/app/Market/Services/InstallService.php`、`Precheck.php`（MI） | S3：`guardTarget` 增加两个参数：操作人、是否沙箱。<br>· 正式安装：装进已有系统前要核操作人对目标系统有设计权，没有就 403 `STAFF_FORBIDDEN`（item `target.design`）；操作人 0 一律拒<br>· 沙箱安装不核<br>· 预检把 user_id 和 sandbox 传进去 |
| `installer-service/app/Market/Tests/DesignAccessTest.php`（MI，新） | 覆盖：有权、别的系统、403、500 fail-closed、操作人 0、沙箱跳过、操作人为 null |
| `market-service/app/Http/Middleware/RequireInternalToken.php`（MA） | S4：新增调用方 `installer`，只认 `market.installer.token`（INSTALLER_MARKET_TOKEN） |
| `market-service/routes/modules/license.php`（MA） | S4：`installer-events` 和 `install-token/verify` 移进 `internal.token:installer` 组 |
| `market-service/tests/TestCase.php`、`tests/Modules/License/LicenseTest.php`（MA） | S4 新增 1 例：<br>· 用公共口令调这两个口 → 403，不落事件<br>· 用 installer 口令 → 200<br>· 快照口仍认公共口令 |
| `installer-service/app/Market/config/market.php`、`Support/MarketClient.php`（MI） | S4（MI 侧）：<br>· `market.token` 改读 `INSTALLER_MARKET_TOKEN`，verify 和 events 用它<br>· 新增 `gateway.token` 读 `MARKET_INTERNAL_TOKEN`，只给 platform-info 用 |
| `installer-service/app/Market/Tests/MarketTokenTest.php`（MI，新） | 用 Http::fake 断言 verify / events 带 installer 口令，platform-info 带公共口令 |
| `server/crontab-patches/market-files/configs/jdy2_market.php`、`market-tests/CrontabMarketTest.php`（MG） | S6：带反代头的请求一律回 404，反代头名单加了 `Forwarded`；测试循环补上 `X-Forwarded-Host` 和 `Forwarded` |
| `overlay/newcube/backend/app/Providers/MarketBridgeServiceProvider.php`（MG） | 新增 `placeSubscriptionGuard()`：把 `subscription.write.guard` 放进 middlewarePriority，位置 = `max(四个闸门里最靠前的位置, 最后一个认证中间件 + 1)`。<br>· 四个闸门：EnforceBillingFeatures、Jdy2DelegationGuard、Jdy2DelegationDesignLock、EnforceMarketLicense<br>· 结果：在认证之后、在这四个闸门之前<br>· 幂等；在 booted 里先于 placeEnforcer 调用 |
| `overlay/newcube/backend/tests/Feature/MarketGatewayTest.php`（MG） | 新增 `test_subscription_write_guard_priority`，核三样：优先级里的位置、探针路由 `gatherRouteMiddleware` 的实际顺序、幂等。去掉修复后这一例会失败 |

### 1.2 W1 撤销带内部口令
| 文件 | 改动 |
|---|---|
| `installer-service/app/Tenant/HttpProductionWriter.php`（W1，非 Market 代码，按总控授权最小改动） | `sendUndo` 在配置了内部口令时，同时带 `X-Internal-Service-Token`（`array_filter`，没配就不带） |
| `installer-service/tests/Feature/XB2Test.php` | 原断言是「撤销不带内部口令」，改为「配了就带、没配不带」；`assertSentCount` 改为 4。撤销口服务端仍然只认 `X-Installer-Undo-Token`，没改 |

### 1.3 伙伴打包页「成员→角色」映射（后端已支持，只改前端）
| 文件 | 改动 |
|---|---|
| `overlay/vueweb/src/views/partner-center/market-works/modules/build-wizard.vue`（MF2） | 每个角色加成员多选（`fetchOrgMembers`，iam 成员 id，可远程搜、可手填 id）。<br>· 支持加角色、删角色<br>· 手建的角色必须有名字和至少一个成员<br>· 打包报告里的 `UNMAPPED_MEMBER #id` 解析出来，提示「归到新角色并重新打包」 |
| `overlay/vueweb/src/service/api/market-partner.ts`（MF2） | `buildPartnerProduct` 按 `merge_to \|\| key` 合并角色，成员取整数并集，发 `{key, name, members}` |

### 1.4 部署脚本
| 文件 | 改动 |
|---|---|
| `server/27-market-installer.sh` | 第 3 段前确定平台企业号 PF_CID 和系统操作人 SYS_OP。<br>· **PF_CID**：`JDY2_MARKET_REVIEW_ORIGIN_COMPANY_ID`，没有用 `JDY2_PLATFORM_COMPANY_ID`，都没有用 1<br>· **SYS_OP**：优先用 `JDY2_MARKET_SYSTEM_OPERATOR_ID`；没配就去平台企业租户库 `iam_user` 查：在职、未删除、`permission_level='super_admin'` 的最小 id。不写死<br>· 查不到：dry-run 用 1 占位，真跑直接停<br>· 写入 installer .env：`MARKET_SYSTEM_OPERATOR_ID`、`MARKET_REVIEW_ORIGIN_COMPANY_ID` |
| `server/jdy2.conf.example` | 只在 `#JDY2_MARKET_SYSTEM_OPERATOR_ID=` 下加一行注释，说明会自动查（没加新键） |
| `server/apply-overlay.sh` | `market_selfcheck` 的 lint 范围补上 `Market*.php` 和 `*/app/Market/*.php` |

### 1.5 端到端发现并修掉的问题（MA）
| 文件 | 问题 → 修法 |
|---|---|
| `market-service/app/Modules/Trade/Services/Orders.php` | **退款记两遍（P1，资金）**：<br>· 触发条件：退款带 approver_id 时 billing 同步返回 REFUNDED，而 billing 的回调可能在这次请求返回前就到了 market<br>· 原因：回调先把 `mkt_refunds` 推到 SUCCESS 并记账；`submitRefund` 随后无条件把状态改回 SUBMITTED，于是 `applyRefund` 的 CAS 又赢一次<br>· 后果：行和订单的 `refunded_cents` 都加两遍。端到端实测：先行赔付 100 元记成 200 元<br>· 修法：只把 PENDING / FAILED 推进到 SUBMITTED；`billing_refund_no` 只在空时补写 |
| `market-service/app/Modules/AfterSale/Services/AfterSales.php`、`Orders.php` | **K3 退回的子项授权不收回（P1）**：<br>· 原因：组合部分退只退「组合实付 − 保留子项现价」，这个数小于被退子项的实付，于是行停在 PART_REFUNDED，`InstallFulfiller::onRefund` 只在 REFUNDED 时收授权<br>· 后果：买家只付保留子项的钱，却拿到两个应用<br>· 修法：K3 被退的子项退款行带 `returned`，`applyRefund` 视为整行退货（REFUNDED + 收授权）；保留行仍是 `revoke=false` |
| `market-service/app/Modules/Trade/Services/Settlement.php` | settlement_partners 一直没挂上伙伴企业号：推结算明细时补 `partner_company_id` = 商品的 `owner_company_id`（>0 才给） |
| `market-service/tests/Modules/AfterSale/AfterSaleTest.php`、`tests/Modules/Trade/BillingFake.php`、`tests/Modules/Trade/FulfilmentTest.php` | 新增 `test_refund_callback_before_response_counts_once`：假 billing 在返回前先回调。修复前 6000 ≠ 3000，修复后通过。<br>K3 例补断言：B 行 REFUNDED、B 授权 REFUNDED、A 和 C 仍 ACTIVE。<br>结算明细断言带 `partner_company_id` |

### 1.6 端到端（`market-service/tests/E2E/**`）
- `stack/{prep,up,down,reset}.sh`、`run.sh`、`stack/seed_tenants.php`：按工作目录区分 MD 和 ME。
  - 工作目录必须匹配 `^/tmp/jdy2-mkt-(MD|ME)/`。
  - 库前缀为 `jdy2_tmp_mkt_<md|me>_e2e`，临时账号为 `<md|me>e2e`。
  - GRANT 和 LIKE 里的下划线都转义了。
  - up.sh 的开关列表加了 `MARKET_PAID_PROMOTION_ENABLED`。
- `Concerns/ReleaseHelpers.php`（新）：`selfProduct`、`category`、`releaseSelf`、`partnerOnboard`、`partnerProduct`、`buyAndPay`、`installNew`。
  - SKU id 从库里取：伙伴建 SKU 的返回体是商品详情，不是 SKU。
- `SettlementChainTest.php`（新，链路③）、`TradeExtrasChainTest.php`（新，链路④）：各链路的结论见 §2.1。

## 2. 怎么验证的

### 2.1 端到端（服务器 `/tmp/jdy2-mkt-ME/e2e`）
**最终结果：reset 后全量 OK，10 例 / 618 断言。**
- 底座：上游 newcube 加全部 overlay，起真实的 market、billing、partner、installer、company、forms、workflow、print，用临时 MySQL 库和 Mongo。
- 被模拟的部分：
  - 支付走 billing 的余额付款，钱包用 tinker 入账，等于线下充值到账。
  - 通知收件、OSS 用 `stack/stub.php`。
  - KitAdaptersTest 的端口是内存替身。
  - 时间流逝靠改临时库里的到期 / 创建时间。
  - PartnerListing 试装失败靠停 workflow 注入故障。

| 链路 | 结论 |
|---|---|
| ① 自营：上架 → 购买 → 安装 → 到期 → 续费 → 升级 → 回滚（MD 写，ME 复跑） | 通过。422 阻断已由 MD 的 installer 改动解决；部门占位 + 向导绑定、MANAGED 数据量口（forms Mongo 真查）也在这条里 |
| ② 伙伴：入驻 → 打包 → 机审 → 试装失败 / 重提 → 人审 → 签名 → 上架 → 购买（MD） | 通过（伙伴主体 1 ≠ 自营） |
| ③ 结算与回调（ME） | 通过，覆盖以下各段：<br>· 伙伴商品交付后推结算明细，带 line_final<br>· billing 落 `partner_settlement_items`，`settlement_partners.partner_company_id = 301`<br>· 到期转 DUE → 出结算单入账；伙伴企业能看到明细，非伙伴 403<br>· 先行赔付双人（900 发起、901 批准）→ billing 带 approver 直接 REFUNDED → 回调 market（MH→MA）→ compensation-recover 生成欠款（企业号 301）<br>· 欠款升级 DEPOSIT_DUE → 反向结算单 → OVERDUE → `billing.partner_debt.overdue` → partner 打 ARREARS<br>· 双人确认收款 → CLEARED → `billing.partner_debt.cleared` → 撤 ARREARS<br>· B 单：质量售后 → 伙伴同意 → billing 待审 → 平台审批 → 回调 → `settlement-items/reverse`（未入单明细作废，冲回基数 50000）→ 对账无不平项 |
| ④-K3 组合部分失败（BUNDLE_PARTIAL） | 通过：组合价 400（A 300 + B 200）只退 B，退 100；billing 待审 → 审批 → 回调；A 授权保留、B 收回。**端到端发现授权不收回，已修（§1.5）** |
| ④ 软服一体（SOLUTION + 伙伴 SERVICE） | 通过：<br>· 伙伴应用 + 自己的服务（MILESTONE 40/60）组成软服一体组合<br>· 软件没交付前不建工单；组合整体安装后工单 PENDING_ACCEPT（solution=1）<br>· 伙伴接单、开工、提交，买家验收两次；跨企业 404<br>· billing 两条里程碑明细，合计 = 行结算基数，最后一条带 line_final（`settle_final_at` 有值）<br>· `settlement_partners` 企业号 301 |
| ④-K8 套餐赠品（edition-gifts） | 通过：<br>· billing 给 BASIC 配自营赠品 → 企业 23 买 BASIC → 外发箱投递 market → 发 GIFT 授权<br>· 公共口令伪造 403；重放不重发<br>· 装上赠品后退套餐：超额 409（`gift_deduct_cents=20000`），扣掉赠品价后可退 |
| ④-MS2 推广退款行 | 通过：<br>· 服务端算价（5000 × 2 天）→ billing MARKET_PROMO 单 → 伙伴付款 → 回调 → 待审<br>· 驳回双人（发起人自批 409）→ billing 退款 REFUNDED，`reviewed_by=901`，幂等键 `promo:<号>:reject`，lines = `[{line_no:1, amount_cents:10000}]`<br>· 回调全部投递，活动保持 REJECTED |
| MH→MA 回调、退款冲回 / line_final、billing.partner_debt.* | 见③ |
| 开关全关回归（MD） | 通过 |
| 恶意包样本（MD） | 通过，全部按预期原因被拒，干净对照包通过 |
| AiTool / QrCode / DemoData 回环（MD） | 通过（kit 层、端口内存替身，**模拟**） |

### 2.2 单元 / 全量回归（服务器 `/tmp/jdy2-mkt-ME/reg`，干净副本、不带 .env、sqlite）
- market：127 例 / 1362 断言 OK（跳过 14 例：MySQL 并发等）。
- installer 全量：39 例 OK（跳过 4 例）。`app/Market/Tests`：22 例 / 325 断言 OK。
- kit：30 例 / 190 断言 OK。
- billing：126 例 / 1827 断言 OK。
- partner（不带 .env）：377 例 / 4022 断言 OK（跳过 11 例）。
- 注意：在 E2E 目录里（带 E2E 的 .env）跑 market 全量会有 2 例开关相关失败，原因是 .env 把开关打开了，不是回归。

### 2.3 网关（`/tmp/jdy2-mkt-ME/newcube`：上游 + 全部 overlay + patch-upstream）
- 全量：300 例，18 个失败，都是基线。
  - Dashboard ×5、FormDesignerMaintain ×1、Forms ×5、MemberMenuGrant ×2、SystemApps ×4、SystemColumns ×1。
- MarketGatewayTest：27 例 / 254 断言 OK。
- crontab 市场测试：13 例 OK。

### 2.4 前端（`/tmp/jdy2-mkt-ME/fe`：vueweb 8991530 + 全部 overlay + `patch-upstream --vueweb` 新打 306 处，node_modules 软链接到线上）
- vue-tsc（需 `NODE_OPTIONS=--max-old-space-size=8192`，不加会 OOM）：src 下 170 条（全部 524 条），没超过 ≤170；其中市场相关文件 0 条，打包页的改动没有新增错误。错误集中在 form-designer、login、dashboard 等上游 / 别包的文件。
- `vite build --mode prod`：成功，退出码 0。

### 2.5 27 部署脚本
- `bash -n` 通过。
- `/tmp` 副本跑 `27 --dry-run`（`MKT_DRY_BASE=/tmp/jdy2-mkt-ME/dry`），rc=0，跑到 `JDY2_27_DRYRUN_DONE`。
  - 系统操作人自动查得平台企业 1 的超管，用户 id=1。
  - 计划向 installer .env 追加 `MARKET_SYSTEM_OPERATOR_ID` 和 `MARKET_REVIEW_ORIGIN_COMPANY_ID`。
  - 输出里没有口令。

### 2.6 清理
- 跑了 `down.sh /tmp/jdy2-mkt-ME/e2e`：停掉进程，删掉临时库，剩余 MySQL 库 0；删掉 Mongo 库和 `mee2e` 账号。
- 删了 `/tmp/jdy2-mkt-ME`（e2e、reg、fe、newcube、dry 副本）、`/tmp/jdy2-mkt-MD/main` 和空的 `/tmp/jdy2-mkt-MD`。
- 复查结果：
  - MySQL 里没有 `jdy2_tmp_mkt*` 库，也没有 `mee2e` / `mde2e` 账号。
  - Mongo 里没有 `jdy2_tmp_mkt*`。
  - 没有残留的 `php -S` 进程，只剩 jdy2-hs 的 8080，没动。
  - `/tmp/jdy2-mkt-MG` 不是 ME 的，没碰。

## 3. 与契约不一致的地方及理由
1. **XB2 的说法改了**：原先写「撤销请求不带 X-Internal-Service-Token」，现在配了内部口令就带上（总控 W1 决定）。撤销口服务端仍只认撤销口令，所以对 W1 是兼容的。
2. **S3 fail-closed**：company 的 designable 口不可用时，正式安装直接 503，不放行。沙箱安装（含审核试装）和不带操作人的内部调用不核设计权；操作人为 0 一律拒。
3. **K3 被退子项按整行退货处理**：行状态 REFUNDED 而 `refunded_cents < pay_cents`。报表里「已退金额」按 `refunded_cents` 算，不受影响；结算冲回仍按实际退款金额。
4. 端到端里有几处准备数据是直接改库或调 tinker，等于平台在后台操作：
   - 伙伴「软件服务商」开 `CAP_LIST_SERVICE`（种子里默认关，P6 MARKET2 由平台开）。
   - 伙伴保证金入账。
   - 推广位种子 `PromotionSeeder`：DatabaseSeeder 不跑它，部署时要单独跑。

## 4. 需要别的包配合
- **部署（总控）**：
  - market 和 installer 的 S4 必须一起上：market 换口后，installer 必须已有 `INSTALLER_MARKET_TOKEN`（27 已写）。
  - 网关 overlay、crontab 补丁（S6）要随 27 / apply-overlay 重新叠。
  - 上推广位前跑 `php artisan db:seed --class='Database\Seeders\PromotionSeeder' --force`。
- **MI / company**：S3 依赖 company `/api/v1/system-apps/designable`，它必须认 installer 的内部口令。端到端已验证。
- **partner**：`CAP_LIST_SERVICE` 默认关；要卖服务商品和软服一体，平台要先在伙伴后台开这项能力并配给角色类型。
- **MH（知悉）**：billing 会在退款接口返回前同步回调 market。market 侧已做成幂等，billing 不用改。

## 5. 已知问题
- market 缓存伙伴卖家上下文 60 秒（能力、保证金）：平台改完伙伴能力或伙伴缴完保证金后，最长 1 分钟才生效。
- K3 修复只覆盖新发起的组合部分退；修复前如果已有这类售后单，B 授权仍有效，需要平台人工撤销。（线上市场还没开，预计没有存量。）
- 端到端没有覆盖：K7（LOCKED 期间续到义务期末）、试装计费别名、W4 空 scope。这些都在 MS2 遗留里。
