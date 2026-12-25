<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 批准市场退款时、动钱前各去 market 核对一次；核对不通过或问不到就不动钱，单子留在待审 */
class MarketRefundVerifyTest extends TestCase
{
    use MarketHelpers;

    private int $asked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.market.service_url' => 'http://market.test', 'billing.market.callback_token' => 'cb-token']);
    }

    /** @param \Closure(int):mixed $answer 第几次问 → 回什么（null = 正常放行） */
    private function market(\Closure $answer): void
    {
        Http::fake(['market.test/api/v1/internal/market/refunds/verify' => function ($r) use ($answer) {
            $this->asked++;

            return $answer($this->asked) ?? Http::response(['code' => 'OK', 'data' => ['ok' => true, 'checked' => true, 'refund_key' => $r['refund_key'], 'amount_cents' => $r['amount_cents']]]);
        }, '*' => Http::response(['code' => 'OK', 'data' => []])]);
    }

    private function pending(string $mno, ?string $kind = 'AFTERSALE'): string
    {
        $this->paidMarketOrder(5, $mno);

        return $this->postJson("/api/v1/internal/billing/market/orders/{$mno}/refunds", ['idempotency_key' => 'as:'.$mno, 'lines' => [['line_no' => 1, 'amount_cents' => 3000]],
            'reason' => '售后', 'reason_kind' => $kind, 'operator_id' => 61], $this->mh())->assertOk()->assertJsonPath('data.status', 'PENDING')->json('data.refund_no');
    }

    private function approve(string $rno, int $who = 900)
    {
        return $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/approve", ['note' => 'ok'], $this->admin($who));
    }

    private function untouched(string $rno, int $cash): void
    {
        $this->assertSame('PENDING', DB::table('market_refunds')->where('refund_no', $rno)->value('status'));
        $this->assertSame($cash, $this->cash());
        $this->assertSame(0, (int) DB::table('market_order_lines')->sum('refunded_cash_cents'));
        $this->assertFalse(DB::table('wallet_txns')->where('idempotency_key', 'market-refund:'.$rno)->exists());
        $this->assertFalse(DB::table('market_outbox')->where('event_key', 'like', '%:REFUNDED:'.$rno)->exists());
    }

    private function cash(): int
    {
        return (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents');
    }

    public function test_asks_twice_then_pays_once(): void
    {
        $rno = $this->pending('MO-V1');
        $before = $this->cash();
        $this->market(fn () => null);
        $this->approve($rno)->assertOk()->assertJsonPath('data.status', 'REFUNDED');
        $this->assertSame(2, $this->asked);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/refunds/verify') && $r->hasHeader('X-Market-Internal-Token', 'cb-token') && $r['refund_key'] === 'as:MO-V1' && $r['amount_cents'] === 3000);
        $this->approve($rno)->assertOk(); // 重复点批准：不再问、不再退
        $this->assertSame(2, $this->asked);
        $this->assertSame($before + 3000, $this->cash());
    }

    public function test_installed_before_approval_is_refused(): void
    {
        $rno = $this->pending('MO-V2');
        $before = $this->cash();
        $this->market(fn () => Http::response(['code' => 'INSTALL_SUCCEEDED', 'message' => '第 1 项已经安装成功过'], 409));
        $this->approve($rno)->assertStatus(409)->assertJsonPath('code', 'INSTALL_SUCCEEDED');
        $this->untouched($rno, $before);
        // 不能批，但可以驳回；驳回不用核对
        $n = $this->asked;
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/reject", ['note' => '已装好'], $this->admin())->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame($n, $this->asked);
    }

    public function test_changed_between_approval_and_payment_rolls_back(): void
    {
        $rno = $this->pending('MO-V3', 'AUTO');
        $before = $this->cash();
        $this->market(fn (int $n) => $n === 2 ? Http::response(['code' => 'INSTALL_SUCCEEDED', 'message' => '装好了'], 409) : null);
        $this->approve($rno)->assertStatus(409);
        $this->assertSame(2, $this->asked);
        $this->untouched($rno, $before);
    }

    public function test_unknown_answers_never_pay(): void
    {
        $rno = $this->pending('MO-V4');
        $before = $this->cash();
        $answers = [
            fn () => throw new ConnectionException('x'), fn () => Http::response('oops', 500), fn () => Http::response('<html/>', 200), fn () => Http::response(['code' => 'OK', 'data' => []]),
            fn () => Http::response(['message' => 'Not Found'], 404), fn () => Http::response(['code' => 'FORBIDDEN'], 403),
            fn () => Http::response(['code' => 'OK', 'data' => ['ok' => true, 'refund_key' => 'other', 'amount_cents' => 3000]]),
            fn () => Http::response(['code' => 'OK', 'data' => ['ok' => true, 'refund_key' => 'as:MO-V4', 'amount_cents' => 2999]]),
            fn () => Http::response(['code' => 'OK', 'data' => ['ok' => 'true', 'refund_key' => 'as:MO-V4', 'amount_cents' => 3000]]),
        ];
        $this->market(fn (int $n) => $answers[$n - 1]());
        foreach ($answers as $i => $_) {
            $this->approve($rno)->assertStatus(503)->assertJsonPath('code', 'REFUND_VERIFY_UNAVAILABLE');
            $this->assertSame($i + 1, $this->asked);
        }
        config(['billing.market.callback_token' => '']);
        $this->approve($rno)->assertStatus(503);
        $this->untouched($rno, $before);
    }

    /** 特批、先行赔付带着审批人来：也要核对，没卸载干净就不动钱，卸完再批能成 */
    #[\PHPUnit\Framework\Attributes\DataProvider('approvedKinds')]
    public function test_special_and_compensation_ask_and_wait_for_cleanup(string $kind): void
    {
        $this->paidMarketOrder(5, 'MO-S1');
        $before = $this->cash();
        $clean = false;
        $this->market(function () use (&$clean) {
            return $clean ? null : Http::response(['code' => 'REFUND_PREPARING', 'message' => '应用正在卸载，卸完请再批一次', 'data' => ['phase' => 'CLEANING']], 409);
        });
        $this->postJson('/api/v1/internal/billing/market/orders/MO-S1/refunds', ['idempotency_key' => 'sr:1', 'lines' => [['line_no' => 1, 'amount_cents' => 3000]],
            'reason' => '特批', 'reason_kind' => $kind, 'operator_id' => 61, 'approver_id' => 62], $this->mh())->assertStatus(409)->assertJsonPath('code', 'REFUND_PREPARING');
        $rno = (string) DB::table('market_refunds')->where('idempotency_key', 'sr:1')->value('refund_no');
        $this->untouched($rno, $before);
        $clean = true;
        $this->approve($rno)->assertOk()->assertJsonPath('data.status', 'REFUNDED');
        $this->assertSame($before + 3000, $this->cash());
    }

    public static function approvedKinds(): array
    {
        return [['SPECIAL'], ['COMPENSATION']];
    }

    public function test_same_person_with_two_accounts_cannot_approve(): void
    {
        \Jdy2\OpsClient\SameStaff::useMap([61 => 7, 900 => 7]);
        try {
            $rno = $this->pending('MO-V7');
            $before = $this->cash();
            $this->market(fn () => null);
            $this->approve($rno)->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
            $this->assertSame(0, $this->asked);
            $this->untouched($rno, $before);
            $this->approve($rno, 901)->assertOk();
        } finally {
            \Jdy2\OpsClient\SameStaff::useMap(null);
        }
    }

    public function test_initiator_and_unrelated_refunds_do_not_ask(): void
    {
        $rno = $this->pending('MO-V5');
        $this->market(fn () => Http::response('x', 500));
        $this->approve($rno, 61)->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $svc = $this->pending('MO-V6', 'SERVICE');
        $this->approve($svc)->assertOk()->assertJsonPath('data.status', 'REFUNDED');
        $this->assertSame(0, $this->asked);
    }
}
