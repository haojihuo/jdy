<?php

namespace Tests\Modules\Service;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** C4 · 服务类商品：平台自营服务能履约、各种超时不会卡死、该提醒的提醒、里程碑比例校验 */
class ServiceGuardTest extends TestCase
{
    use Ms2Fakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
        $this->seller();
    }

    private function order(int $partner = 7, int $company = 70, array $spec = []): object
    {
        [, $sid] = $this->serviceProduct($spec, [], $partner, $company);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $this->outbox();

        return $this->wo($no);
    }

    private function inService(object $wo): array
    {
        $p = "/api/v1/market/partner/service-orders/{$wo->wo_no}";
        $this->postJson("$p/accept", [], $this->gw(70))->assertOk();
        $this->postJson("$p/start", [], $this->gw(70))->assertOk();

        return [$p, "/api/v1/market/services/{$wo->wo_no}"];
    }

    private function notices(string $event): int
    {
        return DB::table('mkt_notifications')->where('event', $event)->count();
    }

    public function test_platform_owned_service_can_be_fulfilled(): void
    {
        $wo = $this->order(0, 1, ['delegation_types' => ['modify']]);
        $this->assertSame(0, (int) $wo->needs_delegation);
        $this->assertSame(1, DB::table('mkt_notifications')->where('event', 'market.service.new')->where('role', 'PLATFORM_ADMIN')->count());
        $a = "/api/v1/market/admin/services/{$wo->wo_no}";
        $b = "/api/v1/market/services/{$wo->wo_no}";
        $this->postJson("$a/accept", [], $this->gw(5))->assertStatus(403);
        $this->postJson("$a/accept", [], $this->admin())->assertOk()->assertJsonPath('data.status', 'TO_START');
        $this->postJson("$a/start", [], $this->admin())->assertOk();
        foreach ([1, 2] as $n) {
            $this->postJson("$a/submit", ['milestone_no' => $n, 'deliverable' => ['note' => '交付']], $this->admin())->assertOk();
            $this->postJson("$b/accept", ['milestone_no' => $n], $this->gw(5))->assertOk();
        }
        $this->assertSame('COMPLETED', DB::table('mkv_work_orders')->where('id', $wo->id)->value('status'));
        $this->assertTrue(DB::table('mkt_audit_logs')->where('action', 'service.submit')->exists());
    }

    public function test_platform_cannot_act_for_partner(): void
    {
        $wo = $this->order();
        $this->postJson("/api/v1/market/admin/services/{$wo->wo_no}/accept", [], $this->admin())->assertStatus(403);
        $this->seller(8);
        $this->postJson("/api/v1/market/partner/service-orders/{$wo->wo_no}/accept", [], $this->gw(80))->assertStatus(404);
        $this->getJson("/api/v1/market/services/{$wo->wo_no}", $this->gw(6))->assertStatus(404);
    }

    public function test_unanswered_termination_goes_to_platform(): void
    {
        [, $b] = $this->inService($wo = $this->order());
        $this->postJson("$b/terminate", ['ratio_bp' => 0, 'reason' => '没进展'], $this->gw(5))->assertOk();
        $this->travel(6)->days();
        $this->artisan('market:service-sweep')->assertExitCode(0);
        $this->assertSame('TERMINATING', DB::table('mkv_work_orders')->where('id', $wo->id)->value('status'));
        $this->travel(2)->days();
        $this->artisan('market:service-sweep')->assertExitCode(0);
        $this->assertSame('INTERVENING', DB::table('mkv_work_orders')->where('id', $wo->id)->value('status'));
        $this->assertSame(1, DB::table('mkt_notifications')->where('event', 'market.service.intervene')->where('role', 'PLATFORM_ADMIN')->count());
        $this->travelBack();
    }

    public function test_reminders_are_sent_once(): void
    {
        $wo = $this->order();
        $this->travel(30)->hours();
        $this->artisan('market:service-sweep');
        $this->travel(30)->minutes();
        $this->artisan('market:service-sweep');
        $this->assertSame(1, $this->notices('market.service.accept_soon'));
        [$p] = $this->inService($wo);
        $this->travel(15)->days();
        $this->artisan('market:service-sweep');
        $this->travel(1)->days();
        $this->artisan('market:service-sweep');
        $this->assertSame(2, $this->notices('market.service.stalled')); // 两边各一条
        $this->postJson("$p/submit", ['milestone_no' => 1, 'deliverable' => ['note' => 'x']], $this->gw(70))->assertOk();
        $this->travel(150)->hours();
        $this->artisan('market:service-sweep');
        $this->travel(1)->hours();
        $this->artisan('market:service-sweep');
        $this->assertSame(1, $this->notices('market.service.auto_accept_soon'));
        $this->travelBack();
    }

    /** 介入 / 协商期间自动验收时间早过了：恢复后重新计时，不能一恢复就自动验收 */
    public function test_auto_accept_clock_restarts_after_arbitration(): void
    {
        [$p, $b] = $this->inService($wo = $this->order());
        $this->postJson("$p/submit", ['milestone_no' => 1, 'deliverable' => ['note' => 'x']], $this->gw(70))->assertOk();
        $this->postJson("$b/intervene", ['reason' => '质量有争议'], $this->gw(5))->assertOk();
        $this->travel(10)->days();
        $this->postJson("/api/v1/market/admin/services/{$wo->wo_no}/arbitrate", ['decision' => 'continue', 'note' => '继续'], $this->admin())->assertOk()->assertJsonPath('data.status', 'TO_ACCEPT');
        $this->artisan('market:service-sweep');
        $this->assertSame('SUBMITTED', DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('no', 1)->value('status'));
        $this->travel(8)->days();
        $this->artisan('market:service-sweep');
        $this->assertSame('ACCEPTED', DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('no', 1)->value('status'));
        $this->travelBack();
    }

    public function test_sku_milestones_must_sum_to_100(): void
    {
        [$pid] = $this->makeProduct(['product_type' => 'SERVICE'], [], false);
        $this->expectException(\App\Support\MarketException::class);
        app(\App\Modules\Catalog\Services\ProductEditor::class)->saveSku($pid, ['name' => 'x', 'pricing_mode' => 'ONE_TIME', 'list_price_cents' => 100, 'milestones' => [['name' => 'a', 'pct' => 50]]]);
    }

    /** 定时任务里一张工单处理不了，不影响后面的 */
    public function test_one_broken_work_order_does_not_block_the_sweep(): void
    {
        $bad = $this->order();
        $good = $this->order();
        DB::table('mkv_work_orders')->where('id', $bad->id)->update(['order_no' => 'NOPE']);
        $this->travel(49)->hours();
        $this->artisan('market:service-sweep')->assertExitCode(0);
        $this->assertSame('CLOSED_REFUNDED', DB::table('mkv_work_orders')->where('id', $good->id)->value('status'));
        $this->travelBack();
    }
}
