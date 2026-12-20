<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Score\Services\ExitObligations;
use Illuminate\Support\Facades\DB;

/**
 * K 包：退出时 A 要等「所有模块的 exit_requested 监听器都执行完」才判断能否 EXITED。
 * 用真实的 D（CoopEventListener：登记 COLLAB 后立即结清）、E（EventIngest → ExitObligations）、
 * F（PartnerLifecycleListener：在途委托）、G（ExitObligationListener：在途沙箱发布）监听器，
 * 在 B 流程结束那种「外层事务里调 startExitSettlement」的场景下验证：D 先结清不会让身份抢先 EXITED，
 * E/F/G 登记的义务都被等到，最后一条结清后才 EXITED。
 */
class ExitObligationWaitTest extends CoreTestCase
{
    private function mstatus(int $mid): string
    {
        return (string) DB::table('pt_memberships')->where('id', $mid)->value('status');
    }

    /** 给 E / F / G 各造一条在途业务，让它们的监听器有义务可登记 */
    private function inFlightWork(int $mid): array
    {
        $sid = $this->subjectId($mid);
        DB::table('ps_complaints')->insert([
            'complaint_no' => 'PC_K_1', 'subject_id' => $sid, 'membership_id' => $mid, 'client_company_id' => 300,
            'relation_type' => 'COOP', 'type' => 'QUALITY', 'severity' => 'MID', 'content' => '交付质量', 'status' => 'ACCEPTED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $did = DB::table('dlg_delegations')->insertGetId([
            'no' => 'DLK0001', 'customer_company_id' => 300, 'partner_subject_id' => $sid, 'partner_company_id' => 100, 'membership_id' => $mid,
            'types' => '["build"]', 'scope_json' => '{}', 'status' => 'IN_PROGRESS', 'created_by' => 3001,
            'deliver_by' => now()->addDays(10), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $pid = DB::table('sbx_publishes')->insertGetId([
            'delegation_id' => $did, 'submission_id' => 1, 'status' => 'PUBLISHING', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['delegation_id' => $did, 'publish_id' => $pid];
    }

    public function test_obligations_registered_by_d_e_f_g_are_waited_for_when_exit_starts_inside_a_transaction(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $ids = $this->inFlightWork($mid);

        // B 的 EndEffects 在事务里调 startExitSettlement：事件要等提交后才派发，startExit 末尾的 tryCompleteExit 不能抢先结束
        DB::transaction(fn () => $this->lifecycle()->startExitSettlement($mid, '流程通过：申请退出'));

        $ob = DB::table('pt_exit_obligations')->where('membership_id', $mid)->pluck('status', 'kind')->all();
        $this->assertSame('EXITING', $this->mstatus($mid), json_encode($ob));
        $this->assertSame('RESOLVED', $ob['COLLAB'] ?? null, 'D 登记后立即结清');
        $this->assertSame('OPEN', $ob['COMPLAINT'] ?? null, 'E 的投诉义务被等到');
        $this->assertSame('OPEN', $ob['DELEGATION'] ?? null, 'F 的委托义务被等到');
        $this->assertSame('OPEN', $ob['SANDBOX'] ?? null, 'G 的沙箱发布义务被等到');
        $this->assertSame('DISPATCHED', DB::table('pt_events')->where('type', 'membership.exit_requested')->value('status'));

        // 每分钟兜底也不会提前结束
        $this->artisan('partner:outbox')->assertSuccessful();
        $this->assertSame('EXITING', $this->mstatus($mid));

        // 逐个结清：E 靠 sweep（投诉结案），F / G 按 ref 回报
        DB::table('ps_complaints')->where('complaint_no', 'PC_K_1')->update(['status' => 'CLOSED']);
        app(ExitObligations::class)->sweep();
        $this->assertSame('EXITING', $this->mstatus($mid));
        app(PartnerLifecycle::class)->resolveObligationByRef($mid, 'DELEGATION', 'dlg:'.$ids['delegation_id'], '委托已结束');
        $this->assertSame('EXITING', $this->mstatus($mid));
        app(PartnerLifecycle::class)->resolveObligationByRef($mid, 'SANDBOX', 'sbx:pub:'.$ids['publish_id'], '发布已结束');
        $this->assertSame('EXITED', $this->mstatus($mid));
        $this->assertTrue(DB::table('pt_events')->where('type', 'membership.exited')->exists());
    }

    public function test_d_resolving_inside_dispatch_does_not_exit_before_later_listener_registers(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_STD');
        // 一个排在所有模块之后注册的监听器（模拟晚注册的模块）：D 已在它之前登记并结清
        PartnerEvents::on('membership.exit_requested', function (PartnerEvent $e) {
            app(PartnerLifecycle::class)->registerObligation((int) $e->payload['membership_id'], 'LATE', 'late:1', 'TEST', '晚注册模块');
        });
        $this->lifecycle()->startExitSettlement($mid, '不做了');
        $this->assertSame('EXITING', $this->mstatus($mid));
        $this->assertSame('OPEN', DB::table('pt_exit_obligations')->where('membership_id', $mid)->where('kind', 'LATE')->value('status'));
        app(PartnerLifecycle::class)->resolveObligationByRef($mid, 'LATE', 'late:1');
        $this->assertSame('EXITED', $this->mstatus($mid));
    }

    public function test_no_obligations_exits_at_end_of_same_request_after_commit(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_STD');
        DB::transaction(fn () => $this->lifecycle()->startExitSettlement($mid, '不做了'));
        // 事务提交 → 监听器全部执行（D 登记并结清）→ afterAll 钩子判断无未结义务 → EXITED
        $this->assertSame('EXITED', $this->mstatus($mid));
    }

    public function test_failed_listener_blocks_exit_until_redispatch_succeeds(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_STD');
        $fail = true;
        PartnerEvents::on('membership.exit_requested', function (PartnerEvent $e) use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('模块暂时不可用');
            }
            app(PartnerLifecycle::class)->registerObligation((int) $e->payload['membership_id'], 'LATE', 'late:2', 'TEST');
        });
        $this->lifecycle()->startExitSettlement($mid, '不做了');
        $this->assertSame('FAILED', DB::table('pt_events')->where('type', 'membership.exit_requested')->value('status'));
        $this->assertSame('EXITING', $this->mstatus($mid), '监听器失败时不能当作「无义务」直接退出');
        $this->artisan('partner:outbox')->assertSuccessful();
        $this->assertSame('EXITING', $this->mstatus($mid));

        $fail = false;
        $this->travel(2)->minutes();
        $this->artisan('partner:outbox')->assertSuccessful();
        $this->assertSame('DISPATCHED', DB::table('pt_events')->where('type', 'membership.exit_requested')->value('status'));
        $this->assertSame('EXITING', $this->mstatus($mid), '重派后补登记的义务也要等');
        app(PartnerLifecycle::class)->resolveObligationByRef($mid, 'LATE', 'late:2');
        $this->assertSame('EXITED', $this->mstatus($mid));
    }
}
