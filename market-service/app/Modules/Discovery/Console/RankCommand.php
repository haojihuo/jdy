<?php

namespace App\Modules\Discovery\Console;

use App\Modules\Discovery\Services\Ranker;
use Illuminate\Console\Command;

/** 每晚 02:30 离线打分（M3 §7），写 mks_rank_scores */
final class RankCommand extends Command
{
    protected $signature = 'market:rank';

    protected $description = 'MB：搜索 / 推荐离线打分';

    public function handle(Ranker $ranker): int
    {
        $this->line(json_encode($ranker->run(), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
