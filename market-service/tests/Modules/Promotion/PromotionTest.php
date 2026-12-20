<?php

namespace Tests\Modules\Promotion;

use App\Modules\Core\Contracts\PromotedListings;
use App\Modules\Core\Services\Features;
use Database\Seeders\PromotionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Service\Ms2Fakes;
use Tests\TestCase;

/** MS2 · Promotion：服务端算价、billing MARKET_PROMO、回调经 MA 钩子、审核、排期、加权 ≤ 15% 且每页 ≤ 3、驳回退款双人审核、开关 */
class PromotionTest extends TestCase
{
    use Ms2Fakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
        $this->seed(PromotionSeeder::class);
        Features::override(['paid_promotion' => true]);
        $this->seller(7);
    }

    private function campaign(int $pid, string $slot = 'search_top', int $days = 3): string
    {
        $slotId = (int) DB::table('mkm_slots')->where('code', $slot)->value('id');
        $res = $this->postJson('/api/v1/market/partner/promotions', ['product_id' => $pid, 'slot_id' => $slotId, 'start_date' => now()->addDay()->format('Y-m-d'), 'days' => $days, 'amount_cents' => 1],
            $this->gw(70))->assertOk()->json('data');
        $this->assertSame(5000 * $days, $res['campaign']['amount_cents']); // 前端传的金额不算数

        return $res['campaign']['campaign_no'];
    }

    private function paid(string $no): void
    {
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET_PROMO', 'status' => 'PAID', 'event_key' => $no.':PAID'])->assertOk();
    }

    public function test_buy_pay_review_run_and_boost(): void
    {
        $pids = [];
        for ($i = 0; $i < 4; $i++) {
            [$pids[]] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        }
        [$other] = $this->makeProduct(['owner_partner_id' => 8, 'owner_company_id' => 80]);
        $this->postJson('/api/v1/market/partner/promotions', ['product_id' => $other, 'slot_id' => 1, 'start_date' => now()->addDay()->format('Y-m-d'), 'days' => 1], $this->gw(70))->assertStatus(404);
        $nos = [];
        foreach (array_slice($pids, 0, 3) as $pid) {
            $nos[] = $this->campaign($pid);
        }
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/billing/market/orders') && $r['type'] === 'MARKET_PROMO' && $r['market_order_no'] === $nos[0] && $r['amount_cents'] === 15000);
        // 同一位置同一天最多 3 个
        $slotId = (int) DB::table('mkm_slots')->where('code', 'search_top')->value('id');
        $this->postJson('/api/v1/market/partner/promotions', ['product_id' => $pids[3], 'slot_id' => $slotId, 'start_date' => now()->addDay()->format('Y-m-d'), 'days' => 1], $this->gw(70))->assertStatus(409);
        foreach ($nos as $no) {
            $this->paid($no);
            $this->assertSame('IN_REVIEW', DB::table('mkm_campaigns')->where('campaign_no', $no)->value('status'));
            $this->postJson("/api/v1/market/admin/promotions/$no/approve", [], $this->gw(70))->assertStatus(403);
            $this->postJson("/api/v1/market/admin/promotions/$no/approve", [], $this->admin())->assertOk()->assertJsonPath('data.status', 'APPROVED');
        }
        $this->travel(1)->days();
        $this->artisan('market:promotion-sweep')->assertExitCode(0);
        $boosts = app(PromotedListings::class)->boosts(array_merge($pids, [$other]), 'search');
        $this->assertCount(3, $boosts);
        $this->assertSame(0.15, max($boosts));
        $this->assertSame([], app(PromotedListings::class)->boosts($pids, 'category'));
        Features::override(['paid_promotion' => false]);
        $this->assertSame([], app(PromotedListings::class)->boosts($pids, 'search'));
        // 结束日过后 ENDED
        Features::override(['paid_promotion' => true]);
        $this->travel(5)->days();
        $this->artisan('market:promotion-sweep')->assertExitCode(0);
        $this->travelBack();
        $this->assertSame(3, DB::table('mkm_campaigns')->where('status', 'ENDED')->count());
    }

    public function test_reject_refund_needs_dual_review_and_switch_off(): void
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $no = $this->campaign($pid);
        $this->paid($no);
        $id = $this->postJson("/api/v1/market/admin/promotions/$no/reject", ['reason' => '素材违规'], $this->admin(900))->assertOk()->json('data.dual_review_id');
        $this->assertSame('IN_REVIEW', DB::table('mkm_campaigns')->where('campaign_no', $no)->value('status'));
        $this->postJson("/api/v1/market/admin/dual-reviews/$id/approve", [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson("/api/v1/market/admin/dual-reviews/$id/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $c = DB::table('mkm_campaigns')->where('campaign_no', $no)->first();
        $this->assertSame('REJECTED', $c->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/refunds') && $r['idempotency_key'] === 'promo:'.$no.':reject' && $r['approver_id'] === 901 && $r['lines'][0]['amount_cents'] === 15000);
        // 开关关：不能再买
        Features::override(['paid_promotion' => false]);
        $this->postJson('/api/v1/market/partner/promotions', ['product_id' => $pid, 'slot_id' => 1, 'start_date' => now()->addDays(2)->format('Y-m-d'), 'days' => 1], $this->gw(70))
            ->assertStatus(403)->assertJsonPath('data.feature', 'paid_promotion');
    }

    public function test_unpaid_times_out(): void
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $no = $this->campaign($pid);
        $this->travel(40)->minutes();
        $this->artisan('market:promotion-sweep')->assertExitCode(0);
        $this->travelBack();
        $this->assertSame('CANCELLED', DB::table('mkm_campaigns')->where('campaign_no', $no)->value('status'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/close'));
    }
}
