<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DataFactoryProxyAuthorizationForwardTest extends TestCase
{
    public function test_proxy_forwards_authorization_to_datafactory(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.data_factory_url' => 'http://datafactory.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'testuser',
                ], 200);
            }
            if (str_contains($url, 'datafactory.stub/api/v1/flows/6/schedule')) {
                return Http::response(['ok' => true, 'data' => null], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->postJson('/api/v1/data-factory/flows/6/schedule', [
            'app_id' => 1,
            'is_enabled' => false,
            'preset_key' => 'hourly',
        ], [
            'Authorization' => 'Bearer 133|user-token',
            'X-Company-Id' => '12',
        ])->assertOk();

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'datafactory.stub/api/v1/flows/6/schedule')) {
                return false;
            }

            return ($request->header('Authorization')[0] ?? '') === 'Bearer 133|user-token'
                && ($request->header('X-Company-Id')[0] ?? '') === '12';
        });
    }
}
