<?php

namespace App\Services\Flow;

use Illuminate\Support\Str;

/**
 * 输出预览列名（多为 field_name / 中文）与物理表列名的稳定映射，供建表与 INSERT 共用。
 */
final class OutputPhysicalColumnNaming
{
    /** @var list<string> */
    private const RESERVED = ['id', 'df_created_at', 'df_row'];

    /**
     * 按 output_visible_fields 顺序生成不重复物理列名（与 OutputResultTableProvisioner 建表一致）。
     *
     * @param  list<string>  $labels
     * @return list<string>
     */
    public function orderedUniquePhysicalColumns(array $labels): array
    {
        $labelToPhysical = $this->labelToPhysicalMap($labels);
        $ordered = [];
        $seen = [];
        foreach ($labels as $raw) {
            $k = (string) $raw;
            if ($k === '' || !isset($labelToPhysical[$k])) {
                continue;
            }
            $p = $labelToPhysical[$k];
            if (isset($seen[$p])) {
                continue;
            }
            $seen[$p] = true;
            $ordered[] = $p;
        }

        return array_slice($ordered, 0, 80);
    }

    /**
     * 与 {@see orderedUniquePhysicalColumns} 顺序一致的业务展示名（同一物理列取首次出现的 label），
     * 用于 `df_result_table_fields.field_name`，便于仪表盘/图表与物理列 `c_0` 等对照。
     *
     * @param  list<string>  $labels  与建表时传入的可见列/推导列（业务侧列名）一致
     * @param  list<string>  $physicalOrdered  {@see orderedUniquePhysicalColumns} 的返回值
     * @return list<string>
     */
    public function displayLabelsAlignedToPhysicalOrder(array $labels, array $physicalOrdered): array
    {
        $labelToPhysical = $this->labelToPhysicalMap($labels);
        $physicalToDisplay = [];
        foreach ($labels as $raw) {
            $label = (string) $raw;
            if ($label === '' || !isset($labelToPhysical[$label])) {
                continue;
            }
            $p = $labelToPhysical[$label];
            if (!isset($physicalToDisplay[$p])) {
                $physicalToDisplay[$p] = Str::limit($label, 128, '');
            }
        }
        $out = [];
        foreach ($physicalOrdered as $p) {
            $out[] = $physicalToDisplay[$p] ?? $p;
        }

        return $out;
    }

    /**
     * 每个出现位置分配一个互不重复的物理列名（相同中文 label 也会得到 c_0、c_1…）。
     * 建表 / finalize 必须用这个，不能用 {@see labelToPhysicalMap}（后者同名只留一条）。
     *
     * @param  list<string>  $labels
     * @return list<string>
     */
    public function uniquePhysicalNames(array $labels): array
    {
        $usedPhysical = [];
        $autoIdx = 0;
        $out = [];
        foreach ($labels as $raw) {
            $label = trim((string) $raw);
            $seed = $label !== '' ? $label : 'col';
            $p = $this->allocatePhysicalName($seed, $usedPhysical, $autoIdx);
            $usedPhysical[$p] = true;
            $out[] = $p;
        }

        return $out;
    }

    /**
     * @param  list<string>  $labels
     * @return array<string, string> 原始列名（预览里的 key）=> 物理列名
     */
    public function labelToPhysicalMap(array $labels): array
    {
        $map = [];
        $usedPhysical = [];
        $autoIdx = 0;
        foreach ($labels as $raw) {
            $label = (string) $raw;
            if ($label === '' || isset($map[$label])) {
                continue;
            }
            $p = $this->allocatePhysicalName($label, $usedPhysical, $autoIdx);
            $map[$label] = $p;
            $usedPhysical[$p] = true;
        }

        return $map;
    }

    /**
     * @param  array<string, true>  $usedPhysical
     */
    public function allocatePhysicalName(string $label, array &$usedPhysical, int &$autoIdx): string
    {
        $s = strtolower(preg_replace('/[^a-zA-Z0-9_]+/', '_', $label));
        $s = trim(preg_replace('/_+/', '_', $s), '_');
        if ($s === '' || strlen($s) > 63) {
            do {
                $candidate = 'c_' . $autoIdx++;
            } while (isset($usedPhysical[$candidate]) || $this->isBlocked($candidate));
            return Str::limit($candidate, 63, '');
        }
        if ($this->isBlocked($s)) {
            $s = 'c_' . $s;
        }
        $base = $s;
        $n = 2;
        while (isset($usedPhysical[$s]) || $this->isBlocked($s)) {
            $suffix = '_' . $n++;
            $s = Str::limit($base, 63 - strlen($suffix), '') . $suffix;
        }

        return $s;
    }

    private function isBlocked(string $s): bool
    {
        return in_array($s, self::RESERVED, true);
    }
}
