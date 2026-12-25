<?php

namespace App\SiteLibrary;

use App\SiteLibrary\Models\LibraryItem;
use App\SiteLibrary\Models\LibrarySet;

/**
 * 起稿方案的首屏没有图 → 配一套平台轮播（开关 site_library.autofill，默认关）。
 * 只动首页的 hero（轮播 / 单图），只在一张图都没有时动；文字、按钮、张数一律不改。同一家公司、同一轮结果固定，三套方案尽量配不同的。
 */
class HeroAutofill
{
    /** 起稿行业键 → 素材行业词 */
    private const KEYS = ['safety' => '安全', 'manufacturing' => '制造'];

    public function enabled(): bool
    {
        return (bool) config('site_library.autofill', false);
    }

    /**
     * @param  list<array<string, mixed>>  $configs
     * @param  array<string, mixed>  $input  DraftInput::normalize() 的结果
     * @return array{0: list<array<string, mixed>>, 1: int} 新的配置、改了几份
     */
    public function fill(array $configs, array $input): array
    {
        if (! $this->enabled()) {
            return [$configs, 0];
        }
        $pool = $this->candidates($input);
        if ($pool === []) {
            return [$configs, 0];
        }
        $seed = hexdec(substr(sha1(($input['company'] ?? '').'|'.($input['round'] ?? 1)), 0, 7));
        $used = $usedItems = [];
        $n = 0;
        foreach ($configs as $i => $c) {
            $spot = $this->spot($c);
            if ($spot === null) {
                continue;
            }
            // 深色主题先挑白字的图；没有再放宽。已经给别的方案用过的先不选；一张图可以在两套里，和用过的套装共用图的也先不选
            $dark = ($c['theme'] ?? '') === 'tech-dark';
            $list = $dark ? (array_values(array_filter($pool, static fn (LibrarySet $s): bool => $s->text === 'light')) ?: $pool) : $pool;
            $list = array_values(array_filter($list, static fn (LibrarySet $s): bool => ! isset($used[$s->id]))) ?: $list;
            $list = array_values(array_filter($list, static fn (LibrarySet $s): bool => array_intersect($s->items, $usedItems) === [])) ?: $list;
            $set = $list[($seed + $i * 7) % count($list)];
            $items = LibraryItem::query()->whereIn('id', $set->items)->where('status', LibraryItem::LISTED)->get()->keyBy('id');
            if (count($items) !== count($set->items)) {
                continue;
            }
            $used[$set->id] = true;
            $usedItems = array_merge($usedItems, $set->items);
            [$p, $s] = $spot;
            $props = $c['pages'][$p]['sections'][$s]['props'];
            $overlay = 0;
            foreach ($props['slides'] as $k => $slide) {
                $item = $items[$set->items[$k % count($set->items)]];
                $props['slides'][$k]['image'] = 'lib:'.$item->id;
                $props['slides'][$k]['image_alt'] = $item->alt;
                $overlay = max($overlay, $item->overlay);
            }
            $props['overlay'] = $overlay;
            $props['interval'] = $set->interval;
            $props['align'] = $items[$set->items[0]]->align;
            $configs[$i]['pages'][$p]['sections'][$s]['props'] = $props;
            $n++;
        }

        return [$configs, $n];
    }

    /** 首页第一个可见 hero 的位置；有任何一张图、或是视频变体 → null */
    private function spot(array $c): ?array
    {
        foreach ((array) ($c['pages'] ?? []) as $p => $page) {
            if (($page['key'] ?? '') !== 'home') {
                continue;
            }
            foreach ((array) ($page['sections'] ?? []) as $s => $sec) {
                if (($sec['type'] ?? '') !== 'hero' || ! ($sec['visible'] ?? true)) {
                    continue;
                }
                $slides = $sec['props']['slides'] ?? null;
                if (($sec['variant'] ?? 'carousel') === 'video' || ! is_array($slides) || $slides === []) {
                    return null;
                }
                foreach ($slides as $slide) {
                    if (! is_array($slide) || ($slide['image'] ?? '') !== '') {
                        return null;
                    }
                }

                return [$p, $s];
            }
        }

        return null;
    }

    /** @return list<LibrarySet> */
    private function candidates(array $input): array
    {
        $words = [];
        if (isset(self::KEYS[$input['industry'] ?? ''])) {
            $words[] = self::KEYS[$input['industry']];
        }
        $said = ($input['industry_text'] ?? '').($input['industry_name'] ?? '').($input['business'] ?? '');
        foreach ((array) config('site_library.industries') as $w) {
            if ($w !== '通用' && mb_strpos($said, $w) !== false) {
                $words[] = $w;
            }
        }
        $words[] = '通用';
        foreach (array_unique($words) as $w) {
            $got = LibrarySet::query()->where('status', LibraryItem::LISTED)->where('industry_tags', 'like', '%|'.$w.'|%')->orderBy('id')->get()
                ->filter(static fn (LibrarySet $s): bool => LibraryItem::query()->whereIn('id', $s->items)->where('status', LibraryItem::LISTED)->count() === count($s->items))
                ->values()->all();
            if ($got !== []) {
                return $got;
            }
        }

        return [];
    }
}
