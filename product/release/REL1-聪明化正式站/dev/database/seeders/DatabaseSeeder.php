<?php

namespace Database\Seeders;

use App\Models\User;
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

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        // 生成器的两份基础数据：产物骨架库与内置领域专家。
        // 两个 seeder 都是幂等的，可以跟着每次部署跑。
        $this->call([
            AiPatternSeeder::class,
            AiExpertSeeder::class,
        ]);
    }
}
