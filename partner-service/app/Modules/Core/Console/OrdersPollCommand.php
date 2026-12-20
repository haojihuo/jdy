<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\PartnerOrders;
use Illuminate\Console\Command;

/** 每 5 分钟：回调丢了的订单主动查一次 billing（兜底，正常靠 billing-callback） */
final class OrdersPollCommand extends Command
{
    protected $signature = 'partner:orders-poll {--limit=100}';

    protected $description = '轮询未完结的合作伙伴订单';

    public function handle(PartnerOrders $orders): int
    {
        $this->line(json_encode(['handled' => $orders->poll((int) $this->option('limit'))]));

        return self::SUCCESS;
    }
}
