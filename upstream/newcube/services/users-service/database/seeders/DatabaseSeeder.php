<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompany;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        Company::query()->updateOrCreate(
            ['id' => 1],
            ['name' => '示例公司甲']
        );
        Company::query()->updateOrCreate(
            ['id' => 2],
            ['name' => '示例公司乙']
        );

        // 不使用 Factory（线上 composer --no-dev 无 Faker），直接创建
        $user = User::query()->updateOrCreate(
            ['email' => 'test@example.com'],
            [
                'username' => 'testuser',
                'name' => 'Test User',
                'password' => 'test123456',
            ]
        );

        UserCompany::query()->firstOrCreate(
            ['user_id' => $user->id, 'company_id' => 1],
        );

        UserCompany::query()->firstOrCreate(
            ['user_id' => $user->id, 'company_id' => 2],
        );
    }
}
