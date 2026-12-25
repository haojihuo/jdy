<?php

namespace App\SiteLibrary\Console;

use App\SiteLibrary\Import\LibraryStore;
use App\SiteLibrary\Models\LibraryItem;
use App\SiteLibrary\Models\LibrarySet;
use Illuminate\Console\Command;

/** 彻底删除（清占位图、版权有问题要撤的）：只删没有任何官网（含历史版本）在用的；在用的只报出来，不动。
 * 还有别的套装用着的图，要另加 --confirm-sets 才删：删了以后那几套就缺图，不会再出现在选择列表里。 */
class LibraryPurge extends Command
{
    use SelectsLibrary;

    protected $signature = 'site:library:purge {--style=* : 整个风格} {--id=* : 图片 id} {--set=* : 套装 id} {--force : 真的删（不写只列出）} {--confirm-sets : 图片还在别的套装里也删}';

    protected $description = '官网平台素材库：彻底删除没人用的素材（记录和文件）';

    public function handle(LibraryStore $store): int
    {
        $sel = $this->selection();
        if ($sel === null) {
            return self::FAILURE;
        }
        $force = (bool) $this->option('force');
        $confirmed = (bool) $this->option('confirm-sets');
        // 图片 id => 还在用它的套装（这次一起删的套装不算，已下架的也算：它还可能恢复）
        $inSets = [];
        foreach (LibrarySet::query()->whereNotIn('id', (clone $sel[1])->pluck('id')->all())->orderBy('id')->get(['id', 'items']) as $s) {
            foreach (array_unique($s->items) as $x) {
                $inSets[$x][] = $s->id;
            }
        }
        $del = $used = $shared = $files = 0;
        foreach ($sel[0]->orderBy('id')->get() as $item) {
            /** @var LibraryItem $item */
            if ($store->inUse($item->id)) {
                $used++;
                $this->warn("{$item->id}：还有官网在用，没有删（可以用 site:library:retire 下架）");

                continue;
            }
            if (($in = $inSets[$item->id] ?? []) !== []) {
                $msg = "{$item->id}：还有 ".count($in).' 套在用（'.implode('、', $in).'）';
                if (! $confirmed) {
                    $shared++;
                    $this->warn($msg.'，没有删。确定要删就加 --confirm-sets，删后这几套不再出现');

                    continue;
                }
                $this->warn($msg.'，已确认'.($force ? '删除' : '，加 --force 才删').'，这几套不再出现');
            }
            $del++;
            $files += $force ? $store->purge($item) : 0;
        }
        $sets = $force ? $sel[1]->delete() : $sel[1]->count();
        $this->info(($force ? '已删除' : '（只列出，加 --force 才删）会删除')."：图片 {$del} 张，套装 {$sets} 套，文件 {$files} 个；官网在用没删 {$used} 张，套装在用没删 {$shared} 张");

        return self::SUCCESS;
    }
}
