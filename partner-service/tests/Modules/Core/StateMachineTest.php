<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\MembershipStateMachine;
use App\Modules\Core\Services\Rules;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/** Z14 状态机：所有 (from, to) 组合，合法的能迁、非法的抛 STATE_CONFLICT 且不改数据 */
class StateMachineTest extends CoreTestCase
{
    public function test_full_transition_matrix(): void
    {
        $sm = app(MembershipStateMachine::class);
        $mid = $this->activeMembership(100);
        $checked = 0;
        foreach (Rules::STATUSES as $from) {
            foreach (Rules::STATUSES as $to) {
                $this->forceStatus($mid, $from);
                $legal = in_array($to, Rules::TRANSITIONS[$from] ?? [], true);
                $this->assertSame($legal, $sm->canTransition($from, $to), "$from → $to");
                try {
                    $row = $sm->transition($mid, $to, 'TEST');
                    $this->assertTrue($legal, "非法迁移被放行：$from → $to");
                    $this->assertSame($to, $row->status);
                    $this->assertSame(Rules::isTerminal($to) ? null : 1, $row->live_key === null ? null : (int) $row->live_key, "live_key after $to");
                } catch (PartnerException $e) {
                    $this->assertFalse($legal, "合法迁移被拒：$from → $to");
                    $this->assertSame('STATE_CONFLICT', $e->errorCode);
                    $this->assertSame($from, DB::table('pt_memberships')->where('id', $mid)->value('status'));
                }
                $checked++;
            }
        }
        $this->assertSame(count(Rules::STATUSES) ** 2, $checked);
    }

    public function test_terminal_states_have_no_exit(): void
    {
        foreach (['EXITED', 'REJECTED', 'WITHDRAWN'] as $s) {
            $this->assertSame([], Rules::TRANSITIONS[$s]);
            $this->assertTrue(Rules::isTerminal($s));
        }
    }

    public function test_illegal_business_actions_return_409(): void
    {
        $mid = $this->activeMembership(100);
        // ACTIVE 不能撤回
        $this->postJson("/api/v1/partner/memberships/{$mid}/withdraw", [], $this->gw(100))->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        // 已退出的不能恢复、不能再退出
        $this->forceStatus($mid, 'EXITED');
        $this->postJson("/api/v1/partner/admin/memberships/{$mid}/restore", ['expires_at' => now()->addYear()->toDateString(), 'reason' => 'x'], $this->admin())->assertStatus(409);
        $this->postJson("/api/v1/partner/memberships/{$mid}/exit", ['reason' => 'x'], $this->gw(100))->assertStatus(409);
    }

    public function test_activate_requires_payment_unless_waived(): void
    {
        $sid = $this->lifecycle()->ensureSubject(100, null, 'ENTERPRISE', 'x');
        $mid = $this->lifecycle()->createApplication($sid, 'SW_SP', 'SW_CERT', ['invited' => true]);
        try {
            $this->lifecycle()->activate($mid, []);
            $this->fail('未付款不应开通');
        } catch (PartnerException $e) {
            $this->assertSame('PAYMENT_REQUIRED', $e->errorCode);
        }
        $this->lifecycle()->activate($mid, ['payment_waived' => true, 'operator_id' => 1]);
        $this->assertSame('ACTIVE', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        // 幂等：再调一次不报错
        $this->lifecycle()->activate($mid, ['payment_waived' => true]);
    }

    public function test_lifecycle_expiry_chain(): void
    {
        $mid = $this->activeMembership(100);
        DB::table('pt_memberships')->where('id', $mid)->update(['expires_at' => now()->subDay(), 'auto_renew' => false]);
        $this->artisan('partner:lifecycle')->assertSuccessful();
        $this->assertSame('GRACE', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        DB::table('pt_memberships')->where('id', $mid)->update(['grace_ends_at' => now()->subDay()]);
        $this->artisan('partner:lifecycle')->assertSuccessful();
        $this->assertSame('SUSPENDED', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        DB::table('pt_memberships')->where('id', $mid)->update(['suspend_ends_at' => now()->subDay()]);
        $this->artisan('partner:lifecycle')->assertSuccessful();
        $this->assertSame('DEACTIVATED', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        $this->assertTrue(DB::table('pt_events')->where('type', 'membership.fee_overdue')->exists());
    }
}
