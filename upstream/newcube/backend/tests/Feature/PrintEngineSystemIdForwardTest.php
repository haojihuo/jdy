<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PrintEngineSystemIdForwardTest extends TestCase
{
    public function test_print_proxy_forwards_x_system_id(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.print_url' => 'http://print.stub',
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
            if (str_contains($url, 'print.stub')
                && $request->method() === 'GET'
                && str_contains($url, '/api/v1/print-templates')) {
                return Http::response(['data' => []], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->getJson('/api/v1/print-templates?system_id=7&column_id=1', [
            'Authorization' => 'Bearer 1|fake-token',
            'X-System-Id' => '7',
        ])->assertOk();

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'print.stub/api/v1/print-templates')) {
                return false;
            }

            return ($request->header('X-Company-Id')[0] ?? '') === '12'
                && ($request->header('X-User-Id')[0] ?? '') === '5'
                && ($request->header('X-System-Id')[0] ?? '') === '7';
        });
    }

    public function test_print_preset_proxy_keeps_resource_path(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.print_url' => 'http://print.stub',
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
            if (str_contains($url, 'print.stub/api/v1/print-template-presets')) {
                return Http::response(['data' => []], 200);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->getJson('/api/v1/print-template-presets', [
            'Authorization' => 'Bearer 1|fake-token',
        ])->assertOk();

        Http::assertSent(fn (Request $request): bool => str_contains(
            $request->url(),
            'print.stub/api/v1/print-template-presets'
        ));
    }

    public function test_print_export_forwards_system_header_and_file_response_headers(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.print_url' => 'http://print.stub',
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
            if (str_contains($url, 'print.stub/api/v1/print-templates/7/export')) {
                return Http::response('%PDF-1.7 export', 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="template.pdf"',
                ]);
            }

            return Http::response(['message' => 'unexpected url '.$url], 500);
        });

        $this->postJson('/api/v1/print-templates/7/export', [], [
            'Authorization' => 'Bearer 1|fake-token',
            'X-System-Id' => '7',
        ])->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="template.pdf"')
            ->assertContent('%PDF-1.7 export');

        Http::assertSent(fn (Request $request): bool => str_contains(
            $request->url(),
            'print.stub/api/v1/print-templates/7/export'
        ) && ($request->header('X-System-Id')[0] ?? '') === '7');
    }
}
