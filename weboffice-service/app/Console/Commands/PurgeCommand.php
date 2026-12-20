<?php

namespace App\Console\Commands;

use App\Models\WebOfficeToken;
use App\Models\WebOfficeUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * 定时清理（审计 Z-162）：过期 token、没走完的上传槽和它们的暂存文件。
 *
 * 这三样以前只增不减：每次打开文档插一行 token，每次保存开一个上传槽，
 * WPS 推了字节但没回 complete 的暂存文件（最大 50MB 一个）会一直留在磁盘上。
 * 由 /etc/cron.d/jdy2-weboffice-purge 每小时跑一次（server/09-weboffice-service.sh 生成）。
 */
class PurgeCommand extends Command
{
    protected $signature = 'weboffice:purge {--dry-run : 只统计不删除}';

    protected $description = '清理过期的文档 token、上传槽和暂存文件';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $disk = Storage::disk((string) config('weboffice.disk'));

        // 1) token：过期超过保留期的删掉。每个「企业 + 用户」最新的一条留着 ——
        //    WPS 回调 /v3/3rd/users 靠 token 表里的名字显示协作者和历史版本的修改人
        $keep = WebOfficeToken::query()->selectRaw('MAX(id) AS id')->groupBy('company_id', 'user_id')->pluck('id')->all();
        $tokens = WebOfficeToken::query()
            ->where('expires_at', '<', now()->subDays(max(1, (int) config('weboffice.purge_token_days'))))
            ->when($keep !== [], fn ($q) => $q->whereNotIn('id', $keep));
        $tokenCount = $dry ? $tokens->count() : $tokens->delete();

        // 2) 上传槽：直链过期 1 小时后还没转正的（pending / received / failed）连暂存文件一起删；
        //    已完成的槽文件早已转成版本，行留 1 天备查后删
        $files = 0;
        $slots = 0;
        WebOfficeUpload::query()
            ->where('expires_at', '<', now()->subHour())
            ->where(function ($q): void {
                $q->where('status', '!=', WebOfficeUpload::COMPLETED)->orWhere('updated_at', '<', now()->subDay());
            })
            ->orderBy('id')
            ->chunkById(200, function ($uploads) use ($disk, $dry, &$files, &$slots): void {
                foreach ($uploads as $upload) {
                    if ($upload->path && $upload->status !== WebOfficeUpload::COMPLETED && $disk->exists($upload->path)) {
                        $files++;
                        if (! $dry) {
                            $disk->delete($upload->path);
                        }
                    }
                    $slots++;
                    if (! $dry) {
                        $upload->delete();
                    }
                }
            });

        $this->info(sprintf('%stoken %d 条，上传槽 %d 个，暂存文件 %d 个', $dry ? '[dry-run] 将清理 ' : '已清理 ', $tokenCount, $slots, $files));

        return self::SUCCESS;
    }
}
