<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TestUser5Seeder extends Seeder
{
    public function run(): void
    {
        Company::query()->updateOrCreate(
            ['id' => 1],
            ['name' => '测试公司（user5 所属）']
        );

        // 确保 id=5 的用户存在，不存在时使用原始 INSERT 指定主键
        if (User::find(5) === null) {
            // 中间 id(2~4) 若不存在则先补占位，保证自增不冲突
            foreach ([2, 3, 4] as $pid) {
                if (User::find($pid) === null) {
                    DB::table('users')->insert([
                        'id' => $pid,
                        'username' => 'placeholder_' . $pid,
                        'name' => 'Placeholder ' . $pid,
                        'email' => 'placeholder' . $pid . '@example.com',
                        'password' => bcrypt('placeholder'),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            DB::table('users')->insert([
                'id' => 5,
                'username' => 'user5',
                'name' => 'User Five',
                'email' => 'user5@example.com',
                'password' => bcrypt('test123456'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            // 已存在则只更新密码与 username（保留其它字段）
            User::where('id', 5)->update([
                'username' => 'user5',
                'password' => bcrypt('test123456'),
                'updated_at' => now(),
            ]);
        }

        // 绑定 company_id=1（幂等）
        UserCompany::firstOrCreate(
            ['user_id' => 5, 'company_id' => 1],
        );

        $this->command->info('TestUser5: id=5, username=user5, company_id=1, password=test123456 ready.');
    }
}
