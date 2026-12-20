<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthRegisterTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_creates_user_with_username_mobile_password(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'username' => 'newuser01',
            'mobile' => '13800138000',
            'password' => 'test123456',
        ]);

        $response->assertCreated()
            ->assertJsonPath('username', 'newuser01')
            ->assertJsonPath('mobile', '13800138000')
            ->assertJsonStructure(['user_id']);

        $this->assertDatabaseHas('users', [
            'username' => 'newuser01',
            'mobile' => '13800138000',
            'email' => '13800138000@register.newcube.local',
        ]);
    }

    public function test_register_rejects_duplicate_username(): void
    {
        User::factory()->create([
            'username' => 'dupuser',
            'mobile' => '13900139000',
        ]);

        $response = $this->postJson('/api/v1/auth/register', [
            'username' => 'dupuser',
            'mobile' => '13800138001',
            'password' => 'test123456',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['username']);
    }

    public function test_register_rejects_duplicate_mobile(): void
    {
        User::factory()->create([
            'username' => 'usera',
            'mobile' => '13800138002',
        ]);

        $response = $this->postJson('/api/v1/auth/register', [
            'username' => 'userb',
            'mobile' => '13800138002',
            'password' => 'test123456',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['mobile']);
    }
}
