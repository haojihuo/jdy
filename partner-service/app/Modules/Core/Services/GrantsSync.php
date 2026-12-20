<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A 类权益（复用 billing 计量项）的下发：身份处于 ACTIVE / GRACE 时 PUT /internal/billing/grants，否则 DELETE（契约 H5）。
 * 键 = company_id + source('PARTNER') + source_ref(membership_id)。valid_until 给到宽限期末，万一我方后续调用失败，billing 也会自然失效。
 * billing 不可用 → 进 pt_outbox（GRANTS_SYNC），处理时按当时的状态重算。自然人主体没有租户，不下发。
 */
class GrantsSync
{
    public const SOURCE = 'PARTNER';

    public function __construct(private readonly BillingClient $billing, private readonly PlanCatalog $plans, private readonly Outbox $outbox) {}

    public function sync(int $membershipId): bool
    {
        try {
            $this->syncNow($membershipId);
            $this->outbox->done('grants:'.$membershipId);

            return true;
        } catch (Throwable $e) {
            $this->outbox->enqueue('GRANTS_SYNC', 'grants:'.$membershipId, ['membership_id' => $membershipId]);

            return false;
        }
    }

    public function syncNow(int $membershipId): void
    {
        $m = DB::table('pt_memberships')->where('id', $membershipId)->first();
        if ($m === null || $m->company_id === null) {
            return;
        }
        $items = $this->plans->billingItems((int) $m->plan_id);
        if (in_array($m->status, Rules::ENTITLED, true) && $items !== []) {
            $until = null;
            if ($m->status === 'GRACE' && $m->grace_ends_at) {
                $until = CarbonImmutable::parse((string) $m->grace_ends_at, Clock::TZ);
            } elseif ($m->expires_at) {
                $until = CarbonImmutable::parse((string) $m->expires_at, Clock::TZ)->addDays((int) $this->plans->plan((int) $m->plan_id)->grace_days);
            }
            $this->billing->putGrants((int) $m->company_id, self::SOURCE, (string) $membershipId, $items, $until?->toIso8601String());
        } else {
            $this->billing->deleteGrants((int) $m->company_id, self::SOURCE, (string) $membershipId);
        }
    }
}
