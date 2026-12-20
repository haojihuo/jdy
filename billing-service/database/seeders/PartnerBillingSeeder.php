<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 合作伙伴体系的钱包类型种子（product/12 §8.1、P1 §4.2）：预存款 PREPAID、保证金 DEPOSIT。
 * 只补缺：平台在后台改过的属性重跑不会被冲掉。由迁移 2026_12_08_100001 调用，也可以单独跑：
 *   php artisan db:seed --class=Database\\Seeders\\PartnerBillingSeeder --force
 */
class PartnerBillingSeeder extends Seeder
{
    /** @return array<string, array{name:string, nature:string, sort:int, description:string, rules:array<string,mixed>}> */
    public static function walletTypes(): array
    {
        return [
            'PREPAID' => [
                'name' => '预存款', 'nature' => 'PREPAID', 'sort' => 10,
                'description' => '伙伴预付自己将来购买平台服务的款项（预收）。伙伴期内只存不出；退出时余额转入企业现金余额。',
                'rules' => [
                    'scope' => 'PARTNER',
                    'rechargeable' => true,
                    'recharge_channels' => ['BANK_TRANSFER', 'ADMIN_CREDIT', 'MAIN_CASH'],
                    'recharge_min_cents' => 100000,
                    'recharge_max_cents' => 0,
                    'withdraw_mode' => 'NONE',
                    'withdraw_to' => [],
                    'withdraw_fee_permille' => 0,
                    'withdraw_min_interval_days' => 0,
                    'transfer_out_to' => [],
                    'transfer_in_from' => ['MAIN_CASH'],
                    'consumable' => true,
                    'payable_order_types' => ['PARTNER_FEE', 'EDITION', 'PACK', 'MARKET'],
                    'auto_renew_source' => true,
                    'freezable' => true,
                    'penaltyable' => false,
                    'appeal_days' => 0,
                    'required_source' => 'FROM_PLANS',
                    'shortfall_action' => 'WARN',
                    'shortfall_grace_days' => 0,
                    'exit_mode' => 'TO_MAIN_CASH',
                    'exit_hold_days' => 0,
                    'allow_gift' => true,
                    'dual_review' => ['deduct'],
                    'invoice_mode' => 'ON_CONSUME',
                ],
            ],
            'DEPOSIT' => [
                'name' => '保证金', 'nature' => 'DEPOSIT', 'sort' => 20,
                'description' => '伙伴向平台交的履约担保（其他应付）。不可消费；可冻结、可扣违约账单；退出后冻结 90 天转入企业现金余额。',
                'rules' => [
                    'scope' => 'PARTNER',
                    'rechargeable' => true,
                    'recharge_channels' => ['BANK_TRANSFER', 'ADMIN_CREDIT', 'MAIN_CASH'],
                    'recharge_min_cents' => 100000,
                    'recharge_max_cents' => 0,
                    'withdraw_mode' => 'EXCESS_ONLY',
                    'withdraw_to' => ['MAIN_CASH'],
                    'withdraw_fee_permille' => 0,
                    'withdraw_min_interval_days' => 30,
                    'transfer_out_to' => [],
                    'transfer_in_from' => ['MAIN_CASH'],
                    'consumable' => false,
                    'payable_order_types' => [],
                    'auto_renew_source' => false,
                    'freezable' => true,
                    'penaltyable' => true,
                    'appeal_days' => 7,
                    'required_source' => 'FROM_PLANS',
                    'shortfall_action' => 'RESTRICT',
                    'shortfall_grace_days' => 15,
                    'exit_mode' => 'REFUND_AFTER_HOLD',
                    'exit_hold_days' => 90,
                    'allow_gift' => false,
                    'dual_review' => ['deduct', 'refund-to-cash'],
                    'invoice_mode' => 'NONE',
                ],
            ],
        ];
    }

    public function run(): void
    {
        if (! Schema::hasTable('wallet_types')) {
            return;
        }
        $now = now();
        foreach (self::walletTypes() as $code => $t) {
            if (DB::table('wallet_types')->where('code', $code)->exists()) {
                continue;
            }
            DB::table('wallet_types')->insert([
                'code' => $code, 'name' => $t['name'], 'description' => $t['description'], 'nature' => $t['nature'],
                'rules' => json_encode($t['rules'], JSON_UNESCAPED_UNICODE), 'status' => 1, 'version' => 1, 'sort' => $t['sort'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
}
