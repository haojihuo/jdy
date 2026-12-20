<?php

namespace Tests\Modules\Delegation;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\PartnerEntitlements;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Services\DesignLocks;
use App\Modules\Delegation\Support\GatewayNotifier;
use Illuminate\Support\Facades\DB;

/**
 * 委托第二批 W4（契约 16）：
 *  - F §5 第 24 条：卡在 PUBLISHING 的单子——平台双人终止（发布结束或超时后才放行）、伙伴退出 / 合作结束时「发布结束后自动终止」；
 *  - F §5 第 25 条：报表按进入状态的时间统计、接受率按已响应算；
 *  - F §5 第 23 条（sqlite 能测的部分）：接受时改状态输给并发取消，占的权益要还回去；
 *  - 跨包：状态 / 授权变化推给网关（W2 的 GatewayNotifier）；监管页汇总与筛选。
 */
class Batch2W4Test extends DelegationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // SW_STD 默认同时委托 1 张：这里要同时有几张单
        $planId = DB::table('pt_plans')->where('code', 'SW_STD')->value('id');
        DB::table('pt_plan_entitlements')->where('plan_id', $planId)->whereIn('key', ['p_concurrent_delegations', 'p_delegation_staff'])->update(['value' => 10]);
    }

    private function modifyScope(): array
    {
        return ['systems' => [['system_id' => 21, 'system_name' => '采购', 'mode' => 'modify']], 'objects' => ['publish_config' => true]];
    }

    /** 搭建类委托一路走到 PUBLISHING（沙箱报 PUBLISHING，任务在跑） */
    private function publishing(): int
    {
        $id = $this->accepted(['types' => ['modify'], 'scope' => $this->modifyScope()], [['user_id' => 61, 'role' => 'lead']]);
        app(DesignLocks::class)->lock($id, 500, [21]);
        $this->sandbox->state = 'READY';
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->postJson('/api/v1/internal/partner/delegation-sessions', ['event' => 'issued', 'delegation_id' => $id, 'user_id' => 61, 'token_id' => 3, 'target_kind' => 'sandbox'], $this->internal());
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", ['note' => 'v1'], $this->gw(600, 61))->assertOk();
        $sid = (int) DB::table('dlg_submissions')->where('delegation_id', $id)->value('id');
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/approve", [], $this->gw(500, 52, 'member'))->assertOk();
        $this->postJson("/api/v1/partner/delegations/customer/$id/publish", ['options' => ['gray_release' => true]], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'PUBLISHING');
        $this->sandbox->state = 'PUBLISHING';
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->assertSame('PUBLISHING', $this->st($id));

        return $id;
    }

    private function agePublish(int $id, int $minutes): void
    {
        DB::table('dlg_publishes')->where('delegation_id', $id)->update(['created_at' => now()->subMinutes($minutes)]);
    }

    private function flags(int $id): array
    {
        return json_decode((string) DB::table('dlg_delegations')->where('id', $id)->value('flags'), true) ?: [];
    }

    // ------------------------------------------------------------------ 第 24 条

    public function test_force_terminate_stuck_publishing_needs_timeout_and_two_admins(): void
    {
        $id = $this->publishing();
        $url = "/api/v1/partner/admin/delegations/$id/force-terminate";

        // 权限：企业超管、伙伴都不行
        $this->postJson($url, ['reason' => '发布卡住了'], $this->gw(500, 50))->assertStatus(403);
        $this->postJson($url, ['reason' => '发布卡住了'], $this->gw(600, 60))->assertStatus(403);
        // 普通（单人）终止对 PUBLISHING 不开放
        $this->postJson("/api/v1/partner/admin/delegations/$id/terminate", ['reason' => '违规'], $this->admin())->assertStatus(409);
        // 任务还在跑、也没超时 → 409
        $chk = $this->getJson($url, $this->admin())->assertOk()->json('data');
        $this->assertFalse($chk['allowed']);
        $this->assertSame('PUBLISHING', $chk['task_state']);
        $this->postJson($url, ['reason' => '发布卡住了'], $this->admin())->assertStatus(409)->assertJsonPath('code', 'PUBLISH_STILL_RUNNING');
        $this->assertContains('admin-force-terminate', $this->getJson("/api/v1/partner/admin/delegations/$id", $this->admin())->json('data.allowed_actions'));

        // 超时后可以发起；原因必填
        $this->agePublish($id, 180);
        $this->postJson($url, ['reason' => ''], $this->admin())->assertStatus(422);
        $review = $this->postJson($url, ['reason' => '发布任务三小时没动静'], $this->admin(900))->assertOk()->json('data.review');
        $this->assertSame('PENDING', $review['status']);
        $this->assertSame('DELEGATION_FORCE_TERMINATE', $review['action']);
        // 同一张单不能重复发起
        $this->postJson($url, ['reason' => '再来一次'], $this->admin(902))->assertStatus(409);
        // 详情里能看到待复核的单子和发布信息
        $show = $this->getJson("/api/v1/partner/admin/delegations/$id", $this->admin())->assertOk()->json('data');
        $this->assertSame($review['id'], $show['pending_review']['id']);
        $this->assertTrue($show['publishing']['timed_out']);
        $this->assertTrue($show['force_terminate_check']['allowed']);
        $this->assertSame('PUBLISHING', $show['publishes'][0]['status']);
        $this->assertSame(1, $this->getJson('/api/v1/partner/admin/delegations/summary', $this->admin())->assertOk()->json('data.attention.pending_review'));

        // 双人：发起人自己复核 → DUAL_REVIEW_REQUIRED，单子不变
        $this->postJson('/api/v1/partner/admin/reviews/'.$review['id'].'/approve', [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame('PUBLISHING', $this->st($id));
        // 另一位平台管理员复核 → 放弃这次发布并终止、解锁、收回
        $res = $this->postJson('/api/v1/partner/admin/reviews/'.$review['id'].'/approve', ['note' => '核实过'], $this->admin(901))->assertOk()->json('data');
        $this->assertSame('EXECUTED', $res['status']);
        $this->assertTrue($res['result']['terminated']);
        $this->assertSame('abandoned', $res['result']['path']);
        $this->assertSame('TERMINATED', $this->st($id));
        $this->assertSame('PLATFORM', DB::table('dlg_delegations')->where('id', $id)->value('terminated_by'));
        $this->assertSame('ABANDONED', DB::table('dlg_publishes')->where('delegation_id', $id)->value('status'));
        $this->assertContains(DelegationService::FLAG_PUBLISH_ABANDONED, $this->flags($id));
        $this->assertFalse(app(DesignLocks::class)->isLocked(500, 21));
        $this->assertFalse($this->ctx($id, 61, 9001)['valid']);
        $this->assertSame(1, DB::table('dlg_events')->where('delegation_id', $id)->where('event', 'force_terminate_requested')->count());
        // 权益已还
        $this->assertNotNull(DB::table('pt_entitlement_slots')->where('slot_key', 'dlg:'.$id)->value('released_at'));
    }

    public function test_force_terminate_allowed_when_task_already_ended(): void
    {
        $id = $this->publishing();
        // 沙箱任务已经不在跑（例如被清理成 DESTROYED），F 的同步不认这个状态，单子会一直卡着：不用等超时
        $this->sandbox->state = 'DESTROYED';
        $this->artisan('delegation:tick');
        $this->assertSame('PUBLISHING', $this->st($id));
        $chk = $this->getJson("/api/v1/partner/admin/delegations/$id/force-terminate", $this->admin())->assertOk()->json('data');
        $this->assertTrue($chk['task_ended']);
        $this->assertTrue($chk['allowed']);
        $rid = $this->postJson("/api/v1/partner/admin/delegations/$id/force-terminate", ['reason' => '沙箱已被清理'], $this->admin(900))->assertOk()->json('data.review.id');
        $this->postJson("/api/v1/partner/admin/reviews/$rid/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.result.terminated', true);
        $this->assertSame('TERMINATED', $this->st($id));
    }

    public function test_force_terminate_does_not_kill_publish_that_finished_meanwhile(): void
    {
        $id = $this->publishing();
        $this->agePublish($id, 300);
        $rid = $this->postJson("/api/v1/partner/admin/delegations/$id/force-terminate", ['reason' => '发布卡住了'], $this->admin(900))->assertOk()->json('data.review.id');
        // 复核前发布其实成功了：执行器先同步，落到 PUBLISHED，不替企业终止
        $this->sandbox->state = 'PUBLISHED';
        $res = $this->postJson("/api/v1/partner/admin/reviews/$rid/approve", [], $this->admin(901))->assertOk()->json('data');
        $this->assertSame('EXECUTED', $res['status']);
        $this->assertFalse($res['result']['terminated']);
        $this->assertSame('PUBLISHED', $this->st($id));
        // 发布失败的情况：同步成 PUBLISH_FAILED 后终止
        $id2 = $this->publishingAgain();
        $this->agePublish($id2, 300);
        $rid2 = $this->postJson("/api/v1/partner/admin/delegations/$id2/force-terminate", ['reason' => '发布卡住了'], $this->admin(900))->assertOk()->json('data.review.id');
        $this->sandbox->state = 'FAILED';
        $this->postJson("/api/v1/partner/admin/reviews/$rid2/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.result.path', 'publish_failed');
        $this->assertSame('TERMINATED', $this->st($id2));
    }

    /** 第二张单（系统不同，避免设计锁冲突） */
    private function publishingAgain(): int
    {
        $scope = ['systems' => [['system_id' => 22, 'system_name' => '库存', 'mode' => 'modify']], 'objects' => ['publish_config' => true]];
        $id = $this->accepted(['types' => ['modify'], 'scope' => $scope], [['user_id' => 62, 'role' => 'lead']]);
        $this->sandbox->state = 'READY';
        $this->artisan('delegation:tick');
        $this->postJson('/api/v1/internal/partner/delegation-sessions', ['event' => 'issued', 'delegation_id' => $id, 'user_id' => 62, 'token_id' => 4, 'target_kind' => 'sandbox'], $this->internal());
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", ['note' => 'v1'], $this->gw(600, 62, 'member'))->assertOk();
        $sid = (int) DB::table('dlg_submissions')->where('delegation_id', $id)->value('id');
        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/approve", [], $this->gw(500, 52, 'member'))->assertOk();
        $this->postJson("/api/v1/partner/delegations/customer/$id/publish", [], $this->gw(500, 50))->assertOk();
        $this->sandbox->state = 'PUBLISHING';

        return $id;
    }

    public function test_partner_exit_while_publishing_terminates_after_publish_ends(): void
    {
        $id = $this->publishing();
        PartnerEvents::emit('membership.exited', ['membership_id' => $this->partnerMid, 'subject_id' => $this->partnerSid], 'membership.exited:w4');
        // 发布中不终止，只登记
        $this->assertSame('PUBLISHING', $this->st($id));
        $this->assertContains(DelegationService::FLAG_TERMINATE_AFTER_PUBLISH, $this->flags($id));
        $this->getJson("/api/v1/partner/admin/delegations/$id", $this->admin())->assertOk()->assertJsonPath('data.terminate_deferred', true);
        $this->assertSame(1, $this->getJson('/api/v1/partner/admin/delegations?attention=terminate_deferred', $this->admin())->assertOk()->json('data.total'));
        // 发布一结束（成功）→ 自动终止，标记去掉，理由沿用
        $this->sandbox->state = 'PUBLISHED';
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->assertSame('TERMINATED', $this->st($id));
        $this->assertSame('SYSTEM', DB::table('dlg_delegations')->where('id', $id)->value('terminated_by'));
        $this->assertSame('服务商已退出', DB::table('dlg_delegations')->where('id', $id)->value('terminated_reason'));
        $this->assertNotContains(DelegationService::FLAG_TERMINATE_AFTER_PUBLISH, $this->flags($id));
    }

    public function test_coop_end_while_publishing_terminates_after_publish_fails(): void
    {
        $id = $this->publishing();
        PartnerEvents::emit('coop.ended', ['subject_id' => $this->partnerSid, 'partner_id' => $this->partnerSid, 'client_company_id' => 500], 'coop.ended:w4');
        $this->assertSame('PUBLISHING', $this->st($id));
        $this->sandbox->state = 'FAILED';
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->assertSame('TERMINATED', $this->st($id));
    }

    // ------------------------------------------------------------------ 第 25 条

    public function test_report_counts_by_status_time_and_accept_rate_by_responded(): void
    {
        $a = $this->accepted();                    // 发出 + 接受
        $b = $this->sent();                        // 发出 + 拒绝
        $this->postJson("/api/v1/partner/delegations/workbench/$b/decline", ['reason' => '没空'], $this->gw(600, 60))->assertOk();
        $c = $this->sent();                        // 发出 + 超时
        DB::table('dlg_delegations')->where('id', $c)->update(['accept_by' => now()->subMinute()]);
        $this->artisan('delegation:tick');
        $this->assertSame('EXPIRED', $this->st($c));
        // 三张单都是上个月建的：旧口径（按创建时间）本月一张都不算，新口径按状态时间都算本月
        DB::table('dlg_delegations')->whereIn('id', [$a, $b, $c])->update(['created_at' => now()->subDays(40)]);
        $today = now()->format('Y-m-d');
        $data = $this->getJson("/api/v1/partner/admin/reports/delegation?from=$today&to=$today", $this->admin())->assertOk()->json('data');
        $kpi = collect($data['kpis'])->keyBy('key');
        $this->assertSame(3, $kpi['sent']['value']);
        $this->assertSame(2, $kpi['responded']['value']);
        $this->assertEquals(50.0, $kpi['accept_rate']['value']);   // 1 ÷（1 接受 + 1 拒绝），超时不进分母
        $this->assertSame(1, $kpi['expired']['value']);
        $rows = collect($data['rows'])->keyBy('key');
        $this->assertSame(1, $rows['DECLINED']['values']['count']);
        $this->assertSame(1, $rows['EXPIRED']['values']['count']);
        // 区间外（明天起）什么都没有
        $tomorrow = now()->addDay()->format('Y-m-d');
        $kpi2 = collect($this->getJson("/api/v1/partner/admin/reports/delegation?from=$tomorrow&to=$tomorrow", $this->admin())->json('data.kpis'))->keyBy('key');
        $this->assertSame(0, $kpi2['sent']['value']);
        $this->assertNull($kpi2['accept_rate']['value']);
    }

    // ------------------------------------------------------------------ 第 23 条（单进程能复现的部分）

    public function test_accept_losing_race_to_cancel_returns_entitlements(): void
    {
        $id = $this->sent();
        // 模拟：伙伴占好权益之后、改状态之前，企业把单子取消了
        $this->app->instance(PartnerEntitlements::class, new class($id) extends PartnerEntitlements
        {
            public function __construct(private int $dlg)
            {
                parent::__construct(...array_map(fn ($p) => app($p->getType()->getName()), (new \ReflectionMethod(PartnerEntitlements::class, '__construct'))->getParameters()));
            }

            public function acquire(int $subjectId, string $key, string $idempotencyKey, int $qty = 1): array
            {
                $r = parent::acquire($subjectId, $key, $idempotencyKey, $qty);
                if ($key === 'p_delegation_staff') {
                    DB::table('dlg_delegations')->where('id', $this->dlg)->update(['status' => 'CANCELLED']);
                }

                return $r;
            }
        });
        $this->postJson("/api/v1/partner/delegations/workbench/$id/accept", ['staff' => [['user_id' => 61, 'role' => 'lead']], 'ai_payer_confirmed' => true], $this->gw(600, 60))->assertStatus(409);
        $this->assertNotNull(DB::table('pt_entitlement_slots')->where('slot_key', 'dlg:'.$id)->value('released_at'), '同时委托数要还');
        $this->assertNotNull(DB::table('pt_entitlement_slots')->where('slot_key', 'dlg-staff:61')->value('released_at'), '席位要还');
        $this->assertSame(0, (int) DB::table('pt_entitlement_counters')->where('subject_id', $this->partnerSid)->where('key', 'p_concurrent_delegations')->value('used'));
    }

    public function test_accept_losing_to_another_accept_keeps_winner_slot(): void
    {
        $id = $this->accepted();
        // 第二次接受（并发里慢的那个）：同一个幂等键，输了不能把赢家的槽还掉
        $this->postJson("/api/v1/partner/delegations/workbench/$id/accept", ['staff' => [['user_id' => 61, 'role' => 'lead']], 'ai_payer_confirmed' => true], $this->gw(600, 60))->assertStatus(409);
        $this->assertNull(DB::table('pt_entitlement_slots')->where('slot_key', 'dlg:'.$id)->value('released_at'));
        $this->assertNull(DB::table('pt_entitlement_slots')->where('slot_key', 'dlg-staff:61')->value('released_at'));
    }

    // ------------------------------------------------------------------ 跨包：通知网关

    /** 换成记录型的 GatewayNotifier（不发 HTTP） */
    private function fakeNotifier(bool $fail = false): GatewayNotifier
    {
        $fake = new class($fail) extends GatewayNotifier
        {
            /** @var list<array<string, mixed>> */
            public array $got = [];

            public function __construct(private bool $fail) {}

            protected function send(array $items): bool
            {
                if ($this->fail) {
                    throw new \RuntimeException('gateway down');
                }
                foreach ($items as $i) {
                    $this->got[] = $i;
                }

                return true;
            }
        };
        $this->app->instance(GatewayNotifier::class, $fake);

        return $fake;
    }

    /** @return list<array<string, mixed>> */
    private function events(GatewayNotifier $n, string $event, ?int $id = null): array
    {
        return array_values(array_filter($n->got, fn ($i) => $i['event'] === $event && ($id === null || (int) $i['delegation_id'] === $id)));
    }

    public function test_status_access_scope_and_locks_are_pushed_to_gateway(): void
    {
        $n = $this->fakeNotifier();
        $id = $this->sent();
        $this->assertSame([], $n->got, '待接受时还没有授权和锁，不推');
        $this->postJson("/api/v1/partner/delegations/workbench/$id/accept", ['staff' => [['user_id' => 61, 'role' => 'lead']], 'ai_payer_confirmed' => true], $this->gw(600, 60))->assertOk();
        $active = $this->events($n, 'active', $id);
        $this->assertNotEmpty($active);
        $this->assertSame(500, $active[0]['company_id'], '一律传客户企业');
        $this->assertSame(strtotime((string) DB::table('dlg_delegations')->where('id', $id)->value('access_expires_at')), $active[0]['until']);
        $inactive = $this->events($n, 'inactive', $id);
        $this->assertContains(61, end($inactive)['user_ids'], '换人 / 状态变化时作废人员鉴权缓存');

        // 付款方变了 → scope_changed
        $this->putJson("/api/v1/partner/delegations/customer/$id/ai-payer", ['ai_payer' => 'CUSTOMER', 'ai_cap_points' => 100], $this->gw(500, 50))->assertOk();
        $this->assertCount(1, $this->events($n, 'scope_changed', $id));

        // 设计锁加 / 解 → locks_changed
        app(DesignLocks::class)->lock($id, 500, [31]);
        $this->assertCount(1, $this->events($n, 'locks_changed', $id));

        // 定时续期
        $before = count($this->events($n, 'active', $id));
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->assertGreaterThan($before, count($this->events($n, 'active', $id)));

        // 终止：最后一条是 inactive（标记删掉），解锁也推了
        $this->postJson("/api/v1/partner/delegations/customer/$id/terminate", ['reason' => '不做了'], $this->gw(500, 50))->assertOk();
        $last = end($n->got);
        $this->assertSame('inactive', $last['event']);
        $this->assertCount(2, $this->events($n, 'locks_changed', $id));
        // 终态不再续期
        $count = count($this->events($n, 'active', $id));
        $this->artisan('delegation:tick');
        $this->assertCount($count, $this->events($n, 'active', $id));
    }

    public function test_gateway_notifier_failure_never_breaks_business(): void
    {
        $this->fakeNotifier(true);
        $id = $this->accepted();
        $this->assertSame('READY', $this->st($id));
        $this->postJson("/api/v1/partner/delegations/customer/$id/terminate", ['reason' => '不做了'], $this->gw(500, 50))->assertOk();
        $this->assertSame('TERMINATED', $this->st($id));
    }

    // ------------------------------------------------------------------ 监管页

    public function test_admin_summary_and_attention_filters(): void
    {
        $id = $this->publishing();
        $this->agePublish($id, 500);
        $sum = $this->getJson('/api/v1/partner/admin/delegations/summary', $this->admin())->assertOk()->json('data');
        $this->assertSame(1, $sum['by_status']['PUBLISHING']);
        $this->assertSame(1, $sum['attention']['publishing_stuck']);
        $list = $this->getJson('/api/v1/partner/admin/delegations?attention=publishing_stuck', $this->admin())->assertOk()->json('data');
        $this->assertSame($id, $list['items'][0]['id']);
        $this->assertTrue($list['items'][0]['publishing']['timed_out']);
        $this->getJson('/api/v1/partner/admin/delegations?attention=bogus', $this->admin())->assertStatus(422);
        $this->getJson('/api/v1/partner/admin/delegations/summary', $this->gw(500, 50))->assertStatus(403);
        // 授权同步失败
        DB::table('dlg_delegations')->where('id', $id)->update(['access_sync_error' => 'UPSTREAM: x', 'access_version' => 99]);
        $this->assertSame(1, $this->getJson('/api/v1/partner/admin/delegations?attention=sync_error', $this->admin())->json('data.total'));
    }
}
