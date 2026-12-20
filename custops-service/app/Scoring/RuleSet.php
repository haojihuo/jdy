<?php

namespace App\Scoring;

use App\Support\CustopsException;

/**
 * 画像评分规则（A2 §3.3 的口径参数化；X3 / 契约 23 C6）。规则 = 一组带范围的数值参数，存 cs_score_rules.config（嵌套 JSON）。
 *
 * - SCHEMA：每个参数的路径、中文名、分组、范围、步长、说明（规则版本页按它渲染表单，审核单按它出逐项 diff）。
 * - defaults()：v1 = 第一波 Scorer 写死的口径（config/custops.php 的 score 段可覆盖其中几项，兼容第一波配置）。
 * - normalize()：校验 + 补全（基于 $base 合并），不认识的键 / 越界 / 组合约束不满足 → 422 VALIDATION_FAILED（data.errors = 路径 → 消息）。
 * - diff()：两份规则逐项对比，只列变了的项。
 * 纯计算，不碰库。
 */
final class RuleSet
{
    /**
     * path => [label, group, min, max, step, type(int|float), hint]
     *
     * @var array<string, array{0: string, 1: string, 2: float, 3: float, 4: float, 5: string, 6: string}>
     */
    public const SCHEMA = [
        'weights.A' => ['活跃度 A 权重', '健康分权重', 0, 1, 0.01, 'float', '健康分 = Σ 权重 × 子分；五项权重之和必须为 1'],
        'weights.U' => ['使用深度 U 权重', '健康分权重', 0, 1, 0.01, 'float', 'U = 近 30 天新增记录、本月 AI 点在全平台的分位分（P50≈50）'],
        'weights.B' => ['搭建广度 B 权重', '健康分权重', 0, 1, 0.01, 'float', ''],
        'weights.P' => ['付费 P 权重', '健康分权重', 0, 1, 0.01, 'float', ''],
        'weights.E' => ['体验 E 权重', '健康分权重', 0, 1, 0.01, 'float', ''],

        'activity.active_days_full' => ['活跃天数满分线（天）', '活跃度 A', 1, 30, 1, 'int', '近 30 天活跃天数达到这个数，活跃天数部分记满分'],
        'activity.days_points' => ['活跃天数部分满分', '活跃度 A', 0, 100, 1, 'int', '其余分值给活跃率（100 − 本项）'],
        'activity.active_rate_full' => ['活跃率满分线', '活跃度 A', 0.05, 1, 0.05, 'float', '活跃率 = 30 天活跃成员 / 成员数'],
        'activity.fallback_1d' => ['估算：1 天内进入过', '活跃度 A', 0, 100, 1, 'int', '服务商活跃打点取不到时，按成员最近进入时间估 A'],
        'activity.fallback_7d' => ['估算：7 天内进入过', '活跃度 A', 0, 100, 1, 'int', ''],
        'activity.fallback_30d' => ['估算：30 天内进入过', '活跃度 A', 0, 100, 1, 'int', ''],
        'activity.active_min' => ['「活跃」档下限', '活跃度 A', 1, 100, 1, 'int', 'A ≥ 本值为活跃'],
        'activity.low_min' => ['「低活」档下限', '活跃度 A', 0, 99, 1, 'int', '本值 ≤ A < 活跃下限为低活，更低为沉睡'],
        'activity.lost_days' => ['流失：连续无活跃天数', '活跃度 A', 7, 180, 1, 'int', ''],

        'build.forms_full' => ['搭建广度：表单数满分线', '搭建广度 B', 1, 1000, 1, 'int', ''],
        'build.systems_full' => ['搭建广度：系统数满分线', '搭建广度 B', 1, 100, 1, 'int', ''],
        'build.forms_share' => ['表单数在 B 里的占比', '搭建广度 B', 0, 1, 0.05, 'float', '其余占比给系统数'],

        'pay.paid' => ['付费版本得分', '付费 P', 0, 100, 1, 'int', '三项之和必须为 100'],
        'pay.no_overage' => ['无欠费得分', '付费 P', 0, 100, 1, 'int', ''],
        'pay.expire_safe' => ['到期较远得分', '付费 P', 0, 100, 1, 'int', ''],
        'pay.expire_safe_days' => ['「到期较远」的天数', '付费 P', 1, 365, 1, 'int', '剩余天数大于本值（或永不过期）才得分'],

        'experience.complaint_penalty' => ['每个未结投诉扣分', '体验 E', 0, 100, 1, 'int', 'E = 100 − 投诉 × 本值 − 失败任务 × 下一项，最低 0'],
        'experience.failed_task_penalty' => ['每个失败安装任务扣分', '体验 E', 0, 100, 1, 'int', '近 90 天'],

        'color.green_min' => ['绿色下限', '健康分档位', 1, 100, 1, 'int', ''],
        'color.yellow_min' => ['黄色下限', '健康分档位', 0, 99, 1, 'int', '低于本值为红'],

        'risk.expire_high_days' => ['高风险：付费且到期 ≤ 天', '流失风险', 1, 365, 1, 'int', '同时活跃度 A 低于下一项才算高'],
        'risk.expire_high_activity_below' => ['高风险：到期时 A 低于', '流失风险', 0, 100, 1, 'int', ''],
        'risk.expire_medium_days' => ['中风险：到期 ≤ 天', '流失风险', 1, 365, 1, 'int', '不能小于高风险的天数'],
        'risk.activity_drop_ratio' => ['高风险：活跃天数降到上期的比例', '流失风险', 0.05, 1, 0.05, 'float', '本期 ≤ 上期 × 本值'],
        'risk.inactive_high_days' => ['高风险：连续无活跃天数', '流失风险', 1, 90, 1, 'int', ''],
        'risk.medium_activity_min' => ['中风险：A 区间下限', '流失风险', 0, 100, 1, 'int', 'A 落在 [下限, 上限) 记「活跃度偏低」'],
        'risk.medium_activity_max' => ['中风险：A 区间上限', '流失风险', 1, 100, 1, 'int', ''],

        'potential.quota_ratio' => ['升级信号：存量配额占用 ≥', '付费潜力', 0.1, 1, 0.05, 'float', '或本月 AI 点用尽、或成员数达到下一项'],
        'potential.members_min' => ['升级信号：成员数 ≥', '付费潜力', 1, 10000, 1, 'int', ''],
        'potential.activity_min' => ['潜力：A ≥', '付费潜力', 0, 100, 1, 'int', ''],
        'potential.medium_min_met' => ['中潜力：至少满足几项', '付费潜力', 1, 3, 1, 'int', '四项 = 免费或试用、升级信号、A 达标、已认证；四项都满足为高'],
    ];

    /** @return array<string, array<string, int|float>> */
    public static function defaults(): array
    {
        $legacy = (array) config('custops.score', []);
        $w = (array) ($legacy['weights'] ?? []);
        $num = static fn ($v, $d) => is_numeric($v) ? $v + 0 : $d;

        return [
            'weights' => [
                'A' => (float) $num($w['A'] ?? null, 0.35), 'U' => (float) $num($w['U'] ?? null, 0.25), 'B' => (float) $num($w['B'] ?? null, 0.15),
                'P' => (float) $num($w['P'] ?? null, 0.15), 'E' => (float) $num($w['E'] ?? null, 0.10),
            ],
            'activity' => [
                'active_days_full' => (int) $num($legacy['active_days_full'] ?? null, 20), 'days_points' => 60,
                'active_rate_full' => (float) $num($legacy['active_rate_full'] ?? null, 0.5),
                'fallback_1d' => 60, 'fallback_7d' => 45, 'fallback_30d' => 20,
                'active_min' => 60, 'low_min' => 30, 'lost_days' => 30,
            ],
            'build' => [
                'forms_full' => (int) $num($legacy['forms_full'] ?? null, 10), 'systems_full' => (int) $num($legacy['systems_full'] ?? null, 3), 'forms_share' => 0.6,
            ],
            'pay' => ['paid' => 60, 'no_overage' => 20, 'expire_safe' => 20, 'expire_safe_days' => 30],
            'experience' => ['complaint_penalty' => 30, 'failed_task_penalty' => 10],
            'color' => ['green_min' => 70, 'yellow_min' => 40],
            'risk' => [
                'expire_high_days' => 30, 'expire_high_activity_below' => 40, 'expire_medium_days' => 60, 'activity_drop_ratio' => 0.5,
                'inactive_high_days' => 14, 'medium_activity_min' => 40, 'medium_activity_max' => 60,
            ],
            'potential' => ['quota_ratio' => 0.8, 'members_min' => 10, 'activity_min' => 60, 'medium_min_met' => 2],
        ];
    }

    /**
     * 校验并补全：$input 可以只给要改的项（嵌套或「a.b」扁平写法都行），其余取 $base（缺省 = defaults()）。
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $base
     * @return array<string, array<string, int|float>>
     */
    public static function normalize(array $input, ?array $base = null): array
    {
        $flatBase = self::flatten($base ?? self::defaults());
        $flatIn = self::flatten($input);
        $errors = [];
        foreach ($flatIn as $path => $_) {
            if (! isset(self::SCHEMA[$path])) {
                $errors[$path] = ['不认识的参数'];
            }
        }
        $out = [];
        foreach (self::SCHEMA as $path => [$label, , $min, $max, $step, $type]) {
            $v = array_key_exists($path, $flatIn) ? $flatIn[$path] : ($flatBase[$path] ?? null);
            if (is_string($v) && is_numeric(trim($v))) {
                $v = trim($v) + 0;
            }
            if (! is_int($v) && ! is_float($v)) {
                $errors[$path] = [$label.'：要填数字'];

                continue;
            }
            if (is_float($v) && ! is_finite($v)) {
                $errors[$path] = [$label.'：要填数字'];

                continue;
            }
            if ($type === 'int' && (float) $v !== floor((float) $v)) {
                $errors[$path] = [$label.'：要填整数'];

                continue;
            }
            if ($v < $min || $v > $max) {
                $errors[$path] = [sprintf('%s：要在 %s 到 %s 之间', $label, self::fmt($min), self::fmt($max))];

                continue;
            }
            $out[$path] = $type === 'int' ? (int) $v : round((float) $v, 4);
        }
        if ($errors === []) {
            $sum = $out['weights.A'] + $out['weights.U'] + $out['weights.B'] + $out['weights.P'] + $out['weights.E'];
            if (abs($sum - 1.0) > 0.001) {
                $errors['weights'] = [sprintf('五项权重之和要等于 1（现在是 %s）', self::fmt(round($sum, 4)))];
            }
            if ($out['pay.paid'] + $out['pay.no_overage'] + $out['pay.expire_safe'] !== 100) {
                $errors['pay'] = ['付费 P 三项得分之和要等于 100'];
            }
            if ($out['activity.low_min'] >= $out['activity.active_min']) {
                $errors['activity.low_min'] = ['「低活」下限要小于「活跃」下限'];
            }
            if ($out['color.yellow_min'] >= $out['color.green_min']) {
                $errors['color.yellow_min'] = ['黄色下限要小于绿色下限'];
            }
            if ($out['risk.expire_medium_days'] < $out['risk.expire_high_days']) {
                $errors['risk.expire_medium_days'] = ['中风险到期天数不能小于高风险的'];
            }
            if ($out['risk.medium_activity_min'] >= $out['risk.medium_activity_max']) {
                $errors['risk.medium_activity_min'] = ['中风险 A 区间下限要小于上限'];
            }
        }
        if ($errors !== []) {
            throw new CustopsException('VALIDATION_FAILED', '评分规则不合法：'.implode('、', array_keys($errors)), 422, ['errors' => $errors]);
        }

        return self::unflatten($out);
    }

    /**
     * 逐项对比（只列变了的项），给审核单与版本对比用。
     *
     * @return list<array{key: string, label: string, group: string, before: int|float|null, after: int|float|null}>
     */
    public static function diff(?array $before, array $after): array
    {
        $a = $before === null ? [] : self::flatten($before);
        $b = self::flatten($after);
        $items = [];
        foreach (self::SCHEMA as $path => [$label, $group]) {
            $x = $a[$path] ?? null;
            $y = $b[$path] ?? null;
            if ($x === null && $y === null) {
                continue;
            }
            if ($x === null || $y === null || abs((float) $x - (float) $y) > 1e-9) {
                $items[] = ['key' => $path, 'label' => $label, 'group' => $group, 'before' => $x, 'after' => $y];
            }
        }

        return $items;
    }

    /** 规则版本页用的参数说明 @return list<array<string, mixed>> */
    public static function schema(): array
    {
        $out = [];
        foreach (self::SCHEMA as $path => [$label, $group, $min, $max, $step, $type, $hint]) {
            $out[] = ['key' => $path, 'label' => $label, 'group' => $group, 'min' => $min, 'max' => $max, 'step' => $step, 'type' => $type, 'hint' => $hint];
        }

        return $out;
    }

    /** 取一个参数（扁平路径）；规则里缺的取缺省 */
    public static function get(array $rules, string $path): int|float
    {
        [$g, $k] = explode('.', $path, 2);
        $v = $rules[$g][$k] ?? null;
        if (is_int($v) || is_float($v)) {
            return $v;
        }

        return self::defaults()[$g][$k];
    }

    /** @return array<string, mixed> */
    public static function flatten(array $a): array
    {
        $out = [];
        foreach ($a as $g => $v) {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    $out[$g.'.'.$k] = $x;
                }
            } else {
                $out[(string) $g] = $v;   // 扁平写法 'a.b' => v，或未知的顶层键（校验时报错）
            }
        }

        return $out;
    }

    /** @param array<string, int|float> $flat */
    private static function unflatten(array $flat): array
    {
        $out = [];
        foreach ($flat as $path => $v) {
            [$g, $k] = explode('.', $path, 2);
            $out[$g][$k] = $v;
        }

        return $out;
    }

    private static function fmt(float|int $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
    }
}
