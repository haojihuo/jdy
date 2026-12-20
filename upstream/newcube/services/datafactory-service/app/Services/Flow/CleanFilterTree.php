<?php

namespace App\Services\Flow;

/**
 * 清洗节点嵌套筛选树：是否存在有效条件、发布前结构校验（与前端 filterTree.ts 对齐）。
 */
final class CleanFilterTree
{
    /**
     * 是否存在至少一条「字段 + 运算符 +（按需）值」均已填写的叶子条件。
     *
     * @param  array{logic?: string, children?: list<mixed>}  $filters
     */
    public static function hasEffectiveFilter(array $filters): bool
    {
        $children = $filters['children'] ?? null;

        return is_array($children) && self::walkHasEffective($children);
    }

    /**
     * @param  list<mixed>  $children
     */
    private static function walkHasEffective(array $children): bool
    {
        foreach ($children as $ch) {
            if (! is_array($ch)) {
                continue;
            }
            $t = strtolower(trim((string) ($ch['type'] ?? 'condition')));
            if ($t === 'group') {
                $nested = $ch['children'] ?? [];
                if (is_array($nested) && self::walkHasEffective($nested)) {
                    return true;
                }
            } elseif (self::isConditionComplete($ch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $c
     */
    public static function isConditionComplete(array $c): bool
    {
        $field = trim((string) ($c['field'] ?? ''));
        $op = trim((string) ($c['operator'] ?? ''));
        if ($field === '' || $op === '') {
            return false;
        }
        if (self::operatorNeedsValue($op) && trim((string) ($c['value'] ?? '')) === '') {
            return false;
        }

        return true;
    }

    public static function operatorNeedsValue(string $operator): bool
    {
        $u = strtoupper(trim($operator));

        return $u !== 'IS NULL' && $u !== 'IS NOT NULL';
    }

    /**
     * @param  array<string, mixed>  $c
     */
    public static function isConditionPartial(array $c): bool
    {
        $f = trim((string) ($c['field'] ?? ''));
        $op = trim((string) ($c['operator'] ?? ''));
        $v = trim((string) ($c['value'] ?? ''));
        if ($f === '' && $op === '' && $v === '') {
            return false;
        }
        if ($f === '' && ($op !== '' || $v !== '')) {
            return true;
        }
        if ($op === '' && $f !== '') {
            return true;
        }
        if (self::operatorNeedsValue($op) && $f !== '' && $op !== '' && $v === '') {
            return true;
        }

        return false;
    }

    /**
     * @param  array{logic?: string, children?: list<mixed>}  $filters
     * @return list<string>
     */
    public static function collectValidationMessages(array $filters): array
    {
        $errs = [];
        $children = $filters['children'] ?? [];
        if (is_array($children)) {
            self::walkValidateStructure($children, $errs);
        }
        $errs = array_values(array_unique($errs));
        if (self::walkTouched($children) && ! self::hasEffectiveFilter($filters) && $errs === []) {
            $errs[] = '须至少配置一条有效筛选条件';
        }

        return $errs;
    }

    /**
     * @param  list<mixed>  $children
     * @param  list<string>  $errs
     */
    private static function walkValidateStructure(array $children, array &$errs): void
    {
        foreach ($children as $ch) {
            if (! is_array($ch)) {
                continue;
            }
            $t = strtolower(trim((string) ($ch['type'] ?? 'condition')));
            if ($t === 'group') {
                $nested = $ch['children'] ?? [];
                if (! is_array($nested) || $nested === []) {
                    $errs[] = '筛选条件组不能为空';
                } else {
                    self::walkValidateStructure($nested, $errs);
                }
            } elseif (self::isConditionPartial($ch)) {
                $errs[] = '筛选条件存在未填写项';
            }
        }
    }

    /**
     * @param  list<mixed>  $children
     */
    private static function walkTouched(array $children): bool
    {
        foreach ($children as $ch) {
            if (! is_array($ch)) {
                continue;
            }
            $t = strtolower(trim((string) ($ch['type'] ?? 'condition')));
            if ($t === 'group') {
                $nested = $ch['children'] ?? [];
                if (is_array($nested) && $nested !== [] && self::walkTouched($nested)) {
                    return true;
                }
            } else {
                $f = trim((string) ($ch['field'] ?? ''));
                $op = trim((string) ($ch['operator'] ?? ''));
                $v = trim((string) ($ch['value'] ?? ''));
                if ($f !== '' || $op !== '' || $v !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array{logic?: string, children?: list<mixed>}  $filters
     * @param  list<string>  $allowedUpper  大写运算符白名单
     * @return list<string>
     */
    public static function collectInvalidOperatorMessages(array $filters, array $allowedUpper): array
    {
        $allowed = array_fill_keys($allowedUpper, true);
        $bad = [];
        $children = $filters['children'] ?? [];
        if (! is_array($children)) {
            return [];
        }
        self::walkInvalidOps($children, $allowed, $bad);

        return array_values(array_unique($bad));
    }

    /**
     * @param  list<mixed>  $children
     * @param  array<string, true>  $allowed
     * @param  list<string>  $bad
     */
    private static function walkInvalidOps(array $children, array $allowed, array &$bad): void
    {
        foreach ($children as $ch) {
            if (! is_array($ch)) {
                continue;
            }
            $t = strtolower(trim((string) ($ch['type'] ?? 'condition')));
            if ($t === 'group') {
                $nested = $ch['children'] ?? [];
                if (is_array($nested)) {
                    self::walkInvalidOps($nested, $allowed, $bad);
                }
            } elseif (self::isConditionComplete($ch)) {
                $op = strtoupper(trim((string) ($ch['operator'] ?? '')));
                if ($op === '' || ! isset($allowed[$op])) {
                    $bad[] = '存在无效筛选运算符';
                }
            }
        }
    }
}
