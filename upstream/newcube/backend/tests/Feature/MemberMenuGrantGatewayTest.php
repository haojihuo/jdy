<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MemberMenuGrantGatewayTest extends TestCase
{
    public function test_catalog_returns_assignable_menus_from_platform_db(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'testuser',
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        // catalog 读本地平台库；无 seed 时可能为空，至少应 200
        $this->getJson('/api/v1/member-menu-grants/catalog', [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertOk()
            ->assertJsonStructure(['items']);
    }

    public function test_replace_grants_proxies_to_company_service(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'testuser',
                ], 200);
            }
            if (str_contains($url, 'company.stub')
                && $request->method() === 'PUT'
                && preg_match('#^/api/v1/member-menu-grants/9$#', $path)) {
                return Http::response([
                    'iam_user_id' => 9,
                    'route_keys' => ['basic-settings_data-factory'],
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->putJson('/api/v1/member-menu-grants/9', [
            'route_keys' => ['basic-settings_data-factory'],
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment([
                'iam_user_id' => 9,
                'route_keys' => ['basic-settings_data-factory'],
            ]);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if ($request->url() !== 'http://company.stub/api/v1/member-menu-grants/9'
                || $request->method() !== 'PUT') {
                return false;
            }
            $body = json_decode($request->body(), true);

            return is_array($body)
                && ($body['route_keys'] ?? null) === ['basic-settings_data-factory']
                && ($request->header('X-Company-Id')[0] ?? '') === '1'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_requires_bearer_token(): void
    {
        config(['atomic.mode' => 'remote']);

        $this->getJson('/api/v1/member-menu-grants/catalog')
            ->assertStatus(401);
    }
}
