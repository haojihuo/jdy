<?php

namespace App\Tools\Workflow;

use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Models\AiToolRun;
use App\Models\AiToolRunStep;
use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolLogic;
use App\Tools\Runtime\ErrorText;
use App\Tools\Runtime\InputResolver;
use App\Tools\Runtime\KnowledgeRefs;
use App\Tools\Runtime\ModelRouter;
use App\Tools\Runtime\OcrStep;
use App\Tools\Runtime\OutputNormalizer;
use App\Tools\Runtime\OutputSchema;
use App\Tools\Runtime\PromptStep;
use App\Tools\Runtime\ResultChecks;
use App\Tools\Runtime\ResolvedInputs;
use App\Tools\Runtime\RunContext;
use App\Tools\Runtime\ToolException;
use Throwable;

/**
 * 按工作流跑一次工具。
 *
 * 按拓扑顺序一个一个节点执行（第一步不并行）：
 *   - 节点有一条进线「走到了」才执行，否则跳过，它的变量视为空；
 *   - 条件判断节点按顺序判断分支，第一个成立的走它的线，都不成立走「否则」；
 *   - 任何一个节点失败，整次运行失败（已经调用过模型的节点照实记点）；
 *   - 每个节点执行前后各记一次：ai_tool_run_steps 一行，状态、模型、点数（账本前后差）、耗时、输入摘要、输出。
 * 结束节点不算一步：它只是按映射把变量取出来当工具的输出，由 ToolRunner 再按输出类型收口。
 */
class WorkflowRunner
{
    public function __construct(
        private readonly PromptStep $prompt,
        private readonly OcrStep $ocr,
        private readonly KnowledgeRefs $knowledge,
        private readonly InputResolver $inputs,
        private readonly OutputNormalizer $normalizer,
        private readonly OutputSchema $schema,
        private readonly ModelRouter $router,
        private readonly RuleEvaluator $rules,
    ) {}

    /**
     * @param  string|null  $onlyNode  只试运行这一个节点（搭建器里的「试运行」）
     * @param  array<string, array<string, mixed>>  $seed  试运行单个节点时，上游节点的变量值：节点 id → 变量名 → 值
     * @return array{outputs: array, confidence: array, evidence: array, sources: list<array{name: string, source: string}>, notes: string, model: string, warnings: list<string>, repair_rounds: int, origins: array<string, array{node: string, name: string, kind: string}>}
     *
     * @throws ToolException
     */
    public function run(ToolDefinition $def, ResolvedInputs $resolved, RunContext $ctx, AiToolRun $run, ?string $onlyNode = null, array $seed = []): array
    {
        $spec = $def->logic->workflow;
        if ($spec === null) {
            throw ToolException::internal('工作流定义缺失');
        }
        $st = new WorkflowState;
        $start = $spec->startId();
        foreach ($def->inputs as $p) {
            $st->pool->set($start, $p->key, $resolved->values[$p->key] ?? null, null, null, 'input');
        }

        if ($onlyNode !== null) {
            $this->runSingle($spec, $onlyNode, $seed, $def, $resolved, $ctx, $run, $st);

            return $this->outcome($st, [], [], [], []);
        }

        $limit = max(10, (int) config('tools.workflow.max_seconds', 180));
        $deadline = microtime(true) + $limit;
        $executed = [$start => true];
        $chosen = [];
        $skipped = [];
        $seq = 0;

        foreach ($spec->order as $id) {
            $node = $spec->nodes[$id];
            if ($node->type === 'start') {
                continue;
            }
            if (! $spec->isActive($id, $executed, $chosen)) {
                if ($node->isWork()) {
                    $skipped[] = $node;
                }

                continue;
            }
            $executed[$id] = true;
            if (! $node->isWork()) {
                continue;
            }
            if (microtime(true) > $deadline) {
                throw ToolException::own("工作流超过了总时长上限（{$limit} 秒），已停止。可以减少大模型节点，或换快一些的档位");
            }
            $port = $this->step($run, ++$seq, $node, $spec, $def, $resolved, $ctx, $st);
            if ($node->type === 'condition') {
                $chosen[$id] = (string) $port;
            }
        }

        foreach ($skipped as $node) {
            AiToolRunStep::query()->create([
                'run_id' => $run->id, 'seq' => ++$seq, 'node_id' => $node->id, 'node_type' => $node->type,
                'node_name' => $node->name, 'status' => AiToolRunStep::STATUS_SKIPPED,
            ]);
        }

        return $this->finish($spec, $def, $st);
    }

    /**
     * 运行前估算：各种条件走向里最省和最贵的各是多少点（不下载图、不调模型）。
     *
     * @return array{points: float, points_min: float, points_max: float, model: string, tier: string, steps: int}
     */
    public function estimate(ToolDefinition $def, ResolvedInputs $resolved): array
    {
        $spec = $def->logic->workflow;
        if ($spec === null) {
            throw ToolException::internal('工作流定义缺失');
        }
        $cost = [];
        foreach ($spec->nodes as $node) {
            if ($node->type === 'llm') {
                [$sub, $subInputs] = $this->llmInputs($node, $spec, $def, $resolved, null);
                $cost[$node->id] = $this->router->estimatePoints($this->router->route($sub, $subInputs->hasImages()), $subInputs, $sub);
            } elseif ($node->type === 'ocr') {
                $cost[$node->id] = (float) config('tools.ocr.points', 0.5);
            }
        }
        $totals = array_map(static fn (array $path): float => array_sum(array_intersect_key($cost, array_flip($path))), $spec->paths());
        $min = $totals === [] ? 0.0 : min($totals);
        $max = $totals === [] ? 0.0 : max($totals);

        return [
            'points' => round($max, 2), 'points_min' => round($min, 2), 'points_max' => round($max, 2),
            'model' => 'workflow', 'tier' => 'workflow', 'steps' => $spec->workCount(),
        ];
    }

    /**
     * G2：统一点数模式下的估算（ToolPointsEstimate）：每条走法分别按价目表算，points = 最贵的走法。
     * 每个看图的步骤按图片张数扣看图、每个识别步骤扣一次证照识别；问答：后台跑（默认）或批量 = 成了按 1 次扣，
     * 同步跑 = 走法里有模型步骤才扣、按估的读写字数超长加点。
     *
     * @return array{points: int, points_min: int, points_max: int, mode: string, breakdown: list<array<string, mixed>>}
     */
    public function estimatePoints(ToolDefinition $def, ResolvedInputs $resolved, \App\Billing\ToolPointsEstimate $pe, bool $batch = false): array
    {
        $spec = $def->logic->workflow;
        if ($spec === null) {
            throw ToolException::internal('工作流定义缺失');
        }
        $async = $batch || (bool) config('tools.workflow.async', true);
        $node = [];
        foreach ($spec->nodes as $n) {
            if ($n->type === 'llm') {
                [$sub, $subInputs] = $this->llmInputs($n, $spec, $def, $resolved, null);
                $route = $this->router->route($sub, $subInputs->hasImages());
                $node[$n->id] = [
                    'llm' => true,
                    'images' => (($route['vision'] ?? false) && $subInputs->hasImages()) ? count($subInputs->images) : 0,
                    'legacy' => $this->router->estimatePoints($route, $subInputs, $sub),
                    'ocr' => 0,
                ];
            } elseif ($n->type === 'ocr') {
                $node[$n->id] = ['llm' => false, 'images' => 0, 'legacy' => 0.0, 'ocr' => 1];
            }
        }
        $best = null;
        $min = null;
        foreach ($spec->paths() ?: [[]] as $path) {
            $on = array_intersect_key($node, array_flip($path));
            $hasLlm = in_array(true, array_column($on, 'llm'), true);
            $chars = $async ? 0 : \App\Billing\ToolPointsEstimate::charsFromLegacy(array_sum(array_column($on, 'legacy')));
            $r = $pe->compose($async || $hasLlm, $chars, (int) array_sum(array_column($on, 'images')), (int) array_sum(array_column($on, 'ocr')), 0);
            if ($best === null || $r['points'] > $best['points']) {
                $best = $r;
            }
            $min = $min === null ? $r['points'] : min($min, $r['points']);
        }

        return [
            'points' => (int) $best['points'], 'points_min' => (int) $min, 'points_max' => (int) $best['points'],
            'mode' => 'points', 'breakdown' => $best['breakdown'],
        ];
    }

    /**
     * 这条工作流可能把数据送到哪几家服务商（所有节点的并集，不管这次走哪个分支）。
     *
     * @param  array<string, mixed>  $rawInputs
     * @return array<string, string> 服务商键 → 需要它的节点名
     */
    public function providers(ToolDefinition $def, array $rawInputs): array
    {
        $spec = $def->logic->workflow;
        $out = [];
        if ($spec === null) {
            return $out;
        }
        $start = $spec->startId();
        foreach ($spec->nodes as $node) {
            if ($node->type === 'ocr') {
                $out['tencent-ocr'] ??= $node->name;
            } elseif ($node->type === 'llm') {
                $vision = $node->logic?->modelTier === 'vision';
                foreach ($node->inputs as $in) {
                    [$from, $key] = Operand::splitRef($in['from']) ?? ['', ''];
                    if ($from === $start && $def->input($key)?->isImage() && ! empty($rawInputs[$key])) {
                        $vision = true;
                    }
                }
                $provider = $vision
                    ? (string) config('tools.vision.provider', 'zhipu')
                    : (string) config('tools.vision.main_provider', 'deepseek');
                $out[$provider] ??= $node->name;
            }
        }

        return $out;
    }

    // ---------- 执行 ----------

    /** @param  array<string, array<string, mixed>>  $seed */
    private function runSingle(WorkflowSpec $spec, string $nodeId, array $seed, ToolDefinition $def, ResolvedInputs $resolved, RunContext $ctx, AiToolRun $run, WorkflowState $st): void
    {
        $node = $spec->node($nodeId);
        if ($node === null || ! $node->isWork()) {
            throw ToolException::badRequest('这个节点不能单独试运行');
        }
        foreach ($seed as $nid => $vars) {
            $from = $spec->node((string) $nid);
            if ($from === null || $from->type === 'start' || ! is_array($vars)) {
                continue;
            }
            foreach ($from->vars as $p) {
                if (! array_key_exists($p->key, $vars)) {
                    continue;
                }
                $w = [];
                $v = $p->type === 'table' && $p->item === [] ? $vars[$p->key] : $this->normalizer->one($p, $vars[$p->key], $w);
                $st->pool->set($from->id, $p->key, $v, null, null, 'rule');
            }
        }
        // 上游的「知识检索」现取一遍（不调模型，不记步骤），这样带参考资料的大模型节点也能单独试
        foreach ($node->config['knowledge_from'] ?? [] as $kid) {
            $k = $spec->node($kid);
            if ($k !== null) {
                $st->knowledge[$kid] = $this->knowledge->resolveIds($k->config['knowledge_refs'] ?? [], $ctx->companyId)['items'];
            }
        }
        $this->step($run, 1, $node, $spec, $def, $resolved, $ctx, $st);
    }

    /** @return string|null 条件判断节点选中的分支 */
    private function step(AiToolRun $run, int $seq, WorkflowNode $node, WorkflowSpec $spec, ToolDefinition $def, ResolvedInputs $resolved, RunContext $ctx, WorkflowState $st): ?string
    {
        $row = AiToolRunStep::query()->create([
            'run_id' => $run->id, 'seq' => $seq, 'node_id' => $node->id, 'node_type' => $node->type,
            'node_name' => $node->name, 'status' => AiToolRunStep::STATUS_RUNNING,
        ]);
        $started = hrtime(true);
        $before = $run->ledgerPoints();
        $elapsed = static fn (): int => (int) ((hrtime(true) - $started) / 1_000_000);

        try {
            $r = match ($node->type) {
                'llm' => $this->llm($node, $spec, $def, $resolved, $ctx, $st),
                'ocr' => $this->ocrNode($node, $spec, $resolved, $ctx, $run, $st),
                'knowledge' => $this->knowledgeNode($node, $ctx, $st),
                'condition' => $this->conditionNode($node, $spec, $st),
                default => $this->transformNode($node, $spec, $st),
            };
            $maxKb = max(16, (int) config('tools.workflow.max_step_output_kb', 200));
            if (strlen((string) json_encode($r['outputs'], JSON_UNESCAPED_UNICODE)) > $maxKb * 1024) {
                throw ToolException::own("输出超过了 {$maxKb} KB，请减少这一步要输出的内容");
            }
            $row->fill([
                'status' => AiToolRunStep::STATUS_SUCCEEDED,
                'model' => isset($r['model']) ? mb_substr((string) $r['model'], 0, 64) : null,
                'points' => max(0, round($run->ledgerPoints() - $before, 4)),
                'duration_ms' => $elapsed(),
                'inputs' => $r['inputs'],
                'outputs' => $r['outputs'],
            ])->save();

            return $r['port'] ?? null;
        } catch (Throwable $e) {
            // 总开关开着时服务的原话换成人话（原话只进日志）；关着时原样
            $e = ErrorText::wrap($e, $node->type === 'ocr' ? ErrorText::PHOTO : ErrorText::USE, ['run_id' => $run->id, 'step' => $seq]);
            $row->fill([
                'status' => AiToolRunStep::STATUS_FAILED,
                'error' => mb_substr(ErrorText::show($e), 0, 1000),
                'points' => max(0, round($run->ledgerPoints() - $before, 4)),
                'duration_ms' => $elapsed(),
            ])->save();
            $at = "「{$node->name}」这一步失败：";
            if ($e instanceof ToolException) {
                throw $e->after($at);
            }
            if ($e instanceof DeepSeekException) {
                throw ToolException::service($e, $at.'模型调用失败：', $e->retryable);
            }
            throw $e;
        }
    }

    private function llm(WorkflowNode $node, WorkflowSpec $spec, ToolDefinition $def, ResolvedInputs $resolved, RunContext $ctx, WorkflowState $st): array
    {
        [$sub, $subInputs, $digest] = $this->llmInputs($node, $spec, $def, $resolved, $st->pool);
        $extra = [];
        foreach ($node->config['knowledge_from'] ?? [] as $kid) {
            $extra = [...$extra, ...($st->knowledge[$kid] ?? [])];
        }

        $out = $this->prompt->run($sub, $subInputs, $ctx, $extra);
        $norm = $this->normalizer->normalize($sub, $out['outputs'], $out['confidence']);
        $evidence = $this->schema->evidence($sub, $out['evidence'], $norm['outputs']);
        foreach ($node->vars as $p) {
            $v = $norm['outputs'][$p->key] ?? null;
            $st->pool->set($node->id, $p->key, $v, VarPool::isEmpty($v) ? null : $norm['confidence'][$p->key], $evidence[$p->key] ?? null, 'llm');
        }

        $st->models[] = $out['model'];
        $st->repairRounds += $out['repair_rounds'];
        if ($out['notes'] !== '') {
            $st->notes[] = $node->name.'：'.$out['notes'];
        }
        $warnings = [...$out['warnings'], ...$norm['warnings']];
        foreach ($warnings as $w) {
            $st->warnings[] = $node->name.'：'.$w;
        }
        foreach ($out['sources'] as $s) {
            $st->sources[$s['source']] = $s;
        }

        return [
            'inputs' => $digest,
            'outputs' => [
                'values' => $norm['outputs'], 'confidence' => $norm['confidence'], 'evidence' => (object) $evidence,
                'notes' => $out['notes'], 'warnings' => $warnings, 'repair_rounds' => $out['repair_rounds'],
            ],
            'model' => $out['model'],
        ];
    }

    /**
     * 把大模型节点当成一个小工具：选进来的变量当入参，自己的输出项当出参。
     *
     * @param  VarPool|null  $pool  null = 估算（上游节点还没跑，按 200 字占位）
     * @return array{0: ToolDefinition, 1: ResolvedInputs, 2: array<string, string>}
     */
    private function llmInputs(WorkflowNode $node, WorkflowSpec $spec, ToolDefinition $def, ResolvedInputs $resolved, ?VarPool $pool): array
    {
        $start = $spec->startId();
        $budget = max(1000, (int) config('tools.max_input_chars', 20000));
        $specs = $values = $texts = $images = $digest = [];
        foreach ($node->inputs as $in) {
            $src = $spec->varSpec($in['from']);
            [$from, $key] = Operand::splitRef($in['from']) ?? ['', ''];
            if ($src === null) {
                continue;
            }
            $p = new ParamSpec($in['key'], $in['label'], $src->type, enum: $src->enum, item: $src->item);
            $specs[] = $p;
            if ($from === $start) {
                $values[$p->key] = $resolved->values[$key] ?? null;
                $texts[$p->key] = $resolved->texts[$key] ?? '';
                foreach ($resolved->images as $img) {
                    if ($img['key'] === $key) {
                        $images[] = ['key' => $p->key, 'label' => $p->label] + $img;
                    }
                }
            } elseif ($pool === null) {
                $values[$p->key] = null;
                $texts[$p->key] = str_repeat('字', 200);
            } else {
                [$values[$p->key], $text] = $this->inputs->flattenValue($p, $pool->value($in['from']));
                // 上游节点的输出没经过入参那道总字数预算，这里单独截一下
                $texts[$p->key] = mb_strlen($text) > $budget ? mb_substr($text, 0, $budget).'…（已截断）' : $text;
            }
            $digest[$p->label] = self::clip($texts[$p->key], 500);
        }

        return [
            new ToolDefinition($specs, $node->vars, $node->logic ?? new ToolLogic, false, $def->personalData),
            new ResolvedInputs($values, $texts, $images, []),
            $digest,
        ];
    }

    private function ocrNode(WorkflowNode $node, WorkflowSpec $spec, ResolvedInputs $resolved, RunContext $ctx, AiToolRun $run, WorkflowState $st): array
    {
        [$from, $key] = Operand::splitRef((string) $node->config['image']) ?? ['', ''];
        $image = null;
        if ($from === $spec->startId()) {
            foreach ($resolved->images as $img) {
                if ($img['key'] === $key) {
                    $image = $img;
                    break;
                }
            }
        }
        if ($image === null) {
            throw ToolException::badRequest('请先上传要识别的证照图片');
        }

        $r = $this->ocr->recognize((string) $node->config['ocr_template'], $image, $ctx, $run);
        $values = [];
        foreach ($node->vars as $p) {
            $raw = $r['values'][$p->key] ?? null;
            $w = [];
            // 没有列定义的表格（通用表格识别）原样留着；其余按类型收口（「2019年03月05日」→ 2019-03-05）
            $v = $p->type === 'table' && $p->item === [] ? (is_array($raw) ? $raw : []) : $this->normalizer->one($p, $raw, $w);
            $values[$p->key] = $v;
            // 证照接口不给逐项把握度：总开关开着时如实留空并定级，关着照旧 0.95
            $on = ResultChecks::on();
            $st->pool->set($node->id, $p->key, $v, $on || VarPool::isEmpty($v) ? null : 0.95, null, 'ocr', null,
                $on ? ResultChecks::ocr((string) $node->config['ocr_template'], $p->key, $v) : null);
        }
        foreach ($r['warnings'] as $w) {
            $st->warnings[] = $node->name.'：'.$w;
        }
        $st->models[] = $r['model'];

        return ['inputs' => [$spec->varLabel((string) $node->config['image']) => '1 张图片'], 'outputs' => ['values' => $values], 'model' => $r['model']];
    }

    private function knowledgeNode(WorkflowNode $node, RunContext $ctx, WorkflowState $st): array
    {
        $res = $this->knowledge->resolveIds($node->config['knowledge_refs'] ?? [], $ctx->companyId);
        $st->knowledge[$node->id] = $res['items'];
        $text = implode("\n\n", array_map(static fn (array $i): string => "### {$i['name']}\n{$i['text']}", $res['items']));
        $st->pool->set($node->id, 'text', $text === '' ? null : $text, null, null, 'knowledge');
        $st->pool->set($node->id, 'count', count($res['items']), null, null, 'knowledge');
        foreach ($res['warnings'] as $w) {
            $st->warnings[] = $node->name.'：'.$w;
        }

        return [
            'inputs' => ['专家库' => count($node->config['knowledge_refs'] ?? []).' 个'],
            'outputs' => [
                'values' => ['count' => count($res['items'])],
                'names' => array_map(static fn (array $i): string => $i['name'], $res['items']),
                'warnings' => $res['warnings'],
            ],
        ];
    }

    private function conditionNode(WorkflowNode $node, WorkflowSpec $spec, WorkflowState $st): array
    {
        $port = WorkflowSpec::ELSE_PORT;
        $name = '否则';
        $explain = [];
        foreach ($node->branches as $b) {
            [$ok, $why] = $this->rules->group($b, $st->pool, $spec);
            $explain[] = ['branch' => $b['name'], 'matched' => $ok, 'why' => $why];
            if ($ok) {
                $port = $b['id'];
                $name = $b['name'];
                break;
            }
        }

        return ['inputs' => [], 'outputs' => ['branch' => $port, 'branch_name' => $name, 'explain' => $explain], 'port' => $port];
    }

    private function transformNode(WorkflowNode $node, WorkflowSpec $spec, WorkflowState $st): array
    {
        $values = [];
        $explain = [];
        foreach ($node->assigns as $a) {
            $r = $this->rules->assign($a, $st->pool, $spec);
            $p = $node->var($a['key']);
            // 原样带过来的上游变量（没另外声明类型）不再转，把握和依据也跟着走
            $inherit = $r['source'] !== null && $a['type'] === null;
            $v = $inherit || $p === null ? $r['value'] : RuleEvaluator::coerce($p->type, $r['value']);
            if ($r['source'] !== null) {
                $st->pool->set($node->id, $a['key'], $v, $r['source']['confidence'], $r['source']['evidence'] ?? $r['explain'], $r['source']['origin'], $r['source']['node'],
                    // 值没变才能沿用原来的定级；转过类型的只说请核对
                    ($r['source']['check'] ?? null) === null || $v === $r['source']['value'] ? ($r['source']['check'] ?? null) : ResultChecks::UNKNOWN);
            } else {
                $st->pool->set($node->id, $a['key'], $v, VarPool::isEmpty($v) ? null : 1.0, $r['explain'], 'rule');
            }
            $values[$a['key']] = $v;
            $explain[$a['key']] = $r['explain'];
        }

        return ['inputs' => [], 'outputs' => ['values' => $values, 'explain' => (object) $explain]];
    }

    /** 结束节点：工具的每个输出按顺序找来源，取第一个有值的 */
    private function finish(WorkflowSpec $spec, ToolDefinition $def, WorkflowState $st): array
    {
        $end = $spec->endNode();
        $outputs = $confidence = $evidence = $origins = $checks = [];
        foreach ($def->outputs as $o) {
            $outputs[$o->key] = null;
            foreach ($end?->mapping[$o->key] ?? [] as $op) {
                $v = $this->rules->value($op, $st->pool);
                if (VarPool::isEmpty($v)) {
                    continue;
                }
                $outputs[$o->key] = $v;
                $entry = $op['kind'] === 'ref' ? $st->pool->entry($op['ref']) : null;
                if ($entry !== null) {
                    // 填表人自己填的输入、专家库原文：不是模型猜的，把握按 1 算
                    $confidence[$o->key] = $entry['confidence'] ?? 1.0;
                    if (ResultChecks::on() && $entry['confidence'] === null && in_array($entry['origin'], ['ocr', 'llm'], true)) {
                        $confidence[$o->key] = null;
                    }
                    if (($entry['check'] ?? null) !== null) {
                        $checks[$o->key] = $entry['check'];
                    }
                    if ($entry['evidence'] !== null) {
                        $evidence[$o->key] = $entry['evidence'];
                    }
                    $origins[$o->key] = ['node' => $entry['node'], 'name' => $spec->node($entry['node'])?->name ?? $entry['node'], 'kind' => $entry['origin']];
                } else {
                    $confidence[$o->key] = 1.0;
                    $evidence[$o->key] = $op['kind'] === 'today' ? $this->rules->describe($op, $st->pool, $spec) : '固定值';
                    $origins[$o->key] = ['node' => $end->id, 'name' => $end->name, 'kind' => 'rule'];
                }
                break;
            }
        }

        return $this->outcome($st, $outputs, $confidence, $evidence, $origins, $checks);
    }

    private function outcome(WorkflowState $st, array $outputs, array $confidence, array $evidence, array $origins, array $checks = []): array
    {
        $models = array_values(array_unique($st->models));

        return [
            'outputs' => $outputs,
            'confidence' => $confidence,
            'evidence' => $evidence,
            'sources' => array_values($st->sources),
            'notes' => implode('；', $st->notes),
            'model' => $models === [] ? '规则' : implode(' + ', $models),
            'warnings' => array_values(array_unique($st->warnings)),
            'repair_rounds' => $st->repairRounds,
            'origins' => $origins,
        ] + ($checks !== [] ? ['checks' => $checks] : []);
    }

    private static function clip(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max).'…' : $s;
    }
}
