<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * partner:lifecycle（每天 00:20，billing:lifecycle 之后；可重复执行，全部幂等）。P1 §5、§6。
 *  1. 到期的排期换档（降级）生效
 *  2. 生效 → 宽限（到期未续）→ 暂停（宽限 15 天满）→ 停用（暂停 90 天满）→ 退出中（停用 30 天满）
 *  3. 到期提醒 30 / 15 / 7 / 1 天（站内信 + 7、1 天短信 + 待办）；到期前 30 天发 membership.renewal_due（B 订阅后启动续费流程）
 *  4. 自动续费：到期前 7 天起每天一次（宽限期内继续），扣款顺序 预存款 → 现金，不用赠送金
 *  5. 等保证金的升级单超时 → 取消并退款；保证金不足标记复查；礼包到期发放；退出中的身份检查义务
 */
class LifecycleRunner
{
    public function __construct(
        private readonly PartnerLifecycle $lifecycle,
        private readonly MembershipStateMachine $sm,
        private readonly PlanCatalog $plans,
        private readonly GrantsSync $grants,
        private readonly GiftService $gifts,
        private readonly DepositMonitor $deposits,
        private readonly ExitSettlement $settlement,
        private readonly Notifier $notifier,
        private readonly PartnerOrders $orders,
        private readonly BillingClient $billing,
    ) {}

    /** @return array<string, int> */
    public function run(): array
    {
        $s = [];
        foreach (['scheduledChanges', 'remindAndRenewalDue', 'autoRenew', 'expire', 'graceToSuspend', 'suspendToDeactivate', 'deactivateToExit', 'exiting', 'pendingDeposit', 'deposits', 'gifts', 'rollPeriodStart', 'sweepPrepaid'] as $step) {
            try {
                $s[$step] = $this->{$step}();
            } catch (Throwable $e) {
                // 一步出错不影响其他步骤，下次（明天或手工重跑）再来
                Log::error('partner.lifecycle_step_failed', ['step' => $step, 'error' => $e->getMessage()]);
                $s[$step] = -1;
            }
        }
        $s['settlement'] = $this->settlement->run()['done'];

        return $s;
    }

    private function scheduledChanges(): int
    {
        $n = 0;
        foreach (DB::table('pt_plan_changes')->where('status', 'SCHEDULED')->whereNotNull('open_key')->where('effective_at', '<=', now())->get() as $c) {
            $m = $this->lifecycle->get((int) $c->membership_id);
            if (in_array($m->status, ['ACTIVE', 'GRACE'], true)) {
                $this->lifecycle->switchPlan($m, $this->plans->plan((int) $c->to_plan_id), $c->type === 'DOWNGRADE' ? 'DOWNGRADE' : 'PLAN_SWITCH');
                $n++;
            }
        }

        return $n;
    }

    private function expire(): int
    {
        $n = 0;
        foreach (DB::table('pt_memberships')->where('status', 'ACTIVE')->whereNotNull('expires_at')->where('expires_at', '<=', now())->get() as $m) {
            $plan = $this->plans->plan((int) $m->plan_id);
            $graceEnds = CarbonImmutable::parse((string) $m->expires_at, Clock::TZ)->addDays((int) $plan->grace_days);
            $this->sm->transition((int) $m->id, 'GRACE', 'EXPIRE', 'SYSTEM', null, '到期未续费', ['grace_ends_at' => $graceEnds]);
            $this->grants->sync((int) $m->id);
            $m = $this->lifecycle->get((int) $m->id);
            PartnerEvents::emit('membership.fee_overdue', $this->lifecycle->common($m) + ['grace_ends_at' => $graceEnds->toIso8601String()], 'membership.fee_overdue:'.$m->id.':'.CarbonImmutable::parse((string) $m->expires_at)->format('Ymd'));
            PartnerEvents::emit('partner.fee.overdue', ['event_name' => 'partner.fee.overdue', 'partner_id' => (int) $m->subject_id, 'role_code' => (string) $m->role_type_code, 'ref_type' => 'membership', 'ref_id' => (string) $m->id, 'occurred_at' => now()->toIso8601String(), 'due_at' => CarbonImmutable::parse((string) $m->expires_at)->toIso8601String(), 'overdue_days' => 0], 'partner.fee.overdue:'.$m->id.':'.CarbonImmutable::parse((string) $m->expires_at)->format('Ymd'));
            $this->notifier->notify('membership.grace', $this->lifecycle->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN', 'FINANCE']), $this->lifecycle->vars($m) + ['grace_ends_at' => $graceEnds->format('Y-m-d'), 'ref' => 'grace:'.$m->id], ['inbox', 'sms']);
            $n++;
        }

        return $n;
    }

    private function graceToSuspend(): int
    {
        $n = 0;
        foreach (DB::table('pt_memberships')->where('status', 'GRACE')->where('grace_ends_at', '<=', now())->get() as $m) {
            $plan = $this->plans->plan((int) $m->plan_id);
            $this->sm->transition((int) $m->id, 'SUSPENDED', 'SUSPEND', 'SYSTEM', null, '宽限期满未续费', ['suspend_ends_at' => Clock::now()->addDays((int) $plan->suspend_days)]);
            $this->grants->sync((int) $m->id);
            $m = $this->lifecycle->get((int) $m->id);
            $to = [...$this->lifecycle->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), ['company_id' => 0, 'role' => 'PLATFORM_ADMIN']];
            $this->notifier->notify('membership.suspended', $to, $this->lifecycle->vars($m) + ['ref' => 'suspended:'.$m->id], ['inbox', 'sms']);
            $n++;
        }

        return $n;
    }

    private function suspendToDeactivate(): int
    {
        $n = 0;
        foreach (DB::table('pt_memberships')->where('status', 'SUSPENDED')->where('suspend_ends_at', '<=', now())->get() as $m) {
            $this->sm->transition((int) $m->id, 'DEACTIVATED', 'DEACTIVATE', 'SYSTEM', null, '暂停期满未续费', ['deactivated_at' => now()]);
            $m = $this->lifecycle->get((int) $m->id);
            $this->notifier->notify('membership.deactivated', $this->lifecycle->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), $this->lifecycle->vars($m) + ['reason' => '暂停期满未续费', 'ref' => 'deactivated:'.$m->id], ['inbox', 'sms']);
            $n++;
        }

        return $n;
    }

    private function deactivateToExit(): int
    {
        $n = 0;
        foreach (DB::table('pt_memberships')->where('status', 'DEACTIVATED')->whereNotNull('deactivated_at')->get() as $m) {
            $hold = (int) $this->plans->plan((int) $m->plan_id)->deactivated_hold_days;
            if (CarbonImmutable::parse((string) $m->deactivated_at, Clock::TZ)->addDays($hold)->isFuture()) {
                continue;
            }
            $this->lifecycle->startExit((int) $m->id, '停用保留期满，自动退出', 'AUTO');
            $n++;
        }

        return $n;
    }

    private function exiting(): int
    {
        $n = 0;
        foreach (DB::table('pt_memberships')->where('status', 'EXITING')->pluck('id') as $id) {
            if ($this->lifecycle->tryCompleteExit((int) $id)) {
                $n++;
            }
        }
        // 超期未结清的义务：给平台一个待办（每条一次）
        foreach (DB::table('pt_exit_obligations')->where('status', 'OPEN')->where('deadline_at', '<=', now())->get() as $o) {
            $this->notifier->todo('EXIT_OBLIGATION_OVERDUE', 0, null, '退出义务超期未结清：身份 '.$o->membership_id.' · '.$o->kind.' · '.$o->ref, 'platform-manage_partner-list?id='.$o->membership_id, null, 'obligation-overdue:'.$o->id);
        }

        return $n;
    }

    private function remindAndRenewalDue(): int
    {
        $n = 0;
        $days = (array) config('partner.lifecycle.remind_days', [30, 15, 7, 1]);
        $horizon = Clock::now()->addDays(max($days) + 1);
        $dueDays = (int) config('partner.lifecycle.renewal_due_days', 30);
        $rows = DB::table('pt_memberships')->where('status', 'ACTIVE')->whereNotNull('expires_at')->where('expires_at', '<=', $horizon)->get();
        foreach ($rows as $m) {
            $exp = CarbonImmutable::parse((string) $m->expires_at, Clock::TZ);
            $left = (int) Clock::now()->startOfDay()->diffInDays($exp->startOfDay(), false);
            $expDay = $exp->format('Ymd');
            if ($left <= $dueDays) {
                $plan = $this->plans->plan((int) $m->plan_id);
                // event_uid 带到期日：同一个计期只发一次
                PartnerEvents::emit('membership.renewal_due', $this->lifecycle->common($m) + [
                    'expires_at' => $exp->toIso8601String(), 'days_left' => $left, 'auto_renew' => (bool) $m->auto_renew,
                    'renew_flow_code' => $this->plans->flowCode($plan, 'renew'),
                ], 'membership.renewal_due:'.$m->id.':'.$expDay);
            }
            foreach ($days as $d) {
                if ($left !== (int) $d) {
                    continue;
                }
                $channels = in_array((int) $d, [7, 1], true) ? ['inbox', 'sms'] : ['inbox'];
                $this->notifier->notify('membership.expiring', $this->lifecycle->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN', 'FINANCE']), $this->lifecycle->vars($m) + ['days' => $d, 'expires_at' => $exp->format('Y-m-d'), 'ref' => 'expiring:'.$m->id.':'.$expDay.':'.$d], $channels);
                if ($m->company_id !== null) {
                    $this->notifier->todo('PARTNER_RENEW', (int) $m->company_id, null, '伙伴身份将于 '.$exp->format('Y-m-d').' 到期，请续费', 'partner-center_memberships?id='.$m->id, $exp->format('Y-m-d H:i:s'), 'renew:'.$m->id.':'.$expDay);
                }
                $n++;
            }
        }

        return $n;
    }

    private function autoRenew(): int
    {
        $n = 0;
        $from = Clock::now()->addDays((int) config('partner.lifecycle.autopay_days', 7));
        $rows = DB::table('pt_memberships')->where('auto_renew', true)
            ->where(fn ($q) => $q->where(fn ($q2) => $q2->where('status', 'ACTIVE')->where('expires_at', '<=', $from))->orWhere('status', 'GRACE'))->get();
        foreach ($rows as $m) {
            $today = Clock::today();
            if (DB::table('pt_renewal_attempts')->where('membership_id', $m->id)->where('attempted_on', $today)->exists()) {
                continue;
            }
            $result = 'FAILED';
            $orderNo = null;
            $error = null;
            try {
                $r = $this->lifecycle->renewalOrder((int) $m->id);
                $orderNo = $r['order_no'];
                if ($r['renewed']) {
                    $result = 'PAID';
                } elseif ($orderNo !== null) {
                    $pay = $this->billing->payOrder((int) $m->company_id, $orderNo, (array) config('partner.lifecycle.autopay_sources'), false);
                    if (strtoupper((string) ($pay['status'] ?? '')) === 'PAID') {
                        $this->orders->handleCallback(['order_no' => $orderNo, 'status' => 'PAID', 'paid_at' => $pay['paid_at'] ?? null]);
                        $result = 'PAID';
                    } else {
                        $result = 'PENDING';
                    }
                }
            } catch (Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 255);
            }
            DB::table('pt_renewal_attempts')->insertOrIgnore(['membership_id' => $m->id, 'target_expires_at' => $m->expires_at, 'attempted_on' => $today, 'order_no' => $orderNo, 'result' => $result, 'error' => $error, 'created_at' => now(), 'updated_at' => now()]);
            if ($result !== 'PAID') {
                $fresh = $this->lifecycle->get((int) $m->id);
                $this->notifier->notify('membership.autopay_failed', $this->lifecycle->to($fresh, ['SUPER_ADMIN', 'FINANCE']), $this->lifecycle->vars($fresh) + ['order_no' => $orderNo, 'error' => $error, 'ref' => 'autopay:'.$m->id.':'.$today]);
            }
            $n++;
        }

        return $n;
    }

    private function pendingDeposit(): int
    {
        $n = 0;
        foreach (DB::table('pt_plan_changes')->where('status', 'PENDING_DEPOSIT')->whereNotNull('open_key')->where('deadline_at', '<=', now())->get() as $c) {
            DB::table('pt_plan_changes')->where('id', $c->id)->update(['status' => 'CANCELLED', 'open_key' => null, 'updated_at' => now()]);
            $m = $this->lifecycle->get((int) $c->membership_id);
            if ($c->order_no && $m->company_id !== null) {
                // X1：整单退（年费差价 + 保证金行），并作废升级计期段；幂等键与撤销 / 晚到退款同一个
                $this->lifecycle->refundChangeOrder($m, (string) $c->order_no, '升级 7 天内未补足保证金，取消并退回升级款');
            }
            $this->sm->record((int) $m->id, 'UPGRADE_CANCEL', null, null, null, (string) $c->to_plan_code, 'SYSTEM', null, '7 天内未补足保证金');
            $n++;
        }

        return $n;
    }

    private function deposits(): int
    {
        $n = 0;
        $subjects = DB::table('pt_memberships as m')->join('pt_plans as p', 'p.id', '=', 'm.plan_id')
            ->whereIn('m.status', Rules::DEPOSIT_COUNTED)->where('p.deposit_required_cents', '>', 0)->distinct()->pluck('m.subject_id');
        foreach ($subjects as $sid) {
            $this->deposits->checkSubject((int) $sid);
            $n++;
        }

        return $n;
    }

    private function gifts(): int
    {
        return $this->gifts->releaseDue();
    }

    /** X1（R2 P0-2）：提前续费的那一段开始计期后，把 period_start 滚到当前段起点（展示 / 资格指标用；补差价已改按计期段算） */
    private function rollPeriodStart(): int
    {
        $n = 0;
        $now = Clock::now();
        $rows = DB::table('pt_memberships as m')->join('pt_membership_periods as p', 'p.membership_id', '=', 'm.id')
            ->whereIn('m.status', ['ACTIVE', 'GRACE'])->whereNull('p.voided_at')->whereIn('p.kind', ['NEW', 'RENEW'])
            ->where('p.starts_at', '<=', $now)->where('p.ends_at', '>', $now)
            ->where(fn ($q) => $q->whereNull('m.period_start')->orWhereColumn('m.period_start', '<', 'p.starts_at'))
            ->get(['m.id', 'p.starts_at']);
        foreach ($rows as $r) {
            DB::table('pt_memberships')->where('id', $r->id)->update(['period_start' => $r->starts_at, 'updated_at' => now()]);
            $n++;
        }

        return $n;
    }

    /** X1（R2 P1-1 兜底）：已全部退出的企业，预存款又有余额（晚到的退款）→ 转企业现金余额 */
    private function sweepPrepaid(): int
    {
        return $this->settlement->sweepExitedPrepaid();
    }
}
