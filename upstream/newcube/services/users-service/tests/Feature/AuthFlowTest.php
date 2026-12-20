<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_companies_then_login_and_me(): void
    {
        $company = new Company;
        $company->id = 5;
        $company->name = 'Flow 测试公司';
        $company->save();

        $user = User::factory()->create([
            'username' => 'flowuser',
            'mobile' => '13800138088',
            'password' => 'secret123',
        ]);
        UserCompany::query()->create(['user_id' => $user->id, 'company_id' => 5]);

        $companies = $this->postJson('/api/v1/auth/companies', [
            'username' => '13800138088',
            'password' => 'secret123',
        ]);
        $companies->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonCount(1, 'companies')
            ->assertJsonPath('companies.0.company_id', 5)
            ->assertJsonPath('companies.0.company_name', 'Flow 测试公司');

        $login = $this->postJson('/api/v1/auth/login', [
            'username' => '13800138088',
            'password' => 'secret123',
            'company_id' => 5,
        ]);
        $login->assertOk()
            ->assertJsonPath('company_id', 5)
            ->assertJsonStructure(['token', 'token_type']);

        $token = $login->json('token');
        $me = $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$token,
        ]);
        $me->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('company_id', 5)
            ->assertJsonPath('username', 'flowuser');
    }

    public function test_login_rejects_unknown_company(): void
    {
        $user = User::factory()->create([
            'username' => 'u2',
            'mobile' => '13800138002',
            'password' => 'secret123',
        ]);
        UserCompany::query()->create(['user_id' => $user->id, 'company_id' => 1]);

        $login = $this->postJson('/api/v1/auth/login', [
            'username' => '13800138002',
            'password' => 'secret123',
            'company_id' => 999,
        ]);
        $login->assertStatus(422)
            ->assertJsonValidationErrors(['company_id']);
    }

    public function test_companies_returns_null_name_when_company_row_missing(): void
    {
        $user = User::factory()->create([
            'username' => 'orphan',
            'mobile' => '13800138003',
            'password' => 'secret123',
        ]);
        UserCompany::query()->create(['user_id' => $user->id, 'company_id' => 999]);

        $res = $this->postJson('/api/v1/auth/companies', [
            'username' => '13800138003',
            'password' => 'secret123',
        ]);
        $res->assertOk()
            ->assertJsonPath('companies.0.company_id', 999)
            ->assertJsonPath('companies.0.company_name', null);
    }
}
