# MF1 包交接单：应用市场企业端前端（契约 product/15 §8、§9 MF1 行、§10）

日期：2026-12-07
状态：代码完成，服务器临时目录验证通过（见第 2 节）。**未部署**。

改动范围：
- 只改了 MF1 白名单里的文件。全部是新建，外加一个补丁文件 `overlay/patches.d/79-market-fe.mjs`。
- 没有碰 MF2、WK、AG1/AG2（`views/ai-studio` 只读引用）、手机 H5 的文件。
- 没有执行改变 git 状态的命令。

## 1. 做了什么（文件清单）

共 46 个文件，路径都相对 `overlay/vueweb/src/`。

### 接口与类型

- **`typings/market.d.ts`**：定义 `Api.Market.*`。
  - MA 已交付接口的类型按代码里的返回形状写。
  - MI 已交付：安装、向导、升级预览、卸载的类型按 MI.md 和代码写。
  - MB / MS2 / MK 未交付接口的类型按 M1 / M3 先写，每个回包都留了 `[k: string]: any`。
- **`service/api/market.ts`**：企业端全部接口。
  - 用裸 axios 自己拆 `{code:'OK'}` 信封；code 不是 OK 就抛 `MarketApiError(code, message, data, status)`。
  - 列表统一由 `toPaged` 兜底。
  - 未交付接口的字段差异在这里 normalize，页面不用改。

### 共享组件 `components/market/**`（19 个，MF2 只读复用）

| 文件 | 作用 |
|---|---|
| `market-dict.ts` | 所有枚举的中文和颜色。售后 `REFUND_REVIEW`、订单行 `INSTALL_FAILED` 的自动退款显示「待平台审核」；`SERVICE_PENDING` 显示「待开通」 |
| `market-utils.ts` | 金额文案、SKU 价格（限时价、划线价按 K10）、确认订单入参暂存（sessionStorage，URL 只带短键 `k`）；`toInstallerBindings` / `fromInstallerBindings`：页面绑定形状与 MI 形状互转 |
| `market-features.ts` | 功能开关：菜单 routeKey（cart / quote / service_products）与 MB `home.features` 取并集；同时记录 `viewer.finance` |
| `use-market-error.ts`、`market-error-dialog.vue` | 业务码的中文文案和统一弹窗：授权受限、托管锁、席位、预检失败、已拥有。额度类码交给已上线的 billing「额度不足」对话框。`installMarketAxiosGuard` 是全局拦截器，拦截非市场页面的 MG 闸门码 |
| `market-product-card.vue` | 商品卡片：字段命中、「推广」标、≥3 条评价才显示星级、≥5 家在用才显示在用数、对比勾选 |
| `market-structure-viewer.vue` | 结构可视化，只读 inventory：栏目树、字段表、审批节点链、打印与看板、AI 小工具、部门占位 |
| `market-precheck-card.vue` | 预检，有徽标和明细两种形态。额度项弹「额度不足」对话框，依赖项给「一起买依赖」 |
| `market-bindings-editor.vue` | 角色绑定（安装人或指定成员）+ **部门绑定**：有 MI 向导返回的本企业部门列表时用下拉多选，没有时退回 department-picker；不绑也能装，提示「装好后到待办里补」。`section` 可选 roles / departments，安装向导拆成两步用 |
| `market-license-banner.vue` | 运行时授权横幅（宽限期可关闭、只读、冻结），按钮「去续费」跳到 `my-apps?license=` |
| `market-ai-hint.vue`、`market-home-card.vue`、`market-install-entry.vue` | 由 79 补丁挂到上游页面 |
| `market-purchase-request-dialog.vue` | 申请采购 |
| `market-status-tag.vue` | 状态标签 |
| `market-page.scss` | 页面公共样式 |
| `market-routes.ts` | 契约 §8 全部 routeKey 的 meta，**包括 MF2 的 26 个**，见下文 |
| `index.ts` | 导出入口 |

`market-routes.ts` 的规则：
- 菜单页都加 `requiresServerMenu`。
- 隐藏页设 `hideInMenu` 加 `activeMenu`，指向 MG HIDDEN 表里的父菜单。
- `work-consent` 不设准入。
- MF2 交接单第 4 节要求的 `partner-center_market-work-editor` 也已覆盖。

### 页面 `views/app-market/**`（25 个）

| routeKey | 内容 |
|---|---|
| home | 搜索框与热词、运营坑位、领券条（开关 coupon）、为你推荐、类目宫格、专题、分区、精选组合、优质服务商、「找不到？」三条路 |
| search | 类目（两级）、类型、行业、价格、免费、**我能直接装**、排序、字段命中、分页；对比最多 4 个（`modules/compare-dialog`）；零结果走三条路 |
| detail | 头部和计数；规格与价格、预检徽标；按钮按状态切换（见表下说明）。10 个标签页（见表下说明）；侧栏放服务商卡和两类推荐 |
| topic | 组合专题 |
| checkout | 4 种入参来源 → 确认单 → 下单 → 收银台 → 结果（见表下说明） |
| install | 安装向导，四步加进度（见表下说明） |
| upgrade | 新版本说明；预览三栏（自动合并 / 保留你的改动 / 需要你决定），逐项选择；回包带 `diff.tree` 时嵌 MF2 的 `TenantDiff`。可选「装成新副本」；回滚期内一键回滚；更新服务到期时拦截升级 |
| my-apps | 已购授权（状态筛选）、已装实例、订阅；授权抽屉（见表下说明）；实例操作（见表下说明） |
| orders | 订单列表和详情抽屉，`?no=` 直接打开，MH 的 market_path 也落在这里（见表下说明）；「我的优惠券」页签 |
| after-sales | 列表、详情、发起（`?order=&line=` 自动打开，类型自动推荐，证据走 OSS 上传）；买家操作：已修好、没修好、申请平台介入、撤销；`REFUND_REVIEW` 显示「待平台审核」 |
| services | 服务工单；里程碑验收通过 / 不通过；确认委托范围；开关没开时整页显示「待开通」 |
| purchase-requests | 待我处理（只有财务）：去下单、驳回；我发起的：撤销 |
| cart | 勾选、数量、移除；去下单或申请采购 |
| quotes | 发起询价（`?create=1&product=&title=`）；报价列表；接受报价 → 专属 SKU → 确认订单；关闭询价 |
| favorites | 收藏商品、关注服务商、关键词到货通知 |
| work-consent | C10 作品复用同意：对象清单、同意 / 拒绝，带 package_sha256 |

**detail 页**
- 按钮：免费安装、立即购买、申请采购、免费试用、加入采购清单、试装演示、已拥有去安装、去续费、发起询价、收藏、分享。
- 标签页：介绍、系统结构、流程、打印与看板、工具说明、组合明细（服务子项未开通显示「待开通」）、服务内容、评价、问答、版本记录。

**checkout 页**
- 入参来源：详情、采购清单、采购申请代付、续费 / 升档 / 更新服务。
- 下单前：确认单逐行显示优惠和抵扣；notices / warnings（K4）；安装位置与「付款后立即安装」；预检；优惠券最多 2 张；发票；协议勾选。
- 下单后：0 元单直接完成；有金额 → `BillingCheckout orderNo = cashier.billing_order_no` → 结果页。
- 价格有变：`PRICE_CHANGED`，或 `VALIDATION_FAILED.errors.submit_token`（确认单过期 / 已用过）时自动重新确认并提示。
- 不是财务时（`need_purchase_request`）只给「申请采购」。

**install 页（四步 + 进度，按 MI 交接单 §4 MF1 一节）**
- 向导数据：调 `POST /market/products/{code}/field-match`（MA 透传 MI precheck，回 `{ok, items, wizard}`），「装到哪」一变就重取一次。
1. 装到哪：可选形态取 `wizard.target_kinds`（new_system / into_system / onto_form / tool / bundle），托管安装的系统不能选（`managed_targets`）。挂到已有表单时做字段映射：自动对上的直接用，可以手动改；对不上的勾「自动补建」（`target.add_missing`）。
2. 人员与角色：角色绑安装人或指定成员；选项本地化（可选）。
3. **绑定部门**：`wizard.departments` 里的每个部门占位（`dept:dN`），从 `wizard.company_departments` 里多选本企业部门，也可以不绑；没绑的提示「装好后到待办里补」。包里没有部门占位时跳过这一步。
4. 确认：预检结果加摘要（列出没绑的部门）。

- 提交：`bindings = {"role:x": [{id, name}], "dept:d1": [部门 id…]}`（选「安装人」的角色、没绑的部门不写）；`field_map = {需求键: 目标字段 id}`。
- 第 1 步就能点「全部默认，直接装」：角色全给安装人，部门不绑，字段按自动匹配并自动补建。
- 进度：1.5 秒轮询增量事件，显示子任务和日志。
- 完成后：「接下来要做的事」读 MI 安装结果的 `todo[{kind, key, title}]`（部门待办标「部门」）；「打开并确认交付」调 `confirm`。
- 失败后：可调整重试，或去订单申请安装失败退款（待平台审核）。

**my-apps 页**
- 授权抽屉（`?license=`，MG 的 renew_url 落在这里）：停售转永久副本的说明；席位分配；续费、升档 / 加席位、续更新服务都进确认订单；组合子授权；安装实例；事件记录。
- 实例操作：打开、升级、回滚、修复、角色与部门绑定、卸载。
  - 卸载三种方式（MI 的 uninstall_mode）：`keep` 保留系统和数据（只解除市场管理）；`export_keep_30d` 导出数据后删除；`delete_now` 立即删除（要输入应用名确认）。
  - 导出数据的文案按 MI 实际写：每张表单一个 CSV + 一份配置快照，**不含附件文件**，导出文件保留 30 天（不是 xlsx）。

**orders 页详情抽屉**
- 逐行履约：看安装进度、去安装、查看授权、按行售后。
- 安装失败行提示「待平台审核」。
- 财务能看到金额。
- 去付款调 `payMarketOrder`，再进 `BillingCheckout`。
- 取消订单。

公共模块：
- `modules/zero-paths.vue`：三条路。① 让 AI 生成：用搜索词开 AI 工作台会话。② 找服务商：服务商名录；询价开关开着时可直接发起询价。③ 关键词到货通知。
- `modules/target-picker.vue`：装到哪。
- `modules/task-progress.vue`：任务进度。

### 上游锚点补丁 `overlay/patches.d/79-market-fe.mjs`

marker 前缀是 `jdy2-market: MF1`，共 12 处：

| 文件 | 改动 |
|---|---|
| `router/routes/index.ts` | 引入 `marketRoutePatches`，加在 `...userCenterRoutePatches,` 后面 |
| `layouts/base-layout/index.vue` | `<MarketLicenseBanner />`，放在订阅只读横幅后面 |
| `views/home/index.vue` | `<MarketHomeCard />`，放在「AI 洞察」那一行前面 |
| `views/home/modules/hero-launch.vue`、`views/ai-system/components/create-dialog.vue` | `<MarketAiHint>`：「应用市场已有 N 个现成应用」 |
| `views/basic-settings/cube-system/system-config/list.vue` | 「新建系统」旁加「从应用市场安装」，市场菜单没下发时不显示 |

## 2. 怎么验证的

全部在服务器的 `/tmp/jdy2-mkt-MF1/` 里做，没有改 /opt、/etc，没有重启服务，没有写在线库，没有跑 server/*.sh。验证完已删除这个目录。

1. 拷贝 `/opt/jdy2/vueweb`（去掉 node_modules / dist），叠加本地 `overlay/vueweb/src`。
2. 补丁：`node overlay/patch-upstream.mjs --vueweb …` 跑了两遍。
   - 第一遍：`新打 28 处，已打过 258 处`，退出码 0。79 的 12 处全部打上，6 个文件各有 2 个 MF1 marker。
   - 第二遍：`新打 0 处，已打过 286 处`，退出码 0，幂等。
3. 软链 `/opt/jdy2/vueweb/node_modules`，再跑 `vite build` 和 `vue-tsc --noEmit`：结果见第 2.1 节。
4. 页面没有在浏览器里实际打开：服务器上 MB / MS2 还没交付，MI 已交付但未部署，原型 mock 也没有市场接口。

### 2.1 构建与类型检查结果

这一轮已含 MI / MF2 对齐的改动。

- `npx vite build`：`Build successful`，build_exit=0。
- `vue-tsc --noEmit -p tsconfig.json`：默认堆会 OOM（exit 134），所以加了 `NODE_OPTIONS=--max-old-space-size=8192`。
  - src 下共 170 条错误，等于基线 170。
  - MF1 文件（views/app-market、components/market、api/market.ts、typings/market.d.ts）0 条。
  - 第一次跑出过 4 条 MF1 错误，已修：
    - ElTimelineItem 不支持 `size="small"`，3 处，已去掉。
    - 绑定编辑器 `pickMembers` 参数类型。
  - 修完后 build 没再跑一遍：改动只是删一个属性、改一个参数类型。

## 3. 与契约不一致

1. **优惠券没有独立页面。**
   - §8 没有优惠券的 routeKey。
   - 现在的做法：「我的优惠券」是 orders 的一个页签，首页有领券条，确认订单里可以选券。
2. **功能开关前端拿不到全集。**
   - 只有 cart / quote / service_products 三个开关能从菜单推断出来。
   - 其余开关（subscription、coupon、qa、trial_demo）要靠 MB 的 `GET /market/home` 回 `features`；没回时按「关」处理，入口隐藏。
3. **自动续费只能看，不能改。** MA 没有开关接口，页面只显示 `auto_renew` 的状态。
4. **「服务商名录」不支持关键词。**
   - 「找服务商」只能跳到服务商名录首页，因为名录页不读 `?keyword`（G 包的页面，MF1 不能改）。
   - 询价开关开着时改走「发起询价」，会把关键词带过去。
5. **金额计算全部在服务端。** 前端不算价。价格筛选按元输入、按分传给接口。

## 4. 需要别的包配合

**MB（按 `service/api/market.ts` 的路径和字段实现，或告诉总控改前端）**

首页、分类、搜索、专题、推荐：
- `GET /market/home`：`features{}`、`viewer{finance}`、`banners[{id,title,subtitle,image,link}]`、`recommend[]`、`categories[{id,name,icon,product_count,children}]`、`topics[{id,title,subtitle,cover}]`、`sections[{key,title,items}]`、`bundles[]`、`partners[{subject_id,name,logo,tags,products_count}]`。
- `GET /market/categories`。
- `GET /market/search`
  - 参数：`q, cat, type, industry, free, installable, price_min, price_max（分）, partner, sort（composite|sales|newest|rating|price_asc|price_desc）, page, per_page`。
  - 回包：`{items, total, miss}`。
  - 卡片字段：`code, title, subtitle, icon, product_type, template_subtype, bundle_kind, owner_partner_id, partner_name, self_run, price_from_cents, flash_price_cents, pricing_mode, rating, rating_count, install_count, promoted, hits[{term,where}]`。
- `GET /market/topics/{id}`：`{title, subtitle, cover, body, items, sections[{title,body,items}]}`。
- `GET /market/recommend?scene=home|similar|also_bought|my_systems&code&limit`。

评价与问答：
- 评价：
  - `GET /market/reviews?product_code&sort=newest|useful`，回包带 `summary{rating,count,dims}` 和 `can_review`；每条带 `company_label, used_days, industry, reply, append, useful_count, mine`。
  - `POST reviews`（`rating, dims{fit,ease,service}, content`）。
  - `POST reviews/{id}/append`、`POST reviews/{id}/useful`。
- 问答：
  - `GET/POST /market/qa`（`product_code, question`）；每条带 `can_answer`，回答带 `by_owner`。
  - `POST qa/{id}/answers`。

收藏与通知：
- `GET/POST/DELETE /market/notify-me`，kind 取 `PRODUCT_FAVORITE` / `PARTNER_FOLLOW` / `KEYWORD`。
- 收藏项带 `product`（卡片形状）、`title`、`hit_count`。

详情页需要的补充字段：
- 详情接口（MA show）或 MB 补 `partner{name, subject_id}`、`rating`、`rating_count`、`install_count`。
- 没有这些字段时：出品方显示「服务商」，评分显示「评价不足」。

**MS2**
- 服务工单：
  - `GET /market/services`、`GET /market/services/{id}`：milestones 带 `status, amount_cents, due_at, auto_accept_at, deliverables`；需要确认委托范围时带 `scope_pending` 或 `delegation_status=DRAFT`。
  - `POST services/{id}/milestones/{mid}/accept|reject {note}`、`POST services/{id}/confirm-scope`。
- 询价：
  - `GET/POST /market/quotes`（`title, requirement, product_code, budget_cents, expect_at`）。
  - `GET quotes/{id}` 带 `offers[{id, partner_name, price_cents, spec, valid_until, status}]`。
  - `POST quotes/{id}/offers/{oid}/accept` 回 `{sku_id, product_code}`。
  - `POST quotes/{id}/close`。
- 试装演示：`POST /market/trials {product_code}` 回 `{status, enter_url, expires_at}`。

**MI / MA（安装链路，已按 MI.md 对齐）**
- 已按 MI 交付的形状写：向导数据（`wizard`）、target 形态、bindings 的 `role:*` / `dept:*` 键、扁平 `field_map`、`target.add_missing`、安装结果 `todo`、升级预览 `buckets{auto,kept,decide}`（前端摊平成三栏）、卸载模式。
- 需要 MA 补：
  - 导出文件下载：MI 有 `GET exports/{task_id}`，MA 还没代理。补上后「我的应用」卸载完成时可以给下载按钮（现在只写「导出文件保留 30 天」）。
  - `my/installations` 补 `upgraded_at`、`rollback_until`、`bindings`（回显已有绑定，MI 的 `bindings_json` + `dept_bindings_json`）。
  - 可选：产品级预检（`POST products/{code}/precheck`）也透传 `wizard`，现在只有 field-match 口带。
- 需要 MI 确认：
  - `option_overrides` 的键格式，前端发的是 `{表单键: {"字段码.选项": "新名称"}}`。
  - 任务 `GET tasks/{id}?after_seq=` 回包里 `events[{seq,level,step,msg,at}]`、`progress` 的字段名。
- MI 已知问题会影响页面：「角色与部门绑定」走 repair，只更新实例上的绑定，已装对象里的成员 / 部门不回写。弹框保存后已按此提示用户。

**MK**
- inventory 要补 `departments[{key,name,used_by}]`（部门占位）和 `columns[{key,name,parent}]`。没有时：部门那一步显示「不需要绑定」，栏目树按 `forms[].column` 分组。

**MA**
- 席位 `PUT licenses/{id}/seats`：`user_ids` 取选人弹框的 `platformUserId`，没有时用 `id`（iam）。**两边要确认用哪种 id。**
- 可选：给出 `auto_renew` 的开关接口。
- work-consent 的 GET 回包（由 partner-service 透传）需要带 `title, partner_name, package_sha256, objects[{type,name}], status, decided_at`。

**MG**
- 闸门码的 `data.renew_url` 已按 `/app-market/my-apps?license=<id>` 处理。
- `system-apps/accessible` 装饰后的字段已经被横幅使用。

**MF2 / 集成**
- `market-routes.ts` 已写全 MF2 的 26 个 routeKey（伙伴端 8 个、平台端 17 个市场页 + `platform-manage_billing-settlements`），与 `views/partner-center/market-*`、`views/platform-manage/market-*` 目录逐个核对过。
  - 菜单页都加 `requiresServerMenu`。
  - `partner-center_market-work-editor` 设 `hideInMenu` + `activeMenu: 'partner-center_market-works'`，同样加了 `requiresServerMenu`：准入接受 activeMenu，父菜单在就能进。MF2.md 写的是「除隐藏页外」，两种写法效果一样；集成想去掉的话改 `hidden()` 的第 4 个参数。
- `useMarketError` 的用法（是否和 MF2 的 `useSellerError` 合并，留给集成决定）：
  - `handleMarketError(e, '兜底文案')`：先交给 billing-guard（额度类码弹「额度不足」），再按 `MARKET_DIALOG_CODES` 弹市场对话框，都不是就 toast。返回 true 表示认得的业务码。
  - `marketErrorText(e, fallback)`：只取中文文案，自己决定怎么展示。
  - `resolveMarketError(e)`：拿 `{code, message, data, status}`，认得 `MarketApiError`、axios 错误和回包对象。
  - `showMarketDialog(e)` / `marketDialogView(payload)`：只弹或只拿对话框视图。
  - `installMarketAxiosGuard()`：全局拦截 MG 闸门码（非 `/api/v1/market/*` 请求），由运行时横幅装一次，页面不用调。
  - 合并建议：卖家侧特有的码（上架闸门、定价阻断、双人审核、结算码）留在 `useSellerError`；它对未知码可以回落到 `handleMarketError`，这样文案只维护一份。

**W 包 / G 包**
- 服务商名录页如果支持 `?keyword=`，「找服务商」就能带上关键词。

**总控**
- 部署顺序：MB / MS2 / MI 未上线时，前端对应区块会显示空状态或「暂时打不开」，不会白屏。可以先部署 MF1。

## 5. 已知问题

1. **页面没有在浏览器里跑过。** MB / MS2 接口还没有，MI 未部署；字段名对不上时改 `service/api/market.ts` 的 normalize。
2. **财务身份要先拿到 `viewer.finance` 才准。**
   - 依赖 MB home 的 `viewer.finance`，或确认单回包的 `need_purchase_request`。
   - 在拿到之前，详情页按「可能是财务」显示「立即购买」；成员点进确认单后会自动切换成「申请采购」。
3. **运行时横幅只挂在 base 布局。** blank 布局的页面（分享表单等）不显示横幅，但全局拦截器照常弹窗。
4. **对比框每个商品单独请求一次详情。** 最多 4 次请求。
5. **「角色与部门绑定」改完不回写已装对象。** MI 的 repair 只更新实例绑定，弹框里已提示用户到设计里调整。
6. **卸载导出没有下载入口。** 等 MA 代理 `GET exports/{task_id}`；导出是每表一个 CSV + 配置快照，不含附件。
7. **其他包页面的类型错误没处理。** src 下 170 条都是基线里其他包的错误，不在 MF1 范围。
8. **服务器跑 vue-tsc 要加大内存。** 默认堆会 OOM，需要 `NODE_OPTIONS=--max-old-space-size=8192`。
