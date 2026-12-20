<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserUpdateMobileTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_mobile_persists_for_company_member(): void
    {
        $user = User::factory()->create([
            'mobile' => null,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 4,
            'member_status' => 'active',
            'is_owner' => true,
            'joined_at' => now(),
        ]);

        $mobile = '13816292549';

        $response = $this->patchJson('/api/v1/users/'.$user->id.'/mobile', [
            'mobile' => $mobile,
            'company_id' => 4,
            'operator_user_id' => 1,
        ]);

        $response->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('mobile', $mobile);

        $this->assertSame($mobile, User::query()->find($user->id)?->mobile);
    }

    public function test_update_mobile_rejects_duplicate(): void
    {
        User::factory()->create([
            'mobile' => '13816292548',
        ]);
        $user = User::factory()->create([
            'mobile' => null,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 4,
            'member_status' => 'active',
            'is_owner' => false,
            'joined_at' => now(),
        ]);

        $response = $this->patchJson('/api/v1/users/'.$user->id.'/mobile', [
            'mobile' => '13816292548',
            'company_id' => 4,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['mobile']);
    }
}
