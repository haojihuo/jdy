<?php

namespace App\Modules\Trade\Services;

/** 几个应用一起买、一起装时，把各自的用量自检合起来算：单个都放得下、加起来放不下的，也要提前说 */
final class UsageSum
{
    /** @param  list<array<string, mixed>>  $usages  installer 的 UsageCheck::look() 结果 */
    public static function of(array $usages): ?array
    {
        if (count($usages) < 2) {
            return $usages[0] ?? null;
        }
        $rows = [];
        foreach ($usages as $u) {
            foreach ((array) $u['rows'] as $r) {
                $k = (string) $r['key'];
                if (! isset($rows[$k])) {
                    $rows[$k] = $r;
                } else {
                    // 表单按每个应用算，取最大的一个；其余相加
                    $rows[$k]['need'] = ! empty($r['per_app']) ? max($rows[$k]['need'], $r['need']) : $rows[$k]['need'] + $r['need'];
                }
            }
        }
        foreach ($rows as &$r) {
            $over = (int) ($r['used'] ?? 0) + $r['need'] - $r['limit'];
            $r['ok'] = $r['limit'] < 0 || $over <= 0;
            $r['short'] = $r['ok'] ? 0 : $over;
        }
        unset($r);
        $missing = array_values(array_column(array_merge(...array_map(static fn ($u) => (array) ($u['missing'] ?? []), $usages)), null, 'key'));
        $ok = $missing === [] && array_filter($rows, static fn ($r) => ! $r['ok']) === [];
        $each = array_values(array_filter($usages, static fn ($u) => ! ($u['ok'] ?? true)));

        return ['ok' => $ok, 'rows' => array_values($rows), 'missing' => $missing,
            // 单个就放不下时沿用它的建议；只是加起来放不下，就分开装或腾地方
            'advice' => $ok ? null : ($each[0]['advice'] ?? '可以少装几个，或先删掉不用的，也可以升级套餐。'), 'upgrade_to' => $each[0]['upgrade_to'] ?? null] + $usages[0];
    }

    /** 单个都够、合起来不够的项 → 预检报错 */
    public static function extraItems(array $usages, array $sum): array
    {
        $bad = [];
        foreach ($usages as $u) {
            foreach ((array) $u['rows'] as $r) {
                $r['ok'] || $bad[$r['key']] = true;
            }
        }
        $out = [];
        foreach ($sum['rows'] as $r) {
            if (! $r['ok'] && ! isset($bad[$r['key']])) {
                $u = ' '.$r['unit'];
                $out[] = ['key' => 'quota:'.$r['key'], 'level' => 'error', 'msg' => '这几个应用一起装，'.$r['name'].'要 '.$r['need'].$u.'，「'.($sum['plan'] ?? '当前套餐').'」最多 '.$r['limit'].$u.'，已用 '.(int) ($r['used'] ?? 0).$u.'，还差 '.$r['short'].$u,
                    'fix_url' => '/plan-center', 'data' => ['meter' => $r['key'], 'name' => $r['name'], 'unit' => $r['unit'], 'limit' => $r['limit'], 'used' => $r['used'], 'need' => (int) ($r['used'] ?? 0) + $r['need'], 'can_overage' => false, 'upgrade_to' => null]];
            }
        }

        return $out;
    }
}
