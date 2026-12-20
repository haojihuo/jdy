<?php

namespace Tests\Modules\SiteItems;

use App\Modules\Catalog\Support\Types;
use App\Modules\Core\Services\Features;
use App\Modules\SiteItems\Services\PackageInspector;
use Database\Seeders\PricingSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Listing\MbFakes;
use Tests\TestCase;

/**
 * Q1 · 官网素材商品与审核（契约 29 J1–J4、§3 安全必测）：
 *   包检查（模板注入 / CSS 注入 / 夹带脚本 / 伪装图片 / 路径穿越 / 大小）、Q2 校验 / 桩 / 不可用、
 *   上传 → 提审 → 自动检查 → 人审（双人）→ 发布（不经 installer）、预览接口、授权查询（跨企业）、包下载放行条件、开关、官方种子。
 */
final class SiteItemsTest extends TestCase
{
    use MbFakes;
    use SiteKitFakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PricingSeeder::class);
        $this->fakeKit();
        $this->fakeUpstreams();
        $this->partner(301, 31);
    }

    private function siteProduct(int $company = 301, string $subtype = 'site_section', int $price = 19900): int
    {
        $cat = (int) DB::table('mkt_categories')->where('code', 'back.site_item')->value('id');
        $res = $this->postJson('/api/v1/market/partner/products', ['product_type' => 'TEMPLATE', 'template_subtype' => $subtype, 'title' => '促销横幅区块', 'subtitle' => '首页促销',
            'description' => '<p>适合首页活动</p>', 'back_category_id' => $cat, 'media' => ['a.png', 'b.png', 'c.png']], $this->gw($company, 10, 'admin'))->assertOk();
        $pid = (int) $res->json('data.id');
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/skus', ['name' => '买断', 'pricing_mode' => 'ONE_TIME', 'list_price_cents' => $price], $this->gw($company, 10, 'admin'))->assertOk();

        return $pid;
    }

    private function upload(int $pid, string $zip, string $version = '1.0.0', int $company = 301)
    {
        return $this->post('/api/v1/market/partner/site-items/products/'.$pid.'/package',
            ['version' => $version, 'file' => UploadedFile::fake()->createWithContent('pkg.zip', $zip)], $this->gw($company, 10, 'admin') + ['Accept' => 'application/json']);
    }

    public function test_types_and_categories(): void
    {
        $this->assertContains('site_theme', Types::TEMPLATE_SUBTYPES);
        $this->assertSame('SITE_ITEM', Types::fulfillType('TEMPLATE', 'site_section'));
        $this->assertSame('INSTALL', Types::fulfillType('TEMPLATE', 'form'));
        $this->assertNull(Types::modeError('TEMPLATE', 'SUBSCRIPTION', 'MANAGED', 'site_theme'));
        $this->assertNotNull(Types::modeError('TEMPLATE', 'SUBSCRIPTION', 'MANAGED', 'form'));
        $this->assertSame('官网建设', DB::table('mkt_categories')->where('code', 'back.site_build')->value('name'));
        $this->assertSame('IT_SERVICE', DB::table('mkt_categories')->where('code', 'back.site_build')->value('tax_code'));
        $root = (int) DB::table('mkt_categories')->where('code', 'front.website')->value('id');
        $this->assertSame(3, DB::table('mkt_categories')->where('parent_id', $root)->count());
    }

    public function test_inspector_accepts_valid_and_rejects_injections(): void
    {
        $i = new PackageInspector;
        $ok = $i->inspect(self::sectionZip(), 'section');
        $this->assertTrue($ok['ok'], json_encode($ok['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(['default', 'split'], $ok['meta']['variants']);

        $bad = [
            'script tag' => [['templates/default.mustache' => '<div><script>alert(1)</script></div>'], 'tag_script'],
            'script split' => [['templates/default.mustache' => '<div><scr{{x}}ipt>alert(1)</script></div>'], 'tag_script'],
            'event attr' => [['templates/default.mustache' => '<img src="images/bg.png" onerror="alert(1)">'], 'event_attr'],
            'js href' => [['templates/default.mustache' => '<a href="jav&#x61;script:alert(1)">x</a>'], 'protocol'],
            'triple' => [['templates/default.mustache' => '<div>{{{title}}}</div>'], 'raw_output'],
            'ampersand' => [['templates/default.mustache' => '<div>{{&title}}</div>'], 'tag_forbidden'],
            'partial' => [['templates/default.mustache' => '<div>{{> /etc/passwd}}</div>'], 'tag_forbidden'],
            'delimiter' => [['templates/default.mustache' => '{{=<% %>=}}<% title %>'], 'tag_forbidden'],
            'func call' => [['templates/default.mustache' => '<div>{{ system("id") }}</div>'], 'tag_name'],
            'unbalanced' => [['templates/default.mustache' => '{{#items}}<i></i>'], 'unbalanced'],
            'iframe' => [['templates/default.mustache' => '<iframe src="images/bg.png"></iframe>'], 'tag_iframe'],
            'external img' => [['templates/default.mustache' => '<img src="https://evil.example/x.png">'], 'external_ref'],
            'unknown behavior' => [['templates/default.mustache' => '<div data-jdy-eval="1"></div>'], 'behavior'],
            'css import' => [['style.css' => '@import url(images/bg.png);'], 'css_forbidden'],
            'css expression' => [['style.css' => '.a{width:expression(alert(1))}'], 'css_forbidden'],
            'css external url' => [['style.css' => '.a{background:url(https://evil.example/t.gif)}'], 'css_url'],
            'css escape' => [['style.css' => '.a{background:u\\72l(https://evil.example/)}'], 'css_escape'],
            'css behavior' => [['style.css' => '.a{behavior:url(images/bg.png)}'], 'css_forbidden'],
            'inline style url' => [['templates/split.mustache' => '<div style="background:url(//evil.example/x)">{{title}}</div>'], 'css_url'],
            'js file' => [['app.js' => 'alert(1)'], 'file_type'],
            'php file' => [['x.php' => '<?php system($_GET[1]);'], 'file_type'],
            'svg file' => [['images/x.svg' => '<svg onload="alert(1)"/>'], 'file_type'],
            'html as png' => [['images/fake.png' => '<html><script>alert(1)</script></html>'], 'image_type'],
            'traversal' => [['../evil.css' => '.a{}'], 'bad_path'],
            'hidden file' => [['.htaccess.css' => '.a{}'], 'bad_path'],
            'fixture xss' => [['fixture.json' => '{"title":"<script>alert(1)</script>"}'], 'tag_script'],
            'no manifest' => [['manifest.json' => null], 'missing'],
            'no template' => [['templates/default.mustache' => null, 'templates/split.mustache' => null], 'missing'],
        ];
        foreach ($bad as $label => [$files, $code]) {
            $r = $i->inspect(self::sectionZip($files), 'section');
            $this->assertFalse($r['ok'], $label);
            $this->assertContains($code, array_column($r['errors'], 'code'), $label.': '.json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        }
        // FD7 线上发现：Q2-包格式 §4.1 / §6 的写法（输出助手、@number、数组下标、轮播子属性、style 里的 url({{img:}})）要能过
        $q2 = '<div data-jdy-carousel data-jdy-autoplay data-jdy-interval="5">{{#props.slides}}<div data-jdy-slide style="background-image:url({{img:image}})">'
            .'<h2>{{nl2br:title}}</h2><a href="{{url:button.link}}">{{button.text}}</a><span>{{@number}}</span></div>{{/props.slides}}'
            .'<button type="button" data-jdy-prev></button><button type="button" data-jdy-next></button><button type="button" data-jdy-dot></button></div>'
            .'{{#props.slides.0}}<div>{{rich:props.intro}}<img src="{{pkg:images/bg.png}}" srcset="{{srcset:image}}"><a href="{{img:image}}" data-jdy-lightbox></a></div>{{/props.slides.0}}'
            .'<div data-jdy-tabs><button type="button" data-jdy-tab></button><div data-jdy-panel></div></div><div data-jdy-accordion><button type="button" data-jdy-toggle></button></div>';
        $r = $i->inspect(self::sectionZip(['templates/default.mustache' => $q2]), 'section');
        $this->assertTrue($r['ok'], json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        foreach ([
            'unknown helper' => ['<div>{{eval:title}}</div>', 'tag_name'],
            'helper on section' => ['{{#url:items}}<i></i>{{/url:items}}', 'tag_name'],
            'helper junk' => ['<a href="{{url:javascript:alert(1)}}">x</a>', 'tag_name'],
            'pkg traversal' => ['<img src="{{pkg:../x.png}}">', 'tag_name'],
            'unknown at' => ['<div>{{@root}}</div>', 'tag_name'],
            'still unknown behavior' => ['<div data-jdy-script="1"></div>', 'behavior'],
            'inline style ext url' => ['<div style="background-image:url(https://evil.example/x.png)">x</div>', 'css_url'],
        ] as $label => [$tpl, $code]) {
            $r = $i->inspect(self::sectionZip(['templates/default.mustache' => $tpl]), 'section');
            $this->assertContains($code, array_column($r['errors'], 'code'), $label.': '.json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        }
        // 包类型对不上 / 不是 zip / 超过 5MB
        $this->assertContains('kind_mismatch', array_column($i->inspect(self::sectionZip(), 'theme')['errors'], 'code'));
        $this->assertContains('not_zip', array_column($i->inspect('<html></html>', 'section')['errors'], 'code'));
        $big = self::sectionZip(['images/big.png' => self::png().random_bytes(5 * 1024 * 1024)]);
        $this->assertContains('too_large', array_column($i->inspect($big, 'section')['errors'], 'code'));
    }

    public function test_full_listing_flow_without_installer(): void
    {
        $pid = $this->siteProduct();
        // 普通「打包」被引导到素材包上传
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/build', ['version' => '1.0.0', 'system_id' => 7], $this->gw(301))->assertStatus(422);
        $res = $this->upload($pid, self::sectionZip())->assertOk();
        $vid = (int) $res->json('data.version_id');
        $this->assertSame('pk31_promo_band_1', $res->json('data.site_key'));
        $this->assertSame('PASSED', $res->json('data.check_status'));
        $this->assertSame('test-site-kit-token', $this->kitCalls[0]['token']);
        $this->assertSame('DONE', DB::table('mkl_builds')->where('version_id', $vid)->value('status'));
        // 同版本号不能重复；别家伙伴传不进来
        $this->upload($pid, self::sectionZip())->assertStatus(409);
        $this->partner(305, 35);
        $this->upload($pid, self::sectionZip(), '1.0.1', 305)->assertStatus(404);
        $this->getJson('/api/v1/market/partner/site-items/versions/'.$vid.'/shots/0', $this->gw(305))->assertStatus(404);
        $this->get('/api/v1/market/partner/site-items/versions/'.$vid.'/shots/0', $this->gw(301))->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301, 10))->assertOk()->assertJsonPath('data.status', 'MANUAL');
        $this->assertSame([], $this->tasks, '官网素材不能创建任何 installer 任务');
        $rv = DB::table('mkl_reviews')->where('product_id', $pid)->first();
        $this->assertContains('SITE_ITEM', json_decode($rv->flags, true));
        $this->assertSame('MANUAL_REVIEW', DB::table('mkt_product_versions')->where('id', $vid)->value('review_status'));
        // 审核页：素材元数据 + 预览（三套官方主题 × 电脑 / 手机）
        $item = $this->getJson('/api/v1/market/admin/reviews/'.$rv->id.'/site-item', $this->admin())->assertOk();
        $this->assertCount(6, $item->json('data.preview.items'));
        $this->assertSame('remote', $item->json('data.preview.source'));
        $this->get('/api/v1/market/admin/reviews/'.$rv->id.'/site-shots/1', $this->admin())->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/api/v1/market/admin/reviews/'.$rv->id.'/site-shots/9', $this->admin())->assertStatus(404);
        // 企业端看不到审核中的商品
        $code = DB::table('mkt_products')->where('id', $pid)->value('code');
        $this->getJson('/api/v1/market/site-items/'.$code, $this->gw(5))->assertStatus(404);

        $this->postJson('/api/v1/market/admin/reviews/'.$rv->id.'/approve', ['note' => 'ok'], $this->admin())->assertOk()->assertJsonPath('data.status', 'RELEASED');
        $this->assertSame([], $this->tasks, '通过后也不签名');
        $this->assertSame('RELEASED', DB::table('mkt_product_versions')->where('id', $vid)->value('review_status'));
        $this->assertSame('APPROVED', DB::table('mkt_products')->where('id', $pid)->value('status'));
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/publish', [], $this->gw(301))->assertOk();
        $this->assertSame('ON_SALE', DB::table('mkt_products')->where('id', $pid)->value('status'));

        // 企业端详情、截图、预览
        $show = $this->getJson('/api/v1/market/site-items/'.$code, $this->gw(5))->assertOk();
        $this->assertSame('section', $show->json('data.product.kind'));
        $this->assertSame(['*'], $show->json('data.package.themes'));
        $this->assertNull($show->json('data.license'));
        $this->assertArrayNotHasKey('check', $show->json('data.package'));
        $this->get('/api/v1/market/site-items/'.$code.'/shots/0', $this->gw(5))->assertOk()->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->getJson('/api/v1/market/site-items/'.$code.'/preview?device=mobile', $this->gw(5))->assertOk()->assertJsonCount(3, 'data.items');

        // 新版本：key 不能换；版本号要变大；新版本再审
        $this->upload($pid, self::sectionZip([], ['key' => 'other_band', 'section_type' => 'other_band']), '1.1.0')->assertStatus(422)->assertJsonPath('data.errors.0.code', 'key_changed');
        $this->upload($pid, self::sectionZip(), '0.9.0')->assertStatus(422);
        $v2 = (int) $this->upload($pid, self::sectionZip(['templates/default.mustache' => '<div class="pb2">{{title}}</div>']), '1.1.0')->assertOk()->json('data.version_id');
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk()->assertJsonPath('data.status', 'MANUAL');
        $this->assertSame('MANUAL_REVIEW', DB::table('mkt_product_versions')->where('id', $v2)->value('review_status'));
        $this->assertSame('ON_SALE', DB::table('mkt_products')->where('id', $pid)->value('status'), '改版本不影响在售');
    }

    public function test_kit_reject_stub_and_down(): void
    {
        $pid = $this->siteProduct();
        $this->kitMode = 'reject';
        $this->upload($pid, self::sectionZip())->assertStatus(422)->assertJsonPath('code', 'SITE_PACKAGE_INVALID')->assertJsonPath('data.errors.0.code', 'unknown_var');
        $this->assertSame(0, DB::table('mkt_product_versions')->where('product_id', $pid)->count(), '检查不过不占版本号');
        // 本地规则不过时根本不调 Q2
        $before = count($this->kitCalls);
        $this->upload($pid, self::sectionZip(['templates/default.mustache' => '<script>1</script>']))->assertStatus(422)->assertJsonPath('data.errors.0.code', 'tag_script');
        $this->assertSame($before, count($this->kitCalls));
        $this->kitMode = 'down';
        $this->upload($pid, self::sectionZip())->assertStatus(503)->assertJsonPath('code', 'SITE_KIT_UNAVAILABLE');
        $this->kitMode = 'missing';
        $res = $this->upload($pid, self::sectionZip())->assertOk()->assertJsonPath('data.check_status', 'STUB');
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk()->assertJsonPath('data.status', 'MANUAL');
        $flags = json_decode((string) DB::table('mkl_reviews')->where('product_id', $pid)->value('flags'), true);
        $this->assertContains('KIT_STUB', $flags);
        $this->assertContains('PREVIEW_UNAVAILABLE', $flags);
        $this->assertNotNull($res->json('data.version_id'));
    }

    public function test_review_time_recheck_mobile_render_failure_rejects_and_kit_down_can_rerun(): void
    {
        $pid = $this->siteProduct();
        $this->upload($pid, self::sectionZip())->assertOk();
        $this->kitMode = 'mobile_fail';
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk()->assertJsonPath('data.status', 'REJECTED')->assertJsonPath('data.reason_code', 'QUALITY');
        $this->assertSame('REJECTED', DB::table('mkt_products')->where('id', $pid)->value('status'));

        $pid2 = $this->siteProduct();
        $this->kitMode = 'ok';
        $this->upload($pid2, self::sectionZip([], ['key' => 'band_two', 'section_type' => 'band_two']))->assertOk();
        $this->kitMode = 'down';
        $this->postJson('/api/v1/market/partner/products/'.$pid2.'/submit', [], $this->gw(301))->assertOk()->assertJsonPath('data.status', 'RUNNING');
        $rid = (int) DB::table('mkl_reviews')->where('product_id', $pid2)->value('id');
        $this->kitMode = 'ok';
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/rerun', [], $this->admin())->assertOk()->assertJsonPath('data.status', 'MANUAL');
        $this->assertSame([], $this->tasks);
    }

    public function test_tampered_storage_is_rejected_at_review(): void
    {
        $pid = $this->siteProduct();
        $sha = $this->upload($pid, self::sectionZip())->assertOk()->json('data.sha256');
        $path = DB::table('mks_site_packages')->where('product_id', $pid)->value('path');
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, self::sectionZip(['templates/default.mustache' => '<script>evil()</script>']));
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk()->assertJsonPath('data.status', 'REJECTED')->assertJsonPath('data.reason_code', 'SECURITY');
        $this->assertNotEmpty($sha);
    }

    public function test_platform_self_operated_needs_second_reviewer(): void
    {
        $cat = (int) DB::table('mkt_categories')->where('code', 'back.site_item')->value('id');
        $pid = (int) $this->postJson('/api/v1/market/admin/products', ['product_type' => 'TEMPLATE', 'template_subtype' => 'site_theme', 'title' => '官方付费主题', 'description' => '<p>x</p>',
            'back_category_id' => $cat, 'media' => ['a', 'b', 'c']], $this->admin(900))->assertOk()->json('data.id');
        $this->postJson('/api/v1/market/admin/products/'.$pid.'/skus', ['name' => '订阅', 'pricing_mode' => 'SUBSCRIPTION', 'install_mode' => 'MANAGED', 'period_months' => 12, 'list_price_cents' => 9900], $this->admin(900))->assertOk();
        $zip = self::zip(['manifest.json' => json_encode(['format' => 1, 'kind' => 'theme', 'key' => 'gold', 'name' => '金色', 'version' => '1.0.0', 'base' => 'steady-blue', 'tokens' => ['--p' => '#cc9900']]),
            'style.css' => ':root{--c:#c90}', 'screenshots/a.png' => self::png()]);
        $this->post('/api/v1/market/admin/listing/site-items/products/'.$pid.'/package', ['version' => '1.0.0', 'file' => UploadedFile::fake()->createWithContent('t.zip', $zip)],
            $this->admin(900) + ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.site_key', 'gold');
        $this->postJson('/api/v1/market/admin/listing/products/'.$pid.'/submit', [], $this->admin(900))->assertOk()->assertJsonPath('data.status', 'MANUAL');
        $rid = (int) DB::table('mkl_reviews')->where('product_id', $pid)->value('id');
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'RELEASED');
        // 主题预览：只在自己身上渲染
        $item = $this->getJson('/api/v1/market/admin/reviews/'.$rid.'/site-item', $this->admin())->assertOk();
        $this->assertSame(['gold'], $item->json('data.preview.themes'));
    }

    public function test_kit_client_reads_q2_wire_shapes(): void
    {
        $kit = new class extends \App\Modules\SiteItems\Services\KitClient
        {
            protected function call(string $path, array $body): ?array
            {
                return str_ends_with($path, '/validate')
                    ? ['ok' => true, 'errors' => [], 'warnings' => [['file' => 'manifest.json', 'code' => 'KIT_BEHAVIOR_UNUSED', 'message' => 'x']],
                        'render' => ['steady-blue' => ['ok' => true], 'tech-dark' => ['ok' => false]]]
                    : ['html' => ['steady-blue' => '<!doctype html><p>a</p>', 'tech-dark' => '']];
            }
        };
        $v = $kit->validate('section', 'zip');
        $this->assertFalse($v['ok']);
        $this->assertSame('RENDER_FAILED', $v['errors'][0]['code']);
        $this->assertSame('manifest.json', $v['warnings'][0]['path']);
        $p = $kit->preview('section', 'zip', ['steady-blue', 'tech-dark']);
        $this->assertCount(4, $p['items']);
        $this->assertTrue($p['items'][0]['ok']);
        $this->assertStringContainsString('<p>a</p>', (string) $p['items'][1]['html']);
        $this->assertFalse($p['items'][2]['ok']);
    }

    public function test_switch_off_blocks_writes_only(): void
    {
        $pid = $this->siteProduct();
        Features::override(['site_items' => false]);
        $this->upload($pid, self::sectionZip())->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
        $this->post('/api/v1/market/partner/site-items/check', ['kind' => 'section', 'package_b64' => base64_encode(self::sectionZip())], $this->gw(301) + ['Accept' => 'application/json'])->assertStatus(403);
        $this->getJson('/api/v1/market/partner/site-items/products/'.$pid.'/packages', $this->gw(301))->assertOk();
        Features::override(['site_items' => true]);
        $this->postJson('/api/v1/market/partner/site-items/check', ['kind' => 'section', 'package_b64' => base64_encode(self::sectionZip())], $this->gw(301))->assertOk()->assertJsonPath('data.ok', true);
        $this->postJson('/api/v1/market/partner/site-items/check', ['kind' => 'section', 'package_b64' => '!!!'], $this->gw(301))->assertStatus(422);
        // 不是伙伴不能自检
        $this->postJson('/api/v1/market/partner/site-items/check', ['kind' => 'section', 'package_b64' => base64_encode(self::sectionZip())], $this->gw(399))->assertStatus(404);
    }

    public function test_official_seed_and_internal_licenses(): void
    {
        $this->artisan('market:site-items-seed')->assertExitCode(0);
        $this->artisan('market:site-items-seed')->assertExitCode(0); // 幂等
        $this->assertSame(3, DB::table('mkt_products')->where('template_subtype', 'site_theme')->where('owner_partner_id', 0)->where('status', 'ON_SALE')->count());
        $this->assertSame(3, DB::table('mks_site_packages')->where('builtin', '1')->count());
        // 内部口：口令
        $this->getJson('/api/v1/internal/market/site-licenses?company_id=5')->assertStatus(403);
        $d = $this->getJson('/api/v1/internal/market/site-licenses?company_id=5', $this->internal('site-service'))->assertOk();
        $this->assertSame([], $d->json('data.items'));
        $this->assertEqualsCanonicalizing(['steady-blue', 'clean-white', 'tech-dark'], array_column($d->json('data.official'), 'site_key'));
        $this->getJson('/api/v1/internal/market/site-licenses', $this->internal('site-service'))->assertStatus(422);
        // 内置主题详情：没有包，预览回 builtin
        $this->getJson('/api/v1/market/site-items/com.platform.site.theme.tech-dark/preview', $this->gw(5))->assertOk()->assertJsonPath('data.builtin', true)->assertJsonPath('data.theme_key', 'tech-dark');
        $this->getJson('/api/v1/market/site-items/com.platform.site.theme.tech-dark', $this->gw(5))->assertOk()->assertJsonPath('data.official_free', true);
    }

    public function test_licenses_are_per_company_and_package_download_rules(): void
    {
        $pid = $this->siteProduct();
        $vid = (int) $this->upload($pid, self::sectionZip())->json('data.version_id');
        // 审核中的版本：任何企业都下不了
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk();
        $this->get('/api/v1/internal/market/site-packages/'.$vid.'?company_id=301', $this->internal('site-service'))->assertStatus(404);
        $rid = (int) DB::table('mkl_reviews')->where('product_id', $pid)->value('id');
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin())->assertOk();
        // 已过审但未上架：别家企业没授权 → 拒；主人企业可以
        $this->get('/api/v1/internal/market/site-packages/'.$vid.'?company_id=5', $this->internal('site-service'))->assertStatus(404)->assertJsonPath('code', 'LICENSE_NOT_FOUND');
        $this->get('/api/v1/internal/market/site-packages/'.$vid.'?company_id=301', $this->internal('site-service'))->assertOk()->assertHeader('X-Package-Sha256');
        // 企业 5 有授权（发给 5，不是 6）
        $lid = app(\App\Modules\License\Services\Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ADMIN', 'source_ref' => 't:1']);
        $five = $this->getJson('/api/v1/internal/market/site-licenses?company_id=5', $this->internal('site-service'))->assertOk();
        $this->assertTrue($five->json('data.items.0.valid'));
        $this->assertSame('pk31_promo_band_1', $five->json('data.items.0.site_key'));
        $this->assertSame($vid, $five->json('data.items.0.latest_version.version_id'));
        $this->assertSame([], $this->getJson('/api/v1/internal/market/site-licenses?company_id=6', $this->internal('site-service'))->json('data.items'));
        $this->get('/api/v1/internal/market/site-packages/'.$vid.'?company_id=5', $this->internal('site-service'))->assertOk()->assertHeader('X-Licensed', '1');
        $this->get('/api/v1/internal/market/site-packages/'.$vid.'?company_id=6', $this->internal('site-service'))->assertStatus(404);
        // 授权失效（退款 / 吊销）→ valid=false，site-service 据此禁止再次发布
        app(\App\Modules\License\Services\Licenses::class)->revoke($lid, 'REFUNDED', '测试');
        $this->assertFalse($this->getJson('/api/v1/internal/market/site-licenses?company_id=5', $this->internal('site-service'))->json('data.items.0.valid'));
        $this->get('/api/v1/internal/market/site-packages/'.$vid.'?company_id=5', $this->internal('site-service'))->assertStatus(404);
        // 企业端详情看到自己的授权状态
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/publish', [], $this->gw(301))->assertOk();
        $code = DB::table('mkt_products')->where('id', $pid)->value('code');
        $this->getJson('/api/v1/market/site-items/'.$code, $this->gw(5))->assertOk()->assertJsonPath('data.license.state', 'REFUNDED')->assertJsonPath('data.license.valid', false);
        // 在售后试穿：未购企业也能拿包（site-service 试穿预览），标 X-Licensed: 0
        $this->get('/api/v1/internal/market/site-packages/'.$vid.'?company_id=6', $this->internal('site-service'))->assertOk()->assertHeader('X-Licensed', '0');
    }
}
