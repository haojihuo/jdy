<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Support\Clock;
use App\Support\PartnerException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 契约 §4：状态与标记（只有 Core 改状态）。前五个方法签名照契约，其他模块按它编程；后面的是 Core 额外提供的编排方法，
 * B（流程引擎）在建申请、缴费节点、驳回 / 撤回、续费 / 升级缴费时会用到，见交接单「骨架已就绪」。
 *
 * 资金一律经 billing（Z2）：年费 / 保证金 / 预存款在缴费时由 PARTNER_FEE 订单分行收取；退款一律回企业现金余额（Z4 / D10）。
 */
class PartnerLifecycle
{
    public function __construct(
        private readonly MembershipStateMachine $sm,
        private readonly PlanCatalog $plans,
        private readonly PartnerOrders $orders,
        private readonly BillingClient $billing,
        private readonly GrantsSync $grants,
        private readonly GiftService $gifts,
        private readonly ExitSettlement $settlement,
        private readonly Notifier $notifier,
        private readonly CompanyDirectory $companies,
    ) {}

    // ================================================================ 契约 §4 五个方法

    /** 设置 / 解除限制标记（Z14）。不改状态、不停计时；幂等 */
    public function setFlag(int $membershipId, string $flag, bool $on, string $reason, ?int $operatorId = null): void
    {
        if (! in_array($flag, Rules::FLAGS, true)) {
            throw PartnerException::validation(['flag' => ['未知的限制标记：'.$flag]]);
        }
        $changed = DB::transaction(function () use ($membershipId, $flag, $on, $reason, $operatorId) {
            $m = $this->lock($membershipId);
            $flags = array_values(array_map('strval', Clock::decode($m->hold_flags)));
            $has = in_array($flag, $flags, true);
            if ($has === $on) {
                return null;
            }
            $flags = $on ? [...$flags, $flag] : array_values(array_diff($flags, [$flag]));
            DB::table('pt_memberships')->where('id', $membershipId)->update(['hold_flags' => json_encode($flags), 'revision' => $m->revision + 1, 'updated_at' => now()]);
            $this->sm->record($membershipId, $on ? 'FLAG_ON' : 'FLAG_OFF', null, null, null, null, $operatorId ? 'PLATFORM' : 'SYSTEM', $operatorId, $reason, ['flag' => $flag]);

            return $m;
        });
        if ($changed === null) {
            return;
        }
        PartnerEvents::emit('membership.hold_changed', $this->common($changed) + ['flag' => $flag, 'on' => $on, 'reason' => $reason, 'operator_id' => $operatorId], 'membership.hold_changed:'.$membershipId.':'.($changed->revision + 1));
        if ($on && in_array($flag, ['PLATFORM_FROZEN', 'DEPOSIT_SHORTFALL', 'QUALIFICATION_EXPIRED', 'ARREARS', 'EXPELLED'], true)) {
            $this->notifier->notify('membership.flag_on', $this->to($changed, ['SUPER_ADMIN', 'PARTNER_ADMIN']), $this->vars($changed) + ['flag' => $flag, 'flag_name' => $this->flagName($flag), 'reason' => $reason, 'ref' => 'flag:'.$membershipId.':'.$flag.':'.($changed->revision + 1)], ['inbox', 'sms']);
        }
    }

    /**
     * 流程「通过」结束时由 B 调：APPLYING / ONBOARDING → ACTIVE；计期从此刻开始、发礼包、推送加成（P1 §6.1）。
     * $context：flow_instance_id、operator_id、payment_waived（平台干预跳过缴费，B 负责双人）。已是 ACTIVE 时幂等返回。
     */
    public function activate(int $membershipId, array $context): void
    {
        $m = $this->get($membershipId);
        if ($m->status === 'ACTIVE') {
            return;
        }
        if (! in_array($m->status, ['APPLYING', 'ONBOARDING'], true)) {
            throw PartnerException::stateConflict((string) $m->status, ['APPLYING', 'ONBOARDING'], '只有申请中 / 入驻流程中的身份才能开通');
        }
        $plan = $this->plans->plan((int) $m->plan_id);
        $price = $this->plans->price((int) $plan->id, (int) $m->period_months);
        $paid = DB::table('pt_membership_periods')->where('membership_id', $membershipId)->where('kind', 'NEW')->whereNull('voided_at')->whereNotNull('paid_at')->orderBy('id')->first();
        $fee = $this->firstFee($m, $price);
        if ($paid === null && $fee > 0 && empty($context['payment_waived'])) {
            throw new PartnerException('PAYMENT_REQUIRED', '年费还没有支付，不能开通', 409, ['membership_id' => $membershipId, 'amount_cents' => $fee]);
        }
        $now = Clock::now();
        // V2（product/20）：period_months = 0 表示永久有效（免费的合作伙伴身份不到期、不续费）
        $expires = (int) $m->period_months > 0 ? $now->addMonths((int) $m->period_months) : null;
        $firstTime = $m->activated_at === null;
        $updates = [
            'period_start' => $now, 'expires_at' => $expires, 'grace_ends_at' => null, 'suspend_ends_at' => null,
            'activated_at' => $m->activated_at ?? $now,
            'current_flow_instance_id' => $context['flow_instance_id'] ?? $m->current_flow_instance_id,
        ];
        DB::transaction(function () use ($m, $membershipId, $updates, $paid, $now, $expires, $plan, $context) {
            if ($m->status === 'APPLYING') {
                $this->sm->transition($membershipId, 'ONBOARDING', 'ONBOARDING', 'FLOW', $context['operator_id'] ?? null, '流程开始');
            }
            $this->sm->transition($membershipId, 'ACTIVE', 'ACTIVATE', isset($context['operator_id']) ? 'PLATFORM' : 'FLOW', $context['operator_id'] ?? null, (string) ($context['reason'] ?? '入驻流程通过'), $updates);
            if ($paid !== null) {
                DB::table('pt_membership_periods')->where('id', $paid->id)->update(['starts_at' => $now, 'ends_at' => $expires, 'updated_at' => now()]);
            } else {
                DB::table('pt_membership_periods')->insertOrIgnore(['membership_id' => $membershipId, 'order_no' => 'FREE-'.$membershipId.'-'.$now->format('YmdHis'), 'kind' => 'NEW', 'plan_id' => $plan->id, 'months' => $m->period_months, 'starts_at' => $now, 'ends_at' => $expires, 'paid_cents' => 0, 'paid_at' => $now, 'created_at' => now(), 'updated_at' => now()]);
            }
            $subject = DB::table('pt_subjects')->where('id', $m->subject_id)->first();
            DB::table('pt_subjects')->where('id', $m->subject_id)->update([
                'status' => $subject->status === 'BLACKLISTED' ? 'BLACKLISTED' : 'NORMAL',
                'first_joined_at' => $subject->first_joined_at ?? $now,
                'updated_at' => now(),
            ]);
        });
        $m = $this->get($membershipId);
        $this->grants->sync($membershipId);
        if ($firstTime) {
            $this->gifts->onActivate($m);
        }
        PartnerEvents::emit('membership.activated', $this->common($m) + ['activated_at' => $now->toIso8601String(), 'expires_at' => $expires?->toIso8601String(), 'first_time' => $firstTime], 'membership.activated:'.$membershipId.':'.$now->format('YmdHis'));
        PartnerEvents::emit('partner.role.activated', $this->p4($m, 'partner.role.activated') + ['activated_at' => $now->toIso8601String()], 'partner.role.activated:'.$membershipId.':'.$now->format('YmdHis'));
        $this->notifier->notify('membership.activated', $this->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), $this->vars($m) + ['expires_at' => $expires?->format('Y-m-d') ?? '长期', 'ref' => 'activated:'.$membershipId]);
        $this->notifier->resolveTodo('pay:'.$membershipId);
    }

    /** NOW：立即换档（升级生效 / 平台指派）；PERIOD_END：到期时生效（降级 / 换档续费排期） */
    public function applyPlanChange(int $membershipId, string $toPlanCode, string $when): void
    {
        $m = $this->get($membershipId);
        $to = $this->plans->latest($toPlanCode, (int) $m->role_type_id);
        if ($to === null) {
            throw PartnerException::validation(['to_plan_code' => ['同一角色类型下没有这个套餐：'.$toPlanCode]]);
        }
        if ($when === 'PERIOD_END') {
            if (! in_array($m->status, ['ACTIVE', 'GRACE'], true)) {
                throw PartnerException::stateConflict((string) $m->status, ['ACTIVE', 'GRACE']);
            }
            $open = DB::table('pt_plan_changes')->where('membership_id', $membershipId)->whereNotNull('open_key')->first();
            if ($open !== null) {
                if ($open->status === 'SCHEDULED' && $open->to_plan_code === $toPlanCode) {
                    return;
                }
                throw PartnerException::duplicate('这个身份已有一张未完成的变更单');
            }
            $from = $this->plans->plan((int) $m->plan_id);
            DB::table('pt_plan_changes')->insert([
                'membership_id' => $membershipId, 'type' => (int) $to->tier_rank < (int) $from->tier_rank ? 'DOWNGRADE' : 'RENEW_SWITCH',
                'from_plan_id' => $m->plan_id, 'to_plan_id' => $to->id, 'to_plan_code' => $toPlanCode, 'status' => 'SCHEDULED',
                'effective_at' => $m->expires_at, 'open_key' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->sm->record($membershipId, 'CHANGE_SCHEDULED', null, null, (string) $m->plan_code, $toPlanCode, 'USER', null, '到期时换档');
            PartnerEvents::emit('membership.plan_change_scheduled', $this->common($m) + ['to_plan_code' => $toPlanCode, 'effective_at' => $m->expires_at], 'membership.plan_change_scheduled:'.$membershipId.':'.$m->revision);

            return;
        }
        if ($when !== 'NOW') {
            throw PartnerException::validation(['when' => ['只能是 NOW 或 PERIOD_END']]);
        }
        if (! in_array($m->status, ['ACTIVE', 'GRACE'], true)) {
            throw PartnerException::stateConflict((string) $m->status, ['ACTIVE', 'GRACE'], '只有生效中的身份才能换档');
        }
        $this->switchPlan($m, $to, 'PLAN_CHANGE');
    }

    /** 进入退出结算（B 的退出流程结束时调；伙伴自愿退出） */
    public function startExitSettlement(int $membershipId, string $reason): void
    {
        $this->startExit($membershipId, $reason, 'VOLUNTARY');
    }

    /**
     * 平台强制退出；$expel = 清退（打 EXPELLED、主体拉黑，不得再入驻）。双人审核在调用方（平台端接口 / E 的处罚）做。
     * X1（R2 P1-2）：$reasonType = PLATFORM 表示「平台原因」（下线角色 / 套餐等）：年费按天退、保证金不冻结 90 天（ExitSettlement）；
     * 默认 FORCED（伙伴原因，年费不退）。清退一律 EXPEL。
     */
    public function forceExit(int $membershipId, string $reason, bool $expel, ?string $reasonType = null): void
    {
        $m = $this->get($membershipId);
        if ($expel) {
            $this->setFlag($membershipId, 'EXPELLED', true, $reason);
            DB::table('pt_subjects')->where('id', $m->subject_id)->update(['status' => 'BLACKLISTED', 'blacklisted_at' => now(), 'updated_at' => now()]);
        }
        if (in_array($m->status, ['APPLYING', 'ONBOARDING'], true)) {
            $this->reject($membershipId, $reason, 'PLATFORM');

            return;
        }
        if ($m->status === 'EXITING' || Rules::isTerminal((string) $m->status)) {
            return;
        }
        $type = $expel ? 'EXPEL' : (strtoupper((string) $reasonType) === 'PLATFORM' ? 'PLATFORM' : 'FORCED');
        $this->startExit($membershipId, $reason, $type, 'PLATFORM');
    }

    // ================================================================ 主体与申请（B 用）

    /** 找到或建主体。企业 / 个体户按 company_id，自然人按 user_id（Z3） */
    public function ensureSubject(?int $companyId, ?int $userId, string $subjectType, string $displayName = '', ?string $creditCode = null): int
    {
        if (! in_array($subjectType, Rules::SUBJECT_TYPES, true)) {
            throw PartnerException::validation(['subject_type' => ['主体类型只能是 '.implode(' / ', Rules::SUBJECT_TYPES)]]);
        }
        if ($subjectType === 'NATURAL_PERSON') {
            if (! $userId) {
                throw PartnerException::validation(['user_id' => ['自然人主体要有用户']]);
            }
            $row = DB::table('pt_subjects')->where('user_id', $userId)->whereNull('company_id')->first();
        } else {
            if (! $companyId) {
                throw PartnerException::validation(['company_id' => ['企业主体要有企业']]);
            }
            if (in_array($companyId, (array) config('partner.platform_company_ids'), true) || in_array($companyId, (array) config('partner.bridge_company_ids'), true)) {
                throw new PartnerException('SUBJECT_NOT_ALLOWED', '平台企业和身份桥企业不能申请成为合作伙伴', 403);
            }
            $row = DB::table('pt_subjects')->where('company_id', $companyId)->first();
        }
        if ($row !== null) {
            if ($displayName !== '' && $row->display_name === '') {
                DB::table('pt_subjects')->where('id', $row->id)->update(['display_name' => mb_substr($displayName, 0, 128), 'updated_at' => now()]);
            }

            return (int) $row->id;
        }
        if ($creditCode !== null && DB::table('pt_subjects')->where('credit_code', $creditCode)->exists()) {
            throw PartnerException::duplicate('这个统一社会信用代码已经有伙伴主体');
        }
        DB::table('pt_subjects')->insertOrIgnore([
            'subject_type' => $subjectType,
            'company_id' => $subjectType === 'NATURAL_PERSON' ? null : $companyId,
            'user_id' => $subjectType === 'NATURAL_PERSON' ? $userId : null,
            'credit_code' => $creditCode,
            'display_name' => mb_substr($displayName, 0, 128),
            'status' => 'NORMAL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) ($subjectType === 'NATURAL_PERSON'
            ? DB::table('pt_subjects')->where('user_id', $userId)->whereNull('company_id')->value('id')
            : DB::table('pt_subjects')->where('company_id', $companyId)->value('id'));
    }

    /**
     * 建申请（APPLYING）。只做 Core 层面的校验：角色已发布且允许自助申请（或 context.invited）、主体类型在入驻资质里、
     * 主体没被拉黑、套餐可申请、角色互斥 / 依赖、同角色没有未终结的身份。门槛（ELIGIBILITY_NOT_MET）由 B 校验。
     * 成功后发 membership.applied，B 订阅后启动入驻流程。
     */
    public function createApplication(int $subjectId, string $roleTypeCode, string $planCode, array $context = []): int
    {
        $subject = DB::table('pt_subjects')->where('id', $subjectId)->first();
        if ($subject === null) {
            throw PartnerException::notFound('伙伴主体不存在');
        }
        if ($subject->status === 'BLACKLISTED') {
            throw new PartnerException('SUBJECT_BLACKLISTED', '已被平台清退，不能再申请', 403);
        }
        $rt = $this->plans->roleType($roleTypeCode);
        if ($rt === null || $rt->status !== 'PUBLISHED') {
            throw PartnerException::validation(['role_type_code' => ['这个角色类型没有开放']]);
        }
        if (! $rt->self_apply && empty($context['invited'])) {
            throw new PartnerException('ROLE_NOT_APPLICABLE', '这个角色暂不开放申请，只能由平台邀请', 403);
        }
        if (! in_array($subject->subject_type, Clock::decode($rt->subject_types), true)) {
            throw new PartnerException('SUBJECT_TYPE_NOT_ALLOWED', '这个角色不接受「'.$subject->subject_type.'」主体', 403, ['allowed' => Clock::decode($rt->subject_types)]);
        }
        $plan = $this->plans->latest($planCode, (int) $rt->id);
        if ($plan === null || $plan->status !== 'PUBLISHED' || (! $plan->applicable && empty($context['invited']))) {
            throw PartnerException::validation(['plan_code' => ['这个套餐不能申请']]);
        }
        $this->checkRelations($subjectId, (int) $rt->id);
        try {
            $id = DB::table('pt_memberships')->insertGetId([
                'subject_id' => $subjectId,
                'company_id' => $subject->company_id,
                'role_type_id' => $rt->id,
                'role_type_code' => $rt->code,
                'role_type_version' => max(1, (int) $rt->published_version),
                'plan_id' => $plan->id,
                'plan_code' => $plan->code,
                'status' => 'APPLYING',
                'hold_flags' => '[]',
                'period_months' => (int) ($context['months'] ?? $plan->period_months),
                'applied_at' => now(),
                'auto_renew' => (bool) $plan->auto_renew_default,
                'live_key' => 1,
                'revision' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if (str_contains($e->getMessage(), 'uk_pt_memberships_live') || str_contains(strtolower($e->getMessage()), 'unique')) {
                throw PartnerException::duplicate('这个角色已有进行中的申请或身份');
            }
            throw $e;
        }
        $this->sm->record($id, 'APPLY', null, 'APPLYING', null, (string) $plan->code, isset($context['operator_id']) ? 'USER' : 'SYSTEM', $context['operator_id'] ?? null, null, array_intersect_key($context, array_flip(['invited', 'months'])));
        $m = $this->get($id);
        PartnerEvents::emit('membership.applied', $this->common($m) + [
            'subject_type' => (string) $subject->subject_type,
            'threshold_code' => $this->plans->thresholdCode($plan, (string) $subject->subject_type),
            'threshold_skipped' => $this->plans->thresholdSkipped($plan, (string) $subject->subject_type), // true 时 B 的入驻流程应按 threshold=skip 发起
            'onboarding_flow_code' => $this->plans->flowCode($plan, 'onboarding'),
            'applicant_user_id' => $context['operator_id'] ?? null,
        ], 'membership.applied:'.$id);

        return $id;
    }

    public function startOnboarding(int $membershipId, ?string $flowInstanceId = null): void
    {
        $m = $this->get($membershipId);
        if ($m->status === 'ONBOARDING') {
            return;
        }
        $this->sm->transition($membershipId, 'ONBOARDING', 'ONBOARDING', 'FLOW', null, '入驻流程开始', ['current_flow_instance_id' => $flowInstanceId]);
    }

    /** 驳回（预审 / 流程驳回 / 平台终止）。已付的年费与保证金按原单全额退到企业余额（P1 §10.3） */
    public function reject(int $membershipId, string $reason, string $operatorType = 'FLOW', ?int $operatorId = null): void
    {
        $this->endApplication($membershipId, 'REJECTED', $reason, $operatorType, $operatorId);
    }

    public function withdraw(int $membershipId, string $reason, ?int $operatorId = null): void
    {
        $this->endApplication($membershipId, 'WITHDRAWN', $reason, 'USER', $operatorId);
    }

    // ================================================================ 缴费（B 的缴费节点调）

    /**
     * 入驻缴费单（NEW）：年费 + 保证金差额（入 DEPOSIT）+ 预存款差额（入 PREPAID），分行（契约 H1 lines）。幂等。
     * 全部为 0 时不建单，返回 paid=true。
     *
     * @return array{order_no:?string, amount_cents:int, paid:bool, lines:list<array<string, mixed>>}
     */
    public function feeOrder(int $membershipId, int $userId = 0): array
    {
        $m = $this->get($membershipId);
        if (! in_array($m->status, ['APPLYING', 'ONBOARDING'], true)) {
            throw PartnerException::stateConflict((string) $m->status, ['APPLYING', 'ONBOARDING']);
        }
        $paid = DB::table('pt_membership_periods')->where('membership_id', $membershipId)->where('kind', 'NEW')->whereNull('voided_at')->whereNotNull('paid_at')->first();
        if ($paid !== null) {
            return ['order_no' => (string) $paid->order_no, 'amount_cents' => (int) $paid->paid_cents, 'paid' => true, 'lines' => []];
        }
        $this->requireCompany($m);
        $plan = $this->plans->plan((int) $m->plan_id);
        $lines = $this->newLines($m, $plan);
        $total = array_sum(array_column($lines, 'amount_cents'));
        if ($total <= 0) {
            return ['order_no' => null, 'amount_cents' => 0, 'paid' => true, 'lines' => []];
        }
        $res = $this->orders->create('PTN-'.$membershipId, (int) $m->company_id, 'PARTNER_FEE', 'NEW', PartnerOrders::REF_MEMBERSHIP, (string) $membershipId, $total, $lines, '伙伴年费 · '.$this->roleName($m).' · '.$plan->name, $userId);
        $this->notifier->todo('PARTNER_PAY', (int) $m->company_id, null, '待缴伙伴年费 / 保证金（'.$plan->name.'）', 'plan-center?tab=orders&no='.$res['order_no'], null, 'pay:'.$membershipId);
        $this->notifier->notify('membership.pay_required', $this->to($m, ['SUPER_ADMIN', 'FINANCE']), $this->vars($m) + ['amount' => number_format($total / 100, 2), 'order_no' => $res['order_no'], 'ref' => 'pay:'.$membershipId], ['inbox', 'sms']);

        return ['order_no' => $res['order_no'], 'amount_cents' => $total, 'paid' => $res['status'] === 'PAID', 'lines' => $lines];
    }

    /** 缴费节点的通过条件查询 @return array{required:bool, paid:bool, order_no:?string, amount_cents:int} */
    public function paymentStatus(int $membershipId): array
    {
        $m = $this->get($membershipId);
        $paid = DB::table('pt_membership_periods')->where('membership_id', $membershipId)->where('kind', 'NEW')->whereNull('voided_at')->whereNotNull('paid_at')->first();
        if ($paid !== null) {
            return ['required' => true, 'paid' => true, 'order_no' => (string) $paid->order_no, 'amount_cents' => (int) $paid->paid_cents];
        }
        $order = DB::table('pt_billing_orders')->where('ref_type', PartnerOrders::REF_MEMBERSHIP)->where('ref_id', (string) $membershipId)->where('sub_type', 'NEW')->orderByDesc('id')->first();
        $total = $m->company_id === null ? 0 : array_sum(array_column($this->newLines($m, $this->plans->plan((int) $m->plan_id)), 'amount_cents'));

        return ['required' => $total > 0, 'paid' => $total <= 0, 'order_no' => $order?->order_no, 'amount_cents' => $total];
    }

    /**
     * 续费单（RENEW）：目标档 = 已排期的换档 / 传入的换档（宽限、暂停期内）/ 当前档最新版本（下线则继任档）。
     * 价格为 0 的直接续期。幂等：同一身份同一到期日同一目标档只有一张单。
     *
     * @return array{order_no:?string, amount_cents:int, renewed:bool, to_plan_code:string}
     */
    public function renewalOrder(int $membershipId, ?string $toPlanCode = null, int $userId = 0): array
    {
        $m = $this->get($membershipId);
        // DEACTIVATED 也能建单：B 的「恢复」流程缴费节点用它；付款先挂起，reactivate() 时才计期
        if (! in_array($m->status, ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED'], true)) {
            throw PartnerException::stateConflict((string) $m->status, ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED'], '已退出的身份不能续费');
        }
        $target = $this->renewTarget($m, $toPlanCode);
        $price = $this->plans->price((int) $target->id, (int) $m->period_months);
        $key = 'PTR-'.$membershipId.'-'.CarbonImmutable::parse((string) $m->expires_at)->format('Ymd').'-'.$target->code;
        if ($price['price_cents'] <= 0) {
            $this->applyRenewal($membershipId, 'FREE-'.$key, (int) $target->id, 0, null);

            return ['order_no' => null, 'amount_cents' => 0, 'renewed' => true, 'to_plan_code' => (string) $target->code];
        }
        $this->requireCompany($m);
        $res = $this->orders->create($key, (int) $m->company_id, 'PARTNER_FEE', 'RENEW', PartnerOrders::REF_MEMBERSHIP, (string) $membershipId, $price['price_cents'],
            [['kind' => 'PARTNER_FEE', 'amount_cents' => $price['price_cents'], 'plan_id' => (int) $target->id, 'months' => (int) $m->period_months]],
            '伙伴续费 · '.$this->roleName($m).' · '.$target->name, $userId);

        return ['order_no' => $res['order_no'], 'amount_cents' => $price['price_cents'], 'renewed' => $res['status'] === 'PAID', 'to_plan_code' => (string) $target->code];
    }

    /** 升级报价（不建单）@return array{to_plan_code:string, amount_cents:int, remaining_days:int, period_days:int, deposit_extra_cents:int} */
    public function upgradeQuote(int $membershipId, string $toPlanCode): array
    {
        $m = $this->get($membershipId);
        [$from, $to] = $this->upgradeCheck($m, $toPlanCode);

        return ['to_plan_code' => $toPlanCode] + $this->prorata($m, $from, $to) + ['deposit_extra_cents' => max(0, (int) $to->deposit_required_cents - (int) $from->deposit_required_cents), 'deposit_gap_cents' => $this->depositGap($m, $to)];
    }

    /**
     * 申请升级（只在 ACTIVE；P1 §6.3）。目标档配了升级流程：建变更单（FLOW）并发 membership.upgrade_requested，B 启动流程，
     * 缴费节点调 changeOrder()，流程结束调 applyPlanChange(NOW)。没配流程：直接建补差价单，付款后（且保证金补足）自动生效。
     *
     * @return array{change_id:int, status:string, order_no:?string, amount_cents:int, flow_code:?string}
     */
    public function requestUpgrade(int $membershipId, string $toPlanCode, int $userId = 0): array
    {
        $m = $this->get($membershipId);
        [$from, $to] = $this->upgradeCheck($m, $toPlanCode);
        if (DB::table('pt_plan_changes')->where('membership_id', $membershipId)->whereNotNull('open_key')->exists()) {
            throw PartnerException::duplicate('这个身份已有一张未完成的变更单');
        }
        $quote = $this->prorata($m, $from, $to);
        $flow = $this->plans->flowCode($to, 'upgrade');
        $changeId = DB::table('pt_plan_changes')->insertGetId([
            'membership_id' => $membershipId, 'type' => 'UPGRADE', 'from_plan_id' => $from->id, 'to_plan_id' => $to->id, 'to_plan_code' => $to->code,
            'status' => $flow ? 'FLOW' : 'PENDING_PAY', 'amount_cents' => $quote['amount_cents'], 'open_key' => 1, 'created_by' => $userId ?: null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->sm->record($membershipId, 'UPGRADE_REQUEST', null, null, (string) $from->code, (string) $to->code, 'USER', $userId ?: null, null, ['change_id' => $changeId] + $quote);
        if ($flow) {
            PartnerEvents::emit('membership.upgrade_requested', $this->common($m) + ['change_id' => $changeId, 'to_plan_code' => (string) $to->code, 'amount_cents' => $quote['amount_cents'], 'flow_code' => $flow, 'threshold_code' => $this->plans->thresholdCode($to)], 'membership.upgrade_requested:'.$changeId);

            return ['change_id' => $changeId, 'status' => 'FLOW', 'order_no' => null, 'amount_cents' => $quote['amount_cents'], 'flow_code' => $flow];
        }
        $order = $this->changeOrder($changeId, $userId);

        return ['change_id' => $changeId, 'status' => (string) DB::table('pt_plan_changes')->where('id', $changeId)->value('status'), 'order_no' => $order['order_no'], 'amount_cents' => $quote['amount_cents'], 'flow_code' => null];
    }

    /** 升级补差价单（B 升级流程的缴费节点也调它）。差价为 0 直接进入「待生效」处理 @return array{order_no:?string, amount_cents:int, paid:bool} */
    public function changeOrder(int $changeId, int $userId = 0): array
    {
        $c = DB::table('pt_plan_changes')->where('id', $changeId)->first();
        if ($c === null || $c->open_key === null) {
            throw PartnerException::notFound('变更单不存在或已结束');
        }
        $m = $this->get((int) $c->membership_id);
        $to = $this->plans->plan((int) $c->to_plan_id);
        // X1（R3 P1-5）：升级单同时收保证金差额（新档应缴 − 当前保证金可用余额），入 DEPOSIT 钱包；否则生效后立刻被打「保证金不足」
        $lines = [];
        if ((int) $c->amount_cents > 0) {
            $lines[] = ['kind' => 'PARTNER_FEE', 'amount_cents' => (int) $c->amount_cents, 'plan_id' => (int) $to->id];
        }
        $gap = $this->depositGap($m, $to);
        if ($gap > 0) {
            $lines[] = ['kind' => 'DEPOSIT', 'amount_cents' => $gap, 'target_wallet_type' => (string) ($to->deposit_wallet_code ?: config('partner.lifecycle.deposit_wallet'))];
        }
        $total = array_sum(array_column($lines, 'amount_cents'));
        if ($total <= 0) {
            $this->onChangePaid($c, null);

            return ['order_no' => null, 'amount_cents' => 0, 'paid' => true, 'lines' => []];
        }
        $this->requireCompany($m);
        $res = $this->orders->create('PTU-'.$changeId, (int) $m->company_id, 'PARTNER_FEE', 'UPGRADE', PartnerOrders::REF_PLAN_CHANGE, (string) $changeId, $total,
            $lines, '伙伴升级 · '.$this->roleName($m).' · '.$to->name, $userId);
        DB::table('pt_plan_changes')->where('id', $changeId)->update(['order_no' => $res['order_no'], 'updated_at' => now()]);

        return ['order_no' => $res['order_no'], 'amount_cents' => (int) $res['amount_cents'], 'paid' => $res['status'] === 'PAID', 'lines' => $lines];
    }

    /** 换到 $to 后保证金还差多少（主体其他在册身份应缴 + 新档应缴 − 当前可用；billing 查不到按 0 处理，生效时 DepositMonitor 再兜底） */
    public function depositGap(object $m, object $to): int
    {
        $need = (int) $to->deposit_required_cents;
        if ($m->company_id === null || $need <= 0) {
            return 0;
        }
        $need += app(DepositMonitor::class)->requiredCents((int) $m->subject_id, (int) $m->id);
        try {
            $w = $this->billing->typedWallets((int) $m->company_id);
        } catch (Throwable) {
            return 0;
        }

        return max(0, $need - (int) ($w[(string) ($to->deposit_wallet_code ?: config('partner.lifecycle.deposit_wallet'))]['available_cents'] ?? 0));
    }

    /** 降级：不走流程，排期到本期末（ACTIVE / GRACE） */
    public function requestDowngrade(int $membershipId, string $toPlanCode, int $userId = 0): void
    {
        $m = $this->get($membershipId);
        $from = $this->plans->plan((int) $m->plan_id);
        $to = $this->plans->latest($toPlanCode, (int) $m->role_type_id);
        if ($to === null || (int) $to->tier_rank >= (int) $from->tier_rank) {
            throw PartnerException::validation(['to_plan_code' => ['只能降到同一角色下更低的档位']]);
        }
        $this->applyPlanChange($membershipId, $toPlanCode, 'PERIOD_END');
    }

    /** 撤销未完成的变更单（排期的降级、待付款的升级） */
    public function cancelChange(int $membershipId, ?int $userId = null): void
    {
        $c = DB::table('pt_plan_changes')->where('membership_id', $membershipId)->whereNotNull('open_key')->first();
        if ($c === null) {
            throw PartnerException::notFound('没有未完成的变更单');
        }
        if (! in_array($c->status, ['SCHEDULED', 'PENDING_PAY', 'FLOW'], true)) {
            throw PartnerException::stateConflict((string) $c->status, ['SCHEDULED', 'PENDING_PAY', 'FLOW'], '已付款的变更单不能撤销');
        }
        // 先置 CANCELLED（X1，R2 P1-8）：关单时若发现企业刚付了款，付款履约见到 CANCELLED 会全额退，不会把升级生效
        // 只撤还没生效的：这一刻付款刚让升级生效的话，不能再撤（否则档位升了、钱也退了）
        $n = DB::table('pt_plan_changes')->where('id', $c->id)->whereNotNull('open_key')->whereIn('status', ['SCHEDULED', 'PENDING_PAY', 'FLOW'])
            ->update(['status' => 'CANCELLED', 'open_key' => null, 'updated_at' => now()]);
        if ($n === 0) {
            $now = (string) DB::table('pt_plan_changes')->where('id', $c->id)->value('status');

            throw PartnerException::stateConflict($now, ['SCHEDULED', 'PENDING_PAY', 'FLOW'], '变更单状态刚刚变了，请刷新后再看');
        }
        $refund = $this->settleCancelledChange($c, '升级撤销，退回已付差价');
        $this->sm->record($membershipId, 'CHANGE_CANCEL', null, null, null, (string) $c->to_plan_code, 'USER', $userId, null, $refund);
        PartnerEvents::emit('membership.plan_change_cancelled', ['membership_id' => $membershipId, 'change_id' => (int) $c->id], 'membership.plan_change_cancelled:'.$c->id);
    }

    /**
     * 撤销中的变更单的钱：未付 → 关单；已付（走流程的升级先付了差价，status=FLOW）→ 退到企业余额（billing 按「只退平台收入」规则），作废升级计期段。
     *
     * @return array{refunded_order:?string, refund_cents:int}
     */
    private function settleCancelledChange(object $c, string $reason): array
    {
        if (! $c->order_no) {
            // 变更单上没有单号，不等于没建过单：建单应答可能丢了，按我方单号查清再关
            $row = DB::table('pt_billing_orders')->where('ref_type', PartnerOrders::REF_PLAN_CHANGE)->where('ref_id', (string) $c->id)->orderByDesc('id')->first();
            if ($row === null) {
                return ['refunded_order' => null, 'refund_cents' => 0];
            }
            if ($row->order_no === null) {
                $st = $this->orders->closeOrRetry((string) $row->request_no, '伙伴撤销变更');

                return ['refunded_order' => $st === 'PAID' ? (string) DB::table('pt_billing_orders')->where('id', $row->id)->value('order_no') : null, 'refund_cents' => 0, 'close' => $st];
            }
            $c->order_no = $row->order_no;
        }
        $paid = DB::table('pt_billing_orders')->where('order_no', $c->order_no)->value('status') === 'PAID'
            || DB::table('pt_membership_periods')->where('order_no', $c->order_no)->whereNull('voided_at')->exists();
        if (! $paid) {
            // close() 发现 billing 已付时会立即走付款履约（onChangePaid 见到已撤销 → 全额退），这里不重复退
            $st = $this->orders->close((string) $c->order_no, '伙伴撤销变更');

            return ['refunded_order' => $st === 'PAID' ? (string) $c->order_no : null, 'refund_cents' => 0, 'close' => $st];
        }
        $m = $this->get((int) $c->membership_id);

        return $this->refundChangeOrder($m, (string) $c->order_no, $reason);
    }

    /** 已付升级单全额退回（年费差价退到企业余额；保证金行走钱包退回）并作废升级计期段。幂等（固定幂等键） */
    public function refundChangeOrder(object $m, string $orderNo, string $reason): array
    {
        DB::table('pt_membership_periods')->where('order_no', $orderNo)->whereNull('voided_at')->update(['voided_at' => now(), 'updated_at' => now()]);

        return ['refunded_order' => $orderNo] + $this->refundPaidOrder($m, $orderNo, $reason);
    }

    /**
     * X1（R2 P1-6 / P1-8）：已付伙伴订单全额退回。年费等平台收入行 → billing 订单退款（退到企业余额）；
     * 保证金 / 预存款行 → WalletRefunds（保证金 refund-to-cash，双人走平台审核；预存款只在主体没有在册身份时转现金）。
     *
     * @return array{refund_cents:int, wallets:array<string, mixed>}
     */
    public function refundPaidOrder(object $m, string $orderNo, string $reason): array
    {
        $row = DB::table('pt_billing_orders')->where('order_no', $orderNo)->first();
        $lines = $row !== null ? Clock::decode($row->lines) : [];
        $fee = 0;
        $wallets = [];
        foreach ($lines as $l) {
            $kind = strtoupper((string) ($l['kind'] ?? 'PARTNER_FEE'));
            $target = strtoupper((string) ($l['target_wallet_type'] ?? $l['credit_to'] ?? ''));
            if (in_array($kind, ['DEPOSIT', 'PREPAID'], true) && $target !== '' && $target !== 'REVENUE') {
                $wallets[$target] = ($wallets[$target] ?? 0) + (int) ($l['amount_cents'] ?? 0);
            } else {
                $fee += (int) ($l['amount_cents'] ?? 0);
            }
        }
        if ($lines === [] && $row !== null) {
            $fee = (int) $row->amount_cents;
        }
        $this->refundQuietly($m, $orderNo, $fee, 'ptrefund:'.$orderNo, $reason);
        $out = [];
        if ($m->company_id !== null) {
            foreach ($wallets as $code => $amt) {
                $out[$code] = app(WalletRefunds::class)->refund((int) $m->company_id, $code, $amt, 'ptwrefund:'.$orderNo.':'.$code, $reason, (int) $m->subject_id);
            }
        }

        return ['refund_cents' => $fee, 'wallets' => $out];
    }

    public function setAutoRenew(int $membershipId, bool $on, ?int $userId = null): void
    {
        DB::table('pt_memberships')->where('id', $membershipId)->update(['auto_renew' => $on, 'updated_at' => now()]);
        $this->sm->record($membershipId, $on ? 'AUTO_RENEW_ON' : 'AUTO_RENEW_OFF', null, null, null, null, 'USER', $userId, null);
    }

    // ================================================================ 退出

    /**
     * 伙伴申请退出：套餐 / 角色配了退出流程 → 发 membership.exit_applied，B 启动流程，流程结束调 startExitSettlement；
     * 没配 → 直接进入退出结算。
     *
     * @return array{flow_code:?string, status:string}
     */
    public function requestExit(int $membershipId, string $reason, ?int $userId = null): array
    {
        $m = $this->get($membershipId);
        if (! in_array($m->status, ['ACTIVE', 'GRACE', 'SUSPENDED'], true)) {
            throw PartnerException::stateConflict((string) $m->status, ['ACTIVE', 'GRACE', 'SUSPENDED']);
        }
        $flow = $this->plans->flowCode($this->plans->plan((int) $m->plan_id), 'exit');
        $this->sm->record($membershipId, 'EXIT_APPLY', null, null, null, null, 'USER', $userId, $reason);
        if ($flow !== null) {
            PartnerEvents::emit('membership.exit_applied', $this->common($m) + ['flow_code' => $flow, 'reason' => $reason, 'applicant_user_id' => $userId], 'membership.exit_applied:'.$membershipId.':'.$m->revision);

            return ['flow_code' => $flow, 'status' => (string) $m->status];
        }
        $this->startExit($membershipId, $reason, 'VOLUNTARY', 'USER', $userId);

        return ['flow_code' => null, 'status' => 'EXITING'];
    }

    /**
     * 进入 EXITING：关自动续费、撤销未完成的变更单、排结算步骤 1–3 并立即尝试；发 membership.exit_requested，
     * 各模块监听后用 registerObligation() 登记在途委托 / 合作 / 投诉等义务，结清后 resolveObligation()。
     * $reasonType：VOLUNTARY / AUTO（停用期满）/ FORCED / EXPEL / PLATFORM（平台原因：年费按天退、保证金不冻结）
     */
    public function startExit(int $membershipId, string $reason, string $reasonType, string $operatorType = 'SYSTEM', ?int $operatorId = null): void
    {
        $m = $this->get($membershipId);
        if ($m->status === 'EXITING') {
            return;
        }
        $deadline = Clock::now()->addDays((int) config('partner.lifecycle.exit_obligation_days', 30));
        DB::transaction(function () use ($membershipId, $reason, $reasonType, $operatorType, $operatorId) {
            $this->sm->transition($membershipId, 'EXITING', 'EXIT_START', $operatorType, $operatorId, $reason, ['exit_started_at' => now(), 'exit_reason_type' => $reasonType, 'auto_renew' => false]);
            foreach (DB::table('pt_plan_changes')->where('membership_id', $membershipId)->whereNotNull('open_key')->get() as $c) {
                // 先置 CANCELLED 再处理钱（X1，R2 P1-8：关单时发现已付会立即走付款履约，见到 CANCELLED 就全额退）
                DB::table('pt_plan_changes')->where('id', $c->id)->update(['status' => 'CANCELLED', 'open_key' => null, 'updated_at' => now()]);
                // 未付关单；走流程已付差价的升级（FLOW）退回企业余额
                $this->settleCancelledChange($c, '身份退出，退回未生效升级的差价');
            }
        });
        $m = $this->get($membershipId);
        // 停用期间付了续费却没恢复就退出：那段未开始的计期全额退回
        foreach (DB::table('pt_membership_periods')->where('membership_id', $membershipId)->where('kind', 'RENEW')->whereNull('starts_at')->whereNull('voided_at')->get() as $p) {
            DB::table('pt_membership_periods')->where('id', $p->id)->update(['voided_at' => now(), 'updated_at' => now()]);
            $this->refundQuietly($m, (string) $p->order_no, (int) $p->paid_cents, 'ptrefund:'.$p->order_no, '未恢复即退出，退回停用期间缴的续费');
        }
        // X1（R2 P0-1）：退出中的身份不再计入应缴额，立即把新应缴额推给 billing（否则退出后保证金被 EXCESS_ONLY 卡死）
        $this->syncDeposit((int) $m->subject_id);
        $this->settlement->planOnExiting($m);
        $this->checkDebt($m);
        PartnerEvents::emit('membership.exit_requested', $this->common($m) + ['reason' => $reason, 'reason_type' => $reasonType, 'deadline_at' => $deadline->toIso8601String()], 'membership.exit_requested:'.$membershipId.':'.$m->revision);
        $this->settlement->run($membershipId);
        $this->notifier->notify('membership.exiting', $this->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), $this->vars($m) + ['reason' => $reason, 'ref' => 'exiting:'.$membershipId]);
        $this->tryCompleteExit($membershipId);
    }

    /** 退出被撤回（仅计期未结束时，P1 §6.1）：EXITING → ACTIVE，解冻保证金、恢复加成 */
    public function cancelExit(int $membershipId, string $reason, ?int $operatorId = null): void
    {
        $m = $this->get($membershipId);
        if ($m->status !== 'EXITING') {
            throw PartnerException::stateConflict((string) $m->status, ['EXITING']);
        }
        // V2：永久有效的身份（period_months=0，expires_at 为空）随时可撤回退出
        $ended = $m->expires_at === null ? (int) $m->period_months > 0 : CarbonImmutable::parse((string) $m->expires_at)->isPast();
        if ($ended || in_array('EXPELLED', Clock::decode($m->hold_flags), true)) {
            throw PartnerException::stateConflict('EXITING', [], '计期已结束或已被清退，不能撤回退出');
        }
        $frozen = DB::table('pt_exit_settlements')->where('membership_id', $membershipId)->where('step', 'FREEZE_DEPOSIT')->where('status', 'DONE')->orderByDesc('id')->first();
        if ($frozen !== null && (int) $frozen->amount_cents > 0 && $m->company_id !== null) {
            $wallet = (string) (Clock::decode($frozen->result)['wallet_code'] ?? config('partner.lifecycle.deposit_wallet'));
            $this->billing->typedWalletOp('unfreeze', (int) $m->company_id, ['wallet_code' => $wallet, 'amount_cents' => (int) $frozen->amount_cents, 'idempotency_key' => $frozen->idempotency_key.':undo', 'operator_id' => $operatorId ?? 0, 'reason' => '退出撤回']);
        }
        DB::table('pt_exit_settlements')->where('membership_id', $membershipId)->whereIn('status', ['PENDING', 'FAILED'])->update(['status' => 'SKIPPED', 'error' => '退出已撤回', 'updated_at' => now()]);
        DB::table('pt_exit_obligations')->where('membership_id', $membershipId)->where('status', 'OPEN')->update(['status' => 'WAIVED', 'note' => '退出已撤回', 'resolved_at' => now(), 'updated_at' => now()]);
        $this->sm->transition($membershipId, 'ACTIVE', 'EXIT_CANCEL', $operatorId ? 'PLATFORM' : 'FLOW', $operatorId, $reason, ['exit_started_at' => null, 'exit_reason_type' => null]);
        $this->grants->sync($membershipId);
        PartnerEvents::emit('membership.exit_cancelled', $this->common($this->get($membershipId)) + ['reason' => $reason], 'membership.exit_cancelled:'.$membershipId.':'.$m->revision);
    }

    /** 登记退出义务（各模块监听 membership.exit_requested 时调；幂等）@return int 义务 id */
    public function registerObligation(int $membershipId, string $kind, string $ref, string $owner, ?string $title = null, ?string $deadlineAt = null): int
    {
        $m = $this->get($membershipId);
        if ($m->status !== 'EXITING') {
            throw PartnerException::stateConflict((string) $m->status, ['EXITING'], '身份不在退出中');
        }
        DB::table('pt_exit_obligations')->insertOrIgnore([
            'membership_id' => $membershipId, 'kind' => mb_substr(strtoupper($kind), 0, 16), 'ref' => mb_substr($ref, 0, 64), 'owner' => mb_substr($owner, 0, 24),
            'title' => $title !== null ? mb_substr($title, 0, 255) : null, 'status' => 'OPEN',
            'deadline_at' => $deadlineAt ?? Clock::now()->addDays((int) config('partner.lifecycle.exit_obligation_days', 30)),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) DB::table('pt_exit_obligations')->where('membership_id', $membershipId)->where('kind', strtoupper($kind))->where('ref', $ref)->value('id');
    }

    /** 回报义务已结清（按 id，或按 membership + kind + ref）；全部结清时自动转 EXITED */
    public function resolveObligation(int $obligationId, ?string $note = null): void
    {
        $o = DB::table('pt_exit_obligations')->where('id', $obligationId)->first();
        if ($o === null) {
            throw PartnerException::notFound('义务不存在');
        }
        if ($o->status === 'OPEN') {
            DB::table('pt_exit_obligations')->where('id', $obligationId)->update(['status' => 'RESOLVED', 'resolved_at' => now(), 'note' => $note !== null ? mb_substr($note, 0, 255) : null, 'updated_at' => now()]);
        }
        $this->tryCompleteExit((int) $o->membership_id);
    }

    public function resolveObligationByRef(int $membershipId, string $kind, string $ref, ?string $note = null): void
    {
        $id = DB::table('pt_exit_obligations')->where('membership_id', $membershipId)->where('kind', strtoupper($kind))->where('ref', $ref)->value('id');
        if ($id !== null) {
            $this->resolveObligation((int) $id, $note);
        }
    }

    /** 义务全部结清 → EXITED，排资金结算 4–6，主体无其他身份时转 INACTIVE @return bool 是否已退出 */
    public function tryCompleteExit(int $membershipId): bool
    {
        $m = $this->get($membershipId);
        if ($m->status !== 'EXITING') {
            return $m->status === 'EXITED';
        }
        // K 包：exit_requested 还没被所有监听器处理完（emit 方事务未提交 / 正在派发 / 有监听器失败待重派）时不判断，
        // 否则先跑的模块（如 D 登记后立即结清）会在 E/F/G 登记义务之前就把身份转成 EXITED。
        // 派发完成后由 CoreServiceProvider 的 afterAll 钩子在同一请求末尾再调一次；partner:outbox 每分钟兜底。
        if (! $this->exitRequestSettled($membershipId)) {
            return false;
        }
        $debt = DB::table('pt_exit_obligations')->where('membership_id', $membershipId)->where('kind', 'DEBT')->where('status', 'OPEN')->first();
        if ($debt !== null) {
            $this->checkDebt($m);
        }
        if (DB::table('pt_exit_obligations')->where('membership_id', $membershipId)->where('status', 'OPEN')->exists()) {
            return false;
        }
        // 前三步（撤加成、收礼包、冻保证金）没做完不转 EXITED，避免资金状态不一致
        if (DB::table('pt_exit_settlements')->where('membership_id', $membershipId)->whereIn('step', ['END_GRANTS', 'CLAWBACK_GIFTS', 'FREEZE_DEPOSIT'])->whereIn('status', ['PENDING', 'FAILED'])->exists()) {
            return false;
        }
        $this->sm->transition($membershipId, 'EXITED', 'EXITED', 'SYSTEM', null, '退出义务已全部结清', ['exited_at' => now()]);
        $m = $this->get($membershipId);
        if (! DB::table('pt_memberships')->where('subject_id', $m->subject_id)->whereNotNull('live_key')->exists()) {
            DB::table('pt_subjects')->where('id', $m->subject_id)->where('status', 'NORMAL')->update(['status' => 'INACTIVE', 'updated_at' => now()]);
        }
        $this->syncDeposit((int) $m->subject_id);
        $this->settlement->planOnExited($m);
        $this->settlement->run($membershipId);
        PartnerEvents::emit('membership.exited', $this->common($m) + ['exited_at' => now()->toIso8601String(), 'reason_type' => $m->exit_reason_type], 'membership.exited:'.$membershipId);
        $this->notifier->notify('membership.exited', $this->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), $this->vars($m) + ['ref' => 'exited:'.$membershipId]);

        return true;
    }

    /**
     * 本身份最近一条 membership.exit_requested 是否已被全部监听器成功处理（pt_events.status = DISPATCHED）。
     * 没有这条事件（旧数据、直接改库进 EXITING）按已处理。重派 10 次仍失败的：不放行（宁可卡住也不丢义务），给平台发待办。
     */
    public function exitRequestSettled(int $membershipId): bool
    {
        $ev = DB::table('pt_events')->where('type', 'membership.exit_requested')
            ->where('event_uid', 'like', 'membership.exit_requested:'.$membershipId.':%')
            ->orderByDesc('id')->first(['id', 'status', 'tries', 'error']);
        if ($ev === null || $ev->status === 'DISPATCHED') {
            return true;
        }
        if ($ev->status === 'FAILED' && (int) $ev->tries >= 10) {
            $this->notifier->todo('EXIT_EVENT_FAILED', 0, null, '退出事件监听器多次失败，身份 '.$membershipId.' 无法完成退出：'.mb_substr((string) $ev->error, 0, 120), 'platform-manage_partner-list?id='.$membershipId, null, 'exit-event-failed:'.$ev->id);
        }

        return false;
    }

    // ================================================================ 平台操作（平台端接口调，调用方负责审计 / 双人）

    public function deactivate(int $membershipId, string $reason, int $operatorId): void
    {
        $this->sm->transition($membershipId, 'DEACTIVATED', 'DEACTIVATE', 'PLATFORM', $operatorId, $reason, ['deactivated_at' => now()]);
        $this->grants->sync($membershipId);
        $m = $this->get($membershipId);
        $this->notifier->notify('membership.deactivated', $this->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), $this->vars($m) + ['reason' => $reason, 'ref' => 'deactivated:'.$membershipId], ['inbox', 'sms']);
    }

    /**
     * B 的「恢复」流程通过时调（也订阅 flow.reactivate_approved 自动转调）：SUSPENDED / DEACTIVATED → ACTIVE。
     * 计期：有停用期间已付、尚未开始的续费段 → 从现在起算一个周期；context.expires_at 指定到期日；
     * 暂停中且原到期日未过 → 沿用原到期日；payment_waived / 续费价为 0 → 从现在起一个周期；
     * 都不满足（停用后没缴费）→ 先恢复为生效，到期日 = 现在 + grace_days，并发 membership.renewal_due 让伙伴尽快续费
     * （context.require_payment=true 时改为抛 PAYMENT_REQUIRED，流程里应先放缴费节点，用 renewalOrder 建单）。
     * $context：instance_no / flow_instance_id、operator_id、expires_at?、payment_waived?、require_payment?、reason?。已 ACTIVE 幂等返回。
     */
    public function reactivate(int $membershipId, array $context): void
    {
        $m = $this->get($membershipId);
        if ($m->status === 'ACTIVE') {
            return;
        }
        if (! in_array($m->status, ['SUSPENDED', 'DEACTIVATED'], true)) {
            throw PartnerException::stateConflict((string) $m->status, ['SUSPENDED', 'DEACTIVATED'], '只有暂停 / 停用的身份能恢复');
        }
        if (in_array('EXPELLED', Clock::decode($m->hold_flags), true)) {
            throw PartnerException::stateConflict('EXPELLED', [], '已被清退，不能恢复');
        }
        $now = Clock::now();
        $pending = DB::table('pt_membership_periods')->where('membership_id', $membershipId)->where('kind', 'RENEW')->whereNull('starts_at')->whereNull('voided_at')->orderBy('id')->first();
        if ((int) $m->period_months === 0 && empty($context['expires_at'])) {
            $exp = null; // V2：永久有效的身份恢复后仍不到期
        } elseif (! empty($context['expires_at'])) {
            $exp = CarbonImmutable::parse((string) $context['expires_at'], Clock::TZ);
        } elseif ($pending !== null || ! empty($context['payment_waived'])) {
            $exp = $now->addMonths((int) $m->period_months);
        } elseif ($m->status === 'SUSPENDED' && $m->expires_at !== null && CarbonImmutable::parse((string) $m->expires_at)->isFuture()) {
            $exp = CarbonImmutable::parse((string) $m->expires_at, Clock::TZ);
        } else {
            $price = (int) $this->plans->price((int) $m->plan_id, (int) $m->period_months)['price_cents'];
            if ($price > 0 && ! empty($context['require_payment'])) {
                throw new PartnerException('PAYMENT_REQUIRED', '恢复前需要先缴续费', 409, ['membership_id' => $membershipId, 'amount_cents' => $price]);
            }
            $renewDue = $price > 0;
            $exp = $renewDue ? $now->addDays((int) config('partner.lifecycle.grace_days', 15)) : $now->addMonths((int) $m->period_months);
        }
        if ($exp !== null && $exp->lessThan($now->addDay())) {
            throw PartnerException::validation(['expires_at' => ['到期日至少要在明天之后']]);
        }
        $flowId = $context['flow_instance_id'] ?? $context['instance_no'] ?? null;
        DB::transaction(function () use ($m, $membershipId, $context, $exp, $now, $pending, $flowId) {
            if ($pending !== null) {
                DB::table('pt_membership_periods')->where('id', $pending->id)->update(['starts_at' => $now, 'ends_at' => $exp, 'updated_at' => now()]);
            }
            $this->sm->transition($membershipId, 'ACTIVE', 'REACTIVATE', isset($context['operator_id']) ? 'PLATFORM' : 'FLOW', $context['operator_id'] ?? null, (string) ($context['reason'] ?? '恢复流程通过'), [
                'expires_at' => $exp, 'grace_ends_at' => null, 'suspend_ends_at' => null, 'deactivated_at' => null,
            ] + ($pending !== null ? ['period_start' => $now] : []) + [
                'current_flow_instance_id' => $flowId !== null ? (string) $flowId : $m->current_flow_instance_id,
            ], array_filter(['flow_instance_id' => $flowId, 'order_no' => $pending->order_no ?? null]));
        });
        $this->grants->sync($membershipId);
        app(DepositMonitor::class)->checkSubject((int) $m->subject_id);
        $m = $this->get($membershipId);
        PartnerEvents::emit('membership.reactivated', $this->common($m) + ['expires_at' => $exp?->toIso8601String(), 'renew_required' => ! empty($renewDue), 'flow_instance_id' => $flowId], 'membership.reactivated:'.$membershipId.':'.$m->revision);
        if (! empty($renewDue) && $exp !== null) {
            // uid 与每日扫描同口径（按到期日），不会重复启动续费流程
            PartnerEvents::emit('membership.renewal_due', $this->common($m) + [
                'expires_at' => $exp->toIso8601String(), 'days_left' => (int) Clock::now()->startOfDay()->diffInDays($exp->startOfDay(), false), 'auto_renew' => (bool) $m->auto_renew,
                'renew_flow_code' => $this->plans->flowCode($this->plans->plan((int) $m->plan_id), 'renew'), 'reason' => 'reactivated_unpaid',
            ], 'membership.renewal_due:'.$membershipId.':'.$exp->format('Ymd'));
        }
        $this->notifier->notify('membership.restored', $this->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), $this->vars($m) + ['expires_at' => $exp?->format('Y-m-d') ?? '长期', 'ref' => 'restored:'.$membershipId], ['inbox', 'sms']);
    }

    /** 恢复（停用 / 暂停 → 生效），到期日由平台给（不早于明天） */
    public function restore(int $membershipId, string $expiresAt, string $reason, int $operatorId): void
    {
        $exp = CarbonImmutable::parse($expiresAt, Clock::TZ);
        if ($exp->lessThan(Clock::now()->addDay())) {
            throw PartnerException::validation(['expires_at' => ['到期日至少要在明天之后']]);
        }
        $this->sm->transition($membershipId, 'ACTIVE', 'RESTORE', 'PLATFORM', $operatorId, $reason, ['expires_at' => $exp, 'grace_ends_at' => null, 'suspend_ends_at' => null, 'deactivated_at' => null]);
        $this->grants->sync($membershipId);
        $m = $this->get($membershipId);
        $this->notifier->notify('membership.restored', $this->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), $this->vars($m) + ['expires_at' => $exp->format('Y-m-d'), 'ref' => 'restored:'.$membershipId], ['inbox', 'sms']);
    }

    /** 延期 N 天（生效 / 宽限中；宽限中延期后回到生效） */
    public function extend(int $membershipId, int $days, string $reason, int $operatorId): void
    {
        if ($days < 1 || $days > 3660) {
            throw PartnerException::validation(['days' => ['延期天数 1–3660']]);
        }
        $m = $this->get($membershipId);
        if (! in_array($m->status, ['ACTIVE', 'GRACE'], true)) {
            throw PartnerException::stateConflict((string) $m->status, ['ACTIVE', 'GRACE']);
        }
        $exp = CarbonImmutable::parse((string) $m->expires_at)->addDays($days);
        if ($m->status === 'GRACE') {
            if ($exp->isPast()) {
                throw PartnerException::validation(['days' => ['延期后仍已过期，请多延几天或让伙伴续费']]);
            }
            $this->sm->transition($membershipId, 'ACTIVE', 'EXTEND', 'PLATFORM', $operatorId, $reason, ['expires_at' => $exp, 'grace_ends_at' => null]);
        } else {
            DB::table('pt_memberships')->where('id', $membershipId)->update(['expires_at' => $exp, 'revision' => $m->revision + 1, 'updated_at' => now()]);
            $this->sm->record($membershipId, 'EXTEND', null, null, null, null, 'PLATFORM', $operatorId, $reason, ['days' => $days]);
        }
        $this->grants->sync($membershipId);
    }

    // ================================================================ 支付履约（PartnerOrders 回调）

    /** PT_MEMBERSHIP：NEW = 记入驻缴费（计期等生效时开始）；RENEW = 续期 */
    public function onMembershipPaid(object $order, array $cb): void
    {
        $mid = (int) $order->ref_id;
        // 锁住再读：否则刚读完「申请中」撤回就生效，这边不退、撤回那边以为还没付，钱就没人退
        $m = DB::table('pt_memberships')->where('id', $mid)->lockForUpdate()->first();
        if ($m === null) {
            $this->orders->manual('order-check:'.$order->request_no, '企业已付款，但对应的身份不存在，请人工退款：'.$order->order_no);

            return;
        }
        $lines = Clock::decode($order->lines);
        $fee = 0;
        $planId = (int) $m->plan_id;
        foreach ($lines as $l) {
            if (($l['kind'] ?? '') === 'PARTNER_FEE') {
                $fee += (int) ($l['amount_cents'] ?? 0);
                $planId = (int) ($l['plan_id'] ?? $planId);
            }
        }
        if ($order->sub_type === 'NEW' && ! in_array($m->status, ['REJECTED', 'WITHDRAWN'], true) && $this->alreadyFulfilled($order, $mid)) {
            $this->sm->record($mid, 'PAID', null, null, null, null, 'SYSTEM', null, '入驻费重复支付，自动退回', ['order_no' => $order->order_no, 'amount_cents' => (int) $order->amount_cents]);
            $this->refundPaidOrder($m, (string) $order->order_no, '入驻费已缴过，退回重复付款');

            return;
        }
        if ($order->sub_type === 'NEW') {
            DB::table('pt_membership_periods')->insertOrIgnore(['membership_id' => $mid, 'order_no' => $order->order_no, 'kind' => 'NEW', 'plan_id' => $planId, 'months' => $m->period_months, 'paid_cents' => $fee, 'paid_at' => $cb['paid_at'] ?? now(), 'created_at' => now(), 'updated_at' => now()]);
            $this->sm->record($mid, 'PAID', null, null, null, null, 'SYSTEM', null, '入驻缴费已支付', ['order_no' => $order->order_no, 'amount_cents' => (int) $order->amount_cents]);
            $this->notifier->resolveTodo('pay:'.$mid);
            if (in_array($m->status, ['REJECTED', 'WITHDRAWN'], true)) {
                // 付款晚于驳回 / 撤回：全额退回（X1，R2 P1-6：含保证金 / 预存款行）
                $this->refundPaidOrder($m, (string) $order->order_no, '申请已结束，退回入驻缴费');
            }

            return;
        }
        if ($order->sub_type === 'RENEW') {
            $this->applyRenewal($mid, (string) $order->order_no, $planId, $fee, $cb['paid_at'] ?? null);
        }
    }

    /** PT_PLAN_CHANGE：升级补差价已付 */
    public function onPlanChangePaid(object $order, array $cb): void
    {
        $c = DB::table('pt_plan_changes')->where('id', (int) $order->ref_id)->first();
        if ($c === null) {
            $this->orders->manual('order-check:'.$order->request_no, '企业已付款，但对应的升级单不存在，请人工退款：'.$order->order_no);

            return;
        }
        // 锁住再读一遍（先身份后变更单，和换档的顺序一致）：否则和撤销升级撞在一起时，两边都不退
        DB::table('pt_memberships')->where('id', (int) $c->membership_id)->lockForUpdate()->first();
        $c = DB::table('pt_plan_changes')->where('id', $c->id)->lockForUpdate()->first();
        if ($c->status !== 'CANCELLED' && $this->alreadyFulfilled($order, (int) $c->membership_id)) {
            $this->refundPaidOrder($this->get((int) $c->membership_id), (string) $order->order_no, '升级差价已付过，退回重复付款');

            return;
        }
        $this->onChangePaid($c, (string) $order->order_no);
    }

    /**
     * 同一笔业务（同一身份的入驻费 / 同一张升级单）是不是已经由另一张单付过、或已免缴开通：旧单关掉后又迟到建成、新旧两张都被付了时，
     * 只开通一次，后到的退回。先锁身份行，两张单同时到账也只有一张能开通。
     */
    private function alreadyFulfilled(object $order, int $membershipId): bool
    {
        DB::table('pt_memberships')->where('id', $membershipId)->lockForUpdate()->first();
        $others = DB::table('pt_billing_orders')->where('ref_type', $order->ref_type)->where('ref_id', $order->ref_id)->where('sub_type', $order->sub_type)
            ->where('id', '!=', $order->id)->whereNotNull('order_no')->pluck('order_no')->all();

        // 已退款的计期段会作废（voided_at），不算
        return DB::table('pt_membership_periods')->where('membership_id', $membershipId)->whereNull('voided_at')
            ->where(fn ($q) => $q->whereIn('order_no', $others)->when($order->sub_type === 'NEW', fn ($w) => $w->orWhere('order_no', 'like', 'FREE-'.$membershipId.'-%')))
            ->lockForUpdate()->first() !== null;
    }

    /** PT_WALLET_TOPUP：钱包充值到账后立即复查保证金（P1 §4.4「充值入账时也会立即检查一次」） */
    public function onTopupPaid(object $order, array $cb): void
    {
        $subject = DB::table('pt_subjects')->where('company_id', $order->company_id)->first();
        if ($subject !== null) {
            app(DepositMonitor::class)->checkSubject((int) $subject->id);
        }
    }

    /** 续期（幂等：同一订单号只续一次）。暂停期内续费从付款时起算（P1 §5） */
    public function applyRenewal(int $membershipId, string $orderNo, int $planId, int $paidCents, ?string $paidAt): void
    {
        if (DB::table('pt_membership_periods')->where('order_no', $orderNo)->exists()) {
            return;
        }
        $m = $this->get($membershipId);
        if ($m->status === 'DEACTIVATED') {
            // 停用中付的续费（恢复流程的缴费节点）：先记一段「未开始」的计期，reactivate() 时从恢复那一刻起算；没恢复就退出的，退出时退款
            DB::table('pt_membership_periods')->insertOrIgnore(['membership_id' => $membershipId, 'order_no' => $orderNo, 'kind' => 'RENEW', 'plan_id' => $planId, 'months' => $m->period_months, 'starts_at' => null, 'ends_at' => null, 'paid_cents' => $paidCents, 'paid_at' => $paidAt ?? now(), 'created_at' => now(), 'updated_at' => now()]);
            $this->sm->record($membershipId, 'REACTIVATE_PAID', null, null, null, null, 'SYSTEM', null, '停用期间已缴续费，等待恢复', ['order_no' => $orderNo]);

            return;
        }
        if (! in_array($m->status, ['ACTIVE', 'GRACE', 'SUSPENDED'], true)) {
            // 已退出：钱退回现金余额，不续期
            $this->refundQuietly($m, $orderNo, $paidCents, 'ptrefund:'.$orderNo, '身份已不能续费，退回续费款');

            return;
        }
        $target = $this->plans->plan($planId);
        $latest = $this->plans->latest((string) $target->code, (int) $m->role_type_id) ?? $target;
        $base = $m->status === 'SUSPENDED' ? Clock::now() : CarbonImmutable::parse((string) $m->expires_at, Clock::TZ);
        $newExpiry = $base->addMonths((int) $m->period_months);
        $rt = $this->plans->roleTypeById((int) $m->role_type_id);
        $firstRenew = ! DB::table('pt_membership_periods')->where('membership_id', $membershipId)->where('kind', 'RENEW')->exists();
        DB::transaction(function () use ($m, $membershipId, $orderNo, $latest, $paidCents, $paidAt, $base, $newExpiry, $rt) {
            DB::table('pt_membership_periods')->insert(['membership_id' => $membershipId, 'order_no' => $orderNo, 'kind' => 'RENEW', 'plan_id' => $latest->id, 'months' => $m->period_months, 'starts_at' => $base, 'ends_at' => $newExpiry, 'paid_cents' => $paidCents, 'paid_at' => $paidAt ?? now(), 'created_at' => now(), 'updated_at' => now()]);
            // 续费时切到最新版本的套餐与角色能力集（P1 §3.1、§6.5）
            $updates = ['expires_at' => $newExpiry, 'grace_ends_at' => null, 'suspend_ends_at' => null, 'plan_id' => $latest->id, 'plan_code' => $latest->code, 'role_type_version' => max((int) $m->role_type_version, (int) ($rt->published_version ?? 1))];
            // X1（R2 P0-2）：新段已开始（宽限 / 暂停中续费）时 period_start 跟着换到新段起点；提前续费的段还没开始，等它开始后由 LifecycleRunner 滚动
            if (! $base->isAfter(Clock::now())) {
                $updates['period_start'] = $base;
            }
            if ($m->status !== 'ACTIVE') {
                $this->sm->transition($membershipId, 'ACTIVE', 'RENEW', 'SYSTEM', null, '续费', $updates, ['order_no' => $orderNo]);
            } else {
                DB::table('pt_memberships')->where('id', $membershipId)->update($updates + ['revision' => $m->revision + 1, 'updated_at' => now()]);
                $this->sm->record($membershipId, 'RENEW', null, null, (string) $m->plan_code, (string) $latest->code, 'SYSTEM', null, '续费', ['order_no' => $orderNo, 'expires_at' => $newExpiry->toIso8601String()]);
            }
            DB::table('pt_plan_changes')->where('membership_id', $membershipId)->whereNotNull('open_key')->where('status', 'SCHEDULED')
                ->update(['status' => 'APPLIED', 'open_key' => null, 'effective_at' => now(), 'updated_at' => now()]);
        });
        $m = $this->get($membershipId);
        $this->grants->sync($membershipId);
        if ($firstRenew) {
            $this->gifts->onFirstRenew($m);
        }
        $expDay = CarbonImmutable::parse((string) $m->expires_at)->format('Y-m-d');
        PartnerEvents::emit('membership.renewed', $this->common($m) + ['order_no' => $orderNo, 'expires_at' => $expDay, 'paid_cents' => $paidCents], 'membership.renewed:'.$orderNo);
        PartnerEvents::emit('partner.fee.paid', $this->p4($m, 'partner.fee.paid') + ['period' => $expDay, 'paid_at' => now()->toIso8601String(), 'due_at' => $base->toIso8601String()], 'partner.fee.paid:'.$orderNo);
        DB::table('pt_todos')->where('ref_key', 'like', 'renew:'.$membershipId.':%')->where('status', 'OPEN')->update(['status' => 'DONE', 'resolved_at' => now(), 'updated_at' => now()]);
        $this->notifier->notify('membership.renewed', $this->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN', 'FINANCE']), $this->vars($m) + ['expires_at' => $expDay, 'ref' => 'renewed:'.$orderNo]);
    }

    // ================================================================ 内部

    public function get(int $membershipId): object
    {
        $m = DB::table('pt_memberships')->where('id', $membershipId)->first();
        if ($m === null) {
            throw PartnerException::notFound('身份不存在');
        }

        return $m;
    }

    private function lock(int $membershipId): object
    {
        $m = DB::table('pt_memberships')->where('id', $membershipId)->lockForUpdate()->first();
        if ($m === null) {
            throw PartnerException::notFound('身份不存在');
        }

        return $m;
    }

    private function endApplication(int $membershipId, string $to, string $reason, string $operatorType, ?int $operatorId): void
    {
        $m = $this->get($membershipId);
        if ($m->status === $to) {
            return;
        }
        $this->sm->transition($membershipId, $to, $to === 'REJECTED' ? 'REJECT' : 'WITHDRAW', $operatorType, $operatorId, $reason);
        foreach (DB::table('pt_billing_orders')->where('ref_type', PartnerOrders::REF_MEMBERSHIP)->where('ref_id', (string) $membershipId)->where('sub_type', 'NEW')->get() as $o) {
            if ($o->status === 'PENDING') {
                // 没有单号的（建单应答丢了）先查清再关；这会儿问不清的进补偿队列
                $this->orders->closeOrRetry((string) $o->request_no, '申请已结束');
            } elseif ($o->status === 'PAID') {
                // X1（R2 P1-6）：年费退到企业余额，保证金 / 预存款行也退回（不再留在钱包里没人管）
                $this->refundPaidOrder($this->get($membershipId), (string) $o->order_no, $to === 'REJECTED' ? '入驻申请被驳回，全额退回' : '入驻申请已撤回，全额退回');
            }
        }
        DB::table('pt_membership_periods')->where('membership_id', $membershipId)->whereNull('starts_at')->update(['voided_at' => now(), 'updated_at' => now()]);
        $this->notifier->resolveTodo('pay:'.$membershipId);
        $m = $this->get($membershipId);
        PartnerEvents::emit($to === 'REJECTED' ? 'membership.rejected' : 'membership.withdrawn', $this->common($m) + ['reason' => $reason], 'membership.'.strtolower($to).':'.$membershipId);
    }

    /** 应缴额重算并推给 billing（失败不阻断：每日 deposits 任务和退保证金前还会再推） */
    private function syncDeposit(int $subjectId): void
    {
        try {
            app(DepositMonitor::class)->checkSubject($subjectId);
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::info('partner.deposit_sync_failed', ['subject_id' => $subjectId, 'error' => $e->getMessage()]);
        }
    }

    /** 退款失败不阻断业务：进补偿队列，由 partner:outbox 重试 */
    private function refundQuietly(object $m, string $orderNo, int $amount, string $key, string $reason): void
    {
        if ($m->company_id === null || $amount <= 0) {
            return;
        }
        try {
            $this->billing->refundOrder((int) $m->company_id, $orderNo, $amount, $key, $reason);
        } catch (Throwable $e) {
            app(Outbox::class)->enqueue('ORDER_REFUND', $key, ['company_id' => (int) $m->company_id, 'order_no' => $orderNo, 'amount_cents' => $amount, 'key' => $key, 'reason' => $reason]);
        }
    }

    /** 已付升级款：需要更高保证金且不足 → PENDING_DEPOSIT（最多等 7 天）；否则立即生效（B 流程中的等流程结束） */
    private function onChangePaid(object $c, ?string $orderNo): void
    {
        if ($c->open_key === null) {
            // X1（R2 P1-8）：变更单已撤销（用户撤销 / 超时 / 退出）后才到账：钱收了不升级，全额退回
            if ($c->status === 'CANCELLED' && $orderNo !== null) {
                $this->refundChangeOrder($this->get((int) $c->membership_id), $orderNo, '升级已撤销，退回晚到的升级款');
            }

            return;
        }
        if ($c->status === 'FLOW') {
            // 走流程的升级：只记已付，B 的流程结束时调 applyPlanChange(NOW)
            DB::table('pt_plan_changes')->where('id', $c->id)->update(['order_no' => $orderNo ?? $c->order_no, 'updated_at' => now()]);
            $this->recordUpgradePeriod($c, $orderNo);

            return;
        }
        $this->recordUpgradePeriod($c, $orderNo);
        $m = $this->get((int) $c->membership_id);
        if (! app(DepositMonitor::class)->sufficientFor($m, (int) $c->to_plan_id)) {
            DB::table('pt_plan_changes')->where('id', $c->id)->update(['status' => 'PENDING_DEPOSIT', 'deadline_at' => Clock::now()->addDays((int) config('partner.lifecycle.upgrade_deposit_days', 7)), 'updated_at' => now()]);
            $this->notifier->notify('membership.deposit_required', $this->to($m, ['SUPER_ADMIN', 'FINANCE']), $this->vars($m) + ['ref' => 'upgrade-deposit:'.$c->id], ['inbox', 'sms']);

            return;
        }
        $this->switchPlan($m, $this->plans->plan((int) $c->to_plan_id), 'UPGRADE');
    }

    private function recordUpgradePeriod(object $c, ?string $orderNo): void
    {
        if ($orderNo === null) {
            return;
        }
        $m = $this->get((int) $c->membership_id);
        DB::table('pt_membership_periods')->insertOrIgnore(['membership_id' => $m->id, 'order_no' => $orderNo, 'kind' => 'UPGRADE', 'plan_id' => $c->to_plan_id, 'months' => 0, 'starts_at' => now(), 'ends_at' => $m->expires_at, 'paid_cents' => (int) $c->amount_cents, 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** 立即换档：换权益、推加成、补发礼包差额、关闭未完成的变更单、发事件（名录资格变化由 D 订阅 membership.plan_changed） */
    public function switchPlan(object $m, object $to, string $action): void
    {
        $toLatest = $this->plans->latest((string) $to->code, (int) $m->role_type_id) ?? $to;
        $from = $this->plans->plan((int) $m->plan_id);
        DB::transaction(function () use ($m, $toLatest, $from, $action) {
            DB::table('pt_memberships')->where('id', $m->id)->update(['plan_id' => $toLatest->id, 'plan_code' => $toLatest->code, 'revision' => $m->revision + 1, 'updated_at' => now()]);
            DB::table('pt_plan_changes')->where('membership_id', $m->id)->whereNotNull('open_key')->whereIn('status', ['FLOW', 'PENDING_PAY', 'PENDING_DEPOSIT', 'SCHEDULED'])
                ->where('to_plan_code', $toLatest->code)->update(['status' => 'APPLIED', 'open_key' => null, 'effective_at' => now(), 'updated_at' => now()]);
            $this->sm->record((int) $m->id, $action, null, null, (string) $from->code, (string) $toLatest->code, 'SYSTEM', null, null);
        });
        // 换到别的档（平台指派 / B 用别的档调 applyPlanChange）：剩下的未完成变更单一律关掉，已付的退款，避免挂着 open_key 挡住后续变更
        foreach (DB::table('pt_plan_changes')->where('membership_id', $m->id)->whereNotNull('open_key')->get() as $left) {
            DB::table('pt_plan_changes')->where('id', $left->id)->update(['status' => 'CANCELLED', 'open_key' => null, 'updated_at' => now()]);
            $this->settleCancelledChange($left, '套餐已变更为 '.$toLatest->code.'，原变更单作废并退款');
        }
        $m = $this->get((int) $m->id);
        $this->grants->sync((int) $m->id);
        if ((int) $toLatest->tier_rank > (int) $from->tier_rank) {
            $this->gifts->onUpgrade($m, $toLatest);
        }
        // Y：换档后应缴保证金变了：立即重算缺口并推给 billing（之前要等每日 deposits 任务，升档补足后「保证金不足」标记还挂着）
        $this->syncDeposit((int) $m->subject_id);
        PartnerEvents::emit('membership.plan_changed', $this->common($m) + ['from_plan_code' => (string) $from->code, 'to_plan_code' => (string) $toLatest->code, 'tier_rank' => (int) $toLatest->tier_rank, 'action' => $action], 'membership.plan_changed:'.$m->id.':'.$m->revision);
        PartnerEvents::emit('partner.plan.changed', $this->p4($m, 'partner.plan.changed') + ['plan_code' => (string) $toLatest->code, 'tier' => (int) $toLatest->tier_rank], 'partner.plan.changed:'.$m->id.':'.$m->revision);
        if (str_starts_with($action, 'TIER_')) {
            return; // V2：等级引擎换档，通知由 TierEngine 按等级发（tier.*），这里不再发「套餐已变更」
        }
        $this->notifier->notify('membership.plan_changed', $this->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), $this->vars($m) + ['from_plan' => (string) $from->name, 'ref' => 'plan:'.$m->id.':'.$m->revision]);
    }

    private function renewTarget(object $m, ?string $toPlanCode): object
    {
        if ($toPlanCode !== null && $toPlanCode !== '' && $toPlanCode !== $m->plan_code) {
            if ($m->status === 'ACTIVE') {
                throw PartnerException::validation(['to_plan_code' => ['生效期内换档请用升级 / 降级；换档续费只在宽限、暂停期内']]);
            }
            $t = $this->plans->latest($toPlanCode, (int) $m->role_type_id);
            if ($t === null || $t->status !== 'PUBLISHED') {
                throw PartnerException::validation(['to_plan_code' => ['目标套餐不可用']]);
            }

            return $t;
        }
        $scheduled = DB::table('pt_plan_changes')->where('membership_id', $m->id)->whereNotNull('open_key')->where('status', 'SCHEDULED')->first();
        if ($scheduled !== null) {
            return $this->plans->latest((string) $scheduled->to_plan_code, (int) $m->role_type_id) ?? $this->plans->plan((int) $scheduled->to_plan_id);
        }
        $latest = $this->plans->latest((string) $m->plan_code, (int) $m->role_type_id) ?? $this->plans->plan((int) $m->plan_id);
        if ($latest->status === 'OFFLINE' && $latest->successor_plan_code) {
            return $this->plans->latest((string) $latest->successor_plan_code, (int) $m->role_type_id) ?? $latest;
        }

        return $latest;
    }

    /** @return array{0: object, 1: object} */
    private function upgradeCheck(object $m, string $toPlanCode): array
    {
        if ($m->status !== 'ACTIVE') {
            throw PartnerException::stateConflict((string) $m->status, ['ACTIVE'], '只有生效中的身份能升级；宽限 / 暂停期内请用换档续费');
        }
        $from = $this->plans->plan((int) $m->plan_id);
        $to = $this->plans->latest($toPlanCode, (int) $m->role_type_id);
        if ($to === null || $to->status !== 'PUBLISHED' || (int) $to->tier_rank <= (int) $from->tier_rank) {
            throw PartnerException::validation(['to_plan_code' => ['只能升到同一角色下更高、且已发布的档位']]);
        }

        return [$from, $to];
    }

    /**
     * 补差价（P1 §5，不为负）。X1（R2 P0-2）：不再用 period_start → expires_at（续费后会把周期拉长成 2 年、3 年，少收），
     * 改按计期段（pt_membership_periods 未作废的 NEW / RENEW 段）逐段算：
     *   每段差价 = (新档价 − 该段折算后的已付) × 该段剩余天数 / 该段天数；还没开始的段（提前续费的下一期）剩余天数 = 全段。
     *   该段已付 = 段实付 + 落在该段里的升级补差（按升级段的日均额折回全段，避免二次升级重复收）。
     * 没有覆盖「现在」的段（例如平台延期到计期之外）时不允许升级，先续费。
     */
    private function prorata(object $m, object $from, object $to): array
    {
        $now = Clock::now();
        $segs = DB::table('pt_membership_periods')->where('membership_id', $m->id)->whereNull('voided_at')->whereIn('kind', ['NEW', 'RENEW'])
            ->whereNotNull('starts_at')->whereNotNull('ends_at')->where('ends_at', '>', $now)->orderBy('starts_at')->get();
        $current = $segs->first(fn ($p) => ! CarbonImmutable::parse((string) $p->starts_at, Clock::TZ)->isAfter($now));
        if ($current === null) {
            throw new PartnerException('NO_CURRENT_PERIOD', '当前没有正在计期的已付周期（可能是平台延期后），请先续费再升级', 409, ['membership_id' => (int) $m->id]);
        }
        $newPrice = (int) $this->plans->price((int) $to->id, (int) $m->period_months)['price_cents'];
        $ups = DB::table('pt_membership_periods')->where('membership_id', $m->id)->whereNull('voided_at')->where('kind', 'UPGRADE')
            ->whereNotNull('starts_at')->whereNotNull('ends_at')->get();
        $amount = 0;
        $leftTotal = 0;
        $periodDays = 1;
        foreach ($segs as $seg) {
            $start = CarbonImmutable::parse((string) $seg->starts_at, Clock::TZ);
            $end = CarbonImmutable::parse((string) $seg->ends_at, Clock::TZ);
            $days = max(1, (int) $start->diffInDays($end));
            $left = $start->isAfter($now) ? $days : max(0, min($days, (int) $now->diffInDays($end, false)));
            $basis = (int) $seg->paid_cents;
            foreach ($ups as $u) {
                $u0 = CarbonImmutable::parse((string) $u->starts_at, Clock::TZ);
                $u1 = CarbonImmutable::parse((string) $u->ends_at, Clock::TZ);
                if ($u0->lessThan($end) && $u1->greaterThan($start)) {
                    $basis += (int) floor((int) $u->paid_cents * $days / max(1, (int) $u0->diffInDays($u1)));
                }
            }
            $amount += (int) ceil(max(0, $newPrice - $basis) * $left / $days);
            $leftTotal += $left;
            if ($seg->id === $current->id) {
                $periodDays = $days;
            }
        }

        return ['amount_cents' => max(0, $amount), 'remaining_days' => $leftTotal, 'period_days' => $periodDays];
    }

    private function firstFee(object $m, array $price): int
    {
        $first = $m->activated_at === null && $price['first_price_cents'] !== null;

        return $first ? (int) $price['first_price_cents'] : (int) $price['price_cents'];
    }

    /** @return list<array<string, mixed>> */
    private function newLines(object $m, object $plan): array
    {
        $price = $this->plans->price((int) $plan->id, (int) $m->period_months);
        $lines = [];
        $fee = $this->firstFee($m, $price);
        if ($fee > 0) {
            $lines[] = ['kind' => 'PARTNER_FEE', 'amount_cents' => $fee, 'plan_id' => (int) $plan->id, 'months' => (int) $m->period_months];
        }
        if ($m->company_id !== null && ((int) $plan->deposit_required_cents > 0 || (int) $plan->prepay_required_cents > 0)) {
            $wallets = [];
            try {
                $wallets = $this->billing->typedWallets((int) $m->company_id);
            } catch (PartnerException $e) {
                if ($e->status >= 500 && $e->errorCode !== 'UPSTREAM_NOT_SUPPORTED') {
                    throw $e;
                }
            }
            $depWallet = (string) ($plan->deposit_wallet_code ?: 'DEPOSIT');
            $needDeposit = app(DepositMonitor::class)->requiredCents((int) $m->subject_id, (int) $m->id) + (int) $plan->deposit_required_cents;
            $depositGap = max(0, $needDeposit - (int) ($wallets[$depWallet]['available_cents'] ?? 0));
            if ($depositGap > 0) {
                $lines[] = ['kind' => 'DEPOSIT', 'amount_cents' => $depositGap, 'target_wallet_type' => $depWallet];
            }
            $prepWallet = (string) config('partner.lifecycle.prepaid_wallet');
            $prepayGap = max(0, (int) $plan->prepay_required_cents - (int) ($wallets[$prepWallet]['available_cents'] ?? 0));
            if ($prepayGap > 0) {
                $lines[] = ['kind' => 'PREPAID', 'amount_cents' => $prepayGap, 'target_wallet_type' => $prepWallet];
            }
        }

        return $lines;
    }

    private function checkRelations(int $subjectId, int $roleTypeId): void
    {
        $live = DB::table('pt_memberships')->where('subject_id', $subjectId)->whereNotNull('live_key')->get(['role_type_id', 'status', 'role_type_code']);
        $rels = DB::table('pt_role_type_relations')->where(fn ($q) => $q->where('role_type_id', $roleTypeId)->orWhere('other_role_type_id', $roleTypeId))->get();
        foreach ($rels as $r) {
            $other = (int) $r->role_type_id === $roleTypeId ? (int) $r->other_role_type_id : (int) $r->role_type_id;
            if ($r->relation === 'EXCLUSIVE' && $live->contains(fn ($m) => (int) $m->role_type_id === $other)) {
                throw new PartnerException('ROLE_CONFLICT', '和已有的身份互斥，不能同时持有', 409, ['role_type_id' => $other]);
            }
            if ($r->relation === 'REQUIRES' && (int) $r->role_type_id === $roleTypeId
                && ! $live->contains(fn ($m) => (int) $m->role_type_id === $other && in_array($m->status, Rules::ENTITLED, true))) {
                throw new PartnerException('ROLE_CONFLICT', '需要先持有依赖的角色', 409, ['requires_role_type_id' => $other]);
            }
        }
    }

    /** 欠款义务（billing 未结款，H10）。查不到时不阻塞退出，只记日志 */
    private function checkDebt(object $m): void
    {
        if ($m->company_id === null) {
            return;
        }
        try {
            $r = $this->billing->receivables((int) $m->company_id);
        } catch (Throwable) {
            return;
        }
        $owed = (int) ($r['arrears_cents'] ?? $r['total_cents'] ?? $r['amount_cents'] ?? 0);
        if ($owed > 0) {
            $this->registerObligation((int) $m->id, 'DEBT', 'billing-receivables', 'billing', '企业有未结清的款项（'.number_format($owed / 100, 2).' 元）');
        } else {
            DB::table('pt_exit_obligations')->where('membership_id', $m->id)->where('kind', 'DEBT')->where('status', 'OPEN')
                ->update(['status' => 'RESOLVED', 'resolved_at' => now(), 'note' => '已结清', 'updated_at' => now()]);
        }
    }

    private function requireCompany(object $m): void
    {
        if ($m->company_id === null) {
            throw new PartnerException('SUBJECT_NO_COMPANY', '自然人主体没有企业钱包，不能购买收费套餐', 409);
        }
    }

    private function roleName(object $m): string
    {
        return (string) (DB::table('pt_role_types')->where('id', $m->role_type_id)->value('name') ?? $m->role_type_code);
    }

    /** @return array<string, mixed> */
    public function common(object $m): array
    {
        return ['membership_id' => (int) $m->id, 'subject_id' => (int) $m->subject_id, 'company_id' => $m->company_id !== null ? (int) $m->company_id : null, 'role_type_code' => (string) $m->role_type_code, 'plan_code' => (string) $m->plan_code, 'status' => (string) $m->status];
    }

    /** P4 §9 公共字段 */
    private function p4(object $m, string $name): array
    {
        return ['event_name' => $name, 'partner_id' => (int) $m->subject_id, 'role_code' => (string) $m->role_type_code, 'client_company_id' => null, 'ref_type' => 'membership', 'ref_id' => (string) $m->id, 'occurred_at' => now()->toIso8601String(), 'membership_id' => (int) $m->id, 'company_id' => $m->company_id !== null ? (int) $m->company_id : null];
    }

    /** 通知收件人：企业主体按团队角色；自然人发给本人 @return list<array<string, mixed>> */
    public function to(object $m, array $roles): array
    {
        if ($m->company_id === null) {
            $uid = (int) DB::table('pt_subjects')->where('id', $m->subject_id)->value('user_id');

            return $uid > 0 ? [['company_id' => 0, 'user_id' => $uid]] : [];
        }

        return array_map(fn ($r) => ['company_id' => (int) $m->company_id, 'role' => $r], $roles);
    }

    /** @return array<string, mixed> */
    public function vars(object $m): array
    {
        $plan = DB::table('pt_plans')->where('id', $m->plan_id)->first();

        return ['membership_id' => (int) $m->id, 'role_name' => $this->roleName($m), 'plan_name' => (string) ($plan->name ?? $m->plan_code), 'link' => 'partner-center_memberships?id='.$m->id];
    }

    private function flagName(string $flag): string
    {
        return [
            'PLATFORM_FROZEN' => '平台冻结', 'DEPOSIT_SHORTFALL' => '保证金不足', 'QUALIFICATION_EXPIRED' => '资质过期',
            'PENALTY_APPEALING' => '处罚申诉中', 'ARREARS' => '欠费', 'OUTREACH_BLOCKED' => '限制主动联系', 'EXPELLED' => '已清退',
        ][$flag] ?? $flag;
    }
}
