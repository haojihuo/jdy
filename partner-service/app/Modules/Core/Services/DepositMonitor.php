<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 保证金应缴与不足标记（P1 §4.4）。应缴额 = 主体所有「生效 / 宽限 / 暂停 / 停用」身份的套餐保证金要求之和（Q8：求和）。
 * 契约 H3 没有「设置应缴额」接口，所以由本服务自己比对 billing 的余额：不足 → 打 DEPOSIT_SHORTFALL（只拦接新业务），补足 → 解除。
 * 每天跑一次；钱包充值到账（WALLET_TOPUP 回调）时立即对该主体再跑一次。billing 查不到时不动标记。
 */
class DepositMonitor
{
    public function __construct(private readonly BillingClient $billing, private readonly PlanCatalog $plans) {}

    public function requiredCents(int $subjectId, ?int $excludeMembershipId = null): int
    {
        return (int) DB::table('pt_memberships as m')->join('pt_plans as p', 'p.id', '=', 'm.plan_id')
            ->where('m.subject_id', $subjectId)->whereIn('m.status', Rules::DEPOSIT_COUNTED)
            ->when($excludeMembershipId !== null, fn ($q) => $q->where('m.id', '!=', $excludeMembershipId))
            ->sum('p.deposit_required_cents');
    }

    /** 换到 $toPlanId 后保证金是否够（升级生效前检查） */
    public function sufficientFor(object $m, int $toPlanId): bool
    {
        if ($m->company_id === null) {
            return true;
        }
        $to = $this->plans->plan($toPlanId);
        $need = $this->requiredCents((int) $m->subject_id, (int) $m->id) + (int) $to->deposit_required_cents;
        if ($need <= 0) {
            return true;
        }
        try {
            $w = $this->billing->typedWallets((int) $m->company_id);
        } catch (Throwable) {
            return false;
        }

        return (int) ($w[(string) ($to->deposit_wallet_code ?: 'DEPOSIT')]['available_cents'] ?? 0) >= $need;
    }

    /** @return array{required_cents:int, available_cents:?int, shortfall:bool} */
    public function checkSubject(int $subjectId): array
    {
        $subject = DB::table('pt_subjects')->where('id', $subjectId)->first();
        $required = $this->requiredCents($subjectId);
        if ($subject === null || $subject->company_id === null) {
            return ['required_cents' => $required, 'available_cents' => null, 'shortfall' => false];
        }
        try {
            $w = $this->billing->typedWallets((int) $subject->company_id);
        } catch (Throwable $e) {
            Log::info('partner.deposit_check_skipped', ['subject_id' => $subjectId, 'error' => $e->getMessage()]);

            return ['required_cents' => $required, 'available_cents' => null, 'shortfall' => false];
        }
        $available = (int) ($w[(string) config('partner.lifecycle.deposit_wallet')]['available_cents'] ?? 0);
        // H.md：应缴额同步给 billing（费用中心钱包页显示应缴 / 缺口）；revision 用毫秒时间戳防乱序，失败不影响本地判断
        if ((int) ($w[(string) config('partner.lifecycle.deposit_wallet')]['required_cents'] ?? -1) !== $required) {
            try {
                $this->billing->putRequirement((int) $subject->company_id, (string) config('partner.lifecycle.deposit_wallet'), $required, (int) floor(microtime(true) * 1000));
            } catch (Throwable $e) {
                Log::info('partner.requirement_push_failed', ['subject_id' => $subjectId, 'error' => $e->getMessage()]);
            }
        }
        $short = $required > 0 && $available < $required;
        $lifecycle = app(PartnerLifecycle::class);
        $ms = DB::table('pt_memberships as m')->join('pt_plans as p', 'p.id', '=', 'm.plan_id')
            ->where('m.subject_id', $subjectId)->whereIn('m.status', Rules::DEPOSIT_COUNTED)->get(['m.id', 'm.hold_flags', 'p.deposit_required_cents']);
        foreach ($ms as $m) {
            $has = in_array('DEPOSIT_SHORTFALL', Clock::decode($m->hold_flags), true);
            $should = $short && (int) $m->deposit_required_cents > 0;
            if ($has !== $should) {
                $lifecycle->setFlag((int) $m->id, 'DEPOSIT_SHORTFALL', $should, $should ? '保证金余额 '.($available / 100).' 元，低于应缴 '.($required / 100).' 元' : '保证金已补足');
            }
        }
        // 等保证金的升级单：补足了就生效
        foreach (DB::table('pt_plan_changes as c')->join('pt_memberships as m', 'm.id', '=', 'c.membership_id')->where('m.subject_id', $subjectId)
            ->where('c.status', 'PENDING_DEPOSIT')->whereNotNull('c.open_key')->get(['c.*']) as $c) {
            $m = $lifecycle->get((int) $c->membership_id);
            if ($this->sufficientFor($m, (int) $c->to_plan_id) && in_array($m->status, ['ACTIVE', 'GRACE'], true)) {
                $lifecycle->switchPlan($m, $this->plans->plan((int) $c->to_plan_id), 'UPGRADE');
            }
        }

        return ['required_cents' => $required, 'available_cents' => $available, 'shortfall' => $short];
    }
}
