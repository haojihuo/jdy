<?php

namespace App\Domain\CubeBuild\Plan;

/**
 * 要几秒、花多少点。都是估计，宁可说多一点。
 *
 * 秒数按动作算（设计稿 P1 的动作时间）：鼠标移动和打字随档位变快，等服务器的时间不变。
 */
final class Estimator
{
    /** 动作 => [鼠标秒数, 等服务器秒数] */
    private const COST = [
        'tree.addGroup' => [2.0, 1.0], 'tree.newForm' => [1.6, 1.2], 'tree.openForm' => [0.8, 1.0], 'form.rename' => [1.0, 0.5], 'form.save' => [1.0, 1.5],
        'field.add' => [1.4, 0.0], 'field.setLabel' => [0.8, 0.0], 'field.setSwitch' => [0.5, 0.0], 'field.setSpan' => [0.5, 0.0], 'field.setOptions' => [2.2, 0.0],
        'field.setSource' => [2.4, 0.6], 'field.setFillRules' => [2.5, 0.0], 'field.setFormula' => [1.8, 0.0],
        'approval.open' => [1.5, 1.5], 'approval.add_node' => [1.6, 0.0], 'approval.set_approver' => [2.0, 0.0], 'approval.add_condition' => [2.2, 0.0],
        'approval.set_branch' => [2.4, 0.0], 'approval.save_draft' => [0.8, 1.5], 'approval.verify' => [0.0, 0.8],
    ];

    private const PACE = ['slow' => 1.0, 'normal' => 0.26, 'fast' => 0.045];

    private const SPEED = ['slow' => 1 / 0.6, 'normal' => 1.0, 'fast' => 1 / 2.5];

    /** 慢放的那张只细演前面一段，后面自动转标准 */
    private const SLOW_STEPS = 24;

    /** 还没画的表单按平均大小估 */
    public const TYPICAL_FIELDS = 27;

    /** @param list<array{pace: string, steps: list<array<string, mixed>>}> $batches  @return array{slow: int, normal: int, fast: int} */
    public static function seconds(array $batches): array
    {
        $mouse = 0.0;
        $wait = 0.0;
        foreach ($batches as $batch) {
            foreach ($batch['steps'] as $i => $step) {
                [$m, $w] = self::COST[$step['action']] ?? [0.8, 0.0];
                $mouse += $m * self::PACE[$batch['pace'] === 'slow' && $i >= self::SLOW_STEPS ? 'normal' : $batch['pace']];
                $wait += $w;
            }
        }

        return array_map(static fn (float $k): int => (int) ceil($mouse * $k + $wait), self::SPEED);
    }

    /** 还没画的表单，先按平均大小放一批假步骤来估时间 @return list<array<string, mixed>> */
    public static function typical(): array
    {
        $steps = [['action' => 'tree.newForm'], ['action' => 'form.rename']];
        for ($i = 0; $i < self::TYPICAL_FIELDS; $i++) {
            array_push($steps, ['action' => 'field.add'], ['action' => 'field.setLabel'], ['action' => 'field.setSwitch']);
            if ($i % 5 === 0) {
                $steps[] = ['action' => 'field.setOptions'];
            }
        }
        $steps[] = ['action' => 'form.save'];

        return $steps;
    }

    /**
     * 只有画图纸花点数，鼠标搭不花。
     *
     * @return array{min: int, max: int}
     */
    public static function points(int $toDraw, int $total, float $perForm): array
    {
        if ($toDraw === 0 || $total === 0) {
            return ['min' => 0, 'max' => 0];
        }
        $min = (int) floor($toDraw * $perForm * 0.9);

        return ['min' => $min, 'max' => max($min, (int) ceil(1.1 * (32 + 6.75 * $total) * $toDraw / $total))];
    }
}
