<?php

namespace Tests\Feature;

use App\Bridge\PeerHmac;
use App\Models\BridgeDeptMap;
use App\Models\BridgeMemberMap;
use App\Models\BridgeTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BridgeEventsTest extends TestCase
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

    /** 带 HMAC 头的调用（path 用公网路径 /bridge-api/...） */
    private function signed(string $method, string $path, array $body = [], array $over = []): TestResponse
    {
        $json = $body === [] ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // 审计 Z-095：同一个签名在时间窗内只认一次。用例里同一秒会连发内容相同的请求（测幂等），
        // 所以每次调用换一个时间戳，等价于对端「重新取时间戳重新签名」的合法重试
        $ts = (string) ($over['ts'] ?? time() - (self::$seq++ % 200));
        $nonce = $over['nonce'] ?? bin2hex(random_bytes(8));
        $sig = app(PeerHmac::class)->compute($method, '/bridge-api'.$path, '', $ts, $nonce, $json, $over['secret'] ?? 'test-inbound-secret-B');
        $headers = [
            'X-Bridge-System' => $over['system'] ?? 'yinhuan-bridge',
            'X-Bridge-Timestamp' => $ts,
            'X-Bridge-Nonce' => $nonce,
            'X-Bridge-Signature' => 'sha256='.$sig,
            'Accept' => 'application/json',
        ];
        if ($method === 'GET') {
            return $this->withHeaders($headers)->get($path);
        }

        return $this->call('POST', $path, [], [], [], $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']), $json);
    }

    private function event(string $kind, array $data, array $over = []): array
    {
        return array_replace([
            'eventId' => $over['eventId'] ?? 'evt-'.bin2hex(random_bytes(6)),
            'eventType' => $over['eventType'] ?? $kind,
            'kind' => $kind,
            'tenant' => '2',
            'occurredAt' => date('c'),
            'data' => $data,
        ], $over);
    }

    public function test_ping_requires_valid_hmac(): void
    {
        $this->getJson('/bridge/v1/ping')->assertStatus(401)->assertJson(['code' => 'HMAC_SYSTEM_MISMATCH']);
        $this->signed('GET', '/bridge/v1/ping', [], ['secret' => 'wrong'])->assertStatus(401)->assertJson(['code' => 'HMAC_BAD_SIGNATURE']);
        $this->signed('GET', '/bridge/v1/ping', [], ['ts' => time() - 1000])->assertStatus(401)->assertJson(['code' => 'HMAC_TIMESTAMP_SKEW']);
        $this->signed('GET', '/bridge/v1/ping', [], ['system' => 'other'])->assertStatus(401)->assertJson(['code' => 'HMAC_SYSTEM_MISMATCH']);
        $this->signed('GET', '/bridge/v1/ping')->assertOk()->assertJson(['ok' => true, 'system' => 'jdy2', 'peer' => 'yinhuan-bridge']);
    }

    public function test_tampered_body_is_rejected(): void
    {
        $body = $this->event('MEMBER', ['members' => []]);
        $json = json_encode($body);
        $ts = (string) time();
        $sig = app(PeerHmac::class)->compute('POST', '/bridge-api/bridge/v1/events', '', $ts, 'n1', $json, 'test-inbound-secret-B');
        $tampered = json_encode($body + ['extra' => 1]);
        $this->call('POST', '/bridge/v1/events', [], [], [], $this->transformHeadersToServerVars([
            'X-Bridge-System' => 'yinhuan-bridge', 'X-Bridge-Timestamp' => $ts, 'X-Bridge-Nonce' => 'n1', 'X-Bridge-Signature' => 'sha256='.$sig,
            'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $tampered)->assertStatus(401)->assertJson(['code' => 'HMAC_BAD_SIGNATURE']);
        $this->assertDatabaseCount('bridge_event', 0);
    }

    public function test_member_event_creates_member_and_is_idempotent(): void
    {
        $body = $this->event('MEMBER', ['members' => [[
            'staffId' => 's-1', 'userId' => 'u-1', 'name' => '赵六', 'phone' => '13700000001', 'deptId' => 'd-9', 'employeeNo' => 'E001', 'status' => 'ACTIVE', 'level' => 'MEMBER',
        ]]], ['eventId' => 'evt-1']);

        $res = $this->signed('POST', '/bridge/v1/events', $body);
        $res->assertOk()->assertJson(['ok' => true, 'eventId' => 'evt-1']);
        $ext = $res->json('externalIds');
        $this->assertArrayHasKey('s-1', $ext);
        $this->assertSame(9001, $ext['s-1']);
        $create = $this->platform->callsTo('POST', '#^/api/v1/org/members$#');
        $this->assertCount(1, $create);
        $this->assertSame('employee', $create[0]['body']['permission_level']);
        $this->assertSame(100, $create[0]['body']['dept_id'], '未知部门 d-9 → 挂根部门');
        $this->assertSame('E001', $create[0]['body']['employee_no']);
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 's-1', 'jdy_user_id' => 9001, 'jdy_iam_id' => 501, 'identity' => 'employee', 'status' => 'active']);
        $this->assertDatabaseHas('bridge_event', ['event_id' => 'evt-1', 'result' => 'ok', 'http_status' => 200, 'company_id' => 2]);

        // 同 eventId 重投：原样返回，不再调上游
        $n = count($this->platform->calls);
        $again = $this->signed('POST', '/bridge/v1/events', $body);
        $again->assertOk()->assertJson(['ok' => true, 'replayed' => true, 'externalIds' => ['s-1' => 9001]]);
        $this->assertCount($n, $this->platform->calls);

        // 第二个事件：改名 + 升级 ADMIN → PATCH
        $body2 = $this->event('MEMBER', ['members' => [[
            'staffId' => 's-1', 'userId' => 'u-1', 'name' => '赵六六', 'phone' => '13700000001', 'status' => 'ACTIVE', 'level' => 'ADMIN',
        ]]], ['eventId' => 'evt-2']);
        $this->signed('POST', '/bridge/v1/events', $body2)->assertOk()->assertJsonPath('stats.members_updated', 1);
        $patch = $this->platform->callsTo('PATCH', '#^/api/v1/org/members/501$#');
        $this->assertCount(1, $patch);
        $this->assertSame('admin', $patch[0]['body']['permission_level']);
        $this->assertSame('赵六六', $patch[0]['body']['display_name']);

        // 钉住身份后再降级 → 不改 permission_level
        BridgeMemberMap::query()->where('yh_staff_id', 's-1')->update(['pin_identity' => true]);
        $body3 = $this->event('MEMBER', ['members' => [[
            'staffId' => 's-1', 'userId' => 'u-1', 'name' => '赵六六', 'phone' => '13700000001', 'status' => 'ACTIVE', 'level' => 'MEMBER',
        ]]], ['eventId' => 'evt-3']);
        $this->signed('POST', '/bridge/v1/events', $body3)->assertOk()->assertJsonPath('stats.members_unchanged', 1);
        $this->assertCount(1, $this->platform->callsTo('PATCH', '#^/api/v1/org/members/501$#'));

        // 离职 → 移出企业
        $body4 = $this->event('MEMBER', ['members' => [[
            'staffId' => 's-1', 'userId' => 'u-1', 'phone' => '13700000001', 'status' => 'ENDED',
        ]]], ['eventId' => 'evt-4', 'eventType' => 'MemberEnded']);
        $this->signed('POST', '/bridge/v1/events', $body4)->assertOk()->assertJsonPath('stats.members_removed', 1);
        $this->assertCount(1, $this->platform->callsTo('DELETE', '#^/api/v1/org/members/501$#'));
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 's-1', 'status' => 'removed']);
    }

    public function test_partial_failure_returns_409_with_masked_phone(): void
    {
        $this->platform->quotaFor = 1;   // 第 2 个人配额 409
        $body = $this->event('MEMBER_FULL', ['members' => [
            ['staffId' => 's-a', 'userId' => 'u-a', 'name' => 'A', 'phone' => '13700000001', 'status' => 'ACTIVE', 'level' => 'ADMIN'],
            ['staffId' => 's-b', 'userId' => 'u-b', 'name' => 'B', 'phone' => '13700000002', 'status' => 'ACTIVE', 'level' => 'ADMIN'],
            ['staffId' => 's-c', 'userId' => null, 'name' => 'C', 'phone' => '13700000003', 'status' => 'ACTIVE'],
            ['staffId' => 's-d', 'userId' => 'u-d', 'name' => 'D', 'phone' => '123', 'status' => 'ACTIVE'],
        ]], ['eventId' => 'evt-p']);
        $res = $this->signed('POST', '/bridge/v1/events', $body);
        $res->assertStatus(409)->assertJson(['ok' => false, 'code' => 'PARTIAL_FAILED']);
        $failed = $res->json('failed');
        $this->assertCount(2, $failed);
        $this->assertSame('137****0002', $failed[0]['phone']);
        $this->assertStringNotContainsString('13700000002', json_encode($res->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(['s-a' => 9001], $res->json('externalIds'));
        $this->assertSame(1, $res->json('stats.members_skipped'));
        $this->assertDatabaseHas('bridge_event', ['event_id' => 'evt-p', 'result' => 'partial', 'http_status' => 409]);
        // 重投同一 eventId：返回缓存的 409（对方人工重试时应换 eventId 或先修配额）
        $this->signed('POST', '/bridge/v1/events', $body)->assertStatus(409)->assertJson(['replayed' => true]);
    }

    public function test_dept_tree_syncs_and_merges_single_top_into_root(): void
    {
        $tree = ['depts' => [
            ['id' => 'r', 'parentId' => null, 'name' => '某机构', 'sort' => 0],
            ['id' => 'a', 'parentId' => 'r', 'name' => '运营部', 'sort' => 1],
            ['id' => 'b', 'parentId' => 'a', 'name' => '运营一组', 'sort' => 1],
            ['id' => 'c', 'parentId' => 'r', 'name' => '技术部', 'sort' => 2],
        ]];
        $res = $this->signed('POST', '/bridge/v1/events', $this->event('DEPT_TREE', $tree, ['eventId' => 'evt-d1']));
        $res->assertOk()->assertJsonPath('stats.depts_created', 3);
        $ids = $res->json('deptIds');
        $this->assertSame(100, $ids['r'], '唯一顶层合并到企业根部门');
        $this->assertSame($ids['a'], $this->platform->depts[$ids['b']]['parent_id']);
        $this->assertSame(100, $this->platform->depts[$ids['c']]['parent_id']);

        // 改名 + 移动 + 删除
        $tree2 = ['depts' => [
            ['id' => 'r', 'parentId' => null, 'name' => '某机构'],
            ['id' => 'a', 'parentId' => 'r', 'name' => '运营中心', 'sort' => 1],
            ['id' => 'b', 'parentId' => 'r', 'name' => '运营一组', 'sort' => 1],
        ]];
        $res2 = $this->signed('POST', '/bridge/v1/events', $this->event('DEPT_TREE', $tree2, ['eventId' => 'evt-d2']));
        $res2->assertOk();
        $this->assertSame('运营中心', $this->platform->depts[$ids['a']]['name']);
        $this->assertSame(100, $this->platform->depts[$ids['b']]['parent_id']);
        $this->assertArrayNotHasKey($ids['c'], $this->platform->depts, '技术部被删');
        $this->assertSame(1, $res2->json('stats.depts_deleted'));
        $this->assertDatabaseMissing('bridge_dept_map', ['yh_dept_id' => 'c']);

        // 成员挂到映射过的部门
        $m = $this->event('MEMBER', ['members' => [['staffId' => 's-1', 'userId' => 'u-1', 'name' => 'X', 'phone' => '13700000001', 'deptId' => 'b', 'status' => 'ACTIVE']]], ['eventId' => 'evt-d3']);
        $this->signed('POST', '/bridge/v1/events', $m)->assertOk();
        $create = $this->platform->callsTo('POST', '#^/api/v1/org/members$#');
        $this->assertSame($ids['b'], $create[0]['body']['dept_id']);

        // 有成员的部门被删 → orphan，不报错
        $tree3 = ['depts' => [['id' => 'r', 'parentId' => null, 'name' => '某机构'], ['id' => 'a', 'parentId' => 'r', 'name' => '运营中心']]];
        $res3 = $this->signed('POST', '/bridge/v1/events', $this->event('DEPT_TREE', $tree3, ['eventId' => 'evt-d4']));
        $res3->assertOk()->assertJsonPath('stats.depts_orphaned', 1);
        $this->assertDatabaseHas('bridge_dept_map', ['yh_dept_id' => 'b', 'status' => 'orphan']);
    }

    public function test_reconcile_prunes_missing_members_but_never_creator(): void
    {
        BridgeTenant::query()->create(['yh_tenant' => '2', 'company_id' => 2, 'status' => 'active', 'operator_user_id' => 10]);
        $creator = $this->platform->addUser('13800000010', 'active', 10);
        $this->platform->addMember($creator, '13800000010', 'super_admin', 100, '老板', true);
        $gone = $this->platform->addUser('13700000009');
        $goneIam = $this->platform->addMember($gone, '13700000009', 'employee');
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 's-gone', 'phone' => '13700000009', 'jdy_user_id' => $gone, 'jdy_iam_id' => $goneIam, 'status' => 'active']);
        BridgeMemberMap::query()->create(['company_id' => 2, 'yh_staff_id' => 's-boss', 'phone' => '13800000010', 'jdy_user_id' => 10, 'status' => 'active']);

        $body = $this->event('RECONCILE', [
            'depts' => [['id' => 'r', 'parentId' => null, 'name' => '机构']],
            'members' => [['staffId' => 's-new', 'userId' => 'u-n', 'name' => '新人', 'phone' => '13700000011', 'status' => 'ACTIVE', 'level' => 'MEMBER']],
        ], ['eventId' => 'evt-r1']);
        $res = $this->signed('POST', '/bridge/v1/events', $body);
        $res->assertOk();
        $this->assertSame(1, $res->json('stats.members_created'));
        $this->assertSame(1, $res->json('stats.members_removed'));
        $this->assertSame(1, $res->json('stats.members_skipped'), '创建者不被移出');
        $this->assertArrayNotHasKey($goneIam, $this->platform->members);
        $this->assertNotEmpty($res->json('warnings'));
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 's-gone', 'status' => 'removed']);
        $this->assertDatabaseHas('bridge_member_map', ['yh_staff_id' => 's-boss', 'status' => 'skipped']);
        $this->assertDatabaseHas('bridge_dept_map', ['yh_dept_id' => 'r', 'jdy_dept_id' => 100]);
    }

    public function test_unknown_kind_and_missing_event_id_and_unlinked_tenant(): void
    {
        $this->signed('POST', '/bridge/v1/events', ['kind' => 'MEMBER', 'tenant' => '2', 'data' => []])->assertStatus(422)->assertJson(['code' => 'EVENT_ID_MISSING']);
        $this->signed('POST', '/bridge/v1/events', $this->event('WHATEVER', [], ['eventId' => 'evt-x']))->assertStatus(422)->assertJson(['code' => 'UNKNOWN_KIND']);
        $this->signed('POST', '/bridge/v1/events', $this->event('MEMBER', ['members' => []], ['eventId' => 'evt-y', 'tenant' => 'abc']))->assertStatus(404)->assertJson(['code' => 'TENANT_NOT_LINKED']);
        $this->assertDatabaseHas('bridge_event', ['event_id' => 'evt-x', 'result' => 'error', 'http_status' => 422]);
        // 出错的事件换内容重投会重新处理
        $this->signed('POST', '/bridge/v1/events', $this->event('PING', [], ['eventId' => 'evt-x']))->assertOk();
    }

    public function test_admin_endpoints_require_internal_token(): void
    {
        $this->getJson('/admin/diff?company_id=2')->assertStatus(403);
        BridgeTenant::query()->create(['yh_tenant' => '2', 'company_id' => 2, 'status' => 'active']);
        $uid = $this->platform->addUser('13700000001');
        $this->platform->addMember($uid, '13700000001');
        BridgeDeptMap::query()->create(['company_id' => 2, 'yh_dept_id' => 'zz', 'jdy_dept_id' => 999, 'status' => 'active']);
        $res = $this->withHeader('X-Internal-Token', 'test-internal-token')->getJson('/admin/diff?company_id=2');
        $res->assertOk()->assertJsonPath('summary.jdy_members', 1)->assertJsonCount(1, 'members_only_in_jdy')->assertJsonCount(1, 'depts_only_in_bridge');
        $this->assertSame('137****0001', $res->json('members_only_in_jdy.0.phone'));
        $this->withHeader('X-Internal-Token', 'test-internal-token')->postJson('/admin/tenants', ['yh_tenant' => 'p-1', 'company_id' => 2])->assertOk();
        $this->assertDatabaseHas('bridge_tenant', ['yh_tenant' => 'p-1', 'company_id' => 2]);
    }

    public function test_health_does_not_leak_secrets(): void
    {
        // 审计 Z-158：匿名 /health 只回状态；开关和「密钥是否已配置」在 /admin/health（要内部口令）
        $res = $this->getJson('/health');
        $res->assertOk()->assertExactJson(['status' => 'ok']);
        $this->getJson('/admin/health')->assertStatus(403);
        $admin = $this->withHeader('X-Internal-Token', 'test-internal-token')->getJson('/admin/health');
        $admin->assertOk()->assertJson(['configured' => ['inbound_secret' => true, 'outbound_secret' => true, 'internal_token' => true], 'auto_link_tenant' => true]);
        $this->assertStringNotContainsString('test-inbound-secret', $admin->getContent());
    }
}
