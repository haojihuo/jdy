<?php

namespace App\Modules\Discovery\Console;

use App\Modules\Discovery\Services\Questions;
use Illuminate\Console\Command;

/** 每 30 分钟：问答主人 48 小时未答 → market.qa.response_timeout（一题一次） */
final class DiscoverySweepCommand extends Command
{
    protected $signature = 'market:discovery-sweep';

    protected $description = 'MB：问答超时评分事件';

    public function handle(Questions $questions): int
    {
        $this->line(json_encode(['qa_timeouts' => $questions->sweepTimeouts()], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
