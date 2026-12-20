<?php

namespace App\Tools\Workflow;

/**
 * 一次工作流运行过程中攒起来的东西：变量、取来的资料、用过的模型、要带给用户的提示。
 *
 * @internal
 */
final class WorkflowState
{
    public VarPool $pool;

    /** @var array<string, list<array{name: string, text: string, source: string}>> 知识检索节点 id → 取来的资料 */
    public array $knowledge = [];

    /** @var array<string, array{name: string, source: string}> 实际喂给过模型的资料（按 source 去重） */
    public array $sources = [];

    /** @var list<string> */
    public array $models = [];

    /** @var list<string> */
    public array $notes = [];

    /** @var list<string> */
    public array $warnings = [];

    public int $repairRounds = 0;

    public function __construct()
    {
        $this->pool = new VarPool;
    }
}
