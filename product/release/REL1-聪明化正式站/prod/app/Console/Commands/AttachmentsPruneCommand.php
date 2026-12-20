<?php

namespace App\Console\Commands;

use App\Domain\Attachments\AttachmentService;
use App\Domain\Guide\Config\GuideFiles;
use Illuminate\Console\Command;

/**
 * AI 生成附件的定期清理（XA · RA P2-8）。08-ai-service.sh 写的 cron 每天 03:20 跑一次：
 *   20 3 * * *  php artisan ai:attachments-prune
 * 删掉超过保留期（AI_ATTACH_RETENTION_DAYS，默认 90 天）的附件、所属会话已删除的附件：文件和记录一起删。
 * 平台 AI 配置助手的附件（存库）一起清：另外还清「传了没发出」超过 AI_GUIDE_ATTACH_UNSENT_HOURS 的。
 */
class AttachmentsPruneCommand extends Command
{
    protected $signature = 'ai:attachments-prune {--days= : 保留天数，缺省取 AI_ATTACH_RETENTION_DAYS} {--limit=2000 : 一次最多删多少份}';

    protected $description = '清理过了保留期、或所属会话已删除的 AI 生成附件';

    public function handle(AttachmentService $attachments, GuideFiles $guide): int
    {
        $days = $this->option('days');
        $out = $attachments->prune($days !== null && $days !== '' ? max(1, (int) $days) : null, max(1, (int) $this->option('limit')));
        $this->line('['.now()->toDateTimeString()."] 删除附件 {$out['deleted']} 份，释放 ".round($out['bytes'] / 1048576, 2).' MB');

        $n = $guide->prune($days !== null && $days !== '' ? max(1, (int) $days) : null, max(1, (int) $this->option('limit')));
        $this->line('['.now()->toDateTimeString()."] 删除配置助手附件 {$n} 份");

        return self::SUCCESS;
    }
}
