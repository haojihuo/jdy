<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Outbox;
use App\Modules\Trade\Services\Settlement;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Trade\BillingFake;
use Tests\TestCase;

/**
 * F3（E07 P2-14）：伙伴售后义务外发箱。partner 只在身份退出中时收义务登记（否则 409 STATE_CONFLICT）：
 * 正常身份下登记 / 结清都算处理完、不再无限重试；身份进入退出中（membership.paused）时补登记售后期内的行。
 */
final class PartnerObligationTest extends TestCase
{
    use BillingFake;

    private bool $exiting = false;

    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
    }

    private function partnerFake(): void
    {
        Http::swap(new Factory(app('events')));
        Http::fake(function ($r) {
            $url = $r->url();
            if (str_contains($url, 'partner.test') && str_contains($url, '/obligations')) {
                $this->calls[] = $url;
                if (str_ends_with($url, '/obligations') && ! $this->exiting) {
                    return Http::response(['code' => 'STATE_CONFLICT', 'message' => '身份不在退出中', 'data' => ['state' => 'ACTIVE', 'allowed' => ['EXITING']]], 409);
                }

                return Http::response(['code' => 'OK', 'data' => str_ends_with($url, '/obligations') ? ['id' => 55] : null]);
            }

            return Http::response(['code' => 'OK', 'data' => []]);
        });
    }

    public function test_active_partner_obligation_is_not_retried_and_exit_registers_open_lines(): void
    {
        [, $sid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70, 'listing_role_id' => 33], ['list_price_cents' => 10000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => 'BO'.substr($no, 2).':PAID'])->assertOk();
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->first();
        $this->partnerFake();

        // 身份正常：登记 409 → 处理完，不重试
        app(Outbox::class)->run();
        $reg = DB::table('mkt_outbox')->where('dedupe_key', 'obl:'.$no.':1')->first();
        $this->assertSame('DONE', $reg->status);
        $this->assertNull(DB::table('mkt_order_lines')->where('id', $line->id)->value('obligation_id'));

        // 身份进入退出中：partner 投 membership.paused → 补登记
        $this->exiting = true;
        MarketEvents::emit('partner.membership.paused', ['event_uid' => 'pml:7:2:paused', 'subject_id' => 7], 'pt:pml:7:2:paused', 'partner-service');
        app(Outbox::class)->run();
        $this->assertSame(55, (int) DB::table('mkt_order_lines')->where('id', $line->id)->value('obligation_id'));

        // 售后期满结清：有义务号 → 调 resolve
        app(Settlement::class)->resolveObligation(DB::table('mkt_order_lines')->where('id', $line->id)->first(), '售后期满');
        app(Outbox::class)->run();
        $this->assertSame(0, DB::table('mkt_outbox')->where('kind', 'PARTNER_OBLIGATION')->where('status', 'PENDING')->count());
        $this->assertTrue(collect($this->calls)->contains(fn ($u) => str_ends_with($u, '/obligations/55/resolve')));
    }

    public function test_resolve_without_registration_is_noop(): void
    {
        [, $sid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70, 'listing_role_id' => 33], ['list_price_cents' => 10000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => 'BO'.substr($no, 2).':PAID'])->assertOk();
        $this->partnerFake();
        app(Outbox::class)->run();
        app(Settlement::class)->resolveObligation(DB::table('mkt_order_lines')->where('order_no', $no)->first(), '已全额退款');
        app(Outbox::class)->run();
        $this->assertSame('DONE', DB::table('mkt_outbox')->where('dedupe_key', 'oblr:'.$no.':1')->value('status'));
        $this->assertFalse(collect($this->calls)->contains(fn ($u) => str_contains($u, '/resolve')));
    }
}
