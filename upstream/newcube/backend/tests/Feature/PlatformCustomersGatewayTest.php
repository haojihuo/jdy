<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlatformCustomersGatewayTest extends TestCase
{
    public function test_summary_aggregates_plans_and_counts(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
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

            if (str_contains($url, 'rules.stub')
                && $request->method() === 'GET'
                && $path === '/api/v1/plans') {
                return Http::response([
                    [
                        'id' => 1,
                        'code' => 'TRIAL',
                        'name' => 'Trial Plan',
                        'status' => 1,
                        'confirmed' => 1,
                        'sort_order' => 10,
                    ],
                    [
                        'id' => 10,
                        'code' => 'YE-TEST',
                        'name' => 'Ye Test',
                        'status' => 1,
                        'confirmed' => 1,
                        'sort_order' => 20,
                    ],
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && $path === '/api/v1/platform/customers/plan-counts') {
                return Http::response([
                    'total_companies' => 4,
                    'plan_counts' => [
                        '1' => 2,
                        '10' => 1,
                    ],
                    'subscription_status_counts' => [
                        'active' => 3,
                        'grace' => 0,
                        'expired' => 1,
                        'frozen' => 0,
                        'other' => 0,
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/platform/customers/summary', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('total_companies', 4)
            ->assertJsonPath('tabs.0.key', 'all')
            ->assertJsonPath('tabs.0.count', 4)
            ->assertJsonPath('tabs.0.plan_id', null)
            ->assertJsonPath('tabs.1.plan_id', 1)
            ->assertJsonPath('tabs.1.count', 2)
            ->assertJsonPath('tabs.1.label', 'Trial Plan')
            ->assertJsonPath('tabs.2.plan_id', 10)
            ->assertJsonPath('tabs.2.count', 1)
            ->assertJsonPath('subscription_status_counts.active', 3);
    }

    public function test_index_proxies_to_company_service(): void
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
                && $path === '/api/v1/platform/customers') {
                return Http::response([
                    'items' => [
                        [
                            'company_id' => 3,
                            'company_name' => 'Acme',
                            'plan_id' => 10,
                        ],
                    ],
                    'page' => 1,
                    'limit' => 20,
                    'total' => 1,
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/platform/customers?plan_id=10&keyword=Acme', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.company_id', 3);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if (! str_contains($request->url(), 'company.stub/api/v1/platform/customers')) {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return ($query['plan_id'] ?? null) === '10'
                && ($query['keyword'] ?? null) === 'Acme';
        });
    }

    public function test_resolve_names_proxies_ids_and_keyword_to_company_service(): void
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
                && $path === '/api/v1/platform/customers/resolve-names') {
                return Http::response([
                    'items' => [['company_id' => 41, 'company_name' => 'Northwind Trading']],
                    'keyword_matched' => true,
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/platform/customers/resolve-names', [
            'company_ids' => [41, 42],
            'keyword' => 'Northwind',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('items.0.company_name', 'Northwind Trading')
            ->assertJsonPath('keyword_matched', true);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return str_contains($request->url(), 'company.stub/api/v1/platform/customers/resolve-names')
                && $request->method() === 'POST'
                && $request['company_ids'] === [41, 42]
                && $request['keyword'] === 'Northwind';
        });
    }

    public function test_change_plan_loads_plan_snapshot_and_posts_company_service(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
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

            if (str_contains($url, 'rules.stub')
                && $request->method() === 'GET'
                && $path === '/api/v1/plans/10') {
                return Http::response([
                    'id' => 10,
                    'code' => 'YE-TEST',
                    'name' => 'Ye Test',
                    'default_days' => 15,
                    'grace_days' => 3,
                    'charge_mode' => 'free',
                    'status' => 1,
                    'confirmed' => 1,
                    'extra_json' => [
                        'certification_scope' => "\u{5df2}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}",
                    ],
                ], 200);
            }

            if (str_contains($url, 'company.stub')
                && $request->method() === 'POST'
                && $path === '/api/v1/platform/customers/3/change-plan') {
                return Http::response([
                    'company_id' => 3,
                    'plan_id' => 10,
                    'subscription' => [
                        'id' => 99,
                        'plan_id' => 10,
                        'plan_code' => 'YE-TEST',
                        'source' => 'manual_change',
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/platform/customers/3/change-plan', [
            'plan_id' => 10,
            'remark' => 'manual ops',
            'payment_status' => 'paid',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('plan_id', 10)
            ->assertJsonPath('subscription.plan_code', 'YE-TEST');

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }
            if (! str_contains($request->url(), 'company.stub/api/v1/platform/customers/3/change-plan')) {
                return false;
            }
            $body = $request->data();

            return (int) ($body['plan_id'] ?? 0) === 10
                && ($body['plan_code'] ?? null) === 'YE-TEST'
                && ($body['plan_name'] ?? null) === 'Ye Test'
                && (int) ($body['default_days'] ?? -1) === 15
                && (int) ($body['operator_user_id'] ?? 0) === 5
                && ($body['remark'] ?? null) === 'manual ops'
                && ($body['payment_status'] ?? null) === 'paid'
                && ($body['charge_mode'] ?? null) === 'free'
                && ($body['certification_scope'] ?? null) === "\u{5df2}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}";
        });
    }

    public function test_change_logs_proxies_to_company_service(): void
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
                && $path === '/api/v1/platform/customers/3/change-logs') {
                return Http::response([
                    'items' => [
                        [
                            'id' => 7,
                            'company_id' => 3,
                            'action' => 'extend',
                            'to_plan_id' => 10,
                        ],
                    ],
                    'page' => 1,
                    'limit' => 20,
                    'total' => 1,
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/platform/customers/3/change-logs?action=extend&page=1', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.action', 'extend');

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if ($request->method() !== 'GET') {
                return false;
            }
            if (! str_contains($request->url(), 'company.stub/api/v1/platform/customers/3/change-logs')) {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return ($query['action'] ?? null) === 'extend';
        });
    }

    public function test_summary_returns_502_when_plan_catalog_fails(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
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

            if (str_contains($url, 'rules.stub') && $path === '/api/v1/plans') {
                return Http::response(['message' => 'plans down'], 500);
            }

            if (str_contains($url, 'company.stub') && $path === '/api/v1/platform/customers/plan-counts') {
                return Http::response([
                    'total_companies' => 1,
                    'plan_counts' => [],
                    'subscription_status_counts' => [
                        'active' => 1,
                        'grace' => 0,
                        'expired' => 0,
                        'frozen' => 0,
                        'other' => 0,
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/platform/customers/summary', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertStatus(502)
            ->assertJsonPath('upstream', 'rules.plans')
            ->assertJsonPath('status', 500)
            ->assertJsonPath('upstream_message', 'plans down');
    }

    public function test_summary_returns_502_when_plan_counts_fail(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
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

            if (str_contains($url, 'rules.stub') && $path === '/api/v1/plans') {
                return Http::response([
                    ['id' => 1, 'code' => 'TRIAL', 'name' => 'Trial Plan'],
                ], 200);
            }

            if (str_contains($url, 'company.stub') && $path === '/api/v1/platform/customers/plan-counts') {
                return Http::response(['message' => 'counts down'], 500);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/platform/customers/summary', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertStatus(502)
            ->assertJsonPath('upstream', 'company.plan-counts')
            ->assertJsonPath('status', 500)
            ->assertJsonPath('upstream_message', 'counts down');
    }

    public function test_extend_period_returns_before_rebuilding_package_expiry(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.crontab_url' => 'http://crontab.stub',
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
                && $path === '/api/v1/platform/customers/13/extend-period') {
                return Http::response([
                    'company_id' => 13,
                    'subscription' => ['expires_at' => '2026-12-01'],
                ], 200);
            }

            if (str_contains($url, 'crontab.stub') && $path === '/web/Api.rebuildpackageexpiry') {
                return Http::response(['ok' => true, 'tasks' => 1, 'jobs' => 2], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/platform/customers/13/extend-period', [
            'expires_at' => '2026-12-01',
            'remark' => 'extend',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonPath('company_id', 13);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), 'http://crontab.stub/web/Api.rebuildpackageexpiry')
                && ($request->header('Authorization')[0] ?? '') === 'Bearer 1|fake-token';
        });
    }
}
