<?php

namespace App\SiteTemplate;

use App\Site\Catalog\ThemeRegistry;
use App\Site\Config\ConfigValidator;
use App\Site\Models\Site;
use App\Site\Render\AssetBundle;
use App\Site\Render\Renderer;
use App\Site\Support\SiteException;

/** 模板的示例网页（契约 74 §5）：内容只来自模板自己的 demo.json，走和客户官网一样的校验和渲染。不落库。 */
class DemoSite
{
    public function __construct(
        private readonly ThemeRegistry $themes,
        private readonly ConfigValidator $validator,
        private readonly Renderer $renderer,
        private readonly AssetBundle $bundle,
    ) {}

    /**
     * @param  string|null  $from  用另一套模板的示例内容（看同一份内容换模板后的样子）
     * @return array<string, mixed>
     */
    public function config(string $key, ?string $from = null): array
    {
        $theme = $this->themes->get($from ?? $key);
        $file = ($theme['template'] ?? false) ? ($theme['demo'] ?? null) : null;
        $json = is_string($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($json)) {
            throw new SiteException(404, 'SITE_TEMPLATE_NOT_FOUND', '没有这套模板');
        }

        return $this->validator->validate(['theme' => $key] + $json);
    }

    public function site(string $key): Site
    {
        return new Site(['company_id' => 0, 'slug' => 'demo-'.$key, 'public_key' => 'demo', 'theme' => $key, 'settings' => [], 'status' => 'draft']);
    }

    /** 预览模式的一页（样式、脚本内联） */
    public function page(string $key, string $path = '', ?string $from = null): string
    {
        $config = $this->config($key, $from);
        foreach ($config['pages'] as $p) {
            if ($p['path'] === trim($path, '/')) {
                return $this->renderer->renderPage($this->site($key), $config, $p['key'], ['mode' => 'preview', 'strict' => true]);
            }
        }

        throw new SiteException(404, 'SITE_PAGE_NOT_FOUND', '页面不存在');
    }

    /**
     * 发布模式的全部文件（和客户发布出来的结构一样），量加载大小和截图用。
     *
     * @return array<string, string> 相对路径 => 内容
     */
    public function files(string $key, ?string $from = null): array
    {
        $config = $this->config($key, $from);
        $site = $this->site($key);
        $b = $this->bundle->build($site, $config);
        $out = ['_assets/site.css' => $b['css'], '_assets/site.js' => $b['js']];
        foreach ($b['statics'] as $rel => $file) {
            $out['_assets/static/'.$rel] = (string) file_get_contents($file);
        }
        foreach ($config['pages'] as $p) {
            $out[($p['path'] === '' ? '' : $p['path'].'/').'index.html'] = $this->renderer->renderPage($site, $config, $p['key'], ['mode' => 'publish', 'asset_version' => $b['version'], 'strict' => true]);
        }
        foreach ($this->renderer->takeScripts() as $name => $code) {
            $out['_assets/'.$name] = $code;
        }

        return $out;
    }
}
