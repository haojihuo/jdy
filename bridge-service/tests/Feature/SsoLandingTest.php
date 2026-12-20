<?php

namespace Tests\Feature;

use App\Bridge\AssertionCodec;
use App\Models\BridgeMemberMap;
use App\Models\BridgeTenant;
use App\Models\BridgeTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SsoLandingTest extends TestCase
{
    use RefreshDatabase;

    private PlatformFake $platform;

    protected function setUp(): void
    {
        parent::setUp();
        // 这些用例沿用「数字 tenant 自动绑定企业 2」的联调模式；审计 Z-027 之后它默认关，并且只认白名单
        config(['bridge.auto_link_tenant' => true, 'bridge.auto_link_company_ids' => [2]]);
        $this->platform = new PlatformFake;
        $this->platform->install();
    }

    /** 普惠智巡签给津点云的 assertion（用 B = 津点云 inbound） */
    private function peerAssertion(array $over = [], ?string $secret = null): string
    {
        $now = time();
        $claims = array_replace([
            'iss' => 'yinhuan-bridge', 'aud' => 'jdy2', 'sub' => 'staff-1', 'jti' => bin2hex(random_bytes(8)),
            'iat' => $now, 'exp' => $now + 60,
            'tenant' => '2', 'phone' => '13800001234', 'name' => '李四', 'level' => 'ADMIN', 'staffId' => 'staff-1', 'userId' => 'u-1',
        ], $over);

        return app(AssertionCodec::class)->sign($claims, $secret ?? 'test-inbound-secret-B');
    }

    public function test_landing_issues_ticket_and_redeem_is_one_time(): void
    {
        $uid = $this->platform->addUser('13800001234', 'active');
        $this->platform->addMember($uid, '13800001234', 'admin');
        // 审计 Z-028：登录已有账号要先有组织同步留下的成员映射
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => $uid, 'phone' => '13800001234', 'status' => 'active']);

        $res = $this->post('/sso/landing', ['assertion' => $this->peerAssertion(), 'systemCode' => 'yinhuan-bridge']);
        $res->assertStatus(302);
        $loc = $res->headers->get('Location');
        $this->assertStringStartsWith('http://jdy.test:5174/bridge-api/sso/landing?ticket=', $loc);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        parse_str(parse_url($loc, PHP_URL_QUERY), $q);
        $ticket = $q['ticket'];

        // 自动落了 bridge_tenant（tenant "2" → company 2）
        $this->assertDatabaseHas('bridge_tenant', ['yh_tenant' => '2', 'company_id' => 2, 'operator_user_id' => 10]);
        // 映射 staffId → jdy user
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 'staff-1', 'jdy_user_id' => $uid, 'company_id' => 2]);
        // SSO 用户免「首次修改初始密码」：签 Token 时带 reset_initial_password（默认开）
        $this->assertTrue((bool) ($this->platform->lastIssueTokenBody['reset_initial_password'] ?? false));

        // 落地页
        $page = $this->get('/sso/landing?ticket='.$ticket);
        $page->assertOk()->assertSee('/sso/redeem', false)->assertSee('SOY_', false)->assertDontSee('plain-token');
        $this->assertSame('no-referrer', $page->headers->get('Referrer-Policy'));
        // 落地页允许被普惠智巡 iframe 嵌入（它的「进入」是 iframe），其余路由仍 SAMEORIGIN
        $this->assertFalse($page->headers->has('X-Frame-Options'));
        // 契约 §1.2：放行 snap1.diandianjfb.cn 与 snap.jdyclouds.com，再加落地页 origin
        $this->assertSame("frame-ancestors 'self' https://snap1.diandianjfb.cn https://snap.jdyclouds.com https://yh.test", $page->headers->get('Content-Security-Policy'));
        $page->assertSee('window.top', false);
        // 内嵌时在 iframe 内直接兑换；只有存储被禁才退到新窗口
        $page->assertSee('storageOk()', false);
        $page->assertSee('openInNewWindow', false);
        $this->assertSame('SAMEORIGIN', $this->get('/health')->headers->get('X-Frame-Options'));

        // 兑换一次 OK
        $r1 = $this->postJson('/sso/redeem', ['ticket' => $ticket]);
        $r1->assertOk()->assertJson(['ok' => true, 'user_id' => $uid, 'company_id' => 2, 'token' => "77|plain-token-{$uid}-2"]);
        // 二次兑换 410
        $this->postJson('/sso/redeem', ['ticket' => $ticket])->assertStatus(410)->assertJson(['code' => 'TICKET_INVALID']);
        // 密文已清
        $this->assertNull(BridgeTicket::query()->where('ticket', $ticket)->value('token_plain_enc'));
        // 非 JSON 415
        $this->post('/sso/redeem', ['ticket' => $ticket])->assertStatus(415);
    }

    public function test_replayed_assertion_is_rejected(): void
    {
        $uid = $this->platform->addUser('13800001234');
        $this->platform->addMember($uid, '13800001234');
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 'staff-1', 'jdy_user_id' => $uid, 'phone' => '13800001234', 'status' => 'active']);
        $a = $this->peerAssertion();
        $this->post('/sso/landing', ['assertion' => $a])->assertStatus(302);
        $this->post('/sso/landing', ['assertion' => $a])->assertStatus(401)->assertSee('ASSERTION_REPLAYED');
    }

    public function test_expired_bad_signature_wrong_aud_and_long_lifetime(): void
    {
        $this->post('/sso/landing', ['assertion' => $this->peerAssertion(['iat' => time() - 400, 'exp' => time() - 100])])
            ->assertStatus(401)->assertSee('ASSERTION_EXPIRED');
        $this->post('/sso/landing', ['assertion' => $this->peerAssertion([], 'wrong-secret')])
            ->assertStatus(401)->assertSee('ASSERTION_BAD_SIGNATURE');
        $this->post('/sso/landing', ['assertion' => $this->peerAssertion(['aud' => 'jdy'])])
            ->assertStatus(401)->assertSee('ASSERTION_AUD_MISMATCH');
        $this->post('/sso/landing', ['assertion' => $this->peerAssertion(['iss' => 'someone'])])
            ->assertStatus(401)->assertSee('ASSERTION_ISS_MISMATCH');
        $this->post('/sso/landing', ['assertion' => $this->peerAssertion(['iat' => time() - 600, 'exp' => time() + 60])])
            ->assertStatus(401)->assertSee('ASSERTION_LIFETIME_TOO_LONG');
        $this->post('/sso/landing', ['assertion' => 'not.a.jwt'])->assertStatus(401);
        $this->post('/sso/landing', [])->assertStatus(400);
        $this->get('/sso/landing')->assertStatus(400);
    }

    public function test_auto_provision_creates_member_with_role_map(): void
    {
        // 手机号在津点云不存在 → 自动建号入企业，ADMIN → admin，挂根部门
        $res = $this->post('/sso/landing', ['assertion' => $this->peerAssertion(['level' => 'OWNER'])]);
        $res->assertStatus(302);
        $create = $this->platform->callsTo('POST', '#^/api/v1/org/members$#');
        $this->assertCount(1, $create);
        $this->assertSame('13800001234', $create[0]['body']['mobile']);
        $this->assertSame('admin', $create[0]['body']['permission_level'], 'OWNER 默认也只映射到 admin（不自动给超管）');
        $this->assertSame(100, $create[0]['body']['dept_id']);
        $this->assertSame('10', $create[0]['headers']['X-User-Id'][0]);
        $this->assertSame('李四', $create[0]['body']['display_name']);
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 'staff-1', 'identity' => 'admin', 'status' => 'active']);
    }

    public function test_auto_provision_off_returns_account_not_found(): void
    {
        config(['bridge.auto_provision' => false]);
        $this->post('/sso/landing', ['assertion' => $this->peerAssertion()])->assertStatus(403)->assertSee('ACCOUNT_NOT_FOUND');
        $this->platform->addUser('13800001234', null);
        $this->post('/sso/landing', ['assertion' => $this->peerAssertion()])->assertStatus(403)->assertSee('NOT_MEMBER');
        $this->assertCount(0, $this->platform->callsTo('POST', '#^/api/v1/org/members$#'));
    }

    public function test_frozen_member_and_unknown_company(): void
    {
        $uid = $this->platform->addUser('13800001234', 'frozen');
        $this->platform->addMember($uid, '13800001234');
        $this->post('/sso/landing', ['assertion' => $this->peerAssertion()])->assertStatus(403)->assertSee('MEMBER_FROZEN');
        // 999 不在自动绑定白名单里：按「未绑定」回，不透露企业是否存在
        $this->post('/sso/landing', ['assertion' => $this->peerAssertion(['tenant' => '999'])])->assertStatus(404)->assertSee('TENANT_NOT_LINKED');
        $this->assertDatabaseMissing('bridge_tenant', ['yh_tenant' => '999']);
    }

    public function test_outbound_signs_assertion_for_peer(): void
    {
        BridgeTenant::query()->create(['yh_tenant' => 'partner-77', 'company_id' => 2, 'status' => 'active']);
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 'staff-9', 'yh_user_id' => 'u-9', 'jdy_user_id' => 55, 'status' => 'active', 'phone' => '13900009999']);
        $this->platform->me = ['user_id' => 55, 'company_id' => 2, 'username' => 'wangwu', 'mobile' => '13900009999', 'identity' => '企业成员'];
        $this->platform->addMember(55, '13900009999', 'admin', 100, '王五');

        $this->postJson('/sso/outbound')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer bad')->postJson('/sso/outbound')->assertStatus(401)->assertJson(['code' => 'UNAUTHENTICATED']);

        $res = $this->withHeader('Authorization', 'Bearer good-token')->postJson('/sso/outbound');
        $res->assertOk()->assertJson(['ok' => true]);
        $url = $res->json('url');
        $this->assertStringStartsWith('https://yh.test/partner/sso/landing#?systemCode=jdy2&assertion=', $url);
        parse_str(substr($url, strpos($url, '#?') + 2), $frag);
        $claims = app(AssertionCodec::class)->decode($frag['assertion'], 'test-outbound-secret-A');
        $this->assertSame('jdy2', $claims['iss']);
        $this->assertSame('yinhuan-bridge', $claims['aud']);
        $this->assertSame('partner-77', $claims['tenant']);
        $this->assertSame('13900009999', $claims['phone']);
        $this->assertSame('staff-9', $claims['staffId']);
        $this->assertSame('55', $claims['sub']);
        $this->assertSame('admin', $claims['identity']);
        $this->assertSame('ADMIN', $claims['level']);
        $this->assertSame('王五', $claims['name']);
        $this->assertSame('企业成员', $claims['identityName']);
        $this->assertLessThanOrEqual(60, $claims['exp'] - $claims['iat']);

        // redirect=1 → 302 到普惠智巡
        $this->withHeader('Authorization', 'Bearer good-token')->get('/sso/outbound?redirect=1')->assertStatus(302);
    }

    public function test_outbound_refuses_when_secret_not_configured(): void
    {
        config(['bridge.outbound_secret' => '']);
        $this->platform->me = ['user_id' => 55, 'company_id' => 2, 'username' => '王五', 'mobile' => '13900009999', 'identity' => 'admin'];
        $this->withHeader('Authorization', 'Bearer good-token')->postJson('/sso/outbound')
            ->assertStatus(503)->assertJson(['ok' => false, 'code' => 'BRIDGE_NOT_CONFIGURED']);
    }
}
