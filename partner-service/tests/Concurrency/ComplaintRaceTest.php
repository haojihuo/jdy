<?php

namespace Tests\Concurrency;

use Illuminate\Support\Facades\DB;
use Tests\Modules\Score\ScoreTestCase;

/** 企业撤回和平台受理 / 驳回同一时刻发生：只有一个成功；撤回先成功的，服务商什么都看不到 */
final class ComplaintRaceTest extends ScoreTestCase
{
    use RacesOnMysql;

    public function test_withdraw_against_accept_and_reject(): void
    {
        $mid = $this->activeMembership(2801);
        $this->delegationLink($mid, 3801, 'D-RC');
        $seen = [];
        foreach ([[0, 0], [0, 15], [15, 0], [0, 30], [30, 0], [0, 0], [5, 0], [0, 5]] as $i => [$dw, $da]) {
            $no = $this->ok($this->postJson('/api/v1/partner/score/complaints', ['target' => 'delegation:D-RC', 'type' => 'QUALITY', 'content' => '第 '.$i.' 次'], $this->gw(3801)))['complaint_no'];
            $verb = $i % 4 === 3 ? 'reject' : 'accept';
            $act = function (string $url, array $body, array $h) {
                $this->pauseAfterFirstRead('ps_complaints', 60); // 撑开「读完还没改」的空档
                return $this->postJson($url, $body, $h)->status();
            };
            [$w, $a] = $this->raceAll([
                [fn () => $act('/api/v1/partner/score/complaints/'.$no.'/withdraw', [], $this->gw(3801)), $dw],
                [fn () => $act('/api/v1/partner/admin/score/complaints/'.$no.'/'.$verb, ['reason' => '材料不足'], $this->admin()), $da],
            ]);
            $c = DB::table('ps_complaints')->where('complaint_no', $no)->first();
            $why = $i.' '.$verb.' 撤回='.$w.' 平台='.$a.' 结果='.$c->status;
            $this->assertEqualsCanonicalizing(['200', '409'], [$w, $a], $why);
            $this->assertSame($w === '200' ? 'WITHDRAWN' : ($verb === 'accept' ? 'DEFENDING' : 'NOT_ACCEPTED'), $c->status, $why);
            $visible = $a === '200' && $verb === 'accept';
            $this->getJson('/api/v1/partner/score/me/complaints/'.$no, $this->gw(2801))->assertStatus($visible ? 200 : 404);
            $this->assertSame($visible ? 1 : 0, DB::table('pt_todos')->where('ref_key', 'score:defense:'.$no)->count(), $why);
            $this->assertSame($visible, DB::table('pt_notify_outbox')->where('company_id', 2801)->where('vars', 'like', '%'.$no.'%')->exists(), $why);
            $seen[$w.$a] = true;
            DB::table('ps_complaints')->where('id', $c->id)->update(['open_key' => null]);
        }
        $this->assertNotEmpty($seen);
    }
}
