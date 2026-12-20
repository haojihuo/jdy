<?php

namespace App\Modules\Service\Fulfillers;

use App\Modules\Service\Services\WorkOrders;
use App\Modules\Trade\Contracts\LineFulfiller;
use App\Modules\Trade\Services\OrderLines;
use Illuminate\Support\Facades\DB;

/**
 * SERVICE 行（契约 §4.2、§7.5）：支付成功（软服一体在软件行交付后）→ 建服务工单 → 行「服务中」；工单完成 / 终止时由 WorkOrders 把行标「已交付」。
 * 幂等：工单按 order_line_id 唯一；行已不在 CREATED / PENDING 就不再改状态。
 */
final class ServiceFulfiller implements LineFulfiller
{
    public function __construct(private readonly WorkOrders $orders, private readonly OrderLines $lines) {}

    public function start(object $line, object $order): void
    {
        DB::transaction(fn () => $this->orders->createForLine($line, $order)); // 工单和里程碑一起建成；只建一半的话重试会当成已建好
        $status = DB::table('mkt_order_lines')->where('id', $line->id)->value('status');
        if (in_array($status, ['CREATED', 'PENDING'], true)) {
            $this->lines->mark((int) $line->id, 'IN_SERVICE', ['reason' => '服务工单已建立']);
        }
    }

    public function onRefund(object $line, int $refundCents, string $reason): void
    {
        $this->orders->onLineRefunded(DB::table('mkt_order_lines')->where('id', $line->id)->first() ?? $line);
    }
}
