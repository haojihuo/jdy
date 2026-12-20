<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Jdy2SiteDelegateController;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 官网代建授权 Q3（契约 product/29 J5 / J7）：网关 /api/v1/website-delegate/{grant}/* 与 /api/v1/site-delegate/*（overlay 新增文件）。
 *
 * 跑法（网关目录下）：php vendor/bin/phpunit --filter Jdy2SiteDelegateGatewayTest
 * 全部用 Http::fake 假装 users / company / site 三个下游，不连库。服务商企业 12、员工 5；客户企业 101。
 */
class Jdy2SiteDelegateGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|site-delegate-test', 'Accept' => 'application/json'];

    private const GRANT = 'SD261209ABCDEFGHIJ';

    /** @var list<ClientRequest> */
    private array $siteCalls = [];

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
            'atomic.billing_url' => 'http://billing.stub',
            'atomic.billing_gateway_token' => '',
            'atomic.billing_internal_token' => '',
            'atomic.partner_url' => 'http://partner.stub',
            'atomic.partner_gateway_token' => '',
            'atomic.partner_internal_token' => '',
            // J7：代建授权不依赖合作伙伴委托总开关
            'atomic.partner_delegation_enabled' => false,
            'atomic.partner_activity_ping' => false,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_site_delegate.enabled' => true,
            'jdy2_site_delegate.site_url' => 'http://site.stub',
            'jdy2_site_delegate.gateway_token' => 'site-gw-token',
        ]);
    }

    /** @param  callable(ClientRequest): mixed|null  $site */
    private function fake(string $identity = '管理员', ?callable $site = null, int $companyId = 12, int $userId = 5): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->siteCalls = [];
        Http::fake(function (ClientRequest $request) use ($identity, $site, $companyId, $userId) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                if (! str_contains(implode(',', $request->header('Authorization')), 'site-delegate-test')) {
                    return Http::response(['message' => 'Unauthenticated.'], 401);
                }

                return Http::response(['user_id' => $userId, 'company_id' => $companyId, 'username' => 'u', 'identity' => $identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                $level = $identity === '企业超级管理员' ? 'super_admin' : ($identity === '管理员' ? 'admin' : 'employee');

                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'site.stub')) {
                $this->siteCalls[] = $request;
                if ($site !== null) {
                    return $site($request);
                }
                if (str_contains($url, '/internal/resolve')) {
                    return Http::response(['code' => 'OK', 'data' => ['grant_no' => self::GRANT, 'company_id' => 101, 'partner_subject_id' => 7]], 200);
                }

                return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['echo' => true]], 200);
            }
            if (str_contains($url, 'partner.stub')) {
                return Http::response(['code' => 'OK', 'data' => []], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return list<ClientRequest> */
    private function forwards(): array
    {
        return array_values(array_filter($this->siteCalls, fn (ClientRequest $r) => ! str_contains($r->url(), '/internal/resolve')));
    }

    public function test_signature_vector_matches_site_service(): void
    {
        $this->assertSame('b150fe3b23accff90a08d1a20ea3344b22ae665429b37bbd8f3922e288d847e8',
            Jdy2SiteDelegateController::sign('tok', 'SD261209ABCDEFGHIJ', 101, 300, 70, 'admin', 1700000000, 'get', '/api/v1/website/site?x=1'));
    }

    public function test_editor_resolves_grant_then_forwards_as_customer_with_signed_delegate_headers(): void
    {
        $this->fake('管理员');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeaders(self::AUTH + [
            // 浏览器伪造的一律不带过去
            'X-Company-Id' => '999', 'X-User-Id' => '888', 'X-Company-Role' => 'super_admin', 'X-Platform-Admin' => '1',
            'X-Site-Gateway-Token' => 'forged', 'X-Site-Delegate-Grant' => 'SDFORGED000000', 'X-Site-Delegate-Partner-Company' => '1',
            'X-Site-Delegate-Sig' => str_repeat('a', 64), 'X-Delegate-Id' => '77',
        ])->patchJson('/api/v1/website-delegate/'.self::GRANT.'/pages/home?x=1', ['title' => '首页'])->assertOk()->assertJsonPath('data.echo', true);

        $resolve = $this->siteCalls[0];
        $this->assertStringStartsWith('http://site.stub/api/v1/site-delegate/internal/resolve?grant='.self::GRANT, $resolve->url());
        $this->assertSame(['12'], $resolve->header('X-Company-Id'), '解析时用服务商自己的企业');
        $this->assertSame(['5'], $resolve->header('X-User-Id'));
        $this->assertSame(['admin'], $resolve->header('X-Company-Role'));
        $this->assertSame(['site-gw-token'], $resolve->header('X-Site-Gateway-Token'));

        $fw = $this->forwards();
        $this->assertCount(1, $fw);
        $r = $fw[0];
        $this->assertSame('PATCH', $r->method());
        $this->assertSame('http://site.stub/api/v1/website/pages/home?x=1', $r->url());
        $this->assertSame(['101'], $r->header('X-Company-Id'), '转发时用客户企业');
        $this->assertSame(['5'], $r->header('X-User-Id'));
        $this->assertSame(['site_delegate'], $r->header('X-Company-Role'));
        $this->assertSame(['site-gw-token'], $r->header('X-Site-Gateway-Token'));
        $this->assertSame([self::GRANT], $r->header('X-Site-Delegate-Grant'));
        $this->assertSame(['12'], $r->header('X-Site-Delegate-Partner-Company'));
        $this->assertSame(['admin'], $r->header('X-Site-Delegate-Role'));
        $this->assertSame(['203.0.113.9'], $r->header('X-Forwarded-For'));
        $this->assertFalse($r->hasHeader('X-Platform-Admin'));
        $this->assertFalse($r->hasHeader('X-Delegate-Id'));
        $ts = (int) $r->header('X-Site-Delegate-Ts')[0];
        $this->assertEqualsWithDelta(time(), $ts, 5);
        $this->assertSame(Jdy2SiteDelegateController::sign('site-gw-token', self::GRANT, 101, 5, 12, 'admin', $ts, 'PATCH', 'api/v1/website/pages/home'), $r->header('X-Site-Delegate-Sig')[0]);
        $this->assertSame(['title' => '首页'], json_decode($r->body(), true));
    }

    public function test_resolve_refusal_is_relayed_and_nothing_forwarded(): void
    {
        $this->fake('管理员', fn (ClientRequest $r) => str_contains($r->url(), '/internal/resolve')
            ? Http::response(['code' => 'SITE_DELEGATE_INACTIVE', 'message' => '企业已撤销代建授权', 'data' => null], 403)
            : Http::response(['code' => 'OK'], 200));
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/site')->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_INACTIVE');
        $this->assertSame([], $this->forwards());
    }

    public function test_bad_resolve_payload_fails_closed(): void
    {
        // 解析出来的企业 = 服务商自己 / 授权号对不上 → 不转发
        $this->fake('管理员', fn (ClientRequest $r) => Http::response(['code' => 'OK', 'data' => ['grant_no' => self::GRANT, 'company_id' => 12]], 200));
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/site')->assertStatus(503);
        $this->assertSame([], $this->forwards());
        $this->fake('管理员', fn (ClientRequest $r) => Http::response(['code' => 'OK', 'data' => ['grant_no' => 'SDOTHER0000000', 'company_id' => 101]], 200));
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/site')->assertStatus(503);
        $this->assertSame([], $this->forwards());
    }

    public function test_bad_grant_or_path_or_switch_or_login(): void
    {
        $this->fake('管理员');
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/notagrant/site')->assertStatus(404);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/pages/../../website-admin/ping')->assertStatus(400)->assertJsonPath('code', 'BAD_PATH'); // S13-1：最前面就拒绝
        config(['jdy2_guard.path_hygiene' => 'off']); // 关掉最前面那道，原来的守卫自己也要拒绝
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/pages/../../website-admin/ping')->assertStatus(404);
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/pages/%2e%2e/x')->assertStatus(400)->assertJsonPath('code', 'BAD_PATH'); // S13-1：最前面就拒绝
        config(['jdy2_guard.path_hygiene' => 'off']); // 关掉最前面那道，原来的守卫自己也要拒绝
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/pages/%2e%2e/x')->assertStatus(404);
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        $this->assertSame([], $this->siteCalls);

        config(['jdy2_site_delegate.enabled' => false]);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/site')->assertStatus(404)->assertJsonPath('code', 'SITE_DELEGATE_DISABLED');
        $this->withHeaders(self::AUTH)->getJson('/api/v1/site-delegate/projects')->assertStatus(404);
        config(['jdy2_site_delegate.enabled' => true, 'jdy2_site_delegate.gateway_token' => '']);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/site')->assertStatus(503);
        $this->assertSame([], $this->siteCalls);

        // 没登录：一律挡在鉴权层，不会到 site-service
        config(['jdy2_site_delegate.gateway_token' => 'site-gw-token']);
        $this->siteCalls = [];
        $this->flushHeaders();
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->assertContains($this->getJson('/api/v1/website-delegate/'.self::GRANT.'/site')->status(), [401, 403]);
        $this->assertSame([], $this->siteCalls);
    }

    public function test_partner_routes_forward_with_partner_identity_and_hide_internal(): void
    {
        $this->fake('企业超级管理员');
        $this->withHeaders(self::AUTH + ['X-Company-Id' => '101'])->getJson('/api/v1/site-delegate/projects?page=2')->assertOk();
        $r = $this->forwards()[0];
        $this->assertSame('http://site.stub/api/v1/site-delegate/projects?page=2', $r->url());
        $this->assertSame(['12'], $r->header('X-Company-Id'));
        $this->assertSame(['super_admin'], $r->header('X-Company-Role'));
        $this->assertFalse($r->hasHeader('X-Site-Delegate-Grant'));

        $this->siteCalls = [];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/site-delegate/internal/resolve?grant='.self::GRANT)->assertStatus(404);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/site-delegate/INTERNAL/resolve')->assertStatus(404);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/site-delegate//internal/resolve')->assertStatus(400)->assertJsonPath('code', 'BAD_PATH'); // S13-1：最前面就拒绝
        config(['jdy2_guard.path_hygiene' => 'off']); // 关掉最前面那道，原来的守卫自己也要拒绝
        $this->withHeaders(self::AUTH)->getJson('/api/v1/site-delegate//internal/resolve')->assertStatus(404);
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        $this->assertSame([], $this->siteCalls);
    }

    public function test_preview_html_and_csp_are_relayed(): void
    {
        $this->fake('管理员', fn (ClientRequest $r) => str_contains($r->url(), '/internal/resolve')
            ? Http::response(['code' => 'OK', 'data' => ['grant_no' => self::GRANT, 'company_id' => 101]], 200)
            : Http::response('<html>预览</html>', 200, ['Content-Type' => 'text/html; charset=utf-8', 'Content-Security-Policy' => 'sandbox', 'Set-Cookie' => 'a=b']));
        $res = $this->withHeaders(self::AUTH)->get('/api/v1/website-delegate/'.self::GRANT.'/preview/html?page=home');
        $res->assertOk();
        $this->assertStringContainsString('text/html', (string) $res->headers->get('Content-Type'));
        $this->assertSame('sandbox', $res->headers->get('Content-Security-Policy'));
        $this->assertNull($res->headers->get('Set-Cookie'));
    }

    public function test_member_role_is_passed_as_is(): void
    {
        // 普通员工：网关照转、角色如实带过去，能不能用由 site-service 按「是否被指派」判
        $this->fake('员工');
        $this->withHeaders(self::AUTH)->getJson('/api/v1/website-delegate/'.self::GRANT.'/site')->assertOk();
        $this->assertSame(['member'], $this->siteCalls[0]->header('X-Company-Role'));
        $this->assertSame(['member'], $this->forwards()[0]->header('X-Site-Delegate-Role'));
    }
}
