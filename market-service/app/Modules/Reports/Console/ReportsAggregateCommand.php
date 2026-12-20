<?php

namespace App\Modules\Reports\Console;

use App\Modules\Reports\Services\Reports;
use App\Support\Clock;
use Illuminate\Console\Command;

final class ReportsAggregateCommand extends Command
{
    protected $signature = 'market:reports-aggregate {--day=}';

    protected $description = '市场报表日汇总（默认昨天）+ 伙伴退款率 / 安装失败率评分事件';

    public function handle(Reports $reports): int
    {
        $day = (string) ($this->option('day') ?: Clock::now()->subDay()->format('Y-m-d'));
        $this->line(json_encode(['day' => $day, 'metrics' => $reports->aggregate($day)], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
