<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserSearchMobileTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_mobile_returns_user_ids_for_company_members(): void
    {
        $user = User::factory()->create([
            'mobile' => '15022785343',
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 5,
            'member_status' => 'active',
            'is_owner' => false,
            'joined_at' => now(),
        ]);

        $otherCompanyUser = User::factory()->create([
            'mobile' => '15022785344',
        ]);
        UserCompany::query()->create([
            'user_id' => $otherCompanyUser->id,
            'company_id' => 6,
            'member_status' => 'active',
            'is_owner' => false,
            'joined_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/users/search-mobile?company_id=5&q=15022785343');

        $response->assertOk()
            ->assertJsonPath('user_ids', [$user->id]);
    }

    public function test_search_mobile_supports_partial_digits(): void
    {
        $user = User::factory()->create([
            'mobile' => '15022785343',
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 5,
            'member_status' => 'active',
            'is_owner' => false,
            'joined_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/users/search-mobile?company_id=5&q=227853');

        $response->assertOk()
            ->assertJsonPath('user_ids', [$user->id]);
    }

    public function test_search_mobile_rejects_too_short_query(): void
    {
        $response = $this->getJson('/api/v1/users/search-mobile?company_id=5&q=15');

        $response->assertOk()
            ->assertJsonPath('user_ids', []);
    }
}
