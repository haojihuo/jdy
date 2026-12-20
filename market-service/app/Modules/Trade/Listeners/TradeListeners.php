<?php

namespace App\Modules\Trade\Listeners;

use App\Modules\Core\Services\Outbox;
use App\Modules\Trade\Services\Orders;
use App\Modules\Trade\Services\Settlement;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * Trade 的进程内监听（TradeServiceProvider 注册）：
 *   trade.line.status → DELIVERED：推结算明细、依赖它的行开工；COMPLETED：投 market.order.completed（评分）、关义务；REFUNDED：关义务
 *   trade.line.refunded → 冲回结算（平台原因不冲）
 *   market.order.paid → 伙伴商品登记售后义务（P7）
 */
final class TradeListeners
{
    public function lineStatus(string $type, array $p): void
    {
        $l = DB::table('mkt_order_lines')->where('id', (int) $p['line_id'])->first();
        if ($l === null) {
            return;
        }
        $settlement = app(Settlement::class);
        if ($p['to'] === 'DELIVERED') {
            $settlement->pushLine($l);
            $order = DB::table('mkt_orders')->where('id', $l->order_id)->first();
            foreach (DB::table('mkt_order_lines')->where('order_id', $l->order_id)->where('depends_on_line_no', $l->line_no)->whereIn('status', ['PENDING', 'CREATED', 'BLOCKED'])->get() as $dep) {
                if ($dep->status === 'BLOCKED') { // 依赖的行重试成功了：解除阻塞，否则这行会一直停在「依赖未满足」
                    app(\App\Modules\Trade\Services\OrderLines::class)->mark((int) $dep->id, 'PENDING', ['reason' => '依赖的第 '.$l->line_no.' 行已交付']);
                }
                app(Orders::class)->startLine($dep, $order);
            }
        }
        if ($p['to'] === 'INSTALL_FAILED') {
            // 依赖它的行进入「依赖未满足」（M1 §2.6）
            foreach (DB::table('mkt_order_lines')->where('order_id', $l->order_id)->where('depends_on_line_no', $l->line_no)->where('status', 'PENDING')->get() as $dep) {
                app(\App\Modules\Trade\Services\OrderLines::class)->mark((int) $dep->id, 'BLOCKED', ['reason' => '依赖的第 '.$l->line_no.' 行安装失败']);
            }
        }
        if ($p['to'] === 'COMPLETED') {
            $settlement->resolveObligation($l, '售后期满');
            if (Settlement::isPartnerLine($l)) {
                app(Outbox::class)->enqueue('PARTNER_EVENT', ['event_uid' => 'market.order.completed:'.$l->order_no.':'.$l->line_no, 'type' => 'market.order.completed', 'payload' => [
                    'partner_subject_id' => (int) $l->owner_partner_id, 'membership_id' => $l->listing_role_id !== null ? (int) $l->listing_role_id : null,
                    'product_id' => (int) $l->product_id, 'order_no' => $l->order_no, 'line_no' => (int) $l->line_no, 'amount_cents' => Settlement::base($l),
                ]], 'pe:market.order.completed:'.$l->order_no.':'.$l->line_no);
            }
        }
        if ($p['to'] === 'REFUNDED') {
            $settlement->resolveObligation($l, '已全额退款');
        }
    }

    public function lineRefunded(string $type, array $p): void
    {
        $l = DB::table('mkt_order_lines')->where('id', (int) $p['line_id'])->first();
        if ($l === null || ($p['responsible'] ?? 'PARTNER') === 'PLATFORM') {
            return;
        }
        if (($p['source'] ?? '') === 'COMPENSATION') {
            // K5：只走追偿，不再普通冲回（MH.md §6.3 第 4 条）；refund_key = cp:<赔付单号>
            app(Settlement::class)->recoverCompensation($l, (int) $p['amount_cents'], substr((string) $p['refund_key'], 3), '平台先行赔付追偿');

            return;
        }
        $refundNo = (string) (DB::table('mkt_refunds')->where('refund_key', (string) $p['refund_key'])->value('billing_refund_no') ?? '');
        app(Settlement::class)->reverse($l, (int) $p['amount_cents'], (string) $p['refund_key'], '退款冲回', $refundNo);
    }

    /**
     * partner.membership.paused（主体下没有可卖的身份：暂停 / 冻结 / 退出中）：给还在售后期内、没登记过义务的伙伴行补登记。
     * 只有退出中的身份 partner 才收（其他情况回 409，外发箱当作处理完）；dedupe 带事件号，下一次暂停还能再补。
     */
    public function partnerPaused(string $type, array $p): void
    {
        $sid = (int) ($p['subject_id'] ?? $p['partner_id'] ?? 0);
        if ($sid <= 0) {
            return;
        }
        $uid = mb_substr((string) ($p['event_uid'] ?? ('paused:'.$sid.':'.Clock::ts())), 0, 80);
        $lines = DB::table('mkt_order_lines')->where('owner_partner_id', $sid)->where('pay_cents', '>', 0)->whereNotNull('listing_role_id')
            ->whereNull('obligation_id')->whereNotIn('status', ['COMPLETED', 'REFUNDED', 'CLOSED', 'CREATED'])
            ->whereIn('order_id', DB::table('mkt_orders')->whereNotNull('paid_at')->select('id'))->limit(2000)->get();
        foreach ($lines as $l) {
            app(Settlement::class)->registerObligation($l, 'oblx:'.$uid.':'.$l->id);
        }
    }

    public function orderPaid(string $type, array $p): void
    {
        foreach (DB::table('mkt_order_lines')->where('order_no', $p['order_no'])->where('owner_partner_id', '>', 0)->where('pay_cents', '>', 0)->get() as $l) {
            app(Settlement::class)->registerObligation($l);
        }
    }
}
