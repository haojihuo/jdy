<?php

namespace App\Jdy2History;

/**
 * jdy2 overlay 新增文件（第四波 Z3）：算「改了什么」。纯函数，不碰库，单测直接测它。
 *
 * 主表：按字段 code 比较改前 / 改后的原始值，得到 [{code, label, type, before, after}]。
 *   - 「空」都算一样：null、''、[]、只有空白的字符串；
 *   - 数字按数值比（老数据里 "12" 和新写入的 12 不算变化）；
 *   - 关联数组按键排序后比（键顺序不同不算变化）；
 *   - 附件 / 图片只记文件名和数量；
 *   - 单个值序列化后超过上限就截断，标 before_truncated / after_truncated；
 *   - 以 _ 开头的键是元数据（上游保留前缀），不比。
 * 子表：每张子表记新增 / 删除 / 修改了几行，并尽量记行内单元格变化（第几行、哪一列、改前、改后）。
 *   行先按行文档 id 配对（单行增改删接口 id 不变）；配不上的再按顺序配对（整表替换时上游会删掉重插，id 全换）；
 *   剩下的算新增 / 删除。
 */
final class HistoryDiffer
{
    public const UPLOAD_TYPES = ['attachment', 'image_upload'];

    /** @var array<string, array{label: string, type: string}> */
    private array $byCode = [];

    /** @var array<string, array{label: string, code: string}> */
    private array $byId = [];

    public function __construct(
        array $fieldSchema,
        private readonly int $maxValueChars = 2000,
        private readonly int $maxCellChanges = 200,
    ) {
        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }
            $code = trim((string) ($field['code'] ?? ''));
            $id = trim((string) ($field['id'] ?? ''));
            $label = trim((string) ($field['label'] ?? ($field['title'] ?? '')));
            $type = trim((string) ($field['type'] ?? ''));
            if ($code !== '' && ! isset($this->byCode[$code])) {
                $this->byCode[$code] = ['label' => $label !== '' ? $label : $code, 'type' => $type];
            }
            if ($id !== '' && ! isset($this->byId[$id])) {
                $this->byId[$id] = ['label' => $label !== '' ? $label : ($code !== '' ? $code : $id), 'code' => $code];
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $before  null = 新增前不存在
     * @param  array<string, mixed>|null  $after   null = 删除后不存在
     * @return list<array<string, mixed>>
     */
    public function rootChanges(?array $before, ?array $after): array
    {
        $before ??= [];
        $after ??= [];
        $codes = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
        $out = [];
        foreach ($codes as $code) {
            $code = (string) $code;
            if ($code === '' || str_starts_with($code, '_')) {
                continue;
            }
            $b = $before[$code] ?? null;
            $a = $after[$code] ?? null;
            if ($this->same($b, $a)) {
                continue;
            }
            $meta = $this->byCode[$code] ?? ['label' => $code, 'type' => ''];
            $out[] = $this->changeEntry($code, $meta['label'], $meta['type'], $b, $a);
        }

        return $out;
    }

    /**
     * @param  array<string, list<array{id?: string, values: array<string, mixed>}>>|null  $before  子表字段 id => 行
     * @param  array<string, list<array{id?: string, values: array<string, mixed>}>>|null  $after
     * @return list<array<string, mixed>>  每张有变化的子表一项
     */
    public function subformChanges(?array $before, ?array $after): array
    {
        $before ??= [];
        $after ??= [];
        $ids = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
        $out = [];
        $budget = $this->maxCellChanges;
        foreach ($ids as $sfId) {
            $sfId = (string) $sfId;
            $b = array_values($before[$sfId] ?? []);
            $a = array_values($after[$sfId] ?? []);
            [$pairs, $removed, $added] = $this->pairRows($b, $a);

            $modified = 0;
            $cells = [];
            $cellsOmitted = 0;
            foreach ($pairs as [$bi, $ai]) {
                $diff = $this->rootChanges($b[$bi]['values'] ?? [], $a[$ai]['values'] ?? []);
                if ($diff === []) {
                    continue;
                }
                $modified++;
                foreach ($diff as $d) {
                    if ($budget <= 0) {
                        $cellsOmitted++;

                        continue;
                    }
                    $budget--;
                    $cells[] = ['row' => $ai + 1] + $d;
                }
            }
            $addedRows = [];
            foreach ($added as $ai) {
                $addedRows[] = $ai + 1;
            }
            $removedRows = [];
            foreach ($removed as $bi) {
                $removedRows[] = $bi + 1;
            }
            if ($modified === 0 && $addedRows === [] && $removedRows === []) {
                continue;
            }
            $meta = $this->byId[$sfId] ?? ['label' => $sfId, 'code' => ''];
            $out[] = [
                'subform_id' => $sfId,
                'code' => $meta['code'],
                'label' => $meta['label'],
                'rows_before' => count($b),
                'rows_after' => count($a),
                'added' => count($addedRows),
                'removed' => count($removedRows),
                'modified' => $modified,
                'added_rows' => array_slice($addedRows, 0, 50),
                'removed_rows' => array_slice($removedRows, 0, 50),
                'cells' => $cells,
                'cells_omitted' => $cellsOmitted,
            ];
        }

        return $out;
    }

    /**
     * 只有行数（行太多没逐行读）时的摘要。
     *
     * @param  array<string, int>  $before  子表字段 id => 行数
     * @param  array<string, int>  $after
     * @return list<array<string, mixed>>
     */
    public function subformCountChanges(array $before, array $after): array
    {
        $out = [];
        foreach (array_values(array_unique(array_merge(array_keys($before), array_keys($after)))) as $sfId) {
            $sfId = (string) $sfId;
            $b = (int) ($before[$sfId] ?? 0);
            $a = (int) ($after[$sfId] ?? 0);
            if ($a === $b) {
                continue;
            }
            $meta = $this->byId[$sfId] ?? ['label' => $sfId, 'code' => ''];
            $out[] = [
                'subform_id' => $sfId,
                'code' => $meta['code'],
                'label' => $meta['label'],
                'rows_before' => $b,
                'rows_after' => $a,
                'added' => max(0, $a - $b),
                'removed' => max(0, $b - $a),
                'modified' => 0,
                'added_rows' => [],
                'removed_rows' => [],
                'cells' => [],
                'cells_omitted' => 0,
                'counts_only' => true,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{id?: string, values: array<string, mixed>}>  $b
     * @param  list<array{id?: string, values: array<string, mixed>}>  $a
     * @return array{0: list<array{0: int, 1: int}>, 1: list<int>, 2: list<int>}  配对、只在改前的、只在改后的
     */
    private function pairRows(array $b, array $a): array
    {
        $pairs = [];
        $usedB = [];
        $usedA = [];
        $aById = [];
        foreach ($a as $i => $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id !== '') {
                $aById[$id] = $i;
            }
        }
        foreach ($b as $i => $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id !== '' && isset($aById[$id]) && ! isset($usedA[$aById[$id]])) {
                $pairs[] = [$i, $aById[$id]];
                $usedB[$i] = true;
                $usedA[$aById[$id]] = true;
            }
        }
        $restB = array_values(array_filter(array_keys($b), static fn (int $i): bool => ! isset($usedB[$i])));
        $restA = array_values(array_filter(array_keys($a), static fn (int $i): bool => ! isset($usedA[$i])));
        $n = min(count($restB), count($restA));
        for ($k = 0; $k < $n; $k++) {
            $pairs[] = [$restB[$k], $restA[$k]];
        }

        return [$pairs, array_slice($restB, $n), array_slice($restA, $n)];
    }

    /** @return array<string, mixed> */
    private function changeEntry(string $code, string $label, string $type, mixed $before, mixed $after): array
    {
        [$b, $bt] = $this->storable($type, $before);
        [$a, $at] = $this->storable($type, $after);
        $entry = ['code' => $code, 'label' => $label, 'type' => $type, 'before' => $b, 'after' => $a];
        if ($bt) {
            $entry['before_truncated'] = true;
        }
        if ($at) {
            $entry['after_truncated'] = true;
        }

        return $entry;
    }

    /** @return array{0: mixed, 1: bool} 存进历史的值、是否截断了 */
    public function storable(string $type, mixed $value): array
    {
        if ($this->isEmpty($value)) {
            return [null, false];
        }
        if (in_array($type, self::UPLOAD_TYPES, true) || $this->looksLikeFileList($value)) {
            return [$this->fileSummary($value), false];
        }
        $json = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (! is_string($json)) {
            return [null, false];
        }
        if (mb_strlen($json) > $this->maxValueChars) {
            return [mb_substr($json, 0, $this->maxValueChars), true];
        }

        return [$value, false];
    }

    /** @return array{files: int, names: list<string>} */
    private function fileSummary(mixed $value): array
    {
        $items = is_array($value) ? (array_is_list($value) ? $value : [$value]) : [$value];
        $names = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $name = (string) ($item['name'] ?? $item['fileName'] ?? $item['file_name'] ?? $item['originalName'] ?? '');
            } else {
                $name = is_scalar($item) ? (string) $item : '';
                // 只是一个地址时只留文件名，不留整条链接
                $name = $name !== '' ? basename((string) parse_url($name, PHP_URL_PATH)) : '';
            }
            $names[] = mb_substr($name !== '' ? $name : '未命名文件', 0, 120);
        }

        return ['files' => count($items), 'names' => array_slice($names, 0, 20)];
    }

    private function looksLikeFileList(mixed $value): bool
    {
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (! is_array($item) || ! isset($item['name']) || ! (isset($item['url']) || isset($item['file_id']) || isset($item['fileId']))) {
                return false;
            }
        }

        return true;
    }

    public function same(mixed $a, mixed $b): bool
    {
        if ($this->isEmpty($a) && $this->isEmpty($b)) {
            return true;
        }
        if ($this->isEmpty($a) || $this->isEmpty($b)) {
            return false;
        }
        if (is_scalar($a) && is_scalar($b)) {
            if (is_bool($a) || is_bool($b)) {
                return $a === $b;
            }
            if (is_numeric($a) && is_numeric($b)) {
                return (float) $a === (float) $b;
            }

            return trim((string) $a) === trim((string) $b);
        }

        return $this->canonical($a) === $this->canonical($b);
    }

    public function isEmpty(mixed $v): bool
    {
        return $v === null || $v === [] || (is_string($v) && trim($v) === '');
    }

    private function canonical(mixed $v): string
    {
        return (string) json_encode($this->sortKeys($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private function sortKeys(mixed $v): mixed
    {
        if (is_object($v)) {
            $v = (array) $v;
        }
        if (! is_array($v)) {
            return is_numeric($v) && ! is_string($v) ? (float) $v : $v;
        }
        if (! array_is_list($v)) {
            ksort($v);
        }
        foreach ($v as $k => $item) {
            $v[$k] = $this->sortKeys($item);
        }

        return $v;
    }
}
