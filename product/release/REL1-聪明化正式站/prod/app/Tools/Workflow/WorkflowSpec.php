<?php

namespace App\Tools\Workflow;

use App\Tools\Definition\ParamSpec;

/**
 * 工作流（logic.mode = workflow 时的 logic.workflow）：节点 + 连线，已校验、已排好执行顺序。
 *
 * 约定：
 *  - 有且只有一个开始、一个结束；所有节点都能从开始走到，也都能走到结束；连线不成环。
 *  - 节点只能引用自己上游节点的变量，写作「节点id.变量名」。
 *  - 条件判断节点的每条出线带 port（分支 id 或 else）；其它节点的出线不带 port，分叉出去的几条都会执行。
 *  - 一个节点只要有一条进线是「走到了的」就执行；没有就跳过，它的变量视为空。
 */
final class WorkflowSpec
{
    public const NODE_TYPES = ['start', 'llm', 'ocr', 'knowledge', 'condition', 'transform', 'end'];

    public const ELSE_PORT = 'else';

    public const MAX_NODES = 30;

    /** 一条工作流里最多几个大模型节点（每个节点一次调用，修正轮另算） */
    public const MAX_LLM = 8;

    public const MAX_BRANCHES = 8;

    public const MAX_ASSIGNS = 20;

    public const MAX_SOURCES = 6;

    /**
     * @internal 用 fromArray 构造
     *
     * @param  array<string, WorkflowNode>  $nodes  按保存时的顺序
     * @param  list<array{from: string, to: string, port: ?string}>  $edges
     * @param  list<string>  $order  拓扑顺序
     */
    public function __construct(
        public readonly array $nodes,
        public readonly array $edges,
        public readonly array $order,
    ) {}

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<ParamSpec>  $inputs  工具的输入
     * @param  list<ParamSpec>  $outputs  工具的输出
     * @param  list<string>  $errors
     */
    public static function fromArray(array $raw, array $inputs, array $outputs, array &$errors): ?self
    {
        return (new WorkflowParser($inputs, $outputs))->parse($raw, $errors);
    }

    public function node(string $id): ?WorkflowNode
    {
        return $this->nodes[$id] ?? null;
    }

    public function startId(): string
    {
        foreach ($this->nodes as $n) {
            if ($n->type === 'start') {
                return $n->id;
            }
        }

        return 'start';
    }

    public function endNode(): ?WorkflowNode
    {
        foreach ($this->nodes as $n) {
            if ($n->type === 'end') {
                return $n;
            }
        }

        return null;
    }

    /** @return list<array{from: string, to: string, port: ?string}> */
    public function incoming(string $id): array
    {
        return array_values(array_filter($this->edges, static fn (array $e): bool => $e['to'] === $id));
    }

    public function varSpec(string $ref): ?ParamSpec
    {
        $parts = Operand::splitRef($ref);

        return $parts === null ? null : $this->node($parts[0])?->var($parts[1]);
    }

    /** 给人看的变量名：「节点名 · 变量名」；开始节点的变量就是工具的输入，只写变量名 */
    public function varLabel(string $ref): string
    {
        $parts = Operand::splitRef($ref);
        $node = $parts === null ? null : $this->node($parts[0]);
        $spec = $node?->var($parts[1] ?? '');
        if ($node === null || $spec === null) {
            return $ref;
        }

        return $node->type === 'start' ? $spec->label : $node->name.' · '.$spec->label;
    }

    /** 要干活的节点数（给进度条用；带条件分支时实际走到的可能更少） */
    public function workCount(): int
    {
        return count(array_filter($this->nodes, static fn (WorkflowNode $n): bool => $n->isWork()));
    }

    public function usesOcr(): bool
    {
        foreach ($this->nodes as $n) {
            if ($n->type === 'ocr') {
                return true;
            }
        }

        return false;
    }

    /**
     * 这个节点这次要不要执行：有一条进线的起点执行过，并且（起点不是条件判断，或条件判断选中的正是这条线的分支）。
     *
     * @param  array<string, true>  $executed
     * @param  array<string, string>  $chosen  条件节点 id → 选中的 port
     */
    public function isActive(string $id, array $executed, array $chosen): bool
    {
        foreach ($this->edges as $e) {
            if ($e['to'] !== $id || ! isset($executed[$e['from']])) {
                continue;
            }
            if ($e['port'] === null || ($chosen[$e['from']] ?? null) === $e['port']) {
                return true;
            }
        }

        return false;
    }

    /**
     * 各种条件走向下会执行到的节点集合（估算点数区间用）。条件组合太多时只取前 $limit 种。
     *
     * @return list<list<string>>
     */
    public function paths(int $limit = 64): array
    {
        $results = [];
        $walk = function (array $chosen) use (&$walk, &$results, $limit): void {
            if (count($results) >= $limit) {
                return;
            }
            $executed = [];
            foreach ($this->order as $id) {
                $node = $this->nodes[$id];
                if ($node->type !== 'start' && ! $this->isActive($id, $executed, $chosen)) {
                    continue;
                }
                $executed[$id] = true;
                if ($node->type === 'condition' && ! isset($chosen[$id])) {
                    foreach ([...array_column($node->branches, 'id'), self::ELSE_PORT] as $port) {
                        $walk($chosen + [$id => $port]);
                    }

                    return;
                }
            }
            $results[] = array_keys($executed);
        };
        $walk([]);

        return $results;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'nodes' => array_values(array_map(static fn (WorkflowNode $n): array => $n->toArray(), $this->nodes)),
            'edges' => array_map(static fn (array $e): array => $e['port'] === null
                ? ['from' => $e['from'], 'to' => $e['to']]
                : ['from' => $e['from'], 'to' => $e['to'], 'port' => $e['port']], $this->edges),
        ];
    }
}
