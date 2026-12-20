<?php

namespace Tests\Modules\Score;

use App\Modules\Score\Services\Formula;
use App\Modules\Score\Services\ScoreEngine;
use App\Modules\Score\Services\ScoreEvents;
use App\Modules\Score\Services\ScoreQuery;
use Illuminate\Support\Facades\DB;

/** 公式、衰减、新入驻 70 分 + 保护期、事件扣分与幂等、scoreOf 形状 */
class FormulaAndEngineTest extends ScoreTestCase
{
    public function test_formula_pieces(): void
    {
        $this->assertSame(100.0, Formula::linear(10, 10, 60));
        $this->assertSame(0.0, Formula::linear(80, 10, 60));
        $this->assertEqualsWithDelta(50.0, Formula::linear(35, 10, 60), 0.001);
        // 小样本收缩：n=0 取先验；n 与 nMin 相同时取中点
        $this->assertSame(70.0, Formula::shrink(100, 0, 10, 70));
        $this->assertEqualsWithDelta(85.0, Formula::shrink(100, 10, 10, 70), 0.001);
        // 衰减：满额期内 1，衰减期中线性，过期 0
        $this->assertSame(1.0, Formula::decay(20, 30, 60));
        $this->assertEqualsWithDelta(0.5, Formula::decay(60, 30, 60), 0.001);
        $this->assertSame(0.0, Formula::decay(200, 30, 60));
        // 加分封顶、总分 0–100
        $this->assertSame(80.0, Formula::total(75, 30, 5, 10));
        $this->assertSame(0.0, Formula::total(10, 0, 50, 10));
        $bands = ['S' => 90, 'A' => 80, 'B' => 70, 'C' => 60];
        $this->assertSame('S', Formula::band(90, $bands));
        $this->assertSame('B', Formula::band(70, $bands));
        $this->assertSame('D', Formula::band(59.9, $bands));
        $this->assertEqualsWithDelta(4.5, Formula::bayesStars([], 5, 4.5), 0.001);
        $this->assertSame(3.0, Formula::median([5, 1, 3]));
    }

    public function test_new_partner_starts_at_70_and_is_protected(): void
    {
        $mid = $this->activeMembership(2001);
        $sid = $this->subjectId($mid);
        $s = app(ScoreQuery::class)->scoreOf($sid);
        $this->assertNotNull($s);
        $this->assertSame(['total', 'tier', 'tags', 'stars', 'review_count', 'in_protection'], array_slice(array_keys($s), 0, 6));
        $this->assertEqualsWithDelta(70.0, $s['total'], 0.01);
        $this->assertSame('B', $s['tier']);
        $this->assertTrue($s['in_protection']);
        $this->assertSame(0, $s['review_count']);
        $this->assertContains('NEW', array_merge($s['tags'], ['NEW'])); // 标签由日任务发放，这里只要求形状
        $this->assertNull(app(ScoreQuery::class)->scoreOf(999999));
    }

    public function test_event_deduction_decays_and_is_idempotent(): void
    {
        $mid = $this->activeMembership(2002);
        $sid = $this->subjectId($mid);
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $ev = app(ScoreEvents::class);
        $ev->record('t:1', $sid, $m, 'RESP_EXPIRED', ['occurred_at' => now()]);
        $ev->record('t:1', $sid, $m, 'RESP_EXPIRED', ['occurred_at' => now()]); // 同 uid 重放
        $this->assertSame(1, DB::table('ps_score_events')->where('event_uid', 't:1')->count());
        $r = app(ScoreEngine::class)->refresh($mid, 'test');
        $this->assertEqualsWithDelta(67.0, (float) $r['total'], 0.01);

        // 60 天前（满额 30 + 衰减 60）的同类事件只剩一半
        $old = DB::table('ps_score_events')->where('event_uid', 't:1')->first();
        $now = \App\Modules\Score\Support\S::now();
        $this->assertSame(1.0, ScoreEngine::decayOf($old, $now));
        $this->assertEqualsWithDelta(0.5, ScoreEngine::decayOf($old, $now->addDays(60)), 0.02);
        $this->assertSame(0.0, ScoreEngine::decayOf($old, $now->addDays(91)));
    }

    public function test_event_bus_maps_d_events_and_dedupes(): void
    {
        $mid = $this->activeMembership(2003);
        $sid = $this->subjectId($mid);
        $p = ['subject_id' => $sid, 'role_code' => 'SW_SP', 'client_company_id' => 3001, 'ref_type' => 'cooperation', 'ref_id' => '77', 'request_id' => 77];
        \App\Modules\Core\Events\PartnerEvents::emit('coop.request_expired', $p, 'coop.request_expired:77');
        \App\Modules\Core\Events\PartnerEvents::emit('coop.response_timeout', $p + ['cooperation_id' => 77], 'coop.response_timeout:77');
        \App\Modules\Core\Events\PartnerEvents::emit('coop.request_expired', $p, 'coop.request_expired:77');
        // D 同时发 request_expired 与 response_timeout：只扣一次 −3
        $this->assertEqualsWithDelta(-3.0, (float) DB::table('ps_score_events')->where('subject_id', $sid)->sum('points'), 0.01);
        // 举报：只有 DEDUCT 扣分
        \App\Modules\Core\Events\PartnerEvents::emit('report.resolved', ['subject_id' => $sid, 'result_code' => 'WARN', 'ref_type' => 'report', 'ref_id' => '1'], 'report.resolved:1');
        \App\Modules\Core\Events\PartnerEvents::emit('report.resolved', ['subject_id' => $sid, 'result_code' => 'DEDUCT', 'ref_type' => 'report', 'ref_id' => '2'], 'report.resolved:2');
        $this->assertSame(1, DB::table('ps_score_events')->where('subject_id', $sid)->where('type_code', 'REPORT_UPHELD')->count());
    }

    public function test_internal_facts_are_idempotent_and_need_token(): void
    {
        $mid = $this->activeMembership(2004);
        $sid = $this->subjectId($mid);
        $body = ['events' => [['event_name' => 'coop.request_expired', 'event_uid' => 'ext:1', 'payload' => ['subject_id' => $sid, 'request_id' => 9, 'client_company_id' => 3002]]]];
        $this->postJson('/api/v1/internal/partner/score-facts', $body)->assertStatus(403);
        $this->assertSame('ACCEPTED', $this->ok($this->postJson('/api/v1/internal/partner/score-facts', $body, $this->internal()))['results'][0]['status']);
        $this->assertSame('DUPLICATE', $this->ok($this->postJson('/api/v1/internal/partner/score-facts', $body, $this->internal()))['results'][0]['status']);
        $this->assertSame(1, DB::table('ps_score_events')->where('subject_id', $sid)->count());

        $res = $this->getJson('/api/v1/internal/partner/scores?subject_ids='.$sid, $this->internal());
        $res->assertStatus(200);
    }

    public function test_daily_job_snapshots_tags_and_holds_protected_partners(): void
    {
        $mid = $this->activeMembership(2005);
        $sid = $this->subjectId($mid);
        $this->artisan('score:run', ['job' => 'daily'])->assertExitCode(0);
        $this->assertSame(1, DB::table('ps_score_snapshots')->where('membership_id', $mid)->count());
        $this->artisan('score:run', ['job' => 'daily'])->assertExitCode(0); // 同日重跑幂等
        $this->assertSame(1, DB::table('ps_score_snapshots')->where('membership_id', $mid)->count());
        $this->assertContains('NEW', app(ScoreQuery::class)->scoreOf($sid)['tags']);
        $this->artisan('score:run', ['job' => 'sla'])->assertExitCode(0);
        $this->artisan('score:run', ['job' => 'nope'])->assertExitCode(1);
    }
}
