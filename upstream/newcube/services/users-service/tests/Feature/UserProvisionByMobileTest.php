<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserProvisionByMobileTest extends TestCase
{
    use RefreshDatabase;

    public function test_provision_creates_user_with_default_password_flag_and_membership(): void
    {
        $mobile = '18222592331';

        $response = $this->postJson('/api/v1/users/provision-by-mobile', [
            'mobile' => $mobile,
            'company_id' => 5,
            'display_name' => '李文广',
            'operator_user_id' => 1,
        ]);

        $response->assertCreated()
            ->assertJsonPath('id', fn ($id) => $id > 0)
            ->assertJsonPath('mobile', $mobile)
            ->assertJsonPath('created', true);

        $user = User::query()->where('mobile', $mobile)->first();
        $this->assertNotNull($user);
        $this->assertTrue((bool) $user->must_change_password);

        $this->assertDatabaseHas('user_companies', [
            'user_id' => $user->id,
            'company_id' => 5,
            'member_status' => 'active',
        ]);
    }

    public function test_provision_existing_mobile_only_ensures_membership(): void
    {
        $user = User::factory()->create([
            'mobile' => '18222592332',
            'must_change_password' => false,
        ]);

        $response = $this->postJson('/api/v1/users/provision-by-mobile', [
            'mobile' => '18222592332',
            'company_id' => 6,
            'display_name' => '已存在用户',
        ]);

        $response->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('created', false);

        $this->assertDatabaseHas('user_companies', [
            'user_id' => $user->id,
            'company_id' => 6,
            'member_status' => 'active',
        ]);
    }
}
