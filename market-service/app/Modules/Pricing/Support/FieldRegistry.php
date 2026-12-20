<?php

namespace App\Modules\Pricing\Support;

use App\Modules\Catalog\Support\Types;

/**
 * 定价规则字段注册表（M2 §4.2）。**字段语义写死在代码里**，平台只能改值和锁——运营不能发明字段，所以规则「高度可配但可预测」。
 *
 * 每个字段：
 *   group   A~L 分组（页面按组折叠）
 *   type    set / int / bool / enum / struct / range / mixed
 *   merge   O  越具体越优先（下层覆盖上层；上层锁了只能按 tighten 方向收紧）
 *           S  越严越优先（逐层取更严的值；dir = min 取小 / max 取大 / and 任一 false 即 false；struct 按 sub 各键各自取严）
 *           G  只能在 L0 设，天然锁定
 *           I  集合取交集（∩，还要与系统能力全集取交集）
 *   layers  允许设置的层
 *   tighten O 字段被上层锁定时，下层「收紧」的方向（min = 只能变小，max = 只能变大）；没有 = 锁了就不能改
 *
 * 和 M2 原表的出入（交接单写明）：
 *   - 定价模式用 MA 已落库的枚举（PER_SEAT / FIXED_SERVICE / PER_MANDAY），不用 M2 草稿里的 PER_USE / MAN_DAY；
 *   - 加一个 LC 专用字段 campaign_commission_delta_bp（M2 §4.1「LC 只能作用于 F 组与佣金减免」——减免需要一个字段承载）。
 */
final class FieldRegistry
{
    public const LAYERS = ['L0', 'L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'LC'];

    public const LAYER_NAMES = ['L0' => '全局', 'L1' => '类目', 'L2' => '商品类型', 'L3' => '角色套餐', 'L4' => '伙伴等级', 'L5' => '伙伴合同', 'L6' => '单品特批', 'LC' => '营销活动'];

    /** 允许加锁的层（M2 §4.6 写「仅 L0/L1 可锁」；种子里 AI 小工具的 usage_cost_mode=EXCLUDED lock 在 L2，所以放宽到 L2，见交接单） */
    public const LOCK_LAYERS = ['L0', 'L1', 'L2'];

    /** scope 维度（M2 §4.1）：值都是数组，除了 product_id / partner_id / bundle_kind */
    public const SCOPE_DIMS = ['category_ids', 'product_types', 'template_subtypes', 'partner_plan_ids', 'partner_plan_codes', 'partner_levels', 'partner_role_types',
        'score_bands', 'region_codes', 'industry_codes', 'product_id', 'partner_id', 'bundle_kind'];

    private const ALL = ['L0', 'L1', 'L2', 'L3', 'L4', 'L5', 'L6'];

    public static function fields(): array
    {
        $all = self::ALL;
        $f = static fn (string $group, string $name, string $type, string $merge, array $layers, array $extra = []) => ['group' => $group, 'name' => $name, 'type' => $type, 'merge' => $merge, 'layers' => $layers] + $extra;

        return [
            'pricing_modes' => $f('A', '允许的定价模式', 'set', 'I', $all, ['universe' => Types::PRICING_MODES]),
            'sku_max_count' => $f('A', '每商品最多规格数', 'int', 'O', ['L0', 'L1', 'L2'], ['tighten' => 'min']),
            'price_min_cents' => $f('B', '标价下限（分）', 'int', 'O', $all, ['tighten' => 'max']),
            'price_max_cents' => $f('B', '标价上限（分）', 'int', 'O', $all, ['tighten' => 'min']),
            'suggested_price' => $f('B', '建议价', 'mixed', 'O', ['L0', 'L1', 'L2', 'L6']),
            'free_allowed' => $f('B', '允许免费', 'bool', 'S', $all, ['dir' => 'and']),
            'commission_rate_bp' => $f('C', '基础佣金（万分比）', 'int', 'O', $all),
            'commission_ladder' => $f('C', '佣金阶梯', 'struct', 'O', ['L0', 'L1', 'L2', 'L3', 'L4', 'L5']),
            'rating_float' => $f('C', '评分浮动', 'struct', 'O', ['L0', 'L1', 'L2', 'L3', 'L4']),
            'commission_floor_bp' => $f('C', '佣金下限', 'int', 'G', ['L0']),
            'commission_ceiling_bp' => $f('C', '佣金上限', 'int', 'G', ['L0']),
            'commission_fixed_cents' => $f('C', '每单固定服务费', 'int', 'O', ['L0', 'L1', 'L2']),
            'partner_net_min_cents' => $f('D', '伙伴单笔最低到手', 'int', 'S', $all, ['dir' => 'max']),
            'usage_cost_mode' => $f('D', 'AI 消耗口径', 'enum', 'O', $all, ['options' => ['EXCLUDED', 'INCLUDED']]),
            'cost_linkage' => $f('D', '成本联动', 'struct', 'O', ['L0', 'L1', 'L2', 'L5', 'L6']),
            'price_change_limit' => $f('E', '改价限制', 'struct', 'S', $all, ['sub' => ['max_changes_per_30d' => 'min', 'min_interval_hours' => 'max', 'raise_cooldown_days' => 'max']]),
            'price_review_threshold' => $f('E', '调价人审阈值', 'struct', 'S', $all, ['sub' => ['raise_pct' => 'min', 'below_90d_low_pct' => 'min']]),
            'price_raise_notice_days' => $f('E', '涨价提前通知天数', 'int', 'S', ['L0', 'L1', 'L2'], ['dir' => 'max']),
            'discount_max_pct' => $f('F', '单品促销最大折扣', 'int', 'S', array_merge($all, ['LC']), ['dir' => 'min']),
            'promo_price_floor_cents' => $f('F', '促销价下限', 'int', 'S', array_merge($all, ['LC']), ['dir' => 'max']),
            'promo_max_days' => $f('F', '单次促销最长天数', 'int', 'S', array_merge($all, ['LC']), ['dir' => 'min']),
            'promo_per_90d' => $f('F', '90 天内促销次数', 'int', 'S', array_merge($all, ['LC']), ['dir' => 'min']),
            'original_price_basis' => $f('F', '划线价口径', 'enum', 'G', ['L0'], ['options' => ['MIN_30D_DEAL', 'LIST_PRICE']]),
            'bundle_discount_max_pct' => $f('G', '组合最大折扣', 'int', 'S', ['L0', 'L1', 'L2', 'L3', 'L4', 'L6'], ['dir' => 'min']),
            'bundle_price_floor_mode' => $f('G', '组合底价算法', 'struct', 'O', ['L0', 'L1', 'L2']),
            'bundle_allow_cross_partner' => $f('G', '允许联合组合', 'bool', 'S', ['L0', 'L1', 'L2', 'L3', 'L4'], ['dir' => 'and']),
            'bundle_stack_promo' => $f('G', '组合可叠加促销', 'bool', 'S', ['L0'], ['dir' => 'and']),
            'renewal_price_rule' => $f('H', '续费价格规则', 'struct', 'O', ['L0', 'L1', 'L2', 'L5'], ['sub_strict' => ['max_raise_pct_per_term' => 'min']]),
            'renewal_commission_rate_bp' => $f('H', '续费佣金', 'int', 'O', ['L0', 'L1', 'L2', 'L3', 'L4', 'L5']),
            'subscription_terms_allowed' => $f('H', '允许的订阅周期', 'set', 'I', ['L0', 'L1', 'L2'], ['universe' => ['MONTH', 'QUARTER', 'YEAR']]),
            'trial_rule' => $f('I', '试用规则', 'struct', 'O', ['L0', 'L1', 'L2', 'L6'], ['sub_strict' => ['max_days' => 'min']]),
            'regional_price_allowed' => $f('J', '允许地区差价', 'bool', 'S', ['L0', 'L1', 'L2'], ['dir' => 'and']),
            'industry_price_allowed' => $f('J', '允许行业差价', 'bool', 'S', ['L0', 'L1', 'L2'], ['dir' => 'and']),
            'price_variance_max_pct' => $f('J', '差价上限', 'int', 'S', ['L0', 'L1', 'L2'], ['dir' => 'min']),
            'man_day_price_range' => $f('K', '人天单价区间', 'range', 'O', ['L0', 'L1', 'L2', 'L3', 'L4', 'L6'], ['tighten' => 'range']),
            'milestone_rule' => $f('K', '里程碑规则', 'struct', 'S', ['L0', 'L1', 'L2'], ['sub' => ['max_count' => 'min', 'first_max_pct' => 'min', 'each_max_pct' => 'min', 'final_min_pct' => 'max', 'auto_accept_days' => 'min']]),
            'after_sale_days' => $f('L', '售后期（天）', 'int', 'S', $all, ['dir' => 'max']),
            'quality_retention_pct' => $f('L', '质保金留存比例', 'int', 'S', ['L0', 'L1', 'L2', 'L3', 'L4'], ['dir' => 'max']),
            'list_quota' => $f('L', '本作用域可上架数', 'int', 'O', ['L0', 'L1', 'L2', 'L3', 'L4']),
            'listing_deposit_min_cents' => $f('L', '上架最低保证金', 'int', 'S', ['L0', 'L1', 'L2', 'L3'], ['dir' => 'max']),
            'campaign_commission_delta_bp' => $f('F', '活动佣金减免（万分比，负数为减）', 'int', 'S', ['LC'], ['dir' => 'min']),
        ];
    }

    public static function get(string $code): ?array
    {
        return self::fields()[$code] ?? null;
    }

    /** LC 只能碰 F 组 + 佣金减免 */
    public static function allowedIn(string $code, string $layer): bool
    {
        $f = self::get($code);

        return $f !== null && in_array($layer, $f['layers'], true);
    }

    /** 单字段值形状校验：返回错误文字或 null */
    public static function valueError(string $code, mixed $v): ?string
    {
        $f = self::get($code);
        if ($f === null) {
            return '未知字段';
        }

        return match ($f['type']) {
            'int' => is_int($v) || (is_numeric($v) && (string) (int) $v === (string) $v) ? null : '必须是整数',
            'bool' => is_bool($v) ? null : '必须是 true / false',
            'set' => is_array($v) && array_diff($v, $f['universe'] ?? $v) === [] ? null : '取值不在允许范围：'.implode(',', $f['universe'] ?? []),
            'enum' => in_array($v, $f['options'], true) ? null : '只能是 '.implode(' / ', $f['options']),
            'range' => is_array($v) && count($v) === 2 && is_numeric($v[0]) && is_numeric($v[1]) && $v[0] <= $v[1] ? null : '必须是 [下限, 上限]',
            'struct' => is_array($v) ? null : '必须是对象',
            default => null,
        };
    }
}
