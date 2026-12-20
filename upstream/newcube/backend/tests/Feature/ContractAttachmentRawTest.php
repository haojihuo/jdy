<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContractAttachmentRawTest extends TestCase
{
    public function test_contract_raw_requires_login(): void
    {
        config([
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.oss_url' => 'http://oss.stub',
        ]);
        Http::fake();

        $this->get('/api/v1/oss/files/9/raw')->assertStatus(401);

        Http::assertNothingSent();
    }

    public function test_contract_raw_proxies_oss_bytes_with_internal_token(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.oss_url' => 'http://oss.stub',
            'oss.raw_token' => 'test-raw-token',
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

            if (str_contains($url, 'oss.stub') && str_ends_with($url, '/api/v1/oss/files/9/raw')) {
                return Http::response('PNGDATA', 200, ['Content-Type' => 'image/png']);
            }

            return Http::response(['message' => 'upstream down'], 500);
        });

        $this->get('/api/v1/oss/files/9/raw', [
            'Authorization' => 'Bearer contract-raw',
            'Accept' => 'image/png',
        ])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertSee('PNGDATA', false);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return $request->method() === 'GET'
                && str_ends_with($request->url(), '/api/v1/oss/files/9/raw')
                && $request->hasHeader('X-Oss-Raw-Token', 'test-raw-token');
        });
    }
}
