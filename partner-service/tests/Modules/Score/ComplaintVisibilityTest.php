<?php

namespace Tests\Modules\Score;

use App\Modules\Core\Services\MenuContext;
use App\Modules\Core\Services\NotifyDispatcher;
use App\Modules\Score\Services\ExitObligations;
use App\Modules\Score\Services\PenaltyBills;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 平台受理之前（含受理前撤回、直接不予受理），服务商从任何入口都看不到投诉，也猜不到有这张单；
 * 受理之后只有本服务商有权限的人能看。另外：每一步的通知都要送到企业，一条不丢。
 */
class ComplaintVisibilityTest extends ScoreTestCase
{
    private const ENT = '/api/v1/partner/score/complaints';

    private const ME = '/api/v1/partner/score/me/complaints';

    private const ADM = '/api/v1/partner/admin/score/complaints';

    private const SECRET = '这段经过只有平台能看';

    private const PARTNER = 2701;

    private const CLIENT = 3701;

    private int $mid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mid = $this->activeMembership(self::PARTNER);
        $this->delegationLink($this->mid, self::CLIENT, 'D-V-1');
        foreach ([21 => 'PARTNER_ADMIN', 22 => 'COOP_MANAGER', 23 => 'DELEGATE_STAFF', 24 => 'FINANCE'] as $uid => $role) {
            DB::table('pt_company_staff')->insert(['company_id' => self::PARTNER, 'user_id' => $uid, 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->ossFiles = [701 => [self::CLIENT, 'text/plain', 'evidence-701'], 702 => [self::CLIENT, 'text/plain', 'evidence-702']];
        DB::table('pt_notify_outbox')->delete();
        DB::table('pt_todos')->delete();
    }

    private function file(string $type = 'QUALITY'): string
    {
        return $this->ok($this->postJson(self::ENT, ['target' => 'delegation:D-V-1', 'type' => $type, 'content' => self::SECRET, 'evidence' => ['701']], $this->gw(self::CLIENT)))['complaint_no'];
    }

    private function act(string $no, string $action, array $body = []): array
    {
        return $this->ok($this->postJson(self::ADM.'/'.$no.'/'.$action, $body, $this->admin()));
    }

    private function withdraw(string $no): void
    {
        $this->ok($this->postJson(self::ENT.'/'.$no.'/withdraw', ['reason' => '双方谈好了'], $this->gw(self::CLIENT)));
    }

    /** 服务商超管把所有能碰到投诉的入口走一遍 */
    private function assertHidden(string $no, string $when): void
    {
        $boss = $this->gw(self::PARTNER);
        $list = $this->ok($this->getJson(self::ME, $boss));
        $this->assertSame([[], 0], [$list['items'], $list['total']], $when.'：列表和总数');

        // 详情、申辩：和一个编出来的单号答得一模一样
        foreach ([['getJson', '', []], ['postJson', '/defense', ['content' => '试探']]] as [$verb, $tail, $body]) {
            $ask = fn (string $n) => $verb === 'getJson' ? $this->getJson(self::ME.'/'.$n.$tail, $boss) : $this->postJson(self::ME.'/'.$n.$tail, $body, $boss);
            $real = $ask($no);
            $fake = $ask('CP260101ZZZZZZ');
            $real->assertStatus(404);
            $this->assertSame($fake->json(), $real->json(), $when.'：'.$verb.$tail);
        }
        $this->assertSame(0, DB::table('ps_complaint_logs')->where('complaint_no', $no)->where('actor_type', 'PARTNER')->count());
        // 拿服务商身份走企业端接口
        $this->getJson(self::ENT.'/'.$no, $boss)->assertStatus(404);
        $this->postJson(self::ENT.'/'.$no.'/supplement', ['content' => 'x'], $boss)->assertStatus(404);

        $this->get('/api/v1/partner/files/701', $boss)->assertStatus(403)->assertJsonPath('code', 'FILE_FORBIDDEN');
        $this->get('/api/v1/partner/files/702', $boss)->assertStatus(403)->assertJsonPath('code', 'FILE_FORBIDDEN');

        $this->assertSame(0, DB::table('pt_todos')->where('company_id', self::PARTNER)->count(), $when.'：待办');
        $this->assertSame(0, DB::table('pt_notify_outbox')->where('company_id', self::PARTNER)->count(), $when.'：通知');
        $this->assertSame(0, app(MenuContext::class)->build(self::PARTNER, 10, 'super_admin', false)['todo_count'], $when.'：菜单角标');

        // 其余读接口：单号和内容都不出现
        $paths = ['/api/v1/partner/todos?status=ALL', '/api/v1/partner/notifications', '/api/v1/partner/memberships', '/api/v1/partner/memberships/'.$this->mid,
            '/api/v1/partner/memberships/'.$this->mid.'/events', '/api/v1/partner/me', '/api/v1/partner/score/summary'];
        foreach (['score', 'events', 'trend', 'penalties', 'appeals', 'reviews', 'tags'] as $x) {
            $paths[] = '/api/v1/partner/score/me/'.$x;
        }
        foreach ($paths as $p) {
            $text = json_encode($this->getJson($p, $boss)->assertOk()->json(), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString($no, $text, $when.'：'.$p);
            $this->assertStringNotContainsString(self::SECRET, $text, $when.'：'.$p);
        }
    }

    public function test_hidden_while_waiting(): void
    {
        $this->assertHidden($this->file(), '待受理');
    }

    public function test_hidden_when_withdrawn_before_accept(): void
    {
        $no = $this->file();
        $this->withdraw($no);
        $this->assertHidden($no, '受理前撤回');
        // 撤回后平台也不能再受理
        $this->postJson(self::ADM.'/'.$no.'/accept', [], $this->admin())->assertStatus(409);
        $this->assertHidden($no, '撤回后');
        // 企业和平台照样能看
        $this->assertSame(self::SECRET, $this->ok($this->getJson(self::ENT.'/'.$no, $this->gw(self::CLIENT)))['content']);
        $this->assertSame('WITHDRAWN', $this->ok($this->getJson(self::ADM.'/'.$no, $this->admin()))['status']);
        $this->get('/api/v1/partner/files/701', $this->gw(self::CLIENT))->assertOk();
        $this->get('/api/v1/partner/files/701', $this->admin())->assertOk();
    }

    public function test_hidden_when_not_accepted(): void
    {
        $no = $this->file();
        $this->act($no, 'reject', ['reason' => '材料不足']);
        $this->assertHidden($no, '不予受理');
        $this->get('/api/v1/partner/files/701', $this->gw(self::CLIENT))->assertOk();
    }

    public function test_supplement_before_accept_keeps_files_hidden(): void
    {
        $no = $this->file();
        $this->ok($this->postJson(self::ENT.'/'.$no.'/supplement', ['content' => '再补一份', 'evidence' => ['702']], $this->gw(self::CLIENT)));
        $this->assertHidden($no, '受理前补充');
        $this->act($no, 'accept');
        $this->get('/api/v1/partner/files/702', $this->gw(self::PARTNER))->assertOk();
    }

    public function test_only_accepted_ones_are_listed_and_counted(): void
    {
        $gone = $this->file('QUALITY');
        $this->withdraw($gone);
        $open = $this->file('ATTITUDE');
        $this->file('DELIVERY_OVERDUE');
        $this->act($open, 'accept');
        $after = $this->file('OVERCHARGE');
        $this->act($after, 'accept');
        $this->withdraw($after);
        $list = $this->ok($this->getJson(self::ME.'?per_page=1', $this->gw(self::PARTNER)));
        $this->assertSame(2, $list['total']);
        $this->assertSame([$after, $open], array_column($this->ok($this->getJson(self::ME, $this->gw(self::PARTNER)))['items'], 'complaint_no'));
        // 受理后才撤回的仍然能看（留记录）
        $this->assertSame('WITHDRAWN', $this->ok($this->getJson(self::ME.'/'.$after, $this->gw(self::PARTNER)))['status']);
        $this->get('/api/v1/partner/files/701', $this->gw(self::PARTNER))->assertOk();
    }

    public function test_after_accept_only_right_people_of_that_partner(): void
    {
        $no = $this->file();
        $this->act($no, 'accept');
        $file = '/api/v1/partner/files/701';
        $api = fn (array $h) => [$this->getJson(self::ME, $h)->status(), $this->getJson(self::ME.'/'.$no, $h)->status(), $this->get($file, $h)->status()];
        foreach ([10 => 'super_admin', 21 => 'member', 22 => 'member'] as $uid => $role) {
            $this->assertSame([200, 200, 200], $api($this->gw(self::PARTNER, $uid, $role)), '有权限 '.$uid);
        }
        // 交付、财务、不在团队里的普通员工：一样都看不到
        foreach ([23, 24, 25] as $uid) {
            $this->assertSame([403, 403, 403], $api($this->gw(self::PARTNER, $uid, 'member')), '没权限 '.$uid);
            $this->postJson(self::ME.'/'.$no.'/defense', ['content' => 'x'], $this->gw(self::PARTNER, $uid, 'member'))->assertStatus(403);
        }
        // 待办：有权限的看得到、数得到；交付和财务看不到
        foreach ([21 => 1, 22 => 1, 23 => 0, 24 => 0] as $uid => $n) {
            $h = $this->gw(self::PARTNER, $uid, 'member');
            $this->assertCount($n, $this->ok($this->getJson('/api/v1/partner/todos', $h))['items'], '待办 '.$uid);
            $this->assertSame($n, app(MenuContext::class)->build(self::PARTNER, $uid, 'member', false)['todo_count'], '角标 '.$uid);
        }
        $todo = (int) DB::table('pt_todos')->where('company_id', self::PARTNER)->value('id');
        $this->postJson('/api/v1/partner/todos/'.$todo.'/done', [], $this->gw(self::PARTNER, 24, 'member'))->assertStatus(404);
        $this->assertSame('OPEN', DB::table('pt_todos')->where('id', $todo)->value('status'));

        // 别的服务商、别的企业
        $this->activeMembership(2702);
        $this->assertSame([200, 404, 403], $api($this->gw(2702)));
        $this->assertSame(0, $this->ok($this->getJson(self::ME, $this->gw(2702)))['total']);
        $this->postJson(self::ME.'/'.$no.'/defense', ['content' => 'x'], $this->gw(2702))->assertStatus(404);
        $this->get($file, $this->gw(3702))->assertStatus(403);
        $this->getJson(self::ENT.'/'.$no, $this->gw(3702))->assertStatus(404);
        $this->assertSame(0, $this->ok($this->getJson(self::ENT, $this->gw(3702)))['total']);
        $this->getJson(self::ADM.'/'.$no, $this->gw(self::PARTNER))->assertStatus(403);
    }

    /** 服务商在退出：没受理的投诉仍然拦着退出，但服务商看不到是哪张单 */
    public function test_exit_obligation_hides_pending_complaint(): void
    {
        $no = $this->file();
        $this->lifecycle()->startExit($this->mid, '不做了', 'VOLUNTARY');
        $row = fn () => DB::table('pt_exit_obligations')->where('membership_id', $this->mid)->where('ref', 'complaint:'.$no)->value('status');
        $this->assertSame('OPEN', $row());
        $this->assertSame('EXITING', DB::table('pt_memberships')->where('id', $this->mid)->value('status'));
        $show = fn () => json_encode($this->ok($this->getJson('/api/v1/partner/memberships/'.$this->mid, $this->gw(self::PARTNER))), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString($no, $show());
        $this->assertStringContainsString($no, json_encode($this->ok($this->getJson('/api/v1/partner/admin/subjects/'.$this->subjectId($this->mid), $this->admin()))), '平台仍看得到');

        $this->act($no, 'accept');
        $this->assertStringContainsString($no, $show(), '受理后照常显示');
    }

    public function test_exit_obligation_hides_complaint_withdrawn_before_accept(): void
    {
        $no = $this->file();
        $this->lifecycle()->startExit($this->mid, '不做了', 'VOLUNTARY');
        $this->withdraw($no);
        app(ExitObligations::class)->sweep();
        $this->assertSame('RESOLVED', DB::table('pt_exit_obligations')->where('ref', 'complaint:'.$no)->value('status'));
        $this->assertStringNotContainsString($no, (string) $this->getJson('/api/v1/partner/memberships/'.$this->mid, $this->gw(self::PARTNER))->assertOk()->getContent());
    }

    /** 违约账单会把投诉单号带给服务商，所以没受理的投诉不能挂账单 */
    public function test_bill_cannot_carry_unaccepted_complaint(): void
    {
        $no = $this->file();
        $in = ['subject_id' => $this->subjectId($this->mid), 'amount_cents' => 10000, 'violation_type' => 'OTHER', 'description' => '违约', 'complaint_no' => $no];
        try {
            app(PenaltyBills::class)->create($in, 900);
            $this->fail('没受理的投诉不该能挂账单');
        } catch (PartnerException $e) {
            $this->assertStringContainsString('VALIDATION', $e->errorCode);
        }
        $this->act($no, 'accept');
        $this->assertSame($no, app(PenaltyBills::class)->create($in, 900)->complaint_no);
    }

    // ---------------------------------------------------------------- 通知

    /** 真跑一遍发送，返回企业超管收到的标题（按先后） @return list<string> */
    private function received(int $company, int $user = 10): array
    {
        return DB::table('pt_notify_outbox')->where('company_id', $company)->where('user_id', $user)->where('channel', 'inbox')->orderBy('id')->pluck('title')->all();
    }

    public function test_company_gets_every_step_even_before_dispatch(): void
    {
        $no = $this->file();
        $this->act($no, 'accept');
        $this->act($no, 'mediate', ['note' => '建议各让一步']);
        $this->act($no, 'request-defense');
        $this->act($no, 'mediate', ['note' => '第二次调解：退一半费用']);
        $this->act($no, 'rule', ['ruling' => 'UPHELD', 'note' => '合同写明了']);
        $this->assertSame(['投诉已受理', '平台发起调解', '平台发起调解', '投诉裁定：成立'], $this->received(self::CLIENT));
        $rows = DB::table('pt_notify_outbox')->where('company_id', self::CLIENT)->where('user_id', 10)->orderBy('id')->get();
        $this->assertSame(['建议各让一步', '第二次调解：退一半费用', '合同写明了'], $rows->slice(1)->pluck('content')->values()->all());
        foreach ($rows as $r) {
            $this->assertSame('/service-provider/feedback?tab=complaints&no='.$no, $r->link);
        }

        // 发起人同时是超管：按角色展开后每一步仍只有一条
        $this->mock(\App\Modules\Core\Services\CompanyDirectory::class, fn ($m) => $m->shouldReceive('superAdmins')->andReturnUsing(fn (int $c) => $c === self::CLIENT ? [10, 11] : [10]));
        app(NotifyDispatcher::class)->run();
        app(NotifyDispatcher::class)->run();
        foreach ([10, 11] as $u) {
            $this->assertSame(['投诉已受理', '平台发起调解', '平台发起调解', '投诉裁定：成立'], $this->received(self::CLIENT, $u), '用户 '.$u);
        }
    }

    public function test_company_is_told_when_accepted(): void
    {
        $no = $this->file();
        $this->assertSame([], $this->received(self::CLIENT));
        $c = $this->act($no, 'accept');
        $n = DB::table('pt_notify_outbox')->where('company_id', self::CLIENT)->where('user_id', 10)->first();
        $this->assertSame('投诉已受理', $n?->title);
        $this->assertStringContainsString($no, $n->content);
        $this->assertStringContainsString(substr($c['sla_due_at'], 0, 10), $n->content);
        // 重复点受理不会再发
        $this->postJson(self::ADM.'/'.$no.'/accept', [], $this->admin())->assertStatus(409);
        $this->assertSame(1, (int) DB::table('pt_notify_outbox')->where('company_id', self::CLIENT)->where('user_id', 10)->sum('merged_count'));
    }

    public function test_partner_notice_names_and_opens_the_complaint(): void
    {
        $no = $this->file();
        $this->assertSame(0, DB::table('pt_notify_outbox')->where('company_id', self::PARTNER)->count());
        $this->act($no, 'accept');
        $rows = DB::table('pt_notify_outbox')->where('company_id', self::PARTNER)->where('event', 'score.complaint_accepted')->get();
        $this->assertEqualsCanonicalizing(['SUPER_ADMIN', 'PARTNER_ADMIN', 'SUPER_ADMIN', 'PARTNER_ADMIN'], $rows->pluck('role')->all());
        foreach ($rows as $r) {
            $this->assertSame('/partner-center/score?tab=complaints&no='.$no, $r->link);
            $this->assertStringContainsString($no, $r->content);
            $this->assertStringNotContainsString(self::SECRET, $r->content.$r->vars);
        }
    }
}
