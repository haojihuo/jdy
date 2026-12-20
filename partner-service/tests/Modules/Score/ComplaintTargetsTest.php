<?php

namespace Tests\Modules\Score;

use App\Modules\Score\Services\ServiceLinks;
use Illuminate\Support\Facades\DB;

/**
 * 企业自己发起投诉（M2）：可投诉对象列表、越权、重复提交、附件限制。
 */
class ComplaintTargetsTest extends ScoreTestCase
{
    private const API = '/api/v1/partner/score/complaint';

    private function coop(int $mid, int $company, int $contact, ?string $accepted, ?string $ended = null, string $status = 'accepted'): int
    {
        return (int) DB::table('pd_cooperations')->insertGetId([
            'company_id' => $company, 'subject_id' => $this->subjectId($mid), 'membership_id' => $mid, 'role_code' => 'SW_SP', 'origin' => 'company', 'initiator_side' => 'company',
            'status' => $status, 'accepted_at' => $accepted, 'ended_at' => $ended, 'company_user_id' => $contact, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function targets(int $company, int $user = 10, string $role = 'super_admin'): array
    {
        return $this->ok($this->getJson(self::API.'-targets', $this->gw($company, $user, $role)));
    }

    public function test_lists_only_own_real_and_recent_relations(): void
    {
        $mid = $this->activeMembership(2601);
        $active = $this->coop($mid, 3601, 55, now()->subDays(20));
        $recent = $this->coop($mid, 3601, 55, now()->subDays(80), now()->subDays(60), 'ended');
        $this->coop($mid, 3601, 55, now()->subDays(300), now()->subDays(120), 'ended');   // 结束超过 90 天
        $this->coop($mid, 3601, 55, null, null, 'requested');                              // 没合作成
        $this->coop($mid, 3602, 55, now()->subDays(5));                                    // 别家企业的
        $this->delegationLink($mid, 3601, 'D-M2-1');
        $this->delegationLink($mid, 3602, 'D-M2-2');

        $t = $this->targets(3601);
        $this->assertEqualsCanonicalizing(['coop:'.$active, 'coop:'.$recent, 'delegation:D-M2-1'], array_column($t['items'], 'target'));
        $this->assertNull($t['empty_reason']);
        $row = collect($t['items'])->firstWhere('target', 'coop:'.$active);
        $this->assertSame(['coop', 'ACTIVE', '测试企业2601', []], [$row['kind'], $row['status'], $row['partner_name'], $row['open_complaints']]);

        // 列表里的每一项都真的能投诉（列表和提交用同一套判断）
        $c = $this->ok($this->postJson(self::API.'s', ['target' => 'coop:'.$recent, 'type' => 'QUALITY', 'content' => '做出来的和约定的不一样'], $this->gw(3601)));
        $this->assertSame('SUBMITTED', $c['status']);
        // 已有处理中的投诉会标出来，前端好提示「去看进度」
        $open = collect($this->targets(3601)['items'])->firstWhere('target', 'coop:'.$active)['open_complaints'];
        $this->assertSame([['complaint_no' => $c['complaint_no'], 'type' => 'QUALITY']], $open);
        // 别家企业看不到这条投诉，也看不到对象里的投诉标记
        $other = $this->targets(3602);
        $this->assertCount(2, $other['items']);
        $this->assertSame([[], []], array_column($other['items'], 'open_complaints'));
        $this->assertStringNotContainsString($c['complaint_no'], $this->getJson(self::API.'s', $this->gw(3602))->getContent());
    }

    public function test_member_sees_only_relations_he_is_contact_of_and_gets_reason_when_empty(): void
    {
        $mid = $this->activeMembership(2602);
        $mine = $this->coop($mid, 3611, 55, now()->subDays(20));
        $this->coop($mid, 3611, 66, now()->subDays(60), now()->subDays(30), 'ended');
        $this->assertSame(['coop:'.$mine], array_column($this->targets(3611, 55, 'member')['items'], 'target'));
        $none = $this->targets(3611, 77, 'member');
        $this->assertSame([[], 'NOT_CONTACT'], [$none['items'], $none['empty_reason']]);
        $this->assertSame('NO_RELATION', $this->targets(3619)['empty_reason']);

        $this->coop($mid, 3612, 55, now()->subDays(300), now()->subDays(91), 'ended');
        $this->assertSame('EXPIRED', $this->targets(3612)['empty_reason']);
    }

    /** 拿别家的合作编号、没成立的合作、过期的合作直接调接口都不行，且看不出那条合作存不存在 */
    public function test_cannot_complain_outside_own_relations(): void
    {
        $mid = $this->activeMembership(2603);
        $others = $this->coop($mid, 3622, 55, now()->subDays(5));
        $pending = $this->coop($mid, 3621, 55, null, null, 'requested');
        $expired = $this->coop($mid, 3621, 55, now()->subDays(300), now()->subDays(91), 'ended');
        $msgs = [];
        foreach (['coop:'.$others, 'coop:'.$pending, 'coop:'.$expired, 'coop:999999', 'delegation:999'] as $t) {
            $r = $this->postJson(self::API.'s', ['target' => $t, 'type' => 'OTHER', 'content' => '越权投诉测试'], $this->gw(3621));
            $r->assertStatus(403)->assertJsonPath('code', 'RELATION_REQUIRED');
            $msgs[] = $r->json('message');
        }
        $this->assertCount(1, array_unique($msgs));
        $this->assertSame(0, DB::table('ps_complaints')->count());
    }

    public function test_second_submit_returns_the_open_complaint(): void
    {
        $mid = $this->activeMembership(2604);
        $coop = $this->coop($mid, 3631, 55, now()->subDays(5));
        $body = ['target' => 'coop:'.$coop, 'type' => 'SLOW_RESPONSE', 'content' => '一周没有回消息了', 'evidence' => ['801', '802']];
        $no = $this->ok($this->postJson(self::API.'s', $body, $this->gw(3631)))['complaint_no'];
        $this->postJson(self::API.'s', $body, $this->gw(3631))->assertStatus(409)->assertJsonPath('code', 'DUPLICATE')->assertJsonPath('data.complaint_no', $no);
        $this->assertSame(1, DB::table('ps_complaints')->count());
        // 撤回后可以重新投诉
        $this->ok($this->postJson(self::API.'s/'.$no.'/withdraw', [], $this->gw(3631)));
        $this->ok($this->postJson(self::API.'s', $body, $this->gw(3631)));
    }

    public function test_evidence_is_limited_and_db_errors_are_not_reported_as_duplicate(): void
    {
        $mid = $this->activeMembership(2605);
        $coop = $this->coop($mid, 3641, 55, now()->subDays(5));
        $body = ['target' => 'coop:'.$coop, 'type' => 'QUALITY', 'content' => '质量和约定不一致'];
        foreach ([array_map('strval', range(1, 11)), [str_repeat('a', 501)], [['x']]] as $bad) {
            $this->postJson(self::API.'s', $body + ['evidence' => $bad], $this->gw(3641))->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        }
        $no = $this->ok($this->postJson(self::API.'s', $body + ['evidence' => ['801', '801', ' ', '802']], $this->gw(3641)))['complaint_no'];
        $this->assertSame(['801', '802'], $this->ok($this->getJson(self::API.'s/'.$no, $this->gw(3641)))['evidence']);
        // 补充的附件也算在总数里
        $this->postJson(self::API.'s/'.$no.'/supplement', ['content' => '再补', 'evidence' => array_map('strval', range(1, 9))], $this->gw(3641))->assertStatus(422);
        // 附件只共享给被投诉的服务商，而且要等平台受理；别人一直不行
        $this->ossFiles = [801 => [3641, 'text/plain', 'x']];
        $this->get('/api/v1/partner/files/801', $this->gw(2605))->assertStatus(403);
        $this->ok($this->postJson('/api/v1/partner/admin/score/complaints/'.$no.'/accept', [], $this->admin()));
        $this->get('/api/v1/partner/files/801', $this->gw(2605))->assertOk();
        $this->get('/api/v1/partner/files/801', $this->gw(3999))->assertStatus(403);
        $this->assertNotNull(ServiceLinks::find('coop', (string) $coop));
    }
}
