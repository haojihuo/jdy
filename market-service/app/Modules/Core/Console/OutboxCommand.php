<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Outbox;
use Illuminate\Console\Command;

final class OutboxCommand extends Command
{
    protected $signature = 'market:outbox {--limit=200}';

    protected $description = '外发箱投递（partner 事件 / 义务、billing 结算、网关作废缓存、installer 任务）+ 重派失败的进程内事件';

    public function handle(Outbox $outbox): int
    {
        $s = $outbox->run((int) $this->option('limit'));
        $s['events_retried'] = MarketEvents::retryFailed();
        $this->line(json_encode($s));

        return self::SUCCESS;
    }
}
