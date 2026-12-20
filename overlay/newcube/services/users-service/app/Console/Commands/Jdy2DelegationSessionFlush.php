<?php

namespace App\Console\Commands;

use App\Support\Jdy2\Delegation\DelegateSessionReporter;
use Illuminate\Console\Command;

/**
 * jdy2 overlay 新增文件（委托第二批 W3，F §5 第 21 条）：补报积压的委托会话事件（换取 / 退出）给 partner-service。
 * users-service 没有 schedule:run，由 cron 每分钟跑一次（cron 行由部署脚本安装，见交接单 W3.md 第 4 节）：
 *   php artisan jdy2:delegation-session-flush
 * 委托没开或 partner 没配时空跑即退出。
 */
class Jdy2DelegationSessionFlush extends Command
{
    protected $signature = 'jdy2:delegation-session-flush {--limit=200 : 本轮最多补报几条}';

    protected $description = '补报积压的委托会话事件给 partner-service（jdy2 overlay）';

    public function handle(): int
    {
        $r = DelegateSessionReporter::flush(max(1, (int) $this->option('limit')));
        if ($r['sent'] + $r['waiting'] + $r['dropped'] > 0) {
            $this->line(sprintf('sent=%d waiting=%d dropped=%d', $r['sent'], $r['waiting'], $r['dropped']));
        }

        return self::SUCCESS;
    }
}
