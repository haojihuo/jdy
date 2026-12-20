<?php

namespace App\SitePartnerKit\Render;

use App\Site\Config\HtmlSanitizer;
use App\SitePartnerKit\Template\TemplateRenderer;
use Closure;
use Illuminate\Support\HtmlString;

/**
 * 服务商区块一个变体 → HTML。外层 <section> 由平台写（模板永远在里面）。
 *
 * 帮助函数从 S1 渲染器给区块模板的变量里取：S1-接口 §4.1 的闭包（$url $img $srcset $rich $nl2br），
 * 也兼容 S2 自测用的 $h 帮助对象（url() / img() / rich()）；都没有时用本类的保守兜底（外链 / 锚点 / https 图片才放行）。
 */
final class KitSectionRenderer
{
    /**
     * @param  array{variants: array<string, array>}  $compiled  kit.compiled.json
     * @param  array<string, mixed>  $vars  S1 给区块变体模板的变量
     * @param  (callable(string): string)|null  $pkg  包内图片 images/x.png → 地址（缺省 = img('static:sections/<type>/images/x.png')）
     */
    /**
     * @param  bool  $withId  外层 section 是否带 id="sec-<id>"：S1 渲染器自己会在外面包 <div id="sec-<id>" class="sec-wrap">（S2 官方区块也不带 id），
     *                        所以经 Blade 桥接时不带，避免重复 id；Q2 自己的预览页没有那层包装，才带上。
     */
    public static function render(string $type, string $variant, array $compiled, array $vars, ?callable $pkg = null, bool $withId = false): string
    {
        $variants = (array) ($compiled['variants'] ?? []);
        if (! isset($variants[$variant])) {
            $variant = (string) array_key_first($variants);
        }
        $ast = $variants[$variant] ?? [];
        $helpers = self::helpers($vars);
        $helpers['pkg'] = $pkg ?? static fn (string $p): string => ($helpers['img'])('static:sections/'.$type.'/'.$p);

        $sec = is_array($vars['section'] ?? null) ? $vars['section'] : [];
        $id = preg_match('/^[a-z0-9][a-z0-9_-]{0,23}$/', (string) ($sec['id'] ?? '')) === 1 ? (string) $sec['id'] : 'k';
        $anchor = preg_match('/^[A-Za-z0-9_-]{1,40}$/', (string) ($sec['anchor'] ?? '')) === 1 ? (string) $sec['anchor'] : 'sec-'.$id;
        $site = is_array($vars['site'] ?? null) ? $vars['site'] : [];
        $info = is_array($site['info'] ?? null) ? $site['info'] : [];
        $theme = is_array($vars['theme'] ?? null) ? $vars['theme'] : [];
        $page = is_array($vars['page'] ?? null) ? $vars['page'] : [];
        $root = [
            'props' => is_array($vars['props'] ?? null) ? $vars['props'] : [],
            'items' => is_array($vars['items'] ?? null) ? array_values($vars['items']) : [],
            'total' => (int) ($vars['total'] ?? 0),
            'section' => ['id' => $id, 'type' => $type, 'variant' => $variant, 'anchor' => $anchor],
            'site' => [
                'name' => (string) ($site['name'] ?? ''),
                'logo' => is_string($site['logo'] ?? null) ? $site['logo'] : '',
                'info' => array_intersect_key($info, array_flip(['company', 'address', 'phone', 'email', 'icp', 'copyright'])),
            ],
            'theme' => ['key' => (string) ($theme['key'] ?? ''), 'dark' => (bool) ($theme['dark'] ?? false)],
            'page' => ['key' => (string) ($page['key'] ?? ''), 'title' => (string) ($page['title'] ?? ''), 'is_home' => (bool) ($page['is_home'] ?? (($page['key'] ?? '') === 'home'))],
            'mode' => in_array($vars['mode'] ?? null, ['publish', 'preview', 'gallery'], true) ? $vars['mode'] : 'publish',
        ];
        $inner = (new TemplateRenderer($helpers))->render($ast, $root);
        $e = static fn (string $s): string => TemplateRenderer::e($s);

        return '<section'.($withId ? ' id="'.$e($anchor).'"' : '').' class="sec sec-'.$e($type).' v-'.$e($variant).' jdy-kit" data-kit="'.$e($type).'">'.$inner.'</section>';
    }

    /** @return array<string, callable> */
    public static function helpers(array $vars): array
    {
        $h = is_object($vars['h'] ?? null) ? $vars['h'] : null;
        $str = static fn (mixed $v): string => is_string($v) ? $v : ($v instanceof HtmlString ? $v->toHtml() : '');

        $url = ($vars['url'] ?? null) instanceof Closure ? static fn (string $v): string => $str(($vars['url'])($v))
            : ($h !== null && method_exists($h, 'url') ? static fn (string $v): string => $str($h->url($v)) ?: '#' : [self::class, 'fallbackUrl']);
        $img = ($vars['img'] ?? null) instanceof Closure ? static fn (string $v): string => $str(($vars['img'])($v))
            : ($h !== null && method_exists($h, 'img') ? static function (string $v) use ($h): string {
                $r = $h->img($v);

                return is_array($r) ? (string) ($r['src'] ?? '') : (is_string($r) ? $r : '');
            } : [self::class, 'fallbackImg']);
        $srcset = ($vars['srcset'] ?? null) instanceof Closure ? static fn (string $v): string => $str(($vars['srcset'])($v))
            : ($h !== null && method_exists($h, 'img') ? static function (string $v) use ($h): string {
                $r = $h->img($v);

                return is_array($r) && is_string($r['srcset'] ?? null) ? $r['srcset'] : '';
            } : static fn (string $v): string => '');
        $rich = ($vars['rich'] ?? null) instanceof Closure ? static fn (string $v): string => $str(($vars['rich'])($v))
            : ($h !== null && method_exists($h, 'rich') ? static fn (string $v): string => $str($h->rich($v)) : [self::class, 'fallbackRich']);
        $nl2br = ($vars['nl2br'] ?? null) instanceof Closure ? static fn (string $v): string => $str(($vars['nl2br'])($v))
            : static fn (string $v): string => nl2br(TemplateRenderer::e($v), false);

        return ['url' => $url, 'img' => $img, 'srcset' => $srcset, 'rich' => $rich, 'nl2br' => $nl2br];
    }

    public static function fallbackUrl(string $v): string
    {
        $v = trim($v);
        if (preg_match('/^#[a-z0-9][a-z0-9_-]{0,23}$/', $v) === 1) {
            return '#sec-'.substr($v, 1);
        }
        if (preg_match('#^https?://[A-Za-z0-9.\-]+(?::\d{1,5})?(?:/[^\s"\'<>`\\\\]*)?$#', $v) === 1 || preg_match('/^(tel:[0-9+\-()]{3,30}|mailto:[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+)$/', $v) === 1) {
            return $v;
        }

        return '#';
    }

    public static function fallbackImg(string $v): string
    {
        $v = trim($v);

        return preg_match('#^https://[A-Za-z0-9.\-]+(?::\d{1,5})?/[^\s"\'<>`\\\\()]*$#', $v) === 1 ? $v : '';
    }

    public static function fallbackRich(string $v): string
    {
        return class_exists(HtmlSanitizer::class) ? HtmlSanitizer::clean($v, [self::class, 'fallbackUrl']) : TemplateRenderer::e(strip_tags($v));
    }
}
