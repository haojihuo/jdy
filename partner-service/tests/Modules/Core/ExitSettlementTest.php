<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Core\Events\PartnerEvents;
use Illuminate\Support\Facades\DB;

/**
 * 退出结算编排（P1 §6.4，Z4 / D1 / D10）：billing 全部 mock，断言资金调用的先后顺序与幂等键稳定。
 * 顺序：撤加成 → 收礼包 → 冻结保证金 →（义务结清）→ 预存款转现金 →（年费退款）→ 冻结期满解冻 → 退到现金。
 */
class ExitSettlementTest extends CoreTestCase
{
    private function fundOps(): array
    {
        return array_values(array_filter($this->callSeq(), fn ($l) => preg_match('#^(DELETE /grants|POST /typed-wallets/|POST /gifts/.+/revoke|POST /orders/.+/refund)#', $l)));
    }

    public function test_voluntary_exit_fund_call_order(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        // 模拟 D 模块：收到退出请求就登记一条在途合作义务
        PartnerEvents::on('membership.exit_requested', function (PartnerEvent $e) {
            app(\App\Modules\Core\Services\PartnerLifecycle::class)->registerObligation((int) $e->payload['membership_id'], 'COOP', 'coop:1', 'coop', '在途合作');
        });
        $this->billingCalls = [];
        $this->lifecycle()->startExitSettlement($mid, '不做了');
        $this->assertSame('EXITING', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        $this->assertTrue(DB::table('pt_events')->where('type', 'membership.exit_requested')->exists());
        $ops = $this->fundOps();
        $this->assertSame('DELETE /grants', $ops[0]);
        $this->assertSame('POST /typed-wallets/freeze', end($ops));
        $freeze = collect($this->billingCalls)->firstWhere('path', '/typed-wallets/freeze');
        $this->assertSame(500000, $freeze['body']['amount_cents']);
        $this->assertSame('DEPOSIT', $freeze['body']['wallet_code']);

        // 义务未结清：不转 EXITED，也不动预存款
        $this->artisan('partner:outbox')->assertSuccessful();
        $this->assertSame('EXITING', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        $this->assertNotContains('POST /typed-wallets/transfer-to-cash', $this->callSeq());

        // 其他模块（如 D）也可能登记了义务：全部经内部接口结清
        foreach (DB::table('pt_exit_obligations')->where('membership_id', $mid)->where('status', 'OPEN')->pluck('id') as $oid) {
            $this->postJson('/api/v1/internal/partner/obligations/'.$oid.'/resolve', ['note' => '已结束'], $this->internal())->assertOk();
        }
        $this->assertSame('EXITED', DB::table('pt_memberships')->where('id', $mid)->value('status'), json_encode([DB::table('pt_exit_settlements')->get(['step', 'status', 'error']), DB::table('pt_exit_obligations')->get(['kind', 'status'])], JSON_UNESCAPED_UNICODE));
        $this->assertSame('INACTIVE', DB::table('pt_subjects')->where('company_id', 100)->value('status'));
        $ops = $this->fundOps();
        $this->assertSame('POST /typed-wallets/transfer-to-cash', end($ops));
        // 自愿退出：年费不退（Z4）
        $this->assertEmpty(array_filter($ops, fn ($l) => str_contains($l, '/refund')));
        // 保证金冻结 90 天内不退
        $this->artisan('partner:outbox')->assertSuccessful();
        $this->assertNotContains('POST /typed-wallets/refund-to-cash', $this->callSeq());

        $this->travel(91)->days();
        $this->artisan('partner:outbox')->assertSuccessful();
        $ops = $this->fundOps();
        $n = count($ops);
        $this->assertSame(['POST /typed-wallets/unfreeze', 'POST /typed-wallets/refund-to-cash'], [$ops[$n - 2], $ops[$n - 1]]);
        $unfreeze = collect($this->billingCalls)->firstWhere('path', '/typed-wallets/unfreeze');
        $this->assertSame(500000, $unfreeze['body']['amount_cents']);
        $this->assertSame(0, DB::table('pt_exit_settlements')->where('membership_id', $mid)->whereIn('status', ['PENDING', 'FAILED'])->count());

        // 全序：DELETE grants < freeze < transfer < unfreeze < refund-to-cash
        $pos = fn ($l) => array_search($l, $ops, true);
        $this->assertTrue($pos('DELETE /grants') < $pos('POST /typed-wallets/freeze'));
        $this->assertTrue($pos('POST /typed-wallets/freeze') < $pos('POST /typed-wallets/transfer-to-cash'));
        $this->assertTrue($pos('POST /typed-wallets/transfer-to-cash') < $pos('POST /typed-wallets/unfreeze'));

        // 再跑也不会重复打款
        $before = count($this->fundOps());
        $this->artisan('partner:outbox')->assertSuccessful();
        $this->assertSame($before, count($this->fundOps()));
    }

    public function test_platform_reason_refunds_fee_and_deposit_immediately(): void
    {
        $sid = $this->lifecycle()->ensureSubject(100, null, 'ENTERPRISE', 'x');
        $mid = $this->lifecycle()->createApplication($sid, 'SW_SP', 'SW_CERT', ['invited' => true]);
        $orderNo = $this->lifecycle()->feeOrder($mid, 10)['order_no'];
        $this->billingCallback(['order_no' => $orderNo, 'status' => 'PAID', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid])->assertOk();
        $this->lifecycle()->activate($mid, []);
        $this->billingCalls = [];
        $this->lifecycle()->startExit($mid, '平台关停该角色', 'PLATFORM', 'PLATFORM', 900);
        $this->assertSame('EXITED', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        $ops = $this->fundOps();
        $pos = fn ($prefix) => array_key_first(array_filter($ops, fn ($l) => str_starts_with($l, $prefix)));
        $this->assertNotNull($pos('POST /orders/'));
        $this->assertTrue($pos('DELETE /grants') < $pos('POST /typed-wallets/freeze'));
        // X1（R2 P1-1）：年费退款在预存款转出之前（年费原路退回预存款的那部分要能被这次一起转出）
        $this->assertTrue($pos('POST /typed-wallets/freeze') < $pos('POST /orders/'));
        $this->assertTrue($pos('POST /orders/') < $pos('POST /typed-wallets/transfer-to-cash'));
        $this->assertTrue($pos('POST /typed-wallets/transfer-to-cash') < $pos('POST /typed-wallets/unfreeze'));
        $this->assertTrue($pos('POST /typed-wallets/unfreeze') < $pos('POST /typed-wallets/refund-to-cash'));
        $refund = collect($this->billingCalls)->first(fn ($c) => str_ends_with($c['path'], '/refund'));
        $this->assertGreaterThan(970000, $refund['body']['amount_cents']); // 几乎整年按天退
        $this->assertLessThanOrEqual(980000, $refund['body']['amount_cents']);
        $this->assertSame('CASH', $refund['body']['to']);
    }

    public function test_billing_failure_stops_later_steps_and_retries(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $this->billingDown = true;
        $this->lifecycle()->startExitSettlement($mid, 'x');
        // 第一步失败 → 后面不做，也不转 EXITED
        $this->assertSame('EXITING', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        $this->assertSame('FAILED', DB::table('pt_exit_settlements')->where('membership_id', $mid)->where('step', 'END_GRANTS')->value('status'));
        $this->assertSame('PENDING', DB::table('pt_exit_settlements')->where('membership_id', $mid)->where('step', 'FREEZE_DEPOSIT')->value('status'));
        // billing 恢复后由定时任务补上，并且最终转 EXITED
        $this->billingDown = false;
        $this->travel(2)->hours();
        $this->artisan('partner:outbox')->assertSuccessful();
        $this->artisan('partner:lifecycle')->assertSuccessful();
        $this->assertSame(0, DB::table('pt_exit_settlements')->where('membership_id', $mid)->whereIn('step', ['END_GRANTS', 'CLAWBACK_GIFTS', 'FREEZE_DEPOSIT'])->whereIn('status', ['PENDING', 'FAILED'])->count());
        $this->assertSame('EXITED', DB::table('pt_memberships')->where('id', $mid)->value('status'));
    }
}
