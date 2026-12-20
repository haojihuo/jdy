<?php

namespace Database\Seeders;

use App\Modules\Pricing\Services\PolicyResolver;
use App\Modules\Pricing\Support\FieldRegistry;
use App\Support\Clock;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * MB · Pricing 种子（契约 §0 K2、K9、K10；M2 §4.2 种子值）：
 *   字段注册表镜像（每次覆盖）；
 *   L0 全局（基础佣金 30%、夹紧 10%~50%、划线价口径 MIN_30D_DEAL G 锁、组合折扣 ≤ 40%、改价限制、促销上限……）；
 *   L2 按商品类型（系统 / 模板 / AI 小工具 / 服务的价格区间与佣金，AI 小工具消耗口径 EXCLUDED 锁）；
 *   L4 伙伴等级阶梯（软件 30/25/20%，服务 15/12/10%；AI 小工具固定 30% 不走阶梯）；
 *   LC 邀请制前 6 个月活动层统一减 10 个百分点（从首次跑种子起算）。
 * 规则只 insertOrIgnore（code + version 唯一）：平台在后台改过、发过新版本的不覆盖；重复跑安全。
 */
class PricingSeeder extends Seeder
{
    public function run(): void
    {
        foreach (FieldRegistry::fields() as $code => $f) {
            DB::table('mkp_fields')->updateOrInsert(['code' => $code], ['grp' => $f['group'], 'name' => $f['name'], 'type' => $f['type'], 'merge' => $f['merge'],
                'layers' => json_encode($f['layers']), 'updated_at' => now(), 'created_at' => now()]);
        }
        $lock = static fn ($v) => ['value' => $v, 'lock' => true, 'note' => null];
        $val = static fn ($v) => ['value' => $v, 'lock' => false, 'note' => null];
        $soft = ['APP_SYSTEM', 'TEMPLATE', 'BUNDLE', 'ADDON'];
        $rules = [
            ['L0-GLOBAL', '全局默认', 'L0', [], [
                'pricing_modes' => $val(['FREE', 'ONE_TIME', 'SUBSCRIPTION', 'PER_SEAT', 'FIXED_SERVICE', 'PER_MANDAY', 'MILESTONE', 'QUOTE']),
                'sku_max_count' => $val(5),
                'price_min_cents' => $val(0),
                'price_max_cents' => $val(20000000),
                'free_allowed' => $val(true),
                'commission_rate_bp' => $val(3000),
                'commission_floor_bp' => $lock(1000),
                'commission_ceiling_bp' => $lock(5000),
                'commission_fixed_cents' => $val(0),
                'rating_float' => $val(['metric' => 'partner_score', 'bands' => [['min' => 85, 'max' => null, 'delta_bp' => -100], ['min' => null, 'max' => 60, 'delta_bp' => 200]], 'cap_bp' => 300]),
                'partner_net_min_cents' => $val(100),
                'price_change_limit' => $val(['max_changes_per_30d' => 3, 'min_interval_hours' => 24, 'raise_cooldown_days' => 7]),
                'price_review_threshold' => $val(['raise_pct' => 50, 'below_90d_low_pct' => 30]),
                'price_raise_notice_days' => $val(30),
                'discount_max_pct' => $val(50),
                'promo_max_days' => $val(30),
                'promo_per_90d' => $val(3),
                'original_price_basis' => $lock('MIN_30D_DEAL'),
                'bundle_discount_max_pct' => $val(40),
                'bundle_price_floor_mode' => $val(['mode' => 'SUM_CHILD_MIN_X_1_MINUS_MAX_DISC']),
                'bundle_allow_cross_partner' => $val(false),
                'bundle_stack_promo' => $val(false),
                'suggested_price' => $val(['method' => 'CATEGORY_MEDIAN']),
                'trial_rule' => $val(['allowed' => true, 'max_days' => 14, 'max_runs' => 20, 'cost_bearer' => 'PLATFORM', 'per_company_once' => true]),
                'regional_price_allowed' => $val(false),
                'industry_price_allowed' => $val(false),
                'price_variance_max_pct' => $val(20),
                'man_day_price_range' => $val([80000, 500000]),
                'milestone_rule' => $val(['max_count' => 5, 'first_max_pct' => 30, 'each_max_pct' => 50, 'final_min_pct' => 10, 'auto_accept_days' => 7]),
                'after_sale_days' => $val(7),
                'quality_retention_pct' => $val(0),
            ]],
            ['L2-APP-SYSTEM', '整系统', 'L2', ['product_types' => ['APP_SYSTEM', 'BUNDLE']], ['price_max_cents' => $val(20000000)]],
            ['L2-TEMPLATE', '单模板', 'L2', ['product_types' => ['TEMPLATE', 'ADDON']], ['price_max_cents' => $val(5000000)]],
            ['L2-AI-TOOL', 'AI 小工具', 'L2', ['product_types' => ['AI_TOOL']], ['price_max_cents' => $val(2000000), 'usage_cost_mode' => $lock('EXCLUDED'), 'commission_rate_bp' => $val(3000)]],
            ['L2-SERVICE', '服务包', 'L2', ['product_types' => ['SERVICE']], ['commission_rate_bp' => $val(1500), 'after_sale_days' => $val(3), 'listing_deposit_min_cents' => $val(1000000),
                'pricing_modes' => $val(['FIXED_SERVICE', 'PER_MANDAY', 'MILESTONE', 'QUOTE'])]],
            ['L4-LADDER-SOFTWARE', '软件佣金等级阶梯', 'L4', ['product_types' => $soft], ['commission_ladder' => $val(['type' => 'LEVEL', 'tiers' => [
                ['level' => 'STANDARD', 'bp' => 3000], ['level' => 'CERTIFIED', 'bp' => 2500], ['level' => 'GOLD', 'bp' => 2000]]])]],
            ['L4-LADDER-SERVICE', '服务佣金等级阶梯', 'L4', ['product_types' => ['SERVICE']], ['commission_ladder' => $val(['type' => 'LEVEL', 'tiers' => [
                ['level' => 'STANDARD', 'bp' => 1500], ['level' => 'CERTIFIED', 'bp' => 1200], ['level' => 'GOLD', 'bp' => 1000]]])]],
        ];
        foreach ($rules as [$code, $name, $layer, $scope, $cons]) {
            $this->rule($code, $name, $layer, $scope, $cons, null, null);
        }
        // K9：邀请制前 6 个月，活动层统一减 10 个百分点（佣金下限 10% 仍然夹住）
        $from = Clock::now();
        $this->rule('LC-INVITE-LAUNCH', '邀请制首发活动：佣金减 10 个百分点', 'LC', [], ['campaign_commission_delta_bp' => $val(-1000)], Clock::ts($from), Clock::ts($from->addMonths(6)));
        PolicyResolver::flush();
    }

    private function rule(string $code, string $name, string $layer, array $scope, array $cons, ?string $from, ?string $to): void
    {
        DB::table('mkp_price_rules')->insertOrIgnore(['code' => $code, 'version' => 1, 'name' => $name, 'layer' => $layer, 'status' => 'ACTIVE', 'scope' => $scope === [] ? null : json_encode($scope),
            'constraints' => json_encode($cons, JSON_UNESCAPED_UNICODE), 'priority' => 0, 'effective_from' => $from, 'effective_to' => $to, 'reason' => '种子（契约 K2 K9 K10）',
            'created_by' => 0, 'approved_by' => 0, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
}
