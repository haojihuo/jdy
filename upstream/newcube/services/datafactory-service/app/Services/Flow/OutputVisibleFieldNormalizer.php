<?php

namespace App\Services\Flow;

/**
 * Intersect a nonempty output selection with upstream columns.
 * null stays unconfigured. Explicit [] stays empty.
 * none_matched must not be stored as [] or it is treated as all columns.
 */
final class OutputVisibleFieldNormalizer
{
    public const NONE_MATCHED_MESSAGE = '输出字段无法从上游推导，请检查输入/关联/合并/分组/清洗/筛选与输出可见列';

    /**
     * @param  list<string>  $upstream
     * @return array{status: 'unchanged'|'explicit_empty'|'kept'|'none_matched', columns: list<string>}
     */
    public static function normalize(mixed $saved, array $upstream): array
    {
        if (! is_array($saved)) {
            return ['status' => 'unchanged', 'columns' => []];
        }

        $tokens = [];
        foreach ($saved as $item) {
            if (! is_scalar($item)) {
                continue;
            }
            $token = trim((string) $item);
            if ($token === '') {
                continue;
            }
            $tokens[] = $token;
        }
        if ($tokens === []) {
            return ['status' => 'explicit_empty', 'columns' => []];
        }

        $allowed = [];
        foreach ($upstream as $column) {
            $name = trim((string) $column);
            if ($name !== '') {
                $allowed[$name] = true;
            }
        }

        $kept = [];
        $seen = [];
        foreach ($tokens as $token) {
            if (! isset($allowed[$token]) || isset($seen[$token])) {
                continue;
            }
            $seen[$token] = true;
            $kept[] = $token;
        }
        if ($kept === []) {
            return ['status' => 'none_matched', 'columns' => []];
        }

        return ['status' => 'kept', 'columns' => $kept];
    }
}
