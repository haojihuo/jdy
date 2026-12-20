<?php

namespace App\Console\Commands;

use App\Jdy2Billing\PendingUsage;
use Illuminate\Console\Command;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：把 billing 不可用期间放行的用量补交给 billing（契约 D11）。
 * 平时由 commit 成功后顺手补；billing 恢复后没有新用量时，靠这个命令（建议每 10 分钟）补完。
 */
class Jdy2BillingFlush extends Command
{
    protected $signature = 'jdy2:billing-flush {--max=500 : 本次最多补交多少笔}';

    protected $description = 'jdy2: 补交 billing 不可用期间记下的用量';

    public function handle(): int
    {
        $r = PendingUsage::flush(max(1, (int) $this->option('max')));
        $this->info(sprintf('补交 %d 笔，丢弃 %d 笔，剩余 %d 笔', $r['sent'], $r['dropped'], $r['left']));

        return self::SUCCESS;
    }
}
