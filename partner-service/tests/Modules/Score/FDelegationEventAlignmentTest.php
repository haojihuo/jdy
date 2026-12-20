<?php

namespace Tests\Modules\Score;

use App\Modules\Delegation\Services\DelegationService;
use Illuminate\Support\Facades\DB;

/**
 * K 包：E 的委托计分按 F 实际发出的事件名与载荷（DelegationService::emit / Timers）对齐。
 *   delegation.confirmed {response_seconds} → DELEG_CONFIRM_MIN（分钟）
 *   delegation.published {system_ids, form_ids} → BUILD_PUBLISHED（每个表单一条，同委托重放不重复）
 *   delegation.overdue {deadline_at}（无 overdue_days）→ DELEG_OVERDUE_MARK + 扣分按截止时间折算天数
 */
class FDelegationEventAlignmentTest extends ScoreTestCase
{
    private function delegation(int $mid): object
    {
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $id = DB::table('dlg_delegations')->insertGetId([
            'no' => 'DLK0100', 'customer_company_id' => 300, 'partner_subject_id' => $m->subject_id, 'partner_company_id' => $m->company_id, 'membership_id' => $mid,
            'types' => '["build"]', 'scope_json' => '{"systems":[{"system_id":7,"mode":"modify"}]}', 'status' => 'IN_PROGRESS', 'created_by' => 3001,
            'deliver_by' => now()->subDays(3), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('dlg_delegations')->where('id', $id)->first();
    }

    private function fact(string $type): ?object
    {
        return DB::table('ps_facts')->where('fact_type', $type)->first();
    }

    public function test_f_payloads_feed_e_facts(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $d = $this->delegation($mid);
        $svc = app(DelegationService::class);

        $svc->emit($d, 'delegation.confirmed', ['deadline_at' => now()->toIso8601String(), 'seat_count' => 1, 'response_seconds' => 1800]);
        $this->assertEqualsWithDelta(30.0, (float) $this->fact('DELEG_CONFIRM_MIN')->value, 0.01);

        $svc->emit($d, 'delegation.published', ['system_ids' => [7], 'form_ids' => [71, 72], 'seat_count' => 1, 'published_at' => now()->toIso8601String()]);
        $svc->emit($d, 'delegation.published', ['system_ids' => [7], 'form_ids' => [71, 72]], 'replay');
        $this->assertSame(2, DB::table('ps_facts')->where('fact_type', 'BUILD_PUBLISHED')->count());

        $svc->emit($d, 'delegation.overdue', ['deadline_at' => now()->subDays(3)->toIso8601String()], 'k');
        $this->assertNotNull($this->fact('DELEG_OVERDUE_MARK'));
    }
}
