<?php

namespace App\Modules\Trade\Console;

use App\Modules\Trade\Services\TradeSweeper;
use Illuminate\Console\Command;

final class TradeSweepCommand extends Command
{
    protected $signature = 'market:trade-sweep';

    protected $description = '交易定时任务：兜底查单、关单、安装重试、失败自动退、自动完成、待安装提醒、采购申请失效';

    public function handle(TradeSweeper $s): int
    {
        $this->line(json_encode($s->run(), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
