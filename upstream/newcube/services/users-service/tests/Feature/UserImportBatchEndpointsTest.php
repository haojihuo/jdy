<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserImportBatchEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_lookup_by_mobiles_returns_only_existing_numbers(): void
    {
        $user = User::factory()->create([
            'mobile' => '13800138001',
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 8,
            'member_status' => 'active',
            'is_owner' => false,
            'permission_level' => 'employee',
            'joined_at' => now(),
        ]);

        $response = $this->postJson('/api/v1/users/lookup-by-mobiles', [
            'company_id' => 8,
            'mobiles' => ['13800138001', '13800138001', '13800138009'],
        ]);

        $response->assertOk();
        $items = $response->json('items');
        $this->assertIsArray($items);
        $this->assertArrayHasKey('13800138001', $items);
        $this->assertArrayNotHasKey('13800138009', $items);
        $this->assertSame($user->id, $items['13800138001']['id']);
        $this->assertSame('active', $items['13800138001']['member_status']);
    }

    public function test_provision_batch_creates_missing_and_reuses_existing_without_duplicate(): void
    {
        $existing = User::factory()->create([
            'mobile' => '13800138002',
            'must_change_password' => false,
        ]);

        $response = $this->postJson('/api/v1/users/provision-by-mobiles', [
            'company_id' => 6,
            'operator_user_id' => 1,
            'items' => [
                ['mobile' => '13800138002', 'display_name' => 'Existing'],
                ['mobile' => '13800138003', 'display_name' => 'Created'],
                ['mobile' => '13800138003', 'display_name' => 'Created Again'],
                ['mobile' => '13800138013', 'display_name' => 'Created'],
                ['mobile' => 'not-a-mobile', 'display_name' => 'Bad'],
            ],
        ]);

        $response->assertOk();
        $items = collect($response->json('items'))->keyBy('mobile');

        $this->assertTrue($items['13800138002']['ok']);
        $this->assertFalse($items['13800138002']['profile']['created']);
        $this->assertSame($existing->id, $items['13800138002']['profile']['id']);

        $this->assertTrue($items['13800138003']['ok']);
        $this->assertTrue($items['13800138003']['profile']['created']);
        $this->assertFalse($items['not-a-mobile']['ok']);

        $this->assertSame(1, User::query()->where('mobile', '13800138002')->count());
        $this->assertSame(1, User::query()->where('mobile', '13800138003')->count());
        $this->assertDatabaseHas('user_companies', [
            'user_id' => $existing->id,
            'company_id' => 6,
            'member_status' => 'active',
        ]);
        $created = User::query()->where('mobile', '13800138003')->first();
        $this->assertNotNull($created);
        $this->assertTrue((bool) $created->must_change_password);
        $this->assertTrue(Hash::check('123456', (string) $created->password));
        $sameName = User::query()->where('mobile', '13800138013')->first();
        $this->assertNotNull($sameName);
        $this->assertSame((string) $created->password, (string) $sameName->password);
        $this->assertNotSame((string) $created->username, (string) $sameName->username);
        $existing->refresh();
        $this->assertFalse((bool) $existing->must_change_password);
        $this->assertDatabaseHas('user_companies', [
            'user_id' => $created->id,
            'company_id' => 6,
        ]);
    }

    public function test_ensure_batch_is_idempotent_per_user_and_company(): void
    {
        $first = User::factory()->create(['mobile' => '13800138004']);
        $second = User::factory()->create(['mobile' => '13800138005']);

        $payload = [
            'company_id' => 11,
            'items' => [
                ['user_id' => $first->id, 'permission_level' => 'employee'],
                ['user_id' => $first->id, 'permission_level' => 'employee'],
                ['user_id' => $second->id, 'permission_level' => 'admin'],
            ],
        ];

        $this->postJson('/api/v1/user-companies/ensure-batch', $payload)->assertOk();
        $this->postJson('/api/v1/user-companies/ensure-batch', $payload)->assertOk();

        $this->assertSame(1, UserCompany::query()->where('user_id', $first->id)->where('company_id', 11)->count());
        $this->assertSame(1, UserCompany::query()->where('user_id', $second->id)->where('company_id', 11)->count());
        $this->assertDatabaseHas('user_companies', [
            'user_id' => $second->id,
            'company_id' => 11,
            'permission_level' => 'admin',
        ]);
    }
}
