<?php

namespace Tests\Modules\Listing;

use App\Modules\Core\Services\Features;
use Database\Seeders\PricingSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * MB · Listing：闸门（403 / 白名单 / 角色 / 开关）、打包 → 机审 → 试装 → 人审 → 签名 → 上架全链路（MI.md §4 形状）、
 * G8 查重只标记不驳回、非法状态流转 409、自营提审人不能自审（双人）、跨企业隔离、installer 回投幂等。
 */
final class ListingTest extends TestCase
{
    use MbFakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PricingSeeder::class);
        $this->fakeUpstreams();
        $this->partner(301, 31);
    }

    public function test_gates_non_partner_role_whitelist_and_switch(): void
    {
        // 不是伙伴 → 404 PARTNER_NOT_FOUND
        $this->getJson('/api/v1/market/partner/products', $this->gw(399))->assertStatus(404)->assertJsonPath('code', 'PARTNER_NOT_FOUND');
        // engineer 只读：能看，不能建
        $this->partner(302, 32, ['engineer']);
        $this->getJson('/api/v1/market/partner/products', $this->gw(302))->assertOk();
        $this->postJson('/api/v1/market/partner/products', ['product_type' => 'APP_SYSTEM', 'title' => '测试'], $this->gw(302, 10, 'admin'))->assertStatus(403);
        // 不在白名单 → 403 LISTING_FORBIDDEN {reason: NOT_WHITELISTED}
        $this->partner(303, 33, ['owner'], [], false);
        $this->postJson('/api/v1/market/partner/products', ['product_type' => 'APP_SYSTEM', 'title' => '测试'], $this->gw(303))
            ->assertStatus(403)->assertJsonPath('code', 'LISTING_FORBIDDEN')->assertJsonPath('data.reason', 'NOT_WHITELISTED');
        // 没有上架能力
        $this->partner(304, 34, ['owner'], ['capabilities' => []]);
        $this->postJson('/api/v1/market/partner/products', ['product_type' => 'APP_SYSTEM', 'title' => '测试'], $this->gw(304))->assertStatus(403)->assertJsonPath('data.reason', 'CAPABILITY_MISSING');
        // 开关关：写 403 FEATURE_DISABLED，读照常
        Features::override(['partner_listing' => false]);
        $this->postJson('/api/v1/market/partner/products', ['product_type' => 'APP_SYSTEM', 'title' => '测试'], $this->gw(301))->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
        $this->getJson('/api/v1/market/partner/products', $this->gw(301))->assertOk();
    }

    public function test_standard_level_cannot_submit_and_cross_company_isolation(): void
    {
        $pid = $this->draftProduct(301);
        // 别的伙伴看不到、改不了（一律 404，不泄露存在性）
        $this->partner(305, 35);
        $this->getJson('/api/v1/market/partner/products/'.$pid, $this->gw(305))->assertStatus(404);
        $this->putJson('/api/v1/market/partner/products/'.$pid, ['title' => '改名'], $this->gw(305))->assertStatus(404);
        // K13：标准档能建草稿，不能提审
        $this->partner(301, 31, ['owner'], ['tier_rank' => 1, 'level' => 'STANDARD']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertStatus(403)->assertJsonPath('code', 'LISTING_FORBIDDEN');
    }

    public function test_price_is_checked_server_side(): void
    {
        $pid = $this->draftProduct(301);
        // L2 APP_SYSTEM 上限 20,000,000 分：超出 422 PRICE_OUT_OF_RANGE（前端怎么传都以规则为准）
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/skus', ['name' => '旗舰', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'list_price_cents' => 30000000],
            $this->gw(301))->assertStatus(422)->assertJsonPath('code', 'PRICE_OUT_OF_RANGE');
        // 划线价不收前端值
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/skus', ['name' => '专业', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'list_price_cents' => 50000,
            'original_price_cents' => 99999999], $this->gw(301))->assertOk();
        $this->assertNull(DB::table('mkt_skus')->where('product_id', $pid)->where('name', '专业')->value('original_price_cents'));
    }

    public function test_full_pipeline_with_mi_shapes(): void
    {
        $pid = $this->draftProduct(301);
        [$vid, $sha] = $this->buildPackage(301, $pid);
        $export = $this->lastTask('package_export');
        $this->assertSame(301, $export['company_id']);
        $this->assertSame('system', $export['payload']['kind']);
        $this->assertSame(7, $export['payload']['system_id']);
        $this->assertSame(DB::table('mkt_products')->where('id', $pid)->value('code'), $export['payload']['package']['id']);
        $this->assertSame('own', $export['payload']['source_kind']);
        $this->assertSame('DONE', DB::table('mkl_builds')->where('version_id', $vid)->value('status'));
        $this->assertNotNull(DB::table('mkt_product_versions')->where('id', $vid)->value('inventory_json'));

        // 重复回投 build.done 不重复处理
        $this->installerEvent('build.done', $export['task_id'], ['status' => 'OK', 'package_sha256' => str_repeat('b', 64)]);
        $this->assertSame($sha, DB::table('mkt_product_versions')->where('id', $vid)->value('package_sha256'));

        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk()->assertJsonPath('data.stage', 'MACHINE_REVIEW');
        $rid = (int) DB::table('mkl_reviews')->where('product_id', $pid)->value('id');
        $verify = $this->lastTask('package_verify');
        $this->assertSame('77'.$pid, $verify['payload']['build_id']);
        $this->assertSame($sha, $verify['body']['package_sha256']);
        // 同一商品不能同时两张审核单
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertStatus(409);
        // 非法流转：机审中不能人审通过
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin())->assertStatus(409);

        $this->installerEvent('verify.done', $verify['task_id'], ['passed' => true, 'gates' => ['G3' => ['status' => 'pass', 'count' => 0]], 'fingerprint' => null]);
        $smoke = $this->lastTask('smoke_install');
        $this->assertArrayNotHasKey('sandbox', $smoke['payload']);
        $this->installerEvent('smoke.done', $smoke['task_id'], ['passed' => true, 'g5' => ['status' => 'pass'], 'g6' => ['status' => 'pass', 'failed' => 0]]);
        $rv = DB::table('mkl_reviews')->where('id', $rid)->first();
        $this->assertSame('MANUAL', $rv->status);
        $this->assertContains('G6_PARTIAL', json_decode($rv->flags, true));

        // 伙伴看不到平台以外的东西：审核单里不给相似商品 id
        $this->getJson('/api/v1/market/partner/products/'.$pid.'/reviews', $this->gw(301))->assertOk()->assertJsonMissingPath('data.items.0.similar_product_id');

        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', ['note' => 'ok'], $this->admin())->assertOk()->assertJsonPath('data.status', 'SIGNING');
        $sign = $this->lastTask('package_sign');
        $this->assertFalse($sign['payload']['encrypt']);
        // 签名失败 → SIGN_FAILED，可重试
        $this->installerEvent('sign.done', $sign['task_id'], ['passed' => false, 'status' => 'FAILED', 'error' => 'key missing']);
        $this->assertSame('SIGN_FAILED', DB::table('mkl_reviews')->where('id', $rid)->value('status'));
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/retry-sign', [], $this->admin())->assertOk();
        $sign2 = $this->lastTask('package_sign');
        $this->assertNotSame($sign['task_id'], $sign2['task_id']);
        $signed = hash('sha256', 'signed:'.$sha);
        $this->installerEvent('sign.done', $sign2['task_id'], ['unsigned_sha256' => $sha, 'package_sha256' => $signed, 'key_id' => 'k1', 'content_hash' => 'ch-1']);
        // MI §3③：签名换 sha
        $v = DB::table('mkt_product_versions')->where('id', $vid)->first();
        $this->assertSame('RELEASED', $v->review_status);
        $this->assertSame($signed, $v->package_sha256);
        $this->assertSame($signed, DB::table('mkl_builds')->where('version_id', $vid)->value('signed_sha256'));
        $this->assertSame('APPROVED', DB::table('mkt_products')->where('id', $pid)->value('status'));

        $this->postJson('/api/v1/market/partner/products/'.$pid.'/publish', [], $this->gw(301))->assertOk();
        $this->assertSame('ON_SALE', DB::table('mkt_products')->where('id', $pid)->value('status'));
        // 上架事件进外发箱（伙伴评分 market.product.listed）
        $this->assertTrue(DB::table('mkt_outbox')->where('kind', 'PARTNER_EVENT')->where('payload', 'like', '%market.product.listed%')->exists());
        // 上架后进了搜索索引
        $this->assertTrue(DB::table('mks_search_docs')->where('product_id', $pid)->exists());

        // 第二版：包内容没变（content_hash 相同，sha 不同于签名包）→ MATERIAL
        [$vid2] = $this->buildPackage(301, $pid, '1.0.1', null, 'ch-1');
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk();
        $this->assertSame('MATERIAL', DB::table('mkl_reviews')->where('version_id', $vid2)->value('level'));
    }

    public function test_blocked_build_cannot_submit(): void
    {
        $pid = $this->draftProduct(301);
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/build', ['version' => '1.0.0', 'system_id' => 7], $this->gw(301))->assertOk();
        $t = $this->lastTask('package_export');
        $sha = str_repeat('c', 64);
        $this->installerEvent('build.done', $t['task_id'], ['build_id' => '9', 'status' => 'BLOCKED', 'package_sha256' => $sha, 'gates' => ['G2' => ['status' => 'fail', 'count' => 2]]]);
        $this->assertSame('BLOCKED', DB::table('mkl_builds')->where('task_id', $t['task_id'])->value('status'));
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertStatus(409);
    }

    public function test_g8_duplicate_flags_but_never_auto_rejects_and_security_reject(): void
    {
        // 先让伙伴 31 的商品过审（直接写指纹：走完整链路见上一个用例）
        $a = $this->draftProduct(301);
        [$va] = $this->buildPackage(301, $a);
        $this->postJson('/api/v1/market/partner/products/'.$a.'/submit', [], $this->gw(301))->assertOk();
        $this->installerEvent('verify.done', $this->lastTask('package_verify')['task_id'], ['passed' => true]);

        // 另一伙伴提交结构完全一样的包
        $this->partner(306, 36);
        $b = $this->draftProduct(306, '隐患排查系统 B');
        $this->buildPackage(306, $b, '1.0.0', null, 'ch-b');
        $this->postJson('/api/v1/market/partner/products/'.$b.'/submit', [], $this->gw(306))->assertOk();
        $this->installerEvent('verify.done', $this->lastTask('package_verify')['task_id'], ['passed' => true]);
        $rv = DB::table('mkl_reviews')->where('product_id', $b)->first();
        $this->assertGreaterThanOrEqual(0.95, (float) $rv->similarity);
        $this->assertContains('DUPLICATE_SUSPECTED', json_decode($rv->flags, true));
        $this->assertSame('RUNNING', $rv->status); // 只标记，继续走试装 / 人审

        // 机审 G2 失败 → 驳回原因码 DATA_RESIDUE，评分事件带 security
        $c = $this->draftProduct(306, '其他系统');
        $this->buildPackage(306, $c, '1.0.0', $this->inventory(['甲', '乙']), 'ch-c');
        $this->postJson('/api/v1/market/partner/products/'.$c.'/submit', [], $this->gw(306))->assertOk();
        $this->installerEvent('verify.done', $this->lastTask('package_verify')['task_id'], ['passed' => false, 'gates' => ['G2' => ['status' => 'fail', 'count' => 1]]]);
        $this->assertSame('DATA_RESIDUE', DB::table('mkl_reviews')->where('product_id', $c)->value('reason_code'));
        $this->assertSame('REJECTED', DB::table('mkt_products')->where('id', $c)->value('status'));
        $this->assertTrue(DB::table('mkt_outbox')->where('payload', 'like', '%market.review.rejected%')->where('payload', 'like', '%"security":true%')->exists());
    }

    public function test_platform_self_review_requires_second_person(): void
    {
        [$pid] = $this->makeProduct(['status' => 'DRAFT', 'description' => '<p>说明</p>', 'back_category_id' => $this->backCategory(), 'media' => json_encode(['a', 'b', 'c'])], [], false);
        $this->postJson('/api/v1/market/admin/listing/products/'.$pid.'/build', ['version' => '1.0.0', 'system_id' => 5], $this->admin(900))->assertOk();
        $t = $this->lastTask('package_export');
        $this->assertSame('platform', $t['payload']['source_kind']);
        $sha = str_repeat('d', 64);
        $this->packages[$sha] = ['inventory' => $this->inventory(['设备编号'])];
        $this->installerEvent('build.done', $t['task_id'], ['build_id' => '1', 'status' => 'OK', 'package_sha256' => $sha, 'content_hash' => 'p1']);
        $this->postJson('/api/v1/market/admin/listing/products/'.$pid.'/submit', [], $this->admin(900))->assertOk();
        $rid = (int) DB::table('mkl_reviews')->where('product_id', $pid)->value('id');
        $this->installerEvent('verify.done', $this->lastTask('package_verify')['task_id'], ['passed' => true]);
        $this->installerEvent('smoke.done', $this->lastTask('smoke_install')['task_id'], ['passed' => true]);
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        // S13-2：提审人的另一个账号也不行
        \Jdy2\OpsClient\SameStaff::useMap([900 => 7, 902 => 7]);
        try {
            $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin(902))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        } finally {
            \Jdy2\OpsClient\SameStaff::useMap(array_combine(range(1, 9999), range(1, 9999)));
        }
        $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin(901))->assertOk();
        // 非平台管理员不能进审核台
        $this->getJson('/api/v1/market/admin/reviews', $this->gw(301))->assertStatus(403);
    }

    public function test_quota_exceeded_returns_402(): void
    {
        $this->quotaLimit = 0;
        $pid = $this->draftProduct(301);
        $this->buildPackage(301, $pid);
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertStatus(402)->assertJsonPath('code', 'LISTING_QUOTA_EXCEEDED');
        $this->assertSame(0, DB::table('mkl_reviews')->where('product_id', $pid)->count());
    }

    /** E10 P0：监管看板分页（group by + 别名排序）不能 500，total 是伙伴数而不是第一组的行数 */
    public function test_supervision_partners_paginates_grouped_rows(): void
    {
        $this->draftProduct(301, '甲系统');
        $this->draftProduct(301, '乙系统');
        $this->partner(306, 36);
        $this->draftProduct(306, '丙系统');
        $res = $this->getJson('/api/v1/market/admin/supervision/partners?page=1&per_page=20', $this->admin())->assertOk();
        $this->assertSame(2, $res->json('data.total'));
        $rows = collect($res->json('data.items'))->keyBy('partner_subject_id');
        $this->assertSame(2, $rows[31]['total']);
        $this->assertSame(1, $rows[36]['total']);
        $this->getJson('/api/v1/market/admin/supervision/partners?page=2&per_page=1', $this->admin())->assertOk()->assertJsonCount(1, 'data.items');
    }

    /** F3：overview 带出总开关，开关关时读照常、listing_enabled=false，前端据此提示而不是引导进死路 */
    public function test_overview_reports_listing_switch(): void
    {
        $this->getJson('/api/v1/market/partner/overview', $this->gw(301))->assertOk()->assertJsonPath('data.listing_enabled', true);
        Features::override(['partner_listing' => false]);
        $this->getJson('/api/v1/market/partner/overview', $this->gw(301))->assertOk()->assertJsonPath('data.listing_enabled', false)
            ->assertJsonPath('data.whitelisted', true);
    }
}
