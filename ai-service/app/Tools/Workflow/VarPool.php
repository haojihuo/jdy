<?php

namespace App\Tools\Workflow;

/**
 * 一次工作流运行里的变量：节点 id → 变量名 → 值，外加这个值是怎么来的。
 *
 *  confidence  把握（大模型给的；规则算的 1.0；证照识别服务不给，扩展中心总开关关着时按 0.95）
 *  check       证照识别的一项可不可靠（ResultChecks），值原样带到输出时跟着走
 *  evidence    依据（大模型摘录的原文 / 引用的资料名；规则算的写规则本身）
 *  origin      input | llm | ocr | knowledge | rule
 *
 * 没执行到的节点没有变量，取出来是 null。
 */
final class VarPool
{
    /** @var array<string, array<string, array{value: mixed, confidence: ?float, evidence: ?string, origin: string, node: string, check?: ?array}>> */
    private array $vars = [];

    public function set(string $node, string $key, mixed $value, ?float $confidence = null, ?string $evidence = null, string $origin = 'rule', ?string $from = null, ?array $check = null): void
    {
        $this->vars[$node][$key] = [
            'value' => $value,
            'confidence' => $confidence,
            'evidence' => $evidence !== null && trim($evidence) !== '' ? trim($evidence) : null,
            'origin' => $origin,
            // 取值 / 取第一个有值的 会把上游的值原样带过来：node 记最初产出它的节点
            'node' => $from ?? $node,
            'check' => $check,
        ];
    }

    /** @return array{value: mixed, confidence: ?float, evidence: ?string, origin: string, node: string, check: ?array}|null */
    public function entry(string $ref): ?array
    {
        $parts = Operand::splitRef($ref);

        return $parts === null ? null : ($this->vars[$parts[0]][$parts[1]] ?? null);
    }

    public function value(string $ref): mixed
    {
        return $this->entry($ref)['value'] ?? null;
    }

    /** @return array<string, mixed> 一个节点产出的全部变量值 */
    public function valuesOf(string $node): array
    {
        return array_map(static fn (array $e): mixed => $e['value'], $this->vars[$node] ?? []);
    }

    public static function isEmpty(mixed $v): bool
    {
        return $v === null || $v === [] || (is_string($v) && trim($v) === '');
    }
}
