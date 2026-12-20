<?php

namespace App\SiteAdmin\Support;

use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Publish\Publisher;
use App\Site\Publish\SiteLifecycle;
use App\Site\Render\Renderer;
use App\Site\SiteService;
use App\Site\Support\SiteActor;

/**
 * S5 调 S1 服务的唯一出口（S1-接口 §7 扩展点）。S1 的方法签名若有调整，只改这里。
 *   - 草稿配置 / 整份替换：SiteService::config / saveConfig（以平台身份 SiteActor::platform 调 = H10「操作者身份」，S1 自己校验 + 记 assist_edit）；
 *   - 预览：Renderer::renderPage($site, $config, $pageKey, ['mode' => 'preview' | 'gallery'])；
 *   - 下线 / 恢复：SiteLifecycle::takeOffline / restore；审核通过 / 驳回：Publisher::activate / rejectReview。
 */
class SiteBridge
{
    public function __construct(
        private readonly SiteService $sites,
        private readonly Renderer $renderer,
        private readonly SiteLifecycle $lifecycle,
        private readonly Publisher $publisher,
    ) {}

    /** 站点当前草稿的整份配置（与 GET /website/site 的 config 同形） */
    public function draftConfig(Site $site): array
    {
        return $this->sites->config($site);
    }

    /** 整份替换草稿（严格校验，失败抛 422 SITE_INVALID；带 revision 乐观锁） */
    public function saveConfig(Site $site, array $config, SiteActor $actor): Site
    {
        return $this->sites->saveConfig($site, $actor, $config, (int) $site->revision);
    }

    public function renderPreview(Site $site, array $config, string $pageKey): string
    {
        return $this->renderer->renderPage($site, $config, $pageKey, ['mode' => 'preview', 'strict' => false]);
    }

    /** 区块画廊式预览：fixture 参数拼一份只有一页一个区块的临时配置（不落库；gallery 模式条目取 fixture.items） */
    public function renderSection(string $type, string $variant, string $theme, array $props): string
    {
        $site = new Site(['company_id' => 0, 'slug' => 'gallery', 'public_key' => 'gallery', 'theme' => $theme, 'settings' => [], 'status' => 'draft']);
        $site->id = 0;
        $config = [
            'schema' => 1,
            'theme' => $theme,
            'brand' => ['name' => '示例企业'],
            'nav' => [['title' => '首页', 'link' => 'page:home']],
            'info' => ['company' => '示例企业有限公司'],
            'seo' => ['title' => '区块预览'],
            'pages' => [['key' => 'home', 'title' => '首页', 'path' => '', 'template' => 'single', 'visible' => true, 'seo' => [],
                'sections' => [['id' => 's1', 'type' => $type, 'variant' => $variant, 'visible' => true, 'props' => $props]]]],
        ];

        return $this->renderer->renderPage($site, $config, 'home', ['mode' => 'gallery', 'strict' => false]);
    }

    public function takeOffline(Site $site, string $reason, SiteActor $actor): void
    {
        $this->lifecycle->takeOffline($site, $actor, $reason);
    }

    public function restore(Site $site, string $reason, SiteActor $actor): void
    {
        $this->lifecycle->restore($site, $actor, $reason);
    }

    /** 审核通过：让那一版上线。返回给页面的一句结果 */
    public function activate(SiteVersion $version, SiteActor $actor): string
    {
        $v = $this->publisher->activate($version, $actor);

        return '已上线 v'.(int) $v->version;
    }

    public function rejectReview(SiteVersion $version, SiteActor $actor, string $reason): void
    {
        $this->publisher->rejectReview($version, $actor, $reason);
    }

    /** 公开访问地址 */
    public static function publicUrl(Site $site): ?string
    {
        $slug = (string) $site->slug;

        return $slug === '' ? null : \App\Site\Render\SiteUrls::publicUrl($slug);
    }
}
