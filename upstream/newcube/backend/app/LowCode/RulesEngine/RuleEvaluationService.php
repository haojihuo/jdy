<?php

namespace App\LowCode\RulesEngine;

/**
 * 规则评估服务（local 模式）。
 * 对规则列表逐条求值并返回通过/失败索引集合。
 */
class RuleEvaluationService
{
    /**
     * 执行规则评估。
     *
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $rules
     * @return array<string, mixed>
     */
    public function evaluate(array $context, array $rules): array
    {
        $passed = [];
        $failed = [];

        foreach ($rules as $index => $rule) {
            $ok = $this->matchRule($context, $rule);
            if ($ok) {
                $passed[] = $index;
            } else {
                $failed[] = $index;
            }
        }

        return [
            'passed' => $passed,
            'failed' => $failed,
            'result' => count($failed) === 0,
        ];
    }

    /**
     * 判断单条规则是否命中。
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $rule
     */
    private function matchRule(array $context, array $rule): bool
    {
        $field = $rule['field'] ?? null;
        $op = $rule['op'] ?? 'eq';
        $expected = $rule['value'] ?? null;

        if ($field === null || ! array_key_exists($field, $context)) {
            return false;
        }

        $actual = $context[$field];

        return match ($op) {
            'eq' => $actual == $expected,
            'gt' => is_numeric($actual) && is_numeric($expected) && $actual > $expected,
            'gte' => is_numeric($actual) && is_numeric($expected) && $actual >= $expected,
            default => false,
        };
    }
}
