<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CompanyListProxyTest extends TestCase
{
    private const TOKEN = 'gateway-token';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
        ]);
    }

    public function test_company_list_without_token_returns_401(): void
    {
        Http::fake();

        $this->getJson('/api/v1/companies')->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_forged_user_id_header_is_not_forwarded(): void
    {
        $this->fakeAuthAndCompany([['id' => 1, 'name' => 'A']]);

        $this->withToken(self::TOKEN)
            ->withHeaders(['X-User-Id' => '999'])
            ->getJson('/api/v1/companies')
            ->assertOk();

        $company = $this->companyRequest();
        $this->assertFalse($company->hasHeader('X-User-Id'));
        $this->assertSame('Bearer '.self::TOKEN, $this->headerValue($company, 'Authorization'));
    }

    public function test_forged_role_query_is_not_forwarded(): void
    {
        $this->fakeAuthAndCompany([['id' => 1, 'name' => 'A']]);

        $this->withToken(self::TOKEN)->getJson(
            '/api/v1/companies?identity=platform_admin&role=super_admin&permission_level=super_admin'
        )->assertOk();

        $url = $this->companyRequest()->url();
        $this->assertStringNotContainsString('identity=', $url);
        $this->assertStringNotContainsString('permission_level=', $url);
        $this->assertStringNotContainsString('role=', $url);
    }

    public function test_original_authorization_is_forwarded_for_list_and_detail(): void
    {
        $this->fakeAuthAndCompany(['id' => 12, 'name' => 'Acme']);

        $this->withToken(self::TOKEN)
            ->withHeaders(['X-User-Id' => '999'])
            ->getJson('/api/v1/companies/12')
            ->assertOk()
            ->assertJsonPath('id', 12);

        $company = $this->companyRequest();
        $this->assertStringContainsString('/api/v1/companies/12', $company->url());
        $this->assertSame('Bearer '.self::TOKEN, $this->headerValue($company, 'Authorization'));
        $this->assertFalse($company->hasHeader('X-User-Id'));
    }

    public function test_filter_and_page_query_is_forwarded(): void
    {
        $this->fakeAuthAndCompany([]);

        $this->withToken(self::TOKEN)->getJson(
            '/api/v1/companies?page=2&per_page=10&limit=50&keyword=acme&code=ACME&company_id=3'
        )->assertOk();

        $url = $this->companyRequest()->url();
        $this->assertStringContainsString('page=2', $url);
        $this->assertStringContainsString('per_page=10', $url);
        $this->assertStringContainsString('limit=50', $url);
        $this->assertStringContainsString('keyword=acme', $url);
        $this->assertStringContainsString('code=ACME', $url);
        $this->assertStringContainsString('company_id=3', $url);
    }

    public function test_downstream_status_is_preserved(): void
    {
        $status = 401;
        Http::fake(function (Request $request) use (&$status) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'ops',
                ], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/api/v1/companies')) {
                return Http::response(['message' => 'downstream'], $status);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        foreach ([401, 422, 503] as $status) {
            $this->withToken(self::TOKEN)
                ->getJson('/api/v1/companies')
                ->assertStatus($status)
                ->assertJsonPath('message', 'downstream');
        }
    }

    public function test_company_list_response_stays_a_json_array(): void
    {
        $this->fakeAuthAndCompany([
            ['id' => 2, 'name' => 'Later'],
            ['id' => 1, 'name' => 'Earlier'],
        ]);

        $response = $this->withToken(self::TOKEN)->getJson('/api/v1/companies');

        $response->assertOk();
        $this->assertSame(2, $response->json('0.id'));
        $this->assertSame(1, $response->json('1.id'));
        $this->assertIsArray($response->json());
    }

    public function test_internal_summary_is_not_registered_on_the_gateway(): void
    {
        Http::fake();

        $this->getJson('/api/v1/internal/companies/1/summary')->assertNotFound();
        Http::assertNothingSent();
    }

    /**
     * @param  array<mixed>  $body
     */
    private function fakeAuthAndCompany(array $body, int $companyStatus = 200): void
    {
        Http::fake(function (Request $request) use ($body, $companyStatus) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'ops',
                ], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/api/v1/companies')) {
                return Http::response($body, $companyStatus);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function headerValue(Request $request, string $name): string
    {
        $value = $request->header($name);
        if (is_array($value)) {
            return (string) ($value[0] ?? '');
        }

        return (string) $value;
    }

    private function companyRequest(): Request
    {
        $matched = null;
        Http::recorded(function (Request $request) use (&$matched) {
            if (str_contains($request->url(), 'company.stub')) {
                $matched = $request;
            }
        });
        $this->assertInstanceOf(Request::class, $matched);

        return $matched;
    }
}
