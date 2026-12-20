<?php

namespace Tests\Modules\Score;

use App\Modules\Flow\Ports\ScoreAdapter;
use Illuminate\Support\Facades\DB;

/**
 * Y：门槛指标（role_score / role_tag / served_companies / delivered_projects / no_violation / no_complaint）
 * 经 Flow 的 ScoreAdapter 调 ScoreQuery。之前 ScoreQuery 没有这些方法 → 指标永远「评分模块暂未就绪」，金牌门槛过不了。
 */
class YScoreQueryPortTest extends ScoreTestCase
{
    public function test_adapter_reads_score_metrics(): void
    {
        $mid = $this->activeMembership(2401);
        $sid = $this->subjectId($mid);
        $port = app(ScoreAdapter::class);

        $this->assertIsFloat($port->score($sid));
        $this->assertGreaterThan(0, $port->score($sid));
        $this->assertSame(0.0, $port->score($sid, 'NO_SUCH_ROLE'));
        $this->assertIsArray($port->tags($sid));
        $this->assertSame(0, $port->violationCount($sid, 180));
        $this->assertSame(0, $port->upheldComplaintCount($sid, 180));
        $this->assertSame(0, $port->deliveredProjects($sid));

        foreach ([[3001, null], [3002, now()->subDays(10)], [3002, null], [3003, now()->subDays(400)]] as $i => [$client, $ended]) {
            DB::table('ps_service_links')->insert(['subject_id' => $sid, 'membership_id' => $mid, 'client_company_id' => $client, 'ref_type' => 'COOP', 'ref_id' => 'y'.$i,
                'status' => $ended ? 'ENDED' : 'ACTIVE', 'started_at' => now()->subDays(500), 'ended_at' => $ended, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertSame(3, $port->servedCompanies($sid));
        $this->assertSame(2, $port->servedCompanies($sid, 365));

        DB::table('ps_facts')->insert(['event_uid' => 'deleg_ontime:y1', 'subject_id' => $sid, 'fact_type' => 'DELEG_ONTIME', 'ref_type' => 'delegation', 'ref_id' => 'y1', 'value' => 100, 'occurred_at' => now(), 'created_at' => now()]);
        $this->assertSame(1, $port->deliveredProjects($sid, 30));

        DB::table('ps_complaints')->insert(['complaint_no' => 'CPY1', 'subject_id' => $sid, 'client_company_id' => 3001, 'relation_type' => 'COOP', 'relation_ref' => 'y0', 'type' => 'QUALITY',
            'severity' => 'GENERAL', 'content' => 'x', 'status' => 'CLOSED', 'ruling' => 'UPHELD', 'ruled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ps_penalties')->insert(['penalty_no' => 'PNY1', 'subject_id' => $sid, 'source' => 'COMPLAINT', 'source_ref' => 'CPY1', 'status' => 'FINAL', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, $port->upheldComplaintCount($sid, 180));
        $this->assertSame(1, $port->violationCount($sid, 180));
        DB::table('ps_penalties')->where('penalty_no', 'PNY1')->update(['status' => 'REVOKED']);
        $this->assertSame(0, $port->upheldComplaintCount($sid, 180));
        $this->assertSame(0, $port->violationCount($sid, 180));
    }
}
