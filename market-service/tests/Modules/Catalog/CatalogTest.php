<?php

namespace Tests\Modules\Catalog;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 商品状态机、C4、自营 / 伙伴边界、强制下架双人、详情可见性 */
class CatalogTest extends TestCase
{
    public function test_self_run_product_lifecycle(): void
    {
        $this->seed(\Database\Seeders\CatalogSeeder::class);
        $id = $this->postJson('/api/v1/market/admin/products', ['product_type' => 'APP_SYSTEM', 'title' => '巡检'], $this->admin())->assertOk()->json('data.id');
        // C4：订阅必须托管
        $this->postJson("/api/v1/market/admin/products/{$id}/skus", ['pricing_mode' => 'SUBSCRIPTION', 'install_mode' => 'COPY', 'list_price_cents' => 100], $this->admin())->assertStatus(422);
        $this->postJson("/api/v1/market/admin/products/{$id}/skus", ['pricing_mode' => 'ONE_TIME', 'list_price_cents' => 9900, 'original_price_cents' => 1], $this->admin())->assertOk()
            ->assertJsonPath('data.original_price_cents', null);
        // 没有发布版本不能上架；非法跳转 409
        $this->postJson("/api/v1/market/admin/products/{$id}/status", ['to' => 'ON_SALE', 'reason' => 'x'], $this->admin())->assertStatus(409);
        $this->postJson("/api/v1/market/admin/products/{$id}/status", ['to' => 'IN_REVIEW', 'reason' => 'x'], $this->admin())->assertOk();
        $this->postJson("/api/v1/market/admin/products/{$id}/status", ['to' => 'APPROVED', 'reason' => 'x'], $this->admin())->assertOk();
        $vid = $this->postJson("/api/v1/market/admin/products/{$id}/versions", ['version' => '1.0.0', 'package_sha256' => str_repeat('b', 64)], $this->admin())->json('data.id');
        foreach (['MACHINE_REVIEW', 'SMOKE_INSTALL', 'MANUAL_REVIEW', 'APPROVED', 'RELEASED'] as $to) {
            $this->postJson("/api/v1/market/admin/products/{$id}/versions/{$vid}/status", ['to' => $to, 'reason' => 'x'], $this->admin())->assertOk();
        }
        $this->postJson("/api/v1/market/admin/products/{$id}/status", ['to' => 'ON_SALE', 'reason' => 'x'], $this->admin())->assertOk();
        $code = DB::table('mkt_products')->where('id', $id)->value('code');
        $this->getJson("/api/v1/market/products/{$code}", $this->gw(5))->assertOk()->assertJsonPath('data.buyable', true)->assertJsonPath('data.version.version', '1.0.0')
            ->assertJsonPath('data.partner', null)->assertJsonPath('data.rating', null)->assertJsonPath('data.rating_count', 0); // MKI：自营没有出品伙伴；评价不足不出分
        $this->postJson("/api/v1/market/admin/products/{$id}/status", ['to' => 'ARCHIVED', 'reason' => 'x'], $this->admin())->assertStatus(409);
    }

    /** 商品介绍是富文本：存之前过白名单，正常内容一字不变（S05-03） */
    public function test_product_description_is_sanitized_on_save(): void
    {
        $this->seed(\Database\Seeders\CatalogSeeder::class);
        $good = '<h2 style="color: red;">巡检</h2><p>a &lt; b</p><img src="https://a.example/1.png" alt="">';
        $id = $this->postJson('/api/v1/market/admin/products', ['product_type' => 'APP_SYSTEM', 'title' => '巡检', 'description' => $good.'<img/onerror=alert(1) src=x>'], $this->admin())->assertOk()->json('data.id');
        $this->assertSame($good.'<img src="x">', DB::table('mkt_products')->where('id', $id)->value('description'));
        app(\App\Modules\Catalog\Services\ProductEditor::class)->updateProduct($id, ['description' => $good]);
        $this->assertSame($good, DB::table('mkt_products')->where('id', $id)->value('description'));
    }

    public function test_partner_product_state_is_not_admin_editable_and_force_delist_is_dual(): void
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $this->postJson("/api/v1/market/admin/products/{$pid}/status", ['to' => 'OFF_SHELF', 'reason' => 'x'], $this->admin())->assertStatus(403);
        $rid = $this->postJson("/api/v1/market/admin/products/{$pid}/force-delist", ['reason' => '侵权'], $this->admin(900))->json('data.review_id');
        $this->assertSame('ON_SALE', DB::table('mkt_products')->where('id', $pid)->value('status'));
        $this->postJson("/api/v1/market/admin/dual-reviews/{$rid}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame('FORCE_DELISTED', DB::table('mkt_products')->where('id', $pid)->value('status'));
        $code = DB::table('mkt_products')->where('id', $pid)->value('code');
        $this->getJson("/api/v1/market/products/{$code}", $this->gw(5))->assertStatus(404);
    }

    /** product/34：带着看到的原价来改，对不上就不改；不带就和原来一样 */
    public function test_sku_price_precondition(): void
    {
        [$pid, $sku] = $this->makeProduct([], ['list_price_cents' => 30000]);
        $put = fn (array $b) => $this->putJson("/api/v1/market/admin/products/{$pid}/skus/{$sku}", $b, $this->admin());
        $put(['list_price_cents' => 31000, 'expect_list_price_cents' => 29000])->assertStatus(409)->assertJsonPath('code', 'STALE_VALUE');
        $this->assertSame(30000, (int) DB::table('mkt_skus')->where('id', $sku)->value('list_price_cents'));
        $put(['list_price_cents' => 31000, 'expect_list_price_cents' => 30000])->assertOk();
        $put(['list_price_cents' => 32000])->assertOk();
        $this->assertSame(32000, (int) DB::table('mkt_skus')->where('id', $sku)->value('list_price_cents'));
    }

    public function test_bundle_items_enforce_hard_lines(): void
    {
        [$a, $sa] = $this->makeProduct([], ['list_price_cents' => 30000]);
        [$b, $sb] = $this->makeProduct([], ['list_price_cents' => 20000]);
        $bid = $this->postJson('/api/v1/market/admin/products', ['product_type' => 'BUNDLE', 'bundle_kind' => 'SAME_OWNER', 'title' => '组合'], $this->admin())->json('data.id');
        $this->postJson("/api/v1/market/admin/products/{$bid}/skus", ['pricing_mode' => 'ONE_TIME', 'list_price_cents' => 40000], $this->admin())->assertOk();
        $items = [['child_product_id' => $a, 'child_sku_id' => $sa], ['child_product_id' => $b, 'child_sku_id' => $sb]];
        $this->putJson("/api/v1/market/admin/products/{$bid}/bundle-items", ['items' => $items], $this->admin())->assertOk();
        $this->postJson("/api/v1/market/admin/products/{$bid}/bundle-check", ['price_cents' => 20000], $this->admin())->assertStatus(422)->assertJsonPath('code', 'BUNDLE_DISCOUNT_EXCEEDS_CAP');
        $sku = DB::table('mkt_skus')->where('product_id', $bid)->value('id');
        $this->putJson("/api/v1/market/admin/products/{$bid}/skus/{$sku}", ['list_price_cents' => 50000], $this->admin())->assertStatus(422)->assertJsonPath('code', 'PRICE_OUT_OF_RANGE');
    }

    /** MKI：作品同意转发给 partner 时字段名是 package_hash（partner MarketWorks::decide 的入参），只有超管能操作 */
    public function test_work_consent_forwards_package_hash(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['code' => 'OK', 'data' => ['id' => 1, 'decision' => 'AGREE']])]);
        $this->postJson('/api/v1/market/work-consents/9', ['decision' => 'AGREE', 'package_sha256' => str_repeat('c', 64)], $this->gw(5, 10, 'admin'))->assertStatus(403);
        $this->postJson('/api/v1/market/work-consents/9', ['decision' => 'AGREE', 'package_sha256' => str_repeat('c', 64)], $this->gw(5))->assertOk();
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_ends_with($r->url(), '/market/works/9/consents') && $r['package_hash'] === str_repeat('c', 64)
            && $r['company_id'] === 5 && ! isset($r['package_sha256']));
    }
}
