<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** MS2 · 推广位预置（价格可在平台端改；加权不超过 15%） */
class PromotionSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['code' => 'search_top', 'name' => '搜索结果推广', 'placement' => 'search', 'price_per_day_cents' => 5000, 'boost_bp' => 1500, 'capacity' => 3],
            ['code' => 'category_top', 'name' => '分类列表推广', 'placement' => 'category', 'price_per_day_cents' => 3000, 'boost_bp' => 1200, 'capacity' => 3],
            ['code' => 'home_recommend', 'name' => '首页推荐推广', 'placement' => 'home', 'price_per_day_cents' => 8000, 'boost_bp' => 1500, 'capacity' => 3],
            ['code' => 'detail_related', 'name' => '详情页相关推荐推广', 'placement' => 'detail_related', 'price_per_day_cents' => 2000, 'boost_bp' => 1000, 'capacity' => 3],
        ] as $s) {
            DB::table('mkm_slots')->updateOrInsert(['code' => $s['code']], $s + ['status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
