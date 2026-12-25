<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SystemAppsGatewayTest extends TestCase
{
    public function test_deleting_system_app_stops_push_tasks_for_its_form_columns(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.crontab_url' => 'http://crontab.stub',
        ]);
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'users.stub') && str_contains($request->url(), '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 'testuser']);
            } // jdy2-p4
            // jdy2-p4: apps delete scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 3]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if ($request->method() === 'POST' && $request->url() === 'http://company.stub/api/v1/system-apps/3/destroy') { // jdy2-close: test stub
                return Http::response(['id' => 3, 'deleted' => true, 'deleted_form_column_ids' => [11, 12]]);
            }
            if ($request->url() === 'http://crontab.stub/Api.disablecompanyformtasks') {
                return Http::response(['ok' => true, 'disabled' => 1, 'unchanged' => 0, 'skipped' => 0]);
            }

            return Http::response(['message' => 'unexpected request'], 500);
        });

        $this->postJson('/api/v1/system-apps/3/destroy', ['confirm_text' => 'x'], ['Authorization' => 'Bearer fake-token']) // jdy2-close: test call
            ->assertOk()
            ->assertJsonPath('push_task_stop.stopped', 2);

        Http::assertSent(fn (Request $request) => $request->url() === 'http://crontab.stub/Api.disablecompanyformtasks'
            && ($request['cid'] ?? null) === 1
            && ($request['systemId'] ?? null) === 3
            && ($request['columnId'] ?? null) === 11
            && ($request['formDeleted'] ?? null) === true
        );
        Http::assertSent(fn (Request $request) => $request->url() === 'http://crontab.stub/Api.disablecompanyformtasks'
            && ($request['columnId'] ?? null) === 12
            && ($request['formDeleted'] ?? null) === true
        );
    }

    public function test_system_apps_list_proxies_with_auth_headers(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'testuser',
                ], 200);
            }
            if (preg_match('#/system-apps/(accessible|designable)$#', $path)) { // jdy2-xc: enterable list
                return Http::response([['id' => 1], ['id' => 3]], 200);
            }
            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && preg_match('#^/api/v1/system-apps$#', $path)) {
                return Http::response([
                    [
                        'id' => 1,
                        'name' => '经营分析',
                        'icon' => null,
                        'code' => 'app_1',
                        'created_by_user_id' => 5,
                        'created_at' => '2026-05-09T12:00:00.000000Z',
                        'updated_at' => '2026-05-09T12:00:00.000000Z',
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment(['name' => '经营分析', 'created_by_user_id' => 5]);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'http://company.stub/api/v1/system-apps?state=active' // jdy2-close: test list
                && ($request->header('X-Company-Id')[0] ?? '') === '1'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_system_apps_list_forwards_single_char_keyword_to_company(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'testuser',
                ], 200);
            }
            if (preg_match('#/system-apps/(accessible|designable)$#', $path)) { // jdy2-xc: enterable list
                return Http::response([['id' => 1], ['id' => 3]], 200);
            }
            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && preg_match('#^/api/v1/system-apps$#', $path)) {
                parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $q);
                if (($q['keyword'] ?? null) !== 'A') {
                    return Http::response(['message' => 'expected keyword=A'], 500);
                }

                return Http::response([], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps?keyword=A', [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertOk()->assertJson([]);
    }

    public function test_system_apps_create_proxies_json_body(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'testuser',
                ], 200);
            }
            // jdy2-p4: apps create
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if (str_contains($url, 'company.stub') && $request->method() === 'POST'
                && preg_match('#^/api/v1/system-apps$#', $path)) {
                return Http::response([
                    'id' => 2,
                    'name' => '新系统',
                    'icon' => 'https://cdn.example/icon.png',
                    'code' => 'app_2',
                    'created_by_user_id' => 5,
                ], 201);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->postJson('/api/v1/system-apps', [
            'name' => '新系统',
            'icon' => 'https://cdn.example/icon.png',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertCreated()
            ->assertJsonFragment(['created_by_user_id' => 5]);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'http://company.stub/api/v1/system-apps') {
                return false;
            }
            if (($request->header('X-Company-Id')[0] ?? '') !== '1') {
                return false;
            }
            if (($request->header('X-User-Id')[0] ?? '') !== '5') {
                return false;
            }
            $body = json_decode($request->body(), true);

            return is_array($body)
                && ($body['name'] ?? null) === '新系统'
                && ($body['icon'] ?? null) === 'https://cdn.example/icon.png';
        });
    }

    public function test_system_apps_create_rejects_client_code_field(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'testuser',
                ], 200);
            }

            // jdy2-p4: apps code field
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }

            return Http::response(['message' => 'company-service must not be called when validation fails'], 500);
        });

        $this->postJson('/api/v1/system-apps', [
            'name' => '某系统',
            'code' => 'manual-code',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_system_apps_show_proxies_get_detail(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'testuser',
                ], 200);
            }
            if (preg_match('#/system-apps/(accessible|designable)$#', $path)) { // jdy2-xc: enterable show
                return Http::response([['id' => 1], ['id' => 3]], 200);
            }
            if (str_contains($url, 'company.stub')
                && $request->method() === 'GET'
                && preg_match('#^/api/v1/system-apps/3$#', $path)) {
                return Http::response([
                    'id' => 3,
                    'name' => '经营分析系统',
                    'icon' => 'https://cdn.example/original-icon.png',
                    'code' => 'app_3',
                    'created_by_user_id' => 5,
                    'created_at' => '2026-05-09T12:00:00.000000Z',
                    'updated_at' => '2026-05-09T12:00:00.000000Z',
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps/3', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment([
                'name' => '经营分析系统',
                'icon' => 'https://cdn.example/original-icon.png',
            ]);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'http://company.stub/api/v1/system-apps/3'
                && ($request->header('X-Company-Id')[0] ?? '') === '1'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_system_apps_update_proxies_put_body(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'testuser',
                ], 200);
            }
            // jdy2-p4: apps update scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 7]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if (str_contains($url, 'company.stub') && $request->method() === 'PUT'
                && preg_match('#^/api/v1/system-apps/7$#', $path)) {
                return Http::response([
                    'id' => 7,
                    'name' => '经营分析系统',
                    'icon' => 'https://cdn.example/new-icon.png',
                    'code' => 'app_7',
                    'created_by_user_id' => 5,
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->putJson('/api/v1/system-apps/7', [
            'name' => '经营分析系统',
            'icon' => 'https://cdn.example/new-icon.png',
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment(['id' => 7, 'code' => 'app_7']);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'http://company.stub/api/v1/system-apps/7' || $request->method() !== 'PUT') {
                return false;
            }
            $body = json_decode($request->body(), true);

            return is_array($body)
                && ($body['name'] ?? null) === '经营分析系统'
                && ($body['icon'] ?? null) === 'https://cdn.example/new-icon.png';
        });
    }

    public function test_requires_bearer_token(): void
    {
        config(['atomic.mode' => 'remote']);

        $this->getJson('/api/v1/system-apps')
            ->assertStatus(401);
    }

    public function test_system_apps_accessible_proxies_with_auth_headers(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (Request $request) {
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
                && $request->method() === 'GET'
                && preg_match('#^/api/v1/system-apps/accessible$#', $path)) {
                return Http::response([
                    [
                        'id' => 2,
                        'name' => '可访问系统',
                        'icon' => null,
                        'code' => 'app_2',
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps/accessible', [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment(['name' => '可访问系统', 'code' => 'app_2']);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'http://company.stub/api/v1/system-apps/accessible'
                && ($request->header('X-Company-Id')[0] ?? '') === '1'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_system_apps_access_members_put_proxies_body(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (Request $request) {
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
                && preg_match('#^/api/v1/system-apps/3/access-members$#', $path)) {
                return Http::response([
                    'items' => [
                        [
                            'iam_user_id' => 9,
                            'user_id' => 5,
                            'display_name' => '张三',
                            'employee_no' => 'E001',
                            'permission_level' => 'admin',
                        ],
                    ],
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->putJson('/api/v1/system-apps/3/access-members', [
            'iam_user_ids' => [9],
        ], [
            'Authorization' => 'Bearer 1|fake-token',
        ])
            ->assertOk()
            ->assertJsonFragment(['iam_user_id' => 9, 'display_name' => '张三']);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'http://company.stub/api/v1/system-apps/3/access-members'
                || $request->method() !== 'PUT') {
                return false;
            }
            $body = json_decode($request->body(), true);

            return is_array($body) && ($body['iam_user_ids'] ?? null) === [9];
        });
    }
}
