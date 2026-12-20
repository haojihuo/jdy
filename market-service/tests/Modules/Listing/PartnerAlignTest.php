<?php

namespace Tests\Modules\Listing;

use App\Modules\Core\Services\Features;
use Database\Seeders\PricingSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * MKI 集成：伙伴端前端（MF2 market-partner.ts）与后端对齐时补的口——
 *   GET partner/overview、GET partner/products/options、partner/products 列表带来源与最近打包、
 *   打包不传 system_id 时用自有系统来源、联合组合可放别家允许联合的商品（不给 SKU 时取第一个公开规格）、
 *   GET partner/questions、GET partner/pricing/change-quota；权限：非伙伴 404、跨伙伴看不到。
 */
final class PartnerAlignTest extends TestCase
{
    use MbFakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PricingSeeder::class);
        $this->fakeUpstreams();
        $this->partner(301, 31, ['owner', 'product_ops']);
        $this->sellers[301]['quota'] = ['p_market_listings' => ['limit' => 5, 'used' => 2], 'p_market_bundles' => ['limit' => 3, 'used' => 0]];
        $this->sellers[301]['memberships'][0]['role_type_name'] = '软件开发商';
    }

    public function test_overview_and_options(): void
    {
        $this->getJson('/api/v1/market/partner/overview', $this->gw(399))->assertStatus(404)->assertJsonPath('code', 'PARTNER_NOT_FOUND');
        $d = $this->getJson('/api/v1/market/partner/overview', $this->gw(301))->assertOk()->json('data');
        $this->assertTrue($d['whitelisted']);
        $this->assertNull($d['gate_reason']);
        $this->assertSame(2, $d['listings_used']);
        $this->assertSame(5, $d['listings_limit']);
        $this->assertSame(['OWNER', 'PRODUCT_OPS'], $d['team_roles']);
        $this->assertSame([['id' => 310, 'name' => '软件开发商']], $d['listing_roles']);
        $this->assertCount(5, $d['gates']);

        // 不在白名单：概况照样能看，闸门原因给出来
        $this->partner(303, 33, ['owner'], [], false);
        $d = $this->getJson('/api/v1/market/partner/overview', $this->gw(303))->assertOk()->json('data');
        $this->assertFalse($d['whitelisted']);
        $this->assertSame('NOT_WHITELISTED', $d['gate_reason']);
        // 开关关：读接口照常
        Features::override(['partner_listing' => false]);
        $this->getJson('/api/v1/market/partner/overview', $this->gw(301))->assertOk();
        Features::override(['partner_listing' => true]);

        $back = $this->backCategory();
        $other = DB::table('mkt_categories')->insertGetId(['kind' => 'BACK', 'code' => 'mki-other', 'name' => '其他', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mkt_tags')->insert(['kind' => 'SCENE', 'name' => '巡检', 'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->sellers[301]['categories_allowed'] = [$back];
        Cache::flush();
        $o = $this->getJson('/api/v1/market/partner/products/options', $this->gw(301))->assertOk()->json('data');
        $this->assertSame([$back], array_column($o['categories'], 'id'));
        $this->assertNotContains($other, array_column($o['categories'], 'id'));
        $this->assertSame('巡检', $o['tags'][0]['name']);
    }

    public function test_products_list_build_without_system_id_and_detail_categories(): void
    {
        $res = $this->postJson('/api/v1/market/partner/products', ['product_type' => 'APP_SYSTEM', 'title' => '巡检系统', 'source_type' => 'own_system', 'source_ref' => '42',
            'back_category_id' => $this->backCategory(), 'category_ids' => [$this->backCategory()]], $this->gw(301))->assertOk();
        $pid = (int) $res->json('data.id');
        $this->assertSame([$this->backCategory()], $res->json('data.category_ids'));
        // 不传 system_id：取商品来源里的自有系统 id
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/build', ['version' => '1.0.0', 'changelog' => '首版'], $this->gw(301))->assertOk()
            ->assertJsonPath('data.status', 'RUNNING')->assertJsonPath('data.progress', 50);
        $this->assertSame(42, $this->lastTask('package_export')['payload']['system_id']);

        $row = collect($this->getJson('/api/v1/market/partner/products', $this->gw(301))->assertOk()->json('data.items'))->firstWhere('id', $pid);
        $this->assertSame('own_system', $row['source_type']);
        $this->assertSame('42', $row['source_ref']);
        $this->assertSame('RUNNING', $row['last_build_status']);
        $this->assertSame('1.0.0', $row['last_version']);

        // 跨伙伴：别人的列表里没有
        $this->partner(305, 35);
        $this->assertNotContains($pid, array_column($this->getJson('/api/v1/market/partner/products', $this->gw(305))->json('data.items'), 'id'));
    }

    /** MKI（MB 建议，MI 已补）：build.done 自带 inventory + manifest 时直接入库，不再回调 installer packages/{sha}/inventory；清单不进 report */
    public function test_build_done_with_inventory_skips_inventory_callback(): void
    {
        $res = $this->postJson('/api/v1/market/partner/products', ['product_type' => 'APP_SYSTEM', 'title' => '巡检系统', 'source_type' => 'own_system', 'source_ref' => '42',
            'back_category_id' => $this->backCategory(), 'category_ids' => [$this->backCategory()]], $this->gw(301))->assertOk();
        $pid = (int) $res->json('data.id');
        $this->postJson('/api/v1/market/partner/products/'.$pid.'/build', ['version' => '1.0.0'], $this->gw(301))->assertOk();
        $t = $this->lastTask('package_export');
        $sha = str_repeat('c', 64); // 故意不放进 $this->packages：回调会 404
        $this->installerEvent('build.done', $t['task_id'], ['build_id' => '88', 'status' => 'OK', 'package_sha256' => $sha, 'content_hash' => 'ch-x',
            'gates' => ['G1' => ['status' => 'pass', 'count' => 0]], 'inventory' => $this->inventory(['等级']),
            'manifest' => ['kind' => 'system', 'content_hash' => 'ch-x', 'package' => ['id' => 'x'], 'roles' => [['key' => 'role:a', 'name' => '安全员']], 'departments' => []]]);
        $b = DB::table('mkl_builds')->where('task_id', $t['task_id'])->first();
        $this->assertSame('DONE', $b->status);
        $this->assertStringNotContainsString('field_count', (string) $b->report);
        $v = DB::table('mkt_product_versions')->where('id', $b->version_id)->first();
        $this->assertSame('等级', json_decode((string) $v->inventory_json, true)['forms'][0]['fields'][0]['label']);
        $this->assertSame('安全员', json_decode((string) $v->manifest_json, true)['roles'][0]['name']);
    }

    public function test_joint_bundle_can_take_other_partner_products(): void
    {
        $mine = $this->draftProduct(301, '巡检系统');
        $this->partner(305, 35);
        $theirs = $this->draftProduct(305, '培训系统');
        DB::table('mkt_products')->whereIn('id', [$mine, $theirs])->update(['status' => 'ON_SALE']);
        $body = ['title' => '巡检 + 培训', 'bundle_kind' => 'JOINT', 'price_cents' => 150000, 'items' => [['child_product_id' => $mine], ['child_product_id' => $theirs]]];

        // 开关关：403
        Features::override(['partner_listing' => true, 'joint_bundle' => false]);
        $this->postJson('/api/v1/market/partner/bundles', $body, $this->gw(301))->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
        Features::override(['partner_listing' => true, 'joint_bundle' => true]);
        // 对方没开「允许联合组合」：422
        $this->postJson('/api/v1/market/partner/bundles', $body, $this->gw(301))->assertStatus(422);
        DB::table('mkt_products')->where('id', $theirs)->update(['allow_joint' => true]);
        $d = $this->postJson('/api/v1/market/partner/bundles', $body, $this->gw(301))->assertOk()->json('data');
        $this->assertSame('JOINT', $d['bundle_kind']);
        $this->assertCount(2, $d['bundle_items']);
        // 同伙伴组合仍然不能放别家的商品
        $this->postJson('/api/v1/market/partner/bundles', ['bundle_kind' => 'SAME_OWNER'] + $body, $this->gw(301))->assertStatus(422);
    }

    public function test_partner_questions_and_change_quota(): void
    {
        $pid = $this->draftProduct(301);
        $sku = (int) DB::table('mkt_skus')->where('product_id', $pid)->value('id');
        $q1 = DB::table('mks_questions')->insertGetId(['product_id' => $pid, 'owner_partner_id' => 31, 'company_id' => 900, 'user_id' => 1, 'content' => '能导出吗？', 'status' => 'PUBLISHED',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('mks_questions')->insert(['product_id' => $pid, 'owner_partner_id' => 31, 'company_id' => 900, 'user_id' => 1, 'content' => '支持手机吗？', 'status' => 'PUBLISHED',
            'owner_answered_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $items = $this->getJson('/api/v1/market/partner/questions?status=unanswered', $this->gw(301))->assertOk()->json('data.items');
        $this->assertSame([$q1], array_column($items, 'id'));
        $this->assertSame('能导出吗？', $items[0]['question']);
        $this->assertNotNull($items[0]['due_at']);
        $this->partner(305, 35);
        $this->assertSame([], $this->getJson('/api/v1/market/partner/questions', $this->gw(305))->assertOk()->json('data.items'));

        DB::table('mkp_price_changes')->insert(['product_id' => $pid, 'sku_id' => $sku, 'old_cents' => 1, 'new_cents' => 2, 'kind' => 'LIST', 'operator_id' => 1, 'created_at' => now()]);
        $q = $this->getJson('/api/v1/market/partner/pricing/change-quota', $this->gw(301))->assertOk()->json('data');
        $this->assertSame(1, $q['used_30d']);
        $this->assertSame($sku, $q['items'][0]['sku_id']);
        $this->getJson('/api/v1/market/partner/pricing/change-quota', $this->gw(399))->assertStatus(404);
    }
}
