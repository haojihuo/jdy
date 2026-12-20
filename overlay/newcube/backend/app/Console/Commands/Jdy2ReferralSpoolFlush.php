<?php

namespace App\Console\Commands;

use App\Support\Jdy2\Jdy2ReferralSpool;
use Illuminate\Console\Command;

/**
 * 服务商推广（PR2 包，overlay 新增文件）：把投递失败的 attach-user / bind 通知重投给 partner-service。
 * cron 每分钟一次（07-cron.sh 加一行，带 flock；见 product/promo-handoff/PR2.md）。说明见 Jdy2ReferralSpool。
 */
class Jdy2ReferralSpoolFlush extends Command
{
    protected $signature = 'jdy2:referral-spool-flush {--all : 连当前这一分钟的文件也处理}';

    protected $description = '重投服务商推广的注册 / 建企业通知（PR2 包）';

    public function handle(): int
    {
        $s = Jdy2ReferralSpool::flush((bool) $this->option('all'));
        if ($s['files'] > 0) {
            $this->line(sprintf('referral spool: files=%d sent=%d retried=%d dropped=%d', $s['files'], $s['sent'], $s['retried'], $s['dropped']));
        }

        return self::SUCCESS;
    }
}
