<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 条件分支求值（对齐设计器 ConditionGroup / ConditionRule）。
 */
final class ConditionEvaluator
{
    /**
     * 按 priority 升序匹配非 default 分支；都不中则取 default。
     *
     * @return array{branch: array, detail: array}
     */
    public function matchBranch(array $conditionNode, ApprovalFormValues $values): array
    {
        $branches = is_array($conditionNode['branches'] ?? null) ? $conditionNode['branches'] : [];
        usort($branches, static function ($a, $b) {
            return ((int) ($a['priority'] ?? 99)) <=> ((int) ($b['priority'] ?? 99));
        });

        $default = null;
        foreach ($branches as $branch) {
            if (! is_array($branch)) {
                continue;
            }
            if (! empty($branch['isDefault'])) {
                $default = $branch;

                continue;
            }
            $group = is_array($branch['condition'] ?? null) ? $branch['condition'] : ['logic' => 'all', 'rules' => []];
            $detail = $this->evaluateGroup($group, $values);
            if ($detail['matched']) {
                return ['branch' => $branch, 'detail' => $detail + ['branch_id' => $branch['id'] ?? null]];
            }
        }

        if ($default === null) {
            throw new \App\Jdy2\NoBranchMatched('条件分支里没有一条符合，也没有「其他情况」');
        }

        return [
            'branch' => $default,
            'detail' => [
                'matched' => true,
                'via' => 'default',
                'branch_id' => $default['id'] ?? null,
                'rules' => [],
            ],
        ];
    }

    /**
     * @return array{matched: bool, logic: string, rules: list<array>}
     */
    public function evaluateGroup(array $group, ApprovalFormValues $values): array
    {
        $logic = (string) ($group['logic'] ?? 'all');
        $rules = is_array($group['rules'] ?? null) ? $group['rules'] : [];
        if ($rules === []) {
            return ['matched' => false, 'logic' => $logic, 'rules' => []];
        }

        $ruleResults = [];
        $matchedCount = 0;
        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $ok = $this->evaluateRule($rule, $values);
            $ruleResults[] = [
                'id' => $rule['id'] ?? null,
                'fieldId' => $rule['fieldId'] ?? null,
                'matched' => $ok,
            ];
            if ($ok) {
                $matchedCount++;
            }
        }

        $matched = $logic === 'any'
            ? $matchedCount > 0
            : $matchedCount === count($ruleResults) && count($ruleResults) > 0;

        return ['matched' => $matched, 'logic' => $logic, 'rules' => $ruleResults];
    }

    private function evaluateRule(array $rule, ApprovalFormValues $values): bool
    {
        $fieldId = (string) ($rule['fieldId'] ?? '');
        $operator = (string) ($rule['operator'] ?? 'eq');
        $expect = (string) ($rule['value'] ?? '');
        $expect2 = (string) ($rule['value2'] ?? '');

        $includeEmpty = (bool) ($rule['includeEmpty'] ?? false);

        if ((bool) ($rule['isSubfield'] ?? false)) {
            // 子表：所在子表存在任意一行满足即算命中
            foreach ($values->subformRows($fieldId) as $row) {
                if ($this->compare($values->columnValue($row, $fieldId), $operator, $expect, $expect2, $includeEmpty, $rule)) {
                    return true;
                }
            }

            return false;
        }

        return $this->compare($values->get($fieldId), $operator, $expect, $expect2, $includeEmpty, $rule);
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function compare(
        mixed $actual,
        string $operator,
        string $expect,
        string $expect2,
        bool $includeEmpty = false,
        array $rule = [],
    ): bool {
        \App\Jdy2\FormulaValues::assertVerified($actual); // jdy2-xi: no unverified
        if ($operator === 'empty') {
            return $actual === null || $actual === '' || $actual === [];
        }
        if ($operator === 'notEmpty') {
            return ! ($actual === null || $actual === '' || $actual === []);
        }

        $tokens = $this->tokensOf($actual);
        $expectList = $this->splitList($expect);

        if ($includeEmpty && $tokens === []) {
            return match ($operator) {
                'eq', 'in', 'containsAny' => true,
                'ne', 'notIn' => false,
                'containsAll' => $expectList === [] && ! $this->hasSubDeptGroups($rule),
                default => false,
            };
        }

        return match ($operator) {
            'eq' => $this->equals($actual, $expect, $tokens, $expectList),
            'ne' => ! $this->equals($actual, $expect, $tokens, $expectList),
            'contains' => $this->asString($actual) !== '' && $expect !== ''
                && str_contains($this->asString($actual), $expect),
            'notContains' => $expect === '' || ! str_contains($this->asString($actual), $expect),
            'in' => $this->listHit($tokens, $expectList),
            'notIn' => ! $this->listHit($tokens, $expectList),
            // 复选框 / 多选：勾选集合 vs 期望集合。不能走文本「包含」，那是子串
            'containsAny' => $this->listHit($tokens, $expectList),
            'containsAll' => $this->containsAll($tokens, $expectList, $rule),
            'gt' => $this->compareOrder($actual, $expect, 'gt'),
            'gte' => $this->compareOrder($actual, $expect, 'gte'),
            'lt' => $this->compareOrder($actual, $expect, 'lt'),
            'lte' => $this->compareOrder($actual, $expect, 'lte'),
            'between' => $this->compareOrder($actual, $expect, 'gte')
                && $this->compareOrder($actual, $expect2, 'lte'),
            default => false,
        };
    }

    /**
     * 复选框 / 成员 / 部门的「等于」是两集合相同；标量仍是字符串相等。
     *
     * @param  list<string>  $tokens
     * @param  list<string>  $expectList
     */
    private function equals(mixed $actual, string $expect, array $tokens, array $expectList): bool
    {
        if (is_array($actual)) {
            sort($tokens);
            $want = $expectList;
            sort($want);

            return $tokens === $want;
        }

        return $this->asString($actual) === $expect;
    }

    /**
     * @param  list<string>  $tokens
     * @param  list<string>  $expectList
     */
    private function listHit(array $tokens, array $expectList): bool
    {
        return $expectList !== [] && array_intersect($tokens, $expectList) !== [];
    }

    /**
     * @param  list<string>  $tokens
     * @param  list<string>  $expectList
     * @param  array<string, mixed>  $rule
     */
    private function containsAll(array $tokens, array $expectList, array $rule): bool
    {
        $groups = $rule['subDeptGroups'] ?? null;
        if (is_array($groups) && $groups !== []) {
            foreach ($groups as $group) {
                $want = [];
                foreach ((array) $group as $item) {
                    $token = trim((string) $item);
                    if ($token !== '') {
                        $want[] = $token;
                    }
                }
                if ($want === [] || array_intersect($tokens, $want) === []) {
                    return false;
                }
            }

            return true;
        }

        return $expectList !== [] && array_diff($expectList, $tokens) === [];
    }

    /** @param  array<string, mixed>  $rule */
    private function hasSubDeptGroups(array $rule): bool
    {
        return is_array($rule['subDeptGroups'] ?? null) && $rule['subDeptGroups'] !== [];
    }

    /** 比不出大小（缺值、对不上）一律不成立，不能让 null 在 PHP 里被当成 0 */
    private function compareOrder(mixed $actual, string $expect, string $op): bool
    {
        $cmp = $this->ordered($actual, $expect);
        if ($cmp === null) {
            return false;
        }

        return match ($op) {
            'gt' => $cmp > 0,
            'gte' => $cmp >= 0,
            'lt' => $cmp < 0,
            'lte' => $cmp <= 0,
            default => false,
        };
    }

    /**
     * 数字走数值比较，日期走字符串比较（YYYY-MM-DD 字典序就是时间序）。
     * 以前一律 is_numeric，日期范围永远比不出来。
     */
    private function ordered(mixed $actual, string $expect): ?int
    {
        $left = $this->asString($actual);
        if ($left === '' || $expect === '') {
            return null;
        }
        if (is_numeric($left) && is_numeric($expect)) {
            return (float) $left <=> (float) $expect;
        }

        return $left <=> $expect;
    }

    private function asString(mixed $actual): string
    {
        if (is_array($actual)) {
            return json_encode($actual, JSON_UNESCAPED_UNICODE) ?: '';
        }

        return $actual === null ? '' : (string) $actual;
    }

    /**
     * 把实际值收成可做集合运算的字符串列表。
     *
     * 成员 / 部门单选存的是 {id,name}，不能把 name 也拆成 token。
     *
     * @return list<string>
     */
    private function tokensOf(mixed $actual): array
    {
        if ($actual === null || $actual === '' || $actual === []) {
            return [];
        }
        if (! is_array($actual)) {
            return [(string) $actual];
        }
        if ($this->isIdentityMap($actual)) {
            $token = $this->identityToken($actual);

            return $token === null ? [] : [$token];
        }

        $out = [];
        foreach ($actual as $item) {
            if (is_array($item)) {
                $token = $this->identityToken($item);
                if ($token === null || $token === '') {
                    continue;
                }
                $out[] = $token;

                continue;
            }
            if ($item === null || $item === '') {
                continue;
            }
            $out[] = (string) $item;
        }

        return array_values(array_unique($out));
    }

    /** @param  array<string, mixed>  $value */
    private function isIdentityMap(array $value): bool
    {
        if ($value === [] || array_is_list($value)) {
            return false;
        }

        return array_key_exists('id', $value)
            || array_key_exists('value', $value)
            || array_key_exists('user_id', $value);
    }

    /** @param  array<string, mixed>  $item */
    private function identityToken(array $item): ?string
    {
        foreach (['id', 'value', 'user_id'] as $key) {
            if (! array_key_exists($key, $item)) {
                continue;
            }
            $token = $item[$key];
            if ($token === null || $token === '') {
                continue;
            }

            return (string) $token;
        }

        return null;
    }

    /** @return list<string> */
    private function splitList(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        $parts = preg_split('/[,，]/u', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn ($s) => $s !== ''));
    }
}
