<?php

namespace Database\Seeders;

use App\Domain\Plans\PlanFeatureKeys;
use App\Domain\Plans\PlanQuotaKeys;
use App\Models\Plan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 内置套餐种子（newcube_rules）。
 *
 * 写入 2 个系统内置套餐（试用 / 免费潜在）及各自的限额与模块开关。
 * 历史内置的收费/VIP 套餐已废弃，执行时会强制清理。
 *
 * 幂等：按固定 id（1-2）以 updateOrCreate 写入，可重复执行。
 *
 * 执行：php artisan db:seed --class=Database\\Seeders\\PlanSeeder
 */
class PlanSeeder extends Seeder
{
    /** @var list<int> */
    private const OBSOLETE_PLAN_IDS = [3, 4];

    /** @var list<string> */
    private const OBSOLETE_PLAN_CODES = ['PAID-STANDARD', 'VIP'];

    public function run(): void
    {
        DB::transaction(function () {
            $this->purgeObsoleteBuiltinPlans();

            foreach ($this->plans() as $row) {
                /** @var Plan $plan */
                $plan = Plan::withTrashed()->find($row['id']) ?? new Plan();
                $plan->id = $row['id'];
                $plan->fill($row['attributes']);
                $plan->deleted_at = null;
                $plan->save();

                foreach ($row['quotas'] as $key => $value) {
                    $plan->quotas()->updateOrCreate(
                        ['quota_key' => $key],
                        ['quota_value' => $value]
                    );
                }

                foreach ($row['features'] as $feature) {
                    $plan->features()->updateOrCreate(
                        ['feature_key' => $feature['key']],
                        ['enabled' => $feature['enabled']]
                    );
                }
            }
        });
    }

    private function purgeObsoleteBuiltinPlans(): void
    {
        $obsoletePlans = Plan::withTrashed()
            ->where(function ($query): void {
                $query->whereIn('id', self::OBSOLETE_PLAN_IDS)
                    ->orWhereIn('code', self::OBSOLETE_PLAN_CODES);
            })
            ->get();

        foreach ($obsoletePlans as $plan) {
            $plan->quotas()->delete();
            $plan->features()->delete();
            $plan->forceDelete();
        }
    }

    /**
     * 2 个内置套餐的完整数据。
     *
     * @return list<array<string, mixed>>
     */
    private function plans(): array
    {
        $quotaValues = [
            1 => [1, 1, 5, 1, 500, 200, 20, 1, 1, 0],
            2 => [1, 2, 20, 2, 3000, 1024, 50, 2, 2, 0],
        ];

        $featureFlags = [
            1 => [1, 1, 1, 0, 0, 0, 1, 1, 0, 0],
            2 => [1, 1, 1, 1, 0, 1, 1, 1, 0, 0],
        ];

        $base = [
            1 => [
                'code' => 'TRIAL', 'name' => '试用套餐',
                'charge_mode' => 'free', 'price_type' => '免费', 'price' => 0, 'discount_price' => 0,
                'default_days' => 15, 'grace_days' => 3, 'sort_order' => 10,
                'description' => '新企业创建后的默认试用套餐，用于演示低代码、组织和基础权限能力。',
                'extra_json' => [
                    'public_sale' => false, 'internal_only' => false, 'certification_scope' => '不限',
                    'billing_cycle' => '试用', 'form_designer_controls' => '默认全开',
                    'publish_permission_mode' => '数据权限', 'allow_manual_extend' => true, 'allow_renew' => false,
                ],
            ],
            2 => [
                'code' => 'FREE-VERIFIED', 'name' => '免费潜在客户套餐',
                'charge_mode' => 'free', 'price_type' => '免费', 'price' => 0, 'discount_price' => 0,
                'default_days' => 30, 'grace_days' => 7, 'sort_order' => 20,
                'description' => '企业实名后但未付费阶段使用，适合商务跟进和正式方案确认。',
                'extra_json' => [
                    'public_sale' => false, 'internal_only' => true, 'certification_scope' => '已认证企业',
                    'billing_cycle' => '自定义', 'form_designer_controls' => '默认全开',
                    'publish_permission_mode' => '数据权限', 'allow_manual_extend' => true, 'allow_renew' => true,
                ],
            ],
        ];

        $quotaKeys = PlanQuotaKeys::all();
        $featureKeys = PlanFeatureKeys::all();

        $result = [];
        foreach ($base as $id => $attributes) {
            $result[] = [
                'id' => $id,
                'attributes' => array_merge($attributes, [
                    'plan_type' => 'account',
                    'status' => 1,
                    'confirmed' => 1,
                    'default_plan' => 1,
                ]),
                'quotas' => array_combine($quotaKeys, $quotaValues[$id]),
                'features' => array_map(
                    static fn (string $key, int $enabled): array => ['key' => $key, 'enabled' => $enabled],
                    $featureKeys,
                    $featureFlags[$id]
                ),
            ];
        }

        return $result;
    }
}
