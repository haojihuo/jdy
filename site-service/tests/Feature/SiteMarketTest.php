<?php

namespace Tests\Feature;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\SiteMarket\Catalog\EditorSectionFilter;
use App\SiteMarket\Guard\LicensePublishGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Q5 主题与区块市场（site-service app/SiteMarket）：目录合并、授权校验（J4）、跨企业、过期 / 撤销立即失效、
 * market 不可达 fail-closed、试穿不落库、编辑器区块列表、总开关、归属伪造、发布闸门。
 */
class SiteMarketTest extends TestCase
{
    private string $root;

    /** @var array<int, list<array<string, mixed>>|int> 企业号 → 假 market 授权回包（int = HTTP 错误码） */
    private array $lic = [];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    private string $level = 'super_admin';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/q5-site-market-'.bin2hex(random_bytes(4));
        $this->fixtures();
        $this->app->instance(ThemeRegistry::class, new ThemeRegistry([$this->root.'/themes']));
        $this->app->instance(SectionRegistry::class, new SectionRegistry([$this->root.'/sections']));
        config([
            'site.theme_paths' => [$this->root.'/themes'],
            'site.section_paths' => [$this->root.'/sections'],
            'site_market.enabled' => true,
            'site_market.market_url' => 'http://market.test',
            'site_market.market_token' => 'tok-market-test',
            'site_market.license_cache_seconds' => 0,
        ]);
        Http::fake([
            'market.test/api/v1/internal/market/site-licenses*' => function ($req) {
                $this->assertSame('tok-market-test', $req->header('X-Market-Internal-Token')[0] ?? null);
                $cid = (int) ($req->data()['company_id'] ?? 0);
                $v = $this->lic[$cid] ?? [];

                return is_int($v) ? Http::response(['code' => 'ERR'], $v) : Http::response(['code' => 'OK', 'data' => ['items' => $v]]);
            },
            'market.test/api/v1/internal/market/site-items*' => fn () => Http::response(['code' => 'OK', 'data' => ['items' => $this->items, 'total' => count($this->items)]]),
            'company.test/*' => fn () => Http::response(['permission_level' => $this->level]),
            '*' => Http::response(['code' => 'OK', 'data' => []]),
        ]);
        $this->site(101);
        $this->site(102);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------- 目录

    public function test_catalog_merges_official_and_market_items_with_license_state(): void
    {
        $this->items = [
            ['product_code' => 'P9-OCEAN', 'product_id' => 55, 'subtype' => 'site_theme', 'item_key' => 'p9-ocean', 'title' => '海洋（市场标题）', 'owner' => 'partner:9', 'owner_name' => '九号服务商', 'price_mode' => 'paid', 'price_from_cents' => 19900, 'cover' => 'javascript:alert(1)'],
            ['product_code' => 'P9-ONLY-MARKET', 'subtype' => 'site_theme', 'item_key' => 'p9-remote', 'title' => '只在市场', 'owner' => 'partner:9', 'price_mode' => 'free'],
        ];
        $r = $this->getJson('/api/v1/website/market/catalog?kind=theme', $this->h(101))->assertOk();
        $items = collect($r->json('data.items'))->keyBy('key');
        $this->assertTrue($items['steady-blue']['official']);
        $this->assertSame('FREE', $items['steady-blue']['license']['state']);
        $this->assertTrue($items['steady-blue']['applied'], '当前主题');
        $this->assertSame('海洋（市场标题）', $items['p9-ocean']['title']);
        $this->assertSame('P9-OCEAN', $items['p9-ocean']['product_code']);
        $this->assertSame('NONE', $items['p9-ocean']['license']['state']);
        $this->assertTrue($items['p9-ocean']['previewable']);
        $this->assertNull($items['p9-ocean']['cover'], 'javascript: 封面丢掉');
        $this->assertFalse($items['p9-remote']['previewable'], '渲染器里没有的只能看截图');
        $this->assertTrue($r->json('data.market_live'));

        // 已拥有筛选
        $this->lic[101] = [$this->license('site_theme', 'p9-ocean')];
        $owned = collect($this->getJson('/api/v1/website/market/catalog?kind=theme&price=owned', $this->h(101))->json('data.items'))->pluck('key')->all();
        $this->assertContains('p9-ocean', $owned);
        $this->assertNotContains('p9-remote', $owned);
    }

    public function test_market_cannot_spoof_partner_item_as_official(): void
    {
        $this->items = [['product_code' => 'X', 'subtype' => 'site_theme', 'item_key' => 'p9-ocean', 'title' => '伪装官方', 'owner' => 'platform', 'price_mode' => 'free']];
        $it = collect($this->getJson('/api/v1/website/market/catalog?kind=theme', $this->h(101))->json('data.items'))->firstWhere('key', 'p9-ocean');
        $this->assertSame('partner:9', $it['owner']);
        $this->assertTrue($it['license']['need']);
        $this->postJson('/api/v1/website/market/apply', ['kind' => 'theme', 'key' => 'p9-ocean'], $this->h(101))
            ->assertStatus(403)->assertJsonPath('code', 'SITE_MARKET_LICENSE_REQUIRED');
    }

    public function test_requires_gateway_token_and_admin(): void
    {
        $this->getJson('/api/v1/website/market/catalog', ['X-Company-Id' => '101', 'X-User-Id' => '7'])->assertStatus(403);
        $this->level = 'employee';
        $this->getJson('/api/v1/website/market/catalog', $this->h(101, 8))->assertStatus(403);
    }

    // ---------------------------------------------------------------------------------------------- 应用 / 授权

    public function test_apply_partner_theme_needs_active_license(): void
    {
        $this->postJson('/api/v1/website/market/apply', ['kind' => 'theme', 'key' => 'p9-ocean'], $this->h(101))
            ->assertStatus(403)->assertJsonPath('code', 'SITE_MARKET_LICENSE_REQUIRED');

        $this->lic[101] = [$this->license('site_theme', 'p9-ocean')];
        $r = $this->postJson('/api/v1/website/market/apply', ['kind' => 'theme', 'key' => 'p9-ocean'], $this->h(101))->assertOk();
        $this->assertTrue($r->json('data.applied') || $r->json('data.client_patch.theme') === 'p9-ocean');
        if ($r->json('data.applied')) {
            $this->assertSame('p9-ocean', Site::query()->where('company_id', 101)->value('theme'), 'S1 updateSettings 落库');
            $this->assertArrayNotHasKey('font', (array) (Site::query()->where('company_id', 101)->first()->settings['brand'] ?? []), '新主题不支持的字体去掉');
        }
        $this->assertSame(1, DB::table('site_market_items')->where('company_id', 101)->where('item_key', 'p9-ocean')->count());

        // 官方免费主题不需要授权
        $this->postJson('/api/v1/website/market/apply', ['kind' => 'theme', 'key' => 'steady-blue'], $this->h(102))->assertOk();
    }

    public function test_cross_company_license_does_not_leak(): void
    {
        $this->lic[101] = [$this->license('site_theme', 'p9-ocean'), $this->license('site_section', 'p9_gallery')];
        $this->lic[102] = [];
        $this->postJson('/api/v1/website/market/apply', ['kind' => 'section', 'key' => 'p9_gallery'], $this->h(101))->assertOk();
        $this->postJson('/api/v1/website/market/apply', ['kind' => 'theme', 'key' => 'p9-ocean'], $this->h(102))->assertStatus(403);
        $this->postJson('/api/v1/website/market/apply', ['kind' => 'section', 'key' => 'p9_gallery'], $this->h(102))->assertStatus(403);
        $this->assertSame([], $this->getJson('/api/v1/website/market/mine', $this->h(102))->assertOk()->json('data.items'));
        $this->assertSame([], $this->getJson('/api/v1/website/market/editor-sections', $this->h(102))->json('data.items'));
        // 请求体里塞企业号没用
        $this->postJson('/api/v1/website/market/apply', ['kind' => 'theme', 'key' => 'p9-ocean', 'company_id' => 101], $this->h(102))->assertStatus(403);
        $this->assertCount(2, $this->getJson('/api/v1/website/market/mine', $this->h(101))->json('data.items'));
    }

    public function test_expired_and_revoked_license_block_publish_immediately(): void
    {
        $guard = $this->app->make(LicensePublishGuard::class);
        $site = Site::query()->where('company_id', 101)->firstOrFail();
        $cfg = ['theme' => 'p9-ocean', 'pages' => [['key' => 'home', 'title' => '首页', 'sections' => [['id' => 's1', 'type' => 'p9_gallery', 'variant' => 'grid']]]]];

        $this->lic[101] = [$this->license('site_theme', 'p9-ocean'), $this->license('site_section', 'p9_gallery')];
        $this->assertSame('allow', $guard->check($site, $cfg, SiteActor::system())->decision);

        // 区块过期
        $this->lic[101] = [$this->license('site_theme', 'p9-ocean'), $this->license('site_section', 'p9_gallery', 'ACTIVE', now()->subMinute()->toIso8601String())];
        $res = $guard->check($site, $cfg, SiteActor::system());
        $this->assertSame('reject', $res->decision);
        $this->assertStringContainsString('授权已过期', implode('', $res->reasons));
        $this->assertStringContainsString('首页', implode('', $res->reasons));

        // 主题撤销（market 回包里没了）
        $this->lic[101] = [$this->license('site_section', 'p9_gallery')];
        $res = $guard->check($site, $cfg, SiteActor::system());
        $this->assertSame('reject', $res->decision);
        $this->assertStringContainsString('主题', implode('', $res->reasons));

        // 编辑器状态接口同样标出来
        $site->update(['theme' => 'p9-ocean']);
        $st = $this->getJson('/api/v1/website/market/status', $this->h(101))->assertOk();
        $this->assertTrue($st->json('data.blocking'));
        $this->assertSame('p9-ocean', $st->json('data.problems.0.key'));
    }

    public function test_market_unreachable_uses_snapshot_then_fails_closed(): void
    {
        $guard = $this->app->make(LicensePublishGuard::class);
        $site101 = Site::query()->where('company_id', 101)->firstOrFail();
        $site102 = Site::query()->where('company_id', 102)->firstOrFail();
        $cfg = ['theme' => 'p9-ocean', 'pages' => []];

        $this->lic[101] = [$this->license('site_theme', 'p9-ocean')];
        $this->assertSame('allow', $guard->check($site101, $cfg, SiteActor::system())->decision);
        $this->lic[101] = 500;
        $this->assertSame('allow', $guard->check($site101, $cfg, SiteActor::system())->decision, '快照仍有效');
        $this->lic[102] = 500;
        $this->assertSame('reject', $guard->check($site102, $cfg, SiteActor::system())->decision, '没有快照 → 拒');
        // 快照到期也照样算过期
        DB::table('site_market_items')->where('company_id', 101)->update(['license_expires_at' => now()->subHour()]);
        $this->assertSame('reject', $guard->check($site101, $cfg, SiteActor::system())->decision);
    }

    public function test_official_free_items_always_pass_guard(): void
    {
        $guard = $this->app->make(LicensePublishGuard::class);
        $site = Site::query()->where('company_id', 102)->firstOrFail();
        $this->lic[102] = 500;
        $cfg = ['theme' => 'steady-blue', 'header' => ['type' => 'hero'], 'pages' => [['key' => 'home', 'sections' => [['id' => 'a', 'type' => 'hero']]]]];
        $this->assertSame('allow', $guard->check($site, $cfg, SiteActor::system())->decision);
        // 平台收费区块要授权
        $cfg['pages'][0]['sections'][] = ['id' => 'b', 'type' => 'pro_banner'];
        $this->assertSame('reject', $guard->check($site, $cfg, SiteActor::system())->decision);
    }

    // ---------------------------------------------------------------------------------------------- 试穿 / 编辑器

    public function test_try_on_returns_candidate_config_without_saving(): void
    {
        $r = $this->postJson('/api/v1/website/market/try-on', ['kind' => 'theme', 'key' => 'p9-ocean'], $this->h(101))->assertOk();
        $this->assertSame('p9-ocean', $r->json('data.config.theme'));
        $this->assertSame('home', $r->json('data.page'));
        $this->assertSame('steady-blue', Site::query()->where('company_id', 101)->value('theme'), '不落库');

        $r = $this->postJson('/api/v1/website/market/try-on', ['kind' => 'section', 'key' => 'p9_gallery', 'variant' => 'nope'], $this->h(101))->assertOk();
        $secs = $r->json('data.config.pages.0.sections');
        $this->assertSame('mk-tryon', $secs[1]['id']);
        $this->assertSame('grid', $secs[1]['variant'], '非法变体回落默认');
        $this->assertSame('画廊示例', $secs[1]['props']['title']);
        $this->assertArrayNotHasKey('items', $secs[1]['props']);

        $this->postJson('/api/v1/website/market/try-on', ['kind' => 'theme', 'key' => '../../etc'], $this->h(101))->assertStatus(422);
        $this->postJson('/api/v1/website/market/try-on', ['kind' => 'theme', 'key' => 'not-there'], $this->h(101))->assertStatus(409);
    }

    public function test_editor_sections_list_and_catalog_filter(): void
    {
        $this->lic[101] = [$this->license('site_section', 'p9_gallery')];
        $this->postJson('/api/v1/website/market/apply', ['kind' => 'section', 'key' => 'p9_gallery'], $this->h(101))->assertOk();
        $list = $this->getJson('/api/v1/website/market/editor-sections', $this->h(101))->assertOk()->json('data.items');
        $this->assertSame('p9_gallery', $list[0]['type']);
        $this->assertTrue($list[0]['usable']);

        $filter = $this->app->make(EditorSectionFilter::class);
        $catalog = [['type' => 'hero'], ['type' => 'p9_gallery'], ['type' => 'pro_banner']];
        $this->assertSame(['hero', 'p9_gallery'], array_column($filter->filter(101, $catalog), 'type'));
        $this->assertSame(['hero'], array_column($filter->filter(102, $catalog), 'type'), '别家没放进编辑器的看不到');

        // 过期后留在列表但不可用
        $this->lic[101] = [$this->license('site_section', 'p9_gallery', 'EXPIRED')];
        $list = $this->getJson('/api/v1/website/market/editor-sections', $this->h(101))->json('data.items');
        $this->assertFalse($list[0]['usable']);
        $this->assertSame('授权已过期', $list[0]['message']);

        $this->deleteJson('/api/v1/website/market/editor-sections/p9_gallery', [], $this->h(101))->assertOk();
        $this->assertSame([], $this->getJson('/api/v1/website/market/editor-sections', $this->h(101))->json('data.items'));
    }

    public function test_kill_switch_hides_partner_items_but_guard_still_checks(): void
    {
        config(['site_market.enabled' => false]);
        $this->lic[101] = [$this->license('site_theme', 'p9-ocean')];
        $keys = collect($this->getJson('/api/v1/website/market/catalog?kind=theme', $this->h(101))->json('data.items'))->pluck('key')->all();
        $this->assertContains('steady-blue', $keys);
        $this->assertNotContains('p9-ocean', $keys);
        $this->postJson('/api/v1/website/market/apply', ['kind' => 'theme', 'key' => 'p9-ocean'], $this->h(101))
            ->assertStatus(403)->assertJsonPath('code', 'SITE_MARKET_DISABLED');
        $site = Site::query()->where('company_id', 102)->firstOrFail();
        $this->assertSame('reject', $this->app->make(LicensePublishGuard::class)->check($site, ['theme' => 'p9-ocean'], SiteActor::system())->decision);
    }

    public function test_refresh_mirrors_licenses(): void
    {
        $this->lic[101] = [$this->license('site_theme', 'p9-ocean', 'ACTIVE', null, 77)];
        $r = $this->postJson('/api/v1/website/market/refresh', [], $this->h(101))->assertOk();
        $this->assertSame(77, $r->json('data.items.0.license_id'));
        $this->assertSame('ACTIVE', $r->json('data.items.0.license.state'));
    }

    public function test_per_version_keys_each_licensed_and_mine_lists_product_once(): void
    {
        // Q1：同一商品每个过审版本的 installed_key 各一行（latest 在前），授权字段相同
        $new = $this->license('site_section', 'pk9_gallery_2', 'ACTIVE', null, 88);
        $old = $this->license('site_section', 'pk9_gallery_1', 'ACTIVE', null, 88);
        $new['product_code'] = $old['product_code'] = 'COM.P9.GALLERY';
        $this->lic[101] = [$new + ['latest' => true], $old + ['latest' => false]];
        $book = app(\App\SiteMarket\Market\LicenseBook::class);
        $this->assertTrue($book->check(101, 'section', 'pk9_gallery_1')['ok'], '客户还在用旧版本键也认授权');
        $this->assertTrue($book->check(101, 'section', 'pk9_gallery_2')['ok']);
        $mine = $this->getJson('/api/v1/website/market/mine', $this->h(101))->assertOk()->json('data.items');
        $this->assertCount(1, $mine);
        $this->assertSame('pk9_gallery_2', $mine[0]['key']);
    }

    public function test_editor_gate_filters_add_list_and_blocks_unlicensed_add(): void
    {
        // 没授权：「添加区块」里看不到服务商区块，硬加 403
        $types = collect($this->getJson('/api/v1/website/catalog/sections', $this->h(101))->assertOk()->json('data.items'))->pluck('type')->all();
        $this->assertContains('hero', $types);
        $this->assertNotContains('p9_gallery', $types);
        $this->postJson('/api/v1/website/pages/home/sections', ['type' => 'p9_gallery'], $this->h(101))
            ->assertStatus(403)->assertJsonPath('code', 'SITE_MARKET_LICENSE_REQUIRED')->assertJsonPath('data.key', 'p9_gallery');

        // 有授权：出现并标 usable
        $this->lic[101] = [$this->license('site_section', 'p9_gallery')];
        $items = collect($this->getJson('/api/v1/website/catalog/sections', $this->h(101))->json('data.items'))->keyBy('type');
        $this->assertTrue($items['p9_gallery']['market_license']['usable']);
        $this->postJson('/api/v1/website/pages/home/sections', ['type' => 'p9_gallery'], $this->h(101))->assertStatus(201);

        // 过期但草稿里在用：留在列表、标不可用（前端显示「授权已过期」）；别家仍看不到
        $this->lic[101] = [$this->license('site_section', 'p9_gallery', 'EXPIRED')];
        $items = collect($this->getJson('/api/v1/website/catalog/sections', $this->h(101))->json('data.items'))->keyBy('type');
        $this->assertFalse($items['p9_gallery']['market_license']['usable']);
        $this->assertSame('EXPIRED', $items['p9_gallery']['market_license']['state']);
        $this->assertNotContains('p9_gallery', collect($this->getJson('/api/v1/website/catalog/sections', $this->h(102))->json('data.items'))->pluck('type')->all());
    }

    /** FD7 联调第 4 项：Q3 代建通道（网关 website-delegate → 本服务 website/*）同样过 Q5 的 EditorGate（授权过滤 / 硬加 403） */
    public function test_delegate_channel_passes_editor_gate(): void
    {
        config(['site_delegate.enabled' => true, 'site_delegate.require_partner_check' => false]);
        $g = \App\SiteDelegate\Models\DelegateGrant::query()->create([
            'grant_no' => 'SDFD7TEST0001', 'grantee_type' => 'partner', 'company_id' => 101, 'company_name' => '测试',
            'partner_subject_id' => 9, 'partner_company_id' => 90, 'partner_name' => '九号服务商', 'work_order_no' => 'WO1',
            'scope' => 'website:*', 'status' => 'active', 'allow_direct_publish' => false,
            'starts_at' => now(), 'expires_at' => now()->addDays(3), 'granted_by' => 11,
        ]);
        $dh = function (string $method, string $path) use ($g): array {
            $token = (string) config('site.gateway_token');
            $ts = time();

            return [
                'X-Site-Gateway-Token' => $token, 'X-Company-Id' => '101', 'X-User-Id' => '300', 'Accept' => 'application/json',
                'X-Company-Role' => \App\SiteDelegate\Services\DelegateSignature::ROLE_MARKER,
                'X-Site-Delegate-Grant' => $g->grant_no, 'X-Site-Delegate-Partner-Company' => '90', 'X-Site-Delegate-Role' => 'admin',
                'X-Site-Delegate-Ts' => (string) $ts,
                'X-Site-Delegate-Sig' => \App\SiteDelegate\Services\DelegateSignature::sign($token, $g->grant_no, 101, 300, 90, 'admin', $ts, $method, ltrim($path, '/')),
            ];
        };

        // 没授权：代建身份看不到服务商区块，硬加 403（与企业自己操作同一道闸）
        $types = collect($this->getJson('/api/v1/website/catalog/sections', $dh('GET', 'api/v1/website/catalog/sections'))->assertOk()->json('data.items'))->pluck('type')->all();
        $this->assertContains('hero', $types);
        $this->assertNotContains('p9_gallery', $types);
        $this->postJson('/api/v1/website/pages/home/sections', ['type' => 'p9_gallery'], $dh('POST', 'api/v1/website/pages/home/sections'))
            ->assertStatus(403)->assertJsonPath('code', 'SITE_MARKET_LICENSE_REQUIRED');

        // 客户（不是服务商）的授权才算：101 有授权 → 代建可加
        $this->lic[101] = [$this->license('site_section', 'p9_gallery')];
        $items = collect($this->getJson('/api/v1/website/catalog/sections', $dh('GET', 'api/v1/website/catalog/sections'))->json('data.items'))->keyBy('type');
        $this->assertTrue($items['p9_gallery']['market_license']['usable']);
        $this->postJson('/api/v1/website/pages/home/sections', ['type' => 'p9_gallery'], $dh('POST', 'api/v1/website/pages/home/sections'))->assertStatus(201);
        $this->assertGreaterThan(0, DB::table('site_delegate_access_logs')->where('grant_id', $g->id)->count());
    }

    // ---------------------------------------------------------------------------------------------- 工具

    /** @return array<string, string> */
    private function h(int $companyId, int $userId = 7): array
    {
        if (method_exists($this, 'gatewayHeaders')) {
            return $this->gatewayHeaders($companyId, $userId);
        }

        return ['X-Site-Gateway-Token' => 'test-site-gateway-token', 'X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId, 'Accept' => 'application/json'];
    }

    private function license(string $subtype, string $key, string $state = 'ACTIVE', ?string $expires = null, int $id = 0): array
    {
        static $n = 1000;

        return ['license_id' => $id ?: ++$n, 'product_code' => strtoupper($key), 'subtype' => $subtype, 'item_key' => $key, 'state' => $state, 'expires_at' => $expires, 'owner' => 'partner:9', 'title' => $key];
    }

    private function site(int $companyId): void
    {
        $id = DB::table('sites')->insertGetId([
            'company_id' => $companyId, 'slug' => 'q5-'.$companyId, 'public_key' => 'pk'.$companyId, 'theme' => 'steady-blue',
            'settings' => json_encode(['brand' => ['name' => '测试', 'font' => 'sans']]), 'revision' => 1, 'status' => 'draft',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('site_pages')->insert([
            'site_id' => $id, 'key' => 'home', 'path' => '', 'title' => '首页', 'sort' => 0, 'visible' => true, 'seo' => '{}',
            'sections' => json_encode([['id' => 's1', 'type' => 'hero', 'variant' => 'a', 'visible' => true, 'props' => []]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function fixtures(): void
    {
        $w = function (string $path, mixed $content): void {
            File::ensureDirectoryExists(dirname($this->root.'/'.$path));
            File::put($this->root.'/'.$path, is_string($content) ? $content : json_encode($content, JSON_UNESCAPED_UNICODE));
        };
        $w('themes/steady-blue/theme.json', ['key' => 'steady-blue', 'name' => '稳重蓝', 'owner' => 'platform', 'price_mode' => 'free', 'status' => 'listed',
            'tokens' => ['--c-primary' => '#1F5FBF', '--evil' => 'url(javascript:x)'], 'customizable' => ['font' => ['enum' => ['sans', 'serif']]]]);
        $w('themes/p9-ocean/theme.json', ['key' => 'p9-ocean', 'name' => '海洋', 'owner' => 'partner:9', 'price_mode' => 'paid', 'status' => 'listed',
            'customizable' => ['font' => ['enum' => ['round']]]]);
        $w('themes/p9-draft/theme.json', ['key' => 'p9-draft', 'name' => '草稿', 'owner' => 'partner:9', 'status' => 'review']);
        $sec = function (string $type, array $meta, array $fixture = []) use ($w): void {
            $w("sections/{$type}/schema.json", ['title' => $type, 'type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'x-variants' => ['grid', 'a'], 'x-meta' => $meta]);
            $w("sections/{$type}/variants/grid.blade.php", '<section>{{ $props[\'title\'] ?? \'\' }}</section>');
            $w("sections/{$type}/variants/a.blade.php", '<section></section>');
            if ($fixture !== []) {
                $w("sections/{$type}/fixture.json", $fixture);
            }
        };
        $sec('hero', ['owner' => 'platform', 'price_mode' => 'free', 'status' => 'listed']);
        $sec('p9_gallery', ['owner' => 'partner:9', 'price_mode' => 'paid', 'status' => 'listed'], ['title' => '画廊示例', 'items' => [['title' => 'x']]]);
        $sec('pro_banner', ['owner' => 'platform', 'price_mode' => 'paid', 'status' => 'listed']);
    }
}
