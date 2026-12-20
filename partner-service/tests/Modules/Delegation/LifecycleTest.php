<?php

namespace Tests\Modules\Delegation;

use Illuminate\Support\Facades\DB;

/** 伙伴退出 / 清退 / 合作结束对委托的影响（契约裁定 3.12） */
class LifecycleTest extends DelegationTestCase
{
    public function test_exit_request_registers_obligation_and_finish_resolves_it(): void
    {
        $id = $this->accepted();
        $this->lifecycle()->startExit($this->partnerMid, '不做了', 'VOLUNTARY', 'USER', 60);
        $this->assertSame('EXITING', DB::table('pt_memberships')->where('id', $this->partnerMid)->value('status'));
        $o = DB::table('pt_exit_obligations')->where('membership_id', $this->partnerMid)->where('kind', 'DELEGATION')->first();
        $this->assertNotNull($o);
        $this->assertSame('dlg:'.$id, $o->ref);
        $this->assertSame('OPEN', $o->status);
        // 退出中委托继续：仍可进入
        $this->assertTrue($this->ctx($id, 61, 500)['valid']);
        $this->postJson("/api/v1/partner/delegations/customer/$id/terminate", ['reason' => '提前结束'], $this->gw(500, 50))->assertOk();
        $this->assertSame('RESOLVED', DB::table('pt_exit_obligations')->where('id', $o->id)->value('status'));
    }

    public function test_expel_terminates_open_delegations(): void
    {
        $id = $this->accepted();
        $this->lifecycle()->setFlag($this->partnerMid, 'EXPELLED', true, '清退', 900);
        $this->assertSame('TERMINATED', $this->st($id));
        $this->assertFalse($this->ctx($id, 61, 500)['valid']);
    }

    public function test_coop_end_terminates_and_pending_is_closed(): void
    {
        $id = $this->sent();
        \App\Modules\Core\Events\PartnerEvents::emit('coop.ended', ['subject_id' => $this->partnerSid, 'partner_id' => $this->partnerSid, 'client_company_id' => 500], 'coop.ended:t1');
        $this->assertSame('TERMINATED', $this->st($id));
        // 别的企业的合作结束不影响
        $id2 = $this->sent();
        \App\Modules\Core\Events\PartnerEvents::emit('coop.ended', ['subject_id' => $this->partnerSid, 'client_company_id' => 800], 'coop.ended:t2');
        $this->assertSame('PENDING_ACCEPT', $this->st($id2));
    }

    public function test_report_hook_registered(): void
    {
        $this->accepted();
        $this->getJson('/api/v1/partner/admin/reports/delegation', $this->admin())->assertOk()->assertJsonPath('data.kpis.0.value', 1);
    }
}
