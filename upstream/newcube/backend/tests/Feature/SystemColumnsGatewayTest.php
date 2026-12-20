<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SystemColumnsGatewayTest extends TestCase
{
    private function fakeAuth(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'users.stub') && str_contains($request->url(), '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'tester',
                ], 200);
            } // jdy2-p4
            // jdy2-p4: columns auth
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 3]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }

            return Http::response(['message' => 'fallthrough'], 599);
        });
    }

    private function setupConfig(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);
    }

    public function test_tree_proxies_with_headers(): void
    {
        $this->setupConfig();
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            } // jdy2-p4
            // jdy2-p4: columns scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 1], ['id' => 2], ['id' => 3]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if ($request->method() === 'GET' && str_contains($url, '/system-apps/designable')) {
                return Http::response([['id' => 1, 'name' => '经营']], 200);
            }
            if ($request->method() === 'GET'
                && $url === 'http://company.stub/api/v1/system-apps/1/columns/tree') {
                return Http::response([
                    ['id' => 1, 'name' => '经营看板', 'node_type' => 'group'],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps/1/columns/tree', [
            'Authorization' => 'Bearer fake',
        ])
            ->assertOk()
            ->assertJsonFragment(['name' => '经营看板']);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'GET'
                || $request->url() !== 'http://company.stub/api/v1/system-apps/1/columns/tree') {
                return false;
            }

            return ($request->header('X-Company-Id')[0] ?? '') === '1'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_index_proxies_flat_list(): void
    {
        $this->setupConfig();
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            } // jdy2-p4
            // jdy2-p4: columns scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 1], ['id' => 2], ['id' => 3]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if ($request->method() === 'GET' && str_contains($url, '/system-apps/designable')) {
                return Http::response([['id' => 2, 'name' => '应用2']], 200);
            }
            if ($request->method() === 'GET'
                && $url === 'http://company.stub/api/v1/system-apps/2/columns') {
                return Http::response([
                    ['id' => 10, 'name' => '表单A', 'node_type' => 'form', 'parent_id' => null],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps/2/columns', [
            'Authorization' => 'Bearer fake',
        ])
            ->assertOk()
            ->assertJsonFragment(['id' => 10]);
    }

    public function test_store_proxies_create(): void
    {
        $this->setupConfig();
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            } // jdy2-p4
            // jdy2-p4: columns scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 1], ['id' => 2], ['id' => 3]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if ($request->method() === 'POST'
                && $url === 'http://company.stub/api/v1/system-apps/3/columns') {
                $body = json_decode($request->body(), true);
                if (! is_array($body)
                    || ($body['node_type'] ?? null) !== 'form'
                    || ($body['name'] ?? null) !== '未命名表单1') {
                    return Http::response(['message' => 'unexpected body'], 500);
                }

                return Http::response([
                    'id' => 101,
                    'system_app_id' => 3,
                    'parent_id' => null,
                    'node_type' => 'form',
                    'name' => '未命名表单1',
                    'sort_no' => 1000,
                    'code' => 'col_101',
                    'status' => 'draft',
                    'version' => 1,
                ], 201);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/system-apps/3/columns', [
            'node_type' => 'form',
            'name' => '未命名表单1',
        ], [
            'Authorization' => 'Bearer fake',
        ])
            ->assertCreated()
            ->assertJsonFragment(['code' => 'col_101', 'id' => 101]);
    }

    public function test_store_rejects_client_code(): void
    {
        $this->setupConfig();
        $this->fakeAuth();

        $this->postJson('/api/v1/system-apps/3/columns', [
            'node_type' => 'form',
            'code' => 'col_999',
        ], [
            'Authorization' => 'Bearer fake',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_store_validates_node_type(): void
    {
        $this->setupConfig();
        $this->fakeAuth();

        $this->postJson('/api/v1/system-apps/3/columns', [
            'node_type' => 'invalid_type',
        ], [
            'Authorization' => 'Bearer fake',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['node_type']);
    }

    public function test_rename_proxies_put(): void
    {
        $this->setupConfig();
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            } // jdy2-p4
            // jdy2-p4: columns scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 1], ['id' => 2], ['id' => 3]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if ($request->method() === 'PUT'
                && $url === 'http://company.stub/api/v1/columns/77/name') {
                $body = json_decode($request->body(), true);
                if (! is_array($body) || ($body['name'] ?? null) !== '改名后') {
                    return Http::response(['message' => 'unexpected body'], 500);
                }

                return Http::response([
                    'id' => 77, 'name' => '改名后', 'status' => 'active', 'version' => 2,
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->putJson('/api/v1/columns/77/name', [
            'name' => '改名后',
            'version' => 1,
        ], [
            'Authorization' => 'Bearer fake',
        ])
            ->assertOk()
            ->assertJsonFragment(['name' => '改名后']);
    }

    public function test_move_proxies_put(): void
    {
        $this->setupConfig();
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            } // jdy2-p4
            // jdy2-p4: columns scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 1], ['id' => 2], ['id' => 3]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if ($request->method() === 'PUT'
                && $url === 'http://company.stub/api/v1/columns/55/move') {
                $body = json_decode($request->body(), true);
                if (! is_array($body) || ($body['parent_id'] ?? null) !== 10) {
                    return Http::response(['message' => 'unexpected body'], 500);
                }

                return Http::response(['id' => 55, 'parent_id' => 10, 'version' => 3], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->putJson('/api/v1/columns/55/move', [
            'parent_id' => 10,
            'prev_id' => 12,
            'next_id' => 13,
            'version' => 2,
        ], [
            'Authorization' => 'Bearer fake',
        ])
            ->assertOk()
            ->assertJsonFragment(['parent_id' => 10]);
    }

    public function test_destroy_passes_cascade_flag(): void
    {
        $this->setupConfig();
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            } // jdy2-p4
            // jdy2-p4: columns scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 1], ['id' => 2], ['id' => 3]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if ($request->method() === 'DELETE'
                && str_starts_with($url, 'http://company.stub/api/v1/columns/9')
                && str_contains($url, 'cascade=1')) {
                return Http::response(['id' => 9, 'deleted_at' => '2026-05-13T00:00:00+00:00'], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->deleteJson('/api/v1/columns/9?cascade=1', [], [
            'Authorization' => 'Bearer fake',
        ])
            ->assertOk()
            ->assertJsonFragment(['id' => 9]);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/Api.disablecompanyformtasks'));
    }

    public function test_destroyed_form_stops_only_its_company_message_task(): void
    {
        $this->setupConfig();
        config(['atomic.crontab_url' => 'http://crontab.stub']);
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            } // jdy2-p4
            // jdy2-p4: columns scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 1], ['id' => 2], ['id' => 3]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }
            if ($request->method() === 'DELETE' && $url === 'http://company.stub/api/v1/columns/9') {
                return Http::response(['id' => 9, 'system_app_id' => 2, 'deleted_form_column_ids' => [9]], 200);
            }
            if ($url === 'http://crontab.stub/Api.disablecompanyformtasks') {
                return Http::response(['ok' => true, 'disabled' => 1, 'unchanged' => 0, 'skipped' => 0], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->deleteJson('/api/v1/columns/9', [], ['Authorization' => 'Bearer fake'])
            ->assertOk()
            ->assertJsonPath('push_task_stop.stopped', 1);

        Http::assertSent(fn (Request $request) => $request->url() === 'http://crontab.stub/Api.disablecompanyformtasks'
            && ($request['cid'] ?? null) === 1
            && ($request['systemId'] ?? null) === 2
            && ($request['columnId'] ?? null) === 9
            && ($request['formDeleted'] ?? null) === true
        );
    }

    public function test_tree_is_rejected_when_the_app_is_outside_designable_scope(): void
    {
        $this->setupConfig();
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 21, 'company_id' => 1, 'username' => 'member'], 200);
            }
            if ($request->method() === 'GET' && str_contains($url, '/system-apps/designable')) {
                return Http::response([], 200);
            }
            if (str_contains($url, '/columns/tree')) {
                return Http::response([['id' => 1, 'name' => '不应返回']], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/system-apps/10/columns/tree', [
            'Authorization' => 'Bearer fake',
        ])
            ->assertStatus(403)
            ->assertJsonPath('message', '该应用不在表单设计器可用范围内');

        Http::assertNotSent(function (Request $request): bool {
            return str_contains($request->url(), '/columns/tree');
        });
    }

    public function test_requires_bearer(): void
    {
        config(['atomic.mode' => 'remote']);

        $this->getJson('/api/v1/system-apps/1/columns/tree')
            ->assertStatus(401);
    }
}
