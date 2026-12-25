<?php

namespace App\SiteLibrary\Import;

use App\Site\Publish\PublishFs;
use App\SiteLibrary\ColorFamily;
use App\SiteLibrary\HeroTone;
use App\SiteLibrary\LibraryCatalog;
use App\SiteLibrary\Models\LibraryItem;
use App\SiteLibrary\Models\LibrarySet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 写库：复制图片（文件名 = id-尺寸.内容哈希.webp，内容变了就是新文件名）→ 更新表。
 * 旧文件永远留着：已发布的静态页可能还指着它。
 */
class LibraryStore
{
    public function __construct(private readonly PublishFs $fs, private readonly LibraryCatalog $catalog) {}

    public function dir(): string
    {
        return $this->fs->root().'/'.config('site_library.dir');
    }

    /**
     * @param  array{style: string, title: string, items: list<array<string, mixed>>, sets: list<array<string, mixed>>}  $m  ManifestReader 校验通过的结果
     * @return array<string, int>
     */
    public function import(array $m, bool $sync, bool $relist, bool $dry): array
    {
        $n = ['new' => 0, 'changed' => 0, 'same' => 0, 'sets_new' => 0, 'sets_changed' => 0, 'sets_same' => 0, 'files' => 0, 'retired' => 0, 'sets_retired' => 0, 'still_retired' => 0];
        $files = [];
        foreach ($m['items'] as $it) {
            foreach ($it['images'] as $size => $f) {
                $files[$it['id']][$size] = ['file' => $it['id'].'-'.$size.'.'.$f['hash'].'.webp', 'bytes' => $f['bytes']];
                $to = $this->dir().'/'.$files[$it['id']][$size]['file'];
                if (is_file($to) && filesize($to) === $f['bytes']) {
                    continue;
                }
                $n['files']++;
                if (! $dry) {
                    // 复制的内容必须还是校验过的那份
                    $data = (string) file_get_contents($f['path']);
                    if (substr(hash('sha256', $data), 0, 16) !== $f['hash']) {
                        throw new RuntimeException($it['id'].'-'.$size.'：导入过程中图片被改动，请重新导入');
                    }
                    $this->fs->ensureRoot();
                    $this->fs->write($this->dir(), $files[$it['id']][$size]['file'], $data);
                }
            }
        }
        $run = function () use ($m, $files, $sync, $relist, $dry, &$n): void {
            $text = $colors = [];
            foreach ($m['items'] as $it) {
                $colors[$it['id']] = ColorFamily::tags($it['colors']);
                $text[$it['id']] = $it['text'];
                $row = LibraryItem::query()->find($it['id']) ?? new LibraryItem(['id' => $it['id'], 'status' => LibraryItem::LISTED]);
                $row->fill([
                    'style' => $m['style'], 'style_title' => $m['title'], 'name' => $it['name'], 'kind' => $it['kind'], 'text' => $it['text'], 'align' => $it['align'],
                    'overlay' => $it['overlay'], 'focus_y' => $it['focus_y'], 'colors' => $it['colors'], 'bg' => HeroTone::sample($it['images']['pc']['path'], $it['images']['m']['path'], $it['focus_y']), 'color_tags' => self::pack($colors[$it['id']]), 'industry_tags' => self::pack($it['industries']),
                    'alt' => $it['alt'], 'files' => $files[$it['id']] + self::sizes($row, $files[$it['id']]), 'source' => $it['source'], 'sort' => $it['sort'],
                ]);
                $this->save($row, $relist, $dry, $n, '');
            }
            foreach ($m['sets'] as $s) {
                $kinds = array_values(array_unique(array_map(static fn (string $id): string => $text[$id], $s['items'])));
                $row = LibrarySet::query()->find($s['id']) ?? new LibrarySet(['id' => $s['id'], 'status' => LibraryItem::LISTED]);
                $row->fill([
                    'style' => $m['style'], 'style_title' => $m['title'], 'name' => $s['name'], 'items' => $s['items'], 'text' => count($kinds) === 1 ? $kinds[0] : 'mixed',
                    'color_tags' => self::pack(array_values(array_unique(array_merge(...array_map(static fn (string $id): array => $colors[$id], $s['items']))))),
                    'industry_tags' => self::pack($s['industries']), 'height' => $s['height'], 'interval' => $s['interval'], 'sort' => $s['sort'],
                ]);
                $this->save($row, $relist, $dry, $n, 'sets_');
            }
            if ($sync) {
                foreach ([[LibraryItem::class, $m['items'], ''], [LibrarySet::class, $m['sets'], 'sets_']] as [$cls, $keep, $p]) {
                    $q = $cls::query()->where('style', $m['style'])->where('status', LibraryItem::LISTED)->whereNotIn('id', array_column($keep, 'id'));
                    $n[$p.'retired'] = $dry ? $q->count() : $q->update(['status' => LibraryItem::RETIRED]);
                }
            }
        };
        $dry ? $run() : DB::transaction($run);
        $this->catalog->forget();

        return $n;
    }

    /** 小尺寸（site:library-sizes 生成的）：对应的原图没换就留着，换了就丢掉等重新生成 */
    private static function sizes(LibraryItem $row, array $new): array
    {
        $old = $row->exists ? (array) $row->files : [];

        return array_filter(array_diff_key($old, ['pc' => 1, 'm' => 1, 'thumb' => 1]), static function (string $size) use ($old, $new): bool {
            $from = str_starts_with($size, 'pc') ? 'pc' : 'm';

            return ($old[$from]['file'] ?? null) === $new[$from]['file'];
        }, ARRAY_FILTER_USE_KEY);
    }

    /** @param array<string, int> $n */
    private function save(LibraryItem|LibrarySet $row, bool $relist, bool $dry, array &$n, string $p): void
    {
        if ($row->status === LibraryItem::RETIRED) {
            if ($relist) {
                $row->status = LibraryItem::LISTED;
            } else {
                $n['still_retired']++;
            }
        }
        $dirty = self::differs($row);
        $n[$p.(! $row->exists ? 'new' : ($dirty ? 'changed' : 'same'))]++;
        if (! $dry && (! $row->exists || $dirty)) {
            $row->save();
        }
    }

    /** MySQL 的 json 列会重排键的顺序，isDirty() 会把没变的也当成变了：这里按内容比，不看键的顺序 */
    private static function differs(LibraryItem|LibrarySet $row): bool
    {
        foreach (array_keys($row->getDirty()) as $k) {
            $a = $row->getAttribute($k);
            $b = $row->getOriginal($k);
            if (is_array($a) && is_array($b) ? $a != $b : $a !== $b) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $tags */
    private static function pack(array $tags): string
    {
        return '|'.implode('|', $tags).($tags !== [] ? '|' : '');
    }

    /**
     * 上架 / 下架。套装里有图片下架，那套也不再出现在列表里（接口按图片状态判断，不改套装自己的状态）。
     *
     * @return array{items: int, sets: int}
     */
    public function setStatus(Builder $items, Builder $sets, string $status): array
    {
        return ['items' => $items->where('status', '!=', $status)->update(['status' => $status]), 'sets' => $sets->where('status', '!=', $status)->update(['status' => $status])];
    }

    /** 还有没有官网（草稿或任何一个历史版本）在用 */
    public function inUse(string $id): bool
    {
        $like = '%"lib:'.$id.'"%';

        return DB::table('site_versions')->where('config', 'like', $like)->exists()
            || DB::table('site_pages')->where('sections', 'like', $like)->orWhere('seo', 'like', $like)->exists()
            || DB::table('sites')->where('settings', 'like', $like)->exists();
    }

    public function purge(LibraryItem $item): int
    {
        $n = 0;
        foreach (glob($this->dir().'/'.$item->id.'-{pc,m,thumb,pc1280,m720,m480}.*.webp', GLOB_BRACE) ?: [] as $f) {
            if (preg_match('/^'.preg_quote($item->id, '/').'-(pc|m|thumb|pc1280|m720|m480)\.[a-f0-9]{16}\.webp$/', basename($f)) === 1) {
                $this->fs->remove($f);
                $n++;
            }
        }
        $item->delete();
        $this->catalog->forget();

        return $n;
    }
}
