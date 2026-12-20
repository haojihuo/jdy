<?php

namespace App\SitePartnerKit\Render;

use App\Site\Catalog\ThemeRegistry;
use App\SitePartnerKit\Package\ImageSniffer;
use App\SitePartnerKit\Package\KitBuild;
use App\SitePartnerKit\Template\KitRenderBudget;
use App\SitePartnerKit\Template\TemplateRenderer;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 预览（工作台实时预览、Q1 审核页、J3 自动检查「渲染成功」）：fixture × 官方主题 → 一份完整单页 HTML，样式 / 行为脚本 / 包内图片全部内联。
 *
 * 只能放进 <iframe sandbox="allow-scripts" srcdoc="…">（不加 allow-same-origin）：不透明源，拿不到平台 cookie / localStorage。
 * 页面里唯一的脚本是平台 kit.js；服务商内容全部经过 TemplateRenderer 转义。
 *
 * 外框用本类自己的最小骨架（官方主题的 CSS + 一个页面容器），不依赖 S1 渲染器的发布流程，所以 S1 / S2 改动不会让预览失效；
 * 真实站点里的样子由 S1 渲染器负责（同一份 kit.compiled.json + style.css）。
 */
final class KitPreview
{
    public const MAX_HTML = 6 * 1024 * 1024;

    /**
     * @param  KitBuild  $b  以 target=preview 构建（CSS 里的包内图片已是 data URI）
     * @param  string  $theme  官方主题键（区块包）；主题包忽略（用包自己的 base + tokens + style）
     */
    public static function render(KitBuild $b, string $theme = 'steady-blue'): string
    {
        if ($b->manifest === null || $b->css === null) {
            throw new \RuntimeException('kit build not valid');
        }

        return $b->kind === 'theme' ? self::theme($b) : self::section($b, $theme);
    }

    /**
     * J3 自动检查：每套主题都渲染一次，记成功 / 失败。
     *
     * @return array<string, array{ok: bool, bytes?: int, ms?: int, error?: string}>
     */
    public static function check(KitBuild $b): array
    {
        $themes = $b->kind === 'theme' ? [(string) $b->installedKey()] : (array) ($b->manifest['themes'] ?? []);
        $out = [];
        foreach ($themes as $t) {
            $t0 = microtime(true);
            try {
                $html = $b->kind === 'theme' ? self::theme($b) : self::section($b, $t);
                $out[$t] = ['ok' => true, 'bytes' => strlen($html), 'ms' => (int) round((microtime(true) - $t0) * 1000)];
            } catch (KitRenderBudget $e) {
                $out[$t] = ['ok' => false, 'code' => 'RENDER_BUDGET', 'error' => $e->getMessage()];
            } catch (Throwable $e) {
                Log::info('site_kit.preview_failed', ['key' => $b->key, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                $out[$t] = ['ok' => false, 'code' => 'RENDER_FAILED', 'error' => '渲染失败'];
            }
        }

        return $out;
    }

    private static function section(KitBuild $b, string $theme): string
    {
        $type = $b->installedKey();
        $images = self::imageMap($b);
        $img = static function (string $v) use ($images, $type): string {
            $v = trim($v);
            $prefix = 'static:sections/'.$type.'/';
            if (str_starts_with($v, $prefix) && isset($images[substr($v, strlen($prefix))])) {
                return $images[substr($v, strlen($prefix))];
            }

            return KitSectionRenderer::fallbackImg($v);
        };
        $vars = [
            'img' => \Closure::fromCallable($img),
            'url' => \Closure::fromCallable([KitSectionRenderer::class, 'fallbackUrl']),
            'srcset' => static fn (string $v): string => '',
            'rich' => \Closure::fromCallable([KitSectionRenderer::class, 'fallbackRich']),
            'props' => (array) ($b->fixture['props'] ?? []),
            'items' => $b->manifest['collection'] ? (array) ($b->fixture['items'] ?? []) : [],
            'total' => count((array) ($b->fixture['items'] ?? [])),
            'site' => ['name' => '示例企业', 'info' => ['company' => '示例企业有限公司', 'phone' => '022-0000 0000', 'email' => 'demo@example.com', 'address' => '示例路 1 号']],
            'theme' => ['key' => $theme, 'dark' => $theme === 'tech-dark'],
            'page' => ['key' => 'home', 'title' => '预览', 'is_home' => true],
            'mode' => 'preview',
        ];
        $compiled = ['type' => $type, 'variants' => array_map(static fn (array $t): array => $t['ast'], $b->templates)];
        $body = '';
        foreach ($b->manifest['variants'] as $i => $v) {
            $vars['section'] = ['id' => 'k'.($i + 1), 'anchor' => 'sec-k'.($i + 1)];
            $body .= '<div class="jdy-kit-variant" data-variant="'.TemplateRenderer::e($v['key']).'">'
                .KitSectionRenderer::render($type, $v['key'], $compiled, $vars, static fn (string $p): string => $images[$p] ?? '', true)
                .'</div>';
        }

        return self::page(self::officialCss($theme), (string) $b->css, $body, $theme, $b->behaviors !== []);
    }

    private static function theme(KitBuild $b): string
    {
        $m = $b->manifest;
        $tokens = '';
        foreach ((array) $m['tokens'] as $k => $v) {
            $tokens .= $k.':'.$v.';';
        }
        $css = self::officialCss((string) $m['base']).($tokens !== '' ? ':root{'.$tokens.'}' : '');
        $name = TemplateRenderer::e((string) $m['name']);
        // 平台写死的示例页（只用通用元素和官方基础 class，展示配色、字体、圆角、按钮、卡片）
        $body = '<header class="jdy-kit-demo-nav" style="display:flex;align-items:center;justify-content:space-between;padding:16px 24px;background:var(--bg,#fff);border-bottom:1px solid rgba(0,0,0,.08)"><strong style="color:var(--p)">示例企业</strong><nav style="display:flex;gap:20px"><a href="#a">首页</a><a href="#a">业务范围</a><a href="#a">经典案例</a><a href="#a">联系我们</a></nav></header>'
            .'<section class="sec" style="padding:72px 24px;background:var(--p);color:#fff;text-align:center"><h2 style="font-family:var(--hf,inherit);font-size:36px;margin:0 0 12px">'.$name.' · 主题预览</h2><p style="opacity:.85">专业服务 值得信赖</p><a class="btn" href="#a" style="display:inline-block;margin-top:16px;padding:10px 24px;background:var(--a);color:#fff;border-radius:var(--r,4px);text-decoration:none">立即咨询</a></section>'
            .'<section class="sec" style="padding:56px 24px;background:var(--bg2,#f6f7f9)"><h2 style="text-align:center;font-family:var(--hf,inherit);color:var(--tx,#222)">业务范围</h2><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:20px;max-width:1100px;margin:24px auto 0">'
            .str_repeat('<div style="background:var(--bg,#fff);border-radius:var(--r,4px);padding:24px;box-shadow:0 2px 10px rgba(0,0,0,.06)"><h3 style="color:var(--p);margin:0 0 8px">服务项目</h3><p style="color:var(--tx2,#666);margin:0">这里是一段示例文字，用来查看正文颜色与行距。</p></div>', 3)
            .'</div></section>'
            .'<footer style="padding:32px 24px;background:var(--pd,#123);color:rgba(255,255,255,.8);text-align:center">© 2026 示例企业 · 津ICP备00000000号-1</footer>';

        return self::page($css, (string) $b->css, $body, 'kit-'.$b->key, false);
    }

    private static function page(string $themeCss, string $kitCss, string $body, string $theme, bool $behaviors): string
    {
        $js = $behaviors ? (string) file_get_contents(dirname(__DIR__).'/Assets/kit.js') : '';
        // CSS / JS 都是平台产物或已过滤的服务商 CSS（不含 <），放进 <style> / <script> 不会提前闭合
        $safeCss = str_ireplace('</style', '', $themeCss."\n".$kitCss);
        $html = '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<meta name="robots" content="noindex"><title>预览</title>'
            .'<style>'.$safeCss.'</style></head>'
            .'<body class="t-'.TemplateRenderer::e($theme).' jdy-kit-preview"><main id="main">'.$body.'</main>'
            .($js !== '' ? '<script>'.str_ireplace('</script', '<\/script', $js).'</script>' : '')
            .'</body></html>';
        if (strlen($html) > self::MAX_HTML) {
            throw new KitRenderBudget('预览页面太大');
        }

        return $html;
    }

    /** 官方主题的样式（base.css + tokens.css 等），读 S1 目录；读不到返回空串 */
    private static function officialCss(string $theme): string
    {
        try {
            $t = (new ThemeRegistry([resource_path('themes')]))->get($theme);
            $css = '';
            foreach ((array) ($t['css'] ?? []) as $f) {
                $css .= (string) @file_get_contents($f)."\n";
            }
            // 官方 CSS 里的相对 url() 在 srcdoc 里没法解析，去掉（只影响预览里的装饰图）
            return (string) preg_replace('/url\((?!\s*["\']?data:)[^)]*\)/i', 'none', $css);
        } catch (Throwable) {
            return '';
        }
    }

    /** @return array<string, string> images/x.png => data URI */
    private static function imageMap(KitBuild $b): array
    {
        $out = [];
        foreach (array_keys($b->images) as $p) {
            $out[$p] = ImageSniffer::dataUri($b->files[$p]);
        }

        return $out;
    }
}
