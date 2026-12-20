<?php

namespace Tests\Feature;

use App\Domain\Menus\MenuAssemblyService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExternalAuthContextTest extends TestCase
{
    public function test_registered_external_app_returns_current_identity_and_permission(): void
    {
        config([
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            if (str_contains($request->url(), 'users.stub') && str_contains($request->url(), '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'testuser',
                    'company_status' => 'active',
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$request->url()], 500);
        });

        $this->mock(MenuAssemblyService::class, function ($mock): void {
            $mock->shouldReceive('assembleForCompany')
                ->once()
                ->with(1, 5)
                ->andReturn([
                    ['routeKey' => 'basic-settings', 'children' => [
                        ['routeKey' => 'basic-settings_qr-code'],
                    ]],
                ]);
        });

        $this->postJson('/api/v1/external-auth/context', [
            'app_code' => 'qrstudio',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertOk()->assertJson([
            'app_code' => 'qrstudio',
            'allowed' => true,
            'user_id' => 5,
            'company_id' => 1,
            'username' => 'testuser',
            'route_key' => 'basic-settings_qr-code',
            'permissions' => ['qrCodeSettings'],
        ]);
    }

    public function test_registered_external_app_is_denied_without_route_permission(): void
    {
        config([
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
        ]);

        Http::fake(fn () => Http::response([
            'user_id' => 5,
            'company_id' => 1,
            'username' => 'testuser',
            'company_status' => 'active',
        ], 200));

        $this->mock(MenuAssemblyService::class, function ($mock): void {
            $mock->shouldReceive('assembleForCompany')
                ->once()
                ->with(1, 5)
                ->andReturn([]);
        });

        $this->postJson('/api/v1/external-auth/context', [
            'app_code' => 'qrstudio',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertStatus(403)->assertJson([
            'code' => 'EXTERNAL_APP_FORBIDDEN',
        ]);
    }

    public function test_external_auth_requires_bearer_token(): void
    {
        config(['atomic.mode' => 'remote']);

        $this->postJson('/api/v1/external-auth/context', [
            'app_code' => 'qrstudio',
        ])->assertUnauthorized();
    }

    public function test_invalid_bearer_token_returns_unauthorized_when_upstream_sends_500(): void
    {
        config([
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
        ]);

        Http::fake(fn () => Http::response(['message' => 'Unauthenticated'], 500));

        $this->postJson('/api/v1/external-auth/context', [
            'app_code' => 'qrstudio',
        ], [
            'Authorization' => 'Bearer invalid',
        ])->assertUnauthorized()->assertJson([
            'message' => 'Unauthenticated',
        ]);
    }

    public function test_invalid_bearer_token_returns_unauthorized_when_upstream_sends_401(): void
    {
        config([
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
        ]);

        Http::fake(fn () => Http::response(['message' => 'Unauthenticated.'], 401));

        $this->postJson('/api/v1/external-auth/context', [
            'app_code' => 'qrstudio',
        ], [
            'Authorization' => 'Bearer invalid',
        ])->assertUnauthorized()->assertJson([
            'message' => 'Unauthenticated.',
        ]);
    }
}
