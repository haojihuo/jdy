<?php

namespace App\Domain\Rules;

/**
 * 规则评估服务（领域层）
 *
 * 职责：
 * - 接收业务上下文（context）与规则列表（rules）
 * - 对每条规则执行判定
 * - 汇总通过/失败规则索引，并给出最终布尔结果
 *
 * 说明：
 * - 这里返回的是“规则执行结果”，不是前端字段级表单校验规则定义。
 * - 规则是轻量结构：field + op + value。
 */
class RuleEvaluationService
{
    /**
     * 批量评估规则列表。
     *
     * @param  array<string, mixed>  $context
     *   业务上下文。可理解为当前待判断的数据快照，
     *   例如：['amount' => 1200, 'status' => 'submitted']。
     *
     * @param  list<array<string, mixed>>  $rules
     *   规则列表。每条规则约定结构：
     *   - field: 目标字段名（必填）
     *   - op:    比较运算符（eq|gt|gte）
     *   - value: 期望值（可空）
     *
     * @return array<string, mixed>
     *   返回结构：
     *   - passed: list<int> 通过的规则索引
     *   - failed: list<int> 未通过的规则索引
     *   - result: bool 所有规则是否全部通过
     */
    public function evaluate(array $context, array $rules): array
    {
        // 按“规则在输入数组中的下标”记录结果，便于调用方定位失败规则。
        $passed = [];
        $failed = [];

        foreach ($rules as $index => $rule) {
            // 单条规则判定：true=通过，false=失败。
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
     * 失败短路策略：
     * - rule 未提供 field
     * - context 中不存在该 field
     * 以上场景直接判定 false，避免隐式放行。
     */
    private function matchRule(array $context, array $rule): bool
    {
        // 规则字段：field（目标字段）、op（运算符）、value（期望值）
        $field = $rule['field'] ?? null;
        $op = $rule['op'] ?? 'eq';
        $expected = $rule['value'] ?? null;

        if ($field === null || ! array_key_exists($field, $context)) {
            return false;
        }

        $actual = $context[$field];

        // 运算语义：
        // - eq : 宽松相等（兼容字符串数字比较）
        // - gt : 大于（要求 actual/expected 均为数值）
        // - gte: 大于等于（要求 actual/expected 均为数值）
        // 未支持的 op 统一返回 false，避免未知运算符被误判为通过。
        return match ($op) {
            'eq' => $actual == $expected,
            'gt' => is_numeric($actual) && is_numeric($expected) && $actual > $expected,
            'gte' => is_numeric($actual) && is_numeric($expected) && $actual >= $expected,
            default => false,
        };
    }
}
