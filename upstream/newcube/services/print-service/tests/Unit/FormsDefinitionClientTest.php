<?php

namespace Tests\Unit;

use App\Domain\Forms\FormsDefinitionClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FormsDefinitionClientTest extends TestCase
{
    public function test_it_reads_field_schema_with_tenant_and_system_headers(): void
    {
        config(['services.forms.url' => 'http://forms.test']);
        Http::fake([
            'http://forms.test/api/v1/forms/designer/definitions*' => Http::response([
                'schema' => [
                    'fieldSchema' => [
                        ['code' => 'title', 'type' => 'input'],
                        'invalid-field',
                    ],
                ],
            ]),
        ]);

        $fields = app(FormsDefinitionClient::class)->fieldSchema(7, 8, 9, 'Bearer test-token');

        $this->assertSame([['code' => 'title', 'type' => 'input']], $fields);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && str_contains($request->url(), 'system_id=8')
                && str_contains($request->url(), 'column_id=9')
                && $request->hasHeader('Accept', 'application/json')
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request->hasHeader('X-Company-Id', '7')
                && $request->hasHeader('X-System-Id', '8');
        });
    }

    public function test_it_skips_invalid_context_without_an_http_request(): void
    {
        Http::fake();

        $fields = app(FormsDefinitionClient::class)->fieldSchema(0, 8, 9);

        $this->assertSame([], $fields);
        Http::assertNothingSent();
    }
}
