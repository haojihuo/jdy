<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FormDesignerMaintainGatewayTest extends TestCase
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

    private function fakeUpstream(string $maintainAccess, int $formsStatus = 201): void
    {
        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($maintainAccess, $formsStatus) {
            $url = $request->url();

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 15,
                    'company_id' => 12,
                    'username' => 'designer',
                    'company_status' => 'active',
                ], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['readonly' => false, 'status' => 'active'], 200);
            }

            if (str_contains($url, 'company.stub') && str_contains($url, '/form-designer/maintain-access')) {
                return Http::response(['access' => $maintainAccess], 200);
            } // jdy2-p4
            // jdy2-p4: maintain scope
            if (str_contains($request->url(), '/system-apps/designable')) {
                return Http::response([['id' => 9]], 200);
            }
            if (str_contains($request->url(), '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            if (str_contains($request->url(), '/form-designer/maintain-access')) {
                return Http::response(['access' => 'edit'], 200);
            }

            if (str_contains($url, 'forms.stub') && str_contains($url, '/forms/designer/definitions')) {
                return Http::response(['id' => 8], $formsStatus);
            }

            if (str_contains($url, 'forms.stub') && str_contains($url, '/forms/instances')) {
                return Http::response(['id' => 3], 201);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    public function test_save_definition_is_rejected_without_edit(): void
    {
        $this->remoteConfig();
        $this->fakeUpstream('none');

        $this->postJson('/api/v1/forms/designer/definitions', $this->definitionBody(), [
            'Authorization' => 'Bearer 1|no-edit',
        ])->assertStatus(403);

        Http::assertNotSent(function (\Illuminate\Http\Client\Request $request): bool {
            return str_contains($request->url(), 'forms.stub');
        });
    }

    public function test_save_definition_is_forwarded_with_edit(): void
    {
        $this->remoteConfig();
        $this->fakeUpstream('edit');

        $this->postJson('/api/v1/forms/designer/definitions', $this->definitionBody(), [
            'Authorization' => 'Bearer 1|has-edit',
        ])->assertStatus(201)->assertJsonPath('id', 8);
    }

    public function test_form_instance_write_does_not_use_maintain_permission(): void
    {
        $this->remoteConfig();
        $this->fakeUpstream('none');

        $this->postJson('/api/v1/forms/instances', [
            'definition_id' => 1,
            'submit_mode' => 'draft',
            'root_values' => [],
        ], [
            'Authorization' => 'Bearer 1|fill-form',
        ])->assertStatus(201)->assertJsonPath('id', 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function definitionBody(): array
    {
        return [
            'system_id' => 9,
            'column_id' => 3,
            'schema' => [
                'formSchema' => ['title' => 'demo'],
                'fieldSchema' => [],
            ],
        ];
    }
}
