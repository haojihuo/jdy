<?php

namespace App\Console\Commands;

use App\Domain\Guide\GuideBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** 教程资料库：resources/guide 增量同步进库（部署脚本 08 每次跑；后台页面的「重建」走同一段代码） */
class GuideBuildCommand extends Command
{
    protected $signature = 'ai:guide-build';

    protected $description = '重建平台教程问答的资料库（增量、可重复执行）';

    public function handle(GuideBuilder $builder): int
    {
        $lock = Cache::lock('ai-guide:build', 300);
        if (! $lock->get()) {
            $this->error('正在重建，请稍后再试');

            return self::FAILURE;
        }
        try {
            $s = $builder->build();
        } catch (\RuntimeException $e) {
            $this->error('重建失败：'.$e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
        $this->info(sprintf('重建完成：新增 %d，更新 %d，未变 %d，移除 %d，待人工确认 %d，配图 %d，语义数据 %d%s', $s['added'], $s['updated'], $s['unchanged'], $s['removed'], $s['conflicts'], $s['images'], $s['embedded'],
            $s['embed_missing'] > 0 ? "（还差 {$s['embed_missing']} 条，暂按关键词检索）" : ''));

        return self::SUCCESS;
    }
}
