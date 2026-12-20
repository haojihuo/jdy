<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * B 包门槛种子。
 * 服务商体系 V2（product/20 §1.2、N1）：合作伙伴免费申请，基础档门槛 =「申请通过」（平台审核），不挂门槛组；
 * 成长 / 核心 / 战略按有效推广组织数由等级引擎（Core TierEngine，pt_tiers.min_effective_clients）自动判定，也不走门槛组。
 * 所以这里不再种任何门槛组；旧体系的 TH_SW_STD / TH_SW_CERT / TH_SW_GOLD / TH_CHANNEL 及其挂载：挂载解除（停用），门槛组本身留给
 * partner:reset-demo 清掉（平台若想给合作伙伴加申请条件，可在「伙伴门槛条件」页新建并挂到 PARTNER）。可重复执行。
 */
class EligibilitySeeder extends Seeder
{
    public const LEGACY_ROLES = ['SW_SP', 'CHANNEL', 'HW_SP'];

    public function run(): void
    {
        DB::table('pe_threshold_bindings')->whereIn('role_type_code', self::LEGACY_ROLES)->delete();
    }
}
