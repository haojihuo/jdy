<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserUpdateMemberStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_freeze_member_status_persists(): void
    {
        $user = User::factory()->create();
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 4,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => false,
            'joined_at' => now(),
        ]);

        $response = $this->patchJson('/api/v1/user-companies/member-status', [
            'user_id' => $user->id,
            'company_id' => 4,
            'member_status' => AuthConstants::MEMBERSHIP_FROZEN,
            'operator_user_id' => 1,
        ]);

        $response->assertOk()
            ->assertJsonPath('member_status', AuthConstants::MEMBERSHIP_FROZEN);

        $membership = UserCompany::query()
            ->where('user_id', $user->id)
            ->where('company_id', 4)
            ->first();

        $this->assertNotNull($membership);
        $this->assertSame(AuthConstants::MEMBERSHIP_FROZEN, $membership->member_status);
        $this->assertNotNull($membership->frozen_at);
    }

    public function test_unfreeze_member_status_clears_frozen_fields(): void
    {
        $user = User::factory()->create();
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 4,
            'member_status' => AuthConstants::MEMBERSHIP_FROZEN,
            'is_owner' => false,
            'joined_at' => now(),
            'frozen_at' => now(),
            'frozen_by_user_id' => 1,
        ]);

        $response = $this->patchJson('/api/v1/user-companies/member-status', [
            'user_id' => $user->id,
            'company_id' => 4,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
        ]);

        $response->assertOk()
            ->assertJsonPath('member_status', AuthConstants::MEMBERSHIP_ACTIVE);

        $membership = UserCompany::query()
            ->where('user_id', $user->id)
            ->where('company_id', 4)
            ->first();

        $this->assertNotNull($membership);
        $this->assertSame(AuthConstants::MEMBERSHIP_ACTIVE, $membership->member_status);
        $this->assertNull($membership->frozen_at);
        $this->assertNull($membership->frozen_by_user_id);
    }

    public function test_cannot_freeze_company_owner(): void
    {
        $user = User::factory()->create();
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 4,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => true,
            'joined_at' => now(),
        ]);

        $response = $this->patchJson('/api/v1/user-companies/member-status', [
            'user_id' => $user->id,
            'company_id' => 4,
            'member_status' => AuthConstants::MEMBERSHIP_FROZEN,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['member_status']);
    }
}
