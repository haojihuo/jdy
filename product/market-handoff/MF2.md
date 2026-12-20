# MF2 交接单：前端伙伴端 + 平台端（第 2 波）

日期：2026-12-07。契约 product/15 §8、§9.1 MF2 行。只改了 MF2 白名单里的文件，全部是新建，没有碰 G / W / MF1 / MH 的文件，也没有执行改变 git 状态的命令。

## 1. 做了什么（文件清单）

共 87 个文件，约 2.2 万行，都在 `overlay/vueweb/src/` 下。

**接口层与类型（6 个）**
- `service/api/market-partner.ts`：伙伴端 `/market/partner/**`。文件里还导出公共请求工具 `MarketApiError / mkGet / mkSend / toMkPaged / toMkList / mkIdemKey`：
  - 回包按 `{code:'OK'}` 拆信封；
  - 4xx/5xx 的 `{code,data}` 统一转成 `MarketApiError`；
  - 不传伙伴 id（契约 §4.3）。
- `service/api/market-admin.ts`：平台端 `/market/admin/**`。
- `service/api/market-settlement.ts`：MH 的 `/billing/partner/*`、`/billing/admin/settlements*`、`/billing/admin/market-refunds*`。
- `typings/market-{partner,admin,settlement}.d.ts`：命名空间 `Api.MarketPartner / MarketAdmin / MarketSettlement`。
  - MH 的字段照 billing 的 present* 方法逐个写。
  - MB / MS2 还没交付，按 M2 / M3 先写；每个对象都留了 `[k: string]: any`。

**共享组件**
- `components/market-seller/**`（11 个，卖家侧伙伴端与平台端共用）：
  - `seller-dict.ts`：各状态机的中文名与颜色、定价字段注册表兜底、8 层、开关名、上架闸门原因、定价码。已并入 MA 的实际状态（订单行、售后 `PARTNER_HANDLING` 等）。
  - `use-seller-error.ts`：处理上架闸门、定价阻断（弹窗）、双人审核、FEATURE_DISABLED、MH 结算码。未交付的接口 404 统一归为 `NOT_READY`。
  - `scan-report.vue` + `scan-hints.ts`：扫描报告，每条显示定位（对象 + JSON 路径 / 文件）和「怎么改」。
    - 已处理总控清单 MK→MF2 一项：打印模板通过 `qrConfigId` 引用「查看单条」二维码时，导出会报 `EXTERNAL_REF`。报告把这种情况置顶为红色提示，写明原因和修复步骤（到打印模板里删掉该二维码组件或改绑其他类型，再重新打包），并关联 `QR_VIEW_SINGLE_SKIPPED`。
  - `price-check-panel.vue`：展示 M2 §4.4 validate 回包：允许区间、建议价、服务费拆解、预计到手、阻断与提示、决定规则 trace。
  - `review-stages.vue`：审核进度条（机审 → 试装 → 升级演练 → 查重 → 人审 → 签名）。
  - 其余：`seller-status-tag.vue`、`money-input.vue`（输入是元，v-model 存分）、`feature-off.vue`、`seller.scss`、`index.ts`。
- `components/tenant-diff/**`（8 个）：从 G 的 `views/service-provider/delegation-review/modules/` 复制抽取（MZ11），G 的文件没改。
  - 组件与类型：`TenantDiff`（对象树 + 详情）、`DiffTree`、`DiffNodeDetail`、`DiffValueCell`，类型在 `types.ts`。
  - props：`{diff:{tree}, loadDetail?, height?}`，另有 `select` 事件和 `#detail-extra` 插槽。
  - 委托专用的「逐对象审核意见」「删除字段处理」没有带过来。

**伙伴端页面（合作伙伴中心，8 个 routeKey，32 个文件）**
- `views/partner-center/market-works/`：作品与上架。
  - 概况、配额与闸门；作品库与来源；从委托作品导入（C10）；新建作品。
  - 打包向导：勾对象 → 角色归并 → 可本地化选项 → 外链声明 → 打包（每 1.5 秒轮询）→ 扫描报告（有阻断项时不能继续）→ 小 / 大版本预估 → 建版本 → 提审。
  - 版本与审核进度：驳回定位、修改并重提、撤回、与上一版的差异（TenantDiff）。
  - 沙箱作品显示客户同意状态，可重新请求同意。
- `views/partner-center/market-work-editor/`（隐藏页，`?id=`）：商品资料编辑器。
  - 字段：标题、副标题、白名单类目、标签 ≤ 5、截图 ≥ 3、说明、支持承诺、售后天数、知识产权声明、上架角色、参与策展与底价、联合组合、限时上下架、AI 生成标识。
  - 操作：保存草稿、预览链接、派生新商品；离开时有未保存提示。
- `views/partner-center/market-products/`：商品管理。
  - 商品：在售与全部商品、价格待调整倒计时、配额、上下架与限时。
  - 规格与价格：SKU 编辑时 300ms 防抖实时校验价格；促销可排期、可提前结束；划线价不能自填（K10）。
  - 组合：同服务商组合（三条硬线）；联合组合（我发起的 / 邀请我的，比例合计 100%，同意须伙伴管理员，退出后暂停 14 天）；参与平台策展。
  - 评价与问答：回复、追评再回复、申诉、问答 48 小时倒计时。
  - 数据。
  - 团队角色：sales 只能看评价问答，engineer 只读。
- `views/partner-center/market-pricing/`：定价助手。
  - 我的规则：按 A–L 分组，显示人话、来源层、是否锁定。
  - 试算器：允许区间、建议价、预计到手、决定规则。
  - 价格待调整（可一键按建议价调整）、改价额度、同类参考（P25 / P50 / P75 与分布）。
- `views/partner-center/market-sales/`：订单与结算。
  - 待结算货款汇总；销售订单（买家脱敏）。
  - 服务履约：48 小时接单、提交里程碑交付、跳委托单。
  - 售后处理：提示「退款需平台审核一次」。
  - 结算明细。
  - 结算单：确认、按行异议、上传采购发票、转预存款 / 补保证金（只能在已验票的单上做，不可转回现金）。
  - 付款记录、应付平台款。
  - 用词照 M2 §5.1。
- `views/partner-center/market-quotes/`：询价报价，报价后生成专属 SKU，也可婉拒。
- `views/partner-center/market-promotion/`：推广位。可申请，付款走已上线的 `billing-checkout.vue`（只读引用）；可看效果、可取消。
- `views/partner-center/market-apply/`：申请上架资格。显示资格闸门清单；申请只开放软件类（K1）；可存草稿、提交。

**平台端页面（平台管理 → 应用市场，18 个 routeKey，37 个文件）**
- `market-reviews/`：上架审核工作台。
  - 队列：按 SLA 排序、可认领。
  - 详情：审核进度、机审报告、试装步骤 / 截图 / 日志、与上一版差异、相似商品（≥ 0.85 转人工、≥ 0.95 疑似重复）、定价校验、作品同意记录与包哈希。
  - 操作：通过、驳回（标准原因 + 定位到机审条目）、转复核。
  - **「进审核沙箱」不渲染**，代码里有注释。
- `market-price-rules/`：定价规则。
  - 三栏布局：8 层树带冲突红点；规则列表；编辑器按字段注册表 A–L 动态渲染。
  - 限制：只有 L0 / L1 有锁开关；G 类字段只能在 L0 设；LC 只能设 F 组和佣金；L6 要写原因、有效期 ≤ 180 天、指定商品。
  - 一致性校验即时生效。
  - 操作：保存草稿、提交审批（双人）、影响面、版本字段级对比、回滚（双人）、停用。
  - 另有试算器、伙伴视角预览、特批队列、双人待办（本人发起的单不出「通过」按钮）。
- `market-bundles/`：策展组合与补贴。策展组合编辑走 MA 的商品接口（BUNDLE + CURATED）；联合组合协议审核；补贴（双人）。
- `market-products/`：市场商品。
  - 自营：建档、编辑、SKU（按 C4 提示可选的安装模式）、状态流转、从系统一键打包。
  - 强制下架、召回、强制安全更新，都是双人。
- `market-categories/`：前台 / 后台类目、标签、税目。
- `market-slots/`：首页坑位、专题、付费推广位审核。
- `market-orders/`：订单、服务工单监管、授权查询与补发 / 撤销（双人）、双人待办。
- `market-after-sales/`：售后与仲裁、先行赔付（K5，双人）。
- `market-feedback/`：评价、问答、申诉、举报。
- `market-search/`：搜索词、无结果词、需求热词、同义词、排序权重（推广加权 ≤ 15%）。
- `market-promo/`：限时折扣、组合活动、券 / 满减 / 加价购。
- `market-installs/`：安装任务、review 通道（只读）、残留。
- `market-supervision/`：伙伴看板、风险雷达、处罚建议。确认后跳伙伴投诉 / 伙伴列表处理，系统只出建议。
- `market-applications/`：自助申请审核与白名单。
- `market-quotes/`：询价报价监管。
- `market-marketplace/`：撮合制。开关关闭时整页只读，并说明 MZ3。
- `market-reports/`：概览、漏斗、日趋势、排行，用 Element 组件，没有引新图表库。
- `billing-settlements/`：伙伴结算。
  - 结算单：生成复核（默认只预览，第二次确认后才出单）、验票。
  - 付款与操作单：付款发起；操作单审批（付款必须录流水号，发起人 ≠ 审批人）。
  - 明细异议裁定：KEEP 单人；VOID / ADJUST 双人。
  - 调账、欠款（扣保证金双人；出应付平台款，返回 `DEPOSIT_FIRST` 时给提示）、确认收款、对账差异。
  - 市场退款审批：显示原路构成；驳回必须写原因；不能审批自己发起的退款。

通用做法：
- 开关关闭（`FEATURE_DISABLED`）或接口未就绪（404）时，页面显示 `SellerFeatureOff` 占位，不白屏、不报红。
- 跳转一律用路径字符串，不用路由 name：生成的 RouteKey 类型要等 vite 重新生成。

## 2. 怎么验证的

服务器 `/tmp/jdy2-mkt-MF2/` 准备步骤：
1. 复制 `/opt/jdy2/vueweb`，不含 node_modules 和 dist。
2. 叠上本地 `overlay/vueweb/src` 的全部文件（包括其他包当前的 overlay）。
3. 跑 `node overlay/patch-upstream.mjs --vueweb`：新打 16 处，其余已打过。
4. 软链 `/opt/jdy2/vueweb/node_modules`。

| 检查 | 结果 |
|---|---|
| `vue-tsc --noEmit --skipLibCheck`，基线（不含 MF2 文件） | 168 个错误，其中 src 167 |
| 同上，叠入 MF2 全部 87 个文件 | 168，其中 src 167。和基线逐条 diff 为空，**MF2 新增 0 个**；MF2 文件里 0 个 |
| `vite build --mode prod` | 成功（Build successful，无 `error during build`）。elegant-router 生成了 MF2 的全部 26 个路由，dist 里有 market 的分包 |

各分支开发时也分别在独立副本 `f1`–`f6` 自检过。`/tmp/jdy2-mkt-MF2` 已整体删除；`/opt`、`/etc` 没有改动，也没有重启任何服务。本轮没有在浏览器里点过页面：MB / MS2 未交付，没有真数据。

## 3. 与契约不一致的地方及理由

1. **错误处理用自己的 `useSellerError`，没有用 MF1 的 `useMarketError`。**
   - MF1 与本包同时开发，开工时 `components/market/**` 还没交付。
   - 卖家侧还要处理企业端用不到的码：上架闸门、定价阻断、双人审核、MH 结算码。
   - billing 额度码仍交给已上线的 `billing-quota-dialog`（经 billing-guard）；伙伴码文案复用 `use-partner-error`，都是只读引用。
   - MF1 交付后是否合并，由总控决定。
2. **路由 meta 不在 MF2 白名单内。**
   - 契约规定 MF2 各页的 meta（标题、图标、`requiresServerMenu`、隐藏页 `activeMenu`）集中写在 MF1 的 `components/market/market-routes.ts`，本包没有写。
   - 在 MF1 补上之前，elegant-router 只生成默认标题，页面可以打开，但没有 `requiresServerMenu` 准入。
3. **tenant-diff 只抽取了对比视图。**
   - 委托发布专用的「逐对象审核意见」和「删除字段处理选择」留在 G 页面。
   - 按 MZ11，G 页面改为引用共享组件的事，等 W1 交付后由总控另派。
4. **MB / MS2 的接口路径和字段由前端先定**（M3 §9.2 没写到的部分）。完整清单见第 4 节，对方实际不同时只需改 `service/api/market-*.ts`。
5. **平台端的「双人待办」按 kind / action 前缀过滤。**
   - MA 的 `mkt_dual_reviews` 用 `action` 字段，页面 `kind` / `action` 都认。
   - 定价相关看 `PRICE*`，组合看 `CURATED* / BUNDLE*`，撮合看 `*MARKETPLACE*`，商品看 `PRODUCT_* / RELEASE_*`。这些前缀是假设的，MB / MS2 定名时要对齐。

## 4. 需要别的包配合

**MF1**
- 在 `components/market/market-routes.ts` 写全 §8 中 MF2 的 26 个 routeKey 的 meta：
  - 除隐藏页外都加 `requiresServerMenu`；
  - `partner-center_market-work-editor` 设 `hideInMenu` + `activeMenu: 'partner-center_market-works'`。
- 升级预览请用 `import { TenantDiff } from '@/components/tenant-diff'`，props 见第 1 节。

**MB（按 `market-partner.ts` / `market-admin.ts` 的路径实现，或告诉总控改前端）**
- 伙伴端：
  - 统计与选项：`stats?scope=overview` 要回 `listings_used/limit, bundles_*, joint_*, whitelisted, gate_reason, listing_roles, team_roles`（团队角色用大写编码）。另有 `hot-terms`、`products/options`（`{categories,tags}`），以及企业端 `GET /market/categories`。
  - 作品：`works`（列表、详情、新建）、`works/import-delegation`、`works/{id}/request-consent`。
  - 商品：`products/{id}/status|schedule|derive|preview|skus|promos|promos/{pid}/end`。
  - 打包：`products/{id}/build-scope`、`build`、`builds/{id}`（`status`、`progress`、`reports{lint,leak,pii,content}` 或 `report[]`）。
  - 版本：`versions[/{vid}][/submit|withdraw|diff]`、`versions/estimate`（`{is_major, diff_score, reason}`）；版本带 `stages[{key,status,issues}]`、`reject_reason`、`reject_locate`。
  - 组合：`bundles[?kind=SAME_OWNER|CURATED]`、`bundles/check`（回 `allocations`）。
  - 定价：`pricing/{validate,policy,needs-adjust,apply-suggested,change-quota,reference}`。
  - 评价问答：`reviews[/{id}/reply|appeal]`、`reviews/questions[/{id}/answer]`。
- 平台端：
  - 审核：`reviews[/{id}][/claim|approve|reject|escalate|diff|diff/node?key=]`；驳回体为 `{reason_code, reason, locate[]}`。
  - 定价规则：`price-rules/{fields, simulate, partner-preview, exceptions}`、`price-rules/{id}/{submit,retire,impact,versions,diff,rollback}`；规则带 `conflict`、`inherited`。
  - 坑位与专题：`slots`、`topics`。
  - 商品：`products/from-system`、`products/{id}/releases/{vid}/security`。
  - 反馈：`feedback/{reviews|questions|appeals|reports}[/{id}/{act}]`。
  - 搜索：`search/{terms,misses,hot-terms,synonyms,rank-weights}`。
  - 监管：`supervision/{partners,radar}[/{id}/confirm|dismiss]`。
  - 上架：`listing/whitelist`、`listing/bundles/{id}/subsidy`。

**MS2**
- 伙伴端：
  - `service-orders[/{id}/accept|decline|milestones/{no}/submit]`：工单带 `accept_due_at`、`delegation_id`、`pricing_mode`、`milestones[]`。
  - `joint-bundles[/{id}/consent|reject|exit|submit|invite]`：列表参数 `scope=mine|invited`。
  - `quotes[/{id}/offer|decline]`。
  - `promotions[/slots|/{id}/cancel]`：申请返回 `order_no` 或 `cashier`。
  - `apply[/submit]`：没有申请时 GET 返回 null。
  - `marketplace`。
- 平台端：`services/{id}/{act}`、`joint-bundles/{id}/approve|reject|suspend`、`promotions/{id}/approve|reject|offline`、`applications/{id}/approve|reject`、`quotes/{id}/close|flag`、`marketplace[/onboarding|/switches]`。

**MA**
- 管理端订单列表加 `from` / `to` 日期过滤（现在由前端过滤当前页）。
- 报表 ranking 返回 `label`（现在只有 key，页面只能显示 id）。
- 双人审核 `kind` 名与上面的前缀对齐。

**MI**
- `/internal/installer/market/tasks|residuals|retry` 未就绪；就绪前安装任务页显示「准备中」。
- 任务字段按 `Task::brief` 读（id/kind/lane/status/progress/error），review 通道过滤用 `lane=review`，残留状态用 `OPEN/RESOLVED`。
- 审核任务最好带上 `product_id` / `version_id`。

**MH**：字段照代码写。退款审批页依赖 `reason_kind / after_sale_no / market_order_no / to.*`，`issueReceivable` 依赖错误码 `DEPOSIT_FIRST`，都已核对一致，无需改动。

**W1 / 总控**：W1 交付后另派一个小包，把 G 的 `delegation-review` 改为引用 `components/tenant-diff`（MZ11）。

**MG**：菜单白名单已覆盖 MF2 全部 routeKey（`InjectMarketMenus`），无需改。

## 5. 已知问题

- MB / MS2 未交付，伙伴端大部分页面和平台审核、定价规则等页面现在只会显示「准备中」占位。字段名以第 4 节为准做联调；页面已对常见的别名做了兜底（例如 `items` / `data`、`kind` / `action`、`page_size` / `per_page`）。
- 没有浏览器实测，交互（打包轮询、收银台、双人审批）要在联调时点一遍。
- 伙伴端结算页的操作权限按 `team_roles` 判断；MB 不返回这个字段时前端不拦，交给 billing 判权限（billing 侧要求企业财务权限，不足时返回 403，页面会给出文案）。
- 推广位申请的预估金额只是展示，以 MS2 建单金额为准。
