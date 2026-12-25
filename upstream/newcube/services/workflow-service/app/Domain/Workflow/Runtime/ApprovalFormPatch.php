<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 审批人改表单时的字段级合并。
 *
 * 审批人只被授权改节点上标为「可编辑」的那几个字段，所以不能拿他提交的整份数据覆盖快照：
 * 那样等于把授权范围放开到全表。这里只从来件里挑授权字段的值盖到已存数据上，
 * 其余一律保留原值，顺带产出变更明细供留痕。
 */
final class ApprovalFormPatch
{
    /**
     * @param  array<string, mixed>  $stored  实例里已存的 form_data
     * @param  array<string, mixed>  $incoming  审批人提交的 form_data
     * @param  list<string>  $editableFieldIds  该审批人被授权改的字段 id
     * @param  array<string, string>  $codes  字段 id → 存储 code
     * @param  array<string, string>  $subforms  字段 id → 所属子表字段 id
     * @return array{data: array<string, mixed>, changes: list<array<string, mixed>>}
     */
    public function apply(
        array $stored,
        array $incoming,
        array $editableFieldIds,
        array $codes,
        array $subforms,
    ): array {
        $changes = [];
        // subforms 的值就是子表字段 id，据此认出「被授权的是整张子表」这种情况
        $subformIds = array_flip(array_values($subforms));

        foreach ($editableFieldIds as $fieldId) {
            $fieldId = trim((string) $fieldId);
            if ($fieldId === '') {
                continue;
            }

            if (isset($subforms[$fieldId])) {
                $this->patchColumn($stored, $incoming, $fieldId, $subforms[$fieldId], $codes, $changes);
            } else {
                $this->patchRoot($stored, $incoming, $fieldId, $codes, $subformIds, $changes);
            }
        }

        return ['data' => $stored, 'changes' => $changes];
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $incoming
     * @param  array<string, string>  $codes
     * @param  array<string, int>  $subformIds  子表字段 id 集合
     * @param  list<array<string, mixed>>  $changes
     */
    private function patchRoot(
        array &$stored,
        array $incoming,
        string $fieldId,
        array $codes,
        array $subformIds,
        array &$changes,
    ): void {
        $code = $this->codeOf($fieldId, $codes);
        $key = $this->presentKey($incoming, $fieldId, $code);
        if ($key === null) {
            return;
        }

        $after = $incoming[$key];
        $before = $stored[$code] ?? null;
        if ($this->same($before, $after)) {
            return;
        }

        $stored[$code] = $after;
        $changes[] = ['field_id' => $fieldId, 'code' => $code, 'before' => $before, 'after' => $after];

        // 子表整体被授权改时，两份子表数据要一起换掉，否则条件/审批人解析读到的还是旧行。
        // 不能只在 _subforms 已有这个键时才写：提交时子表是空的就没有这个键，
        // 而「空子表被审批人加了几行」恰恰是最需要同步的情况。
        if (is_array($after) && (isset($subformIds[$fieldId]) || isset($stored['_subforms'][$fieldId]))) {
            $stored['_subforms'][$fieldId] = array_values(array_filter($after, 'is_array'));
        }
    }

    /**
     * 子表列：按行下标逐行替换该列的值。
     *
     * 行数以已存数据为准——审批人只被授权改列值，增删行不在授权范围内。
     * 子表数据在根键（子表 code）和 _subforms（子表字段 id）各存一份，两份都要改。
     *
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $incoming
     * @param  array<string, string>  $codes
     * @param  list<array<string, mixed>>  $changes
     */
    private function patchColumn(
        array &$stored,
        array $incoming,
        string $fieldId,
        string $subformId,
        array $codes,
        array &$changes,
    ): void {
        $code = $this->codeOf($fieldId, $codes);
        $subformCode = $this->codeOf($subformId, $codes);

        $newRows = $this->rowsOf($incoming, $subformId, $subformCode);
        if ($newRows === []) {
            return;
        }

        $values = [];
        foreach ($newRows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $rowKey = $this->presentKey($row, $fieldId, $code);
            if ($rowKey !== null) {
                $values[(int) $index] = $row[$rowKey];
            }
        }

        $recorded = false;
        foreach ([$stored['_subforms'][$subformId] ?? null, $stored[$subformCode] ?? null] as $slot => $rows) {
            if (! is_array($rows)) {
                continue;
            }

            foreach ($rows as $index => $row) {
                $index = (int) $index;
                if (! is_array($row) || ! array_key_exists($index, $values)) {
                    continue;
                }

                $before = $row[$code] ?? null;
                if ($this->same($before, $values[$index])) {
                    continue;
                }

                $row[$code] = $values[$index];
                $rows[$index] = $row;

                // 两份子表指向同一处改动，只按先命中的那份留痕
                if (! $recorded) {
                    $changes[] = [
                        'field_id' => $fieldId,
                        'code' => $code,
                        'subform_id' => $subformId,
                        'row' => $index,
                        'before' => $before,
                        'after' => $values[$index],
                    ];
                }
            }

            if ($slot === 0) {
                $stored['_subforms'][$subformId] = $rows;
            } else {
                $stored[$subformCode] = $rows;
            }
            $recorded = true;
        }
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @return list<mixed>
     */
    private function rowsOf(array $incoming, string $subformId, string $subformCode): array
    {
        foreach ([$incoming['_subforms'][$subformId] ?? null, $incoming[$subformCode] ?? null] as $rows) {
            if (is_array($rows) && $rows !== []) {
                return array_values($rows);
            }
        }

        return [];
    }

    /**
     * 来件的键可能是 code，也可能是字段 id（外部直接拼的数据），两种都认。
     *
     * @param  array<string, mixed>  $source
     */
    private function presentKey(array $source, string $fieldId, string $code): ?string
    {
        foreach ([$code, $fieldId] as $key) {
            if ($key !== '' && array_key_exists($key, $source)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $codes
     */
    private function codeOf(string $fieldId, array $codes): string
    {
        $code = trim((string) ($codes[$fieldId] ?? ''));

        return $code !== '' ? $code : $fieldId;
    }

    private function same(mixed $before, mixed $after): bool
    {
        return json_encode($before, JSON_UNESCAPED_UNICODE) === json_encode($after, JSON_UNESCAPED_UNICODE);
    }
}
