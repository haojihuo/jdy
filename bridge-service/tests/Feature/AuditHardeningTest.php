<?php

namespace Tests\Feature;

use App\Bridge\AssertionCodec;
use App\Bridge\PeerHmac;
use App\Models\BridgeMemberMap;
use App\Models\BridgeTenant;
use App\Models\BridgeTenantPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 2026-12 安全审计的回归用例：Z-027（自动绑定）、Z-028（SSO 只凭手机号认人）、Z-095（HMAC 重放）、
 * Z-096（admin 限流）、Z-097（没有套餐快照）、Z-052（限流器必须已定义）、Z-157（公网地址未配置）。
 * 这里不改任何默认配置，测的就是「什么都不配时」的行为。
 */
class AuditHardeningTest extends TestCase
{
    use RefreshDatabase;

    private PlatformFake $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = new PlatformFake;
        $this->platform->install();
    }

    private function assertion(array $over = []): string
    {
        $now = time();

        return app(AssertionCodec::class)->sign(array_replace([
            'iss' => 'yinhuan-bridge', 'aud' => 'jdy2', 'sub' => 'u-1', 'jti' => bin2hex(random_bytes(8)), 'iat' => $now, 'exp' => $now + 60,
            'tenant' => 'P-1', 'phone' => '13800001234', 'name' => '李四', 'level' => 'ADMIN', 'staff' => 'staff-1',
        ], $over), 'test-inbound-secret-B');
    }

    private function signedPost(string $path, array $body, ?string $ts = null, ?string $nonce = null): TestResponse
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts ??= (string) time();
        $sig = app(PeerHmac::class)->compute('POST', '/bridge-api'.$path, '', $ts, (string) $nonce, $json, 'test-inbound-secret-B');
        $headers = ['X-Bridge-System' => 'yinhuan-bridge', 'X-Bridge-Timestamp' => $ts, 'X-Bridge-Signature' => 'sha256='.$sig,
            'Accept' => 'application/json', 'Content-Type' => 'application/json'];
        if ($nonce !== null) {
            $headers['X-Bridge-Nonce'] = $nonce;
        }

        return $this->call('POST', $path, [], [], [], $this->transformHeadersToServerVars($headers), $json);
    }

    private function bindTenant(string $tenant = 'P-1', int $companyId = 2): BridgeTenant
    {
        return BridgeTenant::query()->create(['yh_tenant' => $tenant, 'company_id' => $companyId, 'status' => 'active', 'operator_user_id' => 10]);
    }

    // ---------------------------------------------------------------- Z-027

    public function test_auto_link_tenant_defaults_to_false(): void
    {
        $this->assertFalse(config('bridge.auto_link_tenant'), 'BRIDGE_AUTO_LINK_TENANT 的默认值必须是 false');
        $this->assertSame([], config('bridge.auto_link_company_ids'));
        $this->assertSame([1], config('bridge.platform_company_ids'));

        // 纯数字 tenant 不再被当成企业 id 自动绑定：SSO 和事件都按「未绑定」处理
        $this->post('/sso/landing', ['assertion' => $this->assertion(['tenant' => '2'])])->assertStatus(404)->assertSee('TENANT_NOT_LINKED');
        $this->signedPost('/bridge/v1/events', ['eventId' => 'evt-a1', 'kind' => 'MEMBER', 'tenant' => '2', 'data' => ['members' => []]])
            ->assertStatus(404)->assertJson(['code' => 'TENANT_NOT_LINKED']);
        $this->assertDatabaseCount('bridge_tenant', 0);
    }

    public function test_auto_link_only_accepts_whitelisted_non_platform_company(): void
    {
        $this->platform->addCompany('平台公司', null, 1);
        $this->platform->addCompany('别的企业', null, 3);
        // 开关打开、白名单里同时写了平台企业 1 和企业 2：1 永远拒绝，3 不在白名单也拒绝，只有 2 能绑
        config(['bridge.auto_link_tenant' => true, 'bridge.auto_link_company_ids' => [1, 2]]);
        $this->post('/sso/landing', ['assertion' => $this->assertion(['tenant' => '1'])])->assertStatus(404)->assertSee('TENANT_NOT_LINKED');
        $this->post('/sso/landing', ['assertion' => $this->assertion(['tenant' => '3'])])->assertStatus(404)->assertSee('TENANT_NOT_LINKED');
        $this->assertDatabaseCount('bridge_tenant', 0);
        $this->post('/sso/landing', ['assertion' => $this->assertion(['tenant' => '2'])])->assertStatus(302);
        $this->assertDatabaseHas('bridge_tenant', ['yh_tenant' => '2', 'company_id' => 2]);
    }

    public function test_company_id_claim_is_not_a_tenant_key(): void
    {
        config(['bridge.auto_link_tenant' => true, 'bridge.auto_link_company_ids' => [2]]);
        $a = $this->assertion(['companyId' => '2', 'company_id' => '2']);
        // 去掉 tenant，只留 companyId：不能再被当成租户标识
        $claims = app(AssertionCodec::class)->decode($a, 'test-inbound-secret-B');
        unset($claims['tenant']);
        $claims['jti'] = bin2hex(random_bytes(8));
        $this->post('/sso/landing', ['assertion' => app(AssertionCodec::class)->sign($claims, 'test-inbound-secret-B')])
            ->assertStatus(422)->assertSee('TENANT_MISSING');
        $this->assertDatabaseCount('bridge_tenant', 0);
    }

    public function test_platform_company_cannot_be_linked_by_admin_or_bind(): void
    {
        $this->platform->addCompany('平台公司', null, 1);
        $this->withHeader('X-Internal-Token', 'test-internal-token')->postJson('/admin/tenants', ['yh_tenant' => 'p-x', 'company_id' => 1])
            ->assertStatus(403)->assertJson(['code' => 'COMPANY_NOT_LINKABLE']);
        $this->assertDatabaseCount('bridge_tenant', 0);
    }

    // ---------------------------------------------------------------- Z-028

    public function test_sso_rejects_existing_account_without_member_map(): void
    {
        $this->bindTenant();
        $uid = $this->platform->addUser('13800001234', 'active');
        $this->platform->addMember($uid, '13800001234', 'employee');

        // 企业里确有这个手机号的在职成员，但桥没有他的映射（不是对端同步过来的人）→ 拒绝，不签令牌
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('MEMBER_NOT_MAPPED');
        $this->assertSame([], $this->platform->lastIssueTokenBody, "不应签发令牌");
        $this->assertDatabaseCount('bridge_ticket', 0);
        $this->assertDatabaseCount('bridge_member_map', 0);

        // 映射是别人的 staff（指向另一个津点云账号）也不行：防止拿 A 的 staff 配 B 的手机号
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => $uid + 1000, 'phone' => '13900000000', 'status' => 'active']);
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('MEMBER_NOT_MAPPED');

        // 有了指向本人的有效映射才放行
        BridgeMemberMap::query()->where('yh_staff_id', 'staff-1')->update(['jdy_user_id' => $uid, 'phone' => '13800001234']);
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(302);
        $this->assertSame($uid, (int) $this->platform->lastIssueTokenBody['user_id']);
    }

    public function test_sso_rejects_existing_platform_account_that_is_not_yet_a_member(): void
    {
        $this->bindTenant();
        // 平台上已有账号、但不是本企业成员：不能靠一张断言把他拉进企业再登录
        $this->platform->addUser('13800001234', null);
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('MEMBER_NOT_MAPPED');
        $this->assertCount(0, $this->platform->callsTo('POST', '#^/api/v1/org/members$#'));
    }

    public function test_sso_blocks_super_admin_and_creator_by_default(): void
    {
        $this->bindTenant();
        $uid = $this->platform->addUser('13800001234', 'active');
        $this->platform->addMember($uid, '13800001234', 'super_admin');
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => $uid, 'phone' => '13800001234', 'status' => 'active']);

        $this->assertFalse(config('bridge.sso_allow_privileged'));
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('PRIVILEGED_SSO_DISABLED');
        $this->assertDatabaseCount('bridge_ticket', 0);

        config(['bridge.sso_allow_privileged' => true]);
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(302);
    }

    public function test_assertion_and_hmac_secrets_are_separate_config_items(): void
    {
        // 没单独配置时两个都等于入站密钥
        $this->assertSame('test-inbound-secret-B', config('bridge.assertion_secret'));
        $this->assertSame('test-inbound-secret-B', config('bridge.hmac_secret'));
    }

    // ---------------------------------------------------------------- Z-095

    public function test_identical_signed_request_is_rejected_as_replay(): void
    {
        $this->bindTenant();
        $body = ['eventId' => 'evt-r1', 'kind' => 'PING', 'tenant' => 'P-1', 'data' => []];
        $ts = (string) time();
        $this->signedPost('/bridge/v1/events', $body, $ts, 'nonce-0001')->assertOk();
        // 原样重放
        $this->signedPost('/bridge/v1/events', $body, $ts, 'nonce-0001')->assertStatus(401)->assertJson(['code' => 'HMAC_REPLAY']);
        // 换一个 nonce 也没用：默认 canonical 不含 nonce，签名相同
        $this->signedPost('/bridge/v1/events', $body, $ts, 'nonce-0002')->assertStatus(401)->assertJson(['code' => 'HMAC_REPLAY']);
        // 重新取时间戳重新签名的合法重试照常处理（事件幂等）
        $this->signedPost('/bridge/v1/events', $body, (string) (time() - 1), 'nonce-0003')->assertOk();
        // 同一个 nonce 配新签名也拒绝
        $this->signedPost('/bridge/v1/events', $body, (string) (time() - 2), 'nonce-0003')->assertStatus(401)->assertJson(['code' => 'HMAC_REPLAY']);
    }

    public function test_nonce_becomes_mandatory_and_signed_when_switch_is_on(): void
    {
        $body = ['eventId' => 'evt-n1', 'kind' => 'PING', 'data' => []];
        // 默认：不带 nonce 也能过（现行契约）
        $this->signedPost('/bridge/v1/events', $body)->assertOk();

        config(['bridge.hmac.nonce_in_canonical' => true]);
        $this->app->forgetInstance(PeerHmac::class);
        $this->signedPost('/bridge/v1/events', $body, (string) (time() - 1))->assertStatus(401)->assertJson(['code' => 'HMAC_NONCE_MISSING']);
        // 带 nonce 且 nonce 进了签名 → 通过；签名后再改 nonce → 签名不符
        $this->signedPost('/bridge/v1/events', $body, (string) (time() - 2), 'nonce-aaaa')->assertOk();
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = (string) (time() - 3);
        $sig = app(PeerHmac::class)->compute('POST', '/bridge-api/bridge/v1/events', '', $ts, 'nonce-bbbb', $json, 'test-inbound-secret-B');
        $this->call('POST', '/bridge/v1/events', [], [], [], $this->transformHeadersToServerVars([
            'X-Bridge-System' => 'yinhuan-bridge', 'X-Bridge-Timestamp' => $ts, 'X-Bridge-Nonce' => 'nonce-cccc', 'X-Bridge-Signature' => 'sha256='.$sig,
            'Accept' => 'application/json', 'Content-Type' => 'application/json',
        ]), $json)->assertStatus(401)->assertJson(['code' => 'HMAC_BAD_SIGNATURE']);
    }

    // ---------------------------------------------------------------- Z-052 / Z-096

    public function test_all_named_rate_limiters_are_defined(): void
    {
        // Z-052：线上曾因为编码损坏把这两行吞进注释，带 throttle 的路由全部 500
        foreach (['sso', 'peer', 'admin', 'internal'] as $name) {
            $this->assertNotNull(RateLimiter::limiter($name), "限流器 {$name} 没有定义");
        }
        $src = (string) file_get_contents(app_path('Providers/AppServiceProvider.php'));
        $this->assertSame(0, preg_match('/[^\x00-\x7F]/', $src), 'AppServiceProvider.php 必须保持纯 ASCII，避免再被转码损坏');
        $this->getJson('/bridge/v1/ping')->assertStatus(401);
        $this->get('/sso/landing')->assertStatus(400);
    }

    public function test_wrong_internal_token_is_rate_limited_for_remote_callers(): void
    {
        // 经 nginx 进来的公网请求：REMOTE_ADDR 是本机，真实来源在 X-Forwarded-For
        $remote = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9', 'HTTP_ACCEPT' => 'application/json'];
        for ($i = 0; $i < 10; $i++) {
            $this->call('GET', '/admin/tenants', [], [], [], $remote + ['HTTP_X_INTERNAL_TOKEN' => 'guess-'.$i])->assertStatus(403);
        }
        $this->call('GET', '/admin/tenants', [], [], [], $remote + ['HTTP_X_INTERNAL_TOKEN' => 'guess-x'])->assertStatus(429);
        // 本机直连（网关）不受这个来源的失败计数影响
        $this->call('GET', '/internal/tenant-plan', ['company_id' => 2], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_INTERNAL_TOKEN' => 'test-internal-token'])
            ->assertOk()->assertJson(['bound' => false]);
    }

    // ---------------------------------------------------------------- Z-097

    public function test_bound_tenant_without_plan_snapshot_is_locked_after_grace_period(): void
    {
        $tenant = $this->bindTenant();
        $get = fn () => $this->withHeader('X-Internal-Token', 'test-internal-token')->getJson('/internal/tenant-plan?company_id=2');

        // 刚绑定：宽限期内不锁
        $get()->assertOk()->assertJson(['bound' => true, 'plan' => null, 'locked' => false]);

        // 绑定 4 天仍没有任何快照（默认宽限 3 天）→ 锁定，SSO 也不让进
        BridgeTenant::query()->whereKey($tenant->id)->update(['created_at' => now()->subDays(4)]);
        $get()->assertOk()->assertJson(['bound' => true, 'plan' => null, 'locked' => true, 'lock_reason' => 'PLAN_SNAPSHOT_MISSING']);
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('TENANT_PLAN_LOCKED');

        // 对端推来 ACTIVE 快照 → 解锁
        BridgeTenantPlan::query()->create(['company_id' => 2, 'yh_tenant' => 'P-1', 'status' => 'ACTIVE', 'lowcode_enabled' => true, 'locked' => false, 'snapshot_at' => now(), 'applied_at' => now()]);
        $get()->assertOk()->assertJson(['locked' => false]);
    }

    public function test_missing_snapshot_lock_can_be_disabled(): void
    {
        config(['bridge.plan_missing_lock_days' => 0]);
        $tenant = $this->bindTenant();
        BridgeTenant::query()->whereKey($tenant->id)->update(['created_at' => now()->subDays(30)]);
        $this->withHeader('X-Internal-Token', 'test-internal-token')->getJson('/internal/tenant-plan?company_id=2')
            ->assertOk()->assertJson(['bound' => true, 'locked' => false]);
    }

    // ---------------------------------------------------------------- Z-157

    public function test_landing_refuses_when_public_base_is_not_configured(): void
    {
        $this->bindTenant();
        config(['bridge.public_base' => '']);
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(503)->assertSee('BRIDGE_NOT_CONFIGURED');
        $this->assertSame([], $this->platform->lastIssueTokenBody, "不应签发令牌");
    }

    // ================================================================ 第二轮：复核 R2-03 / R2-04

    private function memberEvent(string $id, string $level = 'ADMIN', string $status = 'ACTIVE', string $staff = 'staff-1', string $phone = '13800001234'): array
    {
        return ['eventId' => $id, 'eventType' => 'MEMBER', 'kind' => 'MEMBER', 'tenant' => 'P-1', 'occurredAt' => date('c'),
            'data' => ['members' => [['staffId' => $staff, 'userId' => 'u-evil', 'name' => 'x', 'phone' => $phone, 'status' => $status, 'level' => $level]]]];
    }

    /** R2-03 用例 C：上游按真实字段形状返回（不带查看人时没有 mobile / permission_level / is_creator），映射指向创建者超管 */
    public function test_r2_03_privileged_gate_holds_with_real_upstream_shape(): void
    {
        $this->bindTenant();
        // user 10 就是企业 2 的创建者（PlatformFake 的 creator_user_id）
        $this->platform->addUser('13800001234', 'active', 10);
        $this->platform->addMember(10, '13800001234', 'super_admin', 100, '创建者超管', true);
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => 10, 'phone' => '13800001234', 'status' => 'active']);
        $this->assertFalse(config('bridge.sso_allow_privileged'));

        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('PRIVILEGED_SSO_DISABLED');
        $this->assertSame([], $this->platform->lastIssueTokenBody);
        // 等级是按 user_id 从档案接口取的，不依赖成员列表里有没有手机号
        $this->assertCount(1, $this->platform->callsTo('GET', '#^/api/v1/org/internal/platform-users/10/profile$#'));
    }

    public function test_r2_03_non_creator_super_admin_is_blocked_and_unknown_level_fails_closed(): void
    {
        $this->bindTenant();
        $uid = $this->platform->addUser('13800001234', 'active');
        $iam = $this->platform->addMember($uid, '13800001234', 'super_admin');
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => $uid, 'phone' => '13800001234', 'status' => 'active']);
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('PRIVILEGED_SSO_DISABLED');

        // 档案接口没给出等级（字段缺失 / 空）：按特权拒绝，不放行
        $this->platform->members[$iam]['permission_level'] = '';
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('PRIVILEGED_SSO_DISABLED');
        $this->assertSame([], $this->platform->lastIssueTokenBody);

        // 普通成员、等级和创建者都拿得到 → 放行
        $this->platform->members[$iam]['permission_level'] = 'employee';
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(302);
    }

    public function test_r2_03_fails_closed_when_company_creator_is_unknown(): void
    {
        $this->bindTenant();
        $uid = $this->platform->addUser('13800001234', 'active');
        $this->platform->addMember($uid, '13800001234', 'employee');
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => $uid, 'phone' => '13800001234', 'status' => 'active']);
        // 企业的创建者取不到（判断不了这个人是不是创建者）：拒绝
        $this->platform->companies[2]['creator_user_id'] = null;
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('PRIVILEGED_SSO_DISABLED');
        $this->assertSame([], $this->platform->lastIssueTokenBody);
    }

    /** R2-04 用例 A：事件按手机号把映射指到企业原有的管理员 */
    public function test_r2_04_event_cannot_claim_existing_admin_by_phone(): void
    {
        $this->bindTenant();
        $victim = $this->platform->addUser('13800001234', 'active');
        $this->platform->addMember($victim, '13800001234', 'admin', 100, '受害管理员');
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('MEMBER_NOT_MAPPED');

        $res = $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-a'))->assertOk();
        $this->assertSame(1, $res->json('stats.members_pending'));
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 'staff-1', 'status' => 'pending', 'jdy_user_id' => null]);
        // 没有改这个人的任何资料 / 权限
        $this->assertCount(0, $this->platform->callsTo('PATCH', '#^/api/v1/org/members/\\d+$#'));
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('MEMBER_NOT_MAPPED');
        // 再推一遍也不会自己变成有效
        $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-a2'), (string) (time() - 1))->assertOk();
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 'staff-1', 'status' => 'pending']);
        $this->assertSame([], $this->platform->lastIssueTokenBody);

        // 人工确认之后才生效
        $this->getJson('/admin/members/pending?company_id=2')->assertStatus(403);
        $this->withHeader('X-Internal-Token', 'test-internal-token')->getJson('/admin/members/pending?company_id=2')->assertOk()->assertJsonCount(1, 'items');
        $this->withHeader('X-Internal-Token', 'test-internal-token')->postJson('/admin/members/map', ['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => 99999])
            ->assertStatus(409)->assertJson(['code' => 'NOT_MEMBER']);
        $this->withHeader('X-Internal-Token', 'test-internal-token')->postJson('/admin/members/map', ['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => $victim])->assertOk();
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(302);
    }

    /** R2-04 用例 B：事件把非创建者的超管降级，再 SSO */
    public function test_r2_04_event_cannot_demote_existing_super_admin(): void
    {
        $this->bindTenant();
        $victim = $this->platform->addUser('13800001234', 'active');
        $iam = $this->platform->addMember($victim, '13800001234', 'super_admin', 100, '超管');
        $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-b', 'MEMBER'))->assertOk();
        $this->assertSame('super_admin', $this->platform->members[$iam]['permission_level']);
        $this->assertCount(0, $this->platform->callsTo('PATCH', '#^/api/v1/org/members/\\d+$#'));
        $this->post('/sso/landing', ['assertion' => $this->assertion(['level' => 'MEMBER'])])->assertStatus(403);
        $this->assertSame([], $this->platform->lastIssueTokenBody);
    }

    /** R2-04 用例 E：平台已有账号、不是本企业成员，事件把他拉进企业后 SSO 出账号级令牌 */
    public function test_r2_04_event_cannot_pull_existing_platform_account_into_company(): void
    {
        $this->bindTenant();
        $this->platform->addUser('13800001234', null);
        $this->post('/sso/landing', ['assertion' => $this->assertion()])->assertStatus(403)->assertSee('MEMBER_NOT_MAPPED');
        $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-e', 'MEMBER'))->assertOk();
        $this->assertCount(0, $this->platform->callsTo('POST', '#^/api/v1/org/members$#'), '不应把已有平台账号自动加入企业');
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 'staff-1', 'status' => 'pending']);
        // 换一个 staffId 再推同一个手机号也不行
        $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-e2', 'MEMBER', 'ACTIVE', 'staff-2'), (string) (time() - 1))->assertOk();
        $this->assertCount(0, $this->platform->callsTo('POST', '#^/api/v1/org/members$#'));
        $this->post('/sso/landing', ['assertion' => $this->assertion(['level' => 'MEMBER'])])->assertStatus(403);
        $this->assertSame([], $this->platform->lastIssueTokenBody);
    }

    public function test_r2_04_existing_mapping_cannot_be_repointed_or_used_to_remove_by_phone(): void
    {
        $this->bindTenant();
        // staff-1 已经关联普通成员甲
        $a = $this->platform->addUser('13700000001', 'active');
        $iamA = $this->platform->addMember($a, '13700000001', 'employee', 100, '甲');
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => $a, 'jdy_iam_id' => $iamA, 'phone' => '13700000001', 'status' => 'active', 'identity' => 'employee']);
        // 企业里另有普通成员乙（没有映射）
        $b = $this->platform->addUser('13800001234', 'active');
        $iamB = $this->platform->addMember($b, '13800001234', 'employee', 100, '乙');

        // 事件把 staff-1 的手机号换成乙的：映射不改指
        $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-r1', 'MEMBER'))->assertOk();
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 'staff-1', 'jdy_user_id' => $a, 'status' => 'active']);
        $this->post('/sso/landing', ['assertion' => $this->assertion(['level' => 'MEMBER'])])->assertStatus(403)->assertSee('MEMBER_NOT_MAPPED');

        // 事件把 staff-1 的手机号换成一个全新的号码：也不会新建账号并改指
        $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-r2', 'MEMBER', 'ACTIVE', 'staff-1', '13600009999'), (string) (time() - 1))->assertOk();
        $this->assertCount(0, $this->platform->callsTo('POST', '#^/api/v1/org/members$#'));
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 'staff-1', 'jdy_user_id' => $a]);

        // 没有映射的 staff 发 REMOVED + 乙的手机号：不能把乙移出企业
        $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-r3', 'MEMBER', 'REMOVED', 'staff-9'), (string) (time() - 2))->assertOk();
        $this->assertArrayHasKey($iamB, $this->platform->members);
        $this->assertCount(0, $this->platform->callsTo('DELETE', '#^/api/v1/org/members/\\d+$#'));
    }

    public function test_r2_04_plain_employee_and_new_phone_still_sync_automatically(): void
    {
        $this->bindTenant();
        // 企业里已有的普通成员：可以自动关联
        $u = $this->platform->addUser('13800001234', 'active');
        $this->platform->addMember($u, '13800001234', 'employee');
        $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-ok1', 'MEMBER'))->assertOk();
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 'staff-1', 'jdy_user_id' => $u, 'status' => 'active']);
        // 平台上没有的手机号：照常新建
        $this->signedPost('/bridge/v1/events', $this->memberEvent('evt-r2-ok2', 'MEMBER', 'ACTIVE', 'staff-2', '13600001111'), (string) (time() - 1))->assertOk();
        $this->assertCount(1, $this->platform->callsTo('POST', '#^/api/v1/org/members$#'));
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 'staff-2', 'status' => 'active']);
    }
}
