<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthMembershipsTest extends TestCase
{
    use RefreshDatabase;

    public function test_memberships_without_token_returns_401(): void
    {
        $this->getJson('/api/v1/auth/memberships')->assertUnauthorized();
    }

    public function test_memberships_returns_only_the_token_user(): void
    {
        $owner = $this->member('13800139001', 11, AuthConstants::MEMBERSHIP_ACTIVE, AuthConstants::PERMISSION_EMPLOYEE);
        $other = $this->member('13800139002', 99, AuthConstants::MEMBERSHIP_ACTIVE, AuthConstants::PERMISSION_SUPER_ADMIN);
        $token = $owner->createToken('test')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/v1/auth/memberships?user_id='.$other->id);

        $response->assertOk();
        $this->assertSame([11], collect($response->json('memberships'))->pluck('company_id')->all());
        $this->assertStringNotContainsString('99', $response->getContent());
    }

    public function test_memberships_fields_are_minimal_and_keep_frozen_status(): void
    {
        $user = User::factory()->create([
            'mobile' => '13800139003',
            'password' => 'secret123',
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 21,
            'member_status' => AuthConstants::MEMBERSHIP_FROZEN,
            'is_owner' => false,
            'permission_level' => AuthConstants::PERMISSION_ADMIN,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 22,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => true,
            'permission_level' => AuthConstants::PERMISSION_SUPER_ADMIN,
        ]);
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/v1/auth/memberships');

        $response->assertOk();
        $rows = $response->json('memberships');
        $this->assertCount(2, $rows);
        $this->assertSame(['company_id', 'member_status', 'permission_level'], array_keys($rows[0]));
        $this->assertSame(21, $rows[0]['company_id']);
        $this->assertSame(AuthConstants::MEMBERSHIP_FROZEN, $rows[0]['member_status']);
        $this->assertSame(AuthConstants::PERMISSION_ADMIN, $rows[0]['permission_level']);
        $this->assertSame(AuthConstants::MEMBERSHIP_ACTIVE, $rows[1]['member_status']);
        $this->assertStringNotContainsString($user->mobile, $response->getContent());
    }

    public function test_me_contract_is_unchanged(): void
    {
        $user = $this->member('13800139004', 31, AuthConstants::MEMBERSHIP_ACTIVE, AuthConstants::PERMISSION_EMPLOYEE);
        Http::fake([
            'http://company.test/api/v1/internal/companies/31/summary' => Http::response([
                'id' => 31,
                'name' => 'Me Co',
                'status' => 'active',
            ]),
            'http://company.test/api/v1/org/*' => Http::response(['message' => 'missing'], 404),
        ]);
        $issued = $user->createToken('test');
        $issued->accessToken->company_id = 31;
        $issued->accessToken->save();

        $this->withToken($issued->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('company_id', 31)
            ->assertJsonPath('company_name', 'Me Co')
            ->assertJsonPath('mobile', '13800139004');
    }

    public function test_company_picker_and_switch_still_use_name_and_status(): void
    {
        $user = User::factory()->create([
            'mobile' => '13800139005',
            'password' => 'secret123',
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 41,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'permission_level' => AuthConstants::PERMISSION_EMPLOYEE,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 42,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'permission_level' => AuthConstants::PERMISSION_ADMIN,
        ]);
        Http::fake([
            'http://company.test/api/v1/internal/companies/41/summary' => Http::response([
                'id' => 41,
                'name' => 'Open Co',
                'status' => 'active',
            ]),
            'http://company.test/api/v1/internal/companies/42/summary' => Http::response([
                'id' => 42,
                'name' => 'Paused Co',
                'status' => 'suspended',
            ]),
        ]);

        $picker = $this->postJson('/api/v1/auth/companies', [
            'username' => '13800139005',
            'password' => 'secret123',
        ]);
        $picker->assertOk();
        $this->assertSame('Open Co', $picker->json('companies.0.company_name'));
        $this->assertSame('Paused Co', $picker->json('suspended_companies.0.company_name'));

        $this->postJson('/api/v1/auth/login', [
            'username' => '13800139005',
            'password' => 'secret123',
            'company_id' => 41,
        ])->assertOk()->assertJsonPath('company_id', 41);

        $this->postJson('/api/v1/auth/login', [
            'username' => '13800139005',
            'password' => 'secret123',
            'company_id' => 42,
        ])->assertStatus(422);
    }

    private function member(string $mobile, int $companyId, string $status, string $level): User
    {
        $user = User::factory()->create([
            'mobile' => $mobile,
            'password' => 'secret123',
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => $companyId,
            'member_status' => $status,
            'is_owner' => false,
            'permission_level' => $level,
        ]);

        return $user;
    }
}
