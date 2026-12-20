<?php

namespace App\Console\Commands;

use App\Support\Jdy2\Jdy2LogSpool;
use Illuminate\Console\Command;

/**
 * jdy2 平台后台 W1（overlay 新增文件）：把网关 spool 里的登录日志 / 审计 / 安全事件投给 log-service。
 * cron 每分钟一次（server/31-log-service.sh 写 /etc/cron.d/jdy2-log，带 flock）；同时登记进网关 schedule。说明见 Jdy2LogSpool。
 */
class Jdy2LogFlush extends Command
{
    protected $signature = 'jdy2:log-flush {--all : 连当前这一分钟的文件也处理}';

    protected $description = '把网关日志 spool 投递给 log-service（W1 日志中心）';

    public function handle(): int
    {
        $s = Jdy2LogSpool::flush((bool) $this->option('all'));
        if ($s['files'] > 0 || $s['dropped_files'] > 0 || $s['error'] !== null) {
            $this->line(sprintf('log spool: files=%d sent=%d rejected=%d failed_files=%d dropped=%d quarantined=%d error=%s',
                $s['files'], $s['sent'], $s['rejected'], $s['failed_files'], $s['dropped_files'], $s['quarantined'], $s['error'] ?? '-'));
        }

        return self::SUCCESS;
    }
}
