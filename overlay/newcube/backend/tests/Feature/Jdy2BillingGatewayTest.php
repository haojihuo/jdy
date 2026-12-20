<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceBillingFeatures;
use App\Http\Middleware\InjectBillingPlatformMenu;
use App\Http\Middleware\InjectPlanCenterMenu;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 套餐钱包 D 包：网关转发 billing-service、功能开关、菜单注入（overlay 新增文件）。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2BillingGatewayTest
 * 全部用 Http::fake 假装 users / company / billing 三个下游，不连库。
 */
class Jdy2BillingGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|billing-test', 'Accept' => 'application/json'];

    /** @var list<ClientRequest> 打到 billing.stub 的请求 */
    private array $billingCalls = [];

    /**
     * 线上 public/index.php 先建 HTTP Kernel（构造时把 Kernel 的中间件组同步进 Router）再启动 Provider，
     * overlay 各 Provider 在 boot 里往 api 组追加的中间件才留得住。框架默认的测试启动顺序相反（先启动、
     * 第一次发请求时才建 HTTP Kernel，一同步就把追加的中间件冲掉），所以这里按线上的顺序来。
     */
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
            'atomic.billing_gateway_token' => 'gw-token-test',
            'atomic.billing_internal_token' => 'int-token-test',
            'atomic.billing_enforce' => true,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
        ]);
    }

    /**
     * @param  callable(ClientRequest): mixed|null  $billing  billing.stub 的应答；null = 回 200 {code: OK}
     */
    private function fakeDownstream(int $companyId = 12, int $userId = 5, string $identity = '企业超级管理员', bool $platform = false, ?callable $billing = null): void
    {
        // Http::fake 是叠加的（先注册的先命中）；同一个测试里换应答要先换一个干净的工厂
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        Http::fake(function (ClientRequest $request) use ($companyId, $userId, $identity, $platform, $billing) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => $userId, 'company_id' => $companyId, 'username' => 'u', 'identity' => $identity,
                    'company_status' => 'active',
                ], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                $level = $identity === '企业超级管理员' ? 'super_admin' : ($identity === '管理员' ? 'admin' : 'employee');

                return Http::response(['permission_level' => $level, 'perm_keys' => []], 200);
            }
            if (str_contains($url, 'billing.stub')) {
                $this->billingCalls[] = $request;

                return $billing ? $billing($request) : Http::response(['code' => 'OK', 'message' => 'ok', 'data' => []], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function lastBilling(): ClientRequest
    {
        $this->assertNotEmpty($this->billingCalls, '没有请求打到 billing');

        return $this->billingCalls[count($this->billingCalls) - 1];
    }

    // ------------------------------------------------------------------ 企业端转发：请求头

    public function test_enterprise_forward_overwrites_spoofed_identity_headers(): void
    {
        $this->fakeDownstream(12, 5, '管理员');

        // 客户端直连（不经本机反代）时它自己写的 X-Forwarded-For 不算数，转发的是真实来源地址
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeaders(self::AUTH + [
            'X-Company-Id' => '999',
            'X-User-Id' => '888',
            'X-Company-Role' => 'super_admin',
            'X-Platform-Admin' => '1',
            'X-Billing-Gateway-Token' => 'forged',
            'X-Forwarded-For' => '6.6.6.6',
        ])->getJson('/api/v1/billing/overview?month=2026-12')->assertOk()->assertJson(['code' => 'OK']);

        $r = $this->lastBilling();
        $this->assertSame('http://billing.stub/api/v1/billing/overview?month=2026-12', $r->url());
        $this->assertSame(['12'], $r->header('X-Company-Id'));
        $this->assertSame(['5'], $r->header('X-User-Id'));
        $this->assertSame(['admin'], $r->header('X-Company-Role'));
        $this->assertSame(['0'], $r->header('X-Platform-Admin'));
        $this->assertSame(['gw-token-test'], $r->header('X-Billing-Gateway-Token'));
        $this->assertSame(['203.0.113.9'], $r->header('X-Forwarded-For'));
        $this->assertFalse($r->hasHeader('Authorization'));
    }

    public function test_enterprise_roles_map_from_identity(): void
    {
        foreach (['企业超级管理员' => 'super_admin', '管理员' => 'admin', '企业成员' => 'member'] as $identity => $role) {
            GatewayIdentity::flushMemo();
            $this->billingCalls = [];
            $this->fakeDownstream(12, 5, $identity);
            $this->withHeaders(self::AUTH)->getJson('/api/v1/billing/wallet')->assertOk();
            $this->assertSame([$role], $this->lastBilling()->header('X-Company-Role'), $identity);
        }
    }

    public function test_enterprise_post_body_forwarded_verbatim(): void
    {
        $this->fakeDownstream();
        $raw = '{"type":"UPGRADE","sku_code":"PRO_YEAR","cycle":"year","note":"中文 / é"}';

        $this->call('POST', '/api/v1/billing/quote', [], [], [], $this->serverHeaders(self::AUTH + ['Content-Type' => 'application/json']), $raw)
            ->assertOk();

        $r = $this->lastBilling();
        $this->assertSame('POST', $r->method());
        $this->assertSame($raw, $r->body());
        $this->assertStringContainsString('application/json', $r->header('Content-Type')[0] ?? '');
    }

    public function test_enterprise_multipart_receipt_upload_is_rebuilt(): void
    {
        $this->fakeDownstream();
        $file = UploadedFile::fake()->createWithContent('回单.png', 'PNGDATA');

        $this->withHeaders(self::AUTH)->post('/api/v1/billing/recharges/R2026/receipt', ['remark' => 'r1', 'file' => $file])
            ->assertOk();

        $r = $this->lastBilling();
        // 按字段 + 文件重新拼的 multipart（Guzzle 的 Content-Type 带 boundary，是发送时才加的，这里看拼出来的各段）
        $parts = collect($r->data())->keyBy('name');
        $this->assertSame('PNGDATA', $parts['file']['contents']);
        $this->assertSame('回单.png', $parts['file']['filename']);
        $this->assertSame('r1', $parts['remark']['contents']);
        $this->assertSame(['12'], $r->header('X-Company-Id'));
    }

    public function test_enterprise_requires_login(): void
    {
        $this->fakeDownstream();
        $this->getJson('/api/v1/billing/overview')->assertStatus(401);
        $this->assertSame([], $this->billingCalls);
    }

    public function test_path_traversal_is_rejected(): void
    {
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing/orders/..%2F..%2Finternal')->assertStatus(400)->assertJsonPath('code', 'BAD_PATH'); // S13-1：最前面就拒绝
        config(['jdy2_guard.path_hygiene' => 'off']); // 关掉最前面那道，原来的守卫自己也要拒绝
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing/orders/..%2F..%2Finternal')->assertStatus(404);
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        $this->assertSame([], $this->billingCalls);
    }

    // ------------------------------------------------------------------ 错误透传 / 不可用

    public function test_billing_errors_pass_through_unchanged(): void
    {
        $body = ['code' => 'INSUFFICIENT_BALANCE', 'message' => '余额不足', 'data' => ['need_cents' => 100, 'balance_cents' => 3]];
        $this->fakeDownstream(billing: fn () => Http::response($body, 402));

        $this->withHeaders(self::AUTH)->postJson('/api/v1/billing/orders/O1/pay', ['use_gift' => true])
            ->assertStatus(402)->assertExactJson($body);

        $forbidden = ['code' => 'FINANCE_FORBIDDEN', 'message' => '没有财务权限', 'data' => null];
        $this->billingCalls = [];
        $this->fakeDownstream(billing: fn () => Http::response($forbidden, 403));
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing/wallet')->assertStatus(403)->assertExactJson($forbidden);

        $this->fakeDownstream(billing: fn () => Http::response(['code' => 'X', 'message' => 'boom'], 500));
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing/wallet')->assertStatus(500)->assertExactJson(['code' => 'X', 'message' => 'boom']);
    }

    public function test_billing_down_returns_503_billing_unavailable(): void
    {
        $this->fakeDownstream(billing: function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
        });
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing/overview')
            ->assertStatus(503)->assertJson(['code' => 'BILLING_UNAVAILABLE']);

        // nginx 层的 502 HTML（fpm 挂了）也算不可用
        $this->fakeDownstream(billing: fn () => Http::response('<html>502 Bad Gateway</html>', 502, ['Content-Type' => 'text/html']));
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing/overview')
            ->assertStatus(503)->assertJson(['code' => 'BILLING_UNAVAILABLE']);
    }

    public function test_not_configured_returns_503(): void
    {
        config(['atomic.billing_gateway_token' => '']);
        $this->fakeDownstream();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing/overview')
            ->assertStatus(503)->assertJson(['code' => 'BILLING_UNAVAILABLE']);
        $this->assertSame([], $this->billingCalls);
    }

    // ------------------------------------------------------------------ 平台端

    public function test_admin_blocked_for_non_platform_company_admin(): void
    {
        $this->fakeDownstream(12, 5, '企业超级管理员', platform: false);
        $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '1'])->getJson('/api/v1/billing/admin/companies')
            ->assertStatus(403)->assertJson(['code' => 'PLATFORM_ONLY']);
        $this->assertSame([], $this->billingCalls);
    }

    public function test_admin_blocked_for_platform_company_member(): void
    {
        $this->fakeDownstream(1, 5, '企业成员', platform: true);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/billing/admin/credits', ['amount_cents' => 1])
            ->assertStatus(403)->assertJson(['code' => 'PLATFORM_ONLY']);
        $this->assertSame([], $this->billingCalls);
    }

    public function test_admin_case_variant_cannot_bypass(): void
    {
        $this->fakeDownstream(12, 5, '企业超级管理员', platform: false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing//Admin/companies')->assertStatus(400)->assertJsonPath('code', 'BAD_PATH'); // S13-1：最前面就拒绝
        config(['jdy2_guard.path_hygiene' => 'off']); // 关掉最前面那道，原来的守卫自己也要拒绝
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing//Admin/companies')->assertStatus(403);
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        $this->assertSame([], $this->billingCalls);
    }

    public function test_admin_allowed_for_platform_admin_with_header(): void
    {
        $this->fakeDownstream(1, 7, '管理员', platform: true);
        $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '0', 'X-Company-Id' => '55'])
            ->getJson('/api/v1/billing/admin/companies?keyword=abc')->assertOk();

        $r = $this->lastBilling();
        $this->assertSame('http://billing.stub/api/v1/billing/admin/companies?keyword=abc', $r->url());
        $this->assertSame(['1'], $r->header('X-Platform-Admin'));
        $this->assertSame(['1'], $r->header('X-Company-Id'));
        $this->assertSame(['admin'], $r->header('X-Company-Role'));
    }

    public function test_admin_denied_when_platform_unknown(): void
    {
        // company-service 不通 → 不知道是不是平台企业 → 平台端拒绝（fail-closed）
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'identity' => '企业超级管理员'], 200);
            }
            if (str_contains($url, 'billing.stub')) {
                $this->billingCalls[] = $request;

                return Http::response(['code' => 'OK'], 200);
            }

            return Http::response('down', 500);
        });
        $this->withHeaders(self::AUTH)->getJson('/api/v1/billing/admin/companies')->assertStatus(403);
        $this->assertSame([], $this->billingCalls);
    }

    // ------------------------------------------------------------------ 支付回调

    public function test_notify_forwards_raw_body_and_signature_headers(): void
    {
        $this->fakeDownstream(billing: fn () => Http::response('success', 200, ['Content-Type' => 'text/plain']));
        $raw = "{\"id\":\"EV-1\",\"resource\":{\"ciphertext\":\"a+b/c==\"}}  \n";

        $resp = $this->call('POST', '/api/v1/pay/notify/WECHAT_PAY?x=1', [], [], [], $this->serverHeaders([
            'Content-Type' => 'application/json; charset=utf-8',
            'Wechatpay-Signature' => 'SIG==',
            'Wechatpay-Timestamp' => '1700000000',
            'Wechatpay-Nonce' => 'n1',
            'Wechatpay-Serial' => 'S1',
            'X-Company-Id' => '12',
            'X-User-Id' => '5',
            'X-Platform-Admin' => '1',
            'X-Billing-Gateway-Token' => 'forged',
            'Authorization' => 'Bearer stolen',
        ]), $raw);

        $resp->assertOk();
        $this->assertSame('success', $resp->getContent());
        $this->assertStringContainsString('text/plain', (string) $resp->headers->get('Content-Type'));

        $r = $this->lastBilling();
        $this->assertSame('http://billing.stub/api/v1/pay/notify/WECHAT_PAY?x=1', $r->url());
        $this->assertSame($raw, $r->body());
        $this->assertSame(['application/json; charset=utf-8'], $r->header('Content-Type'));
        $this->assertSame(['SIG=='], $r->header('Wechatpay-Signature'));
        $this->assertSame(['1700000000'], $r->header('Wechatpay-Timestamp'));
        $this->assertSame(['S1'], $r->header('Wechatpay-Serial'));
        $this->assertSame(['gw-token-test'], $r->header('X-Billing-Gateway-Token'));
        $this->assertSame(['0'], $r->header('X-Company-Id'));
        $this->assertSame(['0'], $r->header('X-User-Id'));
        $this->assertSame(['0'], $r->header('X-Platform-Admin'));
        $this->assertFalse($r->hasHeader('Authorization'));
    }

    public function test_notify_form_body_verbatim(): void
    {
        $this->fakeDownstream(billing: fn () => Http::response('fail', 400, ['Content-Type' => 'text/plain']));
        $raw = 'notify_id=1&sign=ab%2Bcd%3D%3D&trade_status=TRADE_SUCCESS&subject=%E5%85%85%E5%80%BC';

        $resp = $this->call('POST', '/api/v1/pay/notify/ALIPAY', [], [], [], $this->serverHeaders([
            'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8',
        ]), $raw);

        $resp->assertStatus(400);
        $this->assertSame('fail', $resp->getContent());
        $this->assertSame($raw, $this->lastBilling()->body());
    }

    public function test_notify_billing_down_returns_503(): void
    {
        $this->fakeDownstream(billing: function () {
            throw new \Illuminate\Http\Client\ConnectionException('refused');
        });
        $this->call('POST', '/api/v1/pay/notify/ALIPAY', [], [], [], $this->serverHeaders(['Content-Type' => 'text/plain']), 'x')
            ->assertStatus(503)->assertJson(['code' => 'BILLING_UNAVAILABLE']);
    }

    // ------------------------------------------------------------------ 功能开关

    public function test_feature_route_table(): void
    {
        $cases = [
            ['POST', 'ai-generator/sessions/3/pipeline/stream', 'f_ai_studio'],
            ['PUT', 'ai-generator/systems/3/access-members', 'f_ai_studio'],
            ['GET', 'ai-generator/systems', null],
            ['POST', 'ai-generator/insight/sessions/1/chat', 'f_ai_insight'],
            ['POST', 'ai-generator/tools/draft', 'f_ai_tools'],
            ['POST', 'pages/5/assistant/messages', 'f_page_assist'],
            ['GET', 'pages/5/assistant/state', null],
            ['POST', 'pages/5/query', null],
            ['POST', 'pages', 'f_custom_page'],
            ['POST', 'data-factory/flows', 'f_data_factory'],
            ['GET', 'data-factory/flows', null],
            ['POST', 'docgen/rules', 'f_docgen'],
            ['GET', 'weboffice/config', 'f_weboffice'],
            ['POST', 'survey/surveys', 'f_survey'],
            ['POST', 'survey-public/s/abc/submit', null],
            ['POST', 'print-templates', 'f_print_designer'],
            ['POST', 'print-templates/3/export', null],
            ['POST', 'forms/instances', null],
            ['POST', 'billing/orders', null],
        ];
        foreach ($cases as [$m, $p, $want]) {
            $this->assertSame($want, EnforceBillingFeatures::featureFor($m, $p), "$m $p");
        }
    }

    private function snapshotFake(array|\Closure $snapshot, bool $platform = false): void
    {
        $this->fakeDownstream(12, 5, '企业超级管理员', $platform, function (ClientRequest $r) use ($snapshot) {
            if (str_contains($r->url(), '/internal/billing/entitlements/')) {
                return $snapshot instanceof \Closure ? $snapshot($r) : Http::response(['code' => 'OK', 'data' => $snapshot], 200);
            }

            return Http::response(['code' => 'OK'], 200);
        });
    }

    private function runFeature(string $method, string $path, ?int $companyId = 12): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/api/v1/'.$path, $method);
        if ($companyId !== null) {
            $request->attributes->set('company_id', $companyId);
            $request->attributes->set('user_id', 5);
        }

        return (new EnforceBillingFeatures)->handle($request, fn () => response()->json(['passed' => true]));
    }

    public function test_feature_off_blocks_write_with_403(): void
    {
        $this->snapshotFake(['exempt' => false, 'enforce' => true, 'features' => ['f_data_factory' => 0, 'f_weboffice' => 0]]);

        $resp = $this->runFeature('POST', 'data-factory/flows');
        $this->assertSame(403, $resp->getStatusCode());
        $body = json_decode($resp->getContent(), true);
        $this->assertSame('FEATURE_NOT_IN_PLAN', $body['code']);
        $this->assertSame(['feature' => 'f_data_factory', 'name' => '数据工厂', 'upgrade_to' => 'BASIC'], $body['data']);

        // 读照常
        $this->assertSame(200, $this->runFeature('GET', 'data-factory/flows')->getStatusCode());
        // weboffice 连读也拦（打开文档本身就是成本）
        $this->assertSame(403, $this->runFeature('GET', 'weboffice/files/1/config')->getStatusCode());

        // 内部口令带上了
        $r = $this->lastBilling();
        $this->assertSame(['int-token-test'], $r->header('X-Billing-Internal-Token'));
        $this->assertSame('http://billing.stub/api/v1/internal/billing/entitlements/12', $r->url());
    }

    public function test_feature_snapshot_cached_60s(): void
    {
        $this->snapshotFake(['features' => ['f_docgen' => 0]]);
        $this->runFeature('POST', 'docgen/rules');
        $this->runFeature('POST', 'docgen/rules');
        $this->runFeature('PUT', 'docgen/rules/1');
        $this->assertCount(1, $this->billingCalls);
    }

    public function test_feature_on_passes(): void
    {
        $this->snapshotFake(['features' => ['f_data_factory' => 1]]);
        $this->assertSame(200, $this->runFeature('POST', 'data-factory/flows')->getStatusCode());
    }

    public function test_feature_exempt_short_circuits(): void
    {
        $this->snapshotFake(['exempt' => true, 'features' => ['f_data_factory' => 0]]);
        $this->assertSame(200, $this->runFeature('POST', 'data-factory/flows')->getStatusCode());
    }

    public function test_feature_snapshot_enforce_false_passes(): void
    {
        $this->snapshotFake(['exempt' => false, 'enforce' => false, 'features' => ['f_data_factory' => 0]]);
        $this->assertSame(200, $this->runFeature('POST', 'data-factory/flows')->getStatusCode());
    }

    public function test_feature_fail_open_when_billing_down(): void
    {
        $this->snapshotFake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('refused');
        });
        $this->assertSame(200, $this->runFeature('POST', 'data-factory/flows')->getStatusCode());

        $this->snapshotFake(fn () => Http::response('<html>', 502));
        $this->assertSame(200, $this->runFeature('POST', 'data-factory/flows')->getStatusCode());
    }

    public function test_feature_fail_open_without_token_or_switch(): void
    {
        $this->snapshotFake(['features' => ['f_data_factory' => 0]]);
        config(['atomic.billing_internal_token' => '']);
        $this->assertSame(200, $this->runFeature('POST', 'data-factory/flows')->getStatusCode());

        config(['atomic.billing_internal_token' => 'int-token-test', 'atomic.billing_enforce' => false]);
        $this->assertSame(200, $this->runFeature('POST', 'data-factory/flows')->getStatusCode());
        $this->assertSame([], $this->billingCalls);
    }

    public function test_feature_skips_platform_company(): void
    {
        $this->snapshotFake(['features' => ['f_data_factory' => 0]], platform: true);
        $this->assertSame(200, $this->runFeature('POST', 'data-factory/flows')->getStatusCode());
        $this->assertSame([], $this->billingCalls);
    }

    public function test_feature_skips_without_company(): void
    {
        $this->snapshotFake(['features' => ['f_weboffice' => 0]]);
        $this->assertSame(200, $this->runFeature('POST', 'weboffice/callback', null)->getStatusCode());
    }

    public function test_feature_middleware_is_on_api_routes(): void
    {
        // 真实路由：/api/v1/docgen/* 过 api 组时被功能开关拦下，请求不会转发到 docgen
        config(['jdy2_guard.docgen_gateway_token' => 'dg', 'atomic.docgen_url' => 'http://docgen.stub']);
        $this->snapshotFake(['features' => ['f_docgen' => 0]]);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/docgen/rules', ['a' => 1])
            ->assertStatus(403)->assertJson(['code' => 'FEATURE_NOT_IN_PLAN', 'data' => ['feature' => 'f_docgen']]);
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

    private function seedPlatform(int $companyId, bool $platform): void
    {
        Cache::put('company_subscription_snapshot:'.$companyId, ['is_platform' => $platform], 60);
    }

    public function test_platform_menus_injected_for_platform_admin(): void
    {
        Http::fake();
        $this->seedPlatform(1, true);
        $menus = [
            ['routeKey' => 'home', 'icon' => 'mdi:home'],
            ['routeKey' => 'platform-manage', 'icon' => 'x', 'children' => [['routeKey' => 'platform-manage_package-config']]],
            ['routeKey' => 'user-center'],
        ];
        $mw = new InjectBillingPlatformMenu;
        $resp = $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]));
        $out = $resp->getData(true)['menus'];
        $keys = array_column($out[1]['children'], 'routeKey');
        $this->assertSame([
            'platform-manage_package-config',
            'platform-manage_billing-plans',
            'platform-manage_billing-meters',
            'platform-manage_billing-companies',
            'platform-manage_billing-finance',
            'platform-manage_billing-reports',
        ], $keys);

        // 再过一遍不重复
        $again = $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => $out]))->getData(true)['menus'];
        $this->assertCount(6, $again[1]['children']);
    }

    public function test_platform_menus_parent_created_when_missing(): void
    {
        Http::fake();
        $this->seedPlatform(1, true);
        $menus = [['routeKey' => 'home'], ['routeKey' => 'user-center']];
        $out = (new InjectBillingPlatformMenu)->handle($this->menuRequest(1, '管理员'), fn () => new JsonResponse(['menus' => $menus]))
            ->getData(true)['menus'];
        $this->assertSame(['home', 'platform-manage', 'user-center'], array_column($out, 'routeKey'));
        $this->assertCount(5, $out[1]['children']);
    }

    public function test_platform_menus_not_injected_for_others(): void
    {
        Http::fake();
        $menus = [['routeKey' => 'home']];
        // 普通企业的超管
        $this->seedPlatform(12, false);
        $out = (new InjectBillingPlatformMenu)->handle($this->menuRequest(12, '企业超级管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
        $this->assertSame($menus, $out);
        // 平台企业的普通成员
        GatewayIdentity::flushMemo();
        $this->seedPlatform(1, true);
        $out = (new InjectBillingPlatformMenu)->handle($this->menuRequest(1, '企业成员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
        $this->assertSame($menus, $out);
    }

    public function test_plan_center_renamed_and_hidden_for_platform(): void
    {
        Http::fake(function (ClientRequest $r) {
            return Http::response(['is_platform' => ($r->header('X-Company-Id')[0] ?? '') === '1'], 200);
        });
        $mw = new InjectPlanCenterMenu;

        // 普通企业：新增「费用中心」，routeKey 不变，排在 user-center 之前
        $out = $mw->handle($this->menuRequest(12, '企业成员'), fn () => new JsonResponse(['menus' => [['routeKey' => 'home'], ['routeKey' => 'user-center']]]))
            ->getData(true)['menus'];
        $this->assertSame(['home', 'plan-center', 'user-center'], array_column($out, 'routeKey'));
        $this->assertSame('费用中心', $out[1]['title']);

        // 模板里已有 plan-center（旧标题）：标题统一改掉
        $out = $mw->handle($this->menuRequest(12, '企业成员'), fn () => new JsonResponse(['menus' => [['routeKey' => 'plan-center', 'i18nKey' => 'route.plan-center', 'title' => '套餐中心']]]))
            ->getData(true)['menus'];
        $this->assertSame('费用中心', $out[0]['title']);
        $this->assertArrayNotHasKey('i18nKey', $out[0]);

        // 平台企业：不下发（模板里有也去掉）
        config(['jdy2_guard.plan_center_for_platform' => false]);
        $out = $mw->handle($this->menuRequest(1, '企业超级管理员'), fn () => new JsonResponse(['menus' => [['routeKey' => 'plan-center'], ['routeKey' => 'platform-manage']]]))
            ->getData(true)['menus'];
        $this->assertSame(['platform-manage'], array_column($out, 'routeKey'));
    }

    // ------------------------------------------------------------------ 路由

    public function test_routes_registered_without_subscription_guard(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes());
        $find = fn (string $uri) => $routes->first(fn ($r) => $r->uri() === $uri);

        $ent = $find('api/v1/billing/{path?}');
        $adm = $find('api/v1/billing/admin/{path?}');
        $notify = $find('api/v1/pay/notify/{channel}');
        $this->assertNotNull($ent);
        $this->assertNotNull($adm);
        $this->assertNotNull($notify);
        foreach ([$ent, $adm] as $r) {
            $mws = $r->gatherMiddleware();
            $this->assertContains('users.service.token.auth', $mws);
            $this->assertNotContains('subscription.write.guard', $mws);
        }
        $this->assertNotContains('users.service.token.auth', $notify->gatherMiddleware());
        $this->assertSame(['POST'], $notify->methods());
    }

    /** @param array<string, string> $headers */
    private function serverHeaders(array $headers): array
    {
        $server = [];
        foreach ($headers as $k => $v) {
            $key = strtoupper(str_replace('-', '_', $k));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $v;
        }

        return $server;
    }
}
