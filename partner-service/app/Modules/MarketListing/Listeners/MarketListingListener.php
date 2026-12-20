<?php

namespace App\Modules\MarketListing\Listeners;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\MarketListing\Services\MarketStateSync;

/**
 * 订阅（契约 §5.1 P5）：
 *   membership.*                 身份状态 / 标记变化 → 按主体汇总市场状态，变了就告诉 market
 *   billing.partner_debt.overdue → 打 ARREARS；billing.partner_debt.cleared → 确认没有别的欠款后撤 ARREARS
 * 监听器幂等：状态没变不发；setFlag 本身幂等。
 */
final class MarketListingListener
{
    public function __construct(private readonly MarketStateSync $sync) {}

    public function membership(PartnerEvent $e): void
    {
        $sid = (int) ($e->payload['subject_id'] ?? 0);
        if ($sid <= 0 && ! empty($e->payload['membership_id'])) {
            $sid = (int) \Illuminate\Support\Facades\DB::table('pt_memberships')->where('id', (int) $e->payload['membership_id'])->value('subject_id');
        }
        if ($sid > 0) {
            $this->sync->sync($sid, $e->type);
        }
    }

    public function debt(PartnerEvent $e): void
    {
        if ($e->type === 'billing.partner_debt.overdue') {
            $this->sync->onDebtOverdue($e->payload);
        } elseif ($e->type === 'billing.partner_debt.cleared') {
            $this->sync->onDebtCleared($e->payload);
        }
    }
}
