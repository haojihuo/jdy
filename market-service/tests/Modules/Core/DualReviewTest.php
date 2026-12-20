<?php

namespace Tests\Modules\Core;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 双人操作（§7.7）：发起人 ≠ 审核人；同对象同动作只能有一张待审单；驳回不执行 */
class DualReviewTest extends TestCase
{
    public function test_license_grant_requires_second_admin(): void
    {
        [$pid] = $this->makeProduct();
        $body = ['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'reason' => '补发'];
        $rid = $this->postJson('/api/v1/market/admin/licenses/grant', $body, $this->admin(900))->assertOk()->json('data.review_id');
        $this->postJson('/api/v1/market/admin/licenses/grant', $body, $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'DUPLICATE');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$rid}/approve", [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame(0, DB::table('lic_licenses')->count());
        $this->postJson("/api/v1/market/admin/dual-reviews/{$rid}/approve", [], $this->gw(5, 901))->assertStatus(403);
        $this->postJson("/api/v1/market/admin/dual-reviews/{$rid}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame(1, DB::table('lic_licenses')->where('company_id', 5)->where('source', 'ADMIN')->count());
        // 已执行的单子不能再批
        $this->postJson("/api/v1/market/admin/dual-reviews/{$rid}/approve", [], $this->admin(902))->assertStatus(409);
    }

    public function test_c4_mode_checked_on_grant_and_reject_does_nothing(): void
    {
        [$pid] = $this->makeProduct();
        $this->postJson('/api/v1/market/admin/licenses/grant', ['company_id' => 5, 'product_id' => $pid, 'type' => 'SUBSCRIPTION', 'mode' => 'COPY', 'reason' => 'x'], $this->admin())
            ->assertStatus(422);
        $rid = $this->postJson('/api/v1/market/admin/licenses/grant', ['company_id' => 5, 'product_id' => $pid, 'type' => 'FREE', 'mode' => 'COPY', 'reason' => 'x'], $this->admin())->json('data.review_id');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$rid}/reject", ['note' => 'no'], $this->admin(901))->assertOk();
        $this->assertSame(0, DB::table('lic_licenses')->count());
        $this->assertSame('REJECTED', DB::table('mkt_dual_reviews')->where('id', $rid)->value('status'));
    }

    public function test_revoke_via_dual_review(): void
    {
        [$pid] = $this->makeProduct();
        $lid = app(\App\Modules\License\Services\Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ORDER', 'source_ref' => 't1']);
        $rid = $this->postJson("/api/v1/market/admin/licenses/{$lid}/revoke", ['reason' => '违规'], $this->admin(900))->json('data.review_id');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$rid}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame('REVOKED', DB::table('lic_licenses')->where('id', $lid)->value('state'));
    }
}
