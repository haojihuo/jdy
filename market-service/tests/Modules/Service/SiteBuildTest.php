<?php

namespace Tests\Modules\Service;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Q3（契约 29 J5）：「官网建设」服务的里程碑模板、买家授权提醒、site-service 授权候选内部口 */
class SiteBuildTest extends TestCase
{
    use Ms2Fakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
    }

    /** 伙伴 7（企业 70）的官网建设服务（SKU 不带里程碑） */
    private function siteBuildProduct(bool $byCategory = false, int $partner = 7, int $company = 70): array
    {
        \App\Modules\Core\Services\Features::override(['service_products' => true, 'service_standalone' => true]);
        [$pid, $sid] = $this->makeProduct(['product_type' => 'SERVICE', 'service_kind' => $byCategory ? null : 'site_build', 'owner_partner_id' => $partner,
            'owner_company_id' => $company, 'listing_role_id' => 33, 'title' => '官网代建'], ['pricing_mode' => 'ONE_TIME', 'list_price_cents' => 100000], false);
        if ($byCategory) {
            // Q1 的迁移可能已建好 back.site_build；没有再建
            $cid = (int) (DB::table('mkt_categories')->where('code', 'back.site_build')->value('id')
                ?: DB::table('mkt_categories')->insertGetId(['kind' => 'BACK', 'code' => 'back.site_build', 'name' => '官网建设', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]));
            DB::table('mkt_products')->where('id', $pid)->update(['back_category_id' => $cid]);
        }

        return [$pid, $sid];
    }

    public function test_site_build_uses_milestone_template_and_reminds_buyer(): void
    {
        [, $sid] = $this->siteBuildProduct();
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $wo = $this->wo($no);
        $ms = DB::table('mkv_milestones')->where('work_order_id', $wo->id)->orderBy('no')->get();
        $this->assertSame(['需求确认', '初稿', '修改', '上线验收'], $ms->pluck('name')->all());
        $this->assertSame([20000, 30000, 30000, 20000], $ms->pluck('pay_cents')->map(fn ($v) => (int) $v)->all());
        $this->assertFalse((bool) $wo->needs_delegation, '官网建设不走合作伙伴委托');
        $n = DB::table('mkt_notifications')->where('event', 'market.service.site_build')->first();
        $this->assertNotNull($n, '买家收到授权提醒');
        $this->assertSame(5, (int) $n->company_id);
        $this->assertStringStartsWith('/website/delegate', (string) $n->link);
    }

    public function test_sku_milestones_win_and_plain_service_unchanged(): void
    {
        [$pid, $sid] = $this->siteBuildProduct();
        DB::table('mkt_skus')->where('id', $sid)->update(['milestones' => json_encode([['name' => '一次交付', 'pct' => 100]], JSON_UNESCAPED_UNICODE)]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $this->assertSame(['一次交付'], DB::table('mkv_milestones')->where('work_order_id', $this->wo($no)->id)->pluck('name')->all());

        [, $sid2] = $this->serviceProduct();
        $no2 = $this->buy(5, [['sku_id' => $sid2]]);
        $this->pay($no2);
        $this->assertSame(['需求确认', '上线交付'], DB::table('mkv_milestones')->where('work_order_id', $this->wo($no2)->id)->orderBy('no')->pluck('name')->all());
        $this->assertSame(1, DB::table('mkt_notifications')->where('event', 'market.service.site_build')->count(), '普通服务不发官网授权提醒');
    }

    public function test_internal_work_orders_only_site_build_of_that_company(): void
    {
        [, $sid] = $this->siteBuildProduct(true);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        [, $other] = $this->serviceProduct();
        $no2 = $this->buy(5, [['sku_id' => $other]]);
        $this->pay($no2);

        $items = $this->getJson('/api/v1/internal/market/site-build/work-orders?company_id=5', $this->internal('site-service'))->assertOk()->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame($this->wo($no)->wo_no, $items[0]['wo_no']);
        $this->assertSame(7, $items[0]['owner_partner_id']);
        $this->assertSame(70, $items[0]['owner_company_id']);
        // 别的企业看不到
        $this->assertSame([], $this->getJson('/api/v1/internal/market/site-build/work-orders?company_id=6', $this->internal('site-service'))->assertOk()->json('data.items'));
        // 没有内部口令 / 网关口令都进不来
        $this->getJson('/api/v1/internal/market/site-build/work-orders?company_id=5')->assertStatus(403);
        $this->getJson('/api/v1/internal/market/site-build/work-orders?company_id=5', $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/internal/market/site-build/work-orders', $this->internal('site-service'))->assertStatus(422);
    }

    public function test_template_endpoint(): void
    {
        $d = $this->getJson('/api/v1/market/service/site-build/milestone-template', $this->gw(70))->assertOk()->json('data');
        $this->assertSame('site_build', $d['service_kind']);
        $this->assertSame(100, array_sum(array_column($d['milestones'], 'pct')));
        $this->getJson('/api/v1/market/service/site-build/milestone-template')->assertStatus(403);
    }
}
