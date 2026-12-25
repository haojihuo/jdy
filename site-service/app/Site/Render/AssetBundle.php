<?php

namespace App\Site\Render;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Config\ConfigValidator;
use App\Site\Config\Formats;
use App\Site\Models\Site;
use App\Site\Models\SiteAsset;
use App\SiteLibrary\LibraryCatalog;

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
            if ($def['style'] !== null && ! isset($theme['sections'][$type])) {   // 模板换了版式的区块，样式在模板自己的 css 里
                $css .= "/* section: {$type} */\n".(string) @file_get_contents($def['style'])."\n";
            }
            if ($def['script'] !== null) {
                $js .= "/* section: {$type} */\n;(function(){\n".(string) @file_get_contents($def['script'])."\n})();\n";
            }
            $statics += $this->staticFiles($def['dir'].'/static', 'sections/'.$type);
        }
        if (! empty($theme['motion'])) {
            $js .= "/* motion */\n".self::motion()."\n";
        }
        // S2 子页面模板（横幅、面包屑、列表、详情）的样式
        $sub = resource_path('views/site-pages/style.css');
        if (is_file($sub)) {
            $css .= "/* site-pages */\n".(string) file_get_contents($sub)."\n";
        }
        // 平台素材 / 深色字的补充样式：只有用到的官网才带，没用到的 site.css 一字不变
        if (LibraryCatalog::used($config)) {
            $css .= "/* library */\n".(string) @file_get_contents(resource_path('site-runtime/library.css'))."\n";
        }
        // 品牌覆盖：theme.json customizable.{primary,accent,font}.var
        $brand = (array) ($config['brand'] ?? []);
        $vars = [];
        foreach (['primary', 'accent'] as $k) {
            $var = (string) ($theme['customizable'][$k]['var'] ?? ($k === 'primary' ? '--p' : '--a'));
            if (isset($brand[$k]) && Formats::color((string) $brand[$k]) && preg_match('/^--[a-z0-9-]{1,40}$/', $var) === 1) {
                $vars[] = $var.':'.$brand[$k];
                // 新模板：客户换了颜色，压在它上面的字、拿它当文字用的地方跟着算，浅黄底上不会还是白字（旧主题不变）
                if (! empty($theme['template'])) {
                    [$on, $text] = Contrast::pair((string) $brand[$k], (string) ($theme['tokens']['--bg'] ?? '#fff'));
                    $vars[] = ($k === 'primary' ? '--on-p:' : '--on-a:').$on.($k === 'primary' ? ';--pt:' : ';--ac:').$text;
                }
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
        $version = self::version($css, $js);

        return ['css' => $css, 'js' => $js, 'version' => $version, 'statics' => $statics];
    }

    /**
     * ?v= 后面的版本串：只由文件内容决定。浏览器会把带 ?v= 的样式、脚本长期留着，所以同一个版本串永远只能对应同一份内容。
     * 前缀 2：以前自动更新时可能写过「新版本串配旧文件」的页面，换个算法就不会再用到那些串。
     */
    public static function version(string $css, string $js): string
    {
        return substr(sha1("2\0".$css."\0".$js), 0, 12);
    }

    /** 官网模板的动效脚本（平台自写一份，模板目录里不放脚本） */
    public static function motion(): string
    {
        return (string) @file_get_contents(resource_path('themes/_kit/motion.js'));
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
