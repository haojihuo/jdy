<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlatformContractsGatewayTest extends TestCase
{
    public function test_summary_and_index_proxy_to_company_service(): void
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
                    'company_id' => 12,
                    'username' => 'ops',
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && $path === '/api/v1/platform/contracts/summary') {
                return Http::response([
                    'records' => 2,
                    'active' => 1,
                    'total_amount' => '17800.00',
                    'paid_amount' => '16800.00',
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && $path === '/api/v1/platform/contracts') {
                return Http::response([
                    'items' => [
                        [
                            'id' => 9,
                            'company_id' => 3,
                            'company_name' => 'Acme',
                            'contract_no' => 'HT-202605-0001',
                            'status' => 'active',
                            'payment_status' => 'paid',
                        ],
                    ],
                    'page' => 1,
                    'limit' => 20,
                    'total' => 1,
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/platform/contracts/summary?status=active', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('records', 2)
            ->assertJsonPath('active', 1);

        $this->getJson('/api/v1/platform/contracts?keyword=Acme&payment_status=paid', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.contract_no', 'HT-202605-0001');

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if (! str_contains($request->url(), 'company.stub/api/v1/platform/contracts/summary')) {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return ($query['status'] ?? null) === 'active';
        });

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if (! str_contains($request->url(), 'company.stub/api/v1/platform/contracts')) {
                return false;
            }
            if (str_contains($request->url(), '/summary')) {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return ($query['keyword'] ?? null) === 'Acme'
                && ($query['payment_status'] ?? null) === 'paid';
        });
    }

    public function test_company_scoped_crud_proxies_and_injects_operator(): void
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
                    'company_id' => 12,
                    'username' => 'ops',
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'POST'
                && $path === '/api/v1/platform/customers/3/contracts') {
                $body = $request->data();

                return Http::response([
                    'id' => 11,
                    'company_id' => 3,
                    'contract_no' => 'HT-202605-0002',
                    'status' => 'active',
                    'payment_status' => 'unpaid',
                    'operator_user_id' => (int) ($body['operator_user_id'] ?? 0),
                ], 201);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'PUT'
                && $path === '/api/v1/platform/customers/3/contracts/11') {
                return Http::response([
                    'id' => 11,
                    'company_id' => 3,
                    'payment_status' => 'paid',
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'DELETE'
                && $path === '/api/v1/platform/customers/3/contracts/11') {
                return Http::response(['ok' => true], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && $path === '/api/v1/platform/customers/3/contracts/11') {
                return Http::response([
                    'id' => 11,
                    'company_id' => 3,
                    'contract_no' => 'HT-202605-0002',
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/platform/customers/3/contracts', [
            'status' => 'active',
            'payment_status' => 'unpaid',
            'contract_amount' => 1000,
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertCreated()
            ->assertJsonPath('id', 11)
            ->assertJsonPath('operator_user_id', 5);

        $this->getJson('/api/v1/platform/customers/3/contracts/11', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('contract_no', 'HT-202605-0002');

        $this->putJson('/api/v1/platform/customers/3/contracts/11', [
            'payment_status' => 'paid',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('payment_status', 'paid');

        $this->deleteJson('/api/v1/platform/customers/3/contracts/11', [], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }
            if (! str_contains($request->url(), 'company.stub/api/v1/platform/customers/3/contracts')) {
                return false;
            }

            return (int) ($request->data()['operator_user_id'] ?? 0) === 5;
        });
    }
}
