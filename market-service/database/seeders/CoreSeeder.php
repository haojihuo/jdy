<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** MA · Core 种子：mkt_settings 默认值（幂等） */
class CoreSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'aftersale_policy_version' => '2026-12',
            'checkout_notice_copy_no_refund' => '副本模式商品安装后无质量问题不支持退款（K4）',
        ] as $k => $v) {
            DB::table('mkt_settings')->updateOrInsert(['key' => $k], ['value' => $v, 'updated_at' => now()]);
        }
    }
}
