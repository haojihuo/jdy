<?php

namespace Tests\Feature;

use App\Bridge\PeerHmac;
use App\Models\BridgeMemberMap;
use App\Models\BridgeTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 《对接契约 v1 / v1.1》逐条对齐：信封字段（snake_case）、单成员 data、REMOVED、TENANT_PROFILE、HMAC target 含查询串、
 * §4b 机构自助开通 match / search / bind / provision 与身份核验规则。
 */
class ContractV11Test extends TestCase
{
    use RefreshDatabase;

    private PlatformFake $platform;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // 这些用例沿用「数字 tenant 自动绑定企业 2」的联调模式；审计 Z-027 之后它默认关，并且只认白名单
        config(['bridge.auto_link_tenant' => true, 'bridge.auto_link_company_ids' => [2]]);
        $this->platform = new PlatformFake;
        $this->platform->install();
    }

    private function signed(string $method, string $path, array $body = [], string $query = ''): TestResponse
    {
        $json = $body === [] ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // 审计 Z-095：同一个签名在时间窗内只认一次。用例里同一秒会连发内容相同的请求（测幂等），
        // 所以每次调用换一个时间戳，等价于对端「重新取时间戳重新签名」的合法重试
        $ts = (string) (time() - (self::$seq++ % 200));
        $sig = app(PeerHmac::class)->compute($method, '/bridge-api'.$path, $query, $ts, '', $json, 'test-inbound-secret-B');
        $headers = ['X-Bridge-System' => 'yinhuan-bridge', 'X-Bridge-Timestamp' => $ts, 'X-Bridge-Signature' => 'sha256='.$sig, 'Accept' => 'application/json'];
        $uri = $query !== '' ? $path.'?'.$query : $path;
        if ($method === 'GET') {
            return $this->withHeaders($headers)->get($uri);
        }

        return $this->call('POST', $uri, [], [], [], $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']), $json);
    }

    /** 契约 §4.1 信封（snake_case，无 X-Bridge-Nonce） */
    private function envelope(string $type, string $kind, array $data, string $tenant = '2', ?string $id = null): array
    {
        return ['event_id' => $id ?? 'evt-'.bin2hex(random_bytes(6)), 'event_type' => $type, 'kind' => $kind, 'tenant' => $tenant,
            'occurred_at' => date('Y-m-d H:i:s'), 'contract' => '1.0', 'data' => $data,
            'roleMap' => ['OWNER' => 'admin', 'ADMIN' => 'admin', 'MEMBER' => 'employee']];
    }

    public function test_hmac_target_includes_query_string_and_ping_reports_contract(): void
    {
        // 签名串里的 target = path?query：带查询串按 path?query 签才能过，只按 path 签不过
        $this->signed('GET', '/bridge/v1/ping', [], 'tenant=P1&x=1')->assertOk()->assertJson(['ok' => true, 'contract' => '1.0']);
        $ts = (string) time();
        $sigPathOnly = app(PeerHmac::class)->compute('GET', '/bridge-api/bridge/v1/ping', '', $ts, '', '', 'test-inbound-secret-B');
        $this->withHeaders(['X-Bridge-System' => 'yinhuan-bridge', 'X-Bridge-Timestamp' => $ts, 'X-Bridge-Signature' => 'sha256='.$sigPathOnly])
            ->get('/bridge/v1/ping?tenant=P1')->assertStatus(401)->assertJson(['code' => 'HMAC_BAD_SIGNATURE']);
    }

    public function test_single_member_event_data_is_the_member_object(): void
    {
        $data = ['staffId' => 556, 'userId' => 3360, 'name' => '负责人', 'phone' => '13700000556', 'employeeNo' => null, 'position' => null,
            'deptId' => 10, 'isOwner' => true, 'status' => 'ACTIVE', 'level' => 'OWNER', 'version' => 3, 'updatedAt' => '2026-10-27 10:00:00'];
        $res = $this->signed('POST', '/bridge/v1/events', $this->envelope('MemberActivated', 'MEMBER', $data, '2', 'evt-single'));
        $res->assertOk()->assertJsonPath('externalIds.556', 9001);
        $create = $this->platform->callsTo('POST', '#^/api/v1/org/members$#');
        $this->assertCount(1, $create);
        $this->assertSame('admin', $create[0]['body']['permission_level'], 'OWNER → roleMap → admin（super_admin 门控关着）');
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => '556', 'yh_user_id' => '3360', 'jdy_user_id' => 9001, 'status' => 'active']);

        // 档案删除：data = {staffId, status: REMOVED, name, phone}，没有 userId 也要下线
        $res2 = $this->signed('POST', '/bridge/v1/events', $this->envelope('MemberProfileChanged', 'MEMBER', ['staffId' => 556, 'status' => 'REMOVED', 'name' => '负责人', 'phone' => '13700000556'], '2', 'evt-removed'));
        $res2->assertOk()->assertJsonPath('stats.members_removed', 1);
        $this->assertCount(1, $this->platform->callsTo('DELETE', '#^/api/v1/org/members/501$#'));
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => '556', 'status' => 'removed']);
    }

    public function test_tenant_profile_event_archives_profile_and_renames_company(): void
    {
        $profile = ['partnerNo' => 'P20261027XXXX', 'name' => '普惠智巡对接测试机构', 'shortName' => '普惠', 'logoUrl' => null, 'intro' => '',
            'subjectType' => 'COMPANY', 'industryName' => '安全技术服务', 'certificationStatus' => 'APPROVED', 'certType' => 'BUSINESS_LICENSE',
            'unifiedCreditCode' => '91110000MA01ABCD2X', 'legalPerson' => '张三', 'certifiedAt' => '2026-10-27 10:00:00', 'status' => 'ACTIVE', 'updatedAt' => '2026-10-27 10:00:00'];
        $this->signed('POST', '/bridge/v1/events', $this->envelope('TenantProfileChanged', 'TENANT_PROFILE', $profile, '2', 'evt-profile'))
            ->assertOk()->assertJson(['ok' => true, 'kind' => 'TENANT_PROFILE', 'companyRenamed' => true, 'profile' => ['certified' => true]]);
        $this->assertDatabaseHas('bridge_tenant', ['yh_tenant' => '2', 'company_id' => 2, 'partner_name' => '普惠智巡对接测试机构', 'certification_status' => 'APPROVED', 'credit_code' => '91110000MA01ABCD2X']);
        $put = $this->platform->callsTo('PUT', '#^/api/v1/companies/2$#');
        $this->assertCount(1, $put);
        $this->assertSame('普惠智巡对接测试机构', $put[0]['body']['name']);
        $this->assertSame('普惠智巡对接测试机构', $this->platform->companies[2]['name']);

        // 驳回：信用代码清空、企业名没变就不再 PUT
        $rejected = ['certificationStatus' => 'REJECTED', 'unifiedCreditCode' => '', 'name' => '普惠智巡对接测试机构'] + $profile;
        $this->signed('POST', '/bridge/v1/events', $this->envelope('TenantProfileChanged', 'TENANT_PROFILE', $rejected, '2', 'evt-profile-2'))
            ->assertOk()->assertJson(['companyRenamed' => false]);
        $this->assertDatabaseHas('bridge_tenant', ['yh_tenant' => '2', 'certification_status' => 'REJECTED', 'credit_code' => null]);
        $this->assertCount(1, $this->platform->callsTo('PUT', '#^/api/v1/companies/2$#'));
    }

    // ------------------------------------------------------------------ §4b

    public function test_match_links_when_exactly_one_company_passes_identity_check(): void
    {
        // 企业 2「无限测试企业」：ownerPhone 是超管 → 过；另一家同名企业没有成员 → 不过
        $this->platform->addUser('13800000001', 'active', 10);
        $this->platform->addMember(10, '13800000001', 'super_admin', 100, '创建者', true);
        $this->platform->addCompany('无限测试企业');

        $body = ['tenant' => 'P2026A', 'partnerName' => ' 无限测试企业 ', 'creditCode' => '', 'ownerPhone' => '13800000001'];
        $this->signed('POST', '/bridge/v1/tenants/match', $body)->assertOk()
            ->assertJson(['matched' => true, 'company' => ['id' => '2', 'name' => '无限测试企业', 'certified' => false], 'verifiedBy' => 'OWNER_PHONE']);
        $this->assertDatabaseHas('bridge_tenant', ['yh_tenant' => 'P2026A', 'company_id' => 2, 'linked_by' => 'match', 'partner_name' => '无限测试企业']);

        // 同一 tenant 再 match → 409 TENANT_ALREADY_BOUND + company
        $this->signed('POST', '/bridge/v1/tenants/match', $body)->assertStatus(409)
            ->assertJson(['code' => 'TENANT_ALREADY_BOUND', 'company' => ['id' => '2']]);

        // 另一个机构、只凭名字相同 → matched=false, candidates=同名数
        $this->signed('POST', '/bridge/v1/tenants/match', ['tenant' => 'P2026B', 'partnerName' => '无限测试企业', 'ownerPhone' => '13900000000'])
            ->assertOk()->assertJson(['matched' => false, 'candidates' => 2]);
        $this->assertDatabaseMissing('bridge_tenant', ['yh_tenant' => 'P2026B']);
    }

    public function test_match_by_credit_code_requires_certified_company(): void
    {
        $certified = $this->platform->addCompany('认证机构', '91110000MA01ABCD2X');
        $this->platform->addCompany('认证机构'); // 同名未认证
        $this->signed('POST', '/bridge/v1/tenants/match', ['tenant' => 'P2026C', 'partnerName' => '认证机构', 'creditCode' => '91110000ma01abcd2x', 'ownerPhone' => '13900000000'])
            ->assertOk()->assertJson(['matched' => true, 'company' => ['id' => (string) $certified, 'certified' => true], 'verifiedBy' => 'CREDIT_CODE']);
        $this->assertDatabaseHas('bridge_tenant', ['yh_tenant' => 'P2026C', 'company_id' => $certified, 'credit_code' => '91110000MA01ABCD2X']);
    }

    public function test_search_marks_bindable_and_already_bound(): void
    {
        $this->platform->addUser('13800000001', 'active', 10);
        $this->platform->addMember(10, '13800000001', 'super_admin', 100, '创建者', true);
        $this->platform->addMember(11, '13800000002', 'employee', 100, '员工');
        $other = $this->platform->addCompany('无限测试企业有限公司');
        BridgeTenant::query()->create(['yh_tenant' => 'P-OTHER', 'company_id' => $other, 'status' => 'active']);

        $res = $this->signed('POST', '/bridge/v1/tenants/search', ['tenant' => 'P2026D', 'keyword' => '无限测试', 'partnerName' => '无限测试企业', 'ownerPhone' => '13800000001', 'limit' => 10]);
        $res->assertOk();
        $list = collect($res->json('list'))->keyBy('id');
        $this->assertTrue($list['2']['bindable']);
        $this->assertSame('', $list['2']['reason']);
        $this->assertSame('138****0001', $list['2']['ownerPhoneMasked']);
        $this->assertSame(2, $list['2']['memberCount']);
        $this->assertFalse($list[(string) $other]['bindable']);
        $this->assertSame('ALREADY_BOUND', $list[(string) $other]['reason']);

        // 员工手机号不算负责人 → IDENTITY_MISMATCH
        $res2 = $this->signed('POST', '/bridge/v1/tenants/search', ['tenant' => 'P2026D', 'keyword' => '', 'partnerName' => '无限测试企业', 'ownerPhone' => '13800000002']);
        $this->assertSame('IDENTITY_MISMATCH', collect($res2->json('list'))->keyBy('id')['2']['reason']);
    }

    public function test_bind_reverifies_identity_and_is_idempotent(): void
    {
        $this->platform->addUser('13800000001', 'active', 10);
        $this->platform->addMember(10, '13800000001', 'super_admin', 100, '创建者', true);

        $bad = ['tenant' => 'P2026E', 'companyId' => '2', 'partnerName' => '无限测试企业', 'creditCode' => '', 'ownerPhone' => '13900009999', 'operatorPhone' => '13700000000'];
        $this->signed('POST', '/bridge/v1/tenants/bind', $bad)->assertStatus(409)->assertJson(['code' => 'IDENTITY_MISMATCH']);
        $this->assertDatabaseMissing('bridge_tenant', ['yh_tenant' => 'P2026E']);

        $this->signed('POST', '/bridge/v1/tenants/bind', ['companyId' => 999] + $bad)->assertStatus(404)->assertJson(['code' => 'COMPANY_NOT_FOUND']);

        $good = ['ownerPhone' => '13800000001'] + $bad;
        $this->signed('POST', '/bridge/v1/tenants/bind', $good)->assertOk()->assertJson(['companyId' => '2', 'name' => '无限测试企业']);
        $this->assertDatabaseHas('bridge_tenant', ['yh_tenant' => 'P2026E', 'company_id' => 2, 'linked_by' => 'bind', 'linked_by_phone' => '13700000000']);
        // 幂等
        $this->signed('POST', '/bridge/v1/tenants/bind', $good)->assertOk()->assertJson(['companyId' => '2']);
        // 别的机构再绑同一家 → COMPANY_ALREADY_BOUND
        $this->signed('POST', '/bridge/v1/tenants/bind', ['tenant' => 'P2026F'] + $good)->assertStatus(409)->assertJson(['code' => 'COMPANY_ALREADY_BOUND']);
        // 同一机构绑另一家 → TENANT_ALREADY_BOUND
        $other = $this->platform->addCompany('别的企业');
        $this->signed('POST', '/bridge/v1/tenants/bind', ['companyId' => (string) $other, 'partnerName' => '别的企业'] + $good)->assertStatus(409)->assertJson(['code' => 'TENANT_ALREADY_BOUND']);
    }

    public function test_provision_creates_company_and_is_idempotent(): void
    {
        $body = ['tenant' => 'P20261028ABCD', 'partnerName' => '新机构', 'creditCode' => '', 'legalPerson' => '', 'certified' => false,
            'owner' => ['phone' => '13600000001', 'name' => '负责人'], 'operator' => ['phone' => '13600000002', 'name' => '管理员']];
        $res = $this->signed('POST', '/bridge/v1/tenants/provision', $body);
        $res->assertOk()->assertJson(['accountCreated' => true, 'companyCreated' => true]);
        $cid = (int) $res->json('companyId');
        $this->assertGreaterThan(0, $cid);
        $this->assertSame('YH-P20261028ABCD', $this->platform->lastProvisionBody['company_code']);
        $this->assertSame('新机构', $this->platform->lastProvisionBody['company_name']);
        $this->assertArrayNotHasKey('plan_id', $this->platform->lastProvisionBody, '默认不指定套餐');
        $this->assertDatabaseHas('bridge_tenant', ['yh_tenant' => 'P20261028ABCD', 'company_id' => $cid, 'linked_by' => 'provision', 'linked_by_phone' => '13600000002', 'operator_user_id' => 9001]);

        // 重复 provision → 409 TENANT_ALREADY_BOUND，带 company
        $this->signed('POST', '/bridge/v1/tenants/provision', $body)->assertStatus(409)->assertJson(['code' => 'TENANT_ALREADY_BOUND', 'company' => ['id' => (string) $cid]]);

        // owner 手机号非法 → 400 VALIDATION
        $this->signed('POST', '/bridge/v1/tenants/provision', ['tenant' => 'P-X', 'owner' => ['phone' => '123']] + $body)->assertStatus(400)->assertJson(['code' => 'VALIDATION']);
    }

    public function test_landing_uses_staff_claim_not_sub_for_member_map(): void
    {
        $this->platform->addUser('13700000777', 'active', 77);
        $this->platform->addMember(77, '13700000777', 'employee', 100, '王七');
        // 审计 Z-028：组织同步先落了以 staff 为键的映射，SSO 才能登录这个已有账号
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => '11', 'jdy_user_id' => 77, 'phone' => '13700000777', 'status' => 'active']);
        $codec = app(\App\Bridge\AssertionCodec::class);
        $jwt = $codec->sign(['iss' => 'yinhuan-bridge', 'aud' => 'jdy2', 'sub' => '2', 'phone' => '13700000777', 'name' => '王七', 'tenant' => '2',
            'level' => 'MEMBER', 'role' => 'employee', 'contract' => '1.0', 'staff' => 11, 'dept' => 10], 'test-inbound-secret-B');
        $this->post('/sso/landing', ['assertion' => $jwt, 'systemCode' => 'yinhuan-bridge'])->assertStatus(302);
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => '11', 'yh_user_id' => '2', 'jdy_user_id' => 77]);
        $this->assertDatabaseMissing('bridge_member_map', ['yh_staff_id' => '2']);
        $this->assertSame(1, BridgeMemberMap::query()->count());
    }
}
