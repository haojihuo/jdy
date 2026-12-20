<?php

namespace Tests\Concurrency;

use Illuminate\Support\Facades\DB;
use Tests\Modules\Delegation\DelegationTestCase;

/** 委托提交、审核、撤回、暂停、终止的真并发（C5）：只有一个动作生效，提交记录和委托状态一致 */
final class DelegationRaceTest extends DelegationTestCase
{
    use RacesOnMysql;

    /** 每种提交结果对应的委托状态和事件 */
    private const ENDS = [
        'approved' => [['ACCEPTANCE', 'approved']], 'rejected' => [['REJECTED', 'rejected']], 'withdrawn' => [['IN_PROGRESS', 'withdrawn']],
        'pending' => [['PAUSED', 'paused'], ['TERMINATED', 'terminated']],
    ];

    /** @return array{0:int, 1:int} 已提交、待审核的委托和提交号 */
    private function submitted(): array
    {
        DB::table('pt_plan_entitlements')->whereIn('key', ['p_concurrent_delegations', 'p_delegation_staff'])->update(['value' => 99]);
        $id = $this->accepted();
        DB::table('dlg_delegations')->where('id', $id)->update(['status' => 'IN_PROGRESS']);
        $this->svc()->submit($this->svc()->find($id), 61, '');

        return [$id, (int) DB::table('dlg_submissions')->where('delegation_id', $id)->value('id')];
    }

    /** 两人同时审核、撤回、暂停、终止撞在一起 */
    public function test_review_withdraw_pause_terminate_have_one_winner(): void
    {
        $comments = ['comment' => '意见', 'items' => []];
        for ($round = 0; $round < 8; $round++) {
            [$id, $sid] = $this->submitted();
            $d = fn () => $this->svc()->find($id);
            $seen = $d(); // 都按「已提交」的旧样子动手，最容易撞上
            $jobs = [
                [fn () => [$this->svc()->review(clone $seen, $sid, 52, true, $comments)]],
                [fn () => [$this->svc()->review(clone $seen, $sid, 53, false, $comments)]],
                [fn () => [$this->svc()->withdraw(clone $seen, 61)]],
                [fn () => [$round % 2 ? $this->svc()->pause(clone $seen, 'customer', 50) : $this->svc()->terminate(clone $seen, 'customer', 50, '不做了')]],
            ];
            for ($i = 0; $i < $round; $i++) { // 轮流让不同的动作先跑
                $jobs[] = array_shift($jobs);
            }
            $res = $this->raceAll($jobs);
            sort($res);
            $this->assertSame(['STATE_CONFLICT', 'STATE_CONFLICT', 'STATE_CONFLICT', 'ok'], $res);
            $sub = DB::table('dlg_submissions')->find($sid);
            $events = DB::table('dlg_events')->where('delegation_id', $id)->whereIn('event', ['approved', 'rejected', 'withdrawn', 'paused', 'terminated'])->pluck('event')->all();
            $this->assertCount(1, $events);
            $this->assertContains([$this->st($id), $events[0]], self::ENDS[$sub->status], $sub->status);
            $this->assertSame(in_array($sub->status, ['approved', 'rejected'], true), $sub->reviewer_user_id !== null);
        }
    }

    /** 连点提交，同时客户暂停：最多一条待审；没提交成就一条都没有 */
    public function test_double_submit_and_pause(): void
    {
        for ($round = 0; $round < 5; $round++) {
            [$id, $sid] = $this->submitted();
            DB::table('dlg_submissions')->where('id', $sid)->delete();
            DB::table('dlg_delegations')->where('id', $id)->update(['status' => 'IN_PROGRESS']);
            $seen = $this->svc()->find($id);
            $submit = [fn () => [$this->svc()->submit(clone $seen, 61, '')]];
            $res = $this->raceAll([$submit, $submit, [fn () => [$this->svc()->pause(clone $seen, 'customer', 50)], $round * 3]]);
            $this->assertSame(1, count(array_keys($res, 'ok', true)), json_encode($res));
            $this->assertSame(2, count(array_keys($res, 'STATE_CONFLICT', true)), json_encode($res));
            $this->assertSame($this->st($id) === 'SUBMITTED' ? 1 : 0, DB::table('dlg_submissions')->where('delegation_id', $id)->count(), json_encode($res));
        }
    }
}
