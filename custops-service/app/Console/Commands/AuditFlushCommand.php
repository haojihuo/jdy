<?php

namespace App\Console\Commands;

use App\Audit\OutboxFlusher;
use Illuminate\Console\Command;

/** 本地审计 outbox 里没交出去的行补交给 jdy-log-client（每分钟；投 log-service 由 jdy-log:flush 负责）。日志中心关闭时只清理过期行。 */
class AuditFlushCommand extends Command
{
    protected $signature = 'custops:audit-flush {--batches=10}';

    protected $description = '客户中心：把本地审计 outbox 里没交出去的行补交给 jdy-log-client';

    public function handle(OutboxFlusher $flusher): int
    {
        $r = $flusher->flush(max(1, (int) $this->option('batches')));
        $this->line(sprintf('custops:audit-flush sent=%d failed=%d purged=%d%s', $r['sent'], $r['failed'], $r['purged'], $r['skipped'] ? ' (日志中心已关闭)' : ''));

        return self::SUCCESS;
    }
}
