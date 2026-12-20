<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectPartnerMenus;
use App\Http\Middleware\InjectSiteMarketMenu;
use App\Http\Middleware\InjectWebsiteMenu;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Providers\Jdy2SiteMarketMenuServiceProvider;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 官网上架与分销 Q5（overlay 新增文件）：「官网 → 主题与区块市场」「伙伴中心 → 分销中心」「平台 → 分销报表」菜单注入 ——
 * 只补已有一级、开关、平台管理员、幂等、分组表登记、挂载位置（InjectPartnerMenus 外层、Grouper 内层）。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2SiteMarketMenuGatewayTest
 */
class Jdy2SiteMarketMenuGatewayTest extends TestCase
{
    /** 同 Jdy2WebsiteMenuGatewayTest：先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住 */
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        Http::fake(fn () => Http::response(['message' => 'no network in this test'], 500));
        config([
            'atomic.company_url' => 'http://company.stub',
            'jdy2_site_market_menu.market' => true,
            'jdy2_site_market_menu.distribution' => true,
        ]);
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        Cache::put('company_subscription_snapshot:12', ['is_platform' => false], 60);
    }

    private function request(int $companyId, string $identity, string $path = '/api/v1/users/menu', string $method = 'GET'): Request
    {
        $request = Request::create($path, $method);
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', 5);
        $request->attributes->set('jdy2_me', ['user_id' => 5, 'company_id' => $companyId, 'identity' => $identity]);

        return $request;
    }

    /** @return list<array<string, mixed>> */
    private function run_(int $companyId, string $identity, array $menus): array
    {
        GatewayIdentity::flushMemo();

        return (new InjectSiteMarketMenu)->handle($this->request($companyId, $identity), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
    }

    private static function childKeys(array $menus, string $parent): array
    {
        foreach ($menus as $m) {
            if (($m['routeKey'] ?? null) === $parent) {
                return array_column($m['children'] ?? [], 'routeKey');
            }
        }

        return [];
    }

    private const TENANT = [
        ['routeKey' => 'home'],
        ['routeKey' => 'website', 'children' => [['routeKey' => 'website_overview']]],
        ['routeKey' => 'partner-center', 'children' => [['routeKey' => 'partner-center_overview']]],
        ['routeKey' => 'user-center'],
    ];

    public function test_adds_children_only_under_existing_parents(): void
    {
        $out = $this->run_(12, '企业超级管理员', self::TENANT);
        $this->assertSame(['website_overview', 'website_theme-market', 'website_delegate'], self::childKeys($out, 'website'));
        $this->assertSame(['partner-center_overview', 'partner-center_distribution', 'partner-center_site-projects', 'partner-center_site-kit'], self::childKeys($out, 'partner-center'));
        $this->assertNotContains('platform-manage', array_column($out, 'routeKey'), '普通企业不给平台报表');

        // 没有「官网」「伙伴中心」一级：什么都不加，不自己建
        $bare = [['routeKey' => 'home'], ['routeKey' => 'user-center']];
        $this->assertSame($bare, $this->run_(12, '企业超级管理员', $bare));

        // 幂等
        $again = $this->run_(12, '企业超级管理员', $out);
        $this->assertSame(['website_overview', 'website_theme-market', 'website_delegate'], self::childKeys($again, 'website'));
        $this->assertSame(['partner-center_overview', 'partner-center_distribution', 'partner-center_site-projects', 'partner-center_site-kit'], self::childKeys($again, 'partner-center'));
    }

    public function test_platform_report_for_platform_admin_only(): void
    {
        $menus = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_partner-list']]], ['routeKey' => 'user-center']];
        $out = $this->run_(1, '企业超级管理员', $menus);
        $this->assertContains('platform-manage_distribution-report', self::childKeys($out, 'platform-manage'));
        $this->assertNotContains('platform-manage_distribution-report', self::childKeys($this->run_(12, '企业超级管理员', $menus), 'platform-manage'), '他企超管');
        $this->assertNotContains('platform-manage_distribution-report', self::childKeys($this->run_(1, '企业成员', $menus), 'platform-manage'), '平台企业普通成员');

        // 平台管理员但没有「平台管理」一级：补上，排在个人中心之前
        $out = $this->run_(1, '管理员', [['routeKey' => 'home'], ['routeKey' => 'user-center']]);
        $this->assertSame(['home', 'platform-manage', 'user-center'], array_column($out, 'routeKey'));
    }

    public function test_switches(): void
    {
        config(['jdy2_site_market_menu.market' => false]);
        $out = $this->run_(12, '企业超级管理员', self::TENANT);
        $this->assertSame(['website_overview', 'website_delegate'], self::childKeys($out, 'website'));
        $this->assertContains('partner-center_distribution', self::childKeys($out, 'partner-center'));

        config(['jdy2_site_market_menu.market' => true, 'jdy2_site_market_menu.distribution' => false]);
        $out = $this->run_(1, '企业超级管理员', self::TENANT);
        $this->assertSame(['partner-center_overview', 'partner-center_site-projects', 'partner-center_site-kit'], self::childKeys($out, 'partner-center'));
        $this->assertNotContains('platform-manage', array_column($out, 'routeKey'));

        // Q3 代建开关
        config(['jdy2_site_market_menu.distribution' => true, 'jdy2_site_market_menu.delegate' => false]);
        $out = $this->run_(12, '企业超级管理员', self::TENANT);
        $this->assertSame(['website_overview', 'website_theme-market'], self::childKeys($out, 'website'));
        $this->assertSame(['partner-center_overview', 'partner-center_distribution', 'partner-center_site-kit'], self::childKeys($out, 'partner-center'));

        config(['jdy2_site_market_menu.site_kit' => false]);
        $this->assertSame(['partner-center_overview', 'partner-center_distribution'], self::childKeys($this->run_(12, '企业超级管理员', self::TENANT), 'partner-center'));
    }

    public function test_other_requests_untouched(): void
    {
        $mw = new InjectSiteMarketMenu;
        foreach ([['/api/v1/users/menu', 'POST'], ['/api/v1/users/menus', 'GET'], ['/api/v1/website/market/catalog', 'GET']] as [$path, $method]) {
            $res = $mw->handle($this->request(12, '企业超级管理员', $path, $method), fn () => new JsonResponse(['menus' => self::TENANT]));
            $this->assertSame(self::TENANT, $res->getData(true)['menus'], "{$method} {$path}");
        }
        $res = $mw->handle($this->request(12, '企业超级管理员'), fn () => new JsonResponse(['message' => 'x'], 500));
        $this->assertSame(500, $res->getStatusCode());
        $res = $mw->handle($this->request(0, ''), fn () => new JsonResponse(['menus' => self::TENANT]));
        $this->assertSame(self::TENANT, $res->getData(true)['menus'], '没有企业上下文');
    }

    public function test_report_key_registered_in_platform_group_table(): void
    {
        $keys = [];
        foreach ((array) config('jdy2_platform_menu.groups', []) as $g) {
            foreach ((array) ($g['items'] ?? []) as $k) {
                $keys[] = $k;
            }
        }
        if ($keys === []) {
            $keys = [];
            foreach ((array) (require base_path('config/jdy2_platform_menu.php'))['groups'] as $g) {
                foreach ((array) ($g['items'] ?? []) as $k) {
                    $keys[] = $k;
                }
            }
        }
        foreach (array_keys(InjectSiteMarketMenu::PLATFORM_ITEMS) as $k) {
            $this->assertContains($k, $keys, "{$k} 必须登记在 jdy2_platform_menu.php");
        }
    }

    public function test_mounted_between_grouper_and_partner_menus(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        Jdy2SiteMarketMenuServiceProvider::place($router);
        Jdy2SiteMarketMenuServiceProvider::place($router);
        $api = array_values($router->getMiddlewareGroups()['api'] ?? []);
        $me = array_keys($api, InjectSiteMarketMenu::class, true);
        $this->assertCount(1, $me, '只挂一次');
        $i = $me[0];
        $p = array_search(InjectPartnerMenus::class, $api, true);
        if ($p !== false) {
            $this->assertLessThan($p, $i, '在 InjectPartnerMenus 外层（伙伴中心先建好）');
        }
        $w = array_search(InjectWebsiteMenu::class, $api, true);
        if ($w !== false) {
            $this->assertLessThan($w, $i, '在 InjectWebsiteMenu 外层（官网菜单先建好）');
        }
        $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
        if ($g !== false) {
            $this->assertGreaterThan($g, $i, '在 Grouper 内层（先注入、后分组）');
        }
    }

    // ------------------------------------------------------------------ 未登录分销落地

    public function test_public_land_forwards_without_login_and_filters_cookies(): void
    {
        config(['jdy2_market.url' => 'http://market.stub', 'jdy2_market.gateway_token' => 'gw-market-x']);
        $seen = [];
        Http::swap(new \Illuminate\Http\Client\Factory);   // 换掉 setUp 里「一律 500」的假响应
        Http::fake(function ($req) use (&$seen) {
            $seen[] = $req;

            return Http::response(['code' => 'OK', 'data' => ['attributed' => false, 'product_id' => 9, 'token' => 'v1.abc.9.1.ff', 'expires_at' => 'x']], 200, [
                'Set-Cookie' => ['jdy2_dist=v1.abc.9.1.ff; Max-Age=2592000; Path=/; Domain=evil.example; HttpOnly', 'other=1; Path=/'],
            ]);
        });

        // 码格式不对：不打 market
        $this->getJson('/api/v1/market-public/distribution/land?dist=BAD&product_id=9')->assertOk()->assertJsonPath('data.attributed', false);
        $this->getJson('/api/v1/market-public/distribution/land?dist=abcdefghij123456&product_id=x')->assertOk()->assertJsonPath('data.attributed', false);
        $this->assertCount(0, $seen);

        $res = $this->getJson('/api/v1/market-public/distribution/land?dist=abcdefghij123456&product_id=9&company_id=12')->assertOk();
        $res->assertJsonPath('data.token', 'v1.abc.9.1.ff');
        $this->assertCount(1, $seen);
        $r = $seen[0];
        $this->assertStringStartsWith('http://market.stub/api/v1/market/public/distribution/land?', $r->url());
        $this->assertStringNotContainsString('company_id', $r->url(), '只转 dist / product_id');
        $this->assertSame('gw-market-x', $r->header('X-Market-Gateway-Token')[0] ?? null);
        $this->assertSame([], $r->header('X-Company-Id'));
        $this->assertSame([], $r->header('X-User-Id'));
        $cookies = collect($res->headers->getCookies())->keyBy(fn ($c) => $c->getName());
        $this->assertTrue($cookies->has('jdy2_dist'));
        $this->assertFalse($cookies->has('other'), '其他 cookie 不放行');
        $this->assertNull($cookies['jdy2_dist']->getDomain(), '不信上游 Domain');
        $this->assertTrue($cookies['jdy2_dist']->isHttpOnly());

        $this->postJson('/api/v1/market-public/distribution/land?dist=abcdefghij123456&product_id=9')->assertStatus(405);
    }

    public function test_public_land_unconfigured_or_down(): void
    {
        config(['jdy2_market.url' => '', 'jdy2_market.gateway_token' => '']);
        $this->getJson('/api/v1/market-public/distribution/land?dist=abcdefghij123456&product_id=9')->assertStatus(503);
        config(['jdy2_market.url' => 'http://market.stub', 'jdy2_market.gateway_token' => 'gw']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => Http::response('oops', 500));
        $this->getJson('/api/v1/market-public/distribution/land?dist=abcdefghij123456&product_id=9')->assertStatus(503);
    }

    // ------------------------------------------------------------------ jdy2_dist cookie 转给 market

    private function relayed(string $path, string $body, array $cookies, string $type = 'application/json', string $method = 'POST'): array
    {
        $req = Request::create($path, $method, [], $cookies, [], ['CONTENT_TYPE' => $type], $body);
        $seen = null;
        (new \App\Http\Middleware\Jdy2DistCookieRelay)->handle($req, function (Request $r) use (&$seen) {
            $seen = $r;

            return response('ok');
        });

        return [json_decode((string) $seen->getContent(), true), $seen];
    }

    public function test_dist_cookie_relay(): void
    {
        $tok = 'v1.abcdefghij123456.9.1765000000.0123456789abcdef0123456789abcdef';
        [$b] = $this->relayed('/api/v1/market/distribution/touch', '', ['jdy2_dist' => $tok]);
        $this->assertSame($tok, $b['token']);
        [$b, $r] = $this->relayed('/api/v1/market/orders', '{"items":[{"sku_id":1}]}', ['jdy2_dist' => $tok]);
        $this->assertSame($tok, $b['dist_token']);
        $this->assertSame([['sku_id' => 1]], $b['items']);
        $this->assertSame($tok, $r->input('dist_token'));
        [$b] = $this->relayed('/api/v1/market/purchase-requests/7/checkout', '{}', ['jdy2_dist' => $tok]);
        $this->assertSame($tok, $b['dist_token']);
        // 前端自己带了：不覆盖
        [$b] = $this->relayed('/api/v1/market/orders', '{"dist_token":"mine"}', ['jdy2_dist' => $tok]);
        $this->assertSame('mine', $b['dist_token']);
        // 其他路径 / GET / 非 JSON / 坏 cookie：不动
        [$b] = $this->relayed('/api/v1/market/orders/MO1/pay', '{}', ['jdy2_dist' => $tok]);
        $this->assertArrayNotHasKey('dist_token', $b);
        [, $r] = $this->relayed('/api/v1/market/orders', 'a=1', ['jdy2_dist' => $tok], 'application/x-www-form-urlencoded');
        $this->assertSame('a=1', $r->getContent());
        [$b] = $this->relayed('/api/v1/market/orders', '{}', ['jdy2_dist' => 'x"; drop']);
        $this->assertArrayNotHasKey('dist_token', $b);
        [$b] = $this->relayed('/api/v1/market/orders', '{}', []);
        $this->assertArrayNotHasKey('dist_token', $b);
    }

    public function test_dist_cookie_relay_registered_in_api_group(): void
    {
        $this->assertContains(\App\Http\Middleware\Jdy2DistCookieRelay::class, app('router')->getMiddlewareGroups()['api'] ?? []);
    }
}
