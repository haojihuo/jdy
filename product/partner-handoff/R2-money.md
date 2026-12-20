# R2 独立复核：资金与状态正确性（2026-12-07）

范围：billing-service 伙伴增量（H）、partner-service Core（A）、Flow 缴费（B）、Score 违约账单（E）、身份状态机。只读复核，未改代码。
验证：服务器 `/tmp/jdy2-review-R2` 副本（billing-service 当前工作区代码 + vendor `cp -a`），sqlite 跑临时用例 `R2ReviewTest`（5 个场景，见文末），**每个场景结束时 `billing:reconcile` 的 `checkCompany` 都平**——复式记账本身没发现借贷不平；问题都在「钱记对了科目，但流程把钱留在了取不出来的地方 / 少收 / 卡死」。副本已删除。

严重度：P0 = 算错钱 / 丢钱 / 影响已上线企业；P1 = 特定条件下出错或卡死；P2 = 加固。

---

## P0

### P0-1 退出后保证金永远退不回（应缴额停在旧值，EXCESS_ONLY 拦住）
- 位置：`partner-service/app/Modules/Core/Services/DepositMonitor.php:19-24, 62-70`（应缴额只按 ACTIVE/GRACE/SUSPENDED/DEACTIVATED 身份求和，只在 `checkSubject` 里推给 billing）；`LifecycleRunner.php:246`（每日只扫还有在册身份的主体）；`ExitSettlement.php:154-177`（DEPOSIT_REFUND：unfreeze → refund-to-cash）；`billing-service/app/Billing/Partner/TypedWalletService.php:234-241`（EXCESS_ONLY：只能退 `available − required_cents`）。
- 机理：主体最后一个身份退出后，再没有任何代码把 billing 的 `typed_wallets.required_cents` 改成 0。90 天后 DEPOSIT_REFUND 先 unfreeze，再 refund-to-cash：种子 DEPOSIT 配了 `dual_review` 含 refund-to-cash → 第一次 409 DUAL_REVIEW_REQUIRED → 转平台双人单；审批后带 approver 重调 → 409 `WALLET_RULE_VIOLATION`（refundable 0）。步骤停在 REVIEW，审批执行器抛错，保证金停在 DEPOSIT 可用余额里，伙伴已退出、没有任何入口能取。
- 复现（已在副本实跑）：充 DEPOSIT 5000 元 → `PUT requirement 500000 rev1` → freeze 5000 → unfreeze 5000 → refund-to-cash 不带 approver：`409 DUAL_REVIEW_REQUIRED`；带 approver：`409 WALLET_RULE_VIOLATION {"refundable_cents":0,"required_cents":500000}`。
- 影响：每一个交过保证金的伙伴退出都会卡（认证 5000 元、金牌 20000 元）。
- 修复：① `PartnerLifecycle::startExit` 与 `tryCompleteExit` 末尾调 `DepositMonitor::checkSubject($subjectId)`（它会把新的应缴额推给 billing，退出中 / 已退出的身份不计入）；② `ExitSettlement` DEPOSIT_REFUND 执行前强制 `putRequirement(..., requiredCents(subject), now-ms)`；③ 兜底：billing `refund-to-cash` 增加 `reason_code=EXIT`（或 `ignore_requirement`）时跳过 EXCESS_ONLY，仍保留双人。

### P0-2 升级补差价在任何一次续费之后被少收（`period_start` 从不更新）
- 位置：`partner-service/app/Modules/Core/Services/PartnerLifecycle.php:1057-1068`（prorata 用 `m.period_start → m.expires_at` 作周期天数）；`period_start` 只在 `activate()`（同文件 86 行）写；`applyRenewal`（852-902）、`reactivate`（739-747）、`restore` 都不改。
- 机理：续费后 `expires_at` 顺延一年，`period_start` 仍是首次开通日 → 周期天数变成 2 年、3 年……；补差价 = (新档价 − 本期实付) × 剩余天 / 周期天，周期天被放大 → 少收。提前续费（自动续费在到期前 7 天就扣）后立刻升级也一样：周期约 730 天、剩余约 372 天 → 只收约一半。
- 例：2025-01-01 开通认证档 9800，已续两次，2027-06-01 升金牌（29800）：应收 (29800−9800)×214/365 ≈ 11726 元，实收 ×214/1095 ≈ 3909 元。
- 另：`paid` 取「ends_at 最新」的一段（1063-1064），提前续费后是还没开始的下一期，但剩余天数按到下一期末算，口径混在一起。
- 修复：prorata 改用「当前计期段」（`pt_membership_periods` 里 `starts_at ≤ now < ends_at` 且未作废的 NEW/RENEW 段）的 starts_at / ends_at / paid_cents；没有当前段（宽限等）时不允许升级。`applyRenewal` / `reactivate` 同时把 `period_start` 更新为新段起点（给其他读 `period_start` 的地方用）。

---

## P1

### P1-1 年费用预存款付过的，退出时「按天退」的钱退回预存款后卡死
- 位置：`ExitSettlement.php:27`（步骤顺序 PREPAID_TO_CASH=4 在 FEE_REFUND=5 之前）；`billing-service/app/Billing/Partner/PartnerOrderService.php:327-329`（类型化钱包付的单退回原钱包）；`partner-service/config/partner.php:87`（自动续费默认 `TYPED:PREPAID` 优先）。
- 复现（实跑）：预存 10000 元 → 续费单 9800 用 `sources:[TYPED:PREPAID, MAIN_CASH]` 付 → transfer-to-cash 转走预存款余额 → 退款 4900：`200 to=TYPED:PREPAID`，预存款可用余额 4900 留在已退出伙伴的 PREPAID 里（withdraw_mode=NONE，没人再调 transfer-to-cash）。
- 同类：`applyRenewal` 对已退出身份的晚到续费款（PartnerLifecycle.php:866-870）、`startExit` 里未开始计期的退款（556-560 之后）、升级撤销退款，只要原单是预存款付的，都会落回 PREPAID；若此时 PREPAID_TO_CASH 已做完就卡住。
- 修复：把 FEE_REFUND 调到 PREPAID_TO_CASH 之前（seq 4/5 互换），并让 PREPAID_TO_CASH 读余额时排在所有退款之后；或 billing `refund` 支持 `to:'CASH'` 在「钱包 exit_mode=TO_MAIN_CASH 且调用方声明退出」时直接退现金。另加一个兜底：身份全部终态后，PREPAID 有余额就再排一次 PREPAID_TO_CASH。

### P1-2 「平台原因退出：年费按天退、保证金不冻结」没有入口
- 位置：`ExitSettlement.php:45`（只认 `exit_reason_type='PLATFORM'`）；全代码只有 VOLUNTARY / AUTO / FORCED / EXPEL 四种写入（PartnerLifecycle.php:160、179、534，LifecycleRunner.php:122）；平台端 `forceExit`（CoreServiceProvider.php:49、PartnerAdminController.php:164）不能传原因类型。
- 影响：契约 Z4 / D10 的「平台原因按天退」无法触发，平台下线角色 / 套餐时只能走 FORCED，伙伴年费一分不退、保证金照冻 90 天。
- 修复：平台强制退出接口加 `reason_type: PLATFORM|FORCED|EXPEL`（PLATFORM 走双人），`forceExit` 透传到 `startExit`。

### P1-3 平台原因按天退只退「最新一段」，提前续费后当前段余额不退
- 位置：`ExitSettlement.php:59-76`（`orderByDesc('ends_at')->first()` 一段）、`145-153`（FEE_REFUND 只对这一段的订单退）。
- 机理：到期前 7 天自动续费后，最新段是未开始的下一年。PLATFORM 退出时只算这一段（全额），当前这一年剩下的天数不退。
- 修复：按所有未作废、`ends_at > exit_started_at` 的已付段分别计算并各自对原订单退款（每段一个幂等键）。

### P1-4 退出冻结期内开的违约账单扣不到保证金，90 天后保证金照样全额退
- 位置：`billing-service/app/Billing/Partner/PenaltyService.php:66-83`（只从 `available` 冻结）；`ExitSettlement.php:123-133`（退出时把保证金整笔 freeze）、`154-177`（DEPOSIT_REFUND 不查应收 / 违约）。
- 复现（实跑）：DEPOSIT 5000 元 freeze 后开 2000 元违约单：`frozen_cash 0, frozen_typed 0, arrears 200000`，全部挂待缴；保证金冻结与违约单无关，到期照退。
- 影响：保留 90 天保证金的目的（覆盖退出后发现的违约）落空，平台应收的违约金变成企业欠款。
- 修复：DEPOSIT_REFUND 执行前查 `receivables`（含申诉中），有欠款先用 `deduct from=FROZEN`（双人）冲抵或步骤挂起；或 PenaltyService 冻结顺序支持「同钱包冻结桶」并把退出冻结额度转给违约单。

### P1-5 退出结算步骤在「billing 已成功、响应丢失」后永远失败，身份卡在 EXITING
- 位置：`ExitSettlement.php:123-134`（FREEZE_DEPOSIT 金额每次重算 = min(应缴, 当前可用)）、`135-144`（PREPAID_TO_CASH 同理）；billing `TypedWalletService.php:181-184, 268-272`（同幂等键不同金额 → 409 IDEMPOTENCY_CONFLICT）；`PartnerLifecycle.php:650-652`（前三步有 FAILED 就不转 EXITED）。
- 机理：第一次 freeze 已在 billing 记账但超时 → 重试时可用余额已减少，金额变了 → 409，步骤每 ≤60 分钟重试一次永远失败；FREEZE_DEPOSIT 卡住则 tryCompleteExit 永远 false，后面 PREPAID_TO_CASH / DEPOSIT_REFUND 也不会排。
- 修复：第一次执行前把金额写进 `pt_exit_settlements.amount_cents`，重试一律用已存金额；或遇 IDEMPOTENCY_CONFLICT 时按幂等键查回 billing 的操作结果（加 `GET /typed-wallets/ops?idempotency_key=` 或让 replay 不比较金额而返回原记录）。

### P1-6 入驻缴费里的保证金 / 预存款行，在申请被驳回 / 撤回 / 晚到付款时退不回
- 位置：`PartnerLifecycle.php:924-943`（endApplication 按订单总额退）、`812-816`（晚到付款退款）；billing `PartnerOrderService.php:357-373`（可退额 = 现金 − 入账到钱包的行）；`BillingClient.php`（refundOrder 409 后按 refundable 只退年费）。
- 机理：退款只退年费；DEPOSIT / PREPAID 行留在钱包里。申请人没有在册身份 → 不会走退出结算；PREPAID `withdraw_mode=NONE`；DEPOSIT 需要有人调 refund-to-cash（且需双人），当前没有任何代码调。
- 修复：endApplication / 晚到付款路径，对订单里的钱包行追加 `refund-to-cash`（DEPOSIT，双人走 DualReview）与 `transfer-to-cash`（PREPAID，按「未成为伙伴」视同退出）。

### P1-7 B 自建缴费单（fee_source=custom、平台直接发起的升级）保证金进了平台收入，退款请求必 422
- 位置：`partner-service/app/Modules/Flow/Runtime/PaymentService.php:184`（行字段 `kind/name/target_wallet_type`），billing `PartnerOrderService.php:148`（只认 `credit_to` / `wallet_type`，否则 REVENUE）；`PaymentService.php:439-443`（refund-to-cash 体用 `wallet_type`、`operator_id=0`，billing 要求 `wallet_code`、`operator_id≥1`）。
- 复现（实跑）：按 B 的形状建单 → `order_lines.credit_to = ["REVENUE","REVENUE"]`，付款后 DEPOSIT 余额 0；B 的退款体 → `422 VALIDATION_FAILED`（外发箱无限重试）。
- 影响：种子流程都是 `fee_source=auto`（走 A 的单），只有平台改流程配 custom 或无变更单的升级会触发；一旦触发，保证金被记成平台收入、伙伴被标「保证金不足」、退款永远失败。
- 修复：B 建单行改为 `{item, label, amount_cents, credit_to: target_wallet_type ?? 'REVENUE'}`；退款体改 `wallet_code`、operator 用 `partner.system_operator_id`，DEPOSIT 双人走 A 的 DualReview；PREPAID 的退款走 transfer-to-cash 或在流程配置里禁止 prepay 行。

### P1-8 用户撤销升级 / 超时关单与付款并发：钱收了、不升级、不退
- 位置：`PartnerOrders.php:187-199`（billing 关单失败也把本地记 CLOSED）；`PartnerLifecycle.php:467-485`（cancelChange 先关单再置 CANCELLED）、`958-962`（`onChangePaid` 见 `open_key===null` 直接 return，不退款）。
- 机理：企业刚付款、回调未到时撤销（或 B 缴费节点超时、A pendingDeposit 等）→ billing close 409（已付）被吞，本地 CLOSED、变更单 CANCELLED；随后 PAID 回调照常履约 → `onChangePaid` 因变更单已关闭直接返回。入驻 NEW / 续费 RENEW 对应路径有「状态不对就退」，升级没有。
- 修复：`PartnerOrders::close` 在 billing 返回非 2xx 时查单，已付则不标 CLOSED、走回调；`onChangePaid` 在变更单已 CANCELLED 时 `refundQuietly` 全额。

### P1-9 升级补发礼包差额基本发不出去（唯一键 + 同名项）
- 位置：`partner-service/app/Modules/Core/Services/GiftService.php:33-45, 143`（`insertOrIgnore`）；迁移唯一键 `uk_pt_gift_once (subject_id, role_type_id, item_code)`；种子 `CoreSeeder.php:112-122`（认证档、金牌档礼包项编码都是 AI_A / AI_B / EDITION）。
- 机理：认证升金牌时，AI_A/AI_B/EDITION 的差额登记与已发项撞唯一键被忽略，只有 CASH 发得出；另外 `already` 对同计量项把 AI_A+AI_B 一起算，两个金牌项各减一次（重复扣减）。
- 影响：升级到金牌应补的 8 万 AI 点、旗舰版 3 个月都不发（少给权益）。
- 修复：差额登记用新 item_code（如 `{item_code}@{plan_code}`），`already` 按「同 item_code 或同类」只扣一次；或把唯一键改为 (subject, role_type, item_code, plan_code)，终身一次的语义改为「同一档同一项一次」。

### P1-10 「对公转账审核中不计超时」实际不生效
- 位置：`PaymentService.php:299-320`（core 模式超时直接关单，不查审核中）、`330-334`（custom 模式等 billing 订单状态 `PENDING_REVIEW/REVIEWING`，billing 订单没有这两个状态；对公转账审核在 `recharges` 上）。
- 影响：企业走对公转账充值、财务审核超过 72 小时 → 缴费节点超时、关单、走超时出口；到账后要重新发起。
- 修复：超时前查该企业是否有 `PENDING` / 审核中的充值单（billing 加 `GET /internal/billing/companies/{id}/pending-recharges` 或在 summary 里给），有就顺延；core 模式也要做。

### P1-11 已付但「被关」的伙伴订单可能永久漏履约
- 位置：`PartnerOrders.php:164-168`（兜底查单只查本地 PENDING）、`187-199`。
- 机理：P1-8 同源。本地已标 CLOSED 的单若 billing 回调也最终 DEAD（partner-service 长时间不可用，回调 10 次 ≈ 30 小时后放弃），兜底查单不会再看它 → 已付款不履约、不退款。
- 修复：同 P1-8；另 poll 也扫「CLOSED 且 created_at 近 30 天」的单核对一次。

---

## P2

1. **预存款赠送部分经退款变成可提现余额**：`PartnerOrderService.php:362-364` 可退额 = `paid_typed_cents`（含 TYPED_GIFT 部分），退回时全记 TYPED_AVAILABLE，退出时 transfer-to-cash 成现金。实跑：赠 1000 元预存款赠送金 → `use_gift` 付 1000 年费 → 全额退 → `available=100000 gift=0`。修复：记录 `paid_typed_gift_cents`，退款按比例退回 TYPED_GIFT。
2. **cancelExit 不恢复已收回的礼包**（`PartnerLifecycle.php:574-594`）：CLAWBACK_GIFTS 已 DONE 的项被收回，撤回退出后不补发（终身一次，等于永久损失）。
3. **提前续费让排期降级提前生效**：`applyRenewal`（PartnerLifecycle.php:877-895）付款即切到目标档并把 SCHEDULED 置 APPLIED；自动续费在到期前 7 天扣，降级提前 7 天生效、保证金应缴提前下降。
4. **计期用 `addMonths`（会溢出）**：`activate` 86 行、`applyRenewal` 871 行；1/31 + 1 个月 = 3/3，2028-02-29 + 12 个月 = 2029-03-01。建议 `addMonthsNoOverflow`（billing 侧已用）。
5. **GRACE 不能直接停用**：`Rules.php:31` GRACE 只到 ACTIVE/SUSPENDED/EXITING，平台 `deactivate` 对宽限中的身份 409。
6. **DEPOSIT_REFUND 双人被驳回后无出口**：步骤停在 REVIEW（`ExitSettlement.php:173`），`run()` 不再处理，钱停在 DEPOSIT 可用余额。需要「驳回 → 回 FAILED 可重提」或人工处理入口。
7. **委托计费在 partner-service 不可用时记到客户**：`AttributionService.php:40-45` 失败缓存 5 秒、按当前企业（客户）记账；ai_payer=PARTNER 的委托在故障窗口里会扣客户的点数。建议委托头存在但上下文取不到时按 strict 拒绝（reserve）或记到 `pending_attribution` 事后改记。
8. **委托 AI 上限检查无锁**：`AttributionService.php:78-95` 并发预留可超上限；`ai_payer` 中途改动时，commit 找不到预留（`UsageService.php:296-297` 按新付款企业查）→ 旧预留挂到过期才释放。
9. **billing 端没有任何「违约账单执行后退款」路径**：`refund` 只允许 PARTNER_FEE（`PartnerOrderService.php:359`），申诉在执行后才成立的情况只能人工调账。
10. **企业现有退款流程可按伙伴订单号申请**：`FinanceService.php:438-444` 对任意 PAID 订单按 `paid_cash_cents` 给可退额，PARTNER_FEE（含保证金行）/ WALLET_TOPUP / PENALTY 都能当依据（钱从当前现金冻结，平台双人审，不会凭空出钱，但口径不对）。建议排除伙伴类订单。
11. **receivables 把申诉中违约单的全额计入 `total_due_cents`**（`PartnerInternalController.php:432, 453`），而这些钱已被冻结；A 的 `checkDebt` 只看 `arrears_cents` 不受影响，其他调用方要注意。
12. **GiftService 赠送金无批次时按发放额扣回**（billing `GiftService.php:366-375`）会扣到企业其他来源的赠送金；当前种子带 365 天有效期走批次路径没问题，平台若把有效期清空就会多扣。
13. **自动续费遇到已过期未关的单**：`LifecycleRunner.php:195-202` 复用本地 PENDING 单 → billing `ORDER_EXPIRED` → 当天失败，要等 pay-timeout 关单回调后次日重建（最多耽误 1 天，宽限期内无实害）。
14. **typed op 金额 0 / 负数**在服务层没校验（控制器有 `min:1`，内部直接调服务会 500）。
15. **回调乱序**：违约单 FROZEN 回调失败重试时，EXECUTED / PAID 可能先到；A 目前不按 FROZEN 改状态，所以无害，后续若有人订阅 `billing.penalty_frozen` 设标记需按 order 状态比较版本。

---

## 已上线企业回归风险（结论：低）

- 未加伙伴数据时，`EntitlementService::context` 合并分支只在有 grants 时生效，豁免 / INTERNAL 不合并；`OrderService::pay` 非伙伴单路径不变（只多一次 peek 查询和可选 `source`）；`Reconciler::orders_vs_revenue` 改为排除伙伴类订单并加 `paid_typed_cents`，存量数据该列为 0，结果不变；`BillingPayTimeout` 只对伙伴类订单额外入回调队列。
- 每次 `/reserve`、`/commit` 多一次 `sandbox_companies` 查询，`context()` 多一次 `entitlement_grants` 查询，快照里 STOCK 计量项多一次资源包求和——性能小幅增加，无功能影响。
- 部署顺序风险：代码先于迁移上线时 `paid_typed_cents`、`typed_wallets` 等列/表不存在，对账与付款会 500。必须先 `migrate` 再切代码（I 包 runbook 请写明）。

## 已核对、未发现问题

- 复式记账：所有新 biz_type（PARTNER_PAY / PARTNER_REFUND / PENALTY_FREEZE / EXECUTE / UNFREEZE / PAY、TYPED_*、PARTNER_GIFT(_REVOKE)）借贷平衡，五个实跑场景对账全平；锁顺序固定为主钱包 → 类型化钱包（按编码），桶不许为负。
- 幂等：建单 `ext_idem_key`、钱包操作 `typed_wallet_ops.idempotency_key`、退款 `partner_refunds.idempotency_key`、礼包 `billing_gifts.idempotency_key`、违约单、回调 `partner_callbacks.event_key`（A 侧 `pt_events.event_uid`）都有唯一键与并发兜底。
- 加成合并 `GrantService::merge`：ADD 多来源取大再加、MAX/MIN/OR/OVERRIDE、-1 处理、反向项取小，与 P1 §3.4 一致；豁免企业不合并。
- 违约单：建单即冻结（现金 → 保证金，不足挂待缴）、申诉期内不能补缴、执行 / 撤销只对 FROZEN、执行后待缴转 ARREARS（E 打标记，补缴回调摘标记）、E 侧双人（发起 ≠ 复核、撤销发起 ≠ 撤销复核）。
- p_* 计数：周期键按北京时间（`Clock::periodKey`，app 时区也是 Asia/Shanghai），月度按自然月切换；acquire 事务外建计数行 + FOR UPDATE，幂等槽位。
- B 缴费节点「只补差 / 退回后不重复收」：custom 模式按本实例本节点已付分类型补差；core 模式向 A 要同一张单（A 按 NEW 期是否已付判断）。

## 附：实跑用例（已删除，仅记录）

`billing-service/tests/Feature/R2ReviewTest.php`（副本中）：
- S1 退出保证金：`[S1 no approver] 409 DUAL_REVIEW_REQUIRED`，`[S1 with approver] 409 WALLET_RULE_VIOLATION {"refundable_cents":0,"required_cents":500000}`
- S2 预存款付年费后退款：`[S2 refund] 200 to=TYPED:PREPAID prepaid_after=490000`
- S3 退出冻结期违约单：`frozen_cash 0, frozen_typed 0, arrears 200000`
- S4 B 自建单行形状：`credit_to ["REVENUE","REVENUE"]`，`deposit_after=0`，B 退款体 `422 VALIDATION_FAILED`
- S5 预存款赠送金退款：`available=100000 gift=0`
- 5 个用例全部对账平（`OK (5 tests, 26 assertions)`）。
