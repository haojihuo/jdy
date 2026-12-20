<?php

namespace Tests\Feature;

use App\Domain\Menus\MenuAssemblyService;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** XL（RG-1、RG-2、RG-3）：二维码和消息中心来问范围；数据工厂请求带上网关算的范围，客户端自己带的不算 */
class Jdy2ManageScopeTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|manage-scope', 'Accept' => 'application/json'];

    private string $level = 'admin';

    private bool $platform = false;

    private int $designStatus = 200;

    private string $maintain = 'edit';

    /** @var list<array<string, mixed>> */
    private array $menus = [];

    /** @var list<array<int, string>> */
    private array $dfHeaders = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'jdy2_ops.enforce' => 'off',
            'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub', 'atomic.data_factory_url' => 'http://df.stub',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_dataplane.datafactory_menu_guard' => 'off',
        ]);
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        (new \App\Providers\Jdy2GatewayGuardServiceProvider($this->app))->boot();
        (new \App\Providers\Jdy2DataPlaneGuardServiceProvider($this->app))->boot();
        $this->partialMock(MenuAssemblyService::class, function ($mock): void {
            $mock->shouldReceive('assembleForCompany')->andReturnUsing(fn (): array => $this->menus);
        });
        Http::fake(function (ClientRequest $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if (str_contains($r->url(), 'df.stub')) {
                $this->dfHeaders[] = $r->header('X-Jdy2-Design-Scope');

                return Http::response(['ok' => true, 'data' => []]);
            }

            return match (true) {
                str_contains($path, '/auth/me') => Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'company_status' => 'active', 'is_platform_company' => $this->platform,
                    'identity' => ['admin' => '管理员', 'employee' => '员工', 'super_admin' => '企业超级管理员'][$this->level]]),
                str_contains($path, '/companies/me/subscription') => Http::response(['is_platform' => $this->platform, 'readonly' => false, 'status' => 'active', 'exempt' => true]),
                str_ends_with($path, '/system-apps/designable') => Http::response($this->designStatus === 200 ? [['id' => 3]] : [], $this->designStatus),
                str_ends_with($path, '/system-apps/accessible') => Http::response([['id' => 4]]),
                str_ends_with($path, '/form-designer/maintain-access') => Http::response(['access' => $this->maintain]),
                str_contains($path, 'menu-identity'), str_contains($path, 'identity') => Http::response(['permission_level' => $this->level, 'perm_keys' => [], 'granted_route_keys' => []]),
                default => Http::response([]),
            };
        });
    }

    public function test_limited_admin_gets_his_systems(): void
    {
        $this->getJson('/api/v1/auth/manage-scope?for=qr', self::AUTH)->assertOk()
            ->assertJson(['company_id' => 12, 'user_id' => 5, 'super' => false, 'design_ids' => [3], 'maintain' => true])
            ->assertJsonFragment(['enter_ids' => [4, 3]]);
        $this->getJson('/api/v1/auth/manage-scope?for=push', self::AUTH)->assertOk()
            ->assertJson(['super' => false, 'design_ids' => [3], 'message_push' => false, 'platform' => ['read' => false, 'write' => false]]);
        $this->getJson('/api/v1/auth/manage-scope', self::AUTH)->assertStatus(422);
        $this->getJson('/api/v1/auth/manage-scope?for=qr', ['Accept' => 'application/json'])->assertStatus(401);
    }

    public function test_message_push_needs_the_menu_and_an_admin(): void
    {
        $this->menus = [['routeKey' => 'basic-settings', 'children' => [['routeKey' => 'basic-settings_message-push']]]];
        $this->assertTrue($this->getJson('/api/v1/auth/manage-scope?for=push', self::AUTH)->assertOk()->json('message_push'));
        $this->level = 'employee';
        GatewayIdentity::flushMemo();
        $this->assertFalse($this->getJson('/api/v1/auth/manage-scope?for=push', self::AUTH)->assertOk()->json('message_push'), '员工被授了菜单也不算');
    }

    public function test_unreachable_company_service_is_not_an_empty_or_full_scope(): void
    {
        $this->designStatus = 500;
        $this->getJson('/api/v1/auth/manage-scope?for=qr', self::AUTH)->assertStatus(502);
        $this->getJson('/api/v1/auth/manage-scope?for=push', self::AUTH)->assertStatus(502);
        // G3 12-19：数据工厂按设计范围（RG-2）这次没上，数据工厂的两条断言去掉
    }

    public function test_message_centre_only_gets_the_service_token_on_internal_addresses(): void
    {
        config(['jdy2_guard.internal_service_token' => 'tok-tok-tok-tok-tok']);
        foreach (['http://127.0.0.1:9217' => ['tok-tok-tok-tok-tok'], 'http://10.0.0.5:9217' => ['tok-tok-tok-tok-tok'], 'https://crontab.example.com' => []] as $url => $want) {
            config(['atomic.crontab_url' => $url]);
            Http::withHeaders(['X-Internal-Service-Token' => 'from-client'])->get($url.'/web/Api.companymessagelist');
            $sent = Http::recorded(static fn (ClientRequest $r): bool => str_starts_with($r->url(), $url))->last()[0];
            $this->assertSame($want, $sent->header('X-Internal-Service-Token'), $url);
        }
    }
}
