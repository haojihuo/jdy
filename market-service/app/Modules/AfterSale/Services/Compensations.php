<?php

namespace App\Modules\AfterSale\Services;

use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\Sequence;
use App\Modules\Trade\Services\Orders;
use App\Modules\Refund\Services\RefundSwitches;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 先行赔付（K5）：伙伴失联 / 拒不执行裁定时，平台先退给买家再向伙伴追偿。必须双人（§7.7）：
 *   A 发起（建 mka_compensations PENDING_REVIEW + DualReview COMPENSATION）→ B 批准 → 执行器按订单行退款（source = COMPENSATION）
 *   → trade.line.refunded → Settlement::reverse(recover: true)：billing 按「待结算款 → 保证金 → 应付平台款 → 违约账单」追偿（MH）
 */
final class Compensations
{
    public function __construct(private readonly DualReview $dual, private readonly Sequence $seq, private readonly Orders $orders) {}

    public function request(Request $r, array $in, int $operatorId): array
    {
        $order = DB::table('mkt_orders')->where('order_no', (string) $in['order_no'])->first() ?? throw MarketException::orderNotFound();
        RefundSwitches::assert('compensation', $order->paid_at, '先行赔付现在走平台特批退款');
        $lines = array_map(fn ($x) => ['line_no' => (int) $x['line_no'], 'amount_cents' => (int) $x['amount_cents']], (array) $in['lines']);
        $amount = array_sum(array_column($lines, 'amount_cents'));
        if ($amount <= 0) {
            throw MarketException::validation(['lines' => ['赔付金额必须大于 0']]);
        }
        $first = DB::table('mkt_order_lines')->where('order_id', $order->id)->where('line_no', $lines[0]['line_no'])->first() ?? throw MarketException::orderNotFound();
        $id = (int) DB::table('mka_compensations')->insertGetId([
            'comp_no' => $this->seq->next('MC'), 'after_sale_id' => $in['after_sale_id'] ?? null, 'order_no' => $order->order_no, 'company_id' => (int) $order->company_id,
            'owner_partner_id' => (int) $first->owner_partner_id, 'amount_cents' => $amount, 'reason' => mb_substr((string) $in['reason'], 0, 500), 'status' => 'PENDING_REVIEW',
            'recovery' => json_encode(['lines' => $lines]), 'created_by' => $operatorId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $rid = $this->dual->request($r, 'COMPENSATION', 'compensation', (string) $id, ['compensation_id' => $id], (string) $in['reason']);
        } catch (\Throwable $e) {
            DB::table('mka_compensations')->where('id', $id)->delete();
            throw $e;
        }
        DB::table('mka_compensations')->where('id', $id)->update(['review_id' => $rid]);

        return self::shape(DB::table('mka_compensations')->where('id', $id)->first());
    }

    /** DualReview 执行器（B 批准时调） */
    public function execute(int $id, int $reviewerId): array
    {
        $c = DB::table('mka_compensations')->where('id', $id)->first() ?? throw MarketException::notFound('赔付单不存在');
        $won = DB::table('mka_compensations')->where('id', $id)->where('status', 'PENDING_REVIEW')->update(['status' => 'PAYING', 'refund_key' => 'cp:'.$c->comp_no, 'updated_at' => now()]);
        if ($won !== 1) {
            throw MarketException::stateConflict((string) $c->status, ['PENDING_REVIEW']);
        }
        $order = DB::table('mkt_orders')->where('order_no', $c->order_no)->first();
        try {
            $res = $this->orders->refund($order, Clock::decode($c->recovery)['lines'] ?? [], '平台先行赔付 '.$c->comp_no.'：'.$c->reason, 'cp:'.$c->comp_no, 'COMPENSATION', $id, (int) $c->created_by, 'PARTNER', $reviewerId, 'compensation');
        } catch (MarketException $e) {
            if ($e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                return ['compensation_id' => $id, 'refund' => ['status' => 'PENDING', 'note' => 'billing 暂不可用，兜底任务会重提']];
            }
            DB::table('mka_compensations')->where('id', $id)->update(['status' => 'PENDING_REVIEW', 'refund_key' => null, 'updated_at' => now()]);
            DB::table('mkt_refunds')->where('refund_key', 'cp:'.$c->comp_no)->whereIn('status', ['PENDING', 'FAILED'])->delete();
            throw $e;
        }
        DB::table('mka_compensations')->where('id', $id)->update(['billing_refund_no' => $res['refund_no'] ?? null, 'updated_at' => now()]);

        return ['compensation_id' => $id, 'refund' => $res];
    }

    /** core.dual_review.rejected 监听：审核驳回 → 赔付单 REJECTED */
    public function onReviewRejected(string $type, array $p): void
    {
        if (($p['action'] ?? '') !== 'COMPENSATION') {
            return;
        }
        DB::table('mka_compensations')->where('id', (int) ($p['payload']['compensation_id'] ?? 0))->where('status', 'PENDING_REVIEW')->update(['status' => 'REJECTED', 'updated_at' => now()]);
    }

    public function onRefundResult(string $type, array $p): void
    {
        if (($p['source'] ?? '') !== 'COMPENSATION' || empty($p['source_id'])) {
            return;
        }
        $to = $p['status'] === 'SUCCESS' ? 'RECOVERING' : (in_array($p['status'], ['FAILED', 'REJECTED'], true) ? 'PENDING_REVIEW' : null);
        if ($to !== null) {
            DB::table('mka_compensations')->where('id', (int) $p['source_id'])->where('status', 'PAYING')->update(['status' => $to, 'updated_at' => now()]);
        }
    }

    public static function shape(object $c): array
    {
        return ['id' => (int) $c->id, 'comp_no' => $c->comp_no, 'after_sale_id' => $c->after_sale_id ? (int) $c->after_sale_id : null, 'order_no' => $c->order_no,
            'company_id' => (int) $c->company_id, 'owner_partner_id' => (int) $c->owner_partner_id, 'amount_cents' => (int) $c->amount_cents, 'reason' => $c->reason,
            'status' => $c->status, 'review_id' => $c->review_id ? (int) $c->review_id : null, 'lines' => Clock::decode($c->recovery)['lines'] ?? [], 'created_at' => $c->created_at];
    }
}
