<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Y3 只读代查看（custops 侧）：企业授权（≤ 4 小时、只读、可撤销）、平台申请（2FA + 另一员工复核）、
 * 一次性进入码 → 只读 token、网关逐请求校验、撤销 / 到期 / 轮换 / 顶替即失效、越权与审计。
 */
class SupportViewTest extends TestCase
{
    private const P = '/api/v1/platform/support-view';

    private const T = '/api/v1/tenant/support-grants';

    private const I = '/api/v1/internal/support';

    protected function setUp(): void
    {
        parent::setUp();
        config(['custops_support.enabled' => true]);
        DB::table('cs_customer_snapshot')->insert(['company_id' => 12, 'name' => '杭州测试企业']);
    }

    /** 企业端：网关按登录态盖的头 */
    private function tenant(int $companyId = 12, int $userId = 300, string $role = 'super_admin', string $token = 'test-gateway-token'): array
    {
        return [
            'X-Custops-Gateway-Token' => $token, 'X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId,
            'X-Company-Role' => $role, 'X-User-Name' => rawurlencode('客户超管'), 'Accept' => 'application/json',
        ];
    }

    /** 平台端：网关头 + （可选）2FA 已验证 */
    private function staff(int $userId, bool $twofa = true, ?int $twofaUser = null, ?int $at = null): array
    {
        $h = $this->gw($userId) + ['X-User-Name' => rawurlencode('张三'.$userId)];
        if ($twofa) {
            $h['X-Ops-2fa-User'] = (string) ($twofaUser ?? $userId);
            $h['X-Ops-2fa-At'] = (string) ($at ?? time());
        }

        return $h;
    }

    private function internal(): array
    {
        return ['X-Custops-Gateway-Token' => 'test-gateway-token', 'Accept' => 'application/json'];
    }

    private function grant(int $minutes = 120, int $company = 12): int
    {
        return (int) $this->postJson(self::T, ['minutes' => $minutes, 'ticket_no' => 'T-1'], $this->tenant($company))->assertStatus(201)->json('data.id');
    }

    private function request(int $grantId, int $staff = 900, int $minutes = 60, int $company = 12): int
    {
        return (int) $this->postJson(self::P.'/requests', ['company_id' => $company, 'grant_id' => $grantId, 'reason' => '工单 #88 排查表单', 'minutes' => $minutes], $this->staff($staff))
            ->assertStatus(201)->json('data.id');
    }

    private function approved(int $grantId, int $staff = 900, int $reviewer = 901, int $minutes = 60): int
    {
        $id = $this->request($grantId, $staff, $minutes);
        $this->postJson(self::P."/requests/changes/{$id}/approve", ['note' => 'ok'], $this->staff($reviewer))->assertOk()->assertJsonPath('data.status', 'approved');

        return $id;
    }

    /** @return array{token: string, session_id: int} */
    private function openSession(int $requestId, int $staff = 900): array
    {
        $code = $this->postJson(self::P."/requests/{$requestId}/enter", [], $this->staff($staff))->assertOk()->json('data.code');
        $r = $this->postJson(self::P.'/exchange', ['code' => $code], $this->staff($staff, false))->assertOk();

        return ['token' => (string) $r->json('data.token'), 'session_id' => (int) $r->json('data.session.session_id')];
    }

    private function introspect(string $token): TestResponse
    {
        return $this->postJson(self::I.'/introspect', ['token_hash' => hash('sha256', $token)], $this->internal())->assertOk();
    }

    // ------------------------------------------------------------------ 开关 / 入口

    public function test_disabled_switch_is_404_everywhere(): void
    {
        config(['custops_support.enabled' => false]);
        $this->getJson(self::T, $this->tenant())->assertStatus(404)->assertJsonPath('code', 'SUPPORT_VIEW_DISABLED');
        $this->getJson(self::P.'/requests/changes', $this->staff(900))->assertStatus(404);
        $this->postJson(self::I.'/introspect', ['token_hash' => str_repeat('a', 64)], $this->internal())->assertStatus(404);
    }

    public function test_entry_gates(): void
    {
        // 没有 / 错网关口令
        $this->getJson(self::T, $this->tenant(12, 300, 'super_admin', 'forged'))->assertStatus(403)->assertJsonPath('code', 'CUSTOPS_FORBIDDEN');
        $this->postJson(self::I.'/introspect', ['token_hash' => str_repeat('a', 64)], ['Accept' => 'application/json'])->assertStatus(403);
        // 企业端：只有超管；平台企业 / 带平台头的不行
        $this->getJson(self::T, $this->tenant(12, 301, 'admin'))->assertStatus(403)->assertJsonPath('code', 'SUPER_ADMIN_ONLY');
        $this->getJson(self::T, $this->tenant(12, 301, 'member'))->assertStatus(403);
        $this->postJson(self::T, ['minutes' => 60], $this->tenant(1))->assertStatus(403)->assertJsonPath('code', 'SUPPORT_PLATFORM_COMPANY');
        $this->getJson(self::T, $this->tenant() + ['X-Platform-Admin' => '1'])->assertStatus(403);
        // 平台端：非平台管理员（custops.admin）
        $this->getJson(self::P.'/requests/changes', $this->gw(900, false))->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ONLY');
        $this->getJson(self::P.'/requests/changes', ['X-Custops-Gateway-Token' => 'test-gateway-token', 'Accept' => 'application/json'])->assertStatus(401);
    }

    // ------------------------------------------------------------------ 授权

    public function test_grant_limits_single_active_and_revoke(): void
    {
        $this->postJson(self::T, ['minutes' => 241], $this->tenant())->assertStatus(422)->assertJsonPath('code', 'SUPPORT_GRANT_MINUTES_INVALID');
        $this->postJson(self::T, ['minutes' => 14], $this->tenant())->assertStatus(422);
        $this->postJson(self::T, ['minutes' => 'abc'], $this->tenant())->assertStatus(422);
        $g = $this->postJson(self::T, ['minutes' => 240, 'note' => '排查'], $this->tenant())->assertStatus(201);
        $this->assertSame('readonly', $g->json('data.scope'));
        $this->assertSame('active', $g->json('data.effective_status'));
        $this->assertEqualsWithDelta(240 * 60, $g->json('data.remaining_seconds'), 5);
        $this->postJson(self::T, ['minutes' => 60], $this->tenant())->assertStatus(409)->assertJsonPath('code', 'SUPPORT_GRANT_ACTIVE');

        // 别的企业撤不了
        $gid = (int) $g->json('data.id');
        $this->postJson(self::T."/{$gid}/revoke", [], $this->tenant(13))->assertStatus(404);
        $this->postJson(self::T."/{$gid}/revoke", ['reason' => '问题已解决'], $this->tenant())->assertOk()->assertJsonPath('data.grant.effective_status', 'revoked');
        $this->postJson(self::T."/{$gid}/revoke", [], $this->tenant())->assertStatus(409);
        // 撤销后可以重新授权
        $this->grant(30);
    }

    public function test_grant_expires_by_time(): void
    {
        $gid = $this->grant(15);
        $this->travel(16)->minutes();
        $this->getJson(self::T, $this->tenant())->assertOk()->assertJsonPath('data.active', null)->assertJsonPath('data.items.0.effective_status', 'expired');
        $this->postJson(self::P.'/requests', ['company_id' => 12, 'grant_id' => $gid, 'reason' => '排查问题', 'minutes' => 30], $this->staff(900))
            ->assertStatus(409)->assertJsonPath('code', 'SUPPORT_GRANT_INACTIVE');
        // 到期后可以新授权
        $this->grant(30);
    }

    // ------------------------------------------------------------------ 申请：2FA + 双人

    public function test_submit_requires_two_factor_of_the_same_person_within_window(): void
    {
        $gid = $this->grant();
        $body = ['company_id' => 12, 'grant_id' => $gid, 'reason' => '排查表单', 'minutes' => 60];
        $this->postJson(self::P.'/requests', $body, $this->staff(900, false))->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
        $this->postJson(self::P.'/requests', $body, $this->staff(900, true, 901))->assertStatus(403);
        $this->postJson(self::P.'/requests', $body, $this->staff(900, true, null, time() - 301))->assertStatus(403);
        $this->postJson(self::P.'/requests', ['reason' => 'x'] + $body, $this->staff(900))->assertStatus(422);
        $this->postJson(self::P.'/requests', ['minutes' => 241] + $body, $this->staff(900))->assertStatus(422);
        $this->postJson(self::P.'/requests', ['company_id' => 13] + $body, $this->staff(900))->assertStatus(404);
        $this->postJson(self::P.'/requests', $body, $this->staff(900))->assertStatus(201)->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.requested_by_me', true)->assertJsonPath('data.actions.withdraw', true);
        $this->postJson(self::P.'/requests', $body, $this->staff(902))->assertStatus(409)->assertJsonPath('code', 'CHANGE_PENDING');
    }

    public function test_dual_review_rules(): void
    {
        $gid = $this->grant();
        $id = $this->request($gid, 900);
        $this->postJson(self::P."/requests/changes/{$id}/approve", [], $this->staff(900))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->postJson(self::P."/requests/changes/{$id}/approve", [], $this->staff(901, false))->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
        $this->postJson(self::P."/requests/changes/{$id}/reject", ['reason' => ' '], $this->staff(901))->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->postJson(self::P."/requests/changes/{$id}/reject", ['reason' => 'x'], $this->staff(900))->assertStatus(403);
        $this->postJson(self::P."/requests/changes/{$id}/withdraw", [], $this->staff(901))->assertStatus(403)->assertJsonPath('code', 'NOT_REQUESTER');
        // 未通过前不能进入
        $this->postJson(self::P."/requests/{$id}/enter", [], $this->staff(900))->assertStatus(409)->assertJsonPath('code', 'SUPPORT_REQUEST_NOT_APPROVED');

        $list = $this->getJson(self::P.'/requests/changes?status=pending', $this->staff(901))->assertOk();
        $this->assertSame(1, $list->json('data.pending_count'));
        $this->assertTrue($list->json('data.items.0.actions.approve'));

        $this->postJson(self::P."/requests/changes/{$id}/reject", ['reason' => '原因不充分'], $this->staff(901))->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson(self::P."/requests/changes/{$id}/approve", [], $this->staff(902))->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');
        $this->postJson(self::P."/requests/{$id}/enter", [], $this->staff(900))->assertStatus(409);

        $id2 = $this->request($gid, 900);
        $this->postJson(self::P."/requests/changes/{$id2}/withdraw", [], $this->staff(900))->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->postJson(self::P.'/requests/changes/99999/approve', [], $this->staff(901))->assertStatus(404)->assertJsonPath('code', 'CHANGE_NOT_FOUND');
    }

    public function test_dual_review_by_ops_staff_id(): void
    {
        $gid = $this->grant();
        $body = ['company_id' => 12, 'grant_id' => $gid, 'reason' => '工单 #90 排查', 'minutes' => 60];
        $id = (int) $this->postJson(self::P.'/requests', $body, $this->staff(900) + ['X-Ops-Staff-Id' => '7'])->assertStatus(201)->json('data.id');
        $this->assertSame(7, (int) DB::table('cs_support_requests')->where('id', $id)->value('requested_by_staff_id'));
        // 同一员工换了个关联账号（user 905，staff 仍是 7）→ 不能自审
        $this->postJson(self::P."/requests/changes/{$id}/approve", [], $this->staff(905) + ['X-Ops-Staff-Id' => '7'])
            ->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->postJson(self::P."/requests/changes/{$id}/reject", ['reason' => '不同意'], $this->staff(905) + ['X-Ops-Staff-Id' => '7'])->assertStatus(403);
        // 伪造头值无效（非数字）按没有员工 id 处理，仍按 user_id 判：900 自己不行
        $this->postJson(self::P."/requests/changes/{$id}/approve", [], $this->staff(900) + ['X-Ops-Staff-Id' => 'x'])->assertStatus(403);
        $this->postJson(self::P."/requests/changes/{$id}/approve", [], $this->staff(901) + ['X-Ops-Staff-Id' => '8'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(8, (int) DB::table('cs_support_requests')->where('id', $id)->value('reviewed_by_staff_id'));
    }

    // ------------------------------------------------------------------ 会话

    public function test_enter_exchange_and_introspect(): void
    {
        $gid = $this->grant(120);
        $id = $this->approved($gid, 900, 901, 60);
        // 只有申请人能进入，且要 2FA
        $this->postJson(self::P."/requests/{$id}/enter", [], $this->staff(901))->assertStatus(403)->assertJsonPath('code', 'NOT_REQUESTER');
        $this->postJson(self::P."/requests/{$id}/enter", [], $this->staff(900, false))->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');

        $enter = $this->postJson(self::P."/requests/{$id}/enter", [], $this->staff(900))->assertOk();
        $code = (string) $enter->json('data.code');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $code);
        $this->assertSame(60, $enter->json('data.expires_in'));
        // 别人拿到进入码也换不了
        $this->postJson(self::P.'/exchange', ['code' => $code], $this->staff(901, false))->assertStatus(401)->assertJsonPath('code', 'SUPPORT_CODE_INVALID');
        $x = $this->postJson(self::P.'/exchange', ['code' => $code], $this->staff(900, false))->assertOk();
        $token = (string) $x->json('data.token');
        $this->assertMatchesRegularExpression('/^jdy2sv_[A-Za-z0-9_-]{43}$/', $token);
        $this->assertSame(12, $x->json('data.session.company_id'));
        $this->assertSame(300, $x->json('data.session.acting_user_id'), '以授权的企业超管身份只读');
        $this->assertSame('杭州测试企业', $x->json('data.session.company_name'));
        // 进入码一次性
        $this->postJson(self::P.'/exchange', ['code' => $code], $this->staff(900, false))->assertStatus(401);
        $this->postJson(self::P.'/exchange', ['code' => '../../x'], $this->staff(900, false))->assertStatus(401);

        $i = $this->introspect($token);
        $this->assertTrue($i->json('data.valid'));
        $this->assertSame(12, $i->json('data.company_id'));
        $this->assertSame(900, $i->json('data.staff_user_id'));
        $this->assertSame('readonly', $i->json('data.scope'));
        $this->assertEqualsWithDelta(3600, $i->json('data.remaining_seconds'), 5);
        // 库里只有哈希
        $row = DB::table('cs_support_sessions')->first();
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertStringNotContainsString($token, json_encode(DB::table('cs_support_sessions')->get()));
        // 不认识 / 不合法的哈希
        $this->assertFalse($this->introspect('jdy2sv_'.str_repeat('A', 43))->json('data.valid'));
        $this->postJson(self::I.'/introspect', ['token_hash' => 'not-a-hash'], $this->internal())->assertOk()->assertJsonPath('data.valid', false);
        // 一张申请只签一个会话：结束后不能再进
        $this->postJson(self::I.'/exit', ['token_hash' => hash('sha256', $token)], $this->internal())->assertOk()->assertJsonPath('data.end_reason', 'exit');
        $this->assertFalse($this->introspect($token)->json('data.valid'));
        $this->postJson(self::P."/requests/{$id}/enter", [], $this->staff(900))->assertStatus(409)->assertJsonPath('code', 'SUPPORT_SESSION_ENDED');
    }

    public function test_expired_code_and_session_expiry_capped_by_grant(): void
    {
        $gid = $this->grant(30);
        $id = $this->approved($gid, 900, 901, 120);
        $code = $this->postJson(self::P."/requests/{$id}/enter", [], $this->staff(900))->assertOk()->json('data.code');
        $this->travel(61)->seconds();
        $this->postJson(self::P.'/exchange', ['code' => $code], $this->staff(900, false))->assertStatus(401);
        $s = $this->postJson(self::P.'/sessions/'.DB::table('cs_support_sessions')->value('id').'/reenter', [], $this->staff(900, false))->assertOk();
        $tok = (string) $this->postJson(self::P.'/exchange', ['code' => $s->json('data.code')], $this->staff(900, false))->assertOk()->json('data.token');
        // 申请 120 分钟，但授权只剩约 29 分钟：会话到期取小
        $this->assertLessThanOrEqual(30 * 60, $this->introspect($tok)->json('data.remaining_seconds'));
        $this->travel(30)->minutes();
        $i = $this->introspect($tok);
        $this->assertFalse($i->json('data.valid'));
        $this->assertContains($i->json('data.reason'), ['expired', 'grant_inactive']);
    }

    public function test_revoke_kills_live_session_and_cancels_requests(): void
    {
        $gid = $this->grant();
        $s = $this->openSession($this->approved($gid));
        $pending = $this->request($gid, 902);
        $this->assertTrue($this->introspect($s['token'])->json('data.valid'));

        $rv = $this->postJson(self::T."/{$gid}/revoke", ['reason' => '不需要了'], $this->tenant())->assertOk();
        $this->assertSame([$s['session_id']], $rv->json('data.ended_sessions'));
        $i = $this->introspect($s['token']);
        $this->assertFalse($i->json('data.valid'));
        $this->assertSame(12, $i->json('data.company_id'));
        $this->assertSame('cancelled', DB::table('cs_support_requests')->where('id', $pending)->value('status'));
        // 企业端能看到会话与结束原因，员工打码
        $ov = $this->getJson(self::T, $this->tenant())->assertOk();
        $this->assertSame('revoked_by_customer', $ov->json('data.items.0.sessions.0.end_reason'));
        $this->assertSame('平台客服 张*', $ov->json('data.items.0.sessions.0.staff_display'));
        $this->assertStringNotContainsString('token', strtolower(json_encode($ov->json('data.items.0.sessions'))));
        $this->assertStringNotContainsString('900', json_encode($ov->json('data.items.0.sessions')));
    }

    public function test_reenter_rotates_token_and_new_session_replaces_old(): void
    {
        $gid = $this->grant();
        $s1 = $this->openSession($this->approved($gid, 900, 901));
        // 刷新恢复：只有本人；换新 token 后旧的立即失效
        $this->postJson(self::P."/sessions/{$s1['session_id']}/reenter", [], $this->staff(901, false))->assertStatus(404);
        $code = $this->postJson(self::P."/sessions/{$s1['session_id']}/reenter", [], $this->staff(900, false))->assertOk()->json('data.code');
        $t2 = (string) $this->postJson(self::P.'/exchange', ['code' => $code], $this->staff(900, false))->assertOk()->json('data.token');
        $this->assertNotSame($s1['token'], $t2);
        $this->assertFalse($this->introspect($s1['token'])->json('data.valid'));
        $this->assertTrue($this->introspect($t2)->json('data.valid'));

        // 同一员工开第二个会话（同一企业的另一张申请）：第一个被顶掉
        $s2 = $this->openSession($this->approved($gid, 900, 902));
        $this->assertFalse($this->introspect($t2)->json('data.valid'));
        $this->assertSame('replaced', DB::table('cs_support_sessions')->where('id', $s1['session_id'])->value('end_reason'));
        $this->assertTrue($this->introspect($s2['token'])->json('data.valid'));

        // 另一位员工的会话互不影响
        $s3 = $this->openSession($this->approved($gid, 901, 902), 901);
        $this->assertTrue($this->introspect($s2['token'])->json('data.valid'));
        $this->assertTrue($this->introspect($s3['token'])->json('data.valid'));

        // 平台管理员可强制结束任意会话
        $this->postJson(self::P."/sessions/{$s3['session_id']}/end", [], $this->staff(902, false))->assertOk()->assertJsonPath('data.end_reason', 'ended_by_staff');
        $this->assertFalse($this->introspect($s3['token'])->json('data.valid'));
        $live = $this->getJson(self::P.'/sessions?scope=live', $this->staff(902, false))->assertOk()->json('data.items');
        $this->assertSame([$s2['session_id']], array_column($live, 'session_id'));
    }

    public function test_responses_never_leak_secrets(): void
    {
        $gid = $this->grant();
        $id = $this->approved($gid);
        $s = $this->openSession($id);
        foreach ([
            $this->getJson(self::P.'/requests/changes', $this->staff(901, false)),
            $this->getJson(self::P.'/sessions?scope=all', $this->staff(901, false)),
            $this->getJson(self::P.'/grants?company_id=12', $this->staff(901, false)),
            $this->getJson(self::T, $this->tenant()),
            $this->introspect($s['token']),
        ] as $r) {
            $body = (string) $r->getContent();
            $this->assertStringNotContainsString($s['token'], $body);
            $this->assertStringNotContainsString(hash('sha256', $s['token']), $body);
            $this->assertStringNotContainsString('token_hash', $body);
            $this->assertStringNotContainsString('enter_code', $body);
        }
    }

    public function test_audit_records_each_step(): void
    {
        $gid = $this->grant();
        $id = $this->approved($gid);
        $s = $this->openSession($id);
        $this->postJson(self::P."/sessions/{$s['session_id']}/end", [], $this->staff(900, false))->assertOk();
        $this->postJson(self::T."/{$gid}/revoke", [], $this->tenant())->assertOk();

        $rows = DB::table('jdy_log_outbox')->get()->map(fn ($r) => json_decode($r->payload, true))
            ->filter(fn ($p) => str_starts_with((string) ($p['action'] ?? ''), 'support.'))->values();
        $acts = $rows->pluck('action')->all();
        foreach (['support.grant_create', 'support.request_submit', 'support.request_approve', 'support.session_enter', 'support.token_exchange', 'support.session_end', 'support.grant_revoke'] as $a) {
            $this->assertContains($a, $acts);
        }
        $by = $rows->keyBy('action');
        $this->assertSame('tenant', $by['support.grant_create']['side']);
        $this->assertSame('platform', $by['support.request_approve']['side']);
        $this->assertSame(901, $by['support.request_approve']['actor_user_id']);
        $this->assertSame(3, $by['support.session_enter']['level']);
        $this->assertSame('300', $by['support.session_enter']['acting_as']);
        $this->assertSame(12, $by['support.session_enter']['company_id']);
        foreach ($rows as $p) {
            $this->assertStringNotContainsString($s['token'], json_encode($p));
        }
    }

    /** RT1：认不出人一律拒绝；查不到提交人的旧单子可以驳回 */
    public function test_unregistered_people_cannot_review(): void
    {
        $gid = $this->grant();
        $body = ['company_id' => 12, 'grant_id' => $gid, 'reason' => '工单 #88 排查表单', 'minutes' => 60];
        $this->eachBadStaffMap(0, 900, fn (string $why) => $this->assertStaffRefused($this->postJson(self::P.'/requests', $body, $this->staff(900)), '提交：'.$why));
        $id = $this->request($gid, 900);
        $this->eachBadStaffMap(900, 901, fn (string $why) => $this->assertStaffRefused($this->postJson(self::P."/requests/changes/{$id}/approve", [], $this->staff(901)), '复核：'.$why));
        $this->assertSame('pending', DB::table('cs_support_requests')->where('id', $id)->value('status'));
        \Jdy2\OpsClient\SameStaff::useMap([901 => 1]);
        $this->postJson(self::P."/requests/changes/{$id}/reject", ['reason' => '提交人没登记'], $this->staff(901))->assertOk()->assertJsonPath('data.status', 'rejected');
    }
}
