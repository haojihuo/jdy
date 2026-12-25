<?php

namespace App\Tools\Runtime;

use App\Billing\ChargeScope;
use App\Billing\UsageContext;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Models\AiTool;
use App\Models\AiToolRun;
use App\Models\AiToolRunStep;
use App\Tools\Capabilities\HazardApi;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Workflow\WorkflowRunner;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 跑一次工具：解析入参 → 按处理方式干活 → 收口 → 记运行 → 算点。
 *
 * 处理方式三种：
 *   prompt    一次大模型理解（PromptStep）
 *   ocr       一次标准证照识别（OcrStep）
 *   hazard    一次隐患识别（HazardStep，调专用的隐患识别服务；要等几十秒，和工作流一样默认走队列）
 *   workflow  按节点和连线分步跑（Workflow\WorkflowRunner），每个节点另记一行 ai_tool_run_steps
 *
 * 计费：模型调用由 DeepSeekClient::onUsage → UsageRecorder 自动落账（ref_type=tool_run, ref_id=运行记录 id），
 * 跑完按 ref 汇总出本次点数；OCR 按固定点直接记一行。失败时已经调用成功的那几步照实记点，没跑到的不记；
 * 扩展中心总开关开着时，没做成的一点都不扣（ChargeScope）。
 *
 * 工作流默认异步：控制器先 queue() 建一条「排队中」的运行记录，队列任务再拿着这条记录调 run()。
 */
class ToolRunner
{
    public function __construct(
        private readonly InputResolver $inputs,
        private readonly OutputSchema $schema,
        private readonly OutputNormalizer $normalizer,
        private readonly ModelRouter $router,
        private readonly UsageContext $usage,
        private readonly PromptStep $prompt,
        private readonly OcrStep $ocr,
        private readonly WorkflowRunner $workflow,
        private readonly HazardStep $hazard,
    ) {}

    /**
     * @param  array<string, mixed>  $rawInputs
     * @param  AiToolRun|null  $run  异步运行时由 queue() 先建好的记录；同步运行不传
     * @param  string|null  $onlyNode  工作流：只试运行这一个节点
     * @param  array<string, array<string, mixed>>  $seed  试运行单个节点时上游节点的变量值
     *
     * @throws ToolException
     */
    public function run(AiTool $tool, int $version, ToolDefinition $def, array $rawInputs, RunContext $ctx, ?AiToolRun $run = null, ?string $onlyNode = null, array $seed = []): ToolResult
    {
        return ChargeScope::guard(fn (): ToolResult => $this->execute($tool, $version, $def, $rawInputs, $ctx, $run, $onlyNode, $seed));
    }

    /** @throws ToolException */
    private function execute(AiTool $tool, int $version, ToolDefinition $def, array $rawInputs, RunContext $ctx, ?AiToolRun $run, ?string $onlyNode, array $seed): ToolResult
    {
        $rawInputs = \App\Market\MarketToolPolicy::beforeRun($tool, $def, $rawInputs, $ctx, $run); // 市场工具：授权 / 禁联网 / 只喂 reads[]
        if ($def->dynamicOutputs || $def->outputs === []) {
            throw ToolException::needOutputs();
        }
        $workflow = $def->logic->mode === 'workflow';
        if ($onlyNode !== null && ! $workflow) {
            throw ToolException::badRequest('只有工作流方式的'.\App\Domain\Generation\ExtWords::tool().'才能试运行单个节点');
        }

        $started = hrtime(true);
        $resolved = null;
        if ($run === null) {
            // 同步运行：入参不对直接报错，不留运行记录
            $resolved = $this->inputs->resolve($def, $rawInputs, true, $onlyNode === null);
            $run = AiToolRun::query()->create([
                'company_id' => $ctx->companyId,
                'user_id' => $ctx->userId,
                'tool_id' => $tool->id,
                'tool_version' => $version,
                'kind' => $ctx->kind,
                'status' => AiToolRun::STATUS_RUNNING,
                'mode' => $def->logic->mode,
                'steps_total' => $this->stepsTotal($def, $onlyNode),
                'context' => $ctx->toStored(),
                'inputs_digest' => $resolved->digest(),
            ]);
        } else {
            $run->status = AiToolRun::STATUS_RUNNING;
            $run->save();
        }

        if ($ctx->companyId > 0) {
            if (! $this->usage->hasCompany()) {
                $this->usage->set($ctx->companyId, $ctx->userId, UsageContext::SCENE_TOOL, 'tool_run', $run->id);
            } else {
                $this->usage->tag(UsageContext::SCENE_TOOL, 'tool_run', $run->id);
            }
        }

        try {
            if ($resolved === null) {
                $resolved = $this->inputs->resolve($def, $rawInputs, true, $onlyNode === null);
                $run->inputs_digest = $resolved->digest();
            }

            if ($onlyNode !== null) {
                return $this->finishNodeTest($run, $started, $this->workflow->run($def, $resolved, $ctx, $run, $onlyNode, $seed), $onlyNode);
            }

            $outcome = match ($def->logic->mode) {
                'workflow' => $this->workflow->run($def, $resolved, $ctx, $run),
                'ocr' => $this->runOcr($def, $resolved, $ctx, $run),
                'hazard' => $this->hazard->run($def, $resolved, $ctx, $run),
                default => $this->prompt->run($def, $resolved, $ctx),
            };
            $outcome = \App\Market\MarketToolPolicy::afterRun($tool, $def, $outcome); // 市场工具：只写 writes[]、剥 URL

            $normalized = $this->normalizer->normalize($def, $outcome['outputs'], $outcome['confidence']);
            if (ResultChecks::on() && ResultChecks::nothing($def->logic->mode, $normalized['outputs'])) {
                throw $resolved->hasImages()
                    ? ToolException::photo('照片上没有认出内容，请重拍一张清楚的')
                    : ToolException::unavailable('这次没有得到能用的结果，请换个说法或稍后再试', true);
            }
            $checks = ResultChecks::on() ? ResultChecks::build($def, $outcome, $normalized['outputs'], $normalized['confidence']) : [];
            $evidence = $this->schema->evidence($def, $outcome['evidence'] ?? null, $normalized['outputs']);
            $warnings = array_values(array_unique([...$resolved->warnings, ...$outcome['warnings'], ...$normalized['warnings']]));
            $points = $run->ledgerPoints();
            $duration = (int) ((hrtime(true) - $started) / 1_000_000);
            $sources = $outcome['sources'] ?? [];
            $origins = $workflow ? array_intersect_key($outcome['origins'] ?? [], array_filter($normalized['outputs'], static fn ($v): bool => $v !== null)) : [];

            $stored = [
                'outputs' => $normalized['outputs'],
                'confidence' => $normalized['confidence'],
                'evidence' => $evidence,
                'sources' => $sources,
                'warnings' => $warnings,
                'notes' => $outcome['notes'],
                // 判断类出参键：反馈接口据此拦「没经人确认就写入」
                'judgement' => array_keys(array_filter($def->judgementMap())),
                'repair_rounds' => $outcome['repair_rounds'],
            ];
            if ($checks !== []) {
                $stored['checks'] = $checks;
            }
            if ($workflow) {
                $stored['origins'] = $origins;
            }
            $run->fill([
                'status' => AiToolRun::STATUS_SUCCEEDED,
                'outputs' => $stored,
                'model' => mb_substr($outcome['model'], 0, 64),
                'points' => $points,
                'duration_ms' => $duration,
            ])->save();

            return new ToolResult(
                $run->id, $normalized['outputs'], $normalized['confidence'], $warnings, $outcome['notes'], $outcome['model'],
                $points, $duration, $outcome['repair_rounds'], $evidence, $sources, $origins,
                $workflow ? AiToolRunStep::listFor((int) $run->id) : null, $checks,
            );
        } catch (ToolException $e) {
            $e = $this->notDone($def, $e, $run);
            $this->fail($run, $started, ErrorText::show($e), $e->errorCode);
            throw $e;
        } catch (\App\Support\Billing\BillingDenied|\App\Billing\QuotaException $e) {
            // 额度 / 功能 / 计费不可用：billing 的回包原样透给前端（契约 §5.1），不包成 500
            $this->fail($run, $started, ErrorText::show($e), $e instanceof \App\Billing\QuotaException ? $e->errorCode : $e->errorCode());
            throw $e;
        } catch (DeepSeekException $e) {
            $e = $this->notDone($def, $e, $run) ?? ToolException::service($e, '模型调用失败：', $e->retryable);
            $this->fail($run, $started, ErrorText::show($e), $e->errorCode);
            throw $e;
        } catch (Throwable $e) {
            Log::error('ai_tool.run_failed', ['tool_id' => $tool->id, 'run_id' => $run->id, 'error' => ErrorText::log($e)]);
            $e = $this->notDone($def, $e, $run) ?? ToolException::internal(ErrorText::show($e, \App\Domain\Generation\ExtWords::tool().'运行出错：'));
            $this->fail($run, $started, ErrorText::show($e), $e->errorCode);
            throw $e;
        }
    }

    /**
     * 异步运行的第一步：只校验入参（不下载图片、不调模型），建一条「排队中」的运行记录。
     *
     * @param  array<string, mixed>  $rawInputs
     *
     * @throws ToolException
     */
    public function queue(AiTool $tool, int $version, ToolDefinition $def, array $rawInputs, RunContext $ctx, ?string $onlyNode = null): AiToolRun
    {
        $rawInputs = \App\Market\MarketToolPolicy::beforeRun($tool, $def, $rawInputs, $ctx); // 市场工具：排队前就拦，不留排队记录
        if ($def->dynamicOutputs || $def->outputs === []) {
            throw ToolException::needOutputs();
        }
        if ($onlyNode !== null) {
            $node = $def->logic->workflow?->node($onlyNode);
            if ($node === null || ! $node->isWork()) {
                throw ToolException::badRequest('这个节点不能单独试运行');
            }
        }
        $resolved = $this->inputs->resolve($def, $rawInputs, false, $onlyNode === null);

        return AiToolRun::query()->create([
            'company_id' => $ctx->companyId,
            'user_id' => $ctx->userId,
            'tool_id' => $tool->id,
            'tool_version' => $version,
            'kind' => $ctx->kind,
            'status' => AiToolRun::STATUS_QUEUED,
            'mode' => $def->logic->mode,
            'steps_total' => $this->stepsTotal($def, $onlyNode),
            'context' => $ctx->toStored(),
            'inputs_digest' => $resolved->digest(),
        ]);
    }

    /**
     * 运行前估算（不下载图、不调模型）。工作流带条件分支时给一个区间：points = 最贵的走法。
     * G2：统一点数模式下按真实价目表估（ToolPointsEstimate，和实际扣点同一套规则），多带 mode=points、breakdown、legacy_points；
     * 非点数模式返回一字不变。$batch = 列表批量里的一条（问答按条扣、不按字数加点）。
     */
    public function estimate(ToolDefinition $def, array $rawInputs, bool $batch = false): array
    {
        $legacy = $this->legacyEstimate($def, $rawInputs);
        if (! \App\Billing\ToolPointsEstimate::enabled()) {
            return $legacy;
        }
        $pe = app(\App\Billing\ToolPointsEstimate::class);
        $mode = $def->logic->mode;
        if ($mode === 'workflow') {
            $resolved = $this->inputs->resolve($def, $rawInputs, false);

            return ['legacy_points' => $legacy['points']] + $this->workflow->estimatePoints($def, $resolved, $pe, $batch) + $legacy;
        }
        if ($mode === 'ocr') {
            // 同步跑、不调模型：问答冻结全退，只扣识别；批量里每条按 1 次问答扣
            $r = $pe->compose($batch, 0, 0, 1, 0);
        } elseif ($mode === 'hazard') {
            // 隐患识别默认进队列（后台跑完按 1 次问答结算）+ 每次运行扣一次隐患识别
            $r = $pe->compose($batch || (bool) config('tools.hazard.async', true), 0, 0, 0, 1);
        } else {
            $resolved = $this->inputs->resolve($def, $rawInputs, false);
            $route = $this->router->route($def, $resolved->hasImages());
            $images = (($route['vision'] ?? false) && $resolved->hasImages()) ? count($resolved->images) : 0;
            $r = $pe->compose(true, $batch ? 0 : \App\Billing\ToolPointsEstimate::charsFromLegacy((float) $legacy['points']), $images, 0, 0);
        }

        return ['points' => $r['points'], 'mode' => 'points', 'breakdown' => $r['breakdown'], 'legacy_points' => $legacy['points']] + $legacy;
    }

    /** 老口径估算（按 token 折算力点）：非点数模式原样返回；点数模式下用来估「超长加点」 */
    private function legacyEstimate(ToolDefinition $def, array $rawInputs): array
    {
        if ($def->logic->mode === 'ocr') {
            return ['points' => (float) config('tools.ocr.points', 0.5), 'model' => 'tencent-ocr:'.$def->logic->ocrTemplate, 'tier' => 'ocr'];
        }
        if ($def->logic->mode === 'hazard') {
            return ['points' => (float) config('tools.hazard.points', 5), 'model' => HazardApi::MODEL, 'tier' => 'hazard'];
        }
        $resolved = $this->inputs->resolve($def, $rawInputs, false);
        if ($def->logic->mode === 'workflow') {
            return $this->workflow->estimate($def, $resolved);
        }
        $route = $this->router->route($def, $resolved->hasImages());

        return ['points' => $this->router->estimatePoints($route, $resolved, $def), 'model' => $route['model'], 'tier' => $route['tier']];
    }

    /** 本次运行会把数据送到哪家服务商（给外部 AI 授权核验用；只适用于单步处理） */
    public function providerFor(ToolDefinition $def, array $rawInputs): string
    {
        if ($def->logic->mode === 'ocr') {
            return 'tencent-ocr';
        }
        if ($def->logic->mode === 'hazard') {
            return HazardApi::PROVIDER;
        }
        $hasImages = false;
        foreach ($def->inputs as $p) {
            if ($p->isImage() && ! empty($rawInputs[$p->key])) {
                $hasImages = true;
                break;
            }
        }
        $vision = $hasImages || $def->logic->modelTier === 'vision';

        return $vision
            ? (string) config('tools.vision.provider', 'zhipu')
            : (string) config('tools.vision.main_provider', 'deepseek');
    }

    /**
     * 本次运行可能把数据送到哪几家服务商：服务商键 → 用到它的节点名（单步处理没有节点名，值是空串）。
     * 工作流取所有节点的并集，不管这次会走哪个分支；整条都是规则、不调模型也不识别证照时返回空数组。
     *
     * @return array<string, string>
     */
    public function providersFor(ToolDefinition $def, array $rawInputs): array
    {
        return $def->logic->mode === 'workflow'
            ? $this->workflow->providers($def, $rawInputs)
            : [$this->providerFor($def, $rawInputs) => ''];
    }

    private function stepsTotal(ToolDefinition $def, ?string $onlyNode): int
    {
        if ($def->logic->mode !== 'workflow') {
            return 0;
        }

        return $onlyNode !== null ? 1 : (int) $def->logic->workflow?->workCount();
    }

    /** 试运行单个节点：没有工具级的输出，结果就是那一步的执行记录 */
    private function finishNodeTest(AiToolRun $run, int $started, array $outcome, string $nodeId): ToolResult
    {
        $points = $run->ledgerPoints();
        $duration = (int) ((hrtime(true) - $started) / 1_000_000);
        $run->fill([
            'status' => AiToolRun::STATUS_SUCCEEDED,
            'outputs' => ['node_test' => $nodeId, 'outputs' => [], 'warnings' => $outcome['warnings'], 'notes' => $outcome['notes'], 'repair_rounds' => $outcome['repair_rounds']],
            'model' => mb_substr($outcome['model'], 0, 64),
            'points' => $points,
            'duration_ms' => $duration,
        ])->save();

        return new ToolResult($run->id, [], [], $outcome['warnings'], $outcome['notes'], $outcome['model'], $points, $duration, $outcome['repair_rounds'], steps: AiToolRunStep::listFor((int) $run->id));
    }

    /** @return array{outputs: array, confidence: array, evidence: array, sources: array, notes: string, model: string, warnings: list<string>, repair_rounds: int} */
    private function runOcr(ToolDefinition $def, ResolvedInputs $resolved, RunContext $ctx, AiToolRun $run): array
    {
        if (! $resolved->hasImages()) {
            throw ToolException::badRequest('请先上传要识别的证照图片');
        }
        $r = $this->ocr->recognize((string) $def->logic->ocrTemplate, $resolved->images[0], $ctx, $run);

        $values = $r['values'];
        $conf = [];
        foreach ($def->outputs as $p) {
            // 证照接口不给逐项把握度：总开关开着时如实留空，由 ResultChecks 标「请核对」；关着照旧 0.95
            $conf[$p->key] = ResultChecks::on() ? null : (isset($values[$p->key]) && $values[$p->key] !== null && $values[$p->key] !== [] ? 0.95 : 0.0);
        }
        $warnings = [...$r['warnings'], ...(count($resolved->images) > 1 ? ['标准证照识别只处理第一张图片'] : [])];

        return ['outputs' => $values, 'confidence' => $conf, 'evidence' => [], 'sources' => [], 'notes' => '', 'model' => $r['model'], 'warnings' => $warnings, 'repair_rounds' => 0];
    }

    /**
     * 总开关开着时，没做成的话要说两件事：现在怎么办、没有扣点。服务那边的原话只进日志，不给填表的人看，也不存库。
     * 关着时不改：ToolException 原样还回去，别的返回 null，由外面照旧处理。
     */
    private function notDone(ToolDefinition $def, Throwable $e, AiToolRun $run): ?ToolException
    {
        if (ResultChecks::on()) {
            $e = ErrorText::wrap($e, $def->hasImageInput() ? ErrorText::PHOTO : ErrorText::USE, ['run_id' => $run->id]);

            return $e instanceof ToolException ? $e->notCharged() : null;
        }

        return $e instanceof ToolException ? $e : null;
    }

    private function fail(AiToolRun $run, int $started, string $error, string $code): void
    {
        try {
            $run->fill([
                'status' => AiToolRun::STATUS_FAILED,
                'error' => mb_substr($error, 0, 1000),
                'error_code' => mb_substr($code, 0, 32),
                'points' => $run->ledgerPoints(),
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ])->save();
        } catch (Throwable) {
            // 记录失败不影响抛错
        }
    }
}
