<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FormsGatewayTest extends TestCase
{
    private function setupConfig(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);
    }

    public function test_instances_list_requires_bearer_token(): void
    {
        $this->setupConfig();

        $this->getJson('/api/v1/forms/instances?definition_id=1')
            ->assertStatus(401)
            ->assertJsonFragment(['message' => "\u{7f3a}\u{5c11}\u{6216}\u{65e0}\u{6548}\u{7684}\u{767b}\u{5f55}\u{51ed}\u{8bc1}"]);
    }

    public function test_instances_list_returns_401_when_auth_me_fails(): void
    {
        $this->setupConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            if (str_contains($request->url(), 'users.stub') && str_contains($request->url(), '/auth/me')) {
                return Http::response(['message' => 'Unauthenticated'], 401);
            }

            return Http::response(['message' => 'fallthrough'], 599);
        });

        $this->getJson('/api/v1/forms/instances?definition_id=1', [
            'Authorization' => 'Bearer bad-token',
        ])
            ->assertStatus(401);
    }

    public function test_instances_list_proxies_with_token_context_headers(): void
    {
        $this->setupConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 1,
                    'username' => 'tester',
                ], 200);
            }
            if ($request->method() === 'GET'
                && str_starts_with($url, 'http://forms.stub/api/v1/forms/instances')
                && ! str_contains($url, '/detail')
                && ! str_contains($url, 'subform-lines')) {
                return Http::response([
                    'items' => [],
                    'pagination' => ['total' => 0, 'page' => 1, 'per_page' => 20, 'last_page' => 1],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/forms/instances?definition_id=12&page=1&per_page=20', [
            'Authorization' => 'Bearer 1|valid',
        ])
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            if ($request->method() !== 'GET'
                || ! str_starts_with($request->url(), 'http://forms.stub/api/v1/forms/instances')) {
                return false;
            }

            return ($request->header('X-Company-Id')[0] ?? '') === '1'
                && ($request->header('X-User-Id')[0] ?? '') === '5';
        });
    }

    public function test_store_instance_proxies_with_token_context_headers(): void
    {
        $this->setupConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 7, 'company_id' => 2, 'username' => 'u7'], 200);
            }
            if ($request->method() === 'POST'
                && $url === 'http://forms.stub/api/v1/forms/instances') {
                $body = json_decode($request->body(), true);
                if (! is_array($body)
                    || ($body['definition_id'] ?? null) !== 3
                    || ($body['submit_mode'] ?? null) !== 'submit') {
                    return Http::response(['message' => 'unexpected body'], 500);
                }

                return Http::response([
                    'instance_id' => '6620b1c21d4b8b7a3f6d0c77',
                    'definition_id' => 3,
                    'mongo_instance_id' => '6620b1c21d4b8b7a3f6d0c77',
                    'lines_inserted' => 0,
                    'tenant_mysql' => 'company_2',
                    'tenant_mongodb' => 'company_2',
                ], 201);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/forms/instances', [
            'definition_id' => 3,
            'submit_mode' => 'submit',
            'root_values' => ['field_1' => 'hello'],
            'subform_values' => [],
        ], [
            'Authorization' => 'Bearer 1|valid',
        ])
            ->assertCreated()
            ->assertJsonPath('mongo_instance_id', '6620b1c21d4b8b7a3f6d0c77');

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'http://forms.stub/api/v1/forms/instances'
                && ($request->header('X-Company-Id')[0] ?? '') === '2'
                && ($request->header('X-User-Id')[0] ?? '') === '7';
        });
    }

    public function test_store_instance_forwards_empty_root_values_for_subform_only_form(): void
    {
        $this->setupConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 7, 'company_id' => 2, 'username' => 'u7'], 200);
            }
            if ($request->method() === 'POST'
                && $url === 'http://forms.stub/api/v1/forms/instances') {
                $body = json_decode($request->body(), true);
                if (! is_array($body) || ($body['root_values'] ?? null) !== []) {
                    return Http::response(['message' => 'unexpected body'], 500);
                }

                return Http::response([
                    'instance_id' => '6620b1c21d4b8b7a3f6d0c78',
                    'definition_id' => 3,
                    'mongo_instance_id' => '6620b1c21d4b8b7a3f6d0c78',
                    'lines_inserted' => 1,
                ], 201);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->postJson('/api/v1/forms/instances', [
            'definition_id' => 3,
            'submit_mode' => 'submit',
            'root_values' => [],
            'subform_values' => ['field_sub' => [['field_10' => 'x']]],
        ], [
            'Authorization' => 'Bearer 1|valid',
        ])
            ->assertCreated()
            ->assertJsonPath('lines_inserted', 1);
    }

    public function test_store_instance_still_requires_root_values_key(): void
    {
        $this->setupConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            if (str_contains($request->url(), 'users.stub') && str_contains($request->url(), '/auth/me')) {
                return Http::response(['user_id' => 7, 'company_id' => 2, 'username' => 'u7'], 200);
            }

            return Http::response(['message' => 'should not forward'], 500);
        });

        $this->postJson('/api/v1/forms/instances', [
            'definition_id' => 3,
            'submit_mode' => 'submit',
        ], [
            'Authorization' => 'Bearer 1|valid',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('root_values');
    }

    public function test_instance_detail_proxies_with_token(): void
    {
        $this->setupConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            }
            if ($request->method() === 'GET'
                && str_contains($url, 'http://forms.stub/api/v1/forms/instances/detail')) {
                return Http::response([
                    'mongo_instance_id' => '6620b1c21d4b8b7a3f6d0c77',
                    'definition_id' => 1,
                    'root_values' => ['a' => 1],
                    'subform_values' => [],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/forms/instances/detail?definition_id=1&mongo_instance_id=6620b1c21d4b8b7a3f6d0c77', [
            'Authorization' => 'Bearer 1|valid',
        ])
            ->assertOk()
            ->assertJsonPath('mongo_instance_id', '6620b1c21d4b8b7a3f6d0c77');
    }
}
