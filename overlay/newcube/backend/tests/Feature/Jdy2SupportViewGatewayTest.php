<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectSupportViewMenu;
use App\Http\Middleware\Jdy2ActivityPing;
use App\Http\Middleware\Jdy2AuditTap;
use App\Http\Middleware\Jdy2AuthenticateWithUsersServiceToken;
use App\Http\Middleware\Jdy2SupportViewGuard;
use App\Http\Controllers\Api\V1\Jdy2SupportViewController;
use App\Providers\Jdy2SupportViewServiceProvider;
use App\Support\Jdy2\Jdy2SupportViewClient;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2SupportViewRoutes;
use App\Support\Jdy2\Jdy2SupportViewScrubber;
use App\Support\Jdy2\Jdy2SupportViewTwoFactor;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 平台后台 Y3：只读代查看·网关（overlay 新增文件）。
 * support 模式（只读 token：只放 GET 白名单、禁导出 / 附件、水印头、逐请求审计 side=support、不打活跃点、到期 / 撤销即失效）、
 * 平台端桥（2FA、路径映射、头重拼）、企业端授权页桥与访问记录、菜单注入、中间件顺序。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2SupportViewGatewayTest。Http::fake 假装 users / company / custops / log / partner。
 */
class Jdy2SupportViewGatewayTest extends TestCase
{
    private const GW_TOKEN = 'custops-gw-test-token-y3';

    private const VERIFY_SECRET = 'y3-test-verify-secret-not-real';

    private const STAFF = ['Authorization' => 'Bearer 1|staff-token', 'Accept' => 'application/json'];

    private const TENANT = ['Authorization' => 'Bearer 2|tenant-token', 'Accept' => 'application/json'];

    private string $svToken;

    private string $spool;

    /** @var list<ClientRequest> */
    private array $calls = [];

    /** introspect 的回答；null = custops 连不上 */
    private ?array $session;

    /** custops 其他接口的回答 */
    private array $custopsReply = ['status' => 200, 'body' => ['code' => 'OK', 'message' => 'ok', 'data' => ['id' => 1]]];

    private array $logItems = [];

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
        $this->svToken = 'jdy2sv_'.str_repeat('Ab3_', 10).'xyz';
        $this->spool = sys_get_temp_dir().'/jdy2-y3-spool-'.bin2hex(random_bytes(4));
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.partner_url' => 'http://partner.stub',
            'atomic.partner_internal_token' => 'partner-test',
            'atomic.partner_activity_ping' => true,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_custops.enabled' => true,
            'jdy2_custops.url' => 'http://custops.stub',
            'jdy2_custops.gateway_token' => self::GW_TOKEN,
            'jdy2_log.enabled' => true,
            'jdy2_log.spool_dir' => $this->spool,
            'jdy2_log_center.url' => 'http://log.stub',
            'jdy2_log_center.gateway_token' => 'log-gw-test',
            'jdy2_support_view.enabled' => true,
            'jdy2_support_view.introspect_ttl' => 5,
            'jdy2_support_view.two_factor.mode' => 'ops',
            'jdy2_support_view.two_factor.verify_secret' => self::VERIFY_SECRET,
            'jdy2_ops.verify_secret' => self::VERIFY_SECRET, // Y1 ops.perm（approve|reject / 其余写 = stepup always）与本层同一把密钥
            'jdy2_support_view.two_factor.ops_url' => '',
            'jdy2_support_view.two_factor.ops_token' => '',
        ]);
        $this->session = $this->liveSession();
        $this->fake();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->spool.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->spool);
        parent::tearDown();
    }

    private function liveSession(int $minutes = 30): array
    {
        return [
            'valid' => true, 'session_id' => 5, 'session_no' => 'SV2612090001', 'request_id' => 3, 'grant_id' => 2, 'company_id' => 12,
            'company_name' => '杭州测试企业', 'staff_user_id' => 900, 'staff_name' => '张三', 'acting_user_id' => 300,
            'issued_at' => gmdate('c', time() - 60), 'expires_at' => gmdate('c', time() + 60 * $minutes), 'live' => true, 'scope' => 'readonly',
        ];
    }

    private function sv(): array
    {
        return ['Authorization' => 'Bearer '.$this->svToken, 'Accept' => 'application/json'];
    }

    /** 平台员工（company 1）/ 企业用户（company 12）的 /auth/me；只读 token 绝不能问到 users-service */
    private function fake(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        // swap 掉了 Provider 登记在旧 Factory 上的出站中间件：本包那一道重新挂上（剥只读 token）
        Http::globalRequestMiddleware([Jdy2SupportViewServiceProvider::class, 'stripSupportToken']);
        GatewayIdentity::flushMemo();
        $this->calls = [];
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            $this->calls[] = $request;
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                $auth = $request->header('Authorization')[0] ?? '';
                if (str_contains($auth, 'staff-token')) {
                    return Http::response(['user_id' => 900, 'company_id' => 1, 'username' => 'zs', 'display_name' => '张三', 'identity' => '企业超级管理员', 'company_status' => 'active'], 200);
                }
                if (str_contains($auth, 'tenant-token')) {
                    $identity = (string) Cache::get('test:tenant_identity', '企业超级管理员');
                    $cid = (int) Cache::get('test:tenant_company', 12);

                    return Http::response(['user_id' => 300, 'company_id' => $cid, 'username' => 'boss', 'display_name' => '客户老板', 'identity' => $identity, 'company_status' => 'active'], 200);
                }

                return Http::response(['message' => '未登录'], 401);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                $cid = (int) ($request->header('X-Company-Id')[0] ?? 0);

                return Http::response(['is_platform' => $cid === 1, 'readonly' => false, 'status' => 'active', 'contact_mobile' => '13812345678', 'api_secret' => 'abc'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/api/v1/org')) {
                return Http::response(['data' => [['name' => '李四', 'mobile' => '13900001111']]], 200);
            }
            if (str_contains($url, 'custops.stub/api/v1/internal/support/introspect')) {
                if ($this->session === null) {
                    return Http::failedConnection('cURL error 7');
                }

                return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => $this->session], 200);
            }
            if (str_contains($url, 'custops.stub/api/v1/internal/support/exit')) {
                return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['session_id' => 5]], 200);
            }
            if (str_contains($url, 'custops.stub')) {
                return Http::response($this->custopsReply['body'], $this->custopsReply['status']);
            }
            if (str_contains($url, 'log.stub')) {
                return Http::response(['code' => 'OK', 'data' => ['items' => $this->logItems, 'page' => 1, 'per_page' => 50, 'total' => count($this->logItems)]], 200);
            }
            if (str_contains($url, 'partner.stub')) {
                return Http::response(['code' => 'OK', 'data' => []], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return list<ClientRequest> */
    private function callsTo(string $needle): array
    {
        return array_values(array_filter($this->calls, static fn (ClientRequest $r): bool => str_contains($r->url(), $needle)));
    }

    /** @return list<array<string, mixed>> */
    private function spoolRecords(): array
    {
        $out = [];
        foreach (glob($this->spool.'/*.jsonl') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $j = json_decode($line, true);
                if (is_array($j) && ($j['side'] ?? null) === 'support') {
                    $out[] = $j;
                }
            }
        }

        return $out;
    }

    private function ovt(int $uid, int $sid = 7, int $iat = 0, int $ttl = 300, string $secret = self::VERIFY_SECRET): string
    {
        $iat = $iat ?: time();
        $payload = Jdy2SupportViewTwoFactor::b64url((string) json_encode(['sid' => $sid, 'uid' => $uid, 'iat' => $iat, 'exp' => $iat + $ttl, 'jti' => 'j1']));

        return 'ovt1.'.$payload.'.'.Jdy2SupportViewTwoFactor::b64url(hash_hmac('sha256', 'ovt1.'.$payload, $secret, true));
    }

    // ------------------------------------------------------------------ support 模式

    public function test_allowed_get_runs_as_acting_super_admin_without_leaking_token(): void
    {
        $r = $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertOk();
        // 脱敏：手机号打码、密钥类键名打码
        $r->assertJsonPath('contact_mobile', '138****5678')->assertJsonPath('api_secret', '[REDACTED]');
        $this->assertSame('SV2612090001', $r->headers->get('X-Jdy2-Support-Session'));
        $this->assertStringContainsString('只读', rawurldecode((string) $r->headers->get('X-Jdy2-Support-Watermark')));
        $this->assertNotEmpty($r->headers->get('X-Jdy2-Support-Expires-At'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));

        $this->assertSame([], $this->callsTo('users.stub'), '只读 token 不拿去问 users-service');
        $sub = $this->callsTo('/companies/me/subscription');
        $this->assertCount(1, $sub);
        $this->assertSame(['12'], $sub[0]->header('X-Company-Id'));
        $this->assertSame(['300'], $sub[0]->header('X-User-Id'));
        foreach ($this->calls as $c) {
            $this->assertStringNotContainsString($this->svToken, implode(' ', $c->header('Authorization')), '只读 token 永远不出网关：'.$c->url());
            $this->assertStringNotContainsString($this->svToken, $c->body());
        }
        // introspect 只发哈希
        $intro = $this->callsTo('internal/support/introspect');
        $this->assertSame(['token_hash' => hash('sha256', $this->svToken)], json_decode($intro[0]->body(), true));
        $this->assertSame([self::GW_TOKEN], $intro[0]->header('X-Custops-Gateway-Token'));

        $recs = $this->spoolRecords();
        $this->assertCount(1, $recs);
        $a = $recs[0];
        $this->assertSame(['support', 12, 900, '300', 'support.view', 'GET', '/api/v1/companies/me/subscription', 200, 'success', '5', '3'],
            [$a['side'], $a['company_id'], $a['actor_user_id'], $a['acting_as'], $a['action'], $a['method'], $a['route'], $a['status'], $a['result'], $a['target_id'], $a['approval_id']]);
        $this->assertStringNotContainsString($this->svToken, (string) json_encode($recs));
    }

    public function test_org_proxy_never_sends_support_token_downstream(): void
    {
        $this->withHeaders($this->sv())->getJson('/api/v1/org/members?page=1');
        $org = $this->callsTo('/api/v1/org');
        foreach ($org as $c) {
            $this->assertSame([], $c->header('Authorization'));
        }
        $this->assertSame([], $this->callsTo('users.stub'));
    }

    public function test_writes_exports_platform_and_unlisted_routes_are_denied_and_audited(): void
    {
        $cases = [
            ['POST', '/api/v1/forms/instances', Jdy2SupportViewRoutes::READ_ONLY],
            ['POST', '/api/v1/forms/instances/query', Jdy2SupportViewRoutes::READ_ONLY],
            ['DELETE', '/api/v1/system-apps/3', Jdy2SupportViewRoutes::READ_ONLY],
            ['POST', '/api/v1/auth/change-password', Jdy2SupportViewRoutes::READ_ONLY],
            ['GET', '/api/v1/org/members/export', Jdy2SupportViewRoutes::EXPORT_FORBIDDEN],
            ['GET', '/api/v1/oss/files/9/raw', Jdy2SupportViewRoutes::EXPORT_FORBIDDEN],
            ['GET', '/api/v1/platform/customer-center/customers', Jdy2SupportViewRoutes::PLATFORM_FORBIDDEN],
            ['GET', '/api/v1/tenant/support-grants', Jdy2SupportViewRoutes::PLATFORM_FORBIDDEN],
            ['GET', '/api/v1/billing/admin/companies', Jdy2SupportViewRoutes::PLATFORM_FORBIDDEN],
            ['GET', '/api/v1/data-factory/connections', Jdy2SupportViewRoutes::ROUTE_FORBIDDEN],
            ['GET', '/api/v1/oss/files/9', Jdy2SupportViewRoutes::ROUTE_FORBIDDEN],
        ];
        foreach ($cases as [$m, $uri, $code]) {
            $this->withHeaders($this->sv())->json($m, $uri, ['x' => 1])->assertStatus(403)->assertJsonPath('code', $code);
        }
        $this->assertSame([], array_filter($this->calls, static fn ($c) => ! str_contains($c->url(), 'internal/support/introspect')), '被拒的请求不会到任何下游');
        $recs = $this->spoolRecords();
        $this->assertCount(count($cases), $recs);
        $this->assertSame(['support.denied'], array_values(array_unique(array_column($recs, 'action'))));
        $this->assertSame(['denied'], array_values(array_unique(array_column($recs, 'result'))));
        $this->assertSame('POST', $recs[0]['method']);
    }

    public function test_route_rules_unit(): void
    {
        $this->assertTrue(Jdy2SupportViewRoutes::decide('GET', 'forms/instances')['allow']);
        $this->assertTrue(Jdy2SupportViewRoutes::decide('GET', 'system-apps/3/columns/4/dashboard/published')['allow']);
        $this->assertFalse(Jdy2SupportViewRoutes::decide('HEAD', 'forms/instances')['allow']);
        $this->assertSame(400, Jdy2SupportViewRoutes::decide('GET', 'forms/../platform/x')['status']);
        $this->assertSame(Jdy2SupportViewRoutes::PLATFORM_FORBIDDEN, Jdy2SupportViewRoutes::decide('GET', 'org/internal/x')['code']);
        $this->assertSame(Jdy2SupportViewRoutes::EXPORT_FORBIDDEN, Jdy2SupportViewRoutes::decide('GET', 'forms/instances/export-batch')['code']);
        $this->assertSame(Jdy2SupportViewRoutes::ROUTE_FORBIDDEN, Jdy2SupportViewRoutes::decide('GET', 'weixin/config')['code']);
        $s = Jdy2SupportViewScrubber::scrub(['a' => ['password' => 'p', 'id_card' => '330102199001011234', 'note' => '电话 13512345678、+86 13612345678'], 'n' => 5]);
        $this->assertSame(['a' => ['password' => '[REDACTED]', 'id_card' => '33**************34', 'note' => '电话 135****5678、+86 136****5678'], 'n' => 5], $s);
    }

    public function test_synthetic_me_session_and_exit(): void
    {
        $me = $this->withHeaders($this->sv())->getJson('/api/v1/auth/me')->assertOk();
        $me->assertJsonPath('user_id', 300)->assertJsonPath('company_id', 12)->assertJsonPath('identity', '企业超级管理员')
            ->assertJsonPath('jdy2_support.session_no', 'SV2612090001')->assertJsonPath('jdy2_support.scope', 'readonly')
            ->assertJsonPath('must_change_password', false);
        $s = $this->withHeaders($this->sv())->getJson('/api/v1/support-view/session')->assertOk();
        $s->assertJsonPath('data.staff_name', '张三')->assertJsonPath('data.company_id', 12);
        $this->assertGreaterThan(1700, $s->json('data.remaining_seconds'));
        $this->assertStringNotContainsString($this->svToken, (string) $s->getContent());
        $this->assertStringNotContainsString(hash('sha256', $this->svToken), (string) $s->getContent());

        $this->withHeaders($this->sv())->postJson('/api/v1/support-view/exit')->assertOk()->assertJsonPath('data.ended', true);
        $this->assertCount(1, $this->callsTo('internal/support/exit'));
        // custops 那边已结束 → 下一次（缓存已作废）立即 401
        $this->session = ['valid' => false, 'reason' => 'exit', 'session_id' => 5, 'company_id' => 12];
        $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertStatus(401)
            ->assertJsonPath('code', 'SUPPORT_SESSION_ENDED')->assertJsonPath('data.reason', 'exit');
        // auth/logout = 退出
        $this->session = $this->liveSession();
        Jdy2SupportViewClient::bump();
        $this->withHeaders($this->sv())->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertCount(2, $this->callsTo('internal/support/exit'));
        $this->assertSame([], $this->callsTo('users.stub'));
        // 不带只读 token 访问代查看标签页接口 = 404
        $this->fake();
        $this->withHeaders(self::STAFF)->getJson('/api/v1/support-view/session')->assertStatus(404);
    }

    public function test_session_end_states_fail_closed(): void
    {
        // custops 连不上 → 503（不放行）
        $this->session = null;
        $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertStatus(503)->assertJsonPath('code', 'SUPPORT_UNAVAILABLE');
        // 被客户撤销
        Cache::flush();
        $this->session = ['valid' => false, 'reason' => 'grant_inactive', 'session_id' => 5, 'company_id' => 12];
        $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertStatus(401)->assertJsonPath('data.reason', 'grant_inactive');
        // 缓存里还是「有效」，但本地比对已到期 → 401
        Cache::flush();
        $this->session = $this->liveSession() + [];
        $this->session['expires_at'] = gmdate('c', time() - 1);
        $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertStatus(401)->assertJsonPath('data.reason', 'expired');
        // 格式不对
        $this->withHeaders(['Authorization' => 'Bearer jdy2sv_short', 'Accept' => 'application/json'])->getJson('/api/v1/companies/me/subscription')->assertStatus(401);
        // 开关关
        config(['jdy2_support_view.enabled' => false]);
        $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertStatus(401)->assertJsonPath('code', 'SUPPORT_VIEW_DISABLED');
        $this->assertSame([], $this->callsTo('/companies/me/subscription'));
        $this->assertSame([], $this->callsTo('users.stub'));
    }

    public function test_audit_unwritable_blocks(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'y3f');
        config(['jdy2_log.spool_dir' => $file.'/sub']);
        try {
            $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertStatus(503)->assertJsonPath('code', 'SUPPORT_AUDIT_UNAVAILABLE');
        } finally {
            @unlink($file);
        }
        $this->assertSame([], $this->callsTo('/companies/me/subscription'));
    }

    public function test_no_activity_ping_for_support_requests(): void
    {
        $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertOk();
        $this->assertSame([], $this->callsTo('partner.stub'));
        $key = 'jdy2:partner:act:12:300:'.now('Asia/Shanghai')->format('Ymd');
        $this->assertFalse(Cache::has($key), '去重键还回去，超管本人当天的活跃照常记');
    }

    public function test_file_responses_are_blocked(): void
    {
        $this->assertSame(403, Jdy2SupportViewGuard::filter(response()->streamDownload(fn () => print ('x'), 'a.csv'))->getStatusCode());
        $this->assertSame(403, Jdy2SupportViewGuard::filter(response('x,y', 200, ['Content-Type' => 'text/csv']))->getStatusCode());
        $this->assertSame(403, Jdy2SupportViewGuard::filter(response('{}', 200, ['Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename=a.json']))->getStatusCode());
        $ok = Jdy2SupportViewGuard::filter(response('{"mobile":"13812345678"}', 200, ['Content-Type' => 'application/json']));
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('{"mobile":"138****5678"}', $ok->getContent());
    }

    // ------------------------------------------------------------------ 平台端

    public function test_platform_bridge_requires_2fa_and_rewrites_headers(): void
    {
        $body = ['company_id' => 12, 'grant_id' => 2, 'reason' => '工单 #88', 'minutes' => 60];
        $forged = ['X-Ops-2fa-User' => '900', 'X-Ops-2fa-At' => (string) time(), 'X-Ops-Staff-Id' => '1', 'X-Custops-Gateway-Token' => 'forged'];
        $this->withHeaders(self::STAFF + $forged)->postJson('/api/v1/platform/customer-center/support/requests', $body)
            ->assertStatus(428)->assertJsonPath('code', 'OPS_STEP_UP_REQUIRED');
        $this->withHeaders(self::STAFF + ['X-Ops-Verify-Token' => $this->ovt(901)])->postJson('/api/v1/platform/customer-center/support/requests', $body)->assertStatus(428);
        $this->withHeaders(self::STAFF + ['X-Ops-Verify-Token' => $this->ovt(900, 7, time() - 400)])->postJson('/api/v1/platform/customer-center/support/requests', $body)->assertStatus(428);
        $this->withHeaders(self::STAFF + ['X-Ops-Verify-Token' => $this->ovt(900, 7, 0, 300, 'other-secret')])->postJson('/api/v1/platform/customer-center/support/requests', $body)->assertStatus(428);
        $this->assertSame([], $this->callsTo('custops.stub/api/v1/platform'));

        $this->custopsReply = ['status' => 201, 'body' => ['code' => 'OK', 'message' => 'ok', 'data' => ['id' => 3, 'status' => 'pending']]];
        $this->withHeaders(self::STAFF + $forged + ['X-Ops-Verify-Token' => $this->ovt(900)])->postJson('/api/v1/platform/customer-center/support/requests', $body)
            ->assertStatus(201)->assertJsonPath('data.status', 'pending');
        $c = $this->callsTo('custops.stub/api/v1/platform/support-view/requests');
        $this->assertCount(1, $c);
        $this->assertSame([self::GW_TOKEN], $c[0]->header('X-Custops-Gateway-Token'));
        $this->assertSame(['900'], $c[0]->header('X-User-Id'));
        $this->assertSame(['1'], $c[0]->header('X-Company-Id'));
        $this->assertSame(['900'], $c[0]->header('X-Ops-2fa-User'));
        $this->assertEqualsWithDelta(time(), (int) ($c[0]->header('X-Ops-2fa-At')[0] ?? 0), 5);
        $this->assertSame(['7'], $c[0]->header('X-Ops-Staff-Id'), '员工 id 来自凭证，不是浏览器伪造的头');
        $this->assertSame([], $c[0]->header('Authorization'));
        $this->assertSame([], $c[0]->header('X-Ops-Verify-Token'));
        $this->assertSame($body, json_decode($c[0]->body(), true));
    }

    public function test_platform_path_mapping_methods_and_access(): void
    {
        $map = [
            ['GET', 'grants?company_id=12', 'support-view/grants?company_id=12'],
            ['GET', 'changes?status=pending', 'support-view/requests/changes?status=pending'],
            ['POST', 'changes/3/withdraw', 'support-view/requests/changes/3/withdraw'],
            ['POST', 'sessions/5/reenter', 'support-view/sessions/5/reenter'],
            ['POST', 'sessions/5/end', 'support-view/sessions/5/end'],
            ['GET', 'sessions?scope=live', 'support-view/sessions?scope=live'],
            ['POST', 'exchange', 'support-view/exchange'],
        ];
        foreach ($map as [$m, $from, $to]) {
            $this->calls = [];
            $this->withHeaders(self::STAFF)->json($m, '/api/v1/platform/customer-center/support/'.$from, $m === 'POST' ? ['reason' => 'x'] : [])->assertOk();
            $c = $this->callsTo('custops.stub/api/v1/platform/');
            $this->assertCount(1, $c, $from);
            $this->assertSame('http://custops.stub/api/v1/platform/'.$to, $c[0]->url());
            $this->assertSame([], $c[0]->header('X-Ops-2fa-User'), '不需要 2FA 的接口不带 2FA 头');
        }
        // 复核与进入要 2FA
        $this->withHeaders(self::STAFF)->postJson('/api/v1/platform/customer-center/support/changes/3/approve')->assertStatus(428);
        $this->withHeaders(self::STAFF)->postJson('/api/v1/platform/customer-center/support/requests/3/enter')->assertStatus(428);
        $this->withHeaders(self::STAFF)->postJson('/api/v1/platform/customer-center/support/changes/3/reject', ['reason' => 'x'])->assertStatus(428);
        $this->withHeaders(self::STAFF + ['X-Ops-Verify-Token' => $this->ovt(900)])->postJson('/api/v1/platform/customer-center/support/changes/3/reject', ['reason' => 'x'])->assertOk();
        $this->assertSame('http://custops.stub/api/v1/platform/support-view/requests/changes/3/reject', last($this->callsTo('custops.stub/api/v1/platform/'))->url());
        $this->withHeaders(self::STAFF + ['X-Ops-Verify-Token' => $this->ovt(900)])->postJson('/api/v1/platform/customer-center/support/changes/3/approve')->assertOk();
        $this->assertSame('http://custops.stub/api/v1/platform/support-view/requests/changes/3/approve', last($this->callsTo('custops.stub/api/v1/platform/'))->url());
        // 方法 / 路径
        $this->withHeaders(self::STAFF)->getJson('/api/v1/platform/customer-center/support/exchange')->assertStatus(405);
        $this->withHeaders(self::STAFF)->getJson('/api/v1/platform/customer-center/support/nope')->assertStatus(404);
        $this->withHeaders(self::STAFF)->getJson('/api/v1/platform/customer-center/support/changes/0/approve')->assertStatus(404);
        // 非平台企业
        $this->calls = [];
        $this->withHeaders(self::TENANT)->getJson('/api/v1/platform/customer-center/support/sessions')->assertStatus(403);
        $this->assertSame([], $this->callsTo('custops.stub'));
        // custops 口令被拒 → 503（不让前端以为没权限）
        $this->custopsReply = ['status' => 403, 'body' => ['code' => 'CUSTOPS_FORBIDDEN', 'message' => 'x', 'data' => null]];
        $this->withHeaders(self::STAFF)->getJson('/api/v1/platform/customer-center/support/sessions')->assertStatus(503);
    }

    public function test_2fa_unavailable_is_fail_closed_and_dev_off_mode(): void
    {
        // 本层兜底单测：先把 Y1 ops.perm 的 2FA 关掉（生产里两层同一把 OPS_VERIFY_SECRET；缺密钥时 Y1 先 428）
        config(['jdy2_ops.stepup_enforce' => 'off', 'jdy2_ops.verify_secret' => '', 'jdy2_support_view.two_factor.verify_secret' => '']);
        $this->withHeaders(self::STAFF + ['X-Ops-Verify-Token' => $this->ovt(900)])->postJson('/api/v1/platform/customer-center/support/requests/3/enter')
            ->assertStatus(503)->assertJsonPath('code', 'OPS_2FA_UNAVAILABLE');
        // 走 ops-service 内部口
        config(['jdy2_support_view.two_factor.ops_url' => 'http://ops.stub', 'jdy2_support_view.two_factor.ops_token' => 'ops-int']);
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        $seen = [];
        Http::fake([
            'http://ops.stub/*' => function (ClientRequest $r) use (&$seen) {
                $seen[] = $r;

                return Http::response(['code' => 'OK', 'data' => ['valid' => true, 'staff_id' => 3]], 200);
            },
            'http://users.stub/*' => Http::response(['user_id' => 900, 'company_id' => 1, 'username' => 'zs', 'identity' => '企业超级管理员', 'company_status' => 'active'], 200),
            'http://company.stub/*' => Http::response(['is_platform' => true, 'permission_level' => 'super_admin', 'perm_keys' => []], 200),
            'http://custops.stub/*' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['code' => 'c']], 200),
        ]);
        $this->withHeaders(self::STAFF + ['X-Ops-Verify-Token' => 'opaque-token'])->postJson('/api/v1/platform/customer-center/support/requests/3/enter')->assertOk();
        $this->assertCount(1, $seen);
        $this->assertSame(['token' => 'opaque-token', 'user_id' => 900], json_decode($seen[0]->body(), true));
        $this->assertSame(['ops-int'], $seen[0]->header('X-Ops-Internal-Token'));
        // Y1 ops.perm 已验过（请求属性）也认
        $req = Request::create('/api/v1/x', 'POST');
        $req->attributes->set('jdy2_ops_verified', 3);
        $this->assertTrue(Jdy2SupportViewTwoFactor::verify($req, 900)['ok']);
        // mode=off（仅开发）
        config(['jdy2_support_view.two_factor.mode' => 'off']);
        $this->assertTrue(Jdy2SupportViewTwoFactor::verify(Request::create('/x', 'POST'), 900)['ok']);
    }

    public function test_disabled_switch_hides_everything(): void
    {
        config(['jdy2_support_view.enabled' => false]);
        $this->withHeaders(self::STAFF)->getJson('/api/v1/platform/customer-center/support/sessions')->assertStatus(404)->assertJsonPath('code', 'SUPPORT_VIEW_DISABLED');
        $this->withHeaders(self::TENANT)->getJson('/api/v1/tenant/support-grants')->assertStatus(404);
        $this->assertSame([], $this->callsTo('custops.stub'));
    }

    // ------------------------------------------------------------------ 企业端

    public function test_tenant_grants_bridge_and_revoke_invalidates_cache(): void
    {
        $this->withHeaders(self::TENANT + ['X-Company-Role' => 'member'])->postJson('/api/v1/tenant/support-grants', ['minutes' => 60])->assertOk();
        $c = $this->callsTo('custops.stub/api/v1/tenant/support-grants');
        $this->assertSame(['12'], $c[0]->header('X-Company-Id'));
        $this->assertSame(['300'], $c[0]->header('X-User-Id'));
        $this->assertSame(['super_admin'], $c[0]->header('X-Company-Role'));
        $this->assertSame(['minutes' => 60], json_decode($c[0]->body(), true));

        // 会话先被缓存为有效
        $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertOk();
        $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertOk();
        $this->assertCount(1, $this->callsTo('internal/support/introspect'), '5 秒内复用校验结果');
        // 撤销 → 缓存作废，下一次重新校验
        $this->withHeaders(self::TENANT)->postJson('/api/v1/tenant/support-grants/2/revoke', ['reason' => '不需要了'])->assertOk();
        $this->assertSame('http://custops.stub/api/v1/tenant/support-grants/2/revoke', last($this->callsTo('custops.stub/api/v1/tenant'))->url());
        $this->session = ['valid' => false, 'reason' => 'revoked_by_customer', 'session_id' => 5, 'company_id' => 12];
        $this->withHeaders($this->sv())->getJson('/api/v1/companies/me/subscription')->assertStatus(401);
        $this->assertCount(2, $this->callsTo('internal/support/introspect'));

        $this->withHeaders(self::TENANT)->getJson('/api/v1/tenant/support-grants/2/revoke')->assertStatus(404);
        $this->withHeaders(self::TENANT)->deleteJson('/api/v1/tenant/support-grants')->assertStatus(405);
    }

    public function test_tenant_only_super_admin_of_customer_company(): void
    {
        Cache::forever('test:tenant_identity', '管理员');
        $this->withHeaders(self::TENANT)->getJson('/api/v1/tenant/support-grants')->assertStatus(403)->assertJsonPath('code', 'SUPER_ADMIN_ONLY');
        Cache::forever('test:tenant_identity', '企业超级管理员');
        Cache::forever('test:tenant_company', 1);
        $this->withHeaders(self::TENANT)->getJson('/api/v1/tenant/support-grants')->assertStatus(403)->assertJsonPath('code', 'SUPPORT_PLATFORM_COMPANY');
        $this->assertSame([], $this->callsTo('custops.stub'));
    }

    public function test_tenant_access_log_is_scoped_and_masked(): void
    {
        $this->logItems = [
            ['at' => '2026-12-09 10:00:00', 'side' => 'support', 'company_id' => 12, 'actor_user_id' => 900, 'actor_name' => '张三', 'ip' => '10.0.0.1',
                'action' => 'support.view', 'method' => 'GET', 'route' => '/api/v1/forms/instances', 'status' => 200, 'result' => 'success', 'target_id' => '5', 'target_name' => 'SV1', 'ua' => 'x'],
            ['at' => '2026-12-09 10:00:01', 'side' => 'support', 'company_id' => 13, 'actor_name' => '李四', 'route' => '/x'],
            ['at' => '2026-12-09 10:00:02', 'side' => 'tenant', 'company_id' => 12, 'actor_name' => '王五', 'route' => '/y'],
        ];
        $r = $this->withHeaders(self::TENANT)->getJson('/api/v1/tenant/support-grants/access-log?session_id=5&company_id=13&side=tenant')->assertOk();
        $this->assertCount(1, $r->json('data.items'));
        $r->assertJsonPath('data.items.0.staff', '平台客服 张*')->assertJsonPath('data.items.0.route', '/api/v1/forms/instances')->assertJsonPath('data.items.0.session_no', 'SV1');
        $this->assertStringNotContainsString('10.0.0.1', (string) $r->getContent());
        $this->assertStringNotContainsString('张三', (string) $r->getContent());
        $q = $this->callsTo('log.stub')[0];
        parse_str((string) parse_url($q->url(), PHP_URL_QUERY), $qs);
        $this->assertSame(['support', '12', 'support_session', '5'], [$qs['side'], $qs['company_id'], $qs['target_type'], $qs['target_id']]);
        $this->assertSame(['tenant'], $q->header('X-Log-Scope'));
    }

    // ------------------------------------------------------------------ 菜单与装配

    public function test_menu_injection_by_role(): void
    {
        $mw = new InjectSupportViewMenu;
        $run = function (int $cid, string $identity, array $attrs = []) use ($mw): array {
            $req = Request::create('/api/v1/users/menu', 'GET');
            $req->attributes->set('company_id', $cid);
            $req->attributes->set('user_id', 5);
            $req->attributes->set('jdy2_me', ['identity' => $identity]);
            foreach ($attrs as $k => $v) {
                $req->attributes->set($k, $v);
            }
            GatewayIdentity::flushMemo();
            $res = $mw->handle($req, fn () => response()->json(['menus' => [['routeKey' => 'org-permission', 'children' => []]]]));

            return json_decode((string) $res->getContent(), true)['menus'];
        };
        $keys = function (array $menus): array {
            $out = [];
            array_walk_recursive($menus, function ($v, $k) use (&$out) {
                if ($k === 'routeKey') {
                    $out[] = $v;
                }
            });

            return $out;
        };
        $this->assertContains('platform-manage_support-view', $keys($run(1, '企业超级管理员')));
        $tenant = $run(12, '企业超级管理员');
        $this->assertContains('org-security_support-grants', $keys($tenant));
        $this->assertSame(['org-permission', 'org-security'], array_column($tenant, 'routeKey'));
        $this->assertNotContains('org-security_support-grants', $keys($run(12, '管理员')));
        $this->assertNotContains('org-security_support-grants', $keys($run(12, '企业超级管理员', [Jdy2SupportViewGuard::ATTR => ['session_id' => 5]])));
        $this->assertNotContains('org-security_support-grants', $keys($run(12, '企业超级管理员', ['jdy2_delegate' => ['delegation_id' => 1]])));
        config(['jdy2_support_view.enabled' => false]);
        $this->assertNotContains('org-security_support-grants', $keys($run(12, '企业超级管理员')));
        $this->assertNotContains('platform-manage_support-view', $keys($run(1, '企业超级管理员')));
    }

    public function test_middleware_order_and_route_resolution_on_real_app(): void
    {
        /** @var Router $router */
        $router = app(Router::class);
        $api = $router->getMiddlewareGroups()['api'];
        $guard = array_search(Jdy2SupportViewGuard::class, $api, true);
        $this->assertNotFalse($guard);
        $tap = array_search(Jdy2AuditTap::class, $api, true);
        if ($tap !== false) {
            $this->assertSame($tap + 1, $guard, '守卫紧跟 Jdy2AuditTap');
        }
        $ping = array_search(Jdy2ActivityPing::class, $api, true);
        if ($ping !== false) {
            $this->assertGreaterThan($guard, $ping, '活跃打点在守卫里层');
        }
        $this->assertContains(InjectSupportViewMenu::class, $api);

        // 平台端 support/* 命中本包路由（不是客户中心的通配转发）
        $route = $router->getRoutes()->match(Request::create('/api/v1/platform/customer-center/support/changes/3/approve', 'POST'));
        $this->assertSame(Jdy2SupportViewController::class.'@platform', $route->getActionName());
        $route = $router->getRoutes()->match(Request::create('/api/v1/platform/customer-center/customers', 'GET'));
        $this->assertNotSame(Jdy2SupportViewController::class.'@platform', $route->getActionName());

        // 排序后的真实中间件链：守卫在鉴权之前
        $route = $router->getRoutes()->match(Request::create('/api/v1/companies/me/subscription', 'GET'));
        $sorted = $router->resolveMiddleware($route->gatherMiddleware(), $route->excludedMiddleware());
        $names = array_map(static fn ($m) => is_string($m) ? explode(':', $m, 2)[0] : '', $sorted);
        $g = array_search(Jdy2SupportViewGuard::class, $names, true);
        $a = array_search(Jdy2AuthenticateWithUsersServiceToken::class, $names, true);
        $this->assertNotFalse($g);
        $this->assertNotFalse($a);
        $this->assertLessThan($a, $g);
    }
}
