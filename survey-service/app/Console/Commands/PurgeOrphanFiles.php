<?php

namespace App\Console\Commands;

use App\Models\SurveyFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * 清理「传了但一直没有随答卷提交」的填写端附件（审计 Z-099）。
 * 公开问卷匿名就能上传，原来这些文件永远不删，可以被用来慢慢占满磁盘。由 11-survey-service.sh 写的 cron 每小时跑一次。
 */
class PurgeOrphanFiles extends Command
{
    protected $signature = 'survey:purge-files {--hours= : 上传后多少小时仍未关联答卷就删除，默认取 survey.orphan_file_hours} {--dry-run : 只统计不删除}';

    protected $description = '删除超过期限仍未关联答卷的填写端附件';

    public function handle(): int
    {
        $hours = max(1, (int) ($this->option('hours') ?: config('survey.orphan_file_hours', 24)));
        $dry = (bool) $this->option('dry-run');
        $disk = Storage::disk(config('survey.disk'));
        $count = 0;
        $bytes = 0;
        SurveyFile::query()->whereNull('response_id')->where('created_at', '<', now()->subHours($hours))
            ->orderBy('id')->chunkById(200, function ($rows) use ($disk, $dry, &$count, &$bytes): void {
                foreach ($rows as $row) {
                    $count++;
                    $bytes += (int) $row->size;
                    if ($dry) {
                        continue;
                    }
                    // 先删文件再删行：反过来的话文件删失败就再也找不到它了
                    if ($disk->exists($row->path) && ! $disk->delete($row->path)) {
                        $this->warn("删除失败，保留记录下次再试：{$row->path}");

                        continue;
                    }
                    $row->delete();
                }
            });
        $this->info(sprintf('%s %d 个孤儿附件，共 %.1f MB（阈值 %d 小时）', $dry ? '发现' : '已清理', $count, $bytes / 1048576, $hours));

        return self::SUCCESS;
    }
}
