<?php

namespace App\Site\Render;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Config\ConfigValidator;
use App\Site\Config\Formats;
use App\Site\Models\Site;
use App\Site\Models\SiteAsset;

/**
 * 站点的 _assets/site.css、site.js 与静态图清单（S1-接口 §3.2 / §4.3）：
 *   site.css = S1 兜底 base.css + 主题 css[] + 用到的区块 style.css + 品牌覆盖（customizable.*.var）+ custom_css（url(asset:/static:) 换成相对地址）
 *   site.js  = S1 运行时 + 用到的区块 script.js（各包一层函数作用域）
 *   static   = 主题 static/ 与用到的区块 static/ 目录
 */
class AssetBundle
{
    public function __construct(
        private readonly SectionRegistry $sections,
        private readonly ThemeRegistry $themes,
    ) {}

    /** @return array{css: string, js: string, version: string, statics: array<string, string>} statics：相对 _assets/static/ 的路径 => 磁盘文件 */
    public function build(Site $site, array $config): array
    {
        $theme = $this->themes->get((string) ($config['theme'] ?? '')) ?? $this->themes->get($this->themes->defaultKey());
        $types = $this->usedTypes($config);
        $css = "/* jdy2 site {$site->id} */\n".(string) @file_get_contents(resource_path('site-runtime/base.css'))."\n";
        foreach ((array) ($theme['css'] ?? []) as $f) {
            $css .= '/* theme: '.basename($f)." */\n".(string) @file_get_contents($f)."\n";
        }
        $js = (string) @file_get_contents(resource_path('site-runtime/runtime.js'))."\n";
        $statics = [];
        if ($theme !== null) {
            $statics += $this->staticFiles($theme['dir'].'/static', 'themes/'.$theme['key']);
        }
        foreach ($types as $type) {
            $def = $this->sections->get($type);
            if ($def === null) {
                continue;
            }
            if ($def['style'] !== null) {
                $css .= "/* section: {$type} */\n".(string) @file_get_contents($def['style'])."\n";
            }
            if ($def['script'] !== null) {
                $js .= "/* section: {$type} */\n;(function(){\n".(string) @file_get_contents($def['script'])."\n})();\n";
            }
            $statics += $this->staticFiles($def['dir'].'/static', 'sections/'.$type);
        }
        // S2 子页面模板（横幅、面包屑、列表、详情）的样式
        $sub = resource_path('views/site-pages/style.css');
        if (is_file($sub)) {
            $css .= "/* site-pages */\n".(string) file_get_contents($sub)."\n";
        }
        // 品牌覆盖：theme.json customizable.{primary,accent,font}.var
        $brand = (array) ($config['brand'] ?? []);
        $vars = [];
        foreach (['primary', 'accent'] as $k) {
            $var = (string) ($theme['customizable'][$k]['var'] ?? ($k === 'primary' ? '--p' : '--a'));
            if (isset($brand[$k]) && Formats::color((string) $brand[$k]) && preg_match('/^--[a-z0-9-]{1,40}$/', $var) === 1) {
                $vars[] = $var.':'.$brand[$k];
            }
        }
        if (($brand['font'] ?? '') !== '') {
            $fontVar = (string) ($theme['customizable']['font']['var'] ?? '--hf');
            $stack = $brand['font'] === 'serif' ? '"Noto Serif SC","Songti SC",SimSun,serif' : '-apple-system,"PingFang SC","Microsoft YaHei",sans-serif';
            if (preg_match('/^--[a-z0-9-]{1,40}$/', $fontVar) === 1) {
                $vars[] = $fontVar.':'.$stack;
            }
        }
        if ($vars !== []) {
            $css .= "/* brand */\n:root{".implode(';', $vars)."}\n";
        }
        $custom = (string) ($config['custom_css'] ?? '');
        if ($custom !== '' && ConfigValidator::cssProblem($custom) === null) {
            $css .= "/* custom */\n".$this->rewriteCssUrls($site, $custom)."\n";
        }
        $version = substr(sha1($css."\0".$js), 0, 12);

        return ['css' => $css, 'js' => $js, 'version' => $version, 'statics' => $statics];
    }

    /** @return list<string> 配置里用到的区块类型（含 header / footer） */
    public function usedTypes(array $config): array
    {
        $types = [];
        foreach (['header', 'footer'] as $slot) {
            if (isset($config[$slot]['type'])) {
                $types[$config[$slot]['type']] = true;
            }
        }
        foreach ((array) ($config['pages'] ?? []) as $p) {
            foreach ((array) ($p['sections'] ?? []) as $s) {
                if (isset($s['type'])) {
                    $types[$s['type']] = true;
                }
            }
        }

        return array_keys($types);
    }

    /** @return array<string, string> */
    private function staticFiles(string $dir, string $prefix): array
    {
        $out = [];
        if (! is_dir($dir)) {
            return $out;
        }
        $real = realpath($dir);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if (! $f->isFile() || $f->isLink()) {
                continue;
            }
            $path = (string) realpath($f->getPathname());
            if ($real === false || ! str_starts_with($path, $real.DIRECTORY_SEPARATOR)) {
                continue;
            }
            if (preg_match('/\.(png|jpe?g|webp|gif|svg|woff2?|ico)$/i', $path) !== 1) {
                continue;
            }
            $rel = $prefix.'/'.str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($real) + 1));
            $out[$rel] = $path;
            if (count($out) >= 500) {
                break;
            }
        }

        return $out;
    }

    /** custom_css 在 _assets/site.css 里：url(asset:12) → url(../_media/x.webp)、url(static:themes/a/b.png) → url(static/themes/a/b.png) */
    private function rewriteCssUrls(Site $site, string $css): string
    {
        return (string) preg_replace_callback('/url\(\s*([\'"]?)(asset:\d+|static:[A-Za-z0-9_\-\/.]+)\1\s*\)/', function (array $m) use ($site): string {
            $ref = $m[2];
            if (str_starts_with($ref, 'asset:')) {
                $a = SiteAsset::query()->where('site_id', $site->id)->find((int) substr($ref, 6));

                return $a === null ? 'url("")' : 'url("../_media/'.rawurlencode(basename((string) $a->path)).'")';
            }

            return Formats::image($ref) ? 'url("static/'.substr($ref, 7).'")' : 'url("")';
        }, $css);
    }
}
