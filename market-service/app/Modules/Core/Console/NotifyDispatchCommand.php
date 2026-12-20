<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\Notifier;
use Illuminate\Console\Command;

final class NotifyDispatchCommand extends Command
{
    protected $signature = 'market:notify-dispatch {--limit=200}';

    protected $description = '发送市场站内信';

    public function handle(Notifier $n): int
    {
        $this->line(json_encode($n->dispatch((int) $this->option('limit'))));

        return self::SUCCESS;
    }
}
