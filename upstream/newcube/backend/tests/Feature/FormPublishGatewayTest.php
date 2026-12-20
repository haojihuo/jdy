<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FormPublishGatewayTest extends TestCase
{
    public function test_show_publish_proxies_to_company_service(): void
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
                    'username' => 'testuser',
                ], 200);
            }
            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && preg_match('#^/api/v1/system-apps/3/columns/14/publish$#', $path)) {
                return Http::response([
                    'id' => 1,
                    'system_app_id' => 3,
                    'column_id' => 14,
                    'status' => 1,
                    'version' => 2,
                    'scopes' => [
                        [
                            'data_scope' => 'add_only',
                            'member_scope' => 'all',
                            'iam_user_ids' => [],
                            'sort_order' => 0,
                        ],
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps/3/columns/14/publish', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment([
                'system_app_id' => 3,
                'column_id' => 14,
                'version' => 2,
            ]);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return $request->url() === 'http://company.stub/api/v1/system-apps/3/columns/14/publish'
                && $request->method() === 'GET'
                && ($request->header('X-Company-Id')[0] ?? '') === '12'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_upsert_publish_proxies_to_company_service(): void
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
                    'username' => 'testuser',
                ], 200);
            }
            if (str_contains($url, 'company.stub')
                && $request->method() === 'PUT'
                && preg_match('#^/api/v1/system-apps/3/columns/14/publish$#', $path)) {
                $body = json_decode($request->body(), true);

                return Http::response([
                    'id' => 1,
                    'system_app_id' => 3,
                    'column_id' => 14,
                    'version' => 3,
                    'scopes' => $body['scopes'] ?? [],
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->putJson('/api/v1/system-apps/3/columns/14/publish', [
            'form_key' => 'b3-test',
            'scopes' => [
                [
                    'name' => '权限 111',
                    'data_scope' => 'add_only',
                    'member_scope' => 'custom',
                    'iam_user_ids' => [11, 12],
                    'sort_order' => 0,
                ],
            ],
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment(['version' => 3])
            ->assertJsonPath('scopes.0.name', '权限 111');

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if ($request->url() !== 'http://company.stub/api/v1/system-apps/3/columns/14/publish'
                || $request->method() !== 'PUT') {
                return false;
            }
            $body = json_decode($request->body(), true);

            return is_array($body)
                && ($body['form_key'] ?? null) === 'b3-test'
                && ($body['scopes'][0]['name'] ?? null) === '权限 111'
                && ($body['scopes'][0]['member_scope'] ?? null) === 'custom'
                && ($body['scopes'][0]['iam_user_ids'] ?? null) === [11, 12]
                && ($request->header('X-Company-Id')[0] ?? '') === '12'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_upsert_publish_requires_scopes(): void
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
                    'username' => 'testuser',
                ], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });

        $this->putJson('/api/v1/system-apps/3/columns/14/publish', [
            'form_key' => 'b3-test',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertStatus(422);
    }

    public function test_visible_tree_proxies_to_company_service(): void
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
                    'username' => 'testuser',
                ], 200);
            }
            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && preg_match('#^/api/v1/system-apps/3/columns/visible-tree$#', $path)) {
                return Http::response([
                    [
                        'id' => 1,
                        'system_app_id' => 3,
                        'parent_id' => null,
                        'node_type' => 'group',
                        'name' => '招聘管理',
                        'children' => [
                            [
                                'id' => 14,
                                'system_app_id' => 3,
                                'parent_id' => 1,
                                'node_type' => 'form',
                                'name' => '招聘需求提报表单',
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps/3/columns/visible-tree', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment(['name' => '招聘需求提报表单']);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return $request->url() === 'http://company.stub/api/v1/system-apps/3/columns/visible-tree'
                && $request->method() === 'GET'
                && ($request->header('X-Company-Id')[0] ?? '') === '12'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_effective_access_proxies_to_company_service(): void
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
                    'username' => 'testuser',
                ], 200);
            }
            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && preg_match('#^/api/v1/system-apps/3/columns/14/publish/effective-access$#', $path)) {
                return Http::response([
                    'data_scope' => 'manage_own',
                    'created_by_user_ids' => [5],
                    'can_create' => true,
                    'can_read' => true,
                    'can_mutate' => true,
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps/3/columns/14/publish/effective-access', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment(['data_scope' => 'manage_own']);
    }
}
