# F 包交接单：前端 · 平台端费用页面（2026-12-07）

## 1. 做了什么（文件清单）

全部是新文件，没改任何已有文件（上游改动只在 76 补丁里，锚点插入）。

| 文件 | 内容 |
|---|---|
| `overlay/vueweb/src/views/platform-manage/billing-plans/index.vue` | 套餐与价格：三个标签「版本 / 价格 / 资源包」。版本列表 + 「配额对比」矩阵（行 = 计量项、列 = 版本，-1 显示「不限」）；版本编辑对话框（名称、售卖、试用天数、排序、每个计量项上限 + 「不限」开关、功能开关）。价格（SKU）以元输入、按分提交。资源包编辑（计量项、数量、价格、有效期月数 0 = 跟随主套餐、最低版本）。页面顶部和编辑框都写明「保存 = 生成新模板版本，已售订阅不受影响」。 |
| `.../billing-meters/index.vue` | 计量项：统计卡（总数 / 已开拦截 / 按量计价）、名称或编码搜索、按类型筛选；表格里直接切「拦截」（enforce，二次确认）；编辑对话框改名称、超额单价、单位成本（元，最多 6 位小数，按微元提交；非 FLOW 类单价置灰并传 null），显示毛利率。 |
| `.../billing-companies/index.vue` | 企业费用：关键字搜索 + 分页列表（版本、状态、到期、现金 / 赠送金 / 冻结、余额续用、免检标记）；详情抽屉（版本 / 到期 / 余额卡片；用量进度条 80% 黄 100% 红；功能开关；赠送与资源包；基本信息）；「指派版本」（含不对外售卖的 INTERNAL，选 INTERNAL 自动勾「永不过期」，过期日传 null；必填原因）；「赠送额度」（FLOW / STOCK 计量项 + 数量 + 有效期 + 原因）。 |
| `.../billing-finance/index.vue` | 财务审核：四个标签「调账 / 后台入账 / 对公转账 / 退款」，标签上挂待审核数角标；状态筛选「待审核 / 已通过 / 已驳回 / 全部」；发起调账（现金或赠送金、增加或减少、赠送金可设到期）、发起后台入账（ADMIN_CREDIT，凭证说明）、发起退款（只退现金，可填原充值单号）；对公转账「查看回单」（图片大图预览，其它新窗口；地址过 `jdy2IsSafeUrl` 白名单）、「入账」（按实际到账金额，默认等于申请金额）、「驳回」（必填原因）。 |
| `.../billing-finance/components/review-table.vue` | 双人审核通用表格（调账 / 入账 / 退款共用）：发起人 = 当前登录人（`useAuthStore().userInfo.userId` 与 `initiator_id` 字符串比较）时「通过」置灰，悬停提示「发起人不能审批自己的申请」；显示发起人、审核人、时间、驳回原因、待审核 / 已通过 / 已驳回标签。驳回不限制（发起人可自己驳回 = 撤回）。 |
| `.../billing-finance/components/company-picker.vue` | 远程搜索选企业（下拉里带 ID 和现金余额，减少选错企业）。 |
| `.../billing-reports/index.vue` | 报表与对账：四个标签。收入（日期区间、按天 / 按月，统计卡 + 柱线图 + 按类型表）；用量排行（月份 + 计量项，横向柱图前 15 + 表格前 50）；成本毛利（月份，合计卡 + 按计量项表，毛利为负标红）；对账告警（未处理 / 已处理 / 全部，最近对账时间，平 / 不平提示）。 |
| `.../billing-reports/components/report-chart.vue` | 图表薄封装，用项目已有的 `@/hooks/common/echarts`（useEcharts，自带主题 / 暗色 / 自适应），不引新包。 |
| `overlay/vueweb/src/service/api/billing-admin.ts` | §5.4 全部接口（`/api/v1/billing/admin/*`）；拆 `{code,message,data}` 信封；列表统一成 `{items,total}`（后端直接回数组也认）；金额换算（分↔元、微元↔元）、展示函数和字典（版本 / 周期 / 计量类型 / 功能开关 / 状态）只在这一个文件里。用默认 axios 实例（已挂 jdy2-axios-401 兜底），错误提示走 `jdy2ErrorMessage`。 |
| `overlay/vueweb/src/typings/billing-admin.d.ts` | `Api.BillingAdmin.*` 全部数据形状（见第 4 节，A 包按这个返回即可）。 |
| `overlay/patches.d/76-billing-platform.mjs` | 锚点补丁（幂等）：①`src/views/platform-manage/routes.ts` 加 5 条 meta（`localIcon` + `requiresServerMenu: true`，与同目录其它平台页一致）；②`src/locales/langs/zh-cn.ts`、`en-us.ts` 加 5 个路由标题（i18nKey 走默认 `route.<routeKey>`，和同目录其它平台页一样）。 |

**路由名（elegant 按目录自动生成，D 包菜单注入用这 5 个 routeKey）：**

| routeKey | 路径 | 标题（i18n） | 建议 localIcon |
|---|---|---|---|
| `platform-manage_billing-plans` | `/platform-manage/billing-plans` | 套餐与价格 | `menu-package-config` |
| `platform-manage_billing-meters` | `/platform-manage/billing-meters` | 计量项 | `menu-system-manage` |
| `platform-manage_billing-companies` | `/platform-manage/billing-companies` | 企业费用 | `menu-customer-manage` |
| `platform-manage_billing-finance` | `/platform-manage/billing-finance` | 财务审核 | `menu-enterprise-audit` |
| `platform-manage_billing-reports` | `/platform-manage/billing-reports` | 报表与对账 | `menu-data-factory` |

样式：只用 Element Plus 组件（Card / Table / Tabs / Dialog / Drawer / Form / Tag / Progress / Pagination / ImageViewer）+ 项目已有的 `card-wrapper`、`rgb(var(--primary-color))`、`--el-*` 变量；轻度美化只有页头、统计卡、小节左边线。

## 2. 怎么验证的

本机没有 node，在服务器 `/tmp/jdy2-billing-F/` 里做（已删除）：

1. 把现网 `/opt/jdy2/vueweb`（已叠 overlay、已打补丁的状态）`rsync` 一份到 `/tmp/jdy2-billing-F/vueweb`（排除 node_modules / dist），`node_modules` 软链到 `/opt/jdy2/vueweb/node_modules`。
2. **基线**：未加 F 之前跑 `node node_modules/vue-tsc/bin/vue-tsc.js --noEmit --skipLibCheck` → 168 个错误（全是上游 / 既有问题，见第 3 节第 1 条）。
3. 把 F 的 overlay 文件 rsync 进去，跑 `node overlay/patch-upstream.mjs --vueweb vueweb`：76 打上 3 处（routes.ts、zh-cn.ts、en-us.ts），其余 99 处「已打过」；**再跑一次：新打 0 处、已打过 102 处**（幂等）。另在本地干净上游 `upstream/vueweb` 上核对 3 个锚点各恰好出现 1 次。
4. `vite build`（`VITE_BUILD_OUT_DIR=dist.f`）→ `Build successful`；elegant 重新生成的 `src/router/elegant/routes.ts` 里有 5 个 `platform-manage_billing-*` 路由，`components/**` 没有变成路由；产物里有 `billing-admin-*.js`。
5. 加 F 之后再跑 vue-tsc → **168 个错误，与基线逐条比对（去掉行号）没有新增；F 的 11 个文件 0 个错误**（第一次跑出 7 个 F 自己的类型错误，已修掉后重跑）。修完后又 `vite build` 一次，通过。
6. 没有对真接口联调（A 包的 billing-service 还没有）；没有在浏览器里点过。

## 3. 与契约不一致的地方及理由

1. **`vue-tsc --noEmit` 全项目本来就不过**：在服务器现有 `/opt/jdy2/vueweb` 副本上（加 F 之前）跑，基线就有 168 个错误（上游自身：locale 缺键、`router/elegant/routes.ts` 类型、`@vitejs/plugin-legacy` 缺类型声明等），不是 F 能修的范围。改按「F 的文件 0 个错误、全项目不比基线多一个错误」验收，结果见第 2 节。
2. 契约 §5.4 只列了调账的 `POST` 和 `approve`、后台入账的 `POST`，但「待审核 / 已通过 / 已驳回」要能列出来、要能驳回。F 按最小补全约定了这些路径（见第 4 节第 1 条），需要 A 实现。
3. `PUT /admin/editions|skus|packs|meters` 契约写的是集合路径。F 照字面用 `PUT 集合路径`，请求体里带 `code`（计量项带 `key`）作为主键，后端按编码 upsert、生成新模板版本。没用 `PUT /admin/editions/{code}`。
4. 对公转账的审核契约没写要双人（发起方是企业，不是平台管理员），F 没对它做「自己不能审」的限制；「入账」时允许改成实际到账金额（以银行流水为准），请求体 `{amount_cents, remark}`。
5. 契约里平台端 5 个页面的中文名用 09 §12：套餐与价格、计量项、企业费用、财务审核、报表与对账。D 包现有 `InjectBillingPlatformMenu.php` 里写的是「企业订阅」「收入报表」，与 F 的路由标题不一致（见第 4 节）。

## 4. 需要别的包配合

**A（billing-service）—— 返回形状按 `overlay/vueweb/src/typings/billing-admin.d.ts`：**

1. 补这些接口（契约没列全，页面要用）：
   - `GET /admin/wallet-adjustments?status=PENDING|APPROVED|REJECTED&page=&per_page=`、`POST /admin/wallet-adjustments/{id}/reject {reason}`；
   - `GET /admin/credits?status=...`、`POST /admin/credits/{id}/approve`、`POST /admin/credits/{id}/reject {reason}`；
   - `POST /admin/refunds/{id}/reject {reason}`；`GET /admin/refunds?status=...`；
   - `GET /admin/transfers?status=PENDING_REVIEW|APPROVED|REJECTED`（「待审核」= 企业已上传回单 `PENDING_REVIEW`，页面也认 `PENDING`）；`approve` 请求体 `{amount_cents, remark?}`，`reject` 请求体 `{reason}`。
2. 双人审核单据都要带 `initiator_id`（与 `/auth/me` 的 `user_id` 同一个值）、`initiator_name`、`approver_id/approver_name`、`reviewed_at`、`reject_reason`、`company_name`；后端照契约拒绝「发起人 = 审批人」（前端只是置灰）。
3. 调账请求体 `{company_id, account: CASH|GIFT, amount_cents（正加负减）, reason, gift_expires_at?}`；后台入账 `{company_id, amount_cents, reason, voucher?}`；退款 `{company_id, amount_cents, reason, order_no?}`。
4. 指派版本 `{edition_code, expires_at: 'YYYY-MM-DD' | null（永不过期）, reason}`；赠送 `{meter, qty, expires_at: 'YYYY-MM-DD', reason}`。
5. 计量项保存 `{key, name, unit_price_micros|null, unit_cost_micros|null, enforce}`；版本保存 `{code, name, sellable, trial_days, sort_order, description, meters:{key:limit}, features:{key:0|1}}`；SKU `{code, edition_code, cycle: MONTH|YEAR|FOREVER, price_cents, enabled}`；资源包 `{code, name, meter, qty, price_cents, validity_months|null, min_edition, enabled}`。
6. 对公转账回单：请给 `receipt_url`（平台管理员能直接打开的地址）。只给 `receipt_file_id` 时前端用 `/api/v1/oss/files/{id}/raw` 取，但那是企业的文件，平台管理员很可能取不到（oss 按企业隔离）。
7. 报表：`/reports/revenue?from&to&group_by=day|month` → `{total_cents, recharge_cents, refund_cents, orders, series:[{date, revenue_cents, recharge_cents, refund_cents}], by_type?}`；`/reports/usage?month=YYYY-MM&meter=&limit=` → 列表 `{company_id, company_name, meter, qty, overage_cents}`；`/reports/cost?month=` → 列表 `{meter, name, unit, qty, revenue_cents, cost_cents, margin_cents?}`；`/reconcile?status=OPEN|RESOLVED` → `{last_run_at, ok, items:[{id, company_id, company_name, check, expected, actual, diff, status, message, created_at}]}`。
8. 列表统一 `{items, total}`（直接回数组也能用，但分页总数会不准）。企业详情 `meters` 用和 §5.2 权益快照一样的 `{key:{type, limit, used, unit, name?}}`。

**D（网关）：**

1. `InjectBillingPlatformMenu.php` 的菜单项请把 `icon: 'mdi:*'` 换成 `localIcon`（上表建议值）：前端 `resolveLocalMenuIcon` 只认 `localIcon` 和一张固定的 iconify 映射表，`mdi:*` 不在表里，现在会全部显示成默认图标。
2. 菜单标题与页面标题对齐：「企业订阅」→「企业费用」、「收入报表」→「报表与对账」（09 §12）；或者菜单项直接给 `i18nKey: 'route.<routeKey>'`，标题跟 76 补丁里的 locale 走。

## 5. 已知问题

1. A 包还没落地，页面没有对真接口联调过；字段名以第 4 节为准，对不上时页面会显示「-」而不会报错，但按钮请求会失败。
2. 双人审核判断依赖 `initiator_id` 与前端 `userInfo.userId` 是同一套 ID（users-service 的 user_id）；不是的话「通过」不会置灰，但后端仍会拒绝。
3. 「待审核」角标每次进页面、每次操作后各类各请求一次（`per_page=1`），4 个小请求；没有轮询。
4. 报表图表在数据为空时显示空状态；日期区间没有上限，跨很长时间按天分组可能很密（可切「按月」）。
5. 企业列表的「免检」只看后端给的 `exempt`；后端不给就不显示。
