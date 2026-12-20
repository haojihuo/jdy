<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * MB · MarketListing 种子：补应用市场上架用到的两个权益键（Core 只种了 p_market_listings / p_commission_tier / p_settlement_cycle）。
 *   p_market_bundles        可建的自有组合（SAME_OWNER / ADD_ON）数
 *   p_market_joint_bundles  可参与的联营组合数（M2 §4.2 组合规则；本轮联营只开放给金牌）
 * 只 insertOrIgnore：平台在后台改过的值不覆盖；重复跑安全。
 */
class MarketListingSeeder extends Seeder
{
    /**
     * 每档套餐的初始值。V2（product/20 V4）：按合作等级给（PT_*，基础档也能建 1 个组合）；
     * SW_CERT / SW_GOLD 是旧体系档位，生产库里已下线（只有测试夹具里还会出现），保留只为不改老用例。
     */
    public const PLAN_VALUES = [
        'PT_BASIC' => ['p_market_bundles' => 1, 'p_market_joint_bundles' => 0],
        'PT_GROWTH' => ['p_market_bundles' => 5, 'p_market_joint_bundles' => 0],
        'PT_CORE' => ['p_market_bundles' => 10, 'p_market_joint_bundles' => 2],
        'PT_STRATEGIC' => ['p_market_bundles' => 20, 'p_market_joint_bundles' => 5],
        'SW_CERT' => ['p_market_bundles' => 5, 'p_market_joint_bundles' => 0],
        'SW_GOLD' => ['p_market_bundles' => 20, 'p_market_joint_bundles' => 5],
    ];

    public function run(): void
    {
        $caps = json_encode(['CAP_LIST_SOFTWARE', 'CAP_LIST_SERVICE']);
        $sort = (int) DB::table('pt_entitlement_keys')->max('sort');
        foreach ([['p_market_bundles', '可建商品组合数'], ['p_market_joint_bundles', '可参与联营组合数']] as $i => [$key, $name]) {
            DB::table('pt_entitlement_keys')->insertOrIgnore([
                'key' => $key, 'name' => $name, 'type' => 'STOCK', 'unit' => '个', 'required_caps' => $caps, 'executor' => 'P6',
                'enum_options' => null, 'default_value' => '0', 'sort' => $sort + $i + 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (self::PLAN_VALUES as $code => $values) {
            foreach (DB::table('pt_plans')->where('code', $code)->pluck('id') as $planId) {
                foreach ($values as $key => $v) {
                    DB::table('pt_plan_entitlements')->insertOrIgnore(['plan_id' => $planId, 'key' => $key, 'source' => 'PARTNER', 'value' => $v, 'value_str' => null, 'combine_mode' => null]);
                }
            }
        }
    }
}
