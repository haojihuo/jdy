<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminPermGatewayTest extends TestCase
{
    private function remoteConfig(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);
    }

    private function fakeIdentity(string $permissionLevel): void
    {
        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($permissionLevel) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'ops',
                    'company_status' => 'active',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($path, '/api/v1/internal/admin-perm/effective')) {
                return Http::response([
                    'permission_level' => $permissionLevel,
                    'perm_keys' => ['internalOrg'],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    public function test_admin_cannot_open_admin_perm_domains(): void
    {
        $this->remoteConfig();
        $this->fakeIdentity('admin');

        $this->getJson('/api/v1/admin-perm/domains', [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertStatus(403);
    }

    public function test_employee_cannot_proxy_admin_perm_groups(): void
    {
        $this->remoteConfig();
        $this->fakeIdentity('employee');

        $this->getJson('/api/v1/admin-perm/groups?domain=cloud', [
            'Authorization' => 'Bearer 1|fake-token-employee',
        ])->assertStatus(403);
    }
}
