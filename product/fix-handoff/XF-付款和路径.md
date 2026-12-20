# XF 付款和路径：S13-1 至 S13-6 和三条低危

状态（2026-12-16）：代码在工作区，已测通，**没有部署**。测试数字见 §8。S13-3、S13-6 等老板定价，默认行为不变。

## 1. 改后的行为

| 编号 | 以前 | 现在 |
|---|---|---|
| S13-1 | 地址里塞 `/./` 等写法，权限检查看到的路径和真正执行的不一样，普通平台员工能绕过权限点 | 网关最前面一道检查：异常路径一律 400 `BAD_PATH`「请求路径不合法」，后面所有守卫和转发都看不到它 |
| S13-2 | 部分双审只比账号编号，一个员工两个账号能自己批自己 | 全部按员工判断；**查不到员工身份、对照表读不到或过期，一律拒绝**（§3） |
| S13-4 | 「填原单」「不填原单」两种退款叠加，能退出比实付更多的钱 | 任何原路退款都不能超过这家企业真正付进来、还没退的钱；申请和批准时各查一次 |
| S13-5 | 按订单退款扣的是客户自己的余额，套餐、算力包不收回，订单不变，伙伴佣金却冲掉 | 钱从平台收入退到客户余额；权益、订单状态、佣金在同一个事务里一起处理 |
| S13-3、S13-6 | 定价口径 | 做成选项，默认和现在一样（§5） |
| 低危 | 金额、数量、期限、链接、规则条数没有上限 | 单笔人工金额最多 1 亿元；单次赠送数量最多 1 万亿；期限最多 10 年且不晚于 2037-12-31；回单和发票链接只收 http(s) 公网地址；规则一次最多 200 条 |

## 2. S13-1 守卫和转发清单

真实 nginx + php-fpm，50 个入口 × 27 种写法 = 1350 次。改前有一批能到下游，改后 0 次到下游（1300 次 `BAD_PATH`，50 次含空字符的由 nginx 直接 400）。

拒绝的写法：`/./`、`/../`、多斜杠、编码后的点 / 斜杠 / 反斜杠 / 字母数字、双重编码、反斜杠、分号、空字符和控制字符、看不见的字符、坏的百分号和坏的 UTF-8、`/index.php` 前缀，以及 `/api` 下的全角点、全角斜杠等形近字符。查询参数不检查。

| 入口 | 改前 | 改后 |
|---|---|---|
| 平台权限点：billing、partner、market、ai-platform、content、pages、survey | **能绕过** | 拒绝 |
| 平台权限点：custops、logs、ops、website-admin、公司认证 | 绕不过 | 拒绝 |
| 平台路由守卫（页面后台） | **能绕过** | 拒绝 |
| 数据工厂内部接口守卫 | **能绕过**（`/./`、编码点、空格段首、全角点、双重编码） | 拒绝 |
| 搭建范围、对象存储、打印、委托、订阅套餐限制、审计记录 | 绕不过 | 拒绝 |
| 转发桥 partner、market、custops、ops、website、site-delegate、website-delegate | 桥自己能挡住双点；`/./` 能让前面的权限点失效的见上 | 拒绝 |

nginx 直接转发、不经过网关的（开发站只读 GET 实测）：

| 入口 | 结论 |
|---|---|
| `/wps` `/bridge-api` `/storage` `/site-api` `/site-preview` `/api/v1/partner-public` `/zhenyin` `/m` `/pg` `/site-media` `/hs` | 没有绕过 |
| `/qr/` | 分号写法能绕过 nginx 的拒绝名单，但后面还有口令或没有对应页面，目前用不上；已在 nginx 补上 |
| `/crontab/` | 路径中间夹 `/web` 能绕过名单，后面仍要登录；已在 nginx 补上 |

## 3. S13-2 双审清单（RT1 复测后重做）

### 3.1 规则
审核时，发起人和审核人都必须是登记过的平台员工，而且不是同一位员工。**查不到身份一律拒绝，不再退回按账号比。**

| 情况 | 返回 | 提示 |
|---|---|---|
| 操作的人没登记 | 409 `STAFF_NOT_REGISTERED` | 该账号没有登记为平台员工，不能审核，请先到员工管理里登记（发起时把「不能审核」换成「不能发起需要审核的操作」） |
| 发起人没登记 | 409 `REQUESTER_NOT_REGISTERED` | 这张单不能通过；先登记发起人，或驳回后由已登记的员工重新发起 |
| 审核人已停用、离职或到期 | 409 `STAFF_INACTIVE` | 先到员工管理里处理 |
| 对照表没有、坏了、过期 | 409 `STAFF_MAP_UNAVAILABLE` | 联系运维检查员工对照表 |
| 同一位员工的两个账号 | 各服务原来的代码 | 原来的提示 |

- 发起时先查发起人，没登记就不生成单子。
- **驳回、撤回不要求登记**，旧单子靠它收尾。
- 发起人后来离职，不影响他以前发起的单子。
- 发起人本来就不是平台员工的（客户、服务商、系统任务），只查审核人。

### 3.2 逐入口

| 服务 | 入口 | 发起时 | 通过时 |
|---|---|---|---|
| billing | 钱包调账和后台入账、退款（原路、按订单）、结算付款和结算调账、佣金规则变更 | 查 | 两人都查 |
| billing | 对公转账审核 | 客户发起，不查 | 查审核人 |
| billing | 佣金账单复核 | — | 初审人、复核人都查 |
| billing | 市场退款 | 同时带审批人的，两人都查 | 查审批人（发起人可能是买家、服务商） |
| billing | 违约金开单和冲正、类型化钱包扣款 | — | 两人都查；系统操作账号发起的只查审批人 |
| partner | 通用审核单（钱包退款、退出结算、升降级、沙箱、角色上限、资金类等全部动作） | 查 | 两人都查；系统发起的资金单，两位审核人都查 |
| partner | 手工调整评分、评分模型发布 | 查 | 两人都查 |
| partner | 清退建议 | — | 第一位、第二位确认人都查 |
| partner | 申诉裁定 | 服务商发起，不查 | 原处理人和裁定人都查；系统作出的处理只查裁定人 |
| partner | 违约账单：开单、申请撤销、申请执行后撤销 | 查 | 批准、批准撤销、执行后撤销两人都查 |
| partner | 推荐关系变更 | 平台发起的查 | 两人都查；企业申请的，两位审核人都查 |
| partner | 流程干预、强制终止发布中的委托 | 查 | 两人都查 |
| partner | 上线准备的审核人数检查 | — | 没登记、已停用的不算数，页面上点名 |
| market | 通用审核单（发授权、收回、下架、召回、赔付、改价、市场开关、安全更新等全部动作） | 查 | 两人都查 |
| market | 上架审核 | 平台自营的查；服务商提审不查 | 审核人都查；自营的连提审人一起查 |
| market | 平台裁定退款、重试退款、自营同意退款、裁定终止服务 | 查（裁定人就是退款单的发起人） | 到 billing 审 |
| custops | 评分规则、客户视角查看、客户运维单（含重试） | 查 | 两人都查 |
| site | 官网下线和恢复 | 查 | 两人都查（这次补装了员工判断组件） |
| ai | 提示词发布、教程助手里要第二人审核的卡片 | 查 | 两人都查 |
| ops | 角色变更 | 本来就只有员工能进 | 没记发起人员工号的旧单子不能通过 |
| 网关 | 配置变更（两位复核人） | 查 | 提交人、第一位、第二位都查 |

「临时关闭双审」（到 2026-12-21 自动恢复）只管 custops 客户运维单和 ops 角色变更，行为不变：期间自己能过自己的单子，也不看对照表。有测试覆盖。**其他入口从来不受这个开关影响，上线后立刻按新规则。**

### 3.3 对照表

| 问题 | 结论 |
|---|---|
| 怎么来的 | ops-service 从 `ops_staff` 表写成 `/opt/jdy2/run/ops/staff-map.json`，只有编号，没有姓名手机号。这次多写了一份「已停用、离职、到期」名单 |
| 多久同步 | 处理请求的那台：新增、启用、停用、离职当场重写。每台机器的计划任务**每分钟**重写一次（原来 5 分钟） |
| 多久生效 | 本机最多约 10 秒（读取缓存），其他机器约 1 分钟。改到期日按计划任务走，约 1 分钟 |
| 多台不一致 | 每台都从同一个库写，差异最多约 1 分钟。新增的人在还没同步的机器上会被拒，稍后重试；停用的人在还没同步的机器上约 1 分钟内仍能审 |
| 过期 | 超过 **30 分钟**没更新就当作没有，所有双审拒绝。看文件里记的生成时间和修改时间，取早的，从别处拷来的旧文件骗不过。时间比现在晚 5 分钟以上也不认 |
| 监控 | 配置状态页的「员工映射文件更新」15 分钟变黄，早于 30 分钟的拒绝线 |
| ops 库连不上 | 文件不会被改写，30 分钟内照常，之后双审全停，恢复后 1 分钟内自动好 |

### 3.4 同一个人登记成两位员工（R18 返工：已改）
RT1 在 R18 上复测到三个口子，这一轮都改了，只改了工作区。

**1. 一人两号按「人」判断。**
- 系统里没有能认出同一个人的现成字段。手机号、微信、公众号绑定在库里都不许重复，两个账号必然不同。个人也没有实名信息。
- 所以加了「证件登记」：员工档新增证件摘要。平台超管当面核对证件后录入证件号。库里只存带密钥的摘要（HMAC-SHA256，密钥 `JDY2_OPS_IDENTITY_KEY`）和「身份证 ****1234」这样的提示，不存证件号。身份证会校验末位校验码。
- 登记和修改证件走双人单（ops 角色变更单，类型 `staff.identity`）：
  - 发起人是平台超管，不能是被登记的人，自己要已登记证件，证件和被登记人不同。
  - 复核人是另一位已登记证件的超管，和发起人不是同一个人，也不能是被登记的人。
  - 发起和复核都要二次验证，都写操作日志。
  - 同一证件已登记在另一位未离职员工名下的，拒绝（`IDENTITY_TAKEN`）。
- 对照表新增 `people` 字段（员工号到摘要前 24 位）。所有服务的双审都按它判断：
  - 两人摘要相同，拒绝（`TWO_PERSON_REQUIRED` 或 `SAME_PERSON`）。
  - 审核人没登记证件，拒绝（`STAFF_IDENTITY_MISSING`）。
  - 发起人是员工但没登记证件，拒绝（`REQUESTER_IDENTITY_MISSING`）。
  - 覆盖范围：billing 的钱包调整、退款、佣金初审复审、规则、结算；partner 的全部双审；market、custops、ai、官网；网关配置变更；ops 自己的角色变更复核。
  - 只查审核人的入口（客户发起的对公转账等）也要求审核人登记了证件。
- 运维兜底命令：`php artisan ops:staff-identity <员工号> --type=id_card --by=<核对人>`。
  - 证件号不回显输入，也不进命令行历史。
  - 只在「已登记证件的在职超管不足两位」时可用，用来起步。已有两位后必须走界面双人，确需用命令要加 `--force="原因"`。
  - 已登记的员工不能用命令改。

**2. 超管不再自动登记。**
- `OPS_AUTO_ENROLL_SUPER` 代码缺省改成 false，36 脚本缺省也是 false。jdy2.conf 里已经写了 true 的不会被脚本改掉，要按 §7 的迁移步骤手工改。
- 关掉后有一个例外：全平台一位在职超管都没有时，第一位来访的平台超管仍会自动登记，免得锁死。他没有证件，参加不了双审。
- 新超管由已有超管在员工管理里添加，再由两位超管登记证件，然后才能参加双审。

**3. 提现申请占额度。**
- 申请时在事务里锁伙伴主体行，按「可用余额 − 还在复核的提现」核对。还在复核的提现包括 partner 的待审 `WALLET_REFUND` 单和还在发件箱里待发的。
- 不够就返回 402 `INSUFFICIENT_BALANCE`，并带上 available、pending、withdrawable 三个数。驳回后额度回来。
- 查清了执行时会不会超付：**不会**。billing 执行提现时锁钱包，余额不够返回 `INSUFFICIENT_BALANCE`，钱包不会变负。旧代码的问题是会挂出超额的单子，最后一张审批时失败，单子卡在失败状态。
- 没有在 billing 真冻结余额。冻结要改 billing 的钱包接口和对账，改动大；现在是在 partner 侧核对。剩余风险：如果在复核期间别处从推广收益钱包扣了钱，最后一张仍会在执行时失败，但不会超付。

**剩余风险（要知道）**
- 两位真实超管串通，给一个人用假证件登记第二个员工号，挡不住。这已经超出「一人两号」，靠证件留痕事后追查。
- 同一个人用两种证件（身份证和护照）分别登记，比对不出来。登记界面要求优先用身份证。
- 密钥丢了或换了，所有员工要重新登记证件，期间所有双审停摆。密钥和其他密钥一样在密钥包里，多机同一把。
- **没登记证件的员工全部不能参加双审。** 上线顺序错了会让所有资金审核停摆（不是锁死登录），见 §7。

### 3.5 存量单子
- 发起人没登记的单子：不能通过，点通过会说明原因。处理办法二选一：到员工管理登记发起人，约 1 分钟后照常通过；或者驳回，由已登记的员工重新发起。
- 发起人已经离开平台企业、登记不了的：驳回重提。**申诉不能重提**，需要先把原处理人加回平台企业、登记、再标离职，然后裁定。
- 市场退款里由平台裁定产生、裁定人没登记的旧单子：billing 分不清他是员工还是买家，只会查审批人，所以能通过。上线前用核对脚本人工看一眼。
- 核对脚本：`product/fix-handoff/XF-待审单核对.sql`，只有查询。表名列名已在 sqlite 上跑通，**没有在开发站或正式站执行过**。

### 3.6 顺手修的：AI 提示词阶段值
库里有不认识的阶段值时，列表以前 500；现在读成空并跳过，其他提示词不受影响。写入不认识的阶段值直接拒绝。

## 4. 退款规则（S13-4、S13-5）

### 原路退款（把余额打回银行、微信、支付宝）
- 上限 = 充值 + 后台现金入账 + 推广收益提到余额的部分 − 平台调减掉的客户现金 − 所有申请中、退款中、已退的原路退款。
- 平台调增的补偿不算客户付的钱，不能打出去。平台调减先抵掉调增，抵完才算动了客户的钱。
- 填了原充值单的，还要不超过那张单没退的部分。
- 企业钱包加锁后第一条就是加锁读取，MySQL 8 进程并发验证过。

### 套餐、资源包订单退款（填订单号）
- 钱退到企业余额，不再冻结或扣客户的现金。要打回银行，再走一次原路退款。
- 最多退这张单的现金实付 − 已安装赠品 − 已退。赠送金不退（原有规则）。
- 已经用掉的部分沿用 `product/02` 的日价口径：套餐按剩余时间；资源包按剩余量，存储、成员这类没有用量的按剩余时间。**这只是给财务的建议金额**，财务可以在上限内多退或少退。
- 累计退到「没用掉的金额」，就收回权益，订单变「已退款」。没退到，就算退差价：套餐不动，订单仍是已支付，以后升级抵扣时减掉这部分。
- 佣金按退款比例冲回，用的是原有的冲回规则。
- 一张订单同时只能有一笔待审退款。批准时重新检查，期间套餐有变化就不批，要驳回后重新发起。

| 情况 | 处理 |
|---|---|
| 资源包 | 自动：剩余量作废 |
| 新购、已生效的降级 | 自动：回到免费版 |
| 最后一次续费 | 自动：到期日退回续费前；已经进入续费那一段的，回到免费版 |
| 还没生效的降级 | 自动：取消 |
| 套餐或资源包已用完、过期 | 没有可收的，只退钱 |
| **升级单；后面还有别的套餐订单；用过套餐券；平台改过套餐** | **没有规则，不自动处理**。提示财务原因，财务人工处理好套餐并确认后才能提交 |
| 伙伴年费、钱包充值、违约账单、应用市场订单 | 拒绝，提示去各自的地方退 |

## 5. 等老板定的两个选项

两个都在 `jdy2.conf` 里，改完重跑 23 脚本生效；只影响之后的订单。

| 选项 | 默认（现在的做法） | 另一种 | 对客户 | 对收入 |
|---|---|---|---|---|
| `JDY2_BILLING_UPGRADE_QUOTA_MODE` | `full`：升级当场给新版本整月的算力点、短信等 | `prorated`：本期剩余不足 30 天时，差额按剩余天数 ÷ 30 给，续费后恢复整月 | 默认：升级当天就能用满，体验好。折算：快到期才升级的客户当期额度变少，需要先说明；剩余 30 天以上不受影响 | 默认：只剩 1 天时约 70 元就能拿到 50000 点，同量算力包卖 1699 元，每月可重复。折算：只剩 1 天时基础版 2000 点变成 3600 点，堵住这个口子 |
| `JDY2_BILLING_GRACE_NEW_MODE` | `from_now`：宽限期内重新购买，从付款当天算 | `from_expiry`：同版本或更低版本从原到期日接着算，和续费一致 | 默认：晚 7 天买就多得 7 天。接着算：宽限期用掉的天数计入新一期；买更高版本仍从当天算 | 默认：月付客户每次拖满宽限期，约少付两成。接着算：补回这部分 |

## 6. 会影响现有用法的变化
1. 带异常写法的地址现在回 400，以前多是 403 或 404，也有照常处理的。拿地址里编码过的普通字母数字（如 `%61`）来请求的第三方程序会被拒。
2. 财务按订单退款：钱进客户余额，不再直接打出去；可能同时收回套餐。页面加了「按订单试算」和说明。
3. **上线前发起、还没审的「按订单退款」不能再批准**，会提示驳回后重新发起；驳回照常解冻。上线前请财务先清一遍待审。
4. 客户收支明细多一种「订单退款」。平台收入报表里，订单退款从收入里减掉；「退款」一栏只算原路退款。
5. 只给了相对地址、没有文件编号的回单会被拒；现有页面都带文件编号，不受影响。
6. 超过 10 年的指派、赠送期限会被拒，需要长期使用的请选永不过期。
7. **没登记为平台员工的账号，不能再发起或审核任何双审单**，包括平台企业的超管和管理员。已登记但停用、离职、到期的也不行。
8. 一台机器的计划任务停了超过 30 分钟，落到这台机器的双审会全部被拒，直到恢复。
9. 市场上架审核、申诉裁定、清退等以前只要是平台管理员就能做的，现在也要先登记为员工。

**历史数据**：以前已经批准过的「按订单退款」，客户多扣了钱、套餐也没收回。这次不自动改账。查找条件：`refunds` 表里 `order_no` 不为空、`status=APPROVED`、`kind=PAYOUT`。需要财务逐笔看。

## 7. 上线

### 文件
- **网关**（overlay/newcube/backend）
  - 新增 `app/Support/Jdy2/PathGate.php`、`app/Http/Middleware/Jdy2PathGate.php`
  - 修改 `app/Providers/Jdy2GatewayGuardServiceProvider.php`、`config/jdy2_guard.php`（只加注释）
  - 测试：新增 `Jdy2PathGateTest`、`Jdy2RulesLimitTest`；更新 Billing、Partner、Market、OpsPerm、ConfigChange、ChunkUpload、FormRules、SiteDelegate 八个 GatewayTest
- **补丁**：新增 `overlay/patches.d/99z-xf-rules-limit.mjs`，改网关和 rules-service 各一处，重复执行不会再改
- **nginx**：`server/04-fpm-nginx.sh`、`server/hotfix-audit-2026-12.sh` 的拒绝名单各加 3 条。上线要重新生成配置并重载
- **billing-service**
  - 新增 `app/Billing/OrderRefundService.php`、`app/Billing/Support/{TwoPerson,Limits}.php`、`database/migrations/2026_12_27_000001_order_refund_columns.php`
  - 修改 `app/Billing/`：`FinanceService`、`OrderService`、`SubscriptionService`、`EntitlementService`、`Reconciler`
  - 修改 `app/Billing/` 子目录：`Market/{StatementService,MarketRefundService}`、`Commission/{CommissionService,CommissionStatementService}`、`Partner/{PenaltyService,TypedWalletService,GrantService,SandboxService}`、`CustomerStats/BillingCustomerStats`
  - 修改 `app/Http/Controllers/`：`WalletController`、`PartnerInternalController`、`MarketInternalController`、`Admin/{FinanceAdminController,CompaniesAdminController,SettlementAdminController,ReportsController}`
  - 修改 `routes/api.php`、`config/billing.php`、`.env.example`
- **partner-service**
  - `app/Modules/Core/Services/{DualReview,BillingClient}.php`
  - `app/Modules/Score/Services/{Rules,ScoreEvents,Appeals,PenaltyBills}.php`、`app/Modules/Score/Http/Controllers/AdminController.php`
  - `app/Modules/Core/Http/Controllers/Admin/PartnerAdminController.php`
- **market-service**：`app/Modules/Listing/Services/ReviewPipeline.php`、`app/Modules/License/Http/Controllers/AdminController.php`
- 测试：billing `S13DualReviewTest`、`S13MoneyFixTest`、`MysqlConcurrencyTest`；partner `S13DualReviewTest`；market `ListingTest`
- **前端**（overlay/vueweb/src）：`views/platform-manage/billing-finance/index.vue`、`service/api/billing-admin.ts`、`typings/billing-admin.d.ts`、`views/platform-manage/biz-flow/flows/{enterprise,overview}.ts`
- **server**：`23-billing-service.sh`、`jdy2.conf.example`、`config-registry.json`

其中很多文件还有别的同事未提交的改动，提交时注意区分。04 和 hotfix 两份脚本里的 nginx 片段在我之前就不一致（04 多了按 IP 限流），不是我造成的。

**RT1 这一轮新增和修改**
- `packages/jdy-ops-client`：`src/SameStaff.php`、`tests/SameStaffTest.php`
- billing：`app/Billing/Support/TwoPerson.php`、`FinanceService`、`Commission/{CommissionStatementService,CommissionRules}`、`Partner/{PenaltyService,TypedWalletService}`、`Market/{MarketRefundService,StatementService}`、`config/billing.php`、`.env.example`
- partner：`Core/Services/{DualReview,BillingClient,LaunchService}`、`Score/Services/{Rules,ScoreEvents,Appeals,PenaltyBills}`、`Score/Http/Controllers/AdminController`、`Referral/Admin/Governance`、`Flow/Runtime/Interventions`
- market：新增 `app/Support/StaffReview.php`；`Core/Services/DualReview`、`Listing/Services/ReviewPipeline`、`AfterSale/Services/AfterSales`、`Service/Services/WorkOrders`
- custops：新增 `app/Support/StaffReview.php`；`Scoring/RuleChangeService`、`SupportView/SupportViewService`、`Ops/{OpsRequestService,OpsIdentity}`（后者只改注释）
- site：`composer.json`（加自动加载）、`SiteAdmin/Support/OpsStepUp`、`SiteAdmin/Status/StatusChanges`
- ai：新增 `app/Domain/PlatformContent/StaffReview.php`；`PlatformContent/PromptContentService`、`Guide/Config/CardService`、`Models/AiPromptTemplate`
- ops：`Rbac/{RoleChangeService,StaffMap}`、`Http/Controllers/StaffController`、`routes/console.php`
- 网关：`app/Support/Jdy2/OpsStaff.php`、`Jdy2ConfigChangeController`
- server：`36-ops-service.sh`（文字）、`23-billing-service.sh`（写系统操作账号）、`04-fpm-nginx.sh`（可选的目录限制放行对照表目录，默认没启用）、`40-site-service.sh`（注释）、`config-registry.json`
- 测试：七个服务的 `TestCase.php`（默认所有人都登记过）、billing / partner / market 各一个 `RT1StaffReviewTest`，其余加在原有测试里
- 没有数据库迁移

### 双审收紧：上线前要核对
1. **员工名单**：所有要发起或审核的人都在员工管理里，状态启用、没到期；同一个人没有两条。没登记的人上线后立刻不能审。至少两位不同的人能审。
2. 跑 `product/fix-handoff/XF-待审单核对.sql`，把查出来的单子先登记发起人或驳回。
3. **每台**机器上 `/etc/cron.d/jdy2-ops` 在跑，`/opt/jdy2/run/ops/staff-map.json` 的生成时间在 2 分钟内，且几台内容一致。机器时钟误差不超过 5 分钟。
4. 各服务、网关运行用户能读这个文件。启用了 `JDY2_FPM_SANDBOX=on` 的，要重跑 04。
5. billing 和 partner 的系统操作账号是同一个：都来自 `JDY2_PARTNER_SYSTEM_OPERATOR_ID`，重跑 23 和 24。不一致时，系统自动的违约金、扣款会被当成普通人发起而拒绝。
6. 每台都更新了 `packages`，官网服务重新生成自动加载（40 脚本会做）。

**顺序**：先更新 packages 和 ops-service，重跑 36，确认每台对照表已经带 `off` 字段；再换其他服务和网关。反过来也不会出错，但停用的员工在 ops 更新前仍能审。

**回退**：换回旧代码即可，没有数据变化；旧代码能读新格式的对照表。没有做「关掉这条检查」的开关，怕被长期关着。

### R18 返工（一人两号、超管自动登记、提现占额度）：上线

**改了哪些文件**（都在工作区，没提交，没部署）
- 公共包：`packages/jdy-ops-client/src/SameStaff.php`（读对照表的 `people`、按人比较、两个新错误码）及其测试
- ops-service：
  - 新增 `database/migrations/2026_12_28_000001_add_identity_to_ops_staff.php`（只加列）
  - 新增 `app/Rbac/Identity.php`、`app/Console/Commands/StaffIdentityCommand.php`
  - 改了 `app/Rbac/{RoleChangeService,StaffMap,Directory}.php`、`app/Http/Controllers/StaffController.php`、`app/Http/Actor.php`（注释）、`routes/api.php`、`config/ops.php`、`.env.example`、`phpunit.xml`
  - 测试：`tests/TestCase.php`、`tests/Feature/StaffApiTest.php`，新增 `tests/Feature/R18PersonReviewTest.php`
- 网关：`overlay/newcube/backend/app/Support/Jdy2/OpsStaff.php` 及 `tests/Feature/Jdy2ConfigChangeGatewayTest.php`
- partner-service：`Commission/Http/Controllers/PartnerController.php`（提现占额度）、`Core/Services/WalletRefunds.php`（新增 pendingCents）
  - 测试：`tests/Modules/Commission/CommissionTest.php`，新增 `tests/Concurrency/WithdrawRaceTest.php`
- 测试辅助：billing、custops、ai、market、site、partner 的 `tests/TestCase.php` 加了三种「认不出人」的情况；billing、partner、market 的 `RT1StaffReviewTest` 改成用统一的拒绝码清单
- 前端：`overlay/vueweb/src/service/api/ops.ts`、`views/platform-manage/sys-staff/components/staff-panel.vue`（证件列、登记证件按钮和弹窗）。复核用原来的「变更单」页签。**前端没跑类型检查和构建。**
- server：`36-ops-service.sh`（生成 `JDY2_OPS_IDENTITY_KEY`；`JDY2_OPS_AUTO_ENROLL_SUPER` 缺省 false）、`jdy2.conf.example`
- `XF-待审单核对.sql`：修了字符集混用（见下）

**对正式站的影响**
- 没登记证件的员工不能再参加任何双审，包括发起后由另一人审的单子：发起人是员工但没登记证件也会被拒。上线顺序不对时，所有资金审核会停摆，但登录不受影响。
- 平台超管不再自动成为员工。
- 推广收益提现：已挂起的提现会占用额度，超出部分直接 402。
- 新增一把密钥 `JDY2_OPS_IDENTITY_KEY`。
- ops 库加 7 列，其他库不变。

**正式站迁移步骤**（现状：三台 `JDY2_OPS_AUTO_ENROLL_SUPER=true`，平台员工只有 2 名）

整体思路：先在 ops 里把人和证件登记好，确认对照表里有证件，再关自动登记，最后才换会按证件拦截的各服务。任何一步出问题都停在那一步，不影响已有审核。

0. 只读核查，只看不改：
   - `SELECT s.id, s.linked_user_id, s.status, s.enrolled_via, GROUP_CONCAT(r.code) FROM jdy2_ops.ops_staff s LEFT JOIN jdy2_ops.ops_staff_roles sr ON sr.staff_id=s.id LEFT JOIN jdy2_ops.ops_roles r ON r.id=sr.role_id GROUP BY s.id;`
   - 确认这 2 名是谁、是不是都是超管、都在职。**要两位都是在职超管，以后才能在界面上登记新人。**
   - 只有一位是超管的，**在第 1 步之前**（ops 还是旧代码）在员工管理里给第二位授超管，由另一位复核。
   - 已经换了新 ops 也能补救：第 2 步的命令对非超管员工也能用。两人都登记证件后，界面上的授角色复核就能通过。
1. 第一批只换 packages 和 ops-service：
   - 跑迁移（只加列）和 36。36 会在 jdy2.conf 里生成 `JDY2_OPS_IDENTITY_KEY`。三台必须是同一把：在任务机生成，用密钥包带到其他两台。
   - 36 不会改已写成 true 的 `JDY2_OPS_AUTO_ENROLL_SUPER`，这一步先保持 true，保证这期间不锁人。
   - 这时其他服务还是旧代码，不看证件，审核照常。
2. 两位超管当面核对彼此证件后，在**一台** ops 机上各执行一次：
   - `php artisan ops:staff-identity <员工号> --type=id_card --by=<核对人姓名>`
   - 交互输入证件号，不回显。只有「登记了证件的在职超管不足两位」时命令才允许执行，两位登记完命令就自动关上。
3. 其余要参加审核的员工（以后新增的也一样）：超管在「平台管理 → 员工管理」点「登记证件」，另一位超管在「变更单」复核。
4. 每台核对 `/opt/jdy2/run/ops/staff-map.json`：生成时间在 2 分钟内；`people` 里包含所有要审核的员工；三台内容一致。
5. 关自动登记：三台 jdy2.conf 都改成 `JDY2_OPS_AUTO_ENROLL_SUPER=false`，重跑 36。
   - 关掉后有兜底：如果平台一位在职超管都没有，第一个来访的平台超管仍会自动登记，不会锁死。
   - 他没有证件，审不了单子。两位超管都离职时，要运维用第 2 步的命令给新超管登记证件，这时命令是开着的。
6. 第二批换 billing、partner、market、custops、site、ai 和网关，前端随网关。
   - 换完后没登记证件的人审不了。所以第 4 步没过，就不要做这一步。
7. 跑 `XF-待审单核对.sql`，看还在待审的单子：发起人没登记的会审不过，先登记或驳回。
8. 推广收益提现：第二批上线后，已挂起的提现单（含旧代码挂出的超额单）照常审核。超额的那张在执行时会被 billing 拒绝（余额不足），不会超付，驳回即可。

**回退**
- 第二批可以单独换回旧代码，它们读新对照表时只是不看 `people`。
- ops 换回旧代码前，先把自动登记的开关和 jdy2.conf 对齐。旧代码缺省会自动登记超管。
- 新增的列不用删。

**核对脚本的字符集问题**
发布负责人在正式站只读运行时报了 `Illegal mix of collations`，原因是各库表的排序规则不同，UNION 不能合并。现在每个分支的类型和单号都显式转成 utf8mb4_unicode_ci，开头加了 `SET NAMES`。
- 在开发机临时库上用两种排序规则的表复现了旧写法的报错，新写法通过。
- 整个脚本换成不存在的库名执行，只报「库不存在」，没有语法错误。
- 没有在正式站执行。

### 给 R18
- 靶场里对照表是建种子时写一次的静态文件，计划任务清单里没有 ops。**超过 30 分钟所有双审都会 409 `STAFF_MAP_UNAVAILABLE`，不是代码坏了。** 请在 `range/srv/jobs.json` 加一条 ops 的 `schedule:run`（60 秒一次），或测试前手工跑一次 `ops:write-staff-map`。
- 靶场里参与审核的平台账号都要在 `ops_staff` 里；现在只登记了 4 个。
- 复验三种攻击：两个都没登记的账号、一个登记一个没登记、删掉或改旧对照表。预期都是 409，单子仍是待审。
- 只改文件的修改时间测不出「拷来的旧文件」，要改文件里的 `at`。

### 顺序
1. 财务先处理完待审的「按订单退款」。
2. 先跑 billing 迁移（只加列，旧代码不受影响），再换 billing 代码。后端先于前端。
3. partner、market、rules、网关、nginx 没有先后要求。
4. 看一天网关日志里的 `jdy2_guard.bad_path_rejected`，确认没有正常客户。

### 回退
- **路径检查误伤**：`JDY2_GW_PATH_HYGIENE` 设成 `log`（只记不拦）或 `off`，重建网关配置缓存。关掉后旧守卫照常工作，但 S13-1 的口子会重新打开。
- **billing 代码**：可以换回旧代码，列不用删。注意：
  - 回退前先处理完待审的订单退款，旧代码不认识这种新单子（没有冻结余额）。
  - 已经有订单退款成功的企业，旧代码每天对账会报「订单和收入不一致」，并暂停这家的自动扣费。有这种企业就不要回退，改用修复。
- 其余直接换回旧文件。

## 8. 测试
「改前」是动手前的工作区快照，加上这次新写的测试。

**跑过**

| 项目 | 改前 | 改后 | 新增失败 |
|---|---|---|---|
| 网关全量 sqlite | 625 条，23 失败 | 736 条，18 失败 | 0 |
| 网关全量 MySQL | 626 条，24 失败 | 736 条，18 失败 | 0 |
| billing sqlite | 198 条，1 失败（没加新测试） | 215 条全过 | 0 |
| billing MySQL | 215 条，16 失败 1 错误 | 215 条全过 | 0 |
| market sqlite | 301 条，2 失败 | 301 条，0 失败 | 0 |
| market MySQL | 301 条，12 失败 | 301 条，9 失败 | 0 |
| partner sqlite | 497 条，1 失败（没加新测试） | 500 条，0 失败 | 0 |
| partner MySQL | 500 条，5 失败 | 500 条，1 失败 | 0 |
| custops / site / ops sqlite | — | 69 / 298 / 37 条，0 失败 | 没跑改前的 |

- 网关剩下的 18 条改前就失败：DashboardRuntimeQuery 5、FormsGateway 5、SystemApps 4、MemberMenuGrant 2、FormDesignerMaintain 1、SystemColumns 1。
- market 在 MySQL 上剩的 9 条都在 SiteItems（官网模板上架），改前就失败，sqlite 上通过；原因没查。partner 那 1 条是 MySQL 存 JSON 会重排字段顺序，断言写得太严。
- MySQL 并发：billing、market、partner 的并发测试改后全过。新写的两条退款并发在旧代码上都失败（实付 1000 分，旧代码退出 1700 分），新代码通过。
- 重现：路径检查 75 条里旧代码失败 42 条；双审新测试旧代码 billing 5 条失败 4 条、partner 3 条全失败、market 1 条失败；退款、选项和上限 12 条旧代码全不过；规则条数 1 条旧代码失败。新代码全过。
- 真 HTTP（网关、用户、企业、规则、billing 真服务 + MySQL，支付渠道是本机假的）：充值（微信、对公转账、重复通知）→ 新购 → 续费 → 资源包 → 升级 → 四种订单退款 → 原路退款和四路并发 → 伙伴结算付款 → 佣金入账，全部检查通过。每一步余额和手算逐分一致：企业 11 为 20061.20 元，企业 12 为 56010.00 元；对账 2 家 0 处不平。
- 前端类型检查：这次改的 5 个文件 0 个错误。整个前端有 140 个错误，都在别的文件里。
- 误伤：开发站 24 万多条访问记录里，没有一条正常请求会被新规则拒绝；中文文件名、带点的文件名、编码参数实测正常。

**RT1 这一轮（双审收紧，sqlite 全量）**

「改前」是这一轮动手前的代码。两次快照之间工作区里有别的同事的改动，所以条数差不全是我加的。

| 项目 | 改前 | 改后 | 新增失败 |
|---|---|---|---|
| billing | 218 条全过 | 226 条全过 | 0 |
| market | 304 条，0 失败 | 307 条，0 失败 | 0 |
| partner | 500 条，1 失败 | 504 条，同 1 失败 | 0 |
| custops | 69 条全过 | 73 条全过 | 0 |
| site | 301 条全过 | 302 条全过 | 0 |
| ops | 37 条，0 失败 | 39 条，0 失败 | 0 |
| ai | 1451 条，1 失败（AI 鼠标的测试，不是我的） | 1473 条全过 | 0 |
| 网关 | 758 条，18 失败 | 793 条，同 18 失败 | 0 |
| jdy-ops-client | — | 4 条全过 | 0 |

- partner 那 1 条是测试环境照抄了 `.env.example` 里「管理员不能读任意文件」；改成测试要的值后单独重跑通过。
- 重现：新写的测试放到改前代码上全部失败，billing 9、market 3、partner 4、custops 4、site 1、ai 3、ops 2、网关 1。多数直接放行；ops 有 1 条是因为旧表没有停用名单，market 有 1 条是旧代码没检查就往下走而报错。
- 真 HTTP 加真文件（ops 计划任务写表，billing 读表）9 步全部符合预期：没有表、没登记、本人、已停用、表过期、拷来的旧表都被拒，恢复更新后通过。

**没跑**
- RT1 这一轮没跑 MySQL 和并发（没有改加锁和建表），没在完整靶场里走，没在多台机器上实测同步，没点页面。
- 页面在浏览器里点一遍、前端完整构建。
- 真 HTTP 里没有走伙伴服务和市场服务自己的页面，这两块靠它们的测试覆盖。
- 规则条数补丁在 rules-service 上只验证了能打上、重复执行不再改、语法正确；接口效果是经网关验证的。

### R18 返工的测试（2026-12-16，开发机隔离目录，都用 jdy-safe-run 以 nobody 跑）

**真 HTTP**
在 MySQL 临时库上起 ops、billing、partner 三个真服务（php -S），用 curl 走网关头访问。旧代码是 git HEAD 的版本。

| 场景 | 旧代码 | 新代码 |
|---|---|---|
| 同一人两个账号（7 发起钱包调整，8 批准） | 通过（APPROVED） | 8 没证件：`STAFF_IDENTITY_MISSING`；7、8 证件摘要相同：`TWO_PERSON_REQUIRED`；另一位超管 5 批准：通过 |
| 证件登记 | — | 超管甲提交，甲自己复核：`TWO_PERSON_REQUIRED`；乙复核：通过；同一证件登记到小号：`IDENTITY_TAKEN`；命令行引导两位超管：成功 |
| 没登记的平台超管 9 | 第一个请求就自动成为员工，批准了超管 2 发起的钱包调整 | 不自动登记，批准：`STAFF_NOT_REGISTERED` |
| 余额 99.75 元，4 路同时各提 30 元 | 4 张全挂出（共 120 元）；逐张双审后前 3 张执行，第 4 张在 billing 执行时 `INSUFFICIENT_BALANCE`，钱包剩 9.75 元，没超付 | 3 张 200、1 张 402；3 张双审后执行，钱包剩 9.75 元 |

**phpunit**（新代码）
| 服务 | 结果 | 说明 |
|---|---|---|
| billing | 227 个，1 个失败 | 失败的是 RT1 对照表测试的旧错误码清单。修后 RT1StaffReviewTest 9 个跑过并通过，没再跑全量 |
| market | 308 个，通过 | 跳过 22 |
| partner | 506 个，1 个失败 | 失败的是 FileProxy，开发机测试环境变量的老问题，和以前一样 |
| custops | 73 个，通过 | |
| site | 315 个，通过 | |
| ops | 43 个，通过 | 跳过 1，含新的 R18PersonReviewTest 4 个 |
| ai | 1474 个，通过 | |
| 网关 | 806 个，18 个失败 | 和以前同一批旧失败，没有新增；ConfigChange 和 OpsPerm 42 个通过 |
| 公共包 SameStaffTest | 5 个，通过 | |
| partner 并发（MySQL 临时库） | 21 个，通过，0 跳过 | 含 WithdrawRaceTest |

**旧代码重现**（只把 partner 的两个文件换回 HEAD）
- `test_withdraw_requests_cannot_exceed_balance`：失败，应 402 实为 200。
- `WithdrawRaceTest`：失败，4 张都挂出。

**没跑**
- 前端的类型检查和构建。
- 网关「同一人」的真 HTTP（只有 phpunit）。
- billing 执行不超付没写单独的 phpunit，用上面的真 HTTP 确认。
- 正式站上什么都没跑。

### R18 第二包追加：专属报价锁误锁公开规格（RT3）

**问题**
- 市场的 `DealLocks::lock` 和 `commit` 没先判断规格是不是专属的，只有确认单的 `assertFree` 判断了。
- 靶场预置的报价指向公开规格 1，结果所有企业买进销存都在下单时 409「这份报价已经下过单了」。
- 这个 409 的提示和数据里带着甲企业的报价号和订单号。
- 另一个后果：付款时 `commit` 还会把别人的报价标成已下单。

**改法**（只改工作区）
- `market-service/app/Modules/Promo/Services/DealLocks.php`
  - 找报价时先确认规格是专属的（`private_company_id` 不为空），公开规格一律不占用、不标记。
  - 冲突的 409 不再带报价号和订单号，提示改成「已用在一张还没付款的订单上，请到我的订单付款或取消」。
- `market-service/database/migrations/2026_12_16_400001_create_market_auto_renew_tables.php`：上线时补订单号的那段也只补专属规格上的报价。已经跑过这个迁移的库不会重跑，不受影响。
- 测试：`market-service/tests/Modules/Quote/QuoteGuardTest.php`
  - 原来断言提示里含订单号，改成断言应答里不含订单号、报价号。
  - 新增「报价指向公开规格」用例：多家企业照常下单、付款，报价不被占用、状态不变；报价上挂着别家订单号时，应答里也看不到。

**测试**（开发机隔离目录，nobody 运行）
- 真 HTTP：market 和 billing 两个真服务，sqlite 文件库。预置甲企业已下单的报价，指向公开规格 1。
  - 旧代码：企业 6、7、8、9 下单都是 409，应答里有甲企业的报价号和订单号。
  - 新代码：4 家都下单成功（billing 真建了支付单），应答里没有甲企业任何编号，两份预置报价状态不变。
- phpunit：
  - 新代码 market 全量 309 个通过（跳过 22）。
  - 旧代码跑 QuoteGuardTest：新增和改过的两条失败，其余通过。
- 没跑：真 HTTP 的付款回调（commit 路径只有 phpunit 覆盖）；正式站没碰。

**同类排查**（market 里所有在错误信息或错误数据里带编号的地方）
- 优惠券：只在券属于本企业时才提示券号，别家的券一律「不存在」。
- 安装任务号、已拥有授权号、推广活动号、售后行号：都是本企业自己的。
- 订单、需求单、工单查询：都按企业或角色限定，查不到返回 404。
- 没发现其他把别家编号带进错误应答的地方。billing、partner 没有排查。

**对正式站的影响和上线**
- 只有市场服务的代码变化，没有新迁移，不需要改配置。随 R18 第二包换 market 即可。
- 正式站如果有指向公开规格的报价数据，换代码后那个公开规格就恢复可买。
- 前端如果曾经从 409 的数据里读 `quote_no`、`order_no`，现在读不到了。工作区里没有前端读这两个字段。
- 回退：换回旧文件。

### R18 第二包追加：「平台管理员（过渡）」不再动钱（RT1 补测，enforce 档）

**问题**
RT1 把 `JDY2_OPS_RBAC_ENFORCE` 切到 on 后补测：过渡角色带全部财务权限点，plat_admin 能建调账单、批退款、确认对公转账，都返回 200。另外查到一个旁路：过渡角色有「入驻流程：修改」，可以把自己加进资金审核岗，然后去批伙伴提现。

**改法**（只改工作区）
1. `ops-service/app/Rbac/BuiltinRoles.php`：过渡角色去掉下面这些点。新装的库直接不带，已有的库由迁移收回。
   - 调账：`ops:finance:adjust:*`
   - 授信、充值单：`ops:finance:credit:*`
   - 对公转账确认：`ops:finance:transfer:approve`
   - 退款：`ops:finance:refund:*`
   - 伙伴结算付款和审批：`ops:finance:settlement:edit`、`ops:finance:settlement:approve`
   - 佣金规则和账单审批：`ops:promo:commission:approve`
   - 赠送额度：`ops:billing:grant:create`
   - 市场双审单复核：`ops:market:dual:approve`（含赔付，也含商品召回、强制下架等不动钱的复核）
   - 财务的查看点都保留。这些动钱的操作只给财务（发起和对公转账确认）、财务主管（全部终审）和超级管理员。运营经理原本就有市场双审。
2. 新增迁移 `ops-service/database/migrations/2026_12_28_000002_revoke_money_from_platform_admin.php`：
   - 从已有库的过渡角色一次性删掉上面这些点，只删不加，角色版本加 1（基于旧版本的待复核角色变更单复核时会报版本过期）。
   - 写 `ops.platform_admin.money_revoked` 日志。回退代码不会加回。
3. 网关 `overlay/newcube/backend/config/jdy2_ops_perm.php`：改资金审核岗（`PARTNER_REVIEW`，伙伴提现、保证金退回、违约金冲回的复核人名单）的成员，要 `ops:finance:refund:approve`。其他审核岗照旧。
   - `server/36-ops-service.sh` 把 `JDY2_PARTNER_DUAL_REVIEW_POST` 写进网关 .env，保证岗位编码和 partner 一致。
4. 测试：
   - `ops-service/tests/Unit/RbacCatalogTest.php`：过渡角色没有这些点，财务主管和超管有。
   - 新增 `ops-service/tests/Feature/R18PlatformAdminMoneyTest.php`：已有库收回、别的点不少、财务主管不受影响、幂等、持有人看不到这些点。
   - `overlay/newcube/backend/tests/Feature/Jdy2OpsPermGatewayTest.php`：资金审核岗路由。

**只在 enforce=on 时生效**
动钱接口的权限点由网关判断，off 或 shadow 档不拦（shadow 只记日志）。所以只要正式站还没切到 on，这次改动对正式站的实际操作没有影响。

**测试**（开发机隔离目录，nobody 运行）
- 真 HTTP：起了网关（`JDY2_OPS_RBAC_ENFORCE=on`）、ops、billing 三个真服务。users、company 用替身，只负责认人；partner 没起。
  - 旧代码：u7（过渡角色）建调账单 200、建退款单 200、批超管的调账单 200、批退款 200、确认对公转账 200。改资金审核岗时请求过了网关权限，只因为 partner 没起返回 503。
  - 新代码：上面六项都是 403 `OPS_FORBIDDEN`，看财务列表照常 200。财务主管 u8 批调账、批退款、确认转账都是 200；超管 u5 发起、u2 审批是 200；财务 u9 确认转账是 200；u8 改资金审核岗通过了网关权限（之后因为 partner 没起返回 503）。
  - 升级路径：用旧代码建库（过渡角色带 9 个动钱的财务点），换新代码跑迁移后变成 0 个，结果和新库相同。
- phpunit：
  - 新代码 ops 44 个通过（跳过 1）。
  - 网关全量 807 个：修正一处断言写错后，剩下 18 个失败，都是原来那批。按 OpsPerm、ConfigChange、Partner、Billing 过滤跑 106 个，全部通过。
  - 旧代码跑网关 OpsPerm 测试：资金审核岗那条断言失败，符合预期。
  - 旧代码跑 ops RbacCatalogTest：失败，但是先倒在别人更早的改动（上线准备的点）上，不能算这次的重现。这次的重现以真 HTTP 为准。
- 没跑：伙伴提现的真 HTTP。网关这一道拦在 partner 之前；岗位成员的检查本来就在 partner，没有改。

**正式站迁移**（现状：只有 2 名平台超管）
1. 只读核对，不改数据：
   - 有没有人持有过渡角色：`SELECT s.id, s.linked_user_id, s.status FROM jdy2_ops.ops_staff s JOIN jdy2_ops.ops_staff_roles sr ON sr.staff_id = s.id JOIN jdy2_ops.ops_roles r ON r.id = sr.role_id WHERE r.code = 'platform_admin';`
   - 资金审核岗里有谁：`SELECT m.user_id FROM jdy2_partner.pf_review_post_members m JOIN jdy2_partner.pf_review_posts p ON p.id = m.post_id WHERE p.code = 'PARTNER_REVIEW';`
   - 当前档位：jdy2.conf 的 `JDY2_OPS_RBAC_ENFORCE`。
2. 如果第一条查出 0 人（预计如此，正式站只有 2 名超管）：这次收回对任何人都没有影响。资金审核仍由两位超管做（两人都要按「R18 返工」一节登记证件）。直接随第二包上线。
3. 如果查出有人在做资金审核：上线**之前**，由两位超管用角色变更双审给他们授「财务」或「财务主管」，复核通过后再上线。
4. 资金审核岗里如果有既不是超管、也不是财务的人：不影响他已经在岗（岗位成员不会被删），但以后改岗位成员只有超管和财务主管能做。
5. 上线顺序：换 ops-service，跑迁移（36 会跑），再跑 `ops:sync-permissions`；重跑 36，把岗位编码写进网关 .env；换网关并重建配置缓存。
6. 上线后：用两位超管的账号各进一次「财务中心」确认能操作；查 ops 日志里有没有 `ops.platform_admin.money_revoked`，记下收回了哪些点。
7. 回退：代码可以换回，被删的点不会自动回来。确需加回，走角色变更双审（不建议）。

**影响和误伤**
- 持有过渡角色的人不能再做上面这些操作，也不能复核市场双审单（含商品召回、强制下架）。正式站目前预计没有这样的人。
- 资金审核岗以外的审核岗照旧。
- 没有收回的点：客户运维单里的「赠送点数、资源包、天数」（发起是 `ops:customer:gift:create`，复核是 `ops:customer:ops-request:approve`）。它们走客户运维的双人复核，不在这次要求的范围里。是否也收，请统筹定。

### R18 第二包补丁：换下来的证件不能转给别的账号（RT1「R18 第二包补测」中危）

**问题**
- 复现：员工 X 用证件 N1 发起调账 → X 改登记成 N2 → N1 再登记给新员工 Y → Y 批 X 的调账，钱入账。
- 原因有两个：换下来的证件没有锁住；审批时只比两人当前的证件。

**改法**（只改工作区）
1. **换下来的证件留在历史里，不能再登记给别的员工**（第 2 条要求，选的是「直接拒绝」）。
   - ops 新表 `ops_staff_identity_history`。换证件时，旧摘要记进这张表。
   - 登记证件时，如果这个摘要是另一位没离职员工以前用过的，返回 409 `IDENTITY_TAKEN`（数据里 `retired: true`）。
   - 本人换回自己以前的证件可以。离职员工的证件可以登记给新账号（同一人重新入职）。
   - 为什么选拒绝：另一个方案是「至少在换下之前发起的单子上认作同一个人」，要靠每张单子记下证件，覆盖不全；而且旧证件一旦能挂在别的账号上，以后每次比较都要追时间线。直接拒绝更简单，也没有正常场景需要把一个人的旧证件给另一个账号。真登记错了，由运维在服务器上处理（见下面「误伤」）。
2. **审批时比「现在的 + 以前的」证件**（第 1 条要求，实现方式和要求的写法不同，理由如下）。
   - 对照表新增 `past` 字段：每个账号以前换下来的证件摘要。
   - 公共包 `SameStaff::same` 和网关 `OpsStaff::sameStaff`：两个账号的「现在 + 以前」证件只要有一个相同，就认作同一个人。ops 自己的角色变更复核也一样。
   - 要求的写法是在发起时把发起人证件记到单子上，审批时比两样：审批人当前证件不能等于单上记的，也不能等于发起人当前的。
     - 单上记的证件，就是发起人在发起时的证件，它要么是发起人现在的证件，要么在发起人的历史里。审批人当前的证件也在审批人的集合里。所以这两样比较，都被「两人全部证件有没有交集」覆盖，而且更严。
   - 没有在 billing、partner、market、custops、site、ai、网关七处每张单子加列，原因：
     - 要改七个服务的表和所有发起入口，改动面大，漏一个入口就有洞。
     - 老单子（第 3 条）没有记录，照样要另做兜底。
     - 现在一处改动（公共包和网关的比较），所有双审入口都生效，老单子也一并覆盖。
3. **老单子和过渡期**（第 3 条要求）。
   - 老单子按当前对照表判断。因为对照表带了 `past`，老单子同样会拦住「旧证件换了账号」，不需要单子上的记录。
   - 上线迁移会从已通过的 `staff.identity` 变更单回填历史：单子里登记过、但已不是该员工当前证件的摘要，都记成历史。靶场里已经被转登记的数据，迁移后就能拦住（见测试里的「升级」）。
   - **过渡期风险**：
     - 用命令行引导登记的第一张证件不留变更单。如果它在上线前又在界面上被换掉，这张旧证件回填不到历史。证件登记还没在正式站上线，正式站没有这种历史数据，不受影响。受影响的只有靶场，上线后请跑交接单里的只读查询核对。
     - 每个服务读到新对照表前（约 1 分钟），仍按旧规则比较。
4. 涉及的文件（都在工作区）：
   - 公共包：`packages/jdy-ops-client/src/SameStaff.php`、`tests/SameStaffTest.php`
   - 网关：`overlay/newcube/backend/app/Support/Jdy2/OpsStaff.php`、`tests/Feature/Jdy2ConfigChangeGatewayTest.php`
   - ops 新增：迁移 `database/migrations/2026_12_28_000003_create_ops_staff_identity_history.php`（建表和回填）
   - ops 修改：`app/Rbac/Identity.php`、`RoleChangeService.php`、`StaffMap.php`、`tests/Feature/R18PersonReviewTest.php`
   - 其他服务不用改代码，换 packages 即可。

**测试**（开发机隔离目录，nobody 运行，ops 和 billing 真服务，sqlite）
- 真 HTTP，按 RT1 的四步：
  - 旧代码：第 3 步把 N1 登记给 Y，提交和复核都 200；第 4 步 Y 批 X 的调账 200，钱入账（企业现金从 100000 变成 110000 分）。
  - 新代码：
    - 第 3 步返回 409 `IDENTITY_TAKEN`，提示「这个证件是员工 #3 以前登记过、后来换掉的」。
    - 第 4 步，Y 没有证件，返回 `STAFF_IDENTITY_MISSING`。
    - 人为把 N1 写给 Y（模拟上线前已经转登记的数据）后，Y 再批，返回 403 `TWO_PERSON_REQUIRED`。
    - 超管 u5 批 X 的调账：200。正常换证件（第 0、2 步）：200。
  - 升级路径：前四步用旧代码做（N1 已经在 Y 名下），换新代码跑迁移。回填后对照表 `past` 里有 X 的 N1，Y 批 X 的单子返回 403，超管照常批。
- phpunit（新代码）：
  - ops 45 个通过（跳过 1），含新用例「旧证件不能转给别的账号、已有这种数据时仍认作同一人、换回自己以前的证件可以」。
  - billing 227 个、market 309 个通过。
  - 公共包 SameStaffTest 6 个通过。
  - 网关全量 799 个，18 个失败，都是原来那批。ConfigChange 和 OpsPerm 43 个：第一次有 1 个凭证时间相差 1 秒的抖动失败，属于原有用例，重跑通过。
- 旧代码重现：
  - 公共包旧代码跑新的 SameStaffTest：`test_past_identities` 失败。
  - ops 旧代码跑新用例：报错（旧代码没有历史）。
- 没跑：partner、custops、site、ai 全量（这次它们只换公共包，比较规则只在对照表带 `past` 时更严）；正式站没碰。

**上线**
- 随第二包：换 packages 和 ops，跑迁移（建表和回填），重写对照表；再换各服务和网关。
- 顺序反过来也不出错：旧读者不认 `past`，只是暂时按旧规则比较。
- 只读核对：`SELECT staff_id, source, retired_at FROM jdy2_ops.ops_staff_identity_history;` 看回填结果。另外核对「同一摘要在两位没离职员工的现在或历史里出现」的情况，应当是 0 行：`SELECT h.digest FROM jdy2_ops.ops_staff_identity_history h JOIN jdy2_ops.ops_staff s ON s.identity_digest = h.digest AND s.id <> h.staff_id AND s.status <> 'left';`
- 回退：换回旧代码即可。新表留着不影响旧代码，旧代码只是不再拦这个口子。

**误伤**
- 真登记错了（例如把 B 的证件误登记给 A，再改正）：这张证件留在 A 的历史里，B 本人登记不了，A 和 B 也会被认作同一个人、不能互审。处理办法：运维在服务器上删掉 A 的这条历史（只读核对后执行一条删除，留工单）。没有做界面入口，因为这本身就是一个能放开口子的操作。
- 离职员工的证件给了新账号：两个账号被认作同一个人。旧账号已离职，不影响审核。

**第 4 条：审核岗成员变动要不要走双审（只给建议，没改）**
- 现状：超管带二次验证，可以一个人改资金审核岗（PARTNER_REVIEW）的成员，当场生效。上一包之后，只有超管和财务主管能改。
- 判断：**建议走双审，但不急，可以排在第三包。**
  - 不算绕过的理由：资金单本身仍要两位不同的人（现在按证件和历史判断）。一个人把自己加进岗位，也凑不出第二个人。
  - 仍建议收紧的理由：岗位成员就是「谁能批提现、退保证金」的授权，和授「财务主管」角色是同一件事，后者已经要双审。一位超管能单独把一个不合适的人（不是同一个人，所以证件拦不住）放进岗位，第二道关就变成一位超管加一位他选的人。
- 建议做法（二选一）：
  1. 资金审核岗不再在 partner 维护名单，改成 ops 的一个权限点（例如 `ops:finance:withdraw:approve`），通过对照表带给 partner。授权走现成的角色变更双审，partner 只认这个点。
  2. 继续在 partner 维护，但改资金审核岗的成员走 ops 变更单（一人提交、另一位超管复核）。
  - 推荐第 1 种：复用现有的双审、证件和留痕，各服务读法统一。
- 在那之前，至少把岗位成员的每次变动写进审计日志，并通知另一位超管（现在只有通用操作日志）。

## 9. 没做的
- 正式站前面的 CDN 会不会先改写路径，没有测。不管它改不改，网关看到的都是同一个路径。
- 链接检查不做域名解析：一个公网域名解析到内网地址，这里发现不了。服务端不会去访问这些链接。
- 没有部署，没有连正式站。
