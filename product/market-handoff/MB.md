# MB 包交接单：上架审核编排 + 定价规则引擎 + 搜索推荐 + partner MarketListing

日期 2026-12-07。只改了 MB 白名单里的文件，没有执行任何改变 git 状态的命令。

## 1. 做了什么（文件清单）

共 71 个文件：market-service 57 个，partner-service 新增 11 个、改动 3 个。

### market-service · Listing（`mkl_`，迁移 `200001`）

- **`Listing/Services/SellerGate.php`**：实现 `ListingGate`，4 道闸门。不通过时返回 403 `LISTING_FORBIDDEN {reason}`。
  - 检查顺序：白名单 → 能力 → 限制标记 → ACTIVE 或 GRACE（GRACE 只能做 maintain / edit）。
  - 提审和上架要求认证档以上（K13），且保证金无缺口。
- **`Whitelist.php`**：实现 `SellerWhitelist`（`add` / `remove` / `contains`）。`add` 幂等，MS2 自助入驻会调用它。
- **`Quota.php`**：上架配额。调用 partner 的 `listing-quota`，幂等键 `mkl:<pid>:<n>`。超出时返回 402。
- **`VersionDiff.php`**：判定资料变更 / 小版本 / 大版本。
  - 判「包没变」用 `content_hash`，不用 sha，因为签名会改变 sha。
  - 连续小版本累计差异 ≥ 30% 时强制全审。
- **`Listings.php`**：建商品、改资料、改 SKU（先过定价校验，划线价不收前端值）、组合子项、打包、提审、上架、下架。
  - 打包的 payload 按 MI.md §4 MB 组装：`system_id`、`kind`、`package{id=商品编码}`、`source_kind`、`extra_needles` 等。
  - 委托作品的源企业取 partner works 详情里的 `sandbox_company_id`。
  - `build.done` 不带清单，清单从 `packages/{sha}/inventory` 取。
  - BLOCKED 的构建不能提审。
  - JOINT / SOLUTION 组合提审前调用 `JointAgreements::readyForReview`。
- **`ReviewPipeline.php`**：审核流程为 verify → smoke → drill（版本 ≥ 2）→ G8 → 人审 → sign。
  - 成败一律按 `data.passed` 判断；sign 例外，成功时带 `package_sha256`，失败时带 `passed=false`。
  - 签名后，版本上的 sha 换成签名包的 sha，未签名包的 sha 留在 `mkl_builds`。
  - 审核类任务的 `company_id=0`。
  - 托管商品签名时带 `encrypt`。
  - G2 / G4 失败时，驳回原因码分别是 `DATA_RESIDUE` / `SCRIPT`。
  - G8 达到 0.85 打 `SIMILAR` 标记，达到 0.95 打 `DUPLICATE_SUSPECTED` 标记，只标记、不自动驳回。
  - 平台自营商品的提审人不能自己审（409 `DUAL_REVIEW_REQUIRED`）。
  - 人审通过前，再按包哈希核一次客户同意。
- **`ListingEvents.php`**：发评分事件，包括 listed / delisted / force_delisted / version.released。商品归档时释放配额。
- **`ListingSweep.php`、`Console/ListingSweepCommand.php`**：`market:listing-sweep`，每 5 分钟一次。负责定时上下架、下架满 30 天释放配额、满 180 天归档。
- **`PartnerWorks.php`**、**`Support/Fingerprint.php`**（kit MinHash 的移植）。
- **控制器**：
  - `PartnerListingController`：伙伴「作品与上架」。
  - `AdminListingController`：审核台、白名单、类目准入、自营打包提审、强制安全更新（双人）、抄袭和差价处置记录、伙伴监管。
- `ListingServiceProvider.php`、`Schedule.php`、`routes/modules/listing.php`、`database/seeders/ListingSeeder.php`（空类）。

### market-service · Pricing（`mkp_`，迁移 `210001`）

- **`Support/FieldRegistry.php`**：字段注册表，约 41 个字段，合并方式有 O / S / G / I 四种。
- **`Services/PolicyResolver.php`**：L0–L6 + LC 分层合成。
  - 同字段取特异度 → 优先级 → id 最大者。
  - 锁只能出现在 L0–L2，L6 可以破锁。
  - 佣金计算：基础 → 等级阶梯 → 评分浮动 → 活动 → 夹在上下限之间。
- **`Services/RuleStore.php`**：规则的版本、草稿、校验，以及同层平局返回 409 `RULE_CONFLICT`。
  - 发布走 `DualReview` `PRICE_RULE_PUBLISH`，带影响面。
  - 另有回滚草稿、差异、定时生效。
- **`Services/PricingEngine.php`**：实现 `PricingResolver` 并 bind 覆盖 MA。
  - `quote` 对伙伴行按策略重算 `commission_bp` 和到手价，并写价格快照。
  - `validate` / `check` 按 M2 §4.4 的形状。
  - 伙伴维度来自 partner 的 `pricing-context`，取不到时 fail-closed。
- **`PricingSweep` + `market:pricing-sweep`**（每 10 分钟）：规则生效后，不合规的商品先标 `NEEDS_ADJUST`，过宽限期转 PAUSED，改好后恢复。
- 控制器：`PartnerPricingController`（定价助手）、`AdminPriceRuleController`。
- `PricingServiceProvider.php`、`Schedule.php`、`routes/modules/pricing.php`、`database/seeders/PricingSeeder.php`。
  - 种子包括：L0 全局、L2 按类型、L4 软件和服务的等级阶梯、`LC-INVITE-LAUNCH`（首发 6 个月佣金 −10%）。

### market-service · Discovery（`mks_`，迁移 `220001`）

- **`Services/SearchIndex.php`**：`mks_search_docs` + `mks_search_terms` 字段词表（来源：表单 / 字段 / 选项 / 流程节点 / 打印模板 / 页面 / AI 工具）。
  - 只索引 ON_SALE 商品。
  - 在 MySQL 上建 `FULLTEXT … WITH PARSER ngram`。
- **`Services/Search.php`**：同义词展开，召回 = 字段词（精确或前缀）∪ 全文（MySQL 用 MATCH，sqlite 退回 LIKE）。
  - 打分 = 文本相关度 + 离线 base_score + 企业匹配。
  - 筛选：类型、类目、价格、免费、定价模式、行业、评分、「我能直接装」。
  - K14 开关关闭时不出现独立的服务商品。
  - 推广调用 `PromotedListings::boosts`，场景 search / category / home / detail_related。每页最多 3 个、加权封顶 15%，并标 `promoted`。
  - 零结果和低结果计入 `mks_query_stats`，同时返回三条出路。
- **`Services/Ranker.php`**：`market:rank`，每天 02:30 离线打分，按 M3 §7 公式。评价变化后即时刷新星级。
- **`Services/Reviews.php`**：评价。
  - 资格：非试用授权，且安装 ≥ 7 天；服务要验收后；主人企业不能评自己的商品。
  - 每个企业、每个大版本只能评一条。
  - 机审命中转 PENDING。
  - 主人只能回复一次。
  - 举报成立 → 隐藏评价并留痕。
  - 计分的评价发 `market.rating.submitted`。
- **`Services/Questions.php`**：问答（开关 `qa`）。主人 48 小时未答发 `market.qa.response_timeout`，每题只发一次。
- **`Services/NotifyMe.php`**：到货通知，支持关键词和商品两种，幂等。商品上架时匹配并发站内信。
- **`Services/Curation.php`**：坑位（定向、排期；推广坑位要开 `paid_promotion` 开关）和专题（DRAFT → ONLINE ⇄ OFFLINE）。
- **`Services/Storefront.php`**：首页和规则推荐，场景有 home / missing / similar / co_bought / new_company。
- 其余：`DiscoverySettings.php`（排序权重）、`DiscoveryEvents.php`（增量索引）、`Support/Text.php`（归一化、机审）。
- 命令：`market:reindex`（03:00）、`market:discovery-sweep`（每 30 分钟）。
- 控制器：`DiscoveryController`、`PartnerDiscoveryController`、`AdminDiscoveryController`。
- `DiscoveryServiceProvider.php`、`Schedule.php`、`routes/modules/discovery.php`、`database/seeders/DiscoverySeeder.php`（同义词 12 组、默认权重）。

**测试**
- `tests/Modules/Listing/{MbFakes.php, ListingTest.php}`：MbFakes 是共用的 partner / installer 假服务，形状照 MI.md §4。
- `tests/Modules/Pricing/PricingTest.php`
- `tests/Modules/Discovery/DiscoveryTest.php`

### partner-service

**新增**
- `app/Modules/MarketListing/**`：config、Provider、Listener、`MarketInternalController`、`SellerContexts`（P1 seller-context / P2 pricing-context / P3 配额 / 类目白名单）、`MarketWorks`（P4 作品与客户同意）、`MarketStateSync`（P5 主体市场状态 → market）。
- `routes/modules/market_listing.php`
- 迁移 `2026_12_10_700001_create_market_listing_tables.php`
- `database/seeders/MarketListingSeeder.php`
- `tests/Modules/MarketListing/MarketListingTest.php`

**改动**
- `database/seeders/DatabaseSeeder.php`：只改了 ORDER 一行（`…'MarketListing', 'MarketFulfil'`）。
- `app/Modules/Score/Support/Defaults.php`：只加了 13 个 `MARKET_*` 行。
- `app/Modules/Score/Listeners/EventIngest.php`：只改 `market.*` 的 case，让 M2 §6.2 的 16 个事件都能识别。保留了原有的 `order.completed`。

## 2. 怎么验证的

所有测试都在服务器上跑：目录 `/tmp/jdy2-mkt-MB/`，vendor 用 `cp -a` 复制后再 `composer install`。跑完已删除目录和临时库。

1. **语法检查**：所有 MB 文件跑 `php -l`，全部通过。
2. **market-service（sqlite）**：MB 的 18 个用例、210 个断言通过；全量 98 个用例通过（3 个只在 MySQL 下跑的跳过）。MA 的用例在 MB 的 bind 覆盖下照样全过。
3. **market-service（MySQL 8.0.46 临时库 `jdy2_tmp_mkt_mb`）**：全量 98 个用例、974 个断言全过，含 ConcurrencyTest 和 Discovery 走 ngram MATCH 的路径。
   - 另外手工验证了全文索引：`SHOW INDEX` 能看到 `ft_mks_docs`（FULLTEXT，4 列）；`ngram_token_size=2`。
   - 「整改通知书」「隐患等级」命中正确的文档，「宠物」返回 0 条。
4. **partner-service 全量**：318 个用例、3289 个断言全过（10 个跳过）。
5. **测试覆盖的场景**：
   - 403：非伙伴 404；engineer 只读；不在白名单；没有上架能力；非平台管理员；成员不能评价；没买过不能回答。
   - 非法状态流转 409：审核单、专题、评价审核、规则只能改草稿。
   - 幂等：重复回投 `build.done`；重复订阅；「有用」；问答超时只发一次。
   - 双人：自营商品自审、规则发布。
   - 跨企业隔离：别家伙伴改不了、回复不了。
   - 开关关闭时写操作 403：`partner_listing`、`qa`、`paid_promotion`。
   - 价格只信服务端：超出范围返回 422；划线价忽略前端值；validate 的伙伴身份按可信头覆盖。

## 3. 与契约不一致的地方及理由

1. **锁的层级**：`LOCK_LAYERS` 含 L2。AI 小工具的「按次计费不收」锁在类型层。
2. **新增字段**：加了 LC 专用字段 `campaign_commission_delta_bp`，用来表达首发让利。
3. **未生效的口径**：
   - `commission_fixed_cents` 已算出，但结算时 MA 不用。
   - 报价里组合价的上限仍按 config 的 40%。
   - 累计 GMV 阶梯未实现，只做了等级阶梯。
4. **配额释放时机**：下架满 30 天释放（M2 §1.1），不是等到归档（M2 §2.5）。两处原文冲突，按对伙伴更宽松、更早释放的一处执行。
5. **G8 只标记不自动驳回**：按总控的定法。抄袭和恶意差价的裁定只记录案件、发事件；真正下架走 MA 的双人强制下架。
6. **搜索词统计表合一**：M3 拆成 `search_misses`，这里合成一张 `mks_query_stats`，同时用于热词、零结果和需求热词。
7. **「我能直接装」一期口径**：只按依赖商品是否都已拥有来判断。套餐名额 / 表单数的预检在详情页由 MA precheck 逐个做。
8. **推广只在页内重排**：加权封顶 15%、每页最多 3 个，不会把商品推到别的页去。原因是要保证「推广不能挤出自然结果」。
9. **评价权限**：要企业管理员，因为评价代表企业，每企业只有一条。「有用」所有成员都能点。另外，「包内业务数据 ≥ 20 条」这条评价资格没接，缺少 installer 的数据量口。
10. **收藏**：契约没有分配路由，没做。到货通知（含按商品）放在 `notify-me` 下。
11. **评分事件的口径**：
    - EventIngest 同时认 `market.refund_rate` 和 `.daily`。
    - `ARREARS` 与罚金账单共用同一个标记。
12. **G6 冒烟**：MI 的 G6 目前只做部分检查（MI §3⑤），所以试装通过后一律给审核单打 `G6_PARTIAL` 标记，提醒人审。MI 补齐后，把 `market.review_g6_complete` 配成 true 即可去掉。这个键归 MA 的 `config/market.php`，目前没加，默认 false。
13. **内部口令测试的状态码**：partner 的内部口令中间件对缺口令回 403 PARTNER_FORBIDDEN，测试按 403 断言，而不是 401。

## 4. 需要别的包配合（含 W 包）

- **MI**
  - `build.done` 最好直接带 `inventory`，现在要多调一次 `packages/{sha}/inventory`。
  - G6 补齐后通知 MB / MA 去掉 `G6_PARTIAL`。
  - `package_sign` 对同一个未签名包保持幂等（MB 重试签名会换幂等键）。
- **MA**
  - 在 `config/market.php` 加 `review_g6_complete => env('MARKET_REVIEW_G6_COMPLETE', false)`（可选）。
  - 详情页的星级和评价来自 `GET /market/reviews?product_id=`，「同类」「常一起买」来自 `/market/recommend?scene=similar|co_bought`。
  - 「我能直接装」的完整预检仍走 MA precheck。
- **MS2**：已按 MS2.md §4 对接：`boosts`（各个场景）、`readyForReview`、`SellerWhitelist::add`，ORDER 已含 MarketFulfil。
- **MF1**
  - 页面：搜索（`hits` 高亮、`fallbacks`、`promoted` 标「推广」）、首页（`/market/home`）、评价与问答、到货通知。
  - 前端带 `industry`、`edition`、`company_age_days` 做定向和推荐，这些值只用于展示。
- **MF2**
  - 页面：审核台（显示 `flags` 中的 `G6_PARTIAL` / `SIMILAR` / `DUPLICATE_SUSPECTED`）、定价规则、坑位、专题、搜索运营（`/admin/search/*`）、评价与问答（`/admin/feedback/*`）。
  - 「进审核沙箱」按钮隐藏。
- **MD（部署）**
  - market 的 `migrate` + `db:seed`（Pricing / Listing / Discovery seeder）。
  - cron 已由 Schedule 覆盖：listing-sweep 5 分钟、pricing-sweep 10 分钟、rank 02:30、reindex 03:00、discovery-sweep 30 分钟。
  - MySQL 要保持 `ngram_token_size=2`（服务器当前就是 2）。
  - partner 端只需 `migrate` + `db:seed`。
- **partner 运维**：已部署的评分模型在 seed 时复制了 `Defaults::eventTypes`，需要手工补上 13 个新的 `MARKET_*` 事件类型；新部署的不用补。
- **W 包**：无。
- **users-service**：伙伴团队里还没有 `product_ops` 角色，目前由 `partner_admin` 承担。

## 5. 已知问题

1. **partner 状态同步的修复**：`MarketStateSync::state` 原来把只在「申请中 / 入驻中」的身份当成 paused，会误发 paused → restored。本轮已修，从没开通过的主体算 `none`，不发事件。总控提到的 partner 全量失败中，MarketListing 的两条就是这个问题加上 401 / 403 断言；Core / Score 在我的环境里全量跑是全过的，没有复现。
2. **企业匹配**：只用前端带的行业做匹配。M3 提到的「已有字段集 Jaccard」要 installer 每晚抽取字段集合，没有接。
3. **合作伙伴卡片的名称**：搜索里的伙伴名缓存 1 小时，来自 partner 的 `pricing-context`。伙伴改名后最长 1 小时才更新，每晚的 reindex 会兜底。
4. **全文与排序**：MySQL 全文只用 BOOLEAN MODE 短语查询，相关度要和 LIKE 的打分合并。候选上限 1000 条，在 PHP 里排序；达到 M3 §7 的门槛（> 5 万商品或 P95 > 300ms）时要换引擎。
5. **审核计时**：问答的 48 小时从提问时起算，人审中（PENDING）的那段时间也算在内。
6. **只用假服务测试**：没有和真实的 partner / installer 回环。审核链路的形状来自 MI.md §4，以及 installer 代码里的 `PackageExportHandler` / `MarketTasks`。
