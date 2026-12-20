<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CompanySubscriptionWriteGuardTest extends TestCase
{
    public function test_write_blocked_when_subscription_readonly(): void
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
                    'company_id' => 12,
                    'username' => 'ops',
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && str_contains($url, '/companies/me/subscription')) {
                return Http::response([
                    'company_id' => 12,
                    'plan_id' => 1,
                    'plan_code' => 'TRIAL',
                    'plan_name' => 'Trial',
                    'status' => 'expired',
                    'expires_at' => '2026-06-16T00:00:00+00:00',
                    'grace_ends_at' => '2026-06-19T00:00:00+00:00',
                    'remaining_days' => -30,
                    'readonly' => true,
                    'is_platform' => false,
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->withToken('test-token')
            ->postJson('/api/v1/companies', ['name' => 'X', 'code' => 'Y'])
            ->assertForbidden()
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED')
            ->assertJsonPath('data.readonly', true);
    }

    public function test_get_still_allowed_when_expired(): void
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
                    'company_id' => 12,
                    'username' => 'ops',
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && str_contains($url, '/companies/me/subscription')) {
                return Http::response([
                    'company_id' => 12,
                    'plan_id' => 1,
                    'plan_code' => 'TRIAL',
                    'plan_name' => 'Trial',
                    'status' => 'expired',
                    'expires_at' => '2026-06-16T00:00:00+00:00',
                    'grace_ends_at' => '2026-06-19T00:00:00+00:00',
                    'remaining_days' => -30,
                    'readonly' => true,
                    'is_platform' => false,
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && str_contains($url, '/api/v1/companies/12')) {
                return Http::response([
                    'id' => 12,
                    'name' => 'Acme',
                    'code' => 'ACME',
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->withToken('test-token')
            ->getJson('/api/v1/companies/12')
            ->assertOk()
            ->assertJsonPath('id', 12);
    }

    public function test_me_subscription_endpoint_proxies(): void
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
                    'company_id' => 12,
                    'username' => 'ops',
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && str_contains($url, '/companies/me/subscription')) {
                return Http::response([
                    'company_id' => 12,
                    'plan_id' => 1,
                    'plan_code' => 'TRIAL',
                    'plan_name' => 'Trial',
                    'status' => 'active',
                    'expires_at' => '2026-08-01T00:00:00+00:00',
                    'grace_ends_at' => '2026-08-04T00:00:00+00:00',
                    'remaining_days' => 5,
                    'readonly' => false,
                    'is_platform' => false,
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->withToken('test-token')
            ->getJson('/api/v1/companies/me/subscription')
            ->assertOk()
            ->assertJsonPath('readonly', false)
            ->assertJsonPath('status', 'active');
    }
}
