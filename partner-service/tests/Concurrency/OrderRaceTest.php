<?php

namespace Tests\Concurrency;

use App\Modules\Core\Services\PartnerOrders;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Core\CoreTestCase;

/** 伙伴订单的真并发（product/fix-handoff/M2.md §9）：不重复开通、不重复退款、不留能付的废单、收了钱必有去向 */
final class OrderRaceTest extends CoreTestCase
{
    use RacesOnMysql;

    private const ROUNDS = 5;

    private int $company = 100;

    /** @return array{0:int, 1:string} 新企业的申请 + billing 单号 */
    private function fee(): array
    {
        $cid = $this->company++;
        $sid = $this->lifecycle()->ensureSubject($cid, null, 'ENTERPRISE', 'x'.$cid);
        $mid = $this->lifecycle()->createApplication($sid, 'SW_SP', 'SW_CERT', ['invited' => true]);

        return [$mid, (string) $this->lifecycle()->feeOrder($mid, 10)['order_no']];
    }

    private function orderRow(string $requestNo): object
    {
        return DB::table('pt_billing_orders')->where('request_no', $requestNo)->first();
    }

    private function livePeriods(int $mid): array
    {
        return DB::table('pt_membership_periods')->where('membership_id', $mid)->where('kind', 'NEW')->whereNull('voided_at')->pluck('order_no')->all();
    }

    private function refundCount(string $no): int
    {
        return $this->countCalls('POST /orders/'.$no.'/refund');
    }

    /** 通知和轮询同时到（本地还没单号）：单号补回，只开通一次 */
    public function test_callbacks_and_polls_together_fulfil_once(): void
    {
        for ($i = 0; $i < self::ROUNDS; $i++) {
            [$mid, $no] = $this->fee();
            DB::table('pt_billing_orders')->where('order_no', $no)->update(['order_no' => null, 'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5)]);
            $this->remote($no, 'PAID');
            $cb = [fn () => $this->callbackOf($no)];
            $poll = [fn () => [app(PartnerOrders::class)->poll()]];
            $res = $this->raceAll([$cb, $poll, $cb, $poll, $cb, $poll]);
            app(PartnerOrders::class)->poll();
            $row = $this->orderRow('PTN-'.$mid);
            $this->assertSame([$no, 'PAID'], [$row->order_no, $row->status], json_encode($res));
            $this->assertNotNull($row->handled_at);
            $this->assertSame([$no], $this->livePeriods($mid));
            $this->assertSame(1, DB::table('pt_events')->where('type', 'billing.order_paid')->where('payload', 'like', '%"'.$no.'"%')->count());
            $this->assertSame(1, DB::table('pt_membership_events')->where('membership_id', $mid)->where('action', 'PAID')->count());
            $this->assertSame(0, $this->refundCount($no));
            foreach ($res as $r) {
                $this->assertContains($r, ['200', 'ok'], json_encode($res));
            }
        }
    }

    /** 新旧两单同时到账：开通一张，另一张退一次 */
    public function test_old_and_new_orders_paid_together(): void
    {
        for ($i = 0; $i < self::ROUNDS; $i++) {
            [$mid, $no] = $this->fee();
            DB::table('pt_billing_orders')->where('order_no', $no)->update(['status' => 'CLOSED']);
            $no2 = (string) $this->lifecycle()->feeOrder($mid, 10)['order_no'];
            $this->assertNotSame($no, $no2);
            $this->remote($no, 'PAID');
            $this->remote($no2, 'PAID');
            $res = $this->raceAll([[fn () => $this->callbackOf($no)], [fn () => $this->callbackOf($no2)], [fn () => $this->callbackOf($no)], [fn () => $this->callbackOf($no2)]]);
            $live = $this->livePeriods($mid);
            $this->assertCount(1, $live, json_encode($res));
            $other = $live[0] === $no ? $no2 : $no;
            $this->assertSame([0, 1], [$this->refundCount($live[0]), $this->refundCount($other)], json_encode($res));
            $this->assertSame(['200', '200', '200', '200'], $res);
        }
    }

    /** 撤回（关单）和建单应答同时到：两边都不留能付的单 */
    public function test_withdraw_while_create_reply_is_on_the_way(): void
    {
        foreach ([0, 50, 100, 200, 350] as $delay) {
            $cid = $this->company++;
            $sid = $this->lifecycle()->ensureSubject($cid, null, 'ENTERPRISE', 'x'.$cid);
            $mid = $this->lifecycle()->createApplication($sid, 'SW_SP', 'SW_CERT', ['invited' => true]);
            $this->createReplyDelay = 200;
            $res = $this->raceAll([[fn () => [$this->lifecycle()->feeOrder($mid, 10)]], [fn () => [$this->lifecycle()->withdraw($mid, '不办了', 10)], $delay]]);
            $this->createReplyDelay = 0;
            $this->assertSame('ok', $res[1], json_encode($res));
            DB::table('pt_billing_orders')->where('ref_id', (string) $mid)->update(['created_at' => now()->subHours(7), 'updated_at' => now()->subHours(7)]);
            app(PartnerOrders::class)->poll();
            $this->assertSame('WITHDRAWN', DB::table('pt_memberships')->where('id', $mid)->value('status'));
            foreach (DB::table('pt_billing_orders')->where('ref_id', (string) $mid)->get() as $o) {
                $this->assertSame('CLOSED', $o->status, $delay.json_encode($res));
            }
            foreach ($this->billing()['orders'] as $o) {
                $this->assertSame('CLOSED', $o['status'], $delay.json_encode([$res, $o]));
            }
        }
    }

    /** 到账和撤回撞在一起：到账读完身份、还没锁住时撤回生效，钱也必须退 */
    public function test_paid_while_withdrawing_is_always_refunded_once(): void
    {
        foreach ([[600, 300], [0, 0], [0, 20], [300, 0], [0, 50]] as [$pause, $delay]) {
            [$mid, $no] = $this->fee();
            $this->remote($no, 'PAID');
            $res = $this->raceAll([
                [function () use ($no, $pause) {
                    $this->pauseAfterFirstRead('pt_memberships', $pause);

                    return $this->callbackOf($no);
                }],
                [fn () => [$this->lifecycle()->withdraw($mid, '不办了', 10)], $delay],
            ]);
            $this->callbackOf($no); // billing 会重发
            $this->assertSame('WITHDRAWN', DB::table('pt_memberships')->where('id', $mid)->value('status'), json_encode($res));
            $this->assertSame('PAID', $this->orderRow('PTN-'.$mid)->status);
            $keys = DB::table('pt_outbox')->where('dedupe_key', 'ptrefund:'.$no)->count();
            $this->assertGreaterThanOrEqual(1, $this->refundCount($no) + $keys, '钱收了没退：'.json_encode([$pause, $delay, $res]));
            $this->assertSame([], $this->livePeriods($mid));
        }
    }

    /** 升级补差价到账和撤销升级撞在一起：不升级，钱退回 */
    public function test_upgrade_paid_while_cancelling_is_refunded(): void
    {
        foreach ([[600, 300], [0, 0], [300, 0]] as [$pause, $delay]) {
            [$mid, $change, $no, $m] = $this->upgrade('FLOW');
            $res = $this->raceAll([
                [function () use ($no, $pause) {
                    $this->pauseAfterFirstRead('pt_plan_changes', $pause);

                    return $this->callbackOf($no);
                }],
                [fn () => [$this->lifecycle()->cancelChange($mid, 10)], $delay],
            ]);
            $this->callbackOf($no);
            $this->assertSame('CANCELLED', DB::table('pt_plan_changes')->where('id', $change)->value('status'), json_encode($res));
            $this->assertSame((int) $m->plan_id, (int) DB::table('pt_memberships')->where('id', $mid)->value('plan_id'));
            $this->assertGreaterThanOrEqual(1, $this->refundCount($no), '钱收了没退：'.json_encode([$pause, $delay, $res]));
            $this->assertSame(0, DB::table('pt_membership_periods')->where('order_no', $no)->whereNull('voided_at')->count());
        }
    }

    /** 付款即生效的升级：刚生效就不能再撤；撤成了就不生效。不会既升了档又退了钱 */
    public function test_upgrade_takes_effect_or_is_cancelled_but_not_both(): void
    {
        foreach ([[600, 300], [0, 0], [0, 30], [0, 60], [300, 0]] as [$pause, $delay]) {
            [$mid, $change, $no, $m] = $this->upgrade('PENDING_PAY');
            $res = $this->raceAll([
                [fn () => $this->callbackOf($no), $delay],
                [function () use ($mid, $pause) {
                    $this->pauseAfterFirstRead('pt_plan_changes', $pause);
                    $this->lifecycle()->cancelChange($mid, 10);
                }],
            ]);
            $this->callbackOf($no);
            $upgraded = (int) DB::table('pt_memberships')->where('id', $mid)->value('plan_id') !== (int) $m->plan_id;
            $status = DB::table('pt_plan_changes')->where('id', $change)->value('status');
            $this->assertSame($upgraded ? 'APPLIED' : 'CANCELLED', $status, json_encode([$pause, $delay, $res]));
            $this->assertSame($upgraded, $this->refundCount($no) === 0, json_encode([$pause, $delay, $upgraded, $res]));
            $this->assertSame($upgraded ? 'STATE_CONFLICT' : 'ok', $res[1] === 'NOT_FOUND' ? 'STATE_CONFLICT' : $res[1]);
        }
    }

    /** 一张已付款（通知未到）的升级单 @return array{0:int, 1:int, 2:string, 3:object} 身份、变更单、单号、升级前的身份行 */
    private function upgrade(string $status): array
    {
        $mid = $this->activeMembership($this->company++);
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $to = DB::table('pt_plans')->where('code', 'SW_GOLD')->where('is_latest', true)->first();
        $change = (int) DB::table('pt_plan_changes')->insertGetId(['membership_id' => $mid, 'type' => 'UPGRADE', 'from_plan_id' => $m->plan_id, 'to_plan_id' => $to->id, 'to_plan_code' => 'SW_GOLD',
            'status' => $status, 'amount_cents' => 50000, 'open_key' => 1, 'created_by' => 10, 'created_at' => now(), 'updated_at' => now()]);
        $no = (string) $this->lifecycle()->changeOrder($change, 10)['order_no'];
        $this->remote($no, 'PAID');

        return [$mid, $change, $no, $m];
    }
}
