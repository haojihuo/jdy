# PT · 统一点数（开发服）交接单

> 2026-12-17。依据：`product/44-统一点数收费方案.md` 第 6 节一期 + 二期，五条建议全部采用。
> **只在开发服做，正式站没碰。** 没接真实支付渠道，买点数包走开发服现有的支付骨架（钱包余额 / 现有收银台）。
> 规矩：照 `product/36`（含 12-17 补充）；前端构建照 `product/studio-handoff/P-合并.md` §10.5。

---

## 0. 一页结论

| 建议 | 落成什么 |
|---|---|
| 1. 1 点标价 0.1 元，量大最低 0.07 元 | 4 档点数包：500 点 50 元（0.10）、2,000 点 180 元（0.09）、10,000 点 800 元（0.08）、50,000 点 3,500 元（0.07） |
| 2. 月送点月底清零；买的点 12 个月有效，套餐到期也不作废 | 点数是 billing 里一个新的按月计量项 `points`：月送 = 套餐每月上限（按月份记账，跨月自然清零）；买的点是 `pack_instances`（meter=points），12 个月有效，和套餐无关，先到期的先用 |
| 3. 几乎没成本的动作不扣点，只设看不见的防滥用上限 | 单据生成、页面发布、截图、数据工厂、站内消息、问卷、导入导出不扣点；上限改成防滥用上限（见 §2.4），客户看不到这些计量项 |
| 4. 点数用完只停扣点的功能 + 提醒；管理员可自己开自动续点 | 余额不够 → 402 `QUOTA_EXCEEDED`（meter=points），只拦要扣点的动作；剩 20% 和用完各提醒一次（站内提醒，每月去重）；超级管理员可开「自动续点」，不够时自动从钱包买一个点数包，买不成就提醒 |
| 5. 服务商代卖点数包，佣金统一 10%，按客户实付算 | 服务商可以给自己绑定的客户代买点数包（钱从服务商扣，点数到客户），佣金按实付金额记 `RESOURCE_PACK`（默认 10%）；客户自己买的点数包也按 10% |

开关：billing `BILLING_POINTS_MODE`、ai-service `AI_POINTS_MODE`，开发服**两个都已打开**。关掉任何一个就回到原来按各项额度计费（代码路径完整保留）。

---

## 1. RT4（XM-AI 点数修复包）怎么处理

**结论：不部署、不依赖 RT4，点数模式取代它在客户计费上的作用；RT4 留着当「点数模式关掉时」的老路径。**

- RT4 = `product/fix-handoff/XM-AI点数.md`：AI 算力点的并发预算、资源包识别、问数回答链接过滤、按预占结算。它的改动只在本地工作区，**开发服上没有**（线上 AiBilling、QuotaGuard、QuotaReservations、QuotaService、UsageContext、UsageRecorder、BillingClient、QuotaController、InsightService、InsightController、InsightAgent、config/deepseek.php 都和本地不同）。
- 点数模式下，**客户按动作扣点**（问一个问题 1 点、生成报告 5 点……），不再按模型调用扣「算力点」。`ai_points` 在 billing 里变成**只记成本、不限额**（上限 -1，不判额），所以 RT4 修的「算力点预算并发 / 包识别」在点数模式下不再影响客户扣费。
- 我这边 ai-service 只改了**线上和本地一致的文件**（PlanGate、RunPipelineJob）再加新文件（PointsClient、PointsGate、config/points.php），**没有带上 RT4 的任何文件**。RT4 以后要上线，和点数不冲突：RT4 管的是 ai_points 记账的准确性（成本账），点数管的是客户扣费。
- 问数回答链接过滤（RT4 的一部分）和计费无关，不在这次范围，仍待 RT4 自己上线。

---

## 2. 设计

### 2.1 一个企业一个点数余额

- 现在可用 = 月送剩余 + 有效点数包剩余 − 冻结中。
- 扣点顺序：**先用月送，再用点数包（先到期的先用）**；没有「超出照记」（点数没有超额，不够就不开工，自动续点代替超额）。
- 复用 billing 已有的按月计量账本（`usage_monthly` 行锁 + `usage_ledger` 幂等键 + `reservations` 冻结），并发、幂等、过期释放（`billing:settle` 每分钟）都是现成的、测过的。

### 2.2 按动作扣点（价目表 `point_prices`）

| 动作 | 名称 | 怎么扣 |
|---|---|---|
| ai_ask | AI 问一个问题 / 小工具运行 / 专家知识 | 1 点；读写超过 1 万字，每多 1 万字 +1，最多 +20 |
| ai_modify | 让 AI 改一处（对话修改、方案） | 2 点 |
| ai_build | AI 搭建系统 | 每张表单 2 点，起步 20 点（开工前按目录表单数报价冻结） |
| ai_report | 生成一份问数报告 | 5 点 |
| page_assist | AI 做 / 改一个页面 | 50 点 |
| site_draft / site_rewrite | 官网 AI 起稿 / 改写一段 | 10 / 1 点 |
| asr_minute | 语音转文字 | 1 点/分钟 |
| ai_vision | AI 看图 | 1 点/张 |
| ocr | 文字识别 | 5 点/次 |
| hazard | 隐患识别 | 5 点/次 |
| sms | 短信 | 2 点/条 |
| wps_open | 在线打开 Office 文档 | 2 点/次 |
| free_* | 单据生成、页面发布、数据工厂、站内消息、问卷、导入导出、平台出错后的自动修复 | 不扣点 |

- 价目表有版本：每条价格一行，`effective_at` 决定何时生效。冻结时**锁定当时的价格**（`reservations.pt_price_id`），之后调价不影响已冻结的那一单。
- 调价规矩：**涨价必须 30 天后生效**（`RAISE_NEEDS_NOTICE`）；降价可以立刻生效；同一动作同时只能有一条待生效的调价（`PRICE_CHANGE_PENDING`），可以撤销；新动作可以立刻上架。客户价目表上显示「某日起改为……」。

### 2.3 冻结 → 结算 → 退回

- 服务开工前 `POST /internal/billing/points/hold`（动作 + 单位数 + 幂等键）→ 余额不够 402；同一个幂等键重发拿回同一笔冻结（`duplicate: true`）。
- 做成了 `POST /points/settle`（幂等键 `settle:{冻结号}`，重试只扣一次；问答类带实际读写字数，超长加点）。
- 失败 `POST /points/cancel` 全退；冻结没人管的到期由 `billing:settle` 自动退。
- 每一步都记一条点数流水 `point_events`（HOLD / CHARGE / RELEASE / PURCHASE / TOPUP / MIGRATE / GRANT），客户明细默认不显示 HOLD。

### 2.4 老计量项怎么办（各服务不用改代码）

billing 在点数模式下把老计量项**就地折成点数**，page-service、weboffice、语音、识别、看图的代码一行没改：

| 老计量项 | 折成 |
|---|---|
| ocr_calls | ocr，5 点/次 |
| ai_vision_images | ai_vision，1 点/张 |
| asr_minutes | asr_minute，1 点/分钟（按 1/10000 精度累计，半分钟 + 半分钟 = 1 点） |
| page_assist_runs | page_assist，50 点/次 |
| sms | sms，2 点/条 |
| wps_sessions | wps_open，2 点/次 |
| ai_points | 只记成本不限额；其中 ref_type=site_ai_draft / site_ai_rewrite、model=hazard-api 的再另扣 site_draft 10 / site_rewrite 1 / hazard 5 点（幂等键 +`:pt`，重试只扣一次） |

- 这些老计量项的 check / reserve / commit / 权益快照都按点数判（快照里显示「还能做几次」= 可用点数 ÷ 单价）。
- 不扣点的老计量项（docgen_docs 2 万、df_runs 20 万、survey_responses 10 万、messages 20 万、form_import_rows 50 万、screenshots 2 万、page_builds 2 万 / 月）上限换成「套餐值和防滥用上限取大」，客户界面不显示。

### 2.5 ai-service（PlanGate + PointsGate）

- `AI_POINTS_MODE=true` 时，PlanGate 对会调模型的写操作不再做「算力点判额 + 预占」，改为 PointsGate 按动作冻结：
  - 场景 → 动作：问数 / 小工具 / 专家 → ai_ask；工作台对话 / 修改 → ai_modify；报告 → ai_report；流水线开工（start / advance / stream）、cube-build → ai_build；规划目录、澄清、演示数据、自动修复 → 不扣点（算在搭系统的报价里）。
  - 搭系统：按目录表单数报价冻结（2 点/张、起步 20），同一会话同时只有一笔冻结；后台任务（RunPipelineJob）跑完 DONE 结算、FAILED/ABORTED 全退，停在等确认的留着（最长 24 小时，过期自动退）。
  - 同步 / 流式问答：请求结束时这次真的调成了模型就结算（按实际 token 估字数，超长加点），一次都没调成就全退；4xx/5xx、控制器说没开工（NO_CHARGE）全退；202 已受理（批量小工具）按受理时的条数结算。
  - 重试：客户端带 `Idempotency-Key` / `X-Request-Id` 时，同一个值拿回同一笔冻结。
  - 请求头和 BillingClient 一样（内部口令、企业、用户、服务名），委托会话带 `X-Delegate-Id` + `payer_company_id`（服务商代操作时扣付款企业的点）。
  - billing 不通：小操作放行（这次不扣，日志 `ai.points.hold_skipped`），搭系统 / 报告 503 不开工。
- 模型调用照旧记 `ai_usage_ledger`、照旧交给 billing（ai_points，只记成本），成本核算不受影响。

### 2.6 买点数包 / 自动续点 / 服务商代买

- 点数包是普通资源包（`packs`，meter=points，12M，`min_edition_rank=0`，免费版也能买），走原来的报价 → 下单 → 支付（`/billing/quote`、`/orders`、`/pay`），佣金类型自动是 `RESOURCE_PACK`。
- 自动续点（`point_settings`）：只有超级管理员能开；余额不够时在冻结那一刻自动下单并用钱包余额支付（含赠送金），再重试冻结一次；最少间隔 60 秒、每天最多 10 次；钱包不够 → 402 + 提醒 `POINTS_TOPUP_FAILED`。
- 服务商代买 `POST /billing/points/proxy-orders`（有财务权限的人）：billing 向 partner-service 核对「这个客户绑在你名下」（`AttributionClient::lookup`），不是 → 403 `NOT_YOUR_CUSTOMER`；订单记在**付款的服务商**名下（对账按付款方平），点数包发给客户（备注「服务商代买（企业 X）」）；佣金来源按客户、按实付全额记 `RESOURCE_PACK`（10%）；钱从服务商主钱包或预存款扣；幂等键防重复扣款。

### 2.7 迁移

`php artisan billing:points-migrate [--apply]`：老的 AI / 短信 / 页面助手 / 语音资源包按**剩余价值 ÷ 0.07 元**折成点数包（有效期取原到期和 12 个月的较晚者，老包记为用完）；开了「余额续用」的企业自动打开自动续点；老的这几种资源包下架。可重复跑，不会重复折。

开发服实际：没有老资源包（0 个折算）、没有余额续用的企业（0 家），5 个老包已下架。

---

## 3. 接口

### 3.1 企业端（网关 `/api/v1/billing/points/*`，企业号只认网关上下文）

| 方法 | 路径 | 谁能用 | 说明 |
|---|---|---|---|
| GET | overview | 全员 | 可用、冻结、月送 {limit, used, remaining, resets_at}、点数包批次、本月按动作用量、自动续点、low / empty、要隐藏的老计量项 |
| GET | prices | 全员 | 价目表（含待生效调价）+ 在售点数包 |
| GET | events | 全员（没有财务权限只看自己的） | month / kind / action / page / limit |
| GET | events/export | 同上 | CSV（带 BOM，Excel 直接打开） |
| POST | quote | 全员 | 某动作多少点、够不够 |
| PUT | settings | 超级管理员 | 自动续点开关 + 用哪个包 |
| GET / POST | proxy-orders | 有财务权限 | 服务商代买 |

### 3.2 平台后台（`/api/v1/billing/admin/points/*`，平台管理员）

prices（GET 当前 + 历史；POST 调价 / 新动作）、prices/{id}/cancel、monthly（GET / PUT 每个套餐每月送多少）、packs（GET / PUT 点数包）、report（当月按动作：扣点次数、点数、退回次数、已回填成本）。都写审计日志。

### 3.3 服务之间（`/api/v1/internal/billing/points/*`，内部口令）

hold、settle、cancel、quote、prices，以及给成本核算的 feed、costs（见 §4）。

---

## 4. 给成本核算同事的接口

每一笔扣点 / 退回都在 `jdy2_billing.point_events` 里，留好了这些字段：

| 字段 | 含义 |
|---|---|
| action | 动作（价目表 action） |
| request_id | 发起服务的请求号（ai-service 传 `X-Request-Id`，没有时生成 UUID） |
| service | 哪个服务（ai-service、page-service、weboffice……） |
| price_id | 按哪一版价格算的 |
| reservation_id / ledger_id | 对应冻结号 / 账本行 |
| ref_type / ref_id | 业务对象（如 gen_session / 会话号） |
| origin_company_id / delegation_id | 服务商代操作时的发起企业 / 委托单 |
| exempt | 平台 / 内部企业：只记不扣 |
| cost_micros / cost_detail / cost_recorded_at | **成本由核算同事回填**（微元，1 元 = 1,000,000） |

- 拉流水：`GET /api/v1/internal/billing/points/feed?after_id=0&kinds=CHARGE,RELEASE&limit=200` → `{items: [...], next_after_id}`，按 id 增量拉。
- 回填成本：`POST /api/v1/internal/billing/points/costs`，`{event_id | request_id, cost_micros, detail}`；按 request_id 时回填同一请求的那笔 CHARGE。
- 平台后台「统一点数 → 当月报表」会显示已回填的成本和回填笔数。
- 模型调用明细仍在 ai-service `ai_usage_ledger`（模型、token、点数），可以按 company_id + 时间对上 point_events.request_id。

---

## 5. 前端

- 费用中心新增「点数」标签（全员可见）：现在可用 / 本月月送（重置日期）/ 买的点 / 本月已用；本月用在哪；买的点数批次和到期日；买点数包（有财务权限）；自动续点开关（超级管理员）；价目表（含调价预告、不扣点的功能）；点数明细（月份 / 类型筛选、分页、导出）；服务商代客户购买。
- 「用量」标签：点数模式下隐藏折成点数的老计量项，明细下拉里多一个「点数」。
- 「点数不够」：全局额度对话框按原规矩跳 `plan-center?tab=packs|usage&meter=points` 时自动落到「点数」标签。
- 平台管理 → 套餐与价格 → 新增「统一点数」标签：价目表（调价 / 新增动作 / 撤销待生效调价，涨价日期选择器只能选 30 天后）、调价记录、每月送多少点、点数包、当月报表。
- 文件：`service/api/points.ts`（新）、`views/plan-center/modules/points-tab.vue`（新）、`views/platform-manage/billing-plans/modules/points-admin.vue`（新）、`views/plan-center/index.vue`、`views/plan-center/modules/context.ts`、`views/plan-center/modules/usage-tab.vue`、`views/platform-manage/billing-plans/index.vue`。

---

## 6. 改了哪些文件

billing-service（新 15 + 改 2；改的两个部署前线上和本地一致）：
- 新：config/points.php；database/migrations/2026_12_28_000001_create_points_tables.php；app/Billing/Points/{PointsMode, PointPrices, PointsEntitlementService, PointEvents, PointsTopup, PointsService}.php；app/Http/Controllers/{PointsController, PointsInternalController}.php；app/Http/Controllers/Admin/PointsAdminController.php；app/Console/Commands/BillingPointsMigrate.php；routes/points.php；tests/Feature/PointsTest.php；tests/Concurrency/PointsConcurrencyTest.php
- 改：app/Billing/UsageService.php（reserve/commit 认点数：折算、价格锁定、流水、自动续点重试）；app/Providers/AppServiceProvider.php（绑定 PointsEntitlementService、加载 routes/points.php）
- 没碰 routes/api.php、EntitlementService 等线上和本地不一致的文件（用子类 + 单独路由文件绕开）。

ai-service（新 4 + 改 2）：
- 新：config/points.php、app/Billing/PointsClient.php、app/Billing/PointsGate.php、tests/Feature/PointsGateTest.php
- 改：app/Http/Middleware/PlanGate.php（点数模式分支 handlePoints + terminate）、app/Jobs/RunPipelineJob.php（finally 里 PointsGate::finishBuild）
- 注意：本地 PlanGate 里还有同事 R3 的「对话记忆整理」改动，R3 在 10:40 已上线，所以部署时线上 = 本地减去我的 60 行，指纹核对过才换。

partner-service、page-service、site-service、weboffice 等：**没改**。

---

## 7. 测试

| 项 | 结果 |
|---|---|
| billing tests/Feature/PointsTest.php（15 个：月送 + 跨月清零、冻结 / 结算 / 退回 / 重试一次、超长加点、免费动作、扣点顺序 + 套餐到期点数包照用、价格锁定 + 涨价 30 天 + 降价立刻 + 撤销、老计量项折点 + 半分钟累计 + 算力点只记账 + 官网起稿 / 隐患另扣 + 点数不够 402、开关关着照旧、点数不够只停扣点动作 + 自动续点失败提醒 / 成功、免费版买点数包 12 个月、越权（别的企业结算 / 退回 404、明细只看自己企业、成员只看自己、自动续点要超管、后台要平台管理员、内部接口要口令）、平台改月送 / 点数包、服务商代买（不是自己客户 403、成员 403、重复提交同一单、钱从服务商扣、点数到客户、佣金按客户 10% 记、付款方对账平）、平台企业只记不扣、成本 feed / 回填 / 报表、迁移预演 / 执行 / 重复执行） | 跑了，通过（15/15，188 断言） |
| billing 全套（开关关） | 跑了：181 个里 5 个失败，**和不带我改动的线上基线完全相同**（MarketOrders、ReviewFixes ×3、UsageLedger 的银行转账 / 退款老问题） |
| billing 全套（BILLING_POINTS_MODE=true） | 跑了：另外 13 个老用例失败，都是断言老计量项单独限额 / 超额的老行为（点数模式下按设计改变），不是缺陷 |
| billing 真并发 tests/Concurrency/PointsConcurrencyTest.php（MySQL 临时库 wrap_PT_billing_test，8 进程） | 跑了，通过：ai-service 冻结结算 + page-service 老计量项预留 + 严格记账三路抢一个余额，500 点全部扣完、不透支、流水 = 账本 = 月送 + 包、无残留冻结、重试只扣一次；同一幂等键 8 进程同时冻结只有一笔 |
| billing 老并发用例（MysqlConcurrencyTest、MarketConcurrencyTest，开关关） | 跑了，通过 6/6 |
| ai-service tests/Feature/PointsGateTest.php（7 个：问答冻结 + 按实际用量结算、失败 / 没调成模型全退、同一请求号重试同一笔冻结、点数不够 402 不开工、搭系统按表单报价 + 任务跑完结算、准备步骤不扣点、开关关着不调点数接口、报价读价目表） | 跑了，通过 |
| ai-service 全套（开关关） | 跑了：958 个里 22 个失败，**和线上基线完全相同**（ExpertDataFlow ×12、Expert* 等，与本次无关） |
| ai-service 全套（AI_POINTS_MODE=true） | 跑了：另外 8 个老用例失败，都是断言老「算力点判额 / 预占」行为的（QuotaTest、QuotaHardening、BillingIntegration 的 402 透传、EncodedPathBypass），点数模式下按设计由 PointsGate 代替 |
| 开发服真接口（billing 本机，一次性企业 990001/990002，测完清掉） | 跑了，16 项全过：概览月送 100、冻结 5 点、重发同一笔、别的企业结算 404、结算重试只扣一次、页面助手老计量项折 50 点 + 释放、不够 402（meter=points）、算力点免费版记 5000 不拒、明细、成员只看自己（0 条）、管理员开自动续点 403、平台后台企业 403 / 平台 200、涨价立刻生效被拒、代买非自己客户 403、成本回填 + feed、报表 |
| 跨服务（ai-service → billing，开发服真请求） | 跑了，通过：平台企业发一个参数不全的报告请求 → ai-service 冻结 ai_report 5 点（exempt）→ 422 → 全退，point_events 里 HOLD + RELEASE、service=ai-service、request_id 对得上 |
| 前端 vue-tsc | 跑了：按线上源码组装共 488 个错误，全部在别的文件；我的 7 个文件 0 个（第一次跑出 1 个 effective_at 类型错误，已修） |
| 前端构建 | 跑了，通过（296 秒，45 个 VITE_ 键经命名管道传入） |

---

## 8. 部署（开发服）

- 备份：`/root/jdy2-prePT-20261217-104509/`（被换的 4 个原文件、两个服务代码 tgz（不含 vendor/storage/.env）、`jdy2_billing.sql.gz` 全库、`ai-billing-tables.sql.gz`（ai_usage_ledger、billing_pending_commits）、开关原值、rollback.sh）。
- 预检：4 个要换的文件线上指纹和打包时一致、17 + 6 个新文件线上不存在、php -l 全过。
- 迁移只跑 `2026_12_28_000001_create_points_tables`（441ms）；`billing:points-migrate` 预演 → 执行（0 个老包、0 家余额续用、5 个老包下架）。
- 开关：billing `.env` 加 `BILLING_POINTS_MODE=true`、ai-service `.env` 加 `AI_POINTS_MODE=true`（只加这一行，没打印 .env）；billing config:cache（权限还原 root:nginx 660）；ai-service queue:restart。
- 部署后检查：首页 200、/ai-studio 200、/login 200；billing 点数模式 on、价目表 20 行、点数包 4 个。
- 前端（按协调要求在 `flock /root/jdy2-fe.lock` 里串行构建 + 切换）：源码先同步进 /opt/jdy2/vueweb/src 和 /opt/jdy2/overlay/vueweb/src（原文件备份在 $BK/vueweb-src、vueweb-overlay-src），以线上 src 当前内容（含 R3、成本核算等别人已同步的改动）构建；构建前后核对线上 src 没被改动；JDY_MEM=8G、node 堆 6G。新入口 `assets/index-CUu7Rm_y.js`，旧包改名 `dist.prev-pt-20261217-105734`，权限 755/644（不对的 0 个），新包里有 R3 的 dock-context。
- 部署后检查：首页 200、/ai-studio 200、/login 200、/plan-center 200、新入口 JS 200；网关 /api/v1/billing/points/overview 未登录 401（和原有 /billing/overview 一样，说明路由已通）。
- 临时库 wrap_PT_billing_test 和账号 wrap_PT 已删。

回退：
```
bash /root/jdy2-prePT-20261217-104509/rollback.sh               # 代码 + 开关 + 前端（新表留着，老代码不读）
bash /root/jdy2-prePT-20261217-104509/rollback.sh --schema      # 再退迁移
bash /root/jdy2-prePT-20261217-104509/rollback.sh --restore-db  # 整库还原 jdy2_billing（丢部署后新数据，慎用）
```

---

## 9. 遗留 / 已知限制

1. 官网 AI 起稿 / 改写、隐患识别是**事后扣点**（site-service、HazardStep 不预检点数），余额为 0 时还能做一次，点数可能扣到月送之外（记在账本 overflow）。要严格需要 site-service 改成先 hold。
2. 202 异步受理的动作（批量小工具）在受理时按条数结算，后台执行失败不自动退（要退需在 ToolBatch 失败回调里调 cancel，目前 hold 已结算）。
3. 内部路由触发的自动小工具运行（`internal/*`，不过 PlanGate）不扣点，只记成本。
4. 明细里「成员」显示的是用户编号，没有换成姓名（billing 不存人名；要显示名字需要前端再查一次通讯录）。
5. 点数包「7 天内未使用可退」没做；服务商代买的单退款没做（OrderRefundService 只在本地，线上没有）。
6. 余额提醒只有站内提醒（alerts），没有发短信。
7. feed / costs 用的是公共内部口令，成本核算上线前建议单独给一个口令。
8. 切换瞬间还在跑的老计量项预留（ocr_calls 等）结算时会按点数折算；量极小，未专门处理。
9. 点数模式下 billing 老用例 13 个、ai-service 老用例 8 个按设计会失败（断言老行为）；以后点数模式转正时要把这些老用例改成「开关关着」运行或删掉。
10. RT4 仍未上线（见 §1）；问数回答链接过滤等与计费无关的部分需要 RT4 自己上。
11. 协调要求核对「R1 的 AI 应用权限门」：线上旧包里找不到它的前端标记（R1 备份里没有前端文件，应只在后端）；新包是用线上 src 全量构建的，所以 src 里已有的东西都在包里。
12. 正式站：什么都没做。上正式站前要老板确认价目表、点数包价格，并按 product/36 走正式站流程。

---

## 10. 第二轮：补遗留（进行中，2026-12-17 11:10 起）

协调要求：1) 官网起稿 / 改写 / SEO、隐患识别改成先冻结后结算；2) 批量小工具后台失败按条退点；3) 自动小工具按动作扣点或说明；4) 明细显示姓名；7) feed/costs 单独口令；另查各企业余额、给测试企业 24 发测试点（企业 1 不动）。

开发服当前状态：第一轮已完整上线（见 §8），**第二轮还没部署任何东西**，没有拿 /root/jdy2-fe.lock。

进度（每步完成后更新）：
- [x] site-service：PointsLedger 加 begin / finish（点数模式下 hold → settle / cancel，余额不够 QuotaDenied 402）；RewriteService 改写、SEO，DraftService 起稿改为先冻结；config/site_ai.php 加 SITE_AI_POINTS_MODE、points_actions（本地已改，未测）
- [x] billing：新迁移 2026_12_28_000002（site_seo 1 点、ai_ask 说明写明含小工具）；config ai_points_actions 默认空、加 cost_token；RequireCostToken 中间件 + routes/points.php 拆出 feed/costs；命令 billing:points-grant（本地已改，未测）
- [x] ai-service：HazardStep 先冻结 hazard（holdFixed/finishFixed）；PointsGate 202 挂到任务（deferToJob），RunToolBatchJob / RunToolWorkflowJob 收尾 finishToolBatch（按成功条数）/ finishToolRun；小工具冻结 TTL 一天（本地已改，未测）
- [x] 新用例：billing PointsTest 18/18、ai-service PointsGateTest 11/11、site-service SiteAiPointsModeTest 5/5（开发服 jdy-safe-run，PT / PTA / PTS 目录）
- [x] 全套回归：billing 关=5 个老失败（与基线同）；site 294 全过；ai-service 关=22（与基线同，962 条）、开=30（多 8 条老额度用例，预期）
- [x] 后端已部署开发服 11:14，备份 /root/jdy2-prePT2-20261217-111412（rollback.sh，--schema 退迁移）。site SITE_AI_POINTS_MODE=true；billing BILLING_COST_TOKEN 已生成（值不打印）；沙箱版月送点 0→3000（老模板沙箱照专业版）
- [x] 实测：公共口令拉 feed 403、成本口令 200
- 余额核对：企业 24 = INTERNAL 免扣（不限量），企业 1 无订阅 = 平台免扣；都不用发点，没发。billing:points-grant 命令已备好（要发：php artisan billing:points-grant 24 20000 --reason=测试发放 --key=test-24-YYYYMMDD）
- 成本核算同事：他的 PointsLedgerSource 直接读 point_events 表（同进程），不走 HTTP；若外部调 /feed、/costs，改带请求头 X-Billing-Cost-Token，值在 billing .env 的 BILLING_COST_TOKEN（找运维取，不要贴聊天）
- [ ] 前端明细姓名：未构建（排到复测修完一起走 flock）
- [ ] 复测报告 统一点数复测-20261217.md 的 M1–M7、L1–L10（下一步）
- [x] 前端：points-tab 明细用通讯录（features/member-picker fetchMemberPickerData，platformUserId→姓名）显示姓名，问不到显示 #编号（本地已改，未构建）
- [ ] 测试、部署、企业余额核对、给 24 发测试点、交接单定稿

### 10.1 复测修复（统一点数复测-20261217.md）进度（本地，未测未部署）
- [x] M1 验证码短信不折点（config points.free_ref_types.sms=[sms_verification]，UsageService::commit）
- [x] M2 结算封顶到冻结量（UsageService::commitCore，点数计量项带冻结时 qty>冻结 → 按冻结）
- [x] M4 代买佣金只按现金实付（cash=0 不记佣金）；L9 先核对绑定再判企业类型；代买包说明去掉企业编号（L8）
- [x] M5 自动续点：失败退避 600 秒、每天最多失败 3 次、余额不够不下单、接着付 24 小时内系统建的同款待支付单、提醒写包名；L7 按缺口买（最多 5 个包），possible() 也看间隔/退避
- [x] M6 改单位视同调价（PointPrices::isRaise）
- [x] L2 快用完口径统一（PointEvents::isLow，提醒和横幅都用 月送+有效包总量）；月中买新包后再快用完会再提醒
- [x] L4 企业端 /billing/overview 不下发 legacy_hidden 计量项（ai_points 除外）
- [x] M3 ai-service 同一 Idempotency-Key 占位锁（points:inflight:*，TTL 900 秒）：第二个并发请求 409 REQUEST_IN_PROGRESS，结算/退回/交给后台任务时放锁
- [x] M7 选「每月防滥用上限」：scene=generate（规划/澄清/空白会话第一句）每企业每月免费 300 次（AI_POINTS_GENERATE_FREE_MONTHLY），超过后每次按 ai_ask 扣点。理由：规划/澄清本来算在搭系统报价里，正常一套系统 10–30 次；按次收会让正常搭系统的人多付，只设上限只打只聊不搭的
- [x] L1 /internal/billing/points/{hold,settle,cancel,quote,prices} 加 billing.caller:shared（partner/market 专用口令 403）
- [x] L3 点数 402 的 data 另给 points（这次要多少点）
- [x] L5 上月还挂着的冻结计入本月（EntitlementService::carriedReserved + UsageService::room）
- [x] L6 冻结超时（EXPIRED）后结算照样按冻结量补扣；主动退回（RELEASED）仍 409
- [~] L10 写进 OrderRefundService::pointsBack（整单收回记 REFUND 流水；部分退款按比例收回没用的点）。注意：OrderRefundService（S13-5 订单退款）是本地别人还没上线的文件，开发服没有，所以这条**没部署、没跑**（用例单放 tests/Feature/PointsRefundTest.php，不部署），等 S13-5 上线一起生效
- M2 取舍：问答冻结 2 点，超长加点现在最多扣到冻结量（超过 2 万字的长问答少收）；要收全就把 ai-service config points.hold_points.ai_ask 调大（代价：余额少的企业短问题也会被拦）
- 新用例：billing PointsTest 27/27、ai-service PointsGateTest 13/13（开发服 jdy-safe-run）
- EntitlementService：本地版本里有别人没上线的 S13-3 改动，部署包用「线上版 + 我的补丁」（scratchpad/ent-patch.py），不是本地整文件
- [x] 全套回归：billing 关=5（与基线同，193 条）、开=19（全是老额度用例）；ai-service 关=22（与基线同，964 条）、开=30（多 8 条，与第一轮同）
- [x] 后端已部署开发服 11:25，备份 /root/jdy2-prePT3-20261217-112531（rollback.sh 换回 14 个文件）。线上实测：partner 口令调 hold 403；验证码短信不扣点；冻结 2 点后按 100 单位结算只扣 2、overflow 0。测试企业 990301 已清（数据先备份到备份目录 testdata-990301.sql.gz）
- ！事故记录：11:11 起我在开发服用 root 跑 billing 的 tinker / 部署检查，建出了 55 个 root 所有的缓存目录（storage/framework/cache/data），nginx 写不进去，命中这些目录的请求报 500（11:25 发现，chown 回 nginx 已修好，ai / site 没有这个问题）。以后在开发服跑 artisan 一律 sudo -u nginx
- [x] 前端（明细姓名）已部署 11:33（flock 串行，构建 291 秒，45 个键）：新入口 index-CxwizEXa.js，旧包 dist.prev-pt-20261217-113258，前端备份 /root/jdy2-prePT3fe-20261217-113258；/、/ai-studio、/login、/plan-center 200，dist 755/644，dock-context 在包里；源码已同步回 vueweb/src 和 overlay（md5 de9e7946）。锁已释放
- 开发服当前状态：第二轮 + 复测修复全部部署完，没有半部署；没做：L8 代买卡片只对服务商显示（没有现成的「是不是服务商」接口）、L10 待 S13-5 上线、5/6 按约定留后续
