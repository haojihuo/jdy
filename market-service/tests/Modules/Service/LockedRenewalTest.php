<?php

namespace Tests\Modules\Service;

use App\Modules\Core\Services\Features;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** K7：伙伴退出后商品 LOCKED，已购托管订阅可续费，最多续到售后义务期末（按天折算价格）；暂停 / 没有义务期 / 已到期末 → 仍不能续 */
class LockedRenewalTest extends TestCase
{
    use Ms2Fakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
        Features::override(['subscription' => true]);
    }

    private function subscribe(): array
    {
        [$pid, $sid] = $this->makeProduct(['install_mode' => 'MANAGED', 'owner_partner_id' => 7, 'owner_company_id' => 70],
            ['pricing_mode' => 'SUBSCRIPTION', 'license_type' => 'SUBSCRIPTION', 'install_mode' => 'MANAGED', 'period_months' => 12, 'list_price_cents' => 120000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);

        return [$pid, DB::table('lic_licenses')->where('company_id', 5)->where('product_id', $pid)->first()];
    }

    private function partnerEvent(string $type, array $extra = []): void
    {
        $this->postJson('/api/v1/internal/market/partner-events', ['event_uid' => 'pml:'.$type.':'.bin2hex(random_bytes(3)), 'type' => 'membership.'.$type, 'subject_id' => 7] + $extra,
            $this->internal('partner'))->assertOk();
    }

    public function test_locked_product_renews_up_to_obligation_end(): void
    {
        [$pid, $l] = $this->subscribe();
        $expires = Clock::parse((string) $l->expires_at);
        // 暂停（paused）：锁定但没有义务期末 → 不能续
        $this->partnerEvent('paused');
        $this->assertSame('LOCKED', DB::table('mkt_products')->where('id', $pid)->value('status'));
        $this->postJson("/api/v1/market/licenses/{$l->id}/renew", [], $this->gw(5))->assertStatus(409)->assertJsonPath('data.state', 'LOCKED');
        // 退出：义务期末 = 到期后 2 个月 → 可续，只续到义务期末、按天折算
        $end = $expires->addMonths(2);
        $this->partnerEvent('exited', ['obligation_end_at' => $end->toIso8601String()]);
        $this->assertSame($end->format('Y-m-d H:i:s'), (string) DB::table('mkv_seller_exits')->where('subject_id', 7)->value('obligation_end_at'));
        $q = $this->postJson("/api/v1/market/licenses/{$l->id}/renew", [], $this->gw(5))->assertOk()->json('data');
        $pay = (int) $q['lines'][0]['pay_cents'];
        $this->assertGreaterThan(15000, $pay);
        $this->assertLessThan(25000, $pay); // 约 2/12 × 1200 元
        $rno = $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw(5))->assertOk()->json('data.order_no');
        $this->pay($rno);
        $l2 = DB::table('lic_licenses')->where('id', $l->id)->first();
        $this->assertSame($end->format('Y-m-d H:i:s'), (string) $l2->expires_at);
        // 转副本排期按新到期 − 30 天重排
        $this->assertSame($end->subDays(30)->format('Y-m-d'), substr((string) $l2->copy_convert_at, 0, 10));
        // 已到义务期末：不能再续
        $this->postJson("/api/v1/market/licenses/{$l->id}/renew", [], $this->gw(5))->assertStatus(409);
    }

    public function test_restored_clears_obligation(): void
    {
        [, $l] = $this->subscribe();
        $this->partnerEvent('exited', ['obligation_end_at' => Clock::now()->addYears(3)->toIso8601String()]);
        $this->assertTrue(DB::table('mkv_seller_exits')->where('subject_id', 7)->exists());
        $this->partnerEvent('restored');
        $this->assertFalse(DB::table('mkv_seller_exits')->where('subject_id', 7)->exists());
    }
}
