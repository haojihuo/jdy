<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CompanyListAccessTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'Bearer good-token';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'service.platform_company_id' => 0,
            'services.users.base_url' => 'http://users.test',
            'services.users.timeout' => 2,
            'services.internal.token' => 'test-internal-token',
        ]);
    }

    public function test_list_without_bearer_returns_401(): void
    {
        Http::fake();
        $company = $this->makeCompany('Hidden Co', 'HIDDEN');

        $this->getJson('/api/v1/companies')
            ->assertUnauthorized();
        Http::assertNothingSent();
        $this->assertDatabaseHas('companies', ['id' => $company->id]);
    }

    public function test_list_with_invalid_bearer_returns_401(): void
    {
        $company = $this->makeCompany('Hidden Co', 'HIDDEN');
        $this->fakeUsers(7, [
            ['company_id' => $company->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $response = $this->withHeaders(['Authorization' => 'Bearer bad-token'])
            ->getJson('/api/v1/companies');

        $response->assertUnauthorized();
        $this->assertStringNotContainsString('Hidden Co', $response->getContent());
    }

    public function test_member_sees_only_active_companies(): void
    {
        $own = $this->makeCompany('Own Co', 'OWN');
        $other = $this->makeCompany('Other Co', 'OTHER');
        $this->fakeUsers(7, [
            ['company_id' => $own->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies');

        $response->assertOk();
        $this->assertSame([$own->id], $this->ids($response->json()));
        $this->assertStringNotContainsString('Other Co', $response->getContent());
    }

    public function test_company_super_admin_cannot_see_unrelated_companies(): void
    {
        $own = $this->makeCompany('Admin Co', 'ADMIN');
        $other = $this->makeCompany('Other Co', 'OTHER');
        config(['service.platform_company_id' => 999]);
        $this->fakeUsers(7, [
            ['company_id' => $own->id, 'member_status' => 'active', 'permission_level' => 'super_admin'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies');

        $response->assertOk();
        $this->assertSame([$own->id], $this->ids($response->json()));
        $this->assertStringNotContainsString('Other Co', $response->getContent());
    }

    public function test_platform_super_admin_sees_all_companies(): void
    {
        $platform = $this->makeCompany('Platform', 'PLATFORM');
        $customer = $this->makeCompany('Customer', 'CUSTOMER');
        config(['service.platform_company_id' => $platform->id]);
        $this->fakeUsers(7, [
            ['company_id' => $platform->id, 'member_status' => 'active', 'permission_level' => 'super_admin'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies');

        $response->assertOk();
        $this->assertEqualsCanonicalizing([$platform->id, $customer->id], $this->ids($response->json()));
    }

    public function test_unconfigured_platform_company_cannot_list_everything(): void
    {
        $own = $this->makeCompany('Admin Co', 'ADMIN');
        $other = $this->makeCompany('Other Co', 'OTHER');
        config(['service.platform_company_id' => 0]);
        $this->fakeUsers(7, [
            ['company_id' => $own->id, 'member_status' => 'active', 'permission_level' => 'super_admin'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies');

        $response->assertOk();
        $this->assertSame([$own->id], $this->ids($response->json()));
        $this->assertStringNotContainsString('Other Co', $response->getContent());
    }

    public function test_frozen_and_disabled_memberships_are_excluded(): void
    {
        $active = $this->makeCompany('Active Co', 'ACTIVE');
        $frozen = $this->makeCompany('Frozen Co', 'FROZEN');
        $disabled = $this->makeCompany('Disabled Co', 'DISABLED');
        $this->fakeUsers(7, [
            ['company_id' => $active->id, 'member_status' => 'active', 'permission_level' => 'employee'],
            ['company_id' => $frozen->id, 'member_status' => 'frozen', 'permission_level' => 'super_admin'],
            ['company_id' => $disabled->id, 'member_status' => 'disabled', 'permission_level' => 'admin'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies');

        $response->assertOk();
        $this->assertSame([$active->id], $this->ids($response->json()));
    }

    public function test_forged_identity_and_role_do_not_expand_scope(): void
    {
        $own = $this->makeCompany('Own Co', 'OWN');
        $other = $this->makeCompany('Other Co', 'OTHER');
        $this->fakeUsers(7, [
            ['company_id' => $own->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies?identity=platform_admin&role=super_admin&permission_level=super_admin');

        $response->assertOk();
        $this->assertSame([$own->id], $this->ids($response->json()));
    }

    public function test_forged_user_id_header_is_not_forwarded(): void
    {
        $own = $this->makeCompany('Own Co', 'OWN');
        $other = $this->makeCompany('Other Co', 'OTHER');
        $this->fakeUsers(7, [
            ['company_id' => $own->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $response = $this->asUser()
            ->withHeaders(['X-User-Id' => '999'])
            ->getJson('/api/v1/companies');

        $response->assertOk();
        $this->assertSame([$own->id], $this->ids($response->json()));
        Http::recorded(function (Request $request) {
            $this->assertFalse($request->hasHeader('X-User-Id'));
            $this->assertSame(self::TOKEN, $this->headerValue($request, 'Authorization'));
        });
    }

    public function test_company_id_outside_scope_returns_empty_array(): void
    {
        $own = $this->makeCompany('Own Co', 'OWN');
        $other = $this->makeCompany('Other Co', 'OTHER');
        $this->fakeUsers(7, [
            ['company_id' => $own->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $this->asUser()
            ->getJson('/api/v1/companies?company_id='.$other->id)
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_users_service_401_does_not_return_companies(): void
    {
        $this->assertFailureDoesNotReturnCompanies(401, 401);
    }

    public function test_users_service_403_does_not_return_companies(): void
    {
        $this->assertFailureDoesNotReturnCompanies(403, 401);
    }

    public function test_users_service_5xx_does_not_return_companies(): void
    {
        $this->assertFailureDoesNotReturnCompanies(500, 503);
    }

    public function test_users_service_connection_failure_does_not_return_companies(): void
    {
        $company = $this->makeCompany('Secret Co', 'SECRET');
        Http::fake(function () {
            throw new ConnectionException('timeout');
        });

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->asUser()->getJson('/api/v1/companies');

        $response->assertStatus(503);
        $this->assertStringNotContainsString('Secret Co', $response->getContent());
        $this->assertDidNotSelectCompanies();
        $this->assertDatabaseHas('companies', ['id' => $company->id]);
    }

    public function test_missing_users_service_base_url_does_not_return_companies(): void
    {
        $company = $this->makeCompany('Secret Co', 'SECRET');
        config(['services.users.base_url' => '']);
        Http::fake();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->asUser()->getJson('/api/v1/companies');

        $response->assertStatus(503);
        $this->assertStringNotContainsString('Secret Co', $response->getContent());
        Http::assertNothingSent();
        $this->assertDidNotSelectCompanies();
        $this->assertDatabaseHas('companies', ['id' => $company->id]);
    }

    public function test_list_omits_secret_fields(): void
    {
        $company = $this->makeCompany('Public Co', 'PUBLIC');
        $this->fakeUsers(7, [
            ['company_id' => $company->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies');

        $response->assertOk();
        $this->assertSame([
            'id', 'name', 'code', 'status', 'contact', 'address', 'plan_id',
            'identity_type', 'registered_at', 'creator_user_id', 'created_at', 'updated_at',
        ], array_keys($response->json(0)));
        $this->assertResponseOmitsSecrets($response->getContent());
    }

    public function test_page_returns_the_requested_offset(): void
    {
        $first = $this->makeCompany('First', 'FIRST');
        $second = $this->makeCompany('Second', 'SECOND');
        $third = $this->makeCompany('Third', 'THIRD');
        $this->fakeUsers(7, [
            ['company_id' => $first->id, 'member_status' => 'active', 'permission_level' => 'employee'],
            ['company_id' => $second->id, 'member_status' => 'active', 'permission_level' => 'employee'],
            ['company_id' => $third->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $pageOne = $this->asUser()->getJson('/api/v1/companies?page=1&per_page=1');
        $pageTwo = $this->asUser()->getJson('/api/v1/companies?page=2&per_page=1');

        $pageOne->assertOk();
        $pageTwo->assertOk();
        $this->assertSame([$third->id], $this->ids($pageOne->json()));
        $this->assertSame([$second->id], $this->ids($pageTwo->json()));
    }

    public function test_per_page_overrides_limit(): void
    {
        $first = $this->makeCompany('First', 'FIRST');
        $second = $this->makeCompany('Second', 'SECOND');
        $this->fakeUsers(7, [
            ['company_id' => $first->id, 'member_status' => 'active', 'permission_level' => 'employee'],
            ['company_id' => $second->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies?limit=50&per_page=1');

        $response->assertOk();
        $this->assertCount(1, $response->json());
        $this->assertSame([$second->id], $this->ids($response->json()));
    }

    public function test_keyword_matches_name_or_code(): void
    {
        $alpha = $this->makeCompany('Alpha Name', 'CODE-A');
        $beta = $this->makeCompany('Beta Name', 'CODE-B');
        $this->fakeUsers(7, [
            ['company_id' => $alpha->id, 'member_status' => 'active', 'permission_level' => 'employee'],
            ['company_id' => $beta->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $byName = $this->asUser()->getJson('/api/v1/companies?keyword=Alpha');
        $byCode = $this->asUser()->getJson('/api/v1/companies?keyword=CODE-B');

        $this->assertSame([$alpha->id], $this->ids($byName->json()));
        $this->assertSame([$beta->id], $this->ids($byCode->json()));
    }

    public function test_code_matches_exactly(): void
    {
        $exact = $this->makeCompany('Exact', 'ACME');
        $prefix = $this->makeCompany('Prefix', 'ACME-2');
        $this->fakeUsers(7, [
            ['company_id' => $exact->id, 'member_status' => 'active', 'permission_level' => 'employee'],
            ['company_id' => $prefix->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies?code=ACME');

        $response->assertOk();
        $this->assertSame([$exact->id], $this->ids($response->json()));
    }

    public function test_invalid_page_and_size_return_422(): void
    {
        $company = $this->makeCompany('Own Co', 'OWN');
        $this->fakeUsers(7, [
            ['company_id' => $company->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $this->asUser()->getJson('/api/v1/companies?page=0')->assertStatus(422);
        $this->asUser()->getJson('/api/v1/companies?per_page=101')->assertStatus(422);
        $this->asUser()->getJson('/api/v1/companies?limit=0')->assertStatus(422);
    }

    public function test_detail_outside_scope_returns_404(): void
    {
        $own = $this->makeCompany('Own Co', 'OWN');
        $other = $this->makeCompany('Other Co', 'OTHER');
        $this->fakeUsers(7, [
            ['company_id' => $own->id, 'member_status' => 'active', 'permission_level' => 'super_admin'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies/'.$other->id);

        $response->assertNotFound();
        $this->assertResponseOmitsSecrets($response->getContent());
        $this->assertStringNotContainsString('Other Co', $response->getContent());
    }

    public function test_detail_uses_field_whitelist(): void
    {
        $company = $this->makeCompany('Public Co', 'PUBLIC');
        $this->fakeUsers(7, [
            ['company_id' => $company->id, 'member_status' => 'active', 'permission_level' => 'employee'],
        ]);

        $response = $this->asUser()->getJson('/api/v1/companies/'.$company->id);

        $response->assertOk()->assertJsonPath('id', $company->id)->assertJsonPath('code', 'PUBLIC');
        $this->assertSame([
            'id', 'name', 'code', 'status', 'contact', 'address', 'plan_id',
            'identity_type', 'registered_at', 'creator_user_id', 'created_at', 'updated_at',
        ], array_keys($response->json()));
        $this->assertResponseOmitsSecrets($response->getContent());
    }

    public function test_internal_summary_returns_name_and_status(): void
    {
        $company = $this->makeCompany('Picker Co', 'PICK', ['status' => 'suspended']);

        $response = $this->withHeaders(['X-Internal-Service-Token' => 'test-internal-token'])
            ->getJson('/api/v1/internal/companies/'.$company->id.'/summary');

        $response->assertOk()->assertExactJson([
            'id' => $company->id,
            'name' => 'Picker Co',
            'status' => 'suspended',
        ]);
    }

    public function test_public_detail_without_bearer_does_not_return_summary(): void
    {
        $company = $this->makeCompany('Picker Co', 'PICK');

        $this->flushHeaders();
        $missing = $this->getJson('/api/v1/companies/'.$company->id);
        $missing->assertUnauthorized();
        $this->assertStringNotContainsString('Picker Co', $missing->getContent());

        $this->flushHeaders();
        $internalOnly = $this->withHeaders(['X-Internal-Service-Token' => 'test-internal-token'])
            ->getJson('/api/v1/companies/'.$company->id);
        $internalOnly->assertUnauthorized();
        $this->assertStringNotContainsString('Picker Co', $internalOnly->getContent());

        $this->flushHeaders();
        $wrongHeader = $this->withHeaders(['X-Internal' => 'test-internal-token'])
            ->getJson('/api/v1/internal/companies/'.$company->id.'/summary');
        $wrongHeader->assertUnauthorized();

        $this->flushHeaders();
        $wrongValue = $this->withHeaders(['X-Internal-Service-Token' => 'other-token'])
            ->getJson('/api/v1/internal/companies/'.$company->id.'/summary');
        $wrongValue->assertUnauthorized();
        $this->assertResponseOmitsSecrets($wrongValue->getContent());
    }

    private function assertFailureDoesNotReturnCompanies(int $upstreamStatus, int $expectedStatus): void
    {
        $company = $this->makeCompany('Secret Co', 'SECRET-'.$upstreamStatus);
        Http::fake(function (Request $request) use ($upstreamStatus) {
            if (str_contains($request->url(), '/auth/me')) {
                return Http::response(['message' => 'upstream'], $upstreamStatus);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->asUser()->getJson('/api/v1/companies');

        $response->assertStatus($expectedStatus);
        $this->assertStringNotContainsString('Secret Co', $response->getContent());
        $this->assertDidNotSelectCompanies();
        $this->assertDatabaseHas('companies', ['id' => $company->id]);
    }

    private function assertDidNotSelectCompanies(): void
    {
        foreach (DB::getQueryLog() as $query) {
            $sql = strtolower((string) ($query['query'] ?? ''));
            $this->assertStringNotContainsString('from "companies"', $sql);
            $this->assertStringNotContainsString('from `companies`', $sql);
        }
    }

    private function assertResponseOmitsSecrets(string $body): void
    {
        foreach ([
            'wechat_appid',
            'wechat_appsecret',
            'wechat_token',
            'mysql_database',
            'mongodb_database',
            'provision_error',
            'wx-secret-value',
            'wx-token-value',
            'db_secret_name',
            'mongo_secret_name',
            'provision-secret-error',
        ] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    /**
     * @param  list<array{company_id: int, member_status: string, permission_level: string}>  $memberships
     */
    private function fakeUsers(int $userId, array $memberships): void
    {
        Http::fake(function (Request $request) use ($userId, $memberships) {
            if ($request->hasHeader('X-User-Id')) {
                return Http::response(['message' => 'forged'], 500);
            }
            if ($this->headerValue($request, 'Authorization') !== self::TOKEN) {
                return Http::response(['message' => 'invalid'], 401);
            }
            if (str_contains($request->url(), '/auth/memberships')) {
                return Http::response(['memberships' => $memberships], 200);
            }
            if (preg_match('#/auth/me(?:\?|$)#', $request->url()) === 1) {
                return Http::response(['user_id' => $userId], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function makeCompany(string $name, string $code, array $extra = []): Company
    {
        return Company::query()->create(array_merge([
            'name' => $name,
            'code' => $code,
            'contact' => 'contact',
            'address' => 'address',
            'plan_id' => 3,
            'identity_type' => 'enterprise',
            'status' => 'active',
            'creator_user_id' => 4,
            'wechat_appid' => 'wx-app',
            'wechat_appsecret' => 'wx-secret-value',
            'wechat_token' => 'wx-token-value',
            'mysql_database' => 'db_secret_name',
            'mongodb_database' => 'mongo_secret_name',
            'provision_error' => 'provision-secret-error',
        ], $extra));
    }

    /**
     * @param  mixed  $payload
     * @return list<int>
     */
    private function ids(mixed $payload): array
    {
        $this->assertIsArray($payload);

        return array_map(static fn ($row) => (int) ($row['id'] ?? 0), $payload);
    }

    private function headerValue(Request $request, string $name): string
    {
        $value = $request->header($name);
        if (is_array($value)) {
            return (string) ($value[0] ?? '');
        }

        return (string) $value;
    }

    private function asUser(): static
    {
        return $this->withHeaders([
            'Authorization' => self::TOKEN,
            'Accept' => 'application/json',
        ]);
    }
}
