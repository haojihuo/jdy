<?php

namespace App\SiteLibrary\Console;

use App\SiteLibrary\Models\LibraryItem;
use App\SiteLibrary\Models\LibrarySet;
use Illuminate\Console\Command;

class LibraryList extends Command
{
    protected $signature = 'site:library:list';

    protected $description = '官网平台素材库：各风格的数量';

    public function handle(): int
    {
        $rows = [];
        foreach ([[LibraryItem::class, 0], [LibrarySet::class, 1]] as [$cls, $i]) {
            foreach ($cls::query()->selectRaw('style, status, count(*) as n')->groupBy('style', 'status')->toBase()->get() as $r) {
                $rows[$r->style] ??= [$r->style, 0, 0, 0, 0];
                $rows[$r->style][1 + $i * 2 + ($r->status === LibraryItem::LISTED ? 0 : 1)] = (int) $r->n;
            }
        }
        ksort($rows);
        $this->table(['风格', '图片', '图片（下架）', '套装', '套装（下架）'], array_values($rows));

        return self::SUCCESS;
    }
}
