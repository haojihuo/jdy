<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（第四波 Z3 数据修改留痕）：网关历史查询入口只转发 + 算权限头。
 * 跑法（网关目录）：php vendor/bin/phpunit tests/Feature/Jdy2FormHistoryGatewayTest.php
 * 全部 Http::fake：users / company / forms 都是假的，不连库。
 */
class Jdy2FormHistoryGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 9|history-test', 'Accept' => 'application/json'];

    private const IID = 'aaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var list<ClientRequest> */
    private array $calls = [];

    private int $effectiveStatus = 200;

    /** @var array<string, mixed> */
    private array $effective = ['can_create' => true, 'can_read' => true, 'can_mutate' => true, 'data_scope' => 'manage_own', 'created_by_user_ids' => [5]];

    /** @var list<int> */
    private array $designable = [3];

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
        Cache::flush();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.billing_url' => 'http://billing.stub',
            'atomic.billing_enforce' => false,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
        ]);
        Http::fake(function (ClientRequest $request) {
            $this->calls[] = $request;
            $url = $request->url();
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '企业成员', 'company_status' => 'active'], 200);
            }
            if (str_contains($url, '/internal/jdy2/forms/definition-scope')) {
                $def = (int) ($request->data()['definition_id'] ?? 0);

                return $def === 900 ? Http::response(['system_id' => 3, 'column_id' => 31], 200) : Http::response(['message' => 'definition_id not found'], 404);
            }
            if (str_contains($url, '/publish/effective-access')) {
                return $this->effectiveStatus === 200
                    ? Http::response($this->effective, 200)
                    : Http::response(['message' => 'no'], $this->effectiveStatus);
            }
            if (str_contains($url, 'company.stub/api/v1/system-apps/designable')) {
                return Http::response(['items' => array_map(static fn (int $id): array => ['id' => $id], $this->designable)], 200);
            }
            if (str_contains($url, 'forms.stub/api/v1/forms/instances/history')) {
                return Http::response(['items' => [['id' => 'h1', 'op' => 'update']], 'total' => 1, 'page' => 1, 'per_page' => 20], 200);
            }
            if (str_contains($url, 'company.stub') || str_contains($url, 'billing.stub')) {
                return Http::response(['ok' => true, 'is_platform' => false, 'status' => 'active', 'readonly' => false], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return list<ClientRequest> */
    private function formsCalls(): array
    {
        return array_values(array_filter($this->calls, static fn (ClientRequest $r): bool => str_contains($r->url(), 'forms.stub/api/v1/forms/instances/history')));
    }

    public function test_requires_login(): void
    {
        $this->getJson('/api/v1/forms/instances/history?system_id=3&column_id=31&mongo_instance_id='.self::IID)->assertStatus(401);
        $this->assertSame([], $this->formsCalls());
    }

    public function test_forwards_with_access_headers_of_the_real_column(): void
    {
        // 带 definition_id 时按定义真实所属栏目（31）算权限，请求里写的 32 被换掉
        $r = $this->withHeaders(self::AUTH + ['X-Company-Id' => '99'])
            ->getJson('/api/v1/forms/instances/history?definition_id=900&system_id=3&column_id=32&mongo_instance_id='.self::IID);
        $r->assertOk()->assertJsonPath('items.0.op', 'update');
        $calls = $this->formsCalls();
        $this->assertCount(1, $calls);
        $c = $calls[0];
        $this->assertSame('1', $c->header('X-Form-Access-Enforce')[0] ?? null);
        $this->assertSame('5', $c->header('X-Form-Created-By-In')[0] ?? null);
        $this->assertSame('1', $c->header('X-Form-Can-Read')[0] ?? null);
        // 企业号来自登录状态，不信请求头
        $this->assertSame('12', $c->header('X-Company-Id')[0] ?? null);
        $this->assertStringContainsString('column_id=31', $c->url());
        $effective = array_values(array_filter($this->calls, static fn (ClientRequest $r): bool => str_contains($r->url(), '/publish/effective-access')));
        $this->assertStringContainsString('/system-apps/3/columns/31/', $effective[0]->url());
    }

    public function test_column_only_query_and_missing_scope(): void
    {
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/history?system_id=3&column_id=31&mongo_instance_id='.self::IID)->assertOk();
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/history?mongo_instance_id='.self::IID)->assertStatus(422);
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/history?system_id=3&column_id=31&mongo_instance_id=xyz')->assertStatus(422);
        $this->assertCount(1, $this->formsCalls());
    }

    public function test_no_column_access_is_denied_before_forms(): void
    {
        $this->effectiveStatus = 403;
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/history?system_id=3&column_id=31&mongo_instance_id='.self::IID)->assertForbidden();
        $this->assertSame([], $this->formsCalls());
    }

    public function test_recent_requires_designer_of_the_system(): void
    {
        $this->designable = [4];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/history/recent?system_id=3&column_id=31')->assertForbidden();
        $this->assertSame([], $this->formsCalls());

        $this->designable = [3];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/history/recent?system_id=3&column_id=31&field=name&from=2026-12-01')->assertOk();
        $calls = $this->formsCalls();
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('/history/recent', $calls[0]->url());
        $this->assertStringContainsString('field=name', $calls[0]->url());
        $this->assertSame('1', $calls[0]->header('X-Form-Access-Enforce')[0] ?? null);
    }
}
