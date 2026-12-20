<?php

namespace Tests\Modules\Core;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** MKI：双人审核队列按 actions（精确）/ prefix（前缀）过滤，status=ALL 看全部；前缀只收大写标识符 */
class DualReviewFilterTest extends TestCase
{
    public function test_filters(): void
    {
        foreach (['LICENSE_GRANT', 'PRODUCT_RECALL', 'PRODUCT_FORCE_DELIST', 'PRICE_RULE_PUBLISH', 'LISTING_SECURITY_UPDATE'] as $i => $a) {
            DB::table('mkt_dual_reviews')->insert(['action' => $a, 'target_type' => 't', 'target_id' => (string) $i, 'payload' => '{}', 'reason' => 'r', 'requested_by' => 900,
                'status' => $i === 4 ? 'EXECUTED' : 'PENDING', 'open_key' => $i === 4 ? null : 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $acts = fn (string $qs) => collect($this->getJson('/api/v1/market/admin/dual-reviews'.$qs, $this->admin())->assertOk()->json('data.items'))->pluck('action')->sort()->values()->all();

        $this->assertSame(['LICENSE_GRANT', 'PRICE_RULE_PUBLISH', 'PRODUCT_FORCE_DELIST', 'PRODUCT_RECALL'], $acts(''));
        $this->assertSame(['PRODUCT_FORCE_DELIST', 'PRODUCT_RECALL'], $acts('?prefix=PRODUCT_'));
        $this->assertSame(['LICENSE_GRANT', 'PRODUCT_RECALL'], $acts('?actions=LICENSE_GRANT,PRODUCT_RECALL'));
        $this->assertSame(['LISTING_SECURITY_UPDATE', 'PRODUCT_FORCE_DELIST', 'PRODUCT_RECALL'], $acts('?status=ALL&prefix=PRODUCT_,LISTING_'));
        $this->assertSame(['PRICE_RULE_PUBLISH'], $acts('?prefix=price&actions='));
        // 非法前缀被忽略（不会变成 LIKE '%'）→ 等于不过滤
        $this->assertCount(4, $acts('?prefix=%25'));
        $this->getJson('/api/v1/market/admin/dual-reviews?prefix=PRODUCT_', $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/market/admin/dual-reviews', $this->admin())->assertOk()->assertJsonPath('data.required_approvals', 1);
    }
}
