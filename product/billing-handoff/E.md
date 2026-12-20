# E 包交接单 · 前端企业端「费用中心」

## 1. 做了什么（文件清单）

新增 / 重写（全部在白名单内）：

| 文件 | 说明 |
|---|---|
| `overlay/vueweb/src/views/plan-center/index.vue` | 重写：页头 +「概览 / 套餐 / 用量 / 钱包 / 资源包 / 订单与账单 / 设置」七个标签（`?tab=` 同步地址栏）；provide 共享上下文；收银台、充值弹窗挂在页面根上 |
| `overlay/vueweb/src/views/plan-center/routes.ts` | 标题改「费用中心」（routeKey `plan-center` 不变） |
| `overlay/vueweb/src/views/plan-center/modules/{context.ts,pc.scss,meter-bar.vue}` | 共享上下文、样式 mixin、单个计量项的用量条 |
| `overlay/vueweb/src/views/plan-center/modules/{overview,plans,usage,wallet,packs,orders,settings}-tab.vue` | 七个标签各一个组件 |
| `overlay/vueweb/src/components/billing/billing-guard.ts` | 认 §5.1 错误码 → 统一对话框；默认 axios 拦截器；按需加载对话框 |
| `overlay/vueweb/src/components/billing/billing-quota-dialog.vue` | 统一的「额度不足 / 余额不足 / 功能未开通 / 并发上限 / 计费不可用」对话框 |
| `overlay/vueweb/src/components/billing/billing-checkout.vue` | 收银台：确认报价 → 下单 → 支付（余额 + 「优先使用赠送金」开关 / 对公转账 / 微信、支付宝「即将开通」） |
| `overlay/vueweb/src/components/billing/billing-recharge-dialog.vue`、`billing-bank-transfer.vue`、`billing-pay-methods.vue` | 充值弹窗、收款账户 + 回单上传（复用 `uploadOssFile`，biz_domain `billing-receipt`，私有）、支付方式卡片 |
| `overlay/vueweb/src/components/billing/billing-format.ts` | 版本 / 计量项目录（照抄契约 §3）、分→元、状态文案、错误文案 |
| `overlay/vueweb/src/service/api/billing.ts` | §5.3 全部企业端接口（裸 axios，自己拆 `{code:'OK',data}` 信封）；概览缓存 20 秒，不可用时退避 5 分钟；首页卡片 / AI 角标的适配函数 |
| `overlay/vueweb/src/typings/billing.d.ts` | `Api.Billing.*` 全局类型 |
| `overlay/patches.d/75-billing-enterprise.mjs` | 锚点补丁（见下） |

`75-billing-enterprise.mjs` 改动的文件（marker 都以 `jdy2-billing: E` 开头）：
- 上游 `src/service/request/index.ts`：import `billing-guard` 并装默认 axios 拦截器；`onError` 最前面加 `if (handleBillingError(error)) return;`
- 上游 `src/layouts/modules/global-header/components/user-avatar.vue`：头像下拉在「修改密码」前加「费用中心」，平台企业不显示
- overlay `src/service/api/ai-quota.ts`：`fetchAiQuota` 先读 billing 概览的 `ai_points`，读不到时回落老接口（原函数改名为 `fetchAiQuotaLegacy`）；`handleQuotaError` 也认 billing 错误码；按钮文案改为「去费用中心」
- overlay `src/views/home/index.vue`：首页卡片数据改从 `fetchHomePlanOverview` 取（先读 billing，失败回落 `/plan-center/overview`）
- overlay `src/views/home/modules/plan-mini.vue`、`src/views/ai-studio/modules/quota-badge.vue`：文案改为「费用中心」「本月算力点」

### 用户体验上的取舍（无截图描述）
- **入口**：左侧菜单、首页卡片的「费用中心 →」、AI 额度角标、头像下拉，四个入口都进同一个页面。地址带 `?tab=`，刷新和分享后停在同一个标签。
- **权限（D8）**：有没有财务权限看概览返回的 `viewer.finance`（没有这个字段时，看有没有返回 `wallet`）。没有财务权限的人只看到「概览」「用量」两个标签：不显示任何金额、任何购买按钮，套餐卡片下方提示「如需升级…请联系企业超级管理员」。「试用」按钮和「设置」页的修改只给 `viewer.role === 'super_admin'`；财务管理员能看设置，但不能改，页面上方有提示。
- **概览**：左侧是渐变色的套餐卡（版本、状态、到期日、剩余天数、已预约的降级、续费 / 升级 / 买资源包按钮），右侧是余额卡（现金 + 赠送金 + 待扣、充值按钮、低余额提示）。下面是六个常用额度（算力点、成员、系统、存储、记录数、页面助手），再下面是超额策略说明和未读提醒。宽限期、已到期、15 天内到期、由普惠智巡管理这几种情况，在页面顶部用一条提示条说明。
- **套餐**：月付 / 年付切换（年付标出省多少）；四张版本卡分别显示价格、关键额度（比当前版本高的标绿）和功能开关，下方可以展开完整对比表。按钮文字按当前状态变化：续费（从原到期日顺延）、升级（按剩余天数折算差价，立即生效）、降级（本期到期后生效）、立即开通（免费版 / 试用中 / 已到期时）。旗舰版只有年付，月付视图下显示「仅年付」并按年付价格下单。内部无限版不进入对比，只在当前就是它时显示一张说明卡，所有购买按钮隐藏。从额度对话框跳过来带 `?edition=` 时，对应的卡片高亮并滚到可见区域。
- **收银台**：分三步。①确认订单：显示服务端报价的明细行和折算抵扣，用户点「提交订单」才真正下单。②选择支付方式：余额支付旁边显示可用余额，有「优先使用赠送金」开关（默认开）；余额不够时提示还差多少，并引导改用对公转账。③对公转账：按差额生成充值单（余额够时按订单金额），显示收款账户（每项可复制），可以上传回单；同时说明订单会保留，到账后回「订单与账单」点「去支付」用余额完成支付。微信 / 支付宝显示为灰色并标「即将开通」；如果目录接口说某个渠道已开通，但实际返回 `CHANNEL_NOT_ENABLED`，就当场把它置灰并给出提示。
- **钱包**：余额卡分现金（可退）、赠送金（不退）、冻结 / 待扣三块，各自写明含义；下方切换「收支明细」和「充值记录」两张表。对公转账的充值单可以补传或重传回单，被驳回的会显示驳回原因。
- **资源包**：免费版和豁免企业的购买按钮置灰，并提示原因（免费版附「去升级套餐」链接）。每个包写明有效期（算力点包 12 个月，其他跟主套餐同时到期），可以选数量。从额度对话框带 `?meter=` 跳过来时，对应的包排在最前并高亮。下方列出生效中的包。
- **订单与账单**：可按状态筛选；点击一行打开右侧抽屉，显示金额明细、扣款构成（现金 / 赠送金）、开票信息。开票字段只读，标注「一期暂不开具发票，字段预留」。待支付订单可以「去支付」或「取消」（取消前二次确认）。
- **设置**：超额策略用两张单选卡表示；「余额续用」只有专业版和旗舰版可选，其余版本置灰并说明「升级后即可开启」。预警阈值可选 50 / 80 / 90 / 100%（默认 80、100）。低余额提醒金额以元为单位填写，留空表示不提醒。财务管理员用现有的全局选人弹框（`features/member-picker`，`permission_level: 'admin'`）选择。有未保存修改时显示提示，并提供「还原」按钮。
- **统一对话框**：一次只弹一个。额度不足时显示「已用 / 上限 / 本次还需」和进度条：有对应资源包时主按钮是「购买资源包」，`can_overage` 为真时多一个「充值」，「升级套餐」始终在，另有「查看用量」。余额不足时主按钮是「充值」。功能未开通时主按钮是「升级到 X 版」，并说明已有数据仍可查看。并发上限只说明「等任务结束或升级」。计费服务不可用只有「我知道了」，因为升级或充值解决不了这个问题。没有财务权限的人看不到购买 / 充值按钮，对话框改为提示联系超管。
- **样式**：沿用原套餐中心的卡片样式（细边、柔和投影、蓝紫渐变强调），颜色全部取 Element Plus 变量，没有引入新的依赖。

## 2. 怎么验证的

在服务器的 `/tmp/jdy2-billing-E/` 下按部署流程组装源码：先 `git -C /opt/jdy2/vueweb archive HEAD` 取上游，再 `rsync overlay/vueweb/`，然后 `node overlay/patch-upstream.mjs --vueweb vueweb`（跑两遍），`node_modules` 软链到 `/opt/jdy2/vueweb/node_modules`。

- 补丁：第一遍全部打上；第二遍「新打 0 处」，全部是「已打过」，即幂等。
- `vite build`：通过。
- `vue-tsc --noEmit --skipLibCheck`：上游本身有 168 个历史错误（区域语言文件、elegant 路由类型、表单设计器等，没加 overlay 也有，基线已保存）。加上 E 包后错误列表与基线逐行比对 **没有新增**，E 包新增 / 改动的文件 0 个错误。结果见第 5 节的「验证结果」。
- 没有接真实的 billing-service（A、D 包还没部署），页面交互没有在浏览器里实际跑过。

## 3. 与契约不一致的地方及理由

1. **返回体字段名是 E 包推定的**：契约 §5.3 只写了路径和用途。E 包按契约文字推定字段名，写在 `typings/billing.d.ts` 里，读取时对缺字段全部容错。需要 A 包对齐，见第 4 节。
2. **对公转账买套餐 = 先充值、再用余额付**：契约里订单只有 `POST /orders/{no}/pay`（余额支付），没有「订单走对公转账」的接口。收银台的做法是：按差额建充值单，到账后用户回到订单用余额支付。
3. **BILLING_UNAVAILABLE 不给「升级 / 买包 / 充值」按钮**：这三个操作解决不了服务暂时不可用的问题，只给「我知道了」，避免误导用户。
4. **`/api/v1/billing/*` 自己的错误不弹全局对话框**：例如收银台里的余额不足、未开通渠道，在当前界面就地提示，避免在弹窗上再叠一个弹窗。
5. **菜单标题**：左侧菜单的标题由网关 `InjectPlanCenterMenu` 下发，属于 D 包。E 包只改了路由 meta（页签、面包屑、浏览器标题）。D 包上线前，左侧菜单仍会显示「套餐中心」。

## 4. 需要别的包配合

**A 包（billing-service）**：请按下面的字段返回，字段名不同请告诉 E 包。所有接口统一用 `{code:'OK', message, data}`。
- `GET /overview`：`edition`、`edition_name`、`status`（ACTIVE/TRIAL/GRACE/EXPIRED/FROZEN）、`cycle`（MONTH/YEAR）、`expires_at`、`grace_ends_at`、`exempt`、`exempt_reason`（platform/bridge/internal）、`is_platform`、`enforce`、`overage_policy`（STOP/BALANCE）、`overage_enabled`、`can_overage`、`trial:{available,used,ends_at}`、`pending_change:{edition,effective_at}`、**`viewer:{role, finance}`**（前端靠它判断财务权限和超管）、`meters:{key:{name,type,unit,limit,used,pack_remaining,grant_remaining}}`、`features`、`wallet:{cash_cents,gift_cents,frozen_cents,pending_cents,low_balance_cents}`（无财务权限时不返回）、**`packs:[{code,name,meter,qty,remaining,expires_at,created_at}]`**（生效中的资源包，契约里没有单独的接口，放在概览里）、`alerts:[{id,level,title,message,created_at}]`。
- `GET /usage`：`{meter, month, unit, total, rows:[{key,label,qty}]}`。按天时 key 为 `YYYY-MM-DD`；按成员 / 按服务时请把 label 填成可读的名字。
- `GET /catalog`：`editions:[{code,name,description,prices:{MONTH,YEAR},recommended,meters:{key:limit},features:{key:0|1}}]`、`packs:[{code,name,meter,qty,price_cents,validity?}]`、`meters`、`features`（名称）、可选的 `channels:[{code,enabled}]`。
- `POST /quote`：周期用 `cycle: 'MONTH'|'YEAR'`。返回 `{quote_id,title,amount_cents,original_cents,credit_cents,lines:[{label,amount_cents}],effective_at,expires_at,note}`。
- 订单：`{order_no,type,sku_code,title,cycle,qty,amount_cents,paid_cents,cash_cents,gift_cents,status,channel,created_at,paid_at,pay_expires_at,lines,invoice:{title,tax_no,tax_rate,status}}`。列表用 `{items,total}`，入参 `page/page_size/status`。
- 充值：`POST /recharges` 返回 `{recharge_no,amount_cents,channel,status,payee:{account_name,bank_name,account_no,memo,notice}}`。`POST /recharges/{no}/receipt` 的请求体为 `{file_id, url, name}`（file_id 是 oss-service 的文件 id）。充值状态取 PENDING/REVIEWING/SUCCESS/REJECTED/CLOSED，被驳回时带 `reject_reason`。
- `GET/PUT /settings`：`{overage_policy, alert_thresholds:number[], low_balance_cents|null, finance_admins:[{user_id,name}], can_overage}`。`user_id` 优先用平台用户 id（选人弹框的 `platformUserId`），没有时用的是选人弹框的成员 id，请 A 包两种都能识别，或告诉 E 包该用哪个。
- `POST /trial`：前端传 `{edition:'PRO'}`。
- **待支付订单的超时**：如果订单超时被关掉，等对公转账到账时订单已经关闭。建议待支付订单的超时时间至少覆盖人工审核周期，或者在对公转账入账后提示用户「重新下单」。
- **oss-service**：回单上传用 `biz_domain=billing-receipt`、`visibility=private`。平台审核页（F 包）需要通过文件 id 取访问地址。

**D 包（网关）**：`InjectPlanCenterMenu` 把标题改为「费用中心」（契约 D7）；`/api/v1/billing/*` 的错误码和 HTTP 状态原样透传；功能开关拦截返回 403，body 为 `{code:'FEATURE_NOT_IN_PLAN', message, data:{feature,name,upgrade_to}}`。

**B / C 包**：各服务把 billing 的错误**原样**透传（HTTP 状态和 `{code,message,data}` 都不改），前端就能自动弹统一对话框。ai-service 如果继续返回老的 `AI_QUOTA_EXCEEDED` / `AI_NOT_IN_PLAN`，现有的 AI 额度弹窗照常工作，文案已改为「去费用中心」。

**F 包**：类型命名空间请不要用 `Api.Billing`（E 包已占用），可以用 `Api.BillingAdmin` 之类的名字。另外 `components/billing/billing-format.ts` 的金额格式化、计量项目录可以直接复用。

## 5. 已知问题

- 用裸 axios 调用的页面，收到计费错误时，统一对话框会弹出，但页面自己的 catch 里可能还会 toast 一次 `response.data.message`（这是各页面自己的逻辑，E 包改不到）。走 `service/request` 的请求和 AI 页面（`handleQuotaError`）已经去重。
- 对话框是用 `createApp` 单独挂载到 body 上的，拿不到全局 `ElConfigProvider` 的配置。目前只用了中文文案，不受影响。
- 首页卡片 / AI 角标在 billing 不可用时回落老接口，口径是旧的（「点」按 token 折算）。billing 一旦可用就自动切换过来；概览失败后 5 分钟内不再重试 billing。
- 平台企业的判断：头像下拉用订阅快照的 `is_platform`，快照还没加载完时会先显示「费用中心」入口，点进去页面会显示「平台企业无需付费」。
- 没有真实后端联调。字段对齐要等 A 包上线后再过一遍。

### 验证结果（2026-12-07，服务器 /tmp/jdy2-billing-E，已删除）
- `patch-upstream.mjs` 第一遍：75 号补丁 14 处全部「已打上」，总计新打 244 处，退出码 0；第二遍：新打 0 处、已打过 245 处，退出码 0。
- `vite build`：Build successful（退出码 0），产物里有 `billing-quota-dialog` 和 `plan-center` 的独立分包。
- `vue-tsc --noEmit --skipLibCheck`：168 个错误，与基线（只叠 overlay、不含 E 包）的 168 个相同。两次结果的差异只在 `locales/langs/*.ts` 的行号上：同时在跑的 D、F 等包的补丁让这两个文件的行号移动了，报错内容本身一样。在 `billing|plan-center|ai-quota|home/|quota-badge|user-avatar|request/index` 范围内 0 个错误。

## 复核修复（2026-12-07，对应 R-review.md P2-18/19/20）

- **非财务看到 ¥0.00**（`components/billing/billing-quota-dialog.vue`）：余额不足时，只有确认有财务权限、且服务端真给了 `need_cents` / `balance_cents` 才显示金额；否则显示「账户余额不足……请联系企业的财务管理员充值」。
- **财务权限未知按有权限处理**：改成 `finance === true` 才显示充值 / 买资源包 / 升级按钮；概览还在取或取失败一律隐藏（fail closed）。「需要财务权限，请联系超管」的提示等概览取完再出现，避免加载中闪一下。费用中心页面本身原来就是 `finance` 缺省为 false，没改。
- **结算页重新报价**（`components/billing/billing-checkout.vue`）：提交订单前若报价 `expires_at` 已过（留 5 秒余量）先自动重新报价；下单返回 `QUOTE_EXPIRED` / `QUOTE_STALE` 时自动重新报价并重试一次（只一次）。重新报价后金额变了不直接下单，提示「金额有变化，请确认后再提交」，由用户再点一次。

验证（服务器 `/tmp/jdy2-billing-FY/v`，`git -C /opt/jdy2/vueweb archive HEAD` + rsync overlay/vueweb + `patch-upstream.mjs --vueweb` 两遍（新打 244 / 第二遍 0、已打过 245），node_modules 软链 `/opt/jdy2/vueweb/node_modules`；已删除）：
- `vite build`：Build successful（exit 0）。
- `vue-tsc --noEmit --skipLibCheck`：170 个错误，`components/billing`、`plan-center` 下 0 个。比 168 多出的 2 个不在本次改动的文件里：`locales/langs/{en-us,zh-cn}.ts` 的 `platform-manage_billing-plans`（F 包 76 号补丁的路由键）和 `user-avatar.vue(80)` 的 `'plan-center'` 不属于 `DropdownKey`（75 号补丁），需要 E/F 包各自看一下。
