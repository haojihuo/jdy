<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireSiteAdmin;
use App\Site\Render\TemplateLint;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAdminResolver;
use App\SiteDelegate\Http\Middleware\DelegateSiteAdmin;
use App\SitePartnerKit\Render\KitBladeBridge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * FD7 联调（官网 S1 与 Q2 / Q3 的接缝）：
 *   - TemplateLint 放行 Q2 生成的 KitBladeBridge 桥接行（且只放行这一种形状）；
 *   - RequireSiteAdmin 的正式解析器钩子（site.admin_resolvers 标签）：Q3 DelegateSiteAdmin 经它接入，不再覆盖 site.admin 别名；
 *   - SiteActor::fromRequest 读 site_partner_id（只有 partner 身份才带）；
 *   - 页面 template = list 接 S2 的 site-pages::list。
 */
class SiteFd7IntegrationTest extends TestCase
{
    use SiteCoreSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePlatform($this->rows(2));
    }

    public function test_template_lint_allows_only_the_kit_bridge_stub(): void
    {
        $stub = KitBladeBridge::stub('pk12_gallery_3', 'grid');
        $this->assertSame([], TemplateLint::check($stub, 'section'), '桥接行应能过 lint');

        foreach ([
            "{!! \\App\\SitePartnerKit\\Render\\KitBladeBridge::render('pk12_gallery_3', 'grid', \$_GET) !!}",
            "{!! \\App\\SitePartnerKit\\Render\\KitBladeBridge::render(\$type, 'grid', get_defined_vars()) !!}",
            "{!! \\App\\SitePartnerKit\\Render\\KitBladeBridge::render('pk12_gallery_3', 'grid', get_defined_vars()) . \$x !!}",
            "{!! \\App\\Other::render('pk12_gallery_3', 'grid', get_defined_vars()) !!}",
        ] as $bad) {
            $this->assertNotSame([], TemplateLint::check($bad, 'section'), '变形的桥接行仍要拦：'.$bad);
        }
    }

    public function test_delegate_resolver_is_registered_via_hook_not_alias_override(): void
    {
        $tagged = array_map(static fn ($r) => $r::class, iterator_to_array(app()->tagged(RequireSiteAdmin::RESOLVER_TAG)));
        $this->assertContains(DelegateSiteAdmin::class, $tagged);
        $aliases = app(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewareAliases();
        $this->assertSame(RequireSiteAdmin::class, $aliases['site.admin'] ?? null, 'site.admin 别名保持 S1 的 RequireSiteAdmin');

        // 没核验过的请求：DelegateSiteAdmin 不认（返回 null → 走企业管理员判断）
        $r = Request::create('/api/v1/website/site');
        $r->attributes->set('company_id', 101);
        $r->attributes->set('user_id', 11);
        $this->assertNull(app(DelegateSiteAdmin::class)->resolve($r));
    }

    public function test_resolver_hook_sets_actor_and_partner_id(): void
    {
        $resolver = new class implements SiteAdminResolver
        {
            public function resolve(Request $request): ?array
            {
                return $request->headers->get('X-Test-Resolver') === '1' ? ['level' => 'admin', 'actor_type' => 'partner', 'partner_id' => 77] : null;
            }
        };
        $this->app->instance('fd7.test.resolver', $resolver);
        $this->app->tag(['fd7.test.resolver'], RequireSiteAdmin::RESOLVER_TAG);
        Route::middleware(['api', 'site.tenant'])->get('/api/v1/website/fd7-probe', function (Request $request) {
            $a = SiteActor::fromRequest($request);

            return response()->json(['type' => $a->type, 'partner' => $a->partnerId, 'level' => $request->attributes->get('level')]);
        });

        // 解析器认了：partner 身份 + partner_id；普通企业员工（user ≥ 200 = employee）本来进不来
        $this->getJson('/api/v1/website/fd7-probe', $this->gatewayHeaders(101, 201, ['X-Test-Resolver' => '1']))
            ->assertOk()->assertJson(['type' => 'partner', 'partner' => 77, 'level' => 'admin']);
        // 解析器不认：退回 S1 原来的企业管理员判断
        $this->getJson('/api/v1/website/fd7-probe', $this->gatewayHeaders(101, 201))->assertStatus(403);
        $this->getJson('/api/v1/website/fd7-probe', $this->gatewayHeaders(101, 11))->assertOk()->assertJson(['type' => 'tenant', 'partner' => null]);

        // 只有 partner 身份才带 site_partner_id
        $req = Request::create('/x');
        $req->attributes->set('site_actor_type', 'tenant');
        $req->attributes->set('site_partner_id', 5);
        $this->assertNull(SiteActor::fromRequest($req)->partnerId);
    }

    public function test_list_page_template_renders_site_pages_list(): void
    {
        [, $config] = $this->openSite(101, 11);
        $config['pages'][] = ['key' => 'news', 'title' => '新闻动态', 'path' => 'news', 'template' => 'list', 'sections' => [
            ['id' => 'n1', 'type' => 'news_list', 'variant' => 'list', 'props' => ['title' => '新闻', 'items' => [
                ['title' => '第一条新闻FD7', 'summary' => '摘要', 'date' => '2026-12-01'],
                ['title' => '第二条新闻FD7', 'summary' => '摘要', 'date' => '2026-12-02'],
            ]]],
        ]];
        $config['pages'][] = ['key' => 'plain', 'title' => '普通页', 'path' => 'plain', 'sections' => [
            ['id' => 'n2', 'type' => 'news_list', 'variant' => 'list', 'props' => ['title' => '新闻', 'items' => [['title' => '普通页新闻FD7']]]],
        ]];
        $this->saveConfig($config)->assertOk();

        $html = $this->get('/api/v1/website/preview/html?page=news', $this->gatewayHeaders(101, 11))->assertOk()->getContent();
        $this->assertStringContainsString('s-listpage', $html, '列表页走 site-pages::list');
        $this->assertStringContainsString('第一条新闻FD7', $html);
        $this->assertStringContainsString('第二条新闻FD7', $html);

        $plain = $this->get('/api/v1/website/preview/html?page=plain', $this->gatewayHeaders(101, 11))->assertOk()->getContent();
        $this->assertStringNotContainsString('s-listpage', $plain, 'single 页照旧');
        $this->assertStringContainsString('普通页新闻FD7', $plain);
    }
}
