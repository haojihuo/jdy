<?php

namespace App\SiteLibrary\Console;

use App\SiteLibrary\Import\LibraryStore;
use App\SiteLibrary\Models\LibraryItem;
use Illuminate\Console\Command;

class LibraryRetire extends Command
{
    use SelectsLibrary;

    protected $signature = 'site:library:retire {--style=* : 整个风格} {--id=* : 图片 id} {--set=* : 套装 id（只动套装，不动里面的图）}';

    protected $description = '官网平台素材库：下架（不再出现在选择列表；已经用上的官网照常显示）';

    public function handle(LibraryStore $store): int
    {
        $sel = $this->selection();
        if ($sel === null) {
            return self::FAILURE;
        }
        $n = $store->setStatus($sel[0], $sel[1], LibraryItem::RETIRED);
        $this->info("已下架：图片 {$n['items']} 张，套装 {$n['sets']} 套");

        return self::SUCCESS;
    }
}
