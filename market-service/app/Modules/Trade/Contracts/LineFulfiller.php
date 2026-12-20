<?php

namespace App\Modules\Trade\Contracts;

/**
 * 订单行履约处理器（契约 §4.2）：fulfill_type → 处理器。MA 实现 INSTALL / ENTITLE，MS2 实现 SERVICE：
 *   Fulfillers::register('SERVICE', \App\Modules\Service\...\ServiceFulfiller::class);
 * start：支付成功（或依赖行交付后）调用一次，**必须幂等**（回调重放、兜底查单会重复触发）；行状态只经 OrderLines::mark 改。
 * onRefund：该行退款成功后调用（已在 OrderLines 里把行标 REFUNDED / PART_REFUNDED），处理器收回自己的履约物（授权、工单）。
 * $line / $order 是 mkt_order_lines / mkt_orders 的行对象。
 */
interface LineFulfiller
{
    public function start(object $line, object $order): void;

    public function onRefund(object $line, int $refundCents, string $reason): void;
}
