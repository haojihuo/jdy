<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CompanyLoginVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_company_is_hidden_and_cannot_be_used_to_log_in(): void
    {
        $user = $this->member('13800138114');
        UserCompany::query()->create(['user_id' => $user->id, 'company_id' => 2]);
        UserCompany::query()->create(['user_id' => $user->id, 'company_id' => 14]);
        Http::fake([
            'http://company.test/api/v1/internal/companies/2/summary' => Http::response([
                'id' => 2,
                'name' => 'Live Co',
                'status' => 'active',
            ]),
            'http://company.test/api/v1/internal/companies/14/summary' => Http::response([
                'message' => 'missing',
            ], 404),
        ]);

        $companies = $this->postJson('/api/v1/auth/companies', [
            'username' => '13800138114',
            'password' => 'secret123',
        ]);

        $companies->assertOk();
        $this->assertSame([2], array_column($companies->json('companies'), 'company_id'));
        $this->assertSame([], $companies->json('suspended_companies'));

        $this->postJson('/api/v1/auth/login', [
            'username' => '13800138114',
            'password' => 'secret123',
            'company_id' => 14,
        ])->assertStatus(422)->assertJsonValidationErrors(['company_id']);
    }

    public function test_company_service_failure_still_lists_the_company_and_allows_login(): void
    {
        $user = $this->member('13800138115');
        UserCompany::query()->create(['user_id' => $user->id, 'company_id' => 15]);
        Http::fake([
            'http://company.test/api/v1/internal/companies/15/summary' => Http::response([
                'message' => 'unavailable',
            ], 503),
        ]);

        $companies = $this->postJson('/api/v1/auth/companies', [
            'username' => '13800138115',
            'password' => 'secret123',
        ]);

        $companies->assertOk();
        $this->assertSame(15, $companies->json('companies.0.company_id'));
        $this->assertNull($companies->json('companies.0.company_name'));

        $this->postJson('/api/v1/auth/login', [
            'username' => '13800138115',
            'password' => 'secret123',
            'company_id' => 15,
        ])->assertOk()->assertJsonPath('company_id', 15);
    }

    public function test_cancelled_company_is_hidden_and_login_is_rejected_until_restored(): void
    {
        $user = $this->member('13800138116');
        UserCompany::query()->create(['user_id' => $user->id, 'company_id' => 16]);
        $status = 'cancelled';
        Http::fake(function () use (&$status) {
            return Http::response([
                'id' => 16,
                'name' => 'Cancelled Co',
                'status' => $status,
            ]);
        });

        $companies = $this->postJson('/api/v1/auth/companies', [
            'username' => '13800138116',
            'password' => 'secret123',
        ]);
        $companies->assertOk();
        $this->assertSame([], $companies->json('companies'));
        $this->assertSame([], $companies->json('suspended_companies'));

        $this->postJson('/api/v1/auth/login', [
            'username' => '13800138116',
            'password' => 'secret123',
            'company_id' => 16,
        ])->assertStatus(422)->assertJsonValidationErrors(['company_id']);

        $status = 'active';

        $restored = $this->postJson('/api/v1/auth/companies', [
            'username' => '13800138116',
            'password' => 'secret123',
        ]);
        $restored->assertOk();
        $this->assertSame('Cancelled Co', $restored->json('companies.0.company_name'));

        $this->postJson('/api/v1/auth/login', [
            'username' => '13800138116',
            'password' => 'secret123',
            'company_id' => 16,
        ])->assertOk()->assertJsonPath('company_id', 16);
    }

    private function member(string $mobile): User
    {
        return User::factory()->create([
            'username' => $mobile,
            'mobile' => $mobile,
            'password' => 'secret123',
        ]);
    }
}
