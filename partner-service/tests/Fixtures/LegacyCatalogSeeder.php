<?php

namespace Tests\Fixtures;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 测试夹具（服务商体系 V2 · N1）：旧体系的角色类型 / 套餐 / 礼包（SW_SP·SW_STD/CERT/GOLD、CHANNEL·CHANNEL_STD、HW_SP·HW_STD）。
 *
 * 生产种子 CoreSeeder 已换成 V2 的「合作伙伴 PARTNER + 四个等级」，旧档位、年费、保证金不再出现在任何部署里（product/20 V5）。
 * 但 Core 的身份引擎（缴费、保证金、预存款、升级补差、退出资金结算）仍是通用能力，平台理论上可以在后台再配收费档；
 * 这些引擎的老用例（X1 资金修复、退出结算、流程缴费节点等）照旧用这批数据当「一个配了收费档的平台」来测。
 * 内容与 2026-12-07 线上的 CoreSeeder 一致，只搬了位置，不进 DatabaseSeeder。
 */
class LegacyCatalogSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $bundles = $this->giftBundles();
            $rt = $this->roleTypes();
            $this->plans($rt, $bundles);
        });
    }

    /** @return array<string, int> code => id */
    private function giftBundles(): array
    {
        // 12 §8.3；高价值项分两段发（P1 §3.5 建议），防止拿完礼包就退出
        $bundles = [
            'GB_SW_CERT' => ['认证服务商入驻礼包', [
                ['AI_A', 'METER_PACK', 'ai_points', null, null, 10000, 365, 'ON_ACTIVATE', null],
                ['AI_B', 'METER_PACK', 'ai_points', null, null, 10000, 365, 'AFTER_DAYS', 90],
                ['EDITION', 'EDITION_MONTHS', null, 'PRO', null, 3, 365, 'ON_ACTIVATE', null],
            ]],
            'GB_SW_GOLD' => ['金牌服务商入驻礼包', [
                ['AI_A', 'METER_PACK', 'ai_points', null, null, 50000, 365, 'ON_ACTIVATE', null],
                ['AI_B', 'METER_PACK', 'ai_points', null, null, 50000, 365, 'AFTER_DAYS', 90],
                ['EDITION', 'EDITION_MONTHS', null, 'FLAGSHIP', null, 3, 365, 'ON_ACTIVATE', null],
                ['CASH', 'GIFT_CASH', null, null, null, 100000, 365, 'AFTER_DAYS', 90],
            ]],
        ];
        $ids = [];
        foreach ($bundles as $code => [$name, $items]) {
            $id = DB::table('pt_gift_bundles')->where('code', $code)->value('id');
            if ($id === null) {
                $id = DB::table('pt_gift_bundles')->insertGetId(['code' => $code, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($items as [$ic, $type, $meter, $edition, $wallet, $amount, $validity, $timing, $after]) {
                    DB::table('pt_gift_bundle_items')->insert([
                        'bundle_id' => $id, 'item_code' => $ic, 'item_type' => $type, 'meter_key' => $meter, 'edition_code' => $edition, 'wallet_code' => $wallet,
                        'amount' => $amount, 'validity_days' => $validity, 'release_timing' => $timing, 'release_after_days' => $after,
                        'clawback' => $type === 'EDITION_MONTHS' ? 'NONE' : 'UNUSED',
                    ]);
                }
            }
            $ids[$code] = (int) $id;
        }

        return $ids;
    }

    /** @return array<string, int> code => id */
    private function roleTypes(): array
    {
        $sw = ['CAP_CONSOLE', 'CAP_HOMEPAGE', 'CAP_DIRECTORY', 'CAP_RECEIVE_COLLAB', 'CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH', 'CAP_TEMP_CHAT', 'CAP_COLLAB_MAIL',
            'CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA', 'CAP_DEMO_TENANT', 'CAP_LIST_SOFTWARE'];
        // 渠道：自然人主体运行时只保留 CAP_CONSOLE / CAP_REFERRAL（Z3，Rules::NATURAL_PERSON_CAPS）
        $ch = ['CAP_CONSOLE', 'CAP_REFERRAL', 'CAP_OUTREACH_POOL', 'CAP_HOMEPAGE'];
        $hw = ['CAP_CONSOLE', 'CAP_HOMEPAGE', 'CAP_DIRECTORY', 'CAP_RECEIVE_COLLAB', 'CAP_TEMP_CHAT', 'CAP_LIST_HARDWARE', 'CAP_LIST_HW_MODULE', 'CAP_HW_MODEL_LIB', 'CAP_AFTER_SALES'];
        $defs = [
            'SW_SP' => ['软件服务商', 'code', '帮企业搭建、维护系统的服务商', ['ENTERPRISE', 'INDIVIDUAL_BUSINESS'], ['ENTERPRISE' => ['BUSINESS_LICENSE'], 'INDIVIDUAL_BUSINESS' => ['BUSINESS_LICENSE']], true, $sw, 1],
            'CHANNEL' => ['推广渠道', 'share', '推广平台、报备客户的渠道伙伴', ['ENTERPRISE', 'INDIVIDUAL_BUSINESS', 'NATURAL_PERSON'], ['ENTERPRISE' => ['BUSINESS_LICENSE'], 'INDIVIDUAL_BUSINESS' => ['BUSINESS_LICENSE'], 'NATURAL_PERSON' => ['REAL_NAME']], true, $ch, 2],
            // 12 §8.2：建好配置，暂不开放申请（self_apply=false，只能平台指派）
            'HW_SP' => ['硬件服务商', 'cpu', '提供硬件销售与接入的服务商（暂不开放申请）', ['ENTERPRISE'], ['ENTERPRISE' => ['BUSINESS_LICENSE']], false, $hw, 3],
        ];
        $ids = [];
        foreach ($defs as $code => [$name, $icon, $desc, $subjects, $quals, $self, $caps, $sort]) {
            $id = DB::table('pt_role_types')->where('code', $code)->value('id');
            if ($id === null) {
                $id = DB::table('pt_role_types')->insertGetId([
                    'code' => $code, 'name' => $name, 'icon' => $icon, 'description' => $desc, 'subject_types' => json_encode($subjects), 'qualifications' => json_encode($quals),
                    'self_apply' => $self, 'status' => 'PUBLISHED', 'version' => 1, 'published_version' => 1,
                    'default_threshold_code' => null, 'default_onboarding_flow_code' => null,
                    'default_renew_flow_code' => 'RENEW_DEFAULT', 'default_upgrade_flow_code' => 'UPGRADE_DEFAULT', 'default_exit_flow_code' => 'EXIT_DEFAULT',
                    'sort' => $sort, 'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($caps as $c) {
                    DB::table('pt_role_type_capabilities')->insert(['role_type_id' => $id, 'version' => 1, 'capability_code' => $c]);
                }
            }
            $ids[$code] = (int) $id;
        }

        return $ids;
    }

    private function plans(array $rt, array $bundles): void
    {
        // [角色, code, 名称, 档位, 年费(分), 保证金(分), 门槛, 入驻流程, 礼包, 退费, B 类权益, A 类权益(key => [值, 合并])]
        $plans = [
            ['SW_SP', 'SW_STD', '标准服务商', 1, 0, 0, 'TH_SW_STD', 'SW_STD_JOIN', null, [
                'p_directory_listed' => 0, 'p_directory_pin_weight' => 0, 'p_homepage_cases' => 3, 'p_concurrent_delegations' => 1, 'p_delegation_staff' => 2,
                'p_delegation_max_days' => 30, 'p_sandbox_systems' => 1, 'p_pool_monthly_claims' => 0, 'p_search_daily' => 0, 'p_outreach_daily' => 0,
                'p_temp_chats' => 5, 'p_collab_mails_monthly' => 0, 'p_demo_tenants' => 1, 'p_market_listings' => 0,
            ], ['max_cube_systems' => [2, 'ADD'], 'ai_points' => [1000, 'ADD']]],
            ['SW_SP', 'SW_CERT', '认证服务商', 2, 980000, 500000, 'TH_SW_CERT', 'SW_CERT_JOIN', 'GB_SW_CERT', [
                'p_directory_listed' => 1, 'p_directory_pin_weight' => 5, 'p_directory_badge' => 'CERT', 'p_homepage_cases' => 20, 'p_concurrent_delegations' => 10,
                'p_delegation_staff' => 10, 'p_delegation_max_days' => 90, 'p_sandbox_systems' => 3, 'p_pool_monthly_claims' => 20, 'p_search_daily' => 50,
                'p_outreach_daily' => 10, 'p_temp_chats' => 30, 'p_collab_mails_monthly' => 100, 'p_demo_tenants' => 3, 'p_market_listings' => 20,
            ], ['max_cube_systems' => [20, 'ADD'], 'ai_points' => [10000, 'ADD']]],
            ['SW_SP', 'SW_GOLD', '金牌服务商', 3, 2980000, 2000000, 'TH_SW_GOLD', 'SW_GOLD_JOIN', 'GB_SW_GOLD', [
                'p_directory_listed' => 1, 'p_directory_pin_weight' => 15, 'p_directory_badge' => 'GOLD', 'p_homepage_cases' => 100, 'p_concurrent_delegations' => 50,
                'p_delegation_staff' => 50, 'p_delegation_max_days' => 180, 'p_sandbox_systems' => 10, 'p_pool_monthly_claims' => 80, 'p_search_daily' => 200,
                'p_outreach_daily' => 30, 'p_temp_chats' => 100, 'p_collab_mails_monthly' => 500, 'p_demo_tenants' => 10, 'p_market_listings' => 100, 'p_support_level' => 'DEDICATED',
            ], ['max_cube_systems' => [-1, 'OVERRIDE'], 'ai_points' => [50000, 'ADD']]],
            // 推广渠道：一档，年费 0；门槛按主体类型分开（见下方 $thBySubject）；推广链接 + 每月 10 条新客线索（Z12 共用 p_pool_monthly_claims）
            ['CHANNEL', 'CHANNEL_STD', '标准推广渠道', 1, 0, 0, 'TH_CHANNEL', null, null, [
                'p_pool_monthly_claims' => 10, 'p_homepage_cases' => 3, 'p_commission_tier' => 'T1',
            ], []],
            ['HW_SP', 'HW_STD', '标准硬件服务商', 1, 0, 0, null, null, null, [
                'p_directory_listed' => 1, 'p_homepage_cases' => 10, 'p_temp_chats' => 10, 'p_market_hw_listings' => 20,
            ], []],
        ];
        $keyTypes = DB::table('pt_entitlement_keys')->pluck('type', 'key')->all();
        // 门槛按主体类型：TH_CHANNEL 用的是企业指标（admin_realname 等），对自然人不成立；
        // 自然人只要求实名认证——实名已是主体资格前置（qualifications NATURAL_PERSON=>REAL_NAME），B 目前也没有「个人实名」指标，所以自然人不挂门槛
        $thBySubject = ['CHANNEL_STD' => ['ENTERPRISE' => 'TH_CHANNEL', 'INDIVIDUAL_BUSINESS' => 'TH_CHANNEL', 'NATURAL_PERSON' => null]];
        foreach ($plans as [$role, $code, $name, $rank, $fee, $deposit, $th, $flow, $bundle, $partner, $billing]) {
            $roleId = $rt[$role];
            if (DB::table('pt_plans')->where('role_type_id', $roleId)->where('code', $code)->exists()) {
                continue;
            }
            $id = DB::table('pt_plans')->insertGetId([
                'role_type_id' => $roleId, 'code' => $code, 'name' => $name, 'tier_rank' => $rank, 'version' => 1, 'is_latest' => true, 'visible' => true,
                'applicable' => $role !== 'HW_SP', 'period_months' => 12, 'grace_days' => 15, 'suspend_days' => 90, 'deactivated_hold_days' => 30,
                'deposit_wallet_code' => 'DEPOSIT', 'deposit_required_cents' => $deposit, 'prepay_required_cents' => 0,
                'threshold_code' => $th, 'threshold_by_subject' => isset($thBySubject[$code]) ? json_encode($thBySubject[$code]) : null, 'onboarding_flow_code' => $flow, 'renew_flow_code' => null, 'upgrade_flow_code' => null, 'exit_flow_code' => null,
                'gift_bundle_id' => $bundle !== null ? $bundles[$bundle] : null, 'exit_fee_refund' => 'NONE', 'auto_renew_default' => true,
                'status' => 'PUBLISHED', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('pt_plan_prices')->insert(['plan_id' => $id, 'months' => 12, 'price_cents' => $fee, 'first_price_cents' => null]);
            foreach ($partner as $key => $v) {
                $enum = ($keyTypes[$key] ?? null) === 'ENUM';
                DB::table('pt_plan_entitlements')->insert(['plan_id' => $id, 'key' => $key, 'source' => 'PARTNER', 'value' => $enum ? 0 : (int) $v, 'value_str' => $enum ? (string) $v : null, 'combine_mode' => null]);
            }
            foreach ($billing as $key => [$v, $mode]) {
                DB::table('pt_plan_entitlements')->insert(['plan_id' => $id, 'key' => $key, 'source' => 'BILLING', 'value' => $v, 'value_str' => null, 'combine_mode' => $mode]);
            }
        }
    }

}
