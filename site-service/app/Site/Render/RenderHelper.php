<?php

namespace App\Site\Render;

use App\Site\Config\Formats;
use App\Site\Config\HtmlSanitizer;
use App\Site\Models\SiteAsset;
use App\SiteLibrary\LibraryCatalog;
use Illuminate\Support\HtmlString;

/**
 * 模板里的 `$h` 帮助对象（S2 tests/Feature/SectionsKit/SiteRenderHelper.php 的正式实现，方法同名、安全语义相同）。
 * 区别：站内地址一律是**相对地址**（按当前页目录深度加 ../），asset: / static: 引用在这里解析成真实文件地址。
 */
class RenderHelper
{
    /**
     * @param  string  $prefix  当前页到站点根的相对前缀：'./' 或 '../../'
     * @param  array<string, string>  $pages  page_key => path
     * @param  array<int, SiteAsset>  $assets
     * @param  array<string, string>  $api  lead / visit / items 的地址
     */
    public function __construct(
        private readonly string $prefix,
        private readonly array $pages,
        private readonly array $assets,
        private readonly array $api,
        private readonly ?LibraryCatalog $library = null,
    ) {}

    public function prefix(): string
    {
        return $this->prefix;
    }

    /** 站内 / 外链统一出口；非法 → null */
    public function url(mixed $link): ?string
    {
        if (is_array($link)) {
            if (! empty($link['page']) && is_string($link['page'])) {
                $link = 'page:'.$link['page'];
            } elseif (! empty($link['link'])) {
                $link = $link['link'];
            } elseif (! empty($link['url'])) {
                $link = $link['url'];
            } else {
                return null;
            }
        }
        if (! is_string($link)) {
            return null;
        }
        $link = trim($link);
        if (str_starts_with($link, 'asset:')) {
            return $this->media($link);   // 素材库里的文件（下载区块）
        }
        if ($link === '' || strlen($link) > 2000 || preg_match('/[\x00-\x20\x7f"<>\\\\`\']/', $link) === 1) {
            return null;
        }
        if (preg_match('/^page:([a-z0-9][a-z0-9_-]{0,63})(?:#([A-Za-z0-9_-]{1,64}))?$/', $link, $m) === 1) {
            if (! array_key_exists($m[1], $this->pages)) {
                return null;
            }
            $path = $this->pages[$m[1]];
            $u = $path === '' ? $this->prefix : $this->prefix.$path.'/';

            return isset($m[2]) && $m[2] !== '' ? $u.'#sec-'.$m[2] : $u;
        }
        if (preg_match('/^#([A-Za-z0-9_-]{1,64})$/', $link, $m) === 1) {
            return str_starts_with($m[1], 'sec-') ? $link : '#sec-'.$m[1];
        }
        // 渲染器自己算好的相对地址（导航、详情页）
        if (preg_match('#^(\./|(\.\./)+)[A-Za-z0-9_\-/.%]*(\#[A-Za-z0-9_-]{1,64})?$#', $link) === 1 && ! str_contains(substr($link, strspn($link, './')), '..')) {
            return $link;
        }
        if (str_starts_with($link, '/') && ! str_starts_with($link, '//')) {
            return str_contains($link, '..') ? null : $this->prefix.ltrim($link, '/');
        }
        if (preg_match('/^(tel|mailto):/', $link) === 1) {
            return Formats::link($link) ? $link : null;
        }
        if (Formats::httpUrl($link)) {
            return $link;
        }

        return null;
    }

    public function isExternal(?string $href): bool
    {
        return $href !== null && preg_match('#^https?://#i', $href) === 1;
    }

    /** 视频等媒体：asset: / static: / https / 站内 */
    public function media(mixed $src): ?string
    {
        if (! is_string($src) || trim($src) === '') {
            return null;
        }
        $src = trim($src);
        if (str_starts_with($src, 'asset:')) {
            $a = $this->assets[(int) substr($src, 6)] ?? null;

            return $a !== null ? $this->prefix.'_media/'.rawurlencode(basename((string) $a->path)) : null;
        }
        if (str_starts_with($src, 'static:')) {
            return Formats::image($src) || Formats::check('media', $src) ? $this->prefix.'_assets/static/'.substr($src, 7) : null;
        }
        if (str_starts_with($src, 'page:') || str_starts_with($src, '#') || preg_match('/^(tel|mailto):/', $src) === 1) {
            return null;
        }

        return $this->url($src);
    }

    /**
     * 平台素材（lib:<id>）另外带：mobile（手机版图地址）、text（light 白字 / dark 深色字）、focus_y（电脑端横幅上下取景，0–100）、bg（底色）；其余来源没有这几个键。
     *
     * @return array{src: string, srcset: ?string, width: ?int, height: ?int, mobile?: ?string, text?: string, focus_y?: int, bg?: array{pc: string, m: string}}|null
     */
    public function img(mixed $image, ?int $width = null): ?array
    {
        $ref = is_array($image) ? ($image['src'] ?? null) : $image;
        if (is_string($ref) && str_starts_with(trim($ref), 'lib:')) {
            $item = $this->library?->byRef($ref);
            $src = $item !== null ? $this->library->url($item, $width !== null && $width <= 480 ? 'thumb' : 'pc') : null;

            return $src === null ? null : ['src' => $src, 'srcset' => null, 'width' => null, 'height' => null, 'mobile' => $this->library->url($item, 'm'), 'text' => $item->text, 'focus_y' => max(0, min(100, $item->focus_y ?? 50)), 'bg' => $item->bg ?? ['pc' => $item->colors[0], 'm' => $item->colors[0]],
                'sets' => $this->library->srcsets($item)];   // 新模板按尺寸取图用；旧版式不读
        }
        if (is_string($ref) && str_starts_with(trim($ref), 'asset:')) {
            $a = $this->assets[(int) substr(trim($ref), 6)] ?? null;
            if ($a === null) {
                return null;
            }
            $file = basename((string) $a->path);
            $set = [];
            $variants = is_array($a->variants) ? $a->variants : [];
            ksort($variants, SORT_NUMERIC);
            foreach ($variants as $w => $path) {
                $set[] = $this->prefix.'_media/'.rawurlencode(basename((string) $path)).' '.(int) $w.'w';
                if ($width !== null && (int) $w >= $width && $file === basename((string) $a->path)) {
                    $file = basename((string) $path);
                }
            }
            if ($set !== [] && $a->width) {
                $set[] = $this->prefix.'_media/'.rawurlencode(basename((string) $a->path)).' '.(int) $a->width.'w';
            }

            return [
                'src' => $this->prefix.'_media/'.rawurlencode($file),
                'srcset' => $set !== [] ? implode(', ', $set) : null,
                'width' => $a->width ? (int) $a->width : null,
                'height' => $a->height ? (int) $a->height : null,
            ];
        }
        $src = $this->media($ref);
        if ($src === null) {
            return null;
        }
        $out = ['src' => $src, 'srcset' => null, 'width' => null, 'height' => null];
        if (is_array($image)) {
            $parts = [];
            foreach ((array) ($image['srcset'] ?? []) as $c) {
                $u = $this->media(is_array($c) ? ($c['url'] ?? null) : null);
                $w = is_array($c) ? (int) ($c['w'] ?? 0) : 0;
                if ($u !== null && $w > 0 && $w < 10000) {
                    $parts[] = $u.' '.$w.'w';
                }
            }
            $out['srcset'] = $parts !== [] ? implode(', ', $parts) : null;
            $out['width'] = isset($image['width']) ? (int) $image['width'] : null;
            $out['height'] = isset($image['height']) ? (int) $image['height'] : null;
        }

        return $out;
    }

    public function rich(mixed $html): HtmlString
    {
        return new HtmlString(is_string($html) ? HtmlSanitizer::clean($html, fn (string $href): ?string => $this->url($href)) : '');
    }

    public function api(string $name): string
    {
        return (string) ($this->api[$name] ?? '#');
    }

    public function tel(mixed $phone): ?string
    {
        if (! is_string($phone) || $phone === '') {
            return null;
        }
        $d = (string) preg_replace('/[^0-9+]/', '', $phone);

        return $d === '' ? null : 'tel:'.$d;
    }

    public function date(mixed $value, string $fmt = 'Y-m-d'): string
    {
        if (! is_string($value) && ! is_int($value)) {
            return '';
        }
        $ts = is_int($value) ? $value : strtotime($value);

        return $ts ? date($fmt, $ts) : '';
    }

    /**
     * 导航装不装得下（按字数估，一个汉字算 1，字母数字算 0.55）：ln 公司名长、ln2 更长；mn 菜单多、mn2 更多。
     * 公用导航把它加在 <header> 的 class 上，样式在 themes/_kit/kit.css
     */
    public function navFit(mixed $name, mixed $nav): string
    {
        $w = static fn (mixed $s): float => is_string($s) ? mb_strlen($s) - .45 * strlen((string) preg_replace('/[^\x20-\x7e]/', '', $s)) : 0;
        $n = $w($name);
        $m = 0;
        foreach (array_slice(is_array($nav) ? $nav : [], 0, 10) as $it) {
            $m += $w(is_array($it) ? ($it['title'] ?? '') : '') + 2;
        }
        $mn = $m > 42 || $m + min($n, 12) > 46;
        $c = is_array($nav) ? min(count($nav), 10) : 0;

        // 折成两排时上下对齐：10 项每排 5 个，8 项每排 4 个（mc4），6 项每排 3 个（mc3）
        return implode(' ', array_keys(array_filter(['ln' => $n > 8, 'ln2' => $n > 20, 'mn' => $mn, 'mn2' => $m > 60, 'mc4' => $m > 60 && $c > 6 && $c <= 8, 'mc3' => $m > 60 && $c <= 6])));
    }

    public function text(mixed $s, int $max = 120): string
    {
        $s = is_scalar($s) ? (string) $s : '';

        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1).'…' : $s;
    }
}
