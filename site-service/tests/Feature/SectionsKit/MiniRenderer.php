<?php

namespace Tests\Feature\SectionsKit;

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;

/**
 * S2 最小本地渲染器（只在测试/画廊里用；S1 的正式渲染器按同一目录约定与上下文实现）。
 *
 * 视图命名空间：sections:: → resources/sections，themes:: → resources/themes，site-pages:: → resources/views/site-pages
 * 区块视图：sections::<type>.variants.<variant>，上下文 $props $items $section $site $page $theme $h
 * 主题骨架：themes::<theme>.layout，上下文 $site $page $theme $h $css $header $content $footer [$canonical $head_extra]
 */
class MiniRenderer
{
    private Factory $views;
    private string $res;

    /** 可替换 $h 的工厂（例如换成 S1 的 App\\Site\\Render\\RenderHelper 做联调），参数 = $site */
    public static ?\Closure $helperFactory = null;

    public static function helper(array $site): object
    {
        return self::$helperFactory ? (self::$helperFactory)($site) : new SiteRenderHelper($site);
    }

    public function __construct(string $resourcesRoot, string $cacheDir)
    {
        $this->res = rtrim($resourcesRoot, '/');
        @mkdir($cacheDir, 0777, true);
        $container = Container::getInstance() ?: new Container();
        $files = new Filesystem();
        $compiler = new BladeCompiler($files, $cacheDir);
        $resolver = new EngineResolver();
        $resolver->register('blade', fn () => new CompilerEngine($compiler, $files));
        $resolver->register('php', fn () => new PhpEngine($files));
        $finder = new FileViewFinder($files, [$this->res . '/views']);
        $finder->addNamespace('sections', $this->res . '/sections');
        $finder->addNamespace('themes', $this->res . '/themes');
        $finder->addNamespace('site-pages', $this->res . '/views/site-pages');
        $this->views = new Factory($resolver, $finder, new Dispatcher($container));
        $this->views->setContainer($container);
    }

    public function sectionTypes(): array
    {
        $out = [];
        foreach (glob($this->res . '/sections/*/schema.json') as $f) {
            $out[] = basename(dirname($f));
        }
        sort($out);
        return $out;
    }

    public function schema(string $type): array
    {
        return json_decode(file_get_contents($this->res . "/sections/$type/schema.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    public function fixture(string $type): array
    {
        return json_decode(file_get_contents($this->res . "/sections/$type/fixture.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    public function variants(string $type): array
    {
        return array_column($this->schema($type)['x-section']['variants'], 'key');
    }

    public function theme(string $key): array
    {
        return json_decode(file_get_contents($this->res . "/themes/$key/theme.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    public function themeKeys(): array
    {
        $out = [];
        foreach (glob($this->res . '/themes/*/theme.json') as $f) {
            $out[] = basename(dirname($f));
        }
        sort($out);
        return $out;
    }

    /** fixture 的 props 与指定变体的 variant_props 深合并 */
    public function fixtureProps(string $type, string $variant): array
    {
        $fx = $this->fixture($type);
        return array_replace_recursive($fx['props'] ?? [], $fx['variant_props'][$variant] ?? []);
    }

    public function fixtureItems(string $type): ?array
    {
        return $this->fixture($type)['items'] ?? null;
    }

    public function renderSection(string $type, string $variant, array $props, ?array $items, array $site, array $page, string $id = 's1'): string
    {
        if (!preg_match('/^[a-z0-9_]+$/', $type) || !in_array($variant, $this->variants($type), true)) {
            throw new \InvalidArgumentException("unknown section $type/$variant");
        }
        return $this->views->make("sections::$type.variants.$variant", [
            'props' => $props, 'items' => $items, 'site' => $site, 'page' => $page,
            'section' => ['id' => $id, 'type' => $type, 'variant' => $variant],
            'theme' => [], 'h' => self::helper($site),
        ])->render();
    }

    public function renderView(string $view, array $data, array $site): string
    {
        return $this->views->make($view, array_merge(['site' => $site, 'h' => self::helper($site), 'theme' => []], $data))->render();
    }

    /** 拼本页 CSS：主题 css 列表 + 用到的区块 style.css (+ 子页面 style.css) */
    public function css(string $theme, array $types, bool $subPage = false, bool $minify = true): string
    {
        $t = $this->theme($theme);
        $parts = [];
        foreach ($t['css'] as $rel) {
            $parts[] = file_get_contents($this->res . "/themes/$theme/" . $rel);
        }
        foreach (array_unique($types) as $type) {
            $parts[] = file_get_contents($this->res . "/sections/$type/style.css");
        }
        if ($subPage) {
            $parts[] = file_get_contents($this->res . '/views/site-pages/style.css');
        }
        $css = implode("\n", $parts);
        if ($minify) {
            $css = preg_replace('#/\*.*?\*/#s', '', $css);
            $css = preg_replace('/\s*\n\s*/', '', $css);
        }
        return $css;
    }

    public function renderLayout(string $theme, array $site, array $page, string $css, string $header, string $content, string $footer, array $extra = []): string
    {
        return $this->views->make("themes::$theme.layout", array_merge([
            'site' => $site, 'page' => $page, 'theme' => $this->theme($theme), 'h' => self::helper($site),
            'css' => $css, 'header' => $header, 'content' => $content, 'footer' => $footer,
        ], $extra))->render();
    }

    /**
     * 整页：$sections = [[type, variant, props, items?], ...]，nav 与 footer 进 header/footer 槽
     */
    public function renderPage(string $theme, array $site, array $page, array $sections, array $extra = []): string
    {
        $header = $content = $footer = '';
        $types = [];
        foreach ($sections as $i => $s) {
            [$type, $variant, $props] = $s;
            $items = $s[3] ?? null;
            $types[] = $type;
            $html = $this->renderSection($type, $variant, $props, $items, $site, $page, 's' . ($i + 1));
            if ($type === 'nav') {
                $header .= $html;
            } elseif ($type === 'footer') {
                $footer .= $html;
            } else {
                $content .= $html;
            }
        }
        $css = $this->css($theme, $types);
        return $this->renderLayout($theme, $site, $page, $css, $header, $content, $footer, $extra);
    }
}
