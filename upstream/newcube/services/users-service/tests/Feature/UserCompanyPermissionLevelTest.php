<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserCompanyPermissionLevelTest extends TestCase
{
    use RefreshDatabase;

    public function test_ensure_accepts_permission_level(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson('/api/v1/user-companies/ensure', [
            'user_id' => $user->id,
            'company_id' => 9,
            'permission_level' => AuthConstants::PERMISSION_ADMIN,
        ]);

        $response->assertOk()
            ->assertJsonPath('permission_level', AuthConstants::PERMISSION_ADMIN);

        $membership = UserCompany::query()
            ->where('user_id', $user->id)
            ->where('company_id', 9)
            ->first();

        $this->assertNotNull($membership);
        $this->assertSame(AuthConstants::PERMISSION_ADMIN, $membership->permission_level);
    }

    public function test_sync_permission_level_updates_snapshot(): void
    {
        $user = User::factory()->create();
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 9,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => false,
            'permission_level' => AuthConstants::PERMISSION_EMPLOYEE,
            'joined_at' => now(),
        ]);

        $response = $this->patchJson('/api/v1/user-companies/permission-level', [
            'user_id' => $user->id,
            'company_id' => 9,
            'permission_level' => AuthConstants::PERMISSION_SUPER_ADMIN,
        ]);

        $response->assertOk()
            ->assertJsonPath('permission_level', AuthConstants::PERMISSION_SUPER_ADMIN);

        $this->assertSame(
            AuthConstants::PERMISSION_SUPER_ADMIN,
            UserCompany::query()
                ->where('user_id', $user->id)
                ->where('company_id', 9)
                ->value('permission_level')
        );
    }

    public function test_sync_permission_level_rejects_unknown_membership(): void
    {
        $user = User::factory()->create();

        $response = $this->patchJson('/api/v1/user-companies/permission-level', [
            'user_id' => $user->id,
            'company_id' => 99,
            'permission_level' => AuthConstants::PERMISSION_ADMIN,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['company_id']);
    }

    public function test_sync_permission_level_rejects_invalid_enum(): void
    {
        $user = User::factory()->create();
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 9,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => false,
            'permission_level' => AuthConstants::PERMISSION_EMPLOYEE,
            'joined_at' => now(),
        ]);

        $response = $this->patchJson('/api/v1/user-companies/permission-level', [
            'user_id' => $user->id,
            'company_id' => 9,
            'permission_level' => 'boss',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['permission_level']);
    }
}
