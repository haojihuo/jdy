<?php

namespace Tests\Feature\SectionsKit;

use Illuminate\Support\HtmlString;

/**
 * S2 参考实现：区块/主题模板里的 `$h` 帮助对象。
 *
 * S1 的正式渲染器必须提供一个行为等价的对象（同名方法、同样的安全语义），
 * 本类只给 S2 自测与画廊生成使用。模板对 $h 的依赖只有下面这些方法：
 *
 *   url($link): ?string     站内/外链统一出口。仅允许 http(s)://、page:<key>、/站内路径、#锚点；其余（javascript:、data:、//host、含控制字符）一律 null
 *   isExternal($href): bool  http(s) 外链 → 模板加 target=_blank rel=noopener
 *   img($image): ?array      ['src'=>..,'srcset'=>?..,'width'=>?int,'height'=>?int]；image 可为字符串或 {src,srcset:[{url,w}],width,height}；非法协议 → null（模板显示占位块）
 *   media($url): ?string     视频等媒体地址，规则同 img 的 src
 *   rich($html): HtmlString  富文本：S1 已在保存时过滤，这里再过一遍白名单（幂等），模板只对它用 {!! !!}
 *   api($name): string       公开动态接口地址，目前只有 'lead'（留言提交）
 *   tel($phone): ?string     电话 → "tel:+数字"（只保留数字和 +）
 *   date($value, $fmt): string
 *   text($s, $max): string   截断（模板仍用 {{ }} 转义输出）
 */
class SiteRenderHelper
{
    public function __construct(private array $site)
    {
    }

    private function base(): string
    {
        $b = (string) ($this->site['base_url'] ?? '/');
        return rtrim($b, '/') . '/';
    }

    public function url($link): ?string
    {
        if (is_array($link)) {
            if (!empty($link['page'])) {
                $link = 'page:' . $link['page'];
            } elseif (!empty($link['url'])) {
                $link = $link['url'];
            } elseif (!empty($link['link'])) {
                $link = $link['link'];
            } else {
                return null;
            }
        }
        if (!is_string($link)) {
            return null;
        }
        $link = trim($link);
        if ($link === '' || strlen($link) > 2000 || preg_match('/[\x00-\x20\x7f"<>\\\\`]/', $link)) {
            return null;
        }
        if (preg_match('/^page:([a-z0-9][a-z0-9_-]{0,63})(#[A-Za-z0-9_-]{1,64})?$/', $link, $m)) {
            $path = $m[1] === 'home' ? '' : $m[1] . '/';
            return $this->base() . $path . ($m[2] ?? '');
        }
        if (preg_match('/^#[A-Za-z0-9_-]{1,64}$/', $link)) {
            return $link;
        }
        if (str_starts_with($link, '/') && !str_starts_with($link, '//')) {
            return $this->base() . ltrim($link, '/');
        }
        if (preg_match('#^https?://[^/?\#]+#i', $link) && filter_var($link, FILTER_VALIDATE_URL)) {
            return $link;
        }
        return null;
    }

    public function isExternal(?string $href): bool
    {
        return $href !== null && preg_match('#^https?://#i', $href) === 1;
    }

    public function media($src): ?string
    {
        if (!is_string($src) || $src === '') {
            return null;
        }
        if (str_starts_with($src, 'page:') || str_starts_with($src, '#')) {
            return null;
        }
        return $this->url($src);
    }

    public function img($image): ?array
    {
        $src = is_array($image) ? ($image['src'] ?? null) : $image;
        $src = $this->media($src);
        if ($src === null) {
            return null;
        }
        $out = ['src' => $src, 'srcset' => null, 'width' => null, 'height' => null];
        if (is_array($image)) {
            $parts = [];
            foreach (($image['srcset'] ?? []) as $c) {
                $u = $this->media($c['url'] ?? null);
                $w = (int) ($c['w'] ?? 0);
                if ($u !== null && $w > 0 && $w < 10000) {
                    $parts[] = $u . ' ' . $w . 'w';
                }
            }
            $out['srcset'] = $parts ? implode(', ', $parts) : null;
            $out['width'] = isset($image['width']) ? (int) $image['width'] : null;
            $out['height'] = isset($image['height']) ? (int) $image['height'] : null;
        }
        return $out;
    }

    public function rich($html): HtmlString
    {
        return new HtmlString(RichTextFilter::clean(is_string($html) ? $html : ''));
    }

    public function api(string $name): string
    {
        $api = $this->site['api'] ?? [];
        return (string) ($api[$name] ?? ('/site-api/' . $name));
    }

    public function tel($phone): ?string
    {
        if (!is_string($phone) || $phone === '') {
            return null;
        }
        $d = preg_replace('/[^0-9+]/', '', $phone);
        return $d === '' ? null : 'tel:' . $d;
    }

    public function date($value, string $fmt = 'Y-m-d'): string
    {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        $ts = is_int($value) ? $value : strtotime($value);
        return $ts ? date($fmt, $ts) : '';
    }

    public function text($s, int $max = 120): string
    {
        $s = is_scalar($s) ? (string) $s : '';
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }
}
