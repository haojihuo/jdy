<?php

namespace App\Domain\Generation\Artifacts\Dashboard;

use App\Domain\Generation\Artifacts\WidgetCursor;

/**
 * 按组件顺序把看板摆进 60 列栅格。
 *
 * 位置不让模型直接写坐标：模型算不清 60 列里谁压着谁，写错一个 y 两张图就叠在一起。它（和对话里的用户）
 * 只说「排第几、占多宽、多高」，坐标在这里一次性算出来。每次改动后整块看板重排一遍，所以「挪到最上面」
 * 「这张图放大一点」都是改顺序和尺寸，结果永远不重叠。
 *
 * 一行装不下就换行；行内组件之间留 1 列、行与行之间留 2 行（和 WidgetCursor 同一套缝隙）。
 * 行里有图表时把这一行撑满（两边顶到画布边缘）；只有指标卡 / 筛选时按各自宽度靠左排，不拉成横幅。
 */
final class DashboardLayout
{
    public const COLUMNS = 60;

    /** 每种组件不说尺寸时的默认宽高（宽按 60 列计，高按 10px 一行计） */
    public const DEFAULT_SIZE = [
        'metric' => [15, 12],
        'bar' => [30, 32],
        'line' => [30, 32],
        'pie' => [20, 32],
        'ranking' => [20, 32],
        'progress' => [20, 24],
        'table' => [60, 36],
        'text' => [60, 5],
        'filter' => [15, 8],
    ];

    /** 宽度说法 → 列数 */
    public const WIDTHS = ['1/4' => 15, '1/3' => 20, '1/2' => 30, '2/3' => 40, '3/4' => 45, 'full' => 60];

    /** 高度说法 → 行数（图表类） */
    public const HEIGHTS = ['s' => 24, 'm' => 32, 'l' => 42, 'xl' => 52];

    /** 平台每种组件的最小尺寸（widget-registry.ts minSize） */
    private const MIN_SIZE = [
        'metric' => [10, 10],
        'text' => [10, 4],
        'filter' => [10, 8],
    ];

    /** 这一行只有这几种时不撑满 */
    private const COMPACT = ['metric', 'filter'];

    /**
     * 解析一个组件的尺寸说法。
     *
     * @param  mixed  $width  '1/2' / 'full' / 列数
     * @param  mixed  $height  's|m|l|xl' / 行数
     * @return array{w: int, h: int}
     */
    public static function size(string $kind, mixed $width = null, mixed $height = null): array
    {
        [$w, $h] = self::DEFAULT_SIZE[$kind] ?? [30, 32];
        [$minW, $minH] = self::MIN_SIZE[$kind] ?? [12, 16];

        if (is_string($width) && isset(self::WIDTHS[trim($width)])) {
            $w = self::WIDTHS[trim($width)];
        } elseif (is_numeric($width) && (int) $width > 0) {
            $w = (int) $width;
        }

        if (is_string($height) && isset(self::HEIGHTS[strtolower(trim($height))])) {
            $h = in_array($kind, ['metric', 'text', 'filter'], true)
                ? (int) round($h * self::HEIGHTS[strtolower(trim($height))] / self::HEIGHTS['m'])
                : self::HEIGHTS[strtolower(trim($height))];
        } elseif (is_numeric($height) && (int) $height > 0) {
            $h = (int) $height;
        }

        return ['w' => max($minW, min(self::COLUMNS, $w)), 'h' => max($minH, min(80, $h))];
    }

    /**
     * 按顺序重排整块看板。组件上的 size（{w, h}）是用户 / 模型要的宽高；没有就按 position 里原来的宽高，
     * 再没有就按种类默认。
     *
     * @param  list<array<string, mixed>>  $widgets
     * @return list<array<string, mixed>>
     */
    public static function pack(array $widgets): array
    {
        $rows = [];
        $row = [];
        $used = 0;

        foreach (array_values($widgets) as $i => $widget) {
            $kind = (string) ($widget['kind'] ?? '');
            $size = self::wanted($widget, $kind);

            // 一行装不下、或者要整行的（文字分区标题、明细表）：先收掉这一行
            if ($row !== [] && ($used + $size['w'] > self::COLUMNS || $size['w'] >= self::COLUMNS)) {
                $rows[] = $row;
                $row = [];
                $used = 0;
            }

            $row[] = ['index' => $i, 'kind' => $kind] + $size;
            $used += $size['w'];

            if ($used >= self::COLUMNS) {
                $rows[] = $row;
                $row = [];
                $used = 0;
            }
        }

        if ($row !== []) {
            $rows[] = $row;
        }

        $out = array_values($widgets);
        $y = 0;

        foreach ($rows as $items) {
            $count = count($items);
            $nominal = array_sum(array_column($items, 'w'));
            $compact = array_diff(array_column($items, 'kind'), self::COMPACT) === [];
            $total = $compact ? min(self::COLUMNS, $nominal) : self::COLUMNS;
            $usable = $total - WidgetCursor::COLUMN_GAP * ($count - 1);
            $widths = [];
            $sum = 0;

            foreach ($items as $item) {
                $w = intdiv($usable * $item['w'], max(1, $nominal));
                $widths[] = $w;
                $sum += $w;
            }

            for ($k = 0; $sum < $usable; $k = ($k + 1) % $count) {
                $widths[$k]++;
                $sum++;
            }

            $x = 0;
            $tallest = 0;

            foreach ($items as $k => $item) {
                $out[$item['index']]['size'] = ['w' => $item['w'], 'h' => $item['h']];
                $out[$item['index']]['position'] = ['x' => $x, 'y' => $y, 'w' => $widths[$k], 'h' => $item['h']];
                $x += $widths[$k] + WidgetCursor::COLUMN_GAP;
                $tallest = max($tallest, $item['h']);
            }

            $y += $tallest + WidgetCursor::ROW_GAP;
        }

        return $out;
    }

    /** @return array{w: int, h: int} */
    private static function wanted(array $widget, string $kind): array
    {
        $size = is_array($widget['size'] ?? null) ? $widget['size'] : null;

        if ($size !== null && (int) ($size['w'] ?? 0) > 0) {
            return self::size($kind, (int) $size['w'], (int) ($size['h'] ?? 0) ?: null);
        }

        // 老看板（W1 之前生成的）只有坐标：按原来的宽高排，改一张图不让别的图跟着变样
        $position = is_array($widget['position'] ?? null) ? $widget['position'] : null;

        if ($position !== null && (int) ($position['w'] ?? 0) > 0) {
            return self::size($kind, (int) $position['w'], (int) ($position['h'] ?? 0) ?: null);
        }

        return self::size($kind);
    }
}
