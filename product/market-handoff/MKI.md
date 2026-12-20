# MKI 交接单：应用市场集成（第 2 波收尾）

日期：2026-12-08。契约 product/15 §10；总控联调清单 00-总控联调清单.md 已逐条处理（见第 5 节末）。
没有执行改变 git 状态的命令。服务器只用了 `/tmp/jdy2-mkt-MKI/` 与临时库 `jdy2_tmp_mkt_mki`（契约 §10.3 要求库名小写；已删）；没有改 /opt、/etc，没有重启服务，没有写线上库，没有跑 server/*.sh。
没碰：AI 生成集成（ai-service Llm/Context/Rules、page-service、views/ai-studio、PlanGate）、短信登录（网关 Jdy2Sms*/Jdy2Auth*、users-service、登录页、mobile-h5）。ai-service/bootstrap/providers.php、installer TaskController 保持工作区现状。

## 1. 做了什么（文件清单）

路径都相对项目根。分三条支线并行做接口对齐（A 企业端、B 伙伴端、C 平台端），其余由 MKI 本体做。

### 1.1 接口逐条对齐（以后端为准改前端，后端确实缺的补）

**A · 企业端（MF1 `service/api/market.ts` ↔ MA / MB / MS2 / MI）**

| 接口 | 差异 | 处理 |
|---|---|---|
| home | 后端没有 features、viewer.finance；字段叫 for_you/hot/new/free、partner_id/on_sale、count | 后端 `DiscoveryController::home` 补开关布尔与 `viewer{role,finance}`；前端映射成 recommend/sections/partners/product_count；坑位没 link 时按 topic_id 生成 |
| search / categories / recommend | 参数是 category_id/partner_id/size，sort 是 default/new；卡片是 product_id/min_price_cents/install_companies；推荐场景叫 co_bought/missing 且要 product_id | 前端参数映射 + `toCard()` + 场景映射 |
| topics/{x} | 后端按 code，前端传 id | 后端：纯数字按 id 查；前端取 products 当卡片 |
| reviews | 要 product_id、stars；dims 键 match/response；useful→helpful；append_content/helpful_count/badges；summary.average | 前端全部映射；can_review 改调 `reviews/eligibility` |
| qa | 要 product_id、content；回答标记 is_owner | 前端映射；can_answer 默认 true，后端判权限 |
| notify-me | kind 只有 PRODUCT/KEYWORD；通知链接 `/app-market/product/{id}` 前端无此路由 | 后端：shape 加 product_code、列表带卡片、链接改 `/app-market/detail?code=`；前端 PRODUCT↔PRODUCT_FAVORITE；PARTNER_FOLLOW 后端没有（列表空、创建报 NOT_SUPPORTED） |
| products/{code} | 缺出品方、评分、评价数、在用数 | 后端 `CatalogController::show` 从发现索引补 |
| field-match | MA 没把 field_map 转给 MI | 后端转发 |
| work-consents | MA 发 `package_sha256`，partner 收 `package_hash`（同意记录一直没绑上包哈希） | 后端改传 package_hash；前端映射 consent.decision→status |
| services | 按 wo_no 寻址；验收/驳回 = `services/{no}/accept|reject {milestone_no, reason}`；没有 confirm-scope，只有 skip-delegation | 前端改路径；「确认委托范围」改为提示到服务商→委托页确认，另给 skip-delegation |
| quotes | 按 request_no；必须 product_id；无标题/期望日期；接受 = `POST quotes/{no}/accept {quote_no}` | 前端映射（标题、期望日期并入需求正文；未挂商品拦下） |
| trials | 要 product_id；通知链接 `/app-market/trials` 前端无页；开关名 demo_trial | 前端映射；后端链接改商品详情 |
| tasks/{id} | MI 回 logs/next_seq、状态大写、终态有 COMPENSATED* | 前端映射，字典补终态 |
| 导出下载 | MA 早有 `GET tasks/{id}/export` 代理 MI `exports/{task_id}` | 前端新增 `downloadMarketTaskExport`，卸载完成时给下载 |
| my/installations | 缺 bindings/upgraded_at/rollback_until | MI `Installations::brief` 补三项（rollback_until = 未用且未过期的 pre_upgrade 快照）；MA `myInstallations` 按企业调一次 installer 合并（带 todo），installer 不可用时这几项为空 |
| option_overrides | kit 要 `{'form:x/code': [新标题按原顺序]}`，前端发 `{表单: {'code.原标题': 新标题}}` | MI `InstallService::normalizeOptionOverrides` 两种都收（组合安装同路径） |
| checkout/orders/purchase-requests/cart/after-sales/coupons/licenses/seats | 一致（seats 用平台用户 id，与 X-User-Id 同源） | 不改 |

**B · 伙伴端（MF2 `market-partner.ts` ↔ MB / MS2 / MA）**

| 接口 | 差异 | 处理 |
|---|---|---|
| partner/overview、products/options | 后端没有 | 后端新增（配额、团队角色、白名单、5 道闸门；类目按主营白名单过滤） |
| partner/products 列表 | 没来源与最近打包 | 后端补 source_type/source_ref、last_build_*、last_version、bundle_kind 过滤 |
| products/{id}/build | 前端不带版本；后端要 system_id | 向导第 0 步收版本/档/changelog；后端自有系统来源时取 source_ref；回包带 progress（MKI 修：build 回包也走 withGateItems） |
| builds/{id} | 无闸门明细、无进度 | 后端补 progress 与 G1–G4 明细（取 installer builds/{id}/report） |
| versions/submit/withdraw | 前端用版本级路径 | 改商品级 `submit {version_id}`；diff/estimate 读后端 shingle、diff_score |
| bundles | 不许 JOINT/SOLUTION；child_sku_id 必填 | 后端放开 JOINT（开关 joint_bundle，对方 allow_joint）与 SOLUTION；child_sku_id 可省 |
| joint-bundles | 前端用 id 与 invite | 用 agreement_no；consent→agree、reject→decline；列表补 title/product_status/parties |
| pricing validate/policy/needs-adjust/reference | 字段名不同 | 前端映射；后端新增 `GET pricing/change-quota` |
| partner/questions | 没有 | 后端 Discovery 新增方法（只加不改） |
| reviews | stars/append_content/unreplied；appeal | 前端映射；appeal→`reviews/{id}/report` |
| service-orders、quotes | wo_no / request_no；动作名不同 | 只改前端（decline→reject、新增「开始服务」、婉拒报价后端没有→提示不支持） |
| promotions | 要 slot_id/start_date/days；campaign_no | 前端映射，订单号取 billing_order_no |
| apply | 要联系人；无草稿/类目字段 | 前端补联系人、去掉草稿 |

**C · 平台端（MF2 `market-admin.ts` / `market-settlement.ts` ↔ MA / MB / MS2 / MH / MI）**

- MA 后端补：管理端订单 `from`/`to`（Y-m-d 含两端，错格式 422）；报表 ranking 每项带 `label`（商品标题 / 类目名 / 伙伴名，0 = 平台自营）；dual-reviews 加 `actions=`（精确）、`prefix=`（前缀，只收大写标识符）、`status=ALL`。
- 双人审核实际 action 共 9 个：LICENSE_GRANT、LICENSE_REVOKE、PRODUCT_FORCE_DELIST、PRODUCT_RECALL、COMPENSATION、LISTING_SECURITY_UPDATE、PRICE_RULE_PUBLISH、MARKETPLACE_SWITCH、MS2_PROMO_REJECT。MF2 假设的 CURATED*、BUNDLE*、RELEASE_*、PRICE_RULE_RETIRE、PRICE_EXCEPTION 都不存在。前端改为后端过滤：定价页 prefix PRICE；商品页 PRODUCT_* + LISTING_SECURITY_UPDATE；订单页双人队列不限类型（推广驳回退款、撮合切换没有别的入口）。
- MH 结算 / 退款 / 伙伴 billing：一致，market-settlement.ts 零改动。
- 其余（审核、定价规则、坑位、专题、推广、反馈、搜索、服务工单、联合组合、自助申请、白名单、询价、撮合、监管、安装任务、残留）逐条映射到后端实际路径与字段；后端没有的口页面显示「准备中」（清单见第 5 节）。

### 1.2 菜单与路由 meta

- 42 个 routeKey 四处逐个比对一致：网关 `InjectMarketMenus`（APP/PC/PLATFORM/HIDDEN）、market `Core/Services/MenuContext`、前端 `components/market/market-routes.ts`、`views/{app-market,partner-center/market-*,platform-manage/market-*|billing-settlements}` 目录。无需改动。

### 1.3 useSellerError / useMarketError 合并

- `overlay/vueweb/src/components/market/use-market-error.ts`：唯一实现。新增 scope（buyer / seller）文案、卖家侧弹窗（上架闸门、定价阻断，ElMessageBox）、MH 结算码、404 → NOT_READY、`isFeatureOff` / `featureName` / `toastDualPending`；`handleMarketError(e, fallback, {silent, scope})`。开关名、定价码、上架原因统一取 `market-seller/seller-dict.ts`。
- `overlay/vueweb/src/components/market-seller/use-seller-error.ts`：只剩别名（老页面 import 不变）。
- `overlay/vueweb/src/service/api/market-partner.ts`：`MarketApiError` 改为复用 market.ts 的类（之前两个同名类，instanceof 认不全）。

### 1.4 清单遗留

- `ai-service/app/Http/Controllers/ToolsController.php`：抽 `hideMarketLogic()`，show 与 **restore** 共用（restore 之前回包带 draft = 提示词）。测试 `ai-service/tests/Market/ToolsPromptHiddenTest.php` 加 2 例。
- billing（MS2 三项）核对：milestone_no 任意整数、99 号补齐项带 line_final 后立即冲回（冲回先命中最新的 99 号明细原地作废，恒等式成立）、推广退款 `lines[{line_no:1}] + approver_id` 直接 REFUNDED——**都已支持**。核对中发现一个真问题并修：`billing-service/app/Billing/Market/SettlementService.php` 明细被冲回原地调减后，outbox 重投同一明细返回 409 IDEMPOTENCY_CONFLICT（基数已不是原值）→ 会重试到 DEAD。改为：`reversal_no` 非空且现基数 < 来件基数时只比主体不比金额。测试 `billing-service/tests/Feature/MarketMkiIntegrationTest.php`（2 例）。
- MI：option_overrides 与任务事件字段见 1.1 A。
- MB 建议 build.done 带 inventory：`installer-service/app/Market/Tasks/PackageExportHandler.php` 事件加 `inventory` 与 `manifest`（形状同 `packages/{sha}/inventory`，不含 objects）；`market-service/app/Modules/Listing/Services/Listings.php::onBuildDone` 有就直接用、老事件才回调，清单不进 report。测试 `installer-service/app/Market/Tests/MkiAlignTest.php`、`market-service/tests/Modules/Listing/PartnerAlignTest.php` 各 1 例。
- partner 评分模型补事件类型：`partner-service/app/Modules/MarketListing/Console/MarketScoreEventTypes.php`，命令 `php artisan partner:market-score-event-types [--dry-run]`：对 ACTIVE/DRAFT/SCHEDULED 模型补 Defaults 里缺的 `MARKET_*` 行，不改已有行、不碰归档模型、重跑 inserted=0。测试 `partner-service/tests/Modules/MarketListing/MarketScoreEventTypesTest.php`。（注：现有 `ScoreSeeder` 末尾也会补缺类型，跑 `db:seed --class=ScoreSeeder` 亦可；专用命令只动 MARKET_*、可 dry-run，部署推荐用它。）

### 1.5 支线改动文件（A/B/C）

- A：`overlay/vueweb/src/{service/api/market.ts, typings/market.d.ts, components/market/market-dict.ts, views/app-market/{services,quotes,my-apps,detail}/index.vue}`；`market-service/app/Modules/{Discovery/Http/Controllers/DiscoveryController.php, Discovery/Services/NotifyMe.php, Catalog/Http/Controllers/CatalogController.php, License/Http/Controllers/LicenseController.php, Trial/Services/Trials.php}`；`installer-service/app/Market/Services/{Installations,InstallService}.php`；测试 `market-service/tests/Modules/License/MyInstallationsTest.php`（新）、`tests/Modules/{Discovery/DiscoveryTest,Catalog/CatalogTest}.php`（加断言）、`installer-service/app/Market/Tests/MkiAlignTest.php`（新）。
- B：`market-service/app/Modules/{Listing/Http/Controllers/PartnerListingController.php, Listing/Services/Listings.php, Pricing/Http/Controllers/PartnerPricingController.php, Discovery/Http/Controllers/PartnerDiscoveryController.php, Joint/Services/JointAgreements.php}`、`routes/modules/{listing,pricing,discovery}.php`；前端 `service/api/market-partner.ts`、`typings/market-partner.d.ts`、`components/market-seller/seller-dict.ts`、`views/partner-center/{market-works/index.vue, market-works/modules/{build-wizard,new-work-dialog}.vue, market-products/modules/bundle-panel.vue, market-sales/modules/service-orders.vue, market-quotes/index.vue, market-promotion/index.vue, market-apply/index.vue}`；测试 `market-service/tests/Modules/Listing/PartnerAlignTest.php`（新）。
- C：`market-service/app/Modules/{Trade/Http/Controllers/AdminOrderController.php, Reports/Services/Reports.php, Core/Http/Controllers/DualReviewController.php}`；测试 `tests/Modules/{Trade/AdminOrderFilterTest, Reports/RankingLabelTest, Core/DualReviewFilterTest}.php`（新）；前端 `service/api/market-admin.ts`、`typings/market-admin.d.ts`、`views/platform-manage/{market-orders/{index.vue,modules/dual-panel.vue,modules/service-panel.vue}, market-price-rules/modules/dual-queue.vue, market-products, market-reports, market-reviews/{index.vue,modules/review-detail.vue}, market-slots, market-feedback, market-marketplace, market-installs, market-applications, market-bundles}`。

## 2. 怎么验证的

服务器 `/tmp/jdy2-mkt-MKI/`：`src/` = 本地 market/installer/packages/billing/partner/ai/docgen/overlay 全量（rsync，去 `._*`）；各服务 vendor 从 /opt `cp -a` 后 `composer install --no-scripts`；installer 的 `vendor/jdy2/tenant-kit` 是 path 仓库的**拷贝**，/opt 那份是旧 kit，已删掉重装成本地 kit 再测（不这样做 installer 测的是旧 kit）；kit 用 installer 的 vendor（cp -a）。`newcube` / `vueweb` = `git archive` 干净上游（bc5cfeb / 8991530）+ 全部 overlay rsync + 补丁。

| 检查 | 结果 |
|---|---|
| market-service 全量（sqlite） | OK 109 tests / 1087 assertions，3 skipped（MySQL 并发用例） |
| market-service 全量（MySQL 临时库 jdy2_tmp_mkt_mki） | OK 109 / 1092（含并发用例） |
| installer 全量（W1 Unit+Feature） | OK 39，4 skipped（W1 原有） |
| installer app/Market/Tests（sqlite / MySQL） | OK 16 / 301 两种都过 |
| kit tests/Unit / tests/Market | OK 30 / 190；OK 46 / 316 |
| billing 全量 | OK 125 / 1818 |
| partner-service 全量 | OK 319 / 3304，10 skipped（见第 5 节「partner 全量失败」根因） |
| ai-service 全量 | OK 886 / 20812 |
| docgen 全量 | OK 73 / 1088 |
| 网关全量 | 280 tests，18 failures，与 MG 基线同为 18 条（Dashboard/Forms/SystemApps/SystemColumns/MemberMenuGrant/FormDesignerMaintain），没有 Market* 失败 |
| 补丁 `patch-upstream.mjs --newcube --vueweb` 连跑两次 | 第 1 次新打 433 处 rc=0；第 2 次新打 0、已打过 434 rc=0；`--check` rc=0；17（providers + api 路由 ×2）、59（datafactory/forms providers）、79（12 处）全部落地 |
| vue-tsc（`NODE_OPTIONS=--max-old-space-size=8192`） | 第一次 src 175：其中 5 条在市场文件（market-partner.ts 4、market.ts 1，TS2322/TS2352），已修；复跑结果见下 |
| vite build --mode prod | Build successful |

复跑（修完 5 条后）：vue-tsc src **168**（≤170），市场 / tenant-diff / 结算文件 0 条；其余是基线与短信登录在改的登录页（不在本包范围）。vite build --mode prod：Build successful，无 error during build。

临时库已 DROP；`/tmp/jdy2-mkt-MKI` 已删。

## 3. 与契约不一致的地方及理由

1. 改了几处别的包的文件（集成授权）：ai-service `ToolsController`（只动市场隐藏逻辑，不碰 W3 的付款方 / 委托逻辑）；billing `SettlementService` 幂等比对；installer `PackageExportHandler`；market Listing（MB）。
2. 临时库名用小写 `jdy2_tmp_mkt_mki`（契约 §10.3 规定小写）。
3. useSellerError 没有删，保留为别名文件：页面 30 多处 import 不用动，实现只有一份。
4. MenuContext 在 `MARKET_ENABLED=false` 时仍给平台企业下发平台页，但网关 `InjectMarketMenus` 在 enabled=false 时一律不下发（契约 §0.2「菜单不下发」）——以网关为准，未改；MA 交接单「运营先备货」的说法实际不生效，需要的话由总控定。

## 4. 需要别的包配合

- **MD（部署）**：部署时跑 `php artisan partner:market-score-event-types`（幂等）；installer 每次 composer install 后 `vendor/jdy2/tenant-kit` 是拷贝，更新 kit 后要 `composer reinstall jdy2/tenant-kit`（或删目录重装），否则线上 installer 用旧 kit；端到端时在浏览器把三端页面点一遍。
- **partner 核心（Core/Flow 负责人）**：测试依赖环境——用 `.env.example` 复制出的 `.env` 跑全量会挂 3 条（`PARTNER_FILES_ADMIN_ANY=false` 等覆盖了 config 默认值）。建议在 `phpunit.xml` 里 force 这些键。
- **MB**：没有「关注服务商」（PARTNER_FOLLOW）；问答不回 can_answer；审核认领 / 转复核 / 审核 diff、风险雷达、商品举报、无结果词处理、策展补贴写口、伙伴自设促销、草稿预览、构建列表、打包对象清单（build-scope）、策展参与列表都没有后端口（页面显示「准备中」）；sandbox 作品打包找不到 system_id（需要 work→system 映射或让伙伴选系统）；伙伴统计漏斗只有 installs_30d 是真的；supervision 用 groupBy+count，总数可能不准。
- **MS2**：询价关闭 / 标记、报价婉拒、推广强制下线、联合组合由平台直接审核、自助申请草稿——没有口；试装进入仍 entry_available=false。
- **MI / installer**：任务列表按 lane 过滤、列表带 product_id / version_id。
- **MA**：自动续费开关口、产品级预检透传 wizard（MF1 可选项，未做）。

## 5. 已知问题

- 页面仍未在浏览器里点过（服务器无市场服务实例）；字段差异已尽量在 service/api 层兜底。
- 首页 hot/new/free 分区标题前端写死；后端分页上限 100（价格规则页已压到 100）。
- 撮合开关状态后端不回，页面只在明确关闭时只读。
- outbox 若「明细」投递失败而「冲回」先成功，冲回会落到较早的里程碑明细上；随后 99 号明细补进来，金额与恒等式都对，只是冲回挂在哪条明细上不同（不影响伙伴应得）。

### 总控清单处理结果（本轮打勾的与不能打勾的原因）

见 00-总控联调清单.md：已打勾项均在本单第 1、2 节有对应；未打勾项多为部署（MD）、W 包、复核或后续小包事项，原因写在该行末尾。
