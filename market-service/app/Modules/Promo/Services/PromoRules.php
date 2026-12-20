<?php

namespace App\Modules\Promo\Services;

use App\Support\MarketException;

/** 活动规则校验（保存草稿、启用时都过一遍）：只留认识的键，数值不合理回 422 */
final class PromoRules
{
    public const KINDS = ['COUPON', 'FULL_REDUCTION', 'ADD_ON_PURCHASE'];

    public static function check(string $kind, ?array $rules, ?int $budget): ?array
    {
        if (! in_array($kind, self::KINDS, true)) {
            return $rules;
        }
        $rules ??= [];
        $fail = static fn (string $m) => MarketException::validation(['rules' => [$m]], $m);
        $int = static function (string $k, int $min, ?int $max, string $label) use ($rules, $fail): ?int {
            $v = $rules[$k] ?? null;
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_numeric($v) || (float) $v != (int) $v || (int) $v < $min || ($max !== null && (int) $v > $max)) {
                throw $fail($label.'要是 '.$min.($max !== null ? '～'.$max : ' 以上').' 的整数');
            }

            return (int) $v;
        };
        $out = ['scope' => self::scope((array) ($rules['scope'] ?? []), $fail)];
        if ($kind === 'FULL_REDUCTION') {
            $tiers = [];
            foreach (array_values((array) ($rules['tiers'] ?? [])) as $t) {
                $th = is_array($t) ? (int) ($t['threshold_cents'] ?? 0) : 0;
                $off = is_array($t) ? (int) ($t['off_cents'] ?? 0) : 0;
                if ($th <= 0 || $off <= 0 || $off >= $th) {
                    throw $fail('满减每档都要填门槛和减免金额，减免要小于门槛');
                }
                $tiers[] = ['threshold_cents' => $th, 'off_cents' => $off];
            }
            if ($tiers === []) {
                throw $fail('满减至少要有一档');
            }

            return $out + ['tiers' => $tiers];
        }
        $out['threshold_cents'] = $int('threshold_cents', 0, null, '使用门槛') ?? 0;
        if ($kind === 'ADD_ON_PURCHASE') {
            return $out;
        }
        $type = (string) ($rules['type'] ?? '');
        if (! in_array($type, ['AMOUNT', 'PERCENT'], true)) {
            throw $fail('请选优惠方式：减固定金额，或按比例减');
        }
        $value = $int('value', 1, $type === 'PERCENT' ? 99 : null, $type === 'PERCENT' ? '减免比例' : '减免金额') ?? throw $fail('请填写减免多少');
        $cap = $int('max_off_cents', 1, null, '最多减免');
        if ($type === 'PERCENT' && $budget !== null && $cap === null) {
            throw $fail('按比例减的券设了预算，就要填「最多减免」，否则预算控制不住');
        }
        $out += ['type' => $type, 'value' => $value, 'per_company_limit' => $int('per_company_limit', 1, 100, '每企业限领') ?? 1];
        foreach (['max_off_cents' => $cap, 'total' => $int('total', 1, null, '发放总量'), 'valid_days' => $int('valid_days', 1, 3650, '有效天数')] as $k => $v) {
            if ($v !== null) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /** 一张券最多能减多少；null = 不封顶 */
    public static function maxOff(array $rules): ?int
    {
        if (($rules['type'] ?? 'AMOUNT') === 'PERCENT') {
            return isset($rules['max_off_cents']) ? (int) $rules['max_off_cents'] : null;
        }

        return (int) ($rules['value'] ?? 0);
    }

    private static function scope(array $scope, callable $fail): array
    {
        $out = [];
        foreach (['product_ids', 'category_ids'] as $k) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($scope[$k] ?? [])), fn ($v) => $v > 0)));
            if ($ids !== []) {
                $out[$k] = $ids;
            }
        }
        if (isset($scope['owner_partner_id']) && $scope['owner_partner_id'] !== '') {
            if (! is_numeric($scope['owner_partner_id']) || (int) $scope['owner_partner_id'] < 0) {
                throw $fail('适用服务商不对');
            }
            $out['owner_partner_id'] = (int) $scope['owner_partner_id'];
        }

        return $out;
    }
}
