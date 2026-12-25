<?php

namespace App\Tools\Runtime;

use App\Models\AiToolRun;
use App\Models\AiToolRunStep;

/** 一次运行的结果（已收口），直接序列化给前端对照卡 */
final class ToolResult
{
    /**
     * @param  array<string, mixed>  $outputs
     * @param  array<string, float|null>  $confidence  null = 服务没给
     * @param  list<string>  $warnings
     * @param  array<string, string>  $evidence  出参键 → 原文依据 / 引用的资料名（第三批）
     * @param  list<array{name: string, source: string}>  $sources  本次实际喂给模型的企业参考资料（来源追溯）
     * @param  array<string, array{node: string, name: string, kind: string}>  $origins  工作流：出参键 → 这个值出自哪个节点、怎么来的（llm / ocr / rule / input / knowledge）
     * @param  list<array<string, mixed>>|null  $steps  工作流：每个节点的执行记录；单步处理为 null
     * @param  array<string, array{level: string, text: string}>  $checks  出参键 → 可不可靠（ResultChecks）；总开关关着时为空、不返回
     */
    public function __construct(
        public readonly int $runId,
        public readonly array $outputs,
        public readonly array $confidence,
        public readonly array $warnings,
        public readonly string $notes,
        public readonly string $model,
        public readonly float $points,
        public readonly int $durationMs,
        public readonly int $repairRounds = 0,
        public readonly array $evidence = [],
        public readonly array $sources = [],
        public readonly array $origins = [],
        public readonly ?array $steps = null,
        public readonly array $checks = [],
    ) {}

    /** 从运行记录还原（异步运行跑完后，前端轮询拿到的结果要和同步返回的一模一样） */
    public static function fromRun(AiToolRun $run): self
    {
        $o = is_array($run->outputs) ? $run->outputs : [];

        return new self(
            (int) $run->id,
            is_array($o['outputs'] ?? null) ? $o['outputs'] : [],
            is_array($o['confidence'] ?? null) ? $o['confidence'] : [],
            array_values((array) ($o['warnings'] ?? [])),
            (string) ($o['notes'] ?? ''),
            (string) $run->model,
            (float) $run->points,
            (int) $run->duration_ms,
            (int) ($o['repair_rounds'] ?? 0),
            is_array($o['evidence'] ?? null) ? $o['evidence'] : [],
            array_values((array) ($o['sources'] ?? [])),
            is_array($o['origins'] ?? null) ? $o['origins'] : [],
            $run->mode === 'workflow' ? AiToolRunStep::listFor((int) $run->id) : null,
            is_array($o['checks'] ?? null) ? $o['checks'] : [],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [
            'run_id' => $this->runId,
            'outputs' => $this->outputs,
            'confidence' => $this->confidence,
            'evidence' => (object) $this->evidence,
            'sources' => $this->sources,
            'warnings' => $this->warnings,
            'notes' => $this->notes,
            'model' => $this->model,
            'points' => $this->points,
            'duration_ms' => $this->durationMs,
            'repair_rounds' => $this->repairRounds,
        ];
        if (ResultChecks::on()) {
            $out['checks'] = (object) $this->checks;
        }
        if ($this->steps !== null) {
            $out['origins'] = (object) $this->origins;
            $out['steps'] = $this->steps;
        }

        return $out;
    }
}
