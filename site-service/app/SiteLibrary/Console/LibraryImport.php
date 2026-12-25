<?php

namespace App\SiteLibrary\Console;

use App\SiteLibrary\Import\LibraryStore;
use App\SiteLibrary\Import\ManifestReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** 导入平台素材。可重复执行：内容没变的不动；一个目录有任何错误就整个不导入。 */
class LibraryImport extends Command
{
    protected $signature = 'site:library:import {dir* : 风格目录（里面有 manifest.json 和 img/），可以写多个}
        {--dry-run : 只检查，不写任何东西}
        {--sync : 本风格里清单没有的旧素材一并下架}
        {--relist : 清单里有、之前下架过的重新上架}';

    protected $description = '官网平台素材库：校验并导入风格目录';

    public function handle(ManifestReader $reader, LibraryStore $store): int
    {
        $lock = Cache::lock('site_library:import', 3600);
        if (! $lock->get()) {
            $this->error('另一个导入正在进行');

            return self::FAILURE;
        }
        $failed = 0;
        try {
            foreach ((array) $this->argument('dir') as $dir) {
                $m = $reader->read((string) $dir);
                $name = $m['style'] !== '' ? $m['style'] : (string) $dir;
                foreach (array_slice($m['warnings'], 0, 20) as $w) {
                    $this->warn("[{$name}] 提醒：{$w}");
                }
                if ($m['errors'] !== []) {
                    $failed++;
                    foreach (array_slice($m['errors'], 0, 50) as $e) {
                        $this->error("[{$name}] {$e}");
                    }
                    $this->error("[{$name}] 共 ".count($m['errors']).' 处错误，整个目录没有导入');

                    continue;
                }
                try {
                    $n = $store->import($m, (bool) $this->option('sync'), (bool) $this->option('relist'), (bool) $this->option('dry-run'));
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("[{$name}] 导入失败：".$e->getMessage());

                    continue;
                }
                $this->info(sprintf(
                    '%s[%s] 图片：新增 %d，更新 %d，没变 %d，下架 %d；套装：新增 %d，更新 %d，没变 %d，下架 %d；写图片文件 %d 个；仍处于下架状态 %d',
                    $this->option('dry-run') ? '（只检查）' : '', $name, $n['new'], $n['changed'], $n['same'], $n['retired'],
                    $n['sets_new'], $n['sets_changed'], $n['sets_same'], $n['sets_retired'], $n['files'], $n['still_retired'],
                ));
            }
        } finally {
            $lock->release();
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
