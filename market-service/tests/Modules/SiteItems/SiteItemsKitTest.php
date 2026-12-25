<?php

namespace Tests\Modules\SiteItems;

use Database\Seeders\PricingSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Listing\MbFakes;
use Tests\TestCase;

/**
 * Q1 ↔ Q2 / Q5（Q2-包格式 §1 最终键名、§7.2 status、§7.3 submit；Q5 MarketClient 浏览 / 授权口径）：
 *   Q2 提交（新建商品 / 已有商品新版本 / 幂等 / 伙伴与 sha 校验 / 键冲突）、审核结果与上下架回写 Q2（含失败重试）、
 *   授权按每个过审版本的键出行、Q5 浏览列表与公开截图、解压上限与 Q2 一致。
 */
final class SiteItemsKitTest extends TestCase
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

    private function siteProduct(int $company = 301): int
    {
        $cat = (int) DB::table('mkt_categories')->where('code', 'back.site_item')->value('id');
        $pid = (int) $this->postJson('/api/v1/market/partner/products', ['product_type' => 'TEMPLATE', 'template_subtype' => 'site_section', 'title' => '促销横幅区块', 'subtitle' => '首页促销',
            'description' => '<p>适合首页活动</p>', 'back_category_id' => $cat, 'media' => ['a.png', 'b.png', 'c.png']], $this->gw($company, 10, 'admin'))->assertOk()->json('data.id');
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/skus', ['name' => '买断', 'pricing_mode' => 'ONE_TIME', 'list_price_cents' => 19900], $this->gw($company, 10, 'admin'))->assertOk();

        return $pid;
    }

    private function submit(int $kitVid, string $installedKey, string $version, array $over = [], ?string $zip = null)
    {
        $zip ??= self::sectionZip();
        $this->kitPackages[$kitVid] = $zip;

        return $this->postJson('/api/v1/internal/market/site-items/submit', $over + ['partner_id' => 31, 'company_id' => 301, 'user_id' => 10, 'kit_version_id' => $kitVid,
            'kind' => 'section', 'key' => 'promo_band', 'installed_key' => $installedKey, 'version' => $version, 'name' => '促销横幅', 'description' => '大图横幅',
            'sha256' => hash('sha256', $zip), 'bytes' => strlen($zip), 'note' => '首发'], $this->internal('site-service'));
    }

    /** FD7 线上发现：Q2 的 sha256 / X-Kit-Sha256 是内容哈希（不是 zip 字节哈希），要能通过；乱填的仍拒 */
    public function test_q2_submit_accepts_q2_content_hash(): void
    {
        $this->kitContentSha = true;
        $zip = self::sectionZip();
        $content = \App\Modules\SiteItems\Services\KitClient::contentHash($zip);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $content);
        $this->assertNotSame(hash('sha256', $zip), $content);
        $this->submit(80, 'pk31_promo_band_1', '1.0.0', ['sha256' => str_repeat('b', 64)], $zip)->assertStatus(422)->assertJsonPath('code', 'SITE_PACKAGE_MISMATCH');
        $res = $this->submit(81, 'pk31_promo_band_1', '1.0.0', ['sha256' => $content], $zip)->assertOk();
        $this->assertSame('NEEDS_LISTING', $res->json('data.status'));
        $this->assertSame(81, (int) DB::table('mks_site_packages')->where('product_id', (int) $res->json('data.product_id'))->value('kit_version_id'));
    }

    public function test_q2_submit_new_product_needs_listing_and_is_idempotent_and_guarded(): void
    {
        // 口令
        $this->postJson('/api/v1/internal/market/site-items/submit', [])->assertStatus(403);
        // 伙伴身份 / sha / installed_key 校验
        $this->submit(70, 'pk31_promo_band_1', '1.0.0', ['partner_id' => 32])->assertStatus(403)->assertJsonPath('code', 'PARTNER_MISMATCH');
        $this->submit(70, 'pk32_promo_band_1', '1.0.0')->assertStatus(422);
        $this->kitPackages[71] = self::sectionZip();
        $this->postJson('/api/v1/internal/market/site-items/submit', ['partner_id' => 31, 'company_id' => 301, 'user_id' => 10, 'kit_version_id' => 71, 'kind' => 'section', 'key' => 'promo_band',
            'installed_key' => 'pk31_promo_band_1', 'version' => '1.0.0', 'sha256' => str_repeat('a', 64)], $this->internal('site-service'))->assertStatus(422)->assertJsonPath('code', 'SITE_PACKAGE_MISMATCH');
        $this->submit(72, 'pk31_promo_band_1', '1.0.0', [], self::sectionZip(['templates/default.mustache' => '<div onclick="x()">{{title}}</div>']))
            ->assertStatus(422)->assertJsonPath('code', 'SITE_PACKAGE_INVALID');
        $this->assertSame(0, DB::table('mks_site_packages')->count());

        // 新素材：建 DRAFT 商品 + 版本；资料（截图 / 规格）不齐 → NEEDS_LISTING
        $res = $this->submit(73, 'pk31_promo_band_1', '1.0.0')->assertOk();
        $this->assertTrue($res->json('data.created'));
        $this->assertSame('NEEDS_LISTING', $res->json('data.status'));
        $this->assertSame('pk31_promo_band_1', $res->json('data.installed_key'));
        $this->assertNull($res->json('data.review_id'));
        $pid = (int) $res->json('data.product_id');
        $p = DB::table('mkt_products')->where('id', $pid)->first();
        $this->assertSame([31, 'DRAFT', 'site_section', '促销横幅'], [(int) $p->owner_partner_id, $p->status, $p->template_subtype, $p->title]);
        $this->assertSame(73, (int) DB::table('mks_site_packages')->where('product_id', $pid)->value('kit_version_id'));
        // 幂等
        $again = $this->submit(73, 'pk31_promo_band_1', '1.0.0')->assertOk();
        $this->assertSame($pid, (int) $again->json('data.product_id'));
        $this->assertFalse($again->json('data.created'));
        $this->assertSame(1, DB::table('mks_site_packages')->count());
        // 开关关 → 不收
        config(['market.features.site_items' => false]);
        $this->submit(74, 'pk31_promo_band_2', '1.1.0')->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
    }

    public function test_q2_submit_new_version_review_writes_back_and_licenses_cover_every_key(): void
    {
        $pid = $this->siteProduct();
        // 市场直传首版：序号 1，不回写（不是 Q2 的版本）
        $v1 = (int) $this->post('/api/v1/market/partner/site-items/products/'.$pid.'/package', ['version' => '1.0.0', 'file' => UploadedFile::fake()->createWithContent('p.zip', self::sectionZip())],
            $this->gw(301, 10, 'admin') + ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.site_key', 'pk31_promo_band_1')->json('data.version_id');
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk();
        $this->postJson('/api/v1/market/admin/reviews/'.DB::table('mkl_reviews')->where('version_id', $v1)->value('id').'/approve', [], $this->admin())->assertOk();
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/publish', [], $this->gw(301))->assertOk();
        $this->assertSame([], $this->kitStatus);

        // Q2 提交新版本 → 已有商品、直接提审
        $res = $this->submit(80, 'pk31_promo_band_2', '1.1.0', [], self::sectionZip(['templates/default.mustache' => '<div class="v2">{{title}}</div>']))->assertOk();
        $this->assertSame($pid, (int) $res->json('data.product_id'));
        $this->assertSame('IN_REVIEW', $res->json('data.status'));
        $rid = (int) $res->json('data.review_id');
        $this->assertGreaterThan(0, $rid);
        // 键被占用（同一素材两个渠道）
        $this->submit(81, 'pk31_promo_band_1', '1.2.0')->assertStatus(422)->assertJsonPath('data.errors.0.code', 'site_key_conflict');

        // 过审 → listed 回写（带市场商品 / 版本、价格模式）
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin())->assertOk();
        $this->assertSame(80, $this->kitStatus[0][0]);
        $this->assertSame('listed', $this->kitStatus[0][1]['status']);
        $this->assertSame('paid', $this->kitStatus[0][1]['price_mode']);
        $this->assertSame($pid, $this->kitStatus[0][1]['market_product_id']);
        $this->getJson('/api/v1/internal/market/site-items/kit-status?kit_version_ids=80,999', $this->internal('site-service'))->assertOk()
            ->assertJsonPath('data.items.80.status', 'listed')->assertJsonPath('data.items.80.synced', true)->assertJsonPath('data.items.80.installed_key', 'pk31_promo_band_2');

        // 授权：同一授权覆盖该商品所有过审版本的键（站点里可能还用着旧键）
        app(\App\Modules\License\Services\Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ADMIN', 'source_ref' => 't:2']);
        $lic = $this->getJson('/api/v1/internal/market/site-licenses?company_id=5', $this->internal('site-service'))->assertOk();
        $this->assertSame(['pk31_promo_band_2', 'pk31_promo_band_1'], array_column($lic->json('data.items'), 'item_key'));
        $this->assertSame(['1.1.0', '1.0.0'], array_column($lic->json('data.items'), 'version'));
        $this->assertSame(['ACTIVE', 'ACTIVE'], array_column($lic->json('data.items'), 'state'));

        // 下架 → offline；回写失败记下，命令重试
        $this->kitStatusDown = true;
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/unpublish', [], $this->gw(301))->assertOk();
        $row = DB::table('mks_site_packages')->where('kit_version_id', 80)->first();
        $this->assertSame('offline', $row->kit_status);
        $this->assertNull($row->kit_synced_at);
        $this->assertNotNull($row->kit_error);
        $this->kitStatusDown = false;
        $this->artisan('market:site-items-kit-sync')->assertExitCode(0);
        $this->assertSame('offline', end($this->kitStatus)[1]['status']);
        $this->assertNotNull(DB::table('mks_site_packages')->where('kit_version_id', 80)->value('kit_synced_at'));
        // 重新上架 → 重新 listed
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/publish', [], $this->gw(301))->assertOk();
        $this->assertSame('listed', end($this->kitStatus)[1]['status']);

        // Q2 再提交一版，人工驳回 → rejected 回写（带原因）
        $rid3 = (int) $this->submit(82, 'pk31_promo_band_3', '1.3.0', [], self::sectionZip(['templates/default.mustache' => '<div class="v3">{{title}}</div>']))->assertOk()->json('data.review_id');
        $this->postJson('/api/v1/market/admin/reviews/'.$rid3.'/reject', ['reason_code' => 'INFO_MISMATCH', 'reason' => '截图与实际不符'], $this->admin())->assertOk();
        $last = end($this->kitStatus);
        $this->assertSame([82, 'rejected'], [$last[0], $last[1]['status']]);
        $this->assertStringContainsString('截图与实际不符', $last[1]['reason']);
    }

    public function test_browse_list_for_q5_and_public_shots(): void
    {
        $this->artisan('market:site-items-seed')->assertExitCode(0);
        $pid = $this->siteProduct();
        $vid = (int) $this->post('/api/v1/market/partner/site-items/products/'.$pid.'/package', ['version' => '1.0.0', 'file' => UploadedFile::fake()->createWithContent('p.zip', self::sectionZip())],
            $this->gw(301, 10, 'admin') + ['Accept' => 'application/json'])->assertOk()->json('data.version_id');
        $code = (string) DB::table('mkt_products')->where('id', $pid)->value('code');
        $this->get('/api/v1/market/public/site-items/'.$code.'/shots/0')->assertStatus(404); // 未上架：不公开
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk();
        $this->postJson('/api/v1/market/admin/reviews/'.DB::table('mkl_reviews')->where('version_id', $vid)->value('id').'/approve', [], $this->admin())->assertOk();
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/publish', [], $this->gw(301))->assertOk();

        $this->getJson('/api/v1/internal/market/site-items')->assertStatus(403);
        $all = $this->getJson('/api/v1/internal/market/site-items?size=50', $this->internal('site-service'))->assertOk();
        $this->assertSame(4, $all->json('data.total'));
        $this->assertSame('platform', $all->json('data.items.0.owner'), '官方排前面');
        $sec = $this->getJson('/api/v1/internal/market/site-items?subtype=site_section', $this->internal('site-service'))->assertOk();
        $this->assertSame(1, $sec->json('data.total'));
        $it = $sec->json('data.items.0');
        $this->assertSame(['pk31_promo_band_1', 'site_section', 'partner:31', 'paid', 19900, '1.0.0'], [$it['item_key'], $it['subtype'], $it['owner'], $it['price_mode'], $it['price_from_cents'], $it['version']]);
        $this->assertSame('/api/v1/market/public/site-items/'.$code.'/shots/0', $it['screenshots'][0]);
        // 规格全停用：不能显示免费（页面显示「收费」）
        DB::table('mkt_skus')->where('product_id', $pid)->update(['status' => 'DISABLED']);
        $off = $this->getJson('/api/v1/internal/market/site-items?subtype=site_section', $this->internal('site-service'))->json('data.items.0');
        $this->assertSame(['paid', null, null], [$off['price_mode'], $off['price_from_cents'], $off['pricing_mode']]);
        DB::table('mkt_skus')->where('product_id', $pid)->update(['status' => 'ACTIVE']);
        $this->assertSame($it['screenshots'][0], $it['cover'], 'media 不是安全地址时用第一张截图');
        $this->get($it['screenshots'][0])->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->assertSame(3, $this->getJson('/api/v1/internal/market/site-items?subtype=site_theme&owner=platform', $this->internal('site-service'))->json('data.total'));
        $this->assertSame(0, $this->getJson('/api/v1/internal/market/site-items?q='.urlencode('不存在'), $this->internal('site-service'))->json('data.total'));
        $this->assertSame(1, $this->getJson('/api/v1/internal/market/site-items?q='.urlencode('促销'), $this->internal('site-service'))->json('data.total'));
    }

    public function test_unpack_limits_match_q2(): void
    {
        $files = [];
        for ($i = 0; $i < 65; $i++) {
            $files['images/i'.$i.'.png'] = self::png();
        }
        $res = app(\App\Modules\SiteItems\Services\PackageInspector::class)->inspect(self::sectionZip($files), 'section');
        $this->assertContains('too_many_files', array_column($res['errors'], 'code'));
        $this->assertSame(64, config('market_site_items.max_entries'));
        $this->assertSame(12 * 1024 * 1024, config('market_site_items.max_unpacked_bytes'));
    }
}
