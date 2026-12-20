<?php

namespace Tests\Modules\Reports;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** MKI：报表排行带 label（商品标题 / 类目名 / 伙伴名，自营 = 平台自营，查不到回落 #id） */
class RankingLabelTest extends TestCase
{
    public function test_ranking_returns_labels(): void
    {
        $cat = (int) DB::table('mkt_categories')->insertGetId(['kind' => 'BACK', 'code' => 'oa', 'name' => '办公', 'created_at' => now(), 'updated_at' => now()]);
        [$p1] = $this->makeProduct(['title' => '自营应用', 'back_category_id' => $cat]);
        [$p2] = $this->makeProduct(['title' => '伙伴应用', 'owner_partner_id' => 77, 'back_category_id' => $cat]);
        $oid = (int) DB::table('mkt_orders')->insertGetId(['order_no' => 'MR1', 'company_id' => 5, 'user_id' => 9, 'status' => 'PAID', 'title' => 't', 'pay_cents' => 300,
            'paid_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$p1, 0, 100], [$p2, 77, 200]] as $i => [$pid, $owner, $cents]) {
            DB::table('mkt_order_lines')->insert(['order_id' => $oid, 'order_no' => 'MR1', 'line_no' => $i + 1, 'company_id' => 5, 'product_id' => $pid, 'sku_id' => 1,
                'product_type' => 'APP_SYSTEM', 'fulfill_type' => 'INSTALL', 'status' => 'PAID', 'owner_partner_id' => $owner, 'pay_cents' => $cents, 'created_at' => now(), 'updated_at' => now()]);
        }

        $items = $this->getJson('/api/v1/market/admin/reports/ranking?dim=product', $this->admin())->assertOk()->json('data.items');
        $this->assertSame(['伙伴应用', '自营应用'], array_column($items, 'label'));

        $items = $this->getJson('/api/v1/market/admin/reports/ranking?dim=partner', $this->admin())->assertOk()->json('data.items');
        $byKey = array_column($items, 'label', 'key');
        $this->assertSame('平台自营', $byKey[0]);
        $this->assertSame('#77', $byKey[77]); // 搜索索引里没有伙伴名时回落 #id

        $items = $this->getJson('/api/v1/market/admin/reports/ranking?dim=category', $this->admin())->assertOk()->json('data.items');
        $this->assertSame('办公', $items[0]['label']);
    }
}
