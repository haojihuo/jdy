<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DesignerDefinitionReadGatewayTest extends TestCase
{
    private function remoteConfig(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
        ]);
    }

    public function test_show_definition_is_rejected_before_reading_the_schema(): void
    {
        $this->remoteConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 21, 'company_id' => 1, 'username' => 'member'], 200);
            }
            if (str_contains($url, '/system-apps/designable')) {
                return Http::response([], 200);
            }
            if (str_contains($url, 'forms.stub')) {
                return Http::response([
                    'definition' => ['system_id' => 10, 'title' => 'QA-C-客户档案', 'status' => 'draft'],
                    'schema' => ['formSchema' => ['title' => '不应返回']],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/forms/designer/definitions?system_id=10&column_id=1', [
            'Authorization' => 'Bearer fake',
        ])
            ->assertStatus(403)
            ->assertJsonPath('message', '该应用不在表单设计器可用范围内');

        Http::assertNotSent(function (\Illuminate\Http\Client\Request $request): bool {
            return str_contains($request->url(), 'forms.stub');
        });
    }

    public function test_show_definition_by_id_hides_schema_outside_designable_scope(): void
    {
        $this->remoteConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 21, 'company_id' => 1, 'username' => 'member'], 200);
            }
            if (str_contains($url, '/system-apps/designable')) {
                return Http::response([['id' => 2, 'name' => '其他应用']], 200);
            }
            if (str_contains($url, 'forms.stub')) {
                return Http::response([
                    'definition' => ['id' => 9, 'system_id' => 10, 'status' => 'draft'],
                    'schema' => ['formSchema' => ['title' => '不应返回']],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/forms/designer/definitions?definition_id=9', [
            'Authorization' => 'Bearer fake',
        ])
            ->assertStatus(403)
            ->assertJsonMissing(['title' => '不应返回']);
    }

    public function test_show_definition_returns_schema_for_a_designable_app(): void
    {
        $this->remoteConfig();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 1, 'company_id' => 1, 'username' => 'admin'], 200);
            }
            if (str_contains($url, '/system-apps/designable')) {
                return Http::response([['id' => 10, 'name' => '应用10']], 200);
            }
            if (str_contains($url, 'forms.stub')) {
                return Http::response([
                    'definition' => ['system_id' => 10, 'title' => 'QA-C-客户档案', 'status' => 'draft'],
                    'schema' => ['formSchema' => ['title' => 'QA-C-客户档案']],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $this->getJson('/api/v1/forms/designer/definitions?system_id=10&column_id=1', [
            'Authorization' => 'Bearer fake',
        ])
            ->assertOk()
            ->assertJsonPath('definition.title', 'QA-C-客户档案');
    }
}
