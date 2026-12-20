<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\NotifyDispatcher;
use Illuminate\Console\Command;

/** 每分钟：把 pt_notify_outbox 里到点的通知发出去（站内信 / 短信 / 邮件；渠道没配就只记状态 NOT_SENT） */
final class NotifyDispatchCommand extends Command
{
    protected $signature = 'partner:notify-dispatch {--limit=200}';

    protected $description = '合作伙伴通知外发';

    public function handle(NotifyDispatcher $dispatcher): int
    {
        $this->line(json_encode($dispatcher->run((int) $this->option('limit')), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
