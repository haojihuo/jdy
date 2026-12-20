<?php

namespace Tests\Modules\Coop;

use App\Modules\Coop\Ports\CoreNotifyPort;
use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Services\CoopService;
use App\Modules\Flow\Ports\CoreAdapter;
use Illuminate\Support\Facades\DB;

/** 同一分钟里两条不同的通知都要发出去；同一条重复发仍合成一条（用真的 Notifier，不用假端口） */
class NotifyRefTest extends CoopTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(NotifyPort::class, new CoreNotifyPort());
    }

    private function contents(string $event, string $role = 'COOP_MANAGER'): array
    {
        return DB::table('pt_notify_outbox')->where('event', $event)->where('channel', 'inbox')->where('role', $role)->orderBy('id')->pluck('content')->all();
    }

    public function test_two_companies_requesting_in_the_same_minute_both_notify(): void
    {
        $this->partner(1, 701);
        $this->companies->add(501, '宁波第二家公司', '13900000000');
        $this->demand([1]);
        $coop = app(CoopService::class);
        $coop->createDemand($this->companyCtx(501), ['type_code' => 'system_build', 'budget_band' => '5k_20k', 'description' => str_repeat('需要搭建一套仓库管理系统并对接打印机。', 3), 'partner_subject_ids' => [1]]);
        $got = $this->contents('coop.request_received');
        $this->assertCount(2, $got);
        $this->assertStringContainsString('宁波第二家公司', $got[1]);
    }

    public function test_second_question_is_not_swallowed(): void
    {
        $this->partner(1, 701);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        $coop = app(CoopService::class);
        $coop->partnerRespond($this->partnerCtx(1), $id, 'need_info', ['question' => '请说明设备数量和现场网络情况']);
        $coop->companySupply($this->companyCtx(), $id, ['content' => '约 200 台设备，现场有 4G']);
        $coop->partnerRespond($this->partnerCtx(1), $id, 'need_info', ['question' => '请说明需要对接哪些已有的系统']);
        $got = $this->contents('coop.need_info', 'SUPER_ADMIN');
        $this->assertCount(2, $got);
        $this->assertStringContainsString('对接哪些', $got[1]);
    }

    public function test_identical_content_still_merges_and_caller_ref_wins(): void
    {
        $p = app(NotifyPort::class);
        $to = [['company_id' => 701, 'user_id' => 9]];
        $p->notify('chat.unread', $to, ['conversation_id' => 5, 'from' => '甲']);
        $p->notify('chat.unread', $to, ['from' => '甲', 'conversation_id' => 5]);
        $this->assertSame([2], DB::table('pt_notify_outbox')->where('event', 'chat.unread')->pluck('merged_count')->map(fn ($v) => (int) $v)->all());
        $p->notify('chat.unread', $to, ['conversation_id' => 6, 'from' => '甲']);
        $this->assertSame(2, DB::table('pt_notify_outbox')->where('event', 'chat.unread')->count());
        $p->notify('x.y', $to, ['title' => 'a', 'ref' => 'same']);
        $p->notify('x.y', $to, ['title' => 'b', 'ref' => 'same']);
        $this->assertSame(1, DB::table('pt_notify_outbox')->where('event', 'x.y')->count());
    }

    public function test_flow_notices_for_two_applications(): void
    {
        $core = new CoreAdapter();
        $to = [['company_id' => 900, 'user_id' => 901]];
        foreach (['PF001', 'PF002', 'PF002'] as $no) {
            $core->notify('flow.review_remind', $to, ['instance_no' => $no, 'node' => '平台审核', 'due_at' => '2026-12-08 10:00:00']);
        }
        $this->assertSame([1, 2], DB::table('pt_notify_outbox')->where('event', 'flow.review_remind')->orderBy('id')->pluck('merged_count')->map(fn ($v) => (int) $v)->all());
    }
}
