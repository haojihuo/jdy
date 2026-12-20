<?php

namespace App\Tools\Workflow;

use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolLogic;

/**
 * 工作流里的一个节点（已校验、已规整）。
 *
 *  start      vars = 工具的输入
 *  llm        inputs（从上游取哪些变量、在任务说明里叫什么）+ logic（任务说明 / 规则 / 示例 / 资料 / 档位）+ vars（自己定义的输出项）
 *  ocr        config.ocr_template / config.image；vars = 该证照的固定字段
 *  knowledge  config.knowledge_refs；vars = text（资料内容）、count（篇数）
 *  condition  branches（按顺序判断，第一个成立的走它的线；都不成立走 else）
 *  transform  assigns（一组按规则算出来的变量）；vars 与 assigns 一一对应
 *  end        mapping：工具的每个输出 → 按顺序排的来源，取第一个有值的
 */
final class WorkflowNode
{
    public const DEFAULT_NAMES = [
        'start' => '开始', 'end' => '结束', 'llm' => '大模型', 'ocr' => '标准证照识别',
        'knowledge' => '知识检索', 'condition' => '条件判断', 'transform' => '变量处理',
    ];

    /**
     * @param  array{0: int|float, 1: int|float}  $pos
     * @param  list<ParamSpec>  $vars
     * @param  list<array{key: string, from: string, label: string}>  $inputs
     * @param  array<string, mixed>  $config
     * @param  list<array{id: string, name: string, match: string, conditions: list<array<string, mixed>>}>  $branches
     * @param  list<array<string, mixed>>  $assigns
     * @param  array<string, list<array<string, mixed>>>  $mapping
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $name,
        public readonly array $pos = [0, 0],
        public readonly array $vars = [],
        public readonly array $inputs = [],
        public readonly ?ToolLogic $logic = null,
        public readonly array $config = [],
        public readonly array $branches = [],
        public readonly array $assigns = [],
        public readonly array $mapping = [],
    ) {}

    public function var(string $key): ?ParamSpec
    {
        foreach ($this->vars as $p) {
            if ($p->key === $key) {
                return $p;
            }
        }

        return null;
    }

    /** 要干活、会记执行步骤的节点（开始 / 结束只是输入输出的两头） */
    public function isWork(): bool
    {
        return $this->type !== 'start' && $this->type !== 'end';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = ['id' => $this->id, 'type' => $this->type, 'name' => $this->name, 'pos' => $this->pos];

        switch ($this->type) {
            case 'llm':
                $logic = $this->logic?->toArray() ?? [];
                unset($logic['mode']);
                if (($this->config['knowledge_from'] ?? []) !== []) {
                    $logic['knowledge_from'] = $this->config['knowledge_from'];
                }
                $out['inputs'] = $this->inputs;
                $out['config'] = (object) $logic;
                $out['outputs'] = array_map(static fn (ParamSpec $p): array => $p->toArray(), $this->vars);
                break;
            case 'ocr':
            case 'knowledge':
                $out['config'] = $this->config;
                break;
            case 'condition':
                $out['branches'] = array_map(static fn (array $b): array => [
                    'id' => $b['id'], 'name' => $b['name'], 'match' => $b['match'],
                    'conditions' => array_map([Operand::class, 'conditionToArray'], $b['conditions']),
                ], $this->branches);
                break;
            case 'transform':
                $out['assigns'] = array_map([Operand::class, 'assignToArray'], $this->assigns);
                break;
            case 'end':
                $map = [];
                foreach ($this->mapping as $key => $sources) {
                    $map[$key] = array_map([Operand::class, 'toArray'], $sources);
                }
                $out['outputs'] = (object) $map;
                break;
        }

        return $out;
    }
}
