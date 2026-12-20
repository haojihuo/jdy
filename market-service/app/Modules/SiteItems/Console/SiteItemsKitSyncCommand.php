<?php

namespace App\Modules\SiteItems\Console;

use App\Modules\SiteItems\Services\KitSync;
use Illuminate\Console\Command;

/** 重发没回写成功的 Q2 状态（Q2-包格式 §7.2；每条最多 20 次） */
final class SiteItemsKitSyncCommand extends Command
{
    protected $signature = 'market:site-items-kit-sync {--limit=100}';

    protected $description = 'Q1：把官网素材审核 / 上下架结果回写 Q2（重试失败的）';

    public function handle(KitSync $sync): int
    {
        $r = $sync->retry(max(1, (int) $this->option('limit')));
        $this->info('sent='.$r['sent'].' failed='.$r['failed']);

        return self::SUCCESS;
    }
}
