<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlansGatewayTest extends TestCase
{
    private function remoteConfig(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);
    }

    /**
     * @param  callable(\Illuminate\Http\Client\Request): \Illuminate\Http\Client\Response  $rulesHandler
     */
    private function fakeAuthAndRules(callable $rulesHandler, string $permissionLevel = 'super_admin'): void
    {
        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($rulesHandler, $permissionLevel) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'ops',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($path, '/api/v1/internal/admin-perm/effective')) {
                return Http::response([
                    'permission_level' => $permissionLevel,
                    'perm_keys' => [],
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_ends_with($path, '/companies/me/subscription')) {
                return Http::response(['is_platform' => true], 200); // jdy2: 套餐增删改只有平台企业能做
            }

            if (str_contains($url, 'rules.stub') && str_starts_with($path, '/api/v1/plans')) {
                return $rulesHandler($request);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    public function test_plans_index_returns_array_from_rules(): void
    {
        $this->remoteConfig();
        $this->fakeAuthAndRules(fn () => Http::response([
            [
                'id' => 1,
                'code' => 'TRIAL',
                'name' => '???',
                'status' => 1,
                'confirmed' => 1,
                'sort_order' => 1,
                'quotas' => [],
                'features' => [],
            ],
        ], 200));

        $this->getJson('/api/v1/plans?limit=200', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertExactJson([
                [
                    'id' => 1,
                    'code' => 'TRIAL',
                    'name' => '???',
                    'status' => 1,
                    'confirmed' => 1,
                    'sort_order' => 1,
                    'quotas' => [],
                    'features' => [],
                ],
            ]);
    }

    public function test_plans_index_normalizes_empty_object_to_empty_array(): void
    {
        $this->remoteConfig();
        $this->fakeAuthAndRules(fn () => Http::response('{}', 200, [
            'Content-Type' => 'application/json',
        ]));

        $this->getJson('/api/v1/plans?limit=200', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_plans_index_unwraps_data_envelope(): void
    {
        $this->remoteConfig();
        $this->fakeAuthAndRules(fn () => Http::response([
            'data' => [
                [
                    'id' => 2,
                    'code' => 'FREE',
                    'name' => '???',
                    'status' => 1,
                    'confirmed' => 1,
                    'sort_order' => 2,
                    'quotas' => [],
                    'features' => [],
                ],
            ],
        ], 200));

        $this->getJson('/api/v1/plans?limit=200', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('0.id', 2)
            ->assertJsonPath('0.code', 'FREE');
    }

    public function test_plans_index_allows_empty_array(): void
    {
        $this->remoteConfig();
        $this->fakeAuthAndRules(fn () => Http::response([], 200));

        $this->getJson('/api/v1/plans?limit=200', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_employee_get_and_put_plans_are_forbidden_without_touching_rules(): void
    {
        $this->remoteConfig();
        $this->fakeAuthAndRules(
            fn () => Http::response(['id' => 1, 'name' => 'changed'], 200),
            'employee',
        );

        $headers = ['Authorization' => 'Bearer 1|fake-token'];

        $this->getJson('/api/v1/plans', $headers)
            ->assertForbidden()
            ->assertJsonPath('message', '无权访问套餐配置');

        $this->putJson('/api/v1/plans/1', ['name' => 'hacked'], $headers)
            ->assertForbidden()
            ->assertJsonPath('message', '无权访问套餐配置');

        Http::assertNotSent(function (\Illuminate\Http\Client\Request $request): bool {
            return str_contains($request->url(), 'rules.stub');
        });
    }

    public function test_org_admin_cannot_read_plans(): void
    {
        $this->remoteConfig();
        $this->fakeAuthAndRules(fn () => Http::response([['id' => 1]], 200), 'admin');

        $this->getJson('/api/v1/plans', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', '无权访问套餐配置');
    }

    public function test_super_admin_can_update_plan(): void
    {
        $this->remoteConfig();
        $this->fakeAuthAndRules(fn () => Http::response([
            'id' => 1,
            'code' => 'TRIAL',
            'name' => 'updated',
            'status' => 1,
            'confirmed' => 1,
            'sort_order' => 1,
            'quotas' => [],
            'features' => [],
        ], 200));

        $this->putJson('/api/v1/plans/1', ['name' => 'updated'], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('id', 1)
            ->assertJsonPath('name', 'updated');

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            $path = parse_url($request->url(), PHP_URL_PATH) ?? '';

            return str_contains($request->url(), 'rules.stub')
                && $request->method() === 'PUT'
                && $path === '/api/v1/plans/1';
        });
    }
}
