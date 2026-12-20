<?php

namespace App\Domain\Generation\Artifacts;

/**
 * 仪表盘栅格排版游标。
 *
 * 组件坐标是绝对的（x/y/w/h），生成时没有画布可以量，只能自己按顺序摊开。
 * 一次摆一整行：这一行有几个组件就把宽度平分几份，组件之间留一列、行与行
 * 之间留两行当缝隙。平台栅格的 gap 只有 1px，不自己留缝组件会贴在一起，
 * 边框叠成双线，看起来像一张没切开的表。
 *
 * 平分不尽的余数给前面的组件：60 列摆 4 个就是 15/14/14/14，差一列（约 20px）
 * 肉眼看不出来，但两边能顶到画布边缘，比右边空一列整齐得多。
 */
class WidgetCursor
{
    /** 同一行相邻组件之间空几列 */
    public const COLUMN_GAP = 1;

    /** 相邻两行之间空几行（行高 10px，两行就是 20px） */
    public const ROW_GAP = 2;

    private int $y = 0;

    public function __construct(private readonly int $columns) {}

    /**
     * 摆一行，返回每个组件的坐标，行内等宽。
     *
     * $slots 是这一行按几格来分：指标卡不满 4 张时也按 4 格算、靠左摆，
     * 一张卡拉到整行宽变成一条横幅，比右边空着难看得多。图表不传，有几张分几份。
     *
     * @return array<int, array{x: int, y: int, w: int, h: int}>
     */
    public function row(int $count, int $h, ?int $slots = null): array
    {
        if ($count <= 0) {
            return [];
        }

        $slots = max($count, $slots ?? $count);
        $usable = $this->columns - self::COLUMN_GAP * ($slots - 1);
        $base = intdiv($usable, $slots);
        $extra = $usable % $slots;

        $positions = [];
        $x = 0;

        for ($i = 0; $i < $count; $i++) {
            $w = $base + ($i < $extra ? 1 : 0);
            $positions[] = ['x' => $x, 'y' => $this->y, 'w' => $w, 'h' => $h];
            $x += $w + self::COLUMN_GAP;
        }

        $this->y += $h + self::ROW_GAP;

        return $positions;
    }

    /**
     * 把 n 个同类组件按每行最多 perRow 个分成几行，行与行之间尽量一样多。
     *
     * 5 张指标卡摆成 3+2 而不是 4+1：最后一行孤零零一张卡拉到全宽，比例很怪。
     *
     * @return array<int, int> 每行几个
     */
    public static function splitRows(int $count, int $perRow): array
    {
        if ($count <= 0) {
            return [];
        }

        $rows = (int) ceil($count / max(1, $perRow));
        $base = intdiv($count, $rows);
        $extra = $count % $rows;

        $out = [];

        for ($i = 0; $i < $rows; $i++) {
            $out[] = $base + ($i < $extra ? 1 : 0);
        }

        return $out;
    }
}
