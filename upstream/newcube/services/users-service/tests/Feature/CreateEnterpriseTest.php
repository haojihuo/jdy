<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CreateEnterpriseTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_enterprise_orchestrates_company_membership_and_provision(): void
    {
        Http::fake([
            'http://company.test/api/v1/companies' => Http::response([
                'id' => 100,
                'name' => '新企业A',
                'code' => 'corp_a',
                'status' => 'active',
            ], 201),
            'http://company.test/api/v1/companies/100/provision-db' => Http::response([
                'company_id' => 100,
                'status' => 'ready',
                'message' => 'Tenant database is ready',
                'mysql_database' => 'company_100',
            ], 200),
        ]);

        $user = User::factory()->create([
            'username' => 'founder',
            'mobile' => '13800138555',
            'password' => 'secret123',
        ]);

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/create-enterprise', [
            'name' => '新企业A',
            'code' => 'corp_a',
        ]);

        $response->assertCreated()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('company_id', 100)
            ->assertJsonPath('company_name', '新企业A')
            ->assertJsonPath('company_code', 'corp_a')
            ->assertJsonPath('provision_status', 'ready')
            ->assertJsonStructure(['token', 'token_type']);

        $membership = UserCompany::query()
            ->where('user_id', $user->id)
            ->where('company_id', 100)
            ->first();
        $this->assertNotNull($membership);
        $this->assertTrue((bool) $membership->is_owner);
        $this->assertSame('active', $membership->member_status);
        $this->assertSame('super_admin', $membership->permission_level);
        $this->assertNotNull($membership->joined_at);

        $localCompany = Company::query()->where('name', '新企业A')->first();
        $this->assertNotNull($localCompany);
        $this->assertSame('新企业A', $localCompany->name);

        Http::assertSent(function ($request) use ($user) {
            if ($request->url() !== 'http://company.test/api/v1/companies' || $request->method() !== 'POST') {
                return false;
            }

            $body = $request->data();

            return ($body['creator_user_id'] ?? null) === $user->id
                && ($body['name'] ?? null) === '新企业A'
                && ($body['code'] ?? null) === 'corp_a';
        });
    }

    public function test_create_enterprise_requires_authentication(): void
    {
        Http::fake();

        $response = $this->postJson('/api/v1/auth/create-enterprise', [
            'name' => '新企业A',
            'code' => 'corp_a',
        ]);

        $response->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_create_enterprise_forwards_company_validation_errors(): void
    {
        Http::fake([
            'http://company.test/api/v1/companies' => Http::response([
                'message' => 'The given data was invalid.',
                'errors' => [
                    'code' => ['The code has already been taken.'],
                ],
            ], 422),
        ]);

        $user = User::factory()->create([
            'username' => 'founder',
            'mobile' => '13800138444',
            'password' => 'secret123',
        ]);

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/create-enterprise', [
            'name' => '新企业A',
            'code' => 'dup_code',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $this->assertSame(0, UserCompany::query()->count());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function acceptedCompanyNames(): array
    {
        return [
            'chinese' => ['北京科技有限公司', '北京科技有限公司'],
            'tianjin' => ['天津盛世安泰', '天津盛世安泰'],
            'english' => ['ABC Technology Co., Ltd.', 'ABC Technology Co., Ltd.'],
            'mixed' => ['ABC科技有限公司', 'ABC科技有限公司'],
            'parentheses' => ['深圳市某某科技（中国）有限公司', '深圳市某某科技（中国）有限公司'],
            'trimmed' => ['  北京科技有限公司  ', '北京科技有限公司'],
            'max characters' => [str_repeat('企', 128), str_repeat('企', 128)],
        ];
    }

    #[DataProvider('acceptedCompanyNames')]
    public function test_create_enterprise_accepts_normal_company_names(string $input, string $expected): void
    {
        Http::fake([
            'http://company.test/api/v1/companies' => Http::response([
                'id' => 100,
                'name' => $expected,
                'code' => 'corp_ok',
                'status' => 'active',
            ], 201),
            'http://company.test/api/v1/companies/100/provision-db' => Http::response([
                'company_id' => 100,
                'status' => 'ready',
                'message' => 'Tenant database is ready',
            ], 200),
        ]);

        Sanctum::actingAs($this->makeFounder());

        $response = $this->postJson('/api/v1/auth/create-enterprise', [
            'name' => $input,
            'code' => 'corp_ok',
        ]);

        $response->assertCreated()
            ->assertJsonPath('company_id', 100)
            ->assertJsonPath('company_name', $expected)
            ->assertJsonStructure(['token', 'token_type']);

        $this->assertSame(1, Company::query()->where('name', $expected)->count());
        $this->assertSame(1, UserCompany::query()->count());

        Http::assertSent(function ($request) use ($expected) {
            if ($request->url() !== 'http://company.test/api/v1/companies' || $request->method() !== 'POST') {
                return false;
            }

            return ($request->data()['name'] ?? null) === $expected;
        });
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rejectedCompanyNames(): array
    {
        $unsafe = '企业名称格式不正确，请输入合法的企业名称';
        $tooLong = '企业名称最多 128 个字，请改短一点';

        return [
            'img onerror' => ['<img src=x onerror=alert(1)>', $unsafe],
            'script' => ['<script>alert(1)</script>', $unsafe],
            'svg onload' => ['<svg onload=alert(1)>', $unsafe],
            'javascript protocol' => ['javascript:alert(1)', $unsafe],
            'img event only' => ['<img onerror=alert(1)>', $unsafe],
            'div' => ['<div>测试</div>', $unsafe],
            'anchor javascript' => ['<a href="javascript:alert(1)">test</a>', $unsafe],
            'body onload' => ['<body onload=alert(1)>', $unsafe],
            'entity encoded script' => ['&lt;script&gt;alert(1)&lt;/script&gt;', $unsafe],
            'url encoded img' => ['%3Cimg%20src=x%20onerror=alert(1)%3E', $unsafe],
            'too long' => [str_repeat('企', 129), $tooLong],
        ];
    }

    #[DataProvider('rejectedCompanyNames')]
    public function test_create_enterprise_rejects_unsafe_company_names(string $name, string $message): void
    {
        Http::fake();

        Sanctum::actingAs($this->makeFounder());

        $response = $this->postJson('/api/v1/auth/create-enterprise', [
            'name' => $name,
            'code' => 'corp_bad',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['name'])
            ->assertJsonPath('errors.name.0', $message)
            ->assertJsonMissingPath('token');

        Http::assertNothingSent();
        $this->assertSame(0, Company::query()->count());
        $this->assertSame(0, UserCompany::query()->count());
    }

    public function test_create_enterprise_rejects_blank_company_name(): void
    {
        Http::fake();

        Sanctum::actingAs($this->makeFounder());

        $response = $this->postJson('/api/v1/auth/create-enterprise', [
            'name' => '   ',
            'code' => 'corp_blank',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('errors.name.0', '请输入企业名称')
            ->assertJsonMissingPath('token');

        Http::assertNothingSent();
        $this->assertSame(0, Company::query()->count());
        $this->assertSame(0, UserCompany::query()->count());
    }

    public function test_create_enterprise_forwards_certified_name_rejection_without_binding(): void
    {
        Http::fake([
            'http://company.test/api/v1/companies' => Http::response([
                'message' => 'The given data was invalid.',
                'errors' => [
                    'name' => ['该企业名称已完成实名认证，不能重复创建。'],
                ],
            ], 422),
        ]);

        Sanctum::actingAs($this->makeFounder());

        $response = $this->postJson('/api/v1/auth/create-enterprise', [
            'name' => '北京示例科技有限公司',
            'code' => 'corp_certified',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('errors.name.0', '该企业名称已完成实名认证，不能重复创建。')
            ->assertJsonMissingPath('token');

        $this->assertSame(0, Company::query()->count());
        $this->assertSame(0, UserCompany::query()->count());
        Http::assertNotSent(function ($request) {
            return str_contains($request->url(), '/provision-db');
        });
    }

    private function makeFounder(): User
    {
        return User::factory()->create([
            'username' => 'founder',
            'mobile' => '13800138000',
            'password' => 'secret123',
        ]);
    }
}
