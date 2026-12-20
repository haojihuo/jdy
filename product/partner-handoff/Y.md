# Y 交接：小修 + 全量测试 + 端到端演练

日期：2026-12-07。工作方式按契约 §10：

- 没有碰 git，没有改 /opt 或 /etc，没有写线上库，没有运行 server/*.sh，没有占用线上端口。
- 服务器副本 /tmp/jdy2-Y 已删除，临时库 jdy2_tmp_y_* 已全部 DROP（复查 `jdy2_tmp%` 为 0 个）。
- 演练用的临时端口 39229 和 39225 上的进程已全部停掉。

## 1. 修复清单

### 包内指定的小修

| # | 问题 | 改动 | 文件 |
|---|---|---|---|
| 1 | 生产 vite 构建（scss `@use`） | 按服务器部署脚本的同一命令，在叠了全部 overlay 并打完补丁的副本里构建：**构建成功**。所有 `@use` 都已在样式块首行，不需要改 | — |
| 2a | 注册 PENALTY_REVERSE 执行器 | 违约账单执行后撤销接 billing `POST /penalties/{no}/reverse`，流程是「发起 → 双人审核 → 调 billing → 回写 REVERSED」：清欠缴，撤 ARREARS 和账单附带标记，撤附带扣分，重算保证金，发通知。billing 回调 `billing.penalty_reversed` 幂等。平台端加「执行后撤销」按钮 | Score/ScoreServiceProvider、PenaltyBills::requestReverse/reverse/markReversed/onReversed、AdminController::billAct、routes/score.php、EventIngest；前端 partner-complaints、partner-score.ts、partner-dict.ts、partner-score.d.ts |
| 2b | 撤销处罚时账单已执行 | 自动发起 PENALTY_REVERSE 复核单。裁定人在资金岗就以裁定人发起，否则由系统发起；系统发起时岗内 1 人复核即可。失败才退回人工待办 | Complaints::revokePenalty |
| 2c | 违约账单双人审核 | approve、reject、approveCancel、rejectCancel 统一走 `DualReview::assertReviewers` | PenaltyBills |
| 3 | 自然人申请有考试节点时交卷 404 | 考试接口改为按申请主体校验（`ownAttempt` → `ownInstance`）。company_id=0 时不再要求企业超管 | Flow/EnterpriseController、ExamService；X4FlowFixTest 新增用例 |
| 4 | PARTNER_REVIEW 岗不足 2 人 | 资金类操作返回 409 REVIEW_POST_UNDERSTAFFED，文案写明「目前只有 N 人，请先在「伙伴流程 → 审核岗」里至少配 2 位」。`/admin/reviews` 和伙伴详情带 `review_post`。伙伴列表页新增「待复核的平台操作」面板：人数不足时红色提示，并能处理不挂身份的审核单（钱包退回、退出保证金退回、执行后撤销）——这几类单以前在前端没有入口 | DualReview::postStatus/assertPostStaffed、PartnerAdminController；前端 admin-reviews-panel.vue、partner-list/index.vue、use-partner-error.ts、partner-core.ts |

### 演练中发现并修掉的问题

| # | 问题（影响） | 改动 | 文件 |
|---|---|---|---|
| 5 | **billing `typed_wallets.required_revision` 是 unsignedInteger**。partner 推应缴额用毫秒时间戳（约 1.8e12），MySQL 越界报错，应缴额一直推不上去。sqlite 测试测不出来 | 改为 unsignedBigInteger。该迁移还没上线，线上 jdy2_billing 还没有这张表 | billing-service/database/migrations/2026_12_08_100001_partner_billing_increments.php |
| 6 | **合作答复时限算错**。当前时间带微秒时，「到零点秒数」取整后到不了零点，之后每步加 0 秒，直到循环保护次数用完。结果 48 小时时限变成**当天 23:59:59** 截止，晚上发起的申请几小时内就会被判超时并扣分 | 计算前去掉微秒 | Coop/Support/Clock.php；新增 tests/Modules/Coop/YClockTest.php |
| 7 | **金牌门槛永远过不了**。B 的 ScoreAdapter 要调 ScoreQuery 的 score、tags、violationCount、upheldComplaintCount、servedCompanies、deliveredProjects，E 一个都没实现，评分和服务企业数一直显示「评分模块暂未就绪」 | 补齐这 6 个方法。处罚被撤销的不计入违规数和成立投诉数 | Score/Services/ScoreQuery.php；新增 tests/Modules/Score/YScoreQueryPortTest.php |
| 8 | 升档补足保证金后，DEPOSIT_SHORTFALL 标记要等每日任务才清，应缴额也没推给 billing（演练中看到金牌身份挂着「保证金不足」）。违约金从保证金扣掉后同样要等到第二天才打标记 | `switchPlan` 后立即 `syncDeposit`；`PenaltyBills::execute` 后立即 `checkSubject` | PartnerLifecycle::switchPlan、PenaltyBills::execute |
| 9 | 升级被门槛拦下时发的站内信没有模板，标题直接显示事件码 `flow.upgrade_blocked` | 通知里带上默认标题、正文和链接 | Flow/Listeners/FlowEventListener.php |

## 2. 测试数字

- 测试在服务器副本里跑，所有 .env 已移开；除标注「改前」的项外，都是最终代码的结果。
- vue-tsc 和 vite build 在全部前端改动之后跑，此后前端没有再改。

| 项 | 结果 |
|---|---|
| partner-service 全量 ×3 | 每次 274 个测试 / 2752 个断言，7 skip，0 失败（三次相同） |
| MySQL 并发测试（临时库 jdy2_tmp_y_*，跑完已删；改前） | core 2、sandbox 2、coop 1、flow 2，全部通过 |
| billing 全量 | 97 个测试 / 1218 个断言，全过（含迁移改动） |
| installer / kit | 17/139 全过；14/101 全过 |
| 网关 Jdy2* | 93/459 全过（1 skip） |
| 网关全量 | 228 个，18 个失败，都是存量问题，与伙伴无关：DashboardRuntimeQueryGatewayTest ×5、FormDesignerMaintainGatewayTest ×1、FormsGatewayTest ×5、MemberMenuGrantGatewayTest ×2、SystemAppsGatewayTest ×4、SystemColumnsGatewayTest ×1 |
| users / company / forms overlay 测试 | 31/185、47/209、10/45 全过。forms 需要先把 vendor 里的 nacos-laravel-support 链到仓库 packages，副本里的是旧拷贝 |
| patch-upstream 跑两次 | 第 1 次新打 391 个、已打 1 个；第 2 次新打 0 个、已打 392 个；`--check` 返回 0。幂等 |
| `bash -n server/*.sh` | 33 个脚本，0 个失败 |
| vue-tsc（--max-old-space-size=8192） | src 错误 167 个（基线 170），partner 相关文件 0 个 |
| vite build（`VITE_BUILD_OUT_DIR=dist.new pnpm exec vite build`） | Build successful，rc=0 |

## 3. 端到端演练（临时进程 + 临时库）

### 演练环境

| 项 | 配置 |
|---|---|
| 服务 | partner 跑在 127.0.0.1:39229，billing 跑在 :39225。用 `php -S` 起 6 个 worker |
| 临时库 | jdy2_tmp_y_partner、jdy2_tmp_y_billing、jdy2_tmp_y_central，以及企业库 jdy2_tmp_y_co_101 / jdy2_tmp_y_co_102 |
| 角色 | A = 企业 101（用户 1010）；B = 企业 102（用户 1020）；平台管理员 900；审核岗 901 和 902 |
| 委托 / 沙箱开关 | 两个开关都是 false |
| 账本检查 | 每一步结束都核对 billing `wallet_entries`：每笔交易借贷相等，全局借贷合计相等 |
| 时间模拟 | 「（模拟）」标注的是在临时库里拨时间或降门槛，只用于跳过真实等待 |

| 步 | 接口 / 动作 | 结果 |
|---|---|---|
| 0 | `GET /admin/reviews`（岗位没人）→ `PUT /admin/flow/review-posts/PARTNER_REVIEW` 配 901、902 | 一开始 members=0，有明确提示；配人后 enough=true |
| 1 | `GET /flow/eligibility SW_STD` → `POST /memberships SW_SP/SW_STD` → `POST /flow/applications/{no}/nodes/{run}/submit` | 门槛通过（cert_passed）；流程 SW_STD_JOIN 自查即通过；身份 ACTIVE SW_STD；没有订单；账本 0 笔 |
| 2 | `GET /flow/eligibility SW_CERT` → `upgrade-quote` → `POST /memberships/1/upgrade` → 901 认领并审核通过 → 缴费节点 | 门槛：连续登录 35 天，魔方系统 2 个。缴费单 1,477,316 分 = 年费差价 977,316 + 保证金 500,000。预存款另走 `POST /wallets/PREPAID/topup` 1,000,000 |
| 3 | `POST /billing/recharges` 对公转账 → 上传回单 → `POST /billing/admin/transfers/{no}/approve` → `POST /billing/orders/{no}/pay` ×2 → billing:partner-callbacks | 两单都 PAID。partner 收到回调后用 `GET /orders/{no}` 回查确认才履约。身份 ACTIVE SW_CERT；DEPOSIT 500,000、PREPAID 1,000,000。礼包：AI_A 和 EDITION 已发，AI_B 90 天后发。账本 3 笔，借贷各 4,954,632，平衡 |
| 4 | 主页 free / draft / submit → `POST /admin/coop/profile-reviews/1/approve` → `score:run daily` → `directory/recompute` | 评分 70.12（B 档，保护期内）；listed=true；B 在名录里能看到「甲科技」 |
| 5 | B：`POST /coop/demands`（定向，submit）；A：`POST /coop/partner/cooperations/1/accept` | 在时限内接受（accepted）。**发现缺陷 #6**：sla_due_at 是当天 23:59:59，已修 |
| 6 | 聊天 3 轮 → B：`POST /coop/cooperations/1/end` → `GET /score/review-tasks` → `POST /score/reviews`（2 星）→ `POST /score/complaints`（QUALITY）→ 901：受理 → A：申辩 → 901：裁定 UPHELD 并开违约金 300 元 → 901 自己复核（409 DUAL_REVIEW_REQUIRED）→ 902 复核 → （模拟）申诉期满 → `score:run sla` | 评价先回 403「合作满 7 天后才能评价」，规则生效；（模拟）把合作开始拨前 10 天后评价成功。账单经两人审核后 FROZEN，billing 订单 PENDING。期满后处罚单 FINAL，账单 EXECUTED，再跑一次幂等。billing 按 CASH→DEPOSIT 从保证金扣 30,000，订单 PAID。账本平衡。**发现 #8**：缺口标记要等第二天，已修 |
| 7 | （模拟）把到期拨到 3 天后 → `partner:lifecycle` | 自动续费 980,000 **全部从 PREPAID 扣**（预存款优先），renewal_attempt=PAID，账期 +12 个月。账本 6 笔，平衡 |
| 8 | `GET /flow/eligibility SW_GOLD` → （模拟）降门槛 → `upgrade-quote` → `upgrade` → 901 审核 → 缴费 → 对公转账 → pay | 修 #7 后门槛能真实读到评分和服务企业数：0 天、57.12 分、1 家，未达标。未达标时接口先回 200 FLOW，随后被流程异步撤销并发站内信（**发现 #9**）。降门槛后缴费单 4,555,193 分 = 差价 3,025,193 + 保证金差额 1,530,000（含被扣的 30,000）。身份变为 SW_GOLD，DEPOSIT 2,000,000。金牌礼包按同类补差：ai_points 合计 100,000 减去已给的 20,000 → AI_A 50,000 + AI_B 30,000，旗舰版 3 个月券，CASH 90 天后发。账本 8 笔，平衡 |
| 9 | `POST /memberships/1/exit` → 退出流程填原因 → 901 审核 → lifecycle → （模拟）冻结 90 天期满 → lifecycle → 系统账号复核（409）→ 902 复核 | 身份 EXITED。义务（在途合作通知）RESOLVED。结算顺序：END_GRANTS → CLAWBACK_GIFTS（作废 3、收回 2）→ FREEZE_DEPOSIT 2,000,000 → PREPAID_TO_CASH 20,000。期满后先解冻，再自动发起 DEPOSIT_REFUND 双人单；通过后 refund-to-cash 2,000,000（operator=1，approver=902）。企业现金 2,020,000。账本 12 笔，平衡 |
| 10 | 开关全关时的企业 / 伙伴接口 | `/delegations/features` 返回两个 false；`/delegations/customer`（GET/POST/partners/templates）和 `/delegations/workbench` 都是 403 FEATURE_DISABLED「功能暂未开放」。沙箱接口都挂在委托单上，没有委托单时回 404；publish 先判开关 |
| 11 | 真实 billing 跑执行后撤销：901 `POST /admin/score/penalty-bills/{no}/reverse` → 901 自己复核（409）→ 902 通过 | partner 账单 REVERSED；billing penalties REVERSED，30,000 退回原钱包 DEPOSIT，reversed_by=901，approver=902，幂等键 `pnrev:…`，回调 DONE。账本 13 笔，借贷各 21,155,018，平衡 |

演练中的环境问题（不是代码缺陷）：

- 第一次用 `artisan serve` 起服务时只有单 worker。billing 付款后同步回调 partner，partner 又回查 billing，形成自锁，等到 5 秒超时；重试后成功（DONE）。
- 改用 6 个 worker 后不再出现。
- 线上 php-fpm 是多 worker，不受影响。

## 4. 遗留问题与是否阻塞第一批上线

| 问题 | 阻塞第一批？ | 说明 |
|---|---|---|
| PARTNER_REVIEW 岗要实际配至少 2 位平台管理员 | **是（上线当天要做的操作）** | 不配的话，资金类审核（违约账单、退保证金、钱包退回、执行后撤销）全部被拒。现在页面会给出明确提示 |
| #5 迁移改动必须随首次部署一起上 | 已修，不阻塞 | 线上没有这张表；不能先用旧迁移部署再改 |
| #6 时限 bug | 已修，不阻塞 | 如果部署前某个环境已有 pending 合作，按 `sla_started_at + sla_hours` 重算 `sla_due_at` |
| 种子套餐 prepay_required_cents 全是 0，入驻 / 升级单都没有预存款行 | 否 | 预存款靠伙伴钱包页自行充值。要求必交的话由平台在套餐里配 |
| 种子 SW_STD_JOIN 没有平台审核节点（自查即通过）；审核节点是任一人审 | 否（产品确认） | 标准档要人工审核，就在流程设计器里加审核节点 |
| 升级被门槛拦下是「先回 200 FLOW、再异步撤销 + 站内信」 | 否 | 前端提交前已经看 eligibility（block_apply）；站内信标题已修 |
| 退出时 `POST /exit` 填的原因没有预填进退出流程表单 | 否 | 体验问题，要重复填一次 |
| 已退出主体事后又有违约金撤销，退回的钱留在 DEPOSIT 钱包 | 否 | 不会自动转成现金，平台用「钱包退回企业余额」（WALLET_REFUND 双人）处理 |
| 网关存量 18 个失败 | 否 | 与伙伴无关，名单见第 2 节 |
| G：沙箱生产写口没对真实服务跑过；F 第 5 节残余风险 | 否（第一批不开委托 / 沙箱） | 第二批开开关前再处理 |

## 5. 改动文件（相对仓库根）

- **partner-service**
  - app/Modules/Core/Services/DualReview.php
  - app/Modules/Core/Services/PartnerLifecycle.php
  - app/Modules/Core/Http/Controllers/Admin/PartnerAdminController.php
  - app/Modules/Score/Services/PenaltyBills.php
  - app/Modules/Score/Services/Complaints.php
  - app/Modules/Score/Services/ScoreQuery.php
  - app/Modules/Score/ScoreServiceProvider.php
  - app/Modules/Score/Listeners/EventIngest.php
  - app/Modules/Score/Http/Controllers/AdminController.php
  - routes/modules/score.php
  - app/Modules/Flow/Http/EnterpriseController.php
  - app/Modules/Flow/Services/ExamService.php
  - app/Modules/Flow/Listeners/FlowEventListener.php
  - app/Modules/Coop/Support/Clock.php
  - config/partner.php（`ro_dbs`）
  - 测试：tests/Modules/Score/YPenaltyReverseTest.php、YScoreQueryPortTest.php；tests/Modules/Coop/YClockTest.php；X4FlowFixTest 和 X1MoneyFixTest 有调整
- **billing-service**
  - database/migrations/2026_12_08_100001_partner_billing_increments.php
- **overlay/vueweb/src**
  - views/platform-manage/partner-list/modules/admin-reviews-panel.vue（新增）
  - views/platform-manage/partner-list/index.vue
  - views/platform-manage/partner-complaints/index.vue
  - service/api/partner-core.ts
  - service/api/partner-score.ts
  - components/partner/use-partner-error.ts
  - components/partner/partner-dict.ts
  - typings/partner-score.d.ts
- **文档**
  - product/partner-handoff/00-总控联调清单.md
  - 本文件
