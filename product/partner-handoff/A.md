# A 包交接：partner-service 骨架与 Core

## 骨架已就绪（第二波可直接用）

- 模块自动发现（不用改 A 的文件）：
  - `app/Modules/<M>/<M>ServiceProvider.php` → AppServiceProvider 自动注册；
  - `app/Modules/<M>/Console/*.php`（Artisan 命令）→ 自动注册；
  - `app/Modules/<M>/Schedule.php`（`public static function register(Schedule $s)`）→ routes/console.php 自动调用；
  - `routes/modules/*.php` → routes/api.php 按文件名排序 require（已带 `/api` 前缀，从 `v1/...` 写起）；
  - `database/seeders/<M>Seeder.php` → DatabaseSeeder 按 Core → Eligibility → Flow → Coop → Score → Delegation → Sandbox 调，类不存在就跳过。
- 中间件别名：`gateway.token`、`internal.token`、`platform.admin`、`partner.context`；组合组 `partner.web`、`partner.admin`、`partner.internal`（bootstrap/app.php）。
  - `gateway.token` 后 `$request->attributes`：company_id、user_id、role、platform_admin、delegate_id、real_user_id；
  - `internal.token` 后：service、company_id、user_id；
  - `partner.context` 后：partner_subject、partner_subject_id、partner_person（自然人主体）、partner_memberships、partner_staff_roles；
    控制器里用 `PartnerContext::requireSubject($r)`、`PartnerContext::requireStaff($r, 'COOP_MANAGER')`。
- 统一返回 `App\Support\Api::ok($data)` / 抛 `App\Support\PartnerException::xxx()`（工厂方法见类内，错误码按契约 §2）。审计 `App\Support\AuditLogger`。
- 事件：`App\Modules\Core\Events\PartnerEvents::emit($type, $payload, $uid)` 落 pt_events（event_uid 唯一 = 幂等），事务提交后派发；
  订阅 `PartnerEvents::on('membership.*', fn (PartnerEvent $e) => ...)` 或 `Event::listen(PartnerEvent::class, ...)`。监听器抛错不影响别人，记 FAILED 由 `partner:outbox` 重派（最多 10 次），监听器须按 `$e->uid` 幂等。
- §4 四个服务（`App\Modules\Core\Services\`，容器内 scoped 单例；非 final 以便 Mockery）：
  - `PartnerDirectory`：subjectByCompany / subjectByUser / memberships / can / pickMembership / staffRoles(int $companyId, int $userId)，另有 subject、membership、assertCan；
  - `PartnerEntitlements`：value / check / acquire / release（另有 snapshot）；
  - `PartnerLifecycle`：setFlag / activate / applyPlanChange / startExitSettlement / forceExit（另有 registerObligation、resolveObligation、resolveObligationByRef 等）；
  - `Notifier`：notify / todo / resolveTodo。
- 可复用：`DualReview::executor('ACTION', fn (array $payload, object $req) => ...)` + `app(DualReview::class)->request(...)`；`Outbox::handler('KIND', fn (array $p) => ...)` + `enqueue()`；`PartnerOrders::fulfiller('REF_TYPE', fn (object $order, array $cb) => ...)`（billing 回调按 ref_type 分派）。
- B 的申请门槛挂点：`App\Modules\Core\Contracts\ApplicationGate`（默认 NullApplicationGate 放行），B 在自己的 ServiceProvider 里 `$this->app->bind(ApplicationGate::class, ...)`。


- 测试基类：`tests/TestCase.php`（`gw()` / `admin()` / `internal()` 头）；`tests/Modules/Core/CoreTestCase.php`（灌 Core 种子、billing 全部 Http::fake 并按序记录 `$billingCalls`、`$wallets` 可改余额、`$billingDown` 模拟故障、`$ossFiles` 假文件、`activeMembership()` 建生效身份）。
  **注意**：`$wallets` 默认 DEPOSIT 有 100 万元余额，所以入驻缴费单不含保证金行（只收缺口）；要测「年费 + 保证金」整单的用例请先 `$this->wallets['DEPOSIT'] = 0`（B 的 `OnboardingFlowTest::test_full_onboarding_activates_membership` 目前就是因此期望 1480000 实得 980000）。

## 做了什么

- Laravel 11 工程（composer.json / lock 同 billing、`.env.example` 只有键名、phpunit 内存 sqlite），§4 骨架全部（见上节）。
- 迁移 `2026_12_08_100001..100003`（pt_ 前缀）：能力 / 权益字典、角色类型（版本化能力集、关系）、套餐（价格 Z2、A/B 类权益、礼包）、主体（Z3 三类）、身份（Z14 状态机 + 7 个限制标记）、计期、变更单、礼包发放、计数器 / 占用、退出义务与结算步骤、自动续费尝试、团队分工、订单映射、事件、待办、通知外发箱 / 模板、补偿队列、双人审核、审计、活跃打点、文件登记。
- 服务：PartnerDirectory / PartnerEntitlements / PartnerLifecycle / Notifier（§4 签名），另有 MembershipStateMachine、PlanCatalog、BillingClient（H1/H3/H5/H6/H10）、GrantsSync（A 类权益 `PUT /internal/billing/grants`，source=PARTNER，source_ref=membership_id）、GiftService、PartnerOrders（回调按 ref_type 分派）、ExitSettlement、DepositMonitor、LifecycleRunner、NotifyDispatcher、DualReview、Outbox、MenuContext、PartnerFiles、CompanyDirectory（只读库）。
- 生命周期：提醒 30/15/7/1 天，到期前 30 天发 `membership.renewal_due`；到期前 7 天起自动续费（`TYPED:PREPAID` → `MAIN_CASH`）；宽限 15 → 暂停 90 → 停用 30 → 自动退出；升级立即生效补差价（需更高保证金时等补足最多 7 天）、降级到期生效；退出：撤加成 → 收礼包 → 冻保证金 →（各模块义务结清）→ EXITED → 预存款转现金 →（Z4 年费：自愿不退、PLATFORM 原因按天退）→ 保证金冻结 90 天（PLATFORM 为 0）后解冻并退到现金。
- 命令 / 定时：`partner:lifecycle`（00:20）、`partner:notify-dispatch`（每分钟）、`partner:outbox`（每分钟：补偿队列 + 退出结算 + 事件重派）、`partner:orders-poll`（5 分钟）、`partner:events-retry`。
- 接口：伙伴端 `/api/v1/partner/{me, role-types, plans, memberships[/{id}/…], gifts, wallets[/penalties, /{code}/topup], todos, notifications, team, files}`；平台端 `/api/v1/partner/admin/*`（能力、权益字典、角色类型含 publish-impact、套餐、礼包、通知模板、主体列表 / 详情、标记、延期、停用、恢复、指派档位、冻结 / 解冻、强制退出 / 清退、reviews（= admin-requests）、lifecycle/board、reports/{kind}、audit-logs、todos）；内部 `/api/v1/internal/partner/{events, billing-callback, menu-context, activity, entitlements/{companyId}, check, acquire, release, obligations, obligations/{id}/resolve, holds}`。路由全表见 `routes/modules/core.php`。
- 种子 `CoreSeeder`（幂等）：24 项能力（CAP_INVOICE_ISSUE 不可选）、20 个 p_*（含 `p_pool_monthly_claims`，无 `p_pool_daily_claims`）、角色 SW_SP / CHANNEL / HW_SP（HW 不开放申请）、套餐 SW_STD（0/0）、SW_CERT（9800/5000 元）、SW_GOLD（29800/20000 元）、CHANNEL_STD、HW_STD，礼包 GB_SW_CERT / GB_SW_GOLD（AI 点分两段发），14 个通知模板。
  引用 B 的 code：套餐 `threshold_code` = `TH_SW_STD` / `TH_SW_CERT` / `TH_SW_GOLD` / `TH_CHANNEL`，`onboarding_flow_code` = `SW_STD_JOIN` / `SW_CERT_JOIN` / `SW_GOLD_JOIN`；角色默认 `RENEW_DEFAULT` / `UPGRADE_DEFAULT` / `EXIT_DEFAULT`。
- 发出的事件：`membership.applied / status_changed / activated / rejected / withdrawn / renewal_due / renewed / fee_overdue / upgrade_requested / plan_change_scheduled / plan_change_cancelled / plan_changed / hold_changed / exit_applied / exit_requested / exit_cancelled / exited / capabilities_changed`、`billing.order_paid / order_closed / order_refunded / penalty_frozen / penalty_executed`（event_uid = `billing:{event_key}`，payload 带原回调与 ref_type）、`membership.reactivated`，以及 P4 名字 `partner.role.status_changed / partner.role.activated / partner.plan.changed / partner.fee.overdue / partner.fee.paid`。

## 怎么验证

服务器 `/tmp/jdy2-partner-A`（vendor `cp -a` 自带 phpunit 的副本），已删除：
- `php -l` 全部通过；`migrate` + `db:seed`（Core + Coop）通过；`route:list` 172 条伙伴路由；`schedule:list`、5 个命令空跑正常。
- `php vendor/bin/phpunit tests/Modules/Core`：**43 个测试 / 714 个断言全过**。覆盖：无令牌 / 错令牌 403、缺上下文 401、非平台管理员 403、成员越权 403（含只有超管能申请 / 退出、合作经理不能指派财务）、跨企业 404（读、改、内部接口）、Z14 全部 10×10 状态迁移（合法放行、非法 STATE_CONFLICT 且不改数据）、到期 → 宽限 → 暂停 → 停用链、未付款不能开通、事件 / billing 回调 / 申请 / acquire / 活跃打点幂等、监听器失败记 FAILED 并重派、双人审核（同人审批 DUAL_REVIEW_REQUIRED、重复发起 DUPLICATE、执行后不能再批）、清退后主体拉黑、多身份合并（取大、开关取或、ENUM 取高档、-1 不限、冻结身份不计、自然人只有 CONSOLE/REFERRAL）、grants 推送形状、退出结算资金调用顺序（自愿 / 平台原因 / billing 故障中途停住后补跑）、菜单裁剪（团队角色、状态、委托开关、平台端）、通知合并与渠道未配置只记 NOT_SENT、配置后真发、待办、文件代理（本企业原样、主页资料加水印、HTML 强制下载、冻结后不可见、跨企业 403）、种子完整且幂等、J 的接口形状。
- MySQL 临时库 `jdy2_tmp_partner_A`：`tests/Concurrency/CoreAcquireConcurrencyTest.php` 8 进程并发 acquire：库存 3 绝不超发、同一幂等键只记一次。**首跑发现事务内 insertOrIgnore + FOR UPDATE 会死锁，已修**（计数行事务外先建 + 死锁自动重试 3 次），复跑无死锁。库已删。
- 全量 `phpunit`：91 个，Core 全过；唯一失败是 B 的 `OnboardingFlowTest`（见「骨架已就绪」末条）。
- **联调批（2026-12-07）后全量 `phpunit`：141 个 / 1325 断言全过，5 个跳过**。跳过的都是需要 MySQL 临时库 + pcntl 的并发测试，本批没改 acquire。
  - 新增 `tests/Modules/Core/BillingFlowAlignmentTest.php`（10 个），覆盖：
    - 回调按 event_key 幂等：两笔 REFUNDED 各收一次，重放不重复；
    - 未知状态返回 200；
    - FROZEN / EXECUTED 违约事件；
    - 违约单 operator≠approver；
    - 退款超额时按 refundable_cents 重试；
    - 礼包 ref=`ptgift:{id}@0` 与 revoke 路径；
    - 保证金 refund-to-cash 双人，经 `/admin/reviews` 审批；
    - 撤销已付的 FLOW 升级会退款；
    - applyPlanChange(NOW) 关闭 FLOW 单；
    - `flow.reactivate_approved` → reactivate（含停用期缴费挂起、未缴费宽限）；
    - 自然人申请推广渠道不过企业门槛。
  - JAlignmentTest 的报表占位改用没有包注册的 kind（coop 已被 D 注册）。
- **C 文件权限批后全量 `phpunit`（含 B / D / E / F / G 模块）：173 个 / 1745 断言全过，5 个跳过（同上）**。FileProxyTest 新增 2 个：审核人只能读本人审核任务相关申请的附件并留审计；合同模板只对引用它的申请方开放下载。另把测试辅助方法 `callback()` 改名为 `billingCb()`，避开 PHPUnit 的 final `Assert::callback`。

## 与契约不一致

1. §4 四个服务类不是 `final`（为了 Mockery 能 mock）；签名与契约一致，另加了若干公开方法。
2. 计数器按主体（subject）计，不是 P1 的按身份；与 §4 `acquire(subjectId, …)` 签名一致。STOCK 类多身份同样取最大上限、共用一个计数。
3. 不设 DEPENDENCY_LOST 标记（Z14 只有 7 个）；角色 REQUIRES 只在申请时校验。
4. 新错误码：`PAYMENT_REQUIRED`（409，开通时年费未付）、`SUBJECT_NOT_ALLOWED`（403，平台 / 桥接企业申请）、`SUBJECT_BLACKLISTED`、`ROLE_NOT_APPLICABLE`、`SUBJECT_TYPE_NOT_ALLOWED`（403）、`FILE_FORBIDDEN`（403）、`FILE_TOO_LARGE`（413）、`UPSTREAM_NOT_SUPPORTED`（501，billing 404 一律映射成这个，调用方降级）。
5. menu-context 额外接受 `company_role`、`platform_admin`（query 或 X-Company-Role / X-Platform-Admin 头），返回里多了 `service_provider_items、is_partner、status、team_roles、todo_count、can_join`。不传时超管判断走只读库。
6. 保证金应缴额本地计算（H3 没有「应缴」接口）：主体所有在世身份的套餐保证金之和。入驻缴费单只收保证金缺口。
7. FINANCE 团队角色：超管天然拥有，也可在 pt_company_staff 单独指派（没有接 billing 的财务管理员名单）。
8. P4 的事件名与 `membership.*` 同时发出（两套名字）。
9. `GET /partner/me` 对非伙伴返回 200 + `subject:null`（不是 J 假设的 404）。
10. 自愿退出时，角色 / 套餐配了退出流程（种子为 `EXIT_DEFAULT`）就只发 `membership.exit_applied`，由 B 的流程结束时调 `startExitSettlement()`；**B 未部署则退出申请不会推进**。

## 需要别的包配合

**H（billing）** —— 已按 H.md「给 A 包的契约外接口」对齐。接口不存在时 A 降级：404 映射为 501，相关步骤失败后由 `partner:outbox` 重试。

- **代扣**：`POST /orders/{no}/pay {sources:['TYPED:PREPAID','MAIN_CASH'], use_gift:false}`。402 余额不足时按未付处理，自动续费下次再试。
- **退款**：`POST /orders/{no}/refund {amount_cents, to:'CASH', idempotency_key, reason}`。
  - H 只退平台收入部分；用预存款付的单退回预存款。
  - 遇到 409 `REFUND_EXCEEDS_PAID` 时，A 用 `data.refundable_cents` 以 `幂等键:cap` 重试一次；可退额为 0 则记 skipped。
- **礼包**：`POST /gifts` 一项一单，幂等键 `ptgift:{grant_id}`。A 存 `items[0].ref`（缺省为 `幂等键@0`）和 `kind`。
  - 收回时 kind=COUPON 调 `DELETE /coupons/{ref}`，其余调 `POST /gifts/{rawurlencode(ref)}/revoke`。
- **保证金冻结记时**：typed-wallets 的 `hold_until` 恒为 null，所以退出保证金的 90 天冻结由 A 自己记，用退出结算步骤 `DEPOSIT_REFUND` 的 `due_at`。
- **应缴额推送**：保证金应缴额变化时，A 推 `PUT /typed-wallets/{cid}/{code}/requirement {required_cents, revision}`，失败忽略。
- **typed-wallet 操作人**：`operator_id` 一律 ≥1，取 `PARTNER_SYSTEM_OPERATOR_ID`（默认 1）。
- **保证金退回双人**：DEPOSIT 的 `refund-to-cash` 要双人。流程如下：
  1. A 先不带 approver 调一次；
  2. 收到 409 `DUAL_REVIEW_REQUIRED` 后，把结算步骤置为 `REVIEW`，建平台双人单 `DEPOSIT_REFUND`（系统发起，`requested_by=0`），并发平台待办；
  3. 任一平台管理员在 `/admin/reviews/{id}/approve` 批准后，A 以「operator=系统、approver=审批人」重调。
- **违约单**：`BillingClient::createPenalty / executePenalty / cancelPenalty` 本地先校验 operator_id、approver_id 都 >0 且不相同，否则抛 `DUAL_REVIEW_REQUIRED`。
- **应收**：`GET /companies/{id}/receivables` 读平铺的 `items[]`；`/wallets/penalties` 只挑 `type=PENALTY`。
- **回调** `POST {partner}/api/v1/internal/partner/billing-callback`（头 `X-Partner-Internal-Token`）：
  - **按 `event_key` 幂等**：事件 uid = `billing:{event_key}`；没有 event_key 时用 `单号:状态`。
  - 状态与事件的对应：

    | 回调状态 | A 发出的事件 | 说明 |
    |---|---|---|
    | PAID | `billing.order_paid` | 同时履约 |
    | CLOSED / CANCELLED | `billing.order_closed` | |
    | REFUNDED | `billing.order_refunded` | event_key 为 `单号:REFUNDED:退款单号`，每笔退款收一次；订单状态保持 PAID |
    | FROZEN / EXECUTED | `billing.penalty_frozen` / `billing.penalty_executed` | 违约单 |
    | 不认识的状态 | 不发事件 | **仍回 200** |

  - 回调载荷原样转进事件：`event_key, paid_cents, paid_wallet_code, penalty, refund_no, refund_cents, refunded_cents, refund_to`。
  - 本批修了一个问题：之前回调控制器只透传校验过的字段，`event_key` 等字段被丢掉了。

**I（网关 / 部署）**：
- menu-context 请一并传 `company_role`、`platform_admin`，否则超管判断要走只读库；
- `.env` 键见 `.env.example`（`PARTNER_RO_DB_*`、`PARTNER_NOTIFY_INBOX_URL`、`PARTNER_NOTIFY_SMS_URL`、`INTERNAL_SERVICE_TOKEN`、`OSS_*`、`BILLING_*`、`PARTNER_FILES_ADMIN_ANY`）；
- crontab：`* * * * * php artisan schedule:run`；
- 新键 `PARTNER_SYSTEM_OPERATOR_ID`：平台「系统操作人」的用户 id。billing 的 typed-wallet 操作要求 operator_id ≥ 1，请填平台企业里一个真实的系统账号；不填默认 1。

**B**：
- 流程通过时调 `PartnerLifecycle::activate($mid, ['flow_instance_id'=>…])`（未付款会抛 PAYMENT_REQUIRED）；
- 缴费节点用 `feeOrder()` / `paymentStatus()`；
- 退出流程结束调 `startExitSettlement()`；
- 门槛实现 `ApplicationGate` 并 bind；
- `OnboardingFlowTest` 的金额期望请先把 `$this->wallets['DEPOSIT']=0`。
- **恢复**：新增 `PartnerLifecycle::reactivate(int $membershipId, array $context)`。
  - 状态：SUSPENDED / DEACTIVATED → ACTIVE；已经 ACTIVE 时幂等返回；EXPELLED 拒绝。
  - 调用入口：B 的 `CoreAdapter::reactivate` 先 `method_exists` 判断，有就直接调它。A 另外订阅 `flow.reactivate_approved` 兜底，payload 里的 `instance_no` 记为 current_flow_instance_id。
  - 到期日按以下顺序取：
    1. `context.expires_at`；
    2. 停用期间已缴续费 → 从恢复时起算一个周期。恢复流程的缴费节点调 `renewalOrder()`；DEACTIVATED 现在也能建单，付款后记一段未开始的计期，不续期；
    3. `payment_waived` 或续费价为 0 → 一个周期；
    4. 暂停中且原到期日未过 → 沿用原到期日；
    5. 都不满足（没缴费）→ 先恢复为生效，到期日 = 现在 + grace_days，并发 `membership.renewal_due`（reason=reactivated_unpaid）。
  - `context.require_payment=true` 时，没缴费改为抛 `PAYMENT_REQUIRED`。
  - 停用期间缴了费、但没恢复就退出的，退出时全额退回。
- **撤销已付升级**：`cancelChange()` 遇到已付款的变更单（走流程的升级，status=FLOW 且已付差价）时，调 billing 退款到企业余额（`to:'CASH'`，幂等键 `ptrefund:{单号}`），并作废升级计期段。未付的仍是关单。身份退出时，未完成的已付变更单同样退款。
- **applyPlanChange(NOW)**：已确认会把目标档相同的 FLOW / PENDING_PAY / PENDING_DEPOSIT / SCHEDULED 变更单置为 APPLIED。本批另外把**其余未完成的变更单一律置为 CANCELLED（已付的退款）**，不再挂着 open_key 挡住后续变更。
- **自然人推广渠道门槛**：
  - 原因：TH_CHANNEL 依赖企业指标（admin_realname），对自然人不成立。自然人只要求实名，而实名已是主体资格前置（qualifications NATURAL_PERSON=>REAL_NAME），B 也没有「个人实名」指标，所以自然人不挂门槛。
  - 数据：`pt_plans` 新增 `threshold_by_subject`（JSON），键存在且值为空表示该主体类型不挂门槛，后台套餐接口可读写。种子 `CHANNEL_STD` = `{ENTERPRISE:'TH_CHANNEL', INDIVIDUAL_BUSINESS:'TH_CHANNEL', NATURAL_PERSON:null}`。
  - A 这边：自然人申请推广渠道不调 `ApplicationGate`；`membership.applied` 的 `threshold_code` 按主体类型解析（自然人为 null），并带 `threshold_skipped:true`。
  - **请 B 配合**（二选一）。不改的话，B 的 `pe_threshold_bindings` 兜底仍会把 CHANNEL 映射到 TH_CHANNEL，自然人会在流程里被判不满足：
    - `FlowEventListener::onApplied` 在 `threshold_skipped=true` 时以 `threshold='skip'` 发起入驻流程；
    - 或 `ThresholdService::setFor` 认 `pt_plans.threshold_by_subject`。

**D / E / F / G**：
- 监听 `membership.exit_requested`，用 `registerObligation()` / `POST /internal/partner/obligations` 登记在途义务，结清后 resolve（D 已接入，测试中可见 COLLAB 义务）；
- 报表 `PartnerAdminController::report('coop'|'directory'|'delegation'|'score', fn(array $range) => ['kpis'=>…, 'columns'=>…, 'rows'=>…])` 在各自 ServiceProvider 里挂；
- E 的违约账单在 billing 建 PENALTY 单即可，A 的 `/wallets/penalties` 会读出来。

**C（申请页 / 审核台的文件）**：

1. **审核人读申请附件**：`GET /partner/files/{id}` 放行条件如下。
   - 查看人：平台企业（`PARTNER_PLATFORM_COMPANY_IDS`）里 B 审核岗的成员，或者平台管理员。
   - 文件必须属于本人经手审核任务的申请实例。经手指以下任一：派给本人、本人认领过或处理过、派给本人所在岗位且仍未结束。
   - 实例企业须等于文件归属企业，且满足其一：
     - 文件出现在该实例的节点提交数据里（`slots[*][*].id`，或任意层级的 `file_id` / `oss_file_id`）；
     - 登记时带了 `ref_type=flow_instance, ref_id=实例号`。**建议 C 登记附件时带上这两个字段**。
   - 返回加水印，并写 `pt_audit_logs`：action=`file.read`，reason=`REVIEW_TASK:{实例号}`。
2. **合同模板下载**：B 的 `pf_contract_templates.file_id` 指向的文件，放行条件：
   - 模板为 ACTIVE；
   - 查看企业有 draft / running / suspended / approved 的申请实例，且该实例的流程快照里出现了模板编码。自然人申请按 applicant_user_id 匹配。
   - 返回强制附件下载、不加水印，并写审计：reason=`CONTRACT_TEMPLATE:{code}`。
3. **平台管理员**：
   - 仍可读其他企业文件，因为 E 的投诉证据等还没有登记进 pt_files。现在每次读取都写审计（reason=`PLATFORM_ADMIN`）。
   - 设 `PARTNER_FILES_ADMIN_ANY=false` 后收紧为只能读审核关联文件和 pt_files 登记过的文件。建议 E / D 把证据登记好后关掉。
4. **其他情况一律 403**，包括：同企业但与审核任务无关的文件、别家的申请、非岗位成员、非平台企业的岗位成员、模板未被流程引用或已停用。

**J（与 J.md 对照，已对齐）**：
- 已对齐：
  - topup 返回 `{order_no}`（接受 purpose；预存款充值不少于 1000 元）；
  - `GET /wallets` 新增 `items[]`，形状按 J；
  - `GET /wallets/penalties`；
  - `GET /memberships/{id}/events`；
  - `GET /gifts`；
  - `PUT` / `DELETE /team/{userId}`，以及 `POST /team {user_id, roles[]}`；
  - `GET /team` 新增 `members[{user_id, roles[], locked}]`；
  - `GET /admin/role-types/{id}/publish-impact`；
  - publish 接受 `removal_mode=IMMEDIATE`（等同 force，走双人）；
  - 套餐接受 `threshold_set_code`、`flows{purpose:code}`，返回同名字段和 `gift_items`；
  - assign-plan 接受 `when`；
  - 冻结、解冻接口（解冻走双人）；
  - `/admin/reviews` 及其 approve、reject；
  - 所有双人操作返回 `{review:{id, action, status, …}}`，原有 `admin_request_id` 保留；
  - `/admin/reports/{kind}`：funnel 与 revenue 由 A 出，其余待各包挂，未挂时返回 `pending:true`。
- 仍有差异，请 J 改：
  - `/me` 非伙伴返回 200 + `subject:null`；
  - 礼包按 `gift_bundle_id` 引用，用 `/admin/gift-bundles` 维护，套餐保存不收 `gift_items[]`；
  - 钱包流水 `GET /wallets/{code}/transactions` 没做，请直接用 billing 企业端 `GET /billing/typed-wallets`；
  - 团队成员的姓名需要前端自己取（A 只有 user_id）。

## 已知问题

- 文件代理依赖 oss 的 `/internal/jdy2/oss/files/{id}/owner`（审计修复 Z-017），旧版 oss 没有时文件一律 503；水印字体没配（`OSS_WATERMARK_FONT`）时用 GD 内置字体，只有 ASCII。
- 通知邮件渠道只在收件人带 email 时发（用户邮箱是假地址，P6 说三期启用）。
- PLATFORM_ADMIN 角色的通知收件人 = 平台企业的超管（只读库）；只读库没配时这类通知记 NOT_SENT。
- 升级差价按「新档价 × 剩余天数 / 周期天数 − 当前段剩余价值」本地算，billing 未提供报价接口。
- 报表 coop / directory / delegation / score 需要各包挂接。
