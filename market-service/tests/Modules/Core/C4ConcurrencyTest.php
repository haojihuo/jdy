<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\Features;
use App\Modules\License\Services\AutoRenew;
use App\Modules\License\Services\Licenses;
use App\Modules\Promo\Services\PromoEngine;
use App\Modules\Quote\Services\Quotes;
use App\Modules\Trade\Services\Checkout;
use App\Modules\Trade\Services\Orders;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Trade\BillingFake;
use Tests\TestCase;

/** C4 · 真并发（只在 MySQL 上跑，运行方式同 ConcurrencyTest）：抢最后一张券、一券两单、一份报价两单、接受撞撤回、自动续费两个进程 */
class C4ConcurrencyTest extends TestCase
{
    use BillingFake;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('只在 MySQL + pcntl 上跑');
        }
        $this->fakeServices();
        Features::override(['coupon' => true, 'quote' => true, 'auto_renew' => true, 'subscription' => true]);
        DB::commit();
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'migrations'") as $row) {
                DB::table($row->t)->delete();
            }
            DB::beginTransaction();
        }
        parent::tearDown();
    }

    private function race(int $n, callable $fn): void
    {
        $pids = [];
        for ($i = 0; $i < $n; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge();
                DB::reconnect();
                try {
                    $fn($i);
                } catch (\Throwable) {
                }
                posix_kill(posix_getpid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $p) {
            pcntl_waitpid($p, $status);
        }
        DB::purge();
        DB::reconnect();
    }

    private function campaign(array $rules): int
    {
        return (int) DB::table('mkc_campaigns')->insertGetId(['code' => 'R1', 'kind' => 'COUPON', 'name' => '券', 'bearer' => 'PLATFORM', 'status' => 'ACTIVE', 'rules' => json_encode($rules), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_last_coupon_goes_to_one_company(): void
    {
        $id = $this->campaign(['type' => 'AMOUNT', 'value' => 100, 'total' => 1]);
        $this->race(6, fn ($i) => app(PromoEngine::class)->claim($id, 10 + $i, 1));
        $this->assertSame(1, DB::table('mkc_coupons')->count());
        $this->assertSame(1, (int) DB::table('mkc_campaigns')->value('issued'));
    }

    public function test_one_coupon_two_orders(): void
    {
        [, $sid] = $this->makeProduct();
        $c = app(PromoEngine::class)->claim($this->campaign(['type' => 'AMOUNT', 'value' => 100]), 5, 10)['coupon_no'];
        $tokens = [];
        for ($i = 0; $i < 4; $i++) {
            $tokens[] = app(Checkout::class)->issueToken(5, 10, app(Checkout::class)->quote(5, 10, ['items' => [['sku_id' => $sid]], 'coupon_nos' => [$c]]));
        }
        $this->race(4, fn ($i) => app(Orders::class)->submit($tokens[$i], 5, 10));
        $this->assertSame(1, DB::table('mkt_orders')->count());
        $this->assertSame(1, DB::table('mkc_usages')->count());
    }

    private function quoted(): array
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $svc = app(Quotes::class);
        $rq = $svc->createRequest(5, 10, ['product_id' => $pid, 'requirement' => 'x']);

        return [$rq, $svc->sendQuote($rq, 70, ['price_cents' => 5000])];
    }

    public function test_one_quote_two_orders(): void
    {
        [$rq, $q] = $this->quoted();
        $sku = app(Quotes::class)->accept($rq, $q->quote_no)['sku_id'];
        $tokens = [];
        for ($i = 0; $i < 4; $i++) {
            $tokens[] = app(Checkout::class)->issueToken(5, 10, app(Checkout::class)->quote(5, 10, ['items' => [['sku_id' => $sku]]]));
        }
        $this->race(4, fn ($i) => app(Orders::class)->submit($tokens[$i], 5, 10));
        $this->assertSame(1, DB::table('mkt_orders')->count());
    }

    public function test_accept_versus_withdraw_and_reprice(): void
    {
        for ($round = 0; $round < 5; $round++) {
            [$rq, $q] = $this->quoted();
            $this->race(3, fn ($i) => match ($i) {
                0 => app(Quotes::class)->accept($rq, $q->quote_no),
                1 => app(Quotes::class)->withdraw($rq, $q->quote_no),
                2 => app(Quotes::class)->sendQuote($rq, 70, ['price_cents' => 9000]),
            });
            $accepted = DB::table('mkq_quotes')->where('request_id', $rq->id)->where('status', 'ACCEPTED')->count();
            $skus = DB::table('mkt_skus')->where('source_ref', 'quote:'.$q->quote_no)->count();
            $this->assertSame($accepted, $skus, '没接受成功就不能留下专属规格');
            if ($accepted === 1) {
                $this->assertSame('ACCEPTED', DB::table('mkq_requests')->where('id', $rq->id)->value('status'));
                $this->assertSame(0, DB::table('mkq_quotes')->where('request_id', $rq->id)->where('status', 'SENT')->count());
            }
        }
    }

    public function test_two_sweepers_charge_once(): void
    {
        [$pid, $sid] = $this->makeProduct(['install_mode' => 'MANAGED'], ['pricing_mode' => 'SUBSCRIPTION', 'license_type' => 'SUBSCRIPTION', 'install_mode' => 'MANAGED', 'period_months' => 12]);
        $end = Clock::now()->addDays(2)->format('Y-m-d H:i:s');
        $lid = app(Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'sku_id' => $sid, 'type' => 'SUBSCRIPTION', 'mode' => 'MANAGED', 'source' => 'ORDER', 'source_ref' => 'cc', 'expires_at' => $end]);
        app(AutoRenew::class)->enable(DB::table('lic_licenses')->where('id', $lid)->first(), 10, 10000, null);
        $this->race(4, fn () => app(AutoRenew::class)->sweep());
        $this->assertSame(1, DB::table('lic_auto_renew_runs')->count());
        DB::table('lic_auto_renew_runs')->update(['next_try_at' => Clock::ts(Clock::now()->subMinute())]);
        $this->race(4, fn () => app(AutoRenew::class)->sweep());
        $this->assertSame(1, DB::table('mkt_orders')->where('kind', 'RENEW')->count());
        $this->assertSame('CHARGED', DB::table('lic_auto_renew_runs')->value('status'));
    }
}
