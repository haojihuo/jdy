<?php

namespace Jdy2\LogClient\Console;

use Illuminate\Console\Command;
use Jdy2\LogClient\Outbox;

/** 投递本地 outbox 到 log-service（每分钟；见 LogClientServiceProvider 的 schedule 登记或宿主 cron）。 */
class FlushCommand extends Command
{
    protected $signature = 'jdy-log:flush {--limit= : 本轮最多投多少条}';

    protected $description = '日志中心客户端：把本地 outbox 里的日志投递给 log-service（失败退避重投）';

    public function handle(Outbox $outbox): int
    {
        $s = $outbox->flush($this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null);
        if ($s['sent'] + $s['rejected'] + $s['failed'] + $s['expired'] + $s['restored'] > 0) {
            $this->line(sprintf('jdy-log: sent=%d rejected=%d failed=%d expired=%d restored=%d%s', $s['sent'], $s['rejected'], $s['failed'], $s['expired'], $s['restored'], $s['error'] ? ' error='.$s['error'] : ''));
        }

        // 投不出去不算命令失败（下一分钟再来）；返回非 0 只会让 cron 发邮件
        return self::SUCCESS;
    }
}
