<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectOpsConfigMenu;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Providers\Jdy2AdminMenuServiceProvider;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\OpsConfigSnapshot;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 平台后台 W4：功能配置总览（overlay 新增文件）—— GET /api/v1/ops/config/status、POST /api/v1/ops/config/probe、「系统设置」菜单注入。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2OpsConfigGatewayTest
 * Http::fake 假装 users / company；快照与触发目录用 sys_get_temp_dir() 下的临时目录，不碰 /opt/jdy2。
 */
class Jdy2OpsConfigGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|ops-config-test', 'Accept' => 'application/json'];

    /** 网关 config 里的「密钥」：响应里任何地方都不许出现 */
    private const GW_SECRET = 'gw-secret-token-value-0001';

    private string $dir = '';

    /** 同 Jdy2BillingGatewayTest：按线上顺序先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住 */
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
        $this->dir = sys_get_temp_dir().'/jdy2-w4-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/probe', 0770, true);
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.billing_gateway_token' => self::GW_SECRET,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_ops_config.enabled' => true,
            'jdy2_ops_config.status_file' => $this->dir.'/config-status.json',
            'jdy2_ops_config.probe_dir' => $this->dir.'/probe',
            'jdy2_ops_config.stale_seconds' => 900,
            'jdy2_ops_config.probe_min_interval' => 60,
        ]);
        OpsConfigSnapshot::flush();
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (array_merge(glob($this->dir.'/probe/*') ?: [], glob($this->dir.'/*') ?: []) as $f) {
                is_dir($f) ? @rmdir($f) : @unlink($f);
            }
            @rmdir($this->dir.'/probe');
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function fakeDownstream(int $companyId = 1, string $identity = '企业超级管理员', bool $platform = true): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        Http::fake(function (ClientRequest $request) use ($companyId, $identity, $platform) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => $companyId, 'username' => 'u', 'identity' => $identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                $level = $identity === '企业超级管理员' ? 'super_admin' : ($identity === '管理员' ? 'admin' : 'employee');

                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** 一份与 config-status.sh 产物同形的快照 */
    private function snapshot(array $override = []): array
    {
        return array_replace([
            'schema' => 1,
            'registry_version' => 't',
            'generated_ts' => time() - 30,
            'generated_at' => '2026-12-08T10:00:00+08:00',
            'duration_ms' => 500,
            'groups' => [['id' => 'channel', 'title' => '消息与通道']],
            'pages' => ['sys-channels' => '消息与通道'],
            'sources' => [['id' => 'conf', 'label' => 'jdy2.conf', 'state' => 'present', 'mtime' => 1765000000, 'path' => '/opt/jdy2/jdy2.conf']],
            'summary' => ['red' => 1, 'bogus' => 9],
            'modules' => [[
                'id' => 'sms', 'title' => '短信', 'group' => 'channel', 'kind' => 'env', 'page' => 'sys-channels', 'status' => 'red',
                'conclusion' => '开着但不可用', 'messages' => [['level' => 'red', 'text' => '短信通道未配置']],
                'keys' => [
                    ['src' => 'users', 'key' => 'SMS_DRIVER', 'label' => '短信驱动', 'secret' => false, 'state' => 'SET', 'value' => 'log'],
                    ['src' => 'conf', 'key' => 'JDY2_SMS_BAO_PASSWORD', 'label' => '口令', 'secret' => true, 'state' => 'SET', 'value' => 'leaked-secret-1'],
                    ['src' => 'conf', 'key' => 'JDY2_DB_PASS', 'label' => '库口令', 'secret' => false, 'state' => 'SET', 'value' => 'leaked-secret-2'],
                    ['src' => 'conf', 'key' => 'JDY2_GATEWAY_TOKEN_ENFORCE', 'label' => '开关', 'secret' => false, 'state' => 'SET', 'value' => 'true'],
                    ['src' => 'conf', 'key' => 'JDY2_MP_APPID', 'label' => 'AppID', 'secret' => false, 'state' => 'SET', 'value' => 'wxba***', 'masked' => true],
                ],
                'probes' => [['id' => 'gotenberg', 'label' => 'Gotenberg', 'ok' => false, 'code' => 0, 'detail' => '连不上', 'raw_body' => 'x']],
                'actions' => [['id' => 'sms-test', 'label' => '测试发送', 'available' => false, 'reason' => '未配置']],
                'configure' => ['how' => 'SSH', 'script' => '03-backend.sh', 'link' => '/platform-manage/billing-plans'],
                'extra_field' => 'should-be-dropped',
            ]],
        ], $override);
    }

    private function writeSnapshot(array $snap): void
    {
        file_put_contents($this->dir.'/config-status.json', json_encode($snap, JSON_UNESCAPED_UNICODE));
    }

    // ------------------------------------------------------------------ 权限

    public function test_status_ok_for_platform_super_admin(): void
    {
        $this->fakeDownstream(1, '企业超级管理员', true);
        $this->writeSnapshot($this->snapshot());
        $r = $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertOk()
            ->assertJsonPath('code', 'OK')->assertJsonPath('data.state', 'ok')->assertJsonPath('data.fresh', true)
            ->assertJsonPath('data.modules.0.status', 'red')->assertJsonPath('data.modules.0.keys.0.value', 'log');
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }

    public function test_status_ok_for_platform_admin(): void
    {
        $this->fakeDownstream(1, '管理员', true);
        $this->writeSnapshot($this->snapshot());
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertOk()->assertJsonPath('data.state', 'ok');
    }

    public function test_status_forbidden_for_platform_member(): void
    {
        $this->fakeDownstream(1, '企业成员', true);
        $this->writeSnapshot($this->snapshot());
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertStatus(403)->assertJsonMissingPath('data');
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/config/probe')->assertStatus(403);
        $this->assertFileDoesNotExist($this->dir.'/probe/request');
    }

    public function test_status_forbidden_for_other_company_super_admin(): void
    {
        $this->fakeDownstream(12, '企业超级管理员', false);
        $this->writeSnapshot($this->snapshot());
        $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '1', 'X-Company-Id' => '1'])->getJson('/api/v1/ops/config/status')->assertStatus(403);
        // 大小写变体也进同一条规则
        $this->assertContains($this->withHeaders(self::AUTH)->getJson('/api/v1/OPS/config/status')->status(), [403, 404]);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/config/probe')->assertStatus(403);
    }

    public function test_requires_login(): void
    {
        Http::fake(fn () => Http::response(['message' => 'Unauthenticated.'], 401));
        $this->getJson('/api/v1/ops/config/status')->assertStatus(401);
        $this->postJson('/api/v1/ops/config/probe')->assertStatus(401);
    }

    public function test_disabled_is_404(): void
    {
        $this->fakeDownstream();
        config(['jdy2_ops_config.enabled' => false]);
        $this->writeSnapshot($this->snapshot());
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertStatus(404);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/config/probe')->assertStatus(404);
    }

    // ------------------------------------------------------------------ 快照：fail-closed 与脱敏

    public function test_missing_snapshot_is_unknown_not_ok(): void
    {
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertOk()
            ->assertJsonPath('data.state', 'missing')->assertJsonPath('data.fresh', false)->assertJsonPath('data.modules', []);
    }

    public function test_stale_snapshot_is_flagged(): void
    {
        $this->fakeDownstream();
        $this->writeSnapshot($this->snapshot(['generated_ts' => time() - 3600]));
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertOk()
            ->assertJsonPath('data.state', 'stale')->assertJsonPath('data.fresh', false);
    }

    public function test_invalid_and_error_snapshots(): void
    {
        $this->fakeDownstream();
        file_put_contents($this->dir.'/config-status.json', '{not json');
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertOk()->assertJsonPath('data.state', 'invalid');
        $this->writeSnapshot(['schema' => 1, 'generated_ts' => time(), 'error' => 'secret_scan_failed', 'modules' => [['id' => 'x', 'keys' => [['key' => 'A', 'value' => 'leak']]]]]);
        $r = $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertOk()
            ->assertJsonPath('data.state', 'secret_scan_failed')->assertJsonPath('data.modules', []);
        $this->assertStringNotContainsString('leak', $r->getContent());
    }

    public function test_projection_drops_secret_values_and_unknown_fields(): void
    {
        $this->fakeDownstream();
        $this->writeSnapshot($this->snapshot());
        $r = $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertOk();
        $body = $r->getContent();
        foreach (['leaked-secret-1', 'leaked-secret-2', 'should-be-dropped', 'raw_body', '/opt/jdy2/jdy2.conf', 'bogus'] as $needle) {
            $this->assertStringNotContainsString($needle, $body, $needle.' 不该出现在响应里');
        }
        $keys = $r->json('data.modules.0.keys');
        $this->assertArrayNotHasKey('value', $keys[1], 'secret=true 的不给值');
        $this->assertArrayNotHasKey('value', $keys[2], '键名像密钥的（*_PASS）不给值，哪怕快照说不是密钥');
        $this->assertSame('true', $keys[3]['value'], '*_TOKEN_ENFORCE 这类开关只放过 true/false');
        $this->assertSame('wxba***', $keys[4]['value']);
        $this->assertTrue($keys[4]['masked']);
        $this->assertSame('/platform-manage/billing-plans', $r->json('data.modules.0.configure.link'));
        $this->assertFalse($r->json('data.modules.0.actions.0.available'));
    }

    public function test_bad_link_and_ids_are_neutralised(): void
    {
        $snap = $this->snapshot();
        $snap['modules'][0]['configure']['link'] = 'javascript:alert(1)';
        $snap['modules'][0]['configure']['script'] = '../../etc/passwd';
        $snap['modules'][0]['id'] = '<img src=x>';
        $out = OpsConfigSnapshot::project($snap);
        $this->assertNull($out['modules'][0]['configure']['link']);
        $this->assertNull($out['modules'][0]['configure']['script']);
        $this->assertSame('', $out['modules'][0]['id']);
    }

    public function test_gateway_secret_in_snapshot_rejects_whole_response(): void
    {
        $this->fakeDownstream();
        $snap = $this->snapshot();
        $snap['modules'][0]['note'] = 'oops '.self::GW_SECRET;
        $this->writeSnapshot($snap);
        $r = $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertOk()->assertJsonPath('data.state', 'scan_failed')
            ->assertJsonPath('data.modules', []);
        $this->assertStringNotContainsString(self::GW_SECRET, $r->getContent());
    }

    public function test_response_never_contains_gateway_config_secrets(): void
    {
        $this->fakeDownstream();
        $this->writeSnapshot($this->snapshot());
        $body = $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertOk()->getContent();
        $walk = function ($node, string $leaf) use (&$walk, $body): void {
            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    $walk($v, (string) $k);
                }

                return;
            }
            if (is_string($node) && strlen($node) >= 8 && preg_match('/(pass|secret|token|key|salt|private)/i', $leaf) === 1) {
                $this->assertStringNotContainsString($node, $body, "config 的 {$leaf} 出现在响应里");
            }
        };
        $walk(config()->all(), '');
    }

    // ------------------------------------------------------------------ 立即探测

    public function test_probe_creates_trigger_once_and_throttles(): void
    {
        $this->fakeDownstream(1, '管理员', true);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/config/probe', ['path' => '/etc/passwd'])->assertOk()->assertJsonPath('data.state', 'queued');
        $this->assertFileExists($this->dir.'/probe/request');
        $this->assertSame('', file_get_contents($this->dir.'/probe/request'), '触发文件是空的，请求体一概不写');
        // 还没被 cron 处理 → pending，不重复建
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/config/probe')->assertOk()->assertJsonPath('data.state', 'pending');
        $this->withHeaders(self::AUTH)->getJson('/api/v1/ops/config/status')->assertJsonPath('data.probe_pending', true);
        // cron 处理掉之后，间隔内再点 → 429
        unlink($this->dir.'/probe/request');
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/config/probe')->assertStatus(429)->assertJsonPath('code', 'PROBE_TOO_FREQUENT');
        $this->assertFileDoesNotExist($this->dir.'/probe/request');
    }

    public function test_probe_unavailable_when_dir_missing_or_symlink(): void
    {
        $this->fakeDownstream();
        config(['jdy2_ops_config.probe_dir' => $this->dir.'/nope']);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/ops/config/probe')->assertStatus(503)->assertJsonPath('code', 'PROBE_UNAVAILABLE');

        @symlink($this->dir.'/probe', $this->dir.'/link');
        config(['jdy2_ops_config.probe_dir' => $this->dir.'/link']);
        $this->assertSame('unavailable', OpsConfigSnapshot::requestProbe());
        @unlink($this->dir.'/link');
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
        Http::fake();
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        Cache::put('company_subscription_snapshot:12', ['is_platform' => false], 60);
        $menus = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_ai-models']]], ['routeKey' => 'user-center']];
        $mw = new InjectOpsConfigMenu;

        foreach (['企业超级管理员', '管理员'] as $who) {
            GatewayIdentity::flushMemo();
            $out = $mw->handle($this->menuRequest(1, $who), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
            $this->assertSame(array_merge(['platform-manage_ai-models'], array_column(InjectOpsConfigMenu::ITEMS, 'routeKey')), array_column($out[1]['children'], 'routeKey'));
            $again = $mw->handle($this->menuRequest(1, $who), fn () => new JsonResponse(['menus' => $out]))->getData(true)['menus'];
            $this->assertCount(9, $again[1]['children'], '再过一遍不重复');
        }
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业成员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(12, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
        config(['jdy2_ops_config.enabled' => false]);
        GatewayIdentity::flushMemo();
        $this->assertSame($menus, $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus']);
    }

    public function test_menu_grouped_under_g_system(): void
    {
        Http::fake();
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        $menus = [['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_ai-models']]]];
        $out = (new InjectOpsConfigMenu)->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
        $conf = config('jdy2_platform_menu');
        $conf['enabled'] = true;
        $grouped = Jdy2PlatformMenuGrouper::group($out, $conf);
        $pm = $grouped[0]['children'];
        $sys = array_values(array_filter($pm, fn ($n) => ($n['routeKey'] ?? '') === 'platform-manage_g-system'));
        $this->assertCount(1, $sys);
        $this->assertSame(array_column(InjectOpsConfigMenu::ITEMS, 'routeKey'), array_column($sys[0]['children'], 'routeKey'));
        $this->assertEmpty(array_filter($pm, fn ($n) => ($n['routeKey'] ?? '') === 'platform-manage_g-other'), 'sys-* 不该落进「其他」');
    }

    public function test_every_menu_key_registered_in_g_system(): void
    {
        $sys = null;
        foreach ((array) config('jdy2_platform_menu.groups') as $g) {
            if (($g['key'] ?? '') === 'platform-manage_g-system') {
                $sys = $g['items'];
            }
        }
        $this->assertIsArray($sys);
        foreach (InjectOpsConfigMenu::ITEMS as $item) {
            $this->assertContains($item['routeKey'], $sys);
        }
    }

    public function test_menu_injector_order_on_real_app(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $check = function () use ($router): void {
            $api = array_values($router->getMiddlewareGroups()['api'] ?? []);
            $i = array_search(InjectOpsConfigMenu::class, $api, true);
            $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
            $this->assertNotFalse($i, 'InjectOpsConfigMenu 应已挂进 api 组');
            $this->assertCount(1, array_keys($api, InjectOpsConfigMenu::class, true));
            $this->assertNotFalse($g);
            $this->assertGreaterThan($g, $i, 'InjectOpsConfigMenu 必须在 Grouper 内层（先注入、后分组）');
        };
        $check();
        // M1 的 place() 再跑一次也不会把顺序弄反
        Jdy2AdminMenuServiceProvider::place($router);
        $check();
        \App\Providers\Jdy2OpsConfigServiceProvider::place($router);
        $check();
    }

    public function test_routes_registered(): void
    {
        $uris = [];
        foreach ($this->app->make(Router::class)->getRoutes() as $route) {
            $uris[] = implode('|', $route->methods()).' '.$route->uri();
        }
        $this->assertNotEmpty(array_filter($uris, fn ($u) => str_contains($u, 'GET') && str_ends_with($u, ' api/v1/ops/config/status')));
        $this->assertNotEmpty(array_filter($uris, fn ($u) => str_contains($u, 'POST') && str_ends_with($u, ' api/v1/ops/config/probe')));
        $this->assertEmpty(array_filter($uris, fn ($u) => str_contains($u, 'ops/config') && preg_match('/\b(PUT|PATCH|DELETE)\b/', $u)), '第一波没有任何改配置的接口');
    }
}
