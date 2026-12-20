<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\CustopsBridgeController;
use App\Http\Middleware\InjectOpsStaffMenu;
use App\Http\Middleware\Jdy2OpsPerm;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Http\Middleware\Jdy2PlatformRouteGuard;
use App\Providers\Jdy2AdminMenuServiceProvider;
use App\Providers\Jdy2OpsServiceProvider;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2OpsMenuFilter;
use App\Support\Jdy2\OpsStaff;
use App\Support\Jdy2\OpsStepUp;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 平台后台 Y1：网关 ops.perm（Jdy2OpsPerm）三档、2FA 凭证、/api/v1/ops/* 转发、「员工与角色」菜单与 F5 菜单过滤（overlay 新增文件）。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2OpsPermGatewayTest
 * Http::fake 假装 users / company / ops-service，不连任何真服务。
 */
class Jdy2OpsPermGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|ops-test', 'Accept' => 'application/json'];

    private const GW_TOKEN = 'ops-gw-test-token-0001';

    private const SECRET = 'ops-verify-test-secret-0000000000000001';

    /** @var list<ClientRequest> 发给 ops-service 业务接口的请求（不含 resolve） */
    private array $opsCalls = [];

    private int $resolveCalls = 0;

    /** resolve 的 data：null = 连不上 */
    private ?array $staff = null;

    /** ops-service 业务接口的假响应：null = 连不上 */
    private ?array $opsReply = ['status' => 200, 'body' => ['code' => 'OK', 'message' => 'ok', 'data' => ['items' => []]]];

    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_ops.url' => 'http://ops.stub',
            'jdy2_ops.gateway_token' => self::GW_TOKEN,
            'jdy2_ops.verify_secret' => self::SECRET,
            'jdy2_ops.enforce' => 'shadow',
            'jdy2_ops.stepup_enforce' => 'shadow',
            'jdy2_ops.cache_ttl' => 0,
            'jdy2_ops.ui_enabled' => true,
        ]);
        $this->staff = self::staffData(['ops:system:staff:view']);
    }

    /** @param list<string> $perms */
    private static function staffData(array $perms, array $over = []): array
    {
        return $over + [
            'is_staff' => true, 'active' => true, 'staff_id' => 7, 'name' => '张三', 'is_super' => false, 'perms' => $perms,
            'scopes' => ['customer' => ['type' => 'companies', 'ids' => [3, 4], 'expires_at' => null]], 'totp_enabled' => true, 'menu_all' => false,
            'menu_keys' => ['platform-manage_sys-staff'], 'governed_menus' => ['platform-manage_sys-staff', 'platform-manage_billing-plans'],
            'stepup_perms' => ['ops:system:role:approve', 'ops:system:role:edit'],
        ];
    }

    private function fakeDownstream(int $companyId = 1, string $identity = '企业超级管理员', bool $platform = true): void
    {
        $this->flushHeaders(); // withHeaders() 在同一个测试里会一直带着
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->opsCalls = [];
        $this->resolveCalls = 0;
        Http::fake(function (ClientRequest $request) use ($companyId, $identity, $platform) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => $companyId, 'username' => 'u', 'nickname' => '张三', 'identity' => $identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                $level = $identity === '企业超级管理员' ? 'super_admin' : ($identity === '管理员' ? 'admin' : 'employee');

                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'ops.stub') && str_contains($url, '/internal/ops/staff/resolve')) {
                $this->resolveCalls++;
                if ($request->header('X-Ops-Gateway-Token') !== [self::GW_TOKEN]) {
                    return Http::response(['code' => 'OPS_GATEWAY_ONLY'], 403);
                }

                return $this->staff === null ? Http::failedConnection('cURL error 7') : Http::response(['code' => 'OK', 'data' => $this->staff], 200);
            }
            if (str_contains($url, 'ops.stub')) {
                $this->opsCalls[] = $request;
                if ($this->opsReply === null) {
                    return Http::failedConnection('cURL error 7: Failed to connect');
                }

                return Http::response($this->opsReply['body'], $this->opsReply['status'], ['Set-Cookie' => 'leak=1']);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private static function token(int $sid, int $uid, ?int $iat = null, int $ttl = 300, string $secret = self::SECRET): string
    {
        $iat ??= time();
        $p = rtrim(strtr(base64_encode((string) json_encode(['sid' => $sid, 'uid' => $uid, 'iat' => $iat, 'exp' => $iat + $ttl, 'jti' => 'j1'])), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', 'ovt1.'.$p, $secret, true)), '+/', '-_'), '=');

        return 'ovt1.'.$p.'.'.$sig;
    }

    // ------------------------------------------------------------------ 纯函数

    public function test_lookup_table_and_unmapped(): void
    {
        $this->assertSame(['@self', false], Jdy2OpsPerm::lookup('ops/me', true));
        $this->assertSame(['@self', false], Jdy2OpsPerm::lookup('ops/2fa/verify', false));
        $this->assertSame(['ops:system:staff:view', false], Jdy2OpsPerm::lookup('ops/staff/3', true));
        $this->assertSame(['ops:system:role:approve', true], Jdy2OpsPerm::lookup('ops/roles/changes/12/approve', false));
        $this->assertSame(['ops:system:role:edit', true], Jdy2OpsPerm::lookup('ops/roles', false));
        $this->assertSame(['ops:system:role:edit', true], Jdy2OpsPerm::lookup('ops/staff/4/roles', false));
        $this->assertSame(['ops:system:staff:edit', false], Jdy2OpsPerm::lookup('ops/staff/4/disable', false));
        $this->assertSame([Jdy2OpsPerm::UNMAPPED, false], Jdy2OpsPerm::lookup('platform/zz-not-registered', true));
        $this->assertSame([null, false], Jdy2OpsPerm::lookup('forms/1', true), '业务接口不归 ops.perm 管');
        // R18 / RT1 补测：资金审核岗的成员只有能批退款的人能改（过渡角色不能把自己加进去批提现）；别的岗位照旧
        $this->assertSame(['ops:finance:refund:approve', false], Jdy2OpsPerm::lookup('partner/admin/flow/review-posts/PARTNER_REVIEW', false));
        $this->assertSame(['ops:finance:refund:approve', false], Jdy2OpsPerm::lookup('partner/admin/flow/review-posts/partner_review/', false));
        $this->assertSame(['ops:partner:flow:edit', false], Jdy2OpsPerm::lookup('partner/admin/flow/review-posts/CERT_REVIEW', false));
        $this->assertSame(['ops:partner:flow:edit', false], Jdy2OpsPerm::lookup('partner/admin/flow/review-posts/PARTNER_REVIEW_X', false));
        $this->assertSame(['ops:partner:flow:view', false], Jdy2OpsPerm::lookup('partner/admin/flow/review-posts/PARTNER_REVIEW', true));
        $this->assertSame(['ops:finance:refund:approve', false], Jdy2OpsPerm::lookup('billing/admin/refunds/9/approve', false));
        $this->assertSame(['ops:finance:transfer:approve', false], Jdy2OpsPerm::lookup('billing/admin/transfers/BT1/approve', false));

        $r = Request::create('/api/v1/zz/whatever');
        $r->attributes->set('jdy2_ops_rule_perm', 'ops:system:log:view');
        $this->assertSame(['ops:system:log:view', false], Jdy2OpsPerm::lookup('zz/whatever', true, $r), '守卫规则的 perm 兜底');
    }

    public function test_decide(): void
    {
        $this->assertSame('OPS_NOT_STAFF', Jdy2OpsPerm::decide(['is_staff' => false], 'ops:system:staff:view')[1]);
        $this->assertSame('OPS_STAFF_DISABLED', Jdy2OpsPerm::decide(['is_staff' => true, 'active' => false, 'inactive_reason' => 'left'], '@self')[1]);
        $this->assertNull(Jdy2OpsPerm::decide(self::staffData([]), '@self'));
        $this->assertNull(Jdy2OpsPerm::decide(self::staffData(['ops:system:staff:view']), 'ops:system:role:view|ops:system:staff:view'));
        $this->assertSame('OPS_FORBIDDEN', Jdy2OpsPerm::decide(self::staffData(['ops:system:staff:view']), 'ops:system:role:edit')[1]);
        $this->assertSame('OPS_FORBIDDEN', Jdy2OpsPerm::decide(self::staffData(['ops:system:staff:view']), Jdy2OpsPerm::UNMAPPED)[1]);
        $this->assertNull(Jdy2OpsPerm::decide(self::staffData([], ['is_super' => true]), Jdy2OpsPerm::UNMAPPED), '超管放行 unmapped');
    }

    public function test_step_up_token_check(): void
    {
        $now = time();
        $this->assertSame(['staff_id' => 7, 'user_id' => 5, 'exp' => $now + 300], OpsStepUp::check(self::SECRET, self::token(7, 5, $now), 5, $now));
        $this->assertNull(OpsStepUp::check(self::SECRET, self::token(7, 6, $now), 5, $now), '不是本人');
        $this->assertNull(OpsStepUp::check(self::SECRET, self::token(7, 5, $now - 400), 5, $now), '过期');
        $this->assertNull(OpsStepUp::check(self::SECRET, self::token(7, 5, $now, 600), 5, $now), 'ttl > 300');
        $this->assertNull(OpsStepUp::check(self::SECRET, self::token(7, 5, $now, 300, 'other-secret'), 5, $now), '签名不对');
        $this->assertNull(OpsStepUp::check('', self::token(7, 5, $now), 5, $now), '没配密钥');
        $this->assertNull(OpsStepUp::check(self::SECRET, 'ovt1.x', 5, $now));
    }

    public function test_same_staff_helper(): void
    {
        $path = sys_get_temp_dir().'/jdy2-ops-map-'.getmypid().'.json';
        file_put_contents($path, json_encode(['v' => 1, 'users' => ['5' => 7, '6' => 7, '8' => 9]]));
        config(['jdy2_ops.staff_map' => $path]);
        OpsStaff::flush();
        try {
            $this->assertSame(7, OpsStaff::staffOf(5));
            $this->assertTrue(OpsStaff::sameStaff(5, 6), '同一员工的两个账号');
            $this->assertFalse(OpsStaff::sameStaff(5, 8));
            $this->assertTrue(OpsStaff::sameStaff(3, 3), 'user_id 相同总是同一人');
            $this->assertFalse(OpsStaff::sameStaff(3, 4), '没登记的退回 user_id 比较');
        } finally {
            @unlink($path);
            OpsStaff::flush();
        }
    }

    // ------------------------------------------------------------------ 三档

    public function test_off_mode_skips_staff_lookup(): void
    {
        config(['jdy2_ops.enforce' => 'off']);
        $this->staff = self::staffData([], ['is_staff' => false]);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff')->assertOk();
        $this->assertCount(1, $this->opsCalls);
        $this->assertSame(0, $this->resolveCalls, 'off 不问 ops-service');
    }

    public function test_shadow_mode_logs_only(): void
    {
        $this->staff = self::staffData([], ['is_staff' => false]);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff')->assertOk();
        $this->assertCount(1, $this->opsCalls);
        $this->assertSame(1, $this->resolveCalls);

        $this->staff = null; // ops-service 不通：shadow 照样放行
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/zz-not-registered')->assertStatus(404);
    }

    public function test_on_mode_denies(): void
    {
        config(['jdy2_ops.enforce' => 'on']);
        $this->staff = self::staffData([], ['is_staff' => false]);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff')->assertStatus(403)->assertJsonPath('code', 'OPS_NOT_STAFF');
        $this->assertCount(0, $this->opsCalls);

        $this->staff = self::staffData(['ops:system:staff:view'], ['active' => false, 'inactive_reason' => 'disabled']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff')->assertStatus(403)->assertJsonPath('code', 'OPS_STAFF_DISABLED');

        $this->staff = self::staffData(['ops:system:role:view']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff')->assertStatus(403)->assertJsonPath('code', 'OPS_FORBIDDEN')
            ->assertJsonPath('data.perm', 'ops:system:staff:view');
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/roles')->assertOk();

        $this->staff = null;
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff')->assertStatus(503)->assertJsonPath('code', 'OPS_UNAVAILABLE');
        $this->assertCount(0, $this->opsCalls);
    }

    public function test_on_mode_allows_and_self_route(): void
    {
        config(['jdy2_ops.enforce' => 'on']);
        $this->staff = self::staffData(['ops:system:staff:view']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff?page=2')->assertOk();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/me')->assertOk();
        $this->assertCount(2, $this->opsCalls);
        $this->assertSame(2, $this->resolveCalls, '每个请求问一次（cache_ttl=0）');
    }

    public function test_non_platform_company_untouched(): void
    {
        config(['jdy2_ops.enforce' => 'on']);
        $this->fakeDownstream(12, '企业超级管理员', false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff')->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ONLY');
        $this->assertSame(0, $this->resolveCalls, '别的企业不问 ops-service');
    }

    // ------------------------------------------------------------------ 2FA 凭证

    public function test_step_up_always_rows_in_every_mode(): void
    {
        foreach (['off', 'shadow', 'on'] as $mode) {
            config(['jdy2_ops.enforce' => $mode]);
            $this->staff = self::staffData(['ops:system:role:edit'], ['totp_enabled' => false]);
            $this->fakeDownstream();
            $r = $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/roles', ['name' => 'x', 'permissions' => []])->assertStatus(428)
                ->assertJsonPath('code', 'OPS_STEP_UP_REQUIRED')->assertJsonPath('data.perm', 'ops:system:role:edit');
            $this->assertSame($mode === 'off' ? null : false, $r->json('data.totp_enabled'), $mode);
            $this->assertCount(0, $this->opsCalls, $mode);

            $this->fakeDownstream();
            $this->withHeaders(self::AUTH + ['X-Ops-Verify-Token' => self::token(7, 5)])->postJson('/api/v1/ops/roles', ['name' => 'x', 'permissions' => []])->assertOk();
            $this->assertCount(1, $this->opsCalls, $mode);
            $this->assertSame([self::token(7, 5)], $this->opsCalls[0]->header('X-Ops-Verify-Token'), '凭证透传给 ops-service 再验一次');
        }
    }

    public function test_step_up_token_must_be_own(): void
    {
        config(['jdy2_ops.enforce' => 'on']);
        $this->staff = self::staffData(['ops:system:role:edit']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH + ['X-Ops-Verify-Token' => self::token(7, 6)])->postJson('/api/v1/ops/roles', [])->assertStatus(428);
        $this->withHeaders(self::AUTH + ['X-Ops-Verify-Token' => self::token(8, 5)])->postJson('/api/v1/ops/roles', [])->assertStatus(428, '别的员工的凭证');
        $this->withHeaders(self::AUTH + ['X-Ops-Verify-Token' => self::token(7, 5, null, 300, 'forged')])->postJson('/api/v1/ops/roles', [])->assertStatus(428);
        $this->assertCount(0, $this->opsCalls);
    }

    public function test_step_up_emergency_off(): void
    {
        config(['jdy2_ops.stepup_enforce' => 'off']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/roles', [])->assertOk();

        config(['jdy2_ops.stepup_enforce' => 'on', 'jdy2_ops.verify_secret' => '']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/roles', [])->assertOk(); // 没配密钥：网关不拦（交给下游）
    }

    public function test_l3_rows_follow_stepup_switch(): void
    {
        config(['jdy2_ops_perm.stepup_perms' => ['ops:system:staff:edit']]);
        $this->staff = self::staffData(['ops:system:staff:edit'], ['stepup_perms' => ['ops:system:staff:edit']]);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/staff/4/disable', [])->assertOk(); // shadow：只记日志
        config(['jdy2_ops.stepup_enforce' => 'on']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/staff/4/disable', [])->assertStatus(428);
        $this->withHeaders(self::AUTH + ['X-Ops-Verify-Token' => self::token(7, 5)])->postJson('/api/v1/ops/staff/4/disable', [])->assertOk();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff/4')->assertOk(); // 读请求不要凭证
    }

    // ------------------------------------------------------------------ 转发

    public function test_bridge_rewrites_headers(): void
    {
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH + [
            'X-Company-Id' => '99', 'X-User-Id' => '99', 'X-Ops-Gateway-Token' => 'forged', 'X-Platform-Admin' => '0',
            'X-Ops-Verify-Token' => 'not a token',
        ])->getJson('/api/v1/ops/staff/3?x=1')->assertOk()->assertHeaderMissing('Set-Cookie');
        $req = $this->opsCalls[0];
        $this->assertSame('http://ops.stub/api/v1/ops/staff/3?x=1', $req->url());
        $this->assertSame([self::GW_TOKEN], $req->header('X-Ops-Gateway-Token'));
        $this->assertSame(['1'], $req->header('X-Company-Id'));
        $this->assertSame(['5'], $req->header('X-User-Id'));
        $this->assertSame(['super_admin'], $req->header('X-Company-Role'));
        $this->assertSame([rawurlencode('张三')], $req->header('X-User-Name'));
        $this->assertSame([], $req->header('X-Ops-Verify-Token'), '格式不对的凭证不透传');
        $this->assertSame([], $req->header('Authorization'));
    }

    public function test_bridge_errors(): void
    {
        $this->fakeDownstream();
        $this->opsReply = null;
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/me')->assertStatus(503)->assertJsonPath('code', 'OPS_UNAVAILABLE');
        $this->opsReply = ['status' => 403, 'body' => ['code' => 'OPS_GATEWAY_ONLY', 'message' => 'x']];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/me')->assertStatus(503);
        $this->opsReply = ['status' => 422, 'body' => ['code' => 'LAST_SUPER', 'message' => 'x']];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/me')->assertStatus(422)->assertJsonPath('code', 'LAST_SUPER');
        $this->opsReply = ['status' => 200, 'body' => ['code' => 'OK']];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff/..%2Fx')->assertStatus(400)->assertJsonPath('code', 'BAD_PATH'); // S13-1：最前面就拒绝
        config(['jdy2_guard.path_hygiene' => 'off']); // 关掉最前面那道，原来的守卫自己也要拒绝
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/staff/..%2Fx')->assertStatus(404);
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/nope')->assertStatus(404);
        config(['jdy2_ops.gateway_token' => '']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/me')->assertStatus(503);
    }

    public function test_bridge_platform_only(): void
    {
        $this->fakeDownstream(1, '企业成员', true);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/me')->assertStatus(403);
        $this->fakeDownstream(12, '企业超级管理员', false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/me')->assertStatus(403);
        $this->assertCount(0, $this->opsCalls);
        $this->flushHeaders();
        $this->getJson('/api/v1/ops/me')->assertStatus(401);
    }

    public function test_custops_bridge_gets_ops_headers(): void
    {
        config(['jdy2_custops.enabled' => true, 'jdy2_custops.url' => 'http://ops.stub', 'jdy2_custops.gateway_token' => 'cs-token']);
        $this->staff = self::staffData(['ops:customer:center:view']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH + ['X-Ops-Staff-Id' => '999', 'X-Ops-Verified' => '1', 'X-Ops-Verify-Token' => self::token(7, 5)])
            ->getJson('/api/v1/platform/customer-center/customers')->assertOk();
        $req = $this->opsCalls[0];
        $this->assertSame(['7'], $req->header('X-Ops-Staff-Id'));
        $this->assertSame(['1'], $req->header('X-Ops-Verified'));
        $this->assertSame(['customer' => ['type' => 'companies', 'ids' => [3, 4], 'expires_at' => null]], json_decode(base64_decode($req->header('X-Ops-Scope')[0]), true));
        $this->assertSame([self::token(7, 5)], $req->header('X-Ops-Verify-Token'), '网关验过的凭证才转');

        $this->fakeDownstream();
        $this->withHeaders(self::AUTH + ['X-Ops-Verify-Token' => self::token(7, 6)])->getJson('/api/v1/platform/customer-center/customers')->assertOk();
        $this->assertSame([], $this->opsCalls[0]->header('X-Ops-Verify-Token'), '无效凭证不转');
        $this->assertSame([], $this->opsCalls[0]->header('X-Ops-Verified'));
        $this->assertSame(['7'], $this->opsCalls[0]->header('X-Ops-Staff-Id'));

        config(['jdy2_ops.enforce' => 'off']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH + ['X-Ops-Staff-Id' => '999', 'X-Ops-Verified' => '1'])->getJson('/api/v1/platform/customer-center/customers')->assertOk();
        $this->assertSame([], $this->opsCalls[0]->header('X-Ops-Staff-Id'), 'off 模式不带员工号，浏览器伪造的也不透传');
        $this->assertSame([], $this->opsCalls[0]->header('X-Ops-Verified'));
        $this->assertTrue(class_exists(CustopsBridgeController::class));
    }

    // ------------------------------------------------------------------ 菜单

    private function menuRequest(int $companyId, string $identity): Request
    {
        $request = Request::create('/api/v1/users/menu', 'GET');
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', 5);
        $request->attributes->set('jdy2_me', ['user_id' => 5, 'company_id' => $companyId, 'identity' => $identity]);

        return $request;
    }

    public function test_menu_injected_for_platform_admin_only(): void
    {
        $menus = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_billing-plans']]], ['routeKey' => 'user-center']];
        $mw = new InjectOpsStaffMenu;
        $this->fakeDownstream(1, '企业超级管理员', true);
        $out = $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
        $this->assertSame(['platform-manage_billing-plans', 'platform-manage_sys-staff'], array_column($out[1]['children'], 'routeKey'));
        $again = $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $out]))->getData(true)['menus'];
        $this->assertSame($out, $again, '幂等');

        $this->fakeDownstream(1, '企业成员', true);
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业成员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
        $this->fakeDownstream(12, '企业超级管理员', false);
        $this->assertSame($menus, $mw->handle($this->menuRequest(12, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
        config(['jdy2_ops.ui_enabled' => false]);
        $this->fakeDownstream(1, '企业超级管理员', true);
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
    }

    public function test_menu_filter_only_in_on_mode(): void
    {
        $menus = [['routeKey' => 'platform-manage', 'children' => [
            ['routeKey' => 'platform-manage_billing-plans'], ['routeKey' => 'platform-manage_sys-staff'], ['routeKey' => 'platform-manage_unknown-page'],
        ]]];
        $run = function () use ($menus): array {
            $resp = new JsonResponse(['menus' => $menus]);
            Jdy2OpsMenuFilter::apply($this->menuRequest(1, '企业超级管理员'), $resp);

            return array_column($resp->getData(true)['menus'][0]['children'] ?? [], 'routeKey');
        };
        $this->fakeDownstream();
        $this->assertCount(3, $run(), 'shadow 不过滤');

        config(['jdy2_ops.enforce' => 'on']);
        $this->fakeDownstream();
        $this->assertSame(['platform-manage_sys-staff', 'platform-manage_unknown-page'], $run(), '字典登记过却没授权的去掉；字典外的不动');

        $this->staff = self::staffData([], ['is_super' => true, 'menu_all' => true]);
        $this->fakeDownstream();
        $this->assertCount(3, $run(), '超管不动');

        $this->staff = self::staffData([], ['is_staff' => false]);
        $this->fakeDownstream();
        $this->assertSame(['platform-manage_unknown-page'], $run(), '不是员工：登记过的全去掉');
    }

    public function test_menu_filter_pure_drops_empty_groups(): void
    {
        $menus = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => [
            ['routeKey' => 'platform-manage_g-billing', 'children' => [['routeKey' => 'platform-manage_billing-plans']]],
            ['routeKey' => 'platform-manage_g-system', 'children' => [['routeKey' => 'platform-manage_sys-staff']]],
        ]]];
        $out = Jdy2OpsMenuFilter::filter($menus, ['platform-manage_billing-plans' => 0, 'platform-manage_sys-staff' => 1], ['platform-manage_sys-staff' => 0]);
        $this->assertSame('home', $out[0]['routeKey']);
        $this->assertSame(['platform-manage_g-system'], array_column($out[1]['children'], 'routeKey'));
    }

    public function test_menu_key_registered_in_g_system(): void
    {
        foreach ((array) config('jdy2_platform_menu.groups') as $g) {
            if (($g['key'] ?? null) === 'platform-manage_g-system') {
                $this->assertContains('platform-manage_sys-staff', (array) $g['items']);

                return;
            }
        }
        $this->fail('g-system 分组不存在');
    }

    // ------------------------------------------------------------------ 装配

    public function test_wiring_on_real_app(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $check = function () use ($router): void {
            $api = array_values($router->getMiddlewareGroups()['api'] ?? []);
            $this->assertCount(1, array_keys($api, Jdy2OpsPerm::class, true));
            $this->assertCount(1, array_keys($api, InjectOpsStaffMenu::class, true));
            $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
            $this->assertNotFalse($g);
            $this->assertGreaterThan($g, array_search(InjectOpsStaffMenu::class, $api, true), '先注入、后分组');
            $prio = $router->middlewarePriority;
            $guard = array_search(Jdy2PlatformRouteGuard::class, $prio, true);
            $perm = array_search(Jdy2OpsPerm::class, $prio, true);
            $this->assertNotFalse($guard);
            $this->assertSame($guard + 1, $perm, 'ops.perm 紧跟平台守卫');
            $this->assertCount(1, array_keys($prio, Jdy2OpsPerm::class, true));
        };
        $check();
        Jdy2OpsServiceProvider::place($router);
        Jdy2AdminMenuServiceProvider::place($router);
        $check();
        $this->assertSame(Jdy2OpsPerm::class, $router->getMiddleware()['ops.perm'] ?? null);

        $found = false;
        foreach ($router->getRoutes() as $route) {
            if ($route->uri() === 'api/v1/ops/{section}/{path?}') {
                $found = true;
                $this->assertContains('users.service.token.auth', $route->gatherMiddleware());
            }
        }
        $this->assertTrue($found);
    }
}
