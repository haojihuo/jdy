<?php

namespace Tests\Feature;

use App\Domain\Menus\MenuAssemblyService;
use App\Http\Controllers\Api\V1\Jdy2CompanyHoldController;
use App\Http\Middleware\EnforceBillingFeatures;
use App\Http\Middleware\EnforceMarketLicense;
use App\Http\Middleware\Jdy2CompanyHoldGate;
use App\Http\Middleware\Jdy2FileLinkFilter;
use App\Http\Middleware\Jdy2OpsPerm;
use App\Providers\Jdy2CompanyHoldServiceProvider;
use App\Support\Jdy2\CompanyHold;
use App\Support\Jdy2\FormShareService;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 到期冻结闸门（契约 product/67 §8、§14-7）。跑法（网关目录下）：php artisan test --filter=Jdy2CompanyHoldGateTest
 * 下游全部 Http::fake，不连库、不连真服务。
 */
class Jdy2CompanyHoldGateTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|hold-test', 'Accept' => 'application/json'];

    /** @var list<ClientRequest> */
    private array $calls = [];

    /** 权益快照的 data 部分；null = billing 连不上；字符串 = 原样当正文返回 */
    private array|string|null $snap = [];

    private int $snapStatus = 200;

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
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub', 'atomic.billing_url' => 'http://billing.stub', 'atomic.billing_gateway_token' => 'gw-token-test',
            'atomic.billing_internal_token' => 'int-token-test', 'atomic.billing_enforce' => true, 'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_custops.enabled' => true, 'jdy2_custops.url' => 'http://custops.stub', 'jdy2_custops.gateway_token' => 'cu-token-test',
        ]);
    }

    private function gateOn(): void
    {
        config(['jdy2_company_hold.gate' => 'on']);
        Jdy2CompanyHoldServiceProvider::place($this->app->make(Router::class));
    }

    private function fakeAll(int $companyId = 12, string $identity = '企业超级管理员', bool $platform = false, bool $flush = true): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        if ($flush) {
            Cache::flush();
        }
        $this->calls = [];
        $this->partialMock(MenuAssemblyService::class)->shouldReceive('assembleForCompany')->andReturn([['routeKey' => 'home', 'title' => '首页']]);
        Http::fake(function (ClientRequest $r) use ($companyId, $identity, $platform) {
            $u = $r->url();
            $this->calls[] = $r;
            if (str_contains($u, 'users.stub') && str_contains($u, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => $companyId, 'username' => 'u', 'identity' => $identity, 'company_status' => 'active']);
            }
            if (str_contains($u, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active']);
            }
            if (str_contains($u, '/admin-perm/effective')) {
                return Http::response(['permission_level' => $identity === '企业超级管理员' ? 'super_admin' : 'employee', 'perm_keys' => []]);
            }
            if (str_contains($u, '/internal/billing/entitlements/')) {
                if ($this->snap === null) {
                    return Http::failedConnection('cURL error 28: timed out');
                }

                return is_string($this->snap) ? Http::response($this->snap, $this->snapStatus) : Http::response(['code' => 'OK', 'data' => $this->snap + ['exempt' => false, 'enforce' => true, 'features' => []]], $this->snapStatus);
            }

            return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['items' => []]]);
        });
    }

    private function snapshotCalls(): int
    {
        return count(array_filter($this->calls, static fn ($r) => str_contains($r->url(), '/internal/billing/entitlements/')));
    }

    private function reached(string $needle): bool
    {
        return array_filter($this->calls, static fn ($r) => str_contains($r->url(), $needle)) !== [];
    }

    // ------------------------------------------------------------------ 开关关着

    public function test_off_by_default_nothing_attached(): void
    {
        $this->assertSame('off', config('jdy2_company_hold.gate'), '默认必须是关');
        $router = $this->app->make(Router::class);
        $this->assertNotContains(Jdy2CompanyHoldGate::class, $router->getMiddlewareGroups()['api']);
        $this->assertNotContains(Jdy2CompanyHoldGate::class, $router->middlewarePriority);
        $this->snap = ['data_hold' => 'frozen'];
        $this->fakeAll();
        $this->assertNull(CompanyHold::of(12));
        $this->assertSame([], $this->calls, '关着时一次 billing 都不问');
        $code = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->json('code');
        $this->assertNotSame('COMPANY_FROZEN', $code);
        $this->assertSame(0, $this->snapshotCalls());
    }

    public function test_only_exact_on_turns_it_on(): void
    {
        foreach (['off', '', 'true', '1', 'yes', 'shadow'] as $v) {
            putenv('JDY2_GW_COMPANY_HOLD='.$v);
            $_ENV['JDY2_GW_COMPANY_HOLD'] = $_SERVER['JDY2_GW_COMPANY_HOLD'] = $v;
            $this->assertSame('off', (require config_path('jdy2_company_hold.php'))['gate'], $v);
        }
        foreach (['on', ' ON '] as $v) {
            $_ENV['JDY2_GW_COMPANY_HOLD'] = $_SERVER['JDY2_GW_COMPANY_HOLD'] = $v;
            $this->assertSame('on', (require config_path('jdy2_company_hold.php'))['gate'], $v);
        }
        putenv('JDY2_GW_COMPANY_HOLD');
        unset($_ENV['JDY2_GW_COMPANY_HOLD'], $_SERVER['JDY2_GW_COMPANY_HOLD']);
    }

    // ------------------------------------------------------------------ 开着：顺序

    public function test_order_after_auth_before_other_gates(): void
    {
        $this->gateOn();
        $this->gateOn();
        $router = $this->app->make(Router::class);
        $this->assertCount(1, array_keys($router->getMiddlewareGroups()['api'], Jdy2CompanyHoldGate::class, true), '重复放也只有一份');
        $route = $router->getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/system-apps', 'GET'));
        $names = array_map(static fn ($m) => is_string($m) ? explode(':', $m)[0] : '', $router->gatherRouteMiddleware($route));
        $at = static fn (string $c) => array_search($c, $names, true);
        $auth = array_values(array_filter(array_keys($names), static fn ($i) => str_contains($names[$i], 'AuthenticateWithUsersServiceToken')))[0];
        $this->assertGreaterThan($auth, $at(Jdy2CompanyHoldGate::class));
        $this->assertLessThan($at(EnforceBillingFeatures::class), $at(Jdy2CompanyHoldGate::class));
        $this->assertLessThan($at(EnforceMarketLicense::class), $at(Jdy2CompanyHoldGate::class));
    }

    // ------------------------------------------------------------------ 冻结后仍要能用的

    public static function allowedRequests(): array
    {
        return [
            '看自己是谁' => ['GET', 'auth/me'],
            '退出登录' => ['POST', 'auth/logout'],
            '改密码' => ['POST', 'auth/change-password'],
            '退出代管' => ['POST', 'auth/delegate/exit'],
            '菜单' => ['GET', 'users/menu'],
            '订阅状态' => ['GET', 'companies/me/subscription'],
            '到期说明' => ['GET', 'billing/release/me'],
            '改用免费版' => ['POST', 'billing/release/stay-free'],
            '整包导出' => ['POST', 'billing/release/export'],
            '导出下载' => ['GET', 'billing/release/export/7/download'],
            '费用概览' => ['GET', 'billing/overview'],
            '价格目录' => ['GET', 'billing/catalog'],
            '算价' => ['POST', 'billing/quote'],
            '下单续费' => ['POST', 'billing/orders'],
            '付款' => ['POST', 'billing/orders/7/pay'],
            '充值' => ['POST', 'billing/recharges'],
            '费用中心备用数据' => ['GET', 'plan-center/overview'],
        ];
    }

    #[DataProvider('allowedRequests')]
    public function test_frozen_company_can_still(string $method, string $path): void
    {
        $this->gateOn();
        foreach (['frozen', 'releasing', 'released'] as $hold) {
            foreach (['企业超级管理员', '企业成员'] as $who) {
                $this->snap = ['data_hold' => $hold];
                $this->fakeAll(12, $who);
                $r = $this->withHeaders(self::AUTH)->json($method, '/api/v1/'.$path, $method === 'GET' ? [] : ['a' => 1]);
                $this->assertNotContains($r->json('code'), ['COMPANY_FROZEN', 'COMPANY_RELEASED'], "$hold $who");
                if (str_starts_with($path, 'billing/')) {
                    $r->assertOk();
                    $this->assertTrue($this->reached('billing.stub/api/v1/'.$path), '要真的转到 billing');
                }
            }
        }
    }

    public function test_public_entries_not_affected(): void
    {
        $this->gateOn();
        $this->snap = ['data_hold' => 'frozen'];
        foreach ([['POST', 'auth/login'], ['POST', 'auth/sms/login'], ['GET', 'auth/sms/options'], ['POST', 'pay/notify/wechat'], ['POST', 'pay/notify/alipay'], ['GET', 'platform/health'], ['GET', 'survey-public/abc'], ['GET', 'internal/market/platform-info'], ['GET', 'weixin/callback']] as [$m, $p]) {
            $this->fakeAll();
            $r = $this->json($m, '/api/v1/'.$p, $m === 'GET' ? [] : ['a' => 1], ['Accept' => 'application/json']);
            $this->assertNotContains($r->baseResponse->headers->get('Content-Type') === 'application/json' ? $r->json('code') : null, ['COMPANY_FROZEN', 'COMPANY_RELEASED'], $p);
            $this->assertSame(0, $this->snapshotCalls(), $p.' 没有企业身份，不该去问冻结状态');
        }
    }

    public function test_pay_notify_body_untouched(): void
    {
        $this->gateOn();
        $this->snap = ['data_hold' => 'frozen'];
        $this->fakeAll();
        $raw = "{\"id\":\"n1\",  \"x\":1}\n";
        $this->call('POST', '/api/v1/pay/notify/wechat', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_WECHATPAY_SIGNATURE' => 'sig'], $raw)->assertOk();
        $hit = array_values(array_filter($this->calls, static fn ($r) => str_contains($r->url(), 'pay/notify/wechat')));
        $this->assertCount(1, $hit);
        $this->assertSame($raw, $hit[0]->body());
        $this->assertSame(['sig'], $hit[0]->header('Wechatpay-Signature'));
    }

    public function test_platform_company_never_blocked(): void
    {
        $this->gateOn();
        // 就算快照出错带了冻结标记，豁免企业也不挡
        $this->snap = ['data_hold' => 'frozen', 'exempt' => true];
        foreach ([['GET', 'platform/customer-center/data-release/cases'], ['POST', 'platform/customer-center/data-release/pause'], ['GET', 'platform/customer-center/customers'], ['GET', 'billing/admin/companies']] as [$m, $p]) {
            $this->fakeAll(1, '企业超级管理员', true);
            $this->withHeaders(self::AUTH)->json($m, '/api/v1/'.$p, [])->assertOk();
        }
    }

    // ------------------------------------------------------------------ 冻结后要挡的

    public function test_every_other_authenticated_route_is_blocked(): void
    {
        $this->gateOn();
        $n = 0;
        foreach ($this->app->make(Router::class)->getRoutes() as $route) {
            if (! in_array('users.service.token.auth', $route->gatherMiddleware(), true) || ! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            $path = preg_replace('#\{[^}]+\}#', '7', substr($route->uri(), 7));
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $m) {
                if (Jdy2CompanyHoldGate::allowed($m, $path)) {
                    continue;
                }
                $this->snap = ['data_hold' => 'frozen'];
                $this->fakeAll(12);
                $r = $this->withHeaders(self::AUTH)->json($m, '/api/v1/'.$path, $m === 'GET' ? [] : ['a' => 1]);
                // 平台接口、停用的老接口由前面的守卫先挡（403 / 404），其余必须是这道闸门挡的；无论哪种都不能打到业务服务
                if ($r->json('code') !== 'COMPANY_FROZEN') {
                    $this->assertContains($r->getStatusCode(), [400, 403, 404], "$m $path → ".$r->getStatusCode().' '.substr((string) $r->getContent(), 0, 200));
                }
                foreach ($this->calls as $c) {
                    $this->assertMatchesRegularExpression('#/auth/me|/internal/billing/entitlements/|/companies/me/subscription|/admin-perm/effective#', $c->url(), "$m $path 不该打到业务服务");
                }
                $n++;
            }
        }
        $this->assertGreaterThan(250, $n);
    }

    public function test_statuses_and_messages(): void
    {
        $this->gateOn();
        foreach (['frozen' => [403, 'COMPANY_FROZEN'], 'releasing' => [403, 'COMPANY_FROZEN'], 'released' => [410, 'COMPANY_RELEASED'], 'new-value' => [403, 'COMPANY_FROZEN']] as $hold => [$st, $code]) {
            $this->snap = ['data_hold' => $hold];
            $this->fakeAll();
            $r = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertStatus($st)->assertJsonPath('code', $code);
            $this->assertMatchesRegularExpression('/[\x{4e00}-\x{9fa5}]/u', (string) $r->json('message'));
        }
        foreach ([null, '', false] as $v) {
            $this->snap = ['data_hold' => $v];
            $this->fakeAll();
            $this->assertNotSame('COMPANY_FROZEN', $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->json('code'));
        }
        $this->snap = []; // 老版本 billing 没有这个字段
        $this->fakeAll();
        $this->assertNotSame('COMPANY_FROZEN', $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->json('code'));
    }

    public function test_allow_list_cannot_be_tricked(): void
    {
        foreach (['authx/me', 'billingx', 'users/menu/x', 'users', 'companies/me/x', 'companies/12', 'plan-center/x', 'forms/instances?x=auth/', 'survey', 'oss/files', ''] as $p) {
            $this->assertFalse(Jdy2CompanyHoldGate::allowed('GET', $p), $p);
        }
        foreach (['users/menu', 'companies/me', 'companies/me/subscription', 'plan-center/overview'] as $p) {
            $this->assertTrue(Jdy2CompanyHoldGate::allowed('GET', $p), $p);
            $this->assertFalse(Jdy2CompanyHoldGate::allowed('PUT', $p), $p);
        }
        $this->gateOn();
        $this->snap = ['data_hold' => 'frozen'];
        foreach (['/api/v1//forms/instances/7', '/api/v1/forms//instances/7', '/api/v1/forms/instances/7?p=auth/'] as $u) {
            $this->fakeAll();
            $r = $this->withHeaders(self::AUTH)->getJson($u);
            $this->assertTrue($r->json('code') === 'COMPANY_FROZEN' || $r->getStatusCode() === 404, $u);
        }
        // 方法伪装：真实方法是 POST
        $this->fakeAll();
        $this->withHeaders(self::AUTH + ['X-HTTP-Method-Override' => 'GET'])->postJson('/api/v1/forms/instances', [])->assertJsonPath('code', 'METHOD_OVERRIDE_NOT_ALLOWED'); // 更前面的守卫已经拒绝
        $this->flushHeaders();
        // 自己写企业号没用
        $this->fakeAll();
        $this->withHeaders(self::AUTH + ['X-Company-Id' => '1'])->getJson('/api/v1/system-apps')->assertJsonPath('code', 'COMPANY_FROZEN');
    }

    // ------------------------------------------------------------------ 问不到 billing

    public function test_billing_unavailable_keeps_last_known_else_allows(): void
    {
        $this->gateOn();
        $bad = [[null, 200], ['<html>502</html>', 502], ['not json', 200], ['{"code":"OK","data":{"x":1}}', 200]];
        foreach ($bad as [$snap, $st]) {
            [$this->snap, $this->snapStatus] = [$snap, $st];
            $this->fakeAll();
            $this->assertNotSame('COMPANY_FROZEN', $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->json('code'), '从没查到过 → 放行');
        }
        foreach ($bad as [$snap, $st]) {
            [$this->snap, $this->snapStatus] = [['data_hold' => 'frozen'], 200];
            $this->fakeAll();
            $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertJsonPath('code', 'COMPANY_FROZEN');
            Cache::forget(EnforceBillingFeatures::cacheKey(12));
            [$this->snap, $this->snapStatus] = [$snap, $st];
            $this->fakeAll(flush: false);
            $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertJsonPath('code', 'COMPANY_FROZEN');
        }
        // 上一份最多留 24 小时
        $this->travel(25)->hours();
        $this->fakeAll(flush: false);
        $this->assertNotSame('COMPANY_FROZEN', $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->json('code'));
    }

    public function test_recovered_company_not_blocked_again_when_billing_breaks(): void
    {
        $this->gateOn();
        $this->snap = ['data_hold' => 'frozen'];
        $this->fakeAll();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertJsonPath('code', 'COMPANY_FROZEN');
        // 续费：快照缓存 60 秒，过了就恢复
        $this->snap = ['data_hold' => null];
        $this->fakeAll(flush: false);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertJsonPath('code', 'COMPANY_FROZEN');
        $this->travel(61)->seconds();
        $this->fakeAll(flush: false);
        $this->assertNotSame('COMPANY_FROZEN', $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->json('code'));
        $this->travel(61)->seconds();
        $this->snap = null;
        $this->fakeAll(flush: false);
        $this->assertNotSame('COMPANY_FROZEN', $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->json('code'));
    }

    public function test_one_company_does_not_affect_another(): void
    {
        $this->gateOn();
        $this->snap = ['data_hold' => 'frozen'];
        $this->fakeAll(12);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->assertJsonPath('code', 'COMPANY_FROZEN');
        $this->snap = ['data_hold' => null];
        $this->fakeAll(13, flush: false);
        $this->assertNotSame('COMPANY_FROZEN', $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->json('code'));
        $this->snap = null;
        $this->fakeAll(13, flush: false);
        Cache::forget(EnforceBillingFeatures::cacheKey(13));
        $this->assertNotSame('COMPANY_FROZEN', $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps')->json('code'));
    }

    // ------------------------------------------------------------------ 分享链接

    public function test_form_share_link(): void
    {
        $share = (object) ['company_id' => 12, 'enabled' => true, 'expires_at' => null, 'max_submissions' => null, 'submit_count' => 0];
        $this->snap = ['data_hold' => 'frozen'];
        $this->fakeAll();
        $this->assertNull(FormShareService::state($share), '开关关着：和现在一样');
        config(['jdy2_company_hold.gate' => 'on']);
        $r = FormShareService::state($share);
        $this->assertSame(410, $r[0]);
        $this->assertStringNotContainsString('到期', $r[2], '不对外人说这家企业欠费');
        $this->assertSame([410, 'SHARE_DISABLED'], array_slice(FormShareService::state((object) (['enabled' => false] + (array) $share)), 0, 2));
        $this->snap = ['data_hold' => null];
        $this->fakeAll();
        $this->assertNull(FormShareService::state($share));
        $this->snap = null;
        $this->fakeAll();
        $this->assertNull(FormShareService::state($share), '问不到、也没有上一份：照常打开');
    }

    // ------------------------------------------------------------------ 停用企业的附件网址不再签（LINK_HOLD）

    public function test_link_hold_only_true_with_marker(): void
    {
        $none = new class {};
        $no = new class { public const SKIPS_HELD_COMPANY = false; };
        $odd = new class { public const SKIPS_HELD_COMPANY = 1; };
        $yes = new class { public const SKIPS_HELD_COMPANY = true; };
        $this->assertFalse(Jdy2CompanyHoldController::linkHold('App\\Http\\Middleware\\NoSuchFilter'), '类不存在');
        $this->assertFalse(Jdy2CompanyHoldController::linkHold($none::class), '没有标记');
        $this->assertFalse(Jdy2CompanyHoldController::linkHold($no::class));
        $this->assertFalse(Jdy2CompanyHoldController::linkHold($odd::class), '只认 true');
        $this->assertFalse(Jdy2CompanyHoldController::linkHold(HoldMarkBrokenConst::class), '引用的常量不存在');
        $this->assertFalse(Jdy2CompanyHoldController::linkHold(HoldMarkBrokenClass::class), '引用的类不存在');
        $this->assertTrue(Jdy2CompanyHoldController::linkHold($yes::class));
    }

    /** 有标记就必须真的不签；没有标记时接口必须回 false */
    public function test_marker_matches_real_behaviour(): void
    {
        $u = '/api/v1/internal/jdy2/company-hold';
        $h = ['X-Billing-Internal-Token' => 'int-token-test', 'Accept' => 'application/json'];
        $marked = Jdy2CompanyHoldController::linkHold();
        foreach ([false, true] as $sign) {
            config(['jdy2_files.sign' => $sign]);
            $this->fakeAll();
            $this->assertSame($marked, $this->getJson($u, $h)->assertOk()->assertJsonPath('data.gate', 'off')->json('data.link_hold'), '和签名开关无关');
        }
        if (! $marked) {
            return; // 契约 78 还没上：接口回 false，停用开不了
        }
        $this->flushHeaders();
        config(['jdy2_files.sign' => true, 'jdy2_files.link_key' => 'link-key-test']);
        $url = '/storage/12/cube-form/2026/12/24/0a1b2c3d-0000-4000-8000-0a1b2c3d4e5f.png';
        $signed = function (?string $hold, bool $down = false, bool $flush = true) use ($url): bool {
            $this->snap = $down ? null : ['data_hold' => $hold];
            if ($flush) {
                Cache::flush();
            }
            $this->fakeAll(flush: false);
            $req = \Illuminate\Http\Request::create('/api/v1/companies/me', 'GET');
            $req->attributes->set('user_id', 5);
            $req->attributes->set('company_id', 12);
            $out = $this->app->make(Jdy2FileLinkFilter::class)->handle($req, static fn () => response()->json(['data' => ['pic' => $url]]));

            return str_contains((string) $out->getContent(), '?jt=');
        };
        $this->assertTrue($signed('frozen'), '闸门关着：和现在一样照签');
        $this->gateOn();
        foreach (['frozen', 'releasing', 'released'] as $hold) {
            $this->assertFalse($signed($hold), $hold);
        }
        $this->assertTrue($signed(null), '没停用的照常签');
        $this->assertTrue($signed(null, true), '从没查到过：当正常');
        $this->assertFalse($signed('frozen'));
        Cache::forget(EnforceBillingFeatures::cacheKey(12));
        $this->assertFalse($signed(null, true, false), '问不到：沿用上一次的停用');
    }

    // ------------------------------------------------------------------ 给 billing 查闸门状态的内部口

    public function test_status_endpoint(): void
    {
        $u = '/api/v1/internal/jdy2/company-hold';
        $h = ['X-Billing-Internal-Token' => 'int-token-test', 'Accept' => 'application/json'];
        $this->fakeAll();
        $this->getJson($u, $h)->assertOk()->assertJsonPath('data.gate', 'off');
        $this->gateOn();
        $this->getJson($u, $h)->assertOk()->assertJsonPath('data.gate', 'on');
        $this->flushHeaders();
        foreach ([[], ['X-Billing-Internal-Token' => ''], ['X-Billing-Internal-Token' => 'bad'], $h + ['X-Forwarded-For' => '1.2.3.4'], $h + ['X-Real-IP' => '1.2.3.4']] as $bad) {
            $this->getJson($u, $bad)->assertNotFound()->assertJsonMissingPath('data');
        }
        config(['atomic.billing_internal_token' => '']);
        $this->getJson($u, ['X-Billing-Internal-Token' => ''])->assertNotFound();
        $this->assertSame([], $this->calls, '不问任何下游');
    }

    // ------------------------------------------------------------------ 平台侧：权限点

    public function test_platform_permissions(): void
    {
        $b = 'platform/customer-center/';
        foreach ([
            ['data-release/cases', true, 'view', false], ['data-release/cases/7', true, 'view', false], ['data-release/rules', true, 'view', false], ['data-release/changes', true, 'view', false],
            ['data-release/rules/preview', false, 'view', false], ['data-release/changes/7/withdraw', false, 'view', false],
            ['data-release/changes', false, 'edit', true], ['data-release/pause', false, 'edit', false], ['data-release/cases/7/phone-notice', false, 'edit', false],
            ['data-release/changes/7/approve', false, 'approve', true], ['data-release/changes/7/reject', false, 'approve', true],
            ['ops-requests/release-extend', false, 'edit', true], ['ops-requests/release-pause', false, 'edit', true], ['ops-requests/release-unpause', false, 'edit', true],
            ['ops-requests/release-restore', false, 'edit', true], ['ops-requests/release-force', false, 'edit', true],
        ] as [$path, $read, $act, $always]) {
            $this->assertSame(['ops:customer:data-release:'.$act, $always], Jdy2OpsPerm::lookup($b.$path, $read), $path);
        }
        $this->assertSame(['ops:customer:ops-request:approve', true], Jdy2OpsPerm::lookup($b.'ops-requests/changes/7/approve', false), '单家动作的复核沿用原来的点');
        $this->assertSame(['ops:customer:center:view', false], Jdy2OpsPerm::lookup($b.'customers', true));
        $l3 = config('jdy2_ops_perm.stepup_perms');
        $this->assertContains('ops:customer:data-release:edit', $l3);
        $this->assertContains('ops:customer:data-release:approve', $l3);
        $this->assertNotContains('ops:customer:data-release:view', $l3);
    }

    public function test_customers_cannot_reach_platform_side(): void
    {
        foreach (['cases', 'rules', 'runtime', 'batches', 'notices', 'changes'] as $p) {
            $this->fakeAll(12);
            $this->withHeaders(self::AUTH + ['X-Platform-Admin' => '1'])->getJson('/api/v1/platform/customer-center/data-release/'.$p)->assertStatus(403);
            $this->assertFalse($this->reached('custops.stub'));
            $this->fakeAll(1, '企业成员', true);
            $this->withHeaders(self::AUTH)->getJson('/api/v1/platform/customer-center/data-release/'.$p)->assertStatus(403);
        }
    }
}

/** 标记引用的常量 / 类没跟着上：一读就抛错（不能 new，new 的时候就会先抛） */
class HoldMarkBrokenConst
{
    public const SKIPS_HELD_COMPANY = CompanyHold::NO_SUCH_CONST;
}

class HoldMarkBrokenClass
{
    public const SKIPS_HELD_COMPANY = \App\Support\Jdy2\NoSuchClass::X;
}
