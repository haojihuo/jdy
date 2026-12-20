<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthAccountLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_companies_login_with_mobile(): void
    {
        $this->fakeCompanyDirectory([5 => 'Mobile Co']);

        $user = User::factory()->create([
            'username' => 'display_name',
            'mobile' => '13800138888',
            'password' => 'secret123',
        ]);
        UserCompany::query()->create(['user_id' => $user->id, 'company_id' => 5]);

        $companies = $this->postJson('/api/v1/auth/companies', [
            'username' => '13800138888',
            'password' => 'secret123',
        ]);
        $companies->assertOk()->assertJsonPath('user_id', $user->id);

        $login = $this->postJson('/api/v1/auth/login', [
            'username' => '13800138888',
            'password' => 'secret123',
            'company_id' => 5,
        ]);
        $login->assertOk()->assertJsonPath('company_id', 5);
    }

    public function test_companies_rejects_non_mobile_account(): void
    {
        User::factory()->create([
            'username' => 'same_name',
            'mobile' => '13800138001',
            'password' => 'secret123',
        ]);

        $response = $this->postJson('/api/v1/auth/companies', [
            'username' => 'same_name',
            'password' => 'secret123',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['username']);
    }

    public function test_register_allows_duplicate_username(): void
    {
        User::factory()->create([
            'username' => 'dupuser',
            'mobile' => '13900139000',
        ]);

        $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138000',
            'scene' => 'register',
        ])->assertOk();

        $response = $this->postJson('/api/v1/auth/register', [
            'username' => 'dupuser',
            'mobile' => '13800138000',
            'code' => '123456',
            'password' => 'test123456',
        ]);

        $response->assertCreated()
            ->assertJsonPath('username', 'dupuser')
            ->assertJsonPath('mobile', '13800138000');
    }

    public function test_prelogin_session_issues_token_for_user_without_companies(): void
    {
        $user = User::factory()->create([
            'username' => 'newbie',
            'mobile' => '13800138777',
            'password' => 'secret123',
        ]);

        $response = $this->postJson('/api/v1/auth/prelogin-session', [
            'username' => '13800138777',
            'password' => 'secret123',
        ]);

        $response->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonStructure(['token', 'token_type']);

        $me = $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$response->json('token'),
        ]);
        $me->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('company_id', null);
    }

    public function test_prelogin_session_issues_token_for_user_with_companies(): void
    {
        $user = User::factory()->create([
            'username' => 'hasco',
            'mobile' => '13800138666',
            'password' => 'secret123',
        ]);
        UserCompany::query()->create(['user_id' => $user->id, 'company_id' => 1]);

        $response = $this->postJson('/api/v1/auth/prelogin-session', [
            'username' => '13800138666',
            'password' => 'secret123',
        ]);

        $response->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonStructure(['token', 'token_type']);

        $me = $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$response->json('token'),
        ]);
        $me->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('company_id', null);
    }

    /**
     * @param  array<int, string|null>  $companies
     */
    private function fakeCompanyDirectory(array $companies): void
    {
        $fakes = [];
        foreach ($companies as $id => $name) {
            $url = 'http://company.test/api/v1/internal/companies/'.$id.'/summary';
            if ($name === null) {
                $fakes[$url] = Http::response(['message' => 'Company not found'], 404);
            } else {
                $fakes[$url] = Http::response([
                    'id' => $id,
                    'name' => $name,
                ]);
            }
        }

        Http::fake($fakes);
    }
}
