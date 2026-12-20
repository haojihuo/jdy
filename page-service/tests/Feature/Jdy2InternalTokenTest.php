<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * W5：page-service 直连 company / forms / datafactory 时带服务间口令；发往别的地址不带；没配置不带；调用方自带的不覆盖。
 */
class Jdy2InternalTokenTest extends TestCase
{
    private const TOKEN = 'w5-test-internal-service-token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_internal.internal_service_token' => self::TOKEN]);
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
    }

    public function test_company_forms_datafactory_get_token(): void
    {
        Http::get('http://company.test/api/v1/org/members');
        Http::asJson()->post('http://forms.test/api/v1/forms/instances/query', ['a' => 1]);
        Http::get('http://datafactory.test/api/v1/internal/x');

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-Internal-Service-Token', self::TOKEN));
        foreach (['company.test', 'forms.test', 'datafactory.test'] as $host) {
            Http::assertSent(fn (Request $r) => str_contains($r->url(), $host) && $r->header('X-Internal-Service-Token') === [self::TOKEN]);
        }
    }

    public function test_other_hosts_never_get_token(): void
    {
        Http::get('http://ai.test/api/v1/whatever');
        Http::get('http://company.test:8443/api/v1/org/members');   // 端口不同 = 不是同一个服务
        Http::get('https://company.test/api/v1/org/members');      // 协议不同

        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('X-Internal-Service-Token'));
    }

    public function test_no_token_configured_sends_nothing(): void
    {
        config(['jdy2_internal.internal_service_token' => '']);
        Http::get('http://company.test/api/v1/org/members');

        Http::assertNotSent(fn (Request $r) => $r->hasHeader('X-Internal-Service-Token'));
    }

    public function test_caller_supplied_header_is_kept(): void
    {
        Http::withHeaders(['X-Internal-Service-Token' => 'caller-own'])->get('http://forms.test/api/v1/forms/designer/definitions');

        Http::assertSent(fn (Request $r) => $r->header('X-Internal-Service-Token') === ['caller-own']);
    }
}
