<?php

namespace App\Support;

use App\Domain\PrintTemplate\Exceptions\InvalidTemplateDataException;

/**
 * jdy2 审计修复 Z-086（overlay 新增文件）：打印渲染的规模上限，由 TemplateRenderService 上的三处锚点调用。
 *
 * 上游渲染时对模板和数据的大小都不设限：合并单元格按「行跨度 × 列跨度」双重循环、多子表联接是笛卡尔积，
 * 一个请求就能把 print-service 的 CPU 和内存吃光。导出接口接受请求体里的临时模板，所以保存时校验不够，
 * 必须在渲染入口判。超限抛 InvalidTemplateDataException（上游已有的 422 渲染）。
 *
 * 上限来自 config('jdy2_print.*')（Jdy2PrintGuardServiceProvider 从 .env 读）；Provider 没注册时用这里的缺省值。
 */
final class Jdy2PrintLimits
{
    /** 本次渲染已累计的合并面积（每次 render() 入口清零） */
    private static int $mergeArea = 0;

    /**
     * render() 入口：模板的行列数、合并数量，实例数据里每个子表的行数。
     *
     * @param  array<mixed>  $templateData
     * @param  array<mixed>  $instanceData
     */
    public static function assertTemplateAndInstance(array $templateData, array $instanceData): void
    {
        self::$mergeArea = 0;
        $maxRows = (int) config('jdy2_print.max_rows', 2000);
        $maxCols = (int) config('jdy2_print.max_cols', 200);

        $cells = $templateData['cells'] ?? [];
        if (is_array($cells)) {
            if (count($cells) > $maxRows) {
                throw new InvalidTemplateDataException("模板行数超过上限（{$maxRows} 行）");
            }
            foreach ($cells as $row) {
                if (is_array($row) && count($row) > $maxCols) {
                    throw new InvalidTemplateDataException("模板列数超过上限（{$maxCols} 列）");
                }
            }
        }
        foreach (['rowHeights' => $maxRows, 'colWidths' => $maxCols] as $key => $max) {
            if (is_array($templateData[$key] ?? null) && count($templateData[$key]) > $max) {
                throw new InvalidTemplateDataException('模板行列数超过上限');
            }
        }

        $maxMerges = (int) config('jdy2_print.max_merges', 5000);
        if (is_array($templateData['merges'] ?? null) && count($templateData['merges']) > $maxMerges) {
            throw new InvalidTemplateDataException("模板合并单元格数量超过上限（{$maxMerges} 个）");
        }
        if (is_array($templateData['subformRegions'] ?? null) && count($templateData['subformRegions']) > 50) {
            throw new InvalidTemplateDataException('模板子表区域数量超过上限（50 个）');
        }

        $maxSubformRows = (int) config('jdy2_print.max_subform_rows', 5000);
        $subformValues = $instanceData['subform_values'] ?? [];
        if (is_array($subformValues)) {
            foreach ($subformValues as $rows) {
                if (is_array($rows) && count($rows) > $maxSubformRows) {
                    throw new InvalidTemplateDataException("子表行数超过打印上限（{$maxSubformRows} 行），请缩小范围后再打印");
                }
            }
        }
    }

    /**
     * buildMergeMap() 的循环里：单个合并区域的跨度、一次渲染里所有合并区域的总面积都要有上限
     * （上游对每个合并区域按「行跨度 × 列跨度」逐格循环）。
     * 子表展开后行数会变多，所以行跨度按「模板行数上限 + 子表行数上限」放宽。
     * r2 < r1 这类写反的区域上游本来就什么都不做，这里也不管。
     *
     * @param  array{r1: int, c1: int, r2: int, c2: int}  $merge
     */
    public static function assertMergeSpan(array $merge): void
    {
        $maxRowSpan = (int) config('jdy2_print.max_rows', 2000) + (int) config('jdy2_print.max_subform_rows', 5000);
        $maxColSpan = (int) config('jdy2_print.max_cols', 200);
        $rows = (int) ($merge['r2'] ?? 0) - (int) ($merge['r1'] ?? 0) + 1;
        $cols = (int) ($merge['c2'] ?? 0) - (int) ($merge['c1'] ?? 0) + 1;
        if ($rows <= 0 || $cols <= 0) {
            return;
        }
        if ($rows > $maxRowSpan || $cols > $maxColSpan) {
            throw new InvalidTemplateDataException('模板合并单元格的范围超过上限');
        }
        self::$mergeArea += $rows * $cols;
        // 合并区域互不重叠时总面积不会超过整张表；给两倍余量
        if (self::$mergeArea > 2 * $maxRowSpan * $maxColSpan) {
            throw new InvalidTemplateDataException('模板合并单元格的总范围超过上限');
        }
    }

    /** joinRecords() 里每联接一张子表后、每产出一行后：笛卡尔积展开的组合数和总行数不能无限涨。 */
    public static function assertJoinSize(int $combinations): void
    {
        $max = (int) config('jdy2_print.max_join_rows', 50000);
        if ($combinations > $max) {
            throw new InvalidTemplateDataException("多子表联接后的行数超过打印上限（{$max} 行），请给子表加上关联条件或缩小范围");
        }
    }
}
