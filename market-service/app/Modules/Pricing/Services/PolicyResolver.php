<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Core\Contracts\ListPricePricingResolver;
use App\Modules\Pricing\Support\FieldRegistry;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 规则求值（M2 §4.3）：
 *   1. 匹配：取 ACTIVE（以及试算时额外带入的草稿）且在生效期内、scope 全部命中的规则；
 *   2. 同层多条：scope 维度多的优先 → priority 大的优先（真平局在保存时就被 RuleStore 拒绝，这里按 id 兜底保证确定性）；
 *   3. 按字段逐层合并：O 覆盖（上层锁了只许收紧）、S 取严、G 只认 L0、I 取交集；L6 特批可破锁（G 字段除外）；LC 只叠 F 组与佣金减免；
 *   4. 输出 policy + trace（每字段最终值、来源规则 code@版本、层、是否锁、被哪层收紧 / 被锁挡住）。
 * 没有任何规则时，用与 MA 默认实现一致的默认值（DEFAULT 层），保证没跑种子的环境行为不变。
 */
final class PolicyResolver
{
    private const ORDER = ['L0', 'L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'LC'];

    /** @var array<string, array>|null 进程内缓存的生效规则（每次请求 / 命令重新加载；测试里 RuleStore 改动后会清） */
    private static ?array $active = null;

    public static function flush(): void
    {
        self::$active = null;
    }

    /** 默认值（DEFAULT 层，不锁）：与 ListPricePricingResolver / config 保持一致 */
    public static function defaults(string $productType): array
    {
        return [
            'pricing_modes' => \App\Modules\Catalog\Support\Types::PRICING_MODES,
            'free_allowed' => true,
            'commission_rate_bp' => ListPricePricingResolver::DEFAULT_COMMISSION_BP[$productType] ?? 3000,
            'commission_floor_bp' => 0,
            'commission_ceiling_bp' => 10000,
            'commission_fixed_cents' => 0,
            'partner_net_min_cents' => 0,
            'original_price_basis' => 'MIN_30D_DEAL',
            'bundle_discount_max_pct' => (int) config('market.bundle.discount_max_pct', 40),
            'bundle_stack_promo' => false,
            'bundle_allow_cross_partner' => false,
            'after_sale_days' => (int) config('market.trade.default_after_sale_days', 7),
            'quality_retention_pct' => 0,
        ];
    }

    /**
     * @param  array  $ctx  product_type, template_subtype, category_ids[], product_id, partner_id, partner_level, partner_plan_id, partner_plan_code,
     *                      partner_role_type, score_band, score, bundle_kind, region, industry, at?, extra_rules?[]（试算 / 影响面用的草稿行）, exclude_codes?[]
     * @return array{policy: array, trace: list<array>, rules: list<string>}
     */
    public function resolve(array $ctx): array
    {
        $type = (string) ($ctx['product_type'] ?? 'APP_SYSTEM');
        $at = (string) ($ctx['at'] ?? Clock::ts());
        $state = [];
        foreach (self::defaults($type) as $k => $v) {
            $state[$k] = ['field' => $k, 'value' => $v, 'rule' => 'DEFAULT', 'layer' => 'DEFAULT', 'locked' => false, 'tightened_by' => [], 'blocked' => []];
        }
        $rules = $this->candidates($ctx, $at);
        $used = [];
        foreach (self::ORDER as $layer) {
            $inLayer = array_values(array_filter($rules, fn ($r) => $r['layer'] === $layer));
            usort($inLayer, fn ($a, $b) => [self::specificity($a['scope']), $a['priority'], $a['id']] <=> [self::specificity($b['scope']), $b['priority'], $b['id']]);
            $winners = [];
            foreach ($inLayer as $r) {
                foreach ($r['constraints'] as $field => $c) {
                    $winners[$field] = [$r, $c]; // 后面的（更具体 / 优先级更高）覆盖前面的
                }
            }
            foreach ($winners as $field => [$r, $c]) {
                $def = FieldRegistry::get($field);
                if ($def === null || ! in_array($layer, $def['layers'], true)) {
                    continue;
                }
                $tag = $r['code'].'@v'.$r['version'];
                $state[$field] = $this->apply($field, $def, $state[$field] ?? null, $c['value'] ?? null, ! empty($c['lock']) && in_array($layer, FieldRegistry::LOCK_LAYERS, true), $tag, $layer);
                $used[$tag] = true;
            }
        }
        $policy = [];
        foreach ($state as $k => $s) {
            $policy[$k] = $s['value'];
        }

        return ['policy' => $policy, 'trace' => array_values($state), 'rules' => array_keys($used)];
    }

    /** 佣金拆解（M2 §4.3 第 5 步）：基础 → 阶梯 → 评分浮动（封顶）→ 活动减免 → 夹紧 [floor, ceiling] */
    public function commission(array $policy, array $ctx): array
    {
        $base = (int) ($policy['commission_rate_bp'] ?? 3000);
        $ladder = 0;
        $explain = ['基础 '.($base / 100).'%'];
        $l = $policy['commission_ladder'] ?? null;
        if (is_array($l) && ($l['type'] ?? 'LEVEL') === 'LEVEL' && ! empty($ctx['partner_level'])) {
            foreach ((array) ($l['tiers'] ?? []) as $tier) {
                if (($tier['level'] ?? null) === $ctx['partner_level'] && isset($tier['bp'])) {
                    $ladder = (int) $tier['bp'] - $base;
                    $explain[] = $ctx['partner_level'].' 档 '.((int) $tier['bp'] / 100).'%';
                }
            }
        }
        $rating = 0;
        $rf = $policy['rating_float'] ?? null;
        if (is_array($rf) && isset($ctx['score']) && $ctx['score'] !== null) {
            foreach ((array) ($rf['bands'] ?? []) as $b) {
                $min = $b['min'] ?? null;
                $max = $b['max'] ?? null;
                if (($min === null || $ctx['score'] >= $min) && ($max === null || $ctx['score'] < $max)) {
                    $rating = (int) ($b['delta_bp'] ?? 0);
                    break;
                }
            }
            $cap = abs((int) ($rf['cap_bp'] ?? 300));
            $rating = max(-$cap, min($cap, $rating));
            if ($rating !== 0) {
                $explain[] = '评分 '.$ctx['score'].' 分 '.($rating > 0 ? '+' : '').($rating / 100).'%';
            }
        }
        $campaign = (int) ($policy['campaign_commission_delta_bp'] ?? 0);
        if ($campaign !== 0) {
            $explain[] = '活动 '.($campaign / 100).'%';
        }
        $raw = $base + $ladder + $rating + $campaign;
        $final = max((int) ($policy['commission_floor_bp'] ?? 0), min((int) ($policy['commission_ceiling_bp'] ?? 10000), $raw));
        if ($final !== $raw) {
            $explain[] = '夹到 '.($final / 100).'%';
        }

        return ['base_bp' => $base, 'ladder_bp' => $ladder, 'rating_bp' => $rating, 'campaign_bp' => $campaign, 'final_bp' => $final,
            'fixed_cents' => (int) ($policy['commission_fixed_cents'] ?? 0), 'explain' => implode(' → ', $explain)];
    }

    /** 是否存在需要伙伴维度（等级 / 套餐 / 角色 / 评分）才能求值的生效规则：没有就不必问 partner */
    public function needsPartnerContext(): bool
    {
        foreach ($this->activeRules() as $r) {
            if (in_array($r['layer'], ['L3', 'L4', 'L5'], true) || isset($r['constraints']['rating_float']) || isset($r['constraints']['commission_ladder'])
                || array_intersect(array_keys(array_filter($r['scope'])), ['partner_plan_ids', 'partner_plan_codes', 'partner_levels', 'partner_role_types', 'score_bands']) !== []) {
                return true;
            }
        }

        return false;
    }

    public static function specificity(array $scope): int
    {
        $n = 0;
        foreach (FieldRegistry::SCOPE_DIMS as $d) {
            if (isset($scope[$d]) && $scope[$d] !== [] && $scope[$d] !== null && $scope[$d] !== '') {
                $n++;
            }
        }

        return $n;
    }

    public static function matches(array $scope, array $ctx): bool
    {
        $map = ['product_types' => 'product_type', 'template_subtypes' => 'template_subtype', 'partner_plan_ids' => 'partner_plan_id', 'partner_plan_codes' => 'partner_plan_code',
            'partner_levels' => 'partner_level', 'partner_role_types' => 'partner_role_type', 'score_bands' => 'score_band', 'region_codes' => 'region', 'industry_codes' => 'industry'];
        foreach ($scope as $dim => $want) {
            if ($want === null || $want === [] || $want === '') {
                continue;
            }
            if ($dim === 'category_ids') {
                if (array_intersect(array_map('intval', (array) $want), array_map('intval', (array) ($ctx['category_ids'] ?? []))) === []) {
                    return false;
                }
            } elseif (in_array($dim, ['product_id', 'partner_id'], true)) {
                if ((int) $want !== (int) ($ctx[$dim] ?? 0)) {
                    return false;
                }
            } elseif ($dim === 'bundle_kind') {
                if ((string) $want !== (string) ($ctx['bundle_kind'] ?? '')) {
                    return false;
                }
            } elseif (isset($map[$dim])) {
                $v = $ctx[$map[$dim]] ?? null;
                if ($v === null || ! in_array((string) $v, array_map('strval', (array) $want), true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return list<array> */
    public function activeRules(): array
    {
        if (self::$active === null) {
            self::$active = DB::table('mkp_price_rules')->where('status', 'ACTIVE')->get()->map(fn ($r) => self::row($r))->all();
        }

        return self::$active;
    }

    public static function row(object|array $r): array
    {
        $r = (array) $r;

        return ['id' => (int) ($r['id'] ?? 0), 'code' => (string) $r['code'], 'version' => (int) ($r['version'] ?? 1), 'layer' => (string) $r['layer'], 'priority' => (int) ($r['priority'] ?? 0),
            'scope' => is_array($r['scope'] ?? null) ? $r['scope'] : Clock::decode($r['scope'] ?? null),
            'constraints' => is_array($r['constraints'] ?? null) ? $r['constraints'] : Clock::decode($r['constraints'] ?? null),
            'effective_from' => isset($r['effective_from']) ? (string) $r['effective_from'] : null, 'effective_to' => isset($r['effective_to']) ? (string) $r['effective_to'] : null,
            'status' => (string) ($r['status'] ?? 'ACTIVE')];
    }

    private function candidates(array $ctx, string $at): array
    {
        $exclude = (array) ($ctx['exclude_codes'] ?? []);
        $rules = array_filter($this->activeRules(), fn ($r) => ! in_array($r['code'], $exclude, true));
        foreach ((array) ($ctx['extra_rules'] ?? []) as $x) {
            $x = self::row($x);
            $rules = array_filter($rules, fn ($r) => $r['code'] !== $x['code']); // 草稿替换同 code 的生效版本
            $rules[] = $x;
        }

        return array_values(array_filter($rules, fn ($r) => ($r['effective_from'] === null || $r['effective_from'] <= $at)
            && ($r['effective_to'] === null || $r['effective_to'] > $at) && self::matches($r['scope'], $ctx)));
    }

    private function apply(string $field, array $def, ?array $cur, mixed $new, bool $lock, string $tag, string $layer): array
    {
        $s = $cur ?? ['field' => $field, 'value' => null, 'rule' => null, 'layer' => null, 'locked' => false, 'tightened_by' => [], 'blocked' => []];
        $breaks = $layer === 'L6';
        switch ($def['merge']) {
            case 'G':
                if ($layer === 'L0') {
                    $s = ['value' => $new, 'rule' => $tag, 'layer' => $layer, 'locked' => true] + $s;
                }
                break;
            case 'I':
                $universe = (array) ($def['universe'] ?? []);
                $base = $s['value'] === null || $breaks ? $universe : (array) $s['value'];
                $s['value'] = array_values(array_intersect($base, (array) $new));
                $s['rule'] = $tag;
                $s['layer'] = $layer;
                $s['tightened_by'][] = $tag;
                break;
            case 'S':
                if ($s['value'] === null || $breaks) {
                    $s['value'] = $new;
                } elseif ($def['type'] === 'struct') {
                    $s['value'] = self::stricterStruct((array) $s['value'], (array) $new, (array) ($def['sub'] ?? []));
                } else {
                    $s['value'] = self::stricter((string) ($def['dir'] ?? 'min'), $s['value'], $new);
                }
                $s['rule'] = $tag;
                $s['layer'] = $layer;
                $s['tightened_by'][] = $tag;
                $s['locked'] = $s['locked'] || $lock;
                break;
            default: // O
                if ($s['locked'] && ! $breaks) {
                    $t = $def['tighten'] ?? null;
                    $tight = match ($t) {
                        'min' => is_numeric($new) && $new <= $s['value'],
                        'max' => is_numeric($new) && $new >= $s['value'],
                        'range' => is_array($new) && is_array($s['value']) && $new[0] >= $s['value'][0] && $new[1] <= $s['value'][1],
                        default => false,
                    };
                    if (! $tight) {
                        $s['blocked'][] = $tag;
                        break;
                    }
                    $s['value'] = $new;
                    $s['tightened_by'][] = $tag;
                    break;
                }
                if (! empty($def['sub_strict']) && is_array($s['value']) && is_array($new)) {
                    foreach ($def['sub_strict'] as $k => $dir) {
                        if (isset($s['value'][$k], $new[$k]) && ! $breaks) {
                            $new[$k] = self::stricter($dir, $s['value'][$k], $new[$k]);
                        }
                    }
                }
                $s = ['value' => $new, 'rule' => $tag, 'layer' => $layer, 'locked' => $lock || ($s['locked'] && $breaks)] + $s;
        }
        $s['field'] = $field;

        return $s;
    }

    public static function stricter(string $dir, mixed $a, mixed $b): mixed
    {
        return match ($dir) {
            'max' => max($a, $b),
            'and' => (bool) $a && (bool) $b,
            default => min($a, $b),
        };
    }

    private static function stricterStruct(array $a, array $b, array $sub): array
    {
        $out = $a + $b;
        foreach ($b as $k => $v) {
            $out[$k] = isset($a[$k], $sub[$k]) ? self::stricter($sub[$k], $a[$k], $v) : $v;
        }

        return $out;
    }
}
