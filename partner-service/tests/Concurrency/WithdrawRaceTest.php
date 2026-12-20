<?php

namespace Tests\Concurrency;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Core\CoreTestCase;

/** R18：推广收益余额 99.75 元，4 路同时各提 30 元：只能挂出 3 张（合计不超过余额），第 4 张 402 */
final class WithdrawRaceTest extends CoreTestCase
{
    use RacesOnMysql;

    public function test_parallel_withdrawals_do_not_exceed_balance(): void
    {
        $this->activeMembership(100);
        $this->wallets['PROMO_EARNINGS'] = 9975;
        $this->billingHook = fn (string $method, string $path) => $path === '/typed-wallets/refund-to-cash'
            ? Http::response(['code' => 'DUAL_REVIEW_REQUIRED', 'message' => '需要双人'], 409) : null;
        $go = fn (string $k) => [fn () => $this->postJson('/api/v1/partner/commission/withdraw', ['amount_cents' => 3000, 'idempotency_key' => $k], $this->gw(100))->status()];
        $res = $this->raceAll([$go('r1'), $go('r2'), $go('r3'), $go('r4')]);
        sort($res);
        $this->assertSame(['200', '200', '200', '402'], $res);
        $this->assertSame(3, DB::table('pt_admin_requests')->where('action', 'WALLET_REFUND')->where('status', 'PENDING')->count());
    }
}
