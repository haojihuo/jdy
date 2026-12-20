# CC 成本核算器（需求 6）交接单

> 用户原话：「你帮我直接做一个全自动成本核算器吧」。
> 只在开发服上线（2026-12-17），正式站没碰。只有平台企业的**超级管理员**能看；企业客户在任何接口、菜单里都看不到成本。

## 0. 一句话

后台每 10 分钟把平台花出去的每一笔真实成本（模型词元、联网搜索、看图、隐患识别、官网 AI、OCR、语音、短信、WPS、存储，加上服务器、CDN 这类固定成本）收进来，按客户眼里的「一次动作」归好类，再和扣的点数对起来看：哪个动作毛利不够、哪家企业亏本、单价变了以后哪些点数要调。页面在「平台管理 → 财务与结算 → 成本核算」。

## 1. 成本来源清单

页面「成本来源」页签和下表是同一份（`app/Billing/Cost/CostSources.php`）。

| 成本 | 状态 | 数据从哪来 | 怎么算 | 还缺什么 |
|---|---|---|---|---|
| AI 模型（DeepSeek、Kimi、智谱、通义、豆包） | 已接上 | ai-service `ai_usage_ledger`（每调一次模型一行，有输入、命中缓存、输出三种词元） | 词元 × 单价（元/百万词元，分没命中、命中缓存、输出三档）；DeepSeek 工作日 9–12、14–18 点按 2 倍算 | 调用失败没记账的那几次不在账本里；官网 AI 没记词元 |
| 联网搜索（kimi-web-search） | 已接上 | 同上 | 0.01 元/次 | — |
| AI 看图（glm-4.6v） | 已接上 | 同上（小工具 tool_run） | 按词元算；billing 的 `ai_vision_images` 只记张数，不再重复算 | — |
| 隐患识别（hazard-api） | 部分接上 | 同上，一张一行 | 次数 × 0.10 元（**估算**） | 真实单价没核实 |
| 官网 AI（site-ai-flat） | 部分接上 | 同上，只记了固定点数 | 起稿 0.10 元、改写 0.01 元（**估算**） | site-service 没记词元（见 §3 埋点 2） |
| OCR（腾讯云） | 已接上 | billing `usage_ledger.ocr_calls` | 次数 × 0.15 元 | 每月 1,000 次免费额度没扣 |
| 语音转文字（腾讯云一句话识别） | 已接上 | billing `usage_ledger.asr_minutes`（一段一行） | 段数 × 0.0032 元 | — |
| 短信（短信宝） | 部分接上 | billing `usage_ledger.sms`（有企业的通知、登录后的验证码） | 条数 × 0.07 元（**估算**，看充值档位） | 注册、找回密码的验证码和平台系统通知没有企业，没记 billing（§3 埋点 1） |
| WPS 在线文档 | 部分接上 | billing `usage_ledger.wps_sessions` | 次数 × 0.10 元（**估算**） | 合同价没拿到；如果是按年收费，要改成固定成本 |
| 地图 | 没有计量 | 只有官网「联系我们」里嵌的免费地图 | 不花钱 | 以后接地图接口要补计量 |
| 存储 | 部分接上 | billing `stock_report_values.storage_mb`（每天 1 点各服务上报） | 每天 G × 0.35 元 ÷ 当月天数（**估算**） | 文件在服务器硬盘上，单价是估的；从上线这天起逐日累计 |
| CDN | 没有计量 | 没有按企业的流量 | 按月固定成本 230 元（**估算**）放进分摊 | 要按企业摊准，得从 CDN 日志统计 |
| 服务器 | 没有计量（固定月费） | — | 按月固定成本 3,300 元（**估算**）按规则分摊 | — |
| 自家服务器干的活（单据、编译、截图、数据工厂、站内消息、问卷、导入） | 已接上 | billing `usage_ledger` 各计量项 | 单价 0（钱在服务器固定成本里），次数用来按调用量分摊 | — |
| 扣的点数（收入那边） | 已接上 | 统一点数的 `point_events`（kind = CHARGE）；还没有流水时按 `point_prices` 估 | 点数 × 每点折合（默认 0.07 元，可改） | 统一点数开关打开、有 CHARGE 流水后自动改用实扣 |

不重复算：billing 的 `ai_points`、`page_assist_runs`、`ai_vision_images` 三个计量项的钱已经在 AI 账本里，采集时跳过。

## 2. 怎么做的

### 2.1 为什么放在 billing-service

- 网关已经把 `/api/v1/billing/admin/*` 原样转发给 billing，并且只给平台企业管理员带 `X-Platform-Admin: 1`；不用改网关接口。
- 用量（usage_ledger）、套餐（subscriptions）、订单实收（wallet_entries）、统一点数（point_events / point_prices）都在 billing 库里。
- 测试基础设施现成。对别人文件的改动只有 `routes/api.php` 末尾一行 require。

### 2.2 模块（全部新文件）

| 文件 | 做什么 |
|---|---|
| `app/Billing/Cost/CostCollector.php` | 采集：AI 账本、usage_ledger、存储、扣点流水 → `cost_entries`；按「一次动作」汇总成 `cost_runs`；单价变了重算；把成本回写到统一点数 `point_events.cost_micros`（他们预留的列） |
| `app/Billing/Cost/Classifier.php` | 每笔成本归到哪个动作（问 AI、改系统、搭系统、页面助手、报告、看图、识别……），怎么并成一次（同一会话 5 分钟内的对话算一次、一个生成会话算一次搭系统） |
| `app/Billing/Cost/RateBook.php` | 单价表：按生效日期取价、高峰时段判断、算钱 |
| `app/Billing/Cost/CostDefaults.php` | 默认单价（来自 product/44、33）和参考价目表、默认设置 |
| `app/Billing/Cost/PriceCatalog.php` | 价目表：统一点数的 `point_prices` 有数据就用它（只读），没有就用本模块的参考价目表 |
| `app/Billing/Cost/CostReport.php` | 核算：总览、按企业 / 套餐 / 动作 / 服务 / 模型 / 天 / 月，固定成本分摊，调价建议 |
| `app/Billing/Cost/CostAlerts.php` | 预警（毛利不够、企业亏本、模型没单价、数据源断了、单价变了要调哪些）、月报 |
| `app/Billing/Cost/CostSources.php` | 成本来源清单 |
| `app/Billing/Cost/CompanyDirectory.php` | 企业名称、套餐、收不收费 |
| `app/Billing/Cost/Sources/AiLedgerSource.php` | 只读 ai 库（运行时借默认连接换库名） |
| `app/Billing/Cost/Sources/PointsLedgerSource.php` | 读 `point_events` 的 CHARGE；回写成本 |
| `app/Billing/Cost/CostSettings.php`、`Money.php` | 设置、金额换算（一律微元整数存） |
| `app/Http/Controllers/Admin/CostAdminController.php` | 平台端接口 |
| `app/Http/Middleware/RequireCostViewer.php` | 权限：平台企业（本服务自己再核一次）+ 超级管理员 |
| `app/Console/Commands/BillingCost.php` | `billing:cost sync / alerts / monthly-report / recompute / seed` |
| `config/cost.php`、`routes/cost.php` | 配置、路由 |
| `database/migrations/2026_12_28_100001_create_cost_accounting_tables.php` | 8 张表：cost_rates、cost_entries、cost_runs、cost_actions、cost_settings、cost_alerts、cost_reports、cost_points_facts |
| `tests/Feature/CostAccountingTest.php` | 10 个用例 |

### 2.3 口径

- **收入**：只算收费企业（不是平台、不是 INTERNAL / SANDBOX 套餐）的点数 × 每点折合。
- **动作毛利** = 点数收入 − 收费企业的变动成本（模型 + 第三方接口）。**目标：收入 ≥ 成本 × 3**（可改）。
- **按动作看**时，把内部企业的用量也按价目表算进来，看的是「这个价定得对不对」。
- **全口径利润** = 订单实收（套餐、点数包，wallet_entries 的 PLATFORM_REVENUE）− 变动成本 − 存储 − 固定成本分摊。
- **固定成本分摊**：按调用量（默认）/ 按活跃人数 / 平均；可选内部企业要不要一起摊。当月按已过天数折算。
- **建议点数** = ceil(现价 × 目标倍数 × 成本 ÷ 收入)；一个点都没收到时按「每次成本 × 目标倍数 ÷ 每点折合」。倍数 ≥ 目标 × 3 时给一个「可以降到几点」的提示。
- **单价改了**：填生效日。和已有版本日子不同 = 新加一版（旧价留作历史）；同一天再存 = 修正那一版（审计记改前改后）。从生效日起的明细自动重算；列出最近 30 天受影响的收费动作和建议点数，记一条「单价变了」预警，写审计（cost.rate.save）。页面有「试算」，只看影响不保存。

### 2.4 自动化

- `/etc/cron.d/jdy2-billing-cost`（北京时间）：每 10 分钟（3、13、23…分）`billing:cost sync` = 采集 → 汇总 → 查预警（每月 1–3 号顺带查上月）；每月 1 号 4:20 出上月月报。
- 包装脚本 `/opt/jdy2/bin/billing-cost-task.sh`（自带 flock 锁 `/opt/jdy2/run/billing-cost-*.lock`），日志 `/opt/jdy2/logs/billing-cost.log`，经 `jdy2-cronwrap.sh` 记 job_runs。没改 billing-task.sh。

## 3. 埋点（还没做的，给对应服务的同事）

上报口已经有了：`POST /api/v1/internal/billing/cost-events`，**专用口令**：请求头 `X-Cost-Event-Token`，billing 的 `.env` 里配 `COST_EVENT_TOKENS="users-service:口令,site-service:口令"`（每个服务一把，至少 24 位；服务身份按口令定，不认自报的服务名；公共内部口令、网关口令、统一点数的 BILLING_COST_TOKEN 都进不来）。**开发服还没配**（没有服务在报），所以现在一律 403。body：
`{ "rate_key": "api:sms", "qty": 1, "idempotency_key": "唯一键", "company_id": 0, "action_key": "sms_platform", "ref_type": "...", "ref_id": "...", "occurred_at": "..." }`
同一个 idempotency_key 全局只记一次（不分服务）。限制：company_id 是 0（平台自己付）或 billing 里有的企业；occurred_at 在最近 40 天到现在 + 5 分钟；qty 一次最多 api 类 1 万、其他 10 万。

1. **users-service 平台自己付的短信**：`MeteredSmsSender` 里 `companyId <= 0` 直接 return 的分支、`NotifySmsService` 没有 billCompanyId 的分支（注册 / 找回密码验证码、平台系统通知），发成功后上报 `rate_key=api:sms, qty=条数, company_id=0`。
2. **site-service 官网 AI**：现在只记 `site-ai-flat` 固定点数。调 DeepSeek 时把真实模型名和 prompt / completion / cache_hit 词元写进 ai_usage_ledger（或上报 cost-events），这边就能按真实词元算。
3. **模型调用失败**：ai-service 调用失败（超时、5xx）的那次没进 ai_usage_ledger；供应商只要返回了词元就收钱，建议失败也记一行。
4. **CDN**：按企业域名 / 路径从 CDN 日志统计流量后上报（以后做）。

本次**没有改**别的服务的文件做埋点（只在 billing 里留了上报口），避免和并行的同事冲突。

## 4. 和统一点数（PT）的对接

- 统一点数的表（point_events、point_prices、point_settings、point_monthly）在我部署后几分钟由同事部署上线（12-17 10:45 EST 起）。
- 价目表：`point_prices` 有 status=1 的行就以它为准，本模块的「价目表」改成只读（页面提示去「套餐与计费」改；接口改价返回 409 COST_PRICE_OWNED_BY_POINTS）。动作键已经对齐：ai_ask、ai_modify、ai_build、ai_report、page_assist、site_draft、site_rewrite、asr_minute、ai_vision、ocr、hazard、sms、wps_open。
- 收入：从**第一条 CHARGE 流水那天的第二天**起，企业 / 套餐 / 总览的点数改用实扣（`cost_points_facts`，exempt 记 0 点）；那天以前仍按价目表估。所以统一点数上线的这个月是 `points_mode=mixed`（页面写「X 日以前按价目表估，之后按实扣」），下个月起是 `ledger`。上线当天整天按估算，免得「上午还没扣点」看着像亏本。
- 按动作那张表一律按价目表算（看「价定得对不对」，内部和免扣的也照价算），另给一列「实扣点数」参考。
- 统一点数那边删掉的流水（测试数据清理），这边同步时也删掉对应的事实（最近 40 天）。
- 实测：统一点数在开发服上线后第一轮同步，曾按「整月都用实扣」算，13 条「亏本」误报；已改成上面的切换口径，误报全部自动关闭，剩 3 条真实的「毛利不够」（页面助手 2.26 倍、改系统 2.84 倍、WPS 1.4 倍）。
- 回写：每次同步把能对上的动作成本写进 CHARGE 行的 `cost_micros / cost_detail / cost_recorded_at`（按 company + ref_type + ref_id 对 cost_runs，最近 40 天，只写还是空的）。

## 5. 页面（平台管理 → 财务与结算 → 成本核算）

右上角：月份、「立即同步」、「导出 Excel」（一个文件 8 张表：总览、按企业、按动作、按模型、按套餐、按服务、按天、月度趋势；企业名防公式注入）。

1. **总览**：8 张卡片（本月点数收入、收费企业真实成本、毛利、毛利率和倍数、内部企业用掉、存储 + 固定成本、订单实收、全口径利润）；最近 6 个月收入 / 成本柱状 + 毛利率折线；本月每天成本和点数折合；「毛利不够的动作」（现价 → 建议）；「最费钱的企业」；没处理的预警数。
2. **按企业**：排序（成本最高 / 收入最高 / 毛利最低），每家企业的套餐、次数、点数、收入、成本、毛利、倍数、存储、固定分摊、实收、全口径；点一行出抽屉看这家企业按动作、按模型的明细；下面是按套餐汇总。
3. **按动作**：收费动作的现价、次数、每次成本、每次扣点、收入、成本、毛利率、倍数（够 / 偏低 / 亏本）、建议（「按建议改」）；不扣点的动作单列（成本由平台承担）；价目表（统一点数上线后只读）。
4. **按模型**：成本占比饼图、按服务汇总；每个模型的调用次数、高峰次数、三种词元、命中率、成本、每次、分到的收入、倍数、主要用在哪些动作；单价「估算」「没有单价」有标记。
5. **单价配置**：每点折合、目标倍数、企业亏损提醒线；按类别筛（大模型 / 第三方接口 / 存储 / 自家服务器）；每个单价的现价、生效日、待生效的新价、可信度（估算，需核实 / 已核实）、近 30 天用量；「改价」对话框可「试算（不保存）」或「保存并重算」，下面列出受影响动作和建议点数；可新增单价（新模型）。
6. **分摊规则**：每月固定成本清单（可增删改、标估算）、分摊方式三选一、内部企业要不要摊；下面实时预览本月摊到每家企业多少。
7. **预警与月报**：没处理 / 已处理 / 全部；级别、类型、内容、「已处理」；月报列表。
8. **成本来源**：§1 那张表 + 本月每个来源采到多少笔、多少钱；AI 账本读不到时红条提示原因。

## 6. 权限

| 谁 | 结果 |
|---|---|
| 没登录 | 网关 401 |
| 企业客户（任何角色） | 菜单不下发；网关对 `/billing/admin/*` 403；就算头里伪造 `X-Platform-Admin: 1`，billing 自己核企业不是平台企业 → 403 |
| 平台企业的管理员、普通成员 | 菜单不下发（menu_platform_ai 只给超管）；billing 403 COST_SUPER_ADMIN_REQUIRED |
| 平台企业的超级管理员 | 能看、能改单价 / 分摊 / 设置（都写审计） |
| 内部服务口令 | 只能调 `/internal/billing/cost-events` 上报；调平台接口 403 |

前端路由 `requiresServerMenu: true`，没下发菜单的人直接输地址也进不来。企业端 `/api/v1/billing/cost/*` 不存在（404）。

## 7. 动了别人的文件

| 文件 | 改动 |
|---|---|
| `billing-service/routes/api.php` | 末尾加 2 行（注释 + `require __DIR__.'/cost.php';`） |
| `overlay/newcube/backend/config/jdy2_guard.php` | `menu_platform_ai` 默认列表末尾加 `platform-manage_cost-accounting` |
| `overlay/newcube/backend/config/jdy2_platform_menu.php` | 「财务与结算」组 items 末尾加一行 |
| `overlay/newcube/backend/app/Http/Middleware/Jdy2GatewayResponseFilter.php` | PLATFORM_AI_TITLES、PLATFORM_AI_ICONS 各加一行 |
| vueweb `src/router/routes/index.ts` | 由 `overlay/patches.d/99q-cost-accounting-fe.mjs` 插 2 行（import + moduleRoutePatches） |

线上这 4 个网关 / billing 文件都是**插行**，没有整文件覆盖（线上版本和本地 overlay 不同，各自有别人的改动）。

前端新文件：`overlay/vueweb/src/service/api/cost-accounting.ts`、`overlay/vueweb/src/views/platform-manage/cost-accounting/**`。

## 8. 测试

- billing `CostAccountingTest` 10 个用例 152 个断言：权限（无口令、企业、伪造平台头、平台 admin / member、错口令、企业端路径）、埋点上报口令和幂等、词元算钱（命中缓存、高峰 ×2、12–14 点不算高峰）、动作归并和点数估算（对话 5 分钟内一次、搭系统按表单数、起步点数、联网搜索不扣点）、usage 计量（OCR、语音按段、短信、WPS、数据工厂按天合并、ai_points 跳过）、同步幂等、存储按天、总览 / 企业 / 动作 / 模型 / 导出、预警自动打开和「已处理」不再打开、月报、单价试算不留痕、给没定价的模型加价后重算、涨价后出调价建议、价目表改价、三种分摊、设置校验、统一点数表在时价目表只读、上线前估 / 上线后实扣的切换、删掉的流水跟着删、成本回写。
  - sqlite（线上代码 + 本模块）：10/10 通过。
  - MySQL（临时库 wrap_cost_t1 / wrap_cost_ai1，用完已删）：9/9 通过（统一点数那条要建表，MySQL 下建表会提前提交事务，没在 MySQL 跑）。
  - billing 全套（部署后的线上代码，含同事的统一点数）：191 个，失败 4 + 错误 1；不带本模块的线上代码基线（166 个）是同样这 5 个（ReviewFixesTest 3 个、MarketOrdersTest、UsageLedgerTest 各 1 个，早就有的），没有新增。
  - billing 全套（本地树，含同事未部署的改动）：252 个全部通过。
- 网关：线上网关代码 + 3 处插行，跑 Jdy2BillingGatewayTest 33/33 通过；菜单相关 6 个测试类和不改时的基线一样（基线就有 biz-flow 没登记的 1 个失败和 18 个 sqlite 文件不存在的错误），新 key 已登记在分组里。
- 线上真实请求（直连 billing，网关口令只放在变量里没打印）：无口令 403、错口令 403、企业超管 403、企业超管伪造平台头 403、平台 admin 403、平台 member 改单价 403、内部口令调平台接口 403、埋点接口无口令 / 用网关口令 403、企业端路径 404；平台超管 15 个读接口全部 200，试算 200 且不留痕，非法高峰时段 422，立即同步 200。经网关不带登录 401。
- 没跑：带真实登录态经网关的端到端点击（没有可用的测试账号，不用密码）。

## 9. 开发服部署记录（2026-12-17，服务器时间 EST）

备份和回退：`/root/jdy2-preCOST-20261217-224352/`（`rollback.sh` 一键回退：删定时任务、恢复 routes/api.php、网关 3 个文件只删本次插的行、回滚本模块迁移、删新文件、收回授权、前端按 dist-swap.txt 换回、删 vueweb/src 里本页源码并恢复 routes/index.ts）。

| 时间（EST） | 做了什么 | 结果 |
|---|---|---|
| 10:45 | billing：16 个新文件（root 644）、routes/api.php 末尾插 require、给 jdy2_billing 加 jdy2_newcube_ai.ai_usage_ledger / ai_gen_blueprints 只读授权（localhost、127.0.0.1）、只跑本模块迁移（8 张表）、config:cache（root:nginx 660 照旧）、cron `/etc/cron.d/jdy2-billing-cost` + `/opt/jdy2/bin/billing-cost-task.sh` + 两把锁、seed、首次同步 | AI 2770 笔、usage 15953 行 → 69 笔、存储 4 笔、动作 232 次；路由 22 条 |
| 10:46–10:56 | 修 3 处（除零、伪造平台头、统一点数上线口径），我自己的 6 个文件逐个比对后替换（旧版在 v1/、v2/） | 越权自测全部符合预期；误报自动关闭 |
| 10:48 | 网关 3 个文件插行（部署前比对：Jdy2GatewayResponseFilter 指纹和计划时不同——R3 在 10:39 改过，插入点没变，按插行处理；R1 的「AI 应用权限」那段在，没动） | 网关测试 33/33；菜单测试和基线一致 |
| 10:48 | vueweb/src 放本页源码 + routes/index.ts 插 2 行（原文件备份在 orig/） | PT 10:57 的前端包已带上本页 |
| 10:53 | cron 第一次自动跑 | 正常（日志 /opt/jdy2/logs/billing-cost.log） |
| 11:02–11:07 | 按协调要求在 `flock /root/jdy2-fe.lock` 里跑 `fe-swap.sh`：以线上 vueweb/src（含 PT、R3 等已同步的改动和本页）为底构建（45 个 VITE_ 键经命名管道传入，不落盘），两次改名切换，755/644 | 入口 index-Dr_B7CIa.js；旧包 dist.prev-cost-20261217-110233；R3 记忆面板（AiStudioDockContext）新旧包都在；R1 的 AI 应用权限门新旧包里都还没有（R1 前端还没进 src，不是本次弄丢的） |

**部署后检查：首页 200、/ai-studio 200**、/login 200、/platform-manage/cost-accounting 200、入口 js 200；dist root:root 755/644。前端锁已释放。

**当前状态**：全部完成，没有半部署。vue-tsc 全量检查里本页文件 0 个错误（全量数字受并行构建影响，没有作为基线）。

## 10. 需要人工核实的单价

| 单价 | 现在用的 | 说明 |
|---|---|---|
| WPS 在线文档 | 0.10 元/次 | 合同价没拿到；按年 / 按人收费就改成固定成本 |
| 隐患识别接口 | 0.10 元/张 | 供应商价没核实 |
| 短信宝 | 0.07 元/条 | 看充值档位（product/33 写的是 0.05–0.08） |
| deepseek-chat（旧名） | 按 Flash 价 | 假设旧名已指向 Flash |
| Kimi K3 | 按 K3.1 Pro 价 | 官网没单独价 |
| GLM-5.3 / 5.3-flash / 5.3-flashx、Qwen3.8 Max、豆包 Seed 2.1 Pro | 估算价 | 只在写死系统（hardsys）里用，平台承担 |
| 官网 AI 起稿 / 改写 | 0.10 / 0.01 元/次 | site-service 没记词元，按次估 |
| 存储 | 0.35 元/G·月 | 服务器硬盘 + 备份折算 |
| 固定成本 | 服务器 3,300、CDN 230、杂项 100 元/月 | 按 5 台服务器和 CDN 套餐估，请按实际账单改 |
| OCR | 0.15 元/次 | 每月 1,000 次免费额度没扣；买资源包后要改 |
| 兜底（没定价的模型） | 按 Kimi K3.1 Pro 价 | 出现新模型会报「没有单价」预警 |

改法：页面「单价配置」→「改价」，填从哪天起、来源，关掉「还没核实」。

## 11. 复测问题修复（2026-12-17，见 成本核算器复测-20261217.md）

| 问题 | 怎么改的 | 状态 |
|---|---|---|
| P2 补单价后 priced 不更新、「没有单价」不消 | recomputeRate 对所有来源按「那天有没有生效的价」重新判定（AI 仍看模型有没有自己的价）；保存单价后把重算到的每个月都重新查预警，「没有单价」自动关；非模型的预警文案改成「成本先记 0」 | 已测 |
| P3 幂等键依赖自报服务名 | 改成全局键 `evt:<key>`；服务身份按专用口令 | 已测 |
| P3 上报口约束、单独口令 | 见 §3：企业必须存在、时间窗、数量上限、每服务一把口令 | 已测 |
| P3 同一生效日再保存 | 定口径：同一天 = 修正那一版，不同天 = 新加一版；文档和页面说明已统一 | — |
| month=2026-13 | 月份只认 01–12，接口 422 | 已测 |
| 账本行删除后明细残留 | 每次同步对最近 40 天对账：AI 账本、计量账本里没了的行，明细删掉；按天合并的计量行按账本重新加总；明细删光的「动作」也删 | 已测 |
| 总览不收费企业像亏本 | 「最费钱的企业」拆成收费企业、不收费企业两张表，后者注明「成本由平台承担，不算亏本」 | 前端 |
| GLM 缓存命中按全价 | **没改**：原因在 ai-service 的 TokenUsage 不认智谱的 `prompt_tokens_details.cached_tokens`，账本里命中数就是 0，billing 这边没法知道。那个数也被 ai-service/app/Billing/Points 用来算扣点，改了会改变客户扣点，属于统一点数同事的范围，需要他们一起改（一行：`?? $usage['prompt_tokens_details']['cached_tokens']`）。改了以后这边不用动，自动按命中价算 | 交给 PT |

后端已部署开发服（12-17 晚，8 个本模块文件，旧版在 /root/jdy2-preCOST-20261217-224352/v3/，rollback.sh 已含新中间件）：本模块用例 11 个 191 个断言在线上代码树、本地代码树都通过；线上实测月份 13 → 422、上报口用公共内部口令 / 拿内部口令当上报口令 → 403、越权自测同前；首次对账删掉 1 笔已删账本行的残留明细。前端（总览拆收费 / 不收费、单价页口径说明）走 flock 锁构建，结果见下一行。

- 开发服 overlay 补齐（协调核对）：`/opt/jdy2/overlay/newcube/backend` 的 3 个网关文件补上本模块的插行（R1 那段原样在）；`/opt/jdy2/overlay/vueweb/src` 放入本页源码、`/opt/jdy2/overlay/patches.d/99q-cost-accounting-fe.mjs`。原件备份在 orig/srv-overlay/，rollback.sh 已同步。
- 前端：源码已同步到 /opt/jdy2/vueweb/src（之后任何人构建都会带上）；`flock /root/jdy2-fe.lock bash /root/jdy2-preCOST-20261217-224352/fe-swap.sh` 已在排队（日志 fe-swap2.log）。如果我被叫停：这个排队任务会自己跑完（失败会自动换回旧包），看日志有没有 FE-OK 即可。
- 前端已切换（11:37–11:42 EST，flock 锁内）：入口 index-bNBY4Ew3.js，旧包 dist.prev-cost-20261217-113750；R3 记忆面板、R1 AI 应用权限门（aiInsightReport / Jdy2AiAppGate）新旧包都在。**部署后检查：首页 200、/ai-studio 200**、/login 200、本页 200、入口 js 200；dist root 755/644。复测修复全部完成，没有半部署。
