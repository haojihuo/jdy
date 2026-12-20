# R3 · 功能完整性与前后端一致性复核（只读，2026-12-07）

> 复核员 R3。依据：product/12 §0/§7/§8、product/13 §3/§5/§8、P1~P6、交接单 A~J。按当前工作区代码判断（K 同时在改，已修复的项标注「当前已修复」）。
> 方法：服务器 `/tmp/jdy2-review-R3` 副本里对 partner-service、billing-service 跑 `php artisan route:list --json`（382 / 92 条路由，用完已删除）；脚本提取 6 个 `partner-*.ts` 加 `billing*.ts` 的 368 个请求，逐条和路由表匹配；再逐模块核对参数、返回字段和枚举（core/flow、coop、score/delegation/sandbox 三组并行核对，抽查确认了关键项）。
> 严重度：**P0** 主流程走不通；**P1** 某功能不可用；**P2** 体验或显示问题。

## 一、需求对账

用户的 10 条原始需求按 12 文档开头的专题表还原（原文没有单独留档）。

| # | 需求 / 拍板 | 后端 | 前端 | 结论 |
|---|---|---|---|---|
| 1 | 申请门槛条件库（AND/OR、逐条进度、去完成） | Eligibility（MetricCatalog、门槛集、绑定、强制重算闸 ApplicationGate） | partner-join 门槛进度；平台 partner-conditions | **部分**：平台端条件编辑器字段名不一致（value_type、参数 key/name），条件保存会坏（P1-7） |
| 2 | 钱包类型、伙伴套餐、赠送、入驻门槛、入驻工作流 | billing H3 钱包类型；Core 套餐、礼包；Flow 13 种节点（esign、subflow 预留） | partner-plans、partner-wallet-types、partner-flows 画布、partner-join 节点页 | **部分**：套餐编辑器里 ENUM 权益下拉是空的（P1-3）；考试/培训节点走不完（P1-1）；「复制流程」得到空流程（P1-9） |
| 3 | 角色类型 = 能力集，一主体多身份 | Core role-types、24 项能力、互斥/依赖、多身份合并 | partner-roles | **部分**：勾选带前置的能力时角色编辑器报错（P1-2）；种子资质 map 被前端改写成数组（P2） |
| 4 | 服务商名录、伙伴主页 | Coop DirectoryService（L1–L5 条件、付费加权 ≤15）、ProfileService 审核 | directory、profile、partner-center/profile、platform partner-directory | **已实现**（只有 P2） |
| 5 | 合作撮合、意向邀约、公海、临时对话、邮件 | Coop CoopService、OutreachService、PoolService、ChatService | cooperations、customers、pool、partner-coop | **已实现**（只有 P2） |
| 6 | 评分、标签、评价、投诉申诉 | Score 模块（7 维、影子期、标签规则、处罚规则） | feedback、score、platform partner-score、complaints | **已实现**；首页卡片的标签显示成 code（P2） |
| 7 | 不同角色能力不同（硬件不能搭建），菜单按能力裁剪 | MenuContext 按状态 × 团队角色 × 能力裁剪；HW_SP 不勾委托能力 | partner-routes.ts | **已实现** |
| 8 | 委托授权与沙箱 | Delegation、Sandbox、installer、网关 Guard/DesignLock、users 委托身份 | delegations、workbench、delegation-review、delegate-enter | **部分**：数据维护委托提交后无法审核通过（**P0-1**）；驳回、预览等几处断开（见下） |
| 9 | 升级、降级、加身份、退出、续费流程；生命周期与计费 | Core PartnerLifecycle、LifecycleRunner、ExitSettlement；Flow 默认流程 | memberships、partner-join | **部分**：续费从 partner-join 发起后看不到付款入口（P1-6）；升级不收保证金，生效后马上被打「保证金不足」（P1-5） |
| 10 | 应用市场上架、伙伴作品（预留） | 能力 CAP_LIST_SOFTWARE/HARDWARE、权益 p_market_listings 已建 | 无页面 | **按设计预留**（12 §4.6） |
| D1 | 预存款只存不出，退出转现金 | ExitSettlement `transfer-to-cash` | 退出确认文案 | 已实现 |
| D2 | 委托身份，不发临时账号 | users-service exchange/exit，网关 Jdy2DelegationAuthController | delegate-enter | 已实现；倒计时用了授权到期时间，没用 8 小时 token 到期时间（P2） |
| D3 | ai_payer 可改客户出、可设上限 | DelegateContext、`PUT ai-payer`、ai-service 透传 | 详情抽屉「修改」 | 已实现 |
| D4 | 设计锁，超管强制解锁 | Jdy2DelegationDesignLock、dlg_design_locks | — | 已实现（第二批才生效） |
| D5 | 权益叠加（相加、取大、取或；多身份取大） | billing H5 grants、PartnerEntitlements | 权益表 | 已实现 |
| D6 | 可被搜到（脱敏）、每周邀约数、新客线索 | billing 计量项 partner_outreach_weekly 已进种子；Coop LinkageService、NewLeadService | 联系偏好设置 | **部分**：见 §7.1 |
| D7 | 付费排序 ≤15%，推广位标注 | DirectoryService PAID_HARD_CAP | 名录卡片 promo | 已实现 |
| D8 | 处罚全部可配 | Score Defaults、处罚规则 CONFIRM | platform partner-score | 已实现 |
| D9 | 违约账单 | Score PenaltyBills（双人）→ billing H4 | complaints（平台）、wallets（伙伴） | 已实现。未缴罚单原先被隐藏，**当前已修复**（后端补了 unpaid_cents） |
| D10 | 退款一律退到余额；年费自愿退出不退 | ExitSettlement refund-to-cash，exit_fee_refund=NONE | — | 已实现 |
| D11 | 主体类型按角色配置 | Core subject_types、qualifications、threshold_by_subject | partner-join | **部分**：自然人在前端没法申请（P1-4） |
| D12 | 全量做、分批上线（两个开关） | config delegation_enabled、sandbox_enabled；菜单随开关裁剪 | — | 已实现；开关关闭时界面提示不足（P2） |
| D13 | 示例数值 | 见第四节 | — | 已实现 |
| 7.1 | 新客线索：扫描新企业、分配（平台先跟，N 天后给伙伴）、24 小时首联、超时收回扣分、保护期 14 天、企业可关闭 | NewLeadService（nc_mode=platform_then_partner、24h、14d、CAP_OUTREACH_POOL）；偏好里有 allow_new_lead | platform partner-leads；pool「分给我的新客」 | **部分**：没找到注册协议里「平台及其授权合作伙伴可能联系您」的条款（P2，合规）；线索地区显示成原始 code（P2） |
| 7.2 | 违约账单：双人、冻结、申诉期、扣款顺序、待缴打 ARREARS | PenaltyBills + billing penalties execute/cancel | complaints、wallets 补缴 | 已实现 |
| 7.3 | 主体类型：企业、个体户、自然人；软件服务商只允许企业/个体户，渠道三种都行 | 种子 SW_SP=[ENTERPRISE, INDIVIDUAL_BUSINESS]，CHANNEL 三种；自然人门槛跳过 | partner-join | **部分**：前端从不传 `subject_type=NATURAL_PERSON`；`/me` 的 person_subject 和 person_memberships 前端也不读（P1-4）；主体类型显示字典和后端枚举不一致（P2） |

## 二、前后端不一致清单

### 2.1 路由存在性
368 个前端请求里 364 个能直接匹配到路由（方法和路径都对）。剩下 4 个：
- `partner-core.ts:223` GET `/api/v1/billing/typed-wallets/{code}/transactions`、`partner-core.ts:745` PUT `/api/v1/billing/admin/wallet-types/{code}`：脚本误报，两条路由在 billing 里都存在。
- `partner-delegation.ts:335/340` POST `/api/v1/auth/delegate/exchange|exit`：不在 partner-service，由网关 `Jdy2DelegationServiceProvider.php:80-81` 提供，存在。
- **`partner-flow.ts:950` GET `/api/v1/partner/admin/wallet-types`：partner-service 没有这条路由（P2）。** 钱包类型在 billing 的 `/api/v1/billing/admin/wallet-types`。流程设计器用 `safe()` 包了一层，会回落到种子默认值，所以不会报错，但平台新建的钱包类型在缴费节点里选不到。

网关转发：`PartnerBridgeServiceProvider.php:48-49` 和 `BillingBridgeServiceProvider.php:48-49` 都是通配转发，没有遗漏。

### 2.2 参数、字段、枚举不一致

| 严重度 | 前端 | 后端 | 前端期望 vs 后端实际 |
|---|---|---|---|
| **P0-1** | `views/service-provider/delegations/components/detail-drawer.vue:78,361`（「提交与审核」页签只在 hasBuild 时显示，抽屉里没有通过/驳回按钮）；`delegation-review/index.vue:434-443` 的按钮要求 `review.status==='READY'` | `Delegation/Services/DelegationService.php:670` 数据类委托提交时不建沙箱差异；`Sandbox/Services/SandboxService.php:298` 返回 404「这次提交还没有差异」；`allowedActions`（:132）对 SUBMITTED 返回 approve/reject | 前端认为每次提交都有沙箱差异，数据维护委托实际没有。**数据维护委托提交后企业无法通过或驳回，一直停在 SUBMITTED** |
| P1-10 | `delegation-review/index.vue:334` 发 `{comment, comments:{}}` | `Delegation/Http/Controllers/CustomerController.php:226-228` 只读 `comments` | 只填总体意见时驳回报「驳回请写明修改意见」；通过时总体意见也丢了（第二批沙箱打开后才会遇到） |
| P1-11 | `delegation-review/index.vue:271`、`partner-sandbox.ts:170` 读 `enter_code` | `DelegationService.php:985` issueEnterCode 返回 `{code, expires_at, target}` | 审核页「进沙箱试填」打开的 delegate-enter 没带 code（抽屉里的入口读的是 `.code`，正常） |
| P1-12 | `partner-delegation.ts:96` normalizeDelegation 丢掉了 `submissions`；工作台抽屉没有意见展示 | `Delegation/Http/Controllers/WorkbenchController.php:63` 返回 `submissions[].comments` | 伙伴看不到企业的驳回意见 |
| P1-13 | `platform-manage/partner-delegations/index.vue:256-272` 只有暂停和终止 | `Delegation/Http/Controllers/AdminController.php:69` 有 resume；`DelegationService.php:307` 规定平台暂停的只能由平台恢复 | 平台暂停的委托没人能恢复（暂停提示文案还说「企业可以在详情里恢复」） |
| P1-14 | `detail-drawer.vue:437,441` 读 `c.msg`、`used`；`partner-delegation.ts:238` 丢掉 `blocking_lint` | `SandboxService.php:183` 返回冲突 `{key,type,name,reason,resolution}`、额度问题的 `need` 字段 | 抽屉里的发布预检显示不出阻断原因，也提交不了 conflict_resolutions（审核页可以） |
| P1-1 | `views/partner-join/components/nodes/node-exam.vue:117` 读 `exam.trainings[]{done,confirmed_at}` | `Flow/Services/InstancePresenter.php:276-293`、`ExamService.php:235` 返回 `exam.training.items[]{seconds,confirmed}` | 培训节点永远完成不了。种子流程没用考试节点，平台加了才会遇到 |
| P1-2 | `platform-manage/partner-roles/modules/role-editor.vue:163` 对 `system_requires` 调 `.filter` | `Core/Http/Controllers/Admin/CatalogAdminController.php:32` 用 `(array)$c + [...]`，左边优先，所以下发的是原始 JSON 字符串；解码后也是 `{any_of:[]}` 对象 | 勾选 CAP_DIRECTORY 这类带前置的能力时，计算属性抛 TypeError |
| P1-3 | `partner-plans/modules/plan-entitlements.vue:74`、`components/partner/partner-entitlement-table.vue:55` 要求 `enum_options` 是数组 | `CatalogAdminController.php:37`，同一个 `+` 问题 | p_commission_tier、p_settlement_cycle、p_support_level 下拉为空，设不了值 |
| P1-5 | `views/partner-center/wallets/index.vue:83`：shortfall = (required − available) + arrears_cents | `Core/Http/Controllers/WalletController.php:46` 返回的 arrears_cents 已经是 required − available | 保证金「差/补缴」金额翻倍，补缴单也按翻倍金额预填 |
| P1-7 | `partner-conditions/components/rule-condition.vue:43,119-135` 读 `metric.value_type`、参数的 `p.key`/`p.name` | `Eligibility/Metrics/MetricCatalog.php:57-59,116` 返回 `type`，参数是 `{name:<key>, label}` | 所有指标都被当成字符串，比较符不对，参数存成 `params["undefined"]`；流程设计器的条件分支复用这个编辑器，同样受影响 |
| P1-8 | `platform-manage/partner-reviews/index.vue:159` 期望 `{done, failed[]}` | `Flow/Runtime/ReviewService.php:416-430` 返回 `[{task_id, ok, code, message}]` | 批量审核全部失败时也提示「完成」 |
| P1-9 | `partner-flows/components/flow-list.vue:85` 发 `copy_from` | `AdminDefinitionController.php:40`、`DefinitionService.php:46` 不读这个字段 | 「复制流程」建出来的是空流程 |
| P1-15 | `partner-reviews/index.vue:73` 发 keyword、flow_code、role_id、purpose、node_type | `AdminRuntimeController.php:24-45` 只按 scope、status、overdue、instance_no 过滤 | 审核工作台的筛选条件不起作用 |
| P2 | `partner-reviews/review-detail.vue:354` 发 `addsign_mode:'parallel'` | `AdminRuntimeController.php:73` 只接受 before/after | 选并行加签必定返回 422 |
| P2 | `review-detail.vue:227` 读 `r.pending` | `Interventions.php:55` 返回 `{status:'PENDING', dual_review:true}` | 需要双人复核的干预，页面提示成「已强制终止」 |
| P2 | `config-payment.vue:110`、`model.ts:166` 用 `BANK_TRANSFER`；`partner-flow.ts:483` 读 `wallet_type` | `Flow/Runtime/PaymentService.php:188,493` 用 `TRANSFER`；`:70` 发 `target_wallet_type` | 渠道码不一致；「入账」列为空 |
| P2 | `config-enterprise.vue:166` 存 `taker` | `ExamService.php:29` 读 `who`；`:41` 也忽略节点配置的及格分、时限、次数 | 考试设置不生效；页面字段名也对不上，失败后总显示「次数已用完」 |
| P2 | `overview/index.vue:203`、`partner-list/modules/membership-card.vue:58` 读 `pending_change` | `Core/Services/PartnerDirectory.php` 的 shapeMembership 没有这个字段 | 「已排期换档」只在身份详情接口里能看到 |
| P2 | `wallets/index.vue:54` 给 PARTNER_ADMIN 也显示充值/补缴 | `WalletController.php:67` topup 只放行 FINANCE | 非财务的伙伴管理员点了得到 403 |
| P2 | `partner-core.ts:384` 把 `qualifications_map` 当数组 | `CoreSeeder.php:152` 存的是 map | 种子资质显示为空，保存后存储形状被改掉 |
| P2 | `overview/index.vue:247` 显示 `score.tags` | `Score/Services/ScoreQuery.php:41` 把显示名放在 `tag_names` | 标签显示成英文 code |
| P2 | `partner-flow.ts` 的 taskRowOf 用 to_plan_code | brief() 已经提供 `to_plan_name` | 任务列表显示套餐 code，没显示名称 |
| P2 | `partner-center/delegations/index.vue:75` 发 `tab=review` | `WorkbenchController.php:39-46` 不认识 review | 「待审核」页签显示全部委托 |
| P2 | `delegate-enter/index.vue:79` 优先读 `d.expires_at` | users-service 的 token 到期时间在 `delegate.token_expires_at` 和顶层 `expires_at` | 倒计时按授权到期算，用户会遇到无提示的 401 |
| P2 | `create-wizard.vue` 忽略模板的 `available` | `CustomerController.php:41` 沙箱关闭时搭建模板返回 `available:false` | 第一批（沙箱关）能选搭建模板，保存时才报「暂未开放」 |
| P2 | `fetchDelegationDataChanges` 不分页 | 后端默认 page_size 20 | 数据变更只能看到最近 20 条 |
| P2 | 前端没有「重试准备」按钮 | PREPARE_FAILED 状态 allowedActions 含 `retry-prepare` | 准备失败后企业只能终止 |
| P2 | Coop 共 11 项：结束原因显示英文 code；清空选填项保存无效；字数上限前后端不一致；取消拉黑可能无效；案例行业显示英文 code；通知深链 `?conversation`、`?tab&id` 被忽略；线索状态筛选含不存在的值；地区显示原始 code；企业回复后意向条消失；主页驳回意见显示字段键；清空需求日期后提交报错 | Coop 各 Service | 不影响主流程，见 Coop 核对 |

> 已核对、没发现不一致的部分：Score 模块全部接口；Coop 的信封格式、请求字段、状态值、分页；Core 的 me、身份、钱包、待办、团队、角色和套餐 CRUD、报表；Flow 的申请、节点、缴费、审核动作；billing 的钱包类型和类型化钱包。

## 三、菜单与路由

- 契约 §8 的 31 个 routeKey 都有 `overlay/vueweb/src/views/**/index.vue`，没有缺失。
- `components/partner/partner-routes.ts` 覆盖全部 31 个：29 个菜单页带 `requiresServerMenu`；`service-provider_profile`、`service-provider_delegation-review` 是隐藏页，activeMenu 分别指向名录和委托与验收；`partner-join`、`delegate-enter` 不带 requiresServerMenu，delegate-enter 由 78 补丁设为 constant 并用空白布局。
- 网关 `InjectPartnerMenus.php` 白名单：SP 4 项、PC 9 项、平台 14 项，共 27 项；另外有 4 个 HIDDEN_KEYS（2 个隐藏页、partner-join、delegate-enter）。MenuContext 产出的 key 都在白名单内，委托开关关闭时三端的委托页都不下发。
- 入口：77 补丁的锚点（router/routes/index.ts、user-avatar.vue、home/index.vue 的 ApprovalApps）在当前代码里都存在。**缺名录页顶部的「成为合作伙伴」横幅（12 §1，P2）。**
- 菜单 P2：委托开关关闭时「委托与验收」直接消失，页面上没有「即将开放」之类的提示。

## 四、种子数据（12 §8）

| 项 | 落点 | 结论 |
|---|---|---|
| 钱包 PREPAID / DEPOSIT | `billing-service/database/seeders/PartnerBillingSeeder.php`（DatabaseSeeder 会调用，迁移里也补缺） | ✓ |
| 计量项 partner_outreach_weekly（3/10/20/30/-1） | `billing CatalogSeeder.php:60` | ✓ |
| 角色 SW_SP / CHANNEL / HW_SP（主体类型、能力、HW 不开放申请且无委托能力） | `CoreSeeder.php:143-171` | ✓ |
| 三档套餐（年费 0/9800/29800，保证金 0/5000/20000，进名录、加权 0/5/15、同时委托 1/10/50、线索 0/20/80、系统数 +2/+20/不限、AI +1000/+10000/+50000、宽限/暂停/停用 15/90/30） | `CoreSeeder.php:200-224` | ✓ |
| 礼包（认证档 2 万 AI 点 + 专业版 3 月；金牌档 10 万 AI 点 + 旗舰版 3 月 + 1000 元赠送金） | `CoreSeeder.php:108-140` | ✓（AI 点分两段发） |
| 渠道一档（门槛实名，每月 10 条线索） | CoreSeeder + EligibilitySeeder TH_CHANNEL；自然人不挂门槛 | ✓ |
| 门槛 TH_SW_STD / CERT / GOLD / CHANNEL | `EligibilitySeeder.php` | ✓；套餐里引用的 code 都存在 |
| 流程 SW_STD_JOIN / SW_CERT_JOIN / SW_GOLD_JOIN / EXIT / RENEW / UPGRADE / DOWNGRADE / ADD_ROLE / REACTIVATE / PROFILE_CHANGE | `FlowSeeder.php` | ✓；角色上的默认流程 code（RENEW_DEFAULT、UPGRADE_DEFAULT、EXIT_DEFAULT）都存在。偏差：①§8.4 的「审核不通过退回上传」没有画成连线，靠审核人手动「退回」（P2）；②§8.4 退出流程里「有在途委托/合作则等待」改由 A 的退出义务清单兜底（可接受）；③上传节点写着「可在页面下载模板」，但没有配置模板文件（P2） |
| 评分默认值（初始 70、进名录 60、主动搜索 70、影子期 90 天、答复超时 −2、关闭 −3、线索超时 −2、处罚规则全部 CONFIRM、四个标签） | `Score/Support/Defaults.php` + ScoreSeeder | ✓ |
| 时限（答复 48 小时、周末顺延；线索首联 24 小时；保护期 14 天） | `Coop/Support/Cfg.php`（pd_config 默认值） | ✓ |
| 审核岗 PARTNER_REVIEW | FlowSeeder 只建了岗位，没有成员 | 部署后需要平台配成员（总控清单里已有这一项） |

## 五、用户视角走查（读代码模拟，按开关初始状态：委托关、沙箱关）

1. **首页看到入口** ✓。企业超管能看到首页 PartnerHomeCard 和头像下拉里的「成为合作伙伴」（can_join 要求超管，且不是平台企业、桥企业、黑名单）。普通成员看不到，这是设计如此。名录页没有横幅（P2）。
2. **申请标准档** ✓。门槛只要求企业认证。点申请后后端强制重算门槛，POST memberships；入驻事件同步派发，B 启动 SW_STD_JOIN，确认协议（至少阅读 10 秒）→ 通过 → 激活。年费为 0，不用缴费。
3. **标准档进名录？** 正确地不进。原因 L1「当前套餐不含进名录权益」。
4. **申请认证档**：partner-join 首页对已持有的角色显示「已是该角色」，要从伙伴中心「身份与套餐 → 升级」进入。UPGRADE_DEFAULT 流程是平台审核 → 补缴差价；同步派发后 by-membership 能取到新实例。卡点：
   - **P1-5：升级流程只收按天折算的年费差价，不收保证金。** 流程结束后 `applyPlanChange(NOW)` 立即换档，不检查保证金（`onChangePaid` 里 PENDING_DEPOSIT 的检查只在非流程分支生效）。之后 DepositMonitor 打上 DEPOSIT_SHORTFALL 标记，拦住新业务，名录 L2 不通过。伙伴得自己去钱包页补缴，页面上的差额还是翻倍的（见 2.2 P1-5）。
   - 年费差价按剩余天数折算：标准档入驻 10 个月后升级，只付约 2 个月的认证档年费，属于设计选择，提醒确认。
   - 升级流程没有「生成主页草稿」和上传营业执照的步骤。名录 L3 要求主页有审核通过的版本，且有 Logo、简介、标签、营业执照，伙伴要自己去「资料与主页」填写并提交审核（P2：引导不足；名录状态接口会给出原因）。
   - 缴费：node-payment 用公共收银台，只能用企业余额付，不能选预存款（H 已知问题；§8.1 写明预存款可以付年费，**P2**）。
5. **进名录** ✓。在新入驻 90 天保护期内不看分数，付费加权按 5%。
6. **企业发起合作** ✓。名录 → 需求单 → 合作申请；只有超管/管理员能看到「我的服务商与合作」。清空需求日期后再提交会报错（P2）。
7. **伙伴答复** ✓。48 小时时限，超时扣分（影子期内只记分不处罚）。
8. **发起数据维护委托**：
   - 第一批 `PARTNER_DELEGATION_ENABLED=false`（审计强制开关未开），三端菜单都不下发委托页，**没有任何「暂未开放」提示**（P2）；直接访问接口返回 FEATURE_DISABLED，前端只弹一个 toast。
   - 委托开关打开、沙箱关闭时：向导里仍能选搭建模板，保存时才报「暂未开放」（P2）。
   - **P0-1：数据维护委托提交后，企业没有任何能用的「通过/驳回」入口，委托永远停在 SUBMITTED，验收和评价走不下去。**
9. **评价** ✓。service-provider_feedback，Score 接口一致。
10. **投诉** ✓。企业投诉 → 平台 complaints 处理 → 申诉。
11. **违约账单** ✓。平台在 complaints 新建，双人审核 → billing PENALTY 冻结 → 申诉期满执行。伙伴在 wallets 能看到并补缴（未缴罚单被隐藏的问题当前已修复）。
12. **续费** ✗ **P1-6**。伙伴中心点「续费」，没有待付单时跳到 partner-join?purpose=renew → POST renew，后端直接建续费单、不走流程（RENEW_DEFAULT 只在 renewal_due 事件里启动）。前端丢掉了返回的 order_no，接着 `fetchInstanceByMembership` 打开**旧的、已通过的入驻实例**，用户看不到付款入口。回到身份卡片后才会出现「去支付」（pending_order_no）。年费为 0 的标准档不受影响。
13. **退出** ✓（P2）。确认框 → partner-join?purpose=exit → 前端已收原因，EXIT_DEFAULT 流程又要填一次原因（重复）→ 平台审核 → 退出结算（名录下架、收回权益、预存款转余额、保证金冻结 90 天）。退出后伙伴中心菜单消失，保证金冻结进度只能在费用中心看（P2）。

## 六、P0 / P1 汇总

- **P0-1** 数据维护委托提交后无法审核通过或驳回（detail-drawer 只在 hasBuild 时显示审核入口；SandboxService review 对数据类委托返回 404）。
- P1-1 考试/培训节点前后端字段不一致，培训永远完成不了（种子流程没用）。
- P1-2 角色编辑器勾选带前置的能力时报错（CatalogAdminController `+` 合并顺序）。
- P1-3 套餐编辑器的 ENUM 权益下拉为空（同一原因）。
- P1-4 自然人主体在前端无法申请，也看不到自己的身份（不传 subject_type，不读 person_*）。
- P1-5 升级不收保证金，换档后立即被打「保证金不足」；钱包页差额显示翻倍。
- P1-6 续费从 partner-join 发起后看不到付款入口（落到旧实例）。
- P1-7 平台门槛条件编辑器字段名不一致（value_type、参数 key/name），条件保存会坏。
- P1-8 批量审核结果格式不一致，失败也提示成功。
- P1-9 「复制流程」得到空流程。
- P1-10 沙箱审核页只填总体意见时驳回失败（第二批）。
- P1-11 审核页「进沙箱试填」读 enter_code，后端返回 code（第二批）。
- P1-12 伙伴看不到驳回意见。
- P1-13 平台暂停的委托无人能恢复（平台端缺恢复按钮）。
- P1-14 抽屉里的发布预检看不到阻断原因（第二批）。
- P1-15 审核工作台的筛选条件不起作用。
