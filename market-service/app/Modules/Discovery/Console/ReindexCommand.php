<?php

namespace App\Modules\Discovery\Console;

use App\Modules\Discovery\Services\SearchIndex;
use Illuminate\Console\Command;

/** 每晚 03:00 全量校对搜索索引（资料改动没有事件，靠它兜底；不在售的删掉） */
final class ReindexCommand extends Command
{
    protected $signature = 'market:reindex {--product= : 只重建一个商品}';

    protected $description = 'MB：搜索索引全量校对';

    public function handle(SearchIndex $index): int
    {
        $pid = (int) $this->option('product');
        $this->line(json_encode($pid > 0 ? ['product_id' => $pid, 'indexed' => $index->reindex($pid)] : $index->reindexAll(), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
